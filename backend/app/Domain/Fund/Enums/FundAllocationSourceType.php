<?php

namespace App\Domain\Fund\Enums;

enum FundAllocationSourceType: string
{
    case CASH_RECEIPT = 'cash_receipt';
    case INTERNAL_EARMARK = 'internal_earmark';
    case OPENING_BALANCE = 'opening_balance';
    case REALLOCATION = 'reallocation';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }
}
