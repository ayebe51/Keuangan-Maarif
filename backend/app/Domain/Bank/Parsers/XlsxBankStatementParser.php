<?php

namespace App\Domain\Bank\Parsers;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Exceptions\InvalidBankStatementFormatException;
use App\Domain\Bank\Parsers\Contracts\BankStatementParserInterface;
use App\Domain\Bank\Parsers\Contracts\StatementMappingProfileInterface;
use App\Domain\Bank\Parsers\Profiles\BriGiroMappingProfile;
use App\Domain\Bank\Parsers\Profiles\BriTabunganMappingProfile;
use App\Domain\Bank\Parsers\Profiles\BukuKasMappingProfile;
use App\Domain\Bank\Parsers\Profiles\GenericCsvMappingProfile;
use SimpleXMLElement;
use ZipArchive;

class XlsxBankStatementParser implements BankStatementParserInterface
{
    /** @var StatementMappingProfileInterface[] */
    protected array $profiles;

    public function __construct()
    {
        $this->profiles = [
            new BukuKasMappingProfile,
            new BriTabunganMappingProfile,
            new BriGiroMappingProfile,
            new GenericCsvMappingProfile,
        ];
    }

    public function parse(string $filePath, array $options = []): array
    {
        if (! file_exists($filePath) || ! is_readable($filePath)) {
            throw new InvalidBankStatementFormatException(basename($filePath), 'File does not exist or is not readable.');
        }

        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new InvalidBankStatementFormatException(basename($filePath), 'Could not open file as valid OpenXML XLSX archive.');
        }

        $sourceFile = basename($filePath);

        try {
            $this->validateOpenXmlSafety($zip, $sourceFile);
            $sharedStrings = $this->loadSharedStrings($zip, $sourceFile);
            $sheetInfo = $this->resolveSheetFile($zip, $options, $sourceFile);
            $sheetFile = $sheetInfo['file'];
            $sheetName = $sheetInfo['name'];

            $sheetXmlContent = $zip->getFromName($sheetFile);
            if ($sheetXmlContent === false) {
                throw new InvalidBankStatementFormatException($sourceFile, "Sheet XML '{$sheetFile}' not found in workbook.");
            }

            $sheetXml = $this->loadSafeSimpleXml($sheetXmlContent, $sheetFile, $sourceFile);
            if (! isset($sheetXml->sheetData)) {
                throw new InvalidBankStatementFormatException($sourceFile, 'Invalid worksheet XML structure.');
            }

            $rawRows = $this->extractRowsFromSheet($sheetXml, $sharedStrings);
            if (empty($rawRows)) {
                return [];
            }

            // Validate explicit account number in sheet preamble if present
            $this->assertSheetMatchesTargetAccount($rawRows, $options, $sourceFile);

            // Detect headers
            $headers = [];
            $headerRowIdx = null;
            foreach ($rawRows as $rIdx => $cells) {
                if ($this->looksLikeHeader($cells)) {
                    $headers = array_map(fn ($c) => trim((string) $c), $cells);
                    $headerRowIdx = $rIdx;
                    break;
                }
            }

            $sourceFile = basename($filePath);

            // Check if sheet is LP Ma'arif Cash Journal ("JURNAL UMUM & REKAPITULASI")
            if ($headerRowIdx !== null && $this->isCashJournalHeader($headers, $rawRows[$headerRowIdx + 1] ?? null, $sheetName)) {
                $vouchers = $this->parseJurnalUmumKasRows($rawRows, $headerRowIdx, $sheetName, $sourceFile, $options);
                if (! empty($vouchers)) {
                    return $vouchers;
                }
            }

            // Detect 2-row merged LP Ma'arif REKAP REK headers & side-table boundary (columns A..G)
            $headerEndRowIdx = $headerRowIdx;
            $mainTableMaxCol = null;
            if ($headerRowIdx !== null && isset($rawRows[$headerRowIdx + 1])) {
                $nextCells = $rawRows[$headerRowIdx + 1];
                if ($this->isDualRowBankSubHeader($nextCells)) {
                    $saldoCol = $this->findSaldoColumn($headers);
                    if ($saldoCol !== null && $saldoCol <= 6) {
                        $mainTableMaxCol = $saldoCol;
                    }
                    $bound = $mainTableMaxCol ?? max(count($headers) - 1, count($nextCells) - 1);
                    $mergedHeaders = [];
                    for ($c = 0; $c <= $bound; $c++) {
                        $top = trim((string) ($headers[$c] ?? ''));
                        $sub = trim((string) ($nextCells[$c] ?? ''));
                        $mergedHeaders[$c] = $sub !== '' ? $sub : $top;
                    }
                    $headers = $mergedHeaders;
                    $headerEndRowIdx = $headerRowIdx + 1;
                }
            }

            $profile = $this->resolveProfile($headers, $sheetName, $options['mapping_version'] ?? null);
            $result = [];

            foreach ($rawRows as $rIdx => $cells) {
                if ($headerEndRowIdx !== null && $rIdx <= $headerEndRowIdx) {
                    continue;
                }

                if ($mainTableMaxCol !== null) {
                    $cells = array_slice($cells, 0, $mainTableMaxCol + 1, true);
                }

                $nonEmpty = array_filter($cells, fn ($c) => trim((string) $c) !== '');
                if (empty($nonEmpty)) {
                    continue;
                }

                // Skip opening balance & summary/total rows; stop main bank ledger at TOTAL footer when side-table exists
                $firstCell = strtolower(trim((string) ($cells[0] ?? '')));
                $secondCell = strtolower(trim((string) ($cells[1] ?? '')));
                $thirdCell = strtolower(trim((string) ($cells[2] ?? '')));
                if ($thirdCell === 'saldo awal' || $secondCell === 'saldo awal' || $firstCell === 'saldo awal') {
                    continue;
                }
                if ($mainTableMaxCol !== null && in_array($secondCell, ['total', 'jumlah'], true)) {
                    break;
                }

                $mapped = $profile->mapRow($cells, $headers);

                // Skip summary/total rows
                $descCell = strtolower(trim((string) ($mapped['description'] ?? '')));
                if (str_starts_with($firstCell, 'total') || str_starts_with($firstCell, 'jumlah') ||
                    str_starts_with($descCell, 'total') || str_starts_with($descCell, 'jumlah') ||
                    str_starts_with($firstCell, 'saldo akhir') || str_starts_with($descCell, 'saldo akhir')) {
                    continue;
                }

                if ($mainTableMaxCol !== null && trim((string) ($mapped['date'] ?? '')) === ''
                    && trim((string) ($mapped['debit'] ?? '')) === ''
                    && trim((string) ($mapped['credit'] ?? '')) === '') {
                    continue;
                }

                // Format Excel serial date if numeric date detected
                $normalizedDate = $this->normalizeDateValue($mapped['date']);

                $rawAssoc = [];
                foreach ($cells as $cIdx => $cVal) {
                    $k = ($headers[$cIdx] ?? '') !== '' ? $headers[$cIdx] : "col_{$cIdx}";
                    $rawAssoc[$k] = $cVal;
                }

                $result[] = [
                    'source_file' => $sourceFile,
                    'source_sheet' => $sheetName,
                    'source_row' => $rIdx,
                    'raw_cells' => $rawAssoc,
                    'date_raw' => $normalizedDate,
                    'desc_raw' => $mapped['description'],
                    'debit_raw' => $mapped['debit'],
                    'credit_raw' => $mapped['credit'],
                    'balance_raw' => $mapped['balance'],
                    'ref_raw' => $mapped['reference'],
                ];
            }

            return $result;
        } finally {
            $zip->close();
        }
    }

    /**
     * Validate OpenXML ZIP bounds to block Zip Bombs, path traversal, and macro payloads.
     */
    protected function validateOpenXmlSafety(ZipArchive $zip, string $sourceFile): void
    {
        $maxEntries = 500;
        $maxEntryBytes = 25 * 1024 * 1024;
        $maxTotalUncompressedBytes = 50 * 1024 * 1024;

        if ($zip->numFiles <= 0 || $zip->numFiles > $maxEntries) {
            throw new InvalidBankStatementFormatException(
                $sourceFile,
                "Arsip XLSX memiliki jumlah entri tidak wajar ({$zip->numFiles}) dan ditolak demi keamanan."
            );
        }

        $totalUncompressed = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $entryName = (string) ($stat['name'] ?? '');
            $normalizedName = strtolower(str_replace('\\', '/', $entryName));

            if (str_contains($normalizedName, '..') || str_starts_with($normalizedName, '/')) {
                throw new InvalidBankStatementFormatException(
                    $sourceFile,
                    "Entri ZIP '{$entryName}' mengandung jalur path traversal terlarang."
                );
            }

            if (
                str_ends_with($normalizedName, 'vbaproject.bin')
                || preg_match('/\.(exe|bat|cmd|ps1|sh|php|phar|dll|js|vbs)$/', $normalizedName) === 1
            ) {
                throw new InvalidBankStatementFormatException(
                    $sourceFile,
                    "Workbook mengandung macro/berkas eksekusi terlarang ('{$entryName}') dan ditolak mutlak."
                );
            }

            $entrySize = (int) ($stat['size'] ?? 0);
            if ($entrySize < 0 || $entrySize > $maxEntryBytes) {
                throw new InvalidBankStatementFormatException(
                    $sourceFile,
                    "Ukuran dekompresi entri XML '{$entryName}' melebihi batas aman 25 MB."
                );
            }

            $totalUncompressed += $entrySize;
            if ($totalUncompressed > $maxTotalUncompressedBytes) {
                throw new InvalidBankStatementFormatException(
                    $sourceFile,
                    'Total ukuran dekompresi workbook melebihi batas aman 50 MB (indikasi Zip Bomb).'
                );
            }
        }
    }

    /**
     * Parse XML safely with XXE/DOCTYPE blocking and internal libxml error handling.
     */
    protected function loadSafeSimpleXml(string $xmlContent, string $entryName, string $sourceFile): SimpleXMLElement
    {
        if (preg_match('/<!\s*(DOCTYPE|ENTITY|ELEMENT)\b/i', $xmlContent) === 1) {
            throw new InvalidBankStatementFormatException(
                $sourceFile,
                "Entri XML '{$entryName}' mengandung deklarasi DOCTYPE/ENTITY terlarang (XXE guard)."
            );
        }

        $prevLibXml = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlContent, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prevLibXml);

        if ($xml === false) {
            throw new InvalidBankStatementFormatException(
                $sourceFile,
                "Struktur XML '{$entryName}' tidak valid atau korup."
            );
        }

        return $xml;
    }

    protected function loadSharedStrings(ZipArchive $zip, string $sourceFile = 'workbook.xlsx'): array
    {
        $strings = [];
        $xmlContent = $zip->getFromName('xl/sharedStrings.xml');
        if ($xmlContent === false) {
            return $strings;
        }

        $xml = $this->loadSafeSimpleXml($xmlContent, 'xl/sharedStrings.xml', $sourceFile);

        foreach ($xml->si as $si) {
            if (isset($si->t)) {
                $strings[] = (string) $si->t;
            } elseif (isset($si->r)) {
                $str = '';
                foreach ($si->r as $r) {
                    $str .= (string) $r->t;
                }
                $strings[] = $str;
            } else {
                $strings[] = '';
            }
        }

        return $strings;
    }

    protected function isOutOfScopeSheet(string $sheetName): bool
    {
        return str_contains(strtolower(trim($sheetName)), 'rincian makmur');
    }

    /**
     * Resolve target sheet filename in ZIP archive.
     */
    protected function resolveSheetFile(ZipArchive $zip, array $options, string $sourceFile = 'workbook.xlsx'): array
    {
        if (! empty($options['sheet_name']) && $this->isOutOfScopeSheet((string) $options['sheet_name'])) {
            throw new InvalidBankStatementFormatException(
                $sourceFile,
                "Sheet 'RINCIAN MAKMUR' berstatus permanent out-of-scope (R14/L3) dan dilarang diimpor."
            );
        }

        $workbookXmlContent = $zip->getFromName('xl/workbook.xml');
        $relsXmlContent = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbookXmlContent === false) {
            return ['file' => 'xl/worksheets/sheet1.xml', 'name' => 'Sheet1'];
        }

        $workbookXml = $this->loadSafeSimpleXml($workbookXmlContent, 'xl/workbook.xml', $sourceFile);
        $relsXml = $relsXmlContent !== false
            ? $this->loadSafeSimpleXml($relsXmlContent, 'xl/_rels/workbook.xml.rels', $sourceFile)
            : null;

        $relMap = [];
        if ($relsXml && isset($relsXml->Relationship)) {
            foreach ($relsXml->Relationship as $rel) {
                $id = (string) $rel['Id'];
                $target = (string) $rel['Target'];
                if (! str_starts_with($target, 'xl/')) {
                    $target = 'xl/'.ltrim($target, '/');
                }
                $relMap[$id] = $target;
            }
        }

        $sheets = [];
        if (isset($workbookXml->sheets->sheet)) {
            foreach ($workbookXml->sheets->sheet as $sheet) {
                $name = (string) $sheet['name'];
                $sheetId = (string) $sheet['sheetId'];
                $rId = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $targetFile = $relMap[$rId] ?? "xl/worksheets/sheet{$sheetId}.xml";

                $sheets[] = [
                    'name' => $name,
                    'file' => $targetFile,
                ];
            }
        }

        if (empty($sheets)) {
            return ['file' => 'xl/worksheets/sheet1.xml', 'name' => 'Sheet1'];
        }

        // Permanent out-of-scope exclusion (R14/L3): strip RINCIAN MAKMUR sheets unconditionally
        $eligibleSheets = array_values(array_filter(
            $sheets,
            fn (array $s): bool => ! $this->isOutOfScopeSheet($s['name'])
        ));

        if (empty($eligibleSheets)) {
            throw new InvalidBankStatementFormatException(
                'workbook.xlsx',
                "Workbook hanya berisi sheet out-of-scope 'RINCIAN MAKMUR' (R14/L3) dan ditolak mutlak."
            );
        }

        // 1. Check explicit sheet_name option
        if (! empty($options['sheet_name'])) {
            $targetName = strtolower(trim((string) $options['sheet_name']));
            foreach ($eligibleSheets as $s) {
                if (strtolower($s['name']) === $targetName || str_contains(strtolower($s['name']), $targetName)) {
                    return $s;
                }
            }
        }

        // 2. Check account_number / account_name option (match trailing 3 digits e.g. 308, 304, 538)
        if (! empty($options['account_number'])) {
            $digits = preg_replace('/\D/', '', (string) $options['account_number']) ?: '';
            $keyDigits = strlen($digits) >= 3 ? substr($digits, -3) : '';

            if ($keyDigits !== '') {
                foreach ($eligibleSheets as $s) {
                    if (str_contains($s['name'], $keyDigits)) {
                        return $s;
                    }
                }
            }
        }

        if (! empty($options['account_type']) && strtolower((string) $options['account_type']) === 'cash') {
            foreach ($eligibleSheets as $s) {
                if (str_contains(strtolower($s['name']), 'jurnal umum')) {
                    return $s;
                }
            }
            foreach ($eligibleSheets as $s) {
                if (str_contains(strtolower($s['name']), 'kas')) {
                    return $s;
                }
            }
        }

        // Fallback to first eligible sheet
        return $eligibleSheets[0];
    }

    /**
     * Fails closed if preamble rows explicitly declare a BRI account number different from target bank_account.
     */
    protected function assertSheetMatchesTargetAccount(array $rawRows, array $options, string $sourceFile): void
    {
        $targetDigits = preg_replace('/\D/', '', (string) ($options['account_number'] ?? '')) ?: '';
        if ($targetDigits === '') {
            return;
        }

        $sampleRows = array_slice($rawRows, 0, 10, true);
        foreach ($sampleRows as $cells) {
            foreach ($cells as $cell) {
                $text = trim((string) $cell);
                if ($text !== '' && preg_match_all('/\b0106[\-\s\d]{8,20}\b/', $text, $matches)) {
                    foreach ($matches[0] as $found) {
                        $foundDigits = preg_replace('/\D/', '', $found) ?: '';
                        if (strlen($foundDigits) >= 12 && $foundDigits !== $targetDigits) {
                            throw new InvalidBankStatementFormatException(
                                $sourceFile,
                                "Nomor rekening pada file ({$foundDigits}) tidak cocok dengan rekening tujuan ({$targetDigits})."
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * Extract tabular cell rows from sheet XML.
     */
    protected function extractRowsFromSheet(SimpleXMLElement $sheetXml, array $sharedStrings): array
    {
        $rows = [];

        foreach ($sheetXml->sheetData->row as $row) {
            $rowNum = (int) $row['r'];
            $cells = [];

            foreach ($row->c as $cell) {
                $cellRef = (string) $cell['r'];
                $colIndex = $this->columnLetterToIndex($cellRef);
                $type = (string) $cell['t'];
                $value = isset($cell->v) ? (string) $cell->v : '';

                if ($type === 's' && is_numeric($value)) {
                    $strIdx = (int) $value;
                    $actualVal = $sharedStrings[$strIdx] ?? '';
                } elseif ($type === 'inlineStr' && isset($cell->is->t)) {
                    $actualVal = (string) $cell->is->t;
                } else {
                    $actualVal = $value;
                }

                $cells[$colIndex] = $actualVal;
            }

            // Fill missing gaps up to highest index
            if (! empty($cells)) {
                $maxCol = max(array_keys($cells));
                $filled = [];
                for ($i = 0; $i <= $maxCol; $i++) {
                    $filled[$i] = $cells[$i] ?? '';
                }
                $rows[$rowNum] = $filled;
            }
        }

        return $rows;
    }

    protected function columnLetterToIndex(string $cellRef): int
    {
        preg_match('/^([A-Z]+)/', strtoupper($cellRef), $matches);
        $colLetters = $matches[1] ?? 'A';
        $index = 0;
        $len = strlen($colLetters);
        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($colLetters[$i]) - 64);
        }

        return $index - 1; // 0-based
    }

    protected function looksLikeHeader(array $cells): bool
    {
        $leftCols = array_slice($cells, 0, 7);
        $normalized = array_map(fn ($c) => strtolower(trim((string) $c)), $leftCols);

        foreach ($normalized as $c) {
            if (
                str_contains($c, 'tanggal')
                || str_contains($c, 'tgl')
                || $c === 'date'
                || str_contains($c, 'penerimaan')
                || str_contains($c, 'pengeluaran')
            ) {
                return true;
            }
        }

        return false;
    }

    protected function normalizeDateValue(mixed $val): ?string
    {
        if ($val === null || trim((string) $val) === '') {
            return null;
        }

        $str = trim((string) $val);

        // Check if numeric Excel serial date (e.g. 46082 for March 2026)
        if (is_numeric($str) && (float) $str > 30000 && (float) $str < 70000) {
            // Excel epoch is 1899-12-30 (due to 1900 leap year bug)
            $days = (int) $str;
            $seconds = ($days - 25569) * 86400;

            return gmdate('Y-m-d', $seconds);
        }

        return $str;
    }

    protected function resolveProfile(array $headers, string $sheetName, ?string $explicitVersion = null): StatementMappingProfileInterface
    {
        if ($explicitVersion) {
            foreach ($this->profiles as $p) {
                if ($p->name() === $explicitVersion) {
                    return $p;
                }
            }
        }

        $lowerSheet = strtolower($sheetName);
        if (str_contains($lowerSheet, 'kas')) {
            return new BukuKasMappingProfile;
        }
        if (str_contains($lowerSheet, 'tabungan')) {
            return new BriTabunganMappingProfile;
        }
        if (str_contains($lowerSheet, 'giro')) {
            return new BriGiroMappingProfile;
        }

        foreach ($this->profiles as $p) {
            if ($p->matchHeaders($headers)) {
                return $p;
            }
        }

        return new GenericCsvMappingProfile;
    }

    protected function isDualRowBankSubHeader(array $cells): bool
    {
        $normalized = array_map(fn ($c) => strtolower(trim((string) $c)), array_slice($cells, 0, 7));

        return in_array('pengirim/penerima', $normalized, true)
            || in_array('uraian transaksi', $normalized, true)
            || in_array('kode', $normalized, true);
    }

    protected function findSaldoColumn(array $headers): ?int
    {
        foreach ($headers as $idx => $h) {
            $norm = strtolower(trim((string) $h));
            if (str_contains($norm, 'saldo') || str_contains($norm, 'balance')) {
                return (int) $idx;
            }
        }

        return null;
    }

    protected function isCashJournalHeader(array $headers, ?array $nextCells, string $sheetName): bool
    {
        if (str_contains(strtolower($sheetName), 'jurnal umum')) {
            return true;
        }

        if ($nextCells === null) {
            return false;
        }

        $hNorm = array_map(fn ($c) => strtolower(trim((string) $c)), array_slice($headers, 0, 8));
        $nNorm = array_map(fn ($c) => strtolower(trim((string) $c)), array_slice($nextCells, 0, 8));

        return in_array('tanggal', $hNorm, true)
            && in_array('kode', $hNorm, true)
            && in_array('d', $nNorm, true)
            && in_array('k', $nNorm, true);
    }

    /**
     * Parses LP Ma'arif multi-line cash journal vouchers (columns A..G) from
     * "JURNAL UMUM & REKAPITULASI" into contra-aligned KAS-TUNAI-01 statement rows.
     *
     * @return list<array<string, mixed>>
     */
    protected function parseJurnalUmumKasRows(
        array $rawRows,
        int $headerRowIdx,
        string $sheetName,
        string $sourceFile,
        array $options = []
    ): array {
        $months = [
            'januari' => 1, 'jan' => 1,
            'februari' => 2, 'feb' => 2,
            'maret' => 3, 'mar' => 3,
            'april' => 4, 'apr' => 4,
            'mei' => 5,
            'juni' => 6, 'jun' => 6,
            'juli' => 7, 'jul' => 7,
            'agustus' => 8, 'agu' => 8, 'agt' => 8,
            'september' => 9, 'sep' => 9,
            'oktober' => 10, 'okt' => 10,
            'november' => 11, 'nov' => 11,
            'desember' => 12, 'des' => 12,
        ];

        $year = (int) ($options['fiscal_year'] ?? 2026);
        $month = (int) ($options['fiscal_month'] ?? 7);
        $day = 1;

        $result = [];
        $pendingLines = [];
        $voucherIndex = 0;

        $flushVoucher = function (string $memo) use (&$pendingLines, &$result, &$voucherIndex, $sheetName, $sourceFile): void {
            if (empty($pendingLines)) {
                return;
            }

            $first = $pendingLines[0];
            $dateStr = sprintf('%04d-%02d-%02d', $first['year'], $first['month'], $first['day']);
            $memoClean = trim($memo, "() \t\n\r");
            $voucherIndex++;

            foreach ($pendingLines as $line) {
                if ($line['code'] === '1101') {
                    continue;
                }

                // Contra line credit => Cash 1101 Debit (IN)
                // Contra line debit  => Cash 1101 Credit (OUT)
                $cashIn = $line['credit'];
                $cashOut = $line['debit'];
                $desc = "[{$line['code']}] ".($memoClean !== '' ? "{$memoClean} — {$line['label']}" : $line['label']);

                $result[] = [
                    'source_file' => $sourceFile,
                    'source_sheet' => $sheetName,
                    'source_row' => $line['row'],
                    'raw_cells' => [
                        'Tanggal' => $dateStr,
                        'Voucher_Index' => $voucherIndex,
                        'Kode' => $line['code'],
                        'Keterangan' => $line['label'],
                        'Memo' => $memoClean,
                        'Debit_Kas' => $cashIn,
                        'Kredit_Kas' => $cashOut,
                    ],
                    'date_raw' => $dateStr,
                    'desc_raw' => $desc,
                    'debit_raw' => $cashOut,
                    'credit_raw' => $cashIn,
                    'balance_raw' => null,
                    'ref_raw' => $line['code'],
                ];
            }

            $pendingLines = [];
        };

        // Skip sub-header row if row right after header has D / K
        $startRowIdx = $headerRowIdx + 1;
        if (isset($rawRows[$startRowIdx])) {
            $subNorm = array_map(fn ($v) => strtolower(trim((string) $v)), array_slice($rawRows[$startRowIdx], 0, 8));
            if (in_array('d', $subNorm, true) && in_array('k', $subNorm, true)) {
                $startRowIdx++;
            }
        }

        foreach ($rawRows as $rIdx => $cells) {
            if ($rIdx < $startRowIdx) {
                continue;
            }

            $a = trim((string) ($cells[0] ?? ''));
            $b = trim((string) ($cells[1] ?? ''));
            $c = trim((string) ($cells[2] ?? ''));
            $d = trim((string) ($cells[3] ?? ''));
            $e = trim((string) ($cells[4] ?? ''));
            $fRaw = trim((string) ($cells[5] ?? ''));
            $gRaw = trim((string) ($cells[6] ?? ''));

            // Stop when hitting Rekap Buku Rekening Koran section (banks 1105/1104/1103)
            if (str_contains(strtolower($c), 'rekap buku rekening') || in_array($e, ['1105', '1104', '1103'], true)) {
                $flushVoucher('');
                break;
            }

            if ($a !== '') {
                if (is_numeric($a) && (int) $a >= 2000 && (int) $a <= 2099) {
                    $year = (int) $a;
                } else {
                    $aLower = strtolower($a);
                    if (isset($months[$aLower])) {
                        $month = $months[$aLower];
                    }
                }
            }

            if ($b !== '' && is_numeric($b) && (int) $b >= 1 && (int) $b <= 31) {
                $day = (int) $b;
            }

            $hasCodeAndAmount = $e !== '' && ($fRaw !== '' || $gRaw !== '');

            if (! $hasCodeAndAmount && $c !== '') {
                $flushVoucher($c);

                continue;
            }

            if ($hasCodeAndAmount) {
                if (! empty($pendingLines)) {
                    $hasCash1101 = false;
                    $hasContra = false;
                    $sumD = '0.00';
                    $sumC = '0.00';
                    foreach ($pendingLines as $pl) {
                        if ($pl['code'] === '1101') {
                            $hasCash1101 = true;
                        } else {
                            $hasContra = true;
                        }
                        $sumD = bcadd($sumD, $pl['debit'], 2);
                        $sumC = bcadd($sumC, $pl['credit'], 2);
                    }
                    $isNewDay = $b !== '';
                    $startsSecondCash = $e === '1101' && $hasCash1101;
                    if ($hasCash1101 && $hasContra && bccomp($sumD, $sumC, 2) === 0 && ($isNewDay || $startsSecondCash)) {
                        $flushVoucher('');
                    }
                }

                $pendingLines[] = [
                    'row' => $rIdx,
                    'label' => $c !== '' ? $c : $d,
                    'code' => $e,
                    'debit' => $fRaw !== '' ? Money::of($fRaw)->getAmount() : '0.00',
                    'credit' => $gRaw !== '' ? Money::of($gRaw)->getAmount() : '0.00',
                    'day' => $day,
                    'month' => $month,
                    'year' => $year,
                ];
            }
        }

        $flushVoucher('');

        return $result;
    }
}
