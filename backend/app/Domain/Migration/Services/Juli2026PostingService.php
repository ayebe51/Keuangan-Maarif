<?php

declare(strict_types=1);

namespace App\Domain\Migration\Services;

use App\Domain\Accounting\Enums\PostingCategory;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\BankTransferPostingCoordinator;
use App\Domain\Accounting\Services\BusinessTransactionPostingCoordinator;
use App\Domain\Accounting\Services\JournalDraftGenerator;
use App\Domain\Accounting\Services\UnappliedCashHandler;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Classification\Enums\BusinessTransactionType;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookData;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Orchestrates Subphase P13.5 (Draft -> Validate -> Maker-Checker Approval -> Post
 * for all 315 July 2026 transactions):
 *
 * 1. Direct operational income, expense, bank interest, and bank fee/tax (237 tx)
 *    via JournalDraftGenerator (Maker) -> BusinessTransactionPostingCoordinator (Checker).
 * 2. Paired internal bank transfers (4 legs / 2 transfers = Rp 450.000.000,00, D-P13-04)
 *    via BankTransferPostingCoordinator (Maker) -> BusinessTransactionPostingCoordinator (Checker).
 * 3. Matched Receivable settlements (26 PaymentReceipts for 1314/1316/1317 = Rp 89.665.400,00)
 *    via PaymentAllocationEngine::allocatePartial() (Checker != Receipt Maker), reducing 1210 AR
 *    from Rp 606.403.478,00 to exact workbook Ending AR Rp 516.738.078,00.
 * 4. Exception Receivable 1315 review queue (4 PaymentReceipts = Rp 2.996.500,00, D-P13-03)
 *    via UnappliedCashHandler::createDraft() (Maker) -> BusinessTransactionPostingCoordinator (Checker)
 *    into Account 2200 (Titipan Kas), keeping 1210 AR pure & Cash/Bank balanced.
 * 5. Staged Fund Realizations (44 pending_approval documents = Rp 221.858.450,00)
 *    via FundRealizationService::approveAndPost() (Checker != Realization Maker),
 *    reducing Fund Control 21xx from Rp 2.160.741.932,00 to Rp 1.938.883.482,00.
 *
 * Enforces strict DEC-002 Maker != Checker, single JournalPostingService core, zero float casts,
 * and read-only subledger-to-GL tie-out verification (1210, 2200, 21xx, 1110..1140).
 */
class Juli2026PostingService
{
    public const EXPECTED_ENDING_CASH_1110 = '96845917.00';

    public const EXPECTED_ENDING_BANK_308_1120 = '102043930.20';

    public const EXPECTED_ENDING_BANK_304_1130 = '672378216.00';

    public const EXPECTED_ENDING_BANK_538_1140 = '494968241.80';

    public const EXPECTED_ENDING_TOTAL_CASH_BANK = '1366236305.00';

    public const EXPECTED_ENDING_AR_1210 = '516738078.00';

    public const EXPECTED_ENDING_UNAPPLIED_2200 = '2996500.00';

    public const EXPECTED_ENDING_FUND_21XX = '1938883482.00';

    public function __construct(
        protected JournalDraftGenerator $draftGenerator,
        protected BankTransferPostingCoordinator $transferCoordinator,
        protected BusinessTransactionPostingCoordinator $txPostingCoordinator,
        protected PaymentAllocationEngine $allocationEngine,
        protected UnappliedCashHandler $unappliedCashHandler,
        protected FundRealizationService $fundRealizationService,
        protected SubledgerGlReconciliationService $receivableReconService,
        protected FundGlReconciliationService $fundReconService,
    ) {}

    /**
     * Executes idempotent P13.5 draft generation, validation, and Maker-Checker GL posting.
     *
     * @return array<string, mixed>
     */
    public function execute(int $organizationId, User $maker, User $checker): array
    {
        $this->assertValidActors($organizationId, $maker, $checker);

        return DB::transaction(function () use ($organizationId, $maker, $checker): array {
            $directPosted = $this->postStandardDirectTransactions($organizationId, $maker, $checker);
            $transfersPosted = $this->postPairedInternalTransfers($organizationId, $maker, $checker);
            $receivablesPosted = $this->allocateAndPostMatchedReceivables($organizationId, $checker);
            $unappliedPosted = $this->postReviewQueueUnappliedReceipts($organizationId, $maker, $checker);
            $fundsPosted = $this->approveAndPostFundRealizations($organizationId, $checker);

            $verification = $this->verifyPosting($organizationId);
            if (! $verification['all_gates_passed']) {
                throw new RuntimeException('Verifikasi gate P13.5 gagal: '.json_encode($verification));
            }

            $totalNewlyPosted = $directPosted
                + $transfersPosted
                + $receivablesPosted
                + $unappliedPosted
                + $fundsPosted;

            if ($totalNewlyPosted > 0) {
                AuditService::log(
                    action: 'GOLDEN_JULI_2026_POSTED_TO_GL',
                    modelType: JournalEntry::class,
                    modelId: $organizationId,
                    newValues: [
                        'direct_posted' => $directPosted,
                        'transfers_posted' => $transfersPosted,
                        'receivables_posted' => $receivablesPosted,
                        'unapplied_1315_posted' => $unappliedPosted,
                        'funds_posted' => $fundsPosted,
                        'verification' => $verification,
                    ],
                    notes: 'Posting penuh 315 transaksi Juli 2026 melalui workflow Maker-Checker (DEC-002) selesai dengan discrepancy Rp 0,00.',
                    userId: $checker->id,
                    organizationId: $organizationId
                );
            }

            return [
                'already_posted' => $totalNewlyPosted === 0,
                'posted_counts' => [
                    'direct_standard' => $directPosted,
                    'internal_transfers' => $transfersPosted,
                    'matched_receivables' => $receivablesPosted,
                    'unapplied_1315' => $unappliedPosted,
                    'fund_realizations' => $fundsPosted,
                    'total_operations' => $totalNewlyPosted,
                ],
                'verification' => $verification,
            ];
        });
    }

    /**
     * Read-only verification of GL balances, Trial Balance equality, and Subledger tie-outs as of 2026-07-31.
     *
     * @return array<string, mixed>
     */
    public function verifyPosting(int $organizationId): array
    {
        $julyTxs = BusinessTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->get();

        $totalBizTx = $julyTxs->count();
        $postedBizTx = $julyTxs->filter(fn (BusinessTransaction $tx) => $tx->isPosted() && $tx->posted_journal_entry_id !== null)->count();
        $unpostedBizTx = $totalBizTx - $postedBizTx;

        // Posted Journals up to 2026-07-31
        $postedJournals = JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('entry_date', '<=', Juli2026GoldenWorkbookData::PERIOD_END)
            ->whereIn('status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->get();

        $trialTotals = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.organization_id', $organizationId)
            ->where('je.entry_date', '<=', Juli2026GoldenWorkbookData::PERIOD_END)
            ->whereIn('je.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->select('jl.debit', 'jl.credit')
            ->get();

        $totalDebit = '0.00';
        $totalCredit = '0.00';
        foreach ($trialTotals as $line) {
            $totalDebit = bcadd($totalDebit, Money::of((string) $line->debit)->getAmount(), 2);
            $totalCredit = bcadd($totalCredit, Money::of((string) $line->credit)->getAmount(), 2);
        }
        $trialBalanceDiff = bcsub($totalDebit, $totalCredit, 2);

        // Cash & Bank GL balances as of 2026-07-31
        $bal1110 = $this->computeGlBalanceByCode($organizationId, '1110', 'debit');
        $bal1120 = $this->computeGlBalanceByCode($organizationId, '1120', 'debit');
        $bal1130 = $this->computeGlBalanceByCode($organizationId, '1130', 'debit');
        $bal1140 = $this->computeGlBalanceByCode($organizationId, '1140', 'debit');
        $totalCashBank = bcadd(bcadd($bal1110, $bal1120, 2), bcadd($bal1130, $bal1140, 2), 2);

        // Receivable 1210 & Unapplied Cash 2200 & Fund 21xx (all postable 21xx control accounts e.g. 2110..2150)
        $bal1210 = $this->computeGlBalanceByCode($organizationId, '1210', 'debit');
        $bal2200 = $this->computeGlBalanceByCode($organizationId, '2200', 'credit');
        $fundControlCodes = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_postable', true)
            ->where('code', 'LIKE', '21%')
            ->pluck('code')
            ->all();
        $totalFund21xx = '0.00';
        foreach ($fundControlCodes as $fundCode) {
            $totalFund21xx = bcadd($totalFund21xx, $this->computeGlBalanceByCode($organizationId, $fundCode, 'credit'), 2);
        }

        // Subledger counts
        $allocatedReceiptsCount = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('receipt_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('status', PaymentReceiptStatus::ALLOCATED->value)
            ->count();

        $reviewReceipts1315Count = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('receipt_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('status', PaymentReceiptStatus::REQUIRES_REVIEW->value)
            ->count();

        $postedFundRealizationsCount = FundRealization::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('realization_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('status', FundRealization::STATUS_POSTED)
            ->count();

        // Authoritative Subledger-to-GL Reconciliations
        $receivableRecon = $this->receivableReconService->reconcile($organizationId, Juli2026GoldenWorkbookData::PERIOD_END);
        $fundRecon = $this->fundReconService->reconcile($organizationId, Juli2026GoldenWorkbookData::PERIOD_END);

        $checks = [
            'all_315_business_transactions_posted' => $totalBizTx === 315 && $postedBizTx === 315 && $unpostedBizTx === 0,
            'trial_balance_zero_diff' => bccomp($trialBalanceDiff, '0.00', 2) === 0,
            'ending_kas_1110_matches_workbook' => bccomp($bal1110, self::EXPECTED_ENDING_CASH_1110, 2) === 0,
            'ending_giro_308_matches_workbook' => bccomp($bal1120, self::EXPECTED_ENDING_BANK_308_1120, 2) === 0,
            'ending_giro_304_matches_workbook' => bccomp($bal1130, self::EXPECTED_ENDING_BANK_304_1130, 2) === 0,
            'ending_tabungan_538_matches_workbook' => bccomp($bal1140, self::EXPECTED_ENDING_BANK_538_1140, 2) === 0,
            'ending_total_cash_bank_matches' => bccomp($totalCashBank, self::EXPECTED_ENDING_TOTAL_CASH_BANK, 2) === 0,
            'ending_ar_1210_matches_workbook' => bccomp($bal1210, self::EXPECTED_ENDING_AR_1210, 2) === 0,
            'ending_unapplied_2200_matches_1315' => bccomp($bal2200, self::EXPECTED_ENDING_UNAPPLIED_2200, 2) === 0,
            'ending_fund_21xx_matches_expected' => bccomp($totalFund21xx, self::EXPECTED_ENDING_FUND_21XX, 2) === 0,
            'receivable_26_allocated_and_4_review' => $allocatedReceiptsCount === 26 && $reviewReceipts1315Count === 4,
            'fund_realizations_44_posted' => $postedFundRealizationsCount === 44,
            'receivable_subledger_gl_balanced' => $receivableRecon['reconciliation_status'] === 'BALANCED'
                && ($receivableRecon['receivable_reconciliation']['is_balanced'] ?? false) === true
                && ($receivableRecon['liability_2200_attribution']['is_attribution_within_gl'] ?? false) === true
                && empty($receivableRecon['exceptions']),
            'fund_subledger_gl_balanced' => $fundRecon['reconciliation_status'] === 'BALANCED'
                && ($fundRecon['summary']['is_balanced'] ?? false) === true
                && empty($fundRecon['exceptions']),
        ];

        return [
            'all_gates_passed' => ! in_array(false, $checks, true),
            'counts' => [
                'business_transactions' => $totalBizTx,
                'posted_business_transactions' => $postedBizTx,
                'unposted_business_transactions' => $unpostedBizTx,
                'posted_journals_total' => $postedJournals->count(),
                'allocated_receipts' => $allocatedReceiptsCount,
                'review_receipts_1315' => $reviewReceipts1315Count,
                'posted_fund_realizations' => $postedFundRealizationsCount,
            ],
            'trial_balance' => [
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'difference' => $trialBalanceDiff,
            ],
            'balances' => [
                '1110_kas_tunai' => $bal1110,
                '1120_giro_308' => $bal1120,
                '1130_giro_304' => $bal1130,
                '1140_tabungan_538' => $bal1140,
                'total_cash_bank' => $totalCashBank,
                '1210_piutang_madrasah' => $bal1210,
                '2200_unapplied_cash' => $bal2200,
                '21xx_fund_control' => $totalFund21xx,
            ],
            'subledger_reconciliations' => [
                'receivable_status' => $receivableRecon['reconciliation_status'],
                'receivable_discrepancy' => $receivableRecon['receivable_reconciliation']['discrepancy'] ?? null,
                'unapplied_2200_other' => $receivableRecon['liability_2200_attribution']['other_gl_2200_components'] ?? null,
                'fund_status' => $fundRecon['reconciliation_status'],
                'fund_discrepancy' => $fundRecon['summary']['total_discrepancy'] ?? null,
            ],
            'checks' => $checks,
        ];
    }

    private function postStandardDirectTransactions(int $organizationId, User $maker, User $checker): int
    {
        $directTypes = [
            BusinessTransactionType::DIRECT_INCOME->value,
            BusinessTransactionType::BANK_INTEREST->value,
            BusinessTransactionType::BANK_FEE_TAX->value,
            BusinessTransactionType::OPERATING_EXPENSE->value,
        ];

        $candidates = BusinessTransaction::withoutGlobalScopes()
            ->with(['targetAccount'])
            ->where('organization_id', $organizationId)
            ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->whereIn('transaction_type', $directTypes)
            ->where('status', '!=', 'posted')
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $posted = 0;
        foreach ($candidates as $tx) {
            $options = [];
            if ($tx->transaction_type === BusinessTransactionType::BANK_FEE_TAX->value) {
                $options['subtype'] = $tx->targetAccount?->code === '5300' ? 'TAX' : 'ADMIN_FEE';
            }

            $this->draftGenerator->generate($tx, $maker, $options);
            $res = $this->txPostingCoordinator->approveAndPost($tx->id, $checker);

            if (! ($res['is_duplicate'] ?? false)) {
                $posted++;
            }
        }

        return $posted;
    }

    private function postPairedInternalTransfers(int $organizationId, User $maker, User $checker): int
    {
        $outLegs = BusinessTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('transaction_type', BusinessTransactionType::BANK_TRANSFER->value)
            ->where('direction', 'OUT')
            ->where('status', '!=', 'posted')
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $posted = 0;
        foreach ($outLegs as $outLeg) {
            $this->transferCoordinator->createTransferJournalDraft($outLeg->id, $maker);
            $res = $this->txPostingCoordinator->approveAndPost($outLeg->id, $checker);

            if (! ($res['is_duplicate'] ?? false)) {
                $posted++;
            }
        }

        return $posted;
    }

    private function allocateAndPostMatchedReceivables(int $organizationId, User $checker): int
    {
        $receipts = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('receipt_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('status', PaymentReceiptStatus::IDENTIFIED->value)
            ->orderBy('receipt_date')
            ->orderBy('id')
            ->get();

        $allocated = 0;
        foreach ($receipts as $receipt) {
            if (! $receipt->business_transaction_id) {
                throw new RuntimeException("PaymentReceipt #{$receipt->id} tidak terhubung ke BusinessTransaction.");
            }

            $bizTx = BusinessTransaction::withoutGlobalScopes()->findOrFail($receipt->business_transaction_id);
            if (! $bizTx->matched_receivable_id) {
                throw new RuntimeException("BusinessTransaction #{$bizTx->id} tidak memiliki matched_receivable_id.");
            }

            $alloc = $this->allocationEngine->allocatePartial(
                new AllocatePaymentDTO(
                    paymentReceiptId: $receipt->id,
                    invoiceId: (int) $bizTx->matched_receivable_id,
                    allocationDate: $receipt->receipt_date->format('Y-m-d'),
                    notes: "Pelunasan piutang {$receipt->receipt_number} (Juli 2026 P13.5)",
                    allocationAmount: Money::of((string) $receipt->unallocated_amount)->getAmount(),
                    allowPartial: true,
                    allowOverpayment: false,
                    idempotencyKey: "P135-ALLOC-RCPT-{$receipt->id}"
                ),
                $checker
            );

            if (! $bizTx->isPosted()) {
                $bizTx->status = 'posted';
                $bizTx->posted_journal_entry_id = $alloc->journal_entry_id;
                $bizTx->posted_at = now();
                $bizTx->posted_by = $checker->id;
                $bizTx->posting_error = null;
                $bizTx->save();
            }

            $allocated++;
        }

        return $allocated;
    }

    private function postReviewQueueUnappliedReceipts(int $organizationId, User $maker, User $checker): int
    {
        $acc2200 = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', '2200')
            ->firstOrFail();

        $reviewReceipts = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('receipt_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('status', PaymentReceiptStatus::REQUIRES_REVIEW->value)
            ->orderBy('receipt_date')
            ->orderBy('id')
            ->get();

        $posted = 0;
        foreach ($reviewReceipts as $receipt) {
            if (! $receipt->business_transaction_id) {
                throw new RuntimeException("PaymentReceipt #{$receipt->id} (1315) tidak terhubung ke BusinessTransaction.");
            }

            $bizTx = BusinessTransaction::withoutGlobalScopes()->findOrFail($receipt->business_transaction_id);
            if ($bizTx->isPosted()) {
                continue;
            }

            $resolvedTx = $this->unappliedCashHandler->resolve($bizTx, [
                'target_account_id' => $acc2200->id,
                'transaction_type' => PostingCategory::UNAPPLIED_CASH->value,
                'notes' => 'D-P13-03: Pembayaran kode 1315 tanpa saldo awal AR dipindahkan ke Titipan Kas (2200).',
            ], $checker);

            $this->unappliedCashHandler->createDraft($resolvedTx, $maker);
            $res = $this->txPostingCoordinator->approveAndPost($resolvedTx->id, $checker);

            if ($receipt->gl_journal_entry_id === null && ! empty($res['journal_entry'])) {
                $receipt->gl_journal_entry_id = $res['journal_entry']->id;
                $receipt->save();
            }

            if (! ($res['is_duplicate'] ?? false)) {
                $posted++;
            }
        }

        return $posted;
    }

    private function approveAndPostFundRealizations(int $organizationId, User $checker): int
    {
        $pending = FundRealization::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('realization_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('status', FundRealization::STATUS_PENDING_APPROVAL)
            ->orderBy('realization_date')
            ->orderBy('id')
            ->get();

        $posted = 0;
        foreach ($pending as $realization) {
            $this->fundRealizationService->approveAndPost($realization->id, $checker);
            $posted++;
        }

        return $posted;
    }

    private function computeGlBalanceByCode(int $organizationId, string $accountCode, string $normalBalance): string
    {
        $account = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', $accountCode)
            ->first();

        if (! $account) {
            return '0.00';
        }

        $rows = JournalLine::query()
            ->join('journal_entries as je', 'je.id', '=', 'journal_lines.journal_entry_id')
            ->where('je.organization_id', $organizationId)
            ->where('journal_lines.account_id', $account->id)
            ->where('je.entry_date', '<=', Juli2026GoldenWorkbookData::PERIOD_END)
            ->whereIn('je.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->select('journal_lines.debit', 'journal_lines.credit')
            ->get();

        $debit = '0.00';
        $credit = '0.00';
        foreach ($rows as $row) {
            $debit = bcadd($debit, Money::of((string) $row->debit)->getAmount(), 2);
            $credit = bcadd($credit, Money::of((string) $row->credit)->getAmount(), 2);
        }

        return $normalBalance === 'debit'
            ? bcsub($debit, $credit, 2)
            : bcsub($credit, $debit, 2);
    }

    private function assertValidActors(int $organizationId, User $maker, User $checker): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Akses lintas tenant ditolak untuk organisasi #{$organizationId}.");
        }

        if (! $maker->is_active || ! $checker->is_active) {
            throw new InvalidArgumentException('Maker dan Checker harus berstatus aktif.');
        }

        if ((int) $maker->id === (int) $checker->id) {
            throw new InvalidArgumentException('Pelanggaran DEC-002: Maker dan Checker P13.5 tidak boleh pengguna yang sama.');
        }

        if ((int) $maker->organization_id !== $organizationId || (int) $checker->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Maker dan Checker harus berasal dari organisasi #{$organizationId}.");
        }
    }
}
