<?php

declare(strict_types=1);

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;

/**
 * #13 Non-Profit Statement of Activities Service (Laporan Aktivitas Yayasan ISAK 35 — P20.4).
 *
 * Computes Revenues (4xxx), Expenses (5xxx), Period Surplus / (Deficit), and Net Assets (3100/3200)
 * reconciliation strictly from posted/reversed journals using pure BCMath (ZERO floating-point casts).
 */
class ActivityStatementReportService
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

        $dimensionFilters = [
            'bank_account_id' => $filter->bankAccountId,
            'counterparty_id' => $filter->counterpartyId,
            'fund_id' => $filter->fundId,
            'program_id' => $filter->programId,
        ];

        $activity = $this->queryHelper->aggregateAccountActivity(
            organizationId: $orgId,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            dimensionFilters: $dimensionFilters
        );

        $accounts = $this->queryHelper->getAccounts($orgId, postableOnly: true)
            ->filter(fn (Account $acc) => in_array($acc->account_type, [Account::TYPE_REVENUE, Account::TYPE_EXPENSE, Account::TYPE_EQUITY], true))
            ->values();

        $revenueItems = [];
        $expenseItems = [];
        $rows = [];
        $totalRevenue = '0.00';
        $totalExpense = '0.00';

        /** @var Account $account */
        foreach ($accounts as $account) {
            if ($account->account_type === Account::TYPE_EQUITY) {
                continue;
            }

            $raw = $activity[(int) $account->id] ?? ['debit' => '0.00', 'credit' => '0.00', 'line_count' => 0];
            $amount = $this->queryHelper->computeNormalSignedBalance(
                $account->normal_balance,
                $raw['debit'],
                $raw['credit']
            );

            if (! $filter->includeZeroBalance && bccomp($amount, '0.00', 2) === 0) {
                continue;
            }

            $isRevenue = $account->account_type === Account::TYPE_REVENUE;
            $row = [
                'section' => $isRevenue ? 'PENDAPATAN YAYASAN (4xxx)' : 'BEBAN YAYASAN (5xxx)',
                'account_id' => (int) $account->id,
                'account_code' => $account->code,
                'account_name' => $account->name,
                'report_group' => $account->report_group,
                'debit' => $raw['debit'],
                'credit' => $raw['credit'],
                'amount' => $amount,
                'line_count' => $raw['line_count'],
            ];

            $rows[] = $row;
            if ($isRevenue) {
                $revenueItems[] = $row;
                $totalRevenue = bcadd($totalRevenue, $amount, 2);
            } else {
                $expenseItems[] = $row;
                $totalExpense = bcadd($totalExpense, $amount, 2);
            }
        }

        $surplusDeficit = bcsub($totalRevenue, $totalExpense, 2);

        // Net Assets (Aset Neto ISAK 35) reconciliation from opening to ending
        $openingBalances = $dateFrom !== null
            ? $this->queryHelper->aggregateBalancesAtBoundary($orgId, $dateFrom, strictlyBefore: true)
            : [];
        $endingBalances = $this->queryHelper->aggregateBalancesAtBoundary($orgId, $dateTo, strictlyBefore: false);

        $openingNetAssets = '0.00';
        $endingEquityAccounts = '0.00';
        $cumulativeRevenue = '0.00';
        $cumulativeExpense = '0.00';

        foreach ($this->queryHelper->getAccounts($orgId, postableOnly: true) as $acc) {
            $accId = (int) $acc->id;
            $openRaw = $openingBalances[$accId] ?? ['debit' => '0.00', 'credit' => '0.00'];
            $endRaw = $endingBalances[$accId] ?? ['debit' => '0.00', 'credit' => '0.00'];

            if ($acc->account_type === Account::TYPE_EQUITY) {
                $openingNetAssets = bcadd(
                    $openingNetAssets,
                    $this->queryHelper->computeNormalSignedBalance($acc->normal_balance, $openRaw['debit'], $openRaw['credit']),
                    2
                );
                $endingEquityAccounts = bcadd(
                    $endingEquityAccounts,
                    $this->queryHelper->computeNormalSignedBalance($acc->normal_balance, $endRaw['debit'], $endRaw['credit']),
                    2
                );
            } elseif ($acc->account_type === Account::TYPE_REVENUE) {
                if ($dateFrom !== null) {
                    $openingNetAssets = bcadd(
                        $openingNetAssets,
                        $this->queryHelper->computeNormalSignedBalance($acc->normal_balance, $openRaw['debit'], $openRaw['credit']),
                        2
                    );
                }
                $cumulativeRevenue = bcadd(
                    $cumulativeRevenue,
                    $this->queryHelper->computeNormalSignedBalance($acc->normal_balance, $endRaw['debit'], $endRaw['credit']),
                    2
                );
            } elseif ($acc->account_type === Account::TYPE_EXPENSE) {
                if ($dateFrom !== null) {
                    $openingNetAssets = bcsub(
                        $openingNetAssets,
                        $this->queryHelper->computeNormalSignedBalance($acc->normal_balance, $openRaw['debit'], $openRaw['credit']),
                        2
                    );
                }
                $cumulativeExpense = bcadd(
                    $cumulativeExpense,
                    $this->queryHelper->computeNormalSignedBalance($acc->normal_balance, $endRaw['debit'], $endRaw['credit']),
                    2
                );
            }
        }

        $endingNetAssets = bcadd($endingEquityAccounts, bcsub($cumulativeRevenue, $cumulativeExpense, 2), 2);

        return [
            'report_type' => 'activity-statement',
            'standard' => 'ISAK 35 (Entitas Berorientasi Nonlaba)',
            'filters' => $filter->toArray(),
            'summary' => [
                'total_revenue' => $totalRevenue,
                'total_expense' => $totalExpense,
                'surplus_deficit' => $surplusDeficit,
                'opening_net_assets' => $openingNetAssets,
                'ending_net_assets' => $endingNetAssets,
            ],
            'revenues' => [
                'items' => $revenueItems,
                'total' => $totalRevenue,
            ],
            'expenses' => [
                'items' => $expenseItems,
                'total' => $totalExpense,
            ],
            'net_assets' => [
                'opening_unrestricted_net_assets' => $openingNetAssets,
                'period_surplus_deficit' => $surplusDeficit,
                'ending_unrestricted_net_assets' => $endingNetAssets,
            ],
            'rows' => $rows,
        ];
    }
}
