<?php

namespace App\Domain\Report\Services\Export;

use App\Domain\Organization\Models\Organization;
use App\Domain\Report\Contracts\TabularReportFormatterInterface;
use App\Domain\Report\Enums\ReportType;

/**
 * Unified Tabular Report Normalizer for all 12 Official LP Ma'arif NU Reports (Phase 11 P11.6).
 *
 * Converts every report service JSON payload into normalized sections/columns/rows/totals
 * consumed identically by ExcelReportExporter and PdfReportExporter.
 */
class OfficialTabularReportFormatter implements TabularReportFormatterInterface
{
    public function supports(ReportType $reportType): bool
    {
        return true;
    }

    /**
     * @param  array<string, mixed>  $reportPayload
     */
    public function format(ReportType $reportType, array $reportPayload): array
    {
        $filters = $reportPayload['filters'] ?? [];
        $org = $this->resolveOrganizationMeta((int) ($filters['organization_id'] ?? 0));
        $meta = $this->buildMeta($reportPayload, $filters);

        return match ($reportType) {
            ReportType::DASHBOARD => $this->formatDashboard($reportType, $reportPayload, $org, $meta),
            ReportType::BANK_BOOK => $this->formatBankBook($reportType, $reportPayload, $org, $meta),
            ReportType::GENERAL_JOURNAL => $this->formatGeneralJournal($reportType, $reportPayload, $org, $meta),
            ReportType::GENERAL_LEDGER => $this->formatGeneralLedger($reportType, $reportPayload, $org, $meta),
            ReportType::TRIAL_BALANCE => $this->formatTrialBalance($reportType, $reportPayload, $org, $meta),
            ReportType::RECEIVABLES => $this->formatReceivables($reportType, $reportPayload, $org, $meta),
            ReportType::RECEIVABLE_AGING => $this->formatReceivableAging($reportType, $reportPayload, $org, $meta),
            ReportType::FUND_ALLOCATIONS => $this->formatFundAllocations($reportType, $reportPayload, $org, $meta),
            ReportType::BANK_RECONCILIATIONS => $this->formatBankReconciliations($reportType, $reportPayload, $org, $meta),
            ReportType::BALANCE_SHEET => $this->formatBalanceSheet($reportType, $reportPayload, $org, $meta),
            ReportType::CASH_FLOW => $this->formatCashFlow($reportType, $reportPayload, $org, $meta),
            ReportType::REAL_CASH_BREAKDOWN => $this->formatRealCashBreakdown($reportType, $reportPayload, $org, $meta),
            ReportType::ACTIVITY_STATEMENT => $this->formatActivityStatement($reportType, $reportPayload, $org, $meta),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatDashboard(ReportType $type, array $payload, array $org, array $meta): array
    {
        $cash = $payload['cash_position'] ?? [];
        $fin = $payload['financial_position'] ?? [];
        $ar = $payload['receivables_kpi'] ?? [];

        return [
            'title' => $type->label(),
            'subtitle' => 'Ringkasan Eksekutif Posisi Kas, Neraca, Piutang & Integritas Buku Besar',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Total Kas & Bank GL', 'value' => $this->moneyCard($cash['total_cash_and_bank_gl'] ?? '0.00')],
                ['label' => 'Dana Terikat (21xx)', 'value' => $this->moneyCard($cash['total_restricted_funds_21xx'] ?? '0.00')],
                ['label' => 'Kas Bebas (Unrestricted)', 'value' => $this->moneyCard($cash['total_unrestricted_cash'] ?? '0.00')],
                ['label' => 'Total Aset', 'value' => $this->moneyCard($fin['total_assets'] ?? '0.00')],
                ['label' => 'Surplus/(Defisit)', 'value' => $this->moneyCard($fin['cumulative_surplus_deficit'] ?? '0.00')],
                ['label' => 'Piutang Beredar', 'value' => $this->moneyCard($ar['total_outstanding_amount'] ?? '0.00')],
            ],
            'sections' => [
                [
                    'heading' => 'Posisi Kas & Rekening Bank',
                    'columns' => [
                        ['key' => 'account_code', 'label' => 'Kode Akun', 'type' => 'text'],
                        ['key' => 'account_name', 'label' => 'Nama Akun', 'type' => 'text'],
                        ['key' => 'bank_account_number', 'label' => 'No. Rekening', 'type' => 'text'],
                        ['key' => 'gl_cash_balance', 'label' => 'Saldo Kas GL', 'type' => 'money'],
                        ['key' => 'restricted_fund_balance', 'label' => 'Dana Terikat', 'type' => 'money'],
                        ['key' => 'net_unrestricted_cash', 'label' => 'Kas Bebas', 'type' => 'money'],
                    ],
                    'rows' => $cash['by_cash_account'] ?? [],
                ],
                [
                    'heading' => 'Jurnal Terposting Terbaru',
                    'columns' => [
                        ['key' => 'entry_date', 'label' => 'Tanggal', 'type' => 'date'],
                        ['key' => 'entry_number', 'label' => 'No. Jurnal', 'type' => 'text'],
                        ['key' => 'entry_type', 'label' => 'Jenis', 'type' => 'text'],
                        ['key' => 'description', 'label' => 'Uraian', 'type' => 'text'],
                        ['key' => 'total_amount', 'label' => 'Nominal', 'type' => 'money'],
                    ],
                    'rows' => $payload['recent_posted_journals'] ?? [],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatBankBook(ReportType $type, array $payload, array $org, array $meta): array
    {
        $summary = $payload['summary'] ?? [];
        $sections = [];

        foreach ($payload['bank_books'] ?? [] as $book) {
            $bank = $book['bank_account'] ?? [];
            $gl = $book['gl_summary'] ?? [];
            $bankLabel = trim(($bank['bank_name'] ?? 'Rekening').' — '.($bank['account_number'] ?? '').' ('.($bank['coa_code'] ?? '').')');

            $sections[] = [
                'heading' => $bankLabel,
                'columns' => [
                    ['key' => 'entry_date', 'label' => 'Tanggal', 'type' => 'date'],
                    ['key' => 'entry_number', 'label' => 'No. Jurnal', 'type' => 'text'],
                    ['key' => 'reference', 'label' => 'Referensi', 'type' => 'text'],
                    ['key' => 'description', 'label' => 'Uraian', 'type' => 'text'],
                    ['key' => 'debit', 'label' => 'Masuk (Debit)', 'type' => 'money'],
                    ['key' => 'credit', 'label' => 'Keluar (Kredit)', 'type' => 'money'],
                    ['key' => 'running_balance', 'label' => 'Saldo Berjalan', 'type' => 'money'],
                ],
                'rows' => $book['movements'] ?? [],
                'totals' => [
                    'entry_date' => '',
                    'entry_number' => 'TOTAL',
                    'reference' => 'Saldo Awal: '.ExcelCellSanitizer::formatMoneyDisplay($gl['opening_balance'] ?? '0.00'),
                    'description' => 'Saldo Akhir',
                    'debit' => $gl['total_debit_in'] ?? '0.00',
                    'credit' => $gl['total_credit_out'] ?? '0.00',
                    'running_balance' => $gl['closing_balance'] ?? '0.00',
                ],
            ];
        }

        return [
            'title' => $type->label(),
            'subtitle' => 'Mutasi Buku Bank GL & Status Rekonsiliasi Rekening Koran',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Jumlah Rekening', 'value' => (string) ($summary['bank_account_count'] ?? 0)],
                ['label' => 'Saldo Awal Total', 'value' => $this->moneyCard($summary['total_opening_balance'] ?? '0.00')],
                ['label' => 'Total Masuk', 'value' => $this->moneyCard($summary['total_debit_in'] ?? '0.00')],
                ['label' => 'Total Keluar', 'value' => $this->moneyCard($summary['total_credit_out'] ?? '0.00')],
                ['label' => 'Saldo Akhir Total', 'value' => $this->moneyCard($summary['total_closing_balance'] ?? '0.00')],
            ],
            'sections' => $sections,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatGeneralJournal(ReportType $type, array $payload, array $org, array $meta): array
    {
        $summary = $payload['summary'] ?? [];
        $rows = [];

        foreach ($payload['entries'] ?? [] as $entry) {
            foreach ($entry['lines'] ?? [] as $line) {
                $rows[] = [
                    'entry_date' => $entry['entry_date'] ?? '',
                    'entry_number' => $entry['entry_number'] ?? '',
                    'entry_type' => $entry['entry_type'] ?? '',
                    'status' => $entry['status'] ?? '',
                    'account_code' => $line['account_code'] ?? '',
                    'account_name' => $line['account_name'] ?? '',
                    'description' => $line['description'] ?: ($entry['description'] ?? ''),
                    'debit' => $line['debit'] ?? '0.00',
                    'credit' => $line['credit'] ?? '0.00',
                ];
            }
        }

        return [
            'title' => $type->label(),
            'subtitle' => 'Daftar Entri Jurnal Umum Terposting (Draft Dikecualikan)',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Jumlah Jurnal', 'value' => (string) ($summary['entry_count'] ?? 0)],
                ['label' => 'Jumlah Baris', 'value' => (string) ($summary['line_count'] ?? 0)],
                ['label' => 'Total Debit', 'value' => $this->moneyCard($summary['total_debit'] ?? '0.00')],
                ['label' => 'Total Kredit', 'value' => $this->moneyCard($summary['total_credit'] ?? '0.00')],
            ],
            'sections' => [
                [
                    'heading' => 'Rincian Baris Jurnal Umum',
                    'columns' => [
                        ['key' => 'entry_date', 'label' => 'Tanggal', 'type' => 'date'],
                        ['key' => 'entry_number', 'label' => 'No. Jurnal', 'type' => 'text'],
                        ['key' => 'entry_type', 'label' => 'Jenis', 'type' => 'text'],
                        ['key' => 'account_code', 'label' => 'Kode Akun', 'type' => 'text'],
                        ['key' => 'account_name', 'label' => 'Nama Akun', 'type' => 'text'],
                        ['key' => 'description', 'label' => 'Uraian', 'type' => 'text'],
                        ['key' => 'debit', 'label' => 'Debit', 'type' => 'money'],
                        ['key' => 'credit', 'label' => 'Kredit', 'type' => 'money'],
                    ],
                    'rows' => $rows,
                    'totals' => [
                        'entry_date' => '',
                        'entry_number' => 'TOTAL',
                        'entry_type' => '',
                        'account_code' => '',
                        'account_name' => '',
                        'description' => ($summary['is_balanced'] ?? false) ? 'SEIMBANG (BALANCED)' : 'TIDAK SEIMBANG',
                        'debit' => $summary['total_debit'] ?? '0.00',
                        'credit' => $summary['total_credit'] ?? '0.00',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatGeneralLedger(ReportType $type, array $payload, array $org, array $meta): array
    {
        $summary = $payload['summary'] ?? [];
        $sections = [];

        foreach ($payload['accounts'] ?? [] as $acc) {
            $sections[] = [
                'heading' => ($acc['account_code'] ?? '').' — '.($acc['account_name'] ?? ''),
                'columns' => [
                    ['key' => 'entry_date', 'label' => 'Tanggal', 'type' => 'date'],
                    ['key' => 'entry_number', 'label' => 'No. Jurnal', 'type' => 'text'],
                    ['key' => 'reference', 'label' => 'Referensi', 'type' => 'text'],
                    ['key' => 'description', 'label' => 'Uraian', 'type' => 'text'],
                    ['key' => 'debit', 'label' => 'Debit', 'type' => 'money'],
                    ['key' => 'credit', 'label' => 'Kredit', 'type' => 'money'],
                    ['key' => 'running_balance', 'label' => 'Saldo', 'type' => 'money'],
                ],
                'rows' => $acc['movements'] ?? [],
                'totals' => [
                    'entry_date' => '',
                    'entry_number' => 'TOTAL AKUN',
                    'reference' => 'Saldo Awal: '.ExcelCellSanitizer::formatMoneyDisplay($acc['opening_balance'] ?? '0.00'),
                    'description' => 'Saldo Akhir',
                    'debit' => $acc['period_debit'] ?? '0.00',
                    'credit' => $acc['period_credit'] ?? '0.00',
                    'running_balance' => $acc['closing_balance'] ?? '0.00',
                ],
            ];
        }

        return [
            'title' => $type->label(),
            'subtitle' => 'Buku Besar Mutasi & Saldo Berjalan per Akun COA',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Jumlah Akun', 'value' => (string) ($summary['account_count'] ?? 0)],
                ['label' => 'Jumlah Mutasi', 'value' => (string) ($summary['movement_count'] ?? 0)],
                ['label' => 'Total Debit Periode', 'value' => $this->moneyCard($summary['total_period_debit'] ?? '0.00')],
                ['label' => 'Total Kredit Periode', 'value' => $this->moneyCard($summary['total_period_credit'] ?? '0.00')],
            ],
            'sections' => $sections,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatTrialBalance(ReportType $type, array $payload, array $org, array $meta): array
    {
        $summary = $payload['summary'] ?? [];

        return [
            'title' => $type->label(),
            'subtitle' => 'Neraca Saldo Pembukaan, Mutasi Periode, dan Saldo Akhir',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Jumlah Akun', 'value' => (string) ($summary['account_count'] ?? 0)],
                ['label' => 'Mutasi Debit', 'value' => $this->moneyCard($summary['total_period_debit'] ?? '0.00')],
                ['label' => 'Mutasi Kredit', 'value' => $this->moneyCard($summary['total_period_credit'] ?? '0.00')],
                ['label' => 'Saldo Akhir Debit', 'value' => $this->moneyCard($summary['total_ending_debit'] ?? '0.00')],
                ['label' => 'Saldo Akhir Kredit', 'value' => $this->moneyCard($summary['total_ending_credit'] ?? '0.00')],
            ],
            'sections' => [
                [
                    'heading' => 'Neraca Saldo per Akun',
                    'columns' => [
                        ['key' => 'account_code', 'label' => 'Kode', 'type' => 'text'],
                        ['key' => 'account_name', 'label' => 'Nama Akun', 'type' => 'text'],
                        ['key' => 'account_type', 'label' => 'Tipe', 'type' => 'text'],
                        ['key' => 'opening_debit', 'label' => 'Awal (Dr)', 'type' => 'money'],
                        ['key' => 'opening_credit', 'label' => 'Awal (Cr)', 'type' => 'money'],
                        ['key' => 'period_debit', 'label' => 'Mutasi (Dr)', 'type' => 'money'],
                        ['key' => 'period_credit', 'label' => 'Mutasi (Cr)', 'type' => 'money'],
                        ['key' => 'ending_debit', 'label' => 'Akhir (Dr)', 'type' => 'money'],
                        ['key' => 'ending_credit', 'label' => 'Akhir (Cr)', 'type' => 'money'],
                    ],
                    'rows' => $payload['rows'] ?? [],
                    'totals' => [
                        'account_code' => 'TOTAL',
                        'account_name' => ($summary['is_balanced'] ?? false) ? 'SEIMBANG (Rp 0,00 SELISIH)' : 'SELISIH',
                        'account_type' => '',
                        'opening_debit' => $summary['total_opening_debit'] ?? '0.00',
                        'opening_credit' => $summary['total_opening_credit'] ?? '0.00',
                        'period_debit' => $summary['total_period_debit'] ?? '0.00',
                        'period_credit' => $summary['total_period_credit'] ?? '0.00',
                        'ending_debit' => $summary['total_ending_debit'] ?? '0.00',
                        'ending_credit' => $summary['total_ending_credit'] ?? '0.00',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatReceivables(ReportType $type, array $payload, array $org, array $meta): array
    {
        $summary = $payload['summary'] ?? [];

        return [
            'title' => $type->label(),
            'subtitle' => 'Subledger Piutang Madrasah & Rekonsiliasi Akun Kontrol 1210',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Tagihan Aktif', 'value' => (string) ($summary['invoice_count'] ?? 0)],
                ['label' => 'Total Piutang Beredar', 'value' => $this->moneyCard($summary['total_outstanding'] ?? '0.00')],
                ['label' => 'Status Subledger vs GL', 'value' => (string) ($payload['reconciliation_status'] ?? 'UNKNOWN')],
            ],
            'sections' => [
                [
                    'heading' => 'Daftar Piutang Madrasah',
                    'columns' => [
                        ['key' => 'receivable_number', 'label' => 'No. Tagihan', 'type' => 'text'],
                        ['key' => 'counterparty_name', 'label' => 'Madrasah / Mitra', 'type' => 'text'],
                        ['key' => 'billing_period', 'label' => 'Periode', 'type' => 'text'],
                        ['key' => 'issue_date', 'label' => 'Tgl Terbit', 'type' => 'date'],
                        ['key' => 'due_date', 'label' => 'Jatuh Tempo', 'type' => 'date'],
                        ['key' => 'original_amount', 'label' => 'Tagihan Awal', 'type' => 'money'],
                        ['key' => 'paid_amount', 'label' => 'Terbayar', 'type' => 'money'],
                        ['key' => 'outstanding_amount', 'label' => 'Sisa Piutang', 'type' => 'money'],
                        ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
                    ],
                    'rows' => $payload['invoices'] ?? [],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatReceivableAging(ReportType $type, array $payload, array $org, array $meta): array
    {
        $summary = $payload['summary'] ?? [];

        return [
            'title' => $type->label(),
            'subtitle' => 'Analisis Umur Piutang Madrasah Berdasarkan Tanggal Jatuh Tempo',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Tagihan Beredar', 'value' => (string) ($summary['invoice_count'] ?? 0)],
                ['label' => 'Belum Jatuh Tempo', 'value' => $this->moneyCard($summary['not_yet_due'] ?? '0.00')],
                ['label' => '1–30 Hari', 'value' => $this->moneyCard($summary['days_1_30'] ?? '0.00')],
                ['label' => '> 90 Hari', 'value' => $this->moneyCard($summary['days_over_90'] ?? '0.00')],
                ['label' => 'Total Piutang', 'value' => $this->moneyCard($summary['total_outstanding'] ?? '0.00')],
            ],
            'sections' => [
                [
                    'heading' => 'Rekapitulasi Aging per Madrasah',
                    'columns' => [
                        ['key' => 'counterparty_code', 'label' => 'Kode', 'type' => 'text'],
                        ['key' => 'counterparty_name', 'label' => 'Madrasah', 'type' => 'text'],
                        ['key' => 'not_yet_due', 'label' => 'Belum JT', 'type' => 'money'],
                        ['key' => 'days_1_30', 'label' => '1-30 Hr', 'type' => 'money'],
                        ['key' => 'days_31_60', 'label' => '31-60 Hr', 'type' => 'money'],
                        ['key' => 'days_61_90', 'label' => '61-90 Hr', 'type' => 'money'],
                        ['key' => 'days_over_90', 'label' => '>90 Hr', 'type' => 'money'],
                        ['key' => 'total_outstanding', 'label' => 'Total Sisa', 'type' => 'money'],
                    ],
                    'rows' => $payload['by_counterparty'] ?? [],
                ],
                [
                    'heading' => 'Rincian Tagihan Aging',
                    'columns' => [
                        ['key' => 'receivable_number', 'label' => 'No. Tagihan', 'type' => 'text'],
                        ['key' => 'counterparty_name', 'label' => 'Madrasah', 'type' => 'text'],
                        ['key' => 'due_date', 'label' => 'Jatuh Tempo', 'type' => 'date'],
                        ['key' => 'days_overdue', 'label' => 'Hari Terlambat', 'type' => 'integer'],
                        ['key' => 'aging_bucket_label', 'label' => 'Kategori Umur', 'type' => 'text'],
                        ['key' => 'outstanding_as_of_date', 'label' => 'Sisa Piutang', 'type' => 'money'],
                    ],
                    'rows' => $payload['items'] ?? [],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatFundAllocations(ReportType $type, array $payload, array $org, array $meta): array
    {
        $summary = $payload['summary'] ?? [];

        return [
            'title' => $type->label(),
            'subtitle' => 'Posisi & Realisasi Dana Terikat (21xx) serta Rekonsiliasi Subledger',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Saldo Dana GL (21xx)', 'value' => $this->moneyCard($summary['gl_carrying_balance'] ?? '0.00')],
                ['label' => 'Komitmen Dana', 'value' => $this->moneyCard($summary['committed'] ?? '0.00')],
                ['label' => 'Dana Tersedia', 'value' => $this->moneyCard($summary['available_balance'] ?? '0.00')],
                ['label' => 'Status Subledger', 'value' => (string) ($payload['reconciliation_status'] ?? 'UNKNOWN')],
            ],
            'sections' => [
                [
                    'heading' => 'Posisi per Dana Terikat',
                    'columns' => [
                        ['key' => 'fund_code', 'label' => 'Kode Dana', 'type' => 'text'],
                        ['key' => 'fund_name', 'label' => 'Nama Dana', 'type' => 'text'],
                        ['key' => 'fund_type', 'label' => 'Tipe', 'type' => 'text'],
                        ['key' => 'allocated', 'label' => 'Alokasi', 'type' => 'money'],
                        ['key' => 'disbursed', 'label' => 'Realisasi', 'type' => 'money'],
                        ['key' => 'returned', 'label' => 'Pengembalian', 'type' => 'money'],
                        ['key' => 'gl_carrying_balance', 'label' => 'Saldo Bersih', 'type' => 'money'],
                        ['key' => 'available_balance', 'label' => 'Tersedia', 'type' => 'money'],
                    ],
                    'rows' => $payload['by_fund'] ?? [],
                ],
                [
                    'heading' => 'Daftar Dokumen Alokasi Dana',
                    'columns' => [
                        ['key' => 'allocation_number', 'label' => 'No. Alokasi', 'type' => 'text'],
                        ['key' => 'allocation_date', 'label' => 'Tanggal', 'type' => 'date'],
                        ['key' => 'fund_name', 'label' => 'Nama Dana', 'type' => 'text'],
                        ['key' => 'bank_account_number', 'label' => 'Rekening', 'type' => 'text'],
                        ['key' => 'allocated_amount', 'label' => 'Dialokasikan', 'type' => 'money'],
                        ['key' => 'disbursed_amount', 'label' => 'Direalisasikan', 'type' => 'money'],
                        ['key' => 'available_amount', 'label' => 'Tersedia', 'type' => 'money'],
                        ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
                    ],
                    'rows' => $payload['allocations'] ?? [],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatBankReconciliations(ReportType $type, array $payload, array $org, array $meta): array
    {
        $summary = $payload['summary'] ?? [];

        return [
            'title' => $type->label(),
            'subtitle' => 'Ringkasan Sesi Rekonsiliasi Bank Lintas Rekening & Selisih Tidak Terjelaskan',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Jumlah Sesi', 'value' => (string) ($summary['session_count'] ?? count($payload['sessions'] ?? []))],
                ['label' => 'Sesi Completed', 'value' => (string) ($summary['completed_count'] ?? 0)],
                ['label' => 'Sesi Seimbang', 'value' => (string) ($summary['balanced_count'] ?? 0)],
            ],
            'sections' => [
                [
                    'heading' => 'Daftar Sesi Rekonsiliasi Bank',
                    'columns' => [
                        ['key' => 'reconciliation_number', 'label' => 'No. Rekonsiliasi', 'type' => 'text'],
                        ['key' => 'reconciliation_date', 'label' => 'Tanggal', 'type' => 'date'],
                        ['key' => 'fiscal_period_code', 'label' => 'Periode', 'type' => 'text'],
                        ['key' => 'bank_name', 'label' => 'Bank', 'type' => 'text'],
                        ['key' => 'account_number', 'label' => 'No. Rekening', 'type' => 'text'],
                        ['key' => 'statement_ending_balance', 'label' => 'Saldo Bank', 'type' => 'money'],
                        ['key' => 'ledger_ending_balance', 'label' => 'Saldo Buku GL', 'type' => 'money'],
                        ['key' => 'unexplained_difference', 'label' => 'Selisih', 'type' => 'money'],
                        ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
                    ],
                    'rows' => $payload['sessions'] ?? [],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatBalanceSheet(ReportType $type, array $payload, array $org, array $meta): array
    {
        $assets = $payload['assets'] ?? [];
        $liabilities = $payload['liabilities'] ?? [];
        $equity = $payload['equity'] ?? [];
        $summary = $payload['summary'] ?? [];

        $assetRows = [];
        foreach (['cash_and_bank' => 'Kas & Setara Kas', 'receivables' => 'Piutang Madrasah', 'other_assets' => 'Aset Lainnya'] as $key => $group) {
            foreach ($assets[$key]['items'] ?? [] as $item) {
                $assetRows[] = array_merge($item, ['group_label' => $group]);
            }
        }

        $liabEquityRows = [];
        foreach (['restricted_funds' => 'Dana Terikat (21xx)', 'unapplied_cash' => 'Titipan / Unapplied (2200)', 'other_liabilities' => 'Liabilitas Lainnya'] as $key => $group) {
            foreach ($liabilities[$key]['items'] ?? [] as $item) {
                $liabEquityRows[] = array_merge($item, ['group_label' => $group]);
            }
        }
        foreach ($equity['items'] ?? [] as $item) {
            $liabEquityRows[] = array_merge($item, ['group_label' => 'Ekuitas']);
        }
        $liabEquityRows[] = [
            'group_label' => 'Ekuitas Berjalan (AD-P01)',
            'account_code' => '3200-RUN',
            'account_name' => 'Surplus / (Defisit) Periode Berjalan (4xxx - 5xxx)',
            'balance' => $equity['current_period_surplus_deficit'] ?? '0.00',
        ];

        return [
            'title' => $type->label(),
            'subtitle' => 'Laporan Posisi Keuangan ISAK 35 (Aset = Liabilitas & Dana Terikat + Aset Neto)',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Total Aset', 'value' => $this->moneyCard($summary['total_assets'] ?? '0.00')],
                ['label' => 'Total Liabilitas & Dana', 'value' => $this->moneyCard($summary['total_liabilities'] ?? '0.00')],
                ['label' => 'Total Aset Neto', 'value' => $this->moneyCard($summary['total_equity'] ?? '0.00')],
                ['label' => 'Keseimbangan Neraca', 'value' => ($summary['is_balanced'] ?? false) ? 'SEIMBANG (Rp 0,00)' : 'TIDAK SEIMBANG'],
            ],
            'sections' => [
                [
                    'heading' => 'ASET',
                    'columns' => [
                        ['key' => 'group_label', 'label' => 'Kelompok', 'type' => 'text'],
                        ['key' => 'account_code', 'label' => 'Kode Akun', 'type' => 'text'],
                        ['key' => 'account_name', 'label' => 'Nama Akun', 'type' => 'text'],
                        ['key' => 'balance', 'label' => 'Saldo', 'type' => 'money'],
                    ],
                    'rows' => $assetRows,
                    'totals' => [
                        'group_label' => 'TOTAL ASET',
                        'account_code' => '',
                        'account_name' => '',
                        'balance' => $summary['total_assets'] ?? '0.00',
                    ],
                ],
                [
                    'heading' => 'LIABILITAS, DANA TERIKAT & EKUITAS',
                    'columns' => [
                        ['key' => 'group_label', 'label' => 'Kelompok', 'type' => 'text'],
                        ['key' => 'account_code', 'label' => 'Kode Akun', 'type' => 'text'],
                        ['key' => 'account_name', 'label' => 'Nama Akun', 'type' => 'text'],
                        ['key' => 'balance', 'label' => 'Saldo', 'type' => 'money'],
                    ],
                    'rows' => $liabEquityRows,
                    'totals' => [
                        'group_label' => 'TOTAL LIABILITAS & EKUITAS',
                        'account_code' => '',
                        'account_name' => '',
                        'balance' => $summary['total_liabilities_and_equity'] ?? '0.00',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatCashFlow(ReportType $type, array $payload, array $org, array $meta): array
    {
        $sec = $payload['sections'] ?? [];
        $summary = $payload['summary'] ?? [];
        $rows = [];

        $sectionLabels = [
            'operating_inflows' => 'Arus Kas Masuk Operasional',
            'operating_outflows' => 'Arus Kas Keluar Operasional',
            'restricted_fund_flows' => 'Arus Kas Dana Terikat / Program',
            'inter_account_transfers' => 'Pemindahan Antar Rekening',
        ];

        foreach ($sectionLabels as $key => $label) {
            foreach ($sec[$key]['items'] ?? [] as $item) {
                $rows[] = [
                    'section_label' => $label,
                    'entry_date' => $item['entry_date'] ?? '',
                    'entry_number' => $item['entry_number'] ?? '',
                    'description' => $item['description'] ?? '',
                    'contra' => implode(', ', $item['contra_accounts'] ?? []),
                    'cash_in' => $item['cash_in'] ?? '0.00',
                    'cash_out' => $item['cash_out'] ?? '0.00',
                    'net_amount' => $item['net_amount'] ?? '0.00',
                ];
            }
        }

        return [
            'title' => $type->label(),
            'subtitle' => 'Laporan Arus Kas Resmi LP Ma\'arif NU & Rekonsiliasi Saldo Kas GL',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Saldo Awal Kas', 'value' => $this->moneyCard($summary['opening_cash_balance'] ?? '0.00')],
                ['label' => 'Arus Masuk', 'value' => $this->moneyCard($summary['total_inflows'] ?? '0.00')],
                ['label' => 'Arus Keluar', 'value' => $this->moneyCard($summary['total_outflows'] ?? '0.00')],
                ['label' => 'Kenaikan/(Penurunan) Bersih', 'value' => $this->moneyCard($summary['net_cash_change'] ?? '0.00')],
                ['label' => 'Saldo Akhir Kas GL', 'value' => $this->moneyCard($summary['gl_ending_cash_balance'] ?? '0.00')],
            ],
            'sections' => [
                [
                    'heading' => 'Rincian Arus Kas per Klasifikasi (D10)',
                    'columns' => [
                        ['key' => 'section_label', 'label' => 'Klasifikasi', 'type' => 'text'],
                        ['key' => 'entry_date', 'label' => 'Tanggal', 'type' => 'date'],
                        ['key' => 'entry_number', 'label' => 'No. Jurnal', 'type' => 'text'],
                        ['key' => 'description', 'label' => 'Uraian', 'type' => 'text'],
                        ['key' => 'contra', 'label' => 'Akun Lawan', 'type' => 'text'],
                        ['key' => 'cash_in', 'label' => 'Kas Masuk', 'type' => 'money'],
                        ['key' => 'cash_out', 'label' => 'Kas Keluar', 'type' => 'money'],
                        ['key' => 'net_amount', 'label' => 'Arus Bersih', 'type' => 'money'],
                    ],
                    'rows' => $rows,
                    'totals' => [
                        'section_label' => 'TOTAL BERSIH',
                        'entry_date' => '',
                        'entry_number' => '',
                        'description' => ($summary['is_reconciled_to_gl'] ?? false) ? 'COCOK DENGAN KAS GL (11xx)' : 'SELISIH GL',
                        'contra' => '',
                        'cash_in' => $summary['total_inflows'] ?? '0.00',
                        'cash_out' => $summary['total_outflows'] ?? '0.00',
                        'net_amount' => $summary['net_cash_change'] ?? '0.00',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatRealCashBreakdown(ReportType $type, array $payload, array $org, array $meta): array
    {
        $summary = $payload['summary'] ?? [];

        return [
            'title' => $type->label(),
            'subtitle' => 'Proyeksi Rincian Kas Riil: Saldo GL (11xx) vs Dana Terikat (21xx) vs Titipan (2200) vs Kas Bebas',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Total Kas & Bank GL', 'value' => $this->moneyCard($summary['total_cash_and_bank_gl'] ?? '0.00')],
                ['label' => 'Dana Terikat (21xx)', 'value' => $this->moneyCard($summary['total_restricted_funds_21xx'] ?? '0.00')],
                ['label' => 'Titipan / Unapplied (2200)', 'value' => $this->moneyCard($summary['total_unapplied_cash_2200'] ?? '0.00')],
                ['label' => 'Kas Bebas (Unrestricted)', 'value' => $this->moneyCard($summary['total_unrestricted_cash'] ?? '0.00')],
            ],
            'sections' => [
                [
                    'heading' => 'Rincian Kas & Bank per Rekening GL',
                    'columns' => [
                        ['key' => 'account_code', 'label' => 'Kode Akun', 'type' => 'text'],
                        ['key' => 'account_name', 'label' => 'Nama Akun', 'type' => 'text'],
                        ['key' => 'bank_name', 'label' => 'Bank', 'type' => 'text'],
                        ['key' => 'bank_account_number', 'label' => 'No. Rekening', 'type' => 'text'],
                        ['key' => 'gl_cash_balance', 'label' => 'Saldo Kas GL', 'type' => 'money'],
                        ['key' => 'restricted_fund_balance', 'label' => 'Dana Terikat', 'type' => 'money'],
                        ['key' => 'net_unrestricted_cash', 'label' => 'Kas Bebas', 'type' => 'money'],
                    ],
                    'rows' => $payload['by_cash_account'] ?? [],
                    'totals' => [
                        'account_code' => 'TOTAL',
                        'account_name' => ($summary['is_tied_to_gl'] ?? false) ? 'TIE-OUT GL 100%' : 'SELISIH',
                        'bank_name' => '',
                        'bank_account_number' => 'Titipan 2200: '.ExcelCellSanitizer::formatMoneyDisplay($summary['total_unapplied_cash_2200'] ?? '0.00'),
                        'gl_cash_balance' => $summary['total_cash_and_bank_gl'] ?? '0.00',
                        'restricted_fund_balance' => $summary['total_restricted_funds_21xx'] ?? '0.00',
                        'net_unrestricted_cash' => $summary['total_unrestricted_cash'] ?? '0.00',
                    ],
                ],
                [
                    'heading' => 'Rincian Dana Terikat (21xx)',
                    'columns' => [
                        ['key' => 'fund_code', 'label' => 'Kode Dana', 'type' => 'text'],
                        ['key' => 'fund_name', 'label' => 'Nama Dana', 'type' => 'text'],
                        ['key' => 'fund_type', 'label' => 'Tipe', 'type' => 'text'],
                        ['key' => 'gl_carrying_balance', 'label' => 'Saldo Terikat', 'type' => 'money'],
                        ['key' => 'committed', 'label' => 'Komitmen', 'type' => 'money'],
                        ['key' => 'available_balance', 'label' => 'Tersedia', 'type' => 'money'],
                    ],
                    'rows' => $payload['by_fund'] ?? [],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $org
     * @param  array<string, string>  $meta
     * @return array<string, mixed>
     */
    private function formatActivityStatement(ReportType $type, array $payload, array $org, array $meta): array
    {
        $summary = $payload['summary'] ?? [];
        $revenues = $payload['revenues'] ?? [];
        $expenses = $payload['expenses'] ?? [];

        return [
            'title' => $type->label(),
            'subtitle' => 'Laporan Aktivitas Entitas Berorientasi Nonlaba (ISAK 35 — Pendapatan, Beban & Surplus/Defisit)',
            'organization' => $org,
            'meta' => $meta,
            'summary_cards' => [
                ['label' => 'Total Pendapatan (4xxx)', 'value' => $this->moneyCard($summary['total_revenue'] ?? '0.00')],
                ['label' => 'Total Beban (5xxx)', 'value' => $this->moneyCard($summary['total_expense'] ?? '0.00')],
                ['label' => 'Surplus / (Defisit)', 'value' => $this->moneyCard($summary['surplus_deficit'] ?? '0.00')],
                ['label' => 'Aset Neto Akhir', 'value' => $this->moneyCard($summary['ending_net_assets'] ?? '0.00')],
            ],
            'sections' => [
                [
                    'heading' => 'PENDAPATAN YAYASAN (4xxx)',
                    'columns' => [
                        ['key' => 'account_code', 'label' => 'Kode Akun', 'type' => 'text'],
                        ['key' => 'account_name', 'label' => 'Nama Akun', 'type' => 'text'],
                        ['key' => 'report_group', 'label' => 'Kelompok', 'type' => 'text'],
                        ['key' => 'amount', 'label' => 'Jumlah', 'type' => 'money'],
                    ],
                    'rows' => $revenues['items'] ?? [],
                    'totals' => [
                        'account_code' => 'TOTAL',
                        'account_name' => 'Total Pendapatan Periode',
                        'report_group' => '',
                        'amount' => $revenues['total'] ?? '0.00',
                    ],
                ],
                [
                    'heading' => 'BEBAN YAYASAN (5xxx)',
                    'columns' => [
                        ['key' => 'account_code', 'label' => 'Kode Akun', 'type' => 'text'],
                        ['key' => 'account_name', 'label' => 'Nama Akun', 'type' => 'text'],
                        ['key' => 'report_group', 'label' => 'Kelompok', 'type' => 'text'],
                        ['key' => 'amount', 'label' => 'Jumlah', 'type' => 'money'],
                    ],
                    'rows' => $expenses['items'] ?? [],
                    'totals' => [
                        'account_code' => 'TOTAL',
                        'account_name' => 'Total Beban Periode',
                        'report_group' => '',
                        'amount' => $expenses['total'] ?? '0.00',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveOrganizationMeta(int $organizationId): array
    {
        if ($organizationId <= 0) {
            return ['id' => 0, 'code' => 'LP-MAARIF', 'name' => 'Lembaga Pendidikan Ma\'arif NU PCNU Cilacap'];
        }

        $org = Organization::find($organizationId);

        return [
            'id' => $organizationId,
            'code' => $org?->code ?? 'LP-MAARIF',
            'name' => $org?->name ?? 'Lembaga Pendidikan Ma\'arif NU PCNU Cilacap',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $filters
     * @return array<string, string>
     */
    private function buildMeta(array $payload, array $filters): array
    {
        $meta = [];
        if (! empty($filters['fiscal_period_code'])) {
            $meta['Periode Fiskal'] = (string) $filters['fiscal_period_code'];
        }
        if (! empty($filters['date_from']) || ! empty($filters['date_to'])) {
            $meta['Rentang Tanggal'] = ($filters['date_from'] ?? '...').' s/d '.($filters['date_to'] ?? $filters['as_of_date'] ?? '...');
        } elseif (! empty($payload['as_of_date']) || ! empty($filters['as_of_date'])) {
            $meta['Per Tanggal'] = (string) ($payload['as_of_date'] ?? $filters['as_of_date']);
        }
        $meta['Mata Uang'] = 'IDR (Rupiah)';
        $meta['Dicetak Pada'] = now('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB';

        return $meta;
    }

    private function moneyCard(string|int|null $amount): string
    {
        return 'Rp '.ExcelCellSanitizer::formatMoneyDisplay($amount);
    }
}
