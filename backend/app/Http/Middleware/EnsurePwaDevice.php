<?php

namespace App\Http\Middleware;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Services\AttendanceDeviceService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsurePwaDevice
{
    public function __construct(
        protected AttendanceDeviceService $deviceService
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = trim((string) $request->header('X-Device-Token', ''));
        if ($token === '') {
            return response()->json([
                'message' => 'Header X-Device-Token wajib dikirim oleh perangkat PWA terdaftar.',
                'error' => 'PWA_DEVICE_TOKEN_REQUIRED',
            ], 401);
        }

        $sanctumUser = Auth::guard('sanctum')->user();
        $headerOrgId = $request->header('X-Organization-ID');
        $explicitOrgId = is_numeric($headerOrgId) && (int) $headerOrgId > 0 ? (int) $headerOrgId : null;

        if ($sanctumUser !== null && ! $sanctumUser->is_active) {
            return response()->json([
                'message' => 'Akun Anda telah dinonaktifkan.',
                'error' => 'ACCOUNT_INACTIVE',
            ], 403);
        }

        $device = TenantContext::hasTenant()
            ? $this->deviceService->authenticateByToken($token, (int) TenantContext::getTenantId())
            : $this->deviceService->authenticateByTokenGlobal($token);

        if (! $device) {
            return response()->json([
                'message' => 'Token perangkat PWA tidak valid, belum disahkan Checker, atau telah dicabut.',
                'error' => 'INVALID_OR_UNPAIRED_PWA_DEVICE',
            ], 403);
        }

        $deviceOrgId = (int) $device->organization_id;

        if ($explicitOrgId !== null && $explicitOrgId !== $deviceOrgId) {
            return response()->json([
                'message' => 'Token perangkat PWA tidak cocok dengan organisasi pada header X-Organization-ID.',
                'error' => 'CROSS_TENANT_PWA_DEVICE',
            ], 403);
        }

        if ($sanctumUser !== null && ! $sanctumUser->isSuperAdmin() && $sanctumUser->organization_id !== null && (int) $sanctumUser->organization_id !== $deviceOrgId) {
            return response()->json([
                'message' => 'Token perangkat PWA lintas organisasi ditolak.',
                'error' => 'CROSS_TENANT_PWA_DEVICE',
            ], 403);
        }

        TenantContext::setTenantId($deviceOrgId);
        $request->attributes->set('pwa_device', $device);

        return $next($request);
    }
}
