<?php

namespace App\Domain\Payroll\Enums;

enum DeductionCategory: string
{
    case ATTENDANCE_PENALTY = 'attendance_penalty';
    case TAX_WITHHOLDING = 'tax_withholding';
    case THIRD_PARTY_WITHHOLDING = 'third_party_withholding';
    case OTHER_DEDUCTION = 'other_deduction';

    public function label(): string
    {
        return match ($this) {
            self::ATTENDANCE_PENALTY => 'Potongan Keterlambatan / Alpa',
            self::TAX_WITHHOLDING => 'Potongan Pajak (PPh 21)',
            self::THIRD_PARTY_WITHHOLDING => 'Titipan Potongan Pihak Ketiga',
            self::OTHER_DEDUCTION => 'Potongan Lainnya',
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
