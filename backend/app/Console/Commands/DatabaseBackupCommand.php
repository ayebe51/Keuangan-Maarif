<?php

namespace App\Console\Commands;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Operations\Services\PostgresBackupService;
use Illuminate\Console\Command;
use Throwable;

class DatabaseBackupCommand extends Command
{
    protected $signature = 'maarif:db:backup
        {--database= : Nama database PostgreSQL target (default DB_DATABASE pgsql)}
        {--dir= : Direktori tujuan penyimpanan backup}
        {--label= : Label opsional untuk nama file backup}
        {--verify-only= : Verifikasi checksum SHA-256 & manifest dari file .dump eksisting tanpa membuat backup baru}
        {--prune : Jalankan pemangkasan retensi GFS setelah backup}
        {--dry-run : Simulasi pruning tanpa menghapus file}
        {--keep-days= : Override retensi harian (hari)}
        {--min-keep= : Override jumlah minimum backup terbaru yang selalu dipertahankan}
        {--no-audit : Lewati pencatatan ke audit_logs (untuk pengujian terisolasi)}
        {--json : Cetak output dalam format JSON}';

    protected $description = 'Menjalankan backup otomatis PostgreSQL (pg_dump custom format + SHA-256 + manifest) dan kebijakan retensi GFS.';

    public function handle(PostgresBackupService $backupService): int
    {
        $verifyOnlyPath = trim((string) ($this->option('verify-only') ?? ''));
        if ($verifyOnlyPath !== '') {
            $check = $backupService->verifyBackup($verifyOnlyPath);
            if ((bool) $this->option('json')) {
                $this->line((string) json_encode($check, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                $check['valid'] ? $this->info($check['reason']) : $this->error($check['reason']);
            }

            return $check['valid'] ? self::SUCCESS : self::FAILURE;
        }

        $database = $this->option('database') ? (string) $this->option('database') : null;
        $dir = $this->option('dir') ? (string) $this->option('dir') : null;
        $label = $this->option('label') ? (string) $this->option('label') : null;

        try {
            $created = $backupService->createBackup($database, $dir, $label);
            $verification = $backupService->verifyBackup($created['dump_path']);

            if (! $verification['valid']) {
                $this->error('Verifikasi pasca-backup gagal: '.$verification['reason']);

                return self::FAILURE;
            }

            $pruneResult = null;
            if ((bool) $this->option('prune')) {
                $pruneResult = $backupService->pruneBackups(
                    backupDir: $dir,
                    dailyDays: $this->option('keep-days') !== null ? (int) $this->option('keep-days') : null,
                    minKeep: $this->option('min-keep') !== null ? (int) $this->option('min-keep') : null,
                    dryRun: (bool) $this->option('dry-run')
                );
            }

            if (! (bool) $this->option('no-audit')) {
                try {
                    AuditService::logSystem(
                        action: 'DATABASE_BACKUP_CREATED',
                        modelType: 'postgresql_backup',
                        newValues: [
                            'database' => $created['manifest']['database'],
                            'filename' => $created['manifest']['filename'],
                            'size_bytes' => $created['manifest']['size_bytes'],
                            'sha256' => $created['manifest']['sha256'],
                            'pruned_count' => $pruneResult ? count($pruneResult['pruned']) : 0,
                        ],
                        notes: 'Automated PostgreSQL backup berhasil dan terverifikasi SHA-256.'
                    );
                } catch (Throwable) {
                    // Non-fatal if running outside standard DB audit context
                }
            }

            $payload = [
                'status' => 'ok',
                'dump_path' => $created['dump_path'],
                'sha256_path' => $created['sha256_path'],
                'manifest_path' => $created['manifest_path'],
                'manifest' => $created['manifest'],
                'verified' => $verification['valid'],
                'prune' => $pruneResult,
            ];

            if ((bool) $this->option('json')) {
                $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                $this->info("Backup selesai: {$created['dump_path']} ({$created['manifest']['size_bytes']} bytes, SHA-256 valid).");
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Backup PostgreSQL gagal: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
