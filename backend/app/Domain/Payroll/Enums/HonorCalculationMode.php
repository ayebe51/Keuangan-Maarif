<?php

namespace App\Domain\Payroll\Enums;

enum HonorCalculationMode: string
{
    case FIXED_MONTHLY = 'fixed_monthly';
    case PER_ATTENDANCE_DAY = 'per_attendance_day';
    case PER_TUGAS_LUAR_DAY = 'per_tugas_luar_day';
    case PER_OVERTIME_HOUR = 'per_overtime_hour';
    case PER_LATE_OCCURRENCE = 'per_late_occurrence';
    case PER_LATE_MINUTE = 'per_late_minute';
    case PER_ALPA_DAY = 'per_alpa_day';
    case MANUAL_ADJUSTMENT = 'manual_adjustment';

    public function label(): string
    {
        return match ($this) {
            self::FIXED_MONTHLY => 'Tetap Bulanan',
            self::PER_ATTENDANCE_DAY => 'Per Hari Kehadiran Efektif',
            self::PER_TUGAS_LUAR_DAY => 'Per Hari Tugas Luar',
            self::PER_OVERTIME_HOUR => 'Per Jam Lembur',
            self::PER_LATE_OCCURRENCE => 'Per Kejadian Terlambat',
            self::PER_LATE_MINUTE => 'Per Menit Terlambat',
            self::PER_ALPA_DAY => 'Per Hari Alpa',
            self::MANUAL_ADJUSTMENT => 'Penyesuaian Manual per Periode',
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
