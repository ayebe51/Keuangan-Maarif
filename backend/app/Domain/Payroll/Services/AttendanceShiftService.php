<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Models\AttendanceShift;
use App\Domain\Payroll\Models\StaffProfile;
use App\Models\User;
use DateTimeZone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AttendanceShiftService
{
    /**
     * @return Collection<int, AttendanceShift>
     */
    public function listShifts(int $organizationId): Collection
    {
        $this->ensureTenantAccess($organizationId);

        return AttendanceShift::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->orderByDesc('is_default')
            ->orderBy('code')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function upsertShift(
        int $organizationId,
        array $data,
        User $actor,
        ?AttendanceShift $existing = null
    ): AttendanceShift {
        $this->ensureTenantAccess($organizationId, $actor);

        return DB::transaction(function () use ($organizationId, $data, $actor, $existing): AttendanceShift {
            if ($existing !== null) {
                if ((int) $existing->organization_id !== $organizationId) {
                    throw new CrossTenantViolationException('Shift absensi lintas organisasi ditolak.');
                }
                $existing = AttendanceShift::withoutGlobalScopes()
                    ->where('id', $existing->id)
                    ->where('organization_id', $organizationId)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $code = strtoupper(trim((string) ($data['code'] ?? $existing?->code ?? '')));
            $name = trim((string) ($data['name'] ?? $existing?->name ?? ''));
            $timezone = trim((string) ($data['timezone'] ?? $existing?->timezone ?? 'Asia/Jakarta'));
            $startTime = trim((string) ($data['work_start_time'] ?? $existing?->work_start_time ?? '07:30'));
            $endTime = trim((string) ($data['work_end_time'] ?? $existing?->work_end_time ?? '16:00'));

            if ($code === '' || $name === '') {
                throw new InvalidArgumentException('Kode dan nama shift absensi wajib diisi.');
            }

            if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
                throw new InvalidArgumentException("Zona waktu '{$timezone}' tidak valid.");
            }

            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startTime) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $endTime)) {
                throw new InvalidArgumentException('Format jam masuk/pulang shift harus HH:MM (24 jam).');
            }

            $grace = (int) ($data['late_grace_minutes'] ?? $existing?->late_grace_minutes ?? 10);
            $cooldown = (int) ($data['scan_cooldown_minutes'] ?? $existing?->scan_cooldown_minutes ?? 5);
            $minCheckout = (int) ($data['min_checkout_minutes_after_checkin'] ?? $existing?->min_checkout_minutes_after_checkin ?? 30);

            if ($grace < 0 || $grace > 180) {
                throw new InvalidArgumentException('Toleransi keterlambatan harus antara 0 hingga 180 menit.');
            }
            if ($cooldown < 1 || $cooldown > 120) {
                throw new InvalidArgumentException('Cooldown scan harus antara 1 hingga 120 menit.');
            }
            if ($minCheckout < 5 || $minCheckout > 720) {
                throw new InvalidArgumentException('Jeda minimal check-out harus antara 5 hingga 720 menit.');
            }

            $dupExists = AttendanceShift::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', $code)
                ->when($existing !== null, fn ($q) => $q->where('id', '!=', $existing->id))
                ->exists();
            if ($dupExists) {
                throw new InvalidPayrollWorkflowException("Kode shift '{$code}' sudah terdaftar.");
            }

            $isDefault = array_key_exists('is_default', $data)
                ? (bool) $data['is_default']
                : ($existing?->is_default ?? false);
            $isActive = array_key_exists('is_active', $data)
                ? (bool) $data['is_active']
                : ($existing?->is_active ?? true);

            if ($isDefault && $isActive) {
                AttendanceShift::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->when($existing !== null, fn ($q) => $q->where('id', '!=', $existing->id))
                    ->where('is_default', true)
                    ->lockForUpdate()
                    ->update(['is_default' => false]);
            }

            $payload = [
                'organization_id' => $organizationId,
                'code' => $code,
                'name' => $name,
                'timezone' => $timezone,
                'work_start_time' => $startTime,
                'work_end_time' => $endTime,
                'late_grace_minutes' => $grace,
                'scan_cooldown_minutes' => $cooldown,
                'min_checkout_minutes_after_checkin' => $minCheckout,
                'is_default' => $isDefault,
                'is_active' => $isActive,
                'updated_by' => $actor->id,
            ];

            if ($existing === null) {
                $payload['created_by'] = $actor->id;
                $shift = AttendanceShift::create($payload);
                $action = 'payroll.shift.created';
            } else {
                $existing->update($payload);
                $shift = $existing;
                $action = 'payroll.shift.updated';
            }

            AuditService::log(
                action: $action,
                modelType: AttendanceShift::class,
                modelId: $shift->id,
                newValues: $payload,
                notes: "Pengaturan shift {$code} ({$startTime}-{$endTime} {$timezone})",
                userId: $actor->id,
                organizationId: $organizationId
            );

            return $shift->fresh();
        });
    }

    public function resolveEffectiveShift(int $organizationId, ?StaffProfile $staff = null): ?AttendanceShift
    {
        $this->ensureTenantAccess($organizationId);

        if ($staff !== null && $staff->default_shift_id !== null) {
            $assigned = AttendanceShift::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $staff->default_shift_id)
                ->where('is_active', true)
                ->first();
            if ($assigned !== null) {
                return $assigned;
            }
        }

        return AttendanceShift::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    private function ensureTenantAccess(int $organizationId, ?User $actor = null): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses shift absensi lintas organisasi ditolak.');
        }

        if ($actor !== null && ! $actor->isSuperAdmin() && $actor->organization_id !== null && (int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException('Actor tidak terdaftar pada organisasi terkait.');
        }
    }
}
