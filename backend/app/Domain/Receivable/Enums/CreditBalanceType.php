<?php

namespace App\Domain\Receivable\Enums;

enum CreditBalanceType: string
{
    case OVERPAYMENT_CREDIT = 'overpayment_credit';
    case UNAPPLIED_CREDIT = 'unapplied_credit';

    public function label(): string
    {
        return match ($this) {
            self::OVERPAYMENT_CREDIT => 'Saldo Kredit Kelebihan Pembayaran',
            self::UNAPPLIED_CREDIT => 'Saldo Kredit Dana Belum Teralokasi',
        };
    }
}
