<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\DeductionCategory;
use App\Domain\Payroll\Enums\EmploymentType;
use App\Domain\Payroll\Enums\HonorCalculationMode;
use App\Domain\Payroll\Enums\HonorComponentType;
use App\Domain\Payroll\Models\HonorComponent;
use App\Domain\Payroll\Models\HonorScheme;
use App\Domain\Payroll\Models\StaffHonorAssignment;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Services\HonorComponentService;
use App\Domain\Payroll\Services\HonorSchemeService;
use App\Domain\Payroll\Services\StaffProfileService;
use App\Http\Controllers\Api\Concerns\HandlesPayrollExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class PayrollMasterController extends Controller
{
    use HandlesPayrollExceptions;

    public function __construct(
        protected StaffProfileService $staffProfileService,
        protected HonorComponentService $componentService,
        protected HonorSchemeService $schemeService
    ) {}

    public function staffIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_master', 'payroll.manage_attendance', 'payroll.generate_run', 'payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan untuk melihat daftar staff.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $query = $this->staffProfileService->list($tenantId, [
                'is_active' => $request->query('is_active'),
                'employment_type' => $request->query('employment_type'),
                'search' => $request->query('search'),
            ]);

            $perPage = (int) $request->query('per_page', 50);
            if ($perPage > 0 && $request->has('page')) {
                return response()->json($query->paginate(min($perPage, 200)));
            }

            return response()->json(['data' => $query->get()]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function staffStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_master diperlukan untuk menambah staff.');
        }

        $validated = $request->validate([
            'employee_code' => ['required', 'string', 'max:40'],
            'nik' => ['nullable', 'string', 'max:30'],
            'full_name' => ['required', 'string', 'max:150'],
            'position_title' => ['required', 'string', 'max:100'],
            'unit_name' => ['nullable', 'string', 'max:100'],
            'employment_type' => ['required', 'string', 'in:'.implode(',', EmploymentType::values())],
            'join_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date'],
            'work_days_per_week' => ['nullable', 'integer', 'in:5,6'],
            'bank_name' => ['nullable', 'string', 'max:80'],
            'bank_account_number' => ['nullable', 'string', 'max:50'],
            'bank_account_holder' => ['nullable', 'string', 'max:150'],
            'npwp' => ['nullable', 'string', 'max:30'],
            'ptkp_status' => ['nullable', 'string', 'max:20'],
            'user_id' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $staff = $this->staffProfileService->upsert((int) TenantContext::getTenantId(), $validated, $request->user());

            return response()->json(['message' => 'Data staff berhasil disimpan.', 'data' => $staff], 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function staffUpdate(Request $request, int $staffId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_master diperlukan untuk memperbarui staff.');
        }

        $validated = $request->validate([
            'employee_code' => ['sometimes', 'string', 'max:40'],
            'nik' => ['nullable', 'string', 'max:30'],
            'full_name' => ['sometimes', 'string', 'max:150'],
            'position_title' => ['sometimes', 'string', 'max:100'],
            'unit_name' => ['nullable', 'string', 'max:100'],
            'employment_type' => ['sometimes', 'string', 'in:'.implode(',', EmploymentType::values())],
            'join_date' => ['sometimes', 'date'],
            'end_date' => ['nullable', 'date'],
            'work_days_per_week' => ['nullable', 'integer', 'in:5,6'],
            'bank_name' => ['nullable', 'string', 'max:80'],
            'bank_account_number' => ['nullable', 'string', 'max:50'],
            'bank_account_holder' => ['nullable', 'string', 'max:150'],
            'npwp' => ['nullable', 'string', 'max:30'],
            'ptkp_status' => ['nullable', 'string', 'max:20'],
            'user_id' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $existing = StaffProfile::where('organization_id', $tenantId)->findOrFail($staffId);
            $staff = $this->staffProfileService->upsert($tenantId, $validated, $request->user(), $existing);

            return response()->json(['message' => 'Data staff berhasil diperbarui.', 'data' => $staff]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function componentsIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan untuk melihat komponen honor.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $list = $this->componentService->list($tenantId, [
                'component_type' => $request->query('component_type'),
                'is_active' => $request->query('is_active'),
            ])->get();

            return response()->json(['data' => $list]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function componentsStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_master diperlukan untuk mengelola komponen honor.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:150'],
            'component_type' => ['required', 'string', 'in:'.implode(',', HonorComponentType::values())],
            'deduction_category' => ['nullable', 'string', 'in:'.implode(',', DeductionCategory::values())],
            'calculation_mode' => ['required', 'string', 'in:'.implode(',', HonorCalculationMode::values())],
            'default_amount' => ['nullable', 'numeric', 'min:0'],
            'expense_account_id' => ['nullable', 'integer'],
            'is_taxable' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $comp = $this->componentService->upsert((int) TenantContext::getTenantId(), $validated, $request->user());

            return response()->json(['message' => 'Komponen honor berhasil disimpan.', 'data' => $comp], 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function componentsUpdate(Request $request, int $componentId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_master diperlukan untuk mengubah komponen honor.');
        }

        $validated = $request->validate([
            'code' => ['sometimes', 'string', 'max:40'],
            'name' => ['sometimes', 'string', 'max:150'],
            'component_type' => ['sometimes', 'string', 'in:'.implode(',', HonorComponentType::values())],
            'deduction_category' => ['nullable', 'string', 'in:'.implode(',', DeductionCategory::values())],
            'calculation_mode' => ['sometimes', 'string', 'in:'.implode(',', HonorCalculationMode::values())],
            'default_amount' => ['nullable', 'numeric', 'min:0'],
            'expense_account_id' => ['nullable', 'integer'],
            'is_taxable' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $existing = HonorComponent::where('organization_id', $tenantId)->findOrFail($componentId);
            $comp = $this->componentService->upsert($tenantId, $validated, $request->user(), $existing);

            return response()->json(['message' => 'Komponen honor berhasil diperbarui.', 'data' => $comp]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function schemesIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_master', 'payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan untuk melihat skema honor.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $schemes = $this->schemeService->listSchemes($tenantId, [
                'status' => $request->query('status'),
            ])->get();

            return response()->json(['data' => $schemes]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function schemesStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_master diperlukan untuk membuat skema honor.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date'],
            'submit' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.honor_component_id' => ['required', 'integer'],
            'items.*.amount' => ['required', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $scheme = $this->schemeService->saveSchemeDraft((int) TenantContext::getTenantId(), $validated, $request->user());

            return response()->json(['message' => 'Skema honor berhasil disimpan.', 'data' => $scheme], 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function schemesSubmit(Request $request, int $schemeId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_master diperlukan untuk mengajukan skema.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $scheme = HonorScheme::where('organization_id', $tenantId)->findOrFail($schemeId);
            $updated = $this->schemeService->submitScheme($scheme, $request->user());

            return response()->json(['message' => 'Skema honor diajukan untuk persetujuan.', 'data' => $updated]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function schemesApprove(Request $request, int $schemeId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan untuk mengesahkan skema honor.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $scheme = HonorScheme::where('organization_id', $tenantId)->findOrFail($schemeId);
            $approved = $this->schemeService->approveScheme($scheme, $request->user());

            return response()->json(['message' => 'Skema honor berhasil disahkan.', 'data' => $approved]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function schemesReject(Request $request, int $schemeId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan untuk menolak skema honor.');
        }

        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $scheme = HonorScheme::where('organization_id', $tenantId)->findOrFail($schemeId);
            $rejected = $this->schemeService->rejectScheme($scheme, $request->user(), $validated['reason']);

            return response()->json(['message' => 'Skema honor dikembalikan ke draf.', 'data' => $rejected]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function assignmentsIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_master', 'payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan untuk melihat penetapan honor.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $rows = StaffHonorAssignment::withoutGlobalScopes()
                ->with(['staffProfile:id,employee_code,full_name,position_title', 'scheme:id,code,name', 'creator:id,name', 'approver:id,name'])
                ->where('organization_id', $tenantId)
                ->when($request->query('staff_profile_id'), fn ($q, $sid) => $q->where('staff_profile_id', (int) $sid))
                ->when($request->query('status'), fn ($q, $st) => $q->where('status', (string) $st))
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->get();

            return response()->json(['data' => $rows]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function assignmentsStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_master diperlukan untuk menetapkan skema staff.');
        }

        $validated = $request->validate([
            'staff_profile_id' => ['required', 'integer'],
            'honor_scheme_id' => ['required', 'integer'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date'],
            'custom_overrides' => ['nullable', 'array'],
            'custom_overrides.*' => ['numeric', 'min:0'],
            'submit' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $assignment = $this->schemeService->createAssignmentDraft((int) TenantContext::getTenantId(), $validated, $request->user());

            return response()->json(['message' => 'Penetapan skema honor staff berhasil dibuat.', 'data' => $assignment], 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function assignmentsApprove(Request $request, int $assignmentId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan untuk mengesahkan penetapan skema.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $assignment = StaffHonorAssignment::where('organization_id', $tenantId)->findOrFail($assignmentId);
            $approved = $this->schemeService->approveAssignment($assignment, $request->user());

            return response()->json(['message' => 'Penetapan honor staff berhasil disahkan.', 'data' => $approved]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }
}
