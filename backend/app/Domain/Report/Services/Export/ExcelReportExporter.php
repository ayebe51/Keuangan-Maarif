<?php

namespace App\Domain\Report\Services\Export;

use App\Domain\Accounting\ValueObjects\Money;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Official Excel (.xlsx) Exporter (Phase 11 P11.6).
 *
 * Uses PhpSpreadsheet with strict Formula Injection prevention (ExcelCellSanitizer),
 * LP Ma'arif NU green-gold-white styling, and pure BCMath numeric string handling
 * with ZERO floating-point casts.
 */
class ExcelReportExporter
{
    /**
     * Threshold up to 13 integer digits + 2 decimals (15 significant digits total),
     * safely representable in Excel IEEE-754 double without rounding drift.
     */
    private const MAX_EXACT_NUMERIC_ABS = '9000000000000.00';

    /**
     * @param  array<string, mixed>  $formattedReport
     */
    public function export(array $formattedReport): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(ExcelCellSanitizer::sanitizeWorksheetTitle((string) ($formattedReport['title'] ?? 'Laporan')));

        $maxCols = $this->resolveMaxColumns($formattedReport['sections'] ?? []);
        $lastColLetter = Coordinate::stringFromColumnIndex($maxCols);

        $row = 1;

        // 1. Official LP Ma'arif NU Header Banner
        $orgName = ExcelCellSanitizer::sanitizeText($formattedReport['organization']['name'] ?? 'LP Ma\'arif NU PCNU Cilacap');
        $sheet->setCellValueExplicit("A{$row}", $orgName, DataType::TYPE_STRING);
        $sheet->mergeCells("A{$row}:{$lastColLetter}{$row}");
        $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '15803D']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_LEFT],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(24);
        $row++;

        $title = ExcelCellSanitizer::sanitizeText($formattedReport['title'] ?? 'Laporan Keuangan');
        $sheet->setCellValueExplicit("A{$row}", $title, DataType::TYPE_STRING);
        $sheet->mergeCells("A{$row}:{$lastColLetter}{$row}");
        $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '14532D']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FEF9C3']],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => 'EAB308']]],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(20);
        $row++;

        if (! empty($formattedReport['subtitle'])) {
            $sheet->setCellValueExplicit("A{$row}", ExcelCellSanitizer::sanitizeText($formattedReport['subtitle']), DataType::TYPE_STRING);
            $sheet->mergeCells("A{$row}:{$lastColLetter}{$row}");
            $sheet->getStyle("A{$row}")->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('4B5563');
            $row++;
        }

        foreach ($formattedReport['meta'] ?? [] as $k => $v) {
            $sheet->setCellValueExplicit("A{$row}", ExcelCellSanitizer::sanitizeText($k), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B{$row}", ExcelCellSanitizer::sanitizeText($v), DataType::TYPE_STRING);
            $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(9);
            $sheet->getStyle("B{$row}")->getFont()->setSize(9);
            $row++;
        }

        // 2. Summary Cards Block
        if (! empty($formattedReport['summary_cards'])) {
            $row++;
            $sheet->setCellValueExplicit("A{$row}", 'RINGKASAN EKSEKUTIF', DataType::TYPE_STRING);
            $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(10)->getColor()->setRGB('15803D');
            $row++;

            foreach ($formattedReport['summary_cards'] as $card) {
                $sheet->setCellValueExplicit("A{$row}", ExcelCellSanitizer::sanitizeText($card['label'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("B{$row}", ExcelCellSanitizer::sanitizeText($card['value'] ?? ''), DataType::TYPE_STRING);
                $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(9);
                $sheet->getStyle("B{$row}")->getFont()->setBold(true)->setSize(9);
                $row++;
            }
        }

        // 3. Normalized Sections
        foreach ($formattedReport['sections'] ?? [] as $section) {
            $row++;
            $columns = $section['columns'] ?? [];
            $colCount = max(1, count($columns));
            $secEndLetter = Coordinate::stringFromColumnIndex($colCount);

            $sheet->setCellValueExplicit("A{$row}", ExcelCellSanitizer::sanitizeText($section['heading'] ?? 'Rincian'), DataType::TYPE_STRING);
            $sheet->mergeCells("A{$row}:{$secEndLetter}{$row}");
            $sheet->getStyle("A{$row}:{$secEndLetter}{$row}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '14532D']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DCFCE7']],
            ]);
            $row++;

            // Column Headers
            foreach ($columns as $idx => $col) {
                $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
                $sheet->setCellValueExplicit("{$colLetter}{$row}", ExcelCellSanitizer::sanitizeText($col['label'] ?? ''), DataType::TYPE_STRING);
                $align = ($col['type'] ?? 'text') === 'money' || ($col['type'] ?? 'text') === 'integer'
                    ? Alignment::HORIZONTAL_RIGHT
                    : Alignment::HORIZONTAL_LEFT;
                $sheet->getStyle("{$colLetter}{$row}")->getAlignment()->setHorizontal($align);
            }
            $sheet->getStyle("A{$row}:{$secEndLetter}{$row}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '166534']],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D1D5DB']]],
            ]);
            $row++;

            // Data Rows
            $rows = $section['rows'] ?? [];
            if (empty($rows)) {
                $sheet->setCellValueExplicit("A{$row}", 'Tidak ada data pada periode/filter ini.', DataType::TYPE_STRING);
                $sheet->mergeCells("A{$row}:{$secEndLetter}{$row}");
                $sheet->getStyle("A{$row}")->getFont()->setItalic(true)->setSize(9);
                $row++;
            } else {
                foreach ($rows as $dataRow) {
                    foreach ($columns as $idx => $col) {
                        $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
                        $this->writeTypedCell($sheet, "{$colLetter}{$row}", $dataRow[$col['key']] ?? null, (string) ($col['type'] ?? 'text'));
                    }
                    $sheet->getStyle("A{$row}:{$secEndLetter}{$row}")->applyFromArray([
                        'font' => ['size' => 9],
                        'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E5E7EB']]],
                    ]);
                    $row++;
                }
            }

            // Optional Totals Row
            if (! empty($section['totals'])) {
                foreach ($columns as $idx => $col) {
                    $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
                    $this->writeTypedCell($sheet, "{$colLetter}{$row}", $section['totals'][$col['key']] ?? null, (string) ($col['type'] ?? 'text'));
                }
                $sheet->getStyle("A{$row}:{$secEndLetter}{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 9],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FEF9C3']],
                    'borders' => [
                        'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '15803D']],
                        'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => '15803D']],
                    ],
                ]);
                $row++;
            }
        }

        for ($c = 1; $c <= $maxCols; $c++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet, $writer);

            throw new \RuntimeException('Gagal membuka stream memori untuk ekspor Excel.');
        }

        try {
            $writer->save($stream);
            rewind($stream);
            $binary = stream_get_contents($stream);
        } finally {
            fclose($stream);
            $spreadsheet->disconnectWorksheets();
            $spreadsheet->garbageCollect();
            unset($spreadsheet, $writer);
            gc_collect_cycles();
        }

        return $binary === false ? '' : $binary;
    }

    private function writeTypedCell(Worksheet $sheet, string $coordinate, mixed $value, string $type): void
    {
        if ($type === 'money') {
            if ($value === null || $value === '') {
                $sheet->setCellValueExplicit($coordinate, '', DataType::TYPE_STRING);

                return;
            }

            $normalized = Money::of($value)->getAmount();
            $abs = str_starts_with($normalized, '-') ? substr($normalized, 1) : $normalized;

            if (bccomp($abs, self::MAX_EXACT_NUMERIC_ABS, 2) <= 0) {
                $sheet->setCellValueExplicit($coordinate, $normalized, DataType::TYPE_NUMERIC);
                $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
            } else {
                // Beyond 15 significant digits: store exact decimal string to preserve sen precision
                $sheet->setCellValueExplicit($coordinate, $normalized, DataType::TYPE_STRING);
            }
            $sheet->getStyle($coordinate)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

            return;
        }

        if ($type === 'integer') {
            $intVal = (string) ((int) ($value ?? 0));
            $sheet->setCellValueExplicit($coordinate, $intVal, DataType::TYPE_NUMERIC);
            $sheet->getStyle($coordinate)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

            return;
        }

        $sanitized = ExcelCellSanitizer::sanitizeText($value);
        $sheet->setCellValueExplicit($coordinate, $sanitized, DataType::TYPE_STRING);
        $sheet->getStyle($coordinate)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
    }

    /**
     * @param  array<int, array<string, mixed>>  $sections
     */
    private function resolveMaxColumns(array $sections): int
    {
        $max = 4;
        foreach ($sections as $section) {
            $max = max($max, count($section['columns'] ?? []));
        }

        return $max;
    }
}
