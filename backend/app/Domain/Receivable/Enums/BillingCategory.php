<?php

namespace App\Domain\Receivable\Enums;

enum BillingCategory: string
{
    case ROUTINE = 'routine';
    case TUITION = 'tuition';
    case MANDATORY_CONTRIBUTION = 'mandatory_contribution';
    case INCIDENTAL = 'incidental';

    public function label(): string
    {
        return match ($this) {
            self::ROUTINE => 'Iuran Rutin Lembaga',
            self::TUITION => 'Syahriyah / Uang Sekolah',
            self::MANDATORY_CONTRIBUTION => 'Sumbangan Wajib Lembaga (SWL)',
            self::INCIDENTAL => 'Tagihan Insidental / Khusus',
        };
    }
}
