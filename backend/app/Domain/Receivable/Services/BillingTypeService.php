<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Exceptions\InactiveAccountException;
use App\Domain\Accounting\Exceptions\NonPostableAccountException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\DTOs\BillingTypeDTO;
use App\Domain\Receivable\Exceptions\DuplicateBillingTypeCodeException;
use App\Domain\Receivable\Exceptions\InvalidBillingTypeAccountException;
use App\Domain\Receivable\Models\BillingType;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class BillingTypeService
{
    /**
     * Creates a new BillingType master within the organization.
     *
     * @throws DuplicateBillingTypeCodeException
     * @throws InvalidBillingTypeAccountException
     * @throws CrossTenantViolationException
     * @throws InactiveAccountException
     * @throws NonPostableAccountException
     */
    public function create(BillingTypeDTO $dto, User $actor): BillingType
    {
        return DB::transaction(function () use ($dto, $actor) {
            $orgId = $dto->organizationId;

            if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                throw new CrossTenantViolationException(
                    "Operasi billing type untuk organisasi #{$orgId} ditolak. Tenant aktif: #".TenantContext::getTenantId()
                );
            }

            // 1. Check duplicate code
            $existing = BillingType::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('code', $dto->code)
                ->first();

            if ($existing) {
                throw new DuplicateBillingTypeCodeException($dto->code, $orgId);
            }

            // 2. Validate Accounts & optional Program
            $this->validateTargetAccount($dto->targetAccountId, $orgId);
            $this->validateReceivableAccount($dto->receivableAccountId, $orgId);
            if ($dto->defaultProgramId !== null) {
                $this->validateProgram($dto->defaultProgramId, $orgId);
            }

            // 3. Create record
            $billingType = BillingType::create([
                'organization_id' => $orgId,
                'code' => $dto->code,
                'name' => $dto->name,
                'category' => $dto->category,
                'billing_cycle' => $dto->billingCycle,
                'target_account_id' => $dto->targetAccountId,
                'receivable_account_id' => $dto->receivableAccountId,
                'default_program_id' => $dto->defaultProgramId,
                'revenue_recognition_mode' => $dto->revenueRecognitionMode,
                'description' => $dto->description,
                'is_active' => $dto->isActive,
                'created_by' => $actor->id,
            ]);

            // 4. Audit Log
            AuditService::log(
                action: 'BILLING_TYPE_CREATED',
                modelType: BillingType::class,
                modelId: $billingType->id,
                newValues: $billingType->toArray(),
                notes: "Jenis tagihan {$billingType->code} ({$billingType->name}) berhasil dibuat oleh User #{$actor->id}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $billingType->fresh(['targetAccount', 'receivableAccount', 'defaultProgram', 'creator']);
        });
    }

    /**
     * Updates an existing BillingType.
     */
    public function update(BillingType $billingType, array $data, User $actor): BillingType
    {
        return DB::transaction(function () use ($billingType, $data, $actor) {
            $orgId = (int) $billingType->organization_id;

            if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                throw new CrossTenantViolationException(
                    "Operasi update billing type #{$billingType->id} ditolak karena pelanggaran batas tenant."
                );
            }

            $before = $billingType->toArray();

            // Check code uniqueness if changing
            if (! empty($data['code']) && strtoupper(trim($data['code'])) !== $billingType->code) {
                $newCode = strtoupper(trim($data['code']));
                $existing = BillingType::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('code', $newCode)
                    ->where('id', '!=', $billingType->id)
                    ->first();

                if ($existing) {
                    throw new DuplicateBillingTypeCodeException($newCode, $orgId);
                }
                $billingType->code = $newCode;
            }

            if (isset($data['name'])) {
                $billingType->name = trim($data['name']);
            }

            if (isset($data['category'])) {
                $billingType->category = $data['category'];
            }

            if (isset($data['billing_cycle'])) {
                $billingType->billing_cycle = $data['billing_cycle'];
            }

            if (! empty($data['target_account_id']) && (int) $data['target_account_id'] !== (int) $billingType->target_account_id) {
                $this->validateTargetAccount((int) $data['target_account_id'], $orgId);
                $billingType->target_account_id = (int) $data['target_account_id'];
            }

            if (! empty($data['receivable_account_id']) && (int) $data['receivable_account_id'] !== (int) $billingType->receivable_account_id) {
                $this->validateReceivableAccount((int) $data['receivable_account_id'], $orgId);
                $billingType->receivable_account_id = (int) $data['receivable_account_id'];
            }

            if (array_key_exists('default_program_id', $data)) {
                $billingType->default_program_id = ! empty($data['default_program_id'])
                    ? $this->validateProgram((int) $data['default_program_id'], $orgId)->id
                    : null;
            }

            if (isset($data['revenue_recognition_mode'])) {
                $billingType->revenue_recognition_mode = $data['revenue_recognition_mode'];
            }

            if (array_key_exists('description', $data)) {
                $billingType->description = $data['description'];
            }

            if (isset($data['is_active'])) {
                $billingType->is_active = (bool) $data['is_active'];
            }

            $billingType->updated_by = $actor->id;
            $billingType->save();

            AuditService::log(
                action: 'BILLING_TYPE_UPDATED',
                modelType: BillingType::class,
                modelId: $billingType->id,
                oldValues: $before,
                newValues: $billingType->fresh()->toArray(),
                notes: "Jenis tagihan #{$billingType->id} diperbarui oleh User #{$actor->id}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $billingType->fresh(['targetAccount', 'receivableAccount', 'defaultProgram', 'updater']);
        });
    }

    /**
     * Toggles active state of a billing type.
     */
    public function toggleActive(BillingType $billingType, User $actor): BillingType
    {
        return DB::transaction(function () use ($billingType, $actor) {
            $before = $billingType->toArray();
            $billingType->is_active = ! $billingType->is_active;
            $billingType->updated_by = $actor->id;
            $billingType->save();

            AuditService::log(
                action: $billingType->is_active ? 'BILLING_TYPE_ACTIVATED' : 'BILLING_TYPE_DEACTIVATED',
                modelType: BillingType::class,
                modelId: $billingType->id,
                oldValues: $before,
                newValues: $billingType->fresh()->toArray(),
                notes: "Status jenis tagihan {$billingType->code} diubah menjadi ".($billingType->is_active ? 'AKTIF' : 'NONAKTIF'),
                userId: $actor->id,
                organizationId: $billingType->organization_id
            );

            return $billingType->fresh();
        });
    }

    /**
     * Resolves a billing type by code within organization.
     */
    public function resolveByCode(string $code, int $organizationId): ?BillingType
    {
        return BillingType::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', strtoupper(trim($code)))
            ->first();
    }

    /**
     * Retrieves all active billing types for an organization.
     */
    public function getActiveBillingTypes(int $organizationId): Collection
    {
        return BillingType::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();
    }

    private function validateTargetAccount(int $accountId, int $organizationId): Account
    {
        $account = Account::withoutGlobalScopes()->find($accountId);

        if (! $account) {
            throw new InvalidBillingTypeAccountException('target_account_id', "Akun kredit #{$accountId} tidak ditemukan.");
        }

        if ((int) $account->organization_id !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akun kredit #{$accountId} milik organisasi #{$account->organization_id}, bukan tenant #{$organizationId}."
            );
        }

        if (! $account->is_active) {
            throw new InactiveAccountException($account->code, "Akun target kredit '{$account->name}' berstatus tidak aktif.");
        }

        if (! $account->is_postable) {
            throw new NonPostableAccountException($account->code, $account->name);
        }

        // Must be Revenue or Liability (e.g. 4100 or 2120)
        if (! in_array($account->account_type, [Account::TYPE_REVENUE, Account::TYPE_LIABILITY], true)) {
            throw new InvalidBillingTypeAccountException(
                'target_account_id',
                "Akun kredit harus bertipe revenue atau liability, diberikan: {$account->account_type}."
            );
        }

        return $account;
    }

    private function validateReceivableAccount(int $accountId, int $organizationId): Account
    {
        $account = Account::withoutGlobalScopes()->find($accountId);

        if (! $account) {
            throw new InvalidBillingTypeAccountException('receivable_account_id', "Akun debit piutang #{$accountId} tidak ditemukan.");
        }

        if ((int) $account->organization_id !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akun debit piutang #{$accountId} milik organisasi #{$account->organization_id}, bukan tenant #{$organizationId}."
            );
        }

        if (! $account->is_active) {
            throw new InactiveAccountException($account->code, "Akun debit piutang '{$account->name}' berstatus tidak aktif.");
        }

        if (! $account->is_postable) {
            throw new NonPostableAccountException($account->code, $account->name);
        }

        // Must be Asset account (e.g. 1210 Piutang Madrasah)
        if ($account->account_type !== Account::TYPE_ASSET) {
            throw new InvalidBillingTypeAccountException(
                'receivable_account_id',
                "Akun debit piutang harus bertipe asset, diberikan: {$account->account_type}."
            );
        }

        return $account;
    }

    private function validateProgram(int $programId, int $organizationId): Program
    {
        $program = Program::withoutGlobalScopes()->find($programId);
        if (! $program) {
            throw new \InvalidArgumentException("Program #{$programId} tidak ditemukan.");
        }
        if ((int) $program->organization_id !== $organizationId) {
            throw new CrossTenantViolationException(
                "Program #{$programId} milik organisasi #{$program->organization_id}, bukan tenant #{$organizationId}."
            );
        }

        return $program;
    }
}
