<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendancePeriodStatus;
use App\Domain\Payroll\Enums\AttendanceStatus;
use App\Domain\Payroll\Exceptions\ImmutablePayrollStateException;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Models\AttendanceRecord;
use App\Domain\Payroll\Models\StaffProfile;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AttendanceRecordService
{
    /**
     * Returns raw records plus deterministic per-staff recap counters for an attendance period.
     *
     * @return array{
     *     period: AttendancePeriod,
     *     summaries: list<array<string, mixed>>,
     *     records: Collection<int, AttendanceRecord>
     * }
     */
    public function getPeriodRecordsAndSummary(AttendancePeriod $period, ?int $staffProfileId = null): array
    {
        $orgId = (int) $period->organization_id;
        $this->ensureTenantAccess($orgId);

        $staffList = StaffProfile::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->when($staffProfileId !== null, fn ($q) => $q->where('id', $staffProfileId))
            ->where(function ($q) use ($period) {
                $q->where('is_active', true)
                    ->orWhereHas('attendanceRecords', fn ($r) => $r->where('attendance_period_id', $period->id));
            })
            ->orderBy('employee_code')
            ->get();

        $records = AttendanceRecord::withoutGlobalScopes()
            ->with(['staffProfile:id,employee_code,full_name,position_title'])
            ->where('organization_id', $orgId)
            ->where('attendance_period_id', $period->id)
            ->when($staffProfileId !== null, fn ($q) => $q->where('staff_profile_id', $staffProfileId))
            ->orderBy('attendance_date')
            ->orderBy('staff_profile_id')
            ->get();

        $grouped = $records->groupBy('staff_profile_id');
        $summaries = [];

        foreach ($staffList as $staff) {
            $staffRecords = $grouped->get($staff->id, collect());
            $summary = $this->aggregateCollection($staffRecords);
            $summaries[] = array_merge([
                'staff_profile_id' => $staff->id,
                'employee_code' => $staff->employee_code,
                'full_name' => $staff->full_name,
                'position_title' => $staff->position_title,
                'record_count' => $staffRecords->count(),
            ], $summary);
        }

        return [
            'period' => $period->fresh(['fiscalPeriod', 'creator', 'submitter', 'approver']),
            'summaries' => $summaries,
            'records' => $records,
        ];
    }

    /**
     * Upserts daily attendance rows within an OPEN attendance period.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return array{saved_count: int, period_id: int}
     */
    public function bulkUpsert(
        AttendancePeriod $period,
        array $entries,
        User $actor,
        string $importSource = 'manual'
    ): array {
        if (empty($entries)) {
            throw new InvalidArgumentException('Minimal harus ada 1 baris absensi untuk disimpan.');
        }

        if (! in_array($importSource, ['manual', 'import_csv', 'import_xlsx', 'machine_sync', 'barcode_pwa'], true)) {
            throw new InvalidArgumentException("Sumber absensi '{$importSource}' tidak valid.");
        }

        return DB::transaction(function () use ($period, $entries, $actor, $importSource) {
            $lockedPeriod = AttendancePeriod::withoutGlobalScopes()
                ->where('id', $period->id)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $lockedPeriod->organization_id;
            $this->ensureTenantAccess($orgId);

            if ((int) $actor->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Pengguna lintas organisasi ditolak.');
            }

            if (in_array($lockedPeriod->status, [AttendancePeriodStatus::APPROVED, AttendancePeriodStatus::LOCKED], true)) {
                throw new ImmutablePayrollStateException(
                    "Periode absensi '{$lockedPeriod->code}' berstatus '{$lockedPeriod->status->value}' dan bersifat immutable."
                );
            }

            $startDate = $lockedPeriod->start_date->format('Y-m-d');
            $endDate = $lockedPeriod->end_date->format('Y-m-d');

            $staffIds = array_values(array_unique(array_map(fn ($e) => (int) ($e['staff_profile_id'] ?? 0), $entries)));
            $staffMap = StaffProfile::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->whereIn('id', $staffIds)
                ->get()
                ->keyBy('id');

            $saved = 0;
            foreach ($entries as $idx => $entry) {
                $rowNo = $idx + 1;
                $staffId = (int) ($entry['staff_profile_id'] ?? 0);
                $staff = $staffMap->get($staffId);
                if (! $staff) {
                    throw new InvalidPayrollWorkflowException("Baris #{$rowNo}: Profil staff ID #{$staffId} tidak ditemukan di organisasi ini.");
                }

                $attDate = Carbon::parse((string) ($entry['attendance_date'] ?? ''))->format('Y-m-d');
                if ($attDate < $startDate || $attDate > $endDate) {
                    throw new InvalidPayrollWorkflowException(
                        "Baris #{$rowNo}: Tanggal {$attDate} berada di luar rentang periode {$startDate} s/d {$endDate}."
                    );
                }

                $statusEnum = AttendanceStatus::tryFrom(strtolower(trim((string) ($entry['status'] ?? ''))));
                if (! $statusEnum) {
                    throw new InvalidArgumentException("Baris #{$rowNo}: Status absensi tidak valid.");
                }

                $lateMinutes = (int) ($entry['late_minutes'] ?? 0);
                if ($lateMinutes < 0 || $lateMinutes > 1440) {
                    throw new InvalidArgumentException("Baris #{$rowNo}: Menit keterlambatan harus 0..1440.");
                }

                $overtimeRaw = (string) ($entry['overtime_hours'] ?? '0.00');
                if (! preg_match('/^\d+(\.\d{1,2})?$/', trim($overtimeRaw))) {
                    throw new InvalidArgumentException("Baris #{$rowNo}: Jam lembur '{$overtimeRaw}' harus berupa angka desimal valid (maks 2 desimal).");
                }
                $overtimeHours = bcadd(trim($overtimeRaw), '0.00', 2);
                if (bccomp($overtimeHours, '0.00', 2) < 0 || bccomp($overtimeHours, '24.00', 2) > 0) {
                    throw new InvalidArgumentException("Baris #{$rowNo}: Jam lembur harus antara 0.00 s/d 24.00.");
                }

                $notes = isset($entry['notes']) ? trim((string) $entry['notes']) : null;
                if ($notes !== null && $notes !== '') {
                    if (str_contains(strtoupper($notes), 'RINCIAN MAKMUR')) {
                        throw new InvalidPayrollWorkflowException('Catatan memuat entitas RINCIAN MAKMUR yang dikecualikan permanen (R14/L3).');
                    }
                    if (preg_match('/^[=+\-@\t\r]/', $notes) === 1) {
                        throw new InvalidPayrollWorkflowException("Baris #{$rowNo}: Catatan tidak boleh diawali karakter formula Excel (=, +, -, @).");
                    }
                } else {
                    $notes = null;
                }

                $checkInAt = ! empty($entry['check_in_at']) ? Carbon::parse((string) $entry['check_in_at']) : null;
                $checkOutAt = ! empty($entry['check_out_at']) ? Carbon::parse((string) $entry['check_out_at']) : null;
                if ($checkInAt && $checkOutAt && $checkOutAt->lt($checkInAt)) {
                    throw new InvalidArgumentException("Baris #{$rowNo}: Jam pulang tidak boleh lebih awal dari jam masuk.");
                }

                $existing = AttendanceRecord::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('attendance_period_id', $lockedPeriod->id)
                    ->where('staff_profile_id', $staff->id)
                    ->where('attendance_date', $attDate)
                    ->first();

                $attributes = [
                    'status' => $statusEnum,
                    'check_in_at' => $checkInAt,
                    'check_out_at' => $checkOutAt,
                    'late_minutes' => $lateMinutes,
                    'overtime_hours' => $overtimeHours,
                    'is_half_day' => (bool) ($entry['is_half_day'] ?? false),
                    'notes' => $notes,
                    'evidence_path' => isset($entry['evidence_path']) ? trim((string) $entry['evidence_path']) : null,
                    'import_source' => $importSource,
                    'updated_by' => $actor->id,
                ];

                if ($existing) {
                    $existing->update($attributes);
                } else {
                    AttendanceRecord::create(array_merge($attributes, [
                        'organization_id' => $orgId,
                        'attendance_period_id' => $lockedPeriod->id,
                        'staff_profile_id' => $staff->id,
                        'attendance_date' => $attDate,
                        'created_by' => $actor->id,
                    ]));
                }

                $saved++;
            }

            // Re-open submitted period cleanly when Maker updates records before approval
            if ($lockedPeriod->status === AttendancePeriodStatus::SUBMITTED) {
                $lockedPeriod->update([
                    'status' => AttendancePeriodStatus::OPEN,
                    'submitted_by' => null,
                    'submitted_at' => null,
                ]);
            }

            AuditService::log(
                action: 'ATTENDANCE_RECORDS_UPSERTED',
                modelType: AttendancePeriod::class,
                modelId: $lockedPeriod->id,
                newValues: ['saved_count' => $saved, 'import_source' => $importSource],
                userId: $actor->id,
                organizationId: $orgId
            );

            return [
                'saved_count' => $saved,
                'period_id' => $lockedPeriod->id,
            ];
        });
    }

    /**
     * Deterministic server-side attendance recap per staff for PayrollCalculationService.
     *
     * @return array{
     *     days_hadir: int,
     *     days_terlambat: int,
     *     total_late_minutes: int,
     *     days_izin: int,
     *     days_sakit: int,
     *     days_cuti: int,
     *     days_alpa: int,
     *     days_tugas_luar: int,
     *     total_overtime_hours: string,
     *     effective_attendance_days: string
     * }
     */
    public function computeStaffSummary(int $organizationId, int $attendancePeriodId, int $staffProfileId): array
    {
        $records = AttendanceRecord::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('attendance_period_id', $attendancePeriodId)
            ->where('staff_profile_id', $staffProfileId)
            ->get();

        return $this->aggregateCollection($records);
    }

    /**
     * @param  iterable<int, AttendanceRecord>  $records
     * @return array{
     *     days_hadir: int,
     *     days_terlambat: int,
     *     total_late_minutes: int,
     *     days_izin: int,
     *     days_sakit: int,
     *     days_cuti: int,
     *     days_alpa: int,
     *     days_tugas_luar: int,
     *     total_overtime_hours: string,
     *     effective_attendance_days: string
     * }
     */
    private function aggregateCollection(iterable $records): array
    {
        $hadir = 0;
        $terlambat = 0;
        $lateMinutes = 0;
        $izin = 0;
        $sakit = 0;
        $cuti = 0;
        $alpa = 0;
        $tugasLuar = 0;
        $overtime = '0.00';
        $effectiveDays = '0.00';

        foreach ($records as $record) {
            /** @var AttendanceStatus $status */
            $status = $record->status instanceof AttendanceStatus
                ? $record->status
                : AttendanceStatus::from((string) $record->status);

            match ($status) {
                AttendanceStatus::HADIR => $hadir++,
                AttendanceStatus::TERLAMBAT => $terlambat++,
                AttendanceStatus::IZIN => $izin++,
                AttendanceStatus::SAKIT => $sakit++,
                AttendanceStatus::CUTI => $cuti++,
                AttendanceStatus::ALPA => $alpa++,
                AttendanceStatus::TUGAS_LUAR => $tugasLuar++,
                AttendanceStatus::LIBUR => null,
            };

            $lateMinutes += (int) $record->late_minutes;
            $overtime = bcadd($overtime, (string) ($record->overtime_hours ?? '0.00'), 2);

            if ($status->countsAsEffectivePresence()) {
                $weight = $record->is_half_day ? '0.50' : '1.00';
                $effectiveDays = bcadd($effectiveDays, $weight, 2);
            }
        }

        return [
            'days_hadir' => $hadir,
            'days_terlambat' => $terlambat,
            'total_late_minutes' => $lateMinutes,
            'days_izin' => $izin,
            'days_sakit' => $sakit,
            'days_cuti' => $cuti,
            'days_alpa' => $alpa,
            'days_tugas_luar' => $tugasLuar,
            'total_overtime_hours' => $overtime,
            'effective_attendance_days' => $effectiveDays,
        ];
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses catatan absensi lintas organisasi ditolak.');
        }
    }
}
