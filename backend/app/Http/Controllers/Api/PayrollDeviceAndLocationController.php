<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendanceDeviceType;
use App\Domain\Payroll\Models\AttendanceDevice;
use App\Domain\Payroll\Models\AttendanceLocation;
use App\Domain\Payroll\Models\AttendanceScanEvent;
use App\Domain\Payroll\Models\AttendanceShift;
use App\Domain\Payroll\Models\StaffBadge;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Services\AttendanceDeviceService;
use App\Domain\Payroll\Services\AttendanceLocationService;
use App\Domain\Payroll\Services\AttendanceShiftService;
use App\Domain\Payroll\Services\StaffBadgeService;
use App\Http\Controllers\Api\Concerns\HandlesPayrollExceptions;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PayrollDeviceAndLocationController extends Controller
{
    use HandlesPayrollExceptions;

    public function __construct(
        protected AttendanceLocationService $locationService,
        protected AttendanceShiftService $shiftService,
        protected StaffBadgeService $badgeService,
        protected AttendanceDeviceService $deviceService,
    ) {}

    public function locationsIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_devices', 'payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();

            return response()->json(['data' => $this->locationService->listLocations($tenantId)]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function locationsStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_devices diperlukan untuk mengatur koordinat lokasi.');
        }

        $validated = $request->validate([
            'id' => ['nullable', 'integer'],
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_meters' => ['nullable', 'integer', 'min:10', 'max:5000'],
            'max_gps_accuracy_meters' => ['nullable', 'integer', 'min:10', 'max:1000'],
            'require_strict_geofence' => ['nullable', 'boolean'],
            'is_default' => ['nullable', 'boolean'],
            'submit' => ['nullable', 'boolean'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $existing = ! empty($validated['id'])
                ? AttendanceLocation::withoutGlobalScopes()->where('organization_id', $tenantId)->findOrFail((int) $validated['id'])
                : null;

            $location = $this->locationService->saveLocationDraft($tenantId, $validated, $request->user(), $existing);

            return response()->json([
                'message' => 'Koordinat lokasi absensi berhasil disimpan.',
                'data' => $location,
            ], $existing ? 200 : 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function locationsSubmit(Request $request, int $locationId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_devices diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $location = AttendanceLocation::withoutGlobalScopes()->where('organization_id', $tenantId)->findOrFail($locationId);
            $submitted = $this->locationService->submitForApproval($location, $request->user());

            return response()->json(['message' => 'Lokasi diajukan untuk pengesahan Checker.', 'data' => $submitted]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function locationsApprove(Request $request, int $locationId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan untuk mengesahkan lokasi koordinat.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $location = AttendanceLocation::withoutGlobalScopes()->where('organization_id', $tenantId)->findOrFail($locationId);
            $approved = $this->locationService->approve($location, $request->user());

            return response()->json(['message' => 'Lokasi absensi berhasil disahkan & diaktifkan.', 'data' => $approved]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function locationsReject(Request $request, int $locationId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $location = AttendanceLocation::withoutGlobalScopes()->where('organization_id', $tenantId)->findOrFail($locationId);
            $rejected = $this->locationService->reject($location, $request->user(), (string) $validated['reason']);

            return response()->json(['message' => 'Lokasi absensi dikembalikan ke draf.', 'data' => $rejected]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function locationsDeactivate(Request $request, int $locationId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_devices diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $location = AttendanceLocation::withoutGlobalScopes()->where('organization_id', $tenantId)->findOrFail($locationId);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }

        $validated = $request->validate([
            'reason' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (mb_strlen(trim((string) $value)) < 10) {
                        $fail('Alasan penonaktifan lokasi absensi wajib minimal 10 karakter.');
                    }
                },
            ],
        ]);

        try {
            $deactivated = $this->locationService->deactivate($location, $request->user(), trim((string) $validated['reason']));

            return response()->json(['message' => 'Lokasi absensi dinonaktifkan.', 'data' => $deactivated]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function shiftsIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();

            return response()->json(['data' => $this->shiftService->listShifts($tenantId)]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function shiftsStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_devices diperlukan untuk mengatur shift.');
        }

        $validated = $request->validate([
            'id' => ['nullable', 'integer'],
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:120'],
            'timezone' => ['nullable', 'string', 'max:50'],
            'work_start_time' => ['required', 'string', 'max:8'],
            'work_end_time' => ['required', 'string', 'max:8'],
            'late_grace_minutes' => ['nullable', 'integer', 'min:0', 'max:180'],
            'scan_cooldown_minutes' => ['nullable', 'integer', 'min:1', 'max:120'],
            'min_checkout_minutes_after_checkin' => ['nullable', 'integer', 'min:5', 'max:720'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $existing = ! empty($validated['id'])
                ? AttendanceShift::withoutGlobalScopes()->where('organization_id', $tenantId)->findOrFail((int) $validated['id'])
                : null;

            $shift = $this->shiftService->upsertShift($tenantId, $validated, $request->user(), $existing);

            return response()->json(['message' => 'Shift kerja berhasil disimpan.', 'data' => $shift], $existing ? 200 : 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function badgesIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $badges = $this->badgeService->listBadges($tenantId, [
                'staff_profile_id' => $request->query('staff_profile_id'),
                'status' => $request->query('status'),
            ]);

            return response()->json(['data' => $badges]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function badgesIssue(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_devices diperlukan untuk menerbitkan Kartu ID QR.');
        }

        $validated = $request->validate([
            'staff_profile_id' => ['required', 'integer'],
            'expires_at' => ['nullable', 'date'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $staff = StaffProfile::withoutGlobalScopes()
                ->where('organization_id', $tenantId)
                ->findOrFail((int) $validated['staff_profile_id']);

            $expiresAt = ! empty($validated['expires_at']) ? Carbon::parse((string) $validated['expires_at']) : null;
            $badge = $this->badgeService->issueBadge($staff, $request->user(), $expiresAt);

            return response()->json([
                'message' => "Kartu ID QR {$badge->badge_uid} berhasil diterbitkan.",
                'data' => $badge,
                'qr_payload' => $this->badgeService->buildQrPayload($badge),
            ], 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function badgesRevoke(Request $request, int $badgeId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_devices diperlukan.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'is_lost' => ['nullable', 'boolean'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $badge = StaffBadge::withoutGlobalScopes()
                ->where('organization_id', $tenantId)
                ->findOrFail($badgeId);

            $revoked = $this->badgeService->revokeBadge(
                $badge,
                $request->user(),
                (string) $validated['reason'],
                (bool) ($validated['is_lost'] ?? false)
            );

            return response()->json(['message' => 'Kartu ID QR berhasil dicabut.', 'data' => $revoked]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function badgesCardPdf(Request $request, int $badgeId): Response|JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.export', 'payroll.view'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.export diperlukan untuk mencetak PDF Kartu ID QR.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $badge = StaffBadge::withoutGlobalScopes()
                ->where('organization_id', $tenantId)
                ->findOrFail($badgeId);

            return $this->badgeService->renderBadgeCardPdf($badge);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function devicesIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_devices', 'payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();

            return response()->json(['data' => $this->deviceService->listDevices($tenantId)]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function devicesStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_devices diperlukan.');
        }

        $validated = $request->validate([
            'device_code' => ['required', 'string', 'max:40'],
            'device_name' => ['required', 'string', 'max:120'],
            'device_type' => ['required', 'string', 'in:'.implode(',', AttendanceDeviceType::values())],
            'bound_staff_profile_id' => ['nullable', 'integer'],
            'attendance_location_id' => ['nullable', 'integer'],
            'require_selfie' => ['nullable', 'boolean'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $device = $this->deviceService->registerDevice($tenantId, $validated, $request->user());

            return response()->json([
                'message' => 'Perangkat PWA berhasil didaftarkan dan menunggu pengesahan Checker.',
                'data' => $device,
            ], 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function devicesApprove(Request $request, int $deviceId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan untuk mengesahkan perangkat PWA.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $device = AttendanceDevice::withoutGlobalScopes()
                ->where('organization_id', $tenantId)
                ->findOrFail($deviceId);

            $approved = $this->deviceService->approveAndIssueToken($device, $request->user());

            return response()->json([
                'message' => 'Perangkat PWA disahkan. Simpan token pairing (hanya ditampilkan satu kali).',
                'data' => $approved['device'],
                'plain_token' => $approved['plain_token'],
            ]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function devicesReject(Request $request, int $deviceId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $device = AttendanceDevice::withoutGlobalScopes()
                ->where('organization_id', $tenantId)
                ->findOrFail($deviceId);

            $rejected = $this->deviceService->reject($device, $request->user(), (string) $validated['reason']);

            return response()->json(['message' => 'Pengajuan perangkat PWA ditolak.', 'data' => $rejected]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function devicesRevoke(Request $request, int $deviceId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.manage_devices diperlukan.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $device = AttendanceDevice::withoutGlobalScopes()
                ->where('organization_id', $tenantId)
                ->findOrFail($deviceId);

            $revoked = $this->deviceService->revoke($device, $request->user(), (string) $validated['reason']);

            return response()->json(['message' => 'Token perangkat PWA dicabut.', 'data' => $revoked]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function scanEventsIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_attendance', 'payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan untuk melihat log scan absensi.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();

            $events = AttendanceScanEvent::withoutGlobalScopes()
                ->with([
                    'staffProfile:id,employee_code,full_name,position_title',
                    'location:id,code,name,radius_meters',
                    'device:id,device_code,device_name,device_type',
                    'badge:id,badge_uid,badge_version',
                ])
                ->where('organization_id', $tenantId)
                ->when($request->query('verification_status'), fn ($q, $v) => $q->where('verification_status', (string) $v))
                ->when($request->query('staff_profile_id'), fn ($q, $v) => $q->where('staff_profile_id', (int) $v))
                ->orderByDesc('scanned_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(function (AttendanceScanEvent $event) {
                    $row = $event->toArray();
                    $row['has_snapshot'] = ! empty($event->snapshot_path);

                    return $row;
                });

            return response()->json(['data' => $events]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function scanEventSnapshot(Request $request, int $eventId): Response|JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.manage_attendance', 'payroll.manage_devices'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan untuk membuka bukti foto scan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $event = AttendanceScanEvent::withoutGlobalScopes()
                ->where('organization_id', $tenantId)
                ->findOrFail($eventId);

            if (empty($event->snapshot_path) || ! Storage::disk('local')->exists($event->snapshot_path)) {
                return response()->json(['message' => 'Bukti foto selfie tidak ditemukan.', 'error' => 'NOT_FOUND'], 404);
            }

            $bytes = Storage::disk('local')->get($event->snapshot_path);
            if ($bytes === null) {
                return response()->json(['message' => 'Bukti foto selfie tidak dapat dibaca.', 'error' => 'NOT_FOUND'], 404);
            }

            $mime = Storage::disk('local')->mimeType($event->snapshot_path) ?: 'image/jpeg';

            return response($bytes, 200, [
                'Content-Type' => $mime,
                'Cache-Control' => 'private, no-store, max-age=0',
            ]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }
}
