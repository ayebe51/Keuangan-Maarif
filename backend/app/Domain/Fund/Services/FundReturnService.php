<?php

namespace App\Domain\Fund\Services;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundReturnStatus;
use App\Domain\Fund\Exceptions\ExcessiveFundReturnException;
use App\Domain\Fund\Exceptions\FundSelfApprovalException;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Exceptions\NegativeFundBalanceException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Models\FundReturn;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * GL-Integrated Fund Return (LPJ Sisa Dana) Engine.
 * Strictly binds every return to a posted FundRealization (anti-phantom return RSK-F03),
 * posts Dr 11xx (Bank/Cash) / Cr 21xx (Fund Control) via Single Accounting Core,
 * and supports return-then-redisburse (RSK-F04) with safe reversal guards (RSK-F18).
 */
class FundReturnService
{
    public function __construct(
        protected FundService $fundService,
        protected FundSubledgerService $subledgerService,
        protected FundNumberAllocator $numberAllocator,
        protected JournalPostingService $journalPostingService,
        protected FiscalPeriodService $fiscalPeriodService,
        protected AccountMappingResolver $accountMappingResolver
    ) {}

    /**
     * Creates a DRAFT FundReturn (0 GL entries, 0 subledger entries, 0 balance mutation).
     */
    public function createDraft(array $data, User $maker, ?string $idempotencyKey = null): FundReturn
    {
        return DB::transaction(function () use ($data, $maker, $idempotencyKey) {
            $orgId = (int) $data['organization_id'];
            $this->assertTenantAndActiveActor($maker, $orgId);

            $idemKey = $idempotencyKey ? trim($idempotencyKey) : ($data['idempotency_key'] ?? null);
            if ($idemKey !== null && $idemKey !== '') {
                $existing = FundReturn::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('idempotency_key', $idemKey)
                    ->first();
                if ($existing) {
                    return $existing->fresh(['fund.account', 'allocation', 'realization', 'bankAccount', 'counterparty']);
                }
            } else {
                $idemKey = null;
            }

            $realization = FundRealization::withoutGlobalScopes()
                ->where('id', (int) $data['fund_realization_id'])
                ->lockForUpdate()
                ->first();

            if (! $realization || (int) $realization->organization_id !== $orgId) {
                throw new CrossTenantViolationException('FundRealization tidak ditemukan atau lintas organisasi.');
            }

            if (! $realization->isPosted()) {
                throw new InvalidFundWorkflowStateException(
                    "Pengembalian dana hanya dapat dibuat terhadap realisasi berstatus 'posted'. Status {$realization->realization_number}: '{$realization->status}'."
                );
            }

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $realization->fund_allocation_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $allocation->isActive()) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi dana {$allocation->allocation_number} berstatus '{$allocation->status}' dan tidak aktif."
                );
            }

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $realization->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $fund->isActive()) {
                throw new InvalidFundWorkflowStateException("Fund '{$fund->code}' tidak aktif.");
            }

            $this->fundService->validateControlAccount((int) $fund->account_id, $orgId);

            $amount = Money::of($data['amount']);
            if (! $amount->isPositive()) {
                throw new InvalidArgumentException('Nominal pengembalian (amount) harus lebih besar dari nol.');
            }

            // Anti-Phantom Return Guard (RSK-F03)
            $returnable = Money::of($realization->returnable_amount);
            if ($amount->isGreaterThan($returnable)) {
                throw new ExcessiveFundReturnException(
                    realizationNumber: $realization->realization_number,
                    attemptedAmount: $amount->getAmount(),
                    returnableAmount: $returnable->getAmount()
                );
            }

            $returnDate = (string) ($data['return_date'] ?? now()->format('Y-m-d'));
            $period = $this->fiscalPeriodService->ensureDateInOpenPeriod($returnDate, $orgId);

            $bankAccount = BankAccount::withoutGlobalScopes()->find((int) $data['bank_account_id']);
            if (! $bankAccount || (int) $bankAccount->organization_id !== $orgId) {
                throw new CrossTenantViolationException('BankAccount tidak ditemukan atau lintas organisasi.');
            }
            $this->accountMappingResolver->resolveBankAccount($bankAccount, $orgId);

            $counterpartyId = $realization->counterparty_id ? (int) $realization->counterparty_id : null;
            if (! empty($data['counterparty_id'])) {
                $cp = Counterparty::withoutGlobalScopes()->find((int) $data['counterparty_id']);
                if (! $cp || (int) $cp->organization_id !== $orgId) {
                    throw new CrossTenantViolationException('Counterparty tidak ditemukan atau lintas organisasi.');
                }
                $counterpartyId = $cp->id;
            }

            $businessTxId = null;
            if (! empty($data['business_transaction_id'])) {
                $bt = BusinessTransaction::withoutGlobalScopes()->find((int) $data['business_transaction_id']);
                if (! $bt || (int) $bt->organization_id !== $orgId) {
                    throw new CrossTenantViolationException('BusinessTransaction tidak ditemukan atau lintas organisasi.');
                }
                if (strtoupper((string) $bt->direction) !== 'IN') {
                    throw new InvalidArgumentException("BusinessTransaction #{$bt->id} harus berarah 'IN' untuk pengembalian dana.");
                }
                $this->assertNoPostedReturnForBusinessTransaction($orgId, $bt->id);
                $businessTxId = $bt->id;
            }

            $reason = trim((string) ($data['reason'] ?? ''));
            if ($reason === '') {
                throw new InvalidArgumentException('Alasan / keterangan LPJ pengembalian dana wajib diisi.');
            }

            $returnNumber = $this->numberAllocator->allocate(
                organizationId: $orgId,
                prefix: 'FRT',
                date: $returnDate,
                table: 'fund_returns',
                column: 'return_number'
            );

            $fundReturn = FundReturn::create([
                'organization_id' => $orgId,
                'fund_id' => $fund->id,
                'fund_allocation_id' => $allocation->id,
                'fund_realization_id' => $realization->id,
                'fiscal_period_id' => $period->id,
                'return_number' => $returnNumber,
                'return_date' => $returnDate,
                'counterparty_id' => $counterpartyId,
                'bank_account_id' => $bankAccount->id,
                'business_transaction_id' => $businessTxId,
                'amount' => $amount->getAmount(),
                'reason' => $reason,
                'reference_document' => $data['reference_document'] ?? null,
                'status' => FundReturnStatus::DRAFT->value,
                'created_by' => $maker->id,
                'idempotency_key' => $idemKey,
            ]);

            AuditService::log(
                action: 'FUND_RETURN_DRAFT_CREATED',
                modelType: FundReturn::class,
                modelId: $fundReturn->id,
                newValues: $fundReturn->toArray(),
                notes: "Draf pengembalian {$fundReturn->return_number} sebesar Rp {$amount->getAmount()} terhadap {$realization->realization_number}.",
                userId: $maker->id,
                organizationId: $orgId
            );

            return $fundReturn->fresh(['fund.account', 'allocation', 'realization', 'bankAccount', 'counterparty']);
        });
    }

    /**
     * Submits a DRAFT/REJECTED FundReturn for Checker approval (0 GL impact).
     */
    public function submit(int $returnId, User $maker): FundReturn
    {
        return DB::transaction(function () use ($returnId, $maker) {
            $fundReturn = FundReturn::withoutGlobalScopes()
                ->where('id', $returnId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $fundReturn->organization_id;
            $this->assertTenantAndActiveActor($maker, $orgId);

            if (! in_array($fundReturn->status, [FundReturn::STATUS_DRAFT, FundReturn::STATUS_REJECTED], true)) {
                throw new InvalidFundWorkflowStateException(
                    "Pengembalian {$fundReturn->return_number} berstatus '{$fundReturn->status}' dan tidak dapat diajukan."
                );
            }

            $before = $fundReturn->toArray();
            $fundReturn->status = FundReturn::STATUS_PENDING_APPROVAL;
            $fundReturn->submitted_at = now();
            $fundReturn->rejected_by = null;
            $fundReturn->rejected_at = null;
            $fundReturn->rejection_reason = null;
            $fundReturn->save();

            AuditService::log(
                action: 'FUND_RETURN_SUBMITTED',
                modelType: FundReturn::class,
                modelId: $fundReturn->id,
                oldValues: $before,
                newValues: $fundReturn->fresh()->toArray(),
                userId: $maker->id,
                organizationId: $orgId
            );

            return $fundReturn->fresh(['fund.account', 'allocation', 'realization', 'bankAccount', 'counterparty']);
        });
    }

    /**
     * Approves a PENDING_APPROVAL FundReturn (strict DEC-002 Maker != Checker, ZERO SuperAdmin bypass),
     * posts Dr 11xx (Bank/Cash) / Cr 21xx (Fund Control) via JournalPostingService,
     * updates FundRealization & FundAllocation atomically, and appends immutable RETURN_POSTED entry.
     */
    public function approveAndPost(int $returnId, User $checker, ?string $postingDate = null): FundReturn
    {
        return DB::transaction(function () use ($returnId, $checker, $postingDate) {
            $probe = FundReturn::withoutGlobalScopes()->findOrFail($returnId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            $effectiveDate = $postingDate ?? ($probe->return_date ? $probe->return_date->format('Y-m-d') : now()->format('Y-m-d'));

            // Canonical Lock Order: 1. fiscal_periods -> 2. funds -> 3. fund_allocations -> 4. fund_realizations -> 5. fund_returns
            $period = $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveDate, $orgId, lockForUpdate: true);

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $probe->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $probe->fund_allocation_id)
                ->lockForUpdate()
                ->firstOrFail();

            $realization = FundRealization::withoutGlobalScopes()
                ->where('id', $probe->fund_realization_id)
                ->lockForUpdate()
                ->firstOrFail();

            $fundReturn = FundReturn::withoutGlobalScopes()
                ->where('id', $returnId)
                ->lockForUpdate()
                ->firstOrFail();

            // Strict Maker-Checker (DEC-002 — ZERO SuperAdmin bypass)
            if ((int) $fundReturn->created_by === (int) $checker->id) {
                throw new FundSelfApprovalException(
                    actorId: (int) $checker->id,
                    documentNumber: $fundReturn->return_number
                );
            }

            if (! $fundReturn->isPendingApproval()) {
                throw new InvalidFundWorkflowStateException(
                    "Pengembalian {$fundReturn->return_number} berstatus '{$fundReturn->status}' (harus 'pending_approval' untuk disetujui)."
                );
            }

            if (! $fund->isActive() || ! $allocation->isActive() || ! $realization->isPosted()) {
                throw new InvalidFundWorkflowStateException(
                    "Fund '{$fund->code}', alokasi {$allocation->allocation_number}, atau realisasi {$realization->realization_number} tidak aktif/terposting."
                );
            }

            if ($fundReturn->business_transaction_id !== null) {
                $this->assertNoPostedReturnForBusinessTransaction($orgId, (int) $fundReturn->business_transaction_id);
            }

            // Re-verify Anti-Phantom Return (RSK-F03) under pessimistic lock
            $amt = Money::of($fundReturn->amount);
            $returnable = Money::of($realization->returnable_amount);
            if ($amt->isGreaterThan($returnable)) {
                throw new ExcessiveFundReturnException(
                    realizationNumber: $realization->realization_number,
                    attemptedAmount: $amt->getAmount(),
                    returnableAmount: $returnable->getAmount()
                );
            }

            $controlAccount = $this->fundService->validateControlAccount((int) $fund->account_id, $orgId);
            $bankAccount = BankAccount::withoutGlobalScopes()->findOrFail($fundReturn->bank_account_id);
            $bankGlAccount = $this->accountMappingResolver->resolveBankAccount($bankAccount, $orgId);
            $maker = User::withoutGlobalScopes()->findOrFail($fundReturn->created_by);

            // 1. Create Draft Journal via Single Accounting Core: Dr 11xx (Bank/Cash) / Cr 21xx (Fund Control)
            $draft = $this->journalPostingService->createDraft([
                'organization_id' => $orgId,
                'entry_date' => $effectiveDate,
                'entry_type' => JournalEntry::TYPE_RECEIPT,
                'reference' => $fundReturn->return_number,
                'description' => "Pengembalian sisa dana {$fundReturn->return_number} ({$realization->realization_number}): {$fundReturn->reason}",
                'lines' => [
                    [
                        'account_id' => $bankGlAccount->id,
                        'debit' => $amt->getAmount(),
                        'credit' => '0.00',
                        'description' => "Penerimaan pengembalian dana pada {$bankAccount->account_name} ({$fundReturn->return_number})",
                        'bank_account_id' => $bankAccount->id,
                    ],
                    [
                        'account_id' => $controlAccount->id,
                        'debit' => '0.00',
                        'credit' => $amt->getAmount(),
                        'description' => "Pengembalian saldo dana {$fund->code} ({$fundReturn->return_number})",
                        'fund_id' => $fund->id,
                        'counterparty_id' => $fundReturn->counterparty_id,
                    ],
                ],
            ], $maker);

            // 2. Link Canonical JournalEntrySource
            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $draft->id,
                'source_type' => JournalEntrySource::TYPE_FUND_RETURN,
                'source_id' => $fundReturn->id,
                'business_transaction_id' => $fundReturn->business_transaction_id,
                'leg_role' => JournalEntrySource::ROLE_PRIMARY,
            ]);

            // 3. Post Journal via Single Accounting Core
            $postedJournal = $this->journalPostingService->post($draft, $checker);

            // 4. Atomically update Realization & Allocation returned_amount
            $realization->returned_amount = Money::of($realization->returned_amount)->add($amt)->getAmount();
            $realization->save();

            $allocation->returned_amount = Money::of($allocation->returned_amount)->add($amt)->getAmount();
            $allocation->save();

            // 5. Update FundReturn state
            $before = $fundReturn->toArray();
            $fundReturn->fiscal_period_id = $period->id;
            $fundReturn->return_date = $effectiveDate;
            $fundReturn->status = FundReturn::STATUS_POSTED;
            $fundReturn->approved_by = $checker->id;
            $fundReturn->approved_at = now();
            $fundReturn->posted_journal_entry_id = $postedJournal->id;
            $fundReturn->save();

            // 6. Append immutable RETURN_POSTED entry to fund_ledger_entries
            $this->subledgerService->recordReturnPosted($fundReturn, $postedJournal->id, $checker);

            AuditService::log(
                action: 'FUND_RETURN_APPROVED_AND_POSTED',
                modelType: FundReturn::class,
                modelId: $fundReturn->id,
                oldValues: $before,
                newValues: $fundReturn->fresh()->toArray(),
                notes: "Pengembalian {$fundReturn->return_number} disetujui dan diposting ke GL ({$postedJournal->entry_number}).",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $fundReturn->fresh(['fund.account', 'allocation', 'realization', 'bankAccount', 'counterparty', 'postedJournalEntry.lines']);
        });
    }

    /**
     * Rejects a PENDING_APPROVAL FundReturn (0 GL impact).
     */
    public function reject(int $returnId, User $checker, string $reason): FundReturn
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan penolakan pengembalian dana wajib diisi.');
        }

        return DB::transaction(function () use ($returnId, $checker, $reason) {
            $fundReturn = FundReturn::withoutGlobalScopes()
                ->where('id', $returnId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $fundReturn->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            if ((int) $fundReturn->created_by === (int) $checker->id) {
                throw new FundSelfApprovalException(
                    actorId: (int) $checker->id,
                    documentNumber: $fundReturn->return_number
                );
            }

            if (! $fundReturn->isPendingApproval()) {
                throw new InvalidFundWorkflowStateException(
                    "Pengembalian {$fundReturn->return_number} berstatus '{$fundReturn->status}' dan tidak dapat ditolak."
                );
            }

            $before = $fundReturn->toArray();
            $fundReturn->status = FundReturn::STATUS_REJECTED;
            $fundReturn->rejected_by = $checker->id;
            $fundReturn->rejected_at = now();
            $fundReturn->rejection_reason = trim($reason);
            $fundReturn->save();

            AuditService::log(
                action: 'FUND_RETURN_REJECTED',
                modelType: FundReturn::class,
                modelId: $fundReturn->id,
                oldValues: $before,
                newValues: $fundReturn->fresh()->toArray(),
                notes: "Pengembalian {$fundReturn->return_number} ditolak: {$reason}",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $fundReturn->fresh();
        });
    }

    /**
     * Cancels a DRAFT/REJECTED FundReturn (0 GL impact).
     */
    public function cancel(int $returnId, User $actor, ?string $reason = null): FundReturn
    {
        return DB::transaction(function () use ($returnId, $actor, $reason) {
            $fundReturn = FundReturn::withoutGlobalScopes()
                ->where('id', $returnId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $fundReturn->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            if (! in_array($fundReturn->status, [FundReturn::STATUS_DRAFT, FundReturn::STATUS_REJECTED], true)) {
                throw new InvalidFundWorkflowStateException(
                    "Hanya pengembalian berstatus 'draft' atau 'rejected' yang dapat dibatalkan. Gunakan reverse() untuk pengembalian terposting."
                );
            }

            $before = $fundReturn->toArray();
            $fundReturn->status = FundReturn::STATUS_CANCELLED;
            $fundReturn->save();

            AuditService::log(
                action: 'FUND_RETURN_CANCELLED',
                modelType: FundReturn::class,
                modelId: $fundReturn->id,
                oldValues: $before,
                newValues: $fundReturn->fresh()->toArray(),
                notes: $reason ?: "Draf pengembalian {$fundReturn->return_number} dibatalkan.",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $fundReturn->fresh();
        });
    }

    /**
     * Reverses a POSTED FundReturn via JournalPostingService::reverse().
     * Blocked if the returned funds have already been re-disbursed or committed (available < return.amount).
     */
    public function reverse(int $returnId, User $actor, string $reason, ?string $reversalDate = null): FundReturn
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan reversal pengembalian dana wajib diisi.');
        }

        return DB::transaction(function () use ($returnId, $actor, $reason, $reversalDate) {
            $probe = FundReturn::withoutGlobalScopes()->findOrFail($returnId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            $effectiveReversalDate = $reversalDate ?? now()->format('Y-m-d');

            // Canonical Lock Order: 1. fiscal_periods -> 2. funds -> 3. fund_allocations -> 4. fund_realizations -> 5. fund_returns
            $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveReversalDate, $orgId, lockForUpdate: true);

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $probe->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $probe->fund_allocation_id)
                ->lockForUpdate()
                ->firstOrFail();

            $realization = FundRealization::withoutGlobalScopes()
                ->where('id', $probe->fund_realization_id)
                ->lockForUpdate()
                ->firstOrFail();

            $fundReturn = FundReturn::withoutGlobalScopes()
                ->where('id', $returnId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $fundReturn->isPosted() || $fundReturn->posted_journal_entry_id === null) {
                throw new InvalidFundWorkflowStateException(
                    "Pengembalian {$fundReturn->return_number} tidak dalam status terposting dan tidak dapat direverse."
                );
            }

            // Anti-Negative Available Guard: cannot reverse return if returned cash was already re-disbursed/committed!
            $amt = Money::of($fundReturn->amount);
            $available = Money::of($allocation->available_amount);
            if ($amt->isGreaterThan($available)) {
                throw new NegativeFundBalanceException(
                    fundCode: $fund->code,
                    attemptedAmount: $amt->getAmount(),
                    availableAmount: $available->getAmount(),
                    message: "Pengembalian {$fundReturn->return_number} sebesar Rp {$amt->getAmount()} tidak dapat direverse karena dana hasil pengembalian sudah terpakai/dikomitmenkan (saldo tersedia saat ini: Rp {$available->getAmount()})."
                );
            }

            $postedEntry = JournalEntry::withoutGlobalScopes()->findOrFail($fundReturn->posted_journal_entry_id);

            $reversalEntry = $this->journalPostingService->reverse(
                $postedEntry,
                $actor,
                $effectiveReversalDate,
                "Reversal pengembalian {$fundReturn->return_number}: {$reason}"
            );

            $realization->returned_amount = Money::of($realization->returned_amount)->subtract($amt)->getAmount();
            $realization->save();

            $allocation->returned_amount = Money::of($allocation->returned_amount)->subtract($amt)->getAmount();
            $allocation->save();

            $before = $fundReturn->toArray();
            $fundReturn->status = FundReturn::STATUS_REVERSED;
            $fundReturn->reversal_journal_entry_id = $reversalEntry->id;
            $fundReturn->reversed_by = $actor->id;
            $fundReturn->reversed_at = now();
            $fundReturn->reversal_reason = trim($reason);
            $fundReturn->save();

            // Append immutable RETURN_REVERSED entry
            $this->subledgerService->recordReturnReversed(
                fundReturn: $fundReturn,
                reversalJournalEntryId: $reversalEntry->id,
                reversalDate: $effectiveReversalDate,
                reason: $reason,
                actor: $actor
            );

            AuditService::log(
                action: 'FUND_RETURN_REVERSED',
                modelType: FundReturn::class,
                modelId: $fundReturn->id,
                oldValues: $before,
                newValues: $fundReturn->fresh()->toArray(),
                notes: "Pengembalian {$fundReturn->return_number} direverse ({$reversalEntry->entry_number}): {$reason}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $fundReturn->fresh(['fund.account', 'allocation', 'realization', 'postedJournalEntry', 'reversalJournalEntry.lines']);
        });
    }

    private function assertNoPostedReturnForBusinessTransaction(int $organizationId, int $businessTransactionId): void
    {
        $exists = FundReturn::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('business_transaction_id', $businessTransactionId)
            ->where('status', FundReturn::STATUS_POSTED)
            ->exists();

        if ($exists) {
            throw new InvalidFundWorkflowStateException(
                "BusinessTransaction #{$businessTransactionId} sudah memiliki pengembalian dana terposting."
            );
        }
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
