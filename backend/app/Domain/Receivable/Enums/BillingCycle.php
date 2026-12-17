<?php

namespace App\Domain\Receivable\Enums;

enum BillingCycle: string
{
    case MONTHLY = 'monthly';
    case SEMESTER = 'semester';
    case ANNUAL = 'annual';
    case ONE_TIME = 'one_time';

    public function label(): string
    {
        return match ($this) {
            self::MONTHLY => 'Bulanan',
            self::SEMESTER => 'Semesteran',
            self::ANNUAL => 'Tahunan',
            self::ONE_TIME => 'Satu Kali',
        };
    }
}
