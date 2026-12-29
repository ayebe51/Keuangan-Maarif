<?php

namespace App\Domain\Receivable\Enums;

enum InvoiceStatus: string
{
    case DRAFT = 'draft';
    case PENDING_APPROVAL = 'pending_approval';
    case APPROVED = 'approved';
    case ISSUED = 'issued';
    case PARTIALLY_PAID = 'partially_paid';
    case PAID = 'paid';
    case OVERDUE = 'overdue';
    case CANCELLED = 'cancelled';
    case REVERSED = 'reversed';
    case OUTSTANDING = 'outstanding'; // For backward compatibility with Phase 0-3

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draf',
            self::PENDING_APPROVAL => 'Menunggu Persetujuan',
            self::APPROVED => 'Disetujui',
            self::ISSUED => 'Diterbitkan Resmi',
            self::PARTIALLY_PAID => 'Dibayar Sebagian',
            self::PAID => 'Lunas',
            self::OVERDUE => 'Jatuh Tempo',
            self::CANCELLED => 'Dibatalkan',
            self::REVERSED => 'Dibalikkan (Reversed)',
            self::OUTSTANDING => 'Belum Lunas (Legacy)',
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

    public function canBeIssued(): bool
    {
        return $this === self::APPROVED;
    }

    public function canBeCancelled(): bool
    {
        return in_array($this, [self::DRAFT, self::PENDING_APPROVAL, self::APPROVED, self::ISSUED], true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::PAID, self::CANCELLED, self::REVERSED], true);
    }
}
