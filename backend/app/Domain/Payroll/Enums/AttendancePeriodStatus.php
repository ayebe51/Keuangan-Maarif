<?php

namespace App\Domain\Payroll\Enums;

enum AttendancePeriodStatus: string
{
    case OPEN = 'open';
    case SUBMITTED = 'submitted';
    case APPROVED = 'approved';
    case LOCKED = 'locked';

    public function label(): string
    {
        return match ($this) {
            self::OPEN => 'Terbuka (Input Absensi)',
            self::SUBMITTED => 'Diajukan ke Checker',
            self::APPROVED => 'Disetujui (Siap Hitung Honor)',
            self::LOCKED => 'Terkunci Permanen (Sudah Payroll)',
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
