<?php

namespace App\Domain\Receivable\DTOs;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\GradeBand;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\UnitMeasure;
use App\Domain\Receivable\Exceptions\InvalidTariffAmountException;
use App\Domain\Receivable\Exceptions\InvalidTariffEffectiveRangeException;

class TariffVersionDTO
{
    /**
     * @param  array<int, array<string, mixed>>  $components
     */
    public function __construct(
        public readonly int $organizationId,
        public readonly int $billingTypeId,
        public readonly SchoolLevel $schoolLevel,
        public readonly string $amount,
        public readonly string $effectiveFrom,
        public readonly ?string $effectiveTo = null,
        public readonly ?string $skReference = null,
        public readonly ?string $description = null,
        public readonly AffiliationStatus $affiliationStatus = AffiliationStatus::ALL,
        public readonly ?int $catalogProductId = null,
        public readonly UnitMeasure $unitMeasure = UnitMeasure::PER_SISWA,
        public readonly GradeBand $gradeBand = GradeBand::ALL,
        public readonly ?int $counterpartyId = null,
        public readonly ?int $programId = null,
        public readonly array $components = []
    ) {
        if (! is_numeric($this->amount) || bccomp($this->amount, '0.00', 2) < 0) {
            throw new InvalidTariffAmountException("Nominal tarif harus berupa angka >= 0.00, diberikan: {$this->amount}");
        }

        if ($this->effectiveTo !== null && $this->effectiveTo < $this->effectiveFrom) {
            throw new InvalidTariffEffectiveRangeException("effective_to ({$this->effectiveTo}) tidak boleh lebih awal dari effective_from ({$this->effectiveFrom})");
        }
    }

    public static function fromArray(array $data, int $organizationId): self
    {
        $amount = isset($data['amount'])
            ? (is_numeric($data['amount']) ? Money::of((string) $data['amount'])->getAmount() : (string) $data['amount'])
            : '0.00';
        $schoolLevel = isset($data['school_level'])
            ? ($data['school_level'] instanceof SchoolLevel ? $data['school_level'] : SchoolLevel::fromString($data['school_level']))
            : SchoolLevel::ALL;
        $affiliationStatus = isset($data['affiliation_status'])
            ? ($data['affiliation_status'] instanceof AffiliationStatus ? $data['affiliation_status'] : AffiliationStatus::fromString($data['affiliation_status']))
            : AffiliationStatus::ALL;
        $unitMeasure = isset($data['unit_measure'])
            ? ($data['unit_measure'] instanceof UnitMeasure ? $data['unit_measure'] : UnitMeasure::fromString((string) $data['unit_measure']))
            : UnitMeasure::PER_SISWA;
        $gradeBand = isset($data['grade_band'])
            ? ($data['grade_band'] instanceof GradeBand ? $data['grade_band'] : GradeBand::fromString((string) $data['grade_band']))
            : GradeBand::ALL;

        return new self(
            organizationId: $organizationId,
            billingTypeId: (int) ($data['billing_type_id'] ?? 0),
            schoolLevel: $schoolLevel,
            amount: $amount,
            effectiveFrom: (string) ($data['effective_from'] ?? now()->format('Y-m-d')),
            effectiveTo: ! empty($data['effective_to']) ? (string) $data['effective_to'] : null,
            skReference: isset($data['sk_reference']) ? (string) $data['sk_reference'] : null,
            description: isset($data['description']) ? (string) $data['description'] : null,
            affiliationStatus: $affiliationStatus,
            catalogProductId: ! empty($data['catalog_product_id']) ? (int) $data['catalog_product_id'] : null,
            unitMeasure: $unitMeasure,
            gradeBand: $gradeBand,
            counterpartyId: ! empty($data['counterparty_id']) ? (int) $data['counterparty_id'] : null,
            programId: ! empty($data['program_id']) ? (int) $data['program_id'] : null,
            components: isset($data['components']) && is_array($data['components']) ? $data['components'] : []
        );
    }

    public function toArray(): array
    {
        return [
            'organization_id' => $this->organizationId,
            'billing_type_id' => $this->billingTypeId,
            'catalog_product_id' => $this->catalogProductId,
            'unit_measure' => $this->unitMeasure->value,
            'school_level' => $this->schoolLevel->value,
            'affiliation_status' => $this->affiliationStatus->value,
            'grade_band' => $this->gradeBand->value,
            'counterparty_id' => $this->counterpartyId,
            'program_id' => $this->programId,
            'amount' => $this->amount,
            'effective_from' => $this->effectiveFrom,
            'effective_to' => $this->effectiveTo,
            'sk_reference' => $this->skReference,
            'description' => $this->description,
        ];
    }
}
