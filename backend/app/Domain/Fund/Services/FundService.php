<?php

namespace App\Domain\Fund\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\AccountService;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Fund\Exceptions\FundAccountImmutableException;
use App\Domain\Fund\Exceptions\FundHasActiveBalanceException;
use App\Domain\Fund\Exceptions\InvalidFundControlAccountException;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Exceptions\NegativeFundBalanceException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Program\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class FundService
{
    public function __construct(
        protected AccountService $accountService,
        protected FiscalPeriodService $fiscalPeriodService
    ) {}

    public function createFund(array $data, ?User $user = null): Fund
    {
        return DB::transaction(function () use ($data, $user) {
            $orgId = (int) $data['organization_id'];

            $type = $data['fund_type'] ?? Fund::TYPE_RESTRICTED;
            if (! in_array($type, Fund::ALL_TYPES, true)) {
                throw new InvalidArgumentException("Invalid fund type '{$type}'.");
            }

            $status = $data['status'] ?? Fund::STATUS_ACTIVE;
            if (! in_array($status, Fund::ALL_STATUSES, true)) {
                throw new InvalidArgumentException("Invalid fund status '{$status}'.");
            }

            if ($status !== Fund::STATUS_ACTIVE) {
                throw new InvalidFundWorkflowStateException("Fund baru harus dibuat dengan status 'active'.");
            }

            if (! empty($data['allow_deficit'])) {
                throw new InvalidArgumentException('Kebijakan defisit/talangan dana (allow_deficit=true) tidak diizinkan pada mode Strict Zero Deficit.');
            }

            $accountId = isset($data['account_id']) ? (int) $data['account_id'] : null;
            if (! $accountId) {
                throw new InvalidFundControlAccountException(
                    'NONE',
                    'Akun pengendali GL (account_id) wajib ditetapkan secara eksplisit untuk setiap Fund.'
                );
            }
            $this->validateControlAccount($accountId, $orgId);

            $programId = isset($data['program_id']) ? (int) $data['program_id'] : null;
            if ($programId !== null) {
                $this->validateProgram($programId, $orgId);
            }

            $startDate = $data['start_date'] ?? null;
            $endDate = $data['end_date'] ?? null;
            if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
                throw new InvalidArgumentException('Tanggal berakhir (end_date) tidak boleh lebih awal dari tanggal mulai (start_date).');
            }

            $budget = Money::of($data['budget_amount'] ?? '0.00');
            if ($budget->isNegative()) {
                throw new InvalidArgumentException('Nilai budget_amount tidak boleh negatif.');
            }

            $fund = Fund::create([
                'organization_id' => $orgId,
                'code' => trim((string) $data['code']),
                'name' => trim((string) $data['name']),
                'fund_type' => $type,
                'account_id' => $accountId,
                'program_id' => $programId,
                'academic_year' => isset($data['academic_year']) ? trim((string) $data['academic_year']) : null,
                'legacy_code' => isset($data['legacy_code']) ? trim((string) $data['legacy_code']) : null,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'budget_amount' => $budget->getAmount(),
                'allow_deficit' => false,
                'description' => $data['description'] ?? null,
                'status' => $status,
                'is_active' => $data['is_active'] ?? true,
            ]);

            if ($user) {
                AuditService::log(
                    action: 'FUND_CREATED',
                    modelType: Fund::class,
                    modelId: $fund->id,
                    newValues: $fund->toArray(),
                    userId: $user->id,
                    organizationId: $orgId
                );
            }

            return $fund;
        });
    }

    public function updateFund(Fund $fund, array $data, ?User $user = null): Fund
    {
        return DB::transaction(function () use ($fund, $data, $user) {
            $lockedFund = Fund::withoutGlobalScopes()
                ->where('id', $fund->id)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $lockedFund->organization_id;

            if (array_key_exists('organization_id', $data) && (int) $data['organization_id'] !== $orgId) {
                throw new CrossTenantViolationException('Cannot change organization of fund.');
            }

            if ($lockedFund->isClosed()) {
                throw new InvalidFundWorkflowStateException(
                    "Fund '{$lockedFund->code}' berstatus '{$lockedFund->status}' dan tidak dapat dimodifikasi."
                );
            }

            if (isset($data['fund_type']) && ! in_array($data['fund_type'], Fund::ALL_TYPES, true)) {
                throw new InvalidArgumentException("Invalid fund type '{$data['fund_type']}'.");
            }

            if (isset($data['status'])) {
                if (! in_array($data['status'], Fund::ALL_STATUSES, true)) {
                    throw new InvalidArgumentException("Invalid fund status '{$data['status']}'.");
                }
                if ($data['status'] === Fund::STATUS_COMPLETED) {
                    throw new InvalidFundWorkflowStateException(
                        "Penutupan Fund '{$lockedFund->code}' wajib dilakukan melalui prosedur closeFund() resmi."
                    );
                }
                if ($data['status'] === Fund::STATUS_CANCELLED && $this->hasAllocationsOrLedgerHistory($lockedFund)) {
                    $summary = $this->getSummary($lockedFund);

                    throw new FundHasActiveBalanceException(
                        fundCode: $lockedFund->code,
                        committedAmount: $summary['total_committed'],
                        availableAmount: $summary['total_available'],
                        message: "Fund '{$lockedFund->code}' tidak dapat dibatalkan karena sudah memiliki riwayat alokasi atau jurnal."
                    );
                }
            }

            if (array_key_exists('allow_deficit', $data) && ! empty($data['allow_deficit'])) {
                throw new InvalidArgumentException('Kebijakan defisit/talangan dana (allow_deficit=true) tidak diizinkan pada mode Strict Zero Deficit.');
            }

            if (array_key_exists('account_id', $data)) {
                if ($data['account_id'] === null) {
                    throw new InvalidFundControlAccountException(
                        'NONE',
                        'Akun pengendali GL (account_id) tidak boleh dikosongkan.'
                    );
                }

                $newAccountId = (int) $data['account_id'];
                if ($newAccountId !== (int) $lockedFund->account_id) {
                    if ($this->hasAllocationsOrLedgerHistory($lockedFund)) {
                        throw new FundAccountImmutableException($lockedFund->code);
                    }
                    $this->validateControlAccount($newAccountId, $orgId);
                }
            }

            if (array_key_exists('program_id', $data) && $data['program_id'] !== null) {
                $this->validateProgram((int) $data['program_id'], $orgId);
            }

            $effectiveStart = array_key_exists('start_date', $data)
                ? $data['start_date']
                : $lockedFund->start_date?->format('Y-m-d');
            $effectiveEnd = array_key_exists('end_date', $data)
                ? $data['end_date']
                : $lockedFund->end_date?->format('Y-m-d');
            if ($effectiveStart !== null && $effectiveEnd !== null && $effectiveEnd < $effectiveStart) {
                throw new InvalidArgumentException('Tanggal berakhir (end_date) tidak boleh lebih awal dari tanggal mulai (start_date).');
            }

            if (isset($data['budget_amount'])) {
                $budget = Money::of($data['budget_amount']);
                if ($budget->isNegative()) {
                    throw new InvalidArgumentException('Nilai budget_amount tidak boleh negatif.');
                }
                $data['budget_amount'] = $budget->getAmount();
            }

            unset($data['closed_at'], $data['closed_by']);

            $before = $lockedFund->toArray();
            $lockedFund->update($data);

            if ($user) {
                AuditService::log(
                    action: 'FUND_UPDATED',
                    modelType: Fund::class,
                    modelId: $lockedFund->id,
                    oldValues: $before,
                    newValues: $lockedFund->fresh()->toArray(),
                    userId: $user->id,
                    organizationId: $orgId
                );
            }

            return $lockedFund->fresh();
        });
    }

    public function deleteFund(Fund $fund, ?User $user = null): void
    {
        DB::transaction(function () use ($fund, $user) {
            $lockedFund = Fund::withoutGlobalScopes()
                ->where('id', $fund->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->hasAllocationsOrLedgerHistory($lockedFund)) {
                $summary = $this->getSummary($lockedFund);

                throw new FundHasActiveBalanceException(
                    fundCode: $lockedFund->code,
                    committedAmount: $summary['total_committed'],
                    availableAmount: $summary['total_available'],
                    message: "Fund '{$lockedFund->code}' tidak dapat dihapus karena sudah memiliki alokasi dana atau riwayat jurnal."
                );
            }

            $orgId = (int) $lockedFund->organization_id;
            $before = $lockedFund->toArray();

            $lockedFund->delete();

            if ($user) {
                AuditService::log(
                    action: 'FUND_DELETED',
                    modelType: Fund::class,
                    modelId: $lockedFund->id,
                    oldValues: $before,
                    userId: $user->id,
                    organizationId: $orgId
                );
            }
        });
    }

    public function closeFund(Fund $fund, User $user, ?string $reason = null): Fund
    {
        return DB::transaction(function () use ($fund, $user, $reason) {
            $lockedFund = Fund::withoutGlobalScopes()
                ->where('id', $fund->id)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $lockedFund->organization_id;

            if ($lockedFund->status !== Fund::STATUS_ACTIVE) {
                throw new InvalidFundWorkflowStateException(
                    "Hanya Fund berstatus 'active' yang dapat ditutup. Status saat ini: '{$lockedFund->status}'."
                );
            }

            $allocations = FundAllocation::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('fund_id', $lockedFund->id)
                ->whereIn('status', [FundAllocation::STATUS_ACTIVE, FundAllocation::STATUS_COMPLETED])
                ->lockForUpdate()
                ->get();

            $totalAllocated = Money::zero();
            $totalCommitted = Money::zero();
            $totalDisbursed = Money::zero();
            $totalReturned = Money::zero();

            foreach ($allocations as $alloc) {
                $totalAllocated = $totalAllocated->add(Money::of($alloc->allocated_amount ?? '0.00'));
                $totalCommitted = $totalCommitted->add(Money::of($alloc->committed_amount ?? '0.00'));
                $totalDisbursed = $totalDisbursed->add(Money::of($alloc->disbursed_amount ?? '0.00'));
                $totalReturned = $totalReturned->add(Money::of($alloc->returned_amount ?? '0.00'));
            }

            $totalAvailable = $totalAllocated
                ->subtract($totalCommitted)
                ->subtract($totalDisbursed)
                ->add($totalReturned);

            if ($totalCommitted->isPositive() || $totalAvailable->isPositive()) {
                throw new FundHasActiveBalanceException(
                    fundCode: $lockedFund->code,
                    committedAmount: $totalCommitted->getAmount(),
                    availableAmount: $totalAvailable->getAmount(),
                    message: "Fund '{$lockedFund->code}' tidak dapat ditutup karena masih memiliki komitmen aktif ({$totalCommitted->getAmount()}) atau saldo tersedia ({$totalAvailable->getAmount()})."
                );
            }

            $before = $lockedFund->toArray();

            foreach ($allocations as $alloc) {
                if ($alloc->status === FundAllocation::STATUS_ACTIVE) {
                    $alloc->status = FundAllocation::STATUS_COMPLETED;
                    $alloc->save();
                }
            }

            $lockedFund->status = Fund::STATUS_COMPLETED;
            $lockedFund->is_active = false;
            $lockedFund->closed_at = now();
            $lockedFund->closed_by = $user->id;
            $lockedFund->save();

            AuditService::log(
                action: 'FUND_CLOSED',
                modelType: Fund::class,
                modelId: $lockedFund->id,
                oldValues: $before,
                newValues: array_merge($lockedFund->fresh()->toArray(), ['close_reason' => $reason]),
                notes: $reason ?: "Fund {$lockedFund->code} ditutup resmi oleh User #{$user->id}.",
                userId: $user->id,
                organizationId: $orgId
            );

            return $lockedFund->fresh();
        });
    }

    public function createAllocation(array $data, ?User $user = null): FundAllocation
    {
        return DB::transaction(function () use ($data, $user) {
            $orgId = (int) $data['organization_id'];

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $data['fund_id'])
                ->lockForUpdate()
                ->first();

            if (! $fund || (int) $fund->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Fund not found or belongs to a different organization.');
            }

            if (! $fund->isActive()) {
                throw new InvalidFundWorkflowStateException(
                    "Tidak dapat membuat alokasi untuk Fund '{$fund->code}' yang tidak aktif atau sudah ditutup."
                );
            }

            $effectiveDate = $data['effective_date'] ?? null;
            if (! $effectiveDate && isset($data['fiscal_period_id'])) {
                $fp = FiscalPeriod::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('id', $data['fiscal_period_id'])
                    ->first();
                if (! $fp) {
                    throw new CrossTenantViolationException('Fiscal period not found or belongs to a different organization.');
                }
                $effectiveDate = $fp->start_date->format('Y-m-d');
            }
            if (! $effectiveDate) {
                $effectiveDate = now()->format('Y-m-d');
            }

            $period = $this->fiscalPeriodService->ensureDateInOpenPeriod(
                $effectiveDate,
                $orgId,
                lockForUpdate: true
            );

            $allocated = Money::of($data['allocated_amount']);
            if (! $allocated->isPositive()) {
                throw new InvalidArgumentException('Allocated amount must be greater than zero.');
            }

            $allocation = FundAllocation::create([
                'organization_id' => $orgId,
                'fund_id' => $fund->id,
                'fiscal_period_id' => $data['fiscal_period_id'] ?? $period->id,
                'description' => $data['description'] ?? null,
                'allocated_amount' => $allocated->getAmount(),
                'committed_amount' => '0.00',
                'disbursed_amount' => '0.00',
                'returned_amount' => '0.00',
                'status' => $data['status'] ?? FundAllocation::STATUS_ACTIVE,
            ]);

            if ($user) {
                AuditService::log(
                    action: 'FUND_ALLOCATION_CREATED',
                    modelType: FundAllocation::class,
                    modelId: $allocation->id,
                    newValues: $allocation->toArray(),
                    userId: $user->id,
                    organizationId: $orgId
                );
            }

            return $allocation;
        });
    }

    public function commit(FundAllocation $allocation, float|string $amount, ?User $user = null): FundAllocation
    {
        return DB::transaction(function () use ($allocation, $amount, $user) {
            $lockedAlloc = FundAllocation::withoutGlobalScopes()
                ->where('id', $allocation->id)
                ->lockForUpdate()
                ->firstOrFail();

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $lockedAlloc->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $fund->isActive() || $lockedAlloc->status !== FundAllocation::STATUS_ACTIVE) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi dana #{$lockedAlloc->id} pada Fund '{$fund->code}' tidak dalam status aktif."
                );
            }

            $amt = Money::of($amount);
            if (! $amt->isPositive()) {
                throw new InvalidArgumentException('Commit amount must be greater than zero.');
            }

            $available = Money::of($lockedAlloc->available_amount);
            if ($amt->isGreaterThan($available)) {
                throw new NegativeFundBalanceException(
                    fundCode: $fund->code,
                    attemptedAmount: $amt->getAmount(),
                    availableAmount: $available->getAmount()
                );
            }

            $before = $lockedAlloc->toArray();
            $newCommitted = Money::of($lockedAlloc->committed_amount)->add($amt);
            $lockedAlloc->committed_amount = $newCommitted->getAmount();
            $lockedAlloc->save();

            if ($user) {
                AuditService::log(
                    action: 'FUND_COMMITTED',
                    modelType: FundAllocation::class,
                    modelId: $lockedAlloc->id,
                    oldValues: $before,
                    newValues: $lockedAlloc->fresh()->toArray(),
                    userId: $user->id,
                    organizationId: $lockedAlloc->organization_id
                );
            }

            return $lockedAlloc->fresh();
        });
    }

    public function disburse(
        FundAllocation $allocation,
        float|string $amount,
        bool $fromCommitted = false,
        ?User $user = null
    ): FundAllocation {
        return DB::transaction(function () use ($allocation, $amount, $fromCommitted, $user) {
            $lockedAlloc = FundAllocation::withoutGlobalScopes()
                ->where('id', $allocation->id)
                ->lockForUpdate()
                ->firstOrFail();

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $lockedAlloc->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $fund->isActive() || $lockedAlloc->status !== FundAllocation::STATUS_ACTIVE) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi dana #{$lockedAlloc->id} pada Fund '{$fund->code}' tidak dalam status aktif."
                );
            }

            $amt = Money::of($amount);
            if (! $amt->isPositive()) {
                throw new InvalidArgumentException('Disburse amount must be greater than zero.');
            }

            $before = $lockedAlloc->toArray();

            if ($fromCommitted) {
                $committed = Money::of($lockedAlloc->committed_amount);
                if ($amt->isGreaterThan($committed)) {
                    throw new NegativeFundBalanceException(
                        fundCode: $fund->code,
                        attemptedAmount: $amt->getAmount(),
                        availableAmount: $committed->getAmount(),
                        message: "Cannot disburse {$amt->getAmount()} from committed balance. Committed is only {$committed->getAmount()}."
                    );
                }
                $newCommitted = $committed->subtract($amt);
                $lockedAlloc->committed_amount = $newCommitted->getAmount();
            } else {
                $available = Money::of($lockedAlloc->available_amount);
                if ($amt->isGreaterThan($available)) {
                    throw new NegativeFundBalanceException(
                        fundCode: $fund->code,
                        attemptedAmount: $amt->getAmount(),
                        availableAmount: $available->getAmount()
                    );
                }
            }

            $newDisbursed = Money::of($lockedAlloc->disbursed_amount)->add($amt);
            $lockedAlloc->disbursed_amount = $newDisbursed->getAmount();
            $lockedAlloc->save();

            if ($user) {
                AuditService::log(
                    action: 'FUND_DISBURSED',
                    modelType: FundAllocation::class,
                    modelId: $lockedAlloc->id,
                    oldValues: $before,
                    newValues: $lockedAlloc->fresh()->toArray(),
                    userId: $user->id,
                    organizationId: $lockedAlloc->organization_id
                );
            }

            return $lockedAlloc->fresh();
        });
    }

    public function returnFunds(FundAllocation $allocation, float|string $amount, ?User $user = null): FundAllocation
    {
        return DB::transaction(function () use ($allocation, $amount, $user) {
            $lockedAlloc = FundAllocation::withoutGlobalScopes()
                ->where('id', $allocation->id)
                ->lockForUpdate()
                ->firstOrFail();

            $fund = Fund::withoutGlobalScopes()
                ->where('id', $lockedAlloc->fund_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $fund->isActive() || $lockedAlloc->status !== FundAllocation::STATUS_ACTIVE) {
                throw new InvalidFundWorkflowStateException(
                    "Alokasi dana #{$lockedAlloc->id} pada Fund '{$fund->code}' tidak dalam status aktif."
                );
            }

            $amt = Money::of($amount);
            if (! $amt->isPositive()) {
                throw new InvalidArgumentException('Return amount must be greater than zero.');
            }

            $disbursed = Money::of($lockedAlloc->disbursed_amount ?? '0.00');
            $alreadyReturned = Money::of($lockedAlloc->returned_amount ?? '0.00');
            $newReturned = $alreadyReturned->add($amt);

            if ($newReturned->isGreaterThan($disbursed)) {
                throw new InvalidArgumentException(
                    "Pengembalian dana ({$amt->getAmount()}) melebihi total dana yang pernah dicairkan (disbursed: {$disbursed->getAmount()}, returned: {$alreadyReturned->getAmount()})."
                );
            }

            $before = $lockedAlloc->toArray();
            $lockedAlloc->returned_amount = $newReturned->getAmount();
            $lockedAlloc->save();

            if ($user) {
                AuditService::log(
                    action: 'FUND_RETURNED',
                    modelType: FundAllocation::class,
                    modelId: $lockedAlloc->id,
                    oldValues: $before,
                    newValues: $lockedAlloc->fresh()->toArray(),
                    userId: $user->id,
                    organizationId: $lockedAlloc->organization_id
                );
            }

            return $lockedAlloc->fresh();
        });
    }

    public function getSummary(Fund $fund): array
    {
        $allocations = FundAllocation::withoutGlobalScopes()
            ->where('organization_id', $fund->organization_id)
            ->where('fund_id', $fund->id)
            ->whereIn('status', [FundAllocation::STATUS_ACTIVE, FundAllocation::STATUS_COMPLETED])
            ->get();

        $totalAllocated = Money::zero();
        $totalCommitted = Money::zero();
        $totalDisbursed = Money::zero();
        $totalReturned = Money::zero();

        foreach ($allocations as $alloc) {
            $totalAllocated = $totalAllocated->add(Money::of($alloc->allocated_amount ?? '0.00'));
            $totalCommitted = $totalCommitted->add(Money::of($alloc->committed_amount ?? '0.00'));
            $totalDisbursed = $totalDisbursed->add(Money::of($alloc->disbursed_amount ?? '0.00'));
            $totalReturned = $totalReturned->add(Money::of($alloc->returned_amount ?? '0.00'));
        }

        $totalNetRealized = $totalDisbursed->subtract($totalReturned);
        $totalGlBalance = $totalAllocated->subtract($totalNetRealized);
        $totalAvailable = $totalGlBalance->subtract($totalCommitted);

        return [
            'fund_id' => $fund->id,
            'code' => $fund->code,
            'name' => $fund->name,
            'budget_amount' => Money::of($fund->budget_amount ?? '0.00')->getAmount(),
            'total_allocated' => $totalAllocated->getAmount(),
            'total_committed' => $totalCommitted->getAmount(),
            'total_disbursed' => $totalDisbursed->getAmount(),
            'total_returned' => $totalReturned->getAmount(),
            'total_net_realized' => $totalNetRealized->getAmount(),
            'total_gl_balance' => $totalGlBalance->getAmount(),
            'total_available' => $totalAvailable->getAmount(),
        ];
    }

    /**
     * Validates that a GL control account is tenant-scoped, postable leaf,
     * liability/credit (Safe Default AD-F01), and NOT reserved for other domains (2200, 1210).
     */
    public function validateControlAccount(int $accountId, int $organizationId): Account
    {
        $account = Account::withoutGlobalScopes()->find($accountId);

        if (! $account || (int) $account->organization_id !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akun #{$accountId} tidak ditemukan atau bukan milik organisasi #{$organizationId}."
            );
        }

        $this->accountService->ensurePostable($accountId, $organizationId);

        if (in_array($account->code, Fund::RESERVED_NON_FUND_ACCOUNT_CODES, true)) {
            throw new InvalidFundControlAccountException(
                $account->code,
                "Akun '{$account->code} - {$account->name}' terisolasi untuk domain lain (Unapplied Cash / Piutang) dan dilarang digunakan sebagai akun pengendali Fund."
            );
        }

        if ($account->account_type !== Account::TYPE_LIABILITY || $account->normal_balance !== Account::BALANCE_CREDIT) {
            throw new InvalidFundControlAccountException(
                $account->code,
                "Akun pengendali Fund harus bertipe 'liability' dengan saldo normal 'credit'. Akun '{$account->code}' bertipe '{$account->account_type}' ({$account->normal_balance})."
            );
        }

        return $account;
    }

    protected function validateProgram(int $programId, int $organizationId): Program
    {
        $program = Program::withoutGlobalScopes()->find($programId);

        if (! $program || (int) $program->organization_id !== $organizationId) {
            throw new CrossTenantViolationException(
                "Program #{$programId} tidak ditemukan atau bukan milik organisasi #{$organizationId}."
            );
        }

        if (! $program->is_active) {
            throw new InvalidArgumentException("Program '{$program->code}' berstatus tidak aktif.");
        }

        return $program;
    }

    protected function hasAllocationsOrLedgerHistory(Fund $fund): bool
    {
        $hasAllocations = FundAllocation::withoutGlobalScopes()
            ->where('organization_id', $fund->organization_id)
            ->where('fund_id', $fund->id)
            ->exists();

        if ($hasAllocations) {
            return true;
        }

        if (DB::table('fund_ledger_entries')
            ->where('organization_id', $fund->organization_id)
            ->where('fund_id', $fund->id)
            ->exists()) {
            return true;
        }

        return DB::table('journal_lines')
            ->where('organization_id', $fund->organization_id)
            ->where('fund_id', $fund->id)
            ->exists();
    }
}
