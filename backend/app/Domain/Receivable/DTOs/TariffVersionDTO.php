<?php

namespace App\Domain\Receivable\DTOs;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Exceptions\InvalidTariffAmountException;
use App\Domain\Receivable\Exceptions\InvalidTariffEffectiveRangeException;

class TariffVersionDTO
{
    public function __construct(
        public readonly int $organizationId,
        public readonly int $billingTypeId,
        public readonly SchoolLevel $schoolLevel,
        public readonly string $amount,
        public readonly string $effectiveFrom,
        public readonly ?string $effectiveTo = null,
        public readonly ?string $skReference = null,
        public readonly ?string $description = null,
        public readonly AffiliationStatus $affiliationStatus = AffiliationStatus::ALL
    ) {
        // Validate amount
        if (! is_numeric($this->amount) || bccomp($this->amount, '0.00', 2) < 0) {
            throw new InvalidTariffAmountException("Nominal tarif harus berupa angka >= 0.00, diberikan: {$this->amount}");
        }

        // Validate date range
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

        return new self(
            organizationId: $organizationId,
            billingTypeId: (int) ($data['billing_type_id'] ?? 0),
            schoolLevel: $schoolLevel,
            amount: $amount,
            effectiveFrom: (string) ($data['effective_from'] ?? now()->format('Y-m-d')),
            effectiveTo: ! empty($data['effective_to']) ? (string) $data['effective_to'] : null,
            skReference: isset($data['sk_reference']) ? (string) $data['sk_reference'] : null,
            description: isset($data['description']) ? (string) $data['description'] : null,
            affiliationStatus: $affiliationStatus
        );
    }

    public function toArray(): array
    {
        return [
            'organization_id' => $this->organizationId,
            'billing_type_id' => $this->billingTypeId,
            'school_level' => $this->schoolLevel->value,
            'affiliation_status' => $this->affiliationStatus->value,
            'amount' => $this->amount,
            'effective_from' => $this->effectiveFrom,
            'effective_to' => $this->effectiveTo,
            'sk_reference' => $this->skReference,
            'description' => $this->description,
        ];
    }
}
