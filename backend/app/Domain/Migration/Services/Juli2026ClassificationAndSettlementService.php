<?php

declare(strict_types=1);

namespace App\Domain\Migration\Services;

use App\Domain\Accounting\Enums\TransferPairingStatus;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\BankTransferPostingCoordinator;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Bank\Services\FingerprintGenerator;
use App\Domain\Classification\Enums\BusinessTransactionType;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Classification\Services\ClassificationRuleService;
use App\Domain\Classification\Services\TransactionClassificationService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundMatchStatus;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\FundBankMatchingService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookData;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Orchestrates Subphase P13.4 (Classification, Legacy Mapping Approval, Transfer Pairing,
 * Receivable Matching/Queueing & Fund Disbursement Staging for July 2026):
 *
 * 1. Approves Priority-1 ClassificationRules (Bank Interest 4200 & Bank Tax 5300) via DEC-002.
 * 2. Ensures mirror Leg IN BankTransaction for Rp50jt Penarikan Tunai (Tabungan 538 -> KAS-TUNAI-01, D-P13-04).
 * 3. Runs 7-tier TransactionClassificationService::classifyBatch() across all 315 July transactions (0 unclassified).
 * 4. Pairs both internal transfers via BankTransferPostingCoordinator (400jt & 50jt = P&L-neutral, 0 pending/ambiguous).
 * 5. Registers 30 Receivable PaymentReceipts (Rp 92.661.900,00):
 *    - 26 matched to exact Opening Balance invoices (1314/1316/1317 = Rp 89.665.400,00)
 *    - 4 exceptions (1315 = Rp 2.996.500,00) queued as REQUIRES_REVIEW per D-P13-03
 * 6. Matches all 44 outgoing 22xx fund disbursements (Rp 221.858.450,00) via FundBankMatchingService and stages
 *    pending_approval FundRealization documents ready for Maker-Checker posting in P13.5.
 *
 * Strictly zero GL mutation in P13.4 and zero float casts (BCMath only).
 */
class Juli2026ClassificationAndSettlementService
{
    public const RULE_BANK_INTEREST = 'P13-RULE-BANK-INTEREST';

    public const RULE_BANK_TAX = 'P13-RULE-BANK-TAX';

    public function __construct(
        protected ClassificationRuleService $ruleService,
        protected TransactionClassificationService $classificationService,
        protected BankTransferPostingCoordinator $transferCoordinator,
        protected PaymentReceiptService $paymentReceiptService,
        protected FundBankMatchingService $fundBankMatchingService,
        protected FundRealizationService $fundRealizationService,
    ) {}

    /**
     * Executes idempotent P13.4 classification, transfer pairing, AR matching & fund staging.
     *
     * @return array<string, mixed>
     */
    public function execute(int $organizationId, User $maker, User $checker): array
    {
        $this->assertValidActors($organizationId, $maker, $checker);

        return DB::transaction(function () use ($organizationId, $maker, $checker): array {
            // 1. Ensure Priority-1 approved rules for Bank Interest (4116 Bunga -> 4200) & Bank Tax (5116 Pajak -> 5300)
            $rulesCreated = $this->ensureApprovedClassificationRules($organizationId, $maker, $checker);

            // 2. Ensure mirror Leg IN BankTransaction for Rp50jt Penarikan Tunai on KAS-TUNAI-01 (D-P13-04)
            $mirrorCreated = $this->ensureCashWithdrawalMirrorLeg($organizationId);

            // 3. Classify all unposted July 2026 BankTransactions
            $classifyStats = $this->classifyAllTransactions($organizationId, $maker);

            // 4. Pair both internal bank transfers (400jt Tabungan->Giro304 & 50jt Tabungan->Kas)
            $transferStats = $this->pairInternalTransfers($organizationId, $checker);

            // 5. Stage 26 matched Receivable settlements (1314/1316/1317) + 4 exception receipts (1315, D-P13-03)
            $receivableStats = $this->stageReceivableReceipts($organizationId, $maker);

            // 6. Match 44 outgoing 22xx disbursements & stage pending_approval FundRealizations
            $fundStats = $this->stageFundRealizations($organizationId, $maker);

            // 7. Run verification gates
            $verification = $this->verifyStaging($organizationId);
            if (! $verification['all_gates_passed']) {
                throw new RuntimeException('Verifikasi gate P13.4 gagal: '.json_encode($verification));
            }

            $didMutate = $rulesCreated > 0
                || $mirrorCreated > 0
                || $classifyStats['newly_classified'] > 0
                || $transferStats['newly_paired'] > 0
                || $receivableStats['created_count'] > 0
                || $fundStats['created_count'] > 0;

            if ($didMutate) {
                AuditService::log(
                    action: 'GOLDEN_JULI_2026_CLASSIFIED_AND_STAGED',
                    modelType: BusinessTransaction::class,
                    modelId: $organizationId,
                    newValues: [
                        'rules_created' => $rulesCreated,
                        'mirror_created' => $mirrorCreated,
                        'classification' => $classifyStats,
                        'transfers' => $transferStats,
                        'receivables' => $receivableStats,
                        'funds' => $fundStats,
                        'verification' => $verification,
                    ],
                    notes: 'Klasifikasi 315 transaksi Juli 2026, pairing 2 transfer internal (D-P13-04), staging 30 bukti piutang (1314..1317 & D-P13-03), dan staging 44 realisasi dana 22xx selesai.',
                    userId: $checker->id,
                    organizationId: $organizationId
                );
            }

            return [
                'already_staged' => ! $didMutate,
                'rules_created' => $rulesCreated,
                'mirror_created' => $mirrorCreated,
                'classification' => $classifyStats,
                'transfers' => $transferStats,
                'receivables' => $receivableStats,
                'funds' => $fundStats,
                'verification' => $verification,
            ];
        });
    }

    /**
     * Read-only verification of all P13.4 staging gates.
     *
     * @return array<string, mixed>
     */
    public function verifyStaging(int $organizationId): array
    {
        $julyTxs = BusinessTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->get();

        $totalBizTx = $julyTxs->count();
        $unclassifiedCount = $julyTxs->filter(fn (BusinessTransaction $tx) => $tx->classification_status === ClassificationStatus::UNCLASSIFIED)->count();
        $suggestedCount = $julyTxs->filter(fn (BusinessTransaction $tx) => $tx->classification_status === ClassificationStatus::SUGGESTED)->count();

        $transfers = $julyTxs->where('transaction_type', BusinessTransactionType::BANK_TRANSFER->value);
        $pairedTransfers = $transfers->where('transfer_pairing_status', TransferPairingStatus::PAIRED->value);
        $unpairedTransfers = $transfers->where('transfer_pairing_status', '!=', TransferPairingStatus::PAIRED->value)->count();
        $transferAmountOut = '0.00';
        foreach ($pairedTransfers->where('direction', 'OUT') as $tr) {
            $transferAmountOut = bcadd($transferAmountOut, Money::of((string) $tr->amount)->getAmount(), 2);
        }

        // Receipts
        $identifiedReceipts = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('receipt_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('status', PaymentReceiptStatus::IDENTIFIED->value)
            ->get();
        $reviewReceipts = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('receipt_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('status', PaymentReceiptStatus::REQUIRES_REVIEW->value)
            ->get();

        $identifiedSum = '0.00';
        foreach ($identifiedReceipts as $r) {
            $identifiedSum = bcadd($identifiedSum, Money::of((string) $r->amount)->getAmount(), 2);
        }
        $reviewSum = '0.00';
        foreach ($reviewReceipts as $r) {
            $reviewSum = bcadd($reviewSum, Money::of((string) $r->amount)->getAmount(), 2);
        }

        $matchedBizArCount = $julyTxs
            ->where('transaction_type', BusinessTransactionType::RECEIVABLE_PAYMENT->value)
            ->where('receivable_match_status', ReceivableMatchStatus::EXACT_MATCH->value)
            ->whereNotNull('matched_receivable_id')
            ->count();

        // Fund disbursements
        $fundTxs = $julyTxs->where('transaction_type', BusinessTransactionType::ALLOCATION_DISBURSEMENT->value);
        $matchedFundTxs = $fundTxs
            ->where('fund_match_status', FundMatchStatus::EXACT_MATCH->value)
            ->whereNotNull('matched_fund_allocation_id');

        $pendingRealizations = FundRealization::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('realization_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->whereIn('status', [FundRealization::STATUS_PENDING_APPROVAL, FundRealization::STATUS_POSTED])
            ->get();

        $fundSum = '0.00';
        foreach ($pendingRealizations as $frl) {
            $fundSum = bcadd($fundSum, Money::of((string) $frl->amount)->getAmount(), 2);
        }

        $checks = [
            'total_business_transactions_315' => $totalBizTx === 315,
            'zero_unclassified' => $unclassifiedCount === 0,
            'zero_suggested' => $suggestedCount === 0,
            'transfers_paired_4_legs_450m' => $pairedTransfers->count() === 4
                && $unpairedTransfers === 0
                && bccomp($transferAmountOut, '450000000.00', 2) === 0,
            'identified_receipts_26_and_89665400' => $identifiedReceipts->count() === 26
                && $matchedBizArCount === 26
                && bccomp($identifiedSum, '89665400.00', 2) === 0,
            'review_receipts_1315_4_and_2996500' => $reviewReceipts->count() === 4
                && bccomp($reviewSum, '2996500.00', 2) === 0,
            'fund_realizations_44_and_221858450' => $fundTxs->count() === 44
                && $matchedFundTxs->count() === 44
                && $pendingRealizations->count() === 44
                && bccomp($fundSum, '221858450.00', 2) === 0,
        ];

        $allPassed = ! in_array(false, $checks, true);

        return [
            'all_gates_passed' => $allPassed,
            'counts' => [
                'business_transactions' => $totalBizTx,
                'unclassified' => $unclassifiedCount,
                'suggested' => $suggestedCount,
                'paired_transfer_legs' => $pairedTransfers->count(),
                'unpaired_transfer_legs' => $unpairedTransfers,
                'identified_receipts' => $identifiedReceipts->count(),
                'matched_receivable_biz_txs' => $matchedBizArCount,
                'review_receipts_1315' => $reviewReceipts->count(),
                'fund_disbursement_txs' => $fundTxs->count(),
                'matched_fund_txs' => $matchedFundTxs->count(),
                'staged_fund_realizations' => $pendingRealizations->count(),
            ],
            'amounts' => [
                'internal_transfers_out' => $transferAmountOut,
                'receivable_matched_settlements' => $identifiedSum,
                'receivable_1315_review_queue' => $reviewSum,
                'total_receivable_cash_in' => bcadd($identifiedSum, $reviewSum, 2),
                'fund_disbursements_total' => $fundSum,
            ],
            'checks' => $checks,
        ];
    }

    private function ensureApprovedClassificationRules(int $organizationId, User $maker, User $checker): int
    {
        $acc4200 = Account::withoutGlobalScopes()->where('organization_id', $organizationId)->where('code', '4200')->first();
        $acc5300 = Account::withoutGlobalScopes()->where('organization_id', $organizationId)->where('code', '5300')->first();

        if (! $acc4200 || ! $acc5300) {
            throw new RuntimeException("Akun 4200 atau 5300 tidak ditemukan pada organisasi #{$organizationId}.");
        }

        $specs = [
            [
                'name' => self::RULE_BANK_INTEREST,
                'priority' => 5,
                'direction' => 'IN',
                'pattern' => 'BUNGA REKENING',
                'transaction_type' => BusinessTransactionType::BANK_INTEREST->value,
                'target_account_id' => $acc4200->id,
                'description' => 'Override kode legacy 4116 khusus Bunga Rekening Bank -> COA 4200 (Pendapatan Bunga Bank).',
            ],
            [
                'name' => self::RULE_BANK_TAX,
                'priority' => 6,
                'direction' => 'OUT',
                'pattern' => 'PAJAK BULANAN',
                'transaction_type' => BusinessTransactionType::BANK_FEE_TAX->value,
                'target_account_id' => $acc5300->id,
                'description' => 'Override kode legacy 5116 khusus Pajak Bunga Bank -> COA 5300 (Beban Pajak Bunga Bank).',
            ],
        ];

        $created = 0;
        foreach ($specs as $spec) {
            $existing = ClassificationRule::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('name', $spec['name'])
                ->first();

            if ($existing) {
                continue;
            }

            $rule = $this->ruleService->create([
                'organization_id' => $organizationId,
                'name' => $spec['name'],
                'priority' => $spec['priority'],
                'is_active' => true,
                'rule_type' => 'KEYWORD',
                'direction' => $spec['direction'],
                'pattern' => $spec['pattern'],
                'pattern_type' => 'contains',
                'transaction_type' => $spec['transaction_type'],
                'target_account_id' => $spec['target_account_id'],
                'auto_post' => true,
                'confidence' => 1.00,
                'description' => $spec['description'],
            ], $maker);

            $rule->update([
                'version' => 1,
                'created_by' => $maker->id,
                'approved_by' => $checker->id,
                'approved_at' => now(),
                'effective_from' => Juli2026GoldenWorkbookData::PERIOD_START,
            ]);

            $created++;
        }

        return $created;
    }

    private function ensureCashWithdrawalMirrorLeg(int $organizationId): int
    {
        $cashBankAccount = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('account_number', 'KAS-TUNAI-01')
            ->first();

        if (! $cashBankAccount) {
            throw new RuntimeException("BankAccount 'KAS-TUNAI-01' tidak ditemukan pada organisasi #{$organizationId}.");
        }

        $tab538Account = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('account_number', '0106-01-000538-53-8')
            ->first();

        if (! $tab538Account) {
            throw new RuntimeException("BankAccount '0106-01-000538-53-8' tidak ditemukan pada organisasi #{$organizationId}.");
        }

        $outLegBankTx = BankTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('bank_account_id', $tab538Account->id)
            ->where('transaction_date', '2026-07-15')
            ->where('direction', BankTransactionDirection::OUT->value)
            ->where('amount', '50000000.00')
            ->first();

        if (! $outLegBankTx) {
            throw new RuntimeException('Mutasi keluar Penarikan Tunai Rp50.000.000,00 pada BRI Tabungan 538 (2026-07-15) tidak ditemukan.');
        }

        $internalCounterparty = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', 'INTERNAL-LP-MAARIF')
            ->first();

        $description = '[1101] PENARIKAN TUNAI DARI BRI TABUNGAN 538 (D-P13-04)';
        $fingerprint = FingerprintGenerator::generate(
            organizationId: $organizationId,
            bankAccountId: $cashBankAccount->id,
            normalizedDate: '2026-07-15',
            rowSequence: 901,
            direction: BankTransactionDirection::IN->value,
            amountDecimal: '50000000.00',
            normalizedDescription: $description
        );

        $exists = BankTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('fingerprint', $fingerprint)
            ->exists();

        if ($exists) {
            return 0;
        }

        BankTransaction::create([
            'organization_id' => $organizationId,
            'bank_account_id' => $cashBankAccount->id,
            'bank_import_id' => null,
            'raw_source_id' => null,
            'row_sequence' => 901,
            'transaction_date' => '2026-07-15',
            'direction' => BankTransactionDirection::IN,
            'amount' => '50000000.00',
            'balance_after' => null,
            'description' => $description,
            'reference_number' => '1101',
            'raw_counterparty_name' => $internalCounterparty?->name,
            'counterparty_id' => $internalCounterparty?->id,
            'fingerprint' => $fingerprint,
            'status' => BankTransactionStatus::UNMATCHED,
            'notes' => 'Pasangan Leg IN untuk Penarikan Tunai Tabungan 538 Row 30 (D-P13-04).',
        ]);

        return 1;
    }

    /**
     * @return array{total_candidates: int, newly_classified: int, already_classified: int}
     */
    private function classifyAllTransactions(int $organizationId, User $actor): array
    {
        $bankTxs = BankTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $toClassifyIds = [];
        $already = 0;

        foreach ($bankTxs as $btx) {
            $existingBiz = BusinessTransaction::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('bank_transaction_id', $btx->id)
                ->first();

            if ($existingBiz && ($existingBiz->isPosted() || $existingBiz->classification_status === ClassificationStatus::CLASSIFIED)) {
                $already++;

                continue;
            }

            $toClassifyIds[] = $btx->id;
        }

        if (! empty($toClassifyIds)) {
            $this->classificationService->classifyBatch($toClassifyIds, $actor);
        }

        return [
            'total_candidates' => $bankTxs->count(),
            'newly_classified' => count($toClassifyIds),
            'already_classified' => $already,
        ];
    }

    /**
     * @return array{total_checked: int, newly_paired: int, already_paired: int}
     */
    private function pairInternalTransfers(int $organizationId, User $checker): array
    {
        $transfers = BusinessTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('transaction_type', BusinessTransactionType::BANK_TRANSFER->value)
            ->orderBy('id')
            ->get();

        $alreadyPaired = $transfers->where('transfer_pairing_status', TransferPairingStatus::PAIRED->value)->count();
        $batchResult = $this->transferCoordinator->batchDetectAndPair($organizationId, $checker);

        return [
            'total_checked' => $transfers->count(),
            'newly_paired' => $batchResult['paired_count'],
            'already_paired' => $alreadyPaired,
        ];
    }

    /**
     * @return array{created_count: int, skipped_count: int, matched_total: string, exception_1315_total: string}
     */
    private function stageReceivableReceipts(int $organizationId, User $maker): array
    {
        $cohortSchool = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', 'SCH-COHORT-LPM')
            ->first();

        if (! $cohortSchool) {
            throw new RuntimeException("Counterparty agregat 'SCH-COHORT-LPM' tidak ditemukan pada organisasi #{$organizationId}.");
        }

        $arBizTxs = BusinessTransaction::withoutGlobalScopes()
            ->with('bankTransaction')
            ->where('organization_id', $organizationId)
            ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('transaction_type', BusinessTransactionType::RECEIVABLE_PAYMENT->value)
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $created = 0;
        $skipped = 0;
        $matchedTotal = '0.00';
        $exception1315Total = '0.00';

        foreach ($arBizTxs as $bizTx) {
            $bankTx = $bizTx->bankTransaction;
            if (! $bankTx) {
                throw new RuntimeException("BusinessTransaction #{$bizTx->id} tidak memiliki tautan BankTransaction.");
            }

            $legacyCode = (string) ($bankTx->reference_number ?? '');
            $amt = Money::of((string) $bankTx->amount)->getAmount();

            $existingReceipt = PaymentReceipt::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('bank_transaction_id', $bankTx->id)
                ->first();

            // Exception path: 1315 has NO opening AR per 2026-07-01 (D-P13-03)
            if ($legacyCode === '1315') {
                if (! $existingReceipt) {
                    $receipt = $this->paymentReceiptService->registerFromBankTransaction($bankTx->id, $maker);
                    $receipt->update([
                        'status' => PaymentReceiptStatus::REQUIRES_REVIEW,
                        'description' => ($receipt->description ?? '').' [D-P13-03: Kode 1315 tanpa saldo awal per 1 Jul 2026]',
                    ]);
                    $created++;
                } else {
                    $skipped++;
                }

                if ($bizTx->receivable_match_status !== ReceivableMatchStatus::UNMATCHED->value) {
                    $bizTx->update([
                        'matched_receivable_id' => null,
                        'receivable_match_status' => ReceivableMatchStatus::UNMATCHED->value,
                        'receivable_match_evidence' => [
                            'decision_id' => 'D-P13-03',
                            'legacy_code' => '1315',
                            'reason' => 'Kode 1315 tidak memiliki Opening AR pada NERACA AWAL BULAN 1 Juli 2026; dialihkan ke Unapplied Cash (2200) / Review Queue.',
                        ],
                    ]);
                }

                $exception1315Total = bcadd($exception1315Total, $amt, 2);

                continue;
            }

            // Settlement path: 1314, 1316, 1317
            $targetInvoice = $this->resolveOpeningInvoiceForReceipt($organizationId, $legacyCode, $bankTx, $cohortSchool);

            if (! $existingReceipt) {
                $payerName = $bankTx->raw_counterparty_name
                    ?? trim(preg_replace('/^\[[^\]]+\]\s*/', '', (string) $bankTx->description));

                $receipt = $this->paymentReceiptService->registerFromBankTransaction($bankTx->id, $maker, [
                    'counterparty_id' => $targetInvoice->counterparty_id,
                    'payer_name' => $payerName,
                ]);
                $receipt->update([
                    'status' => PaymentReceiptStatus::IDENTIFIED,
                    'description' => ($receipt->description ?? '')." [Matched: {$targetInvoice->receivable_number}]",
                ]);
                $created++;
            } else {
                $skipped++;
            }

            if ((int) $bizTx->matched_receivable_id !== (int) $targetInvoice->id
                || $bizTx->receivable_match_status !== ReceivableMatchStatus::EXACT_MATCH->value) {
                $bizTx->update([
                    'counterparty_id' => $targetInvoice->counterparty_id,
                    'matched_receivable_id' => $targetInvoice->id,
                    'receivable_match_status' => ReceivableMatchStatus::EXACT_MATCH->value,
                    'receivable_match_evidence' => [
                        'match_tier' => 'P13_4_OPENING_AR_DETERMINISTIC',
                        'legacy_code' => $legacyCode,
                        'matched_invoice_id' => $targetInvoice->id,
                        'matched_invoice_number' => $targetInvoice->receivable_number,
                    ],
                ]);
            }

            $matchedTotal = bcadd($matchedTotal, $amt, 2);
        }

        return [
            'created_count' => $created,
            'skipped_count' => $skipped,
            'matched_total' => $matchedTotal,
            'exception_1315_total' => $exception1315Total,
        ];
    }

    private function resolveOpeningInvoiceForReceipt(
        int $organizationId,
        string $legacyCode,
        BankTransaction $bankTx,
        Counterparty $cohortSchool
    ): Receivable {
        $billingPeriod = 'OP-'.$legacyCode;

        // First try exact individual school invoice matching counterparty_id + billing_period
        if ($bankTx->counterparty_id !== null) {
            $schoolInvoice = Receivable::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('receivable_type', ReceivableType::OPENING_BALANCE->value)
                ->where('billing_period', $billingPeriod)
                ->where('counterparty_id', (int) $bankTx->counterparty_id)
                ->whereIn('status', [
                    InvoiceStatus::ISSUED->value,
                    InvoiceStatus::PARTIALLY_PAID->value,
                ])
                ->first();

            if ($schoolInvoice) {
                return $schoolInvoice;
            }
        }

        // Fallback to aggregate cohort invoice for unassigned / cash lump-sum schools (e.g. Adimulya / Karangmangu 1314)
        $cohortInvoice = Receivable::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('receivable_type', ReceivableType::OPENING_BALANCE->value)
            ->where('billing_period', $billingPeriod)
            ->where('counterparty_id', $cohortSchool->id)
            ->where('description', 'LIKE', self::AR_COHORT_HINT($legacyCode).'%')
            ->first();

        if (! $cohortInvoice) {
            throw new RuntimeException(
                "Invoice Saldo Awal untuk kode '{$legacyCode}' dan BankTransaction #{$bankTx->id} tidak ditemukan."
            );
        }

        return $cohortInvoice;
    }

    private static function AR_COHORT_HINT(string $legacyCode): string
    {
        return "[P13.2-AR:POST-{$legacyCode}-COHORT]";
    }

    /**
     * @return array{created_count: int, skipped_count: int, total_amount: string}
     */
    private function stageFundRealizations(int $organizationId, User $maker): array
    {
        $fundBizTxs = BusinessTransaction::withoutGlobalScopes()
            ->with('bankTransaction')
            ->where('organization_id', $organizationId)
            ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('transaction_type', BusinessTransactionType::ALLOCATION_DISBURSEMENT->value)
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $created = 0;
        $skipped = 0;
        $total = '0.00';

        foreach ($fundBizTxs as $bizTx) {
            $matchResult = $this->fundBankMatchingService->matchBusinessTransaction($bizTx, $maker);
            if ($matchResult->status !== FundMatchStatus::EXACT_MATCH || ! $matchResult->matchedFundAllocationId) {
                throw new RuntimeException(
                    "Pencairan dana {$bizTx->transaction_number} gagal EXACT_MATCH: [{$matchResult->reasonCode}] {$matchResult->message}"
                );
            }

            $amt = Money::of((string) $bizTx->amount)->getAmount();

            $existingFrl = FundRealization::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('business_transaction_id', $bizTx->id)
                ->whereNotIn('status', [FundRealization::STATUS_REJECTED, FundRealization::STATUS_CANCELLED, FundRealization::STATUS_REVERSED])
                ->first();

            if ($existingFrl) {
                if ($existingFrl->status === FundRealization::STATUS_DRAFT) {
                    $this->fundRealizationService->submit($existingFrl->id, $maker);
                }
                $skipped++;
                $total = bcadd($total, (string) $existingFrl->amount, 2);

                continue;
            }

            $bankAccountId = $bizTx->bankTransaction?->bank_account_id;
            if (! $bankAccountId) {
                throw new RuntimeException("BusinessTransaction #{$bizTx->id} tidak memiliki bank_account_id.");
            }

            $frl = $this->fundRealizationService->createDraft([
                'organization_id' => $organizationId,
                'fund_allocation_id' => $matchResult->matchedFundAllocationId,
                'from_committed' => false,
                'realization_date' => $bizTx->transaction_date->format('Y-m-d'),
                'counterparty_id' => $bizTx->counterparty_id,
                'bank_account_id' => $bankAccountId,
                'business_transaction_id' => $bizTx->id,
                'amount' => $amt,
                'description' => $bizTx->description,
            ], $maker, "P13.4-FRL-BT-{$bizTx->id}");

            $this->fundRealizationService->submit($frl->id, $maker);

            $created++;
            $total = bcadd($total, $amt, 2);
        }

        return [
            'created_count' => $created,
            'skipped_count' => $skipped,
            'total_amount' => $total,
        ];
    }

    private function assertValidActors(int $organizationId, User $maker, User $checker): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                'Tenant aktif #'.TenantContext::getTenantId()." tidak cocok dengan organisasi target #{$organizationId}."
            );
        }

        if (! $maker->is_active || ! $checker->is_active) {
            throw new InvalidArgumentException('Maker dan Checker wajib berstatus aktif.');
        }

        if (! $maker->isSuperAdmin() && $maker->organization_id !== null && (int) $maker->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Maker User #{$maker->id} bukan milik organisasi #{$organizationId}.");
        }

        if (! $checker->isSuperAdmin() && $checker->organization_id !== null && (int) $checker->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Checker User #{$checker->id} bukan milik organisasi #{$organizationId}.");
        }

        if ((int) $maker->id === (int) $checker->id) {
            throw new InvalidArgumentException('Pelanggaran Segregation of Duties (DEC-002): Maker dan Checker tidak boleh sama.');
        }
    }
}
