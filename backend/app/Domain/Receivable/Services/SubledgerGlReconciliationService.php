<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\CreditLedgerEventType;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\CreditBalanceLedgerEntry;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles Receivable Subledger, Invoice Cached Balances, Credit Balance Subledger,
 * and General Ledger Control Accounts (1210 Piutang Madrasah & 2200 Unapplied Cash).
 *
 * Strictly read-only: NEVER mutates balances automatically; reports discrepancies as structured exceptions.
 * All monetary arithmetic uses exact BCMath / Money value objects with ZERO floating-point casts.
 */
class SubledgerGlReconciliationService
{
    public function __construct(
        protected ReceivableSubledgerService $subledgerService,
        protected CreditBalanceService $creditBalanceService,
        protected UnappliedCashGlVerifier $unappliedGlVerifier
    ) {}

    /**
     * Executes full subledger-to-GL reconciliation for an organization, optionally as of a historical date.
     */
    public function reconcile(int $organizationId, ?string $asOfDate = null, ?User $actor = null): array
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk rekonsiliasi subledger organisasi #{$organizationId}."
            );
        }

        $exceptions = [];

        // 1. General Ledger Account 1210 (Piutang Madrasah) Balance: SUM(debit) - SUM(credit)
        // Includes both 'posted' and 'reversed' journals because reversals are recorded as separate posted entries.
        $acc1210 = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', '1210')
            ->first();

        $gl1210Balance = $acc1210
            ? $this->computeGlAccountBalance($organizationId, $acc1210->id, 'debit', $asOfDate)
            : '0.00';

        // 2. Receivable Subledger Total from append-only receivable_ledger_entries
        $rleQuery = ReceivableLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId);

        if ($asOfDate !== null) {
            $rleQuery->where('entry_date', '<=', $asOfDate);
        }

        $rleEntries = $rleQuery->get();
        $rleDebitTotal = '0.00';
        $rleCreditTotal = '0.00';
        $subledgerByInvoice = [];
        $subledgerByCounterparty = [];

        foreach ($rleEntries as $entry) {
            $debit = (string) $entry->debit_amount;
            $credit = (string) $entry->credit_amount;
            $rleDebitTotal = bcadd($rleDebitTotal, $debit, 2);
            $rleCreditTotal = bcadd($rleCreditTotal, $credit, 2);

            $rcvId = (int) $entry->receivable_id;
            $cpId = (int) $entry->counterparty_id;

            $subledgerByInvoice[$rcvId] = bcadd(
                $subledgerByInvoice[$rcvId] ?? '0.00',
                bcsub($debit, $credit, 2),
                2
            );
            $subledgerByCounterparty[$cpId] = bcadd(
                $subledgerByCounterparty[$cpId] ?? '0.00',
                bcsub($debit, $credit, 2),
                2
            );
        }

        $subledgerTotal = bcsub($rleDebitTotal, $rleCreditTotal, 2);

        // 3. Cached Invoice Outstanding Total (current state check when asOfDate is null)
        $cachedInvoiceTotal = '0.00';
        if ($asOfDate === null) {
            $activeInvoices = Receivable::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereIn('status', [
                    InvoiceStatus::ISSUED->value,
                    InvoiceStatus::PARTIALLY_PAID->value,
                    InvoiceStatus::PAID->value,
                    InvoiceStatus::OVERDUE->value,
                    InvoiceStatus::OUTSTANDING->value,
                    InvoiceStatus::CANCELLED->value,
                    InvoiceStatus::REVERSED->value,
                ])
                ->get();

            foreach ($activeInvoices as $inv) {
                $cached = in_array($inv->status, [InvoiceStatus::CANCELLED, InvoiceStatus::REVERSED], true)
                    ? '0.00'
                    : (string) $inv->outstanding_amount;
                $cachedInvoiceTotal = bcadd($cachedInvoiceTotal, $cached, 2);

                $reconstructed = $subledgerByInvoice[$inv->id] ?? '0.00';
                if (bccomp($cached, $reconstructed, 2) !== 0 && $inv->posted_journal_entry_id !== null) {
                    $exceptions[] = [
                        'code' => 'INVOICE_CACHE_SUBLEDGER_MISMATCH',
                        'receivable_id' => $inv->id,
                        'receivable_number' => $inv->receivable_number,
                        'cached_outstanding' => $cached,
                        'subledger_outstanding' => $reconstructed,
                        'variance' => bcsub($cached, $reconstructed, 2),
                    ];
                }
            }
        } else {
            $cachedInvoiceTotal = $subledgerTotal;
        }

        // 4. GL 1210 vs Receivable Subledger Variance
        $receivableVariance = bcsub($gl1210Balance, $subledgerTotal, 2);
        if (bccomp($receivableVariance, '0.00', 2) !== 0) {
            $exceptions[] = [
                'code' => 'SUBLEDGER_GL_1210_VARIANCE',
                'gl_1210_balance' => $gl1210Balance,
                'subledger_outstanding_total' => $subledgerTotal,
                'variance' => $receivableVariance,
            ];
        }

        // 5. General Ledger Account 2200 (Unapplied Cash Liability) & Subledger Attribution
        // Account 2200 may hold Phase 7 unapplied cash items unrelated to customer credits.
        // We strictly separate subledger attribution rather than claiming the entire 2200 balance as customer credit.
        $acc2200 = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', '2200')
            ->first();

        $gl2200Balance = $acc2200
            ? $this->computeGlAccountBalance($organizationId, $acc2200->id, 'credit', $asOfDate)
            : '0.00';

        // Reconstruct credit balance subledger from append-only credit_balance_ledger_entries
        $cbleQuery = CreditBalanceLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId);

        if ($asOfDate !== null) {
            $cbleQuery->where('entry_date', '<=', $asOfDate);
        }

        $creditSubledgerCredits = '0.00';
        $creditSubledgerDebits = '0.00';
        foreach ($cbleQuery->get() as $cEntry) {
            $creditSubledgerCredits = bcadd($creditSubledgerCredits, (string) $cEntry->credit_amount, 2);
            $creditSubledgerDebits = bcadd($creditSubledgerDebits, (string) $cEntry->debit_amount, 2);
        }
        $attributedCreditBalanceTotal = bcsub($creditSubledgerCredits, $creditSubledgerDebits, 2);

        // Cached credit balance projection check (current state)
        $cachedCreditBalanceTotal = $attributedCreditBalanceTotal;
        if ($asOfDate === null) {
            $cachedCreditBalanceTotal = '0.00';
            $credits = CounterpartyCreditBalance::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->get();
            foreach ($credits as $cb) {
                $cachedCreditBalanceTotal = bcadd($cachedCreditBalanceTotal, (string) $cb->available_amount, 2);
                $reconstructedCb = $this->creditBalanceService->reconstructAvailableBalance($cb);
                if (bccomp((string) $cb->available_amount, $reconstructedCb, 2) !== 0) {
                    $exceptions[] = [
                        'code' => 'CREDIT_CACHE_LEDGER_MISMATCH',
                        'credit_balance_id' => $cb->id,
                        'credit_number' => $cb->credit_number,
                        'cached_available' => (string) $cb->available_amount,
                        'ledger_available' => $reconstructedCb,
                        'variance' => bcsub((string) $cb->available_amount, $reconstructedCb, 2),
                    ];
                }
            }
        }

        // Unapplied cash receipts verified strictly via UnappliedCashGlVerifier (Account 2200 GL truth)
        // with full historical point-in-time reconstruction when $asOfDate !== null.
        $unappliedReceiptsInGl2200 = $this->computeUnappliedReceiptsInGl2200($organizationId, $asOfDate);

        $totalAttributed2200 = bcadd($attributedCreditBalanceTotal, $unappliedReceiptsInGl2200, 2);
        $otherGl2200Components = bcsub($gl2200Balance, $totalAttributed2200, 2);

        if (bccomp($otherGl2200Components, '0.00', 2) < 0) {
            $exceptions[] = [
                'code' => 'CREDIT_BALANCE_EXCEEDS_GL_2200',
                'gl_2200_balance' => $gl2200Balance,
                'attributed_credit_balances' => $attributedCreditBalanceTotal,
                'attributed_unapplied_receipts' => $unappliedReceiptsInGl2200,
                'excess_attribution' => $otherGl2200Components,
            ];
        }

        $status = empty($exceptions) ? 'BALANCED' : 'DISCREPANCY_DETECTED';

        if (! empty($exceptions)) {
            AuditService::log(
                action: 'SUBLEDGER_GL_DISCREPANCY_DETECTED',
                modelType: Receivable::class,
                modelId: 0,
                newValues: [
                    'as_of_date' => $asOfDate,
                    'receivable_variance' => $receivableVariance,
                    'exceptions' => $exceptions,
                ],
                notes: 'Terdeteksi selisih rekonsiliasi antara subledger piutang/kredit dan General Ledger.',
                userId: $actor?->id,
                organizationId: $organizationId
            );
        }

        $counterpartyTotals = [];
        foreach ($subledgerByCounterparty as $cpId => $bal) {
            if (bccomp($bal, '0.00', 2) !== 0) {
                $counterpartyTotals[] = [
                    'counterparty_id' => $cpId,
                    'subledger_outstanding' => $bal,
                ];
            }
        }

        return [
            'organization_id' => $organizationId,
            'as_of_date' => $asOfDate ?? now()->format('Y-m-d'),
            'reconciliation_status' => $status,
            'receivable_reconciliation' => [
                'general_ledger_1210_balance' => $gl1210Balance,
                'subledger_outstanding_total' => $subledgerTotal,
                'cached_invoice_outstanding_total' => $cachedInvoiceTotal,
                'discrepancy' => $receivableVariance,
                'is_balanced' => bccomp($receivableVariance, '0.00', 2) === 0,
            ],
            'liability_2200_attribution' => [
                'general_ledger_2200_balance' => $gl2200Balance,
                'attributed_credit_balance_subledger' => $attributedCreditBalanceTotal,
                'cached_credit_balance_total' => $cachedCreditBalanceTotal,
                'attributed_unapplied_receipts_in_gl' => $unappliedReceiptsInGl2200,
                'other_gl_2200_components' => $otherGl2200Components,
                'is_attribution_within_gl' => bccomp($otherGl2200Components, '0.00', 2) >= 0,
            ],
            'by_counterparty' => $counterpartyTotals,
            'exceptions' => $exceptions,
            'verified_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Computes exact unapplied cash receipts verified in GL Account 2200.
     * - Current state ($asOfDate === null): verifies actual GL 2200 posting via UnappliedCashGlVerifier.
     * - Historical state ($asOfDate !== null): reconstructs point-in-time unallocated receipt balances
     *   from receipt amounts, allocations (and their reversals), and credit balance creations/reversals <= $asOfDate.
     */
    private function computeUnappliedReceiptsInGl2200(int $organizationId, ?string $asOfDate): string
    {
        $unappliedTotal = '0.00';

        if ($asOfDate === null) {
            $receipts = PaymentReceipt::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereNotNull('business_transaction_id')
                ->whereIn('status', [
                    PaymentReceiptStatus::RECEIVED->value,
                    PaymentReceiptStatus::IDENTIFIED->value,
                    PaymentReceiptStatus::PARTIALLY_ALLOCATED->value,
                    PaymentReceiptStatus::REQUIRES_REVIEW->value,
                ])
                ->where('unallocated_amount', '>', '0.00')
                ->get();

            foreach ($receipts as $receipt) {
                $glState = $this->unappliedGlVerifier->verifyReceiptGl2200State($receipt, $organizationId);
                if ($glState['is_posted_in_2200'] === true) {
                    $unappliedTotal = bcadd(
                        $unappliedTotal,
                        Money::of((string) $receipt->unallocated_amount)->getAmount(),
                        2
                    );
                }
            }

            return $unappliedTotal;
        }

        // Historical point-in-time reconstruction: consider ALL non-rejected receipts dated <= $asOfDate
        // with a linked BusinessTransaction (even if currently ALLOCATED with cached unallocated_amount = 0.00).
        $receipts = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereNotNull('business_transaction_id')
            ->where('status', '!=', PaymentReceiptStatus::REJECTED->value)
            ->where('receipt_date', '<=', $asOfDate)
            ->get();

        if ($receipts->isEmpty()) {
            return '0.00';
        }

        // Verify which receipts actually posted to GL Account 2200 on or before $asOfDate
        $verifiedReceipts = [];
        foreach ($receipts as $receipt) {
            $glState = $this->unappliedGlVerifier->verifyReceiptGl2200State($receipt, $organizationId);
            if ($glState['is_posted_in_2200'] !== true || empty($glState['journal_entry_id'])) {
                continue;
            }

            $postingJournal = JournalEntry::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->find($glState['journal_entry_id']);

            if (! $postingJournal) {
                continue;
            }

            $postingDate = $postingJournal->entry_date?->format('Y-m-d');
            if ($postingDate !== null && $postingDate <= $asOfDate) {
                $verifiedReceipts[$receipt->id] = $receipt;
            }
        }

        if (empty($verifiedReceipts)) {
            return '0.00';
        }

        $receiptIds = array_keys($verifiedReceipts);

        // Fetch allocations funded by these receipts on or before $asOfDate
        $allocationsByReceipt = ReceivableAllocation::withoutGlobalScopes()
            ->with('reversalJournalEntry:id,entry_date')
            ->where('organization_id', $organizationId)
            ->whereIn('payment_receipt_id', $receiptIds)
            ->where('allocation_date', '<=', $asOfDate)
            ->get()
            ->groupBy('payment_receipt_id');

        // Fetch credit balance ledger mutations tied to these receipts on or before $asOfDate
        $creditLedgerByReceipt = CreditBalanceLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('payment_receipt_id', $receiptIds)
            ->where('entry_date', '<=', $asOfDate)
            ->get()
            ->groupBy('payment_receipt_id');

        foreach ($verifiedReceipts as $receiptId => $receipt) {
            $receiptAmount = Money::of((string) $receipt->amount)->getAmount();
            $remaining = $receiptAmount;

            foreach ($allocationsByReceipt->get($receiptId, collect()) as $alloc) {
                $allocAmount = Money::of((string) $alloc->amount)->getAmount();
                $remaining = bcsub($remaining, $allocAmount, 2);

                if ($alloc->status === AllocationStatus::REVERSED) {
                    $revDate = $alloc->reversalJournalEntry?->entry_date?->format('Y-m-d')
                        ?? $alloc->reversed_at?->format('Y-m-d');

                    if ($revDate !== null && $revDate <= $asOfDate) {
                        $remaining = bcadd($remaining, $allocAmount, 2);
                    }
                }
            }

            foreach ($creditLedgerByReceipt->get($receiptId, collect()) as $cEntry) {
                if (in_array($cEntry->event_type, [
                    CreditLedgerEventType::OVERPAYMENT_CREATED,
                    CreditLedgerEventType::UNAPPLIED_CREDIT_CREATED,
                ], true)) {
                    $remaining = bcsub($remaining, Money::of((string) $cEntry->credit_amount)->getAmount(), 2);
                } elseif ($cEntry->event_type === CreditLedgerEventType::CREDIT_REVERSED) {
                    $remaining = bcadd($remaining, Money::of((string) $cEntry->debit_amount)->getAmount(), 2);
                }
            }

            if (bccomp($remaining, '0.00', 2) < 0) {
                $remaining = '0.00';
            } elseif (bccomp($remaining, $receiptAmount, 2) > 0) {
                $remaining = $receiptAmount;
            }

            if (bccomp($remaining, '0.00', 2) > 0) {
                $unappliedTotal = bcadd($unappliedTotal, $remaining, 2);
            }
        }

        return $unappliedTotal;
    }

    /**
     * Computes exact General Ledger account balance using pure BCMath decimal summation (zero float casts).
     */
    private function computeGlAccountBalance(int $organizationId, int $accountId, string $normalBalance, ?string $asOfDate): string
    {
        $query = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.organization_id', $organizationId)
            ->where('journal_lines.account_id', $accountId)
            ->whereIn('journal_entries.status', [
                JournalEntry::STATUS_POSTED,
                JournalEntry::STATUS_REVERSED,
            ]);

        if ($asOfDate !== null) {
            $query->where('journal_entries.entry_date', '<=', $asOfDate);
        }

        $debit = '0.00';
        $credit = '0.00';

        foreach ($query->select(['journal_lines.debit', 'journal_lines.credit'])->cursor() as $line) {
            $debit = bcadd($debit, Money::of((string) ($line->debit ?? '0.00'))->getAmount(), 2);
            $credit = bcadd($credit, Money::of((string) ($line->credit ?? '0.00'))->getAmount(), 2);
        }

        return $normalBalance === 'debit'
            ? bcsub($debit, $credit, 2)
            : bcsub($credit, $debit, 2);
    }
}
