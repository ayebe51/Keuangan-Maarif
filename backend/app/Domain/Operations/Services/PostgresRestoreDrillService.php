<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Accounting\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class PostgresRestoreDrillService
{
    public function __construct(
        private readonly PostgresBackupService $backupService
    ) {}

    /**
     * Locate the newest PostgreSQL .dump backup artifact in the configured backup directory.
     */
    public function findLatestBackup(?string $backupDir = null): string
    {
        $targetDir = rtrim($backupDir ?? (string) config('backup.directory', storage_path('app/private/backups/postgresql')), '\\/');
        if (! is_dir($targetDir)) {
            throw new RuntimeException("Direktori backup tidak ditemukan: {$targetDir}");
        }

        $dumpFiles = glob($targetDir.DIRECTORY_SEPARATOR.'*.dump') ?: [];
        if ($dumpFiles === []) {
            throw new RuntimeException("Tidak ada file backup (.dump) ditemukan di: {$targetDir}");
        }

        usort($dumpFiles, function (string $a, string $b): int {
            $tsA = $this->extractBackupTimestamp($a);
            $tsB = $this->extractBackupTimestamp($b);

            return $tsB <=> $tsA;
        });

        return $dumpFiles[0];
    }

    /**
     * Run a mandatory isolated PostgreSQL restore drill and post-restore accounting integrity audit.
     *
     * Guarantees:
     * 1. Rejects any corrupted/tampered dump via SHA-256 BEFORE touching PostgreSQL (PH-P15-14).
     * 2. Refuses to target protected databases (maarif_keuangan, maarif_keuangan_test, postgres, template*).
     * 3. Always drops the temporary drill database in finally (unless $keepTempDb is explicitly true).
     *
     * @return array<string, mixed>
     */
    public function runRestoreDrill(string $dumpPath, ?string $targetDatabase = null, bool $keepTempDb = false): array
    {
        $drillStartedAt = microtime(true);

        // Step 1: Mandatory pre-restore checksum & manifest verification (PH-P15-14)
        $verification = $this->backupService->verifyBackup($dumpPath);
        if (! $verification['valid']) {
            Log::channel('security')->warning('PostgreSQL restore drill rejected invalid backup', [
                'dump_path' => $dumpPath,
                'reason' => $verification['reason'],
                'sha256' => $verification['sha256'],
            ]);

            throw new RuntimeException('Verifikasi integritas backup gagal sebelum restore: '.$verification['reason']);
        }

        $manifest = is_array($verification['manifest']) ? $verification['manifest'] : [];
        $drillDb = $targetDatabase !== null && trim($targetDatabase) !== ''
            ? trim($targetDatabase)
            : 'maarif_drill_'.CarbonImmutable::now()->format('YmdHis').'_'.bin2hex(random_bytes(3));

        // Step 2: Enforce strict protected-database deny-list
        $this->assertSafeDrillDatabaseName($drillDb);

        $pgConfig = (array) config('database.connections.pgsql', []);
        $host = (string) ($pgConfig['host'] ?? '127.0.0.1');
        $port = (string) ($pgConfig['port'] ?? '5432');
        $username = (string) ($pgConfig['username'] ?? 'postgres');
        $password = (string) ($pgConfig['password'] ?? '');
        $timeout = (int) config('backup.timeout_seconds', 300);

        $psql = $this->backupService->resolveBinary('psql');
        $pgRestore = $this->backupService->resolveBinary('pg_restore');
        $env = $this->backupService->buildPgEnv($password);

        $dbCreated = false;
        $cleanedUp = false;
        $rtoMs = 0;
        $audit = [];
        $checks = [];
        $allChecksPassed = false;

        try {
            // Step 3: Create isolated temporary drill database
            $this->runPsqlCommand(
                psql: $psql,
                host: $host,
                port: $port,
                username: $username,
                dbname: 'postgres',
                sql: sprintf('CREATE DATABASE "%s" ENCODING \'UTF8\';', $drillDb),
                env: $env,
                timeout: $timeout
            );
            $dbCreated = true;

            // Step 4: Execute pg_restore and measure actual RTO
            $restoreStartedAt = microtime(true);
            $restoreProcess = new Process([
                $pgRestore,
                '--no-owner',
                '--no-privileges',
                '--exit-on-error',
                '--host='.$host,
                '--port='.$port,
                '--username='.$username,
                '--dbname='.$drillDb,
                $dumpPath,
            ]);
            $restoreProcess->setTimeout($timeout);
            $restoreProcess->run(null, $env);
            $rtoMs = (int) round((microtime(true) - $restoreStartedAt) * 1000);

            if (! $restoreProcess->isSuccessful()) {
                $err = trim($restoreProcess->getErrorOutput() ?: $restoreProcess->getOutput());
                throw new RuntimeException("pg_restore gagal ke database drill '{$drillDb}': {$err}");
            }

            // Step 5: Post-restore schema, trigger, CHECK constraint, and accounting tie-out audit (PH-P15-13)
            $audit = $this->auditRestoredDatabase($drillDb);
            $checks = $this->evaluateIntegrityChecks($audit, $manifest);
            $allChecksPassed = ! in_array(false, $checks, true);
        } finally {
            // Step 6: Unconditional cleanup of temporary drill database
            if ($dbCreated && ! $keepTempDb) {
                DB::purge('pgsql');
                $cleanedUp = $this->dropDrillDatabase($psql, $host, $port, $username, $drillDb, $env, $timeout);
            }
        }

        $totalDurationMs = (int) round((microtime(true) - $drillStartedAt) * 1000);
        $status = ($allChecksPassed && ($keepTempDb || $cleanedUp)) ? 'passed' : 'failed';

        $report = [
            'status' => $status,
            'dump_path' => $dumpPath,
            'source_database' => (string) ($manifest['database'] ?? 'unknown'),
            'drill_database' => $drillDb,
            'checksum_sha256' => $verification['sha256'],
            'rpo_reference_created_at' => (string) ($manifest['created_at'] ?? ''),
            'rto_ms' => $rtoMs,
            'total_duration_ms' => $totalDurationMs,
            'audit' => $audit,
            'checks' => $checks,
            'all_checks_passed' => $allChecksPassed,
            'cleaned_up' => $cleanedUp,
            'executed_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        $logContext = [
            'status' => $status,
            'source_database' => $report['source_database'],
            'drill_database' => $drillDb,
            'rto_ms' => $rtoMs,
            'total_duration_ms' => $totalDurationMs,
            'all_checks_passed' => $allChecksPassed,
            'cleaned_up' => $cleanedUp,
            'checks' => $checks,
        ];

        if ($status === 'passed') {
            Log::channel('jobs')->info('PostgreSQL restore drill passed', $logContext);
        } else {
            Log::channel('jobs')->error('PostgreSQL restore drill failed', $logContext);
        }

        return $report;
    }

    /**
     * Check whether a given database currently exists in PostgreSQL pg_database.
     */
    public function databaseExists(string $databaseName): bool
    {
        $this->assertValidIdentifier($databaseName);

        $pgConfig = (array) config('database.connections.pgsql', []);
        $psql = $this->backupService->resolveBinary('psql');
        $env = $this->backupService->buildPgEnv((string) ($pgConfig['password'] ?? ''));

        $output = $this->runPsqlCommand(
            psql: $psql,
            host: (string) ($pgConfig['host'] ?? '127.0.0.1'),
            port: (string) ($pgConfig['port'] ?? '5432'),
            username: (string) ($pgConfig['username'] ?? 'postgres'),
            dbname: 'postgres',
            sql: sprintf("SELECT COUNT(*) FROM pg_database WHERE datname = '%s';", $databaseName),
            env: $env,
            timeout: 30,
            tuplesOnly: true
        );

        return trim($output) !== '' && (int) trim($output) > 0;
    }

    /**
     * Reject any target database that is protected or has an unsafe identifier.
     */
    public function assertSafeDrillDatabaseName(string $dbName): void
    {
        $this->assertValidIdentifier($dbName);

        $protected = array_unique(array_filter([
            'maarif_keuangan',
            'maarif_keuangan_test',
            'postgres',
            'template0',
            'template1',
            strtolower((string) config('database.connections.pgsql.database', '')),
            strtolower((string) env('PG_TEST_DATABASE', 'maarif_keuangan_test')),
        ]));

        if (in_array(strtolower($dbName), $protected, true)) {
            throw new RuntimeException("Target database '{$dbName}' dilindungi dan dilarang digunakan sebagai database restore drill.");
        }
    }

    private function assertValidIdentifier(string $identifier): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]{2,62}$/', $identifier)) {
            throw new RuntimeException("Nama database '{$identifier}' tidak valid. Gunakan huruf kecil, angka, dan underscore (3-63 karakter).");
        }
    }

    /**
     * Perform read-only schema & accounting integrity checks on the restored temporary database.
     *
     * @return array<string, mixed>
     */
    private function auditRestoredDatabase(string $drillDb): array
    {
        $prevDb = config('database.connections.pgsql.database');
        try {
            Config::set('database.connections.pgsql.database', $drillDb);
            DB::purge('pgsql');
            $conn = DB::connection('pgsql');

            $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
            $tablesCount = (int) ($conn->selectOne(
                "SELECT COUNT(*) AS cnt FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'"
            )->cnt ?? 0);

            $triggers = $conn->select(
                "SELECT tgrelid::regclass::text AS tbl, tgname, tgenabled FROM pg_trigger t JOIN pg_class cl ON t.tgrelid = cl.oid JOIN pg_namespace n ON cl.relnamespace = n.oid WHERE n.nspname = 'public' AND NOT t.tgisinternal ORDER BY tbl, tgname"
            );
            $enabledTriggersCount = count(array_filter($triggers, fn (object $t) => $t->tgenabled === 'O'));
            $disabledTriggersCount = count($triggers) - $enabledTriggersCount;

            $checksCount = (int) ($conn->selectOne(
                "SELECT COUNT(*) AS cnt FROM pg_constraint con JOIN pg_namespace n ON con.connamespace = n.oid WHERE n.nspname = 'public' AND con.contype = 'c'"
            )->cnt ?? 0);

            $migrationsCount = (int) $conn->table('migrations')->count();
            $orgCodes = $conn->table('organizations')->orderBy('code')->pluck('code')->all();
            $organizationsCount = count($orgCodes);
            $journalEntriesCount = (int) $conn->table('journal_entries')->count();
            $postedJournalEntriesCount = (int) $conn->table('journal_entries')->where('status', 'posted')->count();

            // Canonical BCMath/Money aggregate Debit vs Credit balance check across all posted journal lines
            $tbRow = $conn->selectOne(
                "SELECT COALESCE(SUM(jl.debit), 0)::text AS total_debit, COALESCE(SUM(jl.credit), 0)::text AS total_credit FROM journal_lines jl INNER JOIN journal_entries je ON je.id = jl.journal_entry_id WHERE je.status = 'posted'"
            );
            $totalDebit = Money::of((string) ($tbRow->total_debit ?? '0.00'))->getAmount();
            $totalCredit = Money::of((string) ($tbRow->total_credit ?? '0.00'))->getAmount();
            $trialBalanceVariance = bcsub($totalDebit, $totalCredit, 2);

            $julyPeriod = $conn->table('fiscal_periods')
                ->where('code', '2026-07')
                ->first(['code', 'status', 'is_current']);

            // Permanent R14/L3 exclusion check across restored accounting & bank tables
            $r14Needle = '%'.'RINCIAN'.' '.'MAKMUR'.'%';
            $r14Matches = 0;
            $r14Matches += (int) $conn->table('accounts')->whereRaw('UPPER(name) LIKE ?', [$r14Needle])->count();
            $r14Matches += (int) $conn->table('funds')->whereRaw('UPPER(name) LIKE ?', [$r14Needle])->count();
            $r14Matches += (int) $conn->table('bank_imports')->whereRaw('UPPER(filename) LIKE ?', [$r14Needle])->count();
            $r14Matches += (int) $conn->table('bank_transactions')->whereRaw('UPPER(COALESCE(description, \'\')) LIKE ?', [$r14Needle])->count();

            return [
                'current_database' => $currentDb,
                'tables_count' => $tablesCount,
                'migrations_count' => $migrationsCount,
                'enabled_triggers_count' => $enabledTriggersCount,
                'disabled_triggers_count' => $disabledTriggersCount,
                'check_constraints_count' => $checksCount,
                'organizations_count' => $organizationsCount,
                'organization_codes' => $orgCodes,
                'journal_entries_count' => $journalEntriesCount,
                'posted_journal_entries_count' => $postedJournalEntriesCount,
                'posted_total_debit' => $totalDebit,
                'posted_total_credit' => $totalCredit,
                'trial_balance_variance' => $trialBalanceVariance,
                'july_2026_period' => $julyPeriod ? (array) $julyPeriod : null,
                'r14_l3_matches' => $r14Matches,
            ];
        } finally {
            Config::set('database.connections.pgsql.database', $prevDb);
            DB::purge('pgsql');
        }
    }

    /**
     * Evaluate post-restore integrity assertions against manifest expectations and invariants.
     *
     * @param  array<string, mixed>  $audit
     * @param  array<string, mixed>  $manifest
     * @return array<string, bool>
     */
    private function evaluateIntegrityChecks(array $audit, array $manifest): array
    {
        $meta = is_array($manifest['metadata'] ?? null) ? $manifest['metadata'] : [];

        $expectedMigrations = isset($meta['migrations_count']) ? (int) $meta['migrations_count'] : null;
        $expectedOrgs = isset($meta['organizations_count']) ? (int) $meta['organizations_count'] : null;
        $expectedJournals = isset($meta['journal_entries_count']) ? (int) $meta['journal_entries_count'] : null;
        $expectedTriggers = isset($meta['enabled_triggers_count']) ? (int) $meta['enabled_triggers_count'] : 8;
        $expectedChecks = isset($meta['check_constraints_count']) ? (int) $meta['check_constraints_count'] : 114;

        $migrationsOk = (int) $audit['migrations_count'] >= 56
            && ($expectedMigrations === null || (int) $audit['migrations_count'] === $expectedMigrations);

        $triggersOk = (int) $audit['enabled_triggers_count'] >= 8
            && (int) $audit['disabled_triggers_count'] === 0
            && (int) $audit['enabled_triggers_count'] === $expectedTriggers;

        $checksOk = (int) $audit['check_constraints_count'] >= 114
            && (int) $audit['check_constraints_count'] >= $expectedChecks;

        $orgsOk = (int) $audit['organizations_count'] >= 1
            && ($expectedOrgs === null || (int) $audit['organizations_count'] === $expectedOrgs);

        $journalsOk = $expectedJournals === null || (int) $audit['journal_entries_count'] === $expectedJournals;
        $trialBalanceBalanced = bccomp((string) $audit['trial_balance_variance'], '0.00', 2) === 0;
        $r14Clean = (int) $audit['r14_l3_matches'] === 0;

        return [
            'checksum_verified' => true,
            'migrations_match_manifest' => $migrationsOk,
            'triggers_all_enabled' => $triggersOk,
            'check_constraints_intact' => $checksOk,
            'organizations_match_manifest' => $orgsOk,
            'journals_match_manifest' => $journalsOk,
            'trial_balance_balanced' => $trialBalanceBalanced,
            'r14_l3_clean' => $r14Clean,
        ];
    }

    /**
     * Terminate active sessions on the temporary drill database and drop it cleanly.
     *
     * @param  array<string, string>  $env
     */
    private function dropDrillDatabase(
        string $psql,
        string $host,
        string $port,
        string $username,
        string $drillDb,
        array $env,
        int $timeout
    ): bool {
        try {
            $this->runPsqlCommand(
                psql: $psql,
                host: $host,
                port: $port,
                username: $username,
                dbname: 'postgres',
                sql: sprintf(
                    "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '%s' AND pid <> pg_backend_pid();",
                    $drillDb
                ),
                env: $env,
                timeout: $timeout
            );

            $this->runPsqlCommand(
                psql: $psql,
                host: $host,
                port: $port,
                username: $username,
                dbname: 'postgres',
                sql: sprintf('DROP DATABASE IF EXISTS "%s";', $drillDb),
                env: $env,
                timeout: $timeout
            );

            $remaining = trim($this->runPsqlCommand(
                psql: $psql,
                host: $host,
                port: $port,
                username: $username,
                dbname: 'postgres',
                sql: sprintf("SELECT COUNT(*) FROM pg_database WHERE datname = '%s';", $drillDb),
                env: $env,
                timeout: 30,
                tuplesOnly: true
            ));

            return $remaining === '0';
        } catch (Throwable $e) {
            Log::channel('jobs')->error('Failed to drop temporary PostgreSQL restore drill database', [
                'drill_database' => $drillDb,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Execute a single SQL statement via psql against the specified PostgreSQL database.
     *
     * @param  array<string, string>  $env
     */
    private function runPsqlCommand(
        string $psql,
        string $host,
        string $port,
        string $username,
        string $dbname,
        string $sql,
        array $env,
        int $timeout,
        bool $tuplesOnly = false
    ): string {
        $args = [
            $psql,
            '--host='.$host,
            '--port='.$port,
            '--username='.$username,
            '--dbname='.$dbname,
            '--set=ON_ERROR_STOP=1',
            '--no-psqlrc',
        ];
        if ($tuplesOnly) {
            $args[] = '--tuples-only';
            $args[] = '--no-align';
        }
        $args[] = '--command='.$sql;

        $process = new Process($args);
        $process->setTimeout($timeout);
        $process->run(null, $env);

        if (! $process->isSuccessful()) {
            $err = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new RuntimeException("psql gagal pada database '{$dbname}': {$err}");
        }

        return $process->getOutput();
    }

    private function extractBackupTimestamp(string $dumpPath): int
    {
        $base = preg_replace('/\.dump$/i', '', $dumpPath);
        $manifestPath = $base.'.manifest.json';
        if (is_file($manifestPath)) {
            $decoded = json_decode((string) file_get_contents($manifestPath), true);
            if (is_array($decoded) && ! empty($decoded['created_at'])) {
                try {
                    return CarbonImmutable::parse((string) $decoded['created_at'])->getTimestamp();
                } catch (Throwable) {
                    // Fallback to filemtime
                }
            }
        }

        return (int) filemtime($dumpPath);
    }
}
