<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendanceLocationStatus;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Models\AttendanceDevice;
use App\Domain\Payroll\Models\AttendanceLocation;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Support\GeofenceCalculator;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AttendanceLocationService
{
    /**
     * @return Collection<int, AttendanceLocation>
     */
    public function listLocations(int $organizationId): Collection
    {
        $this->ensureTenantAccess($organizationId);

        return AttendanceLocation::withoutGlobalScopes()
            ->with(['creator:id,name', 'approver:id,name'])
            ->where('organization_id', $organizationId)
            ->orderByDesc('is_default')
            ->orderBy('code')
            ->get();
    }

    /**
     * Creates or updates a geofenced location draft. Editing an active location resets
     * approval fields and requires fresh DEC-002 Checker sign-off to prevent geo-tampering.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveLocationDraft(
        int $organizationId,
        array $data,
        User $maker,
        ?AttendanceLocation $existing = null
    ): AttendanceLocation {
        $this->ensureTenantAccess($organizationId, $maker);

        return DB::transaction(function () use ($organizationId, $data, $maker, $existing): AttendanceLocation {
            if ($existing !== null) {
                if ((int) $existing->organization_id !== $organizationId) {
                    throw new CrossTenantViolationException('Lokasi absensi lintas organisasi ditolak.');
                }

                $existing = AttendanceLocation::withoutGlobalScopes()
                    ->where('id', $existing->id)
                    ->where('organization_id', $organizationId)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $code = strtoupper(trim((string) ($data['code'] ?? $existing?->code ?? '')));
            $name = trim((string) ($data['name'] ?? $existing?->name ?? ''));
            if ($code === '' || $name === '') {
                throw new InvalidArgumentException('Kode dan nama lokasi absensi wajib diisi.');
            }

            $dupExists = AttendanceLocation::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', $code)
                ->when($existing !== null, fn ($q) => $q->where('id', '!=', $existing->id))
                ->exists();
            if ($dupExists) {
                throw new InvalidPayrollWorkflowException("Kode lokasi '{$code}' sudah terdaftar.");
            }

            $coords = GeofenceCalculator::validateCoordinates(
                (string) ($data['latitude'] ?? $existing?->latitude ?? ''),
                (string) ($data['longitude'] ?? $existing?->longitude ?? '')
            );

            $radius = (int) ($data['radius_meters'] ?? $existing?->radius_meters ?? 100);
            if ($radius < 10 || $radius > 5000) {
                throw new InvalidArgumentException('Radius lokasi harus di antara 10 hingga 5000 meter.');
            }

            $maxAccuracy = (int) ($data['max_gps_accuracy_meters'] ?? $existing?->max_gps_accuracy_meters ?? 150);
            if ($maxAccuracy < 10 || $maxAccuracy > 1000) {
                throw new InvalidArgumentException('Batas maksimal akurasi GPS harus di antara 10 hingga 1000 meter.');
            }

            $strict = array_key_exists('require_strict_geofence', $data)
                ? (bool) $data['require_strict_geofence']
                : ($existing?->require_strict_geofence ?? true);
            $isDefault = array_key_exists('is_default', $data)
                ? (bool) $data['is_default']
                : ($existing?->is_default ?? false);
            $targetStatus = ! empty($data['submit'])
                ? AttendanceLocationStatus::PENDING_APPROVAL
                : AttendanceLocationStatus::DRAFT;

            $payload = [
                'organization_id' => $organizationId,
                'code' => $code,
                'name' => $name,
                'address' => array_key_exists('address', $data) ? $data['address'] : $existing?->address,
                'latitude' => $coords['latitude'],
                'longitude' => $coords['longitude'],
                'radius_meters' => $radius,
                'max_gps_accuracy_meters' => $maxAccuracy,
                'require_strict_geofence' => $strict,
                'is_default' => $isDefault,
                'status' => $targetStatus,
                'rejection_reason' => null,
                'created_by' => $maker->id,
                'approved_by' => null,
                'approved_at' => null,
            ];

            if ($existing === null) {
                $location = AttendanceLocation::create($payload);
                AuditService::log(
                    action: 'payroll.location.created',
                    modelType: AttendanceLocation::class,
                    modelId: $location->id,
                    newValues: $payload,
                    notes: "Pembuatan draft lokasi koordinat {$code} ({$coords['latitude']}, {$coords['longitude']} r={$radius}m)",
                    userId: $maker->id,
                    organizationId: $organizationId
                );
            } else {
                $oldValues = $existing->only(['code', 'name', 'latitude', 'longitude', 'radius_meters', 'status']);
                $existing->update($payload);
                $location = $existing;
                AuditService::log(
                    action: 'payroll.location.updated',
                    modelType: AttendanceLocation::class,
                    modelId: $location->id,
                    oldValues: $oldValues,
                    newValues: $payload,
                    notes: "Pembaruan koordinat lokasi {$code} menunggu pengesahan ulang DEC-002",
                    userId: $maker->id,
                    organizationId: $organizationId
                );
            }

            return $location->fresh(['creator', 'approver']);
        });
    }

    public function submitForApproval(AttendanceLocation $location, User $maker): AttendanceLocation
    {
        $orgId = (int) $location->organization_id;
        $this->ensureTenantAccess($orgId, $maker);

        return DB::transaction(function () use ($location, $orgId, $maker): AttendanceLocation {
            $locked = AttendanceLocation::withoutGlobalScopes()
                ->where('id', $location->id)
                ->where('organization_id', $orgId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== AttendanceLocationStatus::DRAFT) {
                throw new InvalidPayrollWorkflowException("Hanya lokasi berstatus 'draft' yang dapat diajukan.");
            }

            $locked->update([
                'status' => AttendanceLocationStatus::PENDING_APPROVAL,
                'created_by' => $maker->id,
                'approved_by' => null,
                'approved_at' => null,
                'rejection_reason' => null,
            ]);

            return $locked->fresh(['creator', 'approver']);
        });
    }

    public function approve(AttendanceLocation $location, User $checker): AttendanceLocation
    {
        $orgId = (int) $location->organization_id;
        $this->ensureTenantAccess($orgId, $checker);

        return DB::transaction(function () use ($location, $orgId, $checker): AttendanceLocation {
            $locked = AttendanceLocation::withoutGlobalScopes()
                ->where('id', $location->id)
                ->where('organization_id', $orgId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== AttendanceLocationStatus::PENDING_APPROVAL) {
                throw new InvalidPayrollWorkflowException("Lokasi '{$locked->code}' harus berstatus 'pending_approval' sebelum disahkan.");
            }

            if ($locked->created_by !== null && (int) $locked->created_by === (int) $checker->id) {
                throw new PayrollSelfApprovalException('Pembuat lokasi koordinat absensi tidak boleh mengesahkan pengajuannya sendiri (DEC-002).');
            }

            if ($locked->is_default) {
                AttendanceLocation::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('id', '!=', $locked->id)
                    ->where('is_default', true)
                    ->lockForUpdate()
                    ->update(['is_default' => false]);
            }

            $locked->update([
                'status' => AttendanceLocationStatus::ACTIVE,
                'approved_by' => $checker->id,
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);

            AuditService::log(
                action: 'payroll.location.approved',
                modelType: AttendanceLocation::class,
                modelId: $locked->id,
                oldValues: ['status' => AttendanceLocationStatus::PENDING_APPROVAL->value],
                newValues: ['status' => AttendanceLocationStatus::ACTIVE->value, 'approved_by' => $checker->id],
                notes: "Pengesahan DEC-002 lokasi koordinat {$locked->code}",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $locked->fresh(['creator', 'approver']);
        });
    }

    public function reject(AttendanceLocation $location, User $checker, string $reason): AttendanceLocation
    {
        $orgId = (int) $location->organization_id;
        $this->ensureTenantAccess($orgId, $checker);

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('Alasan penolakan lokasi absensi wajib diisi.');
        }

        return DB::transaction(function () use ($location, $orgId, $checker, $cleanReason): AttendanceLocation {
            $locked = AttendanceLocation::withoutGlobalScopes()
                ->where('id', $location->id)
                ->where('organization_id', $orgId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== AttendanceLocationStatus::PENDING_APPROVAL) {
                throw new InvalidPayrollWorkflowException("Hanya lokasi 'pending_approval' yang dapat ditolak.");
            }

            if ($locked->created_by !== null && (int) $locked->created_by === (int) $checker->id) {
                throw new PayrollSelfApprovalException('Pembuat lokasi absensi tidak boleh menolak pengajuannya sendiri (DEC-002).');
            }

            $locked->update([
                'status' => AttendanceLocationStatus::DRAFT,
                'rejection_reason' => $cleanReason,
                'approved_by' => null,
                'approved_at' => null,
            ]);

            return $locked->fresh(['creator', 'approver']);
        });
    }

    public function deactivate(AttendanceLocation $location, User $actor, ?string $reason = null): AttendanceLocation
    {
        $orgId = (int) $location->organization_id;
        $this->ensureTenantAccess($orgId, $actor);

        $cleanReason = $reason !== null ? trim($reason) : null;

        return DB::transaction(function () use ($location, $orgId, $actor, $cleanReason): AttendanceLocation {
            $locked = AttendanceLocation::withoutGlobalScopes()
                ->where('id', $location->id)
                ->where('organization_id', $orgId)
                ->lockForUpdate()
                ->firstOrFail();

            $oldStatus = $locked->status->value;
            $locked->update([
                'status' => AttendanceLocationStatus::INACTIVE,
                'is_default' => false,
            ]);

            $newValues = ['status' => AttendanceLocationStatus::INACTIVE->value];
            $notes = "Penonaktifan lokasi absensi {$locked->code}";
            if ($cleanReason !== null && $cleanReason !== '') {
                $newValues['reason'] = $cleanReason;
                $notes .= ": {$cleanReason}";
            }

            AuditService::log(
                action: 'payroll.location.deactivated',
                modelType: AttendanceLocation::class,
                modelId: $locked->id,
                oldValues: ['status' => $oldStatus],
                newValues: $newValues,
                notes: $notes,
                userId: $actor->id,
                organizationId: $orgId
            );

            return $locked->fresh(['creator', 'approver']);
        });
    }

    public function resolveEffectiveLocation(
        int $organizationId,
        ?AttendanceDevice $device = null,
        ?StaffProfile $staff = null
    ): ?AttendanceLocation {
        $this->ensureTenantAccess($organizationId);

        if ($device !== null && $device->attendance_location_id !== null) {
            $deviceLocation = AttendanceLocation::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $device->attendance_location_id)
                ->where('status', AttendanceLocationStatus::ACTIVE->value)
                ->first();
            if ($deviceLocation !== null) {
                return $deviceLocation;
            }
        }

        if ($staff !== null && $staff->assigned_location_id !== null) {
            $staffLocation = AttendanceLocation::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $staff->assigned_location_id)
                ->where('status', AttendanceLocationStatus::ACTIVE->value)
                ->first();
            if ($staffLocation !== null) {
                return $staffLocation;
            }
        }

        return AttendanceLocation::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('status', AttendanceLocationStatus::ACTIVE->value)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    private function ensureTenantAccess(int $organizationId, ?User $actor = null): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses lokasi absensi lintas organisasi ditolak.');
        }

        if ($actor !== null && ! $actor->isSuperAdmin() && $actor->organization_id !== null && (int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException('Actor tidak terdaftar pada organisasi terkait.');
        }
    }
}
