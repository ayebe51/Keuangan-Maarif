<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Operations\Services\PostgresRestoreDrillService;
use Illuminate\Console\Command;
use Throwable;

class DatabaseRestoreDrillCommand extends Command
{
    protected $signature = 'maarif:db:restore-drill
        {--dump= : Path file .dump PostgreSQL target uji restore (default: backup terbaru di BACKUP_DIR)}
        {--dir= : Direktori pencarian backup terbaru jika --dump tidak diisi}
        {--target-db= : Nama database sementara target drill (default: maarif_drill_<timestamp>_<hex>; menolak DB terproteksi)}
        {--no-audit : Lewati pencatatan ke audit_logs (untuk pengujian terisolasi)}
        {--json : Cetak output dalam format JSON}';

    protected $description = 'Menjalankan Mandatory PostgreSQL Restore Drill ke database sementara terisolasi, verifikasi integritas akuntansi & cleanup otomatis.';

    public function handle(PostgresRestoreDrillService $drillService): int
    {
        $dumpOption = trim((string) ($this->option('dump') ?? ''));
        $dirOption = $this->option('dir') ? (string) $this->option('dir') : null;
        $targetDbOption = $this->option('target-db') ? trim((string) $this->option('target-db')) : null;
        $noAudit = (bool) $this->option('no-audit');
        $asJson = (bool) $this->option('json');

        try {
            $dumpPath = $dumpOption !== ''
                ? $dumpOption
                : $drillService->findLatestBackup($dirOption);

            $report = $drillService->runRestoreDrill(
                dumpPath: $dumpPath,
                targetDatabase: $targetDbOption !== '' ? $targetDbOption : null,
                keepTempDb: false
            );

            $passed = $report['status'] === 'passed';

            if (! $noAudit) {
                $this->recordAudit(
                    action: $passed ? 'DATABASE_RESTORE_DRILL_PASSED' : 'DATABASE_RESTORE_DRILL_FAILED',
                    payload: [
                        'source_database' => $report['source_database'],
                        'drill_database' => $report['drill_database'],
                        'checksum_sha256' => $report['checksum_sha256'],
                        'rto_ms' => $report['rto_ms'],
                        'all_checks_passed' => $report['all_checks_passed'],
                        'cleaned_up' => $report['cleaned_up'],
                    ],
                    notes: $passed
                        ? 'Mandatory PostgreSQL Restore Drill lulus seluruh cek skema, trigger, CHECK constraint, dan keseimbangan GL.'
                        : 'Mandatory PostgreSQL Restore Drill gagal pada satu atau lebih cek integritas.'
                );
            }

            if ($asJson) {
                $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } elseif ($passed) {
                $this->info(sprintf(
                    'Restore Drill PASS: %s -> %s (RTO %d ms, migrations=%d, triggers=%d, checks=%d, journals=%d, variance=%s, cleaned_up=true).',
                    $report['source_database'],
                    $report['drill_database'],
                    (int) $report['rto_ms'],
                    (int) ($report['audit']['migrations_count'] ?? 0),
                    (int) ($report['audit']['enabled_triggers_count'] ?? 0),
                    (int) ($report['audit']['check_constraints_count'] ?? 0),
                    (int) ($report['audit']['journal_entries_count'] ?? 0),
                    (string) ($report['audit']['trial_balance_variance'] ?? 'N/A')
                ));
            } else {
                $this->error('Restore Drill FAILED: satu atau lebih validasi integritas pasca-restore tidak lulus.');
            }

            return $passed ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            if (! $noAudit) {
                $this->recordAudit(
                    action: 'DATABASE_RESTORE_DRILL_FAILED',
                    payload: [
                        'dump' => $dumpOption !== '' ? $dumpOption : 'latest',
                        'target_db' => $targetDbOption,
                        'error' => $e->getMessage(),
                    ],
                    notes: 'PostgreSQL Restore Drill ditolak atau gagal dieksekusi.'
                );
            }

            if ($asJson) {
                $this->line((string) json_encode([
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                $this->error('Restore Drill gagal: '.$e->getMessage());
            }

            return self::FAILURE;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordAudit(string $action, array $payload, string $notes): void
    {
        try {
            AuditService::logSystem(
                action: $action,
                modelType: 'postgresql_restore_drill',
                newValues: $payload,
                notes: $notes
            );
        } catch (Throwable) {
            // Non-fatal when executed in isolated environments without an active audit DB context
        }
    }
}
