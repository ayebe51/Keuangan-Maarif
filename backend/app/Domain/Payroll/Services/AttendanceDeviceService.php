<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendanceDeviceStatus;
use App\Domain\Payroll\Enums\AttendanceDeviceType;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Models\AttendanceDevice;
use App\Domain\Payroll\Models\AttendanceLocation;
use App\Domain\Payroll\Models\StaffProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AttendanceDeviceService
{
    /**
     * @return Collection<int, AttendanceDevice>
     */
    public function listDevices(int $organizationId): Collection
    {
        $this->ensureTenantAccess($organizationId);

        return AttendanceDevice::withoutGlobalScopes()
            ->with([
                'boundStaffProfile:id,employee_code,full_name,position_title',
                'location:id,code,name,latitude,longitude,radius_meters,status',
                'creator:id,name',
                'approver:id,name',
            ])
            ->where('organization_id', $organizationId)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function registerDevice(int $organizationId, array $data, User $maker): AttendanceDevice
    {
        $this->ensureTenantAccess($organizationId, $maker);

        return DB::transaction(function () use ($organizationId, $data, $maker): AttendanceDevice {
            $deviceCode = strtoupper(trim((string) ($data['device_code'] ?? '')));
            $deviceName = trim((string) ($data['device_name'] ?? ''));
            if ($deviceCode === '' || $deviceName === '') {
                throw new InvalidArgumentException('Kode dan nama perangkat PWA/Kiosk wajib diisi.');
            }

            $deviceType = AttendanceDeviceType::from((string) ($data['device_type'] ?? AttendanceDeviceType::PERSONAL_PWA->value));
            $boundStaffId = isset($data['bound_staff_profile_id']) && $data['bound_staff_profile_id'] !== ''
                ? (int) $data['bound_staff_profile_id']
                : null;

            if ($deviceType === AttendanceDeviceType::PERSONAL_PWA && $boundStaffId === null) {
                throw new InvalidArgumentException('Perangkat personal_pwa wajib ditautkan ke staff_profile_id pemilik HP.');
            }

            if ($boundStaffId !== null) {
                $staff = StaffProfile::withoutGlobalScopes()
                    ->where('id', $boundStaffId)
                    ->where('organization_id', $organizationId)
                    ->first();
                if (! $staff) {
                    throw new InvalidPayrollWorkflowException("Staff #{$boundStaffId} tidak ditemukan pada organisasi ini.");
                }
            }

            $locationId = isset($data['attendance_location_id']) && $data['attendance_location_id'] !== ''
                ? (int) $data['attendance_location_id']
                : null;
            if ($locationId !== null) {
                $location = AttendanceLocation::withoutGlobalScopes()
                    ->where('id', $locationId)
                    ->where('organization_id', $organizationId)
                    ->first();
                if (! $location) {
                    throw new InvalidPayrollWorkflowException("Lokasi absensi #{$locationId} tidak ditemukan pada organisasi ini.");
                }
            }

            $dupExists = AttendanceDevice::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('device_code', $deviceCode)
                ->exists();
            if ($dupExists) {
                throw new InvalidPayrollWorkflowException("Kode perangkat '{$deviceCode}' sudah terdaftar.");
            }

            $requireSelfie = array_key_exists('require_selfie', $data) ? (bool) $data['require_selfie'] : true;

            $device = AttendanceDevice::create([
                'organization_id' => $organizationId,
                'device_code' => $deviceCode,
                'device_name' => $deviceName,
                'device_type' => $deviceType,
                'bound_staff_profile_id' => $boundStaffId,
                'attendance_location_id' => $locationId,
                'device_token_hash' => null,
                'require_selfie' => $requireSelfie,
                'status' => AttendanceDeviceStatus::PENDING_APPROVAL,
                'created_by' => $maker->id,
            ]);

            AuditService::log(
                action: 'payroll.device.registered',
                modelType: AttendanceDevice::class,
                modelId: $device->id,
                newValues: [
                    'device_code' => $deviceCode,
                    'device_type' => $deviceType->value,
                    'bound_staff_profile_id' => $boundStaffId,
                    'attendance_location_id' => $locationId,
                ],
                notes: "Registrasi perangkat {$deviceCode} ({$deviceType->value}) menunggu approval DEC-002",
                userId: $maker->id,
                organizationId: $organizationId
            );

            return $device->fresh(['boundStaffProfile', 'location', 'creator']);
        });
    }

    /**
     * Checker approval under strict DEC-002 issues a one-time plain pairing token.
     *
     * @return array{device: AttendanceDevice, plain_token: string}
     */
    public function approveAndIssueToken(AttendanceDevice $device, User $checker): array
    {
        $orgId = (int) $device->organization_id;
        $this->ensureTenantAccess($orgId, $checker);

        return DB::transaction(function () use ($device, $orgId, $checker): array {
            $locked = AttendanceDevice::withoutGlobalScopes()
                ->where('id', $device->id)
                ->where('organization_id', $orgId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== AttendanceDeviceStatus::PENDING_APPROVAL) {
                throw new InvalidPayrollWorkflowException("Perangkat '{$locked->device_code}' harus berstatus 'pending_approval'.");
            }

            if ($locked->created_by !== null && (int) $locked->created_by === (int) $checker->id) {
                throw new PayrollSelfApprovalException('Pendaftar perangkat tidak boleh menyetujui perangkatnya sendiri (DEC-002).');
            }

            $plainToken = 'MDEV-'.Str::random(40);
            $tokenHash = hash('sha256', $plainToken);

            $locked->update([
                'device_token_hash' => $tokenHash,
                'status' => AttendanceDeviceStatus::ACTIVE,
                'approved_by' => $checker->id,
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);

            AuditService::log(
                action: 'payroll.device.approved',
                modelType: AttendanceDevice::class,
                modelId: $locked->id,
                oldValues: ['status' => AttendanceDeviceStatus::PENDING_APPROVAL->value],
                newValues: ['status' => AttendanceDeviceStatus::ACTIVE->value, 'approved_by' => $checker->id],
                notes: "Pengesahan perangkat {$locked->device_code} & penerbitan token pairing",
                userId: $checker->id,
                organizationId: $orgId
            );

            return [
                'device' => $locked->fresh(['boundStaffProfile', 'location', 'creator', 'approver']),
                'plain_token' => $plainToken,
            ];
        });
    }

    public function reject(AttendanceDevice $device, User $checker, string $reason): AttendanceDevice
    {
        $orgId = (int) $device->organization_id;
        $this->ensureTenantAccess($orgId, $checker);

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('Alasan penolakan perangkat wajib diisi.');
        }

        return DB::transaction(function () use ($device, $orgId, $checker, $cleanReason): AttendanceDevice {
            $locked = AttendanceDevice::withoutGlobalScopes()
                ->where('id', $device->id)
                ->where('organization_id', $orgId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== AttendanceDeviceStatus::PENDING_APPROVAL) {
                throw new InvalidPayrollWorkflowException("Hanya perangkat 'pending_approval' yang dapat ditolak.");
            }

            if ($locked->created_by !== null && (int) $locked->created_by === (int) $checker->id) {
                throw new PayrollSelfApprovalException('Pendaftar perangkat tidak boleh menolak pengajuannya sendiri (DEC-002).');
            }

            $locked->update([
                'status' => AttendanceDeviceStatus::REVOKED,
                'device_token_hash' => null,
                'rejection_reason' => $cleanReason,
            ]);

            return $locked->fresh(['boundStaffProfile', 'location', 'creator']);
        });
    }

    public function revoke(AttendanceDevice $device, User $actor, string $reason): AttendanceDevice
    {
        $orgId = (int) $device->organization_id;
        $this->ensureTenantAccess($orgId, $actor);

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('Alasan pencabutan perangkat wajib diisi.');
        }

        return DB::transaction(function () use ($device, $orgId, $actor, $cleanReason): AttendanceDevice {
            $locked = AttendanceDevice::withoutGlobalScopes()
                ->where('id', $device->id)
                ->where('organization_id', $orgId)
                ->lockForUpdate()
                ->firstOrFail();

            $oldStatus = $locked->status->value;
            $locked->update([
                'status' => AttendanceDeviceStatus::REVOKED,
                'device_token_hash' => null,
                'rejection_reason' => $cleanReason,
            ]);

            AuditService::log(
                action: 'payroll.device.revoked',
                modelType: AttendanceDevice::class,
                modelId: $locked->id,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => AttendanceDeviceStatus::REVOKED->value, 'reason' => $cleanReason],
                notes: "Pencabutan akses perangkat {$locked->device_code}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $locked->fresh(['boundStaffProfile', 'location']);
        });
    }

    public function authenticateByToken(string $plainToken, int $organizationId): ?AttendanceDevice
    {
        return $this->lookupActiveDeviceByToken($plainToken, $organizationId);
    }

    public function authenticateByTokenGlobal(string $plainToken): ?AttendanceDevice
    {
        return $this->lookupActiveDeviceByToken($plainToken, null);
    }

    private function lookupActiveDeviceByToken(string $plainToken, ?int $organizationId): ?AttendanceDevice
    {
        $trimmed = trim($plainToken);
        if ($trimmed === '') {
            return null;
        }

        $tokenHash = hash('sha256', $trimmed);

        return AttendanceDevice::withoutGlobalScopes()
            ->with(['boundStaffProfile', 'location'])
            ->when($organizationId !== null, fn ($q) => $q->where('organization_id', $organizationId))
            ->where('status', AttendanceDeviceStatus::ACTIVE->value)
            ->where('device_token_hash', $tokenHash)
            ->first();
    }

    private function ensureTenantAccess(int $organizationId, ?User $actor = null): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses perangkat absensi lintas organisasi ditolak.');
        }

        if ($actor !== null && ! $actor->isSuperAdmin() && $actor->organization_id !== null && (int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException('Actor tidak terdaftar pada organisasi terkait.');
        }
    }
}
