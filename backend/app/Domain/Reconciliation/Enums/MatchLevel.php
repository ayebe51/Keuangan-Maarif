<?php

namespace App\Domain\Reconciliation\Enums;

enum MatchLevel: string
{
    case L1 = 'L1';
    case L2 = 'L2';
    case L3 = 'L3';
    case L4 = 'L4';

    public function label(): string
    {
        return match ($this) {
            self::L1 => 'Exact Auto-Match (1:1)',
            self::L2 => 'Strong Date-Window Match (1:1)',
            self::L3 => 'Composite Aggregate Match (N:1 / 1:N)',
            self::L4 => 'Manual Match / Reconciling Exception',
        };
    }
}
