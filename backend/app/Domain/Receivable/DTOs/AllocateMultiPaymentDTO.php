<?php

declare(strict_types=1);

namespace App\Domain\Receivable\DTOs;

use InvalidArgumentException;

final class AllocateMultiPaymentDTO
{
    public const REMAINING_KEEP_UNALLOCATED = 'keep_unallocated';

    public const REMAINING_PARK_AS_CREDIT = 'park_as_credit';

    /**
     * @param  list<array{receivable_id: int, amount: string}>  $allocations
     */
    public function __construct(
        public readonly int $paymentReceiptId,
        public readonly array $allocations,
        public readonly ?string $allocationDate = null,
        public readonly string $remainingAction = self::REMAINING_KEEP_UNALLOCATED,
        public readonly ?string $notes = null,
        public readonly ?string $idempotencyKey = null,
        public readonly ?int $counterpartyId = null,
    ) {
        if ($this->paymentReceiptId <= 0) {
            throw new InvalidArgumentException('ID bukti penerimaan (payment_receipt_id) tidak valid.');
        }

        if (empty($this->allocations)) {
            throw new InvalidArgumentException('Daftar alokasi tagihan (allocations) minimal berisi 1 tagihan.');
        }

        if (! in_array($this->remainingAction, [self::REMAINING_KEEP_UNALLOCATED, self::REMAINING_PARK_AS_CREDIT], true)) {
            throw new InvalidArgumentException("Nilai remaining_action '{$this->remainingAction}' tidak valid.");
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawAllocations = $data['allocations'] ?? [];
        if (! is_array($rawAllocations) || empty($rawAllocations)) {
            throw new InvalidArgumentException('Daftar alokasi tagihan (allocations) wajib diisi.');
        }

        $normalized = [];
        foreach ($rawAllocations as $row) {
            $receivableId = (int) ($row['receivable_id'] ?? $row['invoice_id'] ?? 0);
            $amount = isset($row['amount']) ? trim((string) $row['amount']) : '';
            if ($receivableId <= 0 || $amount === '') {
                throw new InvalidArgumentException('Setiap baris alokasi wajib menyertakan receivable_id dan amount yang sah.');
            }
            $normalized[] = [
                'receivable_id' => $receivableId,
                'amount' => $amount,
            ];
        }

        $idemKey = isset($data['idempotency_key']) && trim((string) $data['idempotency_key']) !== ''
            ? trim((string) $data['idempotency_key'])
            : null;

        return new self(
            paymentReceiptId: (int) ($data['payment_receipt_id'] ?? 0),
            allocations: $normalized,
            allocationDate: isset($data['allocation_date']) && trim((string) $data['allocation_date']) !== ''
                ? trim((string) $data['allocation_date'])
                : null,
            remainingAction: (string) ($data['remaining_action'] ?? self::REMAINING_KEEP_UNALLOCATED),
            notes: isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? trim((string) $data['notes'])
                : null,
            idempotencyKey: $idemKey,
            counterpartyId: isset($data['counterparty_id']) && $data['counterparty_id'] !== ''
                ? (int) $data['counterparty_id']
                : null,
        );
    }
}
