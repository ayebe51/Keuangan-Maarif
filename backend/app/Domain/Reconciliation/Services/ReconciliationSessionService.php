<?php

namespace App\Domain\Reconciliation\Services;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\DTOs\ReconciliationBalanceSummaryDTO;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\ReconciliationEventType;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Exceptions\DuplicateBankReconciliationException;
use App\Domain\Reconciliation\Exceptions\ImmutableReconciliationException;
use App\Domain\Reconciliation\Exceptions\InvalidReconciliationWorkflowException;
use App\Domain\Reconciliation\Exceptions\ReconciliationImbalanceException;
use App\Domain\Reconciliation\Exceptions\ReconciliationSelfApprovalException;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationEvent;
use App\Domain\Reconciliation\Models\ReconciliationItem;
use App\Domain\Reconciliation\Models\ReconciliationMatchGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Bank Reconciliation Session Lifecycle Engine (Subphase P10.2 core: create, refreshBalances, cancel).
 *
 * Enforces canonical lock ordering (fiscal_periods -> bank_accounts -> reconciliations),
 * duplicate active session prevention (HTTP 409), idempotency keys, and append-only event stream.
 */
class ReconciliationSessionService
{
    public function __construct(
        protected ReconciliationNumberAllocator $numberAllocator,
        protected ReconciliationLedgerResolver $ledgerResolver
    ) {}

    /**
     * Creates a new Bank Reconciliation session in DRAFT status with initial Statement & GL snapshots.
     *
     * @param array{
     *     organization_id?: int,
     *     bank_account_id: int,
     *     fiscal_period_id: int,
     *     reconciliation_date?: string|null,
     *     statement_opening_balance?: string|null,
     *     statement_ending_balance?: string|null,
     *     notes?: string|null
     * } $data
     */
    public function create(array $data, User $actor, ?string $idempotencyKey = null): Reconciliation
    {
        return DB::transaction(function () use ($data, $actor, $idempotencyKey) {
            $orgId = isset($data['organization_id'])
                ? (int) $data['organization_id']
                : (TenantContext::hasTenant() ? (int) TenantContext::getTenantId() : (int) $actor->organization_id);

            $this->assertTenantAndActiveActor($actor, $orgId);

            if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
                $existing = Reconciliation::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('idempotency_key', trim($idempotencyKey))
                    ->first();

                if ($existing) {
                    return $existing->fresh(['bankAccount', 'fiscalPeriod', 'createdBy']);
                }
            }

            // Canonical Lock Order 1: fiscal_periods
            $period = FiscalPeriod::withoutGlobalScopes()
                ->where('id', (int) $data['fiscal_period_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $period->organization_id !== $orgId) {
                throw new CrossTenantViolationException(
                    "FiscalPeriod #{$period->id} berada di organisasi lain."
                );
            }

            if ($period->isClosed()) {
                throw new ClosedFiscalPeriodException(
                    $period->end_date->format('Y-m-d'),
                    $period->status,
                    "Tidak dapat membuat sesi rekonsiliasi baru untuk periode '{$period->code}' yang berstatus '{$period->status}'."
                );
            }

            // Canonical Lock Order 2: bank_accounts
            $bankAccount = BankAccount::withoutGlobalScopes()
                ->where('id', (int) $data['bank_account_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $bankAccount->organization_id !== $orgId) {
                throw new CrossTenantViolationException(
                    "BankAccount #{$bankAccount->id} berada di organisasi lain."
                );
            }

            if (! $bankAccount->is_active) {
                throw new InvalidReconciliationWorkflowException(
                    "Rekening bank '{$bankAccount->account_number}' berstatus non-aktif dan tidak dapat direkonsiliasi."
                );
            }

            // Prevent duplicate active/completed reconciliation session for same (org, bank_account, fiscal_period)
            $duplicate = Reconciliation::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('bank_account_id', $bankAccount->id)
                ->where('fiscal_period_id', $period->id)
                ->whereIn('status', [
                    Reconciliation::STATUS_DRAFT,
                    Reconciliation::STATUS_IN_PROGRESS,
                    Reconciliation::STATUS_PENDING_APPROVAL,
                    Reconciliation::STATUS_COMPLETED,
                ])
                ->lockForUpdate()
                ->first();

            if ($duplicate) {
                throw new DuplicateBankReconciliationException($bankAccount->id, $period->id);
            }

            $periodStart = $period->start_date->format('Y-m-d');
            $periodEnd = $period->end_date->format('Y-m-d');
            $reconciliationDate = $data['reconciliation_date'] ?? $periodEnd;

            $explicitOpening = array_key_exists('statement_opening_balance', $data) && $data['statement_opening_balance'] !== null
                ? Money::of($data['statement_opening_balance'])->getAmount()
                : null;
            $explicitEnding = array_key_exists('statement_ending_balance', $data) && $data['statement_ending_balance'] !== null
                ? Money::of($data['statement_ending_balance'])->getAmount()
                : null;

            $summary = $this->ledgerResolver->computeSummary(
                organizationId: $orgId,
                bankAccountId: $bankAccount->id,
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                statementOpeningBalance: $explicitOpening,
                explicitStatementEndingBalance: $explicitEnding
            );

            $recNumber = $this->numberAllocator->allocate($orgId, $reconciliationDate);

            $reconciliation = Reconciliation::create([
                'organization_id' => $orgId,
                'bank_account_id' => $bankAccount->id,
                'fiscal_period_id' => $period->id,
                'reconciliation_number' => $recNumber,
                'reconciliation_date' => $reconciliationDate,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'statement_opening_balance' => $summary->statementOpeningBalance,
                'statement_total_debits' => $summary->statementTotalDebits,
                'statement_total_credits' => $summary->statementTotalCredits,
                'bank_balance' => $summary->statementEndingBalance,
                'ledger_opening_balance' => $summary->ledgerOpeningBalance,
                'ledger_total_debits' => $summary->ledgerTotalDebits,
                'ledger_total_credits' => $summary->ledgerTotalCredits,
                'book_balance' => $summary->ledgerEndingBalance,
                'difference' => $summary->rawDifference,
                'matched_bank_total' => $summary->matchedBankTotal,
                'matched_ledger_total' => $summary->matchedLedgerTotal,
                'reconciling_items_net' => $summary->reconcilingItemsNet,
                'unexplained_difference' => $summary->unexplainedDifference,
                'status' => Reconciliation::STATUS_DRAFT,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                'idempotency_key' => $idempotencyKey !== null && trim($idempotencyKey) !== '' ? trim($idempotencyKey) : null,
            ]);

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $reconciliation->id,
                'event_type' => ReconciliationEventType::SESSION_CREATED,
                'actor_id' => $actor->id,
                'payload' => $summary->toArray(),
                'reason' => $data['notes'] ?? null,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_SESSION_CREATED',
                modelType: Reconciliation::class,
                modelId: $reconciliation->id,
                newValues: $reconciliation->toArray(),
                notes: "Sesi rekonsiliasi {$recNumber} dibuat untuk rekening {$bankAccount->account_number} periode {$period->code}.",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $reconciliation->fresh(['bankAccount', 'fiscalPeriod', 'createdBy']);
        });
    }

    /**
     * Recomputes Statement & GL Ledger balances plus reconciling item totals for an active session.
     * Preserves explicit statement_ending_balance unless $recomputeStatementFromRows is true.
     */
    public function refreshBalances(
        int $reconciliationId,
        ?User $actor = null,
        ?string $overrideStatementEndingBalance = null,
        bool $recomputeStatementFromRows = false
    ): Reconciliation {
        return DB::transaction(function () use ($reconciliationId, $actor, $overrideStatementEndingBalance, $recomputeStatementFromRows) {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;

            if ($actor !== null) {
                $this->assertTenantAndActiveActor($actor, $orgId);
            } elseif (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                throw new CrossTenantViolationException("Akses lintas tenant ditolak untuk organisasi #{$orgId}.");
            }

            // Canonical Lock Order: 1. fiscal_periods -> 2. bank_accounts -> 3. reconciliations
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->first();

            $reconciliation = Reconciliation::withoutGlobalScopes()
                ->where('id', $reconciliationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($reconciliation->isCompleted()) {
                throw new ImmutableReconciliationException($reconciliation->reconciliation_number);
            }

            if (! $reconciliation->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$reconciliation->reconciliation_number} berstatus '{$reconciliation->status}' dan tidak dapat direfresh."
                );
            }

            $explicitEnding = $overrideStatementEndingBalance !== null
                ? Money::of($overrideStatementEndingBalance)->getAmount()
                : ($recomputeStatementFromRows ? null : (string) $reconciliation->bank_balance);

            $summary = $this->ledgerResolver->computeSummary(
                organizationId: $orgId,
                bankAccountId: (int) $reconciliation->bank_account_id,
                periodStart: $reconciliation->period_start->format('Y-m-d'),
                periodEnd: $reconciliation->period_end->format('Y-m-d'),
                statementOpeningBalance: (string) $reconciliation->statement_opening_balance,
                explicitStatementEndingBalance: $explicitEnding,
                reconciliationId: $reconciliation->id
            );

            $before = $reconciliation->toArray();

            $reconciliation->statement_total_debits = $summary->statementTotalDebits;
            $reconciliation->statement_total_credits = $summary->statementTotalCredits;
            $reconciliation->bank_balance = $summary->statementEndingBalance;
            $reconciliation->ledger_opening_balance = $summary->ledgerOpeningBalance;
            $reconciliation->ledger_total_debits = $summary->ledgerTotalDebits;
            $reconciliation->ledger_total_credits = $summary->ledgerTotalCredits;
            $reconciliation->book_balance = $summary->ledgerEndingBalance;
            $reconciliation->difference = $summary->rawDifference;
            $reconciliation->matched_bank_total = $summary->matchedBankTotal;
            $reconciliation->matched_ledger_total = $summary->matchedLedgerTotal;
            $reconciliation->reconciling_items_net = $summary->reconcilingItemsNet;
            $reconciliation->unexplained_difference = $summary->unexplainedDifference;
            $reconciliation->save();

            if ($actor !== null) {
                AuditService::log(
                    action: 'RECONCILIATION_BALANCES_REFRESHED',
                    modelType: Reconciliation::class,
                    modelId: $reconciliation->id,
                    oldValues: $before,
                    newValues: $reconciliation->fresh()->toArray(),
                    notes: "Saldo rekonsiliasi {$reconciliation->reconciliation_number} dihitung ulang (unexplained_difference = Rp {$summary->unexplainedDifference}).",
                    userId: $actor->id,
                    organizationId: $orgId
                );
            }

            return $reconciliation->fresh(['bankAccount', 'fiscalPeriod', 'items']);
        });
    }

    /**
     * Cancels a mutable Reconciliation session, releasing all locked bank_transactions and items cleanly.
     */
    public function cancel(int $reconciliationId, User $actor, string $reason): Reconciliation
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan pembatalan sesi rekonsiliasi wajib diisi.');
        }

        return DB::transaction(function () use ($reconciliationId, $actor, $reason) {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->first();

            $reconciliation = Reconciliation::withoutGlobalScopes()
                ->where('id', $reconciliationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($reconciliation->isCompleted()) {
                throw new ImmutableReconciliationException(
                    $reconciliation->reconciliation_number,
                    "Rekonsiliasi {$reconciliation->reconciliation_number} sudah final (completed) dan tidak dapat dibatalkan."
                );
            }

            if (! $reconciliation->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$reconciliation->reconciliation_number} berstatus '{$reconciliation->status}' dan tidak dapat dibatalkan."
                );
            }

            $before = $reconciliation->toArray();

            // Release any linked bank_transactions locked by this session
            DB::table('bank_transactions')
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconciliation->id)
                ->update([
                    'reconciliation_status' => BankReconciliationStatus::UNRECONCILED->value,
                    'reconciliation_id' => null,
                    'reconciled_at' => null,
                    'updated_at' => now(),
                ]);

            ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconciliation->id)
                ->update(['match_status' => 'unmatched']);

            $reconciliation->status = Reconciliation::STATUS_CANCELLED;
            $reconciliation->save();

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $reconciliation->id,
                'event_type' => ReconciliationEventType::CANCELLED,
                'actor_id' => $actor->id,
                'payload' => ['previous_status' => $before['status']],
                'reason' => trim($reason),
            ]);

            AuditService::log(
                action: 'RECONCILIATION_SESSION_CANCELLED',
                modelType: Reconciliation::class,
                modelId: $reconciliation->id,
                oldValues: $before,
                newValues: $reconciliation->fresh()->toArray(),
                notes: "Sesi rekonsiliasi {$reconciliation->reconciliation_number} dibatalkan: {$reason}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $reconciliation->fresh();
        });
    }

    /**
     * Submits a balanced reconciliation session with 0 pending exceptions for Checker approval.
     */
    public function submit(int $reconciliationId, User $actor): Reconciliation
    {
        return DB::transaction(function () use ($reconciliationId, $actor) {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order: 1. fiscal_periods -> 2. bank_accounts -> 3. reconciliations
            $period = FiscalPeriod::withoutGlobalScopes()
                ->where('id', $probe->fiscal_period_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($period->isClosed()) {
                throw new ClosedFiscalPeriodException(
                    $period->end_date->format('Y-m-d'),
                    $period->status,
                    "Periode fiskal '{$period->code}' berstatus '{$period->status}'; rekonsiliasi tidak dapat disubmit."
                );
            }

            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();

            $reconciliation = Reconciliation::withoutGlobalScopes()
                ->where('id', $reconciliationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($reconciliation->isCompleted()) {
                throw new ImmutableReconciliationException($reconciliation->reconciliation_number);
            }

            if (! $reconciliation->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$reconciliation->reconciliation_number} berstatus '{$reconciliation->status}' dan tidak dapat disubmit."
                );
            }

            // Refresh live summary under lock before validating gates
            $summary = $this->applyLiveSummary($reconciliation, $orgId);

            if ($summary->pendingExceptionsCount > 0) {
                throw new InvalidReconciliationWorkflowException(
                    "Masih terdapat {$summary->pendingExceptionsCount} usulan manual/exception yang berstatus pending; wajib disetujui atau ditolak terlebih dahulu."
                );
            }

            if (bccomp($summary->unexplainedDifference, '0.00', 2) !== 0) {
                throw new ReconciliationImbalanceException(
                    $reconciliation->reconciliation_number,
                    $summary->unexplainedDifference
                );
            }

            $before = $reconciliation->toArray();

            $reconciliation->status = Reconciliation::STATUS_PENDING_APPROVAL;
            $reconciliation->submitted_by = $actor->id;
            $reconciliation->submitted_at = now();
            $reconciliation->save();

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $reconciliation->id,
                'event_type' => ReconciliationEventType::SUBMITTED,
                'actor_id' => $actor->id,
                'payload' => $summary->toArray(),
            ]);

            AuditService::log(
                action: 'RECONCILIATION_SUBMITTED',
                modelType: Reconciliation::class,
                modelId: $reconciliation->id,
                oldValues: $before,
                newValues: $reconciliation->fresh()->toArray(),
                notes: "Sesi rekonsiliasi {$reconciliation->reconciliation_number} disubmit untuk persetujuan Checker.",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $reconciliation->fresh(['bankAccount', 'fiscalPeriod', 'createdBy', 'submittedBy']);
        });
    }

    /**
     * Checker approval & immutable finalization (COMPLETED).
     * Enforces DEC-002 (Maker != Checker & Submitter != Checker without SuperAdmin bypass),
     * unexplained_difference === 0.00, 0 pending exceptions, and OPEN fiscal period.
     */
    public function approveAndFinalize(int $reconciliationId, User $checker): Reconciliation
    {
        return DB::transaction(function () use ($reconciliationId, $checker) {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            // Canonical Lock Order 1: fiscal_periods (deadlock & closePeriod race prevention)
            $period = FiscalPeriod::withoutGlobalScopes()
                ->where('id', $probe->fiscal_period_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($period->isClosed()) {
                throw new ClosedFiscalPeriodException(
                    $period->end_date->format('Y-m-d'),
                    $period->status,
                    "Periode fiskal '{$period->code}' berstatus '{$period->status}'; rekonsiliasi tidak dapat difinalisasi."
                );
            }

            // Canonical Lock Order 2: bank_accounts
            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();

            // Canonical Lock Order 3: reconciliations
            $reconciliation = Reconciliation::withoutGlobalScopes()
                ->where('id', $reconciliationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($reconciliation->isCompleted()) {
                throw new ImmutableReconciliationException($reconciliation->reconciliation_number);
            }

            if ($reconciliation->status !== Reconciliation::STATUS_PENDING_APPROVAL) {
                throw new InvalidReconciliationWorkflowException(
                    "Hanya sesi berstatus 'pending_approval' yang dapat difinalisasi (status saat ini: '{$reconciliation->status}')."
                );
            }

            // Strict Maker-Checker DEC-002 without SuperAdmin bypass
            if (
                ($reconciliation->created_by !== null && (int) $reconciliation->created_by === (int) $checker->id)
                || ($reconciliation->submitted_by !== null && (int) $reconciliation->submitted_by === (int) $checker->id)
            ) {
                throw new ReconciliationSelfApprovalException($checker->id, $reconciliation->reconciliation_number);
            }

            // Canonical Lock Order 4 & 5: match_groups, items, and bank_transactions
            $items = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconciliation->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $summary = $this->applyLiveSummary($reconciliation, $orgId);

            if ($summary->pendingExceptionsCount > 0) {
                throw new InvalidReconciliationWorkflowException(
                    "Finalisasi ditolak: masih terdapat {$summary->pendingExceptionsCount} exception/manual match berstatus pending."
                );
            }

            if (bccomp($summary->unexplainedDifference, '0.00', 2) !== 0) {
                throw new ReconciliationImbalanceException(
                    $reconciliation->reconciliation_number,
                    $summary->unexplainedDifference
                );
            }

            // Clean up any leftover unconfirmed SUGGESTED items/groups BEFORE setting status = completed
            // (PG trigger trg_reconciliation_items_lock_on_completed blocks any mutation once completed)
            $suggestedBankIds = $items
                ->where('match_status', ReconciliationMatchStatus::SUGGESTED->value)
                ->pluck('bank_transaction_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconciliation->id)
                ->where('match_status', ReconciliationMatchStatus::SUGGESTED->value)
                ->delete();

            ReconciliationMatchGroup::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconciliation->id)
                ->where('status', ReconciliationMatchGroup::STATUS_SUGGESTED)
                ->delete();

            if (! empty($suggestedBankIds)) {
                DB::table('bank_transactions')
                    ->where('organization_id', $orgId)
                    ->where('reconciliation_id', $reconciliation->id)
                    ->whereIn('id', $suggestedBankIds)
                    ->where('reconciliation_status', BankReconciliationStatus::SUGGESTED->value)
                    ->update([
                        'reconciliation_status' => BankReconciliationStatus::UNRECONCILED->value,
                        'reconciliation_id' => null,
                        'updated_at' => now(),
                    ]);
            }

            // Lock all matched bank transactions permanently as RECONCILED
            $matchedBankIds = $items
                ->where('match_status', ReconciliationMatchStatus::MATCHED->value)
                ->pluck('bank_transaction_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            if (! empty($matchedBankIds)) {
                DB::table('bank_transactions')
                    ->where('organization_id', $orgId)
                    ->whereIn('id', $matchedBankIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id']);

                DB::table('bank_transactions')
                    ->where('organization_id', $orgId)
                    ->whereIn('id', $matchedBankIds)
                    ->update([
                        'reconciliation_status' => BankReconciliationStatus::RECONCILED->value,
                        'reconciliation_id' => $reconciliation->id,
                        'reconciled_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            $before = $reconciliation->toArray();

            $reconciliation->status = Reconciliation::STATUS_COMPLETED;
            $reconciliation->completed_by = $checker->id;
            $reconciliation->completed_at = now();
            $reconciliation->save();

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $reconciliation->id,
                'event_type' => ReconciliationEventType::COMPLETED,
                'actor_id' => $checker->id,
                'payload' => $summary->toArray(),
            ]);

            AuditService::log(
                action: 'RECONCILIATION_COMPLETED',
                modelType: Reconciliation::class,
                modelId: $reconciliation->id,
                oldValues: $before,
                newValues: $reconciliation->fresh()->toArray(),
                notes: "Rekonsiliasi bank {$reconciliation->reconciliation_number} disetujui dan difinalisasi (COMPLETED).",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $reconciliation->fresh(['bankAccount', 'fiscalPeriod', 'createdBy', 'submittedBy', 'completedBy', 'items']);
        });
    }

    /**
     * Checker rejection of a PENDING_APPROVAL reconciliation session with mandatory audit reason.
     */
    public function reject(int $reconciliationId, User $checker, string $reason): Reconciliation
    {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidReconciliationWorkflowException('Alasan penolakan sesi rekonsiliasi wajib diisi.');
        }

        return DB::transaction(function () use ($reconciliationId, $checker, $trimmedReason) {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            // Canonical Lock Order
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->first();

            $reconciliation = Reconciliation::withoutGlobalScopes()
                ->where('id', $reconciliationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($reconciliation->isCompleted()) {
                throw new ImmutableReconciliationException($reconciliation->reconciliation_number);
            }

            if ($reconciliation->status !== Reconciliation::STATUS_PENDING_APPROVAL) {
                throw new InvalidReconciliationWorkflowException(
                    "Hanya sesi berstatus 'pending_approval' yang dapat ditolak (status saat ini: '{$reconciliation->status}')."
                );
            }

            if (
                ($reconciliation->created_by !== null && (int) $reconciliation->created_by === (int) $checker->id)
                || ($reconciliation->submitted_by !== null && (int) $reconciliation->submitted_by === (int) $checker->id)
            ) {
                throw new ReconciliationSelfApprovalException($checker->id, $reconciliation->reconciliation_number);
            }

            $before = $reconciliation->toArray();

            $reconciliation->status = Reconciliation::STATUS_REJECTED;
            $reconciliation->rejected_by = $checker->id;
            $reconciliation->rejected_at = now();
            $reconciliation->rejection_reason = $trimmedReason;
            $reconciliation->save();

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $reconciliation->id,
                'event_type' => ReconciliationEventType::REJECTED,
                'actor_id' => $checker->id,
                'payload' => ['previous_status' => $before['status']],
                'reason' => $trimmedReason,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_REJECTED',
                modelType: Reconciliation::class,
                modelId: $reconciliation->id,
                oldValues: $before,
                newValues: $reconciliation->fresh()->toArray(),
                notes: "Sesi rekonsiliasi {$reconciliation->reconciliation_number} ditolak: {$trimmedReason}",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $reconciliation->fresh(['bankAccount', 'fiscalPeriod', 'rejectedBy']);
        });
    }

    /**
     * Reopens a COMPLETED reconciliation session with mandatory audit reason (>= 10 chars)
     * ONLY while the linked fiscal period remains OPEN (BD-R03 & RSK-R18).
     */
    public function reopen(int $reconciliationId, User $actor, string $reason): Reconciliation
    {
        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 10) {
            throw new InvalidReconciliationWorkflowException(
                'Pembukaan kembali rekonsiliasi completed (reopen) wajib menyertakan alasan audit minimal 10 karakter.'
            );
        }

        return DB::transaction(function () use ($reconciliationId, $actor, $trimmedReason) {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order 1: fiscal_periods (RSK-R18 closed period guard)
            $period = FiscalPeriod::withoutGlobalScopes()
                ->where('id', $probe->fiscal_period_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($period->isClosed()) {
                throw new ClosedFiscalPeriodException(
                    $period->end_date->format('Y-m-d'),
                    $period->status,
                    "Tidak diizinkan me-reopen rekonsiliasi {$probe->reconciliation_number}: periode fiskal '{$period->code}' sudah berstatus '{$period->status}'."
                );
            }

            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->first();

            $reconciliation = Reconciliation::withoutGlobalScopes()
                ->where('id', $reconciliationId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $reconciliation->isCompleted()) {
                throw new InvalidReconciliationWorkflowException(
                    "Hanya sesi rekonsiliasi berstatus 'completed' yang dapat di-reopen (status saat ini: '{$reconciliation->status}')."
                );
            }

            $before = $reconciliation->toArray();

            // Clear finalization markers before setting status -> in_progress
            $reconciliation->status = Reconciliation::STATUS_IN_PROGRESS;
            $reconciliation->submitted_by = null;
            $reconciliation->submitted_at = null;
            $reconciliation->completed_by = null;
            $reconciliation->completed_at = null;
            $reconciliation->reopened_by = $actor->id;
            $reconciliation->reopened_at = now();
            $reconciliation->reopen_reason = $trimmedReason;
            $reconciliation->save();

            // Downgrade RECONCILED bank rows back to MATCHED so active items can be edited safely
            DB::table('bank_transactions')
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $reconciliation->id)
                ->where('reconciliation_status', BankReconciliationStatus::RECONCILED->value)
                ->update([
                    'reconciliation_status' => BankReconciliationStatus::MATCHED->value,
                    'reconciled_at' => null,
                    'updated_at' => now(),
                ]);

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $reconciliation->id,
                'event_type' => ReconciliationEventType::REOPENED,
                'actor_id' => $actor->id,
                'payload' => [
                    'previous_status' => $before['status'],
                    'previous_completed_by' => $before['completed_by'],
                ],
                'reason' => $trimmedReason,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_REOPENED',
                modelType: Reconciliation::class,
                modelId: $reconciliation->id,
                oldValues: $before,
                newValues: $reconciliation->fresh()->toArray(),
                notes: "Rekonsiliasi {$reconciliation->reconciliation_number} dibuka kembali (reopen): {$trimmedReason}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $reconciliation->fresh(['bankAccount', 'fiscalPeriod', 'reopenedBy', 'items']);
        });
    }

    private function applyLiveSummary(Reconciliation $reconciliation, int $orgId): ReconciliationBalanceSummaryDTO
    {
        $summary = $this->ledgerResolver->computeSummary(
            organizationId: $orgId,
            bankAccountId: (int) $reconciliation->bank_account_id,
            periodStart: $reconciliation->period_start->format('Y-m-d'),
            periodEnd: $reconciliation->period_end->format('Y-m-d'),
            statementOpeningBalance: (string) $reconciliation->statement_opening_balance,
            explicitStatementEndingBalance: (string) $reconciliation->bank_balance,
            reconciliationId: $reconciliation->id
        );

        $reconciliation->statement_total_debits = $summary->statementTotalDebits;
        $reconciliation->statement_total_credits = $summary->statementTotalCredits;
        $reconciliation->bank_balance = $summary->statementEndingBalance;
        $reconciliation->ledger_opening_balance = $summary->ledgerOpeningBalance;
        $reconciliation->ledger_total_debits = $summary->ledgerTotalDebits;
        $reconciliation->ledger_total_credits = $summary->ledgerTotalCredits;
        $reconciliation->book_balance = $summary->ledgerEndingBalance;
        $reconciliation->difference = $summary->rawDifference;
        $reconciliation->matched_bank_total = $summary->matchedBankTotal;
        $reconciliation->matched_ledger_total = $summary->matchedLedgerTotal;
        $reconciliation->reconciling_items_net = $summary->reconcilingItemsNet;
        $reconciliation->unexplained_difference = $summary->unexplainedDifference;
        $reconciliation->save();

        return $summary;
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
