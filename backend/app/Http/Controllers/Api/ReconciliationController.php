<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Services\ReconciliationExceptionService;
use App\Domain\Reconciliation\Services\ReconciliationItemService;
use App\Domain\Reconciliation\Services\ReconciliationLedgerResolver;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationReportService;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReconciliationController extends Controller
{
    public function __construct(
        protected ReconciliationSessionService $sessionService,
        protected ReconciliationMatchingEngine $matchingEngine,
        protected ReconciliationItemService $itemService,
        protected ReconciliationExceptionService $exceptionService,
        protected ReconciliationLedgerResolver $ledgerResolver,
        protected ReconciliationReportService $reportService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar rekonsiliasi bank.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $query = Reconciliation::where('organization_id', $tenantId)
            ->with(['bankAccount:id,bank_name,account_number,account_name,account_id', 'fiscalPeriod:id,code,name,start_date,end_date,status', 'createdBy:id,name,email', 'completedBy:id,name,email']);

        if ($request->filled('bank_account_id')) {
            $query->where('bank_account_id', (int) $request->query('bank_account_id'));
        }

        if ($request->filled('fiscal_period_id')) {
            $query->where('fiscal_period_id', (int) $request->query('fiscal_period_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', strtolower((string) $request->query('status')));
        }

        return response()->json(
            $query->orderByDesc('reconciliation_date')->orderByDesc('id')->paginate((int) $request->query('per_page', 25))
        );
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuat sesi rekonsiliasi bank.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $validated = $request->validate([
            'bank_account_id' => ['required', 'integer'],
            'fiscal_period_id' => ['required', 'integer'],
            'reconciliation_date' => ['nullable', 'date_format:Y-m-d'],
            'statement_opening_balance' => ['nullable', 'string', 'regex:/^-?\d+(\.\d{1,2})?$/'],
            'statement_ending_balance' => ['nullable', 'string', 'regex:/^-?\d+(\.\d{1,2})?$/'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $validated['organization_id'] = $tenantId;

        $recon = $this->sessionService->create(
            $validated,
            $request->user(),
            $request->header('Idempotency-Key')
        );

        return response()->json([
            'message' => 'Sesi rekonsiliasi bank berhasil dibuat.',
            'data' => $recon,
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat detail rekonsiliasi bank.'], 403);
        }

        $recon = $this->findTenantReconciliation($id, [
            'bankAccount.account',
            'fiscalPeriod',
            'createdBy:id,name,email',
            'submittedBy:id,name,email',
            'completedBy:id,name,email',
            'rejectedBy:id,name,email',
            'reopenedBy:id,name,email',
            'matchGroups.items',
            'items',
            'events' => fn ($q) => $q->orderBy('id'),
        ]);

        $summary = $this->ledgerResolver->computeSummary(
            organizationId: (int) $recon->organization_id,
            bankAccountId: (int) $recon->bank_account_id,
            periodStart: $recon->period_start->format('Y-m-d'),
            periodEnd: $recon->period_end->format('Y-m-d'),
            statementOpeningBalance: (string) $recon->statement_opening_balance,
            explicitStatementEndingBalance: (string) $recon->bank_balance,
            reconciliationId: $recon->id
        );

        return response()->json([
            'data' => $recon,
            'summary' => $summary->toArray(),
        ]);
    }

    public function refreshBalances(Request $request, int $id): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menghitung ulang saldo rekonsiliasi.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);

        $validated = $request->validate([
            'statement_ending_balance' => ['nullable', 'string', 'regex:/^-?\d+(\.\d{1,2})?$/'],
            'recompute_statement_from_rows' => ['nullable', 'boolean'],
        ]);

        $updated = $this->sessionService->refreshBalances(
            reconciliationId: $recon->id,
            actor: $request->user(),
            overrideStatementEndingBalance: $validated['statement_ending_balance'] ?? null,
            recomputeStatementFromRows: (bool) ($validated['recompute_statement_from_rows'] ?? false)
        );

        return response()->json([
            'message' => 'Saldo rekonsiliasi berhasil dihitung ulang.',
            'data' => $updated,
        ]);
    }

    public function autoMatch(Request $request, int $id): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menjalankan pencocokan otomatis.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $validated = $request->validate([
            'l2_window_days' => ['nullable', 'integer', 'min:1', 'max:7'],
        ]);

        $result = $this->matchingEngine->runAutoMatch(
            reconciliationId: $recon->id,
            actor: $request->user(),
            l2WindowDays: (int) ($validated['l2_window_days'] ?? 3)
        );

        return response()->json([
            'message' => 'Proses auto-match L1/L2/L3 selesai dijalankan.',
            'data' => $result,
        ]);
    }

    public function unmatched(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar transaksi belum cocok.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $orgId = (int) $recon->organization_id;
        $coa = $this->ledgerResolver->resolveBankAndCoaAccount((int) $recon->bank_account_id, $orgId)['coa_account'];

        $claimedBankIds = DB::table('reconciliation_items')
            ->where('organization_id', $orgId)
            ->whereIn('match_status', [ReconciliationMatchStatus::MATCHED->value, ReconciliationMatchStatus::APPROVED_EXCEPTION->value])
            ->whereNotNull('bank_transaction_id')
            ->pluck('bank_transaction_id')
            ->all();

        $claimedLineIds = DB::table('reconciliation_items')
            ->where('organization_id', $orgId)
            ->whereIn('match_status', [ReconciliationMatchStatus::MATCHED->value, ReconciliationMatchStatus::APPROVED_EXCEPTION->value])
            ->whereNotNull('journal_line_id')
            ->pluck('journal_line_id')
            ->all();

        $unmatchedBank = DB::table('bank_transactions')
            ->where('organization_id', $orgId)
            ->where('bank_account_id', $recon->bank_account_id)
            ->whereBetween('transaction_date', [$recon->period_start->format('Y-m-d'), $recon->period_end->format('Y-m-d')])
            ->where('reconciliation_status', '!=', BankReconciliationStatus::EXCLUDED->value)
            ->when(! empty($claimedBankIds), fn ($q) => $q->whereNotIn('id', $claimedBankIds))
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $unmatchedLedger = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $orgId)
            ->where('journal_lines.account_id', $coa->id)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->whereBetween('journal_entries.entry_date', [$recon->period_start->format('Y-m-d'), $recon->period_end->format('Y-m-d')])
            ->where(function ($q) use ($recon) {
                $q->whereNull('journal_lines.bank_account_id')
                    ->orWhere('journal_lines.bank_account_id', $recon->bank_account_id);
            })
            ->when(! empty($claimedLineIds), fn ($q) => $q->whereNotIn('journal_lines.id', $claimedLineIds))
            ->select(
                'journal_lines.id',
                'journal_lines.journal_entry_id',
                'journal_entries.entry_number',
                'journal_entries.entry_date',
                'journal_entries.reference',
                'journal_entries.description as entry_description',
                'journal_lines.debit',
                'journal_lines.credit',
                'journal_lines.counterparty_id'
            )
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_lines.id')
            ->get();

        return response()->json([
            'data' => [
                'unmatched_bank_transactions' => $unmatchedBank,
                'unmatched_journal_lines' => $unmatchedLedger,
            ],
        ]);
    }

    public function confirmItem(Request $request, int $id, int $itemId): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mengonfirmasi saran match.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $item = $this->itemService->confirmSuggestion($recon->id, $itemId, $request->user());

        return response()->json([
            'message' => 'Saran match berhasil dikonfirmasi.',
            'data' => $item,
        ]);
    }

    public function confirmGroup(Request $request, int $id, int $groupId): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mengonfirmasi grup aggregate match L3.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $group = $this->itemService->confirmAggregateGroup($recon->id, $groupId, $request->user());

        return response()->json([
            'message' => 'Grup aggregate L3 berhasil dikonfirmasi.',
            'data' => $group,
        ]);
    }

    public function manualMatch(Request $request, int $id): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mengajukan L4 manual match.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $validated = $request->validate([
            'bank_transaction_id' => ['required', 'integer'],
            'journal_line_id' => ['required', 'integer'],
            'evidence' => ['required', 'string'],
        ]);

        $item = $this->itemService->createManualMatch(
            reconciliationId: $recon->id,
            bankTransactionId: (int) $validated['bank_transaction_id'],
            journalLineId: (int) $validated['journal_line_id'],
            actor: $request->user(),
            evidence: (string) $validated['evidence']
        );

        return response()->json([
            'message' => 'Usulan L4 manual match berhasil dibuat untuk persetujuan Checker.',
            'data' => $item,
        ], 201);
    }

    public function approveManualMatch(Request $request, int $id, int $itemId): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menyetujui L4 manual match.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $item = $this->itemService->approveManualMatch($recon->id, $itemId, $request->user());

        return response()->json([
            'message' => 'L4 manual match disetujui.',
            'data' => $item,
        ]);
    }

    public function rejectManualMatch(Request $request, int $id, int $itemId): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menolak L4 manual match.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $item = $this->itemService->rejectManualMatch(
            $recon->id,
            $itemId,
            $request->user(),
            (string) $request->input('reason', '')
        );

        return response()->json([
            'message' => 'Usulan L4 manual match ditolak.',
            'data' => $item,
        ]);
    }

    public function aggregateMatch(Request $request, int $id): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuat aggregate match L3.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $validated = $request->validate([
            'bank_transaction_ids' => ['required', 'array', 'min:1'],
            'bank_transaction_ids.*' => ['integer'],
            'journal_line_ids' => ['required', 'array', 'min:1'],
            'journal_line_ids.*' => ['integer'],
            'evidence' => ['nullable', 'string', 'max:500'],
        ]);

        $group = $this->itemService->createAggregateMatch(
            reconciliationId: $recon->id,
            bankTransactionIds: $validated['bank_transaction_ids'],
            journalLineIds: $validated['journal_line_ids'],
            actor: $request->user(),
            evidence: $validated['evidence'] ?? null
        );

        return response()->json([
            'message' => 'Aggregate match L3 berhasil dibuat.',
            'data' => $group,
        ], 201);
    }

    public function unmatchItem(Request $request, int $id, int $itemId): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melepas item rekonsiliasi.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $reason = trim((string) $request->input('reason', $request->query('reason', '')));
        if ($reason === '') {
            $reason = 'Item dilepas oleh operator rekonsiliasi';
        }

        $item = $this->itemService->unmatch($recon->id, $itemId, $request->user(), $reason);

        return response()->json([
            'message' => 'Match item rekonsiliasi berhasil dilepas.',
            'data' => $item,
        ]);
    }

    public function storeException(Request $request, int $id): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mencatat exception rekonsiliasi.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $validated = $request->validate([
            'item_type' => ['required', 'string'],
            'bank_transaction_id' => ['nullable', 'integer'],
            'journal_line_id' => ['nullable', 'integer'],
            'amount' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'reconciliation_side' => ['nullable', 'in:bank,book'],
            'adjustment_direction' => ['nullable', 'string', 'max:20'],
            'evidence' => ['nullable', 'string'],
            'reason' => ['nullable', 'string'],
            'document_reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $item = $this->exceptionService->addException($recon->id, $validated, $request->user());

        return response()->json([
            'message' => 'Reconciling item / exception berhasil diajukan.',
            'data' => $item,
        ], 201);
    }

    public function approveException(Request $request, int $id, int $itemId): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menyetujui exception rekonsiliasi.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $item = $this->exceptionService->approveException($recon->id, $itemId, $request->user());

        return response()->json([
            'message' => 'Exception rekonsiliasi berhasil disetujui.',
            'data' => $item,
        ]);
    }

    public function rejectException(Request $request, int $id, int $itemId): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menolak exception rekonsiliasi.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $item = $this->exceptionService->rejectException(
            $recon->id,
            $itemId,
            $request->user(),
            (string) $request->input('reason', '')
        );

        return response()->json([
            'message' => 'Exception rekonsiliasi ditolak.',
            'data' => $item,
        ]);
    }

    public function postAdjustment(Request $request, int $id, int $itemId): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin memposting jurnal penyesuaian rekonsiliasi.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $validated = $request->validate([
            'counter_account_id' => ['nullable', 'integer'],
            'counter_account_code' => ['nullable', 'string', 'max:30'],
            'entry_date' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:300'],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);

        $item = $this->exceptionService->postAdjustmentJournal($recon->id, $itemId, $request->user(), $validated);

        return response()->json([
            'message' => 'Jurnal penyesuaian GL berhasil diposting melalui JournalPostingService.',
            'data' => $item,
        ]);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mengajukan finalisasi rekonsiliasi.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $submitted = $this->sessionService->submit($recon->id, $request->user());

        return response()->json([
            'message' => 'Rekonsiliasi berhasil disubmit untuk persetujuan Checker.',
            'data' => $submitted,
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menyetujui dan memfinalisasi rekonsiliasi.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $completed = $this->sessionService->approveAndFinalize($recon->id, $request->user());

        return response()->json([
            'message' => 'Rekonsiliasi bank berhasil disetujui dan difinalisasi (COMPLETED).',
            'data' => $completed,
        ]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menolak sesi rekonsiliasi.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $rejected = $this->sessionService->reject(
            $recon->id,
            $request->user(),
            (string) $request->input('reason', '')
        );

        return response()->json([
            'message' => 'Sesi rekonsiliasi bank ditolak dan dikembalikan untuk revisi.',
            'data' => $rejected,
        ]);
    }

    public function reopen(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuka kembali rekonsiliasi final.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $reopened = $this->sessionService->reopen(
            $recon->id,
            $request->user(),
            (string) $request->input('reason', '')
        );

        return response()->json([
            'message' => 'Sesi rekonsiliasi berhasil dibuka kembali (REOPENED).',
            'data' => $reopened,
        ]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        if (! $this->canExecute($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membatalkan sesi rekonsiliasi.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);
        $cancelled = $this->sessionService->cancel(
            $recon->id,
            $request->user(),
            (string) $request->input('reason', '')
        );

        return response()->json([
            'message' => 'Sesi rekonsiliasi berhasil dibatalkan.',
            'data' => $cancelled,
        ]);
    }

    public function report(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat laporan rekonsiliasi bank.'], 403);
        }

        $recon = $this->findTenantReconciliation($id);

        return response()->json(
            $this->reportService->generate($recon->id, $request->user())
        );
    }

    /**
     * @param  array<int|string, mixed>  $with
     */
    private function findTenantReconciliation(int $id, array $with = []): Reconciliation
    {
        $tenantId = TenantContext::getTenantId();
        $query = Reconciliation::where('organization_id', $tenantId);
        if (! empty($with)) {
            $query->with($with);
        }

        return $query->findOrFail($id);
    }

    private function canView(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['reconciliation.view', 'report.view', 'audit.view']);
    }

    private function canExecute(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['reconciliation.execute']);
    }

    private function canApprove(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['reconciliation.approve_exception']);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function hasAnyPermission(?User $user, array $permissions): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach ($permissions as $permission) {
            try {
                if ($user->hasPermissionTo($permission, 'sanctum') || $user->hasPermissionTo($permission)) {
                    return true;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return false;
    }
}
