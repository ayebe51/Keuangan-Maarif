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
        protected AutoPostExecutionCoordinator $autoPostCoordinator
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
}
