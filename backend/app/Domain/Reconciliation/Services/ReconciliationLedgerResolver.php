<?php

namespace App\Domain\Reconciliation\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Reconciliation\DTOs\ReconciliationBalanceSummaryDTO;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\MatchLevel;
use App\Domain\Reconciliation\Enums\ReconciliationItemType;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Report\Services\GlReportQueryHelper;
use Illuminate\Support\Facades\DB;

/**
 * Pure BCMath Statement-to-Ledger Balance Calculator (Subphase P10.2).
 *
 * Enforces Rule R01 (Bank CREDIT = Cash-In <-> Journal DEBIT) & Rule R02 (Bank DEBIT = Cash-Out <-> Journal CREDIT),
 * resolves COA bank accounts via AccountMappingResolver (GAP-R03), and guarantees ZERO floating-point arithmetic.
 */
class ReconciliationLedgerResolver
{
    public function __construct(
        protected AccountMappingResolver $accountResolver
    ) {}

    /**
     * Resolves BankAccount and its linked canonical COA asset account for an organization.
     *
     * @return array{bank_account: BankAccount, coa_account: Account}
     */
    public function resolveBankAndCoaAccount(int $bankAccountId, int $organizationId): array
    {
        $bankAccount = BankAccount::withoutGlobalScopes()->findOrFail($bankAccountId);

        if ((int) $bankAccount->organization_id !== $organizationId) {
            throw new CrossTenantViolationException(
                "Rekening bank #{$bankAccountId} milik organisasi #{$bankAccount->organization_id}, ditolak untuk organisasi #{$organizationId}."
            );
        }

        $coaAccount = $this->accountResolver->resolveBankAccount($bankAccount, $organizationId);

        return [
            'bank_account' => $bankAccount,
            'coa_account' => $coaAccount,
        ];
    }

    /**
     * Resolves default statement opening balance from the latest prior COMPLETED reconciliation
     * for the same bank account (AD-R04 continuity), or '0.00' if none exists.
     */
    public function resolvePreviousStatementEndingBalance(int $organizationId, int $bankAccountId, string $periodStart): string
    {
        $previous = Reconciliation::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('bank_account_id', $bankAccountId)
            ->where('status', Reconciliation::STATUS_COMPLETED)
            ->where('period_end', '<', $periodStart)
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->first();

        return $previous ? Money::of($previous->bank_balance)->getAmount() : '0.00';
    }

    /**
     * Computes exact Two-Way Bank vs Ledger balance summary for a bank account and period window.
     */
    public function computeSummary(
        int $organizationId,
        int $bankAccountId,
        string $periodStart,
        string $periodEnd,
        ?string $statementOpeningBalance = null,
        ?string $explicitStatementEndingBalance = null,
        ?int $reconciliationId = null
    ): ReconciliationBalanceSummaryDTO {
        $resolved = $this->resolveBankAndCoaAccount($bankAccountId, $organizationId);
        $coa = $resolved['coa_account'];

        // 1. Bank Statement Side (Rule R01/R02)
        $openingStmt = $statementOpeningBalance !== null
            ? Money::of($statementOpeningBalance)->getAmount()
            : $this->resolvePreviousStatementEndingBalance($organizationId, $bankAccountId, $periodStart);

        $bankRows = DB::table('bank_transactions')
            ->where('organization_id', $organizationId)
            ->where('bank_account_id', $bankAccountId)
            ->whereBetween('transaction_date', [$periodStart, $periodEnd])
            ->where('reconciliation_status', '!=', BankReconciliationStatus::EXCLUDED->value)
            ->select('direction', 'amount')
            ->get();

        $stmtDebits = '0.00';
        $stmtCredits = '0.00';
        $bankRowCount = 0;

        foreach ($bankRows as $row) {
            $bankRowCount++;
            $amt = Money::of($row->amount)->getAmount();
            if (strtoupper((string) $row->direction) === 'IN') {
                $stmtCredits = bcadd($stmtCredits, $amt, 2);
            } else {
                $stmtDebits = bcadd($stmtDebits, $amt, 2);
            }
        }

        // Statement Ending = Opening - Bank Debits (OUT) + Bank Credits (IN)
        $computedStmtEnding = bcadd(bcsub($openingStmt, $stmtDebits, 2), $stmtCredits, 2);

        $stmtEnding = $explicitStatementEndingBalance !== null
            ? Money::of($explicitStatementEndingBalance)->getAmount()
            : $computedStmtEnding;

        $stmtWarning = null;
        if ($explicitStatementEndingBalance !== null && bccomp($stmtEnding, $computedStmtEnding, 2) !== 0) {
            $stmtGap = bcsub($stmtEnding, $computedStmtEnding, 2);
            $stmtWarning = "Saldo akhir rekening koran yang diinput (Rp {$stmtEnding}) berbeda Rp {$stmtGap} dari hasil hitung baris mutasi terimpor (Rp {$computedStmtEnding}).";
        }

        // 2. General Ledger Book Side (Asset Normal Balance = DEBIT)
        $priorQuery = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $organizationId)
            ->where('journal_lines.account_id', $coa->id)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED]);
        GlReportQueryHelper::scopeOpeningBoundary($priorQuery, $periodStart, strictlyBefore: true);
        $priorLines = $priorQuery->select('journal_lines.debit', 'journal_lines.credit')->get();

        $ledgerOpening = '0.00';
        foreach ($priorLines as $line) {
            $delta = bcsub(Money::of($line->debit)->getAmount(), Money::of($line->credit)->getAmount(), 2);
            $ledgerOpening = bcadd($ledgerOpening, $delta, 2);
        }

        $periodQuery = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $organizationId)
            ->where('journal_lines.account_id', $coa->id)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED]);
        GlReportQueryHelper::scopePeriodActivity($periodQuery, $periodStart, $periodEnd);
        $periodLines = $periodQuery->select('journal_lines.debit', 'journal_lines.credit')->get();

        $ledgerDebits = '0.00';
        $ledgerCredits = '0.00';
        $ledgerLineCount = 0;

        foreach ($periodLines as $line) {
            $ledgerLineCount++;
            $ledgerDebits = bcadd($ledgerDebits, Money::of($line->debit)->getAmount(), 2);
            $ledgerCredits = bcadd($ledgerCredits, Money::of($line->credit)->getAmount(), 2);
        }

        // Ledger Ending = Opening + Posted Debits (IN) - Posted Credits (OUT)
        $ledgerEnding = bcsub(bcadd($ledgerOpening, $ledgerDebits, 2), $ledgerCredits, 2);

        // 3. Reconciling Items & Two-Way Adjusted Proof
        $matchedBankTotal = '0.00';
        $matchedLedgerTotal = '0.00';
        $bankSideAdj = '0.00';
        $bookSideAdj = '0.00';
        $pendingExceptions = 0;

        if ($reconciliationId !== null) {
            $items = DB::table('reconciliation_items')
                ->where('organization_id', $organizationId)
                ->where('reconciliation_id', $reconciliationId)
                ->get();

            $seenBankIds = [];
            $seenLedgerIds = [];

            foreach ($items as $item) {
                $status = (string) $item->match_status;
                $itemType = (string) $item->item_type;

                if (
                    $status === ReconciliationMatchStatus::PENDING_APPROVAL->value
                    || ($itemType !== ReconciliationItemType::MATCHED_PAIR->value && $status === ReconciliationMatchStatus::SUGGESTED->value)
                    || ((string) $item->match_level === MatchLevel::L4->value && $status === ReconciliationMatchStatus::SUGGESTED->value)
                ) {
                    $pendingExceptions++;
                }

                if ($itemType === ReconciliationItemType::MATCHED_PAIR->value && $status === ReconciliationMatchStatus::MATCHED->value) {
                    if ($item->bank_transaction_id !== null && ! isset($seenBankIds[(int) $item->bank_transaction_id])) {
                        $seenBankIds[(int) $item->bank_transaction_id] = true;
                        $btxAmt = DB::table('bank_transactions')->where('id', $item->bank_transaction_id)->value('amount');
                        if ($btxAmt !== null) {
                            $matchedBankTotal = bcadd($matchedBankTotal, Money::of($btxAmt)->getAmount(), 2);
                        }
                    }

                    if ($item->journal_line_id !== null && ! isset($seenLedgerIds[(int) $item->journal_line_id])) {
                        $seenLedgerIds[(int) $item->journal_line_id] = true;
                        $jlRow = DB::table('journal_lines')->where('id', $item->journal_line_id)->first(['debit', 'credit']);
                        if ($jlRow) {
                            $jlAmt = bccomp(Money::of($jlRow->debit)->getAmount(), '0.00', 2) > 0
                                ? Money::of($jlRow->debit)->getAmount()
                                : Money::of($jlRow->credit)->getAmount();
                            $matchedLedgerTotal = bcadd($matchedLedgerTotal, $jlAmt, 2);
                        }
                    }
                } elseif (
                    $itemType !== ReconciliationItemType::MATCHED_PAIR->value
                    && $status === ReconciliationMatchStatus::APPROVED_EXCEPTION->value
                ) {
                    $signed = Money::of($item->signed_adjustment_amount)->getAmount();
                    if ((string) $item->reconciliation_side === 'bank') {
                        $bankSideAdj = bcadd($bankSideAdj, $signed, 2);
                    } elseif ((string) $item->reconciliation_side === 'book') {
                        $bookSideAdj = bcadd($bookSideAdj, $signed, 2);
                    }
                }
            }
        }

        $rawDifference = bcsub($stmtEnding, $ledgerEnding, 2);
        $adjustedBank = bcadd($stmtEnding, $bankSideAdj, 2);
        $adjustedBook = bcadd($ledgerEnding, $bookSideAdj, 2);
        $reconcilingItemsNet = bcsub($bookSideAdj, $bankSideAdj, 2);
        $unexplainedDifference = bcsub($adjustedBank, $adjustedBook, 2);

        return new ReconciliationBalanceSummaryDTO(
            organizationId: $organizationId,
            bankAccountId: $bankAccountId,
            coaAccountId: (int) $coa->id,
            coaAccountCode: (string) $coa->code,
            coaAccountName: (string) $coa->name,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            statementOpeningBalance: $openingStmt,
            statementTotalDebits: $stmtDebits,
            statementTotalCredits: $stmtCredits,
            statementEndingBalance: $stmtEnding,
            statementComputedEndingBalance: $computedStmtEnding,
            statementEndingWarning: $stmtWarning,
            ledgerOpeningBalance: $ledgerOpening,
            ledgerTotalDebits: $ledgerDebits,
            ledgerTotalCredits: $ledgerCredits,
            ledgerEndingBalance: $ledgerEnding,
            rawDifference: $rawDifference,
            matchedBankTotal: $matchedBankTotal,
            matchedLedgerTotal: $matchedLedgerTotal,
            bankSideAdjustmentTotal: $bankSideAdj,
            bookSideAdjustmentTotal: $bookSideAdj,
            reconcilingItemsNet: $reconcilingItemsNet,
            adjustedBankBalance: $adjustedBank,
            adjustedBookBalance: $adjustedBook,
            unexplainedDifference: $unexplainedDifference,
            bankRowCount: $bankRowCount,
            ledgerLineCount: $ledgerLineCount,
            pendingExceptionsCount: $pendingExceptions
        );
    }
}
