<?php

namespace App\Http\Controllers\Api;

use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\FundBankMatchingService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Organization\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FundRealizationController extends Controller
{
    public function __construct(
        protected FundRealizationService $realizationService,
        protected FundBankMatchingService $bankMatchingService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar realisasi pencairan dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $query = FundRealization::where('organization_id', $tenantId)
            ->with(['fund:id,code,name', 'allocation:id,allocation_number,status', 'commitment:id,commitment_number,status', 'entitlement:id,recipient_code,settlement_gate_status,entitled_amount,disbursed_amount,is_supplier_advance_eligible', 'bankAccount:id,bank_name,account_number,account_name', 'counterparty:id,code,name', 'postedJournalEntry:id,entry_number,entry_date,status']);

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
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat detail pencairan dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $realization = FundRealization::where('organization_id', $tenantId)
            ->with(['fund.account', 'allocation', 'commitment', 'entitlement', 'bankAccount', 'counterparty', 'postedJournalEntry.lines', 'reversalJournalEntry.lines'])
            ->findOrFail($id);

        return response()->json(['data' => $realization]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canRealize($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membuat draf pencairan dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'fund_allocation_id' => ['required', 'integer'],
            'fund_commitment_id' => ['nullable', 'integer'],
            'allocation_entitlement_id' => ['nullable', 'integer'],
            'gate_override_reason' => ['nullable', 'string', 'min:15', 'max:300'],
            'from_committed' => ['nullable', 'boolean'],
            'realization_date' => ['required', 'date_format:Y-m-d'],
            'bank_account_id' => ['required', 'integer'],
            'counterparty_id' => ['nullable', 'integer'],
            'business_transaction_id' => ['nullable', 'integer'],
            'amount' => ['required', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'reference_document' => ['nullable', 'string', 'max:150'],
            'description' => ['required', 'string', 'min:3', 'max:300'],
        ]);

        $validated['organization_id'] = $tenantId;

        $realization = $this->realizationService->createDraft(
            $validated,
            $request->user(),
            $request->header('Idempotency-Key')
        );

        return response()->json([
            'message' => 'Draf realisasi pencairan dana berhasil dibuat.',
            'data' => $realization,
        ], 201);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        if (! $this->canRealize($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mengajukan pencairan dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $realization = FundRealization::where('organization_id', $tenantId)->findOrFail($id);

        $submitted = $this->realizationService->submit($realization->id, $request->user());

        return response()->json([
            'message' => 'Pencairan dana berhasil diajukan untuk persetujuan.',
            'data' => $submitted,
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menyetujui dan memposting pencairan dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $realization = FundRealization::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'posting_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $approved = $this->realizationService->approveAndPost(
            $realization->id,
            $request->user(),
            $validated['posting_date'] ?? null
        );

        return response()->json([
            'message' => 'Pencairan dana berhasil disetujui dan diposting ke General Ledger.',
            'data' => $approved,
        ]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menolak pencairan dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $realization = FundRealization::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $rejected = $this->realizationService->reject($realization->id, $request->user(), $validated['reason']);

        return response()->json([
            'message' => 'Pencairan dana ditolak.',
            'data' => $rejected,
        ]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        if (! $this->canRealize($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membatalkan draf pencairan dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $realization = FundRealization::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $cancelled = $this->realizationService->cancel($realization->id, $request->user(), $validated['reason'] ?? null);

        return response()->json([
            'message' => 'Draf pencairan dana berhasil dibatalkan.',
            'data' => $cancelled,
        ]);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        if (! $this->canReverse($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melakukan reversal pencairan dana.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $realization = FundRealization::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'reversal_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $reversed = $this->realizationService->reverse(
            $realization->id,
            $request->user(),
            $validated['reason'],
            $validated['reversal_date'] ?? null
        );

        return response()->json([
            'message' => 'Pencairan dana berhasil direverse di General Ledger dan Subledger.',
            'data' => $reversed,
        ]);
    }

    /**
     * Deterministic Bank OUT matching (and optional guarded auto-post) for ALLOCATION_DISBURSEMENT (P9.6).
     */
    public function matchBank(Request $request): JsonResponse
    {
        if (! $this->canMatchBank($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menjalankan pencocokan bank OUT untuk alokasi dana.'], 403);
        }

        $tenantId = (int) TenantContext::getTenantId();

        $validated = $request->validate([
            'business_transaction_id' => ['nullable', 'integer'],
            'business_transaction_ids' => ['nullable', 'array'],
            'business_transaction_ids.*' => ['integer'],
            'execute_auto_post' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $executeAutoPost = (bool) ($validated['execute_auto_post'] ?? false);

        if (! empty($validated['business_transaction_id'])) {
            $result = $this->bankMatchingService->matchAndAutoPost(
                transaction: (int) $validated['business_transaction_id'],
                executeAutoPost: $executeAutoPost,
                actor: $request->user()
            );

            return response()->json([
                'message' => 'Evaluasi pencocokan bank OUT dana selesai.',
                'data' => $result,
            ]);
        }

        $ids = array_map('intval', $validated['business_transaction_ids'] ?? []);
        $limit = (int) ($validated['limit'] ?? 50);

        $summary = $this->bankMatchingService->matchBatch(
            organizationId: $tenantId,
            businessTransactionIds: $ids,
            executeAutoPost: $executeAutoPost,
            limit: $limit,
            actor: $request->user()
        );

        return response()->json([
            'message' => 'Evaluasi batch pencocokan bank OUT dana selesai.',
            'data' => $summary,
        ]);
    }

    private function canView(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.view', 'report.view', 'audit.view']);
    }

    private function canRealize(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.realize']);
    }

    private function canApprove(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.approve', 'journal.approve']);
    }

    private function canReverse(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.reverse', 'journal.reverse']);
    }

    private function canMatchBank(?User $user): bool
    {
        return $this->hasAnyPermission($user, ['fund.realize', 'fund.approve', 'reconciliation.manage']);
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
