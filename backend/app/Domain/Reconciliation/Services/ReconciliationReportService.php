<?php

namespace App\Domain\Reconciliation\Services;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Models\BankRawSource;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\MatchLevel;
use App\Domain\Reconciliation\Enums\ReconciliationItemType;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationItem;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Official Bank Reconciliation Statement & Full Forensic Drill-Down Engine (Subphase P10.7).
 *
 * Produces:
 * - Two-Way Adjusted Bank vs Ledger Proof (pure BCMath, ZERO float casts)
 * - Match-level & exception statistics
 * - Full drill-down: Report -> ReconciliationItem -> JournalLine/Entry -> BusinessTransaction -> BankTransaction -> Raw Bank Row
 * - Unmatched Bank Transactions & Unmatched GL Journal Lines with source traceability
 * - Immutable audit event timeline
 */
class ReconciliationReportService
{
    public function __construct(
        protected ReconciliationLedgerResolver $ledgerResolver
    ) {}

    /**
     * Generates the official Bank Reconciliation Report with Two-Way Adjusted Proof and full drill-down.
     *
     * @return array<string, mixed>
     */
    public function generate(int $reconciliationId, ?User $actor = null): array
    {
        $reconciliation = Reconciliation::withoutGlobalScopes()
            ->with([
                'bankAccount.account',
                'fiscalPeriod',
                'createdBy:id,name,email',
                'submittedBy:id,name,email',
                'completedBy:id,name,email',
                'rejectedBy:id,name,email',
                'reopenedBy:id,name,email',
                'matchGroups' => fn ($q) => $q->with(['createdBy:id,name,email', 'confirmedBy:id,name,email'])->orderBy('id'),
                'items' => fn ($q) => $q->with([
                    'matchGroup',
                    'bankTransaction.rawSource',
                    'bankTransaction.bankImport:id,filename,format',
                    'bankTransaction.businessTransaction',
                    'bankTransaction.counterparty:id,code,name',
                    'journalLine.account:id,code,name',
                    'journalLine.journalEntry.businessTransaction',
                    'journalLine.journalEntry.sources.businessTransaction',
                    'journalLine.program:id,code,name',
                    'adjustmentJournalEntry.lines.account:id,code,name',
                    'matchedBy:id,name,email',
                    'createdBy:id,name,email',
                    'approvedBy:id,name,email',
                ])->orderBy('id'),
                'events' => fn ($q) => $q->with('actor:id,name,email')->orderBy('id'),
            ])
            ->findOrFail($reconciliationId);

        $orgId = (int) $reconciliation->organization_id;
        $this->assertTenantAndActiveActor($actor, $orgId);

        $resolved = $this->ledgerResolver->resolveBankAndCoaAccount((int) $reconciliation->bank_account_id, $orgId);
        $coaAccount = $resolved['coa_account'];

        $periodStart = $reconciliation->period_start->format('Y-m-d');
        $periodEnd = $reconciliation->period_end->format('Y-m-d');

        $summary = $this->ledgerResolver->computeSummary(
            organizationId: $orgId,
            bankAccountId: (int) $reconciliation->bank_account_id,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            statementOpeningBalance: (string) $reconciliation->statement_opening_balance,
            explicitStatementEndingBalance: (string) $reconciliation->bank_balance,
            reconciliationId: $reconciliation->id
        );

        $matchedItems = [];
        $reconcilingItems = [];
        $l1Count = 0;
        $l2Count = 0;
        $l4Count = 0;
        $suggestedCount = 0;
        $pendingApprovalCount = 0;
        $approvedExceptionsCount = 0;
        $rejectedCount = 0;

        $depositInTransitTotal = '0.00';
        $outstandingCheckTotal = '0.00';
        $otherBankAdjTotal = '0.00';
        $unrecordedInterestTotal = '0.00';
        $unrecordedFeeTotal = '0.00';
        $otherBookAdjTotal = '0.00';

        foreach ($reconciliation->items as $item) {
            $status = (string) $item->match_status;
            $itemType = (string) $item->item_type;
            $level = (string) $item->match_level;

            if ($status === ReconciliationMatchStatus::SUGGESTED->value) {
                $suggestedCount++;
            }

            if (
                $status === ReconciliationMatchStatus::PENDING_APPROVAL->value
                || ($itemType !== ReconciliationItemType::MATCHED_PAIR->value && $status === ReconciliationMatchStatus::SUGGESTED->value)
                || ($level === MatchLevel::L4->value && $status === ReconciliationMatchStatus::SUGGESTED->value)
            ) {
                $pendingApprovalCount++;
            }

            if ($status === ReconciliationMatchStatus::REJECTED->value) {
                $rejectedCount++;
            }

            if ($itemType === ReconciliationItemType::MATCHED_PAIR->value && $status === ReconciliationMatchStatus::MATCHED->value) {
                if ($level === MatchLevel::L1->value) {
                    $l1Count++;
                } elseif ($level === MatchLevel::L2->value) {
                    $l2Count++;
                } elseif ($level === MatchLevel::L4->value) {
                    $l4Count++;
                }

                $matchedItems[] = $this->formatItemWithDrillDown($item);

                continue;
            }

            if ($itemType !== ReconciliationItemType::MATCHED_PAIR->value) {
                if ($status === ReconciliationMatchStatus::APPROVED_EXCEPTION->value) {
                    $approvedExceptionsCount++;
                    $signed = Money::of($item->signed_adjustment_amount)->getAmount();

                    if ($itemType === ReconciliationItemType::DEPOSIT_IN_TRANSIT->value) {
                        $depositInTransitTotal = bcadd($depositInTransitTotal, Money::of($item->amount)->getAmount(), 2);
                    } elseif ($itemType === ReconciliationItemType::OUTSTANDING_CHECK->value) {
                        $outstandingCheckTotal = bcadd($outstandingCheckTotal, Money::of($item->amount)->getAmount(), 2);
                    } elseif ($itemType === ReconciliationItemType::BANK_INTEREST_UNRECORDED->value) {
                        $unrecordedInterestTotal = bcadd($unrecordedInterestTotal, Money::of($item->amount)->getAmount(), 2);
                    } elseif ($itemType === ReconciliationItemType::BANK_FEE_UNRECORDED->value) {
                        $unrecordedFeeTotal = bcadd($unrecordedFeeTotal, Money::of($item->amount)->getAmount(), 2);
                    } elseif ((string) $item->reconciliation_side === 'bank') {
                        $otherBankAdjTotal = bcadd($otherBankAdjTotal, $signed, 2);
                    } elseif ((string) $item->reconciliation_side === 'book') {
                        $otherBookAdjTotal = bcadd($otherBookAdjTotal, $signed, 2);
                    }
                }

                $reconcilingItems[] = $this->formatItemWithDrillDown($item);
            } elseif ($status !== ReconciliationMatchStatus::UNMATCHED->value) {
                // Suggested or pending L4 matched_pair items
                $matchedItems[] = $this->formatItemWithDrillDown($item);
            }
        }

        $matchedL3GroupsCount = $reconciliation->matchGroups
            ->where('status', 'matched')
            ->where('match_level', MatchLevel::L3->value)
            ->count();

        $matchGroupsPayload = $reconciliation->matchGroups->map(function ($group) {
            return [
                'id' => $group->id,
                'group_code' => $group->group_code,
                'match_level' => $group->match_level,
                'group_type' => $group->group_type,
                'bank_total' => Money::of($group->bank_total)->getAmount(),
                'ledger_total' => Money::of($group->ledger_total)->getAmount(),
                'status' => $group->status,
                'evidence' => $group->evidence,
                'metadata' => $group->metadata,
                'created_by' => $group->createdBy ? [
                    'id' => $group->createdBy->id,
                    'name' => $group->createdBy->name,
                    'email' => $group->createdBy->email,
                ] : null,
                'confirmed_by' => $group->confirmedBy ? [
                    'id' => $group->confirmedBy->id,
                    'name' => $group->confirmedBy->name,
                    'email' => $group->confirmedBy->email,
                ] : null,
                'confirmed_at' => $group->confirmed_at?->toIso8601String(),
            ];
        })->values()->all();

        [$unmatchedBankRows, $unmatchedLedgerRows, $excludedBankCount] = $this->resolveUnmatchedAndExcluded(
            organizationId: $orgId,
            bankAccountId: (int) $reconciliation->bank_account_id,
            coaAccountId: (int) $coaAccount->id,
            periodStart: $periodStart,
            periodEnd: $periodEnd
        );

        $auditEvents = $reconciliation->events->map(function ($event) {
            return [
                'id' => $event->id,
                'event_type' => $event->event_type instanceof \BackedEnum ? $event->event_type->value : (string) $event->event_type,
                'actor' => $event->actor ? [
                    'id' => $event->actor->id,
                    'name' => $event->actor->name,
                    'email' => $event->actor->email,
                ] : null,
                'reason' => $event->reason,
                'payload' => $event->payload,
                'created_at' => $event->created_at?->toIso8601String(),
            ];
        })->values()->all();

        return [
            'reconciliation' => [
                'id' => $reconciliation->id,
                'organization_id' => $orgId,
                'reconciliation_number' => $reconciliation->reconciliation_number,
                'reconciliation_date' => $reconciliation->reconciliation_date?->format('Y-m-d'),
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'status' => $reconciliation->status,
                'notes' => $reconciliation->notes,
                'bank_account' => [
                    'id' => $reconciliation->bankAccount->id,
                    'bank_name' => $reconciliation->bankAccount->bank_name,
                    'account_number' => $reconciliation->bankAccount->account_number,
                    'account_name' => $reconciliation->bankAccount->account_name,
                    'account_type' => $reconciliation->bankAccount->account_type,
                    'coa_account_id' => $coaAccount->id,
                    'coa_code' => $coaAccount->code,
                    'coa_name' => $coaAccount->name,
                ],
                'fiscal_period' => $reconciliation->fiscalPeriod ? [
                    'id' => $reconciliation->fiscalPeriod->id,
                    'code' => $reconciliation->fiscalPeriod->code,
                    'name' => $reconciliation->fiscalPeriod->name,
                    'start_date' => $reconciliation->fiscalPeriod->start_date?->format('Y-m-d'),
                    'end_date' => $reconciliation->fiscalPeriod->end_date?->format('Y-m-d'),
                    'status' => $reconciliation->fiscalPeriod->status,
                ] : null,
                'created_by' => $this->formatUser($reconciliation->createdBy),
                'submitted_by' => $this->formatUser($reconciliation->submittedBy),
                'submitted_at' => $reconciliation->submitted_at?->toIso8601String(),
                'completed_by' => $this->formatUser($reconciliation->completedBy),
                'completed_at' => $reconciliation->completed_at?->toIso8601String(),
                'rejected_by' => $this->formatUser($reconciliation->rejectedBy),
                'rejected_at' => $reconciliation->rejected_at?->toIso8601String(),
                'rejection_reason' => $reconciliation->rejection_reason,
                'reopened_by' => $this->formatUser($reconciliation->reopenedBy),
                'reopened_at' => $reconciliation->reopened_at?->toIso8601String(),
                'reopen_reason' => $reconciliation->reopen_reason,
            ],
            'balances' => $summary->toArray(),
            'two_way_proof' => [
                'bank_side' => [
                    'statement_opening_balance' => $summary->statementOpeningBalance,
                    'statement_total_debits_out' => $summary->statementTotalDebits,
                    'statement_total_credits_in' => $summary->statementTotalCredits,
                    'statement_ending_balance' => $summary->statementEndingBalance,
                    'statement_computed_ending_balance' => $summary->statementComputedEndingBalance,
                    'statement_ending_warning' => $summary->statementEndingWarning,
                    'add_deposits_in_transit' => $depositInTransitTotal,
                    'less_outstanding_checks' => $outstandingCheckTotal,
                    'other_bank_adjustments' => $otherBankAdjTotal,
                    'bank_side_adjustment_total' => $summary->bankSideAdjustmentTotal,
                    'adjusted_bank_balance' => $summary->adjustedBankBalance,
                ],
                'book_side' => [
                    'ledger_opening_balance' => $summary->ledgerOpeningBalance,
                    'ledger_total_debits_in' => $summary->ledgerTotalDebits,
                    'ledger_total_credits_out' => $summary->ledgerTotalCredits,
                    'ledger_ending_balance' => $summary->ledgerEndingBalance,
                    'add_unrecorded_bank_interest' => $unrecordedInterestTotal,
                    'less_unrecorded_bank_fees' => $unrecordedFeeTotal,
                    'other_book_adjustments' => $otherBookAdjTotal,
                    'book_side_adjustment_total' => $summary->bookSideAdjustmentTotal,
                    'adjusted_book_balance' => $summary->adjustedBookBalance,
                ],
                'raw_difference' => $summary->rawDifference,
                'reconciling_items_net' => $summary->reconcilingItemsNet,
                'unexplained_difference' => $summary->unexplainedDifference,
                'is_balanced' => $summary->isBalanced(),
            ],
            'statistics' => [
                'matched_l1_count' => $l1Count,
                'matched_l2_count' => $l2Count,
                'matched_l3_groups_count' => $matchedL3GroupsCount,
                'matched_l4_count' => $l4Count,
                'suggested_count' => $suggestedCount,
                'pending_approval_count' => $pendingApprovalCount,
                'approved_exceptions_count' => $approvedExceptionsCount,
                'rejected_count' => $rejectedCount,
                'unmatched_bank_count' => count($unmatchedBankRows),
                'unmatched_ledger_count' => count($unmatchedLedgerRows),
                'excluded_bank_count' => $excludedBankCount,
            ],
            'matched_items' => $matchedItems,
            'match_groups' => $matchGroupsPayload,
            'reconciling_items' => $reconcilingItems,
            'unmatched_bank_transactions' => $unmatchedBankRows,
            'unmatched_journal_lines' => $unmatchedLedgerRows,
            'audit_events' => $auditEvents,
        ];
    }

    /**
     * Full forensic drill-down for a single ReconciliationItem:
     * Report Item -> JournalLine/Entry -> BusinessTransaction -> BankTransaction -> Raw Bank Row.
     *
     * @return array<string, mixed>
     */
    public function drillDownItem(int $reconciliationId, int $itemId, ?User $actor = null): array
    {
        $item = ReconciliationItem::withoutGlobalScopes()
            ->with([
                'matchGroup',
                'bankTransaction.rawSource',
                'bankTransaction.bankImport:id,filename,format',
                'bankTransaction.businessTransaction',
                'bankTransaction.counterparty:id,code,name',
                'journalLine.account:id,code,name',
                'journalLine.journalEntry.businessTransaction',
                'journalLine.journalEntry.sources.businessTransaction',
                'journalLine.program:id,code,name',
                'adjustmentJournalEntry.lines.account:id,code,name',
                'matchedBy:id,name,email',
                'createdBy:id,name,email',
                'approvedBy:id,name,email',
            ])
            ->where('reconciliation_id', $reconciliationId)
            ->findOrFail($itemId);

        $this->assertTenantAndActiveActor($actor, (int) $item->organization_id);

        return $this->formatItemWithDrillDown($item);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatItemWithDrillDown(ReconciliationItem $item): array
    {
        $bankTxPayload = $item->bankTransaction ? $this->formatBankTransaction($item->bankTransaction) : null;
        $rawBankRowPayload = $item->bankTransaction?->rawSource ? $this->formatRawBankRow($item->bankTransaction->rawSource) : null;
        $journalLinePayload = $item->journalLine ? $this->formatJournalLine($item->journalLine) : null;
        $journalEntry = $item->journalLine?->journalEntry;
        $journalEntryPayload = $journalEntry ? $this->formatJournalEntry($journalEntry) : null;

        $businessTransaction = $this->resolveBusinessTransaction($journalEntry, $item->bankTransaction);
        $businessTxPayload = $businessTransaction ? $this->formatBusinessTransaction($businessTransaction) : null;

        $adjustmentEntryPayload = null;
        if ($item->adjustmentJournalEntry) {
            $adjustmentEntryPayload = [
                'id' => $item->adjustmentJournalEntry->id,
                'entry_number' => $item->adjustmentJournalEntry->entry_number,
                'entry_date' => $item->adjustmentJournalEntry->entry_date?->format('Y-m-d'),
                'status' => $item->adjustmentJournalEntry->status,
                'description' => $item->adjustmentJournalEntry->description,
                'lines' => $item->adjustmentJournalEntry->lines->map(fn (JournalLine $line) => [
                    'id' => $line->id,
                    'line_number' => $line->line_number,
                    'account_id' => $line->account_id,
                    'account_code' => $line->account?->code,
                    'account_name' => $line->account?->name,
                    'debit' => Money::of($line->debit)->getAmount(),
                    'credit' => Money::of($line->credit)->getAmount(),
                    'description' => $line->description,
                ])->values()->all(),
            ];
        }

        return [
            'id' => $item->id,
            'reconciliation_id' => $item->reconciliation_id,
            'match_group_id' => $item->match_group_id,
            'group_code' => $item->matchGroup?->group_code,
            'group_type' => $item->matchGroup?->group_type,
            'item_type' => $item->item_type,
            'reconciliation_side' => $item->reconciliation_side,
            'match_level' => $item->match_level,
            'match_status' => $item->match_status,
            'amount' => Money::of($item->amount)->getAmount(),
            'signed_adjustment_amount' => Money::of($item->signed_adjustment_amount)->getAmount(),
            'confidence_score' => $item->confidence_score !== null ? (string) $item->confidence_score : null,
            'evidence' => $item->evidence,
            'match_metadata' => $item->match_metadata,
            'rejection_reason' => $item->rejection_reason,
            'matched_at' => $item->matched_at?->toIso8601String(),
            'approved_at' => $item->approved_at?->toIso8601String(),
            'matched_by' => $this->formatUser($item->matchedBy),
            'created_by' => $this->formatUser($item->createdBy),
            'approved_by' => $this->formatUser($item->approvedBy),
            'bank_transaction' => $bankTxPayload,
            'raw_bank_row' => $rawBankRowPayload,
            'journal_line' => $journalLinePayload,
            'journal_entry' => $journalEntryPayload,
            'business_transaction' => $businessTxPayload,
            'adjustment_journal_entry' => $adjustmentEntryPayload,
            'drill_down' => [
                'journal_line' => $journalLinePayload,
                'journal_entry' => $journalEntryPayload,
                'business_transaction' => $businessTxPayload,
                'bank_transaction' => $bankTxPayload,
                'raw_bank_row' => $rawBankRowPayload,
            ],
        ];
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: int}
     */
    private function resolveUnmatchedAndExcluded(
        int $organizationId,
        int $bankAccountId,
        int $coaAccountId,
        string $periodStart,
        string $periodEnd
    ): array {
        $claimedBankIds = DB::table('reconciliation_items')
            ->where('organization_id', $organizationId)
            ->whereIn('match_status', [ReconciliationMatchStatus::MATCHED->value, ReconciliationMatchStatus::APPROVED_EXCEPTION->value])
            ->whereNotNull('bank_transaction_id')
            ->pluck('bank_transaction_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $claimedLineIds = DB::table('reconciliation_items')
            ->where('organization_id', $organizationId)
            ->whereIn('match_status', [ReconciliationMatchStatus::MATCHED->value, ReconciliationMatchStatus::APPROVED_EXCEPTION->value])
            ->whereNotNull('journal_line_id')
            ->pluck('journal_line_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $excludedBankCount = (int) DB::table('bank_transactions')
            ->where('organization_id', $organizationId)
            ->where('bank_account_id', $bankAccountId)
            ->whereBetween('transaction_date', [$periodStart, $periodEnd])
            ->where('reconciliation_status', BankReconciliationStatus::EXCLUDED->value)
            ->count();

        /** @var Collection<int, BankTransaction> $unmatchedBankModels */
        $unmatchedBankModels = BankTransaction::withoutGlobalScopes()
            ->with(['rawSource', 'bankImport:id,filename,format', 'businessTransaction', 'counterparty:id,code,name'])
            ->where('organization_id', $organizationId)
            ->where('bank_account_id', $bankAccountId)
            ->whereBetween('transaction_date', [$periodStart, $periodEnd])
            ->where('reconciliation_status', '!=', BankReconciliationStatus::EXCLUDED->value)
            ->when(! empty($claimedBankIds), fn ($q) => $q->whereNotIn('id', $claimedBankIds))
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $unmatchedBankRows = $unmatchedBankModels->map(function (BankTransaction $btx) {
            $payload = $this->formatBankTransaction($btx);
            $payload['raw_bank_row'] = $btx->rawSource ? $this->formatRawBankRow($btx->rawSource) : null;
            $payload['business_transaction'] = $btx->businessTransaction ? $this->formatBusinessTransaction($btx->businessTransaction) : null;

            return $payload;
        })->values()->all();

        $unmatchedLineIds = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $organizationId)
            ->where('journal_lines.account_id', $coaAccountId)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->whereBetween('journal_entries.entry_date', [$periodStart, $periodEnd])
            ->where(function ($q) use ($bankAccountId) {
                $q->whereNull('journal_lines.bank_account_id')
                    ->orWhere('journal_lines.bank_account_id', $bankAccountId);
            })
            ->when(! empty($claimedLineIds), fn ($q) => $q->whereNotIn('journal_lines.id', $claimedLineIds))
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_lines.id')
            ->pluck('journal_lines.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $unmatchedLedgerRows = [];
        if (! empty($unmatchedLineIds)) {
            $lineModels = JournalLine::withoutGlobalScopes()
                ->with([
                    'account:id,code,name',
                    'program:id,code,name',
                    'journalEntry.businessTransaction',
                    'journalEntry.sources.businessTransaction',
                ])
                ->whereIn('id', $unmatchedLineIds)
                ->get()
                ->keyBy('id');

            foreach ($unmatchedLineIds as $lineId) {
                $line = $lineModels->get($lineId);
                if (! $line) {
                    continue;
                }

                $entry = $line->journalEntry;
                $bizTx = $this->resolveBusinessTransaction($entry, null);

                $row = $this->formatJournalLine($line);
                $row['journal_entry'] = $entry ? $this->formatJournalEntry($entry) : null;
                $row['business_transaction'] = $bizTx ? $this->formatBusinessTransaction($bizTx) : null;
                $unmatchedLedgerRows[] = $row;
            }
        }

        return [$unmatchedBankRows, $unmatchedLedgerRows, $excludedBankCount];
    }

    private function resolveBusinessTransaction(?JournalEntry $journalEntry, ?BankTransaction $bankTransaction): ?BusinessTransaction
    {
        if ($journalEntry?->businessTransaction) {
            return $journalEntry->businessTransaction;
        }

        if ($bankTransaction?->businessTransaction) {
            return $bankTransaction->businessTransaction;
        }

        if ($journalEntry) {
            $sourceWithBt = $journalEntry->sources->first(fn ($src) => $src->businessTransaction !== null);
            if ($sourceWithBt) {
                return $sourceWithBt->businessTransaction;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatBankTransaction(BankTransaction $btx): array
    {
        return [
            'id' => $btx->id,
            'bank_account_id' => $btx->bank_account_id,
            'bank_import_id' => $btx->bank_import_id,
            'raw_source_id' => $btx->raw_source_id,
            'row_sequence' => $btx->row_sequence,
            'transaction_date' => $btx->transaction_date?->format('Y-m-d'),
            'value_date' => $btx->value_date?->format('Y-m-d'),
            'direction' => $btx->direction instanceof \BackedEnum ? $btx->direction->value : (string) $btx->direction,
            'amount' => Money::of($btx->amount)->getAmount(),
            'balance_after' => $btx->balance_after !== null ? Money::of($btx->balance_after)->getAmount() : null,
            'description' => $btx->description,
            'reference_number' => $btx->reference_number,
            'raw_counterparty_name' => $btx->raw_counterparty_name,
            'counterparty_id' => $btx->counterparty_id,
            'counterparty_name' => $btx->counterparty?->name,
            'reconciliation_status' => $btx->reconciliation_status instanceof \BackedEnum ? $btx->reconciliation_status->value : (string) $btx->reconciliation_status,
            'business_transaction_id' => $btx->business_transaction_id,
            'bank_import' => $btx->bankImport ? [
                'id' => $btx->bankImport->id,
                'filename' => $btx->bankImport->filename,
                'format' => $btx->bankImport->format,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRawBankRow(BankRawSource $raw): array
    {
        return [
            'id' => $raw->id,
            'bank_import_id' => $raw->bank_import_id,
            'source_file' => $raw->source_file,
            'source_sheet' => $raw->source_sheet,
            'source_row' => $raw->source_row,
            'row_fingerprint' => $raw->row_fingerprint,
            'status' => $raw->status,
            'raw_data' => $raw->raw_data,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatJournalLine(JournalLine $line): array
    {
        return [
            'id' => $line->id,
            'journal_entry_id' => $line->journal_entry_id,
            'line_number' => $line->line_number,
            'account_id' => $line->account_id,
            'account_code' => $line->account?->code,
            'account_name' => $line->account?->name,
            'debit' => Money::of($line->debit)->getAmount(),
            'credit' => Money::of($line->credit)->getAmount(),
            'description' => $line->description,
            'bank_account_id' => $line->bank_account_id,
            'counterparty_id' => $line->counterparty_id,
            'fund_id' => $line->fund_id,
            'program_id' => $line->program_id,
            'program_code' => $line->program?->code,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatJournalEntry(JournalEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'entry_number' => $entry->entry_number,
            'entry_date' => $entry->entry_date?->format('Y-m-d'),
            'entry_type' => $entry->entry_type,
            'reference' => $entry->reference,
            'description' => $entry->description,
            'status' => $entry->status,
            'posted_at' => $entry->posted_at?->toIso8601String(),
            'business_transaction_id' => $entry->business_transaction_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatBusinessTransaction(BusinessTransaction $bizTx): array
    {
        return [
            'id' => $bizTx->id,
            'transaction_number' => $bizTx->transaction_number,
            'transaction_date' => $bizTx->transaction_date?->format('Y-m-d'),
            'transaction_type' => $bizTx->transaction_type,
            'direction' => $bizTx->direction,
            'amount' => Money::of($bizTx->amount)->getAmount(),
            'status' => $bizTx->status,
            'classification_status' => $bizTx->classification_status instanceof \BackedEnum
                ? $bizTx->classification_status->value
                : (string) $bizTx->classification_status,
            'description' => $bizTx->description,
            'counterparty_id' => $bizTx->counterparty_id,
            'fund_id' => $bizTx->fund_id,
            'bank_transaction_id' => $bizTx->bank_transaction_id,
            'posted_journal_entry_id' => $bizTx->posted_journal_entry_id,
        ];
    }

    /**
     * @return array{id: int, name: string, email: string}|null
     */
    private function formatUser(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
        ];
    }

    private function assertTenantAndActiveActor(?User $actor, int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Akses lintas tenant ditolak untuk organisasi #{$organizationId}.");
        }

        if ($actor !== null) {
            if (! $actor->is_active) {
                throw new CrossTenantViolationException("User #{$actor->id} tidak aktif.");
            }

            if (! $actor->isSuperAdmin() && $actor->organization_id !== null && (int) $actor->organization_id !== $organizationId) {
                throw new CrossTenantViolationException("User #{$actor->id} tidak terikat pada organisasi #{$organizationId}.");
            }
        }
    }
}
