<?php

namespace App\Http\Controllers\Api;

use App\Domain\Fund\Models\FundCommitment;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Organization\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FundCommitmentController extends Controller
{
    public function __construct(
        protected FundCommitmentService $commitmentService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar komitmen dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $query = FundCommitment::where('organization_id', $tenantId)
            ->with(['fund:id,code,name', 'allocation:id,allocation_number,allocated_amount,committed_amount,disbursed_amount,returned_amount,status', 'counterparty:id,code,name']);

        if ($request->filled('fund_id')) {
            $query->where('fund_id', (int) $request->query('fund_id'));
        }

        if ($request->filled('fund_allocation_id')) {
            $query->where('fund_allocation_id', (int) $request->query('fund_allocation_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        return response()->json(['data' => $query->orderByDesc('id')->get()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat detail komitmen dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $commitment = FundCommitment::where('organization_id', $tenantId)
            ->with(['fund', 'allocation', 'counterparty'])
            ->findOrFail($id);

        return response()->json(['data' => $commitment]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canAllocate($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuat draf komitmen dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'fund_allocation_id' => ['required', 'integer'],
            'commitment_date' => ['required', 'date_format:Y-m-d'],
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:commitment_date'],
            'counterparty_id' => ['nullable', 'integer'],
            'committed_amount' => ['required', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'reference_document' => ['nullable', 'string', 'max:150'],
            'description' => ['required', 'string', 'min:3', 'max:300'],
        ]);

        $validated['organization_id'] = $tenantId;

        $commitment = $this->commitmentService->createDraft(
            $validated,
            $request->user(),
            $request->header('Idempotency-Key')
        );

        return response()->json([
            'message' => 'Draf komitmen dana berhasil dibuat.',
            'data' => $commitment,
        ], 201);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menyetujui komitmen dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $commitment = FundCommitment::where('organization_id', $tenantId)->findOrFail($id);

        $approved = $this->commitmentService->approve($commitment->id, $request->user());

        return response()->json([
            'message' => 'Komitmen dana berhasil disetujui dan saldo tersedia telah dikunci.',
            'data' => $approved,
        ]);
    }

    public function release(Request $request, int $id): JsonResponse
    {
        if (! $this->canRelease($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melepas komitmen dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $commitment = FundCommitment::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'amount' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'release_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $released = $this->commitmentService->release(
            commitmentId: $commitment->id,
            actor: $request->user(),
            reason: $validated['reason'],
            releaseAmount: $validated['amount'] ?? null,
            releaseDate: $validated['release_date'] ?? null
        );

        return response()->json([
            'message' => 'Komitmen dana berhasil dilepas dan saldo tersedia telah dikembalikan.',
            'data' => $released,
        ]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        if (! $this->canAllocate($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membatalkan draf komitmen dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $commitment = FundCommitment::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $cancelled = $this->commitmentService->cancel($commitment->id, $request->user(), $validated['reason'] ?? null);

        return response()->json([
            'message' => 'Draf komitmen dana berhasil dibatalkan.',
            'data' => $cancelled,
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

    private function canRelease(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.approve', 'journal.approve', 'fund.allocate']);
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
