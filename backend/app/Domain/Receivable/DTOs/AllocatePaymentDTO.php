<?php

namespace App\Domain\Receivable\DTOs;

readonly class AllocatePaymentDTO
{
    public function __construct(
        public int $paymentReceiptId,
        public int $invoiceId,
        public ?string $allocationDate = null,
        public ?string $notes = null
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            paymentReceiptId: (int) $data['payment_receipt_id'],
            invoiceId: (int) $data['invoice_id'],
            allocationDate: isset($data['allocation_date']) ? (string) $data['allocation_date'] : null,
            notes: isset($data['notes']) ? (string) $data['notes'] : null
        );
    }
}
