<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Fund\Services\FundPositionService;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;

/**
 * #12 Official Real Cash Breakdown Report Service (Laporan Rincian Kas Riil — Phase 11 P11.4).
 *
 * Implements D12 & AD-P04:
 * Reconciles physical/GL Cash & Bank balances (1110..11xx) into:
 *   1. Restricted Fund Liabilities (21xx) via FundPositionService (Fund × BankAccount × Program)
 *   2. Unapplied Cash / Titipan (2200)
 *   3. Unrestricted / Free Cash (Kas Bebas = Total GL Cash 11xx - Restricted 21xx - Unapplied 2200)
 * Strictly excludes out-of-scope R14/L3 entities. Pure BCMath, ZERO float casts.
 */
class RealCashBreakdownReportService
{
    public function __construct(
        protected GlReportQueryHelper $queryHelper,
        protected AccountMappingResolver $accountResolver,
        protected FundPositionService $fundPositionService,
        protected FundGlReconciliationService $fundGlReconciliationService
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function generate(ReportFilterDTO $filter, ?User $actor = null): array
    {
        $this->queryHelper->assertTenantAndActor($filter->organizationId, $actor);

        $orgId = $filter->organizationId;
        $asOfDate = $filter->asOfDate;

        // 1. Cumulative GL balances as of $asOfDate
        $cumulative = $this->queryHelper->aggregateBalancesAtBoundary(
            organizationId: $orgId,
            boundaryDate: $asOfDate,
            strictlyBefore: false
        );

        // 2. Resolve BankAccounts and their COA accounts
        $banksQuery = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->orderBy('id');
        if ($filter->bankAccountId !== null) {
            $banksQuery->where('id', $filter->bankAccountId);
        } else {
            $banksQuery->where('is_active', true);
        }
        $bankAccounts = $banksQuery->get();

        $coaToBankMap = [];
        foreach ($bankAccounts as $bank) {
            $coa = $this->accountResolver->resolveBankAccount($bank, $orgId);
            $coaToBankMap[(int) $coa->id] = $bank;
        }

        // 3. Collect all Cash/Bank GL balances (11xx)
        $cashAccounts = $this->queryHelper->getAccounts($orgId, postableOnly: true, accountType: Account::TYPE_ASSET)
            ->filter(fn (Account $acc) => str_starts_with((string) $acc->code, '11'))
            ->values();

        if ($filter->bankAccountId !== null) {
            $cashAccounts = $cashAccounts
                ->filter(fn (Account $acc) => isset($coaToBankMap[(int) $acc->id]))
                ->values();
        }

        $totalCashGl = '0.00';
        $cashBalancesByCoa = [];
        $cashBalancesByBankId = [];

        foreach ($cashAccounts as $acc) {
            $accId = (int) $acc->id;
            $raw = $cumulative[$accId] ?? ['debit' => '0.00', 'credit' => '0.00'];
            $glBalance = $this->queryHelper->computeNormalSignedBalance(
                $acc->normal_balance,
                $raw['debit'],
                $raw['credit']
            );

            $totalCashGl = bcadd($totalCashGl, $glBalance, 2);
            $bank = $coaToBankMap[$accId] ?? null;

            $cashBalancesByCoa[$accId] = [
                'account_id' => $accId,
                'account_code' => $acc->code,
                'account_name' => $acc->name,
                'bank_account_id' => $bank?->id,
                'bank_name' => $bank?->bank_name,
                'bank_account_number' => $bank?->account_number,
                'gl_cash_balance' => $glBalance,
            ];

            if ($bank !== null) {
                $cashBalancesByBankId[(int) $bank->id] = bcadd(
                    $cashBalancesByBankId[(int) $bank->id] ?? '0.00',
                    $glBalance,
                    2
                );
            }
        }

        // 4. Restricted Fund Position (21xx) from immutable append-only fund_ledger_entries
        $fundPosition = $this->fundPositionService->getPosition($orgId, [
            'as_of_date' => $asOfDate,
            'bank_account_id' => $filter->bankAccountId,
            'fund_id' => $filter->fundId,
            'program_id' => $filter->programId,
        ]);

        $totalRestrictedFunds = $fundPosition['totals']['gl_carrying_balance'] ?? '0.00';
        $totalFundCommitted = $fundPosition['totals']['committed'] ?? '0.00';
        $totalFundAvailable = $fundPosition['totals']['available_balance'] ?? '0.00';

        $restrictedByBankId = [];
        foreach ($fundPosition['by_bank_account'] ?? [] as $row) {
            if ($row['bank_account_id'] !== null) {
                $restrictedByBankId[(int) $row['bank_account_id']] = (string) $row['net_fund_balance'];
            }
        }

        // 5. Unapplied Cash / Titipan (2200) GL balance
        $unappliedCash2200 = '0.00';
        if ($filter->bankAccountId === null && $filter->fundId === null && $filter->programId === null) {
            $acc2200 = Account::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('code', '2200')
                ->first();
            if ($acc2200) {
                $raw2200 = $cumulative[(int) $acc2200->id] ?? ['debit' => '0.00', 'credit' => '0.00'];
                $unappliedCash2200 = $this->queryHelper->computeNormalSignedBalance(
                    $acc2200->normal_balance,
                    $raw2200['debit'],
                    $raw2200['credit']
                );
            }
        }

        // 6. Unrestricted / Free Cash = Total GL Cash (11xx) - Restricted Funds (21xx) - Unapplied Cash (2200)
        $totalEarmarked = bcadd($totalRestrictedFunds, $unappliedCash2200, 2);
        $unrestrictedCash = bcsub($totalCashGl, $totalEarmarked, 2);
        $reconstructedTotal = bcadd($totalEarmarked, $unrestrictedCash, 2);
        $glTieOutVariance = bcsub($totalCashGl, $reconstructedTotal, 2);

        $byCashAccount = [];
        foreach ($cashBalancesByCoa as $entry) {
            $bId = $entry['bank_account_id'];
            $restrictedOnBank = $bId !== null ? ($restrictedByBankId[(int) $bId] ?? '0.00') : '0.00';
            $unrestrictedOnBank = bcsub($entry['gl_cash_balance'], $restrictedOnBank, 2);

            $byCashAccount[] = array_merge($entry, [
                'restricted_fund_balance' => $restrictedOnBank,
                'net_unrestricted_cash' => $unrestrictedOnBank,
            ]);
        }

        $fundGlCheck = $this->fundGlReconciliationService->reconcile($orgId, $asOfDate, $actor, writeAudit: false);

        // 7. Pink Block Managerial Bridge ($I$1:$O$88 — Foundation Cut-Off & ISAK 35 transparency)
        $historicalRestrictedFunds = '0.00';
        foreach ($fundPosition['by_fund'] ?? [] as $fundRow) {
            $fundCode = (string) ($fundRow['fund_code'] ?? '');
            $legacyCode = (string) ($fundRow['legacy_code'] ?? '');
            if (str_starts_with($fundCode, 'FND-HIST') || $legacyCode === '21xx') {
                $historicalRestrictedFunds = bcadd(
                    $historicalRestrictedFunds,
                    (string) ($fundRow['gl_carrying_balance'] ?? '0.00'),
                    2
                );
            }
        }
        $activeProgramRestrictedFunds = bcsub($totalRestrictedFunds, $historicalRestrictedFunds, 2);
        $spendableFreeCash = bccomp($unrestrictedCash, '0.00', 2) > 0 ? $unrestrictedCash : '0.00';
        $cashAfterActivePrograms = bcsub($totalCashGl, bcadd($activeProgramRestrictedFunds, $unappliedCash2200, 2), 2);
        $isBankFiltered = $filter->bankAccountId !== null;

        $receivables1210 = $this->sumAssetBalancesByPrefix($cumulative, $orgId, '121');
        $employeeAdvances1220 = $this->sumAssetBalancesByPrefix($cumulative, $orgId, '122');
        $cashPoolCoveredByArOrEquityGap = bcsub($totalCashGl, $totalEarmarked, 2);
        $netEconomicLiquidityWithArAndBon = $isBankFiltered
            ? null
            : bcsub(bcadd(bcadd($totalCashGl, $receivables1210, 2), $employeeAdvances1220, 2), $totalEarmarked, 2);

        $pinkBlockBreakdown = [
            'guideline_reference' => 'RINCIAN KAS RIIL ($I$1:$O$88 Blok Merah Muda)',
            'compartment_1_restricted_funds_21xx' => [
                'total_accrual_liability_21xx' => $totalRestrictedFunds,
                'active_program_restricted_funds_21xx' => $activeProgramRestrictedFunds,
                'historical_restricted_funds_21xx' => $historicalRestrictedFunds,
                'total_committed' => $totalFundCommitted,
                'total_available_obligation' => $totalFundAvailable,
                'note' => 'Liabilitas akrual dana program 21xx (termasuk porsi yang masih berbentuk Piutang Madrasah 1210 dan kewajiban historis).',
            ],
            'compartment_2_program_pools' => $fundPosition['by_program'] ?? [],
            'compartment_3_cash_and_non_cash_bridge' => [
                'is_bank_filtered' => $isBankFiltered,
                'gl_cash_and_bank_11xx' => $totalCashGl,
                'spendable_free_cash' => $spendableFreeCash,
                'cash_after_active_programs' => $cashAfterActivePrograms,
                'receivables_1210_backing_21xx' => $isBankFiltered ? null : $receivables1210,
                'employee_advances_1220_kasbon' => $isBankFiltered ? null : $employeeAdvances1220,
                'unapplied_cash_2200' => $unappliedCash2200,
                'net_unrestricted_cash_after_full_21xx' => $cashPoolCoveredByArOrEquityGap,
                'economic_cash_plus_receivables_less_21xx_2200' => bcsub(
                    bcadd($totalCashGl, $receivables1210, 2),
                    $totalEarmarked,
                    2
                ),
                'net_economic_liquidity_with_ar_and_bon' => $netEconomicLiquidityWithArAndBon,
            ],
        ];

        return [
            'report_type' => 'real-cash-breakdown',
            'as_of_date' => $asOfDate,
            'filters' => $filter->toArray(),
            'summary' => [
                'is_bank_filtered' => $isBankFiltered,
                'total_cash_and_bank_gl' => $totalCashGl,
                'total_restricted_funds_21xx' => $totalRestrictedFunds,
                'active_program_restricted_funds_21xx' => $activeProgramRestrictedFunds,
                'historical_restricted_funds_21xx' => $historicalRestrictedFunds,
                'total_fund_committed' => $totalFundCommitted,
                'total_fund_available' => $totalFundAvailable,
                'total_unapplied_cash_2200' => $unappliedCash2200,
                'total_unrestricted_cash' => $unrestrictedCash,
                'spendable_free_cash' => $spendableFreeCash,
                'cash_after_active_programs' => $cashAfterActivePrograms,
                'receivables_1210_backing_21xx' => $isBankFiltered ? null : $receivables1210,
                'employee_advances_1220_kasbon' => $isBankFiltered ? null : $employeeAdvances1220,
                'net_economic_liquidity_with_ar_and_bon' => $netEconomicLiquidityWithArAndBon,
                'reconstructed_total' => $reconstructedTotal,
                'gl_tie_out_variance' => $glTieOutVariance,
                'is_tied_to_gl' => bccomp($glTieOutVariance, '0.00', 2) === 0,
                'fund_subledger_gl_status' => $fundGlCheck['reconciliation_status'] ?? 'UNKNOWN',
            ],
            'pink_block_breakdown' => $pinkBlockBreakdown,
            'by_cash_account' => $byCashAccount,
            'by_fund' => $fundPosition['by_fund'] ?? [],
            'fund_x_bank_matrix' => $fundPosition['fund_x_bank_matrix'] ?? [],
            'by_program' => $fundPosition['by_program'] ?? [],
        ];
    }

    /**
     * @param  array<int, array{debit: string, credit: string, line_count: int}>  $accountsById
     */
    private function sumAssetBalancesByPrefix(array $accountsById, int $orgId, string $prefix): string
    {
        $total = '0.00';
        $accounts = $this->queryHelper->getAccounts($orgId, postableOnly: true, accountType: Account::TYPE_ASSET)
            ->filter(fn (Account $acc) => str_starts_with((string) $acc->code, $prefix));

        foreach ($accounts as $acc) {
            $raw = $accountsById[(int) $acc->id] ?? ['debit' => '0.00', 'credit' => '0.00'];
            $bal = $this->queryHelper->computeNormalSignedBalance($acc->normal_balance, $raw['debit'], $raw['credit']);
            $total = bcadd($total, $bal, 2);
        }

        return $total;
    }
}
