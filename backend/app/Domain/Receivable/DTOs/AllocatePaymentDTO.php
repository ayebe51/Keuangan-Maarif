<?php

namespace App\Domain\Receivable\DTOs;

use App\Domain\Accounting\ValueObjects\Money;

readonly class AllocatePaymentDTO
{
    public function __construct(
        public int $paymentReceiptId,
        public int $invoiceId,
        public ?string $allocationDate = null,
        public ?string $notes = null,
        public ?string $allocationAmount = null,
        public bool $allowPartial = false,
        public bool $allowOverpayment = false,
        public ?string $idempotencyKey = null
    ) {}

    public static function fromArray(array $data): self
    {
        $rawAmount = null;
        if (isset($data['amount']) && $data['amount'] !== null && $data['amount'] !== '') {
            $rawAmount = Money::of($data['amount'])->getAmount();
        } elseif (isset($data['allocation_amount']) && $data['allocation_amount'] !== null && $data['allocation_amount'] !== '') {
            $rawAmount = Money::of($data['allocation_amount'])->getAmount();
        }

        return new self(
            paymentReceiptId: (int) $data['payment_receipt_id'],
            invoiceId: (int) $data['invoice_id'],
            allocationDate: isset($data['allocation_date']) ? (string) $data['allocation_date'] : null,
            notes: isset($data['notes']) ? (string) $data['notes'] : null,
            allocationAmount: $rawAmount,
            allowPartial: (bool) ($data['allow_partial'] ?? false),
            allowOverpayment: (bool) ($data['allow_overpayment'] ?? false),
            idempotencyKey: isset($data['idempotency_key']) && trim((string) $data['idempotency_key']) !== ''
                ? trim((string) $data['idempotency_key'])
                : null
        );
    }
}
