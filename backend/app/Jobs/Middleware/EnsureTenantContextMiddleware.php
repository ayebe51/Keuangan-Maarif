<?php

namespace App\Jobs\Middleware;

use App\Domain\Organization\Services\TenantContext;
use Closure;
use Illuminate\Support\Facades\Log;

class EnsureTenantContextMiddleware
{
    public function handle(object $job, Closure $next): void
    {
        TenantContext::reset();

        $orgId = property_exists($job, 'organizationId') && is_int($job->organizationId) && $job->organizationId > 0
            ? $job->organizationId
            : null;

        $correlationId = property_exists($job, 'correlationId') && is_string($job->correlationId) && $job->correlationId !== ''
            ? $job->correlationId
            : null;

        if ($orgId !== null) {
            TenantContext::setTenantId($orgId);
        }

        if ($correlationId !== null || $orgId !== null) {
            Log::shareContext(array_filter([
                'correlation_id' => $correlationId,
                'organization_id' => $orgId,
            ], fn ($v) => $v !== null));
        }

        try {
            $next($job);
        } finally {
            TenantContext::reset();
        }
    }
}
