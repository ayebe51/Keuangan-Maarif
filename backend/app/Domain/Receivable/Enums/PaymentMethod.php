<?php

namespace App\Domain\Receivable\Enums;

enum PaymentMethod: string
{
    case BANK_TRANSFER = 'bank_transfer';
    case CASH = 'cash';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::BANK_TRANSFER => 'Transfer Bank',
            self::CASH => 'Kas Tunai',
            self::OTHER => 'Lainnya',
        };
    }
}
