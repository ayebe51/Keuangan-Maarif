<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\Services\AutoPostExecutionCoordinator;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Counterparty\Models\CounterpartyAlias;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\BankMatchEvaluationResult;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Exceptions\InvalidReceivableSubjectException;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Deterministic Bank Transaction to Receivable Invoice Matching Engine (Subphase P8.6).
 *
 * Enforces TD-02 Anti-Guessing Guarantee and RSK-06 Anti-Lapping Protection:
 * - Only an explicit, unique invoice reference in the bank narrative/reference with exact
 *   BCMath monetary equality and consistent active ROLE_SCHOOL counterparty yields EXACT_MATCH.
 * - Missing invoice numbers, multiple invoice references, partial/overpayment amounts, or
 *   counterparty mismatches are deterministically routed to the Human Review Queue.
 */
class ReceivableBankMatchingService
{
    public function __construct(
        protected ReceivableSubjectValidator $subjectValidator,
        protected AccountMappingResolver $accountResolver,
        protected AutoPostExecutionCoordinator $autoPostCoordinator,
        protected ?SchoolProfileService $schoolProfileService = null
    ) {}

    /**
     * Extracts canonical Phase 8 (INV/LPM/...) and legacy (INV-..., RCV-...) invoice tokens
     * deterministically from bank transfer narrative and reference strings.
     *
     * @return list<string>
     */
    public function extractInvoiceTokens(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $pattern = '/\b(?:INV\/LPM\/\d+\/\d{4}\/\d{2}\/\d+|INV-[A-Z0-9][A-Z0-9\-\/]*|RCV-[A-Z0-9][A-Z0-9\-\/]*)\b/i';
        if (! preg_match_all($pattern, $text, $matches)) {
            return [];
        }

        $tokens = [];
        foreach ($matches[0] as $rawToken) {
            $normalized = strtoupper(rtrim($rawToken, '.,;:)/-'));
            if ($normalized !== '') {
                $tokens[] = $normalized;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Extracts candidate BRI Smart Billing (BRIVA) virtual account or customer ID tokens
     * from bank transfer narrative/reference strings.
     *
     * @return list<string>
     */
    public function extractBrivaTokens(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $tokens = [];

        // Explicit BRIVA / VA / Customer ID prefix: e.g. "BRIVA 168100469101001", "VA: 168100469101001", "BRIVA-10100"
        if (preg_match_all('/\b(?:BRIVA|SMART[\s_-]*BILLING|CUST[\s_-]*ID|VA)\s*[:#=-]?\s*([0-9]{5,18})\b/i', $text, $prefixed)) {
            foreach ($prefixed[1] as $tok) {
                $tokens[] = trim($tok);
            }
        }

        // Canonical BRI LP Ma'arif institutional BRIVA prefix (1681004691xxxx+)
        if (preg_match_all('/\b(1681004691\d{4,8})\b/', $text, $briInstitutional)) {
            foreach ($briInstitutional[1] as $tok) {
                $tokens[] = trim($tok);
            }
        }

        // Standalone long VA digit strings (10-18 digits), validated later against active SchoolProfile BRIVA bindings
        if (preg_match_all('/\b(\d{10,18})\b/', $text, $longNumbers)) {
            foreach ($longNumbers[1] as $tok) {
                $tokens[] = trim($tok);
            }
        }

        return array_values(array_unique(array_filter($tokens, static fn (string $t): bool => $t !== '')));
    }

    /**
     * Matches a single BusinessTransaction (incoming bank/cash payment) deterministically
     * against eligible open invoices in the same organization.
     */
    public function matchBusinessTransaction(BusinessTransaction|int $transaction, ?User $actor = null): BankMatchEvaluationResult
    {
        return DB::transaction(function () use ($transaction, $actor) {
            $txId = $transaction instanceof BusinessTransaction ? $transaction->id : (int) $transaction;

            $tx = BusinessTransaction::withoutGlobalScopes()
                ->with(['bankTransaction'])
                ->where('id', $txId)
                ->lockForUpdate()
                ->first();

            if (! $tx) {
                throw new InvalidArgumentException("BusinessTransaction #{$txId} tidak ditemukan.");
            }

            $orgId = (int) $tx->organization_id;
            if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                throw new CrossTenantViolationException(
                    "BusinessTransaction #{$tx->id} berada di organisasi #{$orgId}, tidak sesuai tenant aktif #".TenantContext::getTenantId()
                );
            }

            // Idempotency guard: already posted / auto-allocated transactions are never re-matched
            if ($tx->isPosted() || $tx->receivable_match_status === ReceivableMatchStatus::AUTO_ALLOCATED->value) {
                return new BankMatchEvaluationResult(
                    businessTransactionId: $tx->id,
                    status: ReceivableMatchStatus::AUTO_ALLOCATED,
                    reasonCode: 'ALREADY_POSTED_OR_ALLOCATED',
                    message: "Transaksi {$tx->transaction_number} sudah diposting/dialokasikan sebelumnya.",
                    matchedReceivableId: $tx->matched_receivable_id ? (int) $tx->matched_receivable_id : null,
                    counterpartyId: $tx->counterparty_id ? (int) $tx->counterparty_id : null,
                    evidence: is_array($tx->receivable_match_evidence) ? $tx->receivable_match_evidence : [],
                    autoPostCandidate: false
                );
            }

            // Direction & positive amount guard (Rule R01: Bank Credit = IN)
            if (strtoupper((string) $tx->direction) !== 'IN') {
                return $this->persistNonMatchOutcome(
                    tx: $tx,
                    status: ReceivableMatchStatus::UNMATCHED,
                    reasonCode: 'INVALID_DIRECTION',
                    message: "Pencocokan piutang hanya berlaku untuk transaksi kas masuk (direction = IN), diterima: {$tx->direction}.",
                    evidence: ['direction' => $tx->direction],
                    actor: $actor
                );
            }

            $txAmount = Money::of($tx->amount);
            if (! $txAmount->isPositive()) {
                return $this->persistNonMatchOutcome(
                    tx: $tx,
                    status: ReceivableMatchStatus::UNMATCHED,
                    reasonCode: 'NON_POSITIVE_AMOUNT',
                    message: 'Nominal transaksi harus lebih besar dari Rp 0,00.',
                    evidence: ['amount' => $txAmount->getAmount()],
                    actor: $actor
                );
            }

            $bankTx = $tx->bankTransaction;
            $narrative = trim(implode(' ', array_filter([
                $bankTx?->description,
                $bankTx?->reference_number,
                $tx->description,
                $tx->notes,
            ])));

            $tokens = $this->extractInvoiceTokens($narrative);
            $eligibleStatuses = $this->eligibleInvoiceStatuses();

            // TIER 1: Explicit Invoice Reference Extraction
            if (count($tokens) > 1) {
                $candidateIds = Receivable::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->whereIn('status', $eligibleStatuses)
                    ->where(function ($q) use ($tokens) {
                        foreach ($tokens as $tok) {
                            $q->orWhereRaw('UPPER(receivable_number) = ?', [$tok]);
                        }
                    })
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                return $this->persistNonMatchOutcome(
                    tx: $tx,
                    status: ReceivableMatchStatus::AMBIGUOUS,
                    reasonCode: 'MULTIPLE_INVOICE_REFERENCES',
                    message: 'Berita transfer mencantumkan lebih dari satu nomor invoice ('.implode(', ', $tokens).'). Dialihkan ke antrean review manusia untuk alokasi manual.',
                    evidence: [
                        'extracted_tokens' => $tokens,
                        'candidate_receivable_ids' => $candidateIds,
                    ],
                    candidateIds: $candidateIds,
                    actor: $actor
                );
            }

            if (count($tokens) === 1) {
                $token = $tokens[0];

                $invoice = Receivable::withoutGlobalScopes()
                    ->with(['counterparty', 'items.billingType'])
                    ->where('organization_id', $orgId)
                    ->whereRaw('UPPER(receivable_number) = ?', [$token])
                    ->first();

                if (! $invoice) {
                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: ReceivableMatchStatus::UNMATCHED,
                        reasonCode: 'INVOICE_NOT_FOUND',
                        message: "Nomor invoice '{$token}' tidak ditemukan pada organisasi #{$orgId}.",
                        evidence: ['extracted_token' => $token],
                        actor: $actor
                    );
                }

                if (! in_array($invoice->status->value, $eligibleStatuses, true) || ! Money::of($invoice->outstanding_amount)->isPositive()) {
                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: ReceivableMatchStatus::AMBIGUOUS,
                        reasonCode: 'INVOICE_NOT_ELIGIBLE',
                        message: "Invoice {$invoice->receivable_number} berstatus '{$invoice->status->value}' dengan sisa Rp {$invoice->outstanding_amount}; tidak dapat di-auto-allocate.",
                        evidence: [
                            'extracted_token' => $token,
                            'receivable_id' => $invoice->id,
                            'invoice_status' => $invoice->status->value,
                            'outstanding_amount' => (string) $invoice->outstanding_amount,
                        ],
                        candidateIds: [$invoice->id],
                        actor: $actor
                    );
                }

                // Validate invoice counterparty is active ROLE_SCHOOL in same tenant
                try {
                    if (! $invoice->counterparty) {
                        throw new InvalidReceivableSubjectException("Invoice {$invoice->receivable_number} tidak memiliki lembaga terkait.");
                    }
                    $this->subjectValidator->validate($invoice->counterparty, $orgId);
                } catch (InvalidReceivableSubjectException $e) {
                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: ReceivableMatchStatus::AMBIGUOUS,
                        reasonCode: 'INVALID_RECEIVABLE_SUBJECT',
                        message: $e->getMessage(),
                        evidence: [
                            'extracted_token' => $token,
                            'receivable_id' => $invoice->id,
                        ],
                        candidateIds: [$invoice->id],
                        actor: $actor
                    );
                }

                // RSK-06 Anti-Lapping Check: Counterparty consistency verification
                $resolvedPayerId = $this->resolvePayerCounterpartyId($tx, $bankTx, $orgId);
                if ($resolvedPayerId !== null && $resolvedPayerId !== (int) $invoice->counterparty_id) {
                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: ReceivableMatchStatus::AMBIGUOUS,
                        reasonCode: 'COUNTERPARTY_MISMATCH_WITH_INVOICE',
                        message: "Pembayar pada transaksi (#{$resolvedPayerId}) berbeda dengan pemilik invoice {$invoice->receivable_number} (#{$invoice->counterparty_id}). Dialihkan ke review manusia (RSK-06).",
                        evidence: [
                            'extracted_token' => $token,
                            'receivable_id' => $invoice->id,
                            'invoice_counterparty_id' => (int) $invoice->counterparty_id,
                            'detected_payer_counterparty_id' => $resolvedPayerId,
                        ],
                        candidateIds: [$invoice->id],
                        actor: $actor
                    );
                }

                $invoiceOutstanding = Money::of($invoice->outstanding_amount);

                // Exact BCMath monetary comparison (zero floats)
                if ($txAmount->isGreaterThan($invoiceOutstanding)) {
                    $excess = $txAmount->subtract($invoiceOutstanding)->getAmount();

                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: ReceivableMatchStatus::OVERPAYMENT_REQUIRES_REVIEW,
                        reasonCode: 'EXCEEDS_INVOICE_OUTSTANDING',
                        message: "Nominal transfer Rp {$txAmount->getAmount()} melebihi sisa tagihan {$invoice->receivable_number} (Rp {$invoiceOutstanding->getAmount()}); kelebihan Rp {$excess} memerlukan review manusia.",
                        evidence: [
                            'extracted_token' => $token,
                            'receivable_id' => $invoice->id,
                            'receivable_number' => $invoice->receivable_number,
                            'transaction_amount' => $txAmount->getAmount(),
                            'invoice_outstanding' => $invoiceOutstanding->getAmount(),
                            'excess_amount' => $excess,
                        ],
                        candidateIds: [$invoice->id],
                        counterpartyId: (int) $invoice->counterparty_id,
                        actor: $actor
                    );
                }

                if ($txAmount->isLessThan($invoiceOutstanding)) {
                    $shortfall = $invoiceOutstanding->subtract($txAmount)->getAmount();

                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: ReceivableMatchStatus::PARTIAL_REQUIRES_REVIEW,
                        reasonCode: 'BELOW_INVOICE_OUTSTANDING',
                        message: "Nominal transfer Rp {$txAmount->getAmount()} lebih kecil dari sisa tagihan {$invoice->receivable_number} (Rp {$invoiceOutstanding->getAmount()}); pembayaran parsial (kurang Rp {$shortfall}) memerlukan review manusia.",
                        evidence: [
                            'extracted_token' => $token,
                            'receivable_id' => $invoice->id,
                            'receivable_number' => $invoice->receivable_number,
                            'transaction_amount' => $txAmount->getAmount(),
                            'invoice_outstanding' => $invoiceOutstanding->getAmount(),
                            'shortfall_amount' => $shortfall,
                        ],
                        candidateIds: [$invoice->id],
                        counterpartyId: (int) $invoice->counterparty_id,
                        actor: $actor
                    );
                }

                // TIER 1 EXACT MATCH: Unique invoice reference + consistent school + exact amount!
                $receivableAccount = $this->resolveReceivableAccountForInvoice($invoice, $orgId);

                $evidence = [
                    'match_tier' => 'TIER_1_EXACT_INVOICE_REFERENCE',
                    'extracted_token' => $token,
                    'receivable_id' => $invoice->id,
                    'receivable_number' => $invoice->receivable_number,
                    'counterparty_id' => (int) $invoice->counterparty_id,
                    'counterparty_name' => $invoice->counterparty->name,
                    'receivable_account_id' => $receivableAccount->id,
                    'transaction_amount' => $txAmount->getAmount(),
                    'invoice_outstanding' => $invoiceOutstanding->getAmount(),
                    'matched_at' => now()->toIso8601String(),
                ];

                $tx->matched_receivable_id = $invoice->id;
                $tx->receivable_match_status = ReceivableMatchStatus::EXACT_MATCH->value;
                $tx->receivable_match_evidence = $evidence;
                $tx->counterparty_id = $invoice->counterparty_id;
                $tx->target_account_id = $receivableAccount->id;
                $tx->save();

                $receipt = $this->findLinkedReceipt($tx);
                if ($receipt && $receipt->status === PaymentReceiptStatus::REQUIRES_REVIEW) {
                    $receipt->counterparty_id = $invoice->counterparty_id;
                    $receipt->status = PaymentReceiptStatus::IDENTIFIED;
                    $receipt->review_reason = null;
                    $receipt->save();
                }

                $this->logMatchAudit($tx, ReceivableMatchStatus::EXACT_MATCH, 'EXACT_INVOICE_MATCH', $evidence, $actor);

                return new BankMatchEvaluationResult(
                    businessTransactionId: $tx->id,
                    status: ReceivableMatchStatus::EXACT_MATCH,
                    reasonCode: 'EXACT_INVOICE_MATCH',
                    message: "Pencocokan deterministik tepat dengan tagihan {$invoice->receivable_number} (Rp {$txAmount->getAmount()}).",
                    matchedReceivableId: $invoice->id,
                    candidateReceivableIds: [$invoice->id],
                    counterpartyId: (int) $invoice->counterparty_id,
                    evidence: $evidence,
                    autoPostCandidate: true,
                    paymentReceiptId: $receipt?->id
                );
            }

            // TIER 2A: BRI Smart Billing (BRIVA) Deterministic School Profile & FIFO Tuition Matching (Phase 17)
            $brivaOutcome = $this->evaluateBrivaTier($tx, $bankTx, $narrative, $txAmount, $orgId, $eligibleStatuses, $actor);
            if ($brivaOutcome !== null) {
                return $brivaOutcome;
            }

            // TIER 2 / TIER 3: No Invoice Reference Present — Anti-Guessing Guarantee (TD-02)
            // Never auto-allocates without an explicit invoice reference; surfaces candidates for human review.
            $resolvedCounterpartyId = $this->resolvePayerCounterpartyId($tx, $bankTx, $orgId);
            if ($resolvedCounterpartyId !== null) {
                $openInvoices = Receivable::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('counterparty_id', $resolvedCounterpartyId)
                    ->whereIn('status', $eligibleStatuses)
                    ->where('outstanding_amount', '>', '0.00')
                    ->orderBy('due_date', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                if ($openInvoices->isNotEmpty()) {
                    $exactAmountIds = $openInvoices
                        ->filter(fn (Receivable $r) => Money::of($r->outstanding_amount)->equals($txAmount))
                        ->pluck('id')
                        ->map(fn ($id) => (int) $id)
                        ->values()
                        ->all();

                    $allCandidateIds = $openInvoices
                        ->pluck('id')
                        ->map(fn ($id) => (int) $id)
                        ->values()
                        ->all();

                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: ReceivableMatchStatus::AMBIGUOUS,
                        reasonCode: 'NO_INVOICE_REFERENCE_REQUIRES_HUMAN_REVIEW',
                        message: 'Transaksi tidak mencantumkan nomor invoice pada berita transfer. Ditemukan '.count($allCandidateIds).' tagihan terbuka untuk lembaga terkait; dialihkan ke antrean review manusia (Anti-Guessing TD-02).',
                        evidence: [
                            'match_tier' => 'TIER_2_NO_INVOICE_REFERENCE',
                            'counterparty_id' => $resolvedCounterpartyId,
                            'exact_amount_candidate_ids' => $exactAmountIds,
                            'all_open_candidate_ids' => $allCandidateIds,
                            'transaction_amount' => $txAmount->getAmount(),
                        ],
                        candidateIds: ! empty($exactAmountIds) ? $exactAmountIds : $allCandidateIds,
                        counterpartyId: $resolvedCounterpartyId,
                        actor: $actor
                    );
                }
            }

            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: ReceivableMatchStatus::UNMATCHED,
                reasonCode: 'NO_MATCHING_INVOICE_OR_COUNTERPARTY',
                message: 'Tidak ditemukan nomor invoice maupun tagihan terbuka yang cocok; dialihkan ke antrean Unapplied Cash / review manusia.',
                evidence: [
                    'match_tier' => 'TIER_3_UNMATCHED',
                    'detected_counterparty_id' => $resolvedCounterpartyId,
                    'transaction_amount' => $txAmount->getAmount(),
                ],
                counterpartyId: $resolvedCounterpartyId,
                actor: $actor
            );
        });
    }

    /**
     * Convenience wrapper to match starting from a BankTransaction.
     */
    public function matchBankTransaction(BankTransaction|int $bankTransaction, ?User $actor = null): BankMatchEvaluationResult
    {
        $btId = $bankTransaction instanceof BankTransaction ? $bankTransaction->id : (int) $bankTransaction;
        $bankTx = BankTransaction::withoutGlobalScopes()->find($btId);
        if (! $bankTx) {
            throw new InvalidArgumentException("BankTransaction #{$btId} tidak ditemukan.");
        }

        $orgId = (int) $bankTx->organization_id;
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
            throw new CrossTenantViolationException("BankTransaction #{$btId} berada di organisasi lain.");
        }

        $bizTx = $bankTx->business_transaction_id
            ? BusinessTransaction::withoutGlobalScopes()->find($bankTx->business_transaction_id)
            : BusinessTransaction::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('bank_transaction_id', $bankTx->id)
                ->first();

        if (! $bizTx) {
            throw new InvalidArgumentException("BankTransaction #{$btId} belum memiliki BusinessTransaction terklasifikasi.");
        }

        return $this->matchBusinessTransaction($bizTx, $actor);
    }

    /**
     * Runs deterministic bank matching and, when EXACT_MATCH and $executeAutoPost is true,
     * attempts automated posting through AutoPostExecutionCoordinator (all 11 Phase 7 gates).
     *
     * @return array<string, mixed>
     */
    public function matchAndAutoPost(
        BusinessTransaction|int $transaction,
        bool $executeAutoPost = true,
        ?User $actor = null
    ): array {
        $matchResult = $this->matchBusinessTransaction($transaction, $actor);

        $response = [
            'business_transaction_id' => $matchResult->businessTransactionId,
            'match_status' => $matchResult->status->value,
            'match_reason_code' => $matchResult->reasonCode,
            'match_message' => $matchResult->message,
            'matched_receivable_id' => $matchResult->matchedReceivableId,
            'candidate_receivable_ids' => $matchResult->candidateReceivableIds,
            'counterparty_id' => $matchResult->counterpartyId,
            'auto_post_attempted' => false,
            'auto_posted' => false,
            'auto_post_outcome' => null,
            'auto_post_reason_code' => null,
            'journal_entry_id' => null,
            'allocation_id' => null,
        ];

        if ($executeAutoPost && $matchResult->isExactMatch()) {
            $response['auto_post_attempted'] = true;
            $exec = $this->autoPostCoordinator->execute($matchResult->businessTransactionId);
            $response['auto_posted'] = (bool) ($exec['success'] && ! ($exec['is_duplicate'] ?? false));
            $response['auto_post_outcome'] = $exec['outcome'] ?? null;
            $response['auto_post_reason_code'] = $exec['reason_code'] ?? null;
            $response['auto_post_message'] = $exec['message'] ?? null;
            $response['journal_entry_id'] = $exec['data']['journal_entry_id'] ?? null;
            $response['allocation_id'] = $exec['data']['allocation_id'] ?? null;
        }

        return $response;
    }

    /**
     * Batch deterministic matching (+ optional auto-post execution) within a tenant.
     *
     * @param  list<int>  $businessTransactionIds
     * @return array<string, mixed>
     */
    public function matchBatch(
        int $organizationId,
        array $businessTransactionIds = [],
        bool $executeAutoPost = true,
        int $limit = 50,
        ?User $actor = null
    ): array {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Cross-tenant batch auto-match ditolak untuk organisasi #{$organizationId}.");
        }

        $limit = max(1, min($limit, 200));

        if (! empty($businessTransactionIds)) {
            $targetIds = BusinessTransaction::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $businessTransactionIds)
                ->orderBy('transaction_date', 'asc')
                ->orderBy('id', 'asc')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        } else {
            $targetIds = BusinessTransaction::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereNull('posted_journal_entry_id')
                ->whereIn('status', ['draft', 'approved'])
                ->where('transaction_type', 'RECEIVABLE_PAYMENT')
                ->where('direction', 'IN')
                ->where('amount', '>', 0)
                ->orderBy('transaction_date', 'asc')
                ->orderBy('id', 'asc')
                ->limit($limit)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $summary = [
            'organization_id' => $organizationId,
            'total_evaluated' => count($targetIds),
            'matched_exact_count' => 0,
            'auto_posted_count' => 0,
            'routed_to_review_count' => 0,
            'unmatched_count' => 0,
            'skipped_count' => 0,
            'results' => [],
        ];

        foreach ($targetIds as $txId) {
            $item = $this->matchAndAutoPost($txId, $executeAutoPost, $actor);
            $summary['results'][] = $item;

            if ($item['match_status'] === ReceivableMatchStatus::EXACT_MATCH->value) {
                $summary['matched_exact_count']++;
                if ($item['auto_posted']) {
                    $summary['auto_posted_count']++;
                } else {
                    $summary['routed_to_review_count']++;
                }
            } elseif ($item['match_status'] === ReceivableMatchStatus::AUTO_ALLOCATED->value) {
                $summary['skipped_count']++;
            } elseif ($item['match_status'] === ReceivableMatchStatus::UNMATCHED->value) {
                $summary['unmatched_count']++;
            } else {
                $summary['routed_to_review_count']++;
            }
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @param  list<int>  $candidateIds
     */
    private function persistNonMatchOutcome(
        BusinessTransaction $tx,
        ReceivableMatchStatus $status,
        string $reasonCode,
        string $message,
        array $evidence,
        array $candidateIds = [],
        ?int $counterpartyId = null,
        ?User $actor = null
    ): BankMatchEvaluationResult {
        $evidence['reason_code'] = $reasonCode;
        $evidence['evaluated_at'] = now()->toIso8601String();

        $tx->matched_receivable_id = null;
        $tx->receivable_match_status = $status->value;
        $tx->receivable_match_evidence = $evidence;
        $tx->auto_post_eligible = false;
        $tx->save();

        // Sync linked PaymentReceipt into Human Review Queue if present and not yet allocated
        $receipt = $this->findLinkedReceipt($tx);
        if ($receipt && ! $receipt->isFullyAllocated()) {
            $receipt->status = PaymentReceiptStatus::REQUIRES_REVIEW;
            $receipt->review_reason = "{$status->value}: {$reasonCode}";
            $receipt->save();
        }

        $this->logMatchAudit($tx, $status, $reasonCode, $evidence, $actor);

        return new BankMatchEvaluationResult(
            businessTransactionId: $tx->id,
            status: $status,
            reasonCode: $reasonCode,
            message: $message,
            matchedReceivableId: null,
            candidateReceivableIds: $candidateIds,
            counterpartyId: $counterpartyId ?? ($tx->counterparty_id ? (int) $tx->counterparty_id : null),
            evidence: $evidence,
            autoPostCandidate: false,
            paymentReceiptId: $receipt?->id
        );
    }

    /**
     * Evaluates deterministic BRI Smart Billing (BRIVA) VA matching for student tuition invoices.
     * Returns null when no active SchoolProfile matches the extracted BRIVA tokens so normal
     * Phase 8 Tier 2/3 matching continues uninterrupted.
     *
     * @param  list<string>  $eligibleStatuses
     */
    private function evaluateBrivaTier(
        BusinessTransaction $tx,
        ?BankTransaction $bankTx,
        string $narrative,
        Money $txAmount,
        int $orgId,
        array $eligibleStatuses,
        ?User $actor
    ): ?BankMatchEvaluationResult {
        $brivaTokens = $this->extractBrivaTokens($narrative);
        if (empty($brivaTokens)) {
            return null;
        }

        $profileService = $this->schoolProfileService ?? app(SchoolProfileService::class);
        $matchedProfiles = [];
        $matchedTokens = [];

        foreach ($brivaTokens as $tok) {
            $profile = $profileService->resolveByBriva($orgId, $tok);
            if ($profile) {
                $matchedProfiles[$profile->id] = $profile;
                $matchedTokens[] = $tok;
            }
        }

        if (empty($matchedProfiles)) {
            return null;
        }

        if (count($matchedProfiles) > 1) {
            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: ReceivableMatchStatus::AMBIGUOUS,
                reasonCode: 'MULTIPLE_BRIVA_REFERENCES',
                message: 'Berita transfer mencantumkan lebih dari satu nomor BRIVA aktif. Dialihkan ke antrean review manusia.',
                evidence: [
                    'match_tier' => 'TIER_2_BRIVA_MULTIPLE_PROFILES',
                    'extracted_briva_tokens' => array_values(array_unique($matchedTokens)),
                    'school_profile_ids' => array_keys($matchedProfiles),
                ],
                actor: $actor
            );
        }

        /** @var SchoolProfile $schoolProfile */
        $schoolProfile = array_values($matchedProfiles)[0];
        $brivaToken = $matchedTokens[0];
        $schoolCounterpartyId = (int) $schoolProfile->counterparty_id;

        // RSK-06 Anti-Lapping guard if tx/bankTx explicitly pins a different counterparty
        $explicitPayerId = $tx->counterparty_id
            ? (int) $tx->counterparty_id
            : ($bankTx && $bankTx->counterparty_id ? (int) $bankTx->counterparty_id : null);

        if ($explicitPayerId !== null && $explicitPayerId !== $schoolCounterpartyId) {
            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: ReceivableMatchStatus::AMBIGUOUS,
                reasonCode: 'COUNTERPARTY_MISMATCH_WITH_BRIVA',
                message: "Pembayar pada transaksi (#{$explicitPayerId}) berbeda dengan pemilik BRIVA '{$brivaToken}' (#{$schoolCounterpartyId}). Dialihkan ke review manusia (RSK-06).",
                evidence: [
                    'match_tier' => 'TIER_2_BRIVA_COUNTERPARTY_MISMATCH',
                    'briva_token' => $brivaToken,
                    'school_profile_id' => $schoolProfile->id,
                    'briva_counterparty_id' => $schoolCounterpartyId,
                    'detected_payer_counterparty_id' => $explicitPayerId,
                ],
                actor: $actor
            );
        }

        try {
            if (! $schoolProfile->counterparty) {
                throw new InvalidReceivableSubjectException("Profil madrasah #{$schoolProfile->id} tidak memiliki counterparty aktif.");
            }
            $this->subjectValidator->validate($schoolProfile->counterparty, $orgId);
        } catch (InvalidReceivableSubjectException $e) {
            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: ReceivableMatchStatus::AMBIGUOUS,
                reasonCode: 'INVALID_RECEIVABLE_SUBJECT',
                message: $e->getMessage(),
                evidence: [
                    'match_tier' => 'TIER_2_BRIVA_INVALID_SUBJECT',
                    'briva_token' => $brivaToken,
                    'school_profile_id' => $schoolProfile->id,
                ],
                actor: $actor
            );
        }

        // Enrich BusinessTransaction & linked PaymentReceipt counterparty when deterministically identified via BRIVA
        if (! $tx->counterparty_id) {
            $tx->counterparty_id = $schoolCounterpartyId;
        }
        $linkedReceipt = $this->findLinkedReceipt($tx);
        if ($linkedReceipt && ! $linkedReceipt->counterparty_id) {
            $linkedReceipt->counterparty_id = $schoolCounterpartyId;
            $linkedReceipt->save();
        }

        $openTuitionInvoices = Receivable::withoutGlobalScopes()
            ->with(['counterparty', 'items.billingType'])
            ->where('organization_id', $orgId)
            ->where('counterparty_id', $schoolCounterpartyId)
            ->whereIn('status', $eligibleStatuses)
            ->where('outstanding_amount', '>', '0.00')
            ->whereHas('items.billingType', fn ($q) => $q->where('code', 'IURAN_SISWA'))
            ->orderBy('billing_period', 'asc')
            ->orderBy('issue_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $baseEvidence = [
            'briva_token' => $brivaToken,
            'briva_number' => $schoolProfile->briva_number,
            'briva_customer_id' => $schoolProfile->briva_customer_id,
            'school_profile_id' => $schoolProfile->id,
            'counterparty_id' => $schoolCounterpartyId,
            'counterparty_name' => $schoolProfile->counterparty->name,
            'transaction_amount' => $txAmount->getAmount(),
        ];

        if ($openTuitionInvoices->isEmpty()) {
            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: ReceivableMatchStatus::AMBIGUOUS,
                reasonCode: 'NO_OPEN_TUITION_INVOICE_FOR_BRIVA',
                message: "BRIVA '{$brivaToken}' ({$schoolProfile->counterparty->name}) teridentifikasi, namun tidak ada tagihan Iuran Siswa terbuka.",
                evidence: array_merge($baseEvidence, [
                    'match_tier' => 'TIER_2_BRIVA_NO_OPEN_INVOICE',
                ]),
                counterpartyId: $schoolCounterpartyId,
                actor: $actor
            );
        }

        /** @var Receivable $oldest */
        $oldest = $openTuitionInvoices->first();
        $oldestOutstanding = Money::of($oldest->outstanding_amount);

        // Single oldest tuition invoice exact match -> EXACT_MATCH
        if ($txAmount->equals($oldestOutstanding)) {
            $receivableAccount = $this->resolveReceivableAccountForInvoice($oldest, $orgId);

            $evidence = array_merge($baseEvidence, [
                'match_tier' => 'TIER_2_BRIVA_EXACT_SINGLE',
                'receivable_id' => $oldest->id,
                'receivable_number' => $oldest->receivable_number,
                'billing_period' => $oldest->billing_period,
                'receivable_account_id' => $receivableAccount->id,
                'invoice_outstanding' => $oldestOutstanding->getAmount(),
                'matched_at' => now()->toIso8601String(),
            ]);

            $tx->matched_receivable_id = $oldest->id;
            $tx->receivable_match_status = ReceivableMatchStatus::EXACT_MATCH->value;
            $tx->receivable_match_evidence = $evidence;
            $tx->counterparty_id = $schoolCounterpartyId;
            $tx->target_account_id = $receivableAccount->id;
            $tx->save();

            if ($linkedReceipt) {
                $linkedReceipt->counterparty_id = $schoolCounterpartyId;
                if (in_array($linkedReceipt->status, [PaymentReceiptStatus::RECEIVED, PaymentReceiptStatus::REQUIRES_REVIEW], true)) {
                    $linkedReceipt->status = PaymentReceiptStatus::IDENTIFIED;
                    $linkedReceipt->review_reason = null;
                }
                $linkedReceipt->save();
            }

            $this->logMatchAudit($tx, ReceivableMatchStatus::EXACT_MATCH, 'EXACT_BRIVA_SINGLE_INVOICE_MATCH', $evidence, $actor);

            return new BankMatchEvaluationResult(
                businessTransactionId: $tx->id,
                status: ReceivableMatchStatus::EXACT_MATCH,
                reasonCode: 'EXACT_BRIVA_SINGLE_INVOICE_MATCH',
                message: "Pencocokan BRIVA '{$brivaToken}' tepat dengan tagihan {$oldest->receivable_number} (Rp {$txAmount->getAmount()}).",
                matchedReceivableId: $oldest->id,
                candidateReceivableIds: [$oldest->id],
                counterpartyId: $schoolCounterpartyId,
                evidence: $evidence,
                autoPostCandidate: true,
                paymentReceiptId: $linkedReceipt?->id
            );
        }

        // Partial payment on oldest invoice
        if ($txAmount->isLessThan($oldestOutstanding)) {
            $shortfall = $oldestOutstanding->subtract($txAmount)->getAmount();

            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: ReceivableMatchStatus::PARTIAL_REQUIRES_REVIEW,
                reasonCode: 'BRIVA_PARTIAL_PAYMENT_REQUIRES_REVIEW',
                message: "Pembayaran BRIVA '{$brivaToken}' Rp {$txAmount->getAmount()} kurang dari tagihan tertua {$oldest->receivable_number} (Rp {$oldestOutstanding->getAmount()}, kurang Rp {$shortfall}).",
                evidence: array_merge($baseEvidence, [
                    'match_tier' => 'TIER_2_BRIVA_PARTIAL',
                    'receivable_id' => $oldest->id,
                    'receivable_number' => $oldest->receivable_number,
                    'invoice_outstanding' => $oldestOutstanding->getAmount(),
                    'shortfall_amount' => $shortfall,
                ]),
                candidateIds: [$oldest->id],
                counterpartyId: $schoolCounterpartyId,
                actor: $actor
            );
        }

        // Deterministic FIFO prefix-sum evaluation across open tuition invoices
        $running = Money::zero();
        $plan = [];
        $candidateIds = [];
        $exactMultiMatched = false;

        foreach ($openTuitionInvoices as $inv) {
            $invOut = Money::of($inv->outstanding_amount);
            $remainingBefore = $txAmount->subtract($running);
            if (! $remainingBefore->isPositive()) {
                break;
            }

            $planned = $remainingBefore->compare($invOut) >= 0 ? $invOut : $remainingBefore;
            $plan[] = [
                'receivable_id' => (int) $inv->id,
                'receivable_number' => $inv->receivable_number,
                'billing_period' => $inv->billing_period,
                'outstanding_amount' => $invOut->getAmount(),
                'planned_amount' => $planned->getAmount(),
                'is_full' => $planned->equals($invOut),
            ];
            $candidateIds[] = (int) $inv->id;
            $running = $running->add($invOut);

            if ($running->equals($txAmount)) {
                $exactMultiMatched = true;
                break;
            }

            if ($running->isGreaterThan($txAmount)) {
                break;
            }
        }

        if ($exactMultiMatched && count($candidateIds) >= 2) {
            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: ReceivableMatchStatus::AMBIGUOUS,
                reasonCode: 'BRIVA_MULTI_INVOICE_FIFO_MATCH',
                message: "Pembayaran BRIVA '{$brivaToken}' Rp {$txAmount->getAmount()} cocok tepat FIFO dengan ".count($candidateIds).' tagihan Iuran Siswa. Siap dialokasikan multi-bulan.',
                evidence: array_merge($baseEvidence, [
                    'match_tier' => 'TIER_2_BRIVA_MULTI_INVOICE_FIFO_MATCH',
                    'fifo_exact_match' => true,
                    'matched_invoice_count' => count($candidateIds),
                    'total_matched_amount' => $txAmount->getAmount(),
                    'recommended_allocation_plan' => $plan,
                ]),
                candidateIds: $candidateIds,
                counterpartyId: $schoolCounterpartyId,
                actor: $actor
            );
        }

        if ($txAmount->isGreaterThan($running)) {
            $excess = $txAmount->subtract($running)->getAmount();

            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: ReceivableMatchStatus::OVERPAYMENT_REQUIRES_REVIEW,
                reasonCode: 'BRIVA_OVERPAYMENT_REQUIRES_REVIEW',
                message: "Pembayaran BRIVA '{$brivaToken}' Rp {$txAmount->getAmount()} melebihi total ".count($candidateIds)." tagihan Iuran Siswa terbuka (Rp {$running->getAmount()}); kelebihan Rp {$excess} perlu dialokasikan & dicatat ke Titipan Kas 2200.",
                evidence: array_merge($baseEvidence, [
                    'match_tier' => 'TIER_2_BRIVA_OVERPAYMENT',
                    'total_open_outstanding' => $running->getAmount(),
                    'excess_amount' => $excess,
                    'recommended_allocation_plan' => $plan,
                ]),
                candidateIds: $candidateIds,
                counterpartyId: $schoolCounterpartyId,
                actor: $actor
            );
        }

        $shortfall = $running->subtract($txAmount)->getAmount();

        return $this->persistNonMatchOutcome(
            tx: $tx,
            status: ReceivableMatchStatus::PARTIAL_REQUIRES_REVIEW,
            reasonCode: 'BRIVA_MULTI_INVOICE_PARTIAL_REQUIRES_REVIEW',
            message: "Pembayaran BRIVA '{$brivaToken}' Rp {$txAmount->getAmount()} menutup sebagian tagihan multi-bulan (kekurangan Rp {$shortfall} pada tagihan terakhir). Memerlukan review alokasi.",
            evidence: array_merge($baseEvidence, [
                'match_tier' => 'TIER_2_BRIVA_MULTI_INVOICE_PARTIAL',
                'total_covered_outstanding' => $running->getAmount(),
                'shortfall_amount' => $shortfall,
                'recommended_allocation_plan' => $plan,
            ]),
            candidateIds: $candidateIds,
            counterpartyId: $schoolCounterpartyId,
            actor: $actor
        );
    }

    /**
     * Resolves a unique counterparty ID from transaction pointers or exact alias/name match.
     * Returns null when no unique counterparty can be deterministically identified.
     */
    private function resolvePayerCounterpartyId(BusinessTransaction $tx, ?BankTransaction $bankTx, int $orgId): ?int
    {
        if ($tx->counterparty_id) {
            return (int) $tx->counterparty_id;
        }

        if ($bankTx && $bankTx->counterparty_id) {
            return (int) $bankTx->counterparty_id;
        }

        $rawName = trim((string) ($bankTx?->raw_counterparty_name ?? ''));
        if ($rawName === '') {
            return null;
        }

        $normalized = CounterpartyAlias::normalize($rawName);

        // 1. Exact active counterparty name match in same tenant
        $exactSchools = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->whereRaw('UPPER(TRIM(name)) = ?', [$normalized])
            ->pluck('id')
            ->all();

        if (count($exactSchools) === 1) {
            return (int) $exactSchools[0];
        }

        // 2. Exact active alias match in same tenant
        $aliasCounterpartyIds = CounterpartyAlias::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->whereRaw('UPPER(TRIM(alias_name)) = ?', [$normalized])
            ->pluck('counterparty_id')
            ->unique()
            ->values()
            ->all();

        if (count($aliasCounterpartyIds) === 1) {
            return (int) $aliasCounterpartyIds[0];
        }

        return null;
    }

    private function resolveReceivableAccountForInvoice(Receivable $invoice, int $orgId): Account
    {
        $firstItem = $invoice->items->first();
        if ($firstItem && $firstItem->billingType && $firstItem->billingType->receivable_account_id) {
            $acc = Account::withoutGlobalScopes()->find($firstItem->billingType->receivable_account_id);
            if ($acc && (int) $acc->organization_id === $orgId) {
                return $acc;
            }
        }

        return $this->accountResolver->resolveReceivableAccount($orgId);
    }

    private function findLinkedReceipt(BusinessTransaction $tx): ?PaymentReceipt
    {
        $orgId = (int) $tx->organization_id;

        $byBiz = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('business_transaction_id', $tx->id)
            ->first();

        if ($byBiz) {
            return $byBiz;
        }

        if ($tx->bank_transaction_id) {
            return PaymentReceipt::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('bank_transaction_id', $tx->bank_transaction_id)
                ->first();
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function eligibleInvoiceStatuses(): array
    {
        return [
            InvoiceStatus::ISSUED->value,
            InvoiceStatus::PARTIALLY_PAID->value,
            InvoiceStatus::OVERDUE->value,
            InvoiceStatus::OUTSTANDING->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $evidence
     */
    private function logMatchAudit(
        BusinessTransaction $tx,
        ReceivableMatchStatus $status,
        string $reasonCode,
        array $evidence,
        ?User $actor
    ): void {
        if ($actor) {
            AuditService::log(
                action: 'RECEIVABLE_BANK_MATCH_EVALUATED',
                modelType: BusinessTransaction::class,
                modelId: $tx->id,
                newValues: [
                    'match_status' => $status->value,
                    'reason_code' => $reasonCode,
                    'matched_receivable_id' => $tx->matched_receivable_id,
                    'evidence' => $evidence,
                ],
                notes: "Evaluasi pencocokan bank piutang {$tx->transaction_number}: {$status->value} ({$reasonCode})",
                userId: $actor->id,
                organizationId: (int) $tx->organization_id
            );

            return;
        }

        AuditService::logSystem(
            action: 'RECEIVABLE_BANK_MATCH_EVALUATED',
            modelType: BusinessTransaction::class,
            modelId: $tx->id,
            newValues: [
                'match_status' => $status->value,
                'reason_code' => $reasonCode,
                'matched_receivable_id' => $tx->matched_receivable_id,
                'evidence' => $evidence,
            ],
            notes: "Evaluasi pencocokan bank piutang otomatis {$tx->transaction_number}: {$status->value} ({$reasonCode})",
            organizationId: (int) $tx->organization_id
        );
    }
}
