<?php

namespace App\Domain\Receivable\Enums;

enum ReceivableType: string
{
    case SCHOOL_FEE = 'school_fee';
    case SYAHRIYAH = 'syahriyah';
    case SWL = 'swl';
    case INCIDENTAL = 'incidental';
    case OPENING_BALANCE = 'opening_balance';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::SCHOOL_FEE => 'Iuran Rutin Lembaga/Sekolah',
            self::SYAHRIYAH => 'Syahriyah Madrasah',
            self::SWL => 'Sumbangan Wajib Lembaga (SWL)',
            self::INCIDENTAL => 'Tagihan Insidental/Kegiatan',
            self::OPENING_BALANCE => 'Saldo Awal Piutang (Opening Balance)',
            self::OTHER => 'Lain-lain',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
