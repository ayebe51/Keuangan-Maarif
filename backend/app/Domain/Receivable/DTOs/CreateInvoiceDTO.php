<?php

namespace App\Domain\Receivable\DTOs;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Receivable\Enums\ReceivableType;

class CreateInvoiceDTO
{
    /**
     * @param  array<InvoiceItemDTO>  $items
     */
    public function __construct(
        public readonly int $organizationId,
        public readonly int $counterpartyId,
        public readonly ?int $bankAccountId,
        public readonly string $receivableType,
        public readonly ?string $billingPeriod,
        public readonly string $issueDate,
        public readonly string $dueDate,
        public readonly ?string $description = null,
        public readonly array $items = [],
        public readonly string $discountAmount = '0.00',
        public readonly ?int $programId = null
    ) {}

    public static function fromArray(array $data, int $organizationId): self
    {
        $items = [];
        if (! empty($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $itemData) {
                $items[] = $itemData instanceof InvoiceItemDTO ? $itemData : InvoiceItemDTO::fromArray($itemData);
            }
        }

        $discount = isset($data['discount_amount']) ? Money::of($data['discount_amount'])->getAmount() : '0.00';

        return new self(
            organizationId: $organizationId,
            counterpartyId: (int) ($data['counterparty_id'] ?? 0),
            bankAccountId: ! empty($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
            receivableType: (string) ($data['receivable_type'] ?? ReceivableType::SCHOOL_FEE->value),
            billingPeriod: ! empty($data['billing_period']) ? (string) $data['billing_period'] : null,
            issueDate: (string) ($data['issue_date'] ?? now()->format('Y-m-d')),
            dueDate: (string) ($data['due_date'] ?? now()->addDays(30)->format('Y-m-d')),
            description: isset($data['description']) ? (string) $data['description'] : null,
            items: $items,
            discountAmount: $discount,
            programId: ! empty($data['program_id']) ? (int) $data['program_id'] : null
        );
    }
}
