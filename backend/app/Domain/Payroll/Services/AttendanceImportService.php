<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Receivable\Exceptions\InvalidTuitionImportException;
use App\Domain\Receivable\Services\SpreadsheetSecurityInspector;
use App\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

class AttendanceImportService
{
    public function __construct(
        protected SpreadsheetSecurityInspector $securityInspector,
        protected AttendanceRecordService $recordService
    ) {}

    /**
     * Imports daily attendance records from CSV/XLSX/XLS attendance machine logs safely.
     *
     * @return array{saved_count: int, period_id: int, detected_format: string}
     */
    public function importFromFile(
        AttendancePeriod $period,
        string $filePath,
        string $originalFilename,
        User $actor
    ): array {
        $orgId = (int) $period->organization_id;
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
            throw new CrossTenantViolationException('Import absensi lintas organisasi ditolak.');
        }

        try {
            $format = $this->securityInspector->inspectAndDetectFormat($filePath, $originalFilename);
        } catch (InvalidTuitionImportException $e) {
            throw new InvalidPayrollWorkflowException($e->getMessage());
        }

        $rows = $this->extractRows($filePath, $format, $originalFilename);
        if (count($rows) < 2) {
            throw new InvalidPayrollWorkflowException('Berkas import absensi minimal harus memiliki baris header dan 1 baris data.');
        }

        $headers = $this->mapHeaders($rows[0]);
        $staffByCode = StaffProfile::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->get()
            ->keyBy(fn (StaffProfile $s) => strtoupper($s->employee_code));

        $entries = [];
        for ($i = 1; $i < count($rows); $i++) {
            $raw = $rows[$i];
            if ($this->isEmptyRow($raw)) {
                continue;
            }

            $rowNumber = $i + 1;
            $this->assertNoFormulaInjection($raw, $rowNumber);

            $empCode = strtoupper(trim((string) ($raw[$headers['employee_code']] ?? '')));
            if ($empCode === '') {
                throw new InvalidPayrollWorkflowException("Baris #{$rowNumber}: Kolom employee_code / NIP tidak boleh kosong.");
            }

            $staff = $staffByCode->get($empCode);
            if (! $staff) {
                throw new InvalidPayrollWorkflowException("Baris #{$rowNumber}: Pegawai dengan NIP/kode '{$empCode}' tidak terdaftar.");
            }

            $attDate = trim((string) ($raw[$headers['attendance_date']] ?? ''));
            $status = strtolower(trim((string) ($raw[$headers['status']] ?? '')));
            $lateMinutes = $headers['late_minutes'] !== null ? (int) ($raw[$headers['late_minutes']] ?? 0) : 0;
            $overtimeRaw = $headers['overtime_hours'] !== null ? trim((string) ($raw[$headers['overtime_hours']] ?? '0.00')) : '0.00';
            $isHalfDay = $headers['is_half_day'] !== null
                ? in_array(strtolower(trim((string) ($raw[$headers['is_half_day']] ?? ''))), ['1', 'true', 'ya', 'yes'], true)
                : false;
            $notes = $headers['notes'] !== null ? trim((string) ($raw[$headers['notes']] ?? '')) : null;

            $entries[] = [
                'staff_profile_id' => $staff->id,
                'attendance_date' => $attDate,
                'status' => $status,
                'late_minutes' => $lateMinutes,
                'overtime_hours' => $overtimeRaw === '' ? '0.00' : $overtimeRaw,
                'is_half_day' => $isHalfDay,
                'notes' => $notes,
            ];
        }

        $importSource = $format === 'Csv' ? 'import_csv' : 'import_xlsx';
        $result = $this->recordService->bulkUpsert($period, $entries, $actor, $importSource);

        return array_merge($result, ['detected_format' => $format]);
    }

    /**
     * @return list<list<mixed>>
     */
    private function extractRows(string $filePath, string $format, string $originalFilename): array
    {
        if ($format === 'Csv') {
            $rows = [];
            $fh = fopen($filePath, 'rb');
            if ($fh === false) {
                throw new InvalidPayrollWorkflowException("Tidak dapat membuka file CSV '{$originalFilename}'.");
            }
            while (($data = fgetcsv($fh)) !== false) {
                $rows[] = $data;
            }
            fclose($fh);

            return $rows;
        }

        try {
            $reader = IOFactory::createReader($format);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($filePath);

            foreach ($spreadsheet->getSheetNames() as $sheetName) {
                $this->securityInspector->assertSheetNameAllowed($sheetName, $originalFilename);
            }

            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray(null, false, false, false);
            $spreadsheet->disconnectWorksheets();

            return $rows;
        } catch (InvalidTuitionImportException $e) {
            throw new InvalidPayrollWorkflowException($e->getMessage());
        } catch (Throwable $e) {
            throw new InvalidPayrollWorkflowException("Gagal membaca berkas absensi '{$originalFilename}': {$e->getMessage()}");
        }
    }

    /**
     * @param  list<mixed>  $headerRow
     * @return array{
     *     employee_code: int,
     *     attendance_date: int,
     *     status: int,
     *     late_minutes: ?int,
     *     overtime_hours: ?int,
     *     is_half_day: ?int,
     *     notes: ?int
     * }
     */
    private function mapHeaders(array $headerRow): array
    {
        $normalized = [];
        foreach ($headerRow as $idx => $label) {
            $key = strtolower(trim((string) $label));
            $key = preg_replace('/[\s\-]+/', '_', $key) ?? $key;
            $normalized[$key] = (int) $idx;
        }

        $empIdx = $this->findColumnIndex($normalized, ['employee_code', 'nip', 'kode_pegawai', 'kode_staff']);
        $dateIdx = $this->findColumnIndex($normalized, ['attendance_date', 'tanggal', 'tgl']);
        $statusIdx = $this->findColumnIndex($normalized, ['status', 'status_kehadiran', 'kehadiran']);

        if ($empIdx === null || $dateIdx === null || $statusIdx === null) {
            throw new InvalidPayrollWorkflowException(
                'Header wajib minimal memuat kolom: employee_code (atau nip), attendance_date (atau tanggal), dan status.'
            );
        }

        return [
            'employee_code' => $empIdx,
            'attendance_date' => $dateIdx,
            'status' => $statusIdx,
            'late_minutes' => $this->findColumnIndex($normalized, ['late_minutes', 'menit_terlambat', 'terlambat_menit']),
            'overtime_hours' => $this->findColumnIndex($normalized, ['overtime_hours', 'jam_lembur', 'lembur']),
            'is_half_day' => $this->findColumnIndex($normalized, ['is_half_day', 'setengah_hari']),
            'notes' => $this->findColumnIndex($normalized, ['notes', 'keterangan', 'catatan']),
        ];
    }

    /**
     * @param  array<string, int>  $normalized
     * @param  list<string>  $candidates
     */
    private function findColumnIndex(array $normalized, array $candidates): ?int
    {
        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate, $normalized)) {
                return $normalized[$candidate];
            }
        }

        return null;
    }

    /**
     * @param  list<mixed>  $row
     */
    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<mixed>  $row
     */
    private function assertNoFormulaInjection(array $row, int $rowNumber): void
    {
        foreach ($row as $cell) {
            $str = (string) $cell;
            if (str_contains(strtoupper($str), 'RINCIAN MAKMUR')) {
                throw new InvalidPayrollWorkflowException("Baris #{$rowNumber}: Mengandung referensi RINCIAN MAKMUR (R14/L3) dan ditolak.");
            }
            if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str) === 1) {
                throw new InvalidPayrollWorkflowException(
                    "Baris #{$rowNumber}: Terdeteksi potensi formula injection ('{$str}') dan ditolak."
                );
            }
        }
    }
}
