<?php

namespace App\Domain\Receivable\Enums;

enum ReceivableMatchStatus: string
{
    case EXACT_MATCH = 'EXACT_MATCH';
    case AMBIGUOUS = 'AMBIGUOUS';
    case PARTIAL_REQUIRES_REVIEW = 'PARTIAL_REQUIRES_REVIEW';
    case OVERPAYMENT_REQUIRES_REVIEW = 'OVERPAYMENT_REQUIRES_REVIEW';
    case UNMATCHED = 'UNMATCHED';
    case AUTO_ALLOCATED = 'AUTO_ALLOCATED';

    public function requiresHumanReview(): bool
    {
        return in_array($this, [
            self::AMBIGUOUS,
            self::PARTIAL_REQUIRES_REVIEW,
            self::OVERPAYMENT_REQUIRES_REVIEW,
            self::UNMATCHED,
        ], true);
    }

    public function isExactMatch(): bool
    {
        return $this === self::EXACT_MATCH;
    }
}
