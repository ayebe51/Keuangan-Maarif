<?php

namespace App\Providers;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Services\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
        $this->configureDatabaseTelemetry();
        $this->configureQueueGovernance();
    }

    private function configureQueueGovernance(): void
    {
        Queue::before(function (JobProcessing $event): void {
            TenantContext::reset();
        });

        Queue::after(function (JobProcessed $event): void {
            TenantContext::reset();
        });

        Queue::failing(function (JobFailed $event): void {
            $payload = $event->job->payload();
            $displayName = (string) ($payload['displayName'] ?? $event->job->resolveName());
            $uuid = (string) ($payload['uuid'] ?? '');
            $orgId = TenantContext::hasTenant() ? (int) TenantContext::getTenantId() : null;

            if ($orgId === null && isset($payload['data']['command']) && is_string($payload['data']['command'])) {
                try {
                    $command = unserialize($payload['data']['command'], ['allowed_classes' => true]);
                    if (is_object($command) && property_exists($command, 'organizationId') && is_int($command->organizationId)) {
                        $orgId = $command->organizationId;
                    }
                } catch (Throwable) {
                    // Ignore unserializable custom payloads
                }
            }

            $context = [
                'connection' => $event->connectionName,
                'queue' => $event->job->getQueue(),
                'job' => $displayName,
                'uuid' => $uuid,
                'organization_id' => $orgId,
                'exception_class' => get_class($event->exception),
                'exception_message' => mb_substr($event->exception->getMessage(), 0, 500),
            ];

            Log::channel('jobs')->error('Background job failed permanently', $context);
            Log::channel('security')->error('Background job failure alert', $context);

            try {
                AuditService::logSystem(
                    action: 'BACKGROUND_JOB_FAILED',
                    modelType: $displayName,
                    newValues: $context,
                    notes: 'Background job gagal permanen: '.mb_substr($event->exception->getMessage(), 0, 200),
                    organizationId: $orgId
                );
            } catch (Throwable) {
                // Never let audit logging failure crash the queue worker failure hook
            } finally {
                TenantContext::reset();
            }
        });
    }

    private function configureDatabaseTelemetry(): void
    {
        $slowQueryMs = (int) env('DB_SLOW_QUERY_MS', 1000);
        if ($slowQueryMs <= 0) {
            return;
        }

        DB::whenQueryingForLongerThan($slowQueryMs, function (Connection $connection, $event): void {
            Log::channel('json_structured')->warning('Slow database lifecycle detected', [
                'connection' => $connection->getName(),
                'driver' => $connection->getDriverName(),
                'elapsed_ms' => $event->time ?? null,
            ]);
        });
    }

    private function configureRateLimiting(): void
    {
        $tooManyRequests = function (string $limiterName) {
            return function (Request $request, array $headers) use ($limiterName) {
                $channel = config('logging.channels.security') ? 'security' : config('logging.default');
                Log::channel($channel)->warning('API rate limit exceeded', [
                    'limiter' => $limiterName,
                    'ip' => $request->ip(),
                    'path' => $request->path(),
                    'method' => $request->method(),
                    'user_id' => $request->user()?->id,
                ]);

                return response()->json([
                    'message' => 'Terlalu banyak permintaan. Silakan coba lagi setelah jeda singkat.',
                    'error' => 'TOO_MANY_REQUESTS',
                    'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                ], 429, $headers);
            };
        };

        RateLimiter::for('auth-login', function (Request $request) use ($tooManyRequests) {
            $email = strtolower(trim((string) $request->input('email', '')));
            $key = $email !== '' ? "{$email}|{$request->ip()}" : (string) $request->ip();

            return Limit::perMinute((int) env('RATE_LIMIT_AUTH_PER_MIN', 10))
                ->by($key)
                ->response($tooManyRequests('auth-login'));
        });

        RateLimiter::for('bank-import', function (Request $request) use ($tooManyRequests) {
            $key = $request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip();

            return Limit::perMinute((int) env('RATE_LIMIT_IMPORT_PER_MIN', 15))
                ->by($key)
                ->response($tooManyRequests('bank-import'));
        });

        RateLimiter::for('report-export', function (Request $request) use ($tooManyRequests) {
            $key = $request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip();

            return Limit::perMinute((int) env('RATE_LIMIT_EXPORT_PER_MIN', 30))
                ->by($key)
                ->response($tooManyRequests('report-export'));
        });

        RateLimiter::for('batch-mutation', function (Request $request) use ($tooManyRequests) {
            $key = $request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip();

            return Limit::perMinute((int) env('RATE_LIMIT_BATCH_PER_MIN', 20))
                ->by($key)
                ->response($tooManyRequests('batch-mutation'));
        });
    }
}
