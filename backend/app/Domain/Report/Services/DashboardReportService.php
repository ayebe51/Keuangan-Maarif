<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Receivable\Enums\AgingBucket;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * #1 Executive Financial Dashboard Service (Dashboard Eksekutif Keuangan — Phase 11 P11.5).
 *
 * Composes canonical read-only KPIs directly from BalanceSheetReportService, RealCashBreakdownReportService,
 * ReceivableSummaryReportService, BankReconciliationSummaryService, and GlReportQueryHelper.
 * Zero parallel ledger engines, strict R14/L3 out-of-scope isolation, pure BCMath with ZERO floating-point casts.
 */
class DashboardReportService
{
    public function __construct(
        protected GlReportQueryHelper $queryHelper,
        protected BalanceSheetReportService $balanceSheetService,
        protected RealCashBreakdownReportService $realCashService,
        protected ReceivableSummaryReportService $receivableSummaryService,
        protected BankReconciliationSummaryService $bankReconciliationSummaryService
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function generate(ReportFilterDTO $filter, ?User $actor = null): array
    {
        $this->queryHelper->assertTenantAndActor($filter->organizationId, $actor);

        $orgId = $filter->organizationId;
        $asOfDate = $filter->asOfDate;

        // 1. Canonical Cross-Domain Reports (Zero Duplication)
        $balanceSheet = $this->balanceSheetService->generate($filter, $actor);
        $realCash = $this->realCashService->generate($filter, $actor);
        $receivables = $this->receivableSummaryService->generateSummary($filter, [], $actor);
        $reconciliations = $this->bankReconciliationSummaryService->generate($filter, [], $actor);

        // 2. Period-Specific Income Statement Activity (when dateFrom or fiscalPeriodId is provided)
        $periodIncomeStatement = $this->computeIncomeStatementActivity(
            organizationId: $orgId,
            dateFrom: $filter->dateFrom,
            dateTo: $filter->dateTo ?? $asOfDate,
            filter: $filter
        );

        // 3. Operational Queue & Compliance Counts (Strictly read-only; Draft journals never touch financial KPIs)
        $unreconciledBankTxCount = BankTransaction::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('transaction_date', '<=', $asOfDate)
            ->when($filter->bankAccountId !== null, fn ($q) => $q->where('bank_account_id', $filter->bankAccountId))
            ->where('reconciliation_status', '!=', BankReconciliationStatus::RECONCILED->value)
            ->count();

        $unclassifiedBankTxCount = BankTransaction::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('transaction_date', '<=', $asOfDate)
            ->when($filter->bankAccountId !== null, fn ($q) => $q->where('bank_account_id', $filter->bankAccountId))
            ->where('classification_status', ClassificationStatus::UNCLASSIFIED->value)
            ->count();

        $draftJournalCount = JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('entry_date', '<=', $asOfDate)
            ->where('status', JournalEntry::STATUS_DRAFT)
            ->count();

        $pendingFundAllocationsCount = FundAllocation::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('allocation_date', '<=', $asOfDate)
            ->where('status', FundAllocation::STATUS_PENDING_APPROVAL)
            ->count();

        // 4. Recent Posted/Reversed Journal Entries (Batched, N+1 free)
        $recentEntries = JournalEntry::withoutGlobalScopes()
            ->with(['lines:id,journal_entry_id,debit,credit'])
            ->where('organization_id', $orgId)
            ->whereIn('status', $this->queryHelper->postedStatuses())
            ->where('entry_date', '<=', $asOfDate)
            ->when($filter->dateFrom !== null, fn ($q) => $q->where('entry_date', '>=', $filter->dateFrom))
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(function (JournalEntry $entry): array {
                $totalDebit = '0.00';
                foreach ($entry->lines as $line) {
                    $totalDebit = bcadd($totalDebit, Money::of($line->debit)->getAmount(), 2);
                }

                return [
                    'id' => $entry->id,
                    'entry_number' => $entry->entry_number,
                    'entry_date' => $entry->entry_date?->format('Y-m-d'),
                    'entry_type' => $entry->entry_type,
                    'status' => $entry->status,
                    'description' => $entry->description,
                    'total_amount' => $totalDebit,
                ];
            })
            ->values()
            ->all();

        $realCashSummary = $realCash['summary'] ?? [];
        $bsSummary = $balanceSheet['summary'] ?? [];
        $bsEquity = $balanceSheet['equity'] ?? [];
        $arSummary = $receivables['summary'] ?? [];
        $reconSummary = $reconciliations['summary'] ?? [];

        $isBalanced = (bool) ($bsSummary['is_balanced'] ?? false);
        $isCashTied = (bool) ($realCashSummary['is_tied_to_gl'] ?? false);
        $arReconStatus = (string) ($receivables['reconciliation_status'] ?? 'UNKNOWN');
        $fundReconStatus = (string) ($realCashSummary['fund_subledger_gl_status'] ?? 'UNKNOWN');

        $totalReceivablesOriginal = '0.00';
        $totalReceivablesPaid = '0.00';
        foreach ($receivables['invoices'] ?? [] as $inv) {
            $totalReceivablesOriginal = bcadd($totalReceivablesOriginal, (string) ($inv['original_amount'] ?? '0.00'), 2);
            $totalReceivablesPaid = bcadd($totalReceivablesPaid, (string) ($inv['paid_amount'] ?? '0.00'), 2);
        }
        $totalArOutstanding = (string) ($arSummary['total_outstanding'] ?? '0.00');
        $notYetDueAr = (string) ($arSummary[AgingBucket::NOT_YET_DUE->value] ?? '0.00');
        $totalArOverdue = bcsub($totalArOutstanding, $notYetDueAr, 2);

        $isBankFiltered = (bool) ($realCashSummary['is_bank_filtered'] ?? ($filter->bankAccountId !== null));
        $unrestrictedCash = (string) ($realCashSummary['total_unrestricted_cash'] ?? '0.00');
        $cashAfterActivePrograms = (string) ($realCashSummary['cash_after_active_programs'] ?? '0.00');

        $liquidityStatus = match (true) {
            $isBankFiltered => 'BANK_FILTERED',
            bccomp($unrestrictedCash, '0.00', 2) > 0 => 'SURPLUS_AVAILABLE',
            bccomp($cashAfterActivePrograms, '0.00', 2) > 0 => 'COVERED_ACTIVE_ONLY',
            default => 'TIGHT_DEFICIT',
        };

        return [
            'report_type' => 'dashboard',
            'as_of_date' => $asOfDate,
            'filters' => $filter->toArray(),
            'cash_position' => [
                'is_bank_filtered' => $isBankFiltered,
                'total_cash_and_bank_gl' => $realCashSummary['total_cash_and_bank_gl'] ?? '0.00',
                'total_restricted_funds_21xx' => $realCashSummary['total_restricted_funds_21xx'] ?? '0.00',
                'active_program_restricted_funds_21xx' => $realCashSummary['active_program_restricted_funds_21xx'] ?? ($realCashSummary['total_restricted_funds_21xx'] ?? '0.00'),
                'historical_restricted_funds_21xx' => $realCashSummary['historical_restricted_funds_21xx'] ?? '0.00',
                'total_fund_committed' => $realCashSummary['total_fund_committed'] ?? '0.00',
                'total_fund_available' => $realCashSummary['total_fund_available'] ?? '0.00',
                'total_unapplied_cash_2200' => $realCashSummary['total_unapplied_cash_2200'] ?? '0.00',
                'total_unrestricted_cash' => $unrestrictedCash,
                'spendable_free_cash' => $realCashSummary['spendable_free_cash'] ?? (bccomp($unrestrictedCash, '0.00', 2) > 0 ? $unrestrictedCash : '0.00'),
                'cash_after_active_programs' => $cashAfterActivePrograms,
                'receivables_1210_backing_21xx' => $realCashSummary['receivables_1210_backing_21xx'] ?? null,
                'employee_advances_1220_kasbon' => $realCashSummary['employee_advances_1220_kasbon'] ?? null,
                'net_economic_liquidity_with_ar_and_bon' => $realCashSummary['net_economic_liquidity_with_ar_and_bon'] ?? null,
                'liquidity_status' => $liquidityStatus,
                'gl_tie_out_variance' => $realCashSummary['gl_tie_out_variance'] ?? '0.00',
                'is_tied_to_gl' => $isCashTied,
                'by_cash_account' => $realCash['by_cash_account'] ?? [],
            ],
            'financial_position' => [
                'total_assets' => $bsSummary['total_assets'] ?? '0.00',
                'total_liabilities' => $bsSummary['total_liabilities'] ?? '0.00',
                'total_equity' => $bsSummary['total_equity'] ?? '0.00',
                'cumulative_revenue' => $bsEquity['current_period_revenue'] ?? '0.00',
                'cumulative_expense' => $bsEquity['current_period_expense'] ?? '0.00',
                'cumulative_surplus_deficit' => $bsEquity['current_period_surplus_deficit'] ?? '0.00',
                'balance_sheet_variance' => $bsSummary['variance'] ?? '0.00',
                'is_balanced' => $isBalanced,
            ],
            'period_performance' => $periodIncomeStatement,
            'receivables_kpi' => [
                'total_receivables_count' => count($receivables['invoices'] ?? []),
                'outstanding_invoices_count' => (int) ($arSummary['invoice_count'] ?? 0),
                'total_original_amount' => $totalReceivablesOriginal,
                'total_paid_amount' => $totalReceivablesPaid,
                'total_outstanding_amount' => $totalArOutstanding,
                'total_overdue_amount' => $totalArOverdue,
                'reconciliation_status' => $arReconStatus,
            ],
            'reconciliation_kpi' => [
                'session_count' => (int) ($reconSummary['session_count'] ?? 0),
                'completed_count' => (int) ($reconSummary['completed_count'] ?? 0),
                'balanced_count' => (int) ($reconSummary['balanced_count'] ?? 0),
                'unreconciled_bank_transactions_count' => $unreconciledBankTxCount,
            ],
            'operational_queues' => [
                'unclassified_bank_transactions_count' => $unclassifiedBankTxCount,
                'unreconciled_bank_transactions_count' => $unreconciledBankTxCount,
                'draft_journal_entries_count' => $draftJournalCount,
                'pending_fund_allocations_count' => $pendingFundAllocationsCount,
            ],
            'integrity_status' => [
                'balance_sheet_balanced' => $isBalanced,
                'real_cash_tied_to_gl' => $isCashTied,
                'receivable_subledger_status' => $arReconStatus,
                'fund_subledger_status' => $fundReconStatus,
                'all_ledgers_healthy' => $isBalanced
                    && $isCashTied
                    && $arReconStatus === 'BALANCED'
                    && $fundReconStatus === 'BALANCED',
            ],
            'recent_posted_journals' => $recentEntries,
        ];
    }

    /**
     * @return array{date_from: string|null, date_to: string, period_revenue: string, period_expense: string, period_surplus_deficit: string}
     */
    private function computeIncomeStatementActivity(
        int $organizationId,
        ?string $dateFrom,
        string $dateTo,
        ReportFilterDTO $filter
    ): array {
        $activity = $this->queryHelper->aggregateAccountActivity(
            organizationId: $organizationId,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            dimensionFilters: [
                'bank_account_id' => $filter->bankAccountId,
                'counterparty_id' => $filter->counterpartyId,
                'fund_id' => $filter->fundId,
                'program_id' => $filter->programId,
            ]
        );

        $accounts = DB::table('accounts')
            ->where('organization_id', $organizationId)
            ->where('is_postable', true)
            ->whereIn('account_type', [Account::TYPE_REVENUE, Account::TYPE_EXPENSE])
            ->select('id', 'account_type')
            ->get();

        $periodRevenue = '0.00';
        $periodExpense = '0.00';

        foreach ($accounts as $account) {
            $raw = $activity[(int) $account->id] ?? null;
            if ($raw === null) {
                continue;
            }

            if ($account->account_type === Account::TYPE_REVENUE) {
                $rev = bcsub($raw['credit'], $raw['debit'], 2);
                $periodRevenue = bcadd($periodRevenue, $rev, 2);
            } elseif ($account->account_type === Account::TYPE_EXPENSE) {
                $exp = bcsub($raw['debit'], $raw['credit'], 2);
                $periodExpense = bcadd($periodExpense, $exp, 2);
            }
        }

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'period_revenue' => $periodRevenue,
            'period_expense' => $periodExpense,
            'period_surplus_deficit' => bcsub($periodRevenue, $periodExpense, 2),
        ];
    }
}
