<?php

namespace App\Domain\Payroll\Enums;

enum StaffBadgeStatus: string
{
    case ACTIVE = 'active';
    case REVOKED = 'revoked';
    case LOST = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => 'Aktif',
            self::REVOKED => 'Dicabut',
            self::LOST => 'Hilang',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
