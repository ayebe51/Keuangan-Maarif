<?php

namespace App\Domain\Fund\Services;

use App\Domain\Accounting\Services\AutoPostExecutionCoordinator;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Fund\DTOs\FundBankMatchResult;
use App\Domain\Fund\Enums\FundMatchStatus;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Deterministic Bank OUT Transaction to Fund Allocation Matching Engine (Subphase P9.6).
 *
 * Enforces Zero-Guessing & Restricted Fund Balance Governance (RSK-F06, RSK-F15):
 * - Only an explicit, unique allocation reference token (FAL/LPM/... or FAL-...) OR a uniquely
 *   active allocation for an explicitly classified fund_id with sufficient BCMath available_amount
 *   yields EXACT_MATCH.
 * - Multiple references, multiple active allocations without an explicit FAL token, insufficient
 *   available balance, inactive fund/allocation, or missing fund linkage are deterministically
 *   routed to INSUFFICIENT_BALANCE / AMBIGUOUS / UNMATCHED (Human Review Queue, auto_post_eligible=false).
 */
class FundBankMatchingService
{
    public function __construct(
        protected AutoPostExecutionCoordinator $autoPostCoordinator
    ) {}

    /**
     * Deterministically extracts canonical Phase 9 (FAL/LPM/...) and legacy (FAL-...) allocation tokens.
     *
     * @return list<string>
     */
    public function extractAllocationTokens(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $pattern = '/\b(?:FAL\/LPM\/\d+\/\d{4}\/\d{2}\/\d+|FAL-[A-Z0-9][A-Z0-9\-\/]*)\b/i';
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
     * Deterministically matches a single outgoing BusinessTransaction (ALLOCATION_DISBURSEMENT)
     * against active FundAllocations within the same organization.
     */
    public function matchBusinessTransaction(BusinessTransaction|int $transaction, ?User $actor = null): FundBankMatchResult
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

            // Idempotency guard: already posted / realized transactions are never re-matched
            $existingRealization = FundRealization::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('business_transaction_id', $tx->id)
                ->where('status', FundRealization::STATUS_POSTED)
                ->first();

            if ($tx->isPosted() || $existingRealization !== null || $tx->fund_match_status === FundMatchStatus::AUTO_REALIZED->value) {
                return new FundBankMatchResult(
                    businessTransactionId: $tx->id,
                    status: FundMatchStatus::AUTO_REALIZED,
                    reasonCode: 'ALREADY_POSTED_OR_REALIZED',
                    message: "Transaksi {$tx->transaction_number} sudah diposting/direalisasikan sebelumnya.",
                    matchedFundId: $existingRealization?->fund_id ?? ($tx->fund_id ? (int) $tx->fund_id : null),
                    matchedFundAllocationId: $existingRealization?->fund_allocation_id ?? ($tx->matched_fund_allocation_id ? (int) $tx->matched_fund_allocation_id : null),
                    metadata: is_array($tx->fund_match_metadata) ? $tx->fund_match_metadata : [],
                    autoPostCandidate: false
                );
            }

            // Direction guard: fund disbursements MUST be outgoing cash/bank (direction = OUT)
            if (strtoupper((string) $tx->direction) !== 'OUT') {
                return $this->persistNonMatchOutcome(
                    tx: $tx,
                    status: FundMatchStatus::UNMATCHED,
                    reasonCode: 'INVALID_DIRECTION',
                    message: "Pencocokan pencairan dana hanya berlaku untuk transaksi kas keluar (direction = OUT), diterima: {$tx->direction}.",
                    metadata: ['direction' => $tx->direction],
                    actor: $actor
                );
            }

            $txAmount = Money::of($tx->amount);
            if (! $txAmount->isPositive()) {
                return $this->persistNonMatchOutcome(
                    tx: $tx,
                    status: FundMatchStatus::UNMATCHED,
                    reasonCode: 'NON_POSITIVE_AMOUNT',
                    message: 'Nominal transaksi pencairan dana harus lebih besar dari Rp 0,00.',
                    metadata: ['amount' => $txAmount->getAmount()],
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

            $tokens = $this->extractAllocationTokens($narrative);

            // TIER 1: Explicit Allocation Reference Token (FAL/LPM/... or FAL-...)
            if (count($tokens) > 1) {
                $candidateIds = FundAllocation::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('status', FundAllocation::STATUS_ACTIVE)
                    ->where(function ($q) use ($tokens) {
                        foreach ($tokens as $tok) {
                            $q->orWhereRaw('UPPER(allocation_number) = ?', [$tok]);
                        }
                    })
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                return $this->persistNonMatchOutcome(
                    tx: $tx,
                    status: FundMatchStatus::AMBIGUOUS,
                    reasonCode: 'MULTIPLE_ALLOCATION_REFERENCES',
                    message: 'Berita transfer mencantumkan lebih dari satu nomor alokasi dana ('.implode(', ', $tokens).'). Dialihkan ke antrean review manusia.',
                    metadata: [
                        'match_tier' => 'TIER_1_EXPLICIT_ALLOCATION_TOKEN',
                        'extracted_tokens' => $tokens,
                        'candidate_allocation_ids' => $candidateIds,
                    ],
                    candidateIds: $candidateIds,
                    actor: $actor
                );
            }

            if (count($tokens) === 1) {
                $token = $tokens[0];

                $allocation = FundAllocation::withoutGlobalScopes()
                    ->with(['fund.account'])
                    ->where('organization_id', $orgId)
                    ->whereRaw('UPPER(allocation_number) = ?', [$token])
                    ->first();

                if (! $allocation) {
                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: FundMatchStatus::UNMATCHED,
                        reasonCode: 'ALLOCATION_NOT_FOUND',
                        message: "Nomor alokasi dana '{$token}' tidak ditemukan pada organisasi #{$orgId}.",
                        metadata: [
                            'match_tier' => 'TIER_1_EXPLICIT_ALLOCATION_TOKEN',
                            'extracted_token' => $token,
                        ],
                        actor: $actor
                    );
                }

                return $this->evaluateCandidateAllocation(
                    tx: $tx,
                    allocation: $allocation,
                    txAmount: $txAmount,
                    matchTier: 'TIER_1_EXPLICIT_ALLOCATION_TOKEN',
                    extraMetadata: ['extracted_token' => $token],
                    actor: $actor
                );
            }

            // TIER 2: Explicitly classified fund_id with exactly ONE active FundAllocation
            if ($tx->fund_id !== null) {
                $fund = Fund::withoutGlobalScopes()
                    ->with(['account'])
                    ->where('organization_id', $orgId)
                    ->where('id', (int) $tx->fund_id)
                    ->first();

                if (! $fund) {
                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: FundMatchStatus::UNMATCHED,
                        reasonCode: 'FUND_NOT_FOUND',
                        message: "Fund #{$tx->fund_id} tidak ditemukan pada organisasi #{$orgId}.",
                        metadata: [
                            'match_tier' => 'TIER_2_EXPLICIT_FUND_ID',
                            'fund_id' => (int) $tx->fund_id,
                        ],
                        actor: $actor
                    );
                }

                if (! $fund->isActive()) {
                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: FundMatchStatus::AMBIGUOUS,
                        reasonCode: 'FUND_NOT_ACTIVE',
                        message: "Fund '{$fund->code}' tidak aktif (status: {$fund->status}); tidak dapat dicocokkan otomatis.",
                        metadata: [
                            'match_tier' => 'TIER_2_EXPLICIT_FUND_ID',
                            'fund_id' => $fund->id,
                            'fund_code' => $fund->code,
                            'fund_status' => $fund->status,
                        ],
                        actor: $actor
                    );
                }

                $activeAllocations = FundAllocation::withoutGlobalScopes()
                    ->with(['fund.account'])
                    ->where('organization_id', $orgId)
                    ->where('fund_id', $fund->id)
                    ->where('status', FundAllocation::STATUS_ACTIVE)
                    ->orderBy('allocation_date', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                if ($activeAllocations->isEmpty()) {
                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: FundMatchStatus::UNMATCHED,
                        reasonCode: 'NO_ACTIVE_ALLOCATION_FOR_FUND',
                        message: "Fund '{$fund->code}' tidak memiliki alokasi aktif yang dapat dicairkan.",
                        metadata: [
                            'match_tier' => 'TIER_2_EXPLICIT_FUND_ID',
                            'fund_id' => $fund->id,
                            'fund_code' => $fund->code,
                        ],
                        actor: $actor
                    );
                }

                if ($activeAllocations->count() > 1) {
                    $candidateIds = $activeAllocations->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

                    return $this->persistNonMatchOutcome(
                        tx: $tx,
                        status: FundMatchStatus::AMBIGUOUS,
                        reasonCode: 'MULTIPLE_ACTIVE_ALLOCATIONS_FOR_FUND',
                        message: "Fund '{$fund->code}' memiliki {$activeAllocations->count()} alokasi aktif tanpa nomor alokasi (FAL) eksplisit pada berita transfer. Dialihkan ke review manusia (Anti-Guessing).",
                        metadata: [
                            'match_tier' => 'TIER_2_EXPLICIT_FUND_ID',
                            'fund_id' => $fund->id,
                            'fund_code' => $fund->code,
                            'candidate_allocation_ids' => $candidateIds,
                            'transaction_amount' => $txAmount->getAmount(),
                        ],
                        candidateIds: $candidateIds,
                        matchedFundId: $fund->id,
                        actor: $actor
                    );
                }

                /** @var FundAllocation $soleAllocation */
                $soleAllocation = $activeAllocations->first();

                return $this->evaluateCandidateAllocation(
                    tx: $tx,
                    allocation: $soleAllocation,
                    txAmount: $txAmount,
                    matchTier: 'TIER_2_UNIQUE_ACTIVE_ALLOCATION_FOR_FUND',
                    extraMetadata: ['fund_code' => $fund->code],
                    actor: $actor
                );
            }

            // TIER 3: Neither explicit FAL token nor fund_id — Zero-Guessing Guard
            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: FundMatchStatus::UNMATCHED,
                reasonCode: 'NO_ALLOCATION_OR_FUND_IDENTIFIED',
                message: 'Transaksi tidak mencantumkan nomor alokasi dana (FAL) maupun fund_id yang sah. Dialihkan ke review manusia.',
                metadata: [
                    'match_tier' => 'TIER_3_UNMATCHED',
                    'transaction_amount' => $txAmount->getAmount(),
                ],
                actor: $actor
            );
        });
    }

    /**
     * Convenience wrapper to match starting from a BankTransaction.
     */
    public function matchBankTransaction(BankTransaction|int $bankTransaction, ?User $actor = null): FundBankMatchResult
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
     * Runs deterministic bank OUT matching and, when EXACT_MATCH and $executeAutoPost is true,
     * invokes AutoPostExecutionCoordinator::execute() through all 11 Phase 7 + P9.6 gates.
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
            'matched_fund_id' => $matchResult->matchedFundId,
            'matched_fund_allocation_id' => $matchResult->matchedFundAllocationId,
            'candidate_allocation_ids' => $matchResult->candidateAllocationIds,
            'available_amount' => $matchResult->availableAmount,
            'auto_post_attempted' => false,
            'auto_posted' => false,
            'auto_post_outcome' => null,
            'auto_post_reason_code' => null,
            'auto_post_message' => null,
            'journal_entry_id' => null,
            'fund_realization_id' => null,
        ];

        if ($executeAutoPost && $matchResult->isExactMatch()) {
            $response['auto_post_attempted'] = true;
            $exec = $this->autoPostCoordinator->execute($matchResult->businessTransactionId);
            $response['auto_posted'] = (bool) ($exec['success'] && ! ($exec['is_duplicate'] ?? false));
            $response['auto_post_outcome'] = $exec['outcome'] ?? null;
            $response['auto_post_reason_code'] = $exec['reason_code'] ?? null;
            $response['auto_post_message'] = $exec['message'] ?? null;
            $response['journal_entry_id'] = $exec['data']['journal_entry_id'] ?? null;
            $response['fund_realization_id'] = $exec['data']['fund_realization_id'] ?? null;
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
            throw new CrossTenantViolationException("Cross-tenant batch fund matching ditolak untuk organisasi #{$organizationId}.");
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
                ->where('transaction_type', 'ALLOCATION_DISBURSEMENT')
                ->where('direction', 'OUT')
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
            'insufficient_balance_count' => 0,
            'ambiguous_count' => 0,
            'unmatched_count' => 0,
            'skipped_count' => 0,
            'results' => [],
        ];

        foreach ($targetIds as $txId) {
            $item = $this->matchAndAutoPost($txId, $executeAutoPost, $actor);
            $summary['results'][] = $item;

            match ($item['match_status']) {
                FundMatchStatus::EXACT_MATCH->value => (function () use (&$summary, $item) {
                    $summary['matched_exact_count']++;
                    if ($item['auto_posted']) {
                        $summary['auto_posted_count']++;
                    }
                })(),
                FundMatchStatus::INSUFFICIENT_BALANCE->value => $summary['insufficient_balance_count']++,
                FundMatchStatus::AMBIGUOUS->value => $summary['ambiguous_count']++,
                FundMatchStatus::UNMATCHED->value => $summary['unmatched_count']++,
                default => $summary['skipped_count']++,
            };
        }

        return $summary;
    }

    /**
     * Evaluates a single candidate FundAllocation against all domain & balance invariants.
     *
     * @param  array<string, mixed>  $extraMetadata
     */
    private function evaluateCandidateAllocation(
        BusinessTransaction $tx,
        FundAllocation $allocation,
        Money $txAmount,
        string $matchTier,
        array $extraMetadata,
        ?User $actor
    ): FundBankMatchResult {
        $fund = $allocation->fund;

        if (! $allocation->isActive() || ! $fund || ! $fund->isActive()) {
            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: FundMatchStatus::AMBIGUOUS,
                reasonCode: 'ALLOCATION_OR_FUND_NOT_ACTIVE',
                message: "Alokasi {$allocation->allocation_number} atau Fund induknya tidak berstatus aktif.",
                metadata: array_merge($extraMetadata, [
                    'match_tier' => $matchTier,
                    'fund_id' => $allocation->fund_id,
                    'fund_allocation_id' => $allocation->id,
                    'allocation_status' => $allocation->status,
                    'fund_status' => $fund?->status,
                ]),
                candidateIds: [$allocation->id],
                matchedFundId: (int) $allocation->fund_id,
                actor: $actor
            );
        }

        if ($tx->fund_id !== null && (int) $tx->fund_id !== (int) $allocation->fund_id) {
            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: FundMatchStatus::AMBIGUOUS,
                reasonCode: 'FUND_MISMATCH_WITH_ALLOCATION',
                message: "Fund pada transaksi (#{$tx->fund_id}) berbeda dengan Fund pemilik alokasi {$allocation->allocation_number} (#{$allocation->fund_id}).",
                metadata: array_merge($extraMetadata, [
                    'match_tier' => $matchTier,
                    'transaction_fund_id' => (int) $tx->fund_id,
                    'allocation_fund_id' => (int) $allocation->fund_id,
                    'fund_allocation_id' => $allocation->id,
                ]),
                candidateIds: [$allocation->id],
                matchedFundId: (int) $allocation->fund_id,
                actor: $actor
            );
        }

        if (! $fund->account_id || ! $fund->account) {
            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: FundMatchStatus::AMBIGUOUS,
                reasonCode: 'FUND_CONTROL_ACCOUNT_MISSING',
                message: "Fund '{$fund->code}' belum memiliki akun pengendali GL (account_id) yang valid.",
                metadata: array_merge($extraMetadata, [
                    'match_tier' => $matchTier,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocation->id,
                ]),
                candidateIds: [$allocation->id],
                matchedFundId: $fund->id,
                actor: $actor
            );
        }

        $available = Money::of($allocation->available_amount);
        if ($txAmount->isGreaterThan($available)) {
            $shortfall = $txAmount->subtract($available)->getAmount();

            return $this->persistNonMatchOutcome(
                tx: $tx,
                status: FundMatchStatus::INSUFFICIENT_BALANCE,
                reasonCode: 'NEGATIVE_FUND_BALANCE',
                message: "Saldo tersedia alokasi {$allocation->allocation_number} (Rp {$available->getAmount()}) tidak mencukupi untuk pencairan Rp {$txAmount->getAmount()} (kurang Rp {$shortfall}).",
                metadata: array_merge($extraMetadata, [
                    'match_tier' => $matchTier,
                    'fund_id' => $fund->id,
                    'fund_code' => $fund->code,
                    'fund_allocation_id' => $allocation->id,
                    'allocation_number' => $allocation->allocation_number,
                    'transaction_amount' => $txAmount->getAmount(),
                    'available_amount' => $available->getAmount(),
                    'shortfall_amount' => $shortfall,
                ]),
                candidateIds: [$allocation->id],
                matchedFundId: $fund->id,
                availableAmount: $available->getAmount(),
                actor: $actor
            );
        }

        // Deterministic EXACT_MATCH verified!
        $metadata = array_merge($extraMetadata, [
            'match_tier' => $matchTier,
            'fund_id' => $fund->id,
            'fund_code' => $fund->code,
            'fund_control_account_id' => (int) $fund->account_id,
            'fund_control_account_code' => $fund->account->code,
            'fund_allocation_id' => $allocation->id,
            'allocation_number' => $allocation->allocation_number,
            'transaction_amount' => $txAmount->getAmount(),
            'available_amount' => $available->getAmount(),
            'matched_at' => now()->toIso8601String(),
        ]);

        $tx->fund_id = $fund->id;
        $tx->matched_fund_allocation_id = $allocation->id;
        $tx->fund_match_status = FundMatchStatus::EXACT_MATCH->value;
        $tx->fund_match_metadata = $metadata;
        $tx->target_account_id = (int) $fund->account_id;
        $tx->save();

        $this->logMatchAudit($tx, FundMatchStatus::EXACT_MATCH, 'EXACT_FUND_ALLOCATION_MATCH', $metadata, $actor);

        return new FundBankMatchResult(
            businessTransactionId: $tx->id,
            status: FundMatchStatus::EXACT_MATCH,
            reasonCode: 'EXACT_FUND_ALLOCATION_MATCH',
            message: "Pencocokan deterministik tepat dengan alokasi {$allocation->allocation_number} (Fund {$fund->code}, tersedia Rp {$available->getAmount()}).",
            matchedFundId: $fund->id,
            matchedFundAllocationId: $allocation->id,
            candidateAllocationIds: [$allocation->id],
            availableAmount: $available->getAmount(),
            metadata: $metadata,
            autoPostCandidate: true
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  list<int>  $candidateIds
     */
    private function persistNonMatchOutcome(
        BusinessTransaction $tx,
        FundMatchStatus $status,
        string $reasonCode,
        string $message,
        array $metadata,
        array $candidateIds = [],
        ?int $matchedFundId = null,
        ?string $availableAmount = null,
        ?User $actor = null
    ): FundBankMatchResult {
        $metadata['reason_code'] = $reasonCode;
        $metadata['evaluated_at'] = now()->toIso8601String();

        $tx->matched_fund_allocation_id = null;
        $tx->fund_match_status = $status->value;
        $tx->fund_match_metadata = $metadata;
        $tx->auto_post_eligible = false;
        $tx->save();

        $this->logMatchAudit($tx, $status, $reasonCode, $metadata, $actor);

        return new FundBankMatchResult(
            businessTransactionId: $tx->id,
            status: $status,
            reasonCode: $reasonCode,
            message: $message,
            matchedFundId: $matchedFundId ?? ($tx->fund_id ? (int) $tx->fund_id : null),
            matchedFundAllocationId: null,
            candidateAllocationIds: $candidateIds,
            availableAmount: $availableAmount,
            metadata: $metadata,
            autoPostCandidate: false
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function logMatchAudit(
        BusinessTransaction $tx,
        FundMatchStatus $status,
        string $reasonCode,
        array $metadata,
        ?User $actor
    ): void {
        if ($actor) {
            AuditService::log(
                action: 'FUND_BANK_MATCH_EVALUATED',
                modelType: BusinessTransaction::class,
                modelId: $tx->id,
                newValues: [
                    'fund_match_status' => $status->value,
                    'reason_code' => $reasonCode,
                    'matched_fund_allocation_id' => $tx->matched_fund_allocation_id,
                    'fund_id' => $tx->fund_id,
                    'metadata' => $metadata,
                ],
                notes: "Evaluasi pencocokan bank OUT dana {$tx->transaction_number}: {$status->value} ({$reasonCode})",
                userId: $actor->id,
                organizationId: (int) $tx->organization_id
            );

            return;
        }

        AuditService::logSystem(
            action: 'FUND_BANK_MATCH_EVALUATED',
            modelType: BusinessTransaction::class,
            modelId: $tx->id,
            newValues: [
                'fund_match_status' => $status->value,
                'reason_code' => $reasonCode,
                'matched_fund_allocation_id' => $tx->matched_fund_allocation_id,
                'fund_id' => $tx->fund_id,
                'metadata' => $metadata,
            ],
            notes: "Evaluasi pencocokan bank OUT dana otomatis {$tx->transaction_number}: {$status->value} ({$reasonCode})",
            organizationId: (int) $tx->organization_id
        );
    }
}
