<?php

namespace App\Domain\Receivable\DTOs;

use App\Domain\Accounting\ValueObjects\Money;

readonly class RegisterPaymentReceiptDTO
{
    public function __construct(
        public int $organizationId,
        public int $bankAccountId,
        public string $receiptDate,
        public string $amount,
        public ?int $bankTransactionId = null,
        public ?int $businessTransactionId = null,
        public ?int $counterpartyId = null,
        public string $paymentMethod = 'bank_transfer',
        public ?string $referenceNumber = null,
        public ?string $payerName = null,
        public ?string $payerAccount = null,
        public ?string $description = null,
        public ?array $metadata = null
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            organizationId: (int) $data['organization_id'],
            bankAccountId: (int) $data['bank_account_id'],
            receiptDate: (string) $data['receipt_date'],
            amount: Money::of($data['amount'])->getAmount(),
            bankTransactionId: isset($data['bank_transaction_id']) ? (int) $data['bank_transaction_id'] : null,
            businessTransactionId: isset($data['business_transaction_id']) ? (int) $data['business_transaction_id'] : null,
            counterpartyId: isset($data['counterparty_id']) ? (int) $data['counterparty_id'] : null,
            paymentMethod: (string) ($data['payment_method'] ?? 'bank_transfer'),
            referenceNumber: isset($data['reference_number']) ? (string) $data['reference_number'] : null,
            payerName: isset($data['payer_name']) ? (string) $data['payer_name'] : null,
            payerAccount: isset($data['payer_account']) ? (string) $data['payer_account'] : null,
            description: isset($data['description']) ? (string) $data['description'] : null,
            metadata: isset($data['metadata']) && is_array($data['metadata']) ? $data['metadata'] : null
        );
    }
}
