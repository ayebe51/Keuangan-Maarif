<?php

namespace App\Domain\Fund\Services;

use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundCommitmentStatus;
use App\Domain\Fund\Exceptions\FundCommitmentExceededException;
use App\Domain\Fund\Exceptions\FundSelfApprovalException;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Exceptions\NegativeFundBalanceException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundCommitment;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Non-GL Fund Commitment (Encumbrance) Engine.
 * Reserves available balance on an active FundAllocation without generating General Ledger entries,
 * enforcing strict Maker-Checker (DEC-002), canonical pessimistic row locking, and append-only memo subledger.
 */
class FundCommitmentService
{
    public function __construct(
        protected FundSubledgerService $subledgerService,
        protected FundNumberAllocator $numberAllocator,
        protected FiscalPeriodService $fiscalPeriodService
    ) {}

    /**
     * Creates a DRAFT commitment (0 GL entries, 0 balance lock until approved).
     */
    public function createDraft(array $data, User $maker, ?string $idempotencyKey = null): FundCommitment
    {
        return DB::transaction(function () use ($data, $maker, $idempotencyKey) {
            $orgId = (int) $data['organization_id'];
            $this->assertTenantAndActiveActor($maker, $orgId);

            $idemKey = $idempotencyKey ? trim($idempotencyKey) : ($data['idempotency_key'] ?? null);
            if ($idemKey !== null && $idemKey !== '') {
                $existing = FundCommitment::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('idempotency_key', $idemKey)
                    ->first();
                if ($existing) {
                    return $existing->fresh(['fund', 'allocation', 'counterparty']);
                }
            } else {
                $idemKey = null;
            }

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', (int) $data['fund_allocation_id'])
                ->lockForUpdate()
                ->first();

            if (! $allocation || (int) $allocation->organization_id !== $orgId) {
                throw new CrossTenantViolationException('FundAllocation tidak ditemukan atau lintas organisasi.');
            }

            if (! $allocation->isActive()) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi dana {$allocation->allocation_number} berstatus '{$allocation->status}' (harus 'active' untuk dikomitmenkan)."
                );
            }

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $allocation->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $fund->isActive()) {
                throw new InvalidFundWorkflowStateException("Fund '{$fund->code}' tidak aktif.");
            }

            $amount = Money::of($data['committed_amount']);
            if (! $amount->isPositive()) {
                throw new InvalidArgumentException('Nominal komitmen (committed_amount) harus lebih besar dari nol.');
            }

            $commitmentDate = (string) ($data['commitment_date'] ?? now()->format('Y-m-d'));
            $this->fiscalPeriodService->ensureDateInOpenPeriod($commitmentDate, $orgId);

            $expiresAt = $data['expires_at'] ?? null;
            if ($expiresAt !== null && $expiresAt < $commitmentDate) {
                throw new InvalidArgumentException('Tanggal kedaluwarsa (expires_at) tidak boleh lebih awal dari commitment_date.');
            }

            $counterpartyId = null;
            if (! empty($data['counterparty_id'])) {
                $cp = Counterparty::withoutGlobalScopes()->find((int) $data['counterparty_id']);
                if (! $cp || (int) $cp->organization_id !== $orgId) {
                    throw new CrossTenantViolationException('Counterparty tidak ditemukan atau lintas organisasi.');
                }
                $counterpartyId = $cp->id;
            }

            $available = Money::of($allocation->available_amount);
            if ($amount->isGreaterThan($available)) {
                throw new NegativeFundBalanceException(
                    fundCode: $fund->code,
                    attemptedAmount: $amount->getAmount(),
                    availableAmount: $available->getAmount()
                );
            }

            $commitmentNumber = $this->numberAllocator->allocate(
                organizationId: $orgId,
                prefix: 'FCM',
                date: $commitmentDate,
                table: 'fund_commitments',
                column: 'commitment_number'
            );

            $commitment = FundCommitment::create([
                'organization_id' => $orgId,
                'fund_id' => $fund->id,
                'fund_allocation_id' => $allocation->id,
                'commitment_number' => $commitmentNumber,
                'commitment_date' => $commitmentDate,
                'expires_at' => $expiresAt,
                'counterparty_id' => $counterpartyId,
                'description' => trim((string) $data['description']),
                'reference_document' => $data['reference_document'] ?? null,
                'committed_amount' => $amount->getAmount(),
                'realized_amount' => '0.00',
                'released_amount' => '0.00',
                'status' => FundCommitmentStatus::DRAFT->value,
                'created_by' => $maker->id,
                'idempotency_key' => $idemKey,
            ]);

            AuditService::log(
                action: 'FUND_COMMITMENT_DRAFT_CREATED',
                modelType: FundCommitment::class,
                modelId: $commitment->id,
                newValues: $commitment->toArray(),
                notes: "Draf komitmen {$commitment->commitment_number} sebesar Rp {$amount->getAmount()} dibuat pada {$allocation->allocation_number}.",
                userId: $maker->id,
                organizationId: $orgId
            );

            return $commitment->fresh(['fund', 'allocation', 'counterparty']);
        });
    }

    /**
     * Approves a DRAFT commitment (strict DEC-002 Maker != Checker, ZERO SuperAdmin bypass).
     * Atomically locks available_amount on FundAllocation and writes non-GL COMMITMENT_ACTIVATED memo entry.
     * NEVER creates a General Ledger JournalEntry.
     */
    public function approve(int $commitmentId, User $checker): FundCommitment
    {
        return DB::transaction(function () use ($commitmentId, $checker) {
            $probe = FundCommitment::withoutGlobalScopes()->findOrFail($commitmentId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            $effectiveDate = $probe->commitment_date
                ? $probe->commitment_date->format('Y-m-d')
                : now()->format('Y-m-d');

            // Canonical Lock Order: 1. fiscal_periods -> 2. funds -> 3. fund_allocations -> 4. fund_commitments
            $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveDate, $orgId, lockForUpdate: true);

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $probe->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $probe->fund_allocation_id)
                ->lockForUpdate()
                ->firstOrFail();

            $commitment = FundCommitment::withoutGlobalScopes()
                ->where('id', $commitmentId)
                ->lockForUpdate()
                ->firstOrFail();

            // Strict Maker-Checker (DEC-002 — ZERO SuperAdmin bypass)
            if ((int) $commitment->created_by === (int) $checker->id) {
                throw new FundSelfApprovalException(
                    actorId: (int) $checker->id,
                    documentNumber: $commitment->commitment_number
                );
            }

            if (! $commitment->isDraft()) {
                throw new InvalidFundWorkflowStateException(
                    "Komitmen {$commitment->commitment_number} berstatus '{$commitment->status}' dan tidak dapat disetujui."
                );
            }

            if (! $fund->isActive() || ! $allocation->isActive()) {
                throw new InvalidFundWorkflowStateException(
                    "Fund '{$fund->code}' atau alokasi {$allocation->allocation_number} tidak dalam status aktif."
                );
            }

            $amt = Money::of($commitment->committed_amount);
            $available = Money::of($allocation->available_amount);

            if ($amt->isGreaterThan($available)) {
                throw new NegativeFundBalanceException(
                    fundCode: $fund->code,
                    attemptedAmount: $amt->getAmount(),
                    availableAmount: $available->getAmount()
                );
            }

            // Atomically reserve committed_amount on FundAllocation
            $allocation->committed_amount = Money::of($allocation->committed_amount)->add($amt)->getAmount();
            $allocation->save();

            $before = $commitment->toArray();
            $commitment->status = FundCommitment::STATUS_ACTIVE;
            $commitment->approved_by = $checker->id;
            $commitment->approved_at = now();
            $commitment->save();

            // Append non-GL COMMITMENT_ACTIVATED memo entry
            $this->subledgerService->recordCommitmentActivated($commitment, $checker);

            AuditService::log(
                action: 'FUND_COMMITMENT_APPROVED',
                modelType: FundCommitment::class,
                modelId: $commitment->id,
                oldValues: $before,
                newValues: $commitment->fresh()->toArray(),
                notes: "Komitmen {$commitment->commitment_number} disetujui (non-GL encumbrance Rp {$amt->getAmount()}).",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $commitment->fresh(['fund', 'allocation', 'counterparty']);
        });
    }

    /**
     * Releases all or part of an ACTIVE / PARTIALLY_REALIZED commitment back to available_amount.
     * Pure non-GL memo release; NEVER touches General Ledger.
     */
    public function release(
        int $commitmentId,
        User $actor,
        string $reason,
        ?string $releaseAmount = null,
        ?string $releaseDate = null
    ): FundCommitment {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan pelepasan komitmen dana wajib diisi.');
        }

        return DB::transaction(function () use ($commitmentId, $actor, $reason, $releaseAmount, $releaseDate) {
            $probe = FundCommitment::withoutGlobalScopes()->findOrFail($commitmentId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            $effectiveReleaseDate = $releaseDate ?? now()->format('Y-m-d');

            // Canonical Lock Order: 1. fiscal_periods -> 2. funds -> 3. fund_allocations -> 4. fund_commitments
            $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveReleaseDate, $orgId, lockForUpdate: true);

            Fund::withoutGlobalScopes()
                ->where('id', $probe->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $probe->fund_allocation_id)
                ->lockForUpdate()
                ->firstOrFail();

            $commitment = FundCommitment::withoutGlobalScopes()
                ->where('id', $commitmentId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $commitment->isReleasable()) {
                throw new InvalidFundWorkflowStateException(
                    "Komitmen {$commitment->commitment_number} berstatus '{$commitment->status}' dan tidak dapat dilepas."
                );
            }

            $remaining = Money::of($commitment->remaining_amount);
            if (! $remaining->isPositive()) {
                throw new InvalidFundWorkflowStateException(
                    "Komitmen {$commitment->commitment_number} sudah tidak memiliki sisa untuk dilepas."
                );
            }

            $toRelease = $releaseAmount !== null ? Money::of($releaseAmount) : $remaining;
            if (! $toRelease->isPositive()) {
                throw new InvalidArgumentException('Nominal pelepasan komitmen harus lebih besar dari nol.');
            }

            if ($toRelease->isGreaterThan($remaining)) {
                throw new FundCommitmentExceededException(
                    commitmentNumber: $commitment->commitment_number,
                    attemptedAmount: $toRelease->getAmount(),
                    remainingAmount: $remaining->getAmount()
                );
            }

            // Atomically reduce allocation.committed_amount
            $newAllocCommitted = Money::of($allocation->committed_amount)->subtract($toRelease);
            $allocation->committed_amount = $newAllocCommitted->getAmount();
            $allocation->save();

            $before = $commitment->toArray();
            $newReleased = Money::of($commitment->released_amount)->add($toRelease);
            $commitment->released_amount = $newReleased->getAmount();

            $remainingAfter = $remaining->subtract($toRelease);
            if ($remainingAfter->isZero()) {
                $commitment->status = FundCommitment::STATUS_RELEASED;
                $commitment->released_by = $actor->id;
                $commitment->released_at = now();
                $commitment->release_reason = trim($reason);
            }
            $commitment->save();

            // Append non-GL COMMITMENT_RELEASED memo entry
            $this->subledgerService->recordCommitmentReleased(
                commitment: $commitment,
                releasedAmount: $toRelease->getAmount(),
                reason: $reason,
                actor: $actor,
                releaseDate: $effectiveReleaseDate
            );

            AuditService::log(
                action: 'FUND_COMMITMENT_RELEASED',
                modelType: FundCommitment::class,
                modelId: $commitment->id,
                oldValues: $before,
                newValues: $commitment->fresh()->toArray(),
                notes: "Pelepasan komitmen {$commitment->commitment_number} sebesar Rp {$toRelease->getAmount()}: {$reason}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $commitment->fresh(['fund', 'allocation', 'counterparty']);
        });
    }

    /**
     * Cancels a DRAFT commitment (0 balance impact, 0 subledger impact, 0 GL impact).
     */
    public function cancel(int $commitmentId, User $actor, ?string $reason = null): FundCommitment
    {
        return DB::transaction(function () use ($commitmentId, $actor, $reason) {
            $commitment = FundCommitment::withoutGlobalScopes()
                ->where('id', $commitmentId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $commitment->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            if (! $commitment->isDraft()) {
                throw new InvalidFundWorkflowStateException(
                    "Hanya komitmen berstatus 'draft' yang dapat dibatalkan. Gunakan release() untuk komitmen aktif."
                );
            }

            $before = $commitment->toArray();
            $commitment->status = FundCommitment::STATUS_CANCELLED;
            $commitment->release_reason = $reason ? trim($reason) : null;
            $commitment->save();

            AuditService::log(
                action: 'FUND_COMMITMENT_CANCELLED',
                modelType: FundCommitment::class,
                modelId: $commitment->id,
                oldValues: $before,
                newValues: $commitment->fresh()->toArray(),
                notes: $reason ?: "Draf komitmen {$commitment->commitment_number} dibatalkan.",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $commitment->fresh();
        });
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
