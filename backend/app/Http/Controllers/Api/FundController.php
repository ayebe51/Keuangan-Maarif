<?php

namespace App\Http\Controllers\Api;

use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundService;
use App\Domain\Fund\Services\FundSubledgerService;
use App\Domain\Organization\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FundController extends Controller
{
    public function __construct(
        protected FundService $fundService,
        protected FundSubledgerService $subledgerService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar dana (fund).'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $query = Fund::where('organization_id', $tenantId)->with(['account', 'program', 'allocations']);

        if ($request->has('fund_type')) {
            $query->where('fund_type', $request->query('fund_type'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->has('program_id')) {
            $query->where('program_id', (int) $request->query('program_id'));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $funds = $query->orderBy('code')->get();

        return response()->json(['data' => $funds]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat detail dana (fund).'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fund = Fund::where('organization_id', $tenantId)
            ->with(['account', 'program', 'allocations.fiscalPeriod'])
            ->findOrFail($id);

        $summary = $this->fundService->getSummary($fund);

        return response()->json([
            'data' => $fund,
            'summary' => $summary,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManage($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuat master dana (fund).'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:200'],
            'fund_type' => ['nullable', 'string', 'in:'.implode(',', Fund::ALL_TYPES)],
            'account_id' => ['required', 'integer'],
            'program_id' => ['nullable', 'integer'],
            'academic_year' => ['nullable', 'string', 'max:20'],
            'legacy_code' => ['nullable', 'string', 'max:20'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'budget_amount' => ['nullable', 'numeric', 'min:0'],
            'allow_deficit' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', 'string', 'in:'.implode(',', Fund::ALL_STATUSES)],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['organization_id'] = $tenantId;

        $fund = $this->fundService->createFund($validated, $request->user());

        return response()->json([
            'message' => 'Master dana (fund) berhasil dibuat.',
            'data' => $fund->load(['account', 'program']),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if (! $this->canManage($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mengubah master dana (fund).'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fund = Fund::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:30'],
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'fund_type' => ['nullable', 'string', 'in:'.implode(',', Fund::ALL_TYPES)],
            'account_id' => ['sometimes', 'required', 'integer'],
            'program_id' => ['nullable', 'integer'],
            'academic_year' => ['nullable', 'string', 'max:20'],
            'legacy_code' => ['nullable', 'string', 'max:20'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'budget_amount' => ['nullable', 'numeric', 'min:0'],
            'allow_deficit' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', 'string', 'in:'.implode(',', Fund::ALL_STATUSES)],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $updated = $this->fundService->updateFund($fund, $validated, $request->user());

        return response()->json([
            'message' => 'Data dana berhasil diperbarui.',
            'data' => $updated->load(['account', 'program']),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        if (! $this->canManage($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menghapus master dana (fund).'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fund = Fund::where('organization_id', $tenantId)->findOrFail($id);

        $this->fundService->deleteFund($fund, $request->user());

        return response()->json([
            'message' => 'Dana berhasil dihapus.',
        ]);
    }

    public function close(Request $request, int $id): JsonResponse
    {
        if (! $this->canManage($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menutup master dana (fund).'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fund = Fund::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $closed = $this->fundService->closeFund($fund, $request->user(), $validated['reason'] ?? null);

        return response()->json([
            'message' => 'Master dana (fund) berhasil ditutup secara resmi.',
            'data' => $closed->load(['account', 'program']),
        ]);
    }

    public function allocate(Request $request, int $id): JsonResponse
    {
        if (! $this->canAllocate($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuat alokasi dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fund = Fund::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'fiscal_period_id' => ['required', 'integer', 'exists:fiscal_periods,id'],
            'allocated_amount' => ['required', 'numeric', 'min:0.01'],
            'description' => ['nullable', 'string'],
        ]);

        $validated['organization_id'] = $tenantId;
        $validated['fund_id'] = $fund->id;

        $allocation = $this->fundService->createAllocation($validated, $request->user());

        return response()->json([
            'message' => 'Alokasi dana berhasil dibuat.',
            'data' => $allocation->load('fiscalPeriod'),
        ], 201);
    }

    public function commit(Request $request, int $allocationId): JsonResponse
    {
        if (! $this->canAllocate($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mencatat komitmen dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $allocation = FundAllocation::where('organization_id', $tenantId)->findOrFail($allocationId);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
        ]);

        $updated = $this->fundService->commit(
            $allocation,
            $validated['amount'],
            $request->user()
        );

        return response()->json([
            'message' => 'Komitmen dana berhasil dicatat.',
            'data' => $updated,
        ]);
    }

    public function disburse(Request $request, int $allocationId): JsonResponse
    {
        if (! $this->canRealize($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mencatat pencairan dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $allocation = FundAllocation::where('organization_id', $tenantId)->findOrFail($allocationId);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'from_committed' => ['nullable', 'boolean'],
        ]);

        $fromCommitted = filter_var($request->input('from_committed', false), FILTER_VALIDATE_BOOLEAN);

        $updated = $this->fundService->disburse(
            $allocation,
            $validated['amount'],
            $fromCommitted,
            $request->user()
        );

        return response()->json([
            'message' => 'Realisasi pencairan dana berhasil dicatat.',
            'data' => $updated,
        ]);
    }

    public function returnFunds(Request $request, int $allocationId): JsonResponse
    {
        if (! $this->canReturn($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mencatat pengembalian dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $allocation = FundAllocation::where('organization_id', $tenantId)->findOrFail($allocationId);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
        ]);

        $updated = $this->fundService->returnFunds(
            $allocation,
            $validated['amount'],
            $request->user()
        );

        return response()->json([
            'message' => 'Pengembalian sisa dana berhasil dicatat.',
            'data' => $updated,
        ]);
    }

    public function summary(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat ringkasan dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fund = Fund::where('organization_id', $tenantId)->findOrFail($id);

        $summary = $this->fundService->getSummary($fund);

        return response()->json(['data' => $summary]);
    }

    public function ledger(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat buku pembantu dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fund = Fund::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'as_of_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $entries = $this->subledgerService->getFundLedger(
            organizationId: $tenantId,
            fundId: $fund->id,
            fromDate: $validated['from_date'] ?? null,
            toDate: $validated['to_date'] ?? ($validated['as_of_date'] ?? null)
        );

        $balances = $this->subledgerService->reconstructFundBalances(
            organizationId: $tenantId,
            fundId: $fund->id,
            asOfDate: $validated['as_of_date'] ?? ($validated['to_date'] ?? null)
        );

        return response()->json([
            'data' => $entries,
            'balances' => $balances,
        ]);
    }

    private function canView(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.view', 'report.view', 'audit.view']);
    }

    private function canManage(?User $user): bool
    {
        if ($this->hasAnyPermission($user, ['fund.manage'])) {
            return true;
        }

        return $this->hasAllPermissions($user, ['master_data.manage', 'coa.manage']);
    }

    private function canAllocate(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.allocate']);
    }

    private function canRealize(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.realize']);
    }

    private function canReturn(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.return']);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function hasAnyPermission(?User $user, array $permissions): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach ($permissions as $permission) {
            try {
                if ($user->hasPermissionTo($permission, 'sanctum') || $user->hasPermissionTo($permission)) {
                    return true;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function hasAllPermissions(?User $user, array $permissions): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach ($permissions as $permission) {
            try {
                if (! ($user->hasPermissionTo($permission, 'sanctum') || $user->hasPermissionTo($permission))) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }
}
