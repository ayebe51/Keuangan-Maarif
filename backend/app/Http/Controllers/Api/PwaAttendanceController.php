<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendanceMode;
use App\Domain\Payroll\Models\AttendanceDevice;
use App\Domain\Payroll\Models\AttendanceScanEvent;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Services\AttendanceDeviceService;
use App\Domain\Payroll\Services\BarcodeAttendanceProcessorService;
use App\Http\Controllers\Api\Concerns\HandlesPayrollExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

class PwaAttendanceController extends Controller
{
    use HandlesPayrollExceptions;

    public function __construct(
        protected BarcodeAttendanceProcessorService $processorService,
        protected AttendanceDeviceService $deviceService,
    ) {}

    public function context(Request $request): JsonResponse
    {
        $sanctumUser = Auth::guard('sanctum')->user();
        if ($sanctumUser !== null && ! $this->userHasAnyPermission($sanctumUser, ['payroll.pwa_scan'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.pwa_scan diperlukan untuk membuka scanner absensi PWA.');
        }

        try {
            $token = trim((string) $request->header('X-Device-Token', ''));
            $device = $token !== '' ? $this->deviceService->authenticateByTokenGlobal($token) : null;

            $headerOrgId = $request->header('X-Organization-ID');
            $explicitOrgId = is_numeric($headerOrgId) && (int) $headerOrgId > 0 ? (int) $headerOrgId : null;

            $tenantId = null;
            if ($device !== null) {
                $tenantId = (int) $device->organization_id;

                if ($explicitOrgId !== null && $explicitOrgId !== $tenantId) {
                    return response()->json([
                        'message' => 'Token perangkat PWA lintas organisasi ditolak.',
                        'error' => 'CROSS_TENANT_PWA_DEVICE',
                    ], 403);
                }
                if ($sanctumUser !== null && ! $sanctumUser->isSuperAdmin() && $sanctumUser->organization_id !== null && (int) $sanctumUser->organization_id !== $tenantId) {
                    return response()->json([
                        'message' => 'Token perangkat PWA lintas organisasi ditolak.',
                        'error' => 'CROSS_TENANT_PWA_DEVICE',
                    ], 403);
                }
                TenantContext::setTenantId($tenantId);
            } elseif ($sanctumUser !== null) {
                if (! $sanctumUser->is_active) {
                    return response()->json(['message' => 'Akun dinonaktifkan.', 'error' => 'ACCOUNT_INACTIVE'], 403);
                }
                $tenantId = $sanctumUser->isSuperAdmin()
                    ? ($explicitOrgId ?? ($sanctumUser->organization_id ? (int) $sanctumUser->organization_id : null))
                    : ($sanctumUser->organization_id ? (int) $sanctumUser->organization_id : null);

                if ($tenantId !== null && $explicitOrgId !== null && ! $sanctumUser->isSuperAdmin() && $explicitOrgId !== $tenantId) {
                    return response()->json(['message' => 'Akses lintas organisasi ditolak.', 'error' => 'CROSS_TENANT_VIOLATION'], 403);
                }
                if ($tenantId === null) {
                    $tenantId = Organization::query()->where('is_active', true)->orderBy('id')->value('id');
                }
                if ($tenantId !== null) {
                    TenantContext::setTenantId((int) $tenantId);
                }
            }

            if ($tenantId === null) {
                return response()->json([
                    'data' => $this->processorService->getUnpairedPublicContext(),
                ]);
            }

            return response()->json([
                'data' => $this->processorService->getScannerContext((int) $tenantId, $sanctumUser, $device),
            ]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function challenge(Request $request): JsonResponse
    {
        $sanctumUser = Auth::guard('sanctum')->user();
        if ($sanctumUser !== null && ! $this->userHasAnyPermission($sanctumUser, ['payroll.pwa_scan'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.pwa_scan diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            /** @var AttendanceDevice|null $device */
            $device = $request->attributes->get('pwa_device');
            if (! $device) {
                return response()->json(['message' => 'Perangkat PWA belum terautentikasi.', 'error' => 'PWA_DEVICE_REQUIRED'], 401);
            }

            $challenge = $this->processorService->issueChallenge($tenantId, $device, $sanctumUser);

            return response()->json(['data' => $challenge], 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function scan(Request $request): JsonResponse
    {
        $sanctumUser = Auth::guard('sanctum')->user();
        if ($sanctumUser !== null && ! $this->userHasAnyPermission($sanctumUser, ['payroll.pwa_scan'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.pwa_scan diperlukan.');
        }

        $validated = $request->validate([
            'challenge_nonce' => ['required', 'string', 'max:128'],
            'qr_payload' => ['required', 'string', 'max:255'],
            'attendance_mode' => ['nullable', 'string', 'in:'.implode(',', AttendanceMode::values())],
            'external_duty_reason' => ['nullable', 'string', 'max:500'],
            'latitude' => ['nullable', 'string', 'max:40'],
            'longitude' => ['nullable', 'string', 'max:40'],
            'gps_accuracy_meters' => ['nullable', 'string', 'max:40'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'snapshot' => ['nullable', 'file', 'max:2048'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            /** @var AttendanceDevice|null $device */
            $device = $request->attributes->get('pwa_device');
            if (! $device) {
                return response()->json(['message' => 'Perangkat PWA belum terautentikasi.', 'error' => 'PWA_DEVICE_REQUIRED'], 401);
            }

            $result = $this->processorService->processScan(
                organizationId: $tenantId,
                device: $device,
                actor: $sanctumUser,
                payload: $validated,
                snapshotFile: $request->file('snapshot'),
                ipAddress: $request->ip()
            );

            $modeLabel = ($result['attendance_mode'] ?? 'office') === AttendanceMode::FIELD_DUTY->value
                ? ' (Dinas Luar)'
                : '';

            return response()->json([
                'message' => ($result['scan_action'] ?? '') === 'check_out'
                    ? "Absensi pulang{$modeLabel} (Check-Out) berhasil dicatat."
                    : "Absensi masuk{$modeLabel} (Check-In) berhasil dicatat.",
                'data' => $result,
            ], ($result['idempotent_replay'] ?? false) ? 200 : 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function myHistory(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.pwa_scan'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.pwa_scan diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $staff = StaffProfile::withoutGlobalScopes()
                ->where('organization_id', $tenantId)
                ->where('user_id', $request->user()->id)
                ->first();

            if (! $staff) {
                return response()->json(['data' => []]);
            }

            $events = AttendanceScanEvent::withoutGlobalScopes()
                ->with(['location:id,code,name,radius_meters', 'device:id,device_code,device_name'])
                ->where('organization_id', $tenantId)
                ->where('staff_profile_id', $staff->id)
                ->orderByDesc('scanned_at')
                ->orderByDesc('id')
                ->limit(50)
                ->get();

            return response()->json(['data' => $events]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }
}
