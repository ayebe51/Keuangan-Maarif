<?php

namespace App\Domain\Receivable\DTOs;

use App\Domain\Accounting\ValueObjects\Money;

readonly class ResolveUnappliedPaymentDTO
{
    public function __construct(
        public int $paymentReceiptId,
        public int $counterpartyId,
        public ?int $invoiceId = null,
        public ?string $allocationAmount = null,
        public ?string $resolutionDate = null,
        public bool $allowPartial = false,
        public bool $allowOverpayment = false,
        public bool $parkAsCredit = false,
        public ?string $notes = null,
        public ?string $idempotencyKey = null
    ) {}

    public static function fromArray(array $data): self
    {
        $rawAmount = $data['allocation_amount'] ?? $data['amount'] ?? null;

        return new self(
            paymentReceiptId: (int) $data['payment_receipt_id'],
            counterpartyId: (int) $data['counterparty_id'],
            invoiceId: isset($data['invoice_id']) && $data['invoice_id'] !== null ? (int) $data['invoice_id'] : null,
            allocationAmount: $rawAmount !== null && $rawAmount !== '' ? Money::of($rawAmount)->getAmount() : null,
            resolutionDate: isset($data['resolution_date']) ? (string) $data['resolution_date'] : null,
            allowPartial: (bool) ($data['allow_partial'] ?? false),
            allowOverpayment: (bool) ($data['allow_overpayment'] ?? false),
            parkAsCredit: (bool) ($data['park_as_credit'] ?? false),
            notes: isset($data['notes']) ? (string) $data['notes'] : null,
            idempotencyKey: isset($data['idempotency_key']) && trim((string) $data['idempotency_key']) !== ''
                ? trim((string) $data['idempotency_key'])
                : null
        );
    }
}
