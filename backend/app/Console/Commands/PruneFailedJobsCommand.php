<?php

namespace App\Console\Commands;

use App\Domain\Audit\Services\AuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PruneFailedJobsCommand extends Command
{
    protected $signature = 'maarif:queue:prune-failed
        {--hours=168 : Hapus failed_jobs yang lebih tua dari N jam (default 168 jam / 7 hari)}
        {--dry-run : Simulasikan jumlah yang akan dihapus tanpa memodifikasi database}
        {--json : Cetak output dalam format JSON}';

    protected $description = 'Memangkas entri failed_jobs yang melewati batas retensi dengan pencatatan audit sistem.';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subHours($hours);

        if (! Schema::hasTable('failed_jobs')) {
            $this->error('Tabel failed_jobs tidak ditemukan.');

            return self::FAILURE;
        }

        $eligibleCount = (int) DB::table('failed_jobs')
            ->where('failed_at', '<', $cutoff)
            ->count();

        $deletedCount = 0;
        if (! $dryRun && $eligibleCount > 0) {
            $deletedCount = (int) DB::table('failed_jobs')
                ->where('failed_at', '<', $cutoff)
                ->delete();

            Log::channel('jobs')->info('Pruned expired failed jobs', [
                'hours' => $hours,
                'cutoff' => $cutoff->toIso8601String(),
                'deleted_count' => $deletedCount,
            ]);

            AuditService::logSystem(
                action: 'QUEUE_FAILED_JOBS_PRUNED',
                modelType: 'failed_jobs',
                newValues: [
                    'hours' => $hours,
                    'cutoff' => $cutoff->toIso8601String(),
                    'deleted_count' => $deletedCount,
                ],
                notes: "Pemangkasan {$deletedCount} entri failed_jobs lebih tua dari {$hours} jam."
            );
        }

        $result = [
            'dry_run' => $dryRun,
            'retention_hours' => $hours,
            'cutoff' => $cutoff->toIso8601String(),
            'eligible_count' => $eligibleCount,
            'deleted_count' => $deletedCount,
            'remaining_count' => (int) DB::table('failed_jobs')->count(),
        ];

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $mode = $dryRun ? '[DRY-RUN]' : '[APPLIED]';
            $this->info("{$mode} failed_jobs eligible={$eligibleCount}, deleted={$deletedCount}, remaining={$result['remaining_count']}.");
        }

        return self::SUCCESS;
    }
}
