<?php

namespace App\Http\Controllers\Api;

use App\Domain\Fund\Models\FundReturn;
use App\Domain\Fund\Services\FundReturnService;
use App\Domain\Organization\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FundReturnController extends Controller
{
    public function __construct(
        protected FundReturnService $returnService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar pengembalian dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $query = FundReturn::where('organization_id', $tenantId)
            ->with(['fund:id,code,name', 'allocation:id,allocation_number,status', 'realization:id,realization_number,amount,returned_amount,status', 'bankAccount:id,bank_name,account_number,account_name', 'counterparty:id,code,name', 'postedJournalEntry:id,entry_number,entry_date,status']);

        if ($request->filled('fund_id')) {
            $query->where('fund_id', (int) $request->query('fund_id'));
        }

        if ($request->filled('fund_realization_id')) {
            $query->where('fund_realization_id', (int) $request->query('fund_realization_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        return response()->json(['data' => $query->orderByDesc('id')->get()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat detail pengembalian dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fundReturn = FundReturn::where('organization_id', $tenantId)
            ->with(['fund.account', 'allocation', 'realization', 'bankAccount', 'counterparty', 'postedJournalEntry.lines', 'reversalJournalEntry.lines'])
            ->findOrFail($id);

        return response()->json(['data' => $fundReturn]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canReturn($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuat draf pengembalian dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'fund_realization_id' => ['required', 'integer'],
            'return_date' => ['required', 'date_format:Y-m-d'],
            'bank_account_id' => ['required', 'integer'],
            'counterparty_id' => ['nullable', 'integer'],
            'business_transaction_id' => ['nullable', 'integer'],
            'amount' => ['required', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'reference_document' => ['nullable', 'string', 'max:150'],
        ]);

        $validated['organization_id'] = $tenantId;

        $fundReturn = $this->returnService->createDraft(
            $validated,
            $request->user(),
            $request->header('Idempotency-Key')
        );

        return response()->json([
            'message' => 'Draf pengembalian sisa dana berhasil dibuat.',
            'data' => $fundReturn,
        ], 201);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        if (! $this->canReturn($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mengajukan pengembalian dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fundReturn = FundReturn::where('organization_id', $tenantId)->findOrFail($id);

        $submitted = $this->returnService->submit($fundReturn->id, $request->user());

        return response()->json([
            'message' => 'Pengembalian dana berhasil diajukan untuk persetujuan.',
            'data' => $submitted,
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menyetujui dan memposting pengembalian dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fundReturn = FundReturn::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'posting_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $approved = $this->returnService->approveAndPost(
            $fundReturn->id,
            $request->user(),
            $validated['posting_date'] ?? null
        );

        return response()->json([
            'message' => 'Pengembalian dana berhasil disetujui dan diposting ke General Ledger.',
            'data' => $approved,
        ]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menolak pengembalian dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fundReturn = FundReturn::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $rejected = $this->returnService->reject($fundReturn->id, $request->user(), $validated['reason']);

        return response()->json([
            'message' => 'Pengembalian dana ditolak.',
            'data' => $rejected,
        ]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        if (! $this->canReturn($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membatalkan draf pengembalian dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fundReturn = FundReturn::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $cancelled = $this->returnService->cancel($fundReturn->id, $request->user(), $validated['reason'] ?? null);

        return response()->json([
            'message' => 'Draf pengembalian dana berhasil dibatalkan.',
            'data' => $cancelled,
        ]);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        if (! $this->canReverse($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melakukan reversal pengembalian dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $fundReturn = FundReturn::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'reversal_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $reversed = $this->returnService->reverse(
            $fundReturn->id,
            $request->user(),
            $validated['reason'],
            $validated['reversal_date'] ?? null
        );

        return response()->json([
            'message' => 'Pengembalian dana berhasil direverse di General Ledger dan Subledger.',
            'data' => $reversed,
        ]);
    }

    private function canView(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.view', 'report.view', 'audit.view']);
    }

    private function canReturn(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.return']);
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
