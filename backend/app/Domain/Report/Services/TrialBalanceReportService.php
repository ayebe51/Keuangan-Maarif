<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;

/**
 * #5 Trial Balance Report Service (Neraca Saldo — Phase 11 P11.2).
 *
 * Computes Opening (Dr/Cr), Period Mutation (Dr/Cr), and Ending (Dr/Cr) across all postable COA accounts
 * using pure BCMath with strict Debit === Credit tie-out verification.
 */
class TrialBalanceReportService
{
    public function __construct(
        protected GlReportQueryHelper $queryHelper
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function generate(ReportFilterDTO $filter, ?User $actor = null): array
    {
        $this->queryHelper->assertTenantAndActor($filter->organizationId, $actor);

        $orgId = $filter->organizationId;
        $dateFrom = $filter->dateFrom;
        $dateTo = $filter->dateTo ?? $filter->asOfDate;

        $accounts = $this->queryHelper->getAccounts($orgId, postableOnly: true);

        $dimensionFilters = [
            'bank_account_id' => $filter->bankAccountId,
            'counterparty_id' => $filter->counterpartyId,
            'fund_id' => $filter->fundId,
            'program_id' => $filter->programId,
        ];

        $openingTotals = $dateFrom !== null
            ? $this->queryHelper->aggregateBalancesAtBoundary(
                organizationId: $orgId,
                boundaryDate: $dateFrom,
                strictlyBefore: true,
                dimensionFilters: $dimensionFilters
            )
            : [];

        $periodTotals = $this->queryHelper->aggregateAccountActivity(
            organizationId: $orgId,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            dimensionFilters: $dimensionFilters
        );

        $rows = [];
        $totOpenDr = '0.00';
        $totOpenCr = '0.00';
        $totPeriodDr = '0.00';
        $totPeriodCr = '0.00';
        $totEndDr = '0.00';
        $totEndCr = '0.00';

        /** @var Account $account */
        foreach ($accounts as $account) {
            $accId = (int) $account->id;
            $openRaw = $openingTotals[$accId] ?? ['debit' => '0.00', 'credit' => '0.00'];
            $periodRaw = $periodTotals[$accId] ?? ['debit' => '0.00', 'credit' => '0.00'];

            $openingNet = bcsub($openRaw['debit'], $openRaw['credit'], 2);
            [$openDr, $openCr] = $this->splitSignedNetToDebitCredit($openingNet);

            $periodDr = $periodRaw['debit'];
            $periodCr = $periodRaw['credit'];

            $endingNet = bcsub(bcadd($openingNet, $periodDr, 2), $periodCr, 2);
            [$endDr, $endCr] = $this->splitSignedNetToDebitCredit($endingNet);

            $endingNormal = $account->normal_balance === Account::BALANCE_CREDIT
                ? bcsub('0.00', $endingNet, 2)
                : $endingNet;

            $isAllZero = bccomp($openDr, '0.00', 2) === 0
                && bccomp($openCr, '0.00', 2) === 0
                && bccomp($periodDr, '0.00', 2) === 0
                && bccomp($periodCr, '0.00', 2) === 0
                && bccomp($endDr, '0.00', 2) === 0
                && bccomp($endCr, '0.00', 2) === 0;

            if (! $filter->includeZeroBalance && $isAllZero) {
                continue;
            }

            $totOpenDr = bcadd($totOpenDr, $openDr, 2);
            $totOpenCr = bcadd($totOpenCr, $openCr, 2);
            $totPeriodDr = bcadd($totPeriodDr, $periodDr, 2);
            $totPeriodCr = bcadd($totPeriodCr, $periodCr, 2);
            $totEndDr = bcadd($totEndDr, $endDr, 2);
            $totEndCr = bcadd($totEndCr, $endCr, 2);

            $rows[] = [
                'account_id' => $accId,
                'account_code' => $account->code,
                'account_name' => $account->name,
                'account_type' => $account->account_type,
                'normal_balance' => $account->normal_balance,
                'opening_debit' => $openDr,
                'opening_credit' => $openCr,
                'period_debit' => $periodDr,
                'period_credit' => $periodCr,
                'ending_debit' => $endDr,
                'ending_credit' => $endCr,
                'ending_normal_balance' => $endingNormal,
            ];
        }

        $isOpeningBalanced = bccomp($totOpenDr, $totOpenCr, 2) === 0;
        $isPeriodBalanced = bccomp($totPeriodDr, $totPeriodCr, 2) === 0;
        $isEndingBalanced = bccomp($totEndDr, $totEndCr, 2) === 0;

        return [
            'report_type' => 'trial-balance',
            'filters' => $filter->toArray(),
            'summary' => [
                'account_count' => count($rows),
                'total_opening_debit' => $totOpenDr,
                'total_opening_credit' => $totOpenCr,
                'total_period_debit' => $totPeriodDr,
                'total_period_credit' => $totPeriodCr,
                'total_ending_debit' => $totEndDr,
                'total_ending_credit' => $totEndCr,
                'opening_variance' => bcsub($totOpenDr, $totOpenCr, 2),
                'period_variance' => bcsub($totPeriodDr, $totPeriodCr, 2),
                'ending_variance' => bcsub($totEndDr, $totEndCr, 2),
                'is_opening_balanced' => $isOpeningBalanced,
                'is_period_balanced' => $isPeriodBalanced,
                'is_ending_balanced' => $isEndingBalanced,
                'is_balanced' => $isOpeningBalanced && $isPeriodBalanced && $isEndingBalanced,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitSignedNetToDebitCredit(string $net): array
    {
        $cmp = bccomp($net, '0.00', 2);
        if ($cmp > 0) {
            return [$net, '0.00'];
        }
        if ($cmp < 0) {
            return ['0.00', bcsub('0.00', $net, 2)];
        }

        return ['0.00', '0.00'];
    }
}
