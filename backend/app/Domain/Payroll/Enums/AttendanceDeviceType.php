<?php

namespace App\Domain\Payroll\Enums;

enum AttendanceDeviceType: string
{
    case PERSONAL_PWA = 'personal_pwa';
    case OFFICE_KIOSK = 'office_kiosk';

    public function label(): string
    {
        return match ($this) {
            self::PERSONAL_PWA => 'HP Pribadi Staff (PWA)',
            self::OFFICE_KIOSK => 'Kiosk Kantor Bersama',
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
