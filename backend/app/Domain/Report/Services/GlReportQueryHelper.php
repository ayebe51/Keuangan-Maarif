<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountMapping;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pure BCMath Read-Only General Ledger Query Helper (Phase 11).
 *
 * Strictly aggregates only POSTED and REVERSED journal entries (reversal entries carry offsetting
 * opposite-side lines as POSTED), uses Money/BCMath with ZERO floating-point casts, and enforces
 * tenant isolation on every query.
 */
class GlReportQueryHelper
{
    /**
     * @return list<string>
     */
    public function postedStatuses(): array
    {
        return [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED];
    }

    public function assertTenantAndActor(int $organizationId, ?User $actor = null): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Akses lintas tenant ditolak untuk organisasi #{$organizationId}.");
        }

        if ($actor !== null) {
            if (! $actor->is_active) {
                throw new CrossTenantViolationException("User #{$actor->id} tidak aktif.");
            }

            if (! $actor->isSuperAdmin() && $actor->organization_id !== null && (int) $actor->organization_id !== $organizationId) {
                throw new CrossTenantViolationException("User #{$actor->id} tidak terikat pada organisasi #{$organizationId}.");
            }
        }
    }

    /**
     * @return Collection<int, Account>
     */
    public function getAccounts(int $organizationId, bool $postableOnly = false, ?string $accountType = null): Collection
    {
        $query = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->orderBy('sort_order')
            ->orderBy('code');

        if ($postableOnly) {
            $query->where('is_postable', true);
        }

        if ($accountType !== null && $accountType !== '') {
            $query->where('account_type', $accountType);
        }

        return $query->get();
    }

    /**
     * Resolves all COA account IDs representing Cash & Bank (11xx + BankAccount mappings).
     *
     * @return list<int>
     */
    public function getCashBankAccountIds(int $organizationId): array
    {
        $prefix11Ids = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_postable', true)
            ->where('account_type', Account::TYPE_ASSET)
            ->where('code', 'LIKE', '11%')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $directBankCoaIds = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereNotNull('account_id')
            ->pluck('account_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $mappedBankCoaIds = AccountMapping::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('mapping_type', AccountMapping::TYPE_BANK_ACCOUNT)
            ->where('is_active', true)
            ->pluck('account_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge($prefix11Ids, $directBankCoaIds, $mappedBankCoaIds)));
    }

    /**
     * Aggregates posted/reversed debit & credit totals per account within optional [dateFrom, dateTo].
     *
     * @param array{
     *     bank_account_id?: int|null,
     *     counterparty_id?: int|null,
     *     fund_id?: int|null,
     *     program_id?: int|null,
     *     entry_type?: string|null
     * } $dimensionFilters
     * @return array<int, array{debit: string, credit: string, line_count: int}>
     */
    public function aggregateAccountActivity(
        int $organizationId,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?int $accountId = null,
        array $dimensionFilters = []
    ): array {
        $query = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $organizationId)
            ->where('journal_lines.organization_id', $organizationId)
            ->whereIn('journal_entries.status', $this->postedStatuses());

        if ($dateFrom !== null) {
            $query->where('journal_entries.entry_date', '>=', $dateFrom);
        }
        if ($dateTo !== null) {
            $query->where('journal_entries.entry_date', '<=', $dateTo);
        }
        if ($accountId !== null) {
            $query->where('journal_lines.account_id', $accountId);
        }

        $this->applyDimensionFilters($query, $dimensionFilters);

        $rows = $query
            ->select('journal_lines.account_id', 'journal_lines.debit', 'journal_lines.credit')
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $accId = (int) $row->account_id;
            if (! isset($totals[$accId])) {
                $totals[$accId] = ['debit' => '0.00', 'credit' => '0.00', 'line_count' => 0];
            }
            $totals[$accId]['debit'] = bcadd($totals[$accId]['debit'], Money::of($row->debit)->getAmount(), 2);
            $totals[$accId]['credit'] = bcadd($totals[$accId]['credit'], Money::of($row->credit)->getAmount(), 2);
            $totals[$accId]['line_count']++;
        }

        return $totals;
    }

    /**
     * Aggregates posted/reversed debit & credit totals per account up to (or strictly before) $boundaryDate.
     *
     * @param  array<string, mixed>  $dimensionFilters
     * @return array<int, array{debit: string, credit: string, line_count: int}>
     */
    public function aggregateBalancesAtBoundary(
        int $organizationId,
        string $boundaryDate,
        bool $strictlyBefore = false,
        ?int $accountId = null,
        array $dimensionFilters = []
    ): array {
        $query = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $organizationId)
            ->where('journal_lines.organization_id', $organizationId)
            ->whereIn('journal_entries.status', $this->postedStatuses())
            ->where('journal_entries.entry_date', $strictlyBefore ? '<' : '<=', $boundaryDate);

        if ($accountId !== null) {
            $query->where('journal_lines.account_id', $accountId);
        }

        $this->applyDimensionFilters($query, $dimensionFilters);

        $rows = $query
            ->select('journal_lines.account_id', 'journal_lines.debit', 'journal_lines.credit')
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $accId = (int) $row->account_id;
            if (! isset($totals[$accId])) {
                $totals[$accId] = ['debit' => '0.00', 'credit' => '0.00', 'line_count' => 0];
            }
            $totals[$accId]['debit'] = bcadd($totals[$accId]['debit'], Money::of($row->debit)->getAmount(), 2);
            $totals[$accId]['credit'] = bcadd($totals[$accId]['credit'], Money::of($row->credit)->getAmount(), 2);
            $totals[$accId]['line_count']++;
        }

        return $totals;
    }

    public function computeNormalSignedBalance(string $normalBalance, string $debit, string $credit): string
    {
        $dr = Money::of($debit)->getAmount();
        $cr = Money::of($credit)->getAmount();

        return $normalBalance === Account::BALANCE_CREDIT
            ? bcsub($cr, $dr, 2)
            : bcsub($dr, $cr, 2);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyDimensionFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['bank_account_id'])) {
            $query->where('journal_lines.bank_account_id', (int) $filters['bank_account_id']);
        }
        if (! empty($filters['counterparty_id'])) {
            $query->where('journal_lines.counterparty_id', (int) $filters['counterparty_id']);
        }
        if (! empty($filters['fund_id'])) {
            $query->where('journal_lines.fund_id', (int) $filters['fund_id']);
        }
        if (! empty($filters['program_id'])) {
            $query->where('journal_lines.program_id', (int) $filters['program_id']);
        }
        if (! empty($filters['entry_type'])) {
            $query->where('journal_entries.entry_type', (string) $filters['entry_type']);
        }
    }
}
