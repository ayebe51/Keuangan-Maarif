<?php

namespace App\Domain\Reconciliation\Services;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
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
use App\Domain\Reconciliation\Exceptions\AggregateMatchImbalanceException;
use App\Domain\Reconciliation\Exceptions\AlreadyReconciledTransactionException;
use App\Domain\Reconciliation\Exceptions\ImmutableReconciliationException;
use App\Domain\Reconciliation\Exceptions\InvalidReconciliationWorkflowException;
use App\Domain\Reconciliation\Exceptions\ReconciliationSelfApprovalException;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationEvent;
use App\Domain\Reconciliation\Models\ReconciliationItem;
use App\Domain\Reconciliation\Models\ReconciliationMatchGroup;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reconciliation Item Lifecycle Service (P10.3-P10.4: L2 confirm, L3 aggregate, L4 manual, & unmatch).
 *
 * Enforces canonical row locking, anti-double-matching (RSK-R02, RSK-R03), Rule R01/R02 opposite
 * direction validation (RSK-R01), posted-only GL check (RSK-R08), cross-bank isolation (RSK-R09),
 * exact BCMath L3 equality (AggregateMatchImbalanceException), and DEC-002 Maker-Checker on L4.
 */
class ReconciliationItemService
{
    public function __construct(
        protected ReconciliationLedgerResolver $ledgerResolver,
        protected ReconciliationSessionService $sessionService
    ) {}

    /**
     * Confirms a SUGGESTED match (L2/L3) into MATCHED after pessimistic row locks and full invariant checks.
     */
    public function confirmSuggestion(int $reconciliationId, int $itemId, User $actor): ReconciliationItem
    {
        DB::transaction(function () use ($reconciliationId, $itemId, $actor) {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order: 1. fiscal_periods -> 2. bank_accounts -> 3. reconciliations
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            $bankAccount = BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan tidak dapat dikonfirmasi itemnya."
                );
            }

            $item = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($item->match_group_id !== null) {
                throw new InvalidReconciliationWorkflowException(
                    "Item #{$item->id} adalah bagian dari grup aggregate L3 #{$item->match_group_id}; konfirmasi melalui confirmAggregateGroup()."
                );
            }

            if ($item->match_status !== ReconciliationMatchStatus::SUGGESTED->value) {
                throw new InvalidReconciliationWorkflowException(
                    "Item rekonsiliasi #{$item->id} berstatus '{$item->match_status}' (bukan 'suggested')."
                );
            }

            if ($item->bank_transaction_id === null || $item->journal_line_id === null) {
                throw new InvalidReconciliationWorkflowException(
                    "Item #{$item->id} harus menautkan transaksi bank dan baris jurnal untuk dikonfirmasi."
                );
            }

            // Canonical Lock Order 5 & 6: bank_transactions -> journal_lines
            $bankTx = BankTransaction::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('id', $item->bank_transaction_id)
                ->lockForUpdate()
                ->firstOrFail();

            $journalLine = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_lines.id', $item->journal_line_id)
                ->where('journal_entries.organization_id', $orgId)
                ->select(
                    'journal_lines.*',
                    'journal_entries.status as entry_status',
                    'journal_entries.entry_number'
                )
                ->lockForUpdate()
                ->first();

            if (! $journalLine) {
                throw new CrossTenantViolationException("JournalLine #{$item->journal_line_id} tidak ditemukan pada organisasi #{$orgId}.");
            }

            $coaAccount = $this->ledgerResolver->resolveBankAndCoaAccount((int) $bankAccount->id, $orgId)['coa_account'];

            $this->assertPairInvariants(
                orgId: $orgId,
                bankAccountId: (int) $bankAccount->id,
                coaAccountId: (int) $coaAccount->id,
                bankTx: $bankTx,
                journalLine: $journalLine,
                excludeItemId: $item->id
            );

            $before = $item->toArray();
            $item->match_status = ReconciliationMatchStatus::MATCHED->value;
            $item->matched_by = $actor->id;
            $item->matched_at = now();
            $item->save();

            $bankTx->reconciliation_status = BankReconciliationStatus::MATCHED;
            $bankTx->reconciliation_id = $recon->id;
            $bankTx->save();

            // Clean up any other competing suggested items or suggested L3 groups pointing to the claimed bank_tx or journal_line
            $this->cleanupCompetingSuggestions(
                orgId: $orgId,
                reconId: $recon->id,
                claimedBankIds: [(int) $bankTx->id],
                claimedLineIds: [(int) $journalLine->id],
                excludeItemId: $item->id
            );

            if ($recon->status === Reconciliation::STATUS_DRAFT) {
                $recon->status = Reconciliation::STATUS_IN_PROGRESS;
                $recon->save();
            }

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::ITEM_MATCHED,
                'actor_id' => $actor->id,
                'payload' => [
                    'item_id' => $item->id,
                    'match_level' => $item->match_level,
                    'bank_transaction_id' => $bankTx->id,
                    'journal_line_id' => $journalLine->id,
                    'amount' => (string) $item->amount,
                ],
            ]);

            AuditService::log(
                action: 'RECONCILIATION_ITEM_CONFIRMED',
                modelType: ReconciliationItem::class,
                modelId: $item->id,
                oldValues: $before,
                newValues: $item->fresh()->toArray(),
                notes: "Saran match {$item->match_level} #{$item->id} dikonfirmasi pada {$recon->reconciliation_number}.",
                userId: $actor->id,
                organizationId: $orgId
            );
        });

        $this->sessionService->refreshBalances($reconciliationId, $actor);

        return ReconciliationItem::withoutGlobalScopes()->findOrFail($itemId);
    }

    /**
     * Unmatches a previously matched or suggested item within a mutable session,
     * releasing the BankTransaction and freeing the anti-double-match unique index.
     */
    public function unmatch(int $reconciliationId, int $itemId, User $actor, string $reason): ReconciliationItem
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan pelepasan match (unmatch) wajib diisi.');
        }

        DB::transaction(function () use ($reconciliationId, $itemId, $actor, $reason) {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->first();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan item tidak dapat di-unmatch."
                );
            }

            $item = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($item->match_status === ReconciliationMatchStatus::UNMATCHED->value) {
                throw new InvalidReconciliationWorkflowException("Item rekonsiliasi #{$item->id} sudah berstatus unmatched.");
            }

            if ($item->adjustment_journal_entry_id !== null) {
                throw new InvalidReconciliationWorkflowException(
                    "Item #{$item->id} terhubung dengan jurnal penyesuaian GL (#{$item->adjustment_journal_entry_id}) dan tidak dapat di-unmatch langsung."
                );
            }

            if ($item->match_group_id !== null) {
                $group = ReconciliationMatchGroup::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('reconciliation_id', $recon->id)
                    ->where('id', $item->match_group_id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->unmatchLockedGroup($recon, $group, $actor, $reason);

                return;
            }

            $before = $item->toArray();

            if ($item->bank_transaction_id !== null) {
                $bankTx = BankTransaction::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('id', $item->bank_transaction_id)
                    ->lockForUpdate()
                    ->first();

                if ($bankTx && (int) $bankTx->reconciliation_id === (int) $recon->id) {
                    $bankTx->reconciliation_status = BankReconciliationStatus::UNRECONCILED;
                    $bankTx->reconciliation_id = null;
                    $bankTx->reconciled_at = null;
                    $bankTx->save();
                }
            }

            $item->match_status = ReconciliationMatchStatus::UNMATCHED->value;
            $item->save();

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::ITEM_UNMATCHED,
                'actor_id' => $actor->id,
                'payload' => [
                    'item_id' => $item->id,
                    'previous_status' => $before['match_status'],
                    'bank_transaction_id' => $item->bank_transaction_id,
                    'journal_line_id' => $item->journal_line_id,
                ],
                'reason' => trim($reason),
            ]);

            AuditService::log(
                action: 'RECONCILIATION_ITEM_UNMATCHED',
                modelType: ReconciliationItem::class,
                modelId: $item->id,
                oldValues: $before,
                newValues: $item->fresh()->toArray(),
                notes: "Match item #{$item->id} dilepas: {$reason}",
                userId: $actor->id,
                organizationId: $orgId
            );
        });

        $this->sessionService->refreshBalances($reconciliationId, $actor);

        return ReconciliationItem::withoutGlobalScopes()->findOrFail($itemId);
    }

    /**
     * L3 Composite/Aggregate Match (N:1, 1:N, or M:N) with pessimistic FOR UPDATE row locks
     * and exact BCMath bank_total === ledger_total equality validation.
     *
     * @param  array<int, int>  $bankTransactionIds
     * @param  array<int, int>  $journalLineIds
     */
    public function createAggregateMatch(
        int $reconciliationId,
        array $bankTransactionIds,
        array $journalLineIds,
        User $actor,
        ?string $evidence = null
    ): ReconciliationMatchGroup {
        $bankIds = array_values(array_unique(array_map('intval', $bankTransactionIds)));
        $lineIds = array_values(array_unique(array_map('intval', $journalLineIds)));
        sort($bankIds);
        sort($lineIds);

        $bankCount = count($bankIds);
        $lineCount = count($lineIds);

        if ($bankCount < 1 || $lineCount < 1) {
            throw new InvalidReconciliationWorkflowException(
                'Aggregate match L3 wajib menyertakan minimal 1 mutasi bank dan 1 baris jurnal.'
            );
        }

        if ($bankCount === 1 && $lineCount === 1) {
            throw new InvalidReconciliationWorkflowException(
                'Pasangan 1:1 bukan merupakan aggregate match L3; gunakan mekanisme pencocokan 1:1.'
            );
        }

        $groupType = match (true) {
            $bankCount >= 2 && $lineCount === 1 => ReconciliationMatchGroup::TYPE_MANY_BANK_TO_ONE_LEDGER,
            $bankCount === 1 && $lineCount >= 2 => ReconciliationMatchGroup::TYPE_ONE_BANK_TO_MANY_LEDGER,
            default => ReconciliationMatchGroup::TYPE_MANY_TO_MANY,
        };

        $groupId = DB::transaction(function () use ($reconciliationId, $bankIds, $lineIds, $groupType, $actor, $evidence): int {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order: 1. fiscal_periods -> 2. bank_accounts -> 3. reconciliations
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            $bankAccount = BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan tidak dapat membuat aggregate match."
                );
            }

            $coaAccount = $this->ledgerResolver->resolveBankAndCoaAccount((int) $bankAccount->id, $orgId)['coa_account'];

            $validated = $this->lockAndValidateAggregateSet(
                orgId: $orgId,
                bankAccountId: (int) $bankAccount->id,
                coaAccountId: (int) $coaAccount->id,
                bankIds: $bankIds,
                lineIds: $lineIds
            );

            $seq = (int) ReconciliationMatchGroup::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->count() + 1;

            while (ReconciliationMatchGroup::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('group_code', sprintf('RMG-%04d', $seq))
                ->exists()) {
                $seq++;
            }

            $groupCode = sprintf('RMG-%04d', $seq);
            $cleanEvidence = $evidence !== null && trim($evidence) !== ''
                ? trim($evidence)
                : sprintf('L3 Aggregate Match (%s): %d bank <-> %d jurnal (Rp %s)', $groupType, count($bankIds), count($lineIds), $validated['bank_total']);

            $group = ReconciliationMatchGroup::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'group_code' => $groupCode,
                'match_level' => MatchLevel::L3->value,
                'group_type' => $groupType,
                'bank_total' => $validated['bank_total'],
                'ledger_total' => $validated['ledger_total'],
                'status' => ReconciliationMatchGroup::STATUS_MATCHED,
                'evidence' => $cleanEvidence,
                'metadata' => [
                    'bank_transaction_ids' => $bankIds,
                    'journal_line_ids' => $lineIds,
                    'direction' => $validated['direction'],
                    'manual_aggregate' => true,
                ],
                'created_by' => $actor->id,
                'confirmed_by' => $actor->id,
                'confirmed_at' => now(),
            ]);

            $this->persistAggregateGroupItems(
                orgId: $orgId,
                recon: $recon,
                group: $group,
                bankTxs: $validated['bank_txs'],
                journalLines: $validated['journal_lines'],
                direction: $validated['direction'],
                actor: $actor,
                status: ReconciliationMatchStatus::MATCHED,
                evidence: $cleanEvidence,
                confidence: '1.0000'
            );

            foreach ($validated['bank_txs'] as $btx) {
                $btx->reconciliation_status = BankReconciliationStatus::MATCHED;
                $btx->reconciliation_id = $recon->id;
                $btx->save();
            }

            $this->cleanupCompetingSuggestions(
                orgId: $orgId,
                reconId: $recon->id,
                claimedBankIds: $bankIds,
                claimedLineIds: $lineIds,
                excludeGroupId: $group->id
            );

            if ($recon->status === Reconciliation::STATUS_DRAFT) {
                $recon->status = Reconciliation::STATUS_IN_PROGRESS;
                $recon->save();
            }

            $payload = [
                'match_group_id' => $group->id,
                'group_code' => $groupCode,
                'group_type' => $groupType,
                'match_level' => MatchLevel::L3->value,
                'bank_transaction_ids' => $bankIds,
                'journal_line_ids' => $lineIds,
                'bank_total' => $validated['bank_total'],
                'ledger_total' => $validated['ledger_total'],
            ];

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::ITEM_MATCHED,
                'actor_id' => $actor->id,
                'payload' => $payload,
                'reason' => $cleanEvidence,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_AGGREGATE_MATCH_CREATED',
                modelType: ReconciliationMatchGroup::class,
                modelId: $group->id,
                newValues: $group->fresh()->toArray(),
                notes: "Aggregate match L3 {$groupCode} ({$groupType}) dicocokkan pada {$recon->reconciliation_number}.",
                userId: $actor->id,
                organizationId: $orgId
            );

            return (int) $group->id;
        });

        $this->sessionService->refreshBalances($reconciliationId, $actor);

        return ReconciliationMatchGroup::withoutGlobalScopes()->with('items')->findOrFail($groupId);
    }

    /**
     * Confirms a SUGGESTED L3 ReconciliationMatchGroup into MATCHED after pessimistic locking & invariant verification.
     */
    public function confirmAggregateGroup(int $reconciliationId, int $matchGroupId, User $actor): ReconciliationMatchGroup
    {
        DB::transaction(function () use ($reconciliationId, $matchGroupId, $actor): void {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order: 1. fiscal_periods -> 2. bank_accounts -> 3. reconciliations -> 4. reconciliation_match_groups
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            $bankAccount = BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan grup L3 tidak dapat dikonfirmasi."
                );
            }

            $group = ReconciliationMatchGroup::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('id', $matchGroupId)
                ->orderBy('id')
                ->lockForUpdate()
                ->firstOrFail();

            if ($group->status !== ReconciliationMatchGroup::STATUS_SUGGESTED) {
                throw new InvalidReconciliationWorkflowException(
                    "Grup aggregate #{$group->id} ({$group->group_code}) berstatus '{$group->status}' (bukan 'suggested')."
                );
            }

            $groupItems = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('match_group_id', $group->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $bankIds = $groupItems->pluck('bank_transaction_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $lineIds = $groupItems->pluck('journal_line_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

            if (empty($bankIds) || empty($lineIds)) {
                throw new InvalidReconciliationWorkflowException(
                    "Grup aggregate {$group->group_code} tidak memiliki sumber transaksi bank dan baris jurnal yang valid."
                );
            }

            $coaAccount = $this->ledgerResolver->resolveBankAndCoaAccount((int) $bankAccount->id, $orgId)['coa_account'];
            $excludeItemIds = $groupItems->pluck('id')->map(fn ($id) => (int) $id)->all();

            $validated = $this->lockAndValidateAggregateSet(
                orgId: $orgId,
                bankAccountId: (int) $bankAccount->id,
                coaAccountId: (int) $coaAccount->id,
                bankIds: $bankIds,
                lineIds: $lineIds,
                excludeItemIds: $excludeItemIds
            );

            $before = $group->toArray();

            $group->bank_total = $validated['bank_total'];
            $group->ledger_total = $validated['ledger_total'];
            $group->status = ReconciliationMatchGroup::STATUS_MATCHED;
            $group->confirmed_by = $actor->id;
            $group->confirmed_at = now();
            $group->save();

            foreach ($groupItems as $item) {
                $item->match_status = ReconciliationMatchStatus::MATCHED->value;
                $item->matched_by = $actor->id;
                $item->matched_at = now();
                $item->save();
            }

            foreach ($validated['bank_txs'] as $btx) {
                $btx->reconciliation_status = BankReconciliationStatus::MATCHED;
                $btx->reconciliation_id = $recon->id;
                $btx->save();
            }

            $this->cleanupCompetingSuggestions(
                orgId: $orgId,
                reconId: $recon->id,
                claimedBankIds: $bankIds,
                claimedLineIds: $lineIds,
                excludeGroupId: $group->id
            );

            if ($recon->status === Reconciliation::STATUS_DRAFT) {
                $recon->status = Reconciliation::STATUS_IN_PROGRESS;
                $recon->save();
            }

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::ITEM_MATCHED,
                'actor_id' => $actor->id,
                'payload' => [
                    'match_group_id' => $group->id,
                    'group_code' => $group->group_code,
                    'group_type' => $group->group_type,
                    'match_level' => $group->match_level,
                    'bank_transaction_ids' => $bankIds,
                    'journal_line_ids' => $lineIds,
                    'bank_total' => $validated['bank_total'],
                    'ledger_total' => $validated['ledger_total'],
                ],
                'reason' => "Konfirmasi saran aggregate {$group->group_code}",
            ]);

            AuditService::log(
                action: 'RECONCILIATION_AGGREGATE_GROUP_CONFIRMED',
                modelType: ReconciliationMatchGroup::class,
                modelId: $group->id,
                oldValues: $before,
                newValues: $group->fresh()->toArray(),
                notes: "Saran aggregate L3 {$group->group_code} dikonfirmasi pada {$recon->reconciliation_number}.",
                userId: $actor->id,
                organizationId: $orgId
            );
        });

        $this->sessionService->refreshBalances($reconciliationId, $actor);

        return ReconciliationMatchGroup::withoutGlobalScopes()->with('items')->findOrFail($matchGroupId);
    }

    /**
     * Unmatches an entire L3 ReconciliationMatchGroup atomically, releasing all sibling items and BankTransactions.
     */
    public function unmatchGroup(int $reconciliationId, int $matchGroupId, User $actor, string $reason): ReconciliationMatchGroup
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan pelepasan match grup L3 (unmatch) wajib diisi.');
        }

        DB::transaction(function () use ($reconciliationId, $matchGroupId, $actor, $reason): void {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->first();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan grup tidak dapat di-unmatch."
                );
            }

            $group = ReconciliationMatchGroup::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('id', $matchGroupId)
                ->orderBy('id')
                ->lockForUpdate()
                ->firstOrFail();

            if ($group->status === ReconciliationMatchGroup::STATUS_UNMATCHED) {
                throw new InvalidReconciliationWorkflowException("Grup aggregate {$group->group_code} sudah berstatus unmatched.");
            }

            $this->unmatchLockedGroup($recon, $group, $actor, $reason);
        });

        $this->sessionService->refreshBalances($reconciliationId, $actor);

        return ReconciliationMatchGroup::withoutGlobalScopes()->with('items')->findOrFail($matchGroupId);
    }

    /**
     * L4 Manual Force Match proposal (BD-R02 & RSK-R17):
     * Requires documentary evidence >= 10 characters and enters PENDING_APPROVAL for strict Maker != Checker sign-off.
     */
    public function createManualMatch(
        int $reconciliationId,
        int $bankTransactionId,
        int $journalLineId,
        User $actor,
        string $evidence
    ): ReconciliationItem {
        $trimmedEvidence = trim($evidence);
        if (mb_strlen($trimmedEvidence) < 10) {
            throw new InvalidReconciliationWorkflowException(
                'L4 Manual Match wajib menyertakan alasan dan bukti dokumenter (evidence) minimal 10 karakter.'
            );
        }

        $itemId = DB::transaction(function () use ($reconciliationId, $bankTransactionId, $journalLineId, $actor, $trimmedEvidence): int {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            $bankAccount = BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan tidak menerima L4 manual match."
                );
            }

            $bankTx = BankTransaction::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('id', $bankTransactionId)
                ->lockForUpdate()
                ->firstOrFail();

            $journalLine = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_lines.id', $journalLineId)
                ->where('journal_entries.organization_id', $orgId)
                ->select(
                    'journal_lines.*',
                    'journal_entries.status as entry_status',
                    'journal_entries.entry_number'
                )
                ->lockForUpdate()
                ->first();

            if (! $journalLine) {
                throw new CrossTenantViolationException("JournalLine #{$journalLineId} tidak ditemukan pada organisasi #{$orgId}.");
            }

            $coaAccount = $this->ledgerResolver->resolveBankAndCoaAccount((int) $bankAccount->id, $orgId)['coa_account'];

            $this->assertPairInvariants(
                orgId: $orgId,
                bankAccountId: (int) $bankAccount->id,
                coaAccountId: (int) $coaAccount->id,
                bankTx: $bankTx,
                journalLine: $journalLine
            );

            $amount = Money::of($bankTx->amount)->getAmount();

            $item = ReconciliationItem::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'bank_transaction_id' => $bankTx->id,
                'journal_entry_id' => (int) $journalLine->journal_entry_id,
                'journal_line_id' => (int) $journalLine->id,
                'item_type' => ReconciliationItemType::MATCHED_PAIR->value,
                'reconciliation_side' => 'both',
                'match_level' => MatchLevel::L4->value,
                'match_status' => ReconciliationMatchStatus::PENDING_APPROVAL->value,
                'amount' => $amount,
                'signed_adjustment_amount' => '0.00',
                'confidence_score' => null,
                'evidence' => $trimmedEvidence,
                'match_metadata' => [
                    'match_tier' => 'L4_MANUAL_FORCE_MATCH',
                    'bank_transaction_id' => $bankTx->id,
                    'journal_entry_id' => (int) $journalLine->journal_entry_id,
                    'journal_line_id' => (int) $journalLine->id,
                    'entry_number' => $journalLine->entry_number,
                    'direction' => $bankTx->direction->value,
                    'amount' => $amount,
                ],
                'created_by' => $actor->id,
            ]);

            if ($recon->status === Reconciliation::STATUS_DRAFT) {
                $recon->status = Reconciliation::STATUS_IN_PROGRESS;
                $recon->save();
            }

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::EXCEPTION_CREATED,
                'actor_id' => $actor->id,
                'payload' => [
                    'category' => 'L4_MANUAL_MATCH',
                    'item_id' => $item->id,
                    'match_level' => MatchLevel::L4->value,
                    'bank_transaction_id' => $bankTx->id,
                    'journal_line_id' => (int) $journalLine->id,
                    'amount' => $amount,
                ],
                'reason' => $trimmedEvidence,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_MANUAL_MATCH_PROPOSED',
                modelType: ReconciliationItem::class,
                modelId: $item->id,
                newValues: $item->toArray(),
                notes: "L4 Manual Match #{$item->id} diajukan untuk persetujuan Checker pada {$recon->reconciliation_number}.",
                userId: $actor->id,
                organizationId: $orgId
            );

            return (int) $item->id;
        });

        $this->sessionService->refreshBalances($reconciliationId, $actor);

        return ReconciliationItem::withoutGlobalScopes()->findOrFail($itemId);
    }

    /**
     * Checker approval for a pending L4 Manual Force Match (DEC-002 strict Maker != Checker, zero bypass).
     */
    public function approveManualMatch(int $reconciliationId, int $itemId, User $checker): ReconciliationItem
    {
        DB::transaction(function () use ($reconciliationId, $itemId, $checker): void {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            // Canonical Lock Order
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            $bankAccount = BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan L4 manual match tidak dapat disetujui."
                );
            }

            $item = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($item->match_level !== MatchLevel::L4->value || $item->item_type !== ReconciliationItemType::MATCHED_PAIR->value) {
                throw new InvalidReconciliationWorkflowException(
                    "Item #{$item->id} bukan usulan L4 Manual Match."
                );
            }

            if ($item->match_status !== ReconciliationMatchStatus::PENDING_APPROVAL->value) {
                throw new InvalidReconciliationWorkflowException(
                    "L4 Manual Match #{$item->id} berstatus '{$item->match_status}' (bukan 'pending_approval')."
                );
            }

            // Strict Maker-Checker DEC-002 without SuperAdmin bypass
            if ($item->created_by !== null && (int) $item->created_by === (int) $checker->id) {
                throw new ReconciliationSelfApprovalException($checker->id, $recon->reconciliation_number);
            }

            $bankTx = BankTransaction::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('id', $item->bank_transaction_id)
                ->lockForUpdate()
                ->firstOrFail();

            $journalLine = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_lines.id', $item->journal_line_id)
                ->where('journal_entries.organization_id', $orgId)
                ->select(
                    'journal_lines.*',
                    'journal_entries.status as entry_status',
                    'journal_entries.entry_number'
                )
                ->lockForUpdate()
                ->first();

            if (! $journalLine) {
                throw new CrossTenantViolationException("JournalLine #{$item->journal_line_id} tidak ditemukan pada organisasi #{$orgId}.");
            }

            $coaAccount = $this->ledgerResolver->resolveBankAndCoaAccount((int) $bankAccount->id, $orgId)['coa_account'];

            $this->assertPairInvariants(
                orgId: $orgId,
                bankAccountId: (int) $bankAccount->id,
                coaAccountId: (int) $coaAccount->id,
                bankTx: $bankTx,
                journalLine: $journalLine,
                excludeItemId: $item->id
            );

            $before = $item->toArray();

            $item->match_status = ReconciliationMatchStatus::MATCHED->value;
            $item->approved_by = $checker->id;
            $item->approved_at = now();
            $item->matched_by = $checker->id;
            $item->matched_at = now();
            $item->save();

            $bankTx->reconciliation_status = BankReconciliationStatus::MATCHED;
            $bankTx->reconciliation_id = $recon->id;
            $bankTx->save();

            $this->cleanupCompetingSuggestions(
                orgId: $orgId,
                reconId: $recon->id,
                claimedBankIds: [(int) $bankTx->id],
                claimedLineIds: [(int) $journalLine->id],
                excludeItemId: $item->id
            );

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::EXCEPTION_APPROVED,
                'actor_id' => $checker->id,
                'payload' => [
                    'category' => 'L4_MANUAL_MATCH',
                    'item_id' => $item->id,
                    'bank_transaction_id' => $bankTx->id,
                    'journal_line_id' => (int) $journalLine->id,
                    'amount' => (string) $item->amount,
                ],
                'reason' => $item->evidence,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_MANUAL_MATCH_APPROVED',
                modelType: ReconciliationItem::class,
                modelId: $item->id,
                oldValues: $before,
                newValues: $item->fresh()->toArray(),
                notes: "L4 Manual Match #{$item->id} disetujui oleh Checker pada {$recon->reconciliation_number}.",
                userId: $checker->id,
                organizationId: $orgId
            );
        });

        $this->sessionService->refreshBalances($reconciliationId, $checker);

        return ReconciliationItem::withoutGlobalScopes()->findOrFail($itemId);
    }

    /**
     * Checker rejection for a pending L4 Manual Force Match with mandatory audit reason.
     */
    public function rejectManualMatch(int $reconciliationId, int $itemId, User $checker, string $reason): ReconciliationItem
    {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidReconciliationWorkflowException('Alasan penolakan L4 manual match wajib diisi.');
        }

        DB::transaction(function () use ($reconciliationId, $itemId, $checker, $trimmedReason): void {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            // Canonical Lock Order
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->first();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}'."
                );
            }

            $item = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($item->match_level !== MatchLevel::L4->value || $item->item_type !== ReconciliationItemType::MATCHED_PAIR->value) {
                throw new InvalidReconciliationWorkflowException("Item #{$item->id} bukan usulan L4 Manual Match.");
            }

            if ($item->match_status !== ReconciliationMatchStatus::PENDING_APPROVAL->value) {
                throw new InvalidReconciliationWorkflowException("L4 Manual Match #{$item->id} berstatus '{$item->match_status}'.");
            }

            if ($item->created_by !== null && (int) $item->created_by === (int) $checker->id) {
                throw new ReconciliationSelfApprovalException($checker->id, $recon->reconciliation_number);
            }

            $before = $item->toArray();

            $item->match_status = ReconciliationMatchStatus::REJECTED->value;
            $item->rejection_reason = $trimmedReason;
            $item->save();

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::EXCEPTION_REJECTED,
                'actor_id' => $checker->id,
                'payload' => [
                    'category' => 'L4_MANUAL_MATCH',
                    'item_id' => $item->id,
                ],
                'reason' => $trimmedReason,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_MANUAL_MATCH_REJECTED',
                modelType: ReconciliationItem::class,
                modelId: $item->id,
                oldValues: $before,
                newValues: $item->fresh()->toArray(),
                notes: "L4 Manual Match #{$item->id} ditolak oleh Checker: {$trimmedReason}",
                userId: $checker->id,
                organizationId: $orgId
            );
        });

        $this->sessionService->refreshBalances($reconciliationId, $checker);

        return ReconciliationItem::withoutGlobalScopes()->findOrFail($itemId);
    }

    /**
     * Locks BankTransactions and JournalLines in canonical ORDER BY id FOR UPDATE order,
     * checks tenant/bank/COA/POSTED invariants, enforces uniform Rule R01/R02 direction,
     * prevents double-matching, and enforces exact BCMath equality.
     *
     * @param  array<int, int>  $bankIds
     * @param  array<int, int>  $lineIds
     * @param  array<int, int>  $excludeItemIds
     * @return array<string, mixed>
     */
    protected function lockAndValidateAggregateSet(
        int $orgId,
        int $bankAccountId,
        int $coaAccountId,
        array $bankIds,
        array $lineIds,
        array $excludeItemIds = []
    ): array {
        // Canonical Lock Order 5: bank_transactions ORDER BY id FOR UPDATE
        $bankTxs = BankTransaction::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->whereIn('id', $bankIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($bankTxs->count() !== count($bankIds)) {
            throw new CrossTenantViolationException(
                'Sebagian transaksi bank tidak ditemukan atau berada di luar organisasi aktif.'
            );
        }

        // Canonical Lock Order 6: journal_lines ORDER BY id FOR UPDATE
        $journalLines = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $orgId)
            ->whereIn('journal_lines.id', $lineIds)
            ->select(
                'journal_lines.*',
                'journal_entries.status as entry_status',
                'journal_entries.entry_number'
            )
            ->orderBy('journal_lines.id')
            ->lockForUpdate()
            ->get();

        if ($journalLines->count() !== count($lineIds)) {
            throw new CrossTenantViolationException(
                'Sebagian baris jurnal tidak ditemukan atau berada di luar organisasi aktif.'
            );
        }

        $firstDirection = null;
        $bankTotal = '0.00';

        foreach ($bankTxs as $btx) {
            if ((int) $btx->bank_account_id !== $bankAccountId) {
                throw new InvalidReconciliationWorkflowException(
                    "BankTransaction #{$btx->id} tidak sesuai dengan rekening bank sesi rekonsiliasi."
                );
            }

            if ($btx->reconciliation_status === BankReconciliationStatus::EXCLUDED) {
                throw new InvalidReconciliationWorkflowException(
                    "BankTransaction #{$btx->id} berstatus excluded dan tidak dapat diagregasi."
                );
            }

            $dir = $btx->direction->value;
            if ($firstDirection === null) {
                $firstDirection = $dir;
            } elseif ($firstDirection !== $dir) {
                throw new InvalidReconciliationWorkflowException(
                    'Aggregate match L3 tidak boleh mencampur mutasi bank IN dan OUT dalam satu grup.'
                );
            }

            $bankTotal = bcadd($bankTotal, Money::of($btx->amount)->getAmount(), 2);
        }

        $isCashIn = $firstDirection === 'IN';
        $ledgerTotal = '0.00';

        foreach ($journalLines as $jl) {
            if ((int) $jl->account_id !== $coaAccountId) {
                throw new InvalidReconciliationWorkflowException(
                    "Baris jurnal #{$jl->id} tidak menggunakan akun COA bank terkait (#{$coaAccountId})."
                );
            }

            if ($jl->bank_account_id !== null && (int) $jl->bank_account_id !== $bankAccountId) {
                throw new InvalidReconciliationWorkflowException(
                    "Baris jurnal #{$jl->id} terikat pada rekening bank lain (#{$jl->bank_account_id})."
                );
            }

            if (! in_array((string) $jl->entry_status, [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED], true)) {
                throw new InvalidReconciliationWorkflowException(
                    "Hanya jurnal berstatus POSTED/REVERSED yang boleh dicocokkan (diterima: {$jl->entry_status})."
                );
            }

            $debitAmt = Money::of($jl->debit)->getAmount();
            $creditAmt = Money::of($jl->credit)->getAmount();

            if ($isCashIn) {
                if (bccomp($debitAmt, '0.00', 2) <= 0 || bccomp($creditAmt, '0.00', 2) !== 0) {
                    throw new InvalidReconciliationWorkflowException(
                        "Pelanggaran Rule R01 pada grup L3: seluruh baris jurnal wajib bersaldo DEBIT (> 0.00) untuk mutasi bank IN (baris #{$jl->id})."
                    );
                }
                $ledgerTotal = bcadd($ledgerTotal, $debitAmt, 2);
            } else {
                if (bccomp($creditAmt, '0.00', 2) <= 0 || bccomp($debitAmt, '0.00', 2) !== 0) {
                    throw new InvalidReconciliationWorkflowException(
                        "Pelanggaran Rule R02 pada grup L3: seluruh baris jurnal wajib bersaldo CREDIT (> 0.00) untuk mutasi bank OUT (baris #{$jl->id})."
                    );
                }
                $ledgerTotal = bcadd($ledgerTotal, $creditAmt, 2);
            }
        }

        // Anti-double-matching checks across BOTH 1:1 and L3 items
        $claimedBank = DB::table('reconciliation_items')
            ->where('organization_id', $orgId)
            ->whereIn('bank_transaction_id', $bankIds)
            ->whereIn('match_status', [ReconciliationMatchStatus::MATCHED->value, ReconciliationMatchStatus::APPROVED_EXCEPTION->value])
            ->when(! empty($excludeItemIds), fn ($q) => $q->whereNotIn('id', $excludeItemIds))
            ->first(['bank_transaction_id']);

        if ($claimedBank) {
            throw new AlreadyReconciledTransactionException('bank_transaction', (int) $claimedBank->bank_transaction_id);
        }

        $claimedLine = DB::table('reconciliation_items')
            ->where('organization_id', $orgId)
            ->whereIn('journal_line_id', $lineIds)
            ->whereIn('match_status', [ReconciliationMatchStatus::MATCHED->value, ReconciliationMatchStatus::APPROVED_EXCEPTION->value])
            ->when(! empty($excludeItemIds), fn ($q) => $q->whereNotIn('id', $excludeItemIds))
            ->first(['journal_line_id']);

        if ($claimedLine) {
            throw new AlreadyReconciledTransactionException('journal_line', (int) $claimedLine->journal_line_id);
        }

        if (bccomp($bankTotal, $ledgerTotal, 2) !== 0) {
            throw new AggregateMatchImbalanceException($bankTotal, $ledgerTotal);
        }

        return [
            'bank_txs' => $bankTxs,
            'journal_lines' => $journalLines,
            'direction' => $firstDirection,
            'bank_total' => $bankTotal,
            'ledger_total' => $ledgerTotal,
        ];
    }

    /**
     * Persists linked ReconciliationItem rows for an N:1, 1:N, or M:N aggregate group.
     *
     * @param  Collection<int, BankTransaction>  $bankTxs
     * @param  Collection<int, object>  $journalLines
     */
    protected function persistAggregateGroupItems(
        int $orgId,
        Reconciliation $recon,
        ReconciliationMatchGroup $group,
        $bankTxs,
        $journalLines,
        string $direction,
        User $actor,
        ReconciliationMatchStatus $status,
        string $evidence,
        string $confidence
    ): void {
        $isCashIn = $direction === 'IN';
        $matchedBy = $status === ReconciliationMatchStatus::MATCHED ? $actor->id : null;
        $matchedAt = $status === ReconciliationMatchStatus::MATCHED ? now() : null;

        if ($group->group_type === ReconciliationMatchGroup::TYPE_MANY_BANK_TO_ONE_LEDGER) {
            $jl = $journalLines->first();
            foreach ($bankTxs as $btx) {
                ReconciliationItem::create([
                    'organization_id' => $orgId,
                    'reconciliation_id' => $recon->id,
                    'match_group_id' => $group->id,
                    'bank_transaction_id' => $btx->id,
                    'journal_entry_id' => (int) $jl->journal_entry_id,
                    'journal_line_id' => (int) $jl->id,
                    'item_type' => ReconciliationItemType::MATCHED_PAIR->value,
                    'reconciliation_side' => 'both',
                    'match_level' => $group->match_level,
                    'match_status' => $status->value,
                    'amount' => Money::of($btx->amount)->getAmount(),
                    'signed_adjustment_amount' => '0.00',
                    'confidence_score' => $confidence,
                    'evidence' => $evidence,
                    'match_metadata' => [
                        'group_code' => $group->group_code,
                        'group_type' => $group->group_type,
                    ],
                    'matched_by' => $matchedBy,
                    'matched_at' => $matchedAt,
                    'created_by' => $actor->id,
                ]);
            }

            return;
        }

        if ($group->group_type === ReconciliationMatchGroup::TYPE_ONE_BANK_TO_MANY_LEDGER) {
            $btx = $bankTxs->first();
            foreach ($journalLines as $jl) {
                $jlAmt = $isCashIn ? Money::of($jl->debit)->getAmount() : Money::of($jl->credit)->getAmount();
                ReconciliationItem::create([
                    'organization_id' => $orgId,
                    'reconciliation_id' => $recon->id,
                    'match_group_id' => $group->id,
                    'bank_transaction_id' => $btx->id,
                    'journal_entry_id' => (int) $jl->journal_entry_id,
                    'journal_line_id' => (int) $jl->id,
                    'item_type' => ReconciliationItemType::MATCHED_PAIR->value,
                    'reconciliation_side' => 'both',
                    'match_level' => $group->match_level,
                    'match_status' => $status->value,
                    'amount' => $jlAmt,
                    'signed_adjustment_amount' => '0.00',
                    'confidence_score' => $confidence,
                    'evidence' => $evidence,
                    'match_metadata' => [
                        'group_code' => $group->group_code,
                        'group_type' => $group->group_type,
                    ],
                    'matched_by' => $matchedBy,
                    'matched_at' => $matchedAt,
                    'created_by' => $actor->id,
                ]);
            }

            return;
        }

        // MANY_TO_MANY: component rows satisfy chk_ri_source_present & deduplicated ledger resolver sums
        foreach ($bankTxs as $btx) {
            ReconciliationItem::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'match_group_id' => $group->id,
                'bank_transaction_id' => $btx->id,
                'journal_entry_id' => null,
                'journal_line_id' => null,
                'item_type' => ReconciliationItemType::MATCHED_PAIR->value,
                'reconciliation_side' => 'bank',
                'match_level' => $group->match_level,
                'match_status' => $status->value,
                'amount' => Money::of($btx->amount)->getAmount(),
                'signed_adjustment_amount' => '0.00',
                'confidence_score' => $confidence,
                'evidence' => $evidence,
                'match_metadata' => [
                    'group_code' => $group->group_code,
                    'group_type' => $group->group_type,
                    'component' => 'bank',
                ],
                'matched_by' => $matchedBy,
                'matched_at' => $matchedAt,
                'created_by' => $actor->id,
            ]);
        }

        foreach ($journalLines as $jl) {
            $jlAmt = $isCashIn ? Money::of($jl->debit)->getAmount() : Money::of($jl->credit)->getAmount();
            ReconciliationItem::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'match_group_id' => $group->id,
                'bank_transaction_id' => null,
                'journal_entry_id' => (int) $jl->journal_entry_id,
                'journal_line_id' => (int) $jl->id,
                'item_type' => ReconciliationItemType::MATCHED_PAIR->value,
                'reconciliation_side' => 'book',
                'match_level' => $group->match_level,
                'match_status' => $status->value,
                'amount' => $jlAmt,
                'signed_adjustment_amount' => '0.00',
                'confidence_score' => $confidence,
                'evidence' => $evidence,
                'match_metadata' => [
                    'group_code' => $group->group_code,
                    'group_type' => $group->group_type,
                    'component' => 'book',
                ],
                'matched_by' => $matchedBy,
                'matched_at' => $matchedAt,
                'created_by' => $actor->id,
            ]);
        }
    }

    protected function unmatchLockedGroup(
        Reconciliation $recon,
        ReconciliationMatchGroup $group,
        User $actor,
        string $reason
    ): void {
        $orgId = (int) $recon->organization_id;
        $beforeGroup = $group->toArray();

        $items = ReconciliationItem::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('reconciliation_id', $recon->id)
            ->where('match_group_id', $group->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $bankIds = $items->pluck('bank_transaction_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        if (! empty($bankIds)) {
            $bankTxs = BankTransaction::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->whereIn('id', $bankIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($bankTxs as $btx) {
                if ((int) $btx->reconciliation_id === (int) $recon->id) {
                    $btx->reconciliation_status = BankReconciliationStatus::UNRECONCILED;
                    $btx->reconciliation_id = null;
                    $btx->reconciled_at = null;
                    $btx->save();
                }
            }
        }

        foreach ($items as $item) {
            if ($item->match_status !== ReconciliationMatchStatus::UNMATCHED->value) {
                $item->match_status = ReconciliationMatchStatus::UNMATCHED->value;
                $item->save();
            }
        }

        $group->status = ReconciliationMatchGroup::STATUS_UNMATCHED;
        $group->save();

        ReconciliationEvent::create([
            'organization_id' => $orgId,
            'reconciliation_id' => $recon->id,
            'event_type' => ReconciliationEventType::ITEM_UNMATCHED,
            'actor_id' => $actor->id,
            'payload' => [
                'match_group_id' => $group->id,
                'group_code' => $group->group_code,
                'previous_status' => $beforeGroup['status'],
                'bank_transaction_ids' => $bankIds,
            ],
            'reason' => trim($reason),
        ]);

        AuditService::log(
            action: 'RECONCILIATION_AGGREGATE_GROUP_UNMATCHED',
            modelType: ReconciliationMatchGroup::class,
            modelId: $group->id,
            oldValues: $beforeGroup,
            newValues: $group->fresh()->toArray(),
            notes: "Grup aggregate L3 {$group->group_code} di-unmatch: {$reason}",
            userId: $actor->id,
            organizationId: $orgId
        );
    }

    /**
     * Cleans up any competing SUGGESTED items and SUGGESTED L3 groups referencing newly claimed rows.
     *
     * @param  array<int, int>  $claimedBankIds
     * @param  array<int, int>  $claimedLineIds
     */
    public function cleanupCompetingSuggestions(
        int $orgId,
        int $reconId,
        array $claimedBankIds,
        array $claimedLineIds,
        ?int $excludeItemId = null,
        ?int $excludeGroupId = null
    ): void {
        if (empty($claimedBankIds) && empty($claimedLineIds)) {
            return;
        }

        $competing = ReconciliationItem::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('reconciliation_id', $reconId)
            ->where('match_status', ReconciliationMatchStatus::SUGGESTED->value)
            ->when($excludeItemId !== null, fn ($q) => $q->where('id', '!=', $excludeItemId))
            ->where(function ($q) use ($claimedBankIds, $claimedLineIds) {
                if (! empty($claimedBankIds)) {
                    $q->whereIn('bank_transaction_id', $claimedBankIds);
                }
                if (! empty($claimedLineIds)) {
                    $method = empty($claimedBankIds) ? 'whereIn' : 'orWhereIn';
                    $q->{$method}('journal_line_id', $claimedLineIds);
                }
            })
            ->get(['id', 'match_group_id']);

        $groupIdsToRemove = $competing->pluck('match_group_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $excludeGroupId === null || $id !== $excludeGroupId)
            ->unique()
            ->values()
            ->all();

        if (! empty($groupIdsToRemove)) {
            // Release any OTHER bank_transactions that were marked 'suggested' solely due to this now-stale suggested L3 group
            $otherSuggestedBankIds = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconId)
                ->whereIn('match_group_id', $groupIdsToRemove)
                ->whereNotNull('bank_transaction_id')
                ->pluck('bank_transaction_id')
                ->map(fn ($id) => (int) $id)
                ->diff($claimedBankIds)
                ->values()
                ->all();

            ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconId)
                ->whereIn('match_group_id', $groupIdsToRemove)
                ->delete();

            ReconciliationMatchGroup::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconId)
                ->whereIn('id', $groupIdsToRemove)
                ->where('status', ReconciliationMatchGroup::STATUS_SUGGESTED)
                ->delete();

            if (! empty($otherSuggestedBankIds)) {
                DB::table('bank_transactions')
                    ->where('organization_id', $orgId)
                    ->where('reconciliation_id', $reconId)
                    ->whereIn('id', $otherSuggestedBankIds)
                    ->where('reconciliation_status', BankReconciliationStatus::SUGGESTED->value)
                    ->update([
                        'reconciliation_status' => BankReconciliationStatus::UNRECONCILED->value,
                        'reconciliation_id' => null,
                        'updated_at' => now(),
                    ]);
            }
        }

        $standaloneItemIds = $competing->whereNull('match_group_id')->pluck('id')->all();
        if (! empty($standaloneItemIds)) {
            ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconId)
                ->whereIn('id', $standaloneItemIds)
                ->delete();
        }
    }

    /**
     * Shared domain invariant validator for 1:1 BankTransaction <-> JournalLine pairs.
     */
    protected function assertPairInvariants(
        int $orgId,
        int $bankAccountId,
        int $coaAccountId,
        BankTransaction $bankTx,
        object $journalLine,
        ?int $excludeItemId = null
    ): void {
        if ((int) $bankTx->organization_id !== $orgId || (int) $bankTx->bank_account_id !== $bankAccountId) {
            throw new InvalidReconciliationWorkflowException(
                "BankTransaction #{$bankTx->id} tidak sesuai dengan rekening bank atau organisasi rekonsiliasi."
            );
        }

        if ($bankTx->reconciliation_status === BankReconciliationStatus::EXCLUDED) {
            throw new InvalidReconciliationWorkflowException(
                "BankTransaction #{$bankTx->id} berstatus excluded dan tidak dapat dicocokkan."
            );
        }

        if ((int) $journalLine->account_id !== $coaAccountId) {
            throw new InvalidReconciliationWorkflowException(
                "Baris jurnal #{$journalLine->id} tidak menggunakan akun COA bank terkait (#{$coaAccountId})."
            );
        }

        if ($journalLine->bank_account_id !== null && (int) $journalLine->bank_account_id !== $bankAccountId) {
            throw new InvalidReconciliationWorkflowException(
                "Baris jurnal #{$journalLine->id} terikat pada rekening bank lain (#{$journalLine->bank_account_id})."
            );
        }

        if (! in_array((string) $journalLine->entry_status, [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED], true)) {
            throw new InvalidReconciliationWorkflowException(
                "Hanya jurnal berstatus POSTED/REVERSED yang boleh dicocokkan (diterima: {$journalLine->entry_status})."
            );
        }

        $btxAmt = Money::of($bankTx->amount)->getAmount();
        $debitAmt = Money::of($journalLine->debit)->getAmount();
        $creditAmt = Money::of($journalLine->credit)->getAmount();

        if ($bankTx->isCashIn()) {
            if (bccomp($debitAmt, $btxAmt, 2) !== 0 || bccomp($creditAmt, '0.00', 2) !== 0) {
                throw new InvalidReconciliationWorkflowException(
                    "Pelanggaran Rule R01: BankTransaction IN (Rp {$btxAmt}) wajib dicocokkan dengan JournalLine DEBIT senilai Rp {$btxAmt}."
                );
            }
        } else {
            if (bccomp($creditAmt, $btxAmt, 2) !== 0 || bccomp($debitAmt, '0.00', 2) !== 0) {
                throw new InvalidReconciliationWorkflowException(
                    "Pelanggaran Rule R02: BankTransaction OUT (Rp {$btxAmt}) wajib dicocokkan dengan JournalLine CREDIT senilai Rp {$btxAmt}."
                );
            }
        }

        // Anti-double-matching checks (RSK-R02 & RSK-R03)
        $btxClaimed = DB::table('reconciliation_items')
            ->where('organization_id', $orgId)
            ->where('bank_transaction_id', $bankTx->id)
            ->whereIn('match_status', [ReconciliationMatchStatus::MATCHED->value, ReconciliationMatchStatus::APPROVED_EXCEPTION->value])
            ->when($excludeItemId !== null, fn ($q) => $q->where('id', '!=', $excludeItemId))
            ->exists();

        if ($btxClaimed) {
            throw new AlreadyReconciledTransactionException('bank_transaction', $bankTx->id);
        }

        $jlClaimed = DB::table('reconciliation_items')
            ->where('organization_id', $orgId)
            ->where('journal_line_id', $journalLine->id)
            ->whereIn('match_status', [ReconciliationMatchStatus::MATCHED->value, ReconciliationMatchStatus::APPROVED_EXCEPTION->value])
            ->when($excludeItemId !== null, fn ($q) => $q->where('id', '!=', $excludeItemId))
            ->exists();

        if ($jlClaimed) {
            throw new AlreadyReconciledTransactionException('journal_line', (int) $journalLine->id);
        }
    }

    protected function assertTenantAndActiveActor(User $actor, int $organizationId): void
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
