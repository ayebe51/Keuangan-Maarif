<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Counterparty\Models\CounterpartyAlias;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\EnrollmentStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TuitionImportStatus;
use App\Domain\Receivable\Enums\TuitionImportType;
use App\Domain\Receivable\Exceptions\InvalidTuitionImportException;
use App\Domain\Receivable\Models\AcademicYear;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Models\SchoolStudentEnrollment;
use App\Domain\Receivable\Models\TuitionImportBatch;
use App\Domain\Receivable\Models\TuitionImportRow;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Staging import pipeline (Dry-Run Preview -> Anomaly Validation -> Transactional Commit)
 * for BRI Smart Billing customer lists and semester student enrollments.
 */
class TuitionImportService
{
    public function __construct(
        protected SpreadsheetSecurityInspector $securityInspector,
        protected SchoolProfileService $schoolProfileService,
        protected StudentEnrollmentService $enrollmentService
    ) {}

    public function preview(
        int $organizationId,
        TuitionImportType $importType,
        string $filePath,
        string $originalFilename,
        User $uploader,
        array $options = []
    ): TuitionImportBatch {
        $this->ensureTenantAccess($organizationId);

        $format = $this->securityInspector->inspectAndDetectFormat($filePath, $originalFilename);
        $fileHash = hash_file('sha256', $filePath) ?: '';

        $academicYearId = isset($options['academic_year_id']) ? (int) $options['academic_year_id'] : null;
        $semester = isset($options['semester']) ? (int) $options['semester'] : null;

        if ($importType === TuitionImportType::SCHOOL_ENROLLMENTS) {
            if (! $academicYearId || ! in_array($semester, [1, 2], true)) {
                throw new InvalidTuitionImportException('Import data siswa wajib menyertakan academic_year_id dan semester (1 atau 2).');
            }
            $ayExists = AcademicYear::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $academicYearId)
                ->exists();
            if (! $ayExists) {
                throw new CrossTenantViolationException("Tahun Pelajaran #{$academicYearId} tidak ditemukan pada organisasi #{$organizationId}.");
            }
        }

        $parsedRows = match ($importType) {
            TuitionImportType::BRIVA_CUSTOMERS => $this->parseBrivaCustomers($organizationId, $filePath, $originalFilename, $format, $options),
            TuitionImportType::SCHOOL_ENROLLMENTS => $this->parseEnrollments($organizationId, $filePath, $originalFilename, $format, $options),
        };

        return DB::transaction(function () use (
            $organizationId,
            $importType,
            $originalFilename,
            $fileHash,
            $academicYearId,
            $semester,
            $uploader,
            $parsedRows
        ) {
            $validCount = 0;
            $warningCount = 0;
            $errorCount = 0;

            foreach ($parsedRows as $row) {
                match ($row['validation_status']) {
                    'valid' => $validCount++,
                    'warning' => $warningCount++,
                    default => $errorCount++,
                };
            }

            $batch = TuitionImportBatch::create([
                'organization_id' => $organizationId,
                'import_type' => $importType->value,
                'filename' => basename($originalFilename),
                'file_hash_sha256' => $fileHash,
                'academic_year_id' => $academicYearId,
                'semester' => $semester,
                'total_rows' => count($parsedRows),
                'valid_rows' => $validCount,
                'warning_rows' => $warningCount,
                'error_rows' => $errorCount,
                'status' => TuitionImportStatus::PREVIEW->value,
                'summary' => [
                    'create_count' => count(array_filter($parsedRows, fn ($r) => $r['action'] === 'create')),
                    'update_count' => count(array_filter($parsedRows, fn ($r) => $r['action'] === 'update')),
                    'reject_count' => count(array_filter($parsedRows, fn ($r) => $r['action'] === 'reject')),
                ],
                'uploaded_by' => $uploader->id,
            ]);

            foreach ($parsedRows as $row) {
                TuitionImportRow::create([
                    'organization_id' => $organizationId,
                    'import_batch_id' => $batch->id,
                    'row_number' => $row['row_number'],
                    'raw_payload' => $row['raw_payload'],
                    'normalized_payload' => $row['normalized_payload'],
                    'matched_counterparty_id' => $row['matched_counterparty_id'],
                    'validation_status' => $row['validation_status'],
                    'validation_messages' => $row['validation_messages'],
                    'action' => $row['action'],
                ]);
            }

            AuditService::log(
                action: 'TUITION_IMPORT_PREVIEWED',
                modelType: TuitionImportBatch::class,
                modelId: $batch->id,
                newValues: $batch->toArray(),
                notes: "Staging preview {$importType->value} ({$batch->filename}): total={$batch->total_rows}, valid={$validCount}, warning={$warningCount}, error={$errorCount}",
                userId: $uploader->id,
                organizationId: $organizationId
            );

            return $batch->fresh(['rows.matchedCounterparty', 'uploader']);
        });
    }

    public function commit(TuitionImportBatch $batch, User $actor, bool $includeWarnings = true): TuitionImportBatch
    {
        return DB::transaction(function () use ($batch, $actor, $includeWarnings) {
            $this->ensureTenantAccess($batch->organization_id);

            $locked = TuitionImportBatch::withoutGlobalScopes()
                ->where('id', $batch->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === TuitionImportStatus::COMMITTED) {
                throw new InvalidTuitionImportException("Batch import #{$locked->id} sudah di-commit sebelumnya.");
            }

            if ($locked->status !== TuitionImportStatus::PREVIEW) {
                throw new InvalidTuitionImportException("Hanya batch berstatus PREVIEW yang dapat di-commit (status saat ini: {$locked->status->value}).");
            }

            $rows = TuitionImportRow::withoutGlobalScopes()
                ->where('organization_id', $locked->organization_id)
                ->where('import_batch_id', $locked->id)
                ->orderBy('row_number')
                ->get();

            $appliedCount = 0;
            $skippedLocked = 0;
            $skippedInvalid = 0;

            foreach ($rows as $row) {
                if ($row->action === 'reject' || $row->validation_status === 'error') {
                    $skippedInvalid++;

                    continue;
                }

                if ($row->validation_status === 'warning' && ! $includeWarnings) {
                    $skippedInvalid++;

                    continue;
                }

                $payload = $row->normalized_payload;

                if ($locked->import_type === TuitionImportType::BRIVA_CUSTOMERS) {
                    $profile = $this->schoolProfileService->upsertProfile(
                        $locked->organization_id,
                        array_merge($payload, [
                            'counterparty_id' => $row->matched_counterparty_id,
                        ]),
                        $actor
                    );
                    if (! $row->matched_counterparty_id) {
                        $row->matched_counterparty_id = $profile->counterparty_id;
                        $row->save();
                    }
                    $appliedCount++;
                } elseif ($locked->import_type === TuitionImportType::SCHOOL_ENROLLMENTS) {
                    $counterpartyId = (int) ($row->matched_counterparty_id ?? 0);
                    if ($counterpartyId <= 0) {
                        $skippedInvalid++;

                        continue;
                    }

                    $existing = SchoolStudentEnrollment::withoutGlobalScopes()
                        ->where('organization_id', $locked->organization_id)
                        ->where('counterparty_id', $counterpartyId)
                        ->where('academic_year_id', $locked->academic_year_id)
                        ->where('semester', $locked->semester)
                        ->first();

                    if ($existing && $existing->status === EnrollmentStatus::LOCKED) {
                        $skippedLocked++;

                        continue;
                    }

                    $this->enrollmentService->saveDraft(
                        $locked->organization_id,
                        [
                            'counterparty_id' => $counterpartyId,
                            'academic_year_id' => $locked->academic_year_id,
                            'semester' => $locked->semester,
                            'grade_counts' => $payload['grade_counts'] ?? [],
                            'source_reference' => "Import {$locked->filename} (#{$locked->id})",
                        ],
                        $actor
                    );
                    $appliedCount++;
                }
            }

            $summary = is_array($locked->summary) ? $locked->summary : [];
            $summary['applied_count'] = $appliedCount;
            $summary['skipped_locked_count'] = $skippedLocked;
            $summary['skipped_invalid_count'] = $skippedInvalid;

            $locked->status = TuitionImportStatus::COMMITTED;
            $locked->summary = $summary;
            $locked->committed_by = $actor->id;
            $locked->committed_at = now();
            $locked->save();

            AuditService::log(
                action: 'TUITION_IMPORT_COMMITTED',
                modelType: TuitionImportBatch::class,
                modelId: $locked->id,
                newValues: $locked->fresh()->toArray(),
                notes: "Import batch #{$locked->id} ({$locked->filename}) di-commit: applied={$appliedCount}, skipped_locked={$skippedLocked}, skipped_invalid={$skippedInvalid}",
                userId: $actor->id,
                organizationId: $locked->organization_id
            );

            return $locked->fresh(['rows.matchedCounterparty', 'uploader', 'committer']);
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseBrivaCustomers(
        int $organizationId,
        string $filePath,
        string $originalFilename,
        string $format,
        array $options
    ): array {
        $rows = [];
        $matcherIndex = $this->buildSchoolMatcherIndex($organizationId);

        if ($format === 'Csv') {
            $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $delimiter = (isset($lines[2]) && str_contains($lines[2], ';')) ? ';' : ',';
            $headerIdx = null;
            $headers = [];

            foreach ($lines as $idx => $line) {
                $cols = str_getcsv($line, $delimiter);
                $joined = strtolower(implode(' ', $cols));
                if (str_contains($joined, 'nama') && (str_contains($joined, 'briva') || str_contains($joined, 'pelanggan'))) {
                    $headerIdx = $idx;
                    $headers = array_map(fn ($h) => strtolower($this->cleanString((string) $h)), $cols);
                    break;
                }
            }

            if ($headerIdx === null) {
                throw new InvalidTuitionImportException("Header pelanggan BRIVA tidak ditemukan pada CSV '{$originalFilename}'.");
            }

            for ($i = $headerIdx + 1; $i < count($lines); $i++) {
                $cols = str_getcsv($lines[$i], $delimiter);
                $assoc = [];
                foreach ($headers as $cIdx => $hName) {
                    if ($hName !== '') {
                        $assoc[$hName] = $cols[$cIdx] ?? '';
                    }
                }
                $parsed = $this->normalizeBrivaCustomerRow($i + 1, $assoc, $matcherIndex);
                if ($parsed !== null) {
                    $rows[] = $parsed;
                }
            }

            return $rows;
        }

        // Xlsx / Xls
        $spreadsheet = $this->loadSpreadsheet($filePath, $format, $originalFilename);
        try {
            $sheet = ! empty($options['sheet_name'])
                ? $spreadsheet->getSheetByName((string) $options['sheet_name'])
                : $spreadsheet->getSheet(0);

            if (! $sheet) {
                throw new InvalidTuitionImportException("Sheet target tidak ditemukan di '{$originalFilename}'.");
            }

            $highestRow = $sheet->getHighestDataRow();
            $highestColIdx = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            $headerRow = null;
            $headers = [];

            for ($r = 1; $r <= min(10, $highestRow); $r++) {
                $candidate = [];
                for ($c = 1; $c <= $highestColIdx; $c++) {
                    $candidate[$c] = strtolower($this->cleanString($this->readCellScalar($sheet, $c, $r)['display']));
                }
                $joined = implode(' ', $candidate);
                if ((str_contains($joined, 'nama') || str_contains($joined, 'madrasah')) && (str_contains($joined, 'grup') || str_contains($joined, 'briva') || str_contains($joined, 'kepala'))) {
                    $headerRow = $r;
                    $headers = $candidate;
                    break;
                }
            }

            if ($headerRow === null) {
                throw new InvalidTuitionImportException("Baris header master madrasah tidak ditemukan di '{$originalFilename}'.");
            }

            for ($r = $headerRow + 1; $r <= $highestRow; $r++) {
                $assoc = [];
                for ($c = 1; $c <= $highestColIdx; $c++) {
                    $hName = $headers[$c] ?? '';
                    if ($hName !== '') {
                        $assoc[$hName] = $this->readCellScalar($sheet, $c, $r)['display'];
                    }
                }
                $parsed = $this->normalizeBrivaCustomerRow($r, $assoc, $matcherIndex);
                if ($parsed !== null) {
                    $rows[] = $parsed;
                }
            }

            return $rows;
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    /**
     * @return ?array<string, mixed>
     */
    private function normalizeBrivaCustomerRow(int $rowNumber, array $assoc, array &$matcherIndex): ?array
    {
        $rawName = $assoc['nama'] ?? $assoc['nama(*)'] ?? $assoc['nama madrasah/sekolah'] ?? $assoc['nama madrasah'] ?? '';
        $name = $this->cleanString((string) $rawName);

        if ($name === '' || preg_match('/^(total|murni|afiliasi|kecamatan\b|wilayah\b)/i', $name) === 1) {
            return null;
        }

        $warnings = [];
        $errors = [];

        $brivaCustId = $this->cleanBrivaToken($assoc['id pelanggan'] ?? '');
        $brivaNo = $this->cleanBrivaToken($assoc['briva'] ?? '');
        $groupId = $this->cleanBrivaToken($assoc['id grup pelanggan'] ?? $assoc['id grup(*)'] ?? '');
        $groupName = $this->cleanString((string) ($assoc['grup'] ?? $assoc['grup pelanggan(*)'] ?? ''));
        $email = $this->cleanString((string) ($assoc['e-mail'] ?? $assoc['email(*)'] ?? $assoc['email madrasah'] ?? ''));
        $phone = $this->cleanBrivaToken($assoc['no hp'] ?? $assoc['no hp(*)'] ?? $assoc['no.hp kepala'] ?? '');
        $address = $this->cleanString((string) ($assoc['alamat'] ?? $assoc['alamat(*)'] ?? $assoc['alamat madrasah/sekolah'] ?? ''));
        $headmaster = $this->cleanString((string) ($assoc['nama kepala'] ?? ''));
        $regNo = $this->cleanBrivaToken($assoc['nomor registrasi'] ?? '');
        $emailStatus = $this->cleanString((string) ($assoc['status validasi email'] ?? ''));

        if ($brivaCustId === '1234') {
            $warnings[] = 'ID pelanggan berisi placeholder 1234 dan diabaikan.';
            $brivaCustId = null;
        }

        if ($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strtolower($email) === 'dummymail@gmail.com')) {
            $warnings[] = "Email tidak valid atau placeholder ('{$email}').";
            $email = '';
        }

        if (str_contains(strtolower($emailStatus), 'tidak valid')) {
            $warnings[] = "Status validasi email BRIVA: {$emailStatus}.";
        }

        $level = $this->inferSchoolLevelFromNameAndGroup($name, $groupId, $groupName);
        if ($level === SchoolLevel::ALL) {
            $errors[] = "Jenjang sekolah tidak dapat ditentukan dari nama '{$name}' maupun grup '{$groupName}'.";
        }

        $matchedId = $this->matchCounterpartyId($matcherIndex, $name, $brivaCustId, $brivaNo);
        $existingProfile = $matchedId ? ($matcherIndex['profiles'][$matchedId] ?? null) : null;

        $affiliation = AffiliationStatus::MURNI->value;
        if (isset($assoc['status afiliasi'])) {
            $rawAff = strtolower($this->cleanString((string) $assoc['status afiliasi']));
            if (in_array($rawAff, ['murni', 'afiliasi'], true)) {
                $affiliation = $rawAff;
            }
        } elseif ($existingProfile instanceof SchoolProfile) {
            $affiliation = $existingProfile->affiliation_status->value;
        }

        $district = $this->extractDistrict($address);

        $validationStatus = ! empty($errors) ? 'error' : (! empty($warnings) ? 'warning' : 'valid');
        $action = ! empty($errors) ? 'reject' : ($matchedId ? 'update' : 'create');

        return [
            'row_number' => $rowNumber,
            'raw_payload' => $assoc,
            'normalized_payload' => [
                'name' => $name,
                'school_level' => $level->value,
                'affiliation_status' => $affiliation,
                'district_name' => $district,
                'headmaster_name' => $headmaster !== '' ? $headmaster : null,
                'headmaster_phone' => $phone !== '' ? $phone : null,
                'phone' => $phone !== '' ? $phone : null,
                'email' => $email !== '' ? $email : null,
                'address' => $address !== '' ? $address : null,
                'briva_customer_id' => $brivaCustId !== '' ? $brivaCustId : null,
                'briva_group_id' => $groupId !== '' ? $groupId : null,
                'briva_group_name' => $groupName !== '' ? $groupName : null,
                'briva_number' => $brivaNo !== '' ? $brivaNo : null,
                'briva_registration_no' => $regNo !== '' ? $regNo : null,
                'briva_email_status' => $emailStatus !== '' ? $emailStatus : null,
            ],
            'matched_counterparty_id' => $matchedId,
            'validation_status' => $validationStatus,
            'validation_messages' => array_merge($errors, $warnings),
            'action' => $action,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseEnrollments(
        int $organizationId,
        string $filePath,
        string $originalFilename,
        string $format,
        array $options
    ): array {
        if ($format === 'Csv') {
            throw new InvalidTuitionImportException('Import data siswa per semester hanya mendukung format .xlsx atau .xls.');
        }

        $spreadsheet = $this->loadSpreadsheet($filePath, $format, $originalFilename);
        $matcherIndex = $this->buildSchoolMatcherIndex($organizationId);
        $rows = [];

        try {
            $sheet = ! empty($options['sheet_name'])
                ? $spreadsheet->getSheetByName((string) $options['sheet_name'])
                : $spreadsheet->getSheet(0);

            if (! $sheet) {
                throw new InvalidTuitionImportException("Sheet target tidak ditemukan pada '{$originalFilename}'.");
            }

            $highestRow = $sheet->getHighestDataRow();
            $highestColIdx = min(20, Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));

            // Detect header row (NAMA MADRASAH/SEKOLAH) and optional sub-header row for grades (only columns > nameCol)
            $gradeCols = [];
            $nameCol = null;
            $headerRow = null;
            $totalCol = null;
            $dataStartRow = null;

            for ($r = 1; $r <= min(10, $highestRow); $r++) {
                for ($c = 1; $c <= $highestColIdx; $c++) {
                    $cellVal = strtoupper($this->cleanString($this->readCellScalar($sheet, $c, $r)['display']));
                    if (str_contains($cellVal, 'NAMA MADRASAH') || str_contains($cellVal, 'NAMA SEKOLAH')) {
                        $nameCol = $c;
                        $headerRow = $r;
                        break 2;
                    }
                }
            }

            if ($nameCol !== null && $headerRow !== null) {
                $scanEndRow = min($highestRow, $headerRow + 1);
                for ($r = $headerRow; $r <= $scanEndRow; $r++) {
                    for ($c = $nameCol + 1; $c <= $highestColIdx; $c++) {
                        $cellVal = strtoupper($this->cleanString($this->readCellScalar($sheet, $c, $r)['display']));
                        if ($cellVal === 'TOTAL') {
                            $totalCol = $c;
                        } elseif (in_array($cellVal, ['1', '2', '3', '4', '5', '6', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'], true)) {
                            $gradeCols[$cellVal] = $c;
                            $dataStartRow = max($dataStartRow ?? 0, $r + 1);
                        }
                    }
                }
            }

            if ($nameCol === null || empty($gradeCols) || $dataStartRow === null) {
                throw new InvalidTuitionImportException(
                    "Struktur kolom data siswa (NAMA MADRASAH dan kolom kelas 1-6 / VII-IX / X-XII) tidak ditemukan di '{$originalFilename}'."
                );
            }

            for ($r = $dataStartRow; $r <= $highestRow; $r++) {
                $nameCell = $this->readCellScalar($sheet, $nameCol, $r);
                $schoolName = $this->cleanString($nameCell['display']);

                if ($schoolName === '') {
                    continue;
                }
                if (preg_match('/^(kecamatan\b|wilayah\b|total\b|murni\b|afiliasi\b)/i', $schoolName) === 1) {
                    continue;
                }

                $noCell = $this->cleanString($this->readCellScalar($sheet, 1, $r)['display']);
                if ($noCell === '' && ! $this->matchCounterpartyId($matcherIndex, $schoolName, null, null)) {
                    continue;
                }

                $errors = [];
                $warnings = [];
                $rawGrades = [];
                $gradeCounts = [];

                foreach ($gradeCols as $gradeKey => $colIdx) {
                    $cellData = $this->readCellScalar($sheet, $colIdx, $r);
                    $rawGrades[$gradeKey] = $cellData['raw'];
                    if ($cellData['has_error']) {
                        $errors[] = "Sel kelas {$gradeKey} mengandung error Excel ({$cellData['display']}).";

                        continue;
                    }
                    if ($cellData['display'] !== '' && ! is_numeric($cellData['display'])) {
                        $errors[] = "Sel kelas {$gradeKey} bukan angka valid ('{$cellData['display']}').";

                        continue;
                    }
                    $num = $cellData['display'] === '' ? 0 : (int) bcadd($cellData['display'], '0', 0);
                    if ($num < 0) {
                        $errors[] = "Jumlah siswa kelas {$gradeKey} bernilai negatif ({$num}).";

                        continue;
                    }
                    $gradeCounts[$gradeKey] = $num;
                }

                $computedTotal = array_sum($gradeCounts);
                if ($totalCol !== null) {
                    $totCell = $this->readCellScalar($sheet, $totalCol, $r);
                    if ($totCell['has_error']) {
                        $errors[] = "Sel TOTAL mengandung error Excel ({$totCell['display']}).";
                    } elseif ($totCell['display'] !== '' && is_numeric($totCell['display'])) {
                        $excelTotal = (int) bcadd($totCell['display'], '0', 0);
                        if ($excelTotal !== $computedTotal) {
                            $warnings[] = "Total kolom Excel ({$excelTotal}) berbeda dengan jumlah rincian kelas ({$computedTotal}); sistem memakai {$computedTotal}.";
                        }
                    }
                }

                $matchedId = $this->matchCounterpartyId($matcherIndex, $schoolName, null, null);
                if (! $matchedId) {
                    $errors[] = "Madrasah '{$schoolName}' belum terdaftar di Master Madrasah.";
                } elseif (! isset($matcherIndex['profiles'][$matchedId])) {
                    $errors[] = "Madrasah '{$schoolName}' belum memiliki SchoolProfile.";
                }

                $validationStatus = ! empty($errors) ? 'error' : (! empty($warnings) ? 'warning' : 'valid');
                $action = ! empty($errors) ? 'reject' : 'update';

                $rows[] = [
                    'row_number' => $r,
                    'raw_payload' => [
                        'name' => $schoolName,
                        'grades' => $rawGrades,
                    ],
                    'normalized_payload' => [
                        'name' => $schoolName,
                        'grade_counts' => $gradeCounts,
                        'total_students' => $computedTotal,
                    ],
                    'matched_counterparty_id' => $matchedId,
                    'validation_status' => $validationStatus,
                    'validation_messages' => array_merge($errors, $warnings),
                    'action' => $action,
                ];
            }

            return $rows;
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function loadSpreadsheet(string $filePath, string $format, string $originalFilename): Spreadsheet
    {
        $reader = IOFactory::createReader($format);
        $spreadsheet = $reader->load($filePath);

        foreach ($spreadsheet->getSheetNames() as $sheetName) {
            $this->securityInspector->assertSheetNameAllowed($sheetName, $originalFilename);
        }

        return $spreadsheet;
    }

    /**
     * @return array{raw: string, display: string, has_error: bool}
     */
    private function readCellScalar(Worksheet $sheet, int $col, int $row): array
    {
        $coord = Coordinate::stringFromColumnIndex($col).$row;
        $cell = $sheet->getCell($coord);
        $raw = $cell->getValue();

        $value = $raw;
        if (is_string($raw) && str_starts_with($raw, '=')) {
            $value = $cell->getOldCalculatedValue();
        } elseif ($raw instanceof RichText) {
            $value = $raw->getPlainText();
        }

        $display = trim((string) ($value ?? ''));
        $hasError = preg_match('/^#(REF!|DIV\/0!|VALUE!|NAME\?|N\/A|NUM!|NULL!)/i', $display) === 1;

        return [
            'raw' => is_scalar($raw) ? (string) $raw : $display,
            'display' => $display,
            'has_error' => $hasError,
        ];
    }

    /**
     * @return array{by_briva_cust: array<string, int>, by_briva_no: array<string, int>, by_name: array<string, int>, profiles: array<int, SchoolProfile>}
     */
    private function buildSchoolMatcherIndex(int $organizationId): array
    {
        $byBrivaCust = [];
        $byBrivaNo = [];
        $byName = [];
        $profiles = [];

        $cps = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('role', Counterparty::ROLE_SCHOOL)
            ->get();

        foreach ($cps as $cp) {
            $byName[$this->normalizeSchoolKey($cp->name)] = $cp->id;
        }

        $aliases = CounterpartyAlias::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->get();

        foreach ($aliases as $alias) {
            $key = $this->normalizeSchoolKey($alias->alias_name);
            if (! isset($byName[$key])) {
                $byName[$key] = (int) $alias->counterparty_id;
            }
        }

        $schoolProfiles = SchoolProfile::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->get();

        foreach ($schoolProfiles as $sp) {
            $profiles[(int) $sp->counterparty_id] = $sp;
            if (! empty($sp->briva_customer_id)) {
                $byBrivaCust[$sp->briva_customer_id] = (int) $sp->counterparty_id;
            }
            if (! empty($sp->briva_number)) {
                $byBrivaNo[$sp->briva_number] = (int) $sp->counterparty_id;
            }
        }

        return [
            'by_briva_cust' => $byBrivaCust,
            'by_briva_no' => $byBrivaNo,
            'by_name' => $byName,
            'profiles' => $profiles,
        ];
    }

    private function matchCounterpartyId(array $index, string $name, ?string $brivaCustId, ?string $brivaNo): ?int
    {
        if ($brivaCustId !== null && $brivaCustId !== '' && isset($index['by_briva_cust'][$brivaCustId])) {
            return $index['by_briva_cust'][$brivaCustId];
        }
        if ($brivaNo !== null && $brivaNo !== '' && isset($index['by_briva_no'][$brivaNo])) {
            return $index['by_briva_no'][$brivaNo];
        }

        $nameKey = $this->normalizeSchoolKey($name);

        return $index['by_name'][$nameKey] ?? null;
    }

    private function normalizeSchoolKey(string $name): string
    {
        $clean = strtolower($this->cleanString($name));
        $clean = str_replace(["'", '’', '`', '.', ','], '', $clean);
        $clean = str_replace('maarif', 'maarif', $clean);

        return preg_replace('/\s+/', ' ', trim($clean)) ?? '';
    }

    private function cleanString(string $value): string
    {
        return preg_replace('/\s+/', ' ', trim($value)) ?? '';
    }

    private function cleanBrivaToken(mixed $value): ?string
    {
        $cleaned = ltrim(trim((string) ($value ?? '')), "'\" ");

        return $cleaned === '' ? null : $cleaned;
    }

    private function inferSchoolLevelFromNameAndGroup(string $name, ?string $groupId, string $groupName): SchoolLevel
    {
        $inferred = SchoolLevel::inferFromName($name);
        if ($inferred !== SchoolLevel::ALL) {
            return $inferred;
        }

        if ($groupId === '36684' || str_contains(strtoupper($groupName), 'MI')) {
            return SchoolLevel::MI;
        }
        if ($groupId === '36685' || str_contains(strtoupper($groupName), 'MTS')) {
            return SchoolLevel::MTS;
        }
        if ($groupId === '36686' || str_contains(strtoupper($groupName), 'SMK')) {
            return SchoolLevel::SMK;
        }

        return SchoolLevel::ALL;
    }

    private function extractDistrict(string $address): ?string
    {
        if ($address === '') {
            return null;
        }
        if (preg_match('/kec\.?\s*([a-z\s]+)/i', $address, $m) === 1) {
            return ucwords(strtolower(trim($m[1])));
        }
        if (str_contains($address, ',')) {
            $parts = array_values(array_filter(array_map('trim', explode(',', $address))));
            if (count($parts) >= 2) {
                return ucwords(strtolower((string) end($parts)));
            }
        }
        if (! str_contains($address, ' ') && mb_strlen($address) <= 30) {
            return ucwords(strtolower($address));
        }

        return null;
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk import iuran siswa organisasi #{$organizationId}."
            );
        }
    }
}
