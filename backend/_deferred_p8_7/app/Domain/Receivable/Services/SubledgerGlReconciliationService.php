<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\CreditBalanceLedgerEntry;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles Receivable Subledger, Invoice Cached Balances, Credit Balance Subledger,
 * and General Ledger Control Accounts (1210 Piutang Madrasah & 2200 Unapplied Cash).
 *
 * Strictly read-only: NEVER mutates balances automatically; reports discrepancies as structured exceptions.
 */
class SubledgerGlReconciliationService
{
    public function __construct(
        protected ReceivableSubledgerService $subledgerService,
        protected CreditBalanceService $creditBalanceService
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
        // IMPORTANT: Account 2200 may hold Phase 7 unapplied cash items unrelated to customer credits.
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

        // Unapplied cash receipts whose BusinessTransaction is already posted in GL 2200
        $unappliedReceiptsInGl2200 = '0.00';
        $receiptsQuery = PaymentReceipt::withoutGlobalScopes()
            ->with('businessTransaction')
            ->where('organization_id', $organizationId)
            ->whereIn('status', [
                PaymentReceiptStatus::RECEIVED->value,
                PaymentReceiptStatus::IDENTIFIED->value,
                PaymentReceiptStatus::PARTIALLY_ALLOCATED->value,
                PaymentReceiptStatus::REQUIRES_REVIEW->value,
            ])
            ->where('unallocated_amount', '>', '0.00');

        if ($asOfDate !== null) {
            $receiptsQuery->where('receipt_date', '<=', $asOfDate);
        }

        foreach ($receiptsQuery->get() as $r) {
            if ($r->businessTransaction && ($r->businessTransaction->transaction_type === 'UNAPPLIED_CASH' || $r->businessTransaction->isPosted())) {
                $unappliedReceiptsInGl2200 = bcadd($unappliedReceiptsInGl2200, (string) $r->unallocated_amount, 2);
            }
        }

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

        $row = $query->selectRaw('COALESCE(SUM(journal_lines.debit), 0) as total_debit, COALESCE(SUM(journal_lines.credit), 0) as total_credit')
            ->first();

        $debit = number_format((float) ($row->total_debit ?? 0), 2, '.', '');
        $credit = number_format((float) ($row->total_credit ?? 0), 2, '.', '');

        return $normalBalance === 'debit'
            ? bcsub($debit, $credit, 2)
            : bcsub($credit, $debit, 2);
    }
}
