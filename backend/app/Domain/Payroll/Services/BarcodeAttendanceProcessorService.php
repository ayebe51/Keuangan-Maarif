<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendanceDeviceStatus;
use App\Domain\Payroll\Enums\AttendanceDeviceType;
use App\Domain\Payroll\Enums\AttendanceMode;
use App\Domain\Payroll\Enums\AttendancePeriodStatus;
use App\Domain\Payroll\Enums\AttendanceScanAction;
use App\Domain\Payroll\Enums\AttendanceStatus;
use App\Domain\Payroll\Enums\ScanLocationFlag;
use App\Domain\Payroll\Enums\ScanVerificationStatus;
use App\Domain\Payroll\Exceptions\ImmutablePayrollStateException;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\UnauthorizedAttendanceScanException;
use App\Domain\Payroll\Models\AttendanceDevice;
use App\Domain\Payroll\Models\AttendanceLocation;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Models\AttendanceRecord;
use App\Domain\Payroll\Models\AttendanceScanChallenge;
use App\Domain\Payroll\Models\AttendanceScanEvent;
use App\Domain\Payroll\Models\AttendanceShift;
use App\Domain\Payroll\Models\StaffBadge;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Support\GeofenceCalculator;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BarcodeAttendanceProcessorService
{
    public const CHALLENGE_TTL_SECONDS = 90;

    public const MAX_SELFIE_BYTES = 2097152; // 2 MB

    public const MIN_FIELD_DUTY_REASON_LEN = 5;

    public const MAX_FIELD_DUTY_REASON_LEN = 500;

    public const ALLOWED_IMAGE_TYPES = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
    ];

    public function __construct(
        protected StaffBadgeService $badgeService,
        protected AttendanceLocationService $locationService,
        protected AttendanceShiftService $shiftService,
    ) {}

    /**
     * Issues a single-use 90-second challenge nonce bound to an active PWA/Kiosk device.
     *
     * @return array{challenge_nonce: string, expires_at: string, ttl_seconds: int}
     */
    public function issueChallenge(int $organizationId, AttendanceDevice $device, ?User $actor = null): array
    {
        $this->ensureTenantAccess($organizationId, $actor);

        if ((int) $device->organization_id !== $organizationId) {
            throw new CrossTenantViolationException('Perangkat PWA tidak terdaftar pada organisasi ini.');
        }

        if ($device->status !== AttendanceDeviceStatus::ACTIVE) {
            throw new InvalidPayrollWorkflowException('Perangkat PWA belum aktif atau sudah dicabut.');
        }

        $this->assertDeviceActorAuthorization($device, $actor);

        $plainNonce = 'CHG-'.Str::random(48);
        $expiresAt = now()->addSeconds(self::CHALLENGE_TTL_SECONDS);

        AttendanceScanChallenge::create([
            'organization_id' => $organizationId,
            'attendance_device_id' => $device->id,
            'user_id' => $actor?->id,
            'nonce_hash' => hash('sha256', $plainNonce),
            'expires_at' => $expiresAt,
        ]);

        return [
            'challenge_nonce' => $plainNonce,
            'expires_at' => $expiresAt->toIso8601String(),
            'ttl_seconds' => self::CHALLENGE_TTL_SECONDS,
        ];
    }

    /**
     * Minimal public context returned before a PWA device token is paired.
     * Exposes zero tenant-sensitive data while describing available attendance modes.
     *
     * @return array<string, mixed>
     */
    public function getUnpairedPublicContext(): array
    {
        $timezone = 'Asia/Jakarta';
        $localNow = now()->utc()->timezone($timezone);

        return [
            'server_time_utc' => now()->utc()->toIso8601String(),
            'server_time_local' => $localNow->toIso8601String(),
            'local_date' => $localNow->format('Y-m-d'),
            'timezone' => $timezone,
            'organization' => null,
            'device_paired' => false,
            'device' => null,
            'staff' => null,
            'shift' => null,
            'location' => null,
            'attendance_period' => null,
            'today_record' => null,
            'attendance_modes' => [
                ['value' => AttendanceMode::OFFICE->value, 'label' => AttendanceMode::OFFICE->label()],
                ['value' => AttendanceMode::FIELD_DUTY->value, 'label' => AttendanceMode::FIELD_DUTY->label()],
            ],
        ];
    }

    /**
     * Returns live shift, active geofence target location, and today's attendance state for the PWA UI.
     *
     * @return array<string, mixed>
     */
    public function getScannerContext(int $organizationId, ?User $actor = null, ?AttendanceDevice $device = null): array
    {
        $this->ensureTenantAccess($organizationId, $actor);

        $org = Organization::query()->select(['id', 'code', 'name'])->find($organizationId);
        $staff = $device?->boundStaffProfile;
        if (! $staff && $actor !== null) {
            $staff = StaffProfile::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('user_id', $actor->id)
                ->where('is_active', true)
                ->first();
        }

        $shift = $this->shiftService->resolveEffectiveShift($organizationId, $staff);
        $location = $this->locationService->resolveEffectiveLocation($organizationId, $device, $staff);
        $timezone = $shift?->timezone ?? 'Asia/Jakarta';
        $localNow = now()->utc()->timezone($timezone);
        $todayDate = $localNow->format('Y-m-d');

        $activePeriod = AttendancePeriod::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereDate('start_date', '<=', $todayDate)
            ->whereDate('end_date', '>=', $todayDate)
            ->orderByDesc('id')
            ->first();

        $todayRecord = null;
        if ($staff !== null && $activePeriod !== null) {
            $todayRecord = AttendanceRecord::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('attendance_period_id', $activePeriod->id)
                ->where('staff_profile_id', $staff->id)
                ->whereDate('attendance_date', $todayDate)
                ->first();
        }

        return [
            'server_time_utc' => now()->utc()->toIso8601String(),
            'server_time_local' => $localNow->toIso8601String(),
            'local_date' => $todayDate,
            'timezone' => $timezone,
            'organization' => $org ? [
                'id' => $org->id,
                'code' => $org->code,
                'name' => $org->name,
            ] : null,
            'device_paired' => $device !== null && $device->status === AttendanceDeviceStatus::ACTIVE,
            'device' => $device ? [
                'id' => $device->id,
                'device_code' => $device->device_code,
                'device_name' => $device->device_name,
                'device_type' => $device->device_type->value,
                'require_selfie' => (bool) $device->require_selfie,
                'bound_staff_profile_id' => $device->bound_staff_profile_id,
            ] : null,
            'staff' => $staff ? [
                'id' => $staff->id,
                'employee_code' => $staff->employee_code,
                'full_name' => $staff->full_name,
                'position_title' => $staff->position_title,
            ] : null,
            'shift' => $shift ? [
                'id' => $shift->id,
                'code' => $shift->code,
                'name' => $shift->name,
                'timezone' => $shift->timezone,
                'work_start_time' => $shift->work_start_time,
                'work_end_time' => $shift->work_end_time,
                'late_grace_minutes' => $shift->late_grace_minutes,
                'scan_cooldown_minutes' => $shift->scan_cooldown_minutes,
                'min_checkout_minutes_after_checkin' => $shift->min_checkout_minutes_after_checkin,
            ] : null,
            'location' => $location ? [
                'id' => $location->id,
                'code' => $location->code,
                'name' => $location->name,
                'address' => $location->address,
                'latitude' => (string) $location->latitude,
                'longitude' => (string) $location->longitude,
                'radius_meters' => $location->radius_meters,
                'max_gps_accuracy_meters' => $location->max_gps_accuracy_meters,
                'require_strict_geofence' => (bool) $location->require_strict_geofence,
            ] : null,
            'attendance_period' => $activePeriod ? [
                'id' => $activePeriod->id,
                'code' => $activePeriod->code,
                'name' => $activePeriod->name,
                'status' => $activePeriod->status->value,
            ] : null,
            'today_record' => $todayRecord ? [
                'id' => $todayRecord->id,
                'status' => $todayRecord->status->value,
                'check_in_at' => $todayRecord->check_in_at?->toIso8601String(),
                'check_out_at' => $todayRecord->check_out_at?->toIso8601String(),
                'late_minutes' => $todayRecord->late_minutes,
                'overtime_hours' => (string) $todayRecord->overtime_hours,
            ] : null,
            'attendance_modes' => [
                ['value' => AttendanceMode::OFFICE->value, 'label' => AttendanceMode::OFFICE->label()],
                ['value' => AttendanceMode::FIELD_DUTY->value, 'label' => AttendanceMode::FIELD_DUTY->label()],
            ],
        ];
    }

    /**
     * Processes a QR attendance scan end-to-end:
     * 1) Idempotency check
     * 2) Device & personal_pwa ownership check
     * 3) Atomic 1-time 90s challenge nonce consumption
     * 4) HMAC QR signature & active status validation (+ anti-buddy-punch)
     * 5) Strict geofencing validation
     * 6) Live camera selfie image validation & anti-duplicate SHA-256 check
     * 7) Shift Asia/Jakarta check-in/check-out & open period row-locked write
     * 8) Immutable attendance_scan_events audit write (both accepted & rejected!)
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function processScan(
        int $organizationId,
        AttendanceDevice $device,
        ?User $actor,
        array $payload,
        ?UploadedFile $snapshotFile = null,
        ?string $ipAddress = null
    ): array {
        $this->ensureTenantAccess($organizationId, $actor);

        if ((int) $device->organization_id !== $organizationId) {
            throw new CrossTenantViolationException('Perangkat PWA tidak terdaftar pada organisasi ini.');
        }

        $serverNowUtc = now()->utc();
        $idempotencyKey = isset($payload['idempotency_key']) && trim((string) $payload['idempotency_key']) !== ''
            ? substr(trim((string) $payload['idempotency_key']), 0, 100)
            : null;

        if ($idempotencyKey !== null) {
            $existingEvent = AttendanceScanEvent::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existingEvent !== null) {
                if ($existingEvent->verification_status === ScanVerificationStatus::ACCEPTED) {
                    $existingRecord = $existingEvent->attendance_record_id
                        ? AttendanceRecord::withoutGlobalScopes()->find($existingEvent->attendance_record_id)
                        : null;

                    return [
                        'idempotent_replay' => true,
                        'scan_action' => $existingEvent->scan_action->value,
                        'attendance_mode' => $existingEvent->attendance_mode->value,
                        'external_duty_reason' => $existingEvent->external_duty_reason,
                        'verification_status' => $existingEvent->verification_status->value,
                        'event' => $existingEvent,
                        'attendance_record' => $existingRecord,
                        'distance_meters' => $existingEvent->distance_meters !== null ? (string) $existingEvent->distance_meters : null,
                    ];
                }

                throw new InvalidPayrollWorkflowException(
                    "Scan idempoten sebelumnya ditolak ({$existingEvent->rejection_reason})."
                );
            }
        }

        $rawMode = trim((string) ($payload['attendance_mode'] ?? AttendanceMode::OFFICE->value));
        $mode = AttendanceMode::tryFrom($rawMode);
        $dutyReason = trim((string) ($payload['external_duty_reason'] ?? ''));

        $latInput = isset($payload['latitude']) && trim((string) $payload['latitude']) !== '' ? trim((string) $payload['latitude']) : null;
        $lngInput = isset($payload['longitude']) && trim((string) $payload['longitude']) !== '' ? trim((string) $payload['longitude']) : null;
        $accuracyInput = isset($payload['gps_accuracy_meters']) && trim((string) $payload['gps_accuracy_meters']) !== ''
            ? trim((string) $payload['gps_accuracy_meters'])
            : null;

        $ctx = [
            'organization_id' => $organizationId,
            'device_id' => $device->id,
            'attendance_mode' => $mode ?? AttendanceMode::OFFICE,
            'external_duty_reason' => $dutyReason !== '' ? $dutyReason : null,
            'location_id' => $device->attendance_location_id,
            'staff_profile_id' => $device->bound_staff_profile_id,
            'staff_badge_id' => null,
            'attendance_period_id' => null,
            'attendance_record_id' => null,
            'latitude' => null,
            'longitude' => null,
            'gps_accuracy_meters' => null,
            'distance_meters' => null,
            'location_flag' => ScanLocationFlag::NOT_PROVIDED,
            'ip_address' => $ipAddress,
            'idempotency_key' => $idempotencyKey,
            'scanned_at' => $serverNowUtc,
        ];

        // 1. Device status & optional logged-in user ownership check
        if ($device->status !== AttendanceDeviceStatus::ACTIVE) {
            $this->recordRejectedEvent($ctx, 'DEVICE_NOT_ACTIVE');
            throw new InvalidPayrollWorkflowException('Perangkat PWA belum aktif atau sudah dicabut.');
        }

        try {
            $this->assertDeviceActorAuthorization($device, $actor);
        } catch (UnauthorizedAttendanceScanException $e) {
            $this->recordRejectedEvent($ctx, $e->reasonCode);
            throw $e;
        }

        if ($mode === null) {
            $this->recordRejectedEvent($ctx, 'INVALID_ATTENDANCE_MODE');
            throw new InvalidPayrollWorkflowException('Pilihan mode absensi tidak valid (wajib Di Kantor atau Dinas Luar).');
        }

        if ($mode === AttendanceMode::FIELD_DUTY) {
            $len = mb_strlen($dutyReason);
            if ($len < self::MIN_FIELD_DUTY_REASON_LEN || $len > self::MAX_FIELD_DUTY_REASON_LEN) {
                $this->recordRejectedEvent($ctx, 'FIELD_DUTY_REASON_REQUIRED');
                throw new InvalidPayrollWorkflowException(
                    'Alasan dinas luar wajib diisi (minimal '.self::MIN_FIELD_DUTY_REASON_LEN.' karakter).'
                );
            }
        }

        // 2. Single-use Challenge Nonce validation & atomic consumption
        $challengeNonce = trim((string) ($payload['challenge_nonce'] ?? ''));
        if ($challengeNonce === '' || ! $this->consumeChallenge($organizationId, $device->id, $challengeNonce, $serverNowUtc)) {
            $this->recordRejectedEvent($ctx, 'REPLAY_CHALLENGE');
            throw new InvalidPayrollWorkflowException('Token tantangan scan (challenge nonce) tidak valid, kedaluwarsa, atau sudah terpakai.');
        }

        // 3. QR Badge HMAC verification
        $qrPayload = (string) ($payload['qr_payload'] ?? '');
        $badgeInspection = $this->badgeService->inspectQrPayload($organizationId, $qrPayload);
        if (! $badgeInspection['valid'] || ! $badgeInspection['badge']) {
            if ($badgeInspection['badge'] instanceof StaffBadge) {
                $ctx['staff_badge_id'] = $badgeInspection['badge']->id;
                $ctx['staff_profile_id'] = $badgeInspection['badge']->staff_profile_id;
            }
            $reason = (string) ($badgeInspection['reason'] ?? 'INVALID_QR_FORMAT');
            $this->recordRejectedEvent($ctx, $reason);
            throw new InvalidPayrollWorkflowException("Kartu ID QR tidak sah ({$reason}).");
        }

        /** @var StaffBadge $badge */
        $badge = $badgeInspection['badge'];
        $staff = $badge->staffProfile;
        $ctx['staff_badge_id'] = $badge->id;
        $ctx['staff_profile_id'] = $staff->id;

        // 4. Anti-Buddy-Punch: personal_pwa may scan ONLY the bound staff member's QR badge
        if ($device->device_type === AttendanceDeviceType::PERSONAL_PWA
            && (int) $device->bound_staff_profile_id !== (int) $staff->id) {
            $this->recordRejectedEvent($ctx, 'BUDDY_PUNCH_BLOCKED');
            throw new UnauthorizedAttendanceScanException(
                'HP pribadi staff tidak diizinkan memindai kartu QR milik pegawai lain.',
                'BUDDY_PUNCH_BLOCKED'
            );
        }

        // 5. Strict Geofencing Enforcement (OD-P19-05) / Field Duty GPS Audit
        $location = $this->locationService->resolveEffectiveLocation($organizationId, $device, $staff);
        if (! $location) {
            $this->recordRejectedEvent($ctx, 'LOCATION_NOT_CONFIGURED');
            throw new InvalidPayrollWorkflowException('Belum ada lokasi koordinat absensi aktif yang disahkan Checker.');
        }
        $ctx['location_id'] = $location->id;

        $geoResult = $this->evaluateGeofence($location, $mode, $latInput, $lngInput, $accuracyInput, $ctx);
        if (! $geoResult['passed']) {
            $this->recordRejectedEvent($ctx, $geoResult['reason']);
            throw new InvalidPayrollWorkflowException($geoResult['message']);
        }

        // 6. Live Selfie Verification & Anti-Duplicate Snapshot SHA-256
        $snapshotExt = null;
        $snapshotSha256 = null;
        if ($device->require_selfie || $snapshotFile !== null) {
            $selfieValidation = $this->validateSelfieFile($organizationId, (int) $staff->id, $snapshotFile, (bool) $device->require_selfie);
            if (! $selfieValidation['passed']) {
                $this->recordRejectedEvent($ctx, $selfieValidation['reason']);
                throw new InvalidPayrollWorkflowException($selfieValidation['message']);
            }
            $snapshotExt = $selfieValidation['ext'];
            $snapshotSha256 = $selfieValidation['sha256'];
        }

        // 7. Resolve Shift (Asia/Jakarta WIB)
        $shift = $this->shiftService->resolveEffectiveShift($organizationId, $staff);
        if (! $shift) {
            $this->recordRejectedEvent($ctx, 'SHIFT_NOT_CONFIGURED');
            throw new InvalidPayrollWorkflowException('Belum ada shift jam kerja aktif pada organisasi ini.');
        }

        $timezone = $shift->timezone ?: 'Asia/Jakarta';
        $localNow = $serverNowUtc->copy()->timezone($timezone);
        $attendanceDate = $localNow->format('Y-m-d');

        // 8. Row-locked Period + Record Persistence inside single DB Transaction
        $storedRelativePath = null;
        try {
            $txResult = DB::transaction(function () use (
                $organizationId,
                $device,
                $actor,
                $staff,
                $badge,
                $location,
                $shift,
                $mode,
                $dutyReason,
                $serverNowUtc,
                $localNow,
                $attendanceDate,
                $snapshotFile,
                $snapshotExt,
                $snapshotSha256,
                &$storedRelativePath,
                &$ctx
            ): array {
                // Lock open period covering WIB local date
                $period = AttendancePeriod::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->whereDate('start_date', '<=', $attendanceDate)
                    ->whereDate('end_date', '>=', $attendanceDate)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if (! $period) {
                    throw new InvalidPayrollWorkflowException(
                        "Periode absensi untuk tanggal {$attendanceDate} (WIB) belum dibuka.",
                    );
                }

                $ctx['attendance_period_id'] = $period->id;

                if ($period->status !== AttendancePeriodStatus::OPEN) {
                    throw new ImmutablePayrollStateException(
                        "Periode absensi '{$period->name}' berstatus '{$period->status->value}' dan tidak dapat menerima scan.",
                    );
                }

                // Serialize concurrent scans per staff member via FOR UPDATE lock on staff_profiles row
                StaffProfile::withoutGlobalScopes()
                    ->where('id', $staff->id)
                    ->where('organization_id', $organizationId)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Cooldown check against last accepted scan today
                $lastAcceptedEvent = AttendanceScanEvent::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('staff_profile_id', $staff->id)
                    ->where('verification_status', ScanVerificationStatus::ACCEPTED->value)
                    ->orderByDesc('scanned_at')
                    ->orderByDesc('id')
                    ->first();

                if ($lastAcceptedEvent !== null && $lastAcceptedEvent->scanned_at !== null) {
                    $secondsSinceLast = $lastAcceptedEvent->scanned_at->diffInSeconds($serverNowUtc, false);
                    $cooldownSeconds = (int) $shift->scan_cooldown_minutes * 60;
                    if ($secondsSinceLast >= 0 && $secondsSinceLast < $cooldownSeconds) {
                        throw new InvalidPayrollWorkflowException(
                            "Scan terlalu cepat (jeda minimal {$shift->scan_cooldown_minutes} menit antar-scan)."
                        );
                    }
                }

                $record = AttendanceRecord::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('attendance_period_id', $period->id)
                    ->where('staff_profile_id', $staff->id)
                    ->whereDate('attendance_date', $attendanceDate)
                    ->lockForUpdate()
                    ->first();

                if ($record !== null && $record->check_in_at !== null && $record->check_out_at !== null) {
                    throw new InvalidPayrollWorkflowException(
                        "Absensi masuk & pulang tanggal {$attendanceDate} sudah lengkap tercatat."
                    );
                }

                $actorId = $actor?->id;

                if ($record === null || $record->check_in_at === null) {
                    // CHECK-IN flow (Di Kantor: hadir/terlambat WIB; Dinas Luar: tugas_luar + wajib alasan)
                    $scanAction = AttendanceScanAction::CHECK_IN;
                    if ($mode === AttendanceMode::FIELD_DUTY) {
                        $computedStatus = AttendanceStatus::TUGAS_LUAR;
                        $lateMinutes = 0;
                        $dutyNote = "Dinas Luar: {$dutyReason}";
                    } else {
                        [$computedStatus, $lateMinutes] = $this->evaluateCheckInLateness($localNow, $attendanceDate, $shift);
                        $dutyNote = $record?->notes;
                    }

                    if ($snapshotFile !== null && $snapshotExt !== null) {
                        $storedRelativePath = $this->storePrivateSnapshot($organizationId, $localNow, $snapshotFile, $snapshotExt);
                    }

                    if ($record === null) {
                        $record = AttendanceRecord::create([
                            'organization_id' => $organizationId,
                            'attendance_period_id' => $period->id,
                            'staff_profile_id' => $staff->id,
                            'attendance_date' => $attendanceDate,
                            'status' => $computedStatus,
                            'check_in_at' => $serverNowUtc,
                            'check_out_at' => null,
                            'late_minutes' => $lateMinutes,
                            'overtime_hours' => '0.00',
                            'is_half_day' => false,
                            'notes' => $dutyNote,
                            'evidence_path' => $storedRelativePath,
                            'import_source' => 'barcode_pwa',
                            'created_by' => $actorId,
                            'updated_by' => $actorId,
                        ]);
                    } else {
                        $record->update([
                            'status' => $computedStatus,
                            'check_in_at' => $serverNowUtc,
                            'late_minutes' => $lateMinutes,
                            'notes' => $dutyNote,
                            'evidence_path' => $storedRelativePath ?? $record->evidence_path,
                            'import_source' => 'barcode_pwa',
                            'updated_by' => $actorId,
                        ]);
                    }
                } else {
                    // CHECK-OUT flow
                    $scanAction = AttendanceScanAction::CHECK_OUT;
                    $elapsedMinutes = $record->check_in_at->diffInMinutes($serverNowUtc, false);
                    if ($elapsedMinutes < (int) $shift->min_checkout_minutes_after_checkin) {
                        throw new InvalidPayrollWorkflowException(
                            "Check-out terlalu cepat; jeda minimal setelah check-in adalah {$shift->min_checkout_minutes_after_checkin} menit."
                        );
                    }

                    $computedStatus = $record->status;
                    $lateMinutes = (int) $record->late_minutes;

                    if ($snapshotFile !== null && $snapshotExt !== null) {
                        $storedRelativePath = $this->storePrivateSnapshot($organizationId, $localNow, $snapshotFile, $snapshotExt);
                    }

                    $updatedNotes = $record->notes;
                    if ($mode === AttendanceMode::FIELD_DUTY && $dutyReason !== '') {
                        $existingNote = trim((string) ($record->notes ?? ''));
                        $checkoutSuffix = "Pulang Dinas Luar: {$dutyReason}";
                        $updatedNotes = $existingNote !== '' ? "{$existingNote} | {$checkoutSuffix}" : $checkoutSuffix;
                    }

                    // Keep status, late_minutes, and manual overtime_hours untouched on check-out
                    $record->update([
                        'check_out_at' => $serverNowUtc,
                        'notes' => $updatedNotes,
                        'updated_by' => $actorId,
                    ]);
                }

                $event = AttendanceScanEvent::create([
                    'organization_id' => $organizationId,
                    'attendance_period_id' => $period->id,
                    'attendance_record_id' => $record->id,
                    'attendance_location_id' => $location->id,
                    'staff_profile_id' => $staff->id,
                    'staff_badge_id' => $badge->id,
                    'attendance_device_id' => $device->id,
                    'attendance_mode' => $mode,
                    'external_duty_reason' => $mode === AttendanceMode::FIELD_DUTY ? $dutyReason : null,
                    'scan_action' => $scanAction,
                    'verification_status' => ScanVerificationStatus::ACCEPTED,
                    'rejection_reason' => null,
                    'scanned_at' => $serverNowUtc,
                    'computed_status' => $computedStatus->value,
                    'computed_late_minutes' => $lateMinutes,
                    'snapshot_path' => $storedRelativePath,
                    'snapshot_sha256' => $snapshotSha256,
                    'latitude' => $ctx['latitude'],
                    'longitude' => $ctx['longitude'],
                    'gps_accuracy_meters' => $ctx['gps_accuracy_meters'],
                    'distance_meters' => $ctx['distance_meters'],
                    'location_flag' => $ctx['location_flag'],
                    'ip_address' => $ctx['ip_address'],
                    'idempotency_key' => $ctx['idempotency_key'],
                ]);

                $device->update(['last_seen_at' => $serverNowUtc]);

                AuditService::log(
                    action: "payroll.pwa_scan.{$scanAction->value}",
                    modelType: AttendanceScanEvent::class,
                    modelId: $event->id,
                    newValues: [
                        'staff_profile_id' => $staff->id,
                        'attendance_record_id' => $record->id,
                        'attendance_mode' => $mode->value,
                        'external_duty_reason' => $mode === AttendanceMode::FIELD_DUTY ? $dutyReason : null,
                        'location_code' => $location->code,
                        'distance_meters' => $ctx['distance_meters'],
                        'computed_status' => $computedStatus->value,
                        'computed_late_minutes' => $lateMinutes,
                    ],
                    notes: $mode === AttendanceMode::FIELD_DUTY
                        ? "Scan QR {$scanAction->value} (Dinas Luar) {$staff->full_name}: {$dutyReason}"
                        : "Scan QR {$scanAction->value} {$staff->full_name} di {$location->name} ({$ctx['distance_meters']}m)",
                    userId: $actorId,
                    organizationId: $organizationId
                );

                return [
                    'idempotent_replay' => false,
                    'scan_action' => $scanAction->value,
                    'attendance_mode' => $mode->value,
                    'external_duty_reason' => $mode === AttendanceMode::FIELD_DUTY ? $dutyReason : null,
                    'verification_status' => ScanVerificationStatus::ACCEPTED->value,
                    'event' => $event,
                    'attendance_record' => $record->fresh(),
                    'distance_meters' => $ctx['distance_meters'],
                    'local_time_wib' => $localNow->format('Y-m-d H:i:s'),
                    'computed_status' => $computedStatus->value,
                    'computed_late_minutes' => $lateMinutes,
                ];
            });

            return $txResult;
        } catch (ImmutablePayrollStateException|InvalidPayrollWorkflowException $e) {
            if ($storedRelativePath !== null && Storage::disk('local')->exists($storedRelativePath)) {
                Storage::disk('local')->delete($storedRelativePath);
            }

            $reasonCode = match (true) {
                $e instanceof ImmutablePayrollStateException => 'PERIOD_NOT_OPEN',
                str_contains($e->getMessage(), 'belum dibuka') => 'PERIOD_NOT_FOUND',
                str_contains($e->getMessage(), 'terlalu cepat') && str_contains($e->getMessage(), 'Check-out') => 'CHECKOUT_TOO_EARLY',
                str_contains($e->getMessage(), 'terlalu cepat') => 'SCAN_COOLDOWN_ACTIVE',
                str_contains($e->getMessage(), 'sudah lengkap') => 'ALREADY_CHECKED_OUT',
                default => 'SCAN_WORKFLOW_REJECTED',
            };
            $this->recordRejectedEvent($ctx, $reasonCode);

            throw $e;
        }
    }

    /**
     * @return array{0: AttendanceStatus, 1: int}
     */
    private function evaluateCheckInLateness(Carbon $localNow, string $attendanceDate, AttendanceShift $shift): array
    {
        $shiftStart = Carbon::createFromFormat('Y-m-d H:i', "{$attendanceDate} {$shift->work_start_time}", $shift->timezone);
        $graceDeadline = $shiftStart->copy()->addMinutes((int) $shift->late_grace_minutes);

        if ($localNow->gt($graceDeadline)) {
            $lateMinutes = (int) $shiftStart->diffInMinutes($localNow);

            return [AttendanceStatus::TERLAMBAT, $lateMinutes];
        }

        return [AttendanceStatus::HADIR, 0];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array{passed: bool, reason: string, message: string}
     */
    private function evaluateGeofence(
        AttendanceLocation $location,
        AttendanceMode $mode,
        ?string $latInput,
        ?string $lngInput,
        ?string $accuracyInput,
        array &$ctx
    ): array {
        if ($latInput === null || $lngInput === null) {
            $ctx['location_flag'] = ScanLocationFlag::NOT_PROVIDED;

            return [
                'passed' => false,
                'reason' => 'LOCATION_REQUIRED',
                'message' => 'Koordinat GPS wajib diaktifkan untuk melakukan scan absensi.',
            ];
        }

        try {
            $coords = GeofenceCalculator::validateCoordinates($latInput, $lngInput);
            $ctx['latitude'] = $coords['latitude'];
            $ctx['longitude'] = $coords['longitude'];
        } catch (\InvalidArgumentException $e) {
            $ctx['location_flag'] = ScanLocationFlag::NOT_PROVIDED;

            return [
                'passed' => false,
                'reason' => 'LOCATION_REQUIRED',
                'message' => $e->getMessage(),
            ];
        }

        if ($accuracyInput === null || ! preg_match('/^\d+(\.\d+)?$/', $accuracyInput)) {
            $ctx['location_flag'] = ScanLocationFlag::ACCURACY_REJECTED;

            return [
                'passed' => false,
                'reason' => 'GPS_ACCURACY_TOO_LOW',
                'message' => 'Nilai akurasi GPS (meter) tidak tersedia atau tidak valid.',
            ];
        }

        $accuracy = bcadd($accuracyInput, '0', 2);
        $ctx['gps_accuracy_meters'] = $accuracy;

        $distanceMeters = GeofenceCalculator::distanceMeters(
            $coords['latitude'],
            $coords['longitude'],
            (string) $location->latitude,
            (string) $location->longitude
        );
        $ctx['distance_meters'] = $distanceMeters;

        // Reject spoofed zero accuracy or low-accuracy WiFi/IP fixes (> max_gps_accuracy_meters)
        if (bccomp($accuracy, '0.00', 2) <= 0 || bccomp($accuracy, (string) $location->max_gps_accuracy_meters, 2) > 0) {
            $ctx['location_flag'] = ScanLocationFlag::ACCURACY_REJECTED;

            return [
                'passed' => false,
                'reason' => 'GPS_ACCURACY_TOO_LOW',
                'message' => "Akurasi GPS ({$accuracy} m) tidak memenuhi batas maksimal {$location->max_gps_accuracy_meters} m.",
            ];
        }

        $withinRadius = GeofenceCalculator::isWithinRadius($distanceMeters, (int) $location->radius_meters);
        if (! $withinRadius) {
            if ($mode === AttendanceMode::FIELD_DUTY) {
                $ctx['location_flag'] = ScanLocationFlag::FIELD_DUTY_OUTSIDE;

                return ['passed' => true, 'reason' => '', 'message' => ''];
            }

            $ctx['location_flag'] = ScanLocationFlag::OUTSIDE_RADIUS;

            if ($location->require_strict_geofence) {
                return [
                    'passed' => false,
                    'reason' => 'OUTSIDE_LOCATION_RADIUS',
                    'message' => "Lokasi Anda berada {$distanceMeters} m dari {$location->name} (batas radius {$location->radius_meters} m).",
                ];
            }
        }

        $ctx['location_flag'] = $withinRadius ? ScanLocationFlag::INSIDE_RADIUS : ScanLocationFlag::OUTSIDE_RADIUS;

        return ['passed' => true, 'reason' => '', 'message' => ''];
    }

    /**
     * @return array{passed: bool, reason: string, message: string, ext: ?string, sha256: ?string}
     */
    private function validateSelfieFile(
        int $organizationId,
        int $staffProfileId,
        ?UploadedFile $snapshotFile,
        bool $required
    ): array {
        if ($snapshotFile === null) {
            if ($required) {
                return [
                    'passed' => false,
                    'reason' => 'SELFIE_REQUIRED',
                    'message' => 'Foto selfie kamera langsung wajib disertakan untuk verifikasi MFA.',
                    'ext' => null,
                    'sha256' => null,
                ];
            }

            return ['passed' => true, 'reason' => '', 'message' => '', 'ext' => null, 'sha256' => null];
        }

        if (! $snapshotFile->isValid()) {
            return [
                'passed' => false,
                'reason' => 'INVALID_SELFIE_FILE',
                'message' => 'File foto selfie gagal diunggah atau rusak.',
                'ext' => null,
                'sha256' => null,
            ];
        }

        $size = (int) $snapshotFile->getSize();
        if ($size < 100 || $size > self::MAX_SELFIE_BYTES) {
            return [
                'passed' => false,
                'reason' => 'INVALID_SELFIE_FILE',
                'message' => 'Ukuran foto selfie harus antara 100 byte hingga 2 MB.',
                'ext' => null,
                'sha256' => null,
            ];
        }

        $realPath = $snapshotFile->getRealPath();
        $imageInfo = $realPath ? @getimagesize($realPath) : false;
        if ($imageInfo === false || ! isset(self::ALLOWED_IMAGE_TYPES[$imageInfo[2]])) {
            return [
                'passed' => false,
                'reason' => 'INVALID_SELFIE_FILE',
                'message' => 'Foto selfie harus berupa gambar valid (JPEG, PNG, atau WEBP).',
                'ext' => null,
                'sha256' => null,
            ];
        }

        $sha256 = hash_file('sha256', (string) $realPath);
        $duplicate = AttendanceScanEvent::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('staff_profile_id', $staffProfileId)
            ->where('snapshot_sha256', $sha256)
            ->exists();

        if ($duplicate) {
            return [
                'passed' => false,
                'reason' => 'DUPLICATE_SELFIE',
                'message' => 'Foto selfie yang sama persis pernah digunakan sebelumnya; harap ambil foto kamera langsung terbaru.',
                'ext' => null,
                'sha256' => null,
            ];
        }

        return [
            'passed' => true,
            'reason' => '',
            'message' => '',
            'ext' => self::ALLOWED_IMAGE_TYPES[$imageInfo[2]],
            'sha256' => $sha256,
        ];
    }

    private function storePrivateSnapshot(int $organizationId, Carbon $localNow, UploadedFile $file, string $ext): string
    {
        $directory = "attendance-snapshots/{$organizationId}/".$localNow->format('Y-m');
        $filename = Str::uuid()->toString().".{$ext}";
        Storage::disk('local')->putFileAs($directory, $file, $filename);

        return "{$directory}/{$filename}";
    }

    private function consumeChallenge(int $organizationId, int $deviceId, string $plainNonce, Carbon $now): bool
    {
        $nonceHash = hash('sha256', $plainNonce);

        return DB::transaction(function () use ($organizationId, $deviceId, $nonceHash, $now): bool {
            $challenge = AttendanceScanChallenge::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('attendance_device_id', $deviceId)
                ->where('nonce_hash', $nonceHash)
                ->lockForUpdate()
                ->first();

            if (! $challenge || $challenge->consumed_at !== null || $challenge->expires_at->lt($now)) {
                return false;
            }

            $challenge->update(['consumed_at' => $now]);

            return true;
        });
    }

    /**
     * Persists rejected scan audit record outside the rolled-back transaction so every
     * geofence/replay/buddy-punch attempt remains auditable in append-only storage.
     *
     * @param  array<string, mixed>  $ctx
     */
    private function recordRejectedEvent(array $ctx, string $reasonCode): void
    {
        $eventData = [
            'organization_id' => $ctx['organization_id'],
            'attendance_period_id' => $ctx['attendance_period_id'],
            'attendance_record_id' => null,
            'attendance_location_id' => $ctx['location_id'],
            'staff_profile_id' => $ctx['staff_profile_id'],
            'staff_badge_id' => $ctx['staff_badge_id'],
            'attendance_device_id' => $ctx['device_id'],
            'attendance_mode' => $ctx['attendance_mode'] ?? AttendanceMode::OFFICE,
            'external_duty_reason' => $ctx['external_duty_reason'] ?? null,
            'scan_action' => AttendanceScanAction::REJECTED,
            'verification_status' => ScanVerificationStatus::REJECTED,
            'rejection_reason' => substr($reasonCode, 0, 255),
            'scanned_at' => $ctx['scanned_at'],
            'computed_status' => null,
            'computed_late_minutes' => 0,
            'snapshot_path' => null,
            'snapshot_sha256' => null,
            'latitude' => $ctx['latitude'],
            'longitude' => $ctx['longitude'],
            'gps_accuracy_meters' => $ctx['gps_accuracy_meters'],
            'distance_meters' => $ctx['distance_meters'],
            'location_flag' => $ctx['location_flag'],
            'ip_address' => $ctx['ip_address'],
            'idempotency_key' => $ctx['idempotency_key'],
        ];

        try {
            AttendanceScanEvent::create($eventData);
        } catch (\Throwable) {
            // If an idempotency key collided inside rejected retry, retry without idempotency key
            $eventData['idempotency_key'] = null;
            AttendanceScanEvent::create($eventData);
        }
    }

    private function assertDeviceActorAuthorization(AttendanceDevice $device, ?User $actor): void
    {
        if ($device->device_type !== AttendanceDeviceType::PERSONAL_PWA || $actor === null) {
            return;
        }

        $boundStaff = $device->boundStaffProfile;
        if ($boundStaff && $boundStaff->user_id !== null && (int) $boundStaff->user_id !== (int) $actor->id) {
            throw new UnauthorizedAttendanceScanException(
                'Akun login tidak sesuai dengan pemilik perangkat HP pribadi ini.',
                'DEVICE_OWNER_MISMATCH'
            );
        }
    }

    private function ensureTenantAccess(int $organizationId, ?User $actor = null): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses pemindai absensi lintas organisasi ditolak.');
        }

        if ($actor !== null && ! $actor->isSuperAdmin() && $actor->organization_id !== null && (int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException('Actor tidak terdaftar pada organisasi terkait.');
        }
    }
}
