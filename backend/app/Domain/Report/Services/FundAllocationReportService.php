<?php

namespace App\Domain\Report\Services;

use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Fund\Services\FundPositionService;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;

/**
 * #8 Fund Allocations & Position Report Service (Laporan Alokasi Dana — Phase 11 P11.4).
 *
 * Delegates directly to Phase 9 FundGlReconciliationService and FundPositionService.
 */
class FundAllocationReportService
{
    public function __construct(
        protected GlReportQueryHelper $queryHelper,
        protected FundGlReconciliationService $fundGlReconciliationService,
        protected FundPositionService $fundPositionService
    ) {}

    /**
     * @param  array<string, mixed>  $extraFilters
     * @return array<string, mixed>
     */
    public function generate(ReportFilterDTO $filter, array $extraFilters = [], ?User $actor = null): array
    {
        $this->queryHelper->assertTenantAndActor($filter->organizationId, $actor);

        $orgId = $filter->organizationId;
        $asOfDate = $filter->asOfDate;

        $position = $this->fundPositionService->getPosition($orgId, [
            'as_of_date' => $asOfDate,
            'fund_id' => $filter->fundId,
            'bank_account_id' => $filter->bankAccountId,
            'program_id' => $filter->programId,
            'fund_type' => $extraFilters['fund_type'] ?? null,
        ]);

        $glRecon = $this->fundGlReconciliationService->reconcile($orgId, $asOfDate, $actor);

        $allocQuery = FundAllocation::withoutGlobalScopes()
            ->with(['fund:id,code,name,fund_type', 'bankAccount:id,bank_name,account_number'])
            ->where('organization_id', $orgId)
            ->where('allocation_date', '<=', $asOfDate)
            ->orderBy('allocation_date')
            ->orderBy('id');

        if ($filter->fundId !== null) {
            $allocQuery->where('fund_id', $filter->fundId);
        }
        if ($filter->bankAccountId !== null) {
            $allocQuery->where('bank_account_id', $filter->bankAccountId);
        }

        $allocations = $allocQuery->get()->map(fn (FundAllocation $alloc) => [
            'id' => $alloc->id,
            'allocation_number' => $alloc->allocation_number,
            'allocation_date' => $alloc->allocation_date?->format('Y-m-d'),
            'source_type' => $alloc->source_type,
            'fund_id' => $alloc->fund_id,
            'fund_code' => $alloc->fund?->code,
            'fund_name' => $alloc->fund?->name,
            'bank_account_id' => $alloc->bank_account_id,
            'bank_account_number' => $alloc->bankAccount?->account_number,
            'allocated_amount' => (string) $alloc->allocated_amount,
            'committed_amount' => (string) $alloc->committed_amount,
            'disbursed_amount' => (string) $alloc->disbursed_amount,
            'returned_amount' => (string) $alloc->returned_amount,
            'available_amount' => $alloc->available_amount,
            'status' => $alloc->status,
            'posted_journal_entry_id' => $alloc->posted_journal_entry_id,
        ])->values()->all();

        return [
            'report_type' => 'fund-allocations',
            'as_of_date' => $asOfDate,
            'filters' => $filter->toArray(),
            'summary' => $position['totals'],
            'reconciliation_status' => $glRecon['reconciliation_status'],
            'gl_reconciliation' => $glRecon['summary'],
            'by_fund' => $position['by_fund'],
            'by_bank_account' => $position['by_bank_account'],
            'by_program' => $position['by_program'],
            'allocations' => $allocations,
        ];
    }
}
