<?php

namespace App\Domain\Payroll\Enums;

enum PayrollPaymentStatus: string
{
    case UNPAID = 'unpaid';
    case PARTIAL = 'partial';
    case PAID = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::UNPAID => 'Belum Dicairkan',
            self::PARTIAL => 'Cair Sebagian',
            self::PAID => 'Lunas',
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
