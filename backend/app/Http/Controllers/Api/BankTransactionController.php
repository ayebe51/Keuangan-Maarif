<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Exceptions\InvalidWorkflowStateException;
use App\Domain\Accounting\Exceptions\SegregationOfDutiesException;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Bank\Models\BankTransactionSplit;
use App\Domain\Bank\Services\BankTransactionSplitService;
use App\Domain\Organization\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BankTransactionController extends Controller
{
    /**
     * List normalized bank transactions.
     * GET /api/v1/bank-transactions
     */
    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar transaksi bank.'], 403);
        }

        $orgId = TenantContext::hasTenant() ? (int) TenantContext::getTenantId() : (int) $request->user()->organization_id;

        $query = BankTransaction::where('organization_id', $orgId)
            ->withCount('splits')
            ->with([
                'bankAccount:id,bank_name,account_number,account_name',
                'counterparty:id,name,role,code',
                'rawSource:id,source_file,source_sheet,source_row',
                'splits:id,bank_transaction_id,split_sequence,amount,target_account_id,status,created_by,approved_by,posted_journal_entry_id',
            ]);

        if ($request->filled('bank_account_id')) {
            $query->where('bank_account_id', (int) $request->input('bank_account_id'));
        }

        if ($request->filled('direction')) {
            $query->where('direction', strtoupper($request->input('direction')));
        }

        if ($request->boolean('unlinked_receipt')) {
            $query->where('direction', 'IN')
                ->whereHas('bankAccount', fn ($bq) => $bq->where('is_active', true))
                ->whereNotExists(function ($sub) use ($orgId) {
                    $sub->select(DB::raw(1))
                        ->from('payment_receipts')
                        ->whereColumn('payment_receipts.bank_transaction_id', 'bank_transactions.id')
                        ->where('payment_receipts.organization_id', $orgId);
                });
        }

        if ($request->filled('status')) {
            $query->where('status', strtolower($request->input('status')));
        }

        if ($request->filled('reconciliation_status')) {
            $query->where('reconciliation_status', strtolower($request->input('reconciliation_status')));
        }

        if ($request->filled('counterparty_id')) {
            $query->where('counterparty_id', (int) $request->input('counterparty_id'));
        }

        if ($request->filled('date_from')) {
            $query->where('transaction_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->where('transaction_date', '<=', $request->input('date_to'));
        }

        if ($request->filled('search')) {
            $search = '%'.trim($request->input('search')).'%';
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', $search)
                    ->orWhere('reference_number', 'like', $search)
                    ->orWhere('raw_counterparty_name', 'like', $search);
            });
        }

        $transactions = $query->orderBy('transaction_date')
            ->orderBy('id')
            ->paginate($request->input('per_page', 25));

        return response()->json($transactions);
    }

    /**
     * Show single bank transaction with audit drill-down.
     * GET /api/v1/bank-transactions/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat detail transaksi bank.'], 403);
        }

        $orgId = TenantContext::hasTenant() ? (int) TenantContext::getTenantId() : (int) $request->user()->organization_id;

        $tx = BankTransaction::where('organization_id', $orgId)
            ->withCount('splits')
            ->with([
                'bankAccount',
                'counterparty',
                'rawSource',
                'bankImport:id,filename,file_hash,format,created_at',
                'splits.targetAccount:id,code,name',
                'splits.counterparty:id,code,name',
            ])
            ->findOrFail($id);

        return response()->json([
            'data' => $tx,
        ]);
    }

    /**
     * List 1-to-N splits for a bank transaction.
     * GET /api/v1/bank-transactions/{id}/splits
     */
    public function splits(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat rincian split transaksi bank.'], 403);
        }

        $orgId = TenantContext::hasTenant() ? (int) TenantContext::getTenantId() : (int) $request->user()->organization_id;

        $tx = BankTransaction::where('organization_id', $orgId)->findOrFail($id);
        $splits = BankTransactionSplit::where('organization_id', $orgId)
            ->where('bank_transaction_id', $tx->id)
            ->with(['targetAccount:id,code,name', 'counterparty:id,code,name', 'fund:id,code,name'])
            ->orderBy('split_sequence')
            ->get();

        return response()->json([
            'data' => $splits,
            'parent_amount' => $tx->amount,
        ]);
    }

    /**
     * Draft 1-to-N splits for a bank transaction (Maker).
     * POST /api/v1/bank-transactions/{id}/splits
     */
    public function createSplits(Request $request, int $id, BankTransactionSplitService $splitService): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! ($user->isSuperAdmin() || $user->hasPermissionTo('classification.review', 'sanctum') || $user->hasPermissionTo('classification.override', 'sanctum'))) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuat draft split transaksi bank.'], 403);
        }

        $validated = $request->validate([
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.amount' => ['required', 'numeric', 'gt:0'],
            'lines.*.target_account_id' => ['required', 'integer'],
            'lines.*.counterparty_id' => ['nullable', 'integer'],
            'lines.*.fund_id' => ['nullable', 'integer'],
            'lines.*.receivable_id' => ['nullable', 'integer'],
            'lines.*.classification_type' => ['nullable', 'string', 'max:40'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $orgId = TenantContext::hasTenant() ? (int) TenantContext::getTenantId() : (int) $user->organization_id;
        $tx = BankTransaction::where('organization_id', $orgId)->findOrFail($id);

        try {
            $splits = $splitService->split($tx->id, $validated['lines'], $user, $validated['notes'] ?? null);

            return response()->json([
                'message' => 'Draft split 1-to-N berhasil disimpan.',
                'data' => $splits,
            ], 201);
        } catch (InvalidArgumentException|InvalidWorkflowStateException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Approve & post 1-to-N composite journal entry for a split bank transaction (Checker != Maker).
     * POST /api/v1/bank-transactions/{id}/splits/approve-post
     */
    public function approveSplits(Request $request, int $id, BankTransactionSplitService $splitService): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! ($user->isSuperAdmin() || ($user->hasPermissionTo('journal.approve', 'sanctum') && $user->hasPermissionTo('journal.post', 'sanctum')))) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin approve dan posting jurnal split.'], 403);
        }

        $orgId = TenantContext::hasTenant() ? (int) TenantContext::getTenantId() : (int) $user->organization_id;
        $tx = BankTransaction::where('organization_id', $orgId)->findOrFail($id);

        try {
            $result = $splitService->approveAndPostComposite($tx->id, $user);

            return response()->json([
                'message' => 'Split 1-to-N berhasil disetujui dan diposting ke buku besar.',
                'data' => $result,
            ]);
        } catch (SegregationOfDutiesException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException|InvalidWorkflowStateException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Cancel uncommitted draft 1-to-N splits for a bank transaction.
     * DELETE /api/v1/bank-transactions/{id}/splits
     */
    public function cancelSplits(Request $request, int $id, BankTransactionSplitService $splitService): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! ($user->isSuperAdmin() || $user->hasPermissionTo('classification.review', 'sanctum') || $user->hasPermissionTo('classification.override', 'sanctum'))) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membatalkan draft split transaksi bank.'], 403);
        }

        $orgId = TenantContext::hasTenant() ? (int) TenantContext::getTenantId() : (int) $user->organization_id;
        $tx = BankTransaction::where('organization_id', $orgId)->findOrFail($id);

        try {
            $deleted = $splitService->cancelDraftSplits($tx->id, $user);

            return response()->json([
                'message' => 'Draft split 1-to-N berhasil dibatalkan.',
                'deleted_count' => $deleted,
            ]);
        } catch (InvalidWorkflowStateException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    private function canView(?User $user): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach (['bank.view', 'reconciliation.view', 'classification.view', 'receivable.view', 'receivable.allocate', 'receivable.create', 'audit.view'] as $permission) {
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
