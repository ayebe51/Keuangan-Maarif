<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Accounting\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class PostgresRestoreDrillService
{
    public const DRILL_DB_PREFIX = 'maarif_drill_';

    private const DEFAULT_CLEANUP_MAX_ATTEMPTS = 6;

    private const DEFAULT_CLEANUP_TIMEOUT_SECONDS = 15;

    /** @var list<int> */
    private const CLEANUP_BACKOFF_MS = [150, 250, 400, 600, 800];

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
        $cleanupResult = null;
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
                sql: sprintf('CREATE DATABASE %s ENCODING \'UTF8\';', $this->quoteIdentifier($drillDb)),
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
            // Step 6: Unconditional safe cleanup of temporary drill database (client backend only)
            if ($dbCreated && ! $keepTempDb) {
                DB::purge('pgsql');
                $cleanupResult = $this->dropDrillDatabase($drillDb);
                $cleanedUp = (bool) $cleanupResult['cleaned_up'];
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
            'cleanup_reason' => $cleanupResult['reason'] ?? null,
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
     * Check whether a given database currently exists in PostgreSQL pg_database
     * using parameterized administrative PDO query.
     */
    public function databaseExists(string $databaseName): bool
    {
        $this->assertValidIdentifier($databaseName);

        $pdo = $this->openAdminPdoConnection();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM pg_database WHERE datname = :dbname');
        $stmt->execute([':dbname' => $databaseName]);

        return ((int) $stmt->fetchColumn()) > 0;
    }

    /**
     * Reject any target database that is protected, outside the temporary `maarif_drill_`
     * namespace, or has an unsafe SQL identifier (P15.7-OH-2).
     */
    public function assertSafeDrillDatabaseName(string $dbName): void
    {
        $this->assertValidIdentifier($dbName);

        $normalized = strtolower($dbName);
        $protected = array_unique(array_filter([
            'maarif_keuangan',
            'maarif_keuangan_test',
            'postgres',
            'template0',
            'template1',
            strtolower((string) config('database.connections.pgsql.database', '')),
            strtolower((string) env('PG_TEST_DATABASE', 'maarif_keuangan_test')),
        ]));

        if (in_array($normalized, $protected, true)) {
            throw new RuntimeException("Target database '{$dbName}' dilindungi dan dilarang digunakan sebagai database restore drill.");
        }

        if (! str_starts_with($normalized, self::DRILL_DB_PREFIX) || ! preg_match('/^maarif_drill_[a-z0-9_]{3,49}$/', $dbName)) {
            throw new RuntimeException(
                "Target database '{$dbName}' tidak diizinkan untuk restore drill: hanya namespace sementara berawalan '".self::DRILL_DB_PREFIX."' yang diperbolehkan."
            );
        }
    }

    /**
     * Canonical parameterized SQL for terminating ONLY client backends on a verified temporary
     * drill database. Strictly excludes PostgreSQL background workers, autovacuum workers,
     * connections to other databases, and the administrative cleanup connection itself.
     */
    public static function clientBackendTerminationQuery(): string
    {
        return "SELECT pid, pg_terminate_backend(pid) AS terminated FROM pg_stat_activity WHERE datname = :dbname AND pid <> pg_backend_pid() AND backend_type = 'client backend'";
    }

    /**
     * Canonical parameterized SQL for verifying zero remaining client backends on the target
     * drill database prior to DROP DATABASE.
     */
    public static function activeClientBackendCountQuery(): string
    {
        return "SELECT COUNT(*) FROM pg_stat_activity WHERE datname = :dbname AND pid <> pg_backend_pid() AND backend_type = 'client backend'";
    }

    /**
     * Safely tears down a verified temporary `maarif_drill_*` database via an administrative
     * PDO connection on `postgres` (P15.7-OH-1 & P15.7-OH-2):
     * - Enforces `maarif_drill_` allowlist + protected database deny-list before any PG call
     * - Verifies administrative connection `current_database() === 'postgres'`
     * - Terminates ONLY `backend_type = 'client backend'` on the target DB (never autovacuum/background workers)
     * - Uses bounded retry/backoff and timeout
     * - Verifies zero remaining active client backends BEFORE issuing `DROP DATABASE IF EXISTS`
     * - Explicitly fails without unsafe DROP if client backends remain unstoppable
     * - Verifies post-drop absence in `pg_database` before declaring `cleaned_up = true`
     *
     * @return array{
     *     cleaned_up: bool,
     *     database: string,
     *     existed: bool,
     *     terminated_pids: list<int>,
     *     remaining_client_backends: int,
     *     attempts: int,
     *     reason: ?string
     * }
     */
    public function dropDrillDatabase(
        string $drillDb,
        int $maxAttempts = self::DEFAULT_CLEANUP_MAX_ATTEMPTS,
        int $timeoutSeconds = self::DEFAULT_CLEANUP_TIMEOUT_SECONDS
    ): array {
        $this->assertSafeDrillDatabaseName($drillDb);

        $maxAttempts = max(1, $maxAttempts);
        $timeoutSeconds = max(1, $timeoutSeconds);
        $deadline = microtime(true) + $timeoutSeconds;

        $terminatedPids = [];
        $attempts = 0;
        $existed = false;
        $remainingClientBackends = 0;
        $lastReason = null;

        try {
            $pdo = $this->openAdminPdoConnection();

            $existsStmt = $pdo->prepare('SELECT COUNT(*) FROM pg_database WHERE datname = :dbname');
            $existsStmt->execute([':dbname' => $drillDb]);
            $existed = ((int) $existsStmt->fetchColumn()) > 0;

            if (! $existed) {
                return [
                    'cleaned_up' => true,
                    'database' => $drillDb,
                    'existed' => false,
                    'terminated_pids' => [],
                    'remaining_client_backends' => 0,
                    'attempts' => 1,
                    'reason' => null,
                ];
            }

            $countStmt = $pdo->prepare(self::activeClientBackendCountQuery());
            $quotedDb = $this->quoteIdentifier($drillDb);

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                $attempts = $attempt;

                // 1. Terminate ONLY client backends targeting this temporary drill DB
                $termResult = $this->terminateClientBackends($pdo, $drillDb);
                foreach ($termResult['terminated_pids'] as $pid) {
                    if (! in_array($pid, $terminatedPids, true)) {
                        $terminatedPids[] = $pid;
                    }
                }

                // 2. Give PostgreSQL a short grace slice if any client backend was just signaled
                if ($termResult['terminated_pids'] !== []) {
                    usleep(100_000);
                }

                // 3. Re-verify zero remaining client backends BEFORE DROP DATABASE
                $countStmt->execute([':dbname' => $drillDb]);
                $remainingClientBackends = (int) $countStmt->fetchColumn();

                if ($remainingClientBackends > 0) {
                    $failedList = $termResult['failed_pids'] !== []
                        ? ' (gagal terminate PID: '.implode(',', $termResult['failed_pids']).')'
                        : '';
                    $lastReason = "Masih terdapat {$remainingClientBackends} client backend aktif pada database drill '{$drillDb}'{$failedList}; DROP DATABASE dibatalkan demi keamanan.";

                    if ($attempt < $maxAttempts && microtime(true) < $deadline) {
                        $this->sleepCleanupBackoff($attempt, $deadline);

                        continue;
                    }

                    break;
                }

                // 4. Execute DROP DATABASE IF EXISTS only after verifying 0 active client backends
                try {
                    $pdo->exec("DROP DATABASE IF EXISTS {$quotedDb};");
                } catch (PDOException $e) {
                    $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                    $lastReason = "DROP DATABASE gagal pada '{$drillDb}' (SQLSTATE {$sqlState}): {$e->getMessage()}";

                    // Retry only transient object_in_use (55006) e.g. new client session or finishing autovacuum
                    if ($sqlState === '55006' && $attempt < $maxAttempts && microtime(true) < $deadline) {
                        $this->sleepCleanupBackoff($attempt, $deadline);

                        continue;
                    }

                    break;
                }

                // 5. Verify post-drop absence in pg_database
                $existsStmt->execute([':dbname' => $drillDb]);
                if (((int) $existsStmt->fetchColumn()) === 0) {
                    return [
                        'cleaned_up' => true,
                        'database' => $drillDb,
                        'existed' => true,
                        'terminated_pids' => $terminatedPids,
                        'remaining_client_backends' => 0,
                        'attempts' => $attempts,
                        'reason' => null,
                    ];
                }

                $lastReason = "Database drill '{$drillDb}' masih terdeteksi di pg_database setelah DROP DATABASE.";
                if ($attempt < $maxAttempts && microtime(true) < $deadline) {
                    $this->sleepCleanupBackoff($attempt, $deadline);
                }
            }
        } catch (Throwable $e) {
            $lastReason = $e->getMessage();
        }

        Log::channel('jobs')->error('Failed to drop temporary PostgreSQL restore drill database', [
            'drill_database' => $drillDb,
            'attempts' => $attempts,
            'remaining_client_backends' => $remainingClientBackends,
            'terminated_pids' => $terminatedPids,
            'error' => $lastReason ?? 'Unknown cleanup failure',
        ]);

        return [
            'cleaned_up' => false,
            'database' => $drillDb,
            'existed' => $existed,
            'terminated_pids' => $terminatedPids,
            'remaining_client_backends' => $remainingClientBackends,
            'attempts' => $attempts,
            'reason' => $lastReason ?? 'Gagal membersihkan database drill sementara.',
        ];
    }

    /**
     * Executes the parameterized `client backend`-only termination query and classifies
     * succeeded vs failed PIDs explicitly. Protected to allow deterministic failure-path testing.
     *
     * @return array{terminated_pids: list<int>, failed_pids: list<int>}
     */
    protected function terminateClientBackends(PDO $pdo, string $drillDb): array
    {
        $stmt = $pdo->prepare(self::clientBackendTerminationQuery());
        $stmt->execute([':dbname' => $drillDb]);

        $terminatedPids = [];
        $failedPids = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pid = (int) $row['pid'];
            $ok = filter_var($row['terminated'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($ok) {
                $terminatedPids[] = $pid;
            } else {
                $failedPids[] = $pid;
            }
        }

        return [
            'terminated_pids' => $terminatedPids,
            'failed_pids' => $failedPids,
        ];
    }

    /**
     * Opens a dedicated administrative PDO connection to the `postgres` maintenance database
     * and asserts `current_database() === 'postgres'` so it can never be connected to the target
     * drill database or to production `maarif_keuangan`.
     */
    protected function openAdminPdoConnection(): PDO
    {
        $pgConfig = (array) config('database.connections.pgsql', []);
        $host = (string) ($pgConfig['host'] ?? '127.0.0.1');
        $port = (string) ($pgConfig['port'] ?? '5432');
        $username = (string) ($pgConfig['username'] ?? 'postgres');
        $password = (string) ($pgConfig['password'] ?? '');

        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=postgres', $host, $port),
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );

        $currentDb = (string) $pdo->query('SELECT current_database()')->fetchColumn();
        if ($currentDb !== 'postgres') {
            throw new RuntimeException(
                "Koneksi administratif cleanup tidak berada di database 'postgres' (terdeteksi: '{$currentDb}')."
            );
        }

        return $pdo;
    }

    private function sleepCleanupBackoff(int $attempt, float $deadline): void
    {
        $backoffMs = self::CLEANUP_BACKOFF_MS[min($attempt - 1, count(self::CLEANUP_BACKOFF_MS) - 1)];
        $remainingMs = (int) max(0, floor(($deadline - microtime(true)) * 1000));
        $sleepMs = min($backoffMs, $remainingMs);
        if ($sleepMs > 0) {
            usleep($sleepMs * 1000);
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        $this->assertValidIdentifier($identifier);

        return '"'.str_replace('"', '""', $identifier).'"';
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
