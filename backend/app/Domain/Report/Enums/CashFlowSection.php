<?php

namespace App\Domain\Report\Enums;

enum CashFlowSection: string
{
    case OPERATING_IN = 'operating_in';
    case OPERATING_OUT = 'operating_out';
    case RESTRICTED_FUND = 'restricted_fund';
    case TRANSFER = 'transfer';
    case NON_CASH = 'non_cash';

    public function label(): string
    {
        return match ($this) {
            self::OPERATING_IN => 'Arus Kas Masuk Operasional',
            self::OPERATING_OUT => 'Arus Kas Keluar Operasional',
            self::RESTRICTED_FUND => 'Arus Kas Dana Terikat / Program',
            self::TRANSFER => 'Pemindahan Antar Rekening Kas/Bank',
            self::NON_CASH => 'Non-Kas',
        };
    }
}
