<?php

namespace App\Domain\Fund\Enums;

enum FundLedgerEventType: string
{
    case ALLOCATION_POSTED = 'ALLOCATION_POSTED';
    case ALLOCATION_REVERSED = 'ALLOCATION_REVERSED';
    case COMMITMENT_ACTIVATED = 'COMMITMENT_ACTIVATED';
    case COMMITMENT_RELEASED = 'COMMITMENT_RELEASED';
    case REALIZATION_POSTED = 'REALIZATION_POSTED';
    case REALIZATION_REVERSED = 'REALIZATION_REVERSED';
    case RETURN_POSTED = 'RETURN_POSTED';
    case RETURN_REVERSED = 'RETURN_REVERSED';
    case CLOSURE_REALLOCATED = 'CLOSURE_REALLOCATED';

    public function requiresJournalEntry(): bool
    {
        return ! in_array($this, [
            self::COMMITMENT_ACTIVATED,
            self::COMMITMENT_RELEASED,
        ], true);
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }
}
