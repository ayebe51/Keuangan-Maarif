<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Models\OpeningBalanceSource;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Models\FundReturn;
use App\Domain\Fund\Services\FundPositionService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Payroll\Models\PayrollDisbursement;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Reconciliation\Models\ReconciliationItem;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Exceptions\InvalidReportFilterException;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Unified Forensic Drill-Down Engine (Phase 11 P11.5).
 *
 * Traces any report figure across 4 canonical audit levels:
 *   Level 1: Report Target (account | fund | receivable)
 *   Level 2: Posted/Reversed JournalEntry & JournalLine records
 *   Level 3: Canonical Domain Sources (JournalEntrySource -> BusinessTransaction / Fund* / Receivable* / ReconciliationItem)
 *   Level 4: Bank Statement & Raw Import Row (BankTransaction -> BankRawSource / BankImport)
 *
 * Strictly enforces tenant ownership at every node, excludes DRAFT journals, uses batched queries
 * (N+1 safe), and executes all monetary math via pure BCMath with ZERO floating-point casts.
 */
class ReportDrillDownService
{
    public const TARGET_ACCOUNT = 'account';

    public const TARGET_JOURNAL_ENTRY = 'journal_entry';

    public const TARGET_JOURNAL_LINE = 'journal_line';

    public const TARGET_BANK_TRANSACTION = 'bank_transaction';

    public const TARGET_FUND = 'fund';

    public const TARGET_RECEIVABLE = 'receivable';

    /**
     * @var list<string>
     */
    public const SUPPORTED_TARGETS = [
        self::TARGET_ACCOUNT,
        self::TARGET_JOURNAL_ENTRY,
        self::TARGET_JOURNAL_LINE,
        self::TARGET_BANK_TRANSACTION,
        self::TARGET_FUND,
        self::TARGET_RECEIVABLE,
    ];

    public function __construct(
        protected GlReportQueryHelper $queryHelper,
        protected FundPositionService $fundPositionService
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function drillDown(
        ReportFilterDTO $filter,
        string $targetType,
        int $targetId,
        ?User $actor = null
    ): array {
        $this->queryHelper->assertTenantAndActor($filter->organizationId, $actor);

        $normalizedType = strtolower(trim($targetType));
        if (! in_array($normalizedType, self::SUPPORTED_TARGETS, true)) {
            throw new InvalidReportFilterException(
                "Target drill-down '{$targetType}' tidak didukung. Gunakan: ".implode(', ', self::SUPPORTED_TARGETS).'.'
            );
        }

        if ($targetId <= 0) {
            throw new InvalidReportFilterException('target_id wajib berupa bilangan bulat positif.');
        }

        return match ($normalizedType) {
            self::TARGET_ACCOUNT => $this->drillAccount($filter, $targetId),
            self::TARGET_JOURNAL_ENTRY => $this->drillJournalEntry($filter, $targetId),
            self::TARGET_JOURNAL_LINE => $this->drillJournalLine($filter, $targetId),
            self::TARGET_BANK_TRANSACTION => $this->drillBankTransaction($filter, $targetId),
            self::TARGET_FUND => $this->drillFund($filter, $targetId),
            self::TARGET_RECEIVABLE => $this->drillReceivable($filter, $targetId),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function drillAccount(ReportFilterDTO $filter, int $accountId): array
    {
        $orgId = $filter->organizationId;
        $account = $this->findTenantRecordOrFail(Account::class, $accountId, $orgId, 'Account');

        $dateFrom = $filter->dateFrom;
        $dateTo = $filter->dateTo ?? $filter->asOfDate;

        $dimensionFilters = [
            'bank_account_id' => $filter->bankAccountId,
            'counterparty_id' => $filter->counterpartyId,
            'fund_id' => $filter->fundId,
            'program_id' => $filter->programId,
            'entry_type' => $filter->entryType,
        ];

        $openingRaw = $dateFrom !== null
            ? ($this->queryHelper->aggregateBalancesAtBoundary(
                organizationId: $orgId,
                boundaryDate: $dateFrom,
                strictlyBefore: true,
                accountId: $accountId,
                dimensionFilters: $dimensionFilters
            )[$accountId] ?? ['debit' => '0.00', 'credit' => '0.00'])
            : ['debit' => '0.00', 'credit' => '0.00'];

        $openingBalance = $this->queryHelper->computeNormalSignedBalance(
            $account->normal_balance,
            $openingRaw['debit'],
            $openingRaw['credit']
        );

        $linesQuery = JournalLine::withoutGlobalScopes()
            ->with([
                'journalEntry' => fn ($q) => $q->with([
                    'sources',
                    'fiscalPeriod:id,code,name',
                    'postedBy:id,name,email',
                ]),
                'program:id,code,name',
            ])
            ->where('organization_id', $orgId)
            ->where('account_id', $accountId)
            ->whereHas('journalEntry', function ($q) use ($orgId, $dateFrom, $dateTo, $filter) {
                $q->where('organization_id', $orgId)
                    ->whereIn('status', $this->queryHelper->postedStatuses())
                    ->where('entry_date', '<=', $dateTo);

                if ($dateFrom !== null) {
                    $q->where('entry_date', '>=', $dateFrom);
                }
                if ($filter->entryType !== null) {
                    $q->where('entry_type', $filter->entryType);
                }
            });

        if ($filter->bankAccountId !== null) {
            $linesQuery->where('bank_account_id', $filter->bankAccountId);
        }
        if ($filter->counterpartyId !== null) {
            $linesQuery->where('counterparty_id', $filter->counterpartyId);
        }
        if ($filter->fundId !== null) {
            $linesQuery->where('fund_id', $filter->fundId);
        }
        if ($filter->programId !== null) {
            $linesQuery->where('program_id', $filter->programId);
        }

        $lines = $linesQuery
            ->get()
            ->sortBy(fn (JournalLine $line) => sprintf(
                '%s-%010d-%05d-%010d',
                $line->journalEntry?->entry_date?->format('Y-m-d') ?? '9999-12-31',
                $line->journal_entry_id,
                $line->line_number,
                $line->id
            ))
            ->values();

        $entries = $lines->pluck('journalEntry')->filter()->unique('id')->values();
        $resolvedEvidenceByEntry = $this->batchResolveJournalEvidence($orgId, $entries);

        $running = $openingBalance;
        $periodDebit = '0.00';
        $periodCredit = '0.00';
        $traceRows = [];

        foreach ($lines as $line) {
            $dr = Money::of($line->debit)->getAmount();
            $cr = Money::of($line->credit)->getAmount();
            $periodDebit = bcadd($periodDebit, $dr, 2);
            $periodCredit = bcadd($periodCredit, $cr, 2);

            $delta = $account->normal_balance === Account::BALANCE_CREDIT
                ? bcsub($cr, $dr, 2)
                : bcsub($dr, $cr, 2);
            $running = bcadd($running, $delta, 2);

            $entry = $line->journalEntry;
            $traceRows[] = [
                'journal_line_id' => $line->id,
                'line_number' => $line->line_number,
                'debit' => $dr,
                'credit' => $cr,
                'running_balance' => $running,
                'description' => $line->description,
                'bank_account_id' => $line->bank_account_id,
                'counterparty_id' => $line->counterparty_id,
                'fund_id' => $line->fund_id,
                'program_id' => $line->program_id,
                'journal_entry' => $entry ? $this->formatEntrySummary($entry) : null,
                'evidence_chain' => $entry ? ($resolvedEvidenceByEntry[(int) $entry->id] ?? []) : [],
            ];
        }

        return [
            'target_type' => self::TARGET_ACCOUNT,
            'target_id' => $account->id,
            'filters' => $filter->toArray(),
            'account' => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'account_type' => $account->account_type,
                'normal_balance' => $account->normal_balance,
                'opening_balance' => $openingBalance,
                'period_debit' => $periodDebit,
                'period_credit' => $periodCredit,
                'ending_balance' => $running,
            ],
            'movements_count' => count($traceRows),
            'movements' => $traceRows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function drillJournalEntry(ReportFilterDTO $filter, int $journalEntryId): array
    {
        $orgId = $filter->organizationId;
        $entry = $this->findTenantRecordOrFail(JournalEntry::class, $journalEntryId, $orgId, 'JournalEntry');

        if ($entry->isDraft()) {
            throw new InvalidReportFilterException(
                "Jurnal #{$entry->entry_number} berstatus draft dan tidak tersedia pada drill-down laporan resmi."
            );
        }

        $entry->load([
            'lines' => fn ($q) => $q->with([
                'account:id,code,name,account_type,normal_balance',
                'program:id,code,name',
            ])->orderBy('line_number'),
            'sources',
            'fiscalPeriod:id,code,name',
            'postedBy:id,name,email',
            'createdBy:id,name,email',
            'reversedEntry:id,entry_number,entry_date,status',
        ]);

        $evidenceByEntry = $this->batchResolveJournalEvidence($orgId, collect([$entry]));

        $totalDebit = '0.00';
        $totalCredit = '0.00';
        $formattedLines = [];

        foreach ($entry->lines as $line) {
            if ((int) $line->organization_id !== $orgId) {
                throw new CrossTenantViolationException("JournalLine #{$line->id} berada di organisasi lain.");
            }
            $dr = Money::of($line->debit)->getAmount();
            $cr = Money::of($line->credit)->getAmount();
            $totalDebit = bcadd($totalDebit, $dr, 2);
            $totalCredit = bcadd($totalCredit, $cr, 2);

            $formattedLines[] = [
                'id' => $line->id,
                'line_number' => $line->line_number,
                'account_id' => $line->account_id,
                'account_code' => $line->account?->code,
                'account_name' => $line->account?->name,
                'debit' => $dr,
                'credit' => $cr,
                'description' => $line->description,
                'bank_account_id' => $line->bank_account_id,
                'counterparty_id' => $line->counterparty_id,
                'fund_id' => $line->fund_id,
                'program_id' => $line->program_id,
                'receivable_id' => $line->receivable_id,
            ];
        }

        $reversedBy = JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('reversed_entry_id', $entry->id)
            ->first(['id', 'entry_number', 'entry_date', 'status']);

        return [
            'target_type' => self::TARGET_JOURNAL_ENTRY,
            'target_id' => $entry->id,
            'filters' => $filter->toArray(),
            'journal_entry' => array_merge($this->formatEntrySummary($entry), [
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'is_balanced' => bccomp($totalDebit, $totalCredit, 2) === 0,
                'reversed_entry' => $entry->reversedEntry ? [
                    'id' => $entry->reversedEntry->id,
                    'entry_number' => $entry->reversedEntry->entry_number,
                    'entry_date' => $entry->reversedEntry->entry_date?->format('Y-m-d'),
                    'status' => $entry->reversedEntry->status,
                ] : null,
                'reversed_by' => $reversedBy ? [
                    'id' => $reversedBy->id,
                    'entry_number' => $reversedBy->entry_number,
                    'entry_date' => $reversedBy->entry_date?->format('Y-m-d'),
                    'status' => $reversedBy->status,
                ] : null,
            ]),
            'lines' => $formattedLines,
            'evidence_chain' => $evidenceByEntry[(int) $entry->id] ?? [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function drillJournalLine(ReportFilterDTO $filter, int $journalLineId): array
    {
        $orgId = $filter->organizationId;
        $line = $this->findTenantRecordOrFail(JournalLine::class, $journalLineId, $orgId, 'JournalLine');

        $entryDrill = $this->drillJournalEntry($filter, (int) $line->journal_entry_id);

        $focusedLine = collect($entryDrill['lines'] ?? [])->firstWhere('id', $line->id);

        return [
            'target_type' => self::TARGET_JOURNAL_LINE,
            'target_id' => $line->id,
            'filters' => $filter->toArray(),
            'focused_line' => $focusedLine,
            'journal_entry' => $entryDrill['journal_entry'],
            'sibling_lines' => $entryDrill['lines'],
            'evidence_chain' => $entryDrill['evidence_chain'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function drillBankTransaction(ReportFilterDTO $filter, int $bankTxId): array
    {
        $orgId = $filter->organizationId;
        $btx = $this->findTenantRecordOrFail(BankTransaction::class, $bankTxId, $orgId, 'BankTransaction');

        $btx->load([
            'bankAccount:id,organization_id,bank_name,account_number,account_name',
            'bankImport:id,organization_id,filename,file_hash,format,created_at',
            'rawSource:id,organization_id,bank_import_id,source_file,source_sheet,source_row,raw_data,row_fingerprint,status',
            'counterparty:id,organization_id,code,name',
            'businessTransaction' => fn ($q) => $q->with([
                'transactionCategory:id,code,name,cash_flow_section',
                'targetAccount:id,code,name',
                'fund:id,code,name',
            ]),
            'reconciliationItems' => fn ($q) => $q->with('reconciliation:id,reconciliation_number,reconciliation_date,status'),
        ]);

        // Assert child tenant boundaries explicitly
        if ($btx->rawSource && (int) $btx->rawSource->organization_id !== $orgId) {
            throw new CrossTenantViolationException("BankRawSource #{$btx->rawSource->id} berada di organisasi lain.");
        }
        if ($btx->businessTransaction && (int) $btx->businessTransaction->organization_id !== $orgId) {
            throw new CrossTenantViolationException("BusinessTransaction #{$btx->businessTransaction->id} berada di organisasi lain.");
        }

        // Collect all linked posted/reversed JournalEntries via BusinessTransaction or JournalEntrySource
        $bt = $btx->businessTransaction;
        $entryIds = [];
        if ($bt !== null) {
            if ($bt->posted_journal_entry_id !== null) {
                $entryIds[] = (int) $bt->posted_journal_entry_id;
            }
            $sourceEntryIds = JournalEntrySource::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('business_transaction_id', $bt->id)
                ->pluck('journal_entry_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $entryIds = array_values(array_unique(array_merge($entryIds, $sourceEntryIds)));
        }

        $linkedJournals = empty($entryIds)
            ? []
            : JournalEntry::withoutGlobalScopes()
                ->with(['lines.account:id,code,name'])
                ->where('organization_id', $orgId)
                ->whereIn('id', $entryIds)
                ->whereIn('status', $this->queryHelper->postedStatuses())
                ->orderBy('entry_date')
                ->orderBy('id')
                ->get()
                ->map(fn (JournalEntry $je) => array_merge($this->formatEntrySummary($je), [
                    'lines' => $je->lines->map(fn (JournalLine $jl) => [
                        'id' => $jl->id,
                        'account_code' => $jl->account?->code,
                        'account_name' => $jl->account?->name,
                        'debit' => Money::of($jl->debit)->getAmount(),
                        'credit' => Money::of($jl->credit)->getAmount(),
                    ])->values()->all(),
                ]))
                ->values()
                ->all();

        return [
            'target_type' => self::TARGET_BANK_TRANSACTION,
            'target_id' => $btx->id,
            'filters' => $filter->toArray(),
            'bank_transaction' => [
                'id' => $btx->id,
                'bank_account_id' => $btx->bank_account_id,
                'bank_name' => $btx->bankAccount?->bank_name,
                'account_number' => $btx->bankAccount?->account_number,
                'transaction_date' => $btx->transaction_date?->format('Y-m-d'),
                'direction' => $btx->direction instanceof \BackedEnum ? $btx->direction->value : (string) $btx->direction,
                'amount' => Money::of($btx->amount)->getAmount(),
                'balance_after' => $btx->balance_after !== null ? Money::of($btx->balance_after)->getAmount() : null,
                'description' => $btx->description,
                'reference_number' => $btx->reference_number,
                'fingerprint' => $btx->fingerprint,
                'classification_status' => $btx->classification_status instanceof \BackedEnum
                    ? $btx->classification_status->value
                    : (string) $btx->classification_status,
                'reconciliation_status' => $btx->reconciliation_status instanceof \BackedEnum
                    ? $btx->reconciliation_status->value
                    : (string) $btx->reconciliation_status,
                'counterparty' => $btx->counterparty ? [
                    'id' => $btx->counterparty->id,
                    'code' => $btx->counterparty->code,
                    'name' => $btx->counterparty->name,
                ] : null,
            ],
            'raw_source' => $this->formatRawSource($btx),
            'business_transaction' => $bt ? $this->formatBusinessTransaction($bt) : null,
            'journal_entries' => $linkedJournals,
            'reconciliation_items' => $btx->reconciliationItems->map(fn (ReconciliationItem $item) => [
                'id' => $item->id,
                'reconciliation_id' => $item->reconciliation_id,
                'reconciliation_number' => $item->reconciliation?->reconciliation_number,
                'reconciliation_status' => $item->reconciliation?->status,
                'item_type' => $item->item_type,
                'match_status' => $item->match_status,
                'amount' => Money::of($item->amount)->getAmount(),
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function drillFund(ReportFilterDTO $filter, int $fundId): array
    {
        $orgId = $filter->organizationId;
        $fund = $this->findTenantRecordOrFail(Fund::class, $fundId, $orgId, 'Fund');
        $fund->load(['account:id,code,name', 'program:id,code,name']);

        $position = $this->fundPositionService->getPosition($orgId, [
            'as_of_date' => $filter->asOfDate,
            'fund_id' => $fundId,
            'bank_account_id' => $filter->bankAccountId,
            'program_id' => $filter->programId,
        ]);

        $ledgerEntries = FundLedgerEntry::withoutGlobalScopes()
            ->with(['journalEntry:id,entry_number,entry_date,status,description', 'bankAccount:id,bank_name,account_number'])
            ->where('organization_id', $orgId)
            ->where('fund_id', $fundId)
            ->where('entry_date', '<=', $filter->asOfDate)
            ->when($filter->dateFrom !== null, fn ($q) => $q->where('entry_date', '>=', $filter->dateFrom))
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        $jeIds = $ledgerEntries->pluck('journal_entry_id')->filter()->unique()->values();
        $jeModels = $jeIds->isEmpty()
            ? collect()
            : JournalEntry::withoutGlobalScopes()
                ->with('sources')
                ->where('organization_id', $orgId)
                ->whereIn('id', $jeIds)
                ->whereIn('status', $this->queryHelper->postedStatuses())
                ->get();
        $evidenceByEntry = $this->batchResolveJournalEvidence($orgId, $jeModels);

        $movements = $ledgerEntries->map(fn (FundLedgerEntry $entry) => [
            'id' => $entry->id,
            'entry_date' => $entry->entry_date?->format('Y-m-d'),
            'entry_type' => $entry->entry_type,
            'source_type' => $entry->source_type,
            'source_id' => $entry->source_id,
            'debit' => Money::of($entry->debit)->getAmount(),
            'credit' => Money::of($entry->credit)->getAmount(),
            'description' => $entry->description,
            'bank_account_number' => $entry->bankAccount?->account_number,
            'journal_entry' => $entry->journalEntry ? [
                'id' => $entry->journalEntry->id,
                'entry_number' => $entry->journalEntry->entry_number,
                'entry_date' => $entry->journalEntry->entry_date?->format('Y-m-d'),
                'status' => $entry->journalEntry->status,
            ] : null,
            'evidence_chain' => $entry->journal_entry_id
                ? ($evidenceByEntry[(int) $entry->journal_entry_id] ?? [])
                : [],
        ])->values()->all();

        return [
            'target_type' => self::TARGET_FUND,
            'target_id' => $fund->id,
            'filters' => $filter->toArray(),
            'fund' => [
                'id' => $fund->id,
                'code' => $fund->code,
                'name' => $fund->name,
                'fund_type' => $fund->fund_type,
                'status' => $fund->status,
                'account_code' => $fund->account?->code,
                'account_name' => $fund->account?->name,
                'program_code' => $fund->program?->code,
                'program_name' => $fund->program?->name,
            ],
            'position_summary' => $position['totals'] ?? [],
            'by_bank_account' => $position['by_bank_account'] ?? [],
            'movements_count' => count($movements),
            'movements' => $movements,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function drillReceivable(ReportFilterDTO $filter, int $receivableId): array
    {
        $orgId = $filter->organizationId;
        $rec = $this->findTenantRecordOrFail(Receivable::class, $receivableId, $orgId, 'Receivable');

        $rec->load([
            'counterparty:id,code,name',
            'items.billingType:id,code,name',
            'ledgerEntries' => fn ($q) => $q->orderBy('entry_date')->orderBy('id'),
            'allocations.journalEntry.sources',
            'postedJournalEntry.sources',
        ]);

        $jeCollection = collect();
        if ($rec->postedJournalEntry && ! $rec->postedJournalEntry->isDraft()) {
            $jeCollection->push($rec->postedJournalEntry);
        }
        foreach ($rec->allocations as $alloc) {
            if ($alloc->journalEntry && ! $alloc->journalEntry->isDraft()) {
                $jeCollection->push($alloc->journalEntry);
            }
        }
        $evidenceByEntry = $this->batchResolveJournalEvidence($orgId, $jeCollection->unique('id')->values());

        return [
            'target_type' => self::TARGET_RECEIVABLE,
            'target_id' => $rec->id,
            'filters' => $filter->toArray(),
            'receivable' => [
                'id' => $rec->id,
                'receivable_number' => $rec->receivable_number,
                'billing_period' => $rec->billing_period,
                'issue_date' => $rec->issue_date?->format('Y-m-d'),
                'due_date' => $rec->due_date?->format('Y-m-d'),
                'original_amount' => Money::of($rec->original_amount)->getAmount(),
                'paid_amount' => Money::of($rec->paid_amount)->getAmount(),
                'waived_amount' => Money::of($rec->waived_amount)->getAmount(),
                'outstanding_amount' => Money::of($rec->outstanding_amount)->getAmount(),
                'status' => $rec->status instanceof \BackedEnum ? $rec->status->value : (string) $rec->status,
                'counterparty' => $rec->counterparty ? [
                    'id' => $rec->counterparty->id,
                    'code' => $rec->counterparty->code,
                    'name' => $rec->counterparty->name,
                ] : null,
                'posted_journal_entry_id' => $rec->posted_journal_entry_id,
                'evidence_chain' => $rec->posted_journal_entry_id
                    ? ($evidenceByEntry[(int) $rec->posted_journal_entry_id] ?? [])
                    : [],
            ],
            'items' => $rec->items->map(fn ($item) => [
                'id' => $item->id,
                'billing_type_code' => $item->billingType?->code,
                'billing_type_name' => $item->billingType?->name,
                'description' => $item->description,
                'line_total' => Money::of($item->line_total)->getAmount(),
            ])->values()->all(),
            'allocations' => $rec->allocations->map(fn (ReceivableAllocation $alloc) => [
                'id' => $alloc->id,
                'allocation_date' => $alloc->allocation_date?->format('Y-m-d'),
                'allocated_amount' => Money::of($alloc->amount)->getAmount(),
                'status' => $alloc->status instanceof \BackedEnum ? $alloc->status->value : (string) $alloc->status,
                'journal_entry_id' => $alloc->journal_entry_id,
                'evidence_chain' => $alloc->journal_entry_id
                    ? ($evidenceByEntry[(int) $alloc->journal_entry_id] ?? [])
                    : [],
            ])->values()->all(),
        ];
    }

    /**
     * Batched N+1-free resolution of JournalEntrySource -> Domain Model -> BusinessTransaction -> BankTransaction -> BankRawSource.
     *
     * @param  Collection<int, JournalEntry>  $entries
     * @return array<int, list<array<string, mixed>>>
     */
    private function batchResolveJournalEvidence(int $organizationId, Collection $entries): array
    {
        if ($entries->isEmpty()) {
            return [];
        }

        $entryIds = $entries->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $sources = JournalEntrySource::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('journal_entry_id', $entryIds)
            ->orderBy('id')
            ->get();

        // Collect all referenced IDs per domain table for batched fetching
        $btIds = $entries->pluck('business_transaction_id')->filter()->map(fn ($id) => (int) $id)->all();
        $allocIds = [];
        $realIds = [];
        $retIds = [];
        $recIds = [];
        $recAllocIds = [];
        $reconItemIds = [];
        $payrollRunIds = [];
        $payrollDisbIds = [];

        foreach ($sources as $src) {
            if ($src->business_transaction_id !== null) {
                $btIds[] = (int) $src->business_transaction_id;
            }
            if ($src->source_type === JournalEntrySource::TYPE_BUSINESS_TRANSACTION) {
                $btIds[] = (int) $src->source_id;
            } elseif ($src->source_type === JournalEntrySource::TYPE_FUND_ALLOCATION) {
                $allocIds[] = (int) $src->source_id;
            } elseif ($src->source_type === JournalEntrySource::TYPE_FUND_REALIZATION) {
                $realIds[] = (int) $src->source_id;
            } elseif ($src->source_type === JournalEntrySource::TYPE_FUND_RETURN) {
                $retIds[] = (int) $src->source_id;
            } elseif ($src->source_type === 'receivable') {
                $recIds[] = (int) $src->source_id;
            } elseif ($src->source_type === 'receivable_allocation') {
                $recAllocIds[] = (int) $src->source_id;
            } elseif ($src->source_type === JournalEntrySource::TYPE_RECONCILIATION_ADJUSTMENT) {
                $reconItemIds[] = (int) $src->source_id;
            } elseif ($src->source_type === JournalEntrySource::TYPE_PAYROLL_RUN) {
                $payrollRunIds[] = (int) $src->source_id;
            } elseif ($src->source_type === JournalEntrySource::TYPE_PAYROLL_DISBURSEMENT) {
                $payrollDisbIds[] = (int) $src->source_id;
            }
        }

        $allocMap = empty($allocIds) ? collect() : FundAllocation::withoutGlobalScopes()
            ->with(['fund:id,code,name', 'bankAccount:id,bank_name,account_number'])
            ->where('organization_id', $organizationId)
            ->whereIn('id', array_unique($allocIds))
            ->get()->keyBy('id');

        foreach ($allocMap as $alloc) {
            if ($alloc->business_transaction_id !== null) {
                $btIds[] = (int) $alloc->business_transaction_id;
            }
        }

        $realMap = empty($realIds) ? collect() : FundRealization::withoutGlobalScopes()
            ->with(['allocation:id,allocation_number,fund_id', 'allocation.fund:id,code,name'])
            ->where('organization_id', $organizationId)
            ->whereIn('id', array_unique($realIds))
            ->get()->keyBy('id');

        $retMap = empty($retIds) ? collect() : FundReturn::withoutGlobalScopes()
            ->with(['allocation:id,allocation_number,fund_id', 'allocation.fund:id,code,name'])
            ->where('organization_id', $organizationId)
            ->whereIn('id', array_unique($retIds))
            ->get()->keyBy('id');

        $recMap = empty($recIds) ? collect() : Receivable::withoutGlobalScopes()
            ->with(['counterparty:id,code,name'])
            ->where('organization_id', $organizationId)
            ->whereIn('id', array_unique($recIds))
            ->get()->keyBy('id');

        $recAllocMap = empty($recAllocIds) ? collect() : ReceivableAllocation::withoutGlobalScopes()
            ->with(['receivable:id,receivable_number,counterparty_id', 'receivable.counterparty:id,code,name'])
            ->where('organization_id', $organizationId)
            ->whereIn('id', array_unique($recAllocIds))
            ->get()->keyBy('id');

        foreach ($recAllocMap as $ra) {
            if ($ra->business_transaction_id !== null) {
                $btIds[] = (int) $ra->business_transaction_id;
            }
        }

        $reconItemMap = empty($reconItemIds) ? collect() : ReconciliationItem::withoutGlobalScopes()
            ->with(['reconciliation:id,reconciliation_number,status'])
            ->where('organization_id', $organizationId)
            ->whereIn('id', array_unique($reconItemIds))
            ->get()->keyBy('id');

        $payrollRunMap = empty($payrollRunIds) ? collect() : PayrollRun::withoutGlobalScopes()
            ->with(['attendancePeriod:id,code,name'])
            ->where('organization_id', $organizationId)
            ->whereIn('id', array_unique($payrollRunIds))
            ->get()->keyBy('id');

        $payrollDisbMap = empty($payrollDisbIds) ? collect() : PayrollDisbursement::withoutGlobalScopes()
            ->with(['payrollRun:id,run_number', 'bankAccount:id,bank_name,account_number'])
            ->where('organization_id', $organizationId)
            ->whereIn('id', array_unique($payrollDisbIds))
            ->get()->keyBy('id');

        foreach ($payrollDisbMap as $pd) {
            if ($pd->matched_business_transaction_id !== null) {
                $btIds[] = (int) $pd->matched_business_transaction_id;
            }
        }

        $btMap = empty($btIds) ? collect() : BusinessTransaction::withoutGlobalScopes()
            ->with([
                'transactionCategory:id,code,name,cash_flow_section',
                'targetAccount:id,code,name',
                'fund:id,code,name',
                'bankTransaction' => fn ($q) => $q->with([
                    'bankAccount:id,bank_name,account_number',
                    'bankImport:id,filename,file_hash,format',
                    'rawSource:id,organization_id,source_file,source_sheet,source_row,raw_data,row_fingerprint,status',
                ]),
            ])
            ->where('organization_id', $organizationId)
            ->whereIn('id', array_unique($btIds))
            ->get()->keyBy('id');

        // Opening balance sources if any
        $openingEntries = $entries->filter(fn (JournalEntry $je) => $je->entry_type === JournalEntry::TYPE_OPENING_BALANCE)->pluck('id')->all();
        $obsMap = empty($openingEntries) ? collect() : OpeningBalanceSource::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('journal_entry_id', $openingEntries)
            ->get()->keyBy('journal_entry_id');

        $sourcesByEntry = $sources->groupBy('journal_entry_id');
        $result = [];

        foreach ($entries as $entry) {
            $jeId = (int) $entry->id;
            $entrySources = $sourcesByEntry->get($jeId, collect());
            $chain = [];

            if ($entrySources->isEmpty() && $entry->business_transaction_id !== null) {
                $bt = $btMap->get((int) $entry->business_transaction_id);
                if ($bt !== null) {
                    $chain[] = $this->buildBtEvidenceNode($bt, JournalEntrySource::TYPE_BUSINESS_TRANSACTION, JournalEntrySource::ROLE_PRIMARY);
                }
            }

            foreach ($entrySources as $src) {
                $node = [
                    'source_type' => $src->source_type,
                    'source_id' => $src->source_id,
                    'leg_role' => $src->leg_role,
                    'domain_record' => null,
                    'business_transaction' => null,
                    'bank_transaction' => null,
                    'raw_source' => null,
                ];

                $linkedBt = $src->business_transaction_id !== null
                    ? $btMap->get((int) $src->business_transaction_id)
                    : null;

                if ($src->source_type === JournalEntrySource::TYPE_BUSINESS_TRANSACTION) {
                    $linkedBt ??= $btMap->get((int) $src->source_id);
                } elseif ($src->source_type === JournalEntrySource::TYPE_FUND_ALLOCATION) {
                    $alloc = $allocMap->get((int) $src->source_id);
                    if ($alloc) {
                        $node['domain_record'] = [
                            'type' => 'fund_allocation',
                            'id' => $alloc->id,
                            'allocation_number' => $alloc->allocation_number,
                            'allocation_date' => $alloc->allocation_date?->format('Y-m-d'),
                            'allocated_amount' => Money::of($alloc->allocated_amount)->getAmount(),
                            'fund_code' => $alloc->fund?->code,
                            'fund_name' => $alloc->fund?->name,
                        ];
                        if ($linkedBt === null && $alloc->business_transaction_id !== null) {
                            $linkedBt = $btMap->get((int) $alloc->business_transaction_id);
                        }
                    }
                } elseif ($src->source_type === JournalEntrySource::TYPE_FUND_REALIZATION) {
                    $real = $realMap->get((int) $src->source_id);
                    if ($real) {
                        $node['domain_record'] = [
                            'type' => 'fund_realization',
                            'id' => $real->id,
                            'realization_number' => $real->realization_number,
                            'realization_date' => $real->realization_date?->format('Y-m-d'),
                            'amount' => Money::of($real->amount)->getAmount(),
                            'fund_code' => $real->allocation?->fund?->code,
                        ];
                    }
                } elseif ($src->source_type === JournalEntrySource::TYPE_FUND_RETURN) {
                    $ret = $retMap->get((int) $src->source_id);
                    if ($ret) {
                        $node['domain_record'] = [
                            'type' => 'fund_return',
                            'id' => $ret->id,
                            'return_number' => $ret->return_number,
                            'return_date' => $ret->return_date?->format('Y-m-d'),
                            'amount' => Money::of($ret->amount)->getAmount(),
                            'fund_code' => $ret->allocation?->fund?->code,
                        ];
                    }
                } elseif ($src->source_type === 'receivable') {
                    $rec = $recMap->get((int) $src->source_id);
                    if ($rec) {
                        $node['domain_record'] = [
                            'type' => 'receivable',
                            'id' => $rec->id,
                            'receivable_number' => $rec->receivable_number,
                            'issue_date' => $rec->issue_date?->format('Y-m-d'),
                            'original_amount' => Money::of($rec->original_amount)->getAmount(),
                            'counterparty_name' => $rec->counterparty?->name,
                        ];
                    }
                } elseif ($src->source_type === 'receivable_allocation') {
                    $ra = $recAllocMap->get((int) $src->source_id);
                    if ($ra) {
                        $node['domain_record'] = [
                            'type' => 'receivable_allocation',
                            'id' => $ra->id,
                            'allocation_date' => $ra->allocation_date?->format('Y-m-d'),
                            'allocated_amount' => Money::of($ra->amount)->getAmount(),
                            'receivable_number' => $ra->receivable?->receivable_number,
                            'counterparty_name' => $ra->receivable?->counterparty?->name,
                        ];
                        if ($linkedBt === null && $ra->business_transaction_id !== null) {
                            $linkedBt = $btMap->get((int) $ra->business_transaction_id);
                        }
                    }
                } elseif ($src->source_type === JournalEntrySource::TYPE_RECONCILIATION_ADJUSTMENT) {
                    $ri = $reconItemMap->get((int) $src->source_id);
                    if ($ri) {
                        $node['domain_record'] = [
                            'type' => 'reconciliation_adjustment',
                            'id' => $ri->id,
                            'reconciliation_number' => $ri->reconciliation?->reconciliation_number,
                            'item_type' => $ri->item_type,
                            'amount' => Money::of($ri->amount)->getAmount(),
                        ];
                    }
                } elseif ($src->source_type === JournalEntrySource::TYPE_PAYROLL_RUN) {
                    $pr = $payrollRunMap->get((int) $src->source_id);
                    if ($pr) {
                        $node['domain_record'] = [
                            'type' => 'payroll_run',
                            'id' => $pr->id,
                            'run_number' => $pr->run_number,
                            'accrual_date' => $pr->accrual_date?->format('Y-m-d'),
                            'attendance_period_code' => $pr->attendancePeriod?->code,
                            'recognized_expense' => Money::of($pr->total_recognized_expense)->getAmount(),
                            'net_payable' => Money::of($pr->total_net_payable)->getAmount(),
                        ];
                    }
                } elseif ($src->source_type === JournalEntrySource::TYPE_PAYROLL_DISBURSEMENT) {
                    $pd = $payrollDisbMap->get((int) $src->source_id);
                    if ($pd) {
                        $node['domain_record'] = [
                            'type' => 'payroll_disbursement',
                            'id' => $pd->id,
                            'disbursement_number' => $pd->disbursement_number,
                            'disbursement_date' => $pd->disbursement_date?->format('Y-m-d'),
                            'run_number' => $pd->payrollRun?->run_number,
                            'total_amount' => Money::of($pd->total_amount)->getAmount(),
                        ];
                        if ($linkedBt === null && $pd->matched_business_transaction_id !== null) {
                            $linkedBt = $btMap->get((int) $pd->matched_business_transaction_id);
                        }
                    }
                }

                if ($linkedBt !== null) {
                    $btEvidence = $this->buildBtEvidenceNode($linkedBt, $src->source_type, $src->leg_role);
                    $node['business_transaction'] = $btEvidence['business_transaction'];
                    $node['bank_transaction'] = $btEvidence['bank_transaction'];
                    $node['raw_source'] = $btEvidence['raw_source'];
                }

                $chain[] = $node;
            }

            if (empty($chain) && $obsMap->has($jeId)) {
                $obs = $obsMap->get($jeId);
                $chain[] = [
                    'source_type' => 'opening_balance',
                    'source_id' => $obs->id,
                    'leg_role' => JournalEntrySource::ROLE_PRIMARY,
                    'domain_record' => [
                        'type' => 'opening_balance_source',
                        'id' => $obs->id,
                        'effective_date' => $obs->effective_date?->format('Y-m-d'),
                        'amount' => Money::of($obs->amount)->getAmount(),
                        'direction' => $obs->direction,
                        'description' => $obs->description,
                    ],
                    'business_transaction' => null,
                    'bank_transaction' => null,
                    'raw_source' => null,
                ];
            }

            $result[$jeId] = $chain;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBtEvidenceNode(BusinessTransaction $bt, string $sourceType, ?string $legRole): array
    {
        $btx = $bt->bankTransaction;
        if ($btx !== null && (int) $btx->organization_id !== (int) $bt->organization_id) {
            throw new CrossTenantViolationException("BankTransaction #{$btx->id} berada di organisasi lain.");
        }

        return [
            'source_type' => $sourceType,
            'source_id' => $bt->id,
            'leg_role' => $legRole,
            'domain_record' => null,
            'business_transaction' => $this->formatBusinessTransaction($bt),
            'bank_transaction' => $btx ? [
                'id' => $btx->id,
                'bank_account_id' => $btx->bank_account_id,
                'bank_name' => $btx->bankAccount?->bank_name,
                'account_number' => $btx->bankAccount?->account_number,
                'transaction_date' => $btx->transaction_date?->format('Y-m-d'),
                'direction' => $btx->direction instanceof \BackedEnum ? $btx->direction->value : (string) $btx->direction,
                'amount' => Money::of($btx->amount)->getAmount(),
                'description' => $btx->description,
                'reference_number' => $btx->reference_number,
                'fingerprint' => $btx->fingerprint,
            ] : null,
            'raw_source' => $btx ? $this->formatRawSource($btx) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatBusinessTransaction(BusinessTransaction $bt): array
    {
        return [
            'id' => $bt->id,
            'transaction_number' => $bt->transaction_number,
            'transaction_date' => $bt->transaction_date?->format('Y-m-d'),
            'transaction_type' => $bt->transaction_type,
            'direction' => $bt->direction,
            'amount' => Money::of($bt->amount)->getAmount(),
            'description' => $bt->description,
            'status' => $bt->status,
            'category_code' => $bt->transactionCategory?->code,
            'category_name' => $bt->transactionCategory?->name,
            'target_account_code' => $bt->targetAccount?->code,
            'fund_code' => $bt->fund?->code,
            'bank_transaction_id' => $bt->bank_transaction_id,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function formatRawSource(BankTransaction $btx): ?array
    {
        $raw = $btx->rawSource;
        if (! $raw) {
            return null;
        }

        if ((int) $raw->organization_id !== (int) $btx->organization_id) {
            throw new CrossTenantViolationException("BankRawSource #{$raw->id} berada di organisasi lain.");
        }

        return [
            'raw_source_id' => $raw->id,
            'bank_import_id' => $raw->bank_import_id,
            'import_filename' => $btx->bankImport?->filename,
            'import_file_hash' => $btx->bankImport?->file_hash,
            'source_file' => $raw->source_file,
            'source_sheet' => $raw->source_sheet,
            'source_row' => $raw->source_row,
            'row_fingerprint' => $raw->row_fingerprint,
            'raw_data' => $raw->raw_data,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatEntrySummary(JournalEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'entry_number' => $entry->entry_number,
            'entry_date' => $entry->entry_date?->format('Y-m-d'),
            'entry_type' => $entry->entry_type,
            'reference' => $entry->reference,
            'description' => $entry->description,
            'status' => $entry->status,
            'fiscal_period_code' => $entry->fiscalPeriod?->code,
            'business_transaction_id' => $entry->business_transaction_id,
            'posted_at' => $entry->posted_at?->toIso8601String(),
            'posted_by' => $entry->postedBy?->name,
        ];
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<TModel>  $modelClass
     * @return TModel
     */
    private function findTenantRecordOrFail(string $modelClass, int $id, int $organizationId, string $label): mixed
    {
        $record = $modelClass::withoutGlobalScopes()->find($id);
        if (! $record) {
            throw new InvalidReportFilterException("{$label} #{$id} tidak ditemukan.");
        }

        if ((int) $record->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("{$label} #{$id} berada di organisasi lain.");
        }

        return $record;
    }
}
