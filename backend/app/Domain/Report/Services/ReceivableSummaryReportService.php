<?php

namespace App\Domain\Report\Services;

use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\ReceivableAgingService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;

/**
 * #6 Receivables Summary & #7 Aging Report Adapter Service (Phase 11 P11.4).
 *
 * Delegates directly to Phase 8 ReceivableAgingService and SubledgerGlReconciliationService
 * without duplicating subledger or aging logic.
 */
class ReceivableSummaryReportService
{
    public function __construct(
        protected GlReportQueryHelper $queryHelper,
        protected ReceivableAgingService $agingService,
        protected SubledgerGlReconciliationService $reconciliationService
    ) {}

    /**
     * #6 Official Receivables Report (Piutang Madrasah).
     *
     * @param  array<string, mixed>  $extraFilters
     * @return array<string, mixed>
     */
    public function generateSummary(ReportFilterDTO $filter, array $extraFilters = [], ?User $actor = null): array
    {
        $this->queryHelper->assertTenantAndActor($filter->organizationId, $actor);

        $orgId = $filter->organizationId;
        $asOfDate = $filter->asOfDate;

        $agingFilters = array_filter([
            'counterparty_id' => $filter->counterpartyId,
            'billing_type_id' => $extraFilters['billing_type_id'] ?? null,
            'billing_period' => $extraFilters['billing_period'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $aging = $this->agingService->getAgingSummary($orgId, $asOfDate, $agingFilters);
        $glRecon = $this->reconciliationService->reconcile($orgId, $asOfDate, $actor);

        $receivablesQuery = Receivable::withoutGlobalScopes()
            ->with(['counterparty:id,code,name'])
            ->where('organization_id', $orgId)
            ->where('issue_date', '<=', $asOfDate)
            ->orderBy('issue_date')
            ->orderBy('id');

        if ($filter->counterpartyId !== null) {
            $receivablesQuery->where('counterparty_id', $filter->counterpartyId);
        }
        if (! empty($extraFilters['status'])) {
            $receivablesQuery->where('status', (string) $extraFilters['status']);
        }

        $invoices = $receivablesQuery->get()->map(fn (Receivable $rec) => [
            'id' => $rec->id,
            'receivable_number' => $rec->receivable_number,
            'counterparty_id' => $rec->counterparty_id,
            'counterparty_code' => $rec->counterparty?->code,
            'counterparty_name' => $rec->counterparty?->name,
            'billing_period' => $rec->billing_period,
            'issue_date' => $rec->issue_date?->format('Y-m-d'),
            'due_date' => $rec->due_date?->format('Y-m-d'),
            'original_amount' => (string) $rec->original_amount,
            'paid_amount' => (string) $rec->paid_amount,
            'waived_amount' => (string) $rec->waived_amount,
            'outstanding_amount' => (string) $rec->outstanding_amount,
            'status' => $rec->status instanceof \BackedEnum ? $rec->status->value : (string) $rec->status,
            'posted_journal_entry_id' => $rec->posted_journal_entry_id,
        ])->values()->all();

        return [
            'report_type' => 'receivables',
            'as_of_date' => $asOfDate,
            'filters' => $filter->toArray(),
            'summary' => $aging['summary'],
            'by_counterparty' => $aging['by_counterparty'],
            'by_billing_type' => $aging['by_billing_type'],
            'subledger_gl_reconciliation' => $glRecon['receivable_reconciliation'],
            'reconciliation_status' => $glRecon['reconciliation_status'],
            'invoices' => $invoices,
        ];
    }

    /**
     * #7 Official AR Aging Report (Aging Piutang Madrasah).
     *
     * @param  array<string, mixed>  $extraFilters
     * @return array<string, mixed>
     */
    public function generateAging(ReportFilterDTO $filter, array $extraFilters = [], ?User $actor = null): array
    {
        $this->queryHelper->assertTenantAndActor($filter->organizationId, $actor);

        $agingFilters = array_filter([
            'counterparty_id' => $filter->counterpartyId,
            'billing_type_id' => $extraFilters['billing_type_id'] ?? null,
            'billing_period' => $extraFilters['billing_period'] ?? null,
            'due_date_from' => $extraFilters['due_date_from'] ?? null,
            'due_date_to' => $extraFilters['due_date_to'] ?? null,
            'aging_bucket' => $extraFilters['aging_bucket'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $summary = $this->agingService->getAgingSummary($filter->organizationId, $filter->asOfDate, $agingFilters);
        $detail = $this->agingService->getAgingDetail($filter->organizationId, $filter->asOfDate, $agingFilters);

        return [
            'report_type' => 'receivable-aging',
            'as_of_date' => $filter->asOfDate,
            'filters' => $filter->toArray(),
            'summary' => $summary['summary'],
            'by_counterparty' => $summary['by_counterparty'],
            'by_billing_type' => $summary['by_billing_type'],
            'by_billing_period' => $summary['by_billing_period'],
            'aggregation_integrity' => $summary['aggregation_integrity'],
            'items' => $detail['items'] ?? [],
        ];
    }
}
