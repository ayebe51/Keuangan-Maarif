<?php

namespace App\Domain\Receivable\Enums;

enum PaymentReceiptStatus: string
{
    case RECEIVED = 'received';
    case IDENTIFIED = 'identified';
    case ALLOCATED = 'allocated';
    case REQUIRES_REVIEW = 'requires_review';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::RECEIVED => 'Diterima',
            self::IDENTIFIED => 'Teridentifikasi',
            self::ALLOCATED => 'Telah Dialokasikan',
            self::REQUIRES_REVIEW => 'Perlu Ditinjau (Ambigu/Mismatch)',
            self::REJECTED => 'Ditolak',
        };
    }

    public function canBeAllocated(): bool
    {
        return in_array($this, [self::RECEIVED, self::IDENTIFIED], true);
    }
}
