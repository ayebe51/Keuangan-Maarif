<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Enums\CashFlowSection;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * #11 Cash Flow Statement Report Service (Laporan Arus Kas — Phase 11 P11.3).
 *
 * Implements D10 & AD-P03 custom classification for LP Ma'arif NU:
 * - Operating Inflows & Outflows
 * - Restricted Fund / Program Cash Flows (21xx)
 * - Inter-Account Cash/Bank Transfers (net 0.00 org-wide, exact signed delta when filtered to 1 bank)
 * Strictly ties Opening Cash + Net Cash Change === Ending Cash GL (11xx) in pure BCMath.
 */
class CashFlowReportService
{
    public function __construct(
        protected GlReportQueryHelper $queryHelper,
        protected AccountMappingResolver $accountResolver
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

        $allCashCoaIds = $this->queryHelper->getCashBankAccountIds($orgId);
        $targetCashCoaIds = $allCashCoaIds;
        $bankCoaId = null;

        if ($filter->bankAccountId !== null) {
            $coa = $this->accountResolver->resolveBankAccount($filter->bankAccountId, $orgId);
            $bankCoaId = (int) $coa->id;
            $targetCashCoaIds = [$bankCoaId];
        }

        // 1. Opening Cash Balance (entries strictly before dateFrom + opening_balance dated on dateFrom)
        $openingCash = '0.00';
        if ($dateFrom !== null && ! empty($targetCashCoaIds)) {
            $openQuery = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_entries.organization_id', $orgId)
                ->where('journal_lines.organization_id', $orgId)
                ->whereIn('journal_entries.status', $this->queryHelper->postedStatuses())
                ->whereIn('journal_lines.account_id', $targetCashCoaIds);

            GlReportQueryHelper::scopeOpeningBoundary($openQuery, $dateFrom, strictlyBefore: true);

            if ($filter->bankAccountId !== null) {
                $openQuery->where(function ($q) use ($filter) {
                    $q->whereNull('journal_lines.bank_account_id')
                        ->orWhere('journal_lines.bank_account_id', $filter->bankAccountId);
                });
            }

            foreach ($openQuery->select('journal_lines.debit', 'journal_lines.credit')->get() as $row) {
                $delta = bcsub(Money::of($row->debit)->getAmount(), Money::of($row->credit)->getAmount(), 2);
                $openingCash = bcadd($openingCash, $delta, 2);
            }
        }

        // 2. Load posted/reversed entries in [dateFrom, dateTo] excluding opening_balance on dateFrom
        $entryIds = [];
        if (! empty($targetCashCoaIds)) {
            $activityQuery = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_entries.organization_id', $orgId)
                ->where('journal_lines.organization_id', $orgId)
                ->whereIn('journal_entries.status', $this->queryHelper->postedStatuses())
                ->whereIn('journal_lines.account_id', $targetCashCoaIds);

            GlReportQueryHelper::scopePeriodActivity($activityQuery, $dateFrom, $dateTo);

            if ($filter->bankAccountId !== null) {
                $activityQuery->where(function ($sub) use ($filter) {
                    $sub->whereNull('journal_lines.bank_account_id')
                        ->orWhere('journal_lines.bank_account_id', $filter->bankAccountId);
                });
            }

            $entryIds = $activityQuery
                ->distinct()
                ->orderBy('journal_entries.id')
                ->pluck('journal_entries.id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $entries = empty($entryIds)
            ? collect()
            : JournalEntry::withoutGlobalScopes()
                ->with([
                    'lines.account:id,code,name,account_type,cash_flow_section',
                    'businessTransaction.transactionCategory:id,code,name,cash_flow_section',
                ])
                ->whereIn('id', $entryIds)
                ->orderBy('entry_date')
                ->orderBy('id')
                ->get();

        $allCashLookup = array_flip($allCashCoaIds);
        $targetCashLookup = array_flip($targetCashCoaIds);

        $sections = [
            CashFlowSection::OPERATING_IN->value => ['items' => [], 'total' => '0.00'],
            CashFlowSection::OPERATING_OUT->value => ['items' => [], 'total' => '0.00'],
            CashFlowSection::RESTRICTED_FUND->value => ['items' => [], 'total' => '0.00'],
            CashFlowSection::TRANSFER->value => ['items' => [], 'total' => '0.00'],
        ];

        $totalInflows = '0.00';
        $totalOutflows = '0.00';
        $transferVolume = '0.00';

        foreach ($entries as $entry) {
            $targetCashDelta = '0.00';
            $cashInEntry = '0.00';
            $cashOutEntry = '0.00';
            $contraAccounts = [];
            $allLinesAreCash = true;

            foreach ($entry->lines as $line) {
                $accId = (int) $line->account_id;
                $dr = Money::of($line->debit)->getAmount();
                $cr = Money::of($line->credit)->getAmount();

                $matchesTargetBank = isset($targetCashLookup[$accId]) && (
                    $filter->bankAccountId === null
                    || $line->bank_account_id === null
                    || (int) $line->bank_account_id === $filter->bankAccountId
                );

                if ($matchesTargetBank) {
                    $targetCashDelta = bcadd($targetCashDelta, bcsub($dr, $cr, 2), 2);
                    $cashInEntry = bcadd($cashInEntry, $dr, 2);
                    $cashOutEntry = bcadd($cashOutEntry, $cr, 2);
                }

                if (! isset($allCashLookup[$accId])) {
                    $allLinesAreCash = false;
                    if ($line->account) {
                        $contraAccounts[] = $line->account;
                    }
                }
            }

            if ($allLinesAreCash) {
                // Inter-account cash/bank transfer
                $transferVolume = bcadd($transferVolume, $cashInEntry, 2);
                $sections[CashFlowSection::TRANSFER->value]['total'] = bcadd(
                    $sections[CashFlowSection::TRANSFER->value]['total'],
                    $targetCashDelta,
                    2
                );
                $sections[CashFlowSection::TRANSFER->value]['items'][] = [
                    'journal_entry_id' => $entry->id,
                    'entry_number' => $entry->entry_number,
                    'entry_date' => $entry->entry_date?->format('Y-m-d'),
                    'entry_type' => $entry->entry_type,
                    'description' => $entry->description,
                    'contra_accounts' => ['Kas/Bank Internal'],
                    'cash_in' => $cashInEntry,
                    'cash_out' => $cashOutEntry,
                    'net_amount' => $targetCashDelta,
                ];

                continue;
            }

            $sectionKey = $this->resolveSection($entry, $contraAccounts, $targetCashDelta);

            if (bccomp($targetCashDelta, '0.00', 2) >= 0) {
                $totalInflows = bcadd($totalInflows, $targetCashDelta, 2);
            } else {
                $totalOutflows = bcadd($totalOutflows, bcsub('0.00', $targetCashDelta, 2), 2);
            }

            $sections[$sectionKey]['total'] = bcadd($sections[$sectionKey]['total'], $targetCashDelta, 2);
            $sections[$sectionKey]['items'][] = [
                'journal_entry_id' => $entry->id,
                'entry_number' => $entry->entry_number,
                'entry_date' => $entry->entry_date?->format('Y-m-d'),
                'entry_type' => $entry->entry_type,
                'description' => $entry->description,
                'contra_accounts' => array_values(array_unique(array_map(
                    fn (Account $acc) => "{$acc->code} - {$acc->name}",
                    $contraAccounts
                ))),
                'cash_in' => $cashInEntry,
                'cash_out' => $cashOutEntry,
                'net_amount' => $targetCashDelta,
            ];
        }

        $operatingNet = bcadd(
            $sections[CashFlowSection::OPERATING_IN->value]['total'],
            $sections[CashFlowSection::OPERATING_OUT->value]['total'],
            2
        );
        $restrictedFundNet = $sections[CashFlowSection::RESTRICTED_FUND->value]['total'];
        $transferNet = $sections[CashFlowSection::TRANSFER->value]['total'];

        $netCashChange = bcadd(bcadd($operatingNet, $restrictedFundNet, 2), $transferNet, 2);
        $computedEndingCash = bcadd($openingCash, $netCashChange, 2);

        // Authoritative GL Ending Cash Balance up to $dateTo
        $glEndingCash = '0.00';
        if (! empty($targetCashCoaIds)) {
            $endQuery = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_entries.organization_id', $orgId)
                ->where('journal_lines.organization_id', $orgId)
                ->whereIn('journal_entries.status', $this->queryHelper->postedStatuses())
                ->where('journal_entries.entry_date', '<=', $dateTo)
                ->whereIn('journal_lines.account_id', $targetCashCoaIds);

            if ($filter->bankAccountId !== null) {
                $endQuery->where(function ($q) use ($filter) {
                    $q->whereNull('journal_lines.bank_account_id')
                        ->orWhere('journal_lines.bank_account_id', $filter->bankAccountId);
                });
            }

            foreach ($endQuery->select('journal_lines.debit', 'journal_lines.credit')->get() as $row) {
                $delta = bcsub(Money::of($row->debit)->getAmount(), Money::of($row->credit)->getAmount(), 2);
                $glEndingCash = bcadd($glEndingCash, $delta, 2);
            }
        }

        $variance = bcsub($computedEndingCash, $glEndingCash, 2);

        return [
            'report_type' => 'cash-flow',
            'filters' => $filter->toArray(),
            'sections' => [
                'operating_inflows' => $sections[CashFlowSection::OPERATING_IN->value],
                'operating_outflows' => $sections[CashFlowSection::OPERATING_OUT->value],
                'operating_net' => $operatingNet,
                'restricted_fund_flows' => $sections[CashFlowSection::RESTRICTED_FUND->value],
                'inter_account_transfers' => array_merge(
                    $sections[CashFlowSection::TRANSFER->value],
                    ['gross_transfer_volume' => $transferVolume]
                ),
            ],
            'summary' => [
                'opening_cash_balance' => $openingCash,
                'total_inflows' => $totalInflows,
                'total_outflows' => $totalOutflows,
                'operating_net' => $operatingNet,
                'restricted_fund_net' => $restrictedFundNet,
                'transfer_net' => $transferNet,
                'net_cash_change' => $netCashChange,
                'computed_ending_cash_balance' => $computedEndingCash,
                'gl_ending_cash_balance' => $glEndingCash,
                'variance' => $variance,
                'is_reconciled_to_gl' => bccomp($variance, '0.00', 2) === 0,
            ],
        ];
    }

    /**
     * @param  array<int, Account>  $contraAccounts
     */
    private function resolveSection(JournalEntry $entry, array $contraAccounts, string $netCashDelta): string
    {
        // 1. Explicit TransactionCategory cash_flow_section
        $catSection = $entry->businessTransaction?->transactionCategory?->cash_flow_section;
        if (is_string($catSection) && in_array($catSection, [
            CashFlowSection::OPERATING_IN->value,
            CashFlowSection::OPERATING_OUT->value,
            CashFlowSection::RESTRICTED_FUND->value,
            CashFlowSection::TRANSFER->value,
        ], true)) {
            return $catSection;
        }

        // 2. Explicit contra Account cash_flow_section
        foreach ($contraAccounts as $acc) {
            if (is_string($acc->cash_flow_section) && in_array($acc->cash_flow_section, [
                CashFlowSection::OPERATING_IN->value,
                CashFlowSection::OPERATING_OUT->value,
                CashFlowSection::RESTRICTED_FUND->value,
                CashFlowSection::TRANSFER->value,
            ], true)) {
                return $acc->cash_flow_section;
            }
        }

        // 3. Deterministic accounting rule (AD-P03): 21xx Fund Liability -> restricted_fund
        foreach ($contraAccounts as $acc) {
            if (str_starts_with((string) $acc->code, '21')) {
                return CashFlowSection::RESTRICTED_FUND->value;
            }
        }

        return bccomp($netCashDelta, '0.00', 2) >= 0
            ? CashFlowSection::OPERATING_IN->value
            : CashFlowSection::OPERATING_OUT->value;
    }
}
