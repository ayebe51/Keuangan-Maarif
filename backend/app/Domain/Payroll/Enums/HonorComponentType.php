<?php

namespace App\Domain\Payroll\Enums;

enum HonorComponentType: string
{
    case EARNING = 'earning';
    case DEDUCTION = 'deduction';

    public function label(): string
    {
        return match ($this) {
            self::EARNING => 'Pendapatan / Tunjangan',
            self::DEDUCTION => 'Potongan',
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
