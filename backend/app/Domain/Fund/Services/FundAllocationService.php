<?php

namespace App\Domain\Fund\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\Services\AccountService;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Fund\Enums\FundAllocationSourceType;
use App\Domain\Fund\Enums\FundAllocationStatus;
use App\Domain\Fund\Exceptions\FundHasActiveBalanceException;
use App\Domain\Fund\Exceptions\FundSelfApprovalException;
use App\Domain\Fund\Exceptions\InvalidFundControlAccountException;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * GL-Integrated Fund Allocation Engine with strict Maker-Checker (DEC-002),
 * Single Accounting Core delegation (JournalPostingService), idempotency control,
 * and append-only Fund Subledger recording.
 */
class FundAllocationService
{
    public function __construct(
        protected FundService $fundService,
        protected FundSubledgerService $subledgerService,
        protected FundNumberAllocator $numberAllocator,
        protected JournalPostingService $journalPostingService,
        protected FiscalPeriodService $fiscalPeriodService,
        protected AccountMappingResolver $accountMappingResolver,
        protected AccountService $accountService
    ) {}

    /**
     * Creates a DRAFT FundAllocation (ZERO GL entries, ZERO subledger mutations).
     */
    public function createDraft(array $data, User $maker, ?string $idempotencyKey = null): FundAllocation
    {
        return DB::transaction(function () use ($data, $maker, $idempotencyKey) {
            $orgId = (int) $data['organization_id'];
            $this->assertTenantAndActiveActor($maker, $orgId);

            // Idempotency replay guard
            $idemKey = $idempotencyKey ? trim($idempotencyKey) : ($data['idempotency_key'] ?? null);
            if ($idemKey !== null && $idemKey !== '') {
                $existing = FundAllocation::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('idempotency_key', $idemKey)
                    ->first();
                if ($existing) {
                    return $existing->fresh(['fund.account', 'fiscalPeriod', 'sourceAccount', 'bankAccount']);
                }
            } else {
                $idemKey = null;
            }

            $fund = Fund::withoutGlobalScopes()
                ->where('id', (int) $data['fund_id'])
                ->lockForUpdate()
                ->first();

            if (! $fund || (int) $fund->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Fund tidak ditemukan atau bukan milik organisasi ini.');
            }

            if (! $fund->isActive()) {
                throw new InvalidFundWorkflowStateException(
                    "Tidak dapat membuat alokasi untuk Fund '{$fund->code}' yang berstatus '{$fund->status}'."
                );
            }

            if (! $fund->account_id) {
                throw new InvalidFundControlAccountException(
                    'NONE',
                    "Fund '{$fund->code}' belum memiliki akun pengendali GL (account_id) yang sah."
                );
            }

            $controlAccount = $this->fundService->validateControlAccount((int) $fund->account_id, $orgId);

            $sourceType = (string) ($data['source_type'] ?? FundAllocationSourceType::INTERNAL_EARMARK->value);
            if (! in_array($sourceType, FundAllocationSourceType::values(), true)) {
                throw new InvalidArgumentException("Tipe sumber alokasi '{$sourceType}' tidak valid.");
            }

            $amount = Money::of($data['allocated_amount']);
            if (! $amount->isPositive()) {
                throw new InvalidArgumentException('Nominal alokasi (allocated_amount) harus lebih besar dari nol.');
            }

            $allocationDate = (string) ($data['allocation_date'] ?? now()->format('Y-m-d'));
            $period = $this->fiscalPeriodService->ensureDateInOpenPeriod($allocationDate, $orgId);

            if (isset($data['fiscal_period_id']) && (int) $data['fiscal_period_id'] !== (int) $period->id) {
                throw new InvalidArgumentException(
                    "Tanggal alokasi '{$allocationDate}' tidak cocok dengan fiscal_period_id #{$data['fiscal_period_id']}."
                );
            }

            [$sourceAccount, $bankAccount] = $this->resolveSourceAccountAndBank(
                organizationId: $orgId,
                sourceType: $sourceType,
                controlAccount: $controlAccount,
                bankAccountId: isset($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
                sourceAccountId: isset($data['source_account_id']) ? (int) $data['source_account_id'] : null
            );

            $businessTxId = null;
            if (! empty($data['business_transaction_id'])) {
                $bt = BusinessTransaction::withoutGlobalScopes()->find((int) $data['business_transaction_id']);
                if (! $bt || (int) $bt->organization_id !== $orgId) {
                    throw new CrossTenantViolationException('BusinessTransaction tidak ditemukan atau lintas organisasi.');
                }
                $businessTxId = $bt->id;
            }

            $allocationNumber = $this->numberAllocator->allocate(
                organizationId: $orgId,
                prefix: 'FAL',
                date: $allocationDate,
                table: 'fund_allocations',
                column: 'allocation_number'
            );

            $allocation = FundAllocation::create([
                'organization_id' => $orgId,
                'fund_id' => $fund->id,
                'fiscal_period_id' => $period->id,
                'allocation_number' => $allocationNumber,
                'allocation_date' => $allocationDate,
                'source_type' => $sourceType,
                'source_account_id' => $sourceAccount->id,
                'bank_account_id' => $bankAccount?->id,
                'business_transaction_id' => $businessTxId,
                'description' => $data['description'] ?? "Alokasi dana {$fund->name}",
                'reference_document' => $data['reference_document'] ?? null,
                'allocated_amount' => $amount->getAmount(),
                'committed_amount' => '0.00',
                'disbursed_amount' => '0.00',
                'returned_amount' => '0.00',
                'status' => FundAllocationStatus::DRAFT->value,
                'created_by' => $maker->id,
                'idempotency_key' => $idemKey,
            ]);

            AuditService::log(
                action: 'FUND_ALLOCATION_DRAFT_CREATED',
                modelType: FundAllocation::class,
                modelId: $allocation->id,
                newValues: $allocation->toArray(),
                notes: "Draf alokasi {$allocation->allocation_number} sebesar Rp {$amount->getAmount()} dibuat untuk Fund {$fund->code}.",
                userId: $maker->id,
                organizationId: $orgId
            );

            return $allocation->fresh(['fund.account', 'fiscalPeriod', 'sourceAccount', 'bankAccount']);
        });
    }

    /**
     * Submits a DRAFT/REJECTED allocation for Checker approval (still ZERO GL impact).
     */
    public function submit(int $allocationId, User $maker): FundAllocation
    {
        return DB::transaction(function () use ($allocationId, $maker) {
            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $allocationId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $allocation->organization_id;
            $this->assertTenantAndActiveActor($maker, $orgId);

            if (! in_array($allocation->status, [FundAllocation::STATUS_DRAFT, FundAllocation::STATUS_REJECTED], true)) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi {$allocation->allocation_number} berstatus '{$allocation->status}' dan tidak dapat diajukan."
                );
            }

            $before = $allocation->toArray();
            $allocation->status = FundAllocation::STATUS_PENDING_APPROVAL;
            $allocation->submitted_at = now();
            $allocation->rejected_by = null;
            $allocation->rejected_at = null;
            $allocation->rejection_reason = null;
            $allocation->save();

            AuditService::log(
                action: 'FUND_ALLOCATION_SUBMITTED',
                modelType: FundAllocation::class,
                modelId: $allocation->id,
                oldValues: $before,
                newValues: $allocation->fresh()->toArray(),
                userId: $maker->id,
                organizationId: $orgId
            );

            return $allocation->fresh(['fund.account', 'fiscalPeriod', 'sourceAccount', 'bankAccount']);
        });
    }

    /**
     * Approves a PENDING_APPROVAL FundAllocation (strict DEC-002 Maker != Checker, ZERO SuperAdmin bypass),
     * posts balanced GL journal via Single Accounting Core (JournalPostingService),
     * and appends immutable ALLOCATION_POSTED entry to fund_ledger_entries.
     */
    public function approveAndPost(int $allocationId, User $checker, ?string $postingDate = null): FundAllocation
    {
        return DB::transaction(function () use ($allocationId, $checker, $postingDate) {
            $probe = FundAllocation::withoutGlobalScopes()->findOrFail($allocationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            $effectiveDate = $postingDate ?? ($probe->allocation_date ? $probe->allocation_date->format('Y-m-d') : now()->format('Y-m-d'));

            // Canonical Lock Order: 1. fiscal_periods -> 2. funds -> 3. fund_allocations -> 4. fund_ledger_entries
            $period = $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveDate, $orgId, lockForUpdate: true);

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $probe->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $allocationId)
                ->lockForUpdate()
                ->firstOrFail();

            // Strict Maker-Checker (DEC-002): fail-closed on null created_by; ZERO SuperAdmin bypass
            if ($allocation->created_by === null || (int) $allocation->created_by === (int) $checker->id) {
                throw new FundSelfApprovalException(
                    actorId: (int) $checker->id,
                    documentNumber: (string) ($allocation->allocation_number ?? "#{$allocation->id}")
                );
            }

            if ($allocation->status !== FundAllocation::STATUS_PENDING_APPROVAL) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi {$allocation->allocation_number} berstatus '{$allocation->status}' (harus 'pending_approval' untuk disetujui)."
                );
            }

            if (! $fund->isActive()) {
                throw new InvalidFundWorkflowStateException(
                    "Fund '{$fund->code}' tidak aktif dan tidak dapat menerima posting alokasi."
                );
            }

            $controlAccount = $this->fundService->validateControlAccount((int) $fund->account_id, $orgId);

            [$sourceAccount, $bankAccount] = $this->resolveSourceAccountAndBank(
                organizationId: $orgId,
                sourceType: (string) $allocation->source_type,
                controlAccount: $controlAccount,
                bankAccountId: $allocation->bank_account_id ? (int) $allocation->bank_account_id : null,
                sourceAccountId: $allocation->source_account_id ? (int) $allocation->source_account_id : null
            );

            $amount = Money::of($allocation->allocated_amount)->getAmount();
            $maker = User::withoutGlobalScopes()->findOrFail($allocation->created_by);

            $entryType = match ($allocation->source_type) {
                FundAllocation::SOURCE_CASH_RECEIPT => JournalEntry::TYPE_RECEIPT,
                FundAllocation::SOURCE_OPENING_BALANCE => JournalEntry::TYPE_OPENING_BALANCE,
                default => JournalEntry::TYPE_ADJUSTMENT,
            };

            // 1. Create Draft Journal via Single Accounting Core (Maker = original creator)
            $draft = $this->journalPostingService->createDraft([
                'organization_id' => $orgId,
                'entry_date' => $effectiveDate,
                'entry_type' => $entryType,
                'reference' => $allocation->allocation_number,
                'description' => $allocation->description
                    ?: "Alokasi dana {$allocation->allocation_number} untuk Fund {$fund->code}",
                'lines' => [
                    [
                        'account_id' => $sourceAccount->id,
                        'debit' => $amount,
                        'credit' => '0.00',
                        'description' => "Sumber alokasi {$allocation->allocation_number} ({$allocation->source_type})",
                        'bank_account_id' => $bankAccount?->id,
                    ],
                    [
                        'account_id' => $controlAccount->id,
                        'debit' => '0.00',
                        'credit' => $amount,
                        'description' => "Kredit alokasi dana {$fund->code} ({$allocation->allocation_number})",
                        'fund_id' => $fund->id,
                    ],
                ],
            ], $maker);

            // 2. Link Canonical JournalEntrySource
            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $draft->id,
                'source_type' => JournalEntrySource::TYPE_FUND_ALLOCATION,
                'source_id' => $allocation->id,
                'business_transaction_id' => $allocation->business_transaction_id,
                'leg_role' => JournalEntrySource::ROLE_PRIMARY,
            ]);

            // 3. Post Journal via Single Accounting Core (Checker != Maker enforced again inside JournalPostingService)
            $postedJournal = $this->journalPostingService->post($draft, $checker);

            // 4. Update Allocation state
            $before = $allocation->toArray();
            $allocation->fiscal_period_id = $period->id;
            $allocation->allocation_date = $effectiveDate;
            $allocation->source_account_id = $sourceAccount->id;
            $allocation->status = FundAllocation::STATUS_ACTIVE;
            $allocation->approved_by = $checker->id;
            $allocation->approved_at = now();
            $allocation->posted_journal_entry_id = $postedJournal->id;
            $allocation->save();

            // 5. Append Immutable Subledger Entry
            $this->subledgerService->recordAllocationPosted($allocation, $postedJournal->id, $checker);

            AuditService::log(
                action: 'FUND_ALLOCATION_APPROVED_AND_POSTED',
                modelType: FundAllocation::class,
                modelId: $allocation->id,
                oldValues: $before,
                newValues: $allocation->fresh()->toArray(),
                notes: "Alokasi {$allocation->allocation_number} disetujui dan diposting ke GL ({$postedJournal->entry_number}).",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $allocation->fresh(['fund.account', 'fiscalPeriod', 'sourceAccount', 'bankAccount', 'postedJournalEntry.lines']);
        });
    }

    /**
     * Rejects a PENDING_APPROVAL FundAllocation (ZERO GL impact).
     */
    public function reject(int $allocationId, User $checker, string $reason): FundAllocation
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan penolakan alokasi dana wajib diisi.');
        }

        return DB::transaction(function () use ($allocationId, $checker, $reason) {
            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $allocationId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $allocation->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            if ($allocation->created_by !== null && (int) $allocation->created_by === (int) $checker->id) {
                throw new FundSelfApprovalException(
                    actorId: (int) $checker->id,
                    documentNumber: (string) ($allocation->allocation_number ?? "#{$allocation->id}")
                );
            }

            if ($allocation->status !== FundAllocation::STATUS_PENDING_APPROVAL) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi {$allocation->allocation_number} berstatus '{$allocation->status}' dan tidak dapat ditolak."
                );
            }

            $before = $allocation->toArray();
            $allocation->status = FundAllocation::STATUS_REJECTED;
            $allocation->rejected_by = $checker->id;
            $allocation->rejected_at = now();
            $allocation->rejection_reason = trim($reason);
            $allocation->save();

            AuditService::log(
                action: 'FUND_ALLOCATION_REJECTED',
                modelType: FundAllocation::class,
                modelId: $allocation->id,
                oldValues: $before,
                newValues: $allocation->fresh()->toArray(),
                notes: "Alokasi {$allocation->allocation_number} ditolak: {$reason}",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $allocation->fresh();
        });
    }

    /**
     * Cancels a DRAFT or REJECTED FundAllocation (ZERO GL impact).
     */
    public function cancel(int $allocationId, User $actor, ?string $reason = null): FundAllocation
    {
        return DB::transaction(function () use ($allocationId, $actor, $reason) {
            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $allocationId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $allocation->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            if (! in_array($allocation->status, [FundAllocation::STATUS_DRAFT, FundAllocation::STATUS_REJECTED], true)) {
                throw new InvalidFundWorkflowStateException(
                    "Hanya alokasi berstatus 'draft' atau 'rejected' yang dapat dibatalkan. Untuk alokasi aktif, gunakan prosedur reverse()."
                );
            }

            $before = $allocation->toArray();
            $allocation->status = FundAllocation::STATUS_CANCELLED;
            $allocation->save();

            AuditService::log(
                action: 'FUND_ALLOCATION_CANCELLED',
                modelType: FundAllocation::class,
                modelId: $allocation->id,
                oldValues: $before,
                newValues: $allocation->fresh()->toArray(),
                notes: $reason ?: "Alokasi draf {$allocation->allocation_number} dibatalkan.",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $allocation->fresh();
        });
    }

    /**
     * Reverses an ACTIVE GL-posted FundAllocation via JournalPostingService::reverse().
     * Blocked if any commitment or disbursement exists (RSK-F18).
     */
    public function reverse(int $allocationId, User $actor, string $reason, ?string $reversalDate = null): FundAllocation
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan reversal alokasi dana wajib diisi.');
        }

        return DB::transaction(function () use ($allocationId, $actor, $reason, $reversalDate) {
            $probe = FundAllocation::withoutGlobalScopes()->findOrFail($allocationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            $effectiveReversalDate = $reversalDate ?? now()->format('Y-m-d');

            // Canonical Lock Order: 1. fiscal_periods -> 2. funds -> 3. fund_allocations
            $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveReversalDate, $orgId, lockForUpdate: true);

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $probe->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            $allocation = FundAllocation::withoutGlobalScopes()
                ->where('id', $allocationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($allocation->status !== FundAllocation::STATUS_ACTIVE || $allocation->posted_journal_entry_id === null) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi {$allocation->allocation_number} tidak dalam status aktif terposting sehingga tidak dapat direverse."
                );
            }

            $committed = Money::of($allocation->committed_amount ?? '0.00');
            $disbursed = Money::of($allocation->disbursed_amount ?? '0.00');
            if ($committed->isPositive() || $disbursed->isPositive()) {
                throw new FundHasActiveBalanceException(
                    fundCode: $fund->code,
                    committedAmount: $committed->getAmount(),
                    availableAmount: $allocation->available_amount,
                    message: "Alokasi {$allocation->allocation_number} tidak dapat direverse karena sudah memiliki komitmen ({$committed->getAmount()}) atau pencairan ({$disbursed->getAmount()})."
                );
            }

            $postedEntry = JournalEntry::withoutGlobalScopes()->findOrFail($allocation->posted_journal_entry_id);

            // Reverse via Single Accounting Core
            $reversalEntry = $this->journalPostingService->reverse(
                $postedEntry,
                $actor,
                $effectiveReversalDate,
                "Reversal alokasi {$allocation->allocation_number}: {$reason}"
            );

            $before = $allocation->toArray();
            $allocation->status = FundAllocation::STATUS_REVERSED;
            $allocation->reversal_journal_entry_id = $reversalEntry->id;
            $allocation->save();

            // Append immutable ALLOCATION_REVERSED entry
            $this->subledgerService->recordAllocationReversed(
                allocation: $allocation,
                reversalJournalEntryId: $reversalEntry->id,
                reversalDate: $effectiveReversalDate,
                reason: $reason,
                actor: $actor
            );

            AuditService::log(
                action: 'FUND_ALLOCATION_REVERSED',
                modelType: FundAllocation::class,
                modelId: $allocation->id,
                oldValues: $before,
                newValues: $allocation->fresh()->toArray(),
                notes: "Alokasi {$allocation->allocation_number} direverse ({$reversalEntry->entry_number}): {$reason}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $allocation->fresh(['fund.account', 'postedJournalEntry', 'reversalJournalEntry.lines']);
        });
    }

    /**
     * Resolves and validates the Debit counterpart account (and optional BankAccount) for an allocation.
     *
     * @return array{0: Account, 1: BankAccount|null}
     */
    private function resolveSourceAccountAndBank(
        int $organizationId,
        string $sourceType,
        Account $controlAccount,
        ?int $bankAccountId,
        ?int $sourceAccountId
    ): array {
        if ($sourceType === FundAllocation::SOURCE_CASH_RECEIPT) {
            if (! $bankAccountId) {
                throw new InvalidArgumentException("Alokasi dengan source_type 'cash_receipt' wajib menyertakan bank_account_id.");
            }
            $bank = BankAccount::withoutGlobalScopes()->find($bankAccountId);
            if (! $bank || (int) $bank->organization_id !== $organizationId) {
                throw new CrossTenantViolationException("BankAccount #{$bankAccountId} tidak ditemukan atau lintas organisasi.");
            }
            $bankGlAccount = $this->accountMappingResolver->resolveBankAccount($bank, $organizationId);

            return [$bankGlAccount, $bank];
        }

        if ($sourceType === FundAllocation::SOURCE_INTERNAL_EARMARK) {
            $account = $sourceAccountId
                ? $this->loadAndValidateAccount($sourceAccountId, $organizationId)
                : Account::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('code', '3200')
                    ->first();

            if (! $account) {
                throw new InvalidArgumentException('Akun sumber penyisihan internal (default 3200) tidak ditemukan.');
            }
            $this->accountService->ensurePostable($account->id, $organizationId);
            $this->assertValidCounterpartAccount($account, $controlAccount);

            return [$account, null];
        }

        if ($sourceType === FundAllocation::SOURCE_OPENING_BALANCE) {
            $account = $sourceAccountId
                ? $this->loadAndValidateAccount($sourceAccountId, $organizationId)
                : Account::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('code', '3100')
                    ->first();

            if (! $account) {
                throw new InvalidArgumentException('Akun saldo awal pembukuan (default 3100) tidak ditemukan.');
            }
            $this->accountService->ensurePostable($account->id, $organizationId);
            $this->assertValidCounterpartAccount($account, $controlAccount);

            return [$account, null];
        }

        // SOURCE_REALLOCATION
        if (! $sourceAccountId) {
            throw new InvalidArgumentException("Alokasi dengan source_type 'reallocation' wajib menyertakan source_account_id.");
        }
        $account = $this->fundService->validateControlAccount($sourceAccountId, $organizationId);
        $this->assertValidCounterpartAccount($account, $controlAccount);

        return [$account, null];
    }

    private function loadAndValidateAccount(int $accountId, int $organizationId): Account
    {
        $account = Account::withoutGlobalScopes()->find($accountId);
        if (! $account || (int) $account->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Akun sumber #{$accountId} tidak ditemukan atau lintas organisasi.");
        }

        return $account;
    }

    private function assertValidCounterpartAccount(Account $sourceAccount, Account $controlAccount): void
    {
        if ((int) $sourceAccount->id === (int) $controlAccount->id) {
            throw new InvalidFundControlAccountException(
                $sourceAccount->code,
                'Akun sumber debit tidak boleh sama dengan akun pengendali kredit Fund.'
            );
        }

        if (in_array($sourceAccount->code, Fund::RESERVED_NON_FUND_ACCOUNT_CODES, true)) {
            throw new InvalidFundControlAccountException(
                $sourceAccount->code,
                "Akun '{$sourceAccount->code}' terisolasi untuk domain lain dan tidak dapat digunakan sebagai akun sumber alokasi."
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
