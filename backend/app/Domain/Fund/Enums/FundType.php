<?php

namespace App\Domain\Fund\Enums;

enum FundType: string
{
    case RESTRICTED = 'restricted';
    case UNRESTRICTED = 'unrestricted';
    case TEMPORARILY_RESTRICTED = 'temporarily_restricted';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }
}
