<?php

namespace App\Domain\Receivable\Enums;

enum ReceivableLedgerEntryType: string
{
    case INVOICE_ISSUED = 'INVOICE_ISSUED';
    case PAYMENT_ALLOCATED = 'PAYMENT_ALLOCATED';
    case ADJUSTMENT = 'ADJUSTMENT';
    case WAIVER = 'WAIVER';
    case CANCELLATION = 'CANCELLATION';
    case REVERSAL = 'REVERSAL';

    public function label(): string
    {
        return match ($this) {
            self::INVOICE_ISSUED => 'Penerbitan Tagihan (Debet)',
            self::PAYMENT_ALLOCATED => 'Alokasi Pembayaran (Kredit)',
            self::ADJUSTMENT => 'Penyesuaian Saldo',
            self::WAIVER => 'Pembebasan/Pemutihan Piutang (Kredit)',
            self::CANCELLATION => 'Pembatalan Tagihan (Kredit)',
            self::REVERSAL => 'Pembalikan Mutasi Piutang',
        };
    }

    public function isDebit(): bool
    {
        return $this === self::INVOICE_ISSUED;
    }

    public function isCredit(): bool
    {
        return in_array($this, [self::PAYMENT_ALLOCATED, self::WAIVER, self::CANCELLATION], true);
    }
}
