<?php

namespace App\Http\Middleware;

use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        TenantContext::reset();

        $user = $request->user();

        if ($user) {
            // Hardening: Inactive user rejected immediately on server-side
            if (! $user->is_active) {
                return response()->json([
                    'message' => 'Akun Anda telah dinonaktifkan. Silakan hubungi administrator.',
                    'error' => 'ACCOUNT_INACTIVE',
                ], 403);
            }

            // Hardening: Reject users whose organization is deactivated (except superadmin)
            if (! $user->isSuperAdmin() && $user->organization && ! $user->organization->is_active) {
                return response()->json([
                    'message' => 'Organisasi Anda tidak aktif.',
                    'error' => 'ORGANIZATION_INACTIVE',
                ], 403);
            }

            $headerOrgId = $request->header('X-Organization-ID');
            $inputOrgId = $request->input('organization_id');

            if ($user->isSuperAdmin()) {
                $targetOrgId = ($headerOrgId !== null && $headerOrgId !== '') ? $headerOrgId : $inputOrgId;

                if ($targetOrgId !== null && $targetOrgId !== '' && is_numeric($targetOrgId)) {
                    $org = Organization::find((int) $targetOrgId);
                    if ($org) {
                        TenantContext::setTenant($org);
                    } else {
                        return response()->json([
                            'message' => 'Organisasi yang diminta tidak ditemukan.',
                        ], 404);
                    }
                } elseif ($user->organization_id) {
                    TenantContext::setTenantId((int) $user->organization_id);
                } else {
                    // Super admin without specific organization bypasses scoping by default
                    TenantContext::setBypassScoping(true);
                }
            } else {
                // Non-superadmin user is strictly bound to their organization (GAP-P14-02: validate BOTH header AND body/query independently)
                $userOrgId = (int) $user->organization_id;

                if ($headerOrgId !== null && $headerOrgId !== '' && (int) $headerOrgId !== $userOrgId) {
                    throw new CrossTenantViolationException(
                        'Akses ditolak: Anda tidak memiliki izin untuk mengakses data organisasi lain.'
                    );
                }

                if ($inputOrgId !== null && $inputOrgId !== '' && (int) $inputOrgId !== $userOrgId) {
                    throw new CrossTenantViolationException(
                        'Akses ditolak: Anda tidak memiliki izin untuk mengakses data organisasi lain.'
                    );
                }

                if ($userOrgId > 0) {
                    TenantContext::setTenantId($userOrgId);
                }
            }
        }

        $response = $next($request);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        TenantContext::reset();
    }
}
