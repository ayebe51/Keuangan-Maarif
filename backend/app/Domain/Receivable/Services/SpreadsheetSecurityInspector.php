<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Receivable\Exceptions\InvalidTuitionImportException;
use ZipArchive;

/**
 * Validates uploaded Excel/CSV files by inspecting magic bytes (not file extension alone),
 * enforcing OpenXML Zip-Bomb / path traversal / macro / XXE limits, and blocking R14/L3.
 */
class SpreadsheetSecurityInspector
{
    private const MAX_ENTRIES = 500;

    private const MAX_ENTRY_BYTES = 26214400; // 25 MB

    private const MAX_TOTAL_UNCOMPRESSED_BYTES = 52428800; // 50 MB

    private const MAX_OLE_BYTES = 26214400; // 25 MB

    private const MAX_CSV_BYTES = 15728640; // 15 MB

    /**
     * Inspects file magic bytes and enforces security bounds.
     *
     * @return 'Xlsx'|'Xls'|'Csv'
     */
    public function inspectAndDetectFormat(string $filePath, string $originalFilename): string
    {
        $base = basename($originalFilename);
        if (str_starts_with($base, '~$')) {
            throw new InvalidTuitionImportException("File kunci sementara Excel ('{$base}') tidak dapat diimpor.");
        }

        if (! is_file($filePath)) {
            throw new InvalidTuitionImportException("File '{$base}' tidak ditemukan atau tidak valid.");
        }

        $fh = @fopen($filePath, 'rb');
        if ($fh === false) {
            throw new InvalidTuitionImportException("File '{$base}' tidak dapat dibaca.");
        }

        $header = (string) fread($fh, 8);
        fclose($fh);

        $fileSize = (int) filesize($filePath);
        if ($fileSize <= 0) {
            throw new InvalidTuitionImportException("File '{$base}' kosong (0 byte).");
        }

        // OpenXML (.xlsx, including misnamed .xls like CUSTOMER.xls)
        if (str_starts_with($header, "PK\x03\x04")) {
            $this->validateOpenXmlArchive($filePath, $base);

            return 'Xlsx';
        }

        // Legacy BIFF8 OLE (.xls)
        if ($header === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            if ($fileSize > self::MAX_OLE_BYTES) {
                throw new InvalidTuitionImportException("Ukuran file XLS '{$base}' melebihi batas aman 25 MB.");
            }

            return 'Xls';
        }

        // CSV fallback only when extension is csv/txt
        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        if (in_array($ext, ['csv', 'txt'], true)) {
            $this->validateCsvFile($filePath, $base, $fileSize);

            return 'Csv';
        }

        throw new InvalidTuitionImportException(
            "Format file '{$base}' tidak dikenali atau tidak didukung. Gunakan .xlsx, .xls, atau .csv."
        );
    }

    public function assertSheetNameAllowed(string $sheetName, string $sourceFile): void
    {
        if (str_contains(strtolower(trim($sheetName)), 'rincian makmur')) {
            throw new InvalidTuitionImportException(
                "File '{$sourceFile}' memuat sheet 'RINCIAN MAKMUR' yang berstatus permanent out-of-scope (R14/L3) dan ditolak."
            );
        }
    }

    private function validateOpenXmlArchive(string $filePath, string $sourceFile): void
    {
        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new InvalidTuitionImportException("Arsip OpenXML '{$sourceFile}' korup atau tidak dapat dibuka.");
        }

        try {
            if ($zip->numFiles <= 0 || $zip->numFiles > self::MAX_ENTRIES) {
                throw new InvalidTuitionImportException(
                    "Arsip XLSX '{$sourceFile}' memiliki jumlah entri tidak wajar ({$zip->numFiles}) dan ditolak."
                );
            }

            $totalUncompressed = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    continue;
                }

                $entryName = (string) ($stat['name'] ?? '');
                $normalized = strtolower(str_replace('\\', '/', $entryName));

                if (str_contains($normalized, '..') || str_starts_with($normalized, '/')) {
                    throw new InvalidTuitionImportException(
                        "Entri ZIP '{$entryName}' mengandung jalur path traversal terlarang."
                    );
                }

                if (
                    str_ends_with($normalized, 'vbaproject.bin')
                    || preg_match('/\.(exe|bat|cmd|ps1|sh|php|phar|dll|js|vbs)$/', $normalized) === 1
                ) {
                    throw new InvalidTuitionImportException(
                        "Workbook '{$sourceFile}' mengandung macro/berkas eksekusi terlarang ('{$entryName}')."
                    );
                }

                $entrySize = (int) ($stat['size'] ?? 0);
                if ($entrySize < 0 || $entrySize > self::MAX_ENTRY_BYTES) {
                    throw new InvalidTuitionImportException(
                        "Ukuran dekompresi entri XML '{$entryName}' melebihi batas aman 25 MB."
                    );
                }

                $totalUncompressed += $entrySize;
                if ($totalUncompressed > self::MAX_TOTAL_UNCOMPRESSED_BYTES) {
                    throw new InvalidTuitionImportException(
                        "Total ukuran dekompresi '{$sourceFile}' melebihi batas aman 50 MB (indikasi Zip Bomb)."
                    );
                }

                if (str_ends_with($normalized, '.xml') || str_ends_with($normalized, '.rels')) {
                    $xmlContent = $zip->getFromIndex($i);
                    if (is_string($xmlContent) && preg_match('/<!\s*(DOCTYPE|ENTITY|ELEMENT)\b/i', $xmlContent) === 1) {
                        throw new InvalidTuitionImportException(
                            "Entri XML '{$entryName}' mengandung deklarasi DOCTYPE/ENTITY terlarang (XXE guard)."
                        );
                    }
                }
            }

            $workbookXml = $zip->getFromName('xl/workbook.xml');
            if (is_string($workbookXml) && str_contains(strtolower($workbookXml), 'rincian makmur')) {
                throw new InvalidTuitionImportException(
                    "Workbook '{$sourceFile}' mengandung sheet 'RINCIAN MAKMUR' (out-of-scope R14/L3) dan ditolak."
                );
            }
        } finally {
            $zip->close();
        }
    }

    private function validateCsvFile(string $filePath, string $sourceFile, int $fileSize): void
    {
        if ($fileSize > self::MAX_CSV_BYTES) {
            throw new InvalidTuitionImportException("Ukuran file CSV '{$sourceFile}' melebihi batas aman 15 MB.");
        }

        $content = @file_get_contents($filePath);
        if ($content === false || str_contains($content, "\0")) {
            throw new InvalidTuitionImportException("File CSV '{$sourceFile}' tidak valid atau mengandung karakter biner.");
        }

        if (str_contains(strtolower($content), 'rincian makmur')) {
            throw new InvalidTuitionImportException(
                "File CSV '{$sourceFile}' memuat referensi 'RINCIAN MAKMUR' (out-of-scope R14/L3) dan ditolak."
            );
        }
    }
}
