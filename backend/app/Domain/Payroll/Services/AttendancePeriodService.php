<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendancePeriodStatus;
use App\Domain\Payroll\Enums\PayrollRunStatus;
use App\Domain\Payroll\Exceptions\ImmutablePayrollStateException;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Models\PayrollRun;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AttendancePeriodService
{
    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = AttendancePeriod::withoutGlobalScopes()
            ->with(['fiscalPeriod:id,code,name,status', 'creator:id,name', 'submitter:id,name', 'approver:id,name'])
            ->withCount('records')
            ->where('organization_id', $organizationId);

        if (! empty($filters['period_year'])) {
            $query->where('period_year', (int) $filters['period_year']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', AttendancePeriodStatus::from((string) $filters['status'])->value);
        }

        return $query->orderByDesc('period_year')->orderByDesc('period_month');
    }

    public function openPeriod(int $organizationId, array $data, User $maker): AttendancePeriod
    {
        return DB::transaction(function () use ($organizationId, $data, $maker) {
            $this->ensureTenantAccess($organizationId);

            $year = (int) ($data['period_year'] ?? 0);
            $month = (int) ($data['period_month'] ?? 0);
            if ($year < 2020 || $year > 2100 || $month < 1 || $month > 12) {
                throw new InvalidArgumentException('Tahun atau bulan periode absensi tidak valid.');
            }

            $dupYm = AttendancePeriod::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('period_year', $year)
                ->where('period_month', $month)
                ->exists();
            if ($dupYm) {
                throw new InvalidPayrollWorkflowException(sprintf('Periode absensi %04d-%02d sudah tersedia.', $year, $month));
            }

            $defaultStart = Carbon::createFromDate($year, $month, 1)->startOfMonth();
            $defaultEnd = $defaultStart->copy()->endOfMonth();

            $startDate = ! empty($data['start_date']) ? Carbon::parse((string) $data['start_date'])->startOfDay() : $defaultStart;
            $endDate = ! empty($data['end_date']) ? Carbon::parse((string) $data['end_date'])->startOfDay() : $defaultEnd;

            if ($endDate->lt($startDate)) {
                throw new InvalidArgumentException('Tanggal selesai absensi harus >= tanggal mulai.');
            }

            $workingDays = isset($data['standard_working_days'])
                ? (int) $data['standard_working_days']
                : $this->countWeekdays($startDate, $endDate);

            if ($workingDays < 1 || $workingDays > 31) {
                throw new InvalidArgumentException('Jumlah hari kerja standar harus antara 1 s/d 31 hari.');
            }

            $fiscalPeriodId = $this->resolveFiscalPeriodId($organizationId, $data['fiscal_period_id'] ?? null, $endDate);
            $code = strtoupper(trim((string) ($data['code'] ?? sprintf('ATT-%04d%02d', $year, $month))));
            $name = trim((string) ($data['name'] ?? sprintf('Absensi %s %04d', $defaultStart->locale('id')->monthName, $year)));

            $period = AttendancePeriod::create([
                'organization_id' => $organizationId,
                'code' => $code,
                'name' => $name,
                'period_year' => $year,
                'period_month' => $month,
                'start_date' => $startDate->format('Y-m-d'),
                'end_date' => $endDate->format('Y-m-d'),
                'fiscal_period_id' => $fiscalPeriodId,
                'standard_working_days' => $workingDays,
                'status' => AttendancePeriodStatus::OPEN,
                'notes' => $data['notes'] ?? null,
                'created_by' => $maker->id,
            ]);

            AuditService::log(
                action: 'ATTENDANCE_PERIOD_OPENED',
                modelType: AttendancePeriod::class,
                modelId: $period->id,
                newValues: $period->toArray(),
                userId: $maker->id,
                organizationId: $organizationId
            );

            return $period->fresh(['fiscalPeriod', 'creator']);
        });
    }

    public function submitPeriod(AttendancePeriod $period, User $maker): AttendancePeriod
    {
        return DB::transaction(function () use ($period, $maker) {
            $locked = AttendancePeriod::withoutGlobalScopes()->where('id', $period->id)->lockForUpdate()->firstOrFail();
            $orgId = (int) $locked->organization_id;
            $this->ensureTenantAccess($orgId);

            if ((int) $maker->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Pengguna lintas organisasi ditolak.');
            }

            if ($locked->status !== AttendancePeriodStatus::OPEN) {
                throw new InvalidPayrollWorkflowException("Hanya periode absensi berstatus 'open' yang dapat diajukan (saat ini: '{$locked->status->value}').");
            }

            if (! $locked->records()->exists()) {
                throw new InvalidPayrollWorkflowException('Periode absensi belum memiliki catatan kehadiran untuk diajukan.');
            }

            $locked->update([
                'status' => AttendancePeriodStatus::SUBMITTED,
                'submitted_by' => $maker->id,
                'submitted_at' => now(),
            ]);

            AuditService::log(
                action: 'ATTENDANCE_PERIOD_SUBMITTED',
                modelType: AttendancePeriod::class,
                modelId: $locked->id,
                newValues: ['status' => AttendancePeriodStatus::SUBMITTED->value],
                userId: $maker->id,
                organizationId: $orgId
            );

            return $locked->fresh(['fiscalPeriod', 'creator', 'submitter']);
        });
    }

    public function approvePeriod(AttendancePeriod $period, User $checker): AttendancePeriod
    {
        return DB::transaction(function () use ($period, $checker) {
            $locked = AttendancePeriod::withoutGlobalScopes()->where('id', $period->id)->lockForUpdate()->firstOrFail();
            $orgId = (int) $locked->organization_id;
            $this->ensureTenantAccess($orgId);

            if ((int) $checker->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Checker lintas organisasi ditolak.');
            }

            // Strict DEC-002 (Maker / Submitter != Checker; zero SUPER_ADMIN bypass)
            if ((int) $locked->created_by === (int) $checker->id
                || ($locked->submitted_by !== null && (int) $locked->submitted_by === (int) $checker->id)) {
                throw new PayrollSelfApprovalException(
                    'Pembuat atau pengaju periode absensi tidak boleh menyetujui rekap absensinya sendiri (Maker-Checker DEC-002).'
                );
            }

            if (! in_array($locked->status, [AttendancePeriodStatus::OPEN, AttendancePeriodStatus::SUBMITTED], true)) {
                throw new InvalidPayrollWorkflowException("Periode absensi berstatus '{$locked->status->value}' tidak dapat disetujui.");
            }

            if (! $locked->records()->exists()) {
                throw new InvalidPayrollWorkflowException('Periode absensi tanpa catatan kehadiran tidak dapat disetujui.');
            }

            $before = $locked->toArray();
            $locked->update([
                'status' => AttendancePeriodStatus::APPROVED,
                'approved_by' => $checker->id,
                'approved_at' => now(),
            ]);

            AuditService::log(
                action: 'ATTENDANCE_PERIOD_APPROVED',
                modelType: AttendancePeriod::class,
                modelId: $locked->id,
                oldValues: $before,
                newValues: $locked->fresh()->toArray(),
                userId: $checker->id,
                organizationId: $orgId
            );

            return $locked->fresh(['fiscalPeriod', 'creator', 'submitter', 'approver']);
        });
    }

    public function reopenPeriod(AttendancePeriod $period, User $actor): AttendancePeriod
    {
        return DB::transaction(function () use ($period, $actor) {
            $locked = AttendancePeriod::withoutGlobalScopes()->where('id', $period->id)->lockForUpdate()->firstOrFail();
            $orgId = (int) $locked->organization_id;
            $this->ensureTenantAccess($orgId);

            if ((int) $actor->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Aktor lintas organisasi ditolak.');
            }

            if ($locked->status === AttendancePeriodStatus::LOCKED) {
                throw new ImmutablePayrollStateException('Periode absensi sudah terkunci permanen oleh batch honor yang disahkan.');
            }

            $hasApprovedRun = PayrollRun::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('attendance_period_id', $locked->id)
                ->whereIn('status', [
                    PayrollRunStatus::APPROVED->value,
                    PayrollRunStatus::PARTIALLY_DISBURSED->value,
                    PayrollRunStatus::DISBURSED->value,
                ])
                ->exists();

            if ($hasApprovedRun) {
                throw new ImmutablePayrollStateException('Periode absensi memiliki batch honor tersahkan dan tidak dapat dibuka ulang.');
            }

            $locked->update([
                'status' => AttendancePeriodStatus::OPEN,
                'submitted_by' => null,
                'submitted_at' => null,
                'approved_by' => null,
                'approved_at' => null,
            ]);

            AuditService::log(
                action: 'ATTENDANCE_PERIOD_REOPENED',
                modelType: AttendancePeriod::class,
                modelId: $locked->id,
                newValues: ['status' => AttendancePeriodStatus::OPEN->value],
                userId: $actor->id,
                organizationId: $orgId
            );

            return $locked->fresh(['fiscalPeriod', 'creator']);
        });
    }

    private function resolveFiscalPeriodId(int $organizationId, mixed $requestedId, Carbon $endDate): ?int
    {
        if (! empty($requestedId)) {
            $fp = FiscalPeriod::withoutGlobalScopes()->where('id', (int) $requestedId)->first();
            if (! $fp || (int) $fp->organization_id !== $organizationId) {
                throw new CrossTenantViolationException('Periode fiskal tidak valid atau lintas organisasi.');
            }

            return $fp->id;
        }

        $fp = FiscalPeriod::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('start_date', '<=', $endDate->format('Y-m-d'))
            ->where('end_date', '>=', $endDate->format('Y-m-d'))
            ->orderByDesc('id')
            ->first();

        return $fp?->id;
    }

    private function countWeekdays(Carbon $start, Carbon $end): int
    {
        $days = 0;
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            if (! $cursor->isWeekend()) {
                $days++;
            }
            $cursor->addDay();
        }

        return max(1, min(31, $days));
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses periode absensi lintas organisasi ditolak.');
        }
    }
}
