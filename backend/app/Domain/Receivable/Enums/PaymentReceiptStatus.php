<?php

namespace App\Domain\Receivable\Enums;

enum PaymentReceiptStatus: string
{
    case RECEIVED = 'received';
    case IDENTIFIED = 'identified';
    case PARTIALLY_ALLOCATED = 'partially_allocated';
    case ALLOCATED = 'allocated';
    case REQUIRES_REVIEW = 'requires_review';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::RECEIVED => 'Diterima',
            self::IDENTIFIED => 'Teridentifikasi',
            self::PARTIALLY_ALLOCATED => 'Dialokasikan Sebagian',
            self::ALLOCATED => 'Telah Dialokasikan',
            self::REQUIRES_REVIEW => 'Perlu Ditinjau (Ambigu/Mismatch)',
            self::REJECTED => 'Ditolak',
        };
    }

    public function canBeAllocated(): bool
    {
        return in_array($this, [self::RECEIVED, self::IDENTIFIED, self::PARTIALLY_ALLOCATED], true);
    }
}
