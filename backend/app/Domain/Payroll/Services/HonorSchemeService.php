<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\HonorSchemeStatus;
use App\Domain\Payroll\Exceptions\ImmutablePayrollStateException;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Models\HonorComponent;
use App\Domain\Payroll\Models\HonorScheme;
use App\Domain\Payroll\Models\HonorSchemeItem;
use App\Domain\Payroll\Models\StaffHonorAssignment;
use App\Domain\Payroll\Models\StaffProfile;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class HonorSchemeService
{
    public function listSchemes(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = HonorScheme::withoutGlobalScopes()
            ->with(['items.component:id,code,name,component_type,deduction_category,calculation_mode', 'creator:id,name', 'approver:id,name'])
            ->where('organization_id', $organizationId);

        if (! empty($filters['status'])) {
            $query->where('status', HonorSchemeStatus::from((string) $filters['status'])->value);
        }

        return $query->orderByDesc('effective_from')->orderBy('code');
    }

    public function saveSchemeDraft(int $organizationId, array $data, User $maker, ?HonorScheme $existing = null): HonorScheme
    {
        return DB::transaction(function () use ($organizationId, $data, $maker, $existing) {
            $this->ensureTenantAccess($organizationId);

            if ($existing !== null) {
                if ((int) $existing->organization_id !== $organizationId) {
                    throw new CrossTenantViolationException('Skema honor lintas organisasi ditolak.');
                }
                $existing = HonorScheme::withoutGlobalScopes()->where('id', $existing->id)->lockForUpdate()->firstOrFail();
                if (! in_array($existing->status, [HonorSchemeStatus::DRAFT, HonorSchemeStatus::PENDING_APPROVAL], true)) {
                    throw new ImmutablePayrollStateException("Skema honor berstatus '{$existing->status->value}' tidak boleh diubah.");
                }
            }

            $code = strtoupper(trim((string) ($data['code'] ?? $existing?->code ?? '')));
            $name = trim((string) ($data['name'] ?? $existing?->name ?? ''));
            if ($code === '' || $name === '') {
                throw new InvalidArgumentException('Kode dan nama skema honor wajib diisi.');
            }

            $effectiveFrom = Carbon::parse((string) ($data['effective_from'] ?? $existing?->effective_from?->format('Y-m-d') ?? now()->format('Y-m-d')))->format('Y-m-d');
            $effectiveTo = ! empty($data['effective_to']) ? Carbon::parse((string) $data['effective_to'])->format('Y-m-d') : null;
            if ($effectiveTo !== null && $effectiveTo < $effectiveFrom) {
                throw new InvalidArgumentException('Tanggal berakhir skema honor harus >= tanggal berlaku.');
            }

            $dupCode = HonorScheme::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', $code)
                ->when($existing !== null, fn (Builder $q) => $q->where('id', '!=', $existing->id))
                ->exists();
            if ($dupCode) {
                throw new InvalidPayrollWorkflowException("Kode skema honor '{$code}' sudah terdaftar.");
            }

            $items = $data['items'] ?? [];
            if (! is_array($items) || empty($items)) {
                throw new InvalidArgumentException('Skema honor minimal memiliki 1 komponen honor.');
            }

            $targetStatus = ! empty($data['submit']) ? HonorSchemeStatus::PENDING_APPROVAL : HonorSchemeStatus::DRAFT;

            if ($existing === null) {
                $scheme = HonorScheme::create([
                    'organization_id' => $organizationId,
                    'code' => $code,
                    'name' => $name,
                    'description' => $data['description'] ?? null,
                    'effective_from' => $effectiveFrom,
                    'effective_to' => $effectiveTo,
                    'status' => $targetStatus,
                    'created_by' => $maker->id,
                ]);
            } else {
                $existing->update([
                    'code' => $code,
                    'name' => $name,
                    'description' => $data['description'] ?? $existing->description,
                    'effective_from' => $effectiveFrom,
                    'effective_to' => $effectiveTo,
                    'status' => $targetStatus,
                    'rejection_reason' => null,
                    'created_by' => $maker->id,
                ]);
                $scheme = $existing->fresh();
                HonorSchemeItem::withoutGlobalScopes()->where('honor_scheme_id', $scheme->id)->delete();
            }

            $seenComponentIds = [];
            foreach ($items as $item) {
                $componentId = (int) ($item['honor_component_id'] ?? 0);
                if (in_array($componentId, $seenComponentIds, true)) {
                    throw new InvalidArgumentException("Komponen honor ID #{$componentId} terduplikasi di dalam skema.");
                }
                $seenComponentIds[] = $componentId;

                $component = HonorComponent::withoutGlobalScopes()
                    ->where('id', $componentId)
                    ->first();
                if (! $component) {
                    throw new InvalidPayrollWorkflowException("Komponen honor ID #{$componentId} tidak ditemukan.");
                }
                if ((int) $component->organization_id !== $organizationId) {
                    throw new CrossTenantViolationException('Komponen honor lintas organisasi ditolak.');
                }
                if (! $component->is_active) {
                    throw new InvalidPayrollWorkflowException("Komponen honor '{$component->code}' sedang nonaktif.");
                }

                $amount = Money::of((string) ($item['amount'] ?? $component->default_amount));
                if (bccomp($amount->getAmount(), '0.00', 2) < 0) {
                    throw new InvalidArgumentException("Nominal komponen '{$component->code}' tidak boleh negatif.");
                }

                HonorSchemeItem::create([
                    'organization_id' => $organizationId,
                    'honor_scheme_id' => $scheme->id,
                    'honor_component_id' => $component->id,
                    'amount' => $amount->getAmount(),
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            AuditService::log(
                action: $existing === null ? 'HONOR_SCHEME_DRAFT_CREATED' : 'HONOR_SCHEME_DRAFT_UPDATED',
                modelType: HonorScheme::class,
                modelId: $scheme->id,
                newValues: $scheme->fresh('items')->toArray(),
                userId: $maker->id,
                organizationId: $organizationId
            );

            return $scheme->fresh(['items.component', 'creator']);
        });
    }

    public function submitScheme(HonorScheme $scheme, User $maker): HonorScheme
    {
        return DB::transaction(function () use ($scheme, $maker) {
            $locked = HonorScheme::withoutGlobalScopes()->where('id', $scheme->id)->lockForUpdate()->firstOrFail();
            $this->ensureTenantAccess((int) $locked->organization_id);

            if ($locked->status !== HonorSchemeStatus::DRAFT) {
                throw new InvalidPayrollWorkflowException("Hanya skema berstatus draft yang dapat diajukan (saat ini: '{$locked->status->value}').");
            }
            if (! $locked->items()->exists()) {
                throw new InvalidPayrollWorkflowException('Skema honor tanpa item komponen tidak dapat diajukan.');
            }

            $locked->update([
                'status' => HonorSchemeStatus::PENDING_APPROVAL,
                'created_by' => $maker->id,
            ]);

            return $locked->fresh(['items.component', 'creator']);
        });
    }

    public function approveScheme(HonorScheme $scheme, User $checker): HonorScheme
    {
        return DB::transaction(function () use ($scheme, $checker) {
            $locked = HonorScheme::withoutGlobalScopes()->where('id', $scheme->id)->lockForUpdate()->firstOrFail();
            $orgId = (int) $locked->organization_id;
            $this->ensureTenantAccess($orgId);

            if ((int) $checker->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Checker lintas organisasi ditolak.');
            }

            // Strict DEC-002 (no SUPER_ADMIN bypass)
            if ((int) $locked->created_by === (int) $checker->id) {
                throw new PayrollSelfApprovalException('Pembuat skema honor tidak boleh menyetujui skemanya sendiri (Maker-Checker DEC-002).');
            }

            if (! in_array($locked->status, [HonorSchemeStatus::DRAFT, HonorSchemeStatus::PENDING_APPROVAL], true)) {
                throw new InvalidPayrollWorkflowException("Skema honor berstatus '{$locked->status->value}' tidak dapat disetujui.");
            }

            if (! $locked->items()->exists()) {
                throw new InvalidPayrollWorkflowException('Skema honor tanpa komponen tidak dapat diaktifkan.');
            }

            $before = $locked->toArray();
            $locked->update([
                'status' => HonorSchemeStatus::ACTIVE,
                'approved_by' => $checker->id,
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);

            AuditService::log(
                action: 'HONOR_SCHEME_APPROVED',
                modelType: HonorScheme::class,
                modelId: $locked->id,
                oldValues: $before,
                newValues: $locked->fresh()->toArray(),
                userId: $checker->id,
                organizationId: $orgId
            );

            return $locked->fresh(['items.component', 'creator', 'approver']);
        });
    }

    public function rejectScheme(HonorScheme $scheme, User $checker, string $reason): HonorScheme
    {
        return DB::transaction(function () use ($scheme, $checker, $reason) {
            $locked = HonorScheme::withoutGlobalScopes()->where('id', $scheme->id)->lockForUpdate()->firstOrFail();
            $orgId = (int) $locked->organization_id;
            $this->ensureTenantAccess($orgId);

            if ((int) $checker->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Checker lintas organisasi ditolak.');
            }
            if ((int) $locked->created_by === (int) $checker->id) {
                throw new PayrollSelfApprovalException('Pembuat skema tidak boleh menolak/memeriksa pengajuannya sendiri (DEC-002).');
            }
            if (! in_array($locked->status, [HonorSchemeStatus::DRAFT, HonorSchemeStatus::PENDING_APPROVAL], true)) {
                throw new InvalidPayrollWorkflowException("Skema honor berstatus '{$locked->status->value}' tidak dapat ditolak.");
            }

            $trimmedReason = trim($reason);
            if ($trimmedReason === '') {
                throw new InvalidArgumentException('Alasan penolakan skema wajib diisi.');
            }

            $locked->update([
                'status' => HonorSchemeStatus::DRAFT,
                'rejection_reason' => $trimmedReason,
            ]);

            AuditService::log(
                action: 'HONOR_SCHEME_REJECTED',
                modelType: HonorScheme::class,
                modelId: $locked->id,
                newValues: ['rejection_reason' => $trimmedReason],
                userId: $checker->id,
                organizationId: $orgId
            );

            return $locked->fresh(['items.component', 'creator']);
        });
    }

    public function createAssignmentDraft(int $organizationId, array $data, User $maker): StaffHonorAssignment
    {
        return DB::transaction(function () use ($organizationId, $data, $maker) {
            $this->ensureTenantAccess($organizationId);

            $staff = StaffProfile::withoutGlobalScopes()->where('id', (int) ($data['staff_profile_id'] ?? 0))->first();
            if (! $staff) {
                throw new InvalidPayrollWorkflowException('Profil staff tidak ditemukan.');
            }
            if ((int) $staff->organization_id !== $organizationId) {
                throw new CrossTenantViolationException('Penetapan honor untuk staff lintas organisasi ditolak.');
            }
            if (! $staff->is_active) {
                throw new InvalidPayrollWorkflowException("Staff '{$staff->full_name}' berstatus nonaktif.");
            }

            $scheme = HonorScheme::withoutGlobalScopes()->where('id', (int) ($data['honor_scheme_id'] ?? 0))->first();
            if (! $scheme) {
                throw new InvalidPayrollWorkflowException('Skema honor tidak ditemukan.');
            }
            if ((int) $scheme->organization_id !== $organizationId) {
                throw new CrossTenantViolationException('Skema honor lintas organisasi ditolak.');
            }
            if ($scheme->status !== HonorSchemeStatus::ACTIVE) {
                throw new InvalidPayrollWorkflowException("Skema honor '{$scheme->code}' harus berstatus active sebelum ditetapkan ke staff.");
            }

            $effectiveFrom = Carbon::parse((string) ($data['effective_from'] ?? now()->format('Y-m-d')))->format('Y-m-d');
            $effectiveTo = ! empty($data['effective_to']) ? Carbon::parse((string) $data['effective_to'])->format('Y-m-d') : null;
            if ($effectiveTo !== null && $effectiveTo < $effectiveFrom) {
                throw new InvalidArgumentException('Tanggal berakhir assignment honor harus >= tanggal mulai.');
            }

            $normalizedOverrides = [];
            if (! empty($data['custom_overrides']) && is_array($data['custom_overrides'])) {
                foreach ($data['custom_overrides'] as $componentIdKey => $overrideAmount) {
                    $compId = (int) $componentIdKey;
                    $comp = HonorComponent::withoutGlobalScopes()->where('id', $compId)->first();
                    if (! $comp || (int) $comp->organization_id !== $organizationId) {
                        throw new InvalidPayrollWorkflowException("Komponen override ID #{$compId} tidak valid untuk organisasi ini.");
                    }
                    $amt = Money::of((string) $overrideAmount);
                    if (bccomp($amt->getAmount(), '0.00', 2) < 0) {
                        throw new InvalidArgumentException('Nominal custom override komponen tidak boleh negatif.');
                    }
                    $normalizedOverrides[(string) $compId] = $amt->getAmount();
                }
            }

            $assignment = StaffHonorAssignment::create([
                'organization_id' => $organizationId,
                'staff_profile_id' => $staff->id,
                'honor_scheme_id' => $scheme->id,
                'effective_from' => $effectiveFrom,
                'effective_to' => $effectiveTo,
                'custom_overrides' => ! empty($normalizedOverrides) ? $normalizedOverrides : null,
                'status' => ! empty($data['submit']) ? StaffHonorAssignment::STATUS_PENDING_APPROVAL : StaffHonorAssignment::STATUS_DRAFT,
                'notes' => $data['notes'] ?? null,
                'created_by' => $maker->id,
            ]);

            AuditService::log(
                action: 'STAFF_HONOR_ASSIGNMENT_CREATED',
                modelType: StaffHonorAssignment::class,
                modelId: $assignment->id,
                newValues: $assignment->toArray(),
                userId: $maker->id,
                organizationId: $organizationId
            );

            return $assignment->fresh(['staffProfile', 'scheme.items.component']);
        });
    }

    public function approveAssignment(StaffHonorAssignment $assignment, User $checker): StaffHonorAssignment
    {
        return DB::transaction(function () use ($assignment, $checker) {
            $locked = StaffHonorAssignment::withoutGlobalScopes()->where('id', $assignment->id)->lockForUpdate()->firstOrFail();
            $orgId = (int) $locked->organization_id;
            $this->ensureTenantAccess($orgId);

            if ((int) $checker->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Checker assignment lintas organisasi ditolak.');
            }
            if ((int) $locked->created_by === (int) $checker->id) {
                throw new PayrollSelfApprovalException('Pembuat penetapan honor staff tidak boleh menyetujui pengajuannya sendiri (Maker-Checker DEC-002).');
            }
            if (! in_array($locked->status, [StaffHonorAssignment::STATUS_DRAFT, StaffHonorAssignment::STATUS_PENDING_APPROVAL], true)) {
                throw new InvalidPayrollWorkflowException("Penetapan honor berstatus '{$locked->status}' tidak dapat disetujui.");
            }

            // Supersede any existing active assignment for this staff
            $prevAssignments = StaffHonorAssignment::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('staff_profile_id', $locked->staff_profile_id)
                ->where('status', StaffHonorAssignment::STATUS_ACTIVE)
                ->where('id', '!=', $locked->id)
                ->lockForUpdate()
                ->get();

            $dayBeforeNew = $locked->effective_from->copy()->subDay()->format('Y-m-d');
            foreach ($prevAssignments as $prev) {
                $prevStart = $prev->effective_from->format('Y-m-d');
                $prev->update([
                    'status' => StaffHonorAssignment::STATUS_SUPERSEDED,
                    'effective_to' => $dayBeforeNew >= $prevStart ? $dayBeforeNew : $prevStart,
                ]);
            }

            $locked->update([
                'status' => StaffHonorAssignment::STATUS_ACTIVE,
                'approved_by' => $checker->id,
                'approved_at' => now(),
            ]);

            AuditService::log(
                action: 'STAFF_HONOR_ASSIGNMENT_APPROVED',
                modelType: StaffHonorAssignment::class,
                modelId: $locked->id,
                newValues: $locked->fresh()->toArray(),
                userId: $checker->id,
                organizationId: $orgId
            );

            return $locked->fresh(['staffProfile', 'scheme.items.component', 'approver']);
        });
    }

    public function resolveEffectiveAssignment(int $organizationId, int $staffProfileId, string $asOfDate): ?StaffHonorAssignment
    {
        return StaffHonorAssignment::withoutGlobalScopes()
            ->with(['scheme.items.component'])
            ->where('organization_id', $organizationId)
            ->where('staff_profile_id', $staffProfileId)
            ->where('status', StaffHonorAssignment::STATUS_ACTIVE)
            ->where('effective_from', '<=', $asOfDate)
            ->where(function (Builder $q) use ($asOfDate) {
                $q->whereNull('effective_to')->orWhere('effective_to', '>=', $asOfDate);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses skema honor lintas organisasi ditolak.');
        }
    }
}
