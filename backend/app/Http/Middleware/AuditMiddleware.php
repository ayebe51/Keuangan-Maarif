<?php

namespace App\Http\Middleware;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Services\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AuditMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);
        $correlationId = $request->header('X-Correlation-ID') ?: (string) Str::uuid();
        $request->headers->set('X-Correlation-ID', $correlationId);
        Log::shareContext(['correlation_id' => $correlationId]);

        $response = $next($request);
        $response->headers->set('X-Correlation-ID', $correlationId);

        $status = $response->getStatusCode();
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        if (in_array($status, [401, 403], true)) {
            Log::channel('security')->warning('HTTP access denied', [
                'correlation_id' => $correlationId,
                'status' => $status,
                'method' => $request->method(),
                'path' => $request->path(),
                'user_id' => $request->user()?->id,
                'organization_id' => TenantContext::hasTenant() ? TenantContext::getTenantId() : null,
                'ip' => $request->ip(),
            ]);
        }

        $slowThresholdMs = (int) env('HTTP_SLOW_REQUEST_MS', 1500);
        if ($slowThresholdMs > 0 && $durationMs >= $slowThresholdMs) {
            Log::channel('json_structured')->warning('Slow HTTP request detected', [
                'correlation_id' => $correlationId,
                'status' => $status,
                'method' => $request->method(),
                'path' => $request->path(),
                'duration_ms' => $durationMs,
                'user_id' => $request->user()?->id,
                'organization_id' => TenantContext::hasTenant() ? TenantContext::getTenantId() : null,
            ]);
        }

        // Record audit log for mutating HTTP actions on success (2xx, 3xx)
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true) && $status < 400) {
            $user = $request->user();
            if ($user) {
                $filteredInput = $request->except(['password', 'password_confirmation', 'token', 'secret']);
                AuditService::log(
                    action: 'HTTP_'.$request->method(),
                    notes: 'Route: '.$request->path().' (Status: '.$status.')',
                    newValues: ! empty($filteredInput) ? $filteredInput : null
                );
            }
        }

        return $response;
    }
}
