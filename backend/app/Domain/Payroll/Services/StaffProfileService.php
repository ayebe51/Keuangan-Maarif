<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\EmploymentType;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Models\StaffProfile;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class StaffProfileService
{
    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = StaffProfile::withoutGlobalScopes()
            ->with([
                'counterparty:id,code,name,role,is_active',
                'user:id,name,email',
                'honorAssignments' => function ($q) {
                    $q->where('status', 'active')->with('scheme:id,code,name');
                },
            ])
            ->where('organization_id', $organizationId);

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (! empty($filters['employment_type'])) {
            $query->where('employment_type', EmploymentType::from((string) $filters['employment_type'])->value);
        }

        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function (Builder $q) use ($search) {
                $q->where('employee_code', 'LIKE', $search)
                    ->orWhere('full_name', 'LIKE', $search)
                    ->orWhere('position_title', 'LIKE', $search)
                    ->orWhere('unit_name', 'LIKE', $search);
            });
        }

        return $query->orderBy('employee_code')->orderBy('id');
    }

    public function upsert(int $organizationId, array $data, User $actor, ?StaffProfile $existing = null): StaffProfile
    {
        return DB::transaction(function () use ($organizationId, $data, $actor, $existing) {
            $this->ensureTenantAccess($organizationId);

            if ($existing !== null && (int) $existing->organization_id !== $organizationId) {
                throw new CrossTenantViolationException('Profil staff lintas organisasi ditolak.');
            }

            $employeeCode = strtoupper(trim((string) ($data['employee_code'] ?? $existing?->employee_code ?? '')));
            $fullName = trim((string) ($data['full_name'] ?? $existing?->full_name ?? ''));
            $positionTitle = trim((string) ($data['position_title'] ?? $existing?->position_title ?? ''));
            $unitName = $this->nullableTrim($data['unit_name'] ?? $existing?->unit_name);

            if ($employeeCode === '' || $fullName === '' || $positionTitle === '') {
                throw new InvalidArgumentException('Kode pegawai (NIP), nama lengkap, dan jabatan wajib diisi.');
            }

            $this->rejectExcludedR14L3([$employeeCode, $fullName, $positionTitle, $unitName]);

            $empType = EmploymentType::tryFrom((string) ($data['employment_type'] ?? $existing?->employment_type?->value ?? 'tetap'));
            if (! $empType) {
                throw new InvalidArgumentException('Status kepegawaian tidak valid.');
            }

            $workDays = (int) ($data['work_days_per_week'] ?? $existing?->work_days_per_week ?? 5);
            if (! in_array($workDays, [5, 6], true)) {
                throw new InvalidArgumentException('Hari kerja standar per minggu hanya boleh 5 atau 6 hari.');
            }

            $joinDate = Carbon::parse((string) ($data['join_date'] ?? $existing?->join_date?->format('Y-m-d') ?? now()->format('Y-m-d')))->format('Y-m-d');
            $endDateRaw = array_key_exists('end_date', $data) ? $data['end_date'] : $existing?->end_date?->format('Y-m-d');
            $endDate = $endDateRaw ? Carbon::parse((string) $endDateRaw)->format('Y-m-d') : null;

            if ($endDate !== null && $endDate < $joinDate) {
                throw new InvalidArgumentException('Tanggal berakhir tidak boleh lebih awal daripada tanggal mulai bertugas.');
            }

            $dupCode = StaffProfile::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('employee_code', $employeeCode)
                ->when($existing !== null, fn (Builder $q) => $q->where('id', '!=', $existing->id))
                ->exists();

            if ($dupCode) {
                throw new InvalidPayrollWorkflowException("Kode pegawai '{$employeeCode}' sudah digunakan di organisasi ini.");
            }

            $userId = array_key_exists('user_id', $data) ? ($data['user_id'] ? (int) $data['user_id'] : null) : $existing?->user_id;
            if ($userId !== null) {
                $linkedUser = User::query()->where('id', $userId)->first();
                if (! $linkedUser || (int) $linkedUser->organization_id !== $organizationId) {
                    throw new CrossTenantViolationException('Akun pengguna yang ditautkan ke staff tidak valid atau lintas organisasi.');
                }

                $dupUser = StaffProfile::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('user_id', $userId)
                    ->when($existing !== null, fn (Builder $q) => $q->where('id', '!=', $existing->id))
                    ->exists();

                if ($dupUser) {
                    throw new InvalidPayrollWorkflowException('Akun pengguna tersebut sudah tertaut ke profil staff lain.');
                }
            }

            $counterparty = $this->syncInternalCounterparty($organizationId, $employeeCode, $fullName, $existing?->counterparty_id, $data);

            $payload = [
                'organization_id' => $organizationId,
                'counterparty_id' => $counterparty->id,
                'user_id' => $userId,
                'employee_code' => $employeeCode,
                'nik' => $this->nullableTrim($data['nik'] ?? $existing?->nik),
                'full_name' => $fullName,
                'position_title' => $positionTitle,
                'unit_name' => $unitName,
                'employment_type' => $empType,
                'join_date' => $joinDate,
                'end_date' => $endDate,
                'work_days_per_week' => $workDays,
                'bank_name' => $this->nullableTrim($data['bank_name'] ?? $existing?->bank_name),
                'bank_account_number' => $this->nullableTrim($data['bank_account_number'] ?? $existing?->bank_account_number),
                'bank_account_holder' => $this->nullableTrim($data['bank_account_holder'] ?? $existing?->bank_account_holder),
                'npwp' => $this->nullableTrim($data['npwp'] ?? $existing?->npwp),
                'ptkp_status' => trim((string) ($data['ptkp_status'] ?? $existing?->ptkp_status ?? 'TK/0')),
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : ($existing?->is_active ?? true),
                'updated_by' => $actor->id,
            ];

            if ($existing === null) {
                $payload['created_by'] = $actor->id;
                $profile = StaffProfile::create($payload);
                AuditService::log(
                    action: 'STAFF_PROFILE_CREATED',
                    modelType: StaffProfile::class,
                    modelId: $profile->id,
                    oldValues: null,
                    newValues: $profile->toArray(),
                    userId: $actor->id,
                    organizationId: $organizationId
                );
            } else {
                $before = $existing->toArray();
                $existing->update($payload);
                $profile = $existing->fresh();
                AuditService::log(
                    action: 'STAFF_PROFILE_UPDATED',
                    modelType: StaffProfile::class,
                    modelId: $profile->id,
                    oldValues: $before,
                    newValues: $profile->toArray(),
                    userId: $actor->id,
                    organizationId: $organizationId
                );
            }

            return $profile->fresh(['counterparty', 'user']);
        });
    }

    private function syncInternalCounterparty(
        int $organizationId,
        string $employeeCode,
        string $fullName,
        ?int $existingCounterpartyId,
        array $data
    ): Counterparty {
        $cpCode = 'STF-'.$employeeCode;

        if ($existingCounterpartyId !== null) {
            $cp = Counterparty::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $existingCounterpartyId)
                ->lockForUpdate()
                ->first();

            if ($cp) {
                $cp->update([
                    'code' => $cpCode,
                    'name' => $fullName,
                    'npwp' => $this->nullableTrim($data['npwp'] ?? $cp->npwp),
                    'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $cp->is_active,
                ]);

                return $cp;
            }
        }

        $existingByCode = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', $cpCode)
            ->first();

        if ($existingByCode) {
            if ($existingByCode->role !== Counterparty::ROLE_INTERNAL) {
                throw new InvalidPayrollWorkflowException("Kode counterparty '{$cpCode}' sudah dipakai untuk role '{$existingByCode->role}'.");
            }
            $existingByCode->update([
                'name' => $fullName,
                'is_active' => true,
            ]);

            return $existingByCode;
        }

        return Counterparty::create([
            'organization_id' => $organizationId,
            'role' => Counterparty::ROLE_INTERNAL,
            'code' => $cpCode,
            'name' => $fullName,
            'npwp' => $this->nullableTrim($data['npwp'] ?? null),
            'is_active' => true,
        ]);
    }

    private function rejectExcludedR14L3(array $values): void
    {
        foreach ($values as $val) {
            if ($val !== null && str_contains(strtoupper((string) $val), 'RINCIAN MAKMUR')) {
                throw new InvalidPayrollWorkflowException('Entitas RINCIAN MAKMUR dikecualikan secara permanen (R14/L3).');
            }
        }
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses data staff lintas organisasi ditolak.');
        }
    }
}
