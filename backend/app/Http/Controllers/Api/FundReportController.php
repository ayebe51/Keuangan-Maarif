<?php

namespace App\Http\Controllers\Api;

use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Fund\Services\FundPositionService;
use App\Domain\Organization\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FundReportController extends Controller
{
    public function __construct(
        protected FundGlReconciliationService $reconciliationService,
        protected FundPositionService $positionService
    ) {}

    /**
     * Read-only Fund Subledger-to-GL (21xx) reconciliation endpoint (P9.7).
     */
    public function glReconciliation(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json([
                'message' => 'Akses ditolak: Anda tidak memiliki izin melihat laporan rekonsiliasi Fund Subledger.',
            ], 403);
        }

        $validated = $request->validate([
            'as_of_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $tenantId = (int) TenantContext::getTenantId();
        $report = $this->reconciliationService->reconcile(
            organizationId: $tenantId,
            asOfDate: $validated['as_of_date'] ?? null,
            actor: $request->user()
        );

        return response()->json($report);
    }

    /**
     * Dimensional Fund × BankAccount × Program position report (Rincian Kas Riil readiness — P9.7).
     */
    public function position(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json([
                'message' => 'Akses ditolak: Anda tidak memiliki izin melihat laporan posisi dana.',
            ], 403);
        }

        $validated = $request->validate([
            'as_of_date' => ['nullable', 'date_format:Y-m-d'],
            'fund_id' => ['nullable', 'integer'],
            'bank_account_id' => ['nullable', 'integer'],
            'program_id' => ['nullable', 'integer'],
            'fund_type' => ['nullable', 'string', 'in:restricted,unrestricted,temporarily_restricted'],
        ]);

        $tenantId = (int) TenantContext::getTenantId();
        $position = $this->positionService->getPosition($tenantId, $validated);

        return response()->json($position);
    }

    private function canView(?User $user): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach (['fund.view', 'report.view', 'audit.view'] as $permission) {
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
