<?php

namespace App\Domain\Fund\Enums;

enum FundRealizationStatus: string
{
    case DRAFT = 'draft';
    case PENDING_APPROVAL = 'pending_approval';
    case POSTED = 'posted';
    case REVERSED = 'reversed';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }
}
