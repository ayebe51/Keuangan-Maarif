<?php

namespace App\Domain\Reconciliation\DTOs;

readonly class ReconciliationBalanceSummaryDTO
{
    public function __construct(
        public int $organizationId,
        public int $bankAccountId,
        public int $coaAccountId,
        public string $coaAccountCode,
        public string $coaAccountName,
        public string $periodStart,
        public string $periodEnd,
        public string $statementOpeningBalance,
        public string $statementTotalDebits,
        public string $statementTotalCredits,
        public string $statementEndingBalance,
        public string $statementComputedEndingBalance,
        public ?string $statementEndingWarning,
        public string $ledgerOpeningBalance,
        public string $ledgerTotalDebits,
        public string $ledgerTotalCredits,
        public string $ledgerEndingBalance,
        public string $rawDifference,
        public string $matchedBankTotal,
        public string $matchedLedgerTotal,
        public string $bankSideAdjustmentTotal,
        public string $bookSideAdjustmentTotal,
        public string $reconcilingItemsNet,
        public string $adjustedBankBalance,
        public string $adjustedBookBalance,
        public string $unexplainedDifference,
        public int $bankRowCount,
        public int $ledgerLineCount,
        public int $pendingExceptionsCount
    ) {}

    public function isBalanced(): bool
    {
        return bccomp($this->unexplainedDifference, '0.00', 2) === 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'organization_id' => $this->organizationId,
            'bank_account_id' => $this->bankAccountId,
            'coa_account_id' => $this->coaAccountId,
            'coa_account_code' => $this->coaAccountCode,
            'coa_account_name' => $this->coaAccountName,
            'period_start' => $this->periodStart,
            'period_end' => $this->periodEnd,
            'statement_opening_balance' => $this->statementOpeningBalance,
            'statement_total_debits' => $this->statementTotalDebits,
            'statement_total_credits' => $this->statementTotalCredits,
            'statement_ending_balance' => $this->statementEndingBalance,
            'statement_computed_ending_balance' => $this->statementComputedEndingBalance,
            'statement_ending_warning' => $this->statementEndingWarning,
            'ledger_opening_balance' => $this->ledgerOpeningBalance,
            'ledger_total_debits' => $this->ledgerTotalDebits,
            'ledger_total_credits' => $this->ledgerTotalCredits,
            'ledger_ending_balance' => $this->ledgerEndingBalance,
            'raw_difference' => $this->rawDifference,
            'matched_bank_total' => $this->matchedBankTotal,
            'matched_ledger_total' => $this->matchedLedgerTotal,
            'bank_side_adjustment_total' => $this->bankSideAdjustmentTotal,
            'book_side_adjustment_total' => $this->bookSideAdjustmentTotal,
            'reconciling_items_net' => $this->reconcilingItemsNet,
            'adjusted_bank_balance' => $this->adjustedBankBalance,
            'adjusted_book_balance' => $this->adjustedBookBalance,
            'unexplained_difference' => $this->unexplainedDifference,
            'is_balanced' => $this->isBalanced(),
            'bank_row_count' => $this->bankRowCount,
            'ledger_line_count' => $this->ledgerLineCount,
            'pending_exceptions_count' => $this->pendingExceptionsCount,
        ];
    }
}
