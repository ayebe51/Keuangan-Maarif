<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Exceptions\DirectControlAccountPostingException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Fund\Exceptions\DirectFundControlAccountPostingException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class JournalEntryController extends Controller
{
    public function __construct(
        protected JournalPostingService $postingService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.view', 'journal.create', 'journal.review', 'journal.approve', 'journal.post', 'journal.reverse', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin journal.view diperlukan untuk melihat daftar jurnal.');
        }

        $tenantId = TenantContext::getTenantId();
        $query = JournalEntry::where('organization_id', $tenantId)
            ->with(['lines.account', 'postedBy', 'createdBy']);

        if ($request->has('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->has('entry_type')) {
            $query->where('entry_type', $request->query('entry_type'));
        }

        if ($request->has('fiscal_period_id')) {
            $query->where('fiscal_period_id', $request->query('fiscal_period_id'));
        }

        $entries = $query->orderByDesc('entry_date')->orderByDesc('id')->paginate(20);

        return response()->json($entries);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.view', 'journal.create', 'journal.review', 'journal.approve', 'journal.post', 'journal.reverse', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin journal.view diperlukan untuk melihat detail jurnal.');
        }

        $tenantId = TenantContext::getTenantId();
        $entry = JournalEntry::where('organization_id', $tenantId)
            ->with(['lines.account', 'fiscalPeriod', 'postedBy', 'createdBy', 'reversedEntry'])
            ->findOrFail($id);

        return response()->json(['data' => $entry]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.create'])) {
            return $this->denyPermission('Akses ditolak: izin journal.create diperlukan untuk membuat draft jurnal manual.');
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'entry_date' => ['required', 'date'],
            'entry_type' => ['nullable', 'string', 'in:opening_balance,payment,receipt,adjustment,reversal'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'integer', 'exists:accounts,id'],
            'lines.*.debit' => ['required', 'numeric', 'min:0'],
            'lines.*.credit' => ['required', 'numeric', 'min:0'],
            'lines.*.description' => ['nullable', 'string', 'max:300'],
            'lines.*.bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'lines.*.counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
            'lines.*.fund_id' => ['nullable', 'integer', 'exists:funds,id'],
            'lines.*.program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'lines.*.receivable_id' => ['nullable', 'integer'],
        ]);

        $validated['organization_id'] = $tenantId;

        // Preventive Control-Account Guard: Block direct manual journal creation hitting subledger control accounts (1210, 21xx, 2200, 2300)
        $this->assertNoDirectControlAccountPosting((int) $tenantId, $validated['lines']);

        $entry = $this->postingService->createDraft($validated, $request->user());

        return response()->json([
            'message' => 'Draft jurnal berhasil dibuat.',
            'data' => $entry,
        ], 201);
    }

    public function post(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.post', 'journal.approve'])) {
            return $this->denyPermission('Akses ditolak: izin journal.post atau journal.approve diperlukan untuk memposting jurnal.');
        }

        $tenantId = TenantContext::getTenantId();
        $entry = JournalEntry::where('organization_id', $tenantId)->findOrFail($id);

        $posted = $this->postingService->post($entry, $request->user());

        return response()->json([
            'message' => 'Jurnal berhasil diposting ke buku besar.',
            'data' => $posted,
        ]);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.reverse'])) {
            return $this->denyPermission('Akses ditolak: izin journal.reverse diperlukan untuk membalik jurnal.');
        }

        $tenantId = TenantContext::getTenantId();
        $entry = JournalEntry::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reversal_date' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $reversal = $this->postingService->reverse(
            originalEntry: $entry,
            user: $request->user(),
            reversalDate: $validated['reversal_date'] ?? null,
            reason: $validated['reason']
        );

        return response()->json([
            'message' => 'Jurnal berhasil dibalik (reversed).',
            'data' => $reversal,
        ]);
    }

    /**
     * Blocks direct manual journal lines targeting isolated subledger control accounts:
     * - 1210 (Piutang Madrasah -> Receivable Subledger)
     * - 21xx / fund-bound accounts (Dana Terikat -> Fund Subledger, AD-F05)
     * - 2200 (Titipan / Unapplied Cash -> Payment Receipt & Credit Balance workflow)
     * - 2300 (Utang Honor & Gaji Staff -> Payroll workflow)
     *
     * Automated and canonical domain postings via JournalPostingService are unaffected.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function assertNoDirectControlAccountPosting(int $organizationId, array $lines): void
    {
        $lineAccountIds = array_values(array_unique(array_map(
            fn (array $line) => (int) $line['account_id'],
            $lines
        )));

        if (empty($lineAccountIds)) {
            return;
        }

        $fundBoundAccountIds = Fund::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereNotNull('account_id')
            ->pluck('account_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $accounts = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $lineAccountIds)
            ->get();

        foreach ($accounts as $account) {
            $code = trim((string) $account->code);

            $isProtectedFundControl = in_array((int) $account->id, $fundBoundAccountIds, true)
                || ($account->is_postable && str_starts_with($code, '21') && $code !== '2200');

            if ($isProtectedFundControl) {
                throw new DirectFundControlAccountPostingException(
                    accountId: (int) $account->id,
                    accountCode: $code
                );
            }

            if ($code === '1210') {
                throw new DirectControlAccountPostingException(
                    accountId: (int) $account->id,
                    accountCode: $code,
                    requiredModule: 'receivable_subledger',
                    message: "Posting jurnal manual langsung ke akun kontrol '1210' (Piutang Madrasah) diblokir. Gunakan modul Tagihan & Piutang (Receivable Subledger) agar GL dan Subledger Piutang tetap sinkron."
                );
            }

            if ($code === '2200') {
                throw new DirectControlAccountPostingException(
                    accountId: (int) $account->id,
                    accountCode: $code,
                    requiredModule: 'unapplied_cash_credit_balance',
                    message: "Posting jurnal manual langsung ke akun kontrol '2200' (Titipan / Unapplied Cash) diblokir. Gunakan modul Penerimaan Pembayaran & Saldo Kredit (Unapplied Cash / Credit Balance) agar GL dan Subledger Titipan tetap sinkron."
                );
            }

            if ($code === '2300') {
                throw new InvalidPayrollWorkflowException(
                    "Akun kontrol '2300' (Utang Honor & Gaji Staff) terisolasi dan hanya boleh dimutasi melalui Modul Absensi & Honor Staff."
                );
            }
        }
    }
}
