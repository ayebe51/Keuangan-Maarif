<?php

namespace App\Domain\Report\Enums;

enum ReportType: string
{
    case DASHBOARD = 'dashboard';
    case BANK_BOOK = 'bank-book';
    case GENERAL_JOURNAL = 'general-journal';
    case GENERAL_LEDGER = 'general-ledger';
    case TRIAL_BALANCE = 'trial-balance';
    case RECEIVABLES = 'receivables';
    case RECEIVABLE_AGING = 'receivable-aging';
    case FUND_ALLOCATIONS = 'fund-allocations';
    case BANK_RECONCILIATIONS = 'bank-reconciliations';
    case BALANCE_SHEET = 'balance-sheet';
    case CASH_FLOW = 'cash-flow';
    case REAL_CASH_BREAKDOWN = 'real-cash-breakdown';
    case ACTIVITY_STATEMENT = 'activity-statement';

    public function label(): string
    {
        return match ($this) {
            self::DASHBOARD => 'Dashboard Eksekutif Keuangan',
            self::BANK_BOOK => 'Laporan Buku Bank',
            self::GENERAL_JOURNAL => 'Laporan Jurnal Umum',
            self::GENERAL_LEDGER => 'Laporan Buku Besar',
            self::TRIAL_BALANCE => 'Neraca Saldo (Trial Balance)',
            self::RECEIVABLES => 'Laporan Piutang Madrasah',
            self::RECEIVABLE_AGING => 'Laporan Aging Piutang Madrasah',
            self::FUND_ALLOCATIONS => 'Laporan Alokasi & Posisi Dana',
            self::BANK_RECONCILIATIONS => 'Laporan Ringkasan Rekonsiliasi Bank',
            self::BALANCE_SHEET => 'Neraca (Laporan Posisi Keuangan)',
            self::CASH_FLOW => 'Laporan Arus Kas',
            self::REAL_CASH_BREAKDOWN => 'Laporan Rincian Kas Riil',
            self::ACTIVITY_STATEMENT => 'Laporan Aktivitas Yayasan (ISAK 35)',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }
}
