<?php

namespace App\Domain\Receivable\DTOs;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Receivable\Exceptions\InvalidInvoiceItemQuantityException;
use App\Domain\Receivable\Exceptions\InvalidTariffAmountException;

class InvoiceItemDTO
{
    public readonly string $amount;

    public function __construct(
        public readonly int $billingTypeId,
        public readonly ?int $tariffVersionId,
        public readonly string $itemName,
        public readonly int $quantity,
        public readonly string $unitPrice,
        public readonly ?string $notes = null,
        public readonly ?int $catalogProductId = null,
        public readonly ?int $programId = null
    ) {
        if ($this->quantity <= 0) {
            throw new InvalidInvoiceItemQuantityException("Kuantitas item '{$this->itemName}' harus > 0, diberikan: {$this->quantity}");
        }

        if (! is_numeric($this->unitPrice) || bccomp($this->unitPrice, '0.00', 2) < 0) {
            throw new InvalidTariffAmountException("Harga satuan item '{$this->itemName}' harus berupa angka >= 0.00, diberikan: {$this->unitPrice}");
        }

        $this->amount = bcmul((string) $this->quantity, $this->unitPrice, 2);
    }

    public static function fromArray(array $data): self
    {
        $unitPrice = isset($data['unit_price'])
            ? (is_numeric($data['unit_price']) ? Money::of((string) $data['unit_price'])->getAmount() : (string) $data['unit_price'])
            : '0.00';

        return new self(
            billingTypeId: (int) ($data['billing_type_id'] ?? 0),
            tariffVersionId: ! empty($data['tariff_version_id']) ? (int) $data['tariff_version_id'] : null,
            itemName: (string) ($data['item_name'] ?? 'Item Tagihan'),
            quantity: (int) ($data['quantity'] ?? 1),
            unitPrice: $unitPrice,
            notes: isset($data['notes']) ? (string) $data['notes'] : null,
            catalogProductId: ! empty($data['catalog_product_id']) ? (int) $data['catalog_product_id'] : null,
            programId: ! empty($data['program_id']) ? (int) $data['program_id'] : null
        );
    }

    public function toArray(): array
    {
        return [
            'billing_type_id' => $this->billingTypeId,
            'tariff_version_id' => $this->tariffVersionId,
            'catalog_product_id' => $this->catalogProductId,
            'program_id' => $this->programId,
            'item_name' => $this->itemName,
            'quantity' => $this->quantity,
            'unit_price' => $this->unitPrice,
            'amount' => $this->amount,
            'notes' => $this->notes,
        ];
    }
}
