<?php

namespace App\Domain\Payroll\Enums;

enum PayrollDisbursementStatus: string
{
    case DRAFT = 'draft';
    case PENDING_APPROVAL = 'pending_approval';
    case POSTED = 'posted';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draf Pencairan',
            self::PENDING_APPROVAL => 'Menunggu Persetujuan Pencairan',
            self::POSTED => 'Terposting (Kas/Bank)',
            self::CANCELLED => 'Dibatalkan',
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
