<?php

namespace App\Domain\Fund\Enums;

enum AllocationModel: string
{
    case PER_UNIT_TARIFF = 'PER_UNIT_TARIFF';
    case GROSS_REVENUE_PERCENT = 'GROSS_REVENUE_PERCENT';
    case SUB_ALLOCATION_INTERNAL = 'SUB_ALLOCATION_INTERNAL';
    case SUPPLIER_DISCOUNT_CASHBACK = 'SUPPLIER_DISCOUNT_CASHBACK';
    case COMMERCIAL_MARGIN = 'COMMERCIAL_MARGIN';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c) => $c->value, self::cases());
    }
}
