<?php

namespace App\Domain\Payroll\Enums;

enum AttendanceLocationStatus: string
{
    case DRAFT = 'draft';
    case PENDING_APPROVAL = 'pending_approval';
    case ACTIVE = 'active';
    case INACTIVE = 'inactive';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draf Lokasi',
            self::PENDING_APPROVAL => 'Menunggu Pengesahan Checker',
            self::ACTIVE => 'Aktif (Berlaku)',
            self::INACTIVE => 'Nonaktif',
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
