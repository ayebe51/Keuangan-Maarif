<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\PayrollRunStatus;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\PayrollRunItem;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Services\PayrollRunService;
use App\Domain\Payroll\Services\PayrollSlipPdfService;
use App\Http\Controllers\Api\Concerns\HandlesPayrollExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

class PayrollRunController extends Controller
{
    use HandlesPayrollExceptions;

    public function __construct(
        protected PayrollRunService $runService,
        protected PayrollSlipPdfService $slipPdfService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.generate_run', 'payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $runs = $this->runService->list($tenantId, [
                'status' => $request->query('status'),
                'attendance_period_id' => $request->query('attendance_period_id'),
            ])->get();

            return response()->json(['data' => $runs]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.generate_run'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.generate_run diperlukan untuk menghitung honor.');
        }

        $validated = $request->validate([
            'attendance_period_id' => ['required', 'integer'],
            'accrual_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:255'],
            'manual_adjustments' => ['nullable', 'array'],
            'submit' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $idemKey = $request->header('Idempotency-Key') ?: ($validated['idempotency_key'] ?? null);
            $run = $this->runService->createDraft(
                (int) TenantContext::getTenantId(),
                $validated,
                $request->user(),
                $idemKey ? (string) $idemKey : null
            );

            return response()->json(['message' => 'Batch honor berhasil dihitung dan disimpan.', 'data' => $run], 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function show(Request $request, int $runId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.generate_run', 'payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $run = PayrollRun::where('organization_id', $tenantId)
                ->with(['attendancePeriod', 'fiscalPeriod', 'journalEntry.lines.account', 'items.staffProfile', 'items.lines', 'creator:id,name', 'approver:id,name'])
                ->findOrFail($runId);

            return response()->json(['data' => $run]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function approveAndPost(Request $request, int $runId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan untuk mengesahkan batch honor.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $run = PayrollRun::where('organization_id', $tenantId)->findOrFail($runId);
            $posted = $this->runService->approveAndPost($run, $request->user());

            return response()->json(['message' => 'Batch honor disahkan dan diposting ke Buku Besar.', 'data' => $posted]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function cancel(Request $request, int $runId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.generate_run'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.generate_run diperlukan.');
        }

        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $run = PayrollRun::where('organization_id', $tenantId)->findOrFail($runId);
            $cancelled = $this->runService->cancelDraft($run, $request->user(), $validated['reason']);

            return response()->json(['message' => 'Draf batch honor berhasil dibatalkan.', 'data' => $cancelled]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function exportSlipPdf(Request $request, int $runId, int $itemId): Response|JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.export'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.export diperlukan untuk mengunduh slip honor.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $item = PayrollRunItem::where('organization_id', $tenantId)
                ->where('payroll_run_id', $runId)
                ->findOrFail($itemId);

            return $this->slipPdfService->renderSingleSlipPdf($item);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function exportBatchSlipsPdf(Request $request, int $runId): Response|JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.export'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.export diperlukan untuk mengunduh slip kolektif.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $run = PayrollRun::where('organization_id', $tenantId)->findOrFail($runId);

            return $this->slipPdfService->renderBatchSlipsPdf($run);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    /**
     * Self-service slip list restricted strictly to the authenticated user's linked StaffProfile (OD-P18-05).
     */
    public function mySlips(Request $request): JsonResponse
    {
        try {
            $tenantId = (int) TenantContext::getTenantId();
            $user = $request->user();

            $staff = StaffProfile::where('organization_id', $tenantId)
                ->where('user_id', $user->id)
                ->first();

            if (! $staff) {
                return response()->json(['data' => []]);
            }

            $slips = PayrollRunItem::withoutGlobalScopes()
                ->with(['payrollRun:id,run_number,accrual_date,description,status', 'lines'])
                ->where('organization_id', $tenantId)
                ->where('staff_profile_id', $staff->id)
                ->whereHas('payrollRun', fn ($q) => $q->whereIn('status', [
                    PayrollRunStatus::APPROVED->value,
                    PayrollRunStatus::PARTIALLY_DISBURSED->value,
                    PayrollRunStatus::DISBURSED->value,
                ]))
                ->orderByDesc('id')
                ->get();

            return response()->json(['data' => $slips]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    /**
     * Self-service PDF download strictly checking staff_profile.user_id === $user->id (zero IDOR).
     */
    public function mySlipPdf(Request $request, int $itemId): Response|JsonResponse
    {
        try {
            $tenantId = (int) TenantContext::getTenantId();
            $user = $request->user();

            $item = PayrollRunItem::where('organization_id', $tenantId)
                ->with('staffProfile')
                ->whereHas('staffProfile', fn ($q) => $q->where('user_id', $user->id))
                ->whereHas('payrollRun', fn ($q) => $q->whereIn('status', [
                    PayrollRunStatus::APPROVED->value,
                    PayrollRunStatus::PARTIALLY_DISBURSED->value,
                    PayrollRunStatus::DISBURSED->value,
                ]))
                ->findOrFail($itemId);

            return $this->slipPdfService->renderSingleSlipPdf($item);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }
}
