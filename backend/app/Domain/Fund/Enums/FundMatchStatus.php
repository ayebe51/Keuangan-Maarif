<?php

namespace App\Domain\Fund\Enums;

enum FundMatchStatus: string
{
    case EXACT_MATCH = 'EXACT_MATCH';
    case INSUFFICIENT_BALANCE = 'INSUFFICIENT_BALANCE';
    case AMBIGUOUS = 'AMBIGUOUS';
    case UNMATCHED = 'UNMATCHED';
    case MATCHED_MANUAL = 'MATCHED_MANUAL';
    case AUTO_REALIZED = 'AUTO_REALIZED';

    public function isExactMatch(): bool
    {
        return $this === self::EXACT_MATCH;
    }

    public function requiresHumanReview(): bool
    {
        return in_array($this, [
            self::INSUFFICIENT_BALANCE,
            self::AMBIGUOUS,
            self::UNMATCHED,
        ], true);
    }
}
