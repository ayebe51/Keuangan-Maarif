<?php

namespace App\Domain\Report\Services;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Models\User;

/**
 * #3 General Journal Report Service (Jurnal Umum — Phase 11 P11.2).
 *
 * Chronological posted/reversed journal entries with full line-by-line debit/credit tie-out.
 * Strictly excludes DRAFT journals and uses pure BCMath with ZERO floating-point casts.
 */
class GeneralJournalReportService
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

        $query = JournalEntry::withoutGlobalScopes()
            ->with([
                'lines' => fn ($q) => $q->with(['account:id,code,name,account_type,normal_balance', 'program:id,code,name'])->orderBy('line_number'),
                'sources:id,journal_entry_id,source_type,source_id,business_transaction_id,leg_role',
                'fiscalPeriod:id,code,name',
                'postedBy:id,name,email',
                'createdBy:id,name,email',
            ])
            ->where('organization_id', $filter->organizationId)
            ->whereIn('status', $this->queryHelper->postedStatuses());

        if ($filter->fiscalPeriodId !== null) {
            $query->where('fiscal_period_id', $filter->fiscalPeriodId);
        }
        if ($filter->dateFrom !== null) {
            $query->where('entry_date', '>=', $filter->dateFrom);
        }
        if ($filter->dateTo !== null) {
            $query->where('entry_date', '<=', $filter->dateTo);
        } elseif ($filter->dateFrom === null) {
            $query->where('entry_date', '<=', $filter->asOfDate);
        }
        if ($filter->entryType !== null) {
            $query->where('entry_type', $filter->entryType);
        }

        if (
            $filter->accountId !== null
            || $filter->bankAccountId !== null
            || $filter->counterpartyId !== null
            || $filter->fundId !== null
            || $filter->programId !== null
        ) {
            $query->whereHas('lines', function ($lq) use ($filter) {
                if ($filter->accountId !== null) {
                    $lq->where('account_id', $filter->accountId);
                }
                if ($filter->bankAccountId !== null) {
                    $lq->where('bank_account_id', $filter->bankAccountId);
                }
                if ($filter->counterpartyId !== null) {
                    $lq->where('counterparty_id', $filter->counterpartyId);
                }
                if ($filter->fundId !== null) {
                    $lq->where('fund_id', $filter->fundId);
                }
                if ($filter->programId !== null) {
                    $lq->where('program_id', $filter->programId);
                }
            });
        }

        $entries = $query
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        $totalDebit = '0.00';
        $totalCredit = '0.00';
        $totalLines = 0;

        $formattedEntries = [];
        foreach ($entries as $entry) {
            $entryDebit = '0.00';
            $entryCredit = '0.00';
            $linesPayload = [];

            /** @var JournalLine $line */
            foreach ($entry->lines as $line) {
                $dr = Money::of($line->debit)->getAmount();
                $cr = Money::of($line->credit)->getAmount();
                $entryDebit = bcadd($entryDebit, $dr, 2);
                $entryCredit = bcadd($entryCredit, $cr, 2);
                $totalLines++;

                $linesPayload[] = [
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
                    'program_code' => $line->program?->code,
                ];
            }

            $totalDebit = bcadd($totalDebit, $entryDebit, 2);
            $totalCredit = bcadd($totalCredit, $entryCredit, 2);

            $formattedEntries[] = [
                'id' => $entry->id,
                'entry_number' => $entry->entry_number,
                'entry_date' => $entry->entry_date?->format('Y-m-d'),
                'entry_type' => $entry->entry_type,
                'reference' => $entry->reference,
                'description' => $entry->description,
                'status' => $entry->status,
                'fiscal_period' => $entry->fiscalPeriod ? [
                    'id' => $entry->fiscalPeriod->id,
                    'code' => $entry->fiscalPeriod->code,
                    'name' => $entry->fiscalPeriod->name,
                ] : null,
                'business_transaction_id' => $entry->business_transaction_id,
                'reversed_entry_id' => $entry->reversed_entry_id,
                'posted_at' => $entry->posted_at?->toIso8601String(),
                'posted_by' => $entry->postedBy ? [
                    'id' => $entry->postedBy->id,
                    'name' => $entry->postedBy->name,
                ] : null,
                'source_types' => $entry->sources->pluck('source_type')->unique()->values()->all(),
                'entry_total_debit' => $entryDebit,
                'entry_total_credit' => $entryCredit,
                'lines' => $linesPayload,
            ];
        }

        return [
            'report_type' => 'general-journal',
            'filters' => $filter->toArray(),
            'summary' => [
                'entry_count' => count($formattedEntries),
                'line_count' => $totalLines,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'variance' => bcsub($totalDebit, $totalCredit, 2),
                'is_balanced' => bccomp($totalDebit, $totalCredit, 2) === 0,
            ],
            'entries' => $formattedEntries,
        ];
    }
}
