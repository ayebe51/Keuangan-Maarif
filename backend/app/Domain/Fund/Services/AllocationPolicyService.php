<?php

declare(strict_types=1);

namespace App\Domain\Fund\Services;

use App\Domain\Accounting\Services\AccountService;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Fund\Enums\AllocationModel;
use App\Domain\Fund\Exceptions\FundSelfApprovalException;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Models\AllocationPolicy;
use App\Domain\Fund\Models\AllocationPolicyRule;
use App\Domain\Fund\Models\Fund;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Governance & Period-Versioned Resolver for Variable Allocation Policies (P20.6).
 *
 * Prevents historical policy mixing across academic years / effective dates
 * and enforces Maker != Checker (DEC-002) before a policy can calculate entitlements.
 */
class AllocationPolicyService
{
    public function __construct(
        protected AccountService $accountService
    ) {}

    public function createDraft(array $data, User $maker): AllocationPolicy
    {
        return DB::transaction(function () use ($data, $maker) {
            $orgId = (int) $data['organization_id'];
            $this->assertTenantAndActiveActor($maker, $orgId);

            $model = (string) $data['allocation_model'];
            if (! in_array($model, AllocationModel::values(), true)) {
                throw new InvalidArgumentException("Model alokasi '{$model}' tidak valid.");
            }

            $policyCode = trim((string) $data['policy_code']);
            if ($policyCode === '') {
                throw new InvalidArgumentException('Kode kebijakan (policy_code) wajib diisi.');
            }

            $existsCode = AllocationPolicy::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('policy_code', $policyCode)
                ->exists();

            if ($existsCode) {
                throw new InvalidFundWorkflowStateException("Kode kebijakan '{$policyCode}' sudah digunakan pada organisasi ini.");
            }

            $effectiveFrom = (string) $data['effective_from'];
            $effectiveTo = $data['effective_to'] ?? null;
            if ($effectiveTo !== null && (string) $effectiveTo < $effectiveFrom) {
                throw new InvalidArgumentException('Tanggal effective_to tidak boleh lebih awal dari effective_from.');
            }

            $rulesData = $data['rules'] ?? [];
            if (! is_array($rulesData) || empty($rulesData)) {
                throw new InvalidArgumentException('Kebijakan alokasi wajib memiliki minimal 1 aturan penerima (rules).');
            }

            $policy = AllocationPolicy::create([
                'organization_id' => $orgId,
                'policy_code' => $policyCode,
                'name' => trim((string) $data['name']),
                'academic_year' => trim((string) $data['academic_year']),
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
                'source_type' => strtoupper(trim((string) $data['source_type'])),
                'allocation_model' => $model,
                'calculation_basis' => strtoupper(trim((string) ($data['calculation_basis'] ?? 'UNIT_QUANTITY'))),
                'requires_full_settlement' => (bool) ($data['requires_full_settlement'] ?? true),
                'allow_supplier_advance' => (bool) ($data['allow_supplier_advance'] ?? true),
                'status' => AllocationPolicy::STATUS_DRAFT,
                'notes' => $data['notes'] ?? null,
                'created_by' => $maker->id,
            ]);

            foreach ($rulesData as $idx => $rule) {
                $rateMode = (string) ($rule['rate_mode'] ?? AllocationPolicyRule::RATE_FIXED_PER_UNIT);
                if (! in_array($rateMode, [AllocationPolicyRule::RATE_FIXED_PER_UNIT, AllocationPolicyRule::RATE_PERCENTAGE], true)) {
                    throw new InvalidArgumentException("Rate mode '{$rateMode}' tidak valid.");
                }

                $rateVal = $this->normalizeRateValue($rule['rate_value'] ?? null);
                if (bccomp($rateVal, '0.0000', 4) <= 0) {
                    throw new InvalidArgumentException('Nilai tarif / persentase (rate_value) wajib lebih besar dari nol.');
                }
                if ($rateMode === AllocationPolicyRule::RATE_PERCENTAGE && bccomp($rateVal, '100.0000', 4) > 0) {
                    throw new InvalidArgumentException("Persentase alokasi ({$rateVal}%) tidak boleh melebihi 100%.");
                }

                $targetAccountId = (int) ($rule['target_account_id'] ?? 0);
                $this->accountService->ensurePostable($targetAccountId, $orgId);

                $targetFundId = ! empty($rule['target_fund_id']) ? (int) $rule['target_fund_id'] : null;
                if ($targetFundId !== null) {
                    $fund = Fund::withoutGlobalScopes()->find($targetFundId);
                    if (! $fund || (int) $fund->organization_id !== $orgId) {
                        throw new CrossTenantViolationException("Fund #{$targetFundId} tidak valid atau lintas organisasi.");
                    }
                }

                AllocationPolicyRule::create([
                    'organization_id' => $orgId,
                    'allocation_policy_id' => $policy->id,
                    'layer_level' => (int) ($rule['layer_level'] ?? 1),
                    'grade_band' => (string) ($rule['grade_band'] ?? 'ALL'),
                    'recipient_code' => strtoupper(trim((string) $rule['recipient_code'])),
                    'recipient_name' => trim((string) $rule['recipient_name']),
                    'is_supplier_advance_eligible' => (bool) ($rule['is_supplier_advance_eligible'] ?? false),
                    'rate_mode' => $rateMode,
                    'rate_value' => $rateVal,
                    'target_fund_id' => $targetFundId,
                    'target_account_id' => $targetAccountId,
                    'sort_order' => (int) ($rule['sort_order'] ?? ($idx + 1)),
                ]);
            }

            AuditService::log(
                action: 'ALLOCATION_POLICY_CREATED',
                modelType: AllocationPolicy::class,
                modelId: $policy->id,
                newValues: $policy->load('rules')->toArray(),
                userId: $maker->id,
                organizationId: $orgId
            );

            return $policy->fresh(['rules']);
        });
    }

    public function submit(int $policyId, User $maker): AllocationPolicy
    {
        return DB::transaction(function () use ($policyId, $maker) {
            $policy = AllocationPolicy::withoutGlobalScopes()->where('id', $policyId)->lockForUpdate()->firstOrFail();
            $orgId = (int) $policy->organization_id;
            $this->assertTenantAndActiveActor($maker, $orgId);

            if ($policy->status !== AllocationPolicy::STATUS_DRAFT) {
                throw new InvalidFundWorkflowStateException("Kebijakan '{$policy->policy_code}' harus berstatus draft.");
            }

            $policy->status = AllocationPolicy::STATUS_PENDING_APPROVAL;
            $policy->save();

            return $policy->fresh(['rules']);
        });
    }

    public function approve(int $policyId, User $checker): AllocationPolicy
    {
        return DB::transaction(function () use ($policyId, $checker) {
            $policy = AllocationPolicy::withoutGlobalScopes()->where('id', $policyId)->lockForUpdate()->firstOrFail();
            $orgId = (int) $policy->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            if ((int) $policy->created_by === (int) $checker->id) {
                throw new FundSelfApprovalException((int) $checker->id, $policy->policy_code);
            }

            if ($policy->status !== AllocationPolicy::STATUS_PENDING_APPROVAL) {
                throw new InvalidFundWorkflowStateException("Kebijakan '{$policy->policy_code}' harus berstatus pending_approval.");
            }

            $before = $policy->toArray();
            $policy->status = AllocationPolicy::STATUS_APPROVED;
            $policy->approved_by = $checker->id;
            $policy->approved_at = now();
            $policy->save();

            AuditService::log(
                action: 'ALLOCATION_POLICY_APPROVED',
                modelType: AllocationPolicy::class,
                modelId: $policy->id,
                oldValues: $before,
                newValues: $policy->fresh()->toArray(),
                userId: $checker->id,
                organizationId: $orgId
            );

            return $policy->fresh(['rules']);
        });
    }

    public function reject(int $policyId, User $checker, string $reason): AllocationPolicy
    {
        return DB::transaction(function () use ($policyId, $checker, $reason) {
            $cleanReason = trim($reason);
            if ($cleanReason === '') {
                throw new InvalidArgumentException('Alasan penolakan kebijakan alokasi wajib diisi.');
            }

            $policy = AllocationPolicy::withoutGlobalScopes()->where('id', $policyId)->lockForUpdate()->firstOrFail();
            $orgId = (int) $policy->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            if ((int) $policy->created_by === (int) $checker->id) {
                throw new FundSelfApprovalException((int) $checker->id, $policy->policy_code);
            }

            if ($policy->status !== AllocationPolicy::STATUS_PENDING_APPROVAL) {
                throw new InvalidFundWorkflowStateException("Kebijakan '{$policy->policy_code}' harus berstatus pending_approval untuk ditolak.");
            }

            $before = $policy->toArray();
            $policy->status = AllocationPolicy::STATUS_REJECTED;
            $policy->notes = $policy->notes
                ? "{$policy->notes}\n[Ditolak] {$cleanReason}"
                : "[Ditolak] {$cleanReason}";
            $policy->save();

            AuditService::log(
                action: 'ALLOCATION_POLICY_REJECTED',
                modelType: AllocationPolicy::class,
                modelId: $policy->id,
                oldValues: $before,
                newValues: $policy->fresh()->toArray(),
                notes: $cleanReason,
                userId: $checker->id,
                organizationId: $orgId
            );

            return $policy->fresh(['rules']);
        });
    }

    /**
     * Resolves an APPROVED policy strictly by source_type + transactionDate (never bleeds across academic years).
     */
    public function resolveEffectivePolicy(
        int $organizationId,
        string $sourceType,
        string $effectiveDate,
        ?string $academicYear = null
    ): ?AllocationPolicy {
        return AllocationPolicy::withoutGlobalScopes()
            ->with(['rules'])
            ->where('organization_id', $organizationId)
            ->where('source_type', strtoupper(trim($sourceType)))
            ->where('status', AllocationPolicy::STATUS_APPROVED)
            ->where('effective_from', '<=', $effectiveDate)
            ->where(function ($q) use ($effectiveDate) {
                $q->whereNull('effective_to')
                    ->orWhere('effective_to', '>=', $effectiveDate);
            })
            ->when($academicYear !== null, fn ($q) => $q->where('academic_year', $academicYear))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Validates and normalizes an allocation policy rate/percentage to exact 4-decimal scale
     * using pure BCMath string arithmetic (separated from 2-decimal Money currency values).
     */
    private function normalizeRateValue(mixed $rawValue): string
    {
        if (is_int($rawValue)) {
            $clean = (string) $rawValue;
        } elseif (is_string($rawValue)) {
            $clean = trim($rawValue);
        } else {
            throw new InvalidArgumentException(
                'Format nilai tarif / persentase (rate_value) wajib berupa string desimal atau integer yang sah (maksimal 4 angka di belakang koma).'
            );
        }

        if ($clean === '' || ! preg_match('/^\d+(\.\d{1,4})?$/', $clean)) {
            throw new InvalidArgumentException(
                "Format nilai tarif / persentase '{$clean}' tidak valid (gunakan angka desimal positif maksimal 4 angka di belakang koma)."
            );
        }

        return bcadd($clean, '0', 4);
    }

    private function assertTenantAndActiveActor(User $actor, int $organizationId): void
    {
        if (! $actor->is_active) {
            throw new CrossTenantViolationException("User #{$actor->id} tidak aktif.");
        }

        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Akses lintas tenant ditolak untuk organisasi #{$organizationId}.");
        }
    }
}
