<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * #4 General Ledger Report Service (Buku Besar — Phase 11 P11.2).
 *
 * Computes opening balance, chronological movements with line-by-line BCMath running balance,
 * and closing balance per COA account strictly over POSTED/REVERSED journal entries.
 */
class GeneralLedgerReportService
{
    public function __construct(
        protected GlReportQueryHelper $queryHelper
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function generate(ReportFilterDTO $filter, ?User $actor = null): array
    {
        $this->queryHelper->assertTenantAndActor($filter->organizationId, $actor);

        $orgId = $filter->organizationId;
        $dateFrom = $filter->dateFrom;
        $dateTo = $filter->dateTo ?? $filter->asOfDate;

        $accounts = $this->queryHelper->getAccounts($orgId, postableOnly: true);
        if ($filter->accountId !== null) {
            $accounts = $accounts->where('id', $filter->accountId)->values();
        }

        $dimensionFilters = [
            'bank_account_id' => $filter->bankAccountId,
            'counterparty_id' => $filter->counterpartyId,
            'fund_id' => $filter->fundId,
            'program_id' => $filter->programId,
            'entry_type' => $filter->entryType,
        ];

        $openingTotals = $dateFrom !== null
            ? $this->queryHelper->aggregateBalancesAtBoundary(
                organizationId: $orgId,
                boundaryDate: $dateFrom,
                strictlyBefore: true,
                accountId: $filter->accountId,
                dimensionFilters: $dimensionFilters
            )
            : [];

        $linesQuery = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $orgId)
            ->where('journal_lines.organization_id', $orgId)
            ->whereIn('journal_entries.status', $this->queryHelper->postedStatuses())
            ->where('journal_entries.entry_date', '<=', $dateTo);

        if ($dateFrom !== null) {
            $linesQuery->where('journal_entries.entry_date', '>=', $dateFrom);
        }
        if ($filter->accountId !== null) {
            $linesQuery->where('journal_lines.account_id', $filter->accountId);
        }
        if ($filter->bankAccountId !== null) {
            $linesQuery->where('journal_lines.bank_account_id', $filter->bankAccountId);
        }
        if ($filter->counterpartyId !== null) {
            $linesQuery->where('journal_lines.counterparty_id', $filter->counterpartyId);
        }
        if ($filter->fundId !== null) {
            $linesQuery->where('journal_lines.fund_id', $filter->fundId);
        }
        if ($filter->programId !== null) {
            $linesQuery->where('journal_lines.program_id', $filter->programId);
        }
        if ($filter->entryType !== null) {
            $linesQuery->where('journal_entries.entry_type', $filter->entryType);
        }

        $rawLines = $linesQuery
            ->select(
                'journal_lines.id',
                'journal_lines.journal_entry_id',
                'journal_lines.line_number',
                'journal_lines.account_id',
                'journal_lines.debit',
                'journal_lines.credit',
                'journal_lines.description as line_description',
                'journal_lines.bank_account_id',
                'journal_lines.counterparty_id',
                'journal_lines.fund_id',
                'journal_lines.program_id',
                'journal_entries.entry_number',
                'journal_entries.entry_date',
                'journal_entries.entry_type',
                'journal_entries.reference',
                'journal_entries.description as entry_description',
                'journal_entries.status as entry_status',
                'journal_entries.business_transaction_id'
            )
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_lines.journal_entry_id')
            ->orderBy('journal_lines.line_number')
            ->orderBy('journal_lines.id')
            ->get()
            ->groupBy('account_id');

        $ledgerAccounts = [];
        $grandPeriodDebit = '0.00';
        $grandPeriodCredit = '0.00';
        $totalMovements = 0;

        /** @var Account $account */
        foreach ($accounts as $account) {
            $accId = (int) $account->id;
            $openRaw = $openingTotals[$accId] ?? ['debit' => '0.00', 'credit' => '0.00'];
            $openingBalance = $this->queryHelper->computeNormalSignedBalance(
                $account->normal_balance,
                $openRaw['debit'],
                $openRaw['credit']
            );

            $accountLines = $rawLines->get($accId, collect());

            if (
                ! $filter->includeZeroBalance
                && $filter->accountId === null
                && bccomp($openingBalance, '0.00', 2) === 0
                && $accountLines->isEmpty()
            ) {
                continue;
            }

            $running = $openingBalance;
            $periodDebit = '0.00';
            $periodCredit = '0.00';
            $movements = [];

            foreach ($accountLines as $row) {
                $dr = Money::of($row->debit)->getAmount();
                $cr = Money::of($row->credit)->getAmount();

                $periodDebit = bcadd($periodDebit, $dr, 2);
                $periodCredit = bcadd($periodCredit, $cr, 2);

                $delta = $account->normal_balance === Account::BALANCE_CREDIT
                    ? bcsub($cr, $dr, 2)
                    : bcsub($dr, $cr, 2);
                $running = bcadd($running, $delta, 2);
                $totalMovements++;

                $movements[] = [
                    'journal_line_id' => (int) $row->id,
                    'journal_entry_id' => (int) $row->journal_entry_id,
                    'entry_number' => $row->entry_number,
                    'entry_date' => $row->entry_date,
                    'entry_type' => $row->entry_type,
                    'entry_status' => $row->entry_status,
                    'reference' => $row->reference,
                    'description' => $row->line_description ?: $row->entry_description,
                    'debit' => $dr,
                    'credit' => $cr,
                    'running_balance' => $running,
                    'bank_account_id' => $row->bank_account_id !== null ? (int) $row->bank_account_id : null,
                    'counterparty_id' => $row->counterparty_id !== null ? (int) $row->counterparty_id : null,
                    'fund_id' => $row->fund_id !== null ? (int) $row->fund_id : null,
                    'program_id' => $row->program_id !== null ? (int) $row->program_id : null,
                    'business_transaction_id' => $row->business_transaction_id !== null ? (int) $row->business_transaction_id : null,
                ];
            }

            $grandPeriodDebit = bcadd($grandPeriodDebit, $periodDebit, 2);
            $grandPeriodCredit = bcadd($grandPeriodCredit, $periodCredit, 2);

            $ledgerAccounts[] = [
                'account_id' => $accId,
                'account_code' => $account->code,
                'account_name' => $account->name,
                'account_type' => $account->account_type,
                'normal_balance' => $account->normal_balance,
                'opening_balance' => $openingBalance,
                'period_debit' => $periodDebit,
                'period_credit' => $periodCredit,
                'closing_balance' => $running,
                'movement_count' => count($movements),
                'movements' => $movements,
            ];
        }

        return [
            'report_type' => 'general-ledger',
            'filters' => $filter->toArray(),
            'summary' => [
                'account_count' => count($ledgerAccounts),
                'movement_count' => $totalMovements,
                'total_period_debit' => $grandPeriodDebit,
                'total_period_credit' => $grandPeriodCredit,
                'is_balanced' => bccomp($grandPeriodDebit, $grandPeriodCredit, 2) === 0,
            ],
            'accounts' => $ledgerAccounts,
        ];
    }
}
