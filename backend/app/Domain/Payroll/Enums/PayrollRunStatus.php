<?php

namespace App\Domain\Payroll\Enums;

enum PayrollRunStatus: string
{
    case DRAFT = 'draft';
    case PENDING_APPROVAL = 'pending_approval';
    case APPROVED = 'approved';
    case PARTIALLY_DISBURSED = 'partially_disbursed';
    case DISBURSED = 'disbursed';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draf Perhitungan',
            self::PENDING_APPROVAL => 'Menunggu Pengesahan',
            self::APPROVED => 'Disahkan & Terposting (Utang 2300)',
            self::PARTIALLY_DISBURSED => 'Dicairkan Sebagian',
            self::DISBURSED => 'Lunas Dicairkan',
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
