<?php

namespace App\Domain\Receivable\Enums;

enum WaiverStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Menunggu Persetujuan',
            self::APPROVED => 'Disetujui & Diposting',
            self::REJECTED => 'Ditolak',
        };
    }

    public function isPending(): bool
    {
        return $this === self::PENDING;
    }
}
