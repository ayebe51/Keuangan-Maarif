<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\DeductionCategory;
use App\Domain\Payroll\Enums\HonorCalculationMode;
use App\Domain\Payroll\Enums\HonorComponentType;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Models\HonorComponent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class HonorComponentService
{
    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = HonorComponent::withoutGlobalScopes()
            ->with(['expenseAccount:id,code,name,account_type'])
            ->where('organization_id', $organizationId);

        if (! empty($filters['component_type'])) {
            $query->where('component_type', HonorComponentType::from((string) $filters['component_type'])->value);
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        return $query->orderBy('sort_order')->orderBy('code');
    }

    public function upsert(int $organizationId, array $data, User $actor, ?HonorComponent $existing = null): HonorComponent
    {
        return DB::transaction(function () use ($organizationId, $data, $actor, $existing) {
            $this->ensureTenantAccess($organizationId);

            if ($existing !== null && (int) $existing->organization_id !== $organizationId) {
                throw new CrossTenantViolationException('Komponen honor lintas organisasi ditolak.');
            }

            $code = strtoupper(trim((string) ($data['code'] ?? $existing?->code ?? '')));
            $name = trim((string) ($data['name'] ?? $existing?->name ?? ''));
            if ($code === '' || $name === '') {
                throw new InvalidArgumentException('Kode dan nama komponen honor wajib diisi.');
            }

            if (str_contains(strtoupper($code.' '.$name), 'RINCIAN MAKMUR')) {
                throw new InvalidPayrollWorkflowException('Entitas RINCIAN MAKMUR dikecualikan secara permanen (R14/L3).');
            }

            $type = HonorComponentType::from((string) ($data['component_type'] ?? $existing?->component_type?->value));
            $mode = HonorCalculationMode::from((string) ($data['calculation_mode'] ?? $existing?->calculation_mode?->value));

            $deductionCatRaw = array_key_exists('deduction_category', $data)
                ? $data['deduction_category']
                : $existing?->deduction_category?->value;
            $deductionCat = $deductionCatRaw ? DeductionCategory::from((string) $deductionCatRaw) : null;

            if ($type === HonorComponentType::DEDUCTION && $deductionCat === null) {
                $deductionCat = DeductionCategory::OTHER_DEDUCTION;
            }
            if ($type === HonorComponentType::EARNING) {
                $deductionCat = null;
            }

            $defaultAmount = Money::of((string) ($data['default_amount'] ?? $existing?->default_amount ?? '0.00'));
            if (bccomp($defaultAmount->getAmount(), '0.00', 2) < 0) {
                throw new InvalidArgumentException('Nominal default komponen honor tidak boleh negatif.');
            }

            $accountId = (int) ($data['expense_account_id'] ?? $existing?->expense_account_id ?? 0);
            $account = $this->validateComponentAccount($organizationId, $accountId, $type, $deductionCat);

            $dupCode = HonorComponent::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', $code)
                ->when($existing !== null, fn (Builder $q) => $q->where('id', '!=', $existing->id))
                ->exists();

            if ($dupCode) {
                throw new InvalidPayrollWorkflowException("Kode komponen honor '{$code}' sudah terdaftar.");
            }

            $payload = [
                'organization_id' => $organizationId,
                'code' => $code,
                'name' => $name,
                'component_type' => $type,
                'deduction_category' => $deductionCat,
                'calculation_mode' => $mode,
                'default_amount' => $defaultAmount->getAmount(),
                'expense_account_id' => $account->id,
                'is_taxable' => array_key_exists('is_taxable', $data) ? (bool) $data['is_taxable'] : ($existing?->is_taxable ?? false),
                'sort_order' => (int) ($data['sort_order'] ?? $existing?->sort_order ?? 100),
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : ($existing?->is_active ?? true),
                'updated_by' => $actor->id,
            ];

            if ($existing === null) {
                $payload['created_by'] = $actor->id;
                $component = HonorComponent::create($payload);
                AuditService::log(
                    action: 'HONOR_COMPONENT_CREATED',
                    modelType: HonorComponent::class,
                    modelId: $component->id,
                    oldValues: null,
                    newValues: $component->toArray(),
                    userId: $actor->id,
                    organizationId: $organizationId
                );
            } else {
                $before = $existing->toArray();
                $existing->update($payload);
                $component = $existing->fresh();
                AuditService::log(
                    action: 'HONOR_COMPONENT_UPDATED',
                    modelType: HonorComponent::class,
                    modelId: $component->id,
                    oldValues: $before,
                    newValues: $component->toArray(),
                    userId: $actor->id,
                    organizationId: $organizationId
                );
            }

            return $component->fresh(['expenseAccount']);
        });
    }

    private function validateComponentAccount(
        int $organizationId,
        int $accountId,
        HonorComponentType $type,
        ?DeductionCategory $deductionCategory
    ): Account {
        if ($accountId <= 0) {
            $defaultCode = ($type === HonorComponentType::DEDUCTION
                && in_array($deductionCategory, [DeductionCategory::TAX_WITHHOLDING, DeductionCategory::THIRD_PARTY_WITHHOLDING], true))
                ? '2310'
                : '5110';

            $account = Account::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', $defaultCode)
                ->first();
        } else {
            $account = Account::withoutGlobalScopes()->where('id', $accountId)->first();
        }

        if (! $account) {
            throw new InvalidPayrollWorkflowException('Akun COA untuk komponen honor tidak ditemukan.');
        }

        if ((int) $account->organization_id !== $organizationId) {
            throw new CrossTenantViolationException('Akun COA komponen honor lintas organisasi ditolak.');
        }

        if (! $account->is_active || ! $account->is_postable) {
            throw new InvalidPayrollWorkflowException("Akun COA '{$account->code}' tidak aktif atau bukan akun postable.");
        }

        // Strict isolation of control accounts (1210, 21xx, 2200, 2300)
        if (in_array($account->code, ['1210', '2200', '2300'], true) || str_starts_with($account->code, '21')) {
            throw new InvalidPayrollWorkflowException(
                "Akun kontrol '{$account->code} - {$account->name}' terisolasi dan tidak boleh dipilih sebagai akun komponen honor."
            );
        }

        $isWithholding = $type === HonorComponentType::DEDUCTION
            && in_array($deductionCategory, [DeductionCategory::TAX_WITHHOLDING, DeductionCategory::THIRD_PARTY_WITHHOLDING], true);

        if ($isWithholding && $account->account_type !== Account::TYPE_LIABILITY) {
            throw new InvalidPayrollWorkflowException("Komponen potongan titipan/pajak wajib mengarah ke akun kewajiban (misal 2310), bukan {$account->account_type}.");
        }

        if (! $isWithholding && $account->account_type !== Account::TYPE_EXPENSE) {
            throw new InvalidPayrollWorkflowException("Komponen honor/penalti kehadiran wajib mengarah ke akun beban (misal 5110), bukan {$account->account_type}.");
        }

        return $account;
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses komponen honor lintas organisasi ditolak.');
        }
    }
}
