<?php

namespace App\Http\Controllers\Api;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\AgingBucket;
use App\Domain\Receivable\Services\ReceivableAgingService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReceivableAgingController extends Controller
{
    public function __construct(
        protected ReceivableAgingService $agingService,
        protected SubledgerGlReconciliationService $reconciliationService
    ) {}

    /**
     * GET /api/v1/reports/receivable-aging
     * Returns AR Aging summary and dimensional breakdowns as of a reference date.
     */
    public function summary(Request $request): JsonResponse
    {
        if (! $this->canViewAging($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat laporan aging piutang.'], 403);
        }

        $validated = $request->validate([
            'as_of_date' => 'nullable|date_format:Y-m-d',
            'counterparty_id' => 'nullable|integer',
            'billing_type_id' => 'nullable|integer',
            'billing_period' => 'nullable|string|max:20',
            'due_date_from' => 'nullable|date_format:Y-m-d',
            'due_date_to' => 'nullable|date_format:Y-m-d',
        ]);

        $tenantId = TenantContext::getTenantId();

        try {
            $report = $this->agingService->getAgingSummary(
                organizationId: $tenantId,
                asOfDate: $validated['as_of_date'] ?? null,
                filters: $validated
            );

            return response()->json(['data' => $report]);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * GET /api/v1/reports/receivable-aging/detail
     * Returns line-by-line invoice aging details as of a reference date.
     */
    public function detail(Request $request): JsonResponse
    {
        if (! $this->canViewAging($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat rincian aging piutang.'], 403);
        }

        $validated = $request->validate([
            'as_of_date' => 'nullable|date_format:Y-m-d',
            'counterparty_id' => 'nullable|integer',
            'billing_type_id' => 'nullable|integer',
            'billing_period' => 'nullable|string|max:20',
            'due_date_from' => 'nullable|date_format:Y-m-d',
            'due_date_to' => 'nullable|date_format:Y-m-d',
            'aging_bucket' => 'nullable|string|in:'.implode(',', AgingBucket::values()),
        ]);

        $tenantId = TenantContext::getTenantId();

        try {
            $report = $this->agingService->getAgingDetail(
                organizationId: $tenantId,
                asOfDate: $validated['as_of_date'] ?? null,
                filters: $validated
            );

            return response()->json(['data' => $report]);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * GET /api/v1/counterparties/{counterpartyId}/receivable-balance
     * Returns tenant-scoped receivable aging + credit balance summary for a specific school/counterparty.
     */
    public function counterpartyBalance(Request $request, int $counterpartyId): JsonResponse
    {
        if (! $this->canViewAging($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat posisi piutang lembaga.'], 403);
        }

        $validated = $request->validate([
            'as_of_date' => 'nullable|date_format:Y-m-d',
        ]);

        $tenantId = TenantContext::getTenantId();

        $counterparty = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->find($counterpartyId);

        if (! $counterparty) {
            return response()->json(['message' => "Lembaga / Counterparty #{$counterpartyId} tidak ditemukan pada organisasi aktif."], 404);
        }

        $balance = $this->agingService->getCounterpartyReceivableBalance(
            organizationId: $tenantId,
            counterpartyId: $counterpartyId,
            asOfDate: $validated['as_of_date'] ?? null
        );

        return response()->json(['data' => $balance]);
    }

    /**
     * GET /api/v1/reports/subledger-reconciliation
     * Reconciles Receivable Subledger & Credit Balances against GL Accounts 1210 and 2200.
     */
    public function subledgerReconciliation(Request $request): JsonResponse
    {
        if (! $this->canViewReconciliation($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat laporan rekonsiliasi subledger ke GL.'], 403);
        }

        $validated = $request->validate([
            'as_of_date' => 'nullable|date_format:Y-m-d',
        ]);

        $tenantId = TenantContext::getTenantId();

        $report = $this->reconciliationService->reconcile(
            organizationId: $tenantId,
            asOfDate: $validated['as_of_date'] ?? null,
            actor: $request->user()
        );

        return response()->json(['data' => $report]);
    }

    private function canViewAging(User $user): bool
    {
        return $this->hasAnyPermission($user, ['receivable.view', 'report.view', 'audit.view']);
    }

    private function canViewReconciliation(User $user): bool
    {
        return $this->hasAnyPermission($user, ['audit.view', 'report.view', 'reconciliation.view']);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function hasAnyPermission(User $user, array $permissions): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach ($permissions as $permission) {
            try {
                if ($user->hasPermissionTo($permission) || $user->can($permission)) {
                    return true;
                }
            } catch (\Throwable) {
                // Continue
            }
        }

        return false;
    }
}
