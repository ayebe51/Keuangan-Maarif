<?php

namespace App\Domain\Fund\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Read-only Fund Subledger-to-GL Reconciliation Engine (Subphase P9.7).
 *
 * Verifies exact mathematical tie-out (Rp 0.00 variance) between:
 * 1. General Ledger Control Accounts (21xx / funds.account_id)
 * 2. Append-only immutable Fund Subledger (fund_ledger_entries)
 * 3. Cached allocation balances (fund_allocations) when evaluating current state
 * 4. Unattributed GL lines touching Fund control accounts without Fund Subledger entries
 *
 * Strictly read-only: NEVER mutates balances automatically; reports discrepancies as structured exceptions.
 * Uses pure BCMath with ZERO floating-point casts.
 */
class FundGlReconciliationService
{
    /**
     * Executes full Fund Subledger-to-GL reconciliation for an organization, optionally as of a historical date.
     *
     * @return array<string, mixed>
     */
    public function reconcile(
        int $organizationId,
        ?string $asOfDate = null,
        ?User $actor = null,
        bool $writeAudit = true
    ): array {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk rekonsiliasi Fund Subledger organisasi #{$organizationId}."
            );
        }

        $exceptions = [];

        // 1. Identify all Fund Master records and all Fund Control Accounts (21xx + explicit funds.account_id)
        $funds = Fund::withoutGlobalScopes()
            ->with(['account'])
            ->where('organization_id', $organizationId)
            ->orderBy('code')
            ->get();

        $fundControlAccountIds = $funds
            ->pluck('account_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $prefix21AccountIds = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_postable', true)
            ->where('code', 'LIKE', '21%')
            ->where('code', '!=', '2200')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $allControlAccountIds = array_values(array_unique(array_merge($fundControlAccountIds, $prefix21AccountIds)));

        $controlAccounts = empty($allControlAccountIds)
            ? collect()
            : Account::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $allControlAccountIds)
                ->orderBy('code')
                ->get();

        // Map fund_id -> account_id
        $fundToAccountMap = [];
        foreach ($funds as $fund) {
            if ($fund->account_id !== null) {
                $fundToAccountMap[(int) $fund->id] = (int) $fund->account_id;
            }
        }

        // 2. Reconstruct Fund Subledger from append-only fund_ledger_entries up to $asOfDate
        $fleQuery = FundLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId);

        if ($asOfDate !== null) {
            $fleQuery->where('entry_date', '<=', $asOfDate);
        }

        $subledgerByFund = [];
        $committedByFund = [];
        $subledgerByAccount = [];
        $subledgerJournalEntryIds = [];

        foreach ($fleQuery->cursor() as $entry) {
            $fundId = (int) $entry->fund_id;
            $credit = (string) $entry->credit_amount;
            $debit = (string) $entry->debit_amount;
            $netDelta = bcsub($credit, $debit, 2);
            $commitDelta = (string) $entry->commitment_delta;

            $subledgerByFund[$fundId] = bcadd($subledgerByFund[$fundId] ?? '0.00', $netDelta, 2);
            $committedByFund[$fundId] = bcadd($committedByFund[$fundId] ?? '0.00', $commitDelta, 2);

            if ($entry->journal_entry_id !== null) {
                $subledgerJournalEntryIds[(int) $entry->journal_entry_id] = true;
            }

            if (isset($fundToAccountMap[$fundId])) {
                $accId = $fundToAccountMap[$fundId];
                $subledgerByAccount[$accId] = bcadd($subledgerByAccount[$accId] ?? '0.00', $netDelta, 2);
            }
        }

        // 3. Reconcile per GL Control Account (GL 21xx vs Fund Subledger)
        $byControlAccount = [];
        $totalGlControlBalance = '0.00';
        $totalFundSubledgerBalance = '0.00';

        foreach ($controlAccounts as $account) {
            $accId = (int) $account->id;
            $glBalance = $this->computeGlCreditBalance($organizationId, $accId, $asOfDate);
            $subBalance = $subledgerByAccount[$accId] ?? '0.00';
            $variance = bcsub($glBalance, $subBalance, 2);
            $isBalanced = bccomp($variance, '0.00', 2) === 0;

            $totalGlControlBalance = bcadd($totalGlControlBalance, $glBalance, 2);
            $totalFundSubledgerBalance = bcadd($totalFundSubledgerBalance, $subBalance, 2);

            $byControlAccount[] = [
                'account_id' => $accId,
                'account_code' => $account->code,
                'account_name' => $account->name,
                'gl_balance' => $glBalance,
                'subledger_balance' => $subBalance,
                'variance' => $variance,
                'is_balanced' => $isBalanced,
            ];

            if (! $isBalanced) {
                $exceptions[] = [
                    'code' => 'FUND_SUBLEDGER_GL_VARIANCE',
                    'account_id' => $accId,
                    'account_code' => $account->code,
                    'account_name' => $account->name,
                    'gl_balance' => $glBalance,
                    'subledger_balance' => $subBalance,
                    'variance' => $variance,
                ];
            }
        }

        // 4. Per-Fund Breakdown & Cached Allocation Consistency Check (current state when asOfDate === null)
        $cachedGlByFund = [];
        $cachedCommittedByFund = [];
        $totalCachedAllocationBalance = '0.00';

        if ($asOfDate === null) {
            $allocations = FundAllocation::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereIn('status', [FundAllocation::STATUS_ACTIVE, FundAllocation::STATUS_COMPLETED])
                ->get();

            foreach ($allocations as $alloc) {
                $fid = (int) $alloc->fund_id;
                $allocGl = bcadd(
                    bcsub((string) $alloc->allocated_amount, (string) $alloc->disbursed_amount, 2),
                    (string) $alloc->returned_amount,
                    2
                );
                $cachedGlByFund[$fid] = bcadd($cachedGlByFund[$fid] ?? '0.00', $allocGl, 2);
                $cachedCommittedByFund[$fid] = bcadd($cachedCommittedByFund[$fid] ?? '0.00', (string) $alloc->committed_amount, 2);
                $totalCachedAllocationBalance = bcadd($totalCachedAllocationBalance, $allocGl, 2);
            }
        } else {
            $totalCachedAllocationBalance = $totalFundSubledgerBalance;
        }

        $byFund = [];
        foreach ($funds as $fund) {
            $fid = (int) $fund->id;
            $subGl = $subledgerByFund[$fid] ?? '0.00';
            $subCommitted = $committedByFund[$fid] ?? '0.00';
            $subAvailable = bcsub($subGl, $subCommitted, 2);
            $cachedGl = $asOfDate === null ? ($cachedGlByFund[$fid] ?? '0.00') : $subGl;
            $cachedCommitted = $asOfDate === null ? ($cachedCommittedByFund[$fid] ?? '0.00') : $subCommitted;

            if ($asOfDate === null) {
                if (bccomp($cachedGl, $subGl, 2) !== 0) {
                    $exceptions[] = [
                        'code' => 'FUND_ALLOCATION_CACHE_MISMATCH',
                        'fund_id' => $fid,
                        'fund_code' => $fund->code,
                        'cached_gl_balance' => $cachedGl,
                        'subledger_gl_balance' => $subGl,
                        'variance' => bcsub($cachedGl, $subGl, 2),
                    ];
                }

                if (bccomp($cachedCommitted, $subCommitted, 2) !== 0) {
                    $exceptions[] = [
                        'code' => 'FUND_COMMITMENT_CACHE_MISMATCH',
                        'fund_id' => $fid,
                        'fund_code' => $fund->code,
                        'cached_committed_balance' => $cachedCommitted,
                        'subledger_committed_balance' => $subCommitted,
                        'variance' => bcsub($cachedCommitted, $subCommitted, 2),
                    ];
                }
            }

            $byFund[] = [
                'fund_id' => $fid,
                'fund_code' => $fund->code,
                'fund_name' => $fund->name,
                'control_account_id' => $fund->account_id ? (int) $fund->account_id : null,
                'control_account_code' => $fund->account?->code,
                'subledger_gl_balance' => $subGl,
                'subledger_committed_balance' => $subCommitted,
                'subledger_available_balance' => $subAvailable,
                'cached_gl_balance' => $cachedGl,
                'is_cache_consistent' => bccomp($cachedGl, $subGl, 2) === 0 && bccomp($cachedCommitted, $subCommitted, 2) === 0,
            ];
        }

        // 5. Detect Unattributed GL Postings hitting Fund Control Accounts without Fund Subledger linkage (RSK-F16)
        if (! empty($allControlAccountIds)) {
            $glLinesQuery = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
                ->where('journal_entries.organization_id', $organizationId)
                ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
                ->whereIn('journal_lines.account_id', $allControlAccountIds)
                ->select(
                    'journal_entries.id as journal_entry_id',
                    'journal_entries.entry_number',
                    'journal_entries.entry_date',
                    'journal_lines.account_id',
                    'accounts.code as account_code',
                    'journal_lines.fund_id',
                    'journal_lines.debit',
                    'journal_lines.credit'
                )
                ->orderBy('journal_entries.entry_date')
                ->orderBy('journal_entries.id');

            if ($asOfDate !== null) {
                $glLinesQuery->where('journal_entries.entry_date', '<=', $asOfDate);
            }

            foreach ($glLinesQuery->get() as $line) {
                $jeId = (int) $line->journal_entry_id;
                $isMissingSubledger = ! isset($subledgerJournalEntryIds[$jeId]);
                $isMissingFundId = $line->fund_id === null;

                if ($isMissingSubledger || $isMissingFundId) {
                    $exceptions[] = [
                        'code' => 'UNATTRIBUTED_FUND_GL_POSTING',
                        'journal_entry_id' => $jeId,
                        'entry_number' => $line->entry_number,
                        'entry_date' => $line->entry_date,
                        'account_id' => (int) $line->account_id,
                        'account_code' => $line->account_code,
                        'fund_id' => $line->fund_id !== null ? (int) $line->fund_id : null,
                        'debit' => bcadd((string) $line->debit, '0.00', 2),
                        'credit' => bcadd((string) $line->credit, '0.00', 2),
                        'reason' => $isMissingFundId
                            ? 'Baris jurnal GL akun pengendali dana tidak memiliki fund_id.'
                            : 'Jurnal GL akun pengendali dana tidak memiliki entri padanan pada fund_ledger_entries.',
                    ];
                }
            }
        }

        $totalDiscrepancy = bcsub($totalGlControlBalance, $totalFundSubledgerBalance, 2);
        $isBalanced = bccomp($totalDiscrepancy, '0.00', 2) === 0 && empty($exceptions);

        $report = [
            'organization_id' => $organizationId,
            'as_of_date' => $asOfDate ?? now()->format('Y-m-d'),
            'reconciliation_status' => $isBalanced ? 'BALANCED' : 'DISCREPANCY_DETECTED',
            'summary' => [
                'total_gl_control_balance' => $totalGlControlBalance,
                'total_fund_subledger_balance' => $totalFundSubledgerBalance,
                'total_cached_allocation_balance' => $totalCachedAllocationBalance,
                'total_discrepancy' => $totalDiscrepancy,
                'is_balanced' => $isBalanced,
            ],
            'by_control_account' => $byControlAccount,
            'by_fund' => $byFund,
            'exceptions' => $exceptions,
            'verified_at' => now()->toIso8601String(),
        ];

        if ($writeAudit && $actor !== null) {
            AuditService::log(
                action: 'FUND_GL_RECONCILIATION_EXECUTED',
                modelType: Fund::class,
                modelId: 0,
                newValues: [
                    'as_of_date' => $report['as_of_date'],
                    'reconciliation_status' => $report['reconciliation_status'],
                    'total_gl_control_balance' => $totalGlControlBalance,
                    'total_fund_subledger_balance' => $totalFundSubledgerBalance,
                    'total_discrepancy' => $totalDiscrepancy,
                    'exceptions_count' => count($exceptions),
                ],
                notes: "Rekonsiliasi Fund Subledger vs GL 21xx per {$report['as_of_date']}: {$report['reconciliation_status']} (selisih Rp {$totalDiscrepancy}).",
                userId: $actor->id,
                organizationId: $organizationId
            );
        }

        return $report;
    }

    /**
     * Computes exact credit-normal GL balance (SUM(credit) - SUM(debit)) for an account up to $asOfDate.
     * Includes both 'posted' and 'reversed' journals because reversals are separate posted entries.
     */
    private function computeGlCreditBalance(int $organizationId, int $accountId, ?string $asOfDate): string
    {
        $query = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $organizationId)
            ->where('journal_lines.account_id', $accountId)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->select('journal_lines.debit', 'journal_lines.credit');

        if ($asOfDate !== null) {
            $query->where('journal_entries.entry_date', '<=', $asOfDate);
        }

        $totalDebit = '0.00';
        $totalCredit = '0.00';
        foreach ($query->get() as $row) {
            $totalDebit = bcadd($totalDebit, (string) $row->debit, 2);
            $totalCredit = bcadd($totalCredit, (string) $row->credit, 2);
        }

        return bcsub($totalCredit, $totalDebit, 2);
    }
}
