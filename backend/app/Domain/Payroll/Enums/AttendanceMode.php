<?php

namespace App\Domain\Payroll\Enums;

enum AttendanceMode: string
{
    case OFFICE = 'office';
    case FIELD_DUTY = 'field_duty';

    public function label(): string
    {
        return match ($this) {
            self::OFFICE => 'Di Kantor',
            self::FIELD_DUTY => 'Dinas Luar',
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
