<?php

namespace App\Domain\Payroll\Enums;

enum AttendanceScanAction: string
{
    case CHECK_IN = 'check_in';
    case CHECK_OUT = 'check_out';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::CHECK_IN => 'Absen Masuk (Check-In)',
            self::CHECK_OUT => 'Absen Pulang (Check-Out)',
            self::REJECTED => 'Ditolak',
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
