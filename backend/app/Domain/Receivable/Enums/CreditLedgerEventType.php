<?php

namespace App\Domain\Receivable\Enums;

enum CreditLedgerEventType: string
{
    case OVERPAYMENT_CREATED = 'OVERPAYMENT_CREATED';
    case UNAPPLIED_CREDIT_CREATED = 'UNAPPLIED_CREDIT_CREATED';
    case CREDIT_APPLIED = 'CREDIT_APPLIED';
    case CREDIT_APPLICATION_REVERSED = 'CREDIT_APPLICATION_REVERSED';
    case CREDIT_REVERSED = 'CREDIT_REVERSED';

    public function label(): string
    {
        return match ($this) {
            self::OVERPAYMENT_CREATED => 'Pembentukan Saldo Kredit Overpayment (Kredit)',
            self::UNAPPLIED_CREDIT_CREATED => 'Pembentukan Saldo Kredit Titipan (Kredit)',
            self::CREDIT_APPLIED => 'Penggunaan Saldo Kredit ke Tagihan (Debet)',
            self::CREDIT_APPLICATION_REVERSED => 'Pembalikan Penggunaan Saldo Kredit (Kredit)',
            self::CREDIT_REVERSED => 'Pembalikan Saldo Kredit (Debet)',
        };
    }
}
