<?php

namespace App\Jobs;

use App\Domain\Organization\Services\TenantContext;
use App\Jobs\Middleware\EnsureTenantContextMiddleware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

abstract class TenantAwareJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public ?int $organizationId = null;

    public string $correlationId;

    public function __construct(?int $organizationId = null, ?string $correlationId = null)
    {
        $this->organizationId = $organizationId
            ?? (TenantContext::hasTenant() ? (int) TenantContext::getTenantId() : null);

        $headerCid = app()->bound('request') ? request()->header('X-Correlation-ID') : null;
        $this->correlationId = $correlationId
            ?? (is_string($headerCid) && $headerCid !== '' ? $headerCid : (string) Str::uuid());
    }

    /**
     * Canonical exponential retry backoff in seconds.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new EnsureTenantContextMiddleware];
    }
}
