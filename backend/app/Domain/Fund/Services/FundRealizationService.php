<?php

namespace App\Domain\Fund\Services;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundMatchStatus;
use App\Domain\Fund\Enums\FundRealizationStatus;
use App\Domain\Fund\Exceptions\AllocationFullSettlementRequiredException;
use App\Domain\Fund\Exceptions\FundCommitmentExceededException;
use App\Domain\Fund\Exceptions\FundHasActiveBalanceException;
use App\Domain\Fund\Exceptions\FundSelfApprovalException;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Exceptions\NegativeFundBalanceException;
use App\Domain\Fund\Models\AllocationEntitlement;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundCommitment;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Models\Receivable;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * GL-Integrated Fund Realization (Disbursement) Engine.
 * Supports both direct disbursements and disbursements settling an active FundCommitment,
 * posting Dr 21xx (Fund Control) / Cr 11xx (Bank/Cash) exclusively via JournalPostingService.
 */
class FundRealizationService
{
    public function __construct(
        protected FundService $fundService,
        protected FundSubledgerService $subledgerService,
        protected FundNumberAllocator $numberAllocator,
        protected JournalPostingService $journalPostingService,
        protected FiscalPeriodService $fiscalPeriodService,
        protected AccountMappingResolver $accountMappingResolver
    ) {}

    /**
     * Creates a DRAFT FundRealization (0 GL entries, 0 subledger mutations, 0 balance changes).
     */
    public function createDraft(array $data, User $maker, ?string $idempotencyKey = null): FundRealization
    {
        return DB::transaction(function () use ($data, $maker, $idempotencyKey) {
            $orgId = (int) $data['organization_id'];
            $this->assertTenantAndActiveActor($maker, $orgId);

            $idemKey = $idempotencyKey ? trim($idempotencyKey) : ($data['idempotency_key'] ?? null);
            if ($idemKey !== null && $idemKey !== '') {
                $existing = FundRealization::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('idempotency_key', $idemKey)
                    ->first();
                if ($existing) {
                    return $existing->fresh(['fund.account', 'allocation', 'commitment', 'bankAccount', 'counterparty']);
                }
            } else {
                $idemKey = null;
            }

            $entitlementId = ! empty($data['allocation_entitlement_id']) ? (int) $data['allocation_entitlement_id'] : null;
            $gateOverrideReason = isset($data['gate_override_reason']) ? trim((string) $data['gate_override_reason']) : null;

            // Non-locking probes so row locks are always acquired in canonical deadlock-free order:
            // receivables -> funds -> fund_allocations -> fund_commitments -> allocation_entitlements
            $probeAllocation = FundAllocation::withoutGlobalScopes()->find((int) $data['fund_allocation_id']);
            if (! $probeAllocation || (int) $probeAllocation->organization_id !== $orgId) {
                throw new CrossTenantViolationException('FundAllocation tidak ditemukan atau lintas organisasi.');
            }

            $lockedReceivable = null;
            if ($entitlementId !== null) {
                $probeEntitlement = AllocationEntitlement::withoutGlobalScopes()->find($entitlementId);
                if (! $probeEntitlement || (int) $probeEntitlement->organization_id !== $orgId) {
                    throw new CrossTenantViolationException("AllocationEntitlement #{$entitlementId} tidak ditemukan atau lintas organisasi.");
                }
                if ($probeEntitlement->receivable_id !== null) {
                    $lockedReceivable = Receivable::withoutGlobalScopes()
                        ->where('organization_id', $orgId)
                        ->where('id', $probeEntitlement->receivable_id)
                        ->lockForUpdate()
                        ->first();
                }
            }

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $probeAllocation->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $fund->isActive()) {
                throw new InvalidFundWorkflowStateException("Fund '{$fund->code}' tidak aktif.");
            }

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $probeAllocation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $allocation->isActive()) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi dana {$allocation->allocation_number} berstatus '{$allocation->status}' (harus 'active' untuk dicairkan)."
                );
            }

            $this->fundService->validateControlAccount((int) $fund->account_id, $orgId);

            $amount = Money::of($data['amount']);
            if (! $amount->isPositive()) {
                throw new InvalidArgumentException('Nominal pencairan (amount) harus lebih besar dari nol.');
            }

            $realizationDate = (string) ($data['realization_date'] ?? now()->format('Y-m-d'));
            $period = $this->fiscalPeriodService->ensureDateInOpenPeriod($realizationDate, $orgId);

            $bankAccount = BankAccount::withoutGlobalScopes()->find((int) $data['bank_account_id']);
            if (! $bankAccount || (int) $bankAccount->organization_id !== $orgId) {
                throw new CrossTenantViolationException('BankAccount tidak ditemukan atau lintas organisasi.');
            }
            $this->accountMappingResolver->resolveBankAccount($bankAccount, $orgId);

            $counterpartyId = null;
            if (! empty($data['counterparty_id'])) {
                $cp = Counterparty::withoutGlobalScopes()->find((int) $data['counterparty_id']);
                if (! $cp || (int) $cp->organization_id !== $orgId) {
                    throw new CrossTenantViolationException('Counterparty tidak ditemukan atau lintas organisasi.');
                }
                $counterpartyId = $cp->id;
            }

            $businessTxId = null;
            if (! empty($data['business_transaction_id'])) {
                $bt = BusinessTransaction::withoutGlobalScopes()->find((int) $data['business_transaction_id']);
                if (! $bt || (int) $bt->organization_id !== $orgId) {
                    throw new CrossTenantViolationException('BusinessTransaction tidak ditemukan atau lintas organisasi.');
                }
                if (strtoupper((string) $bt->direction) !== 'OUT') {
                    throw new InvalidArgumentException("BusinessTransaction #{$bt->id} harus berarah 'OUT' untuk pencairan dana.");
                }
                $this->assertNoPostedRealizationForBusinessTransaction($orgId, $bt->id);
                $businessTxId = $bt->id;
            }

            $fromCommitted = filter_var($data['from_committed'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $commitmentId = ! empty($data['fund_commitment_id']) ? (int) $data['fund_commitment_id'] : null;

            if ($fromCommitted) {
                if (! $commitmentId) {
                    throw new InvalidArgumentException('Pencairan dengan from_committed=true wajib menyertakan fund_commitment_id.');
                }
                $commitment = FundCommitment::withoutGlobalScopes()
                    ->where('id', $commitmentId)
                    ->lockForUpdate()
                    ->first();

                if (! $commitment || (int) $commitment->organization_id !== $orgId || (int) $commitment->fund_allocation_id !== (int) $allocation->id) {
                    throw new CrossTenantViolationException('FundCommitment tidak ditemukan atau tidak sesuai dengan alokasi/organisasi ini.');
                }

                if (! $commitment->isRealizable()) {
                    throw new InvalidFundWorkflowStateException(
                        "Komitmen {$commitment->commitment_number} berstatus '{$commitment->status}' dan tidak dapat dicairkan."
                    );
                }

                $remainingCmt = Money::of($commitment->remaining_amount);
                if ($amount->isGreaterThan($remainingCmt)) {
                    throw new FundCommitmentExceededException(
                        commitmentNumber: $commitment->commitment_number,
                        attemptedAmount: $amount->getAmount(),
                        remainingAmount: $remainingCmt->getAmount()
                    );
                }

                if ($counterpartyId === null && $commitment->counterparty_id !== null) {
                    $counterpartyId = (int) $commitment->counterparty_id;
                }
            } else {
                if ($commitmentId !== null) {
                    throw new InvalidArgumentException('fund_commitment_id hanya boleh diisi jika from_committed=true.');
                }
                $available = Money::of($allocation->available_amount);
                if ($amount->isGreaterThan($available)) {
                    throw new NegativeFundBalanceException(
                        fundCode: $fund->code,
                        attemptedAmount: $amount->getAmount(),
                        availableAmount: $available->getAmount()
                    );
                }
            }

            if ($entitlementId !== null) {
                $this->assertEntitlementSettlementGate($orgId, $entitlementId, $amount, $gateOverrideReason, (int) $allocation->id, $lockedReceivable);
            }

            $realizationNumber = $this->numberAllocator->allocate(
                organizationId: $orgId,
                prefix: 'FRL',
                date: $realizationDate,
                table: 'fund_realizations',
                column: 'realization_number'
            );

            $realization = FundRealization::create([
                'organization_id' => $orgId,
                'fund_id' => $fund->id,
                'fund_allocation_id' => $allocation->id,
                'fund_commitment_id' => $commitmentId,
                'allocation_entitlement_id' => $entitlementId,
                'fiscal_period_id' => $period->id,
                'realization_number' => $realizationNumber,
                'realization_date' => $realizationDate,
                'counterparty_id' => $counterpartyId,
                'bank_account_id' => $bankAccount->id,
                'business_transaction_id' => $businessTxId,
                'amount' => $amount->getAmount(),
                'returned_amount' => '0.00',
                'from_committed' => $fromCommitted,
                'description' => trim((string) $data['description']),
                'reference_document' => $data['reference_document'] ?? null,
                'gate_override_reason' => $gateOverrideReason,
                'status' => FundRealizationStatus::DRAFT->value,
                'created_by' => $maker->id,
                'idempotency_key' => $idemKey,
            ]);

            AuditService::log(
                action: 'FUND_REALIZATION_DRAFT_CREATED',
                modelType: FundRealization::class,
                modelId: $realization->id,
                newValues: $realization->toArray(),
                notes: "Draf pencairan {$realization->realization_number} sebesar Rp {$amount->getAmount()} dibuat untuk Fund {$fund->code}.",
                userId: $maker->id,
                organizationId: $orgId
            );

            return $realization->fresh(['fund.account', 'allocation', 'commitment', 'bankAccount', 'counterparty']);
        });
    }

    /**
     * Submits a DRAFT/REJECTED realization for Checker approval (0 GL impact).
     */
    public function submit(int $realizationId, User $maker): FundRealization
    {
        return DB::transaction(function () use ($realizationId, $maker) {
            $realization = FundRealization::withoutGlobalScopes()
                ->where('id', $realizationId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $realization->organization_id;
            $this->assertTenantAndActiveActor($maker, $orgId);

            if (! in_array($realization->status, [FundRealization::STATUS_DRAFT, FundRealization::STATUS_REJECTED], true)) {
                throw new InvalidFundWorkflowStateException(
                    "Pencairan {$realization->realization_number} berstatus '{$realization->status}' dan tidak dapat diajukan."
                );
            }

            $before = $realization->toArray();
            $realization->status = FundRealization::STATUS_PENDING_APPROVAL;
            $realization->submitted_at = now();
            $realization->rejected_by = null;
            $realization->rejected_at = null;
            $realization->rejection_reason = null;
            $realization->save();

            AuditService::log(
                action: 'FUND_REALIZATION_SUBMITTED',
                modelType: FundRealization::class,
                modelId: $realization->id,
                oldValues: $before,
                newValues: $realization->fresh()->toArray(),
                userId: $maker->id,
                organizationId: $orgId
            );

            return $realization->fresh(['fund.account', 'allocation', 'commitment', 'bankAccount', 'counterparty']);
        });
    }

    /**
     * Approves a PENDING_APPROVAL FundRealization (strict DEC-002 Maker != Checker, ZERO SuperAdmin bypass),
     * posts Dr 21xx / Cr 11xx via JournalPostingService, updates FundAllocation & FundCommitment atomically,
     * and appends immutable REALIZATION_POSTED entry to fund_ledger_entries.
     */
    public function approveAndPost(int $realizationId, User $checker, ?string $postingDate = null): FundRealization
    {
        return DB::transaction(function () use ($realizationId, $checker, $postingDate) {
            $probe = FundRealization::withoutGlobalScopes()->findOrFail($realizationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            $effectiveDate = $postingDate ?? ($probe->realization_date ? $probe->realization_date->format('Y-m-d') : now()->format('Y-m-d'));

            // Canonical Lock Order: 0. fiscal_periods -> 2. receivables (if entitlement-linked) -> 4. funds -> fund_allocations -> fund_commitments -> fund_realizations -> business_transactions -> 6. allocation_entitlements
            $period = $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveDate, $orgId, lockForUpdate: true);

            $lockedReceivable = null;
            if ($probe->allocation_entitlement_id !== null) {
                $probeEntitlement = AllocationEntitlement::withoutGlobalScopes()->find((int) $probe->allocation_entitlement_id);
                if ($probeEntitlement && $probeEntitlement->receivable_id !== null) {
                    $lockedReceivable = Receivable::withoutGlobalScopes()
                        ->where('organization_id', $orgId)
                        ->where('id', $probeEntitlement->receivable_id)
                        ->lockForUpdate()
                        ->first();
                }
            }

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $probe->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $probe->fund_allocation_id)
                ->lockForUpdate()
                ->firstOrFail();

            $commitment = null;
            if ($probe->fund_commitment_id !== null) {
                $commitment = FundCommitment::withoutGlobalScopes()
                    ->where('id', $probe->fund_commitment_id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $realization = FundRealization::withoutGlobalScopes()
                ->where('id', $realizationId)
                ->lockForUpdate()
                ->firstOrFail();

            $businessTx = null;
            if ($realization->business_transaction_id !== null) {
                $businessTx = BusinessTransaction::withoutGlobalScopes()
                    ->where('id', $realization->business_transaction_id)
                    ->lockForUpdate()
                    ->first();
            }

            // Strict Maker-Checker (DEC-002 — ZERO SuperAdmin bypass)
            if ($realization->created_by === null || (int) $realization->created_by === (int) $checker->id) {
                throw new FundSelfApprovalException(
                    actorId: (int) $checker->id,
                    documentNumber: $realization->realization_number
                );
            }

            if (! $realization->isPendingApproval()) {
                throw new InvalidFundWorkflowStateException(
                    "Pencairan {$realization->realization_number} berstatus '{$realization->status}' (harus 'pending_approval' untuk disetujui)."
                );
            }

            if (! $fund->isActive() || ! $allocation->isActive()) {
                throw new InvalidFundWorkflowStateException(
                    "Fund '{$fund->code}' atau alokasi {$allocation->allocation_number} tidak aktif."
                );
            }

            if ($businessTx !== null) {
                $this->assertNoPostedRealizationForBusinessTransaction($orgId, $businessTx->id);
            }

            $controlAccount = $this->fundService->validateControlAccount((int) $fund->account_id, $orgId);
            $bankAccount = BankAccount::withoutGlobalScopes()->findOrFail($realization->bank_account_id);
            $bankGlAccount = $this->accountMappingResolver->resolveBankAccount($bankAccount, $orgId);

            $amt = Money::of($realization->amount);

            // Re-validate balance under pessimistic row lock
            if ($realization->from_committed) {
                if (! $commitment || ! $commitment->isRealizable()) {
                    throw new InvalidFundWorkflowStateException('Komitmen terkait tidak lagi dapat dicairkan.');
                }
                $remainingCmt = Money::of($commitment->remaining_amount);
                if ($amt->isGreaterThan($remainingCmt)) {
                    throw new FundCommitmentExceededException(
                        commitmentNumber: $commitment->commitment_number,
                        attemptedAmount: $amt->getAmount(),
                        remainingAmount: $remainingCmt->getAmount()
                    );
                }
                $allocCommitted = Money::of($allocation->committed_amount);
                if ($amt->isGreaterThan($allocCommitted)) {
                    throw new NegativeFundBalanceException(
                        fundCode: $fund->code,
                        attemptedAmount: $amt->getAmount(),
                        availableAmount: $allocCommitted->getAmount()
                    );
                }
            } else {
                $available = Money::of($allocation->available_amount);
                if ($amt->isGreaterThan($available)) {
                    throw new NegativeFundBalanceException(
                        fundCode: $fund->code,
                        attemptedAmount: $amt->getAmount(),
                        availableAmount: $available->getAmount()
                    );
                }
            }

            $maker = User::withoutGlobalScopes()->findOrFail($realization->created_by);

            // 1. Create Draft Journal via Single Accounting Core: Dr 21xx (Fund Control) / Cr 11xx (Bank)
            $draft = $this->journalPostingService->createDraft([
                'organization_id' => $orgId,
                'entry_date' => $effectiveDate,
                'entry_type' => JournalEntry::TYPE_PAYMENT,
                'reference' => $realization->realization_number,
                'description' => $realization->description
                    ?: "Realisasi pencairan {$realization->realization_number} — Fund {$fund->code}",
                'lines' => [
                    [
                        'account_id' => $controlAccount->id,
                        'debit' => $amt->getAmount(),
                        'credit' => '0.00',
                        'description' => "Realisasi dana {$fund->code} ({$realization->realization_number})",
                        'fund_id' => $fund->id,
                        'counterparty_id' => $realization->counterparty_id,
                    ],
                    [
                        'account_id' => $bankGlAccount->id,
                        'debit' => '0.00',
                        'credit' => $amt->getAmount(),
                        'description' => "Pengeluaran kas/bank {$bankAccount->account_name} ({$realization->realization_number})",
                        'bank_account_id' => $bankAccount->id,
                    ],
                ],
            ], $maker);

            // 2. Link Canonical JournalEntrySource
            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $draft->id,
                'source_type' => JournalEntrySource::TYPE_FUND_REALIZATION,
                'source_id' => $realization->id,
                'business_transaction_id' => $businessTx?->id,
                'leg_role' => JournalEntrySource::ROLE_PRIMARY,
            ]);

            // 3. Post Journal via Single Accounting Core
            $postedJournal = $this->journalPostingService->post($draft, $checker);

            // 4. Atomically update Commitment & Allocation balances
            if ($realization->from_committed && $commitment !== null) {
                $newCmtRealized = Money::of($commitment->realized_amount)->add($amt);
                $commitment->realized_amount = $newCmtRealized->getAmount();
                $remainingAfter = Money::of($commitment->committed_amount)
                    ->subtract($newCmtRealized)
                    ->subtract(Money::of($commitment->released_amount));

                $commitment->status = $remainingAfter->isZero()
                    ? FundCommitment::STATUS_REALIZED
                    : FundCommitment::STATUS_PARTIALLY_REALIZED;
                $commitment->save();

                $allocation->committed_amount = Money::of($allocation->committed_amount)->subtract($amt)->getAmount();
            }

            $allocation->disbursed_amount = Money::of($allocation->disbursed_amount)->add($amt)->getAmount();
            $allocation->save();

            // 4b. Re-verify AllocationEntitlement under pessimistic row lock BEFORE marking posted
            if ($realization->allocation_entitlement_id !== null) {
                $this->assertEntitlementSettlementGate(
                    $orgId,
                    (int) $realization->allocation_entitlement_id,
                    $amt,
                    $realization->gate_override_reason,
                    (int) $allocation->id,
                    $lockedReceivable
                );
            }

            // 5. Update Realization state
            $before = $realization->toArray();
            $realization->fiscal_period_id = $period->id;
            $realization->realization_date = $effectiveDate;
            $realization->status = FundRealization::STATUS_POSTED;
            $realization->approved_by = $checker->id;
            $realization->approved_at = now();
            $realization->posted_by_rule_id = null;
            $realization->posted_journal_entry_id = $postedJournal->id;
            $realization->save();

            // 5b. Authoritatively sync entitlement disbursed_amount = SUM(valid POSTED realizations) & gate status
            if ($realization->allocation_entitlement_id !== null) {
                app(AllocationCalculationService::class)->syncEntitlementDisbursementFromPostedRealizations(
                    entitlementId: (int) $realization->allocation_entitlement_id,
                    organizationId: $orgId,
                    lockedReceivable: $lockedReceivable
                );
            }

            // 6. Sync linked BusinessTransaction if present and unposted
            if ($businessTx !== null && ! $businessTx->isPosted()) {
                $businessTx->status = 'posted';
                $businessTx->posted_journal_entry_id = $postedJournal->id;
                $businessTx->posted_at = $postedJournal->posted_at ?? now();
                $businessTx->posted_by = $checker->id;
                $businessTx->posting_error = null;
                $businessTx->save();
            }

            // 7. Append immutable REALIZATION_POSTED entry to fund_ledger_entries
            $this->subledgerService->recordRealizationPosted($realization, $postedJournal->id, $checker);

            AuditService::log(
                action: 'FUND_REALIZATION_APPROVED_AND_POSTED',
                modelType: FundRealization::class,
                modelId: $realization->id,
                oldValues: $before,
                newValues: $realization->fresh()->toArray(),
                notes: "Pencairan {$realization->realization_number} disetujui dan diposting ke GL ({$postedJournal->entry_number}).",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $realization->fresh(['fund.account', 'allocation', 'commitment', 'bankAccount', 'counterparty', 'postedJournalEntry.lines']);
        });
    }

    /**
     * Rejects a PENDING_APPROVAL FundRealization (0 GL impact).
     */
    public function reject(int $realizationId, User $checker, string $reason): FundRealization
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan penolakan pencairan dana wajib diisi.');
        }

        return DB::transaction(function () use ($realizationId, $checker, $reason) {
            $realization = FundRealization::withoutGlobalScopes()
                ->where('id', $realizationId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $realization->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            if ($realization->created_by !== null && (int) $realization->created_by === (int) $checker->id) {
                throw new FundSelfApprovalException(
                    actorId: (int) $checker->id,
                    documentNumber: $realization->realization_number
                );
            }

            if (! $realization->isPendingApproval()) {
                throw new InvalidFundWorkflowStateException(
                    "Pencairan {$realization->realization_number} berstatus '{$realization->status}' dan tidak dapat ditolak."
                );
            }

            $before = $realization->toArray();
            $realization->status = FundRealization::STATUS_REJECTED;
            $realization->rejected_by = $checker->id;
            $realization->rejected_at = now();
            $realization->rejection_reason = trim($reason);
            $realization->save();

            AuditService::log(
                action: 'FUND_REALIZATION_REJECTED',
                modelType: FundRealization::class,
                modelId: $realization->id,
                oldValues: $before,
                newValues: $realization->fresh()->toArray(),
                notes: "Pencairan {$realization->realization_number} ditolak: {$reason}",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $realization->fresh();
        });
    }

    /**
     * Cancels a DRAFT/REJECTED FundRealization (0 GL impact).
     */
    public function cancel(int $realizationId, User $actor, ?string $reason = null): FundRealization
    {
        return DB::transaction(function () use ($realizationId, $actor, $reason) {
            $realization = FundRealization::withoutGlobalScopes()
                ->where('id', $realizationId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $realization->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            if (! in_array($realization->status, [FundRealization::STATUS_DRAFT, FundRealization::STATUS_REJECTED], true)) {
                throw new InvalidFundWorkflowStateException(
                    "Hanya pencairan berstatus 'draft' atau 'rejected' yang dapat dibatalkan. Gunakan reverse() untuk pencairan terposting."
                );
            }

            $before = $realization->toArray();
            $realization->status = FundRealization::STATUS_CANCELLED;
            $realization->save();

            AuditService::log(
                action: 'FUND_REALIZATION_CANCELLED',
                modelType: FundRealization::class,
                modelId: $realization->id,
                oldValues: $before,
                newValues: $realization->fresh()->toArray(),
                notes: $reason ?: "Draf pencairan {$realization->realization_number} dibatalkan.",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $realization->fresh();
        });
    }

    /**
     * Reverses a POSTED FundRealization via JournalPostingService::reverse().
     * Blocked if any FundReturn exists (returned_amount > 0.00 — RSK-F18).
     */
    public function reverse(int $realizationId, User $actor, string $reason, ?string $reversalDate = null): FundRealization
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan reversal pencairan dana wajib diisi.');
        }

        return DB::transaction(function () use ($realizationId, $actor, $reason, $reversalDate) {
            $probe = FundRealization::withoutGlobalScopes()->findOrFail($realizationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            $effectiveReversalDate = $reversalDate ?? now()->format('Y-m-d');

            // Canonical Lock Order: 0. fiscal_periods -> 2. receivables (if entitlement-linked) -> 4. funds -> fund_allocations -> fund_commitments -> fund_realizations -> 6. allocation_entitlements
            $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveReversalDate, $orgId, lockForUpdate: true);

            $lockedReceivable = null;
            if ($probe->allocation_entitlement_id !== null) {
                $probeEntitlement = AllocationEntitlement::withoutGlobalScopes()->find((int) $probe->allocation_entitlement_id);
                if ($probeEntitlement && $probeEntitlement->receivable_id !== null) {
                    $lockedReceivable = Receivable::withoutGlobalScopes()
                        ->where('organization_id', $orgId)
                        ->where('id', $probeEntitlement->receivable_id)
                        ->lockForUpdate()
                        ->first();
                }
            }

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $probe->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $probe->fund_allocation_id)
                ->lockForUpdate()
                ->firstOrFail();

            $commitment = null;
            if ($probe->fund_commitment_id !== null) {
                $commitment = FundCommitment::withoutGlobalScopes()
                    ->where('id', $probe->fund_commitment_id)
                    ->lockForUpdate()
                    ->first();
            }

            $realization = FundRealization::withoutGlobalScopes()
                ->where('id', $realizationId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $realization->isPosted() || $realization->posted_journal_entry_id === null) {
                throw new InvalidFundWorkflowStateException(
                    "Pencairan {$realization->realization_number} tidak dalam status terposting dan tidak dapat direverse."
                );
            }

            // RSK-F18: Block reversal if any FundReturn has been posted against this realization
            $returned = Money::of($realization->returned_amount ?? '0.00');
            if ($returned->isPositive()) {
                throw new FundHasActiveBalanceException(
                    fundCode: $fund->code,
                    committedAmount: '0.00',
                    availableAmount: $returned->getAmount(),
                    message: "Pencairan {$realization->realization_number} tidak dapat direverse karena sudah memiliki pengembalian dana aktif (Rp {$returned->getAmount()}). Reverse pengembalian terlebih dahulu."
                );
            }

            $postedEntry = JournalEntry::withoutGlobalScopes()->findOrFail($realization->posted_journal_entry_id);

            $reversalEntry = $this->journalPostingService->reverse(
                $postedEntry,
                $actor,
                $effectiveReversalDate,
                "Reversal pencairan {$realization->realization_number}: {$reason}"
            );

            $amt = Money::of($realization->amount);
            $allocation->disbursed_amount = Money::of($allocation->disbursed_amount)->subtract($amt)->getAmount();

            $restoreCommitment = false;
            if ($realization->from_committed && $commitment !== null && $commitment->status !== FundCommitment::STATUS_RELEASED) {
                $newCmtRealized = Money::of($commitment->realized_amount)->subtract($amt);
                $commitment->realized_amount = $newCmtRealized->getAmount();
                $commitment->status = ($newCmtRealized->isZero() && Money::of($commitment->released_amount)->isZero())
                    ? FundCommitment::STATUS_ACTIVE
                    : FundCommitment::STATUS_PARTIALLY_REALIZED;
                $commitment->save();

                $allocation->committed_amount = Money::of($allocation->committed_amount)->add($amt)->getAmount();
                $restoreCommitment = true;
            }

            $allocation->save();

            $before = $realization->toArray();
            $realization->status = FundRealization::STATUS_REVERSED;
            $realization->reversal_journal_entry_id = $reversalEntry->id;
            $realization->reversed_by = $actor->id;
            $realization->reversed_at = now();
            $realization->reversal_reason = trim($reason);
            $realization->save();

            // Authoritatively restore AllocationEntitlement disbursed_amount = SUM(valid POSTED realizations) & status
            if ($realization->allocation_entitlement_id !== null) {
                app(AllocationCalculationService::class)->syncEntitlementDisbursementFromPostedRealizations(
                    entitlementId: (int) $realization->allocation_entitlement_id,
                    organizationId: $orgId,
                    lockedReceivable: $lockedReceivable
                );
            }

            // Append immutable REALIZATION_REVERSED entry
            $this->subledgerService->recordRealizationReversed(
                realization: $realization,
                reversalJournalEntryId: $reversalEntry->id,
                reversalDate: $effectiveReversalDate,
                reason: $reason,
                actor: $actor,
                restoreCommitment: $restoreCommitment
            );

            AuditService::log(
                action: 'FUND_REALIZATION_REVERSED',
                modelType: FundRealization::class,
                modelId: $realization->id,
                oldValues: $before,
                newValues: $realization->fresh()->toArray(),
                notes: "Pencairan {$realization->realization_number} direverse ({$reversalEntry->entry_number}): {$reason}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $realization->fresh(['fund.account', 'allocation', 'commitment', 'postedJournalEntry', 'reversalJournalEntry.lines']);
        });
    }

    /**
     * Synchronizes a FundRealization and append-only FundLedgerEntry atomically inside
     * BusinessTransactionPostingCoordinator::approveAndPost() for ALLOCATION_DISBURSEMENT transactions.
     * Guarantees zero Subledger-to-GL desync (GAP-03) and enforces NegativeFundBalanceException.
     */
    public function syncFromPostedBusinessTransaction(
        BusinessTransaction $tx,
        JournalEntry $postedJournal,
        User $approver,
        ?int $makerId = null
    ): FundRealization {
        $orgId = (int) $tx->organization_id;

        if (! $tx->fund_id) {
            throw new InvalidFundWorkflowStateException(
                "Transaksi ALLOCATION_DISBURSEMENT {$tx->transaction_number} wajib memiliki fund_id yang sah."
            );
        }

        $this->assertNoPostedRealizationForBusinessTransaction($orgId, $tx->id);

        $fund = Fund::withoutGlobalScopes()
            ->where('id', $tx->fund_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ((int) $fund->organization_id !== $orgId || ! $fund->isActive()) {
            throw new InvalidFundWorkflowStateException("Fund '{$fund->code}' tidak aktif atau lintas organisasi.");
        }

        $amt = Money::of($tx->amount);
        $selectedAllocation = null;
        $maxAvailable = Money::zero();

        if ($tx->matched_fund_allocation_id !== null) {
            $matched = FundAllocation::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('id', (int) $tx->matched_fund_allocation_id)
                ->lockForUpdate()
                ->first();

            if ($matched && (int) $matched->fund_id === (int) $fund->id && $matched->isActive()) {
                $avail = Money::of($matched->available_amount);
                $maxAvailable = $avail;
                if (! $amt->isGreaterThan($avail)) {
                    $selectedAllocation = $matched;
                }
            }
        }

        if ($selectedAllocation === null) {
            $allocations = FundAllocation::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('fund_id', $fund->id)
                ->where('status', FundAllocation::STATUS_ACTIVE)
                ->orderBy('allocation_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($allocations as $candidate) {
                $avail = Money::of($candidate->available_amount);
                if ($avail->isGreaterThan($maxAvailable)) {
                    $maxAvailable = $avail;
                }
                if (! $amt->isGreaterThan($avail)) {
                    $selectedAllocation = $candidate;
                    break;
                }
            }
        }

        if ($selectedAllocation === null) {
            throw new NegativeFundBalanceException(
                fundCode: $fund->code,
                attemptedAmount: $amt->getAmount(),
                availableAmount: $maxAvailable->getAmount(),
                message: "Tidak ditemukan alokasi aktif pada Fund '{$fund->code}' dengan saldo tersedia cukup untuk mencairkan Rp {$amt->getAmount()} (saldo tersedia tertinggi: Rp {$maxAvailable->getAmount()})."
            );
        }

        if ($tx->matched_fund_allocation_id === null || $tx->fund_match_status === null) {
            $tx->matched_fund_allocation_id = $selectedAllocation->id;
            $tx->fund_match_status = FundMatchStatus::MATCHED_MANUAL->value;
            $tx->save();
        }

        $bankAccountId = $tx->bankTransaction?->bank_account_id
            ?? $postedJournal->lines()->whereNotNull('bank_account_id')->value('bank_account_id');

        if (! $bankAccountId) {
            throw new InvalidFundWorkflowStateException(
                "Transaksi {$tx->transaction_number} tidak memiliki bank_account_id pada mutasi bank maupun jurnal."
            );
        }

        $entryDate = $tx->transaction_date instanceof Carbon
            ? $tx->transaction_date->format('Y-m-d')
            : (string) $tx->transaction_date;

        $realizationNumber = $this->numberAllocator->allocate(
            organizationId: $orgId,
            prefix: 'FRL',
            date: $entryDate,
            table: 'fund_realizations',
            column: 'realization_number'
        );

        $selectedAllocation->disbursed_amount = Money::of($selectedAllocation->disbursed_amount)->add($amt)->getAmount();
        $selectedAllocation->save();

        $realization = FundRealization::create([
            'organization_id' => $orgId,
            'fund_id' => $fund->id,
            'fund_allocation_id' => $selectedAllocation->id,
            'fund_commitment_id' => null,
            'fiscal_period_id' => (int) $postedJournal->fiscal_period_id,
            'realization_number' => $realizationNumber,
            'realization_date' => $entryDate,
            'counterparty_id' => $tx->counterparty_id,
            'bank_account_id' => (int) $bankAccountId,
            'business_transaction_id' => $tx->id,
            'amount' => $amt->getAmount(),
            'returned_amount' => '0.00',
            'from_committed' => false,
            'description' => $tx->description ?: "Pencairan dana {$tx->transaction_number}",
            'reference_document' => $tx->transaction_number,
            'status' => FundRealization::STATUS_POSTED,
            'created_by' => $makerId,
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'posted_by_rule_id' => null,
            'posted_journal_entry_id' => $postedJournal->id,
        ]);

        $this->subledgerService->recordRealizationPosted($realization, $postedJournal->id, $approver);

        return $realization;
    }

    /**
     * Atomically records a posted FundRealization and append-only FundLedgerEntry inside
     * AutoPostExecutionCoordinator::execute() for a deterministically EXACT_MATCHed
     * ALLOCATION_DISBURSEMENT transaction (Subphase P9.6).
     *
     * Enforces Zero Identity Spoofing (RSK-F15): approved_by = NULL, posted_by_rule_id = $ruleId.
     */
    public function recordAutomatedRealization(
        BusinessTransaction $tx,
        JournalEntry $postedJournal,
        int $ruleId,
        ?User $maker = null
    ): FundRealization {
        return DB::transaction(function () use ($tx, $postedJournal, $ruleId, $maker) {
            $orgId = (int) $tx->organization_id;

            // Idempotency guard: return existing posted realization for this automated journal
            $existing = FundRealization::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('posted_journal_entry_id', $postedJournal->id)
                ->where('status', FundRealization::STATUS_POSTED)
                ->first();

            if ($existing) {
                return $existing->fresh(['fund.account', 'allocation', 'bankAccount', 'counterparty', 'postedJournalEntry']);
            }

            if ($tx->matched_fund_allocation_id === null) {
                throw new InvalidFundWorkflowStateException(
                    "Transaksi ALLOCATION_DISBURSEMENT {$tx->transaction_number} wajib memiliki matched_fund_allocation_id untuk auto-post."
                );
            }

            $this->assertNoPostedRealizationForBusinessTransaction($orgId, $tx->id);

            $probeAllocation = FundAllocation::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('id', (int) $tx->matched_fund_allocation_id)
                ->firstOrFail();

            // Canonical Lock Order: funds -> fund_allocations
            $fund = Fund::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('id', (int) $probeAllocation->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $fund->isActive()) {
                throw new InvalidFundWorkflowStateException("Fund '{$fund->code}' tidak aktif untuk auto-post pencairan dana.");
            }

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('id', (int) $probeAllocation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $allocation->isActive()) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi {$allocation->allocation_number} tidak aktif (status: {$allocation->status})."
                );
            }

            if ($tx->fund_id !== null && (int) $tx->fund_id !== (int) $fund->id) {
                throw new InvalidFundWorkflowStateException(
                    "Fund transaksi (#{$tx->fund_id}) tidak cocok dengan Fund alokasi (#{$fund->id})."
                );
            }

            $amt = Money::of($tx->amount);
            $available = Money::of($allocation->available_amount);

            if ($amt->isGreaterThan($available)) {
                throw new NegativeFundBalanceException(
                    fundCode: $fund->code,
                    attemptedAmount: $amt->getAmount(),
                    availableAmount: $available->getAmount(),
                    message: "Auto-post pencairan dana ditolak: saldo tersedia alokasi {$allocation->allocation_number} (Rp {$available->getAmount()}) tidak cukup untuk Rp {$amt->getAmount()}."
                );
            }

            $bankAccountId = $tx->bankTransaction?->bank_account_id
                ?? $postedJournal->lines()->whereNotNull('bank_account_id')->value('bank_account_id');

            if (! $bankAccountId) {
                throw new InvalidFundWorkflowStateException(
                    "Transaksi {$tx->transaction_number} tidak memiliki bank_account_id pada mutasi bank maupun jurnal."
                );
            }

            $entryDate = $postedJournal->entry_date instanceof Carbon
                ? $postedJournal->entry_date->format('Y-m-d')
                : (string) $postedJournal->entry_date;

            $realizationNumber = $this->numberAllocator->allocate(
                organizationId: $orgId,
                prefix: 'FRL',
                date: $entryDate,
                table: 'fund_realizations',
                column: 'realization_number'
            );

            $allocation->disbursed_amount = Money::of($allocation->disbursed_amount)->add($amt)->getAmount();
            $allocation->save();

            // Zero Identity Spoofing (RSK-F15): approved_by = NULL, posted_by_rule_id = $ruleId
            $realization = FundRealization::create([
                'organization_id' => $orgId,
                'fund_id' => $fund->id,
                'fund_allocation_id' => $allocation->id,
                'fund_commitment_id' => null,
                'fiscal_period_id' => (int) $postedJournal->fiscal_period_id,
                'realization_number' => $realizationNumber,
                'realization_date' => $entryDate,
                'counterparty_id' => $tx->counterparty_id,
                'bank_account_id' => (int) $bankAccountId,
                'business_transaction_id' => $tx->id,
                'amount' => $amt->getAmount(),
                'returned_amount' => '0.00',
                'from_committed' => false,
                'description' => $tx->description ?: "Auto-post pencairan dana {$tx->transaction_number}",
                'reference_document' => $tx->transaction_number,
                'status' => FundRealization::STATUS_POSTED,
                'created_by' => $maker?->id,
                'approved_by' => null,
                'approved_at' => null,
                'posted_by_rule_id' => $ruleId,
                'posted_journal_entry_id' => $postedJournal->id,
            ]);

            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $postedJournal->id,
                'source_type' => JournalEntrySource::TYPE_FUND_REALIZATION,
                'source_id' => $realization->id,
                'business_transaction_id' => $tx->id,
                'leg_role' => JournalEntrySource::ROLE_SECONDARY,
            ]);

            $tx->fund_id = $fund->id;
            $tx->fund_match_status = FundMatchStatus::AUTO_REALIZED->value;
            $tx->save();

            // Append immutable REALIZATION_POSTED entry with created_by = NULL (system automated)
            $this->subledgerService->recordRealizationPosted($realization, $postedJournal->id, null);

            AuditService::logSystem(
                action: 'FUND_REALIZATION_AUTO_POSTED',
                modelType: FundRealization::class,
                modelId: $realization->id,
                newValues: [
                    'realization_number' => $realization->realization_number,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocation->id,
                    'business_transaction_id' => $tx->id,
                    'posted_journal_entry_id' => $postedJournal->id,
                    'posted_by_rule_id' => $ruleId,
                    'approved_by' => null,
                    'amount' => $amt->getAmount(),
                ],
                notes: "Auto-post pencairan dana {$realization->realization_number} via Rule #{$ruleId} ({$postedJournal->entry_number}).",
                organizationId: $orgId
            );

            return $realization->fresh(['fund.account', 'allocation', 'bankAccount', 'counterparty', 'postedJournalEntry']);
        });
    }

    /**
     * Reverses the synced FundRealization when BusinessTransactionPostingCoordinator::reverse()
     * reverses an ALLOCATION_DISBURSEMENT transaction.
     */
    public function reverseSyncedForBusinessTransaction(
        BusinessTransaction $tx,
        JournalEntry $reversalJournal,
        User $actor,
        string $reason
    ): ?FundRealization {
        $orgId = (int) $tx->organization_id;

        $realization = FundRealization::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('business_transaction_id', $tx->id)
            ->where('status', FundRealization::STATUS_POSTED)
            ->lockForUpdate()
            ->first();

        if (! $realization) {
            return null;
        }

        $lockedReceivable = null;
        if ($realization->allocation_entitlement_id !== null) {
            $probeEntitlement = AllocationEntitlement::withoutGlobalScopes()->find((int) $realization->allocation_entitlement_id);
            if ($probeEntitlement && $probeEntitlement->receivable_id !== null) {
                $lockedReceivable = Receivable::withoutGlobalScopes()
                    ->where('organization_id', (int) $tx->organization_id)
                    ->where('id', $probeEntitlement->receivable_id)
                    ->lockForUpdate()
                    ->first();
            }
        }

        $fund = Fund::withoutGlobalScopes()->where('id', $realization->fund_id)->lockForUpdate()->firstOrFail();
        $allocation = FundAllocation::withoutGlobalScopes()->where('id', $realization->fund_allocation_id)->lockForUpdate()->firstOrFail();

        $returned = Money::of($realization->returned_amount ?? '0.00');
        if ($returned->isPositive()) {
            throw new FundHasActiveBalanceException(
                fundCode: $fund->code,
                committedAmount: '0.00',
                availableAmount: $returned->getAmount(),
                message: "Transaksi {$tx->transaction_number} tidak dapat direverse karena pencairan {$realization->realization_number} memiliki pengembalian dana aktif (Rp {$returned->getAmount()})."
            );
        }

        $amt = Money::of($realization->amount);
        $allocation->disbursed_amount = Money::of($allocation->disbursed_amount)->subtract($amt)->getAmount();
        $allocation->save();

        $realization->status = FundRealization::STATUS_REVERSED;
        $realization->reversal_journal_entry_id = $reversalJournal->id;
        $realization->reversed_by = $actor->id;
        $realization->reversed_at = now();
        $realization->reversal_reason = trim($reason);
        $realization->save();

        if ($realization->allocation_entitlement_id !== null) {
            app(AllocationCalculationService::class)->syncEntitlementDisbursementFromPostedRealizations(
                entitlementId: (int) $realization->allocation_entitlement_id,
                organizationId: (int) $tx->organization_id,
                lockedReceivable: $lockedReceivable
            );
        }

        $reversalDate = $reversalJournal->entry_date
            ? $reversalJournal->entry_date->format('Y-m-d')
            : now()->format('Y-m-d');

        $this->subledgerService->recordRealizationReversed(
            realization: $realization,
            reversalJournalEntryId: $reversalJournal->id,
            reversalDate: $reversalDate,
            reason: $reason,
            actor: $actor,
            restoreCommitment: false
        );

        return $realization;
    }

    private function assertEntitlementSettlementGate(
        int $organizationId,
        int $entitlementId,
        Money $requestedAmount,
        ?string $overrideReason,
        ?int $expectedFundAllocationId = null,
        ?Receivable $lockedReceivable = null
    ): AllocationEntitlement {
        $entitlement = AllocationEntitlement::withoutGlobalScopes()
            ->with(['policy'])
            ->where('id', $entitlementId)
            ->lockForUpdate()
            ->first();

        if (! $entitlement || (int) $entitlement->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("AllocationEntitlement #{$entitlementId} tidak ditemukan atau lintas organisasi.");
        }

        if ($expectedFundAllocationId !== null && $entitlement->fund_allocation_id !== null && (int) $entitlement->fund_allocation_id !== $expectedFundAllocationId) {
            throw new InvalidFundWorkflowStateException(
                "Hak alokasi '{$entitlement->recipient_code}' (#{$entitlement->id}) terikat ke alokasi dana #{$entitlement->fund_allocation_id}, bukan alokasi #{$expectedFundAllocationId}."
            );
        }

        // Authoritative remaining entitlement derived from valid POSTED realizations (BCMath)
        $postedAmounts = FundRealization::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('allocation_entitlement_id', $entitlement->id)
            ->where('status', FundRealization::STATUS_POSTED)
            ->pluck('amount');

        $postedDisbursed = '0.00';
        foreach ($postedAmounts as $val) {
            $postedDisbursed = bcadd($postedDisbursed, Money::of($val)->getAmount(), 2);
        }

        $remainingEntitlement = bcsub((string) $entitlement->entitled_amount, $postedDisbursed, 2);
        if (bccomp($requestedAmount->getAmount(), $remainingEntitlement, 2) > 0) {
            throw new InvalidFundWorkflowStateException(
                "Nominal pencairan (Rp {$requestedAmount->getAmount()}) melebihi sisa hak alokasi '{$entitlement->recipient_code}' (Rp {$remainingEntitlement})."
            );
        }

        $policy = $entitlement->policy;
        $receivable = $lockedReceivable;
        if ($receivable === null && $entitlement->receivable_id !== null) {
            $receivable = Receivable::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $entitlement->receivable_id)
                ->first();
        }

        // Supplier Advance (e.g. Percetakan) is allowed even while Receivable is not fully PAID
        if ($entitlement->is_supplier_advance_eligible && ($policy === null || $policy->allow_supplier_advance)) {
            return $entitlement;
        }

        // Internal beneficiaries require Full-Settlement Gate (Receivable === PAID) unless explicit audited override
        if ($policy !== null && $policy->requires_full_settlement && $receivable !== null && $receivable->status !== InvoiceStatus::PAID) {
            if ($overrideReason !== null && mb_strlen(trim($overrideReason)) >= 15) {
                return $entitlement;
            }

            throw new AllocationFullSettlementRequiredException(
                recipientCode: $entitlement->recipient_code,
                invoiceNumber: $receivable->receivable_number,
                outstandingAmount: (string) $receivable->outstanding_amount
            );
        }

        return $entitlement;
    }

    private function assertNoPostedRealizationForBusinessTransaction(int $organizationId, int $businessTransactionId): void
    {
        $exists = FundRealization::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('business_transaction_id', $businessTransactionId)
            ->where('status', FundRealization::STATUS_POSTED)
            ->exists();

        if ($exists) {
            throw new InvalidFundWorkflowStateException(
                "BusinessTransaction #{$businessTransactionId} sudah memiliki pencairan dana terposting (duplikat diblokir — RSK-F15)."
            );
        }
    }

    private function assertTenantAndActiveActor(User $actor, int $organizationId): void
    {
        if (! $actor->is_active) {
            throw new CrossTenantViolationException("User #{$actor->id} tidak aktif.");
        }

        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Akses lintas tenant ditolak untuk organisasi #{$organizationId}.");
        }

        if (! $actor->isSuperAdmin() && $actor->organization_id !== null && (int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("User #{$actor->id} tidak terikat pada organisasi #{$organizationId}.");
        }
    }
}
