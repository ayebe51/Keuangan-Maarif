<?php

namespace App\Domain\Reconciliation\Services;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\MatchLevel;
use App\Domain\Reconciliation\Enums\ReconciliationEventType;
use App\Domain\Reconciliation\Enums\ReconciliationItemType;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Exceptions\ImmutableReconciliationException;
use App\Domain\Reconciliation\Exceptions\InvalidReconciliationWorkflowException;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationEvent;
use App\Domain\Reconciliation\Models\ReconciliationItem;
use App\Domain\Reconciliation\Models\ReconciliationMatchGroup;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bank-to-Ledger Deterministic Matching Engine (Subphase P10.3 core: L1 Exact & L2 Strong).
 *
 * Enforces:
 * - Rule R01/R02 Semantic Opposite Matching: Bank IN <-> Journal DEBIT, Bank OUT <-> Journal CREDIT
 * - RSK-R08: Only POSTED/REVERSED journal entries are eligible (never draft/rejected)
 * - RSK-R09: Cross-bank isolation (matching bank_account_id and resolved COA account_id)
 * - RSK-R20: Zero-Guessing — L1 auto-matches ONLY when candidate is strictly unique (count === 1);
 *            L2 always produces 'suggested' items requiring human RECONCILER confirmation.
 */
class ReconciliationMatchingEngine
{
    public function __construct(
        protected ReconciliationLedgerResolver $ledgerResolver,
        protected ReconciliationSessionService $sessionService
    ) {}

    /**
     * Runs L1 Exact Auto-Match and L2 Strong Date-Window Suggestion passes for a mutable session.
     *
     * @return array<string, mixed>
     */
    public function runAutoMatch(int $reconciliationId, User $actor, int $l2WindowDays = 3): array
    {
        $l2WindowDays = max(1, min($l2WindowDays, 7));

        $result = DB::transaction(function () use ($reconciliationId, $actor, $l2WindowDays) {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order: 1. fiscal_periods -> 2. bank_accounts -> 3. reconciliations
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            $bankAccount = BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();

            $recon = Reconciliation::withoutGlobalScopes()
                ->where('id', $reconciliationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan tidak dapat menjalankan auto-match."
                );
            }

            $resolved = $this->ledgerResolver->resolveBankAndCoaAccount((int) $bankAccount->id, $orgId);
            $coaAccount = $resolved['coa_account'];

            $periodStart = $recon->period_start->format('Y-m-d');
            $periodEnd = $recon->period_end->format('Y-m-d');
            $windowStart = Carbon::parse($periodStart)->subDays($l2WindowDays)->format('Y-m-d');
            $windowEnd = Carbon::parse($periodEnd)->addDays($l2WindowDays)->format('Y-m-d');

            // Clear stale suggested items in this session so auto-match is idempotent
            $staleSuggestedBankIds = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('match_status', ReconciliationMatchStatus::SUGGESTED->value)
                ->whereNotNull('bank_transaction_id')
                ->pluck('bank_transaction_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('match_status', ReconciliationMatchStatus::SUGGESTED->value)
                ->delete();

            ReconciliationMatchGroup::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('status', ReconciliationMatchGroup::STATUS_SUGGESTED)
                ->delete();

            if (! empty($staleSuggestedBankIds)) {
                DB::table('bank_transactions')
                    ->where('organization_id', $orgId)
                    ->where('reconciliation_id', $recon->id)
                    ->whereIn('id', $staleSuggestedBankIds)
                    ->where('reconciliation_status', BankReconciliationStatus::SUGGESTED->value)
                    ->update([
                        'reconciliation_status' => BankReconciliationStatus::UNRECONCILED->value,
                        'reconciliation_id' => null,
                        'updated_at' => now(),
                    ]);
            }

            // IDs already matched/approved in ANY active reconciliation within tenant
            $globallyClaimedBankIds = DB::table('reconciliation_items')
                ->where('organization_id', $orgId)
                ->whereIn('match_status', [
                    ReconciliationMatchStatus::MATCHED->value,
                    ReconciliationMatchStatus::APPROVED_EXCEPTION->value,
                ])
                ->whereNotNull('bank_transaction_id')
                ->pluck('bank_transaction_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all();

            $globallyClaimedLineIds = DB::table('reconciliation_items')
                ->where('organization_id', $orgId)
                ->whereIn('match_status', [
                    ReconciliationMatchStatus::MATCHED->value,
                    ReconciliationMatchStatus::APPROVED_EXCEPTION->value,
                ])
                ->whereNotNull('journal_line_id')
                ->pluck('journal_line_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all();

            // Load candidate BankTransactions (lockForUpdate to prevent concurrent claims)
            $bankTxs = BankTransaction::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('bank_account_id', $bankAccount->id)
                ->whereBetween('transaction_date', [$periodStart, $periodEnd])
                ->where('reconciliation_status', '!=', BankReconciliationStatus::EXCLUDED->value)
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->filter(fn (BankTransaction $btx) => ! isset($globallyClaimedBankIds[(int) $btx->id]))
                ->values();

            // Load candidate posted JournalLines for the resolved bank COA account (RSK-R08 & RSK-R09)
            $journalLines = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_entries.organization_id', $orgId)
                ->where('journal_lines.account_id', $coaAccount->id)
                ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
                ->whereBetween('journal_entries.entry_date', [$windowStart, $windowEnd])
                ->where(function ($q) use ($bankAccount) {
                    $q->whereNull('journal_lines.bank_account_id')
                        ->orWhere('journal_lines.bank_account_id', $bankAccount->id);
                })
                ->select(
                    'journal_lines.id as journal_line_id',
                    'journal_lines.journal_entry_id',
                    'journal_lines.bank_account_id',
                    'journal_lines.counterparty_id',
                    'journal_lines.debit',
                    'journal_lines.credit',
                    'journal_lines.description as line_description',
                    'journal_entries.entry_number',
                    'journal_entries.entry_date',
                    'journal_entries.reference as entry_reference',
                    'journal_entries.description as entry_description',
                    'journal_entries.business_transaction_id'
                )
                ->orderBy('journal_entries.entry_date')
                ->orderBy('journal_lines.id')
                ->get()
                ->filter(fn ($row) => ! isset($globallyClaimedLineIds[(int) $row->journal_line_id]))
                ->values();

            // Preload BusinessTransaction -> JournalEntry mapping for direct L1 lineage
            $bankTxIds = $bankTxs->pluck('id')->map(fn ($id) => (int) $id)->all();
            $directBtLinks = [];
            if (! empty($bankTxIds)) {
                $btRows = DB::table('business_transactions')
                    ->where('organization_id', $orgId)
                    ->whereIn('id', $bankTxs->pluck('business_transaction_id')->filter()->all() ?: [0])
                    ->orWhere(function ($q) use ($orgId, $bankTxIds) {
                        $q->where('organization_id', $orgId)
                            ->whereIn('bank_transaction_id', $bankTxIds);
                    })
                    ->get(['id', 'bank_transaction_id', 'posted_journal_entry_id', 'counterparty_id']);

                foreach ($btRows as $bt) {
                    if ($bt->bank_transaction_id !== null && $bt->posted_journal_entry_id !== null) {
                        $directBtLinks[(int) $bt->bank_transaction_id] = [
                            'business_transaction_id' => (int) $bt->id,
                            'posted_journal_entry_id' => (int) $bt->posted_journal_entry_id,
                            'counterparty_id' => $bt->counterparty_id ? (int) $bt->counterparty_id : null,
                        ];
                    }
                }

                // Fallback check via journal_entry_sources for BTs linked to posted journals
                foreach ($bankTxs as $btx) {
                    $btId = $btx->business_transaction_id ? (int) $btx->business_transaction_id : ($directBtLinks[(int) $btx->id]['business_transaction_id'] ?? null);
                    if ($btId !== null && ! isset($directBtLinks[(int) $btx->id])) {
                        $jeId = DB::table('journal_entry_sources')
                            ->where('organization_id', $orgId)
                            ->where('source_type', JournalEntrySource::TYPE_BUSINESS_TRANSACTION)
                            ->where('source_id', $btId)
                            ->value('journal_entry_id');
                        if ($jeId) {
                            $directBtLinks[(int) $btx->id] = [
                                'business_transaction_id' => $btId,
                                'posted_journal_entry_id' => (int) $jeId,
                                'counterparty_id' => $btx->counterparty_id ? (int) $btx->counterparty_id : null,
                            ];
                        }
                    }
                }
            }

            $l1MatchedCount = 0;
            $l2SuggestedCount = 0;
            $l3SuggestedGroupsCount = 0;
            $claimedBankInRun = [];
            $claimedLineInRun = [];
            $suggestedBankInRun = [];
            $suggestedLineInRun = [];

            // PASS 1: L1 Exact Auto-Match (strictly unique candidate === 1)
            foreach ($bankTxs as $btx) {
                $btxId = (int) $btx->id;
                $btxAmount = Money::of($btx->amount)->getAmount();
                $btxDate = $btx->transaction_date->format('Y-m-d');
                $isIn = $btx->isCashIn();

                $matchingLines = [];
                $reason = null;

                // Tier 1A: Direct BusinessTransaction -> Posted JournalEntry lineage
                if (isset($directBtLinks[$btxId])) {
                    $targetJeId = $directBtLinks[$btxId]['posted_journal_entry_id'];
                    foreach ($journalLines as $jl) {
                        $jlId = (int) $jl->journal_line_id;
                        if (isset($claimedLineInRun[$jlId])) {
                            continue;
                        }
                        if ((int) $jl->journal_entry_id === $targetJeId && $this->lineMatchesDirectionAndAmount($jl, $isIn, $btxAmount)) {
                            $matchingLines[] = $jl;
                        }
                    }
                    $reason = 'DIRECT_BT_JOURNAL_LINEAGE';
                }

                // Tier 1B: Unique Reference + Exact Same Date + Exact Amount + Opposite Direction
                if (empty($matchingLines) && ! empty(trim((string) $btx->reference_number))) {
                    $normRef = strtoupper(trim((string) $btx->reference_number));
                    $refCandidates = [];
                    foreach ($journalLines as $jl) {
                        $jlId = (int) $jl->journal_line_id;
                        if (isset($claimedLineInRun[$jlId])) {
                            continue;
                        }
                        $entryRef = strtoupper(trim((string) ($jl->entry_reference ?? '')));
                        if (
                            $entryRef === $normRef
                            && (string) $jl->entry_date === $btxDate
                            && $this->lineMatchesDirectionAndAmount($jl, $isIn, $btxAmount)
                        ) {
                            $refCandidates[] = $jl;
                        }
                    }
                    if (count($refCandidates) === 1) {
                        $matchingLines = $refCandidates;
                        $reason = 'EXACT_REFERENCE_DATE_AMOUNT';
                    }
                }

                // Auto-match ONLY if strictly unique (Zero-Guessing RSK-R20)
                if (count($matchingLines) === 1) {
                    $matchedLine = $matchingLines[0];
                    $jlId = (int) $matchedLine->journal_line_id;

                    // Lock target journal_line row explicitly before persisting
                    DB::table('journal_lines')->where('id', $jlId)->lockForUpdate()->first();

                    $metadata = [
                        'match_tier' => 'L1_EXACT',
                        'reason' => $reason,
                        'bank_transaction_id' => $btxId,
                        'journal_entry_id' => (int) $matchedLine->journal_entry_id,
                        'journal_line_id' => $jlId,
                        'entry_number' => $matchedLine->entry_number,
                        'direction' => $btx->direction->value,
                        'amount' => $btxAmount,
                    ];

                    ReconciliationItem::create([
                        'organization_id' => $orgId,
                        'reconciliation_id' => $recon->id,
                        'bank_transaction_id' => $btxId,
                        'journal_entry_id' => (int) $matchedLine->journal_entry_id,
                        'journal_line_id' => $jlId,
                        'item_type' => ReconciliationItemType::MATCHED_PAIR->value,
                        'reconciliation_side' => 'both',
                        'match_level' => MatchLevel::L1->value,
                        'match_status' => ReconciliationMatchStatus::MATCHED->value,
                        'amount' => $btxAmount,
                        'signed_adjustment_amount' => '0.00',
                        'confidence_score' => '1.0000',
                        'evidence' => "L1 Auto-Match ({$reason}): {$matchedLine->entry_number}",
                        'match_metadata' => $metadata,
                        'matched_by' => $actor->id,
                        'matched_at' => now(),
                        'created_by' => $actor->id,
                    ]);

                    $btx->reconciliation_status = BankReconciliationStatus::MATCHED;
                    $btx->reconciliation_id = $recon->id;
                    $btx->save();

                    $claimedBankInRun[$btxId] = true;
                    $claimedLineInRun[$jlId] = true;
                    $l1MatchedCount++;
                }
            }

            // PASS 2: L2 Strong Date-Window Suggestion (±$l2WindowDays + Exact Amount + Direction + Counterparty/Window)
            foreach ($bankTxs as $btx) {
                $btxId = (int) $btx->id;
                if (isset($claimedBankInRun[$btxId])) {
                    continue;
                }

                $btxAmount = Money::of($btx->amount)->getAmount();
                $btxDate = Carbon::parse($btx->transaction_date->format('Y-m-d'));
                $isIn = $btx->isCashIn();
                $btxCounterpartyId = $btx->counterparty_id ? (int) $btx->counterparty_id : null;

                $scoredCandidates = [];
                foreach ($journalLines as $jl) {
                    $jlId = (int) $jl->journal_line_id;
                    if (isset($claimedLineInRun[$jlId])) {
                        continue;
                    }

                    if (! $this->lineMatchesDirectionAndAmount($jl, $isIn, $btxAmount)) {
                        continue;
                    }

                    $jeDate = Carbon::parse((string) $jl->entry_date);
                    $deltaDays = (int) $btxDate->diffInDays($jeDate, true);
                    if ($deltaDays > $l2WindowDays) {
                        continue;
                    }

                    $jlCpId = $jl->counterparty_id ? (int) $jl->counterparty_id : null;
                    if ($btxCounterpartyId !== null && $jlCpId !== null && $btxCounterpartyId !== $jlCpId) {
                        // Explicit counterparty conflict cannot be a strong L2 match
                        continue;
                    }

                    $counterpartyMatches = $btxCounterpartyId !== null && $jlCpId !== null && $btxCounterpartyId === $jlCpId;
                    $refMatches = ! empty(trim((string) $btx->reference_number))
                        && strtoupper(trim((string) $btx->reference_number)) === strtoupper(trim((string) ($jl->entry_reference ?? '')));

                    $confidence = match (true) {
                        $counterpartyMatches && $deltaDays === 0 => '0.9500',
                        $counterpartyMatches || $refMatches => '0.9000',
                        $deltaDays === 0 => '0.8500',
                        default => '0.8000',
                    };

                    $scoredCandidates[] = [
                        'line' => $jl,
                        'delta_days' => $deltaDays,
                        'counterparty_match' => $counterpartyMatches,
                        'reference_match' => $refMatches,
                        'confidence' => $confidence,
                    ];
                }

                if (empty($scoredCandidates)) {
                    continue;
                }

                // Prefer counterparty matches and nearest dates; create SUGGESTED item(s) for human confirmation
                usort($scoredCandidates, function (array $a, array $b) {
                    $cmpConf = bccomp($b['confidence'], $a['confidence'], 4);
                    if ($cmpConf !== 0) {
                        return $cmpConf;
                    }

                    return $a['delta_days'] <=> $b['delta_days'];
                });

                $top = $scoredCandidates[0];
                $matchedLine = $top['line'];
                $jlId = (int) $matchedLine->journal_line_id;
                $candidateCount = count($scoredCandidates);

                $metadata = [
                    'match_tier' => 'L2_STRONG_SUGGESTION',
                    'date_delta_days' => $top['delta_days'],
                    'counterparty_match' => $top['counterparty_match'],
                    'reference_match' => $top['reference_match'],
                    'candidate_count' => $candidateCount,
                    'is_ambiguous' => $candidateCount > 1,
                    'entry_number' => $matchedLine->entry_number,
                    'direction' => $btx->direction->value,
                    'amount' => $btxAmount,
                ];

                ReconciliationItem::create([
                    'organization_id' => $orgId,
                    'reconciliation_id' => $recon->id,
                    'bank_transaction_id' => $btxId,
                    'journal_entry_id' => (int) $matchedLine->journal_entry_id,
                    'journal_line_id' => $jlId,
                    'item_type' => ReconciliationItemType::MATCHED_PAIR->value,
                    'reconciliation_side' => 'both',
                    'match_level' => MatchLevel::L2->value,
                    'match_status' => ReconciliationMatchStatus::SUGGESTED->value,
                    'amount' => $btxAmount,
                    'signed_adjustment_amount' => '0.00',
                    'confidence_score' => $top['confidence'],
                    'evidence' => "L2 Suggestion (delta {$top['delta_days']} hari, kandidat={$candidateCount}): {$matchedLine->entry_number}",
                    'match_metadata' => $metadata,
                    'created_by' => $actor->id,
                ]);

                $btx->reconciliation_status = BankReconciliationStatus::SUGGESTED;
                $btx->reconciliation_id = $recon->id;
                $btx->save();

                $suggestedBankInRun[$btxId] = true;
                $suggestedLineInRun[$jlId] = true;
                $l2SuggestedCount++;
            }

            // PASS 3: L3 Composite Aggregate Candidate Detection (N:1 and 1:N, strictly suggested & Zero-Guessing)
            $l3Seq = (int) ReconciliationMatchGroup::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->count();

            // 3A: Many Bank Rows (N >= 2) -> 1 JournalLine (N:1 batch deposits / collective receipts)
            foreach ($journalLines as $jl) {
                $jlId = (int) $jl->journal_line_id;
                if (isset($claimedLineInRun[$jlId]) || isset($suggestedLineInRun[$jlId])) {
                    continue;
                }

                $jlDebit = Money::of($jl->debit)->getAmount();
                $jlCredit = Money::of($jl->credit)->getAmount();
                $jlIsIn = bccomp($jlDebit, '0.00', 2) > 0;
                $jlAmount = $jlIsIn ? $jlDebit : $jlCredit;

                if (bccomp($jlAmount, '0.00', 2) <= 0) {
                    continue;
                }

                $jeDate = Carbon::parse((string) $jl->entry_date);
                $jlCpId = $jl->counterparty_id ? (int) $jl->counterparty_id : null;

                $pool = [];
                foreach ($bankTxs as $btx) {
                    $btxId = (int) $btx->id;
                    if (isset($claimedBankInRun[$btxId]) || isset($suggestedBankInRun[$btxId])) {
                        continue;
                    }
                    if ($btx->isCashIn() !== $jlIsIn) {
                        continue;
                    }

                    $btxAmount = Money::of($btx->amount)->getAmount();
                    if (bccomp($btxAmount, $jlAmount, 2) >= 0) {
                        continue;
                    }

                    $btxDate = Carbon::parse($btx->transaction_date->format('Y-m-d'));
                    $deltaDays = (int) $btxDate->diffInDays($jeDate, true);
                    if ($deltaDays > $l2WindowDays) {
                        continue;
                    }

                    $btxCpId = $btx->counterparty_id ? (int) $btx->counterparty_id : null;
                    if ($btxCpId !== null && $jlCpId !== null && $btxCpId !== $jlCpId) {
                        continue;
                    }

                    $pool[] = [
                        'row' => $btx,
                        'amount' => $btxAmount,
                        'delta_days' => $deltaDays,
                        'counterparty_match' => $btxCpId !== null && $jlCpId !== null && $btxCpId === $jlCpId,
                    ];
                }

                if (count($pool) < 2) {
                    continue;
                }

                $uniqueSubset = $this->findUniqueAggregateSubset($pool, $jlAmount);
                if ($uniqueSubset === null) {
                    continue;
                }

                $groupCode = $this->allocateNextGroupCode($orgId, $recon->id, $l3Seq);
                $cpMatchCount = count(array_filter($uniqueSubset, fn ($item) => $item['counterparty_match']));
                $confidence = $cpMatchCount === count($uniqueSubset) ? '0.9000' : '0.8500';
                $btxIds = array_map(fn ($entry) => (int) $entry['row']->id, $uniqueSubset);
                sort($btxIds);

                $evidence = sprintf(
                    'L3 N:1 Suggestion (%d mutasi bank -> %s, Rp %s)',
                    count($uniqueSubset),
                    $jl->entry_number,
                    $jlAmount
                );

                $group = ReconciliationMatchGroup::create([
                    'organization_id' => $orgId,
                    'reconciliation_id' => $recon->id,
                    'group_code' => $groupCode,
                    'match_level' => MatchLevel::L3->value,
                    'group_type' => ReconciliationMatchGroup::TYPE_MANY_BANK_TO_ONE_LEDGER,
                    'bank_total' => $jlAmount,
                    'ledger_total' => $jlAmount,
                    'status' => ReconciliationMatchGroup::STATUS_SUGGESTED,
                    'evidence' => $evidence,
                    'metadata' => [
                        'match_tier' => 'L3_COMPOSITE_SUGGESTION',
                        'bank_transaction_ids' => $btxIds,
                        'journal_line_ids' => [$jlId],
                        'entry_number' => $jl->entry_number,
                        'confidence_score' => $confidence,
                    ],
                    'created_by' => $actor->id,
                ]);

                foreach ($uniqueSubset as $entry) {
                    /** @var BankTransaction $btx */
                    $btx = $entry['row'];
                    ReconciliationItem::create([
                        'organization_id' => $orgId,
                        'reconciliation_id' => $recon->id,
                        'match_group_id' => $group->id,
                        'bank_transaction_id' => $btx->id,
                        'journal_entry_id' => (int) $jl->journal_entry_id,
                        'journal_line_id' => $jlId,
                        'item_type' => ReconciliationItemType::MATCHED_PAIR->value,
                        'reconciliation_side' => 'both',
                        'match_level' => MatchLevel::L3->value,
                        'match_status' => ReconciliationMatchStatus::SUGGESTED->value,
                        'amount' => $entry['amount'],
                        'signed_adjustment_amount' => '0.00',
                        'confidence_score' => $confidence,
                        'evidence' => $evidence,
                        'match_metadata' => [
                            'group_code' => $groupCode,
                            'group_type' => ReconciliationMatchGroup::TYPE_MANY_BANK_TO_ONE_LEDGER,
                            'date_delta_days' => $entry['delta_days'],
                        ],
                        'created_by' => $actor->id,
                    ]);

                    $btx->reconciliation_status = BankReconciliationStatus::SUGGESTED;
                    $btx->reconciliation_id = $recon->id;
                    $btx->save();

                    $suggestedBankInRun[(int) $btx->id] = true;
                }

                $suggestedLineInRun[$jlId] = true;
                $l3SuggestedGroupsCount++;
            }

            // 3B: 1 Bank Row -> Many JournalLines (1:N split disbursement / composite ledger posting)
            foreach ($bankTxs as $btx) {
                $btxId = (int) $btx->id;
                if (isset($claimedBankInRun[$btxId]) || isset($suggestedBankInRun[$btxId])) {
                    continue;
                }

                $btxAmount = Money::of($btx->amount)->getAmount();
                $btxDate = Carbon::parse($btx->transaction_date->format('Y-m-d'));
                $isIn = $btx->isCashIn();
                $btxCpId = $btx->counterparty_id ? (int) $btx->counterparty_id : null;

                $pool = [];
                foreach ($journalLines as $jl) {
                    $jlId = (int) $jl->journal_line_id;
                    if (isset($claimedLineInRun[$jlId]) || isset($suggestedLineInRun[$jlId])) {
                        continue;
                    }

                    $jlDebit = Money::of($jl->debit)->getAmount();
                    $jlCredit = Money::of($jl->credit)->getAmount();
                    $jlAmount = $isIn ? $jlDebit : $jlCredit;
                    $oppAmount = $isIn ? $jlCredit : $jlDebit;

                    if (bccomp($jlAmount, '0.00', 2) <= 0 || bccomp($oppAmount, '0.00', 2) !== 0) {
                        continue;
                    }

                    if (bccomp($jlAmount, $btxAmount, 2) >= 0) {
                        continue;
                    }

                    $jeDate = Carbon::parse((string) $jl->entry_date);
                    $deltaDays = (int) $btxDate->diffInDays($jeDate, true);
                    if ($deltaDays > $l2WindowDays) {
                        continue;
                    }

                    $jlCpId = $jl->counterparty_id ? (int) $jl->counterparty_id : null;
                    if ($btxCpId !== null && $jlCpId !== null && $btxCpId !== $jlCpId) {
                        continue;
                    }

                    $pool[] = [
                        'row' => $jl,
                        'amount' => $jlAmount,
                        'delta_days' => $deltaDays,
                        'counterparty_match' => $btxCpId !== null && $jlCpId !== null && $btxCpId === $jlCpId,
                    ];
                }

                if (count($pool) < 2) {
                    continue;
                }

                $uniqueSubset = $this->findUniqueAggregateSubset($pool, $btxAmount);
                if ($uniqueSubset === null) {
                    continue;
                }

                $groupCode = $this->allocateNextGroupCode($orgId, $recon->id, $l3Seq);
                $cpMatchCount = count(array_filter($uniqueSubset, fn ($item) => $item['counterparty_match']));
                $confidence = $cpMatchCount === count($uniqueSubset) ? '0.9000' : '0.8500';
                $lineIds = array_map(fn ($entry) => (int) $entry['row']->journal_line_id, $uniqueSubset);
                sort($lineIds);

                $evidence = sprintf(
                    'L3 1:N Suggestion (mutasi bank #%d -> %d baris jurnal, Rp %s)',
                    $btxId,
                    count($uniqueSubset),
                    $btxAmount
                );

                $group = ReconciliationMatchGroup::create([
                    'organization_id' => $orgId,
                    'reconciliation_id' => $recon->id,
                    'group_code' => $groupCode,
                    'match_level' => MatchLevel::L3->value,
                    'group_type' => ReconciliationMatchGroup::TYPE_ONE_BANK_TO_MANY_LEDGER,
                    'bank_total' => $btxAmount,
                    'ledger_total' => $btxAmount,
                    'status' => ReconciliationMatchGroup::STATUS_SUGGESTED,
                    'evidence' => $evidence,
                    'metadata' => [
                        'match_tier' => 'L3_COMPOSITE_SUGGESTION',
                        'bank_transaction_ids' => [$btxId],
                        'journal_line_ids' => $lineIds,
                        'confidence_score' => $confidence,
                    ],
                    'created_by' => $actor->id,
                ]);

                foreach ($uniqueSubset as $entry) {
                    $jl = $entry['row'];
                    $jlId = (int) $jl->journal_line_id;
                    ReconciliationItem::create([
                        'organization_id' => $orgId,
                        'reconciliation_id' => $recon->id,
                        'match_group_id' => $group->id,
                        'bank_transaction_id' => $btxId,
                        'journal_entry_id' => (int) $jl->journal_entry_id,
                        'journal_line_id' => $jlId,
                        'item_type' => ReconciliationItemType::MATCHED_PAIR->value,
                        'reconciliation_side' => 'both',
                        'match_level' => MatchLevel::L3->value,
                        'match_status' => ReconciliationMatchStatus::SUGGESTED->value,
                        'amount' => $entry['amount'],
                        'signed_adjustment_amount' => '0.00',
                        'confidence_score' => $confidence,
                        'evidence' => $evidence,
                        'match_metadata' => [
                            'group_code' => $groupCode,
                            'group_type' => ReconciliationMatchGroup::TYPE_ONE_BANK_TO_MANY_LEDGER,
                            'entry_number' => $jl->entry_number,
                            'date_delta_days' => $entry['delta_days'],
                        ],
                        'created_by' => $actor->id,
                    ]);

                    $suggestedLineInRun[$jlId] = true;
                }

                $btx->reconciliation_status = BankReconciliationStatus::SUGGESTED;
                $btx->reconciliation_id = $recon->id;
                $btx->save();

                $suggestedBankInRun[$btxId] = true;
                $l3SuggestedGroupsCount++;
            }

            if ($recon->status === Reconciliation::STATUS_DRAFT) {
                $recon->status = Reconciliation::STATUS_IN_PROGRESS;
                $recon->save();
            }

            $eventPayload = [
                'l1_matched_count' => $l1MatchedCount,
                'l2_suggested_count' => $l2SuggestedCount,
                'l3_suggested_groups_count' => $l3SuggestedGroupsCount,
                'l2_window_days' => $l2WindowDays,
            ];

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::AUTO_MATCH_RUN,
                'actor_id' => $actor->id,
                'payload' => $eventPayload,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_AUTO_MATCH_EXECUTED',
                modelType: Reconciliation::class,
                modelId: $recon->id,
                newValues: $eventPayload,
                notes: "Auto-match rekonsiliasi {$recon->reconciliation_number}: L1={$l1MatchedCount}, L2 suggested={$l2SuggestedCount}, L3 groups={$l3SuggestedGroupsCount}.",
                userId: $actor->id,
                organizationId: $orgId
            );

            return [
                'l1_matched_count' => $l1MatchedCount,
                'l2_suggested_count' => $l2SuggestedCount,
                'l3_suggested_groups_count' => $l3SuggestedGroupsCount,
            ];
        });

        $refreshed = $this->sessionService->refreshBalances($reconciliationId, $actor);

        return [
            'reconciliation_id' => $refreshed->id,
            'reconciliation_number' => $refreshed->reconciliation_number,
            'status' => $refreshed->status,
            'l1_matched_count' => $result['l1_matched_count'],
            'l2_suggested_count' => $result['l2_suggested_count'],
            'l3_suggested_groups_count' => $result['l3_suggested_groups_count'],
            'matched_bank_total' => (string) $refreshed->matched_bank_total,
            'matched_ledger_total' => (string) $refreshed->matched_ledger_total,
            'unexplained_difference' => (string) $refreshed->unexplained_difference,
            'reconciliation' => $refreshed,
        ];
    }

    /**
     * Bounded exact BCMath subset-sum finder (2..5 items over at most 20 candidates).
     * Returns the matching subset ONLY when strictly unique (RSK-R20 Zero-Guessing).
     *
     * @param  array<int, array<string, mixed>>  $pool
     * @return array<int, array<string, mixed>>|null
     */
    private function findUniqueAggregateSubset(array $pool, string $targetAmount): ?array
    {
        usort($pool, function (array $a, array $b) {
            if ($a['delta_days'] !== $b['delta_days']) {
                return $a['delta_days'] <=> $b['delta_days'];
            }

            return bccomp($b['amount'], $a['amount'], 2);
        });

        $candidates = array_slice($pool, 0, 20);
        $n = count($candidates);
        if ($n < 2) {
            return null;
        }

        // Precompute suffix sums for branch-and-bound pruning
        $suffixSums = array_fill(0, $n + 1, '0.00');
        for ($i = $n - 1; $i >= 0; $i--) {
            $suffixSums[$i] = bcadd($suffixSums[$i + 1], $candidates[$i]['amount'], 2);
        }

        $solutions = [];
        $recurse = function (int $idx, string $currentSum, array $chosen) use (
            &$recurse,
            $candidates,
            $n,
            $suffixSums,
            $targetAmount,
            &$solutions
        ): void {
            if (count($solutions) >= 2) {
                return;
            }

            $cmp = bccomp($currentSum, $targetAmount, 2);
            if ($cmp === 0) {
                if (count($chosen) >= 2) {
                    $solutions[] = $chosen;
                }

                return;
            }

            if ($cmp > 0 || $idx >= $n || count($chosen) >= 5) {
                return;
            }

            if (bccomp(bcadd($currentSum, $suffixSums[$idx], 2), $targetAmount, 2) < 0) {
                return;
            }

            $withNext = bcadd($currentSum, $candidates[$idx]['amount'], 2);
            if (bccomp($withNext, $targetAmount, 2) <= 0) {
                $chosen[] = $candidates[$idx];
                $recurse($idx + 1, $withNext, $chosen);
                array_pop($chosen);
            }

            if (count($solutions) < 2) {
                $recurse($idx + 1, $currentSum, $chosen);
            }
        };

        $recurse(0, '0.00', []);

        return count($solutions) === 1 ? $solutions[0] : null;
    }

    private function allocateNextGroupCode(int $orgId, int $reconciliationId, int &$seq): string
    {
        do {
            $seq++;
            $code = sprintf('RMG-%04d', $seq);
        } while (
            ReconciliationMatchGroup::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconciliationId)
                ->where('group_code', $code)
                ->exists()
        );

        return $code;
    }

    /**
     * Enforces Rule R01/R02 opposite accounting direction & exact BCMath monetary equality.
     */
    private function lineMatchesDirectionAndAmount(object $journalLine, bool $bankIsCashIn, string $expectedAmount): bool
    {
        $debit = Money::of($journalLine->debit)->getAmount();
        $credit = Money::of($journalLine->credit)->getAmount();

        if ($bankIsCashIn) {
            return bccomp($debit, $expectedAmount, 2) === 0
                && bccomp($credit, '0.00', 2) === 0;
        }

        return bccomp($credit, $expectedAmount, 2) === 0
            && bccomp($debit, '0.00', 2) === 0;
    }

    private function assertTenantAndActiveActor(User $actor, int $organizationId): void
    {
        if (! $actor->is_active) {
            throw new CrossTenantViolationException("User #{$actor->id} tidak aktif.");
        }

        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Akses lintas tenant ditolak untuk organisasi #{$organizationId}.");
        }

        if (! $actor->isSuperAdmin() && $actor->organization_id !== null && (int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("User #{$actor->id} tidak terikat pada organisasi #{$organizationId}.");
        }
    }
}
