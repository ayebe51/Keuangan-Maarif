<?php

namespace App\Domain\Receivable\Enums;

enum AllocationStatus: string
{
    case ALLOCATED = 'allocated';
    case REVERSED = 'reversed';

    public function label(): string
    {
        return match ($this) {
            self::ALLOCATED => 'Dialokasikan',
            self::REVERSED => 'Dibalikkan (Reversed)',
        };
    }
}
