<?php

namespace App\Domain\Receivable\Enums;

enum AgingBucket: string
{
    case NOT_YET_DUE = 'not_yet_due';
    case DAYS_1_30 = 'days_1_30';
    case DAYS_31_60 = 'days_31_60';
    case DAYS_61_90 = 'days_61_90';
    case DAYS_OVER_90 = 'days_over_90';

    public function label(): string
    {
        return match ($this) {
            self::NOT_YET_DUE => 'Not Yet Due',
            self::DAYS_1_30 => '1–30 Days',
            self::DAYS_31_60 => '31–60 Days',
            self::DAYS_61_90 => '61–90 Days',
            self::DAYS_OVER_90 => 'More Than 90 Days',
        };
    }

    public static function fromDaysOverdue(int $daysOverdue): self
    {
        return match (true) {
            $daysOverdue <= 0 => self::NOT_YET_DUE,
            $daysOverdue <= 30 => self::DAYS_1_30,
            $daysOverdue <= 60 => self::DAYS_31_60,
            $daysOverdue <= 90 => self::DAYS_61_90,
            default => self::DAYS_OVER_90,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $b) => $b->value, self::cases());
    }
}
