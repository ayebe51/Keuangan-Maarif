<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\DTOs\TariffVersionDTO;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\GradeBand;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TariffStatus;
use App\Domain\Receivable\Enums\UnitMeasure;
use App\Domain\Receivable\Exceptions\InvalidTariffAmountException;
use App\Domain\Receivable\Exceptions\InvalidTariffEffectiveRangeException;
use App\Domain\Receivable\Exceptions\InvalidTariffStatusTransitionException;
use App\Domain\Receivable\Exceptions\NoApplicableTariffException;
use App\Domain\Receivable\Exceptions\OverlappingActiveTariffException;
use App\Domain\Receivable\Exceptions\TariffAmbiguityException;
use App\Domain\Receivable\Exceptions\TariffComponentMismatchException;
use App\Domain\Receivable\Exceptions\TariffNotApprovedException;
use App\Domain\Receivable\Exceptions\TariffSelfApprovalException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\CatalogProduct;
use App\Domain\Receivable\Models\TariffComponent;
use App\Domain\Receivable\Models\TariffVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class TariffService
{
    /**
     * Creates a new draft tariff version with optional product, grade band, school override, and non-GL components.
     */
    public function createDraft(TariffVersionDTO $dto, User $maker): TariffVersion
    {
        return DB::transaction(function () use ($dto, $maker) {
            $orgId = $dto->organizationId;
            $this->ensureTenantAccess($orgId);

            $billingType = $this->resolveOwnedBillingType($dto->billingTypeId, $orgId);

            $unitMeasure = $dto->unitMeasure;
            $catalogProduct = null;
            if ($dto->catalogProductId !== null) {
                $catalogProduct = $this->resolveOwnedCatalogProduct($dto->catalogProductId, $orgId);
                if ((int) $catalogProduct->billing_type_id !== (int) $billingType->id) {
                    throw new InvalidArgumentException(
                        "Produk katalog '{$catalogProduct->code}' terikat pada BillingType #{$catalogProduct->billing_type_id}, bukan #{$billingType->id}."
                    );
                }
            }

            if ($dto->counterpartyId !== null) {
                $this->resolveOwnedSchool($dto->counterpartyId, $orgId);
            }

            if ($dto->programId !== null) {
                $this->resolveOwnedProgram($dto->programId, $orgId);
            }

            $normalizedComponents = $this->validateAndNormalizeComponents($dto->components, $dto->amount);

            $signature = TariffVersion::buildScopeSignature(
                billingTypeId: $billingType->id,
                catalogProductId: $catalogProduct?->id,
                unitMeasure: $unitMeasure,
                schoolLevel: $dto->schoolLevel,
                affiliationStatus: $dto->affiliationStatus,
                gradeBand: $dto->gradeBand,
                counterpartyId: $dto->counterpartyId
            );

            $maxVersion = TariffVersion::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('scope_signature', $signature)
                ->max('version') ?? 0;

            $version = $maxVersion + 1;

            $tariff = TariffVersion::create([
                'organization_id' => $orgId,
                'billing_type_id' => $billingType->id,
                'catalog_product_id' => $catalogProduct?->id,
                'unit_measure' => $unitMeasure->value,
                'school_level' => $dto->schoolLevel->value,
                'affiliation_status' => $dto->affiliationStatus->value,
                'grade_band' => $dto->gradeBand->value,
                'counterparty_id' => $dto->counterpartyId,
                'program_id' => $dto->programId,
                'scope_signature' => $signature,
                'amount' => $dto->amount,
                'effective_from' => $dto->effectiveFrom,
                'effective_to' => $dto->effectiveTo,
                'version' => $version,
                'status' => TariffStatus::DRAFT->value,
                'sk_reference' => $dto->skReference,
                'description' => $dto->description,
                'created_by' => $maker->id,
            ]);

            $this->persistComponents($tariff, $normalizedComponents);

            AuditService::log(
                action: 'TARIFF_DRAFT_CREATED',
                modelType: TariffVersion::class,
                modelId: $tariff->id,
                newValues: $tariff->toArray(),
                notes: "Draf tarif versi {$version} untuk billing type #{$dto->billingTypeId} ({$dto->schoolLevel->value}/{$dto->affiliationStatus->value}/{$dto->gradeBand->value}) berhasil dibuat oleh User #{$maker->id}",
                userId: $maker->id,
                organizationId: $orgId
            );

            return $tariff->fresh(['billingType', 'catalogProduct', 'counterparty', 'program', 'components', 'creator']);
        });
    }

    /**
     * Updates an existing draft tariff version.
     */
    public function updateDraft(TariffVersion $tariff, array $data, User $maker): TariffVersion
    {
        return DB::transaction(function () use ($tariff, $data, $maker) {
            $orgId = (int) $tariff->organization_id;
            $this->ensureTenantAccess($orgId);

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

            if (array_key_exists('program_id', $data)) {
                $tariff->program_id = ! empty($data['program_id'])
                    ? $this->resolveOwnedProgram((int) $data['program_id'], $orgId)->id
                    : null;
            }

            $targetAmount = Money::of((string) $tariff->amount)->getAmount();

            if (array_key_exists('components', $data) && is_array($data['components'])) {
                $normalizedComponents = $this->validateAndNormalizeComponents($data['components'], $targetAmount);
                $tariff->components()->delete();
                $tariff->save();
                $this->persistComponents($tariff, $normalizedComponents);
            } else {
                $existingComponents = $tariff->components()->get();
                if ($existingComponents->isNotEmpty()) {
                    $existingSum = '0.00';
                    foreach ($existingComponents as $comp) {
                        $existingSum = bcadd($existingSum, Money::of((string) $comp->amount)->getAmount(), 2);
                    }
                    if (bccomp($existingSum, $targetAmount, 2) !== 0) {
                        throw new TariffComponentMismatchException(
                            "Perubahan nominal tarif ({$targetAmount}) tidak cocok dengan total rincian komponen ({$existingSum}). Perbarui components secara bersamaan."
                        );
                    }
                }
                $tariff->save();
            }

            AuditService::log(
                action: 'TARIFF_DRAFT_UPDATED',
                modelType: TariffVersion::class,
                modelId: $tariff->id,
                oldValues: $oldValues,
                newValues: $tariff->fresh()->toArray(),
                notes: "Draf tarif ID #{$tariff->id} diperbarui oleh User #{$maker->id}",
                userId: $maker->id,
                organizationId: $orgId
            );

            return $tariff->fresh(['billingType', 'catalogProduct', 'counterparty', 'program', 'components', 'creator']);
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

            return $tariff->fresh(['billingType', 'catalogProduct', 'counterparty', 'program', 'components', 'creator']);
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

            return $tariff->fresh(['billingType', 'catalogProduct', 'counterparty', 'program', 'components', 'creator', 'approver']);
        });
    }

    /**
     * Activates an approved tariff version.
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

            $signature = TariffVersion::buildScopeSignature(
                billingTypeId: (int) $tariff->billing_type_id,
                catalogProductId: $tariff->catalog_product_id ? (int) $tariff->catalog_product_id : null,
                unitMeasure: $tariff->unit_measure ?? UnitMeasure::PER_SISWA,
                schoolLevel: $tariff->school_level ?? SchoolLevel::ALL,
                affiliationStatus: $tariff->affiliation_status ?? AffiliationStatus::ALL,
                gradeBand: $tariff->grade_band ?? GradeBand::ALL,
                counterpartyId: $tariff->counterparty_id ? (int) $tariff->counterparty_id : null
            );

            $existingActive = TariffVersion::withoutGlobalScopes()
                ->where('organization_id', $tariff->organization_id)
                ->where('scope_signature', $signature)
                ->where('status', TariffStatus::ACTIVE->value)
                ->where('id', '!=', $tariff->id)
                ->where('effective_from', '<=', $newTo ?? '9999-12-31')
                ->where(function (Builder $q) use ($newFrom) {
                    $q->whereNull('effective_to')
                        ->orWhere('effective_to', '>=', $newFrom);
                })
                ->first();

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

            return $tariff->fresh(['billingType', 'catalogProduct', 'counterparty', 'program', 'components', 'creator', 'approver', 'activator']);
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

            return $tariff->fresh(['billingType', 'catalogProduct', 'counterparty', 'program', 'components', 'creator', 'approver', 'activator']);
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

            return $tariff->fresh(['billingType', 'catalogProduct', 'counterparty', 'program', 'components', 'creator', 'approver', 'activator']);
        });
    }

    /**
     * Resolves the applicable active tariff deterministically across specificity tiers:
     * counterparty_id override (+8) > school_level (+4) > affiliation_status (+2) > grade_band (+1).
     *
     * @throws TariffAmbiguityException If multiple active tariffs tie at the exact highest specificity tier.
     */
    public function resolveApplicableTariff(
        int $organizationId,
        int $billingTypeId,
        string|SchoolLevel $schoolLevel,
        string $targetDate,
        string|AffiliationStatus $affiliationStatus = AffiliationStatus::ALL,
        ?int $catalogProductId = null,
        string|GradeBand $gradeBand = GradeBand::ALL,
        ?int $counterpartyId = null,
        ?string $unitMeasure = null
    ): ?TariffVersion {
        $this->ensureTenantAccess($organizationId);

        $levelVal = $schoolLevel instanceof SchoolLevel
            ? $schoolLevel->value
            : SchoolLevel::fromString($schoolLevel)->value;
        $affVal = $affiliationStatus instanceof AffiliationStatus
            ? $affiliationStatus->value
            : AffiliationStatus::fromString($affiliationStatus)->value;
        $bandVal = $gradeBand instanceof GradeBand
            ? $gradeBand->value
            : GradeBand::fromString($gradeBand)->value;

        $query = TariffVersion::withoutGlobalScopes()
            ->with(['billingType', 'catalogProduct', 'counterparty', 'program', 'components'])
            ->where('organization_id', $organizationId)
            ->where('billing_type_id', $billingTypeId)
            ->where('status', TariffStatus::ACTIVE->value)
            ->where('effective_from', '<=', $targetDate)
            ->where(function (Builder $q) use ($targetDate) {
                $q->whereNull('effective_to')
                    ->orWhere('effective_to', '>=', $targetDate);
            })
            ->whereIn('school_level', array_values(array_unique([$levelVal, SchoolLevel::ALL->value])))
            ->whereIn('affiliation_status', array_values(array_unique([$affVal, AffiliationStatus::ALL->value])))
            ->whereIn('grade_band', array_values(array_unique([$bandVal, GradeBand::ALL->value])));

        if ($catalogProductId !== null) {
            $query->where('catalog_product_id', $catalogProductId);
        } else {
            $query->whereNull('catalog_product_id');
        }

        if ($counterpartyId !== null) {
            $query->where(function (Builder $q) use ($counterpartyId) {
                $q->where('counterparty_id', $counterpartyId)
                    ->orWhereNull('counterparty_id');
            });
        } else {
            $query->whereNull('counterparty_id');
        }

        if ($unitMeasure !== null && $unitMeasure !== '') {
            $query->where('unit_measure', UnitMeasure::fromString($unitMeasure)->value);
        }

        $candidates = $query->get();
        if ($candidates->isEmpty()) {
            return null;
        }

        $scored = [];
        $bestScore = -1;

        foreach ($candidates as $candidate) {
            $candLevel = $candidate->school_level instanceof SchoolLevel ? $candidate->school_level->value : (string) $candidate->school_level;
            $candAff = $candidate->affiliation_status instanceof AffiliationStatus ? $candidate->affiliation_status->value : (string) $candidate->affiliation_status;
            $candBand = $candidate->grade_band instanceof GradeBand ? $candidate->grade_band->value : (string) $candidate->grade_band;

            $score = 0;
            if ($counterpartyId !== null && (int) ($candidate->counterparty_id ?? 0) === $counterpartyId) {
                $score += 8;
            }
            if ($candLevel === $levelVal && $levelVal !== SchoolLevel::ALL->value) {
                $score += 4;
            }
            if ($candAff === $affVal && $affVal !== AffiliationStatus::ALL->value) {
                $score += 2;
            }
            if ($candBand === $bandVal && $bandVal !== GradeBand::ALL->value) {
                $score += 1;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $scored = [$candidate];
            } elseif ($score === $bestScore) {
                $scored[] = $candidate;
            }
        }

        if (count($scored) > 1) {
            throw new TariffAmbiguityException(
                'Resolusi tarif ambigu: Ditemukan '.count($scored)." tarif aktif pada tingkat spesifisitas yang sama untuk jenjang {$levelVal} ({$affVal}/{$bandVal}) pada tanggal {$targetDate}."
            );
        }

        return $scored[0];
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
        string|AffiliationStatus $affiliationStatus = AffiliationStatus::ALL,
        ?int $catalogProductId = null,
        string|GradeBand $gradeBand = GradeBand::ALL,
        ?int $counterpartyId = null,
        ?string $unitMeasure = null
    ): TariffVersion {
        $tariff = $this->resolveApplicableTariff(
            $organizationId,
            $billingTypeId,
            $schoolLevel,
            $targetDate,
            $affiliationStatus,
            $catalogProductId,
            $gradeBand,
            $counterpartyId,
            $unitMeasure
        );

        if (! $tariff) {
            $levelVal = $schoolLevel instanceof SchoolLevel ? $schoolLevel->value : $schoolLevel;
            $affVal = $affiliationStatus instanceof AffiliationStatus ? $affiliationStatus->value : $affiliationStatus;
            $bandVal = $gradeBand instanceof GradeBand ? $gradeBand->value : $gradeBand;
            throw new NoApplicableTariffException(
                "Tidak ditemukan tarif aktif yang berlaku untuk jenis tagihan #{$billingTypeId}, jenjang {$levelVal} ({$affVal}/{$bandVal}), pada tanggal {$targetDate}."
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
        ?string $affiliationStatus = null,
        ?int $catalogProductId = null
    ): Collection {
        $this->ensureTenantAccess($organizationId);

        $query = TariffVersion::withoutGlobalScopes()
            ->with(['catalogProduct', 'counterparty', 'program', 'components', 'creator', 'approver', 'activator'])
            ->where('organization_id', $organizationId)
            ->where('billing_type_id', $billingTypeId);

        if ($catalogProductId !== null) {
            $query->where('catalog_product_id', $catalogProductId);
        }

        if ($schoolLevel !== null && $schoolLevel !== '') {
            $query->where('school_level', strtoupper(trim($schoolLevel)));
        }

        if ($affiliationStatus !== null && $affiliationStatus !== '') {
            $query->where('affiliation_status', AffiliationStatus::fromString($affiliationStatus)->value);
        }

        return $query->orderBy('school_level')
            ->orderBy('affiliation_status')
            ->orderBy('grade_band')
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
            ->with(['billingType', 'catalogProduct', 'counterparty', 'program', 'components', 'creator', 'approver', 'activator'])
            ->where('organization_id', $organizationId);

        if (! empty($filters['billing_type_id'])) {
            $query->where('billing_type_id', (int) $filters['billing_type_id']);
        }

        if (! empty($filters['catalog_product_id'])) {
            $query->where('catalog_product_id', (int) $filters['catalog_product_id']);
        }

        if (! empty($filters['unit_measure'])) {
            $query->where('unit_measure', UnitMeasure::fromString((string) $filters['unit_measure'])->value);
        }

        if (! empty($filters['school_level'])) {
            $query->where('school_level', strtoupper(trim($filters['school_level'])));
        }

        if (! empty($filters['affiliation_status'])) {
            $query->where('affiliation_status', AffiliationStatus::fromString((string) $filters['affiliation_status'])->value);
        }

        if (! empty($filters['grade_band'])) {
            $query->where('grade_band', GradeBand::fromString((string) $filters['grade_band'])->value);
        }

        if (! empty($filters['counterparty_id'])) {
            $query->where('counterparty_id', (int) $filters['counterparty_id']);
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

    /**
     * @param  array<int, array<string, mixed>>  $rawComponents
     * @return list<array<string, mixed>>
     */
    private function validateAndNormalizeComponents(array $rawComponents, string $tariffAmount): array
    {
        if (empty($rawComponents)) {
            return [];
        }

        $normalized = [];
        $seenCodes = [];
        $sum = '0.00';

        foreach ($rawComponents as $idx => $comp) {
            if (! is_array($comp)) {
                throw new InvalidArgumentException('Setiap baris rincian komponen tarif harus berupa array.');
            }

            $code = strtoupper(trim((string) ($comp['component_code'] ?? '')));
            $name = trim((string) ($comp['component_name'] ?? ''));

            if ($code === '' || $name === '') {
                throw new InvalidArgumentException('Kode dan nama rincian komponen tarif wajib diisi.');
            }

            if (isset($seenCodes[$code])) {
                throw new InvalidArgumentException("Kode komponen tarif '{$code}' terduplikasi dalam versi tarif yang sama.");
            }
            $seenCodes[$code] = true;

            $rawAmount = $comp['amount'] ?? null;
            if (! is_numeric($rawAmount) || bccomp((string) $rawAmount, '0.00', 2) < 0) {
                throw new InvalidTariffAmountException("Nominal komponen '{$code}' harus >= 0.00.");
            }
            $cleanAmount = Money::of((string) $rawAmount)->getAmount();

            $visibility = strtolower(trim((string) ($comp['layer_visibility'] ?? TariffComponent::LAYER_PUBLIC)));
            if (! in_array($visibility, [TariffComponent::LAYER_PUBLIC, TariffComponent::LAYER_INTERNAL], true)) {
                throw new InvalidArgumentException(
                    "Visibilitas komponen '{$code}' harus 'public_layer1' atau 'internal_layer2', diberikan: '{$visibility}'."
                );
            }

            $sum = bcadd($sum, $cleanAmount, 2);

            $normalized[] = [
                'component_code' => $code,
                'component_name' => $name,
                'recipient_label' => isset($comp['recipient_label']) ? (trim((string) $comp['recipient_label']) ?: null) : null,
                'layer_visibility' => $visibility,
                'amount' => $cleanAmount,
                'sort_order' => isset($comp['sort_order']) ? max(1, (int) $comp['sort_order']) : ($idx + 1),
            ];
        }

        if (bccomp($sum, Money::of($tariffAmount)->getAmount(), 2) !== 0) {
            throw new TariffComponentMismatchException(
                "Total rincian komponen tarif ({$sum}) tidak sama persis dengan nominal tarif ({$tariffAmount})."
            );
        }

        return $normalized;
    }

    /**
     * @param  list<array<string, mixed>>  $components
     */
    private function persistComponents(TariffVersion $tariff, array $components): void
    {
        foreach ($components as $comp) {
            TariffComponent::create([
                'organization_id' => $tariff->organization_id,
                'tariff_version_id' => $tariff->id,
                'component_code' => $comp['component_code'],
                'component_name' => $comp['component_name'],
                'recipient_label' => $comp['recipient_label'],
                'layer_visibility' => $comp['layer_visibility'],
                'amount' => $comp['amount'],
                'sort_order' => $comp['sort_order'],
            ]);
        }
    }

    private function resolveOwnedBillingType(int $billingTypeId, int $organizationId): BillingType
    {
        $bt = BillingType::withoutGlobalScopes()->find($billingTypeId);
        if (! $bt) {
            throw new InvalidArgumentException("Jenis tagihan #{$billingTypeId} tidak ditemukan.");
        }
        if ((int) $bt->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Jenis tagihan #{$billingTypeId} milik organisasi berbeda.");
        }

        return $bt;
    }

    private function resolveOwnedCatalogProduct(int $productId, int $organizationId): CatalogProduct
    {
        $product = CatalogProduct::withoutGlobalScopes()->find($productId);
        if (! $product) {
            throw new InvalidArgumentException("Produk katalog #{$productId} tidak ditemukan.");
        }
        if ((int) $product->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Produk katalog #{$productId} milik organisasi berbeda.");
        }

        return $product;
    }

    private function resolveOwnedSchool(int $counterpartyId, int $organizationId): Counterparty
    {
        $cp = Counterparty::withoutGlobalScopes()->find($counterpartyId);
        if (! $cp) {
            throw new InvalidArgumentException("Madrasah/counterparty #{$counterpartyId} tidak ditemukan.");
        }
        if ((int) $cp->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Madrasah #{$counterpartyId} milik organisasi berbeda.");
        }
        if ($cp->role !== Counterparty::ROLE_SCHOOL) {
            throw new InvalidArgumentException("Override tarif hanya berlaku untuk counterparty ber-role 'school'.");
        }

        return $cp;
    }

    private function resolveOwnedProgram(int $programId, int $organizationId): Program
    {
        $program = Program::withoutGlobalScopes()->find($programId);
        if (! $program) {
            throw new InvalidArgumentException("Program #{$programId} tidak ditemukan.");
        }
        if ((int) $program->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Program #{$programId} milik organisasi berbeda.");
        }

        return $program;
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
