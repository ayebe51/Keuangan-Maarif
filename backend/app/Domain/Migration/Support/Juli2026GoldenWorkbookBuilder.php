<?php

namespace App\Domain\Migration\Support;

use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Generates the official 8-sheet July 2026 golden workbook fixture
 * at database/fixtures/JULI_2026_GOLDEN.xlsx using PhpSpreadsheet.
 * Permanently omits the out-of-scope 9th sheet per Rule R14/L3.
 */
final class Juli2026GoldenWorkbookBuilder
{
    public const DEFAULT_PATH = 'database/fixtures/JULI_2026_GOLDEN.xlsx';

    public static function buildToPath(?string $targetPath = null): string
    {
        $path = $targetPath ?? base_path(self::DEFAULT_PATH);
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        $opening = Juli2026GoldenWorkbookData::openingBalance();
        $summary = Juli2026GoldenWorkbookData::cashFlowAndEndingSummary();

        self::buildNeracaAwal($spreadsheet, $opening);
        self::buildRekapBankSheet(
            $spreadsheet,
            'REKAP REK GIRO 308',
            'BRI GIRO BULAN JULI 2026',
            'REKAP REKENING GIRO',
            headerRowStart: 7,
            openingRow: 9,
            openingBalance: $opening['bank_accounts']['1105']['balance'],
            rows: Juli2026GoldenWorkbookData::giro308Rows()
        );
        self::buildRekapBankSheet(
            $spreadsheet,
            'REKAP REK GIRO 304',
            'BRI GIRO BULAN JULI 2026',
            'REKAP REKENING GIRO',
            headerRowStart: 5,
            openingRow: 7,
            openingBalance: $opening['bank_accounts']['1104']['balance'],
            rows: Juli2026GoldenWorkbookData::giro304Rows()
        );
        self::buildRekapBankSheet(
            $spreadsheet,
            'REKAP REK TABUNGAN 538',
            'BRI TABUNGAN BULAN JULI 2026',
            'REKAP REKENING TABUNGAN',
            headerRowStart: 5,
            openingRow: 7,
            openingBalance: $opening['bank_accounts']['1103']['balance'],
            rows: Juli2026GoldenWorkbookData::tabungan538Rows()
        );
        self::buildJurnalUmumSheet($spreadsheet, $summary);
        self::buildNeracaAkhir($spreadsheet, $opening, $summary['ending_balance']);
        self::buildArusKas($spreadsheet, $summary['cash_flow']);
        self::buildRincianKasRiil($spreadsheet, $summary['rincian_kas_riil']);

        $writer = new Xlsx($spreadsheet);
        $writer->save($path);

        return $path;
    }

    /**
     * @param  array<string, mixed>  $opening
     */
    private static function buildNeracaAwal(Spreadsheet $spreadsheet, array $opening): void
    {
        $sheet = new Worksheet($spreadsheet, 'NERACA AWAL BULAN');
        $spreadsheet->addSheet($sheet);

        $sheet->setCellValue('A1', "PC LP MA'ARIF NU KAB. CILACAP");
        $sheet->setCellValue('A2', 'NERACA');
        $sheet->setCellValue('A3', 'Per 1 Juli 2026');
        $sheet->setCellValue('A5', 'AKTIVA');
        $sheet->setCellValue('D5', 'PASIVA');
        $sheet->setCellValue('A7', 'Kas');
        $sheet->setCellValue('C7', (float) $opening['cash']);

        $sheet->setCellValue('A8', 'Piutang Sebelum Briva');
        $sheet->setCellValue('A9', 'MI');
        foreach ($opening['receivables_pre_briva_mi'] as $item) {
            $r = $item['row'];
            $sheet->setCellValue("A{$r}", $item['label']);
            $sheet->setCellValue("B{$r}", (float) $item['amount']);
        }
        $sheet->setCellValue('B25', '=SUM(B10:B24)');

        $sheet->setCellValue('A27', 'MTs');
        foreach ($opening['receivables_pre_briva_mts'] as $item) {
            $r = $item['row'];
            $sheet->setCellValue("A{$r}", $item['label']);
            $sheet->setCellValue("B{$r}", (float) $item['amount']);
        }
        $sheet->setCellValue('B39', '=SUM(B28:B38)');
        $sheet->setCellValue('A40', 'Jumlah Piutang Sebelum Briva');
        $sheet->setCellValue('B40', '=B25+B39');

        $sheet->setCellValue('A42', 'Piutang Setelah Briva');
        $sheet->setCellValue('A43', 'MI');
        foreach ($opening['receivables_post_briva'] as $item) {
            $r = $item['row'];
            $sheet->setCellValue("A{$r}", $item['label']);
            $sheet->setCellValue("B{$r}", (float) $item['amount']);
        }
        $sheet->setCellValue('B69', '=SUM(B44:B68)');
        $sheet->setCellValue('A74', 'Jumlah Piutang Setelah Briva');
        $sheet->setCellValue('B74', '=B69');
        $sheet->setCellValue('A75', 'Jumlah Piutang');
        $sheet->setCellValue('C75', '=B40+B74');

        $sheet->setCellValue('A79', 'BRI Tabungan');
        $sheet->setCellValue('C79', (float) $opening['bank_accounts']['1103']['balance']);
        $sheet->setCellValue('A80', 'BRI Giro 304');
        $sheet->setCellValue('C80', (float) $opening['bank_accounts']['1104']['balance']);
        $sheet->setCellValue('A81', 'BRI Giro 308');
        $sheet->setCellValue('C81', (float) $opening['bank_accounts']['1105']['balance']);
        $sheet->setCellValue('A83', 'TOTAL AKTIVA');
        $sheet->setCellValue('C83', '=C75+C7+C79+C80+C81');

        $sheet->setCellValue('D8', 'Alokasi Ops Sebelum Briva');
        foreach ($opening['allocations_pre_briva'] as $item) {
            $r = $item['row'];
            $sheet->setCellValue("D{$r}", $item['label']);
            $sheet->setCellValue("E{$r}", (float) $item['amount']);
        }
        $sheet->setCellValue('D26', 'Jumlah Alokasi Ops Sebelum Briva');
        $sheet->setCellValue('E26', '=SUM(E9:E25)');

        $sheet->setCellValue('D28', 'Alokasi Ops Setelah Briva');
        foreach ($opening['allocations_post_briva'] as $item) {
            $r = $item['row'];
            $sheet->setCellValue("D{$r}", $item['label']);
            $sheet->setCellValue("E{$r}", (float) $item['amount']);
        }
        $sheet->setCellValue('D75', 'Jumlah Alokasi Ops Setelah Briva');
        $sheet->setCellValue('E75', '=SUM(E28:E74)');
        $sheet->setCellValue('D78', 'Jumlah');
        $sheet->setCellValue('E78', '=E25+E75');
        $sheet->setCellValue('D80', 'Modal');
        $sheet->setCellValue('E80', 0.0);
        $sheet->setCellValue('D83', 'TOTAL PASIVA');
        $sheet->setCellValue('E83', '=SUM(E78:E82)');
        $sheet->setCellValue('F83', '=E83-C83');
        $sheet->setCellValue('D85', 'Cilacap, 1 Juli 2026');
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private static function buildRekapBankSheet(
        Spreadsheet $spreadsheet,
        string $sheetName,
        string $titleLine2,
        string $sideTitle2,
        int $headerRowStart,
        int $openingRow,
        string $openingBalance,
        array $rows
    ): void {
        $sheet = new Worksheet($spreadsheet, $sheetName);
        $spreadsheet->addSheet($sheet);

        $sheet->setCellValue('A1', 'DATA LAPORAN TRANSAKSI');
        $sheet->setCellValue('A2', $titleLine2);
        $sheet->setCellValue('A3', "LP MA'ARIF NU PCNU CILACAP");

        $sheet->setCellValue('I1', "PC LP MA'ARIF NU CILACAP");
        $sheet->setCellValue('I2', $sideTitle2);
        $sheet->setCellValue('I3', 'Per 31 Juli 2026');
        $sheet->setCellValue('I4', 'No');
        $sheet->setCellValue('J4', 'Keterangan');
        $sheet->setCellValue('K4', 'Kode');
        $sheet->setCellValue('L4', 'Nominal');
        $sheet->setCellValue('L5', 'Pengeluaran');
        $sheet->setCellValue('M5', 'Pemasukan');

        $h1 = $headerRowStart;
        $h2 = $headerRowStart + 1;
        $sheet->setCellValue("A{$h1}", 'Tanggal Transaksi');
        $sheet->setCellValue("B{$h1}", 'Keterangan');
        $sheet->setCellValue("E{$h1}", 'Debet');
        $sheet->setCellValue("F{$h1}", 'Kredit');
        $sheet->setCellValue("G{$h1}", 'Saldo');

        $sheet->setCellValue("B{$h2}", 'Pengirim/Penerima');
        $sheet->setCellValue("C{$h2}", 'Uraian Transaksi');
        $sheet->setCellValue("D{$h2}", 'Kode');

        $sheet->setCellValue("C{$openingRow}", 'Saldo Awal');
        $sheet->setCellValue("G{$openingRow}", (float) $openingBalance);

        $firstDataRow = $openingRow + 1;
        $lastDataRow = $openingRow;
        foreach ($rows as $row) {
            $r = $row['row'];
            $lastDataRow = max($lastDataRow, $r);
            $prev = $r - 1;
            $sheet->setCellValue("A{$r}", ExcelDate::PHPToExcel(strtotime($row['date'])));
            $sheet->getStyle("A{$r}")->getNumberFormat()->setFormatCode('m/d/yyyy');
            $sheet->setCellValue("B{$r}", $row['counterparty']);
            $sheet->setCellValue("C{$r}", $row['description']);
            $sheet->setCellValue("D{$r}", $row['code']);
            if ((float) $row['debit'] > 0) {
                $sheet->setCellValue("E{$r}", (float) $row['debit']);
            }
            if ((float) $row['credit'] > 0) {
                $sheet->setCellValue("F{$r}", (float) $row['credit']);
            }
            $sheet->setCellValue("G{$r}", "=G{$prev}-E{$r}+F{$r}");
        }

        $totalRow = $lastDataRow + 1;
        $sheet->setCellValue("B{$totalRow}", 'TOTAL');
        $sheet->setCellValue("E{$totalRow}", "=SUM(E{$firstDataRow}:E{$lastDataRow})");
        $sheet->setCellValue("F{$totalRow}", "=SUM(F{$firstDataRow}:F{$lastDataRow})");
        $sheet->setCellValue("G{$totalRow}", "=G{$lastDataRow}");

        $sigRow = $totalRow + 4;
        $sheet->setCellValue("A{$sigRow}", 'Cilacap, 31 Juli 2026');
        $sheet->setCellValue('A'.($sigRow + 1), 'PENGURUS CABANG NAHDLATUL ULAMA');
        $sheet->setCellValue('A'.($sigRow + 2), "LEMBAGA PENDIDIKAN MA'ARIF NU");
        $sheet->setCellValue('A'.($sigRow + 3), 'KABUPATEN CILACAP');

        // Side summary table (columns I..M) to faithfully mirror multi-table layout
        $codes = array_values(array_unique(array_map(fn ($r) => $r['code'], $rows)));
        foreach ($codes as $idx => $code) {
            $sr = 6 + $idx;
            $sheet->setCellValue("I{$sr}", $idx + 1);
            $sheet->setCellValue("J{$sr}", "Kode {$code}");
            $sheet->setCellValue("K{$sr}", $code);
            $sheet->setCellValue("L{$sr}", "=SUMIF(\$D\${$firstDataRow}:\$D\${$lastDataRow},K{$sr},\$E\${$firstDataRow}:\$E\${$lastDataRow})");
            $sheet->setCellValue("M{$sr}", "=SUMIF(\$D\${$firstDataRow}:\$D\${$lastDataRow},K{$sr},\$F\${$firstDataRow}:\$F\${$lastDataRow})");
        }
        $sideTotalRow = 6 + count($codes);
        $sheet->setCellValue("J{$sideTotalRow}", 'Jumlah');
        $lastCodeRow = $sideTotalRow - 1;
        $sheet->setCellValue("L{$sideTotalRow}", "=SUM(L6:L{$lastCodeRow})");
        $sheet->setCellValue("M{$sideTotalRow}", "=SUM(M6:M{$lastCodeRow})");
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private static function buildJurnalUmumSheet(Spreadsheet $spreadsheet, array $summary): void
    {
        $sheet = new Worksheet($spreadsheet, 'JURNAL UMUM & REKAPITULASI');
        $spreadsheet->addSheet($sheet);

        $sheet->setCellValue('A1', "PC LP MA'ARIF NU CILACAP");
        $sheet->setCellValue('A2', 'JURNAL UMUM');
        $sheet->setCellValue('A3', 'Per 31 Juli 2026');
        $sheet->setCellValue('A4', 'Tanggal');
        $sheet->setCellValue('C4', 'Keterangan');
        $sheet->setCellValue('E4', 'Kode');
        $sheet->setCellValue('F4', 'SALDO');
        $sheet->setCellValue('F5', 'D');
        $sheet->setCellValue('G5', 'K');

        $sheet->setCellValue('AL1', "PC LP MA'ARIF NU CILACAP");
        $sheet->setCellValue('AL2', 'REKAPITULASI JURNAL UMUM');
        $sheet->setCellValue('AL3', 'Per 31 Juli 2026');
        $sheet->setCellValue('AM4', 'Keterangan');
        $sheet->setCellValue('AN4', 'Kode');
        $sheet->setCellValue('AO5', 'D');
        $sheet->setCellValue('AP5', 'K');

        $lastRow = 6;
        foreach (Juli2026GoldenWorkbookData::cashJournalEntries() as $entryIdx => $voucher) {
            $firstLine = $voucher['lines'][0];
            $firstLineRow = $firstLine['row'];
            if ($entryIdx === 0) {
                $sheet->setCellValue("A{$firstLineRow}", 2026);
                $sheet->setCellValue('A'.($firstLineRow + 1), 'Juli');
            }
            $day = (int) date('j', strtotime($voucher['date']));
            $sheet->setCellValue("B{$firstLineRow}", $day);

            foreach ($voucher['lines'] as $line) {
                $r = $line['row'];
                $lastRow = max($lastRow, $r);
                if ((float) $line['debit'] > 0) {
                    $sheet->setCellValue("C{$r}", $line['label']);
                    $sheet->setCellValue("F{$r}", (float) $line['debit']);
                } else {
                    $sheet->setCellValue("D{$r}", $line['label']);
                    $sheet->setCellValue("G{$r}", (float) $line['credit']);
                }
                $sheet->setCellValue("E{$r}", $line['code']);
            }
            $memoRow = $lastRow + 1;
            $sheet->setCellValue("C{$memoRow}", $voucher['memo']);
            $lastRow = $memoRow;
        }

        // Bank recap rows matching rows 418..472 in workbook
        $recap = $summary['journal_recap'];
        $sheet->setCellValue('C417', 'Rekap Buku Rekening Koran');
        $sheet->setCellValue('C418', 'BRI Giro 308');
        $sheet->setCellValue('E418', '1105');
        $sheet->setCellValue('F418', (float) $recap['giro_308_debit']);
        $sheet->setCellValue('C422', 'Biaya Administrasi & Umum');
        $sheet->setCellValue('E422', '5116');
        $sheet->setCellValue('F422', (float) $recap['giro_308_credit']);
        $sheet->setCellValue('D423', 'BRI Giro 308');
        $sheet->setCellValue('E423', '1105');
        $sheet->setCellValue('G423', (float) $recap['giro_308_credit']);

        $sheet->setCellValue('C468', 'Kas');
        $sheet->setCellValue('E468', '1101');
        $sheet->setCellValue('F468', 50000000.0);
        $sheet->setCellValue('C469', 'Mutasi Rekening / Pemindahan Dana');
        $sheet->setCellValue('E469', '5001');
        $sheet->setCellValue('F469', 400000000.0);
        $sheet->setCellValue('C470', 'Biaya Administrasi & Umum');
        $sheet->setCellValue('E470', '5116');
        $sheet->setCellValue('F470', 80697.0);
        $sheet->setCellValue('D471', 'BRI Tabungan');
        $sheet->setCellValue('E471', '1103');
        $sheet->setCellValue('G471', (float) $recap['tabungan_credit']);

        $sheet->setCellValue('C473', 'Jumlah Yang di Pindahkan');
        $sheet->setCellValue('F473', (float) $recap['total_debit']);
        $sheet->setCellValue('G473', (float) $recap['total_credit']);
    }

    /**
     * @param  array<string, mixed>  $opening
     * @param  array<string, mixed>  $ending
     */
    private static function buildNeracaAkhir(Spreadsheet $spreadsheet, array $opening, array $ending): void
    {
        $sheet = new Worksheet($spreadsheet, 'NERACA AKHIR BULAN ');
        $spreadsheet->addSheet($sheet);

        $sheet->setCellValue('A1', "PC LP MA'ARIF NU KAB. CILACAP");
        $sheet->setCellValue('A2', 'NERACA');
        $sheet->setCellValue('A3', 'Per 31 Juli 2026');
        $sheet->setCellValue('A5', 'AKTIVA');
        $sheet->setCellValue('D5', 'PASIVA');
        $sheet->setCellValue('A7', 'Kas');
        $sheet->setCellValue('C7', (float) $ending['cash']);
        $sheet->setCellValue('A40', 'Jumlah Piutang Sebelum Briva');
        $sheet->setCellValue('B40', (float) $ending['receivables_pre_briva']);
        $sheet->setCellValue('A74', 'Jumlah Piutang Setelah Briva');
        $sheet->setCellValue('B74', (float) $ending['receivables_post_briva']);
        $sheet->setCellValue('A75', 'Jumlah Piutang');
        $sheet->setCellValue('C75', (float) $ending['total_receivables']);
        $sheet->setCellValue('A79', 'BRI Tabungan');
        $sheet->setCellValue('C79', (float) $ending['bri_tabungan_538']);
        $sheet->setCellValue('A80', 'BRI Giro 304');
        $sheet->setCellValue('C80', (float) $ending['bri_giro_304']);
        $sheet->setCellValue('A81', 'BRI Giro 308');
        $sheet->setCellValue('C81', (float) $ending['bri_giro_308']);
        $sheet->setCellValue('A83', 'TOTAL AKTIVA');
        $sheet->setCellValue('C83', '=C75+C7+C79+C80+C81');

        $sheet->setCellValue('D26', 'Jumlah Alokasi Ops Sebelum Briva');
        $sheet->setCellValue('E26', (float) $opening['excel_totals']['total_allocations_pre_briva']);
        $sheet->setCellValue('D75', 'Jumlah Alokasi Ops Setelah Briva');
        $sheet->setCellValue('E75', 1872477883.0);
        $sheet->setCellValue('D78', 'Jumlah');
        $sheet->setCellValue('E78', (float) $ending['total_pasiva_reported']);
        $sheet->setCellValue('D83', 'TOTAL PASIVA');
        $sheet->setCellValue('E83', (float) $ending['total_pasiva_reported']);
        $sheet->setCellValue('F83', '=E83-C83');
        $sheet->setCellValue('D85', 'Cilacap, 31 Juli 2026');
    }

    /**
     * @param  array<string, mixed>  $cashFlow
     */
    private static function buildArusKas(Spreadsheet $spreadsheet, array $cashFlow): void
    {
        $sheet = new Worksheet($spreadsheet, 'LAP. ARUS KAS');
        $spreadsheet->addSheet($sheet);

        $sheet->setCellValue('A2', "PC LP MA'ARIF NU CILACAP");
        $sheet->setCellValue('A3', 'Laporan Arus Kas');
        $sheet->setCellValue('A4', 'Per Juli 2026');
        $sheet->setCellValue('B6', 'Arus Kas Masuk');
        $sheet->setCellValue('F19', (float) $cashFlow['inflow_total']);
        $sheet->setCellValue('B21', 'Arus Kas Keluar');
        $sheet->setCellValue('F50', (float) $cashFlow['outflow_total']);
        $sheet->setCellValue('G51', '=F19-F50');
        $sheet->setCellValue('B52', 'Kas masuk di bank (transfer)');
        $sheet->setCellValue('G52', (float) $cashFlow['bank_in_transfer_line']);
        $sheet->setCellValue('B53', 'Kas keluar dari bank (transfer)');
        $sheet->setCellValue('G53', (float) $cashFlow['bank_out_transfer_line']);
        $sheet->setCellValue('B54', 'Kas Awal Bulan Juli');
        $sheet->setCellValue('G54', (float) $cashFlow['cash_opening']);
        $sheet->setCellValue('B55', 'Kas Akhir Bulan Juli');
        $sheet->setCellValue('G55', '=SUM(G51:G54)');
    }

    /**
     * @param  array<string, mixed>  $rkr
     */
    private static function buildRincianKasRiil(Spreadsheet $spreadsheet, array $rkr): void
    {
        $sheet = new Worksheet($spreadsheet, 'RINCIAN KAS RIIL ');
        $spreadsheet->addSheet($sheet);

        $sheet->setCellValue('A1', "PC LP MA'ARIF NU KAB. CILACAP");
        $sheet->setCellValue('A2', 'POSISI KEUANGAN');
        $sheet->setCellValue('A3', 'per Juli 2026');
        $sheet->setCellValue('B5', 'Keterangan');
        $sheet->setCellValue('C5', 'Cash');
        $sheet->setCellValue('D5', 'BRI Giro 308');
        $sheet->setCellValue('E5', 'BRI Tabungan');
        $sheet->setCellValue('F5', 'BRI Giro 304');
        $sheet->setCellValue('G5', 'Total');
        $sheet->setCellValue('B73', 'Jumlah');
        $sheet->setCellValue('C73', (float) $rkr['cash']);
        $sheet->setCellValue('D73', (float) $rkr['giro_308']);
        $sheet->setCellValue('E73', (float) $rkr['tabungan_538']);
        $sheet->setCellValue('F73', (float) $rkr['giro_304']);
        $sheet->setCellValue('G73', (float) $rkr['total_funds']);
        $sheet->setCellValue('B75', 'Jumlah Kas di Arus Kas');
        $sheet->setCellValue('C75', "='LAP. ARUS KAS'!G55");
        $sheet->setCellValue('C76', '=C73-C75');
    }
}
