<?php

namespace App\Domain\Report\Services\Export;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Enums\ExportFormat;
use App\Domain\Report\Enums\ReportType;
use App\Domain\Report\Exceptions\UnsupportedExportFormatException;
use App\Domain\Report\Services\ActivityStatementReportService;
use App\Domain\Report\Services\BalanceSheetReportService;
use App\Domain\Report\Services\BankBookReportService;
use App\Domain\Report\Services\BankReconciliationSummaryService;
use App\Domain\Report\Services\CashFlowReportService;
use App\Domain\Report\Services\DashboardReportService;
use App\Domain\Report\Services\FundAllocationReportService;
use App\Domain\Report\Services\GeneralJournalReportService;
use App\Domain\Report\Services\GeneralLedgerReportService;
use App\Domain\Report\Services\GlReportQueryHelper;
use App\Domain\Report\Services\RealCashBreakdownReportService;
use App\Domain\Report\Services\ReceivableSummaryReportService;
use App\Domain\Report\Services\TrialBalanceReportService;
use App\Models\User;

/**
 * Unified Official Report Export Orchestrator (Phase 11 P11.6).
 *
 * Resolves any of the 12 canonical reports, normalizes via OfficialTabularReportFormatter,
 * renders PDF or XLSX safely, and writes a mandatory REPORT_EXPORTED audit log (RSK-P14).
 */
class ReportExportService
{
    public function __construct(
        protected GlReportQueryHelper $queryHelper,
        protected OfficialTabularReportFormatter $formatter,
        protected ExcelReportExporter $excelExporter,
        protected PdfReportExporter $pdfExporter,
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
        protected ActivityStatementReportService $activityStatementService
    ) {}

    /**
     * @param  array<string, mixed>  $extraFilters
     * @return array{filename: string, mime_type: string, content: string, format: string, report_type: string}
     */
    public function export(
        ReportType $reportType,
        ReportFilterDTO $filter,
        string $rawFormat,
        array $extraFilters = [],
        ?User $actor = null
    ): array {
        $this->queryHelper->assertTenantAndActor($filter->organizationId, $actor);

        $format = ExportFormat::fromExportInput($rawFormat);
        if ($format === null || $format === ExportFormat::JSON) {
            throw new UnsupportedExportFormatException($rawFormat);
        }

        $payload = $this->generateReportPayload($reportType, $filter, $extraFilters, $actor);
        $formatted = $this->formatter->format($reportType, $payload);

        $binary = match ($format) {
            ExportFormat::XLSX => $this->excelExporter->export($formatted),
            ExportFormat::PDF => $this->pdfExporter->export($formatted, $actor),
        };

        $timestamp = now('Asia/Jakarta')->format('Ymd-His');
        $extension = $format->value;
        $filename = "maarif-{$reportType->value}-{$timestamp}.{$extension}";
        $mimeType = $format === ExportFormat::XLSX
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'application/pdf';

        AuditService::log(
            action: 'REPORT_EXPORTED',
            modelType: 'report_export',
            modelId: null,
            oldValues: null,
            newValues: [
                'report_type' => $reportType->value,
                'format' => $extension,
                'filename' => $filename,
                'filters' => $filter->toArray(),
                'extra_filters' => $extraFilters,
                'byte_size' => strlen($binary),
            ],
            notes: "Ekspor laporan resmi {$reportType->label()} ({$extension})",
            userId: $actor?->id,
            organizationId: $filter->organizationId
        );

        return [
            'filename' => $filename,
            'mime_type' => $mimeType,
            'content' => $binary,
            'format' => $extension,
            'report_type' => $reportType->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $extraFilters
     * @return array<string, mixed>
     */
    public function generateReportPayload(
        ReportType $reportType,
        ReportFilterDTO $filter,
        array $extraFilters = [],
        ?User $actor = null
    ): array {
        return match ($reportType) {
            ReportType::DASHBOARD => $this->dashboardService->generate($filter, $actor),
            ReportType::BANK_BOOK => $this->bankBookService->generate($filter, $actor),
            ReportType::GENERAL_JOURNAL => $this->generalJournalService->generate($filter, $actor),
            ReportType::GENERAL_LEDGER => $this->generalLedgerService->generate($filter, $actor),
            ReportType::TRIAL_BALANCE => $this->trialBalanceService->generate($filter, $actor),
            ReportType::RECEIVABLES => $this->receivableSummaryService->generateSummary($filter, $extraFilters, $actor),
            ReportType::RECEIVABLE_AGING => $this->receivableSummaryService->generateAging($filter, $extraFilters, $actor),
            ReportType::FUND_ALLOCATIONS => $this->fundAllocationService->generate($filter, $extraFilters, $actor),
            ReportType::BANK_RECONCILIATIONS => $this->bankReconciliationService->generate($filter, $extraFilters, $actor),
            ReportType::BALANCE_SHEET => $this->balanceSheetService->generate($filter, $actor),
            ReportType::CASH_FLOW => $this->cashFlowService->generate($filter, $actor),
            ReportType::REAL_CASH_BREAKDOWN => $this->realCashBreakdownService->generate($filter, $actor),
            ReportType::ACTIVITY_STATEMENT => $this->activityStatementService->generate($filter, $actor),
        };
    }
}
