<?php

namespace App\Domain\Receivable\Enums;

enum TuitionImportType: string
{
    case BRIVA_CUSTOMERS = 'briva_customers';
    case SCHOOL_ENROLLMENTS = 'school_enrollments';

    public function label(): string
    {
        return match ($this) {
            self::BRIVA_CUSTOMERS => 'Master Madrasah & BRIVA',
            self::SCHOOL_ENROLLMENTS => 'Data Jumlah Siswa per Semester',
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
