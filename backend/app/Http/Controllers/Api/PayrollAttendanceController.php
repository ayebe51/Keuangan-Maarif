<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendanceStatus;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Services\AttendanceImportService;
use App\Domain\Payroll\Services\AttendancePeriodService;
use App\Domain\Payroll\Services\AttendanceRecordService;
use App\Http\Controllers\Api\Concerns\HandlesPayrollExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class PayrollAttendanceController extends Controller
{
    use HandlesPayrollExceptions;

    public function __construct(
        protected AttendancePeriodService $periodService,
        protected AttendanceRecordService $recordService,
        protected AttendanceImportService $importService
    ) {}

    public function periodsIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_attendance', 'payroll.generate_run', 'payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $periods = $this->periodService->list($tenantId, [
                'period_year' => $request->query('period_year'),
                'status' => $request->query('status'),
            ])->get();

            return response()->json(['data' => $periods]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function periodsStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_attendance'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_attendance diperlukan.');
        }

        $validated = $request->validate([
            'period_year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'period_month' => ['required', 'integer', 'min:1', 'max:12'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'standard_working_days' => ['nullable', 'integer', 'min:1', 'max:31'],
            'fiscal_period_id' => ['nullable', 'integer'],
            'code' => ['nullable', 'string', 'max:30'],
            'name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $period = $this->periodService->openPeriod((int) TenantContext::getTenantId(), $validated, $request->user());

            return response()->json(['message' => 'Periode absensi berhasil dibuka.', 'data' => $period], 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function recordsIndex(Request $request, int $periodId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_attendance', 'payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $period = AttendancePeriod::where('organization_id', $tenantId)->findOrFail($periodId);
            $staffId = $request->query('staff_profile_id') ? (int) $request->query('staff_profile_id') : null;
            $data = $this->recordService->getPeriodRecordsAndSummary($period, $staffId);

            return response()->json(['data' => $data]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function recordsBulkUpsert(Request $request, int $periodId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_attendance'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_attendance diperlukan.');
        }

        $validated = $request->validate([
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.staff_profile_id' => ['required', 'integer'],
            'entries.*.attendance_date' => ['required', 'date'],
            'entries.*.status' => ['required', 'string', 'in:'.implode(',', AttendanceStatus::values())],
            'entries.*.late_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'entries.*.overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'entries.*.is_half_day' => ['nullable', 'boolean'],
            'entries.*.notes' => ['nullable', 'string', 'max:500'],
            'entries.*.evidence_path' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $period = AttendancePeriod::where('organization_id', $tenantId)->findOrFail($periodId);
            $result = $this->recordService->bulkUpsert($period, $validated['entries'], $request->user());

            return response()->json(['message' => 'Catatan absensi berhasil disimpan.', 'data' => $result]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function recordsImport(Request $request, int $periodId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_attendance'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_attendance diperlukan.');
        }

        $request->validate([
            'file' => ['required', 'file', 'max:15360'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $period = AttendancePeriod::where('organization_id', $tenantId)->findOrFail($periodId);
            $file = $request->file('file');
            $result = $this->importService->importFromFile(
                $period,
                (string) $file->getRealPath(),
                (string) $file->getClientOriginalName(),
                $request->user()
            );

            return response()->json(['message' => 'Import log absensi berhasil diproses.', 'data' => $result]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function periodsSubmit(Request $request, int $periodId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_attendance'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_attendance diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $period = AttendancePeriod::where('organization_id', $tenantId)->findOrFail($periodId);
            $submitted = $this->periodService->submitPeriod($period, $request->user());

            return response()->json(['message' => 'Periode absensi berhasil diajukan untuk pemeriksaan.', 'data' => $submitted]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function periodsApprove(Request $request, int $periodId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan untuk mengesahkan absensi.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $period = AttendancePeriod::where('organization_id', $tenantId)->findOrFail($periodId);
            $approved = $this->periodService->approvePeriod($period, $request->user());

            return response()->json(['message' => 'Rekap absensi periode berhasil disahkan.', 'data' => $approved]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function periodsReopen(Request $request, int $periodId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan untuk membuka kembali periode absensi.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $period = AttendancePeriod::where('organization_id', $tenantId)->findOrFail($periodId);
            $reopened = $this->periodService->reopenPeriod($period, $request->user());

            return response()->json(['message' => 'Periode absensi dibuka kembali untuk perbaikan.', 'data' => $reopened]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }
}
