<?php

namespace App\Domain\Payroll\Enums;

enum EmploymentType: string
{
    case TETAP = 'tetap';
    case KONTRAK = 'kontrak';
    case HONORER = 'honorer';
    case MAGANG = 'magang';

    public function label(): string
    {
        return match ($this) {
            self::TETAP => 'Pegawai Tetap',
            self::KONTRAK => 'Pegawai Kontrak',
            self::HONORER => 'Honorer / Tidak Tetap',
            self::MAGANG => 'Magang / Sukarela',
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
