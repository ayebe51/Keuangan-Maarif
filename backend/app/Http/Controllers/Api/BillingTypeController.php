<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\BillingTypeDTO;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Services\BillingTypeService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingTypeController extends Controller
{
    public function __construct(
        protected BillingTypeService $billingTypeService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();
        $query = BillingType::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->with(['targetAccount', 'receivableAccount', 'creator']);

        if ($request->has('category')) {
            $query->where('category', $request->query('category'));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $billingTypes = $query->orderBy('code')->get();

        return response()->json(['data' => $billingTypes]);
    }

    public function show(int $id): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();
        $billingType = BillingType::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->with(['targetAccount', 'receivableAccount', 'creator', 'updater'])
            ->findOrFail($id);

        return response()->json(['data' => $billingType]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', 'string', 'in:routine,tuition,mandatory_contribution,incidental'],
            'billing_cycle' => ['required', 'string', 'in:monthly,semester,annual,one_time'],
            'target_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'receivable_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'revenue_recognition_mode' => ['nullable', 'string', 'in:full_accrual,cash_basis_hybrid,deferred_revenue'],
            'description' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $dto = BillingTypeDTO::fromArray($validated, $tenantId, $request->user()->id);
        $billingType = $this->billingTypeService->create($dto, $request->user());

        return response()->json([
            'message' => 'Jenis tagihan berhasil dibuat.',
            'data' => $billingType,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();
        $billingType = BillingType::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:50'],
            'name' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'in:routine,tuition,mandatory_contribution,incidental'],
            'billing_cycle' => ['nullable', 'string', 'in:monthly,semester,annual,one_time'],
            'target_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'receivable_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'revenue_recognition_mode' => ['nullable', 'string', 'in:full_accrual,cash_basis_hybrid,deferred_revenue'],
            'description' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $updated = $this->billingTypeService->update($billingType, $validated, $request->user());

        return response()->json([
            'message' => 'Jenis tagihan berhasil diperbarui.',
            'data' => $updated,
        ]);
    }

    public function toggleActive(Request $request, int $id): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();
        $billingType = BillingType::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        $updated = $this->billingTypeService->toggleActive($billingType, $request->user());

        return response()->json([
            'message' => 'Status jenis tagihan berhasil diperbarui.',
            'data' => $updated,
        ]);
    }
}
