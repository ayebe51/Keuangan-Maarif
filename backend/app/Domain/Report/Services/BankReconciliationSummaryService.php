<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Services\ReconciliationReportService;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;

/**
 * #9 Bank Reconciliation Summary Report Service (Phase 11 P11.4).
 *
 * Provides cross-account reconciliation index and delegates detailed statement-to-ledger proof
 * to Phase 10 ReconciliationReportService.
 */
class BankReconciliationSummaryService
{
    public function __construct(
        protected GlReportQueryHelper $queryHelper,
        protected ReconciliationReportService $reconciliationReportService
    ) {}

    /**
     * @param  array<string, mixed>  $extraFilters
     * @return array<string, mixed>
     */
    public function generate(ReportFilterDTO $filter, array $extraFilters = [], ?User $actor = null): array
    {
        $this->queryHelper->assertTenantAndActor($filter->organizationId, $actor);

        $orgId = $filter->organizationId;
        $reconciliationId = isset($extraFilters['reconciliation_id']) && $extraFilters['reconciliation_id'] !== ''
            ? (int) $extraFilters['reconciliation_id']
            : null;

        if ($reconciliationId !== null) {
            $detail = $this->reconciliationReportService->generate($reconciliationId, $actor);

            return [
                'report_type' => 'bank-reconciliations',
                'filters' => $filter->toArray(),
                'detail' => $detail,
                'sessions' => [$this->summarizeDetail($detail)],
            ];
        }

        $query = Reconciliation::withoutGlobalScopes()
            ->with([
                'bankAccount:id,bank_name,account_number,account_name',
                'fiscalPeriod:id,code,name,start_date,end_date',
            ])
            ->where('organization_id', $orgId)
            ->orderByDesc('reconciliation_date')
            ->orderByDesc('id');

        if ($filter->fiscalPeriodId !== null) {
            $query->where('fiscal_period_id', $filter->fiscalPeriodId);
        }
        if ($filter->bankAccountId !== null) {
            $query->where('bank_account_id', $filter->bankAccountId);
        }
        if (! empty($extraFilters['status'])) {
            $query->where('status', strtolower((string) $extraFilters['status']));
        }

        $sessions = $query->get();

        $completedCount = 0;
        $balancedCount = 0;
        $rows = [];

        foreach ($sessions as $rec) {
            $unexplained = Money::of($rec->unexplained_difference)->getAmount();
            $isBalanced = bccomp($unexplained, '0.00', 2) === 0;
            if ($rec->status === Reconciliation::STATUS_COMPLETED) {
                $completedCount++;
            }
            if ($isBalanced) {
                $balancedCount++;
            }

            $rows[] = [
                'id' => $rec->id,
                'reconciliation_number' => $rec->reconciliation_number,
                'reconciliation_date' => $rec->reconciliation_date?->format('Y-m-d'),
                'fiscal_period_code' => $rec->fiscalPeriod?->code,
                'bank_account_id' => $rec->bank_account_id,
                'bank_name' => $rec->bankAccount?->bank_name,
                'account_number' => $rec->bankAccount?->account_number,
                'statement_opening_balance' => Money::of($rec->statement_opening_balance)->getAmount(),
                'statement_ending_balance' => Money::of($rec->bank_balance)->getAmount(),
                'ledger_ending_balance' => Money::of($rec->book_balance)->getAmount(),
                'reconciling_items_net' => Money::of($rec->reconciling_items_net)->getAmount(),
                'unexplained_difference' => $unexplained,
                'is_balanced' => $isBalanced,
                'status' => $rec->status,
            ];
        }

        return [
            'report_type' => 'bank-reconciliations',
            'filters' => $filter->toArray(),
            'summary' => [
                'session_count' => count($rows),
                'completed_count' => $completedCount,
                'balanced_count' => $balancedCount,
            ],
            'sessions' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    private function summarizeDetail(array $detail): array
    {
        $rec = $detail['reconciliation'] ?? [];
        $bal = $detail['balances'] ?? [];

        return [
            'id' => $rec['id'] ?? null,
            'reconciliation_number' => $rec['reconciliation_number'] ?? null,
            'reconciliation_date' => $rec['reconciliation_date'] ?? null,
            'fiscal_period_code' => $rec['fiscal_period']['code'] ?? null,
            'bank_account_id' => $rec['bank_account']['id'] ?? null,
            'bank_name' => $rec['bank_account']['bank_name'] ?? null,
            'account_number' => $rec['bank_account']['account_number'] ?? null,
            'statement_opening_balance' => $bal['statement_opening_balance'] ?? '0.00',
            'statement_ending_balance' => $bal['statement_ending_balance'] ?? '0.00',
            'ledger_ending_balance' => $bal['ledger_ending_balance'] ?? '0.00',
            'reconciling_items_net' => $bal['reconciling_items_net'] ?? '0.00',
            'unexplained_difference' => $bal['unexplained_difference'] ?? '0.00',
            'is_balanced' => $bal['is_balanced'] ?? false,
            'status' => $rec['status'] ?? null,
        ];
    }
}
