<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;

/**
 * #10 Balance Sheet Report Service (Neraca / Laporan Posisi Keuangan — Phase 11 P11.3).
 *
 * Computes cumulative Assets, Liabilities & Restricted Funds (21xx/2200), Equity, and
 * unclosed Current Period Surplus/(Deficit) (4xxx - 5xxx per AD-P01) as of `as_of_date`.
 * Enforces Accounting Equation: Assets === Liabilities + Equity (Rp 0.00 variance, pure BCMath).
 */
class BalanceSheetReportService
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
        $asOfDate = $filter->asOfDate;

        $accounts = $this->queryHelper->getAccounts($orgId, postableOnly: true);

        $dimensionFilters = [
            'bank_account_id' => $filter->bankAccountId,
            'counterparty_id' => $filter->counterpartyId,
            'fund_id' => $filter->fundId,
            'program_id' => $filter->programId,
        ];

        $cumulative = $this->queryHelper->aggregateBalancesAtBoundary(
            organizationId: $orgId,
            boundaryDate: $asOfDate,
            strictlyBefore: false,
            dimensionFilters: $dimensionFilters
        );

        $cashAndBankRows = [];
        $receivableRows = [];
        $otherAssetRows = [];
        $restrictedFundRows = [];
        $unappliedCashRows = [];
        $otherLiabilityRows = [];
        $equityRows = [];

        $cashAndBankTotal = '0.00';
        $receivableTotal = '0.00';
        $otherAssetTotal = '0.00';
        $restrictedFundTotal = '0.00';
        $unappliedCashTotal = '0.00';
        $otherLiabilityTotal = '0.00';
        $baseEquityTotal = '0.00';
        $totalRevenue = '0.00';
        $totalExpense = '0.00';

        /** @var Account $account */
        foreach ($accounts as $account) {
            $accId = (int) $account->id;
            $raw = $cumulative[$accId] ?? ['debit' => '0.00', 'credit' => '0.00'];
            $signedBalance = $this->queryHelper->computeNormalSignedBalance(
                $account->normal_balance,
                $raw['debit'],
                $raw['credit']
            );

            $code = (string) $account->code;

            if ($account->account_type === Account::TYPE_REVENUE) {
                $rev = bcsub($raw['credit'], $raw['debit'], 2);
                $totalRevenue = bcadd($totalRevenue, $rev, 2);

                continue;
            }

            if ($account->account_type === Account::TYPE_EXPENSE) {
                $exp = bcsub($raw['debit'], $raw['credit'], 2);
                $totalExpense = bcadd($totalExpense, $exp, 2);

                continue;
            }

            if (! $filter->includeZeroBalance && bccomp($signedBalance, '0.00', 2) === 0) {
                continue;
            }

            $row = [
                'account_id' => $accId,
                'account_code' => $code,
                'account_name' => $account->name,
                'report_group' => $account->report_group,
                'balance' => $signedBalance,
            ];

            if ($account->account_type === Account::TYPE_ASSET) {
                if (str_starts_with($code, '11')) {
                    $cashAndBankRows[] = $row;
                    $cashAndBankTotal = bcadd($cashAndBankTotal, $signedBalance, 2);
                } elseif (str_starts_with($code, '12')) {
                    $receivableRows[] = $row;
                    $receivableTotal = bcadd($receivableTotal, $signedBalance, 2);
                } else {
                    $otherAssetRows[] = $row;
                    $otherAssetTotal = bcadd($otherAssetTotal, $signedBalance, 2);
                }
            } elseif ($account->account_type === Account::TYPE_LIABILITY) {
                if (str_starts_with($code, '21')) {
                    $restrictedFundRows[] = $row;
                    $restrictedFundTotal = bcadd($restrictedFundTotal, $signedBalance, 2);
                } elseif ($code === '2200') {
                    $unappliedCashRows[] = $row;
                    $unappliedCashTotal = bcadd($unappliedCashTotal, $signedBalance, 2);
                } else {
                    $otherLiabilityRows[] = $row;
                    $otherLiabilityTotal = bcadd($otherLiabilityTotal, $signedBalance, 2);
                }
            } elseif ($account->account_type === Account::TYPE_EQUITY) {
                $equityRows[] = $row;
                $baseEquityTotal = bcadd($baseEquityTotal, $signedBalance, 2);
            }
        }

        $totalAssets = bcadd(bcadd($cashAndBankTotal, $receivableTotal, 2), $otherAssetTotal, 2);
        $totalLiabilities = bcadd(bcadd($restrictedFundTotal, $unappliedCashTotal, 2), $otherLiabilityTotal, 2);

        // AD-P01: Include unclosed P&L (Revenue - Expense) in Equity so Balance Sheet always balances
        $currentSurplusDeficit = bcsub($totalRevenue, $totalExpense, 2);
        $totalEquity = bcadd($baseEquityTotal, $currentSurplusDeficit, 2);
        $totalLiabilitiesAndEquity = bcadd($totalLiabilities, $totalEquity, 2);
        $variance = bcsub($totalAssets, $totalLiabilitiesAndEquity, 2);

        return [
            'report_type' => 'balance-sheet',
            'as_of_date' => $asOfDate,
            'filters' => $filter->toArray(),
            'assets' => [
                'cash_and_bank' => [
                    'items' => $cashAndBankRows,
                    'subtotal' => $cashAndBankTotal,
                ],
                'receivables' => [
                    'items' => $receivableRows,
                    'subtotal' => $receivableTotal,
                ],
                'other_assets' => [
                    'items' => $otherAssetRows,
                    'subtotal' => $otherAssetTotal,
                ],
                'total_assets' => $totalAssets,
            ],
            'liabilities' => [
                'restricted_funds' => [
                    'items' => $restrictedFundRows,
                    'subtotal' => $restrictedFundTotal,
                ],
                'unapplied_cash' => [
                    'items' => $unappliedCashRows,
                    'subtotal' => $unappliedCashTotal,
                ],
                'other_liabilities' => [
                    'items' => $otherLiabilityRows,
                    'subtotal' => $otherLiabilityTotal,
                ],
                'total_liabilities' => $totalLiabilities,
            ],
            'equity' => [
                'items' => $equityRows,
                'base_equity_total' => $baseEquityTotal,
                'current_period_revenue' => $totalRevenue,
                'current_period_expense' => $totalExpense,
                'current_period_surplus_deficit' => $currentSurplusDeficit,
                'total_equity' => $totalEquity,
            ],
            'summary' => [
                'total_assets' => $totalAssets,
                'total_liabilities' => $totalLiabilities,
                'total_equity' => $totalEquity,
                'total_liabilities_and_equity' => $totalLiabilitiesAndEquity,
                'variance' => $variance,
                'is_balanced' => bccomp($variance, '0.00', 2) === 0,
            ],
        ];
    }
}
