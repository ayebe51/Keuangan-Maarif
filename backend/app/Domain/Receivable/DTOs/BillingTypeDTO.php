<?php

namespace App\Domain\Receivable\DTOs;

use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\RevenueRecognitionMode;

class BillingTypeDTO
{
    public function __construct(
        public readonly int $organizationId,
        public readonly string $code,
        public readonly string $name,
        public readonly BillingCategory $category,
        public readonly BillingCycle $billingCycle,
        public readonly int $targetAccountId,
        public readonly int $receivableAccountId,
        public readonly RevenueRecognitionMode $revenueRecognitionMode = RevenueRecognitionMode::FULL_ACCRUAL,
        public readonly ?string $description = null,
        public readonly bool $isActive = true,
        public readonly ?int $createdBy = null,
        public readonly ?int $defaultProgramId = null
    ) {}

    public static function fromArray(array $data, int $organizationId, ?int $userId = null): self
    {
        return new self(
            organizationId: $organizationId,
            code: strtoupper(trim($data['code'])),
            name: trim($data['name']),
            category: $data['category'] instanceof BillingCategory
                ? $data['category']
                : BillingCategory::from($data['category']),
            billingCycle: $data['billing_cycle'] instanceof BillingCycle
                ? $data['billing_cycle']
                : BillingCycle::from($data['billing_cycle']),
            targetAccountId: (int) $data['target_account_id'],
            receivableAccountId: (int) $data['receivable_account_id'],
            revenueRecognitionMode: isset($data['revenue_recognition_mode'])
                ? ($data['revenue_recognition_mode'] instanceof RevenueRecognitionMode
                    ? $data['revenue_recognition_mode']
                    : RevenueRecognitionMode::from($data['revenue_recognition_mode']))
                : RevenueRecognitionMode::FULL_ACCRUAL,
            description: $data['description'] ?? null,
            isActive: $data['is_active'] ?? true,
            createdBy: $userId,
            defaultProgramId: ! empty($data['default_program_id']) ? (int) $data['default_program_id'] : null
        );
    }

    public function toArray(): array
    {
        return [
            'organization_id' => $this->organizationId,
            'code' => $this->code,
            'name' => $this->name,
            'category' => $this->category->value,
            'billing_cycle' => $this->billingCycle->value,
            'target_account_id' => $this->targetAccountId,
            'receivable_account_id' => $this->receivableAccountId,
            'default_program_id' => $this->defaultProgramId,
            'revenue_recognition_mode' => $this->revenueRecognitionMode->value,
            'description' => $this->description,
            'is_active' => $this->isActive,
            'created_by' => $this->createdBy,
        ];
    }
}
