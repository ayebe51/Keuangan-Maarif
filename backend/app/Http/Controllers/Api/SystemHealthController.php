<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Organization\Services\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SystemHealthController extends Controller
{
    /**
     * Public minimal liveness check (no secrets, env values, or internal details leaked).
     * GET /api/v1/health
     */
    public function liveness(): JsonResponse
    {
        $dbHealthy = false;
        try {
            DB::select('SELECT 1');
            $dbHealthy = true;
        } catch (Throwable) {
            $dbHealthy = false;
        }

        return response()->json([
            'status' => $dbHealthy ? 'ok' : 'degraded',
            'service' => 'maarif-keuangan-api',
            'timestamp' => now()->toIso8601String(),
            'checks' => [
                'database' => $dbHealthy ? 'ok' : 'error',
            ],
        ], $dbHealthy ? 200 : 503);
    }

    /**
     * Authenticated readiness & operational telemetry snapshot for administrators/auditors.
     * GET /api/v1/admin/system-health
     */
    public function systemHealth(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || (! $user->isSuperAdmin() && ! $user->hasPermissionTo('audit.view'))) {
            return response()->json([
                'message' => 'Akses ditolak: izin audit.view atau peran SUPER_ADMIN diperlukan untuk memantau kesehatan sistem.',
                'error' => 'FORBIDDEN',
            ], 403);
        }

        $dbStatus = 'ok';
        $dbLatencyMs = null;
        $migrationsCount = 0;

        try {
            $start = microtime(true);
            DB::select('SELECT 1');
            $dbLatencyMs = round((microtime(true) - $start) * 1000, 2);
            if (Schema::hasTable('migrations')) {
                $migrationsCount = (int) DB::table('migrations')->count();
            }
        } catch (Throwable) {
            $dbStatus = 'error';
        }

        $pendingJobs = 0;
        $failedJobs = 0;
        try {
            if (Schema::hasTable('jobs')) {
                $pendingJobs = (int) DB::table('jobs')->count();
            }
            if (Schema::hasTable('failed_jobs')) {
                $failedJobs = (int) DB::table('failed_jobs')->count();
            }
        } catch (Throwable) {
            // Keep zeros if queue tables are unavailable
        }

        $logsDir = storage_path('logs');
        $backupsDir = storage_path('app/private/backups/postgresql');
        $logsWritable = is_dir($logsDir) && is_writable($logsDir);
        $backupsDirReady = is_dir($backupsDir)
            ? is_writable($backupsDir)
            : (is_dir(storage_path('app/private')) && is_writable(storage_path('app/private')));

        $activeOrgId = TenantContext::hasTenant()
            ? (int) TenantContext::getTenantId()
            : ($user->organization_id ? (int) $user->organization_id : null);

        $openPeriodsCount = 0;
        $currentPeriod = null;
        if ($dbStatus === 'ok' && Schema::hasTable('fiscal_periods')) {
            $periodQuery = FiscalPeriod::withoutGlobalScopes()->where('status', FiscalPeriod::STATUS_OPEN);
            if ($activeOrgId !== null) {
                $periodQuery->where('organization_id', $activeOrgId);
            }
            $openPeriodsCount = (int) (clone $periodQuery)->count();
            $current = (clone $periodQuery)->where('is_current', true)->first(['code', 'name', 'status']);
            if ($current) {
                $currentPeriod = [
                    'code' => $current->code,
                    'name' => $current->name,
                    'status' => $current->status,
                ];
            }
        }

        $overallOk = $dbStatus === 'ok' && $logsWritable;

        return response()->json([
            'status' => $overallOk ? 'ok' : 'degraded',
            'timestamp' => now()->toIso8601String(),
            'runtime' => [
                'app_env' => app()->environment(),
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
            ],
            'database' => [
                'driver' => DB::getDriverName(),
                'status' => $dbStatus,
                'latency_ms' => $dbLatencyMs,
                'migrations_count' => $migrationsCount,
            ],
            'storage' => [
                'logs_writable' => $logsWritable,
                'backups_dir_ready' => $backupsDirReady,
            ],
            'queue' => [
                'connection' => (string) config('queue.default'),
                'pending_jobs_count' => $pendingJobs,
                'failed_jobs_count' => $failedJobs,
            ],
            'accounting' => [
                'active_organization_id' => $activeOrgId,
                'open_fiscal_periods_count' => $openPeriodsCount,
                'current_fiscal_period' => $currentPeriod,
            ],
        ], $overallOk ? 200 : 503);
    }
}
