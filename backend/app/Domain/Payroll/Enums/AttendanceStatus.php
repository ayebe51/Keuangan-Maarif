<?php

namespace App\Domain\Payroll\Enums;

enum AttendanceStatus: string
{
    case HADIR = 'hadir';
    case TERLAMBAT = 'terlambat';
    case IZIN = 'izin';
    case SAKIT = 'sakit';
    case CUTI = 'cuti';
    case ALPA = 'alpa';
    case TUGAS_LUAR = 'tugas_luar';
    case LIBUR = 'libur';

    public function label(): string
    {
        return match ($this) {
            self::HADIR => 'Hadir Tepat Waktu',
            self::TERLAMBAT => 'Hadir Terlambat',
            self::IZIN => 'Izin',
            self::SAKIT => 'Sakit',
            self::CUTI => 'Cuti',
            self::ALPA => 'Alpa / Tanpa Keterangan',
            self::TUGAS_LUAR => 'Tugas Luar / Dinas',
            self::LIBUR => 'Hari Libur',
        };
    }

    /**
     * Attendance statuses eligible for daily attendance allowances (e.g. uang makan/transport)
     * per approved OD-P18-02 Safe Default.
     */
    public function countsAsEffectivePresence(): bool
    {
        return in_array($this, [self::HADIR, self::TERLAMBAT, self::TUGAS_LUAR], true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
