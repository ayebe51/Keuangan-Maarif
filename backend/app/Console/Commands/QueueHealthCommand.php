<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class QueueHealthCommand extends Command
{
    protected $signature = 'maarif:queue:health
        {--max-failed=0 : Batas maksimum failed_jobs sebelum status menjadi degraded/gagal}
        {--max-pending=1000 : Batas maksimum pending jobs sebelum status menjadi degraded/gagal}
        {--stale-minutes=30 : Ambang usia job pending (menit) yang dianggap macet}
        {--json : Cetak output dalam format JSON}';

    protected $description = 'Memeriksa kesehatan antrean background job (jobs, failed_jobs, job_batches).';

    public function handle(): int
    {
        $maxFailed = max(0, (int) $this->option('max-failed'));
        $maxPending = max(0, (int) $this->option('max-pending'));
        $staleMinutes = max(1, (int) $this->option('stale-minutes'));

        $pendingCount = Schema::hasTable('jobs') ? (int) DB::table('jobs')->count() : 0;
        $reservedCount = Schema::hasTable('jobs') ? (int) DB::table('jobs')->whereNotNull('reserved_at')->count() : 0;
        $oldestCreatedAt = Schema::hasTable('jobs') ? DB::table('jobs')->min('created_at') : null;
        $oldestAgeMinutes = $oldestCreatedAt !== null
            ? round(max(0, (time() - (int) $oldestCreatedAt) / 60), 2)
            : 0.0;

        $failedCount = Schema::hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->count() : 0;
        $recentFailed = [];
        if ($failedCount > 0 && Schema::hasTable('failed_jobs')) {
            $recentFailed = DB::table('failed_jobs')
                ->orderByDesc('id')
                ->limit(5)
                ->get(['uuid', 'connection', 'queue', 'failed_at', 'exception'])
                ->map(fn ($row) => [
                    'uuid' => (string) $row->uuid,
                    'connection' => (string) $row->connection,
                    'queue' => (string) $row->queue,
                    'failed_at' => (string) $row->failed_at,
                    'error_summary' => mb_substr(strtok((string) $row->exception, "\n") ?: '', 0, 180),
                ])
                ->all();
        }

        $failedBatches = Schema::hasTable('job_batches')
            ? (int) DB::table('job_batches')->where('failed_jobs', '>', 0)->count()
            : 0;

        $breaches = [];
        if ($failedCount > $maxFailed) {
            $breaches[] = "failed_jobs ({$failedCount}) melebihi ambang ({$maxFailed})";
        }
        if ($pendingCount > $maxPending) {
            $breaches[] = "pending_jobs ({$pendingCount}) melebihi ambang ({$maxPending})";
        }
        if ($pendingCount > 0 && $oldestAgeMinutes > $staleMinutes) {
            $breaches[] = "job tertua ({$oldestAgeMinutes} mnt) melebihi ambang stale ({$staleMinutes} mnt)";
        }

        $healthy = empty($breaches);
        $report = [
            'status' => $healthy ? 'healthy' : 'unhealthy',
            'connection' => (string) config('queue.default'),
            'checked_at' => now()->toIso8601String(),
            'metrics' => [
                'pending_jobs' => $pendingCount,
                'reserved_jobs' => $reservedCount,
                'oldest_pending_minutes' => $oldestAgeMinutes,
                'failed_jobs' => $failedCount,
                'failed_batches' => $failedBatches,
            ],
            'thresholds' => [
                'max_failed' => $maxFailed,
                'max_pending' => $maxPending,
                'stale_minutes' => $staleMinutes,
            ],
            'breaches' => $breaches,
            'recent_failed' => $recentFailed,
        ];

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('Queue Health Status: '.strtoupper($report['status'])." (pending={$pendingCount}, failed={$failedCount})");
            foreach ($breaches as $breach) {
                $this->error(' - '.$breach);
            }
        }

        return $healthy ? self::SUCCESS : self::FAILURE;
    }
}
