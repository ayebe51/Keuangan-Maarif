<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\AgingBucket;
use App\Domain\Receivable\Enums\ReceivableLedgerEntryType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pure analytical Accounts Receivable Aging Engine.
 * Reconstructs point-in-time outstanding balances strictly from append-only receivable_ledger_entries.
 * Never posts accounting journals and never mutates receivable balances.
 */
class ReceivableAgingService
{
    public const DEFAULT_TIMEZONE = 'Asia/Jakarta';

    public function __construct(
        protected CreditBalanceService $creditBalanceService
    ) {}

    /**
     * Computes AR Aging Summary with dimensional breakdowns (counterparty, billing_type, billing_period)
     * as of a given reference date (supports historical as-of aging).
     */
    public function getAgingSummary(int $organizationId, ?string $asOfDate = null, array $filters = []): array
    {
        $this->ensureTenantAccess($organizationId);

        $effectiveAsOfDate = $this->normalizeAsOfDate($asOfDate);
        $detailItems = $this->computeOutstandingItemsAsOf($organizationId, $effectiveAsOfDate, $filters);

        $summary = $this->emptyBucketTotals();
        $byCounterparty = [];
        $byBillingType = [];
        $byBillingPeriod = [];

        foreach ($detailItems as $item) {
            $bucket = $item['aging_bucket'];
            $outstanding = $item['outstanding_as_of_date'];

            $summary[$bucket] = bcadd($summary[$bucket], $outstanding, 2);
            $summary['total_outstanding'] = bcadd($summary['total_outstanding'], $outstanding, 2);
            $summary['invoice_count']++;

            // Dimension: Counterparty (Madrasah)
            $cpId = $item['counterparty_id'];
            if (! isset($byCounterparty[$cpId])) {
                $byCounterparty[$cpId] = array_merge([
                    'counterparty_id' => $cpId,
                    'counterparty_code' => $item['counterparty_code'],
                    'counterparty_name' => $item['counterparty_name'],
                ], $this->emptyBucketTotals());
            }
            $byCounterparty[$cpId][$bucket] = bcadd($byCounterparty[$cpId][$bucket], $outstanding, 2);
            $byCounterparty[$cpId]['total_outstanding'] = bcadd($byCounterparty[$cpId]['total_outstanding'], $outstanding, 2);
            $byCounterparty[$cpId]['invoice_count']++;

            // Dimension: Billing Period
            $periodKey = $item['billing_period'] ?? 'UNSPECIFIED';
            if (! isset($byBillingPeriod[$periodKey])) {
                $byBillingPeriod[$periodKey] = array_merge([
                    'billing_period' => $periodKey,
                ], $this->emptyBucketTotals());
            }
            $byBillingPeriod[$periodKey][$bucket] = bcadd($byBillingPeriod[$periodKey][$bucket], $outstanding, 2);
            $byBillingPeriod[$periodKey]['total_outstanding'] = bcadd($byBillingPeriod[$periodKey]['total_outstanding'], $outstanding, 2);
            $byBillingPeriod[$periodKey]['invoice_count']++;

            // Dimension: Primary Billing Type (or proportional split if multi-item)
            $primaryBt = $item['primary_billing_type'];
            $btKey = $primaryBt ? (string) $primaryBt['id'] : 'UNSPECIFIED';
            if (! isset($byBillingType[$btKey])) {
                $byBillingType[$btKey] = array_merge([
                    'billing_type_id' => $primaryBt['id'] ?? null,
                    'billing_type_code' => $primaryBt['code'] ?? 'UNSPECIFIED',
                    'billing_type_name' => $primaryBt['name'] ?? 'Lainnya',
                ], $this->emptyBucketTotals());
            }
            $byBillingType[$btKey][$bucket] = bcadd($byBillingType[$btKey][$bucket], $outstanding, 2);
            $byBillingType[$btKey]['total_outstanding'] = bcadd($byBillingType[$btKey]['total_outstanding'], $outstanding, 2);
            $byBillingType[$btKey]['invoice_count']++;
        }

        // Verify aggregation integrity: sum(buckets) == total_outstanding
        $bucketSum = $this->sumBuckets($summary);

        return [
            'organization_id' => $organizationId,
            'as_of_date' => $effectiveAsOfDate,
            'timezone' => self::DEFAULT_TIMEZONE,
            'summary' => $summary,
            'aggregation_integrity' => [
                'bucket_sum' => $bucketSum,
                'total_outstanding' => $summary['total_outstanding'],
                'variance' => bcsub($bucketSum, $summary['total_outstanding'], 2),
                'is_balanced' => bccomp($bucketSum, $summary['total_outstanding'], 2) === 0,
            ],
            'by_counterparty' => array_values($byCounterparty),
            'by_billing_type' => array_values($byBillingType),
            'by_billing_period' => array_values($byBillingPeriod),
        ];
    }

    /**
     * Computes invoice-level AR Aging detail as of a reference date.
     */
    public function getAgingDetail(int $organizationId, ?string $asOfDate = null, array $filters = []): array
    {
        $this->ensureTenantAccess($organizationId);

        $effectiveAsOfDate = $this->normalizeAsOfDate($asOfDate);
        $items = $this->computeOutstandingItemsAsOf($organizationId, $effectiveAsOfDate, $filters);

        // Optional filter by specific aging bucket
        if (! empty($filters['aging_bucket'])) {
            $targetBucket = (string) $filters['aging_bucket'];
            $items = array_values(array_filter(
                $items,
                fn (array $item) => $item['aging_bucket'] === $targetBucket
            ));
        }

        $summary = $this->emptyBucketTotals();
        foreach ($items as $item) {
            $bucket = $item['aging_bucket'];
            $summary[$bucket] = bcadd($summary[$bucket], $item['outstanding_as_of_date'], 2);
            $summary['total_outstanding'] = bcadd($summary['total_outstanding'], $item['outstanding_as_of_date'], 2);
            $summary['invoice_count']++;
        }

        return [
            'organization_id' => $organizationId,
            'as_of_date' => $effectiveAsOfDate,
            'timezone' => self::DEFAULT_TIMEZONE,
            'summary' => $summary,
            'items' => $items,
        ];
    }

    /**
     * Returns comprehensive counterparty receivable position: aging summary, outstanding invoices,
     * and separated credit balances (unapplied cash vs overpayment credit vs available credit).
     */
    public function getCounterpartyReceivableBalance(int $organizationId, int $counterpartyId, ?string $asOfDate = null): array
    {
        $this->ensureTenantAccess($organizationId);

        $effectiveAsOfDate = $this->normalizeAsOfDate($asOfDate);
        $agingDetail = $this->getAgingDetail($organizationId, $effectiveAsOfDate, [
            'counterparty_id' => $counterpartyId,
        ]);
        $creditSummary = $this->creditBalanceService->getCounterpartyCreditSummary($organizationId, $counterpartyId);

        $totalOutstanding = $agingDetail['summary']['total_outstanding'];
        $availableCredit = $creditSummary['available_credit_balance'];
        $netExposure = bcsub($totalOutstanding, $availableCredit, 2);

        return [
            'organization_id' => $organizationId,
            'counterparty_id' => $counterpartyId,
            'as_of_date' => $effectiveAsOfDate,
            'total_outstanding_receivables' => $totalOutstanding,
            'aging_summary' => $agingDetail['summary'],
            'outstanding_invoices' => $agingDetail['items'],
            'credit_summary' => [
                'unapplied_cash_amount' => $creditSummary['unapplied_cash_amount'],
                'overpayment_credit_amount' => $creditSummary['overpayment_credit_amount'],
                'unapplied_credit_amount' => $creditSummary['unapplied_credit_amount'],
                'available_credit_balance' => $availableCredit,
                'refundable_balance' => $creditSummary['refundable_balance'],
                'refund_execution_status' => $creditSummary['refund_execution_status'],
            ],
            'net_receivable_exposure' => $netExposure,
        ];
    }

    /**
     * Classifies days overdue into exactly one non-overlapping AgingBucket.
     */
    public function classifyBucket(string $dueDate, string $asOfDate): array
    {
        $due = Carbon::createFromFormat('Y-m-d', $dueDate, self::DEFAULT_TIMEZONE)->startOfDay();
        $ref = Carbon::createFromFormat('Y-m-d', $asOfDate, self::DEFAULT_TIMEZONE)->startOfDay();

        // Signed difference: positive if ref > due (overdue), <= 0 if not yet due
        $daysOverdue = (int) $due->diffInDays($ref, false);
        $bucket = AgingBucket::fromDaysOverdue($daysOverdue);

        return [
            'days_overdue' => max(0, $daysOverdue),
            'raw_days_delta' => $daysOverdue,
            'bucket' => $bucket,
        ];
    }

    /**
     * Reconstructs all invoices with positive outstanding balance strictly from append-only ledger entries
     * on or before $asOfDate.
     *
     * @return list<array<string, mixed>>
     */
    private function computeOutstandingItemsAsOf(int $organizationId, string $asOfDate, array $filters = []): array
    {
        // Query all ledger entries up to asOfDate for this tenant, grouped by receivable_id
        $ledgerQuery = ReceivableLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('entry_date', '<=', $asOfDate);

        if (! empty($filters['counterparty_id'])) {
            $ledgerQuery->where('counterparty_id', (int) $filters['counterparty_id']);
        }

        $entries = $ledgerQuery->orderBy('entry_date')->orderBy('id')->get();

        if ($entries->isEmpty()) {
            return [];
        }

        $ledgerByInvoice = [];
        foreach ($entries as $entry) {
            $rcvId = (int) $entry->receivable_id;
            if (! isset($ledgerByInvoice[$rcvId])) {
                $ledgerByInvoice[$rcvId] = [
                    'has_issued_entry' => false,
                    'total_debits' => '0.00',
                    'total_credits' => '0.00',
                    'issued_amount' => '0.00',
                    'allocated_amount' => '0.00',
                    'reduction_amount' => '0.00',
                ];
            }

            $debit = (string) $entry->debit_amount;
            $credit = (string) $entry->credit_amount;

            $ledgerByInvoice[$rcvId]['total_debits'] = bcadd($ledgerByInvoice[$rcvId]['total_debits'], $debit, 2);
            $ledgerByInvoice[$rcvId]['total_credits'] = bcadd($ledgerByInvoice[$rcvId]['total_credits'], $credit, 2);

            if ($entry->entry_type === ReceivableLedgerEntryType::INVOICE_ISSUED) {
                $ledgerByInvoice[$rcvId]['has_issued_entry'] = true;
                $ledgerByInvoice[$rcvId]['issued_amount'] = bcadd($ledgerByInvoice[$rcvId]['issued_amount'], $debit, 2);
            } elseif ($entry->entry_type === ReceivableLedgerEntryType::PAYMENT_ALLOCATED) {
                $ledgerByInvoice[$rcvId]['allocated_amount'] = bcadd($ledgerByInvoice[$rcvId]['allocated_amount'], $credit, 2);
            } elseif ($entry->entry_type === ReceivableLedgerEntryType::REVERSAL) {
                // Reversal of a payment allocation reduces net allocated amount
                $ledgerByInvoice[$rcvId]['allocated_amount'] = bcsub($ledgerByInvoice[$rcvId]['allocated_amount'], $debit, 2);
            } elseif (in_array($entry->entry_type, [
                ReceivableLedgerEntryType::CANCELLATION,
                ReceivableLedgerEntryType::WAIVER,
                ReceivableLedgerEntryType::ADJUSTMENT,
            ], true)) {
                $ledgerByInvoice[$rcvId]['reduction_amount'] = bcadd($ledgerByInvoice[$rcvId]['reduction_amount'], $credit, 2);
            }
        }

        // Filter to invoices that were issued and have strictly positive outstanding balance as of $asOfDate
        $activeInvoiceIds = [];
        $outstandingMap = [];
        foreach ($ledgerByInvoice as $rcvId => $agg) {
            if (! $agg['has_issued_entry']) {
                continue;
            }
            $outstanding = bcsub($agg['total_debits'], $agg['total_credits'], 2);
            if (bccomp($outstanding, '0.00', 2) > 0) {
                $activeInvoiceIds[] = $rcvId;
                $outstandingMap[$rcvId] = [
                    'outstanding' => $outstanding,
                    'issued_amount' => $agg['issued_amount'],
                    'allocated_amount' => bccomp($agg['allocated_amount'], '0.00', 2) < 0 ? '0.00' : $agg['allocated_amount'],
                    'reduction_amount' => $agg['reduction_amount'],
                ];
            }
        }

        if (empty($activeInvoiceIds)) {
            return [];
        }

        // Load invoice metadata with tenant scope and optional dimensional filters
        $invoiceQuery = Receivable::withoutGlobalScopes()
            ->with(['counterparty', 'items.billingType'])
            ->where('organization_id', $organizationId)
            ->whereIn('id', $activeInvoiceIds);

        if (! empty($filters['counterparty_id'])) {
            $invoiceQuery->where('counterparty_id', (int) $filters['counterparty_id']);
        }

        if (! empty($filters['billing_period'])) {
            $invoiceQuery->where('billing_period', (string) $filters['billing_period']);
        }

        if (! empty($filters['due_date_from'])) {
            $invoiceQuery->where('due_date', '>=', (string) $filters['due_date_from']);
        }

        if (! empty($filters['due_date_to'])) {
            $invoiceQuery->where('due_date', '<=', (string) $filters['due_date_to']);
        }

        if (! empty($filters['billing_type_id'])) {
            $btId = (int) $filters['billing_type_id'];
            $invoiceQuery->whereHas('items', function (Builder $q) use ($btId) {
                $q->where('billing_type_id', $btId);
            });
        }

        $invoices = $invoiceQuery->orderBy('due_date')->orderBy('id')->get();

        $results = [];
        foreach ($invoices as $invoice) {
            $calc = $outstandingMap[$invoice->id];
            $dueDateStr = $invoice->due_date->format('Y-m-d');
            $issueDateStr = $invoice->issue_date->format('Y-m-d');
            $classification = $this->classifyBucket($dueDateStr, $asOfDate);

            $billingTypes = [];
            foreach ($invoice->items as $item) {
                if ($item->billingType) {
                    $billingTypes[$item->billingType->id] = [
                        'id' => $item->billingType->id,
                        'code' => $item->billingType->code,
                        'name' => $item->billingType->name,
                    ];
                }
            }
            $billingTypesList = array_values($billingTypes);

            $results[] = [
                'receivable_id' => $invoice->id,
                'receivable_number' => $invoice->receivable_number,
                'counterparty_id' => $invoice->counterparty_id,
                'counterparty_code' => $invoice->counterparty?->code,
                'counterparty_name' => $invoice->counterparty?->name,
                'billing_period' => $invoice->billing_period,
                'primary_billing_type' => $billingTypesList[0] ?? null,
                'billing_types' => $billingTypesList,
                'issue_date' => $issueDateStr,
                'due_date' => $dueDateStr,
                'days_overdue' => $classification['days_overdue'],
                'aging_bucket' => $classification['bucket']->value,
                'aging_bucket_label' => $classification['bucket']->label(),
                'original_amount' => (string) $invoice->original_amount,
                'allocated_as_of_date' => $calc['allocated_amount'],
                'reductions_as_of_date' => $calc['reduction_amount'],
                'outstanding_as_of_date' => $calc['outstanding'],
                'current_status' => $invoice->status->value,
            ];
        }

        return $results;
    }

    private function emptyBucketTotals(): array
    {
        return [
            AgingBucket::NOT_YET_DUE->value => '0.00',
            AgingBucket::DAYS_1_30->value => '0.00',
            AgingBucket::DAYS_31_60->value => '0.00',
            AgingBucket::DAYS_61_90->value => '0.00',
            AgingBucket::DAYS_OVER_90->value => '0.00',
            'total_outstanding' => '0.00',
            'invoice_count' => 0,
        ];
    }

    private function sumBuckets(array $totals): string
    {
        $sum = '0.00';
        foreach (AgingBucket::cases() as $bucket) {
            $sum = bcadd($sum, (string) $totals[$bucket->value], 2);
        }

        return $sum;
    }

    private function normalizeAsOfDate(?string $asOfDate): string
    {
        if ($asOfDate === null || trim($asOfDate) === '') {
            return Carbon::now(self::DEFAULT_TIMEZONE)->format('Y-m-d');
        }

        return Carbon::parse($asOfDate, self::DEFAULT_TIMEZONE)->format('Y-m-d');
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk laporan aging organisasi #{$organizationId}."
            );
        }
    }
}
