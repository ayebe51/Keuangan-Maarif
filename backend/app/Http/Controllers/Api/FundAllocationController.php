<?php

namespace App\Http\Controllers\Api;

use App\Domain\Fund\Enums\FundAllocationSourceType;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Organization\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FundAllocationController extends Controller
{
    public function __construct(
        protected FundAllocationService $allocationService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar alokasi dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $query = FundAllocation::where('organization_id', $tenantId)
            ->with(['fund.account', 'fiscalPeriod', 'sourceAccount', 'bankAccount', 'postedJournalEntry:id,entry_number,entry_date,status']);

        if ($request->filled('fund_id')) {
            $query->where('fund_id', (int) $request->query('fund_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('source_type')) {
            $query->where('source_type', $request->query('source_type'));
        }

        $allocations = $query->orderByDesc('id')->get();

        return response()->json(['data' => $allocations]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat detail alokasi dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $allocation = FundAllocation::where('organization_id', $tenantId)
            ->with([
                'fund.account',
                'fiscalPeriod',
                'sourceAccount',
                'bankAccount',
                'postedJournalEntry.lines',
                'reversalJournalEntry.lines',
                'ledgerEntries',
            ])
            ->findOrFail($id);

        return response()->json(['data' => $allocation]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canAllocate($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuat draf alokasi dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'fund_id' => ['required', 'integer'],
            'fiscal_period_id' => ['nullable', 'integer'],
            'allocation_date' => ['required', 'date_format:Y-m-d'],
            'source_type' => ['required', 'string', 'in:'.implode(',', FundAllocationSourceType::values())],
            'source_account_id' => ['nullable', 'integer'],
            'bank_account_id' => ['nullable', 'integer'],
            'business_transaction_id' => ['nullable', 'integer'],
            'allocated_amount' => ['required', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'reference_document' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:300'],
        ]);

        $validated['organization_id'] = $tenantId;
        $idempotencyKey = $request->header('Idempotency-Key');

        $allocation = $this->allocationService->createDraft($validated, $request->user(), $idempotencyKey);

        return response()->json([
            'message' => 'Draf alokasi dana berhasil dibuat.',
            'data' => $allocation,
        ], 201);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        if (! $this->canAllocate($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mengajukan alokasi dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $allocation = FundAllocation::where('organization_id', $tenantId)->findOrFail($id);

        $submitted = $this->allocationService->submit($allocation->id, $request->user());

        return response()->json([
            'message' => 'Alokasi dana berhasil diajukan untuk persetujuan.',
            'data' => $submitted,
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menyetujui dan memposting alokasi dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $allocation = FundAllocation::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'posting_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $approved = $this->allocationService->approveAndPost(
            $allocation->id,
            $request->user(),
            $validated['posting_date'] ?? null
        );

        return response()->json([
            'message' => 'Alokasi dana berhasil disetujui dan diposting ke General Ledger.',
            'data' => $approved,
        ]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menolak alokasi dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $allocation = FundAllocation::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $rejected = $this->allocationService->reject($allocation->id, $request->user(), $validated['reason']);

        return response()->json([
            'message' => 'Alokasi dana ditolak.',
            'data' => $rejected,
        ]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        if (! $this->canAllocate($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membatalkan draf alokasi dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $allocation = FundAllocation::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $cancelled = $this->allocationService->cancel($allocation->id, $request->user(), $validated['reason'] ?? null);

        return response()->json([
            'message' => 'Draf alokasi dana berhasil dibatalkan.',
            'data' => $cancelled,
        ]);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        if (! $this->canReverse($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melakukan reversal alokasi dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $allocation = FundAllocation::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'reversal_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $reversed = $this->allocationService->reverse(
            $allocation->id,
            $request->user(),
            $validated['reason'],
            $validated['reversal_date'] ?? null
        );

        return response()->json([
            'message' => 'Alokasi dana berhasil direverse di General Ledger dan Subledger.',
            'data' => $reversed,
        ]);
    }

    private function canView(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.view', 'report.view', 'audit.view']);
    }

    private function canAllocate(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.allocate']);
    }

    private function canApprove(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.approve', 'journal.approve']);
    }

    private function canReverse(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.reverse', 'journal.reverse']);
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
