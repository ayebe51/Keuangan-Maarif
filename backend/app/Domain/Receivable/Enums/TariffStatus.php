<?php

namespace App\Domain\Receivable\Enums;

enum TariffStatus: string
{
    case DRAFT = 'draft';
    case PENDING_APPROVAL = 'pending_approval';
    case APPROVED = 'approved';
    case ACTIVE = 'active';
    case EXPIRED = 'expired';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draf',
            self::PENDING_APPROVAL => 'Menunggu Persetujuan',
            self::APPROVED => 'Disetujui',
            self::ACTIVE => 'Aktif',
            self::EXPIRED => 'Kedaluwarsa',
            self::CANCELLED => 'Dibatalkan',
        };
    }

    public function canBeEdited(): bool
    {
        return $this === self::DRAFT;
    }

    public function canBeSubmitted(): bool
    {
        return $this === self::DRAFT;
    }

    public function canBeApproved(): bool
    {
        return in_array($this, [self::DRAFT, self::PENDING_APPROVAL], true);
    }

    public function canBeActivated(): bool
    {
        return $this === self::APPROVED;
    }

    public function canBeExpired(): bool
    {
        return $this === self::ACTIVE;
    }

    public function canBeCancelled(): bool
    {
        return in_array($this, [self::DRAFT, self::PENDING_APPROVAL, self::APPROVED, self::ACTIVE], true);
    }
}
