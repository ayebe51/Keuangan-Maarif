<?php

namespace App\Domain\Reconciliation\Enums;

enum ReconciliationItemType: string
{
    case MATCHED_PAIR = 'matched_pair';
    case DEPOSIT_IN_TRANSIT = 'deposit_in_transit';
    case OUTSTANDING_CHECK = 'outstanding_check';
    case BANK_FEE_UNRECORDED = 'bank_fee_unrecorded';
    case BANK_INTEREST_UNRECORDED = 'bank_interest_unrecorded';
    case TIMING_DIFFERENCE = 'timing_difference';
    case BANK_ERROR = 'bank_error';
    case BOOK_ERROR = 'book_error';
    case EXCLUDED = 'excluded';

    public function isReconcilingException(): bool
    {
        return $this !== self::MATCHED_PAIR;
    }

    public function requiresAdjustmentJournal(): bool
    {
        return in_array($this, [
            self::BANK_FEE_UNRECORDED,
            self::BANK_INTEREST_UNRECORDED,
            self::BOOK_ERROR,
        ], true);
    }
}
