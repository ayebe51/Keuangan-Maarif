<?php

namespace App\Domain\Receivable\DTOs;

use App\Domain\Accounting\ValueObjects\Money;

readonly class ApplyCreditBalanceDTO
{
    public function __construct(
        public int $creditBalanceId,
        public int $invoiceId,
        public string $amount,
        public ?string $applicationDate = null,
        public ?string $notes = null,
        public ?string $idempotencyKey = null
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            creditBalanceId: (int) $data['credit_balance_id'],
            invoiceId: (int) $data['invoice_id'],
            amount: Money::of($data['amount'])->getAmount(),
            applicationDate: isset($data['application_date']) ? (string) $data['application_date'] : null,
            notes: isset($data['notes']) ? (string) $data['notes'] : null,
            idempotencyKey: isset($data['idempotency_key']) && trim((string) $data['idempotency_key']) !== ''
                ? trim((string) $data['idempotency_key'])
                : null
        );
    }
}
