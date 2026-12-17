<?php

namespace App\Domain\Receivable\Enums;

enum RevenueRecognitionMode: string
{
    case FULL_ACCRUAL = 'full_accrual';
    case CASH_BASIS_HYBRID = 'cash_basis_hybrid';
    case DEFERRED_REVENUE = 'deferred_revenue';

    public function label(): string
    {
        return match ($this) {
            self::FULL_ACCRUAL => 'Akrual Penuh (Pengakuan Saat Tagihan Terbit)',
            self::CASH_BASIS_HYBRID => 'Kas Hibrida (Pengakuan Saat Pembayaran Diterima)',
            self::DEFERRED_REVENUE => 'Pendapatan Ditangguhkan',
        };
    }
}
