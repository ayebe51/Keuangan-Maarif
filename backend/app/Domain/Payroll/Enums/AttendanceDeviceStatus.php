<?php

namespace App\Domain\Payroll\Enums;

enum AttendanceDeviceStatus: string
{
    case PENDING_APPROVAL = 'pending_approval';
    case ACTIVE = 'active';
    case REVOKED = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::PENDING_APPROVAL => 'Menunggu Pengesahan Checker',
            self::ACTIVE => 'Aktif',
            self::REVOKED => 'Dicabut',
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
