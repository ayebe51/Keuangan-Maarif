<?php

namespace App\Domain\Receivable\Enums;

enum CreditBalanceStatus: string
{
    case AVAILABLE = 'available';
    case PARTIALLY_APPLIED = 'partially_applied';
    case FULLY_APPLIED = 'fully_applied';
    case REVERSED = 'reversed';

    public function label(): string
    {
        return match ($this) {
            self::AVAILABLE => 'Tersedia',
            self::PARTIALLY_APPLIED => 'Digunakan Sebagian',
            self::FULLY_APPLIED => 'Habis Digunakan',
            self::REVERSED => 'Dibalikkan',
        };
    }

    public function canBeApplied(): bool
    {
        return in_array($this, [self::AVAILABLE, self::PARTIALLY_APPLIED], true);
    }
}
