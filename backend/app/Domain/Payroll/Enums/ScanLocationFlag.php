<?php

namespace App\Domain\Payroll\Enums;

enum ScanLocationFlag: string
{
    case INSIDE_RADIUS = 'inside_radius';
    case OUTSIDE_RADIUS = 'outside_radius';
    case FIELD_DUTY_OUTSIDE = 'field_duty_outside';
    case ACCURACY_REJECTED = 'accuracy_rejected';
    case NOT_PROVIDED = 'not_provided';

    public function label(): string
    {
        return match ($this) {
            self::INSIDE_RADIUS => 'Di Dalam Radius Kantor',
            self::OUTSIDE_RADIUS => 'Di Luar Radius Kantor',
            self::FIELD_DUTY_OUTSIDE => 'Dinas Luar — Lokasi GPS di Luar Kantor',
            self::ACCURACY_REJECTED => 'Akurasi GPS Terlalu Rendah',
            self::NOT_PROVIDED => 'Koordinat GPS Tidak Dikirim',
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
