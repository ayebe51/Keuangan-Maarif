<?php

namespace App\Domain\Reconciliation\Enums;

enum ReconciliationMatchStatus: string
{
    case SUGGESTED = 'suggested';
    case MATCHED = 'matched';
    case PENDING_APPROVAL = 'pending_approval';
    case APPROVED_EXCEPTION = 'approved_exception';
    case REJECTED = 'rejected';
    case UNMATCHED = 'unmatched';

    public function isActiveLock(): bool
    {
        return in_array($this, [
            self::MATCHED,
            self::APPROVED_EXCEPTION,
        ], true);
    }
}
