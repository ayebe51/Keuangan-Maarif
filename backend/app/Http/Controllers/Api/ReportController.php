<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Enums\ReportType;
use App\Domain\Report\Exceptions\InvalidReportFilterException;
use App\Domain\Report\Services\ActivityStatementReportService;
use App\Domain\Report\Services\BalanceSheetReportService;
use App\Domain\Report\Services\BankBookReportService;
use App\Domain\Report\Services\BankReconciliationSummaryService;
use App\Domain\Report\Services\CashFlowReportService;
use App\Domain\Report\Services\DashboardReportService;
use App\Domain\Report\Services\Export\ReportExportService;
use App\Domain\Report\Services\FundAllocationReportService;
use App\Domain\Report\Services\GeneralJournalReportService;
use App\Domain\Report\Services\GeneralLedgerReportService;
use App\Domain\Report\Services\RealCashBreakdownReportService;
use App\Domain\Report\Services\ReceivableSummaryReportService;
use App\Domain\Report\Services\ReportDrillDownService;
use App\Domain\Report\Services\TrialBalanceReportService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Unified Phase 11 Financial Reporting, Drill-Down & Export REST Controller.
 *
 * Enforces strict TenantContext isolation, active-user check, and fail-closed RBAC:
 * - report.view for all JSON reports & unified forensic drill-down
 * - report.export strictly for PDF / Excel (.xlsx) downloads (denied 403 for OPERATOR/RECONCILER/APPROVER)
 */
class ReportController extends Controller
{
    public function __construct(
        protected DashboardReportService $dashboardService,
        protected BankBookReportService $bankBookService,
        protected GeneralJournalReportService $generalJournalService,
        protected GeneralLedgerReportService $generalLedgerService,
        protected TrialBalanceReportService $trialBalanceService,
        protected ReceivableSummaryReportService $receivableSummaryService,
        protected FundAllocationReportService $fundAllocationService,
        protected BankReconciliationSummaryService $bankReconciliationService,
        protected BalanceSheetReportService $balanceSheetService,
        protected CashFlowReportService $cashFlowService,
        protected RealCashBreakdownReportService $realCashBreakdownService,
        protected ActivityStatementReportService $activityStatementService,
        protected ReportDrillDownService $drillDownService,
        protected ReportExportService $exportService
    ) {}

    public function dashboard(Request $request): JsonResponse|Response
    {
        return $this->handleReportRequest($request, ReportType::DASHBOARD, fn (ReportFilterDTO $filter, User $user) => $this->dashboardService->generate($filter, $user));
    }

    public function bankBook(Request $request): JsonResponse|Response
    {
        return $this->handleReportRequest($request, ReportType::BANK_BOOK, fn (ReportFilterDTO $filter, User $user) => $this->bankBookService->generate($filter, $user));
    }

    public function generalJournal(Request $request): JsonResponse|Response
    {
        return $this->handleReportRequest($request, ReportType::GENERAL_JOURNAL, fn (ReportFilterDTO $filter, User $user) => $this->generalJournalService->generate($filter, $user));
    }

    public function generalLedger(Request $request): JsonResponse|Response
    {
        return $this->handleReportRequest($request, ReportType::GENERAL_LEDGER, fn (ReportFilterDTO $filter, User $user) => $this->generalLedgerService->generate($filter, $user));
    }

    public function trialBalance(Request $request): JsonResponse|Response
    {
        return $this->handleReportRequest($request, ReportType::TRIAL_BALANCE, fn (ReportFilterDTO $filter, User $user) => $this->trialBalanceService->generate($filter, $user));
    }

    public function receivables(Request $request): JsonResponse|Response
    {
        $extra = $request->validate([
            'billing_type_id' => ['nullable', 'integer'],
            'billing_period' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'string', 'max:30'],
        ]);

        return $this->handleReportRequest(
            $request,
            ReportType::RECEIVABLES,
            fn (ReportFilterDTO $filter, User $user) => $this->receivableSummaryService->generateSummary($filter, $extra, $user),
            $extra
        );
    }

    public function fundAllocations(Request $request): JsonResponse|Response
    {
        $extra = $request->validate([
            'fund_type' => ['nullable', 'string', 'in:restricted,unrestricted,temporarily_restricted'],
        ]);

        return $this->handleReportRequest(
            $request,
            ReportType::FUND_ALLOCATIONS,
            fn (ReportFilterDTO $filter, User $user) => $this->fundAllocationService->generate($filter, $extra, $user),
            $extra
        );
    }

    public function bankReconciliations(Request $request): JsonResponse|Response
    {
        $extra = $request->validate([
            'reconciliation_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:draft,in_progress,pending_approval,completed,rejected,cancelled'],
        ]);

        return $this->handleReportRequest(
            $request,
            ReportType::BANK_RECONCILIATIONS,
            fn (ReportFilterDTO $filter, User $user) => $this->bankReconciliationService->generate($filter, $extra, $user),
            $extra
        );
    }

    public function balanceSheet(Request $request): JsonResponse|Response
    {
        return $this->handleReportRequest($request, ReportType::BALANCE_SHEET, fn (ReportFilterDTO $filter, User $user) => $this->balanceSheetService->generate($filter, $user));
    }

    public function cashFlow(Request $request): JsonResponse|Response
    {
        return $this->handleReportRequest($request, ReportType::CASH_FLOW, fn (ReportFilterDTO $filter, User $user) => $this->cashFlowService->generate($filter, $user));
    }

    public function realCashBreakdown(Request $request): JsonResponse|Response
    {
        return $this->handleReportRequest($request, ReportType::REAL_CASH_BREAKDOWN, fn (ReportFilterDTO $filter, User $user) => $this->realCashBreakdownService->generate($filter, $user));
    }

    public function activityStatement(Request $request): JsonResponse|Response
    {
        return $this->handleReportRequest($request, ReportType::ACTIVITY_STATEMENT, fn (ReportFilterDTO $filter, User $user) => $this->activityStatementService->generate($filter, $user));
    }

    public function drillDown(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->hasPermission($user, 'report.view')) {
            return response()->json([
                'message' => 'Akses ditolak: Anda tidak memiliki izin melihat rincian drill-down laporan keuangan.',
                'error' => 'FORBIDDEN',
            ], 403);
        }

        $validated = $request->validate([
            'target_type' => ['required', 'string'],
            'target_id' => ['required', 'integer', 'min:1'],
        ]);

        $filter = $this->buildValidatedFilter($request);
        $result = $this->drillDownService->drillDown(
            filter: $filter,
            targetType: (string) $validated['target_type'],
            targetId: (int) $validated['target_id'],
            actor: $user
        );

        return response()->json($result);
    }

    public function export(Request $request, string $reportType): JsonResponse|Response
    {
        $user = $request->user();
        if (! $this->hasPermission($user, 'report.export')) {
            return response()->json([
                'message' => 'Akses ditolak: Anda tidak memiliki izin mengekspor laporan keuangan (wajib izin report.export).',
                'error' => 'FORBIDDEN',
            ], 403);
        }

        $resolvedType = ReportType::tryFrom(strtolower(trim($reportType)));
        if ($resolvedType === null) {
            throw new InvalidReportFilterException(
                "Tipe laporan '{$reportType}' tidak dikenal. Gunakan salah satu: ".implode(', ', ReportType::values()).'.'
            );
        }

        $rawFormat = (string) $request->query('format', '');
        $filter = $this->buildValidatedFilter($request);
        $extra = $this->extractExtraFilters($request);

        $exported = $this->exportService->export(
            reportType: $resolvedType,
            filter: $filter,
            rawFormat: $rawFormat,
            extraFilters: $extra,
            actor: $user
        );

        return $this->buildBinaryResponse($exported);
    }

    /**
     * @param  callable(ReportFilterDTO, User): array<string, mixed>  $generator
     * @param  array<string, mixed>  $extraFilters
     */
    private function handleReportRequest(
        Request $request,
        ReportType $reportType,
        callable $generator,
        array $extraFilters = []
    ): JsonResponse|Response {
        $user = $request->user();
        $requestedFormat = strtolower(trim((string) $request->query('format', 'json')));

        if ($requestedFormat !== '' && $requestedFormat !== 'json') {
            if (! $this->hasPermission($user, 'report.export')) {
                return response()->json([
                    'message' => 'Akses ditolak: Anda tidak memiliki izin mengekspor laporan keuangan (wajib izin report.export).',
                    'error' => 'FORBIDDEN',
                ], 403);
            }

            $filter = $this->buildValidatedFilter($request);
            $exported = $this->exportService->export(
                reportType: $reportType,
                filter: $filter,
                rawFormat: $requestedFormat,
                extraFilters: $extraFilters,
                actor: $user
            );

            return $this->buildBinaryResponse($exported);
        }

        if (! $this->hasPermission($user, 'report.view')) {
            return response()->json([
                'message' => 'Akses ditolak: Anda tidak memiliki izin melihat laporan keuangan.',
                'error' => 'FORBIDDEN',
            ], 403);
        }

        $filter = $this->buildValidatedFilter($request);
        /** @var User $user */
        $payload = $generator($filter, $user);

        return response()->json($payload);
    }

    private function buildValidatedFilter(Request $request): ReportFilterDTO
    {
        $validated = $request->validate([
            'fiscal_period_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'as_of_date' => ['nullable', 'date_format:Y-m-d'],
            'account_id' => ['nullable', 'integer'],
            'bank_account_id' => ['nullable', 'integer'],
            'counterparty_id' => ['nullable', 'integer'],
            'fund_id' => ['nullable', 'integer'],
            'program_id' => ['nullable', 'integer'],
            'entry_type' => ['nullable', 'string', 'in:opening_balance,payment,receipt,adjustment,reversal'],
            'direction' => ['nullable', 'string', 'in:IN,OUT,in,out'],
            'include_zero_balance' => ['nullable', 'in:0,1,true,false,TRUE,FALSE'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $tenantId = (int) TenantContext::getTenantId();

        return ReportFilterDTO::fromArray($tenantId, $validated);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractExtraFilters(Request $request): array
    {
        return $request->validate([
            'billing_type_id' => ['nullable', 'integer'],
            'billing_period' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'string', 'max:30'],
            'fund_type' => ['nullable', 'string', 'in:restricted,unrestricted,temporarily_restricted'],
            'reconciliation_id' => ['nullable', 'integer'],
            'due_date_from' => ['nullable', 'date_format:Y-m-d'],
            'due_date_to' => ['nullable', 'date_format:Y-m-d'],
            'aging_bucket' => ['nullable', 'string', 'max:30'],
        ]);
    }

    /**
     * @param  array{filename: string, mime_type: string, content: string}  $exported
     */
    private function buildBinaryResponse(array $exported): Response
    {
        return response($exported['content'], 200, [
            'Content-Type' => $exported['mime_type'],
            'Content-Disposition' => 'attachment; filename="'.$exported['filename'].'"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function hasPermission(?User $user, string $permission): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        try {
            return $user->hasPermissionTo($permission, 'sanctum') || $user->hasPermissionTo($permission);
        } catch (\Throwable) {
            return false;
        }
    }
}
