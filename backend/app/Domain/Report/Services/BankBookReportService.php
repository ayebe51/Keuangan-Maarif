<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * #2 Bank Book Report Service (Buku Bank — Phase 11 P11.4).
 *
 * Combines GL cash/bank running balance (posted/reversed entries on the resolved Bank COA)
 * with Bank Statement mutation reconciliation status & latest reconciliation session summary.
 */
class BankBookReportService
{
    public function __construct(
        protected GlReportQueryHelper $queryHelper,
        protected AccountMappingResolver $accountResolver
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

        $banksQuery = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->orderBy('id');

        if ($filter->bankAccountId !== null) {
            $banksQuery->where('id', $filter->bankAccountId);
        } else {
            $banksQuery->where('is_active', true);
        }

        $bankAccounts = $banksQuery->get();

        $books = [];
        $grandOpening = '0.00';
        $grandInflow = '0.00';
        $grandOutflow = '0.00';
        $grandClosing = '0.00';

        foreach ($bankAccounts as $bank) {
            $coa = $this->accountResolver->resolveBankAccount($bank, $orgId);

            // 1. GL Opening Balance strictly before dateFrom
            $openingBalance = '0.00';
            if ($dateFrom !== null) {
                $openLines = DB::table('journal_lines')
                    ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                    ->where('journal_entries.organization_id', $orgId)
                    ->where('journal_lines.organization_id', $orgId)
                    ->whereIn('journal_entries.status', $this->queryHelper->postedStatuses())
                    ->where('journal_lines.account_id', $coa->id)
                    ->where('journal_entries.entry_date', '<', $dateFrom)
                    ->where(function ($q) use ($bank) {
                        $q->whereNull('journal_lines.bank_account_id')
                            ->orWhere('journal_lines.bank_account_id', $bank->id);
                    })
                    ->select('journal_lines.debit', 'journal_lines.credit')
                    ->get();

                foreach ($openLines as $ol) {
                    $delta = bcsub(Money::of($ol->debit)->getAmount(), Money::of($ol->credit)->getAmount(), 2);
                    $openingBalance = bcadd($openingBalance, $delta, 2);
                }
            }

            // 2. Chronological GL Movements within [dateFrom, dateTo]
            $glLines = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_entries.organization_id', $orgId)
                ->where('journal_lines.organization_id', $orgId)
                ->whereIn('journal_entries.status', $this->queryHelper->postedStatuses())
                ->where('journal_lines.account_id', $coa->id)
                ->where('journal_entries.entry_date', '<=', $dateTo)
                ->when($dateFrom !== null, fn ($q) => $q->where('journal_entries.entry_date', '>=', $dateFrom))
                ->where(function ($q) use ($bank) {
                    $q->whereNull('journal_lines.bank_account_id')
                        ->orWhere('journal_lines.bank_account_id', $bank->id);
                })
                ->select(
                    'journal_lines.id',
                    'journal_lines.journal_entry_id',
                    'journal_lines.debit',
                    'journal_lines.credit',
                    'journal_lines.description as line_description',
                    'journal_entries.entry_number',
                    'journal_entries.entry_date',
                    'journal_entries.entry_type',
                    'journal_entries.reference',
                    'journal_entries.description as entry_description',
                    'journal_entries.business_transaction_id'
                )
                ->orderBy('journal_entries.entry_date')
                ->orderBy('journal_lines.journal_entry_id')
                ->orderBy('journal_lines.line_number')
                ->orderBy('journal_lines.id')
                ->get();

            $running = $openingBalance;
            $periodIn = '0.00';
            $periodOut = '0.00';
            $movements = [];

            foreach ($glLines as $row) {
                $dr = Money::of($row->debit)->getAmount();
                $cr = Money::of($row->credit)->getAmount();
                $isIn = bccomp($dr, '0.00', 2) > 0;
                $direction = $isIn ? 'IN' : 'OUT';

                $periodIn = bcadd($periodIn, $dr, 2);
                $periodOut = bcadd($periodOut, $cr, 2);
                $running = bcadd($running, bcsub($dr, $cr, 2), 2);

                if ($filter->direction !== null && $filter->direction !== $direction) {
                    continue;
                }

                $movements[] = [
                    'journal_line_id' => (int) $row->id,
                    'journal_entry_id' => (int) $row->journal_entry_id,
                    'entry_number' => $row->entry_number,
                    'entry_date' => $row->entry_date,
                    'entry_type' => $row->entry_type,
                    'direction' => $direction,
                    'reference' => $row->reference,
                    'description' => $row->line_description ?: $row->entry_description,
                    'debit_in' => $dr,
                    'credit_out' => $cr,
                    'running_balance' => $running,
                    'business_transaction_id' => $row->business_transaction_id !== null ? (int) $row->business_transaction_id : null,
                ];
            }

            // 3. Bank Statement Mutation Summary for the same window
            $stmtRows = BankTransaction::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('bank_account_id', $bank->id)
                ->where('transaction_date', '<=', $dateTo)
                ->when($dateFrom !== null, fn ($q) => $q->where('transaction_date', '>=', $dateFrom))
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get();

            $stmtIn = '0.00';
            $stmtOut = '0.00';
            $stmtStatusCounts = [
                BankReconciliationStatus::UNRECONCILED->value => 0,
                BankReconciliationStatus::SUGGESTED->value => 0,
                BankReconciliationStatus::MATCHED->value => 0,
                BankReconciliationStatus::RECONCILED->value => 0,
                BankReconciliationStatus::EXCLUDED->value => 0,
            ];

            foreach ($stmtRows as $btx) {
                $statusVal = $btx->reconciliation_status instanceof \BackedEnum
                    ? $btx->reconciliation_status->value
                    : (string) ($btx->reconciliation_status ?? BankReconciliationStatus::UNRECONCILED->value);
                $stmtStatusCounts[$statusVal] = ($stmtStatusCounts[$statusVal] ?? 0) + 1;

                if ($statusVal === BankReconciliationStatus::EXCLUDED->value) {
                    continue;
                }

                $amt = Money::of($btx->amount)->getAmount();
                if ($btx->isCashIn()) {
                    $stmtIn = bcadd($stmtIn, $amt, 2);
                } else {
                    $stmtOut = bcadd($stmtOut, $amt, 2);
                }
            }

            $latestRecon = Reconciliation::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('bank_account_id', $bank->id)
                ->when($filter->fiscalPeriodId !== null, fn ($q) => $q->where('fiscal_period_id', $filter->fiscalPeriodId))
                ->where('status', '!=', Reconciliation::STATUS_CANCELLED)
                ->orderByDesc('reconciliation_date')
                ->orderByDesc('id')
                ->first();

            $grandOpening = bcadd($grandOpening, $openingBalance, 2);
            $grandInflow = bcadd($grandInflow, $periodIn, 2);
            $grandOutflow = bcadd($grandOutflow, $periodOut, 2);
            $grandClosing = bcadd($grandClosing, $running, 2);

            $books[] = [
                'bank_account' => [
                    'id' => $bank->id,
                    'bank_name' => $bank->bank_name,
                    'account_number' => $bank->account_number,
                    'account_name' => $bank->account_name,
                    'type' => $bank->type,
                    'coa_account_id' => $coa->id,
                    'coa_code' => $coa->code,
                    'coa_name' => $coa->name,
                ],
                'gl_summary' => [
                    'opening_balance' => $openingBalance,
                    'total_debit_in' => $periodIn,
                    'total_credit_out' => $periodOut,
                    'closing_balance' => $running,
                    'movement_count' => count($movements),
                ],
                'statement_summary' => [
                    'row_count' => $stmtRows->count(),
                    'total_in' => $stmtIn,
                    'total_out' => $stmtOut,
                    'reconciliation_status_counts' => $stmtStatusCounts,
                    'latest_reconciliation' => $latestRecon ? [
                        'id' => $latestRecon->id,
                        'reconciliation_number' => $latestRecon->reconciliation_number,
                        'status' => $latestRecon->status,
                        'unexplained_difference' => Money::of($latestRecon->unexplained_difference)->getAmount(),
                    ] : null,
                ],
                'movements' => $movements,
            ];
        }

        return [
            'report_type' => 'bank-book',
            'filters' => $filter->toArray(),
            'summary' => [
                'bank_account_count' => count($books),
                'total_opening_balance' => $grandOpening,
                'total_debit_in' => $grandInflow,
                'total_credit_out' => $grandOutflow,
                'total_closing_balance' => $grandClosing,
            ],
            'bank_books' => $books,
        ];
    }
}
