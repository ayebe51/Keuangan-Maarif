<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\TariffVersionDTO;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TariffStatus;
use App\Domain\Receivable\Exceptions\InvalidTariffAmountException;
use App\Domain\Receivable\Exceptions\InvalidTariffEffectiveRangeException;
use App\Domain\Receivable\Exceptions\InvalidTariffStatusTransitionException;
use App\Domain\Receivable\Exceptions\NoApplicableTariffException;
use App\Domain\Receivable\Exceptions\OverlappingActiveTariffException;
use App\Domain\Receivable\Exceptions\TariffAmbiguityException;
use App\Domain\Receivable\Exceptions\TariffNotApprovedException;
use App\Domain\Receivable\Exceptions\TariffSelfApprovalException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\TariffVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class TariffService
{
    /**
     * Creates a new draft tariff version.
     * Monotonic version is automatically computed per (organization_id, billing_type_id, school_level).
     */
    public function createDraft(TariffVersionDTO $dto, User $maker): TariffVersion
    {
        return DB::transaction(function () use ($dto, $maker) {
            $orgId = $dto->organizationId;

            if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                throw new CrossTenantViolationException(
                    "Operasi tarif untuk organisasi #{$orgId} ditolak. Tenant aktif: #".TenantContext::getTenantId()
                );
            }

            // Ensure billing type exists and belongs to the organization
            $billingType = BillingType::withoutGlobalScopes()
                ->where('id', $dto->billingTypeId)
                ->where('organization_id', $orgId)
                ->first();

            if (! $billingType) {
                throw new InvalidArgumentException("Jenis tagihan #{$dto->billingTypeId} tidak ditemukan pada organisasi #{$orgId}.");
            }

            // Compute next monotonic version scoped by (org, billing_type, school_level, affiliation_status)
            $maxVersion = TariffVersion::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('billing_type_id', $dto->billingTypeId)
                ->where('school_level', $dto->schoolLevel->value)
                ->where('affiliation_status', $dto->affiliationStatus->value)
                ->max('version') ?? 0;

            $version = $maxVersion + 1;

            $tariff = TariffVersion::create([
                'organization_id' => $orgId,
                'billing_type_id' => $dto->billingTypeId,
                'school_level' => $dto->schoolLevel->value,
                'affiliation_status' => $dto->affiliationStatus->value,
                'amount' => $dto->amount,
                'effective_from' => $dto->effectiveFrom,
                'effective_to' => $dto->effectiveTo,
                'version' => $version,
                'status' => TariffStatus::DRAFT->value,
                'sk_reference' => $dto->skReference,
                'description' => $dto->description,
                'created_by' => $maker->id,
            ]);

            AuditService::log(
                action: 'TARIFF_DRAFT_CREATED',
                modelType: TariffVersion::class,
                modelId: $tariff->id,
                newValues: $tariff->toArray(),
                notes: "Draf tarif versi {$version} untuk billing type #{$dto->billingTypeId} ({$dto->schoolLevel->value}/{$dto->affiliationStatus->value}) berhasil dibuat oleh User #{$maker->id}",
                userId: $maker->id,
                organizationId: $orgId
            );

            return $tariff->fresh(['billingType', 'creator']);
        });
    }

    /**
     * Updates an existing draft tariff version.
     */
    public function updateDraft(TariffVersion $tariff, array $data, User $maker): TariffVersion
    {
        return DB::transaction(function () use ($tariff, $data, $maker) {
            $this->ensureTenantAccess($tariff->organization_id);

            if ($tariff->status !== TariffStatus::DRAFT) {
                throw new InvalidTariffStatusTransitionException(
                    "Hanya draf tarif yang dapat diubah nilainya. Status saat ini: {$tariff->status->value}"
                );
            }

            $oldValues = $tariff->toArray();

            if (isset($data['amount'])) {
                if (! is_numeric($data['amount']) || bccomp((string) $data['amount'], '0.00', 2) < 0) {
                    throw new InvalidTariffAmountException("Nominal tarif harus berupa angka >= 0.00, diberikan: {$data['amount']}");
                }
                $tariff->amount = Money::of((string) $data['amount'])->getAmount();
            }

            $effectiveFrom = $data['effective_from'] ?? $tariff->effective_from->format('Y-m-d');
            $effectiveTo = array_key_exists('effective_to', $data)
                ? (! empty($data['effective_to']) ? (string) $data['effective_to'] : null)
                : $tariff->effective_to?->format('Y-m-d');

            if ($effectiveTo !== null && $effectiveTo < $effectiveFrom) {
                throw new InvalidTariffEffectiveRangeException("effective_to ({$effectiveTo}) tidak boleh lebih awal dari effective_from ({$effectiveFrom})");
            }

            $tariff->effective_from = $effectiveFrom;
            $tariff->effective_to = $effectiveTo;

            if (isset($data['sk_reference'])) {
                $tariff->sk_reference = $data['sk_reference'];
            }

            if (isset($data['description'])) {
                $tariff->description = $data['description'];
            }

            $tariff->save();

            AuditService::log(
                action: 'TARIFF_DRAFT_UPDATED',
                modelType: TariffVersion::class,
                modelId: $tariff->id,
                oldValues: $oldValues,
                newValues: $tariff->fresh()->toArray(),
                notes: "Draf tarif ID #{$tariff->id} diperbarui oleh User #{$maker->id}",
                userId: $maker->id,
                organizationId: $tariff->organization_id
            );

            return $tariff->fresh(['billingType', 'creator']);
        });
    }

    /**
     * Submits a draft tariff for approval (DRAFT -> PENDING_APPROVAL).
     */
    public function submitForApproval(TariffVersion $tariff, User $maker): TariffVersion
    {
        return DB::transaction(function () use ($tariff, $maker) {
            $this->ensureTenantAccess($tariff->organization_id);

            if ($tariff->status !== TariffStatus::DRAFT) {
                throw new InvalidTariffStatusTransitionException(
                    "Hanya draf tarif yang dapat diajukan untuk persetujuan. Status saat ini: {$tariff->status->value}"
                );
            }

            $oldValues = $tariff->toArray();
            $tariff->status = TariffStatus::PENDING_APPROVAL;
            $tariff->save();

            AuditService::log(
                action: 'TARIFF_SUBMITTED_FOR_APPROVAL',
                modelType: TariffVersion::class,
                modelId: $tariff->id,
                oldValues: $oldValues,
                newValues: $tariff->fresh()->toArray(),
                notes: "Tarif ID #{$tariff->id} diajukan untuk persetujuan oleh User #{$maker->id}",
                userId: $maker->id,
                organizationId: $tariff->organization_id
            );

            return $tariff->fresh(['billingType', 'creator']);
        });
    }

    /**
     * Approves a pending or draft tariff version (Maker-Checker enforced).
     *
     * @throws TariffSelfApprovalException
     * @throws InvalidTariffStatusTransitionException
     */
    public function approve(TariffVersion $tariff, User $checker, ?string $skReference = null): TariffVersion
    {
        return DB::transaction(function () use ($tariff, $checker, $skReference) {
            $this->ensureTenantAccess($tariff->organization_id);

            if (! in_array($tariff->status, [TariffStatus::DRAFT, TariffStatus::PENDING_APPROVAL], true)) {
                throw new InvalidTariffStatusTransitionException(
                    "Tarif ID #{$tariff->id} tidak dapat disetujui karena statusnya {$tariff->status->value}."
                );
            }

            // Maker-Checker invariant (BD-01): Creator cannot approve their own tariff
            if ($tariff->created_by !== null && (int) $tariff->created_by === (int) $checker->id) {
                throw new TariffSelfApprovalException(
                    "Prinsip Maker-Checker dilanggar: Pembuat draf tarif (User #{$tariff->created_by}) tidak boleh menyetujui tarif yang dibuatnya sendiri."
                );
            }

            $oldValues = $tariff->toArray();

            $tariff->status = TariffStatus::APPROVED;
            $tariff->approved_by = $checker->id;
            $tariff->approved_at = now();

            if ($skReference !== null) {
                $tariff->sk_reference = $skReference;
            }

            $tariff->save();

            AuditService::log(
                action: 'TARIFF_APPROVED',
                modelType: TariffVersion::class,
                modelId: $tariff->id,
                oldValues: $oldValues,
                newValues: $tariff->fresh()->toArray(),
                notes: "Tarif ID #{$tariff->id} disetujui oleh Checker User #{$checker->id}".($skReference ? " (SK: {$skReference})" : ''),
                userId: $checker->id,
                organizationId: $tariff->organization_id
            );

            return $tariff->fresh(['billingType', 'creator', 'approver']);
        });
    }

    /**
     * Activates an approved tariff version.
     * Enforces:
     * 1. Must be in APPROVED status.
     * 2. Non-overlapping active periods rule per (org, billing_type, school_level).
     *
     * @throws TariffNotApprovedException
     * @throws OverlappingActiveTariffException
     */
    public function activate(TariffVersion $tariff, User $actor): TariffVersion
    {
        return DB::transaction(function () use ($tariff, $actor) {
            $this->ensureTenantAccess($tariff->organization_id);

            if ($tariff->status !== TariffStatus::APPROVED) {
                throw new TariffNotApprovedException(
                    "Tarif ID #{$tariff->id} tidak dapat diaktifkan karena statusnya adalah '{$tariff->status->value}'. Hanya tarif berstatus APPROVED yang dapat diaktifkan."
                );
            }

            $newFrom = $tariff->effective_from->format('Y-m-d');
            $newTo = $tariff->effective_to?->format('Y-m-d');

            $affiliationVal = $tariff->affiliation_status instanceof AffiliationStatus
                ? $tariff->affiliation_status->value
                : (string) ($tariff->affiliation_status ?? AffiliationStatus::ALL->value);

            // Check for overlapping active tariffs per (org, billing_type, school_level, affiliation_status)
            $overlapQuery = TariffVersion::withoutGlobalScopes()
                ->where('organization_id', $tariff->organization_id)
                ->where('billing_type_id', $tariff->billing_type_id)
                ->where('school_level', $tariff->school_level->value)
                ->where('affiliation_status', $affiliationVal)
                ->where('status', TariffStatus::ACTIVE->value)
                ->where('id', '!=', $tariff->id)
                ->where('effective_from', '<=', $newTo ?? '9999-12-31')
                ->where(function (Builder $q) use ($newFrom) {
                    $q->whereNull('effective_to')
                        ->orWhere('effective_to', '>=', $newFrom);
                });

            $existingActive = $overlapQuery->first();
            if ($existingActive) {
                $existingRange = $existingActive->effective_from->format('Y-m-d').' s/d '.($existingActive->effective_to?->format('Y-m-d') ?? 'tidak terbatas');
                $newRange = $newFrom.' s/d '.($newTo ?? 'tidak terbatas');

                throw new OverlappingActiveTariffException(
                    "Terdapat tarif aktif (ID #{$existingActive->id}, Versi {$existingActive->version}, Periode: {$existingRange}) yang bertumpukan dengan periode berlaku tarif ini ({$newRange}). Nonaktifkan atau ubah periode tarif aktif terlebih dahulu."
                );
            }

            $oldValues = $tariff->toArray();

            $tariff->status = TariffStatus::ACTIVE;
            $tariff->activated_by = $actor->id;
            $tariff->activated_at = now();
            $tariff->save();

            AuditService::log(
                action: 'TARIFF_ACTIVATED',
                modelType: TariffVersion::class,
                modelId: $tariff->id,
                oldValues: $oldValues,
                newValues: $tariff->fresh()->toArray(),
                notes: "Tarif ID #{$tariff->id} versi {$tariff->version} berhasil diaktifkan oleh User #{$actor->id}",
                userId: $actor->id,
                organizationId: $tariff->organization_id
            );

            return $tariff->fresh(['billingType', 'creator', 'approver', 'activator']);
        });
    }

    /**
     * Expires an active tariff version (ACTIVE -> EXPIRED).
     */
    public function expire(TariffVersion $tariff, User $actor, ?string $expireDate = null): TariffVersion
    {
        return DB::transaction(function () use ($tariff, $actor, $expireDate) {
            $this->ensureTenantAccess($tariff->organization_id);

            if ($tariff->status !== TariffStatus::ACTIVE) {
                throw new InvalidTariffStatusTransitionException(
                    "Hanya tarif berstatus ACTIVE yang dapat diakhiri (expired). Status saat ini: {$tariff->status->value}"
                );
            }

            $oldValues = $tariff->toArray();

            $tariff->status = TariffStatus::EXPIRED;
            if ($expireDate !== null) {
                if ($expireDate < $tariff->effective_from->format('Y-m-d')) {
                    throw new InvalidTariffEffectiveRangeException("Tanggal kedaluwarsa ({$expireDate}) tidak boleh sebelum tanggal mulai berlaku ({$tariff->effective_from->format('Y-m-d')})");
                }
                $tariff->effective_to = $expireDate;
            }
            $tariff->save();

            AuditService::log(
                action: 'TARIFF_EXPIRED',
                modelType: TariffVersion::class,
                modelId: $tariff->id,
                oldValues: $oldValues,
                newValues: $tariff->fresh()->toArray(),
                notes: "Tarif ID #{$tariff->id} versi {$tariff->version} diakhiri (expired) oleh User #{$actor->id}",
                userId: $actor->id,
                organizationId: $tariff->organization_id
            );

            return $tariff->fresh(['billingType', 'creator', 'approver', 'activator']);
        });
    }

    /**
     * Cancels a tariff version (DRAFT, PENDING_APPROVAL, APPROVED, or ACTIVE -> CANCELLED).
     */
    public function cancel(TariffVersion $tariff, User $actor, string $reason): TariffVersion
    {
        return DB::transaction(function () use ($tariff, $actor, $reason) {
            $this->ensureTenantAccess($tariff->organization_id);

            if (! $tariff->status->canBeCancelled()) {
                throw new InvalidTariffStatusTransitionException(
                    "Tarif berstatus {$tariff->status->value} tidak dapat dibatalkan."
                );
            }

            $oldValues = $tariff->toArray();

            $tariff->status = TariffStatus::CANCELLED;
            $note = "[DIBATALKAN oleh User #{$actor->id}]: ".trim($reason);
            $tariff->description = $tariff->description ? $tariff->description."\n".$note : $note;
            $tariff->save();

            AuditService::log(
                action: 'TARIFF_CANCELLED',
                modelType: TariffVersion::class,
                modelId: $tariff->id,
                oldValues: $oldValues,
                newValues: $tariff->fresh()->toArray(),
                notes: "Tarif ID #{$tariff->id} dibatalkan oleh User #{$actor->id}. Alasan: {$reason}",
                userId: $actor->id,
                organizationId: $tariff->organization_id
            );

            return $tariff->fresh(['billingType', 'creator', 'approver', 'activator']);
        });
    }

    /**
     * Resolves the applicable active tariff deterministically across 4 hierarchy tiers:
     * 1. (school_level, affiliation_status)
     * 2. (school_level, 'ALL')
     * 3. ('ALL', affiliation_status)
     * 4. ('ALL', 'ALL')
     *
     * @throws TariffAmbiguityException If multiple active tariffs match for the exact same criteria and date.
     */
    public function resolveApplicableTariff(
        int $organizationId,
        int $billingTypeId,
        string|SchoolLevel $schoolLevel,
        string $targetDate,
        string|AffiliationStatus $affiliationStatus = AffiliationStatus::ALL
    ): ?TariffVersion {
        $levelVal = $schoolLevel instanceof SchoolLevel
            ? $schoolLevel->value
            : SchoolLevel::fromString($schoolLevel)->value;
        $affVal = $affiliationStatus instanceof AffiliationStatus
            ? $affiliationStatus->value
            : AffiliationStatus::fromString($affiliationStatus)->value;

        $tiers = array_values(array_unique([
            "{$levelVal}|{$affVal}",
            "{$levelVal}|".AffiliationStatus::ALL->value,
            SchoolLevel::ALL->value."|{$affVal}",
            SchoolLevel::ALL->value.'|'.AffiliationStatus::ALL->value,
        ]));

        foreach ($tiers as $tierKey) {
            [$tierLevel, $tierAff] = explode('|', $tierKey, 2);

            $matches = TariffVersion::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('billing_type_id', $billingTypeId)
                ->where('school_level', $tierLevel)
                ->where('affiliation_status', $tierAff)
                ->where('status', TariffStatus::ACTIVE->value)
                ->where('effective_from', '<=', $targetDate)
                ->where(function (Builder $q) use ($targetDate) {
                    $q->whereNull('effective_to')
                        ->orWhere('effective_to', '>=', $targetDate);
                })
                ->get();

            if ($matches->count() > 1) {
                throw new TariffAmbiguityException(
                    "Resolusi tarif ambigu: Ditemukan {$matches->count()} tarif aktif untuk jenjang {$tierLevel} ({$tierAff}) pada tanggal {$targetDate}."
                );
            }

            if ($matches->count() === 1) {
                return $matches->first();
            }
        }

        return null;
    }

    /**
     * Resolves the applicable active tariff or throws an exception if none found.
     *
     * @throws NoApplicableTariffException
     * @throws TariffAmbiguityException
     */
    public function resolveApplicableTariffOrFail(
        int $organizationId,
        int $billingTypeId,
        string|SchoolLevel $schoolLevel,
        string $targetDate,
        string|AffiliationStatus $affiliationStatus = AffiliationStatus::ALL
    ): TariffVersion {
        $tariff = $this->resolveApplicableTariff($organizationId, $billingTypeId, $schoolLevel, $targetDate, $affiliationStatus);

        if (! $tariff) {
            $levelVal = $schoolLevel instanceof SchoolLevel ? $schoolLevel->value : $schoolLevel;
            $affVal = $affiliationStatus instanceof AffiliationStatus ? $affiliationStatus->value : $affiliationStatus;
            throw new NoApplicableTariffException(
                "Tidak ditemukan tarif aktif yang berlaku untuk jenis tagihan #{$billingTypeId}, jenjang {$levelVal} ({$affVal}), pada tanggal {$targetDate}."
            );
        }

        return $tariff;
    }

    /**
     * Retrieves the complete version history of tariffs for a billing type.
     */
    public function getTariffHistory(
        int $organizationId,
        int $billingTypeId,
        ?string $schoolLevel = null,
        ?string $affiliationStatus = null
    ): Collection {
        $this->ensureTenantAccess($organizationId);

        $query = TariffVersion::withoutGlobalScopes()
            ->with(['creator', 'approver', 'activator'])
            ->where('organization_id', $organizationId)
            ->where('billing_type_id', $billingTypeId);

        if ($schoolLevel !== null && $schoolLevel !== '') {
            $query->where('school_level', strtoupper(trim($schoolLevel)));
        }

        if ($affiliationStatus !== null && $affiliationStatus !== '') {
            $query->where('affiliation_status', AffiliationStatus::fromString($affiliationStatus)->value);
        }

        return $query->orderBy('school_level')
            ->orderBy('affiliation_status')
            ->orderByDesc('version')
            ->get();
    }

    /**
     * Lists tariffs with filtering.
     */
    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = TariffVersion::withoutGlobalScopes()
            ->with(['billingType', 'creator', 'approver', 'activator'])
            ->where('organization_id', $organizationId);

        if (! empty($filters['billing_type_id'])) {
            $query->where('billing_type_id', (int) $filters['billing_type_id']);
        }

        if (! empty($filters['school_level'])) {
            $query->where('school_level', strtoupper(trim($filters['school_level'])));
        }

        if (! empty($filters['affiliation_status'])) {
            $query->where('affiliation_status', AffiliationStatus::fromString((string) $filters['affiliation_status'])->value);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['date'])) {
            $date = $filters['date'];
            $query->where('effective_from', '<=', $date)
                ->where(function (Builder $q) use ($date) {
                    $q->whereNull('effective_to')
                        ->orWhere('effective_to', '>=', $date);
                });
        }

        return $query->orderByDesc('id');
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak. Operasi untuk organisasi #{$organizationId}, tenant aktif: #".TenantContext::getTenantId()
            );
        }
    }
}
