<?php

namespace App\Domain\Fund\Enums;

enum FundCommitmentStatus: string
{
    case DRAFT = 'draft';
    case ACTIVE = 'active';
    case PARTIALLY_REALIZED = 'partially_realized';
    case REALIZED = 'realized';
    case RELEASED = 'released';
    case CANCELLED = 'cancelled';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }
}
