<?php

namespace App\Domain\Operations\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class PostgresBackupService
{
    public function resolveBinary(string $binaryName): string
    {
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $exe = $isWindows && ! str_ends_with(strtolower($binaryName), '.exe')
            ? $binaryName.'.exe'
            : $binaryName;

        $configuredDir = trim((string) config('backup.pg_bin_dir', ''));
        if ($configuredDir !== '') {
            $candidate = rtrim($configuredDir, '\\/').DIRECTORY_SEPARATOR.$exe;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        $finder = new ExecutableFinder;
        $found = $finder->find($binaryName);
        if ($found !== null && is_file($found)) {
            return $found;
        }

        if ($isWindows) {
            foreach (['16', '17', '15', '14'] as $version) {
                $candidate = "C:\\Program Files\\PostgreSQL\\{$version}\\bin\\{$exe}";
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        throw new RuntimeException("Binary PostgreSQL '{$binaryName}' tidak ditemukan di PATH maupun konfigurasi PG_BIN_DIR.");
    }

    /**
     * Execute pg_dump (custom format) with SHA-256 sidecar and JSON metadata manifest.
     *
     * @return array<string, mixed>
     */
    public function createBackup(?string $database = null, ?string $backupDir = null, ?string $label = null): array
    {
        $pgConfig = (array) config('database.connections.pgsql', []);
        $dbName = trim((string) ($database ?? $pgConfig['database'] ?? ''));
        if ($dbName === '') {
            throw new RuntimeException('Nama database PostgreSQL target backup tidak valid.');
        }

        $targetDir = rtrim($backupDir ?? (string) config('backup.directory', storage_path('app/private/backups/postgresql')), '\\/');
        if (! is_dir($targetDir) && ! mkdir($targetDir, 0750, true) && ! is_dir($targetDir)) {
            throw new RuntimeException("Gagal membuat direktori backup: {$targetDir}");
        }

        $pgDump = $this->resolveBinary('pg_dump');
        $timestamp = CarbonImmutable::now()->format('Ymd_His');
        $safeLabel = $label ? '_'.preg_replace('/[^a-zA-Z0-9_-]/', '', $label) : '';
        $baseName = sprintf('%s_%s%s', preg_replace('/[^a-zA-Z0-9_-]/', '_', $dbName), $timestamp, $safeLabel);

        $dumpPath = $targetDir.DIRECTORY_SEPARATOR.$baseName.'.dump';
        $shaPath = $targetDir.DIRECTORY_SEPARATOR.$baseName.'.sha256';
        $manifestPath = $targetDir.DIRECTORY_SEPARATOR.$baseName.'.manifest.json';

        $startedAt = microtime(true);
        $host = (string) ($pgConfig['host'] ?? '127.0.0.1');
        $port = (string) ($pgConfig['port'] ?? '5432');
        $username = (string) ($pgConfig['username'] ?? 'postgres');
        $password = (string) ($pgConfig['password'] ?? '');

        $process = new Process([
            $pgDump,
            '--format=custom',
            '--no-owner',
            '--no-privileges',
            '--compress=6',
            '--host='.$host,
            '--port='.$port,
            '--username='.$username,
            '--file='.$dumpPath,
            $dbName,
        ]);
        $process->setTimeout((float) config('backup.timeout_seconds', 300));
        $process->run(null, $this->buildPgEnv($password));

        if (! $process->isSuccessful()) {
            if (is_file($dumpPath)) {
                @unlink($dumpPath);
            }
            $err = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new RuntimeException("pg_dump gagal untuk database '{$dbName}': {$err}");
        }

        if (! is_file($dumpPath) || (int) filesize($dumpPath) <= 0) {
            throw new RuntimeException("File dump '{$dumpPath}' kosong atau gagal ditulis.");
        }

        $sha256 = (string) hash_file('sha256', $dumpPath);
        $sizeBytes = (int) filesize($dumpPath);
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        file_put_contents($shaPath, "{$sha256}  ".basename($dumpPath)."\n");

        $metadata = $this->collectDatabaseMetadata($dbName);
        $manifest = [
            'schema_version' => '1.0',
            'database' => $dbName,
            'created_at' => CarbonImmutable::now()->toIso8601String(),
            'filename' => basename($dumpPath),
            'sha256' => $sha256,
            'size_bytes' => $sizeBytes,
            'duration_ms' => $durationMs,
            'format' => 'postgresql_custom',
            'metadata' => $metadata,
        ];

        file_put_contents(
            $manifestPath,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"
        );

        Log::channel('jobs')->info('PostgreSQL backup created', [
            'database' => $dbName,
            'filename' => basename($dumpPath),
            'size_bytes' => $sizeBytes,
            'sha256' => $sha256,
            'duration_ms' => $durationMs,
        ]);

        return [
            'dump_path' => $dumpPath,
            'sha256_path' => $shaPath,
            'manifest_path' => $manifestPath,
            'manifest' => $manifest,
        ];
    }

    /**
     * Verify dump file integrity against both sidecar .sha256 and .manifest.json.
     *
     * @return array{valid: bool, reason: string, sha256: ?string, manifest: ?array<string, mixed>}
     */
    public function verifyBackup(string $dumpPath): array
    {
        if (! is_file($dumpPath) || ! is_readable($dumpPath)) {
            return ['valid' => false, 'reason' => 'File dump tidak ditemukan atau tidak dapat dibaca.', 'sha256' => null, 'manifest' => null];
        }

        $base = preg_replace('/\.dump$/i', '', $dumpPath);
        $shaPath = $base.'.sha256';
        $manifestPath = $base.'.manifest.json';

        if (! is_file($shaPath) || ! is_file($manifestPath)) {
            return ['valid' => false, 'reason' => 'File sidecar .sha256 atau .manifest.json tidak lengkap.', 'sha256' => null, 'manifest' => null];
        }

        $actualHash = (string) hash_file('sha256', $dumpPath);
        $shaLine = trim((string) file_get_contents($shaPath));
        $expectedShaFile = strtolower(trim(explode(' ', $shaLine)[0] ?? ''));

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest) || empty($manifest['sha256'])) {
            return ['valid' => false, 'reason' => 'Manifest JSON tidak valid atau korup.', 'sha256' => $actualHash, 'manifest' => null];
        }

        $expectedManifestHash = strtolower((string) $manifest['sha256']);
        if (! hash_equals($expectedShaFile, strtolower($actualHash)) || ! hash_equals($expectedManifestHash, strtolower($actualHash))) {
            return [
                'valid' => false,
                'reason' => 'SHA-256 checksum mismatch: file backup kemungkinan rusak atau dimodifikasi.',
                'sha256' => $actualHash,
                'manifest' => $manifest,
            ];
        }

        return [
            'valid' => true,
            'reason' => 'Checksum SHA-256 cocok dengan sidecar dan manifest.',
            'sha256' => $actualHash,
            'manifest' => $manifest,
        ];
    }

    /**
     * Apply Grandfather-Father-Son (GFS) backup retention policy.
     *
     * @return array{dry_run: bool, scanned: int, kept: array<int, string>, pruned: array<int, string>}
     */
    public function pruneBackups(
        ?string $backupDir = null,
        ?int $dailyDays = null,
        ?int $weeklyWeeks = null,
        ?int $monthlyMonths = null,
        ?int $minKeep = null,
        bool $dryRun = false,
        ?CarbonInterface $now = null
    ): array {
        $targetDir = rtrim($backupDir ?? (string) config('backup.directory', storage_path('app/private/backups/postgresql')), '\\/');
        if (! is_dir($targetDir)) {
            return ['dry_run' => $dryRun, 'scanned' => 0, 'kept' => [], 'pruned' => []];
        }

        $dailyDays ??= (int) config('backup.retention.daily_days', 14);
        $weeklyWeeks ??= (int) config('backup.retention.weekly_weeks', 8);
        $monthlyMonths ??= (int) config('backup.retention.monthly_months', 12);
        $minKeep ??= (int) config('backup.retention.min_keep', 3);
        $refNow = $now ? CarbonImmutable::instance($now) : CarbonImmutable::now();

        $dumpFiles = glob($targetDir.DIRECTORY_SEPARATOR.'*.dump') ?: [];
        $entries = [];
        foreach ($dumpFiles as $dumpPath) {
            $base = preg_replace('/\.dump$/i', '', $dumpPath);
            $manifestPath = $base.'.manifest.json';
            $createdAt = null;
            if (is_file($manifestPath)) {
                $decoded = json_decode((string) file_get_contents($manifestPath), true);
                if (is_array($decoded) && ! empty($decoded['created_at'])) {
                    try {
                        $createdAt = CarbonImmutable::parse((string) $decoded['created_at']);
                    } catch (Throwable) {
                        $createdAt = null;
                    }
                }
            }
            $createdAt ??= CarbonImmutable::createFromTimestamp((int) filemtime($dumpPath));
            $entries[] = [
                'dump' => $dumpPath,
                'sha256' => $base.'.sha256',
                'manifest' => $manifestPath,
                'filename' => basename($dumpPath),
                'created_at' => $createdAt,
            ];
        }

        usort($entries, fn (array $a, array $b) => $b['created_at']->getTimestamp() <=> $a['created_at']->getTimestamp());

        $dailyCutoff = $refNow->startOfDay()->subDays(max(0, $dailyDays));
        $weeklyCutoff = $refNow->startOfDay()->subWeeks(max(0, $weeklyWeeks));
        $monthlyCutoff = $refNow->startOfDay()->subMonths(max(0, $monthlyMonths));

        $keptWeeks = [];
        $keptMonths = [];
        $kept = [];
        $pruned = [];

        foreach ($entries as $index => $entry) {
            /** @var CarbonImmutable $dt */
            $dt = $entry['created_at'];
            $keep = false;

            if ($index < max(1, $minKeep)) {
                $keep = true;
            } elseif ($dt->greaterThanOrEqualTo($dailyCutoff)) {
                $keep = true;
            } elseif ($dt->isSunday() && $dt->greaterThanOrEqualTo($weeklyCutoff)) {
                $weekKey = $dt->format('o-W');
                if (! isset($keptWeeks[$weekKey])) {
                    $keptWeeks[$weekKey] = true;
                    $keep = true;
                }
            } elseif ($dt->day === 1 && $dt->greaterThanOrEqualTo($monthlyCutoff)) {
                $monthKey = $dt->format('Y-m');
                if (! isset($keptMonths[$monthKey])) {
                    $keptMonths[$monthKey] = true;
                    $keep = true;
                }
            }

            if ($keep) {
                $kept[] = $entry['filename'];
            } else {
                $pruned[] = $entry['filename'];
                if (! $dryRun) {
                    foreach ([$entry['dump'], $entry['sha256'], $entry['manifest']] as $artifact) {
                        if (is_file($artifact)) {
                            @unlink($artifact);
                        }
                    }
                }
            }
        }

        if (! $dryRun && ! empty($pruned)) {
            Log::channel('jobs')->info('Pruned expired PostgreSQL backups', [
                'directory' => $targetDir,
                'pruned_count' => count($pruned),
                'kept_count' => count($kept),
            ]);
        }

        return [
            'dry_run' => $dryRun,
            'scanned' => count($entries),
            'kept' => $kept,
            'pruned' => $pruned,
        ];
    }

    /**
     * Build environment array for child PostgreSQL client processes without exposing passwords in CLI args.
     *
     * @return array<string, string>
     */
    public function buildPgEnv(string $password): array
    {
        $env = [];
        foreach (getenv() as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $env[$k] = $v;
            }
        }
        if ($password !== '') {
            $env['PGPASSWORD'] = $password;
        }

        return $env;
    }

    /**
     * Collect read-only schema & record count snapshot for manifest verification.
     *
     * @return array<string, mixed>
     */
    private function collectDatabaseMetadata(string $dbName): array
    {
        $prevDb = config('database.connections.pgsql.database');
        try {
            Config::set('database.connections.pgsql.database', $dbName);
            DB::purge('pgsql');
            $conn = DB::connection('pgsql');

            $triggersCount = (int) ($conn->selectOne(
                "SELECT COUNT(*) AS cnt FROM pg_trigger t JOIN pg_class cl ON t.tgrelid = cl.oid JOIN pg_namespace n ON cl.relnamespace = n.oid WHERE n.nspname = 'public' AND NOT t.tgisinternal AND t.tgenabled = 'O'"
            )->cnt ?? 0);

            $checksCount = (int) ($conn->selectOne(
                "SELECT COUNT(*) AS cnt FROM pg_constraint con JOIN pg_namespace n ON con.connamespace = n.oid WHERE n.nspname = 'public' AND con.contype = 'c'"
            )->cnt ?? 0);

            return [
                'migrations_count' => (int) $conn->table('migrations')->count(),
                'organizations_count' => (int) $conn->table('organizations')->count(),
                'journal_entries_count' => (int) $conn->table('journal_entries')->count(),
                'enabled_triggers_count' => $triggersCount,
                'check_constraints_count' => $checksCount,
            ];
        } catch (Throwable) {
            return [];
        } finally {
            Config::set('database.connections.pgsql.database', $prevDb);
            DB::purge('pgsql');
        }
    }
}
