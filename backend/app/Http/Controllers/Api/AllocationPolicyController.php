<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\AllocationEntitlement;
use App\Domain\Fund\Models\AllocationPolicy;
use App\Domain\Fund\Models\AllocationPolicyRule;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\AllocationCalculationService;
use App\Domain\Fund\Services\AllocationPolicyService;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Models\Receivable;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AllocationPolicyController extends Controller
{
    public function __construct(
        protected AllocationPolicyService $policyService,
        protected AllocationCalculationService $calculationService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar kebijakan alokasi.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $query = AllocationPolicy::where('organization_id', $tenantId)
            ->with([
                'rules' => fn ($q) => $q->orderBy('layer_level')->orderBy('sort_order')->with(['targetFund:id,code,name', 'targetAccount:id,code,name']),
                'creator:id,name',
                'approver:id,name',
            ]);

        if ($request->filled('academic_year')) {
            $query->where('academic_year', $request->query('academic_year'));
        }

        if ($request->filled('source_type')) {
            $query->where('source_type', strtoupper((string) $request->query('source_type')));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        return response()->json(['data' => $query->orderByDesc('effective_from')->orderByDesc('id')->get()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat detail kebijakan alokasi.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $policy = AllocationPolicy::where('organization_id', $tenantId)
            ->with([
                'rules' => fn ($q) => $q->orderBy('layer_level')->orderBy('sort_order')->with(['targetFund:id,code,name', 'targetAccount:id,code,name']),
                'creator:id,name',
                'approver:id,name',
            ])
            ->findOrFail($id);

        return response()->json(['data' => $policy]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManage($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuat kebijakan alokasi dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'policy_code' => ['required', 'string', 'min:2', 'max:50'],
            'name' => ['required', 'string', 'min:3', 'max:160'],
            'academic_year' => ['required', 'string', 'min:4', 'max:20'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'source_type' => ['required', 'string', 'max:40'],
            'allocation_model' => ['required', 'string', 'max:40'],
            'calculation_basis' => ['nullable', 'string', 'max:40'],
            'requires_full_settlement' => ['nullable', 'boolean'],
            'allow_supplier_advance' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'rules' => ['required', 'array', 'min:1'],
            'rules.*.layer_level' => ['nullable', 'integer', 'min:1', 'max:10'],
            'rules.*.grade_band' => ['nullable', 'string', 'max:20'],
            'rules.*.recipient_code' => ['required', 'string', 'min:2', 'max:40'],
            'rules.*.recipient_name' => ['required', 'string', 'min:2', 'max:120'],
            'rules.*.is_supplier_advance_eligible' => ['nullable', 'boolean'],
            'rules.*.rate_mode' => ['required', Rule::in([AllocationPolicyRule::RATE_FIXED_PER_UNIT, AllocationPolicyRule::RATE_PERCENTAGE])],
            'rules.*.rate_value' => ['required', 'string', 'regex:/^\d+(\.\d{1,4})?$/'],
            'rules.*.target_fund_id' => ['nullable', 'integer'],
            'rules.*.target_account_id' => ['required', 'integer'],
            'rules.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $validated['organization_id'] = $tenantId;
        $policy = $this->policyService->createDraft($validated, $request->user());

        return response()->json([
            'message' => 'Draf kebijakan alokasi berhasil dibuat.',
            'data' => $policy,
        ], 201);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        if (! $this->canManage($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mengajukan kebijakan alokasi.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $policy = AllocationPolicy::where('organization_id', $tenantId)->findOrFail($id);
        $submitted = $this->policyService->submit($policy->id, $request->user());

        return response()->json([
            'message' => 'Kebijakan alokasi berhasil diajukan untuk persetujuan.',
            'data' => $submitted,
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menyetujui kebijakan alokasi.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $policy = AllocationPolicy::where('organization_id', $tenantId)->findOrFail($id);
        $approved = $this->policyService->approve($policy->id, $request->user());

        return response()->json([
            'message' => 'Kebijakan alokasi disetujui dan siap digunakan untuk kalkulasi hak.',
            'data' => $approved,
        ]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menolak kebijakan alokasi.'], 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $tenantId = TenantContext::getTenantId();
        $policy = AllocationPolicy::where('organization_id', $tenantId)->findOrFail($id);
        $rejected = $this->policyService->reject($policy->id, $request->user(), $validated['reason']);

        return response()->json([
            'message' => 'Kebijakan alokasi ditolak.',
            'data' => $rejected,
        ]);
    }

    public function previewCalculation(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mensimulasikan kebijakan alokasi.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $policy = AllocationPolicy::where('organization_id', $tenantId)->with('rules')->findOrFail($id);

        $validated = $request->validate([
            'units_count' => ['nullable', 'integer', 'min:0'],
            'grade_band' => ['nullable', 'string', 'max:20'],
            'gross_revenue' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'cost_of_goods' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'direct_costs' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'pool_amount' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'layer_level' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $preview = $this->calculationService->calculate($policy, $validated);

        return response()->json(['data' => $preview]);
    }

    public function accrueEntitlements(Request $request, int $id): JsonResponse
    {
        if (! $this->canManage($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mencatat hak alokasi penerima.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $policy = AllocationPolicy::where('organization_id', $tenantId)->with('rules')->findOrFail($id);

        $validated = $request->validate([
            'fund_allocation_id' => ['required', 'integer'],
            'receivable_id' => ['nullable', 'integer'],
            'counterparty_id' => ['nullable', 'integer'],
            'batch_key' => ['required', 'string', 'min:2', 'max:80'],
            'units_count' => ['nullable', 'integer', 'min:0'],
            'grade_band' => ['nullable', 'string', 'max:20'],
            'gross_revenue' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'cost_of_goods' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'direct_costs' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'pool_amount' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'layer_level' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        // Strict tenant ownership validation on linked records
        FundAllocation::where('organization_id', $tenantId)->findOrFail((int) $validated['fund_allocation_id']);
        if (! empty($validated['receivable_id'])) {
            Receivable::where('organization_id', $tenantId)->findOrFail((int) $validated['receivable_id']);
        }
        if (! empty($validated['counterparty_id'])) {
            Counterparty::where('organization_id', $tenantId)->findOrFail((int) $validated['counterparty_id']);
        }

        $entitlements = $this->calculationService->accrueEntitlements(
            policy: $policy,
            input: $validated,
            receivableId: isset($validated['receivable_id']) ? (int) $validated['receivable_id'] : null,
            fundAllocationId: (int) $validated['fund_allocation_id'],
            counterpartyId: isset($validated['counterparty_id']) ? (int) $validated['counterparty_id'] : null,
            batchKey: trim((string) $validated['batch_key'])
        );

        return response()->json([
            'message' => 'Hak alokasi penerima berhasil dihitung dan dicatat.',
            'data' => $entitlements,
        ], 201);
    }

    public function entitlementsIndex(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar hak alokasi.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $query = AllocationEntitlement::where('organization_id', $tenantId)
            ->with([
                'policy:id,policy_code,name,academic_year,allocation_model,requires_full_settlement,allow_supplier_advance',
                'receivable:id,receivable_number,status,outstanding_amount',
                'fundAllocation:id,allocation_number,fund_id,status',
                'fundAllocation.fund:id,code,name',
                'counterparty:id,code,name',
            ]);

        if ($request->filled('settlement_gate_status')) {
            $query->where('settlement_gate_status', strtoupper((string) $request->query('settlement_gate_status')));
        }

        if ($request->filled('allocation_policy_id')) {
            $query->where('allocation_policy_id', (int) $request->query('allocation_policy_id'));
        }

        if ($request->filled('fund_allocation_id')) {
            $query->where('fund_allocation_id', (int) $request->query('fund_allocation_id'));
        }

        return response()->json(['data' => $query->orderByDesc('id')->get()]);
    }

    private function canView(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.view', 'fund.allocate', 'fund.realize', 'fund.approve', 'report.view', 'audit.view']);
    }

    private function canManage(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.allocate', 'fund.manage']);
    }

    private function canApprove(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.approve']);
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
}
