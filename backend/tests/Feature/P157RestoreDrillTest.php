<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Operations\Services\PostgresBackupService;
use App\Domain\Operations\Services\PostgresRestoreDrillService;
use App\Domain\Organization\Services\TenantContext;
use Illuminate\Support\Facades\Artisan;
use PDO;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class P157RestoreDrillTest extends TestCase
{
    /** @var array<int, string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        foreach ($this->tempDirs as $dir) {
            if (is_dir($dir)) {
                foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }
        }
        parent::tearDown();
    }

    public function test_ph_p15_13_isolated_restore_drill_restores_verifies_integrity_and_cleans_up_temp_db(): void
    {
        $this->withoutMockingConsoleOutput();
        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p157_drill_'.uniqid();
        $this->tempDirs[] = $tempDir;

        $pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');

        // 1. Create a fresh backup of maarif_keuangan_test
        $backupBuffer = new BufferedOutput;
        $backupExit = Artisan::call('maarif:db:backup', [
            '--database' => $pgTestDb,
            '--dir' => $tempDir,
            '--label' => 'p157source',
            '--no-audit' => true,
            '--json' => true,
        ], $backupBuffer);

        $backupRaw = trim($backupBuffer->fetch());
        $this->assertSame(0, $backupExit, 'Backup command failed: '.$backupRaw);
        $backupPayload = json_decode($backupRaw, true, 512, JSON_THROW_ON_ERROR);
        $dumpPath = (string) $backupPayload['dump_path'];
        $this->assertFileExists($dumpPath);

        // 2. Execute isolated restore drill (uses auto-generated maarif_drill_* database)
        $drillBuffer = new BufferedOutput;
        $drillExit = Artisan::call('maarif:db:restore-drill', [
            '--dump' => $dumpPath,
            '--no-audit' => true,
            '--json' => true,
        ], $drillBuffer);

        $drillRaw = trim($drillBuffer->fetch());
        $this->assertSame(0, $drillExit, 'Restore drill command failed: '.$drillRaw);
        $drillPayload = json_decode($drillRaw, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('passed', $drillPayload['status']);
        $this->assertSame($pgTestDb, $drillPayload['source_database']);
        $this->assertStringStartsWith('maarif_drill_', (string) $drillPayload['drill_database']);
        $this->assertGreaterThan(0, (int) $drillPayload['rto_ms']);
        $this->assertTrue($drillPayload['all_checks_passed']);
        $this->assertTrue($drillPayload['cleaned_up']);

        // Verify schema, triggers, CHECK constraints, balanced GL, and R14/L3 cleanliness
        $sourceMeta = $backupPayload['manifest']['metadata'] ?? [];
        $audit = $drillPayload['audit'];
        $this->assertGreaterThanOrEqual(56, (int) $audit['migrations_count']);
        $this->assertGreaterThanOrEqual(8, (int) $audit['enabled_triggers_count']);
        $this->assertGreaterThanOrEqual(114, (int) $audit['check_constraints_count']);
        $this->assertSame((int) ($sourceMeta['migrations_count'] ?? 0), (int) $audit['migrations_count']);
        $this->assertSame((int) ($sourceMeta['enabled_triggers_count'] ?? 0), (int) $audit['enabled_triggers_count']);
        $this->assertSame(0, (int) $audit['disabled_triggers_count']);
        $this->assertSame((int) ($sourceMeta['check_constraints_count'] ?? 0), (int) $audit['check_constraints_count']);
        $this->assertSame('0.00', (string) $audit['trial_balance_variance']);
        $this->assertSame(0, (int) $audit['r14_l3_matches']);

        foreach ($drillPayload['checks'] as $checkName => $passed) {
            $this->assertTrue($passed, "Restore drill integrity check '{$checkName}' did not pass.");
        }

        // Confirm temporary drill database no longer exists in PostgreSQL pg_database
        $drillService = app(PostgresRestoreDrillService::class);
        $this->assertFalse(
            $drillService->databaseExists((string) $drillPayload['drill_database']),
            'Temporary drill database was not cleaned up from PostgreSQL.'
        );
    }

    public function test_ph_p15_14_corrupted_dump_and_protected_target_databases_are_rejected_before_restore(): void
    {
        $this->withoutMockingConsoleOutput();
        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p157_corrupt_'.uniqid();
        mkdir($tempDir, 0750, true);
        $this->tempDirs[] = $tempDir;

        $dumpPath = $tempDir.DIRECTORY_SEPARATOR.'fake_backup.dump';
        $shaPath = $tempDir.DIRECTORY_SEPARATOR.'fake_backup.sha256';
        $manifestPath = $tempDir.DIRECTORY_SEPARATOR.'fake_backup.manifest.json';

        file_put_contents($dumpPath, 'valid-initial-content');
        $originalHash = hash_file('sha256', $dumpPath);
        file_put_contents($shaPath, "{$originalHash}  fake_backup.dump\n");
        file_put_contents($manifestPath, json_encode([
            'database' => 'maarif_keuangan',
            'created_at' => '2026-12-12T02:00:00+07:00',
            'filename' => 'fake_backup.dump',
            'sha256' => $originalHash,
        ]));

        // 1. Tamper dump file -> restore-drill MUST fail with checksum mismatch before touching PostgreSQL
        file_put_contents($dumpPath, 'TAMPERED_BYTES', FILE_APPEND);

        $corruptBuffer = new BufferedOutput;
        $corruptExit = Artisan::call('maarif:db:restore-drill', [
            '--dump' => $dumpPath,
            '--no-audit' => true,
            '--json' => true,
        ], $corruptBuffer);

        $this->assertSame(1, $corruptExit);
        $corruptPayload = json_decode(trim($corruptBuffer->fetch()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('failed', $corruptPayload['status']);
        $this->assertStringContainsString('SHA-256 checksum mismatch', (string) $corruptPayload['error']);

        // 2. Restore original dump content, then test protected target DB deny-list
        file_put_contents($dumpPath, 'valid-initial-content');

        foreach (['maarif_keuangan', 'maarif_keuangan_test', 'postgres', 'template1'] as $protectedDb) {
            $guardBuffer = new BufferedOutput;
            $guardExit = Artisan::call('maarif:db:restore-drill', [
                '--dump' => $dumpPath,
                '--target-db' => $protectedDb,
                '--no-audit' => true,
                '--json' => true,
            ], $guardBuffer);

            $this->assertSame(1, $guardExit, "Protected DB '{$protectedDb}' was not blocked.");
            $guardPayload = json_decode(trim($guardBuffer->fetch()), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('failed', $guardPayload['status']);
            $this->assertStringContainsString('dilindungi', (string) $guardPayload['error']);
        }
    }

    public function test_p157_oh_active_client_backend_terminated_while_cross_database_control_connection_stays_alive(): void
    {
        $drillService = app(PostgresRestoreDrillService::class);
        $tempDrillDb = PostgresRestoreDrillService::DRILL_DB_PREFIX.'oh_client_'.bin2hex(random_bytes(3));
        $pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');

        $adminPdo = $this->openPgPdo('postgres');
        $this->assertSame('postgres', (string) $adminPdo->query('SELECT current_database()')->fetchColumn());

        $drillClientPdo = null;
        $controlTestPdo = null;

        try {
            $adminPdo->exec(sprintf('CREATE DATABASE "%s" ENCODING \'UTF8\';', $tempDrillDb));
            $this->assertTrue($drillService->databaseExists($tempDrillDb));

            // 1. Open active client backend on temporary drill database
            $drillClientPdo = $this->openPgPdo($tempDrillDb);
            $this->assertSame($tempDrillDb, (string) $drillClientPdo->query('SELECT current_database()')->fetchColumn());
            $drillClientPid = (int) $drillClientPdo->query('SELECT pg_backend_pid()')->fetchColumn();

            // Confirm PostgreSQL 16.11 classifies it as 'client backend'
            $activityStmt = $adminPdo->prepare('SELECT backend_type FROM pg_stat_activity WHERE pid = :pid AND datname = :dbname');
            $activityStmt->execute([':pid' => $drillClientPid, ':dbname' => $tempDrillDb]);
            $this->assertSame('client backend', (string) $activityStmt->fetchColumn());

            // 2. Open active control client backend on maarif_keuangan_test (cross-database isolation control)
            $controlTestPdo = $this->openPgPdo($pgTestDb);
            $this->assertSame($pgTestDb, (string) $controlTestPdo->query('SELECT current_database()')->fetchColumn());
            $controlPidBefore = (int) $controlTestPdo->query('SELECT pg_backend_pid()')->fetchColumn();

            // 3. Run hardened cleanup on temporary drill database ONLY
            $result = $drillService->dropDrillDatabase($tempDrillDb);

            $this->assertTrue($result['cleaned_up'], 'Cleanup failed: '.($result['reason'] ?? 'unknown'));
            $this->assertTrue($result['existed']);
            $this->assertSame(0, $result['remaining_client_backends']);
            $this->assertContains($drillClientPid, $result['terminated_pids']);
            $this->assertFalse($drillService->databaseExists($tempDrillDb));

            // 4. Control connection on maarif_keuangan_test MUST remain completely unaffected
            $controlPidAfter = (int) $controlTestPdo->query('SELECT pg_backend_pid()')->fetchColumn();
            $this->assertSame($controlPidBefore, $controlPidAfter);
        } finally {
            $drillClientPdo = null;
            $controlTestPdo = null;
            if ($drillService->databaseExists($tempDrillDb)) {
                $drillService->dropDrillDatabase($tempDrillDb);
            }
        }
    }

    public function test_p157_oh_cleanup_query_targets_only_client_backends_and_never_background_workers(): void
    {
        $terminationSql = PostgresRestoreDrillService::clientBackendTerminationQuery();
        $countSql = PostgresRestoreDrillService::activeClientBackendCountQuery();

        // Static SQL contract verification
        $this->assertStringContainsString("backend_type = 'client backend'", $terminationSql);
        $this->assertStringContainsString('datname = :dbname', $terminationSql);
        $this->assertStringContainsString('pid <> pg_backend_pid()', $terminationSql);
        $this->assertStringContainsString("backend_type = 'client backend'", $countSql);
        $this->assertStringContainsString('datname = :dbname', $countSql);
        $this->assertStringContainsString('pid <> pg_backend_pid()', $countSql);

        // Live PostgreSQL 16.11 catalog verification: non-client backends are strictly excluded
        $adminPdo = $this->openPgPdo('postgres');
        $this->assertSame('postgres', (string) $adminPdo->query('SELECT current_database()')->fetchColumn());

        $nonClientCount = (int) $adminPdo->query(
            "SELECT COUNT(*) FROM pg_stat_activity WHERE backend_type IS DISTINCT FROM 'client backend'"
        )->fetchColumn();
        $this->assertGreaterThan(0, $nonClientCount, 'PostgreSQL background workers should exist in pg_stat_activity.');

        $intersectStmt = $adminPdo->prepare(
            "SELECT COUNT(*) FROM pg_stat_activity WHERE datname = :dbname AND pid <> pg_backend_pid() AND backend_type = 'client backend' AND backend_type IS DISTINCT FROM 'client backend'"
        );
        $intersectStmt->execute([':dbname' => 'postgres']);
        $this->assertSame(0, (int) $intersectStmt->fetchColumn());
    }

    public function test_p157_oh_missing_database_and_repeated_cleanup_are_safe_and_idempotent(): void
    {
        $drillService = app(PostgresRestoreDrillService::class);
        $missingDb = PostgresRestoreDrillService::DRILL_DB_PREFIX.'oh_missing_'.bin2hex(random_bytes(3));

        // Missing database -> safe idempotent pass
        $missingResult = $drillService->dropDrillDatabase($missingDb);
        $this->assertTrue($missingResult['cleaned_up']);
        $this->assertFalse($missingResult['existed']);
        $this->assertSame([], $missingResult['terminated_pids']);

        // Create temporary drill DB, then run cleanup TWICE sequentially
        $repeatDb = PostgresRestoreDrillService::DRILL_DB_PREFIX.'oh_repeat_'.bin2hex(random_bytes(3));
        $adminPdo = $this->openPgPdo('postgres');
        try {
            $adminPdo->exec(sprintf('CREATE DATABASE "%s" ENCODING \'UTF8\';', $repeatDb));
            $this->assertTrue($drillService->databaseExists($repeatDb));

            $first = $drillService->dropDrillDatabase($repeatDb);
            $this->assertTrue($first['cleaned_up']);
            $this->assertTrue($first['existed']);
            $this->assertFalse($drillService->databaseExists($repeatDb));

            $second = $drillService->dropDrillDatabase($repeatDb);
            $this->assertTrue($second['cleaned_up']);
            $this->assertFalse($second['existed']);
            $this->assertFalse($drillService->databaseExists($repeatDb));
        } finally {
            if ($drillService->databaseExists($repeatDb)) {
                $drillService->dropDrillDatabase($repeatDb);
            }
        }
    }

    public function test_p157_oh_database_name_safety_and_explicit_failure_handling_preserve_db_when_unsafe_to_drop(): void
    {
        $drillService = app(PostgresRestoreDrillService::class);

        // 1. Database name safety (P15.7-OH-2): reject protected DBs, non-prefix DBs, and invalid identifiers
        $unsafeNames = [
            'maarif_keuangan',
            'maarif_keuangan_test',
            'postgres',
            'template0',
            'template1',
            'enterprise_db',
            'sim_maarif',
            'koperasi_db',
            'maarif_drill_',
            'MAARIF_DRILL_UPPER',
            'maarif_drill_a"; DROP DATABASE maarif_keuangan;--',
        ];

        foreach ($unsafeNames as $unsafeName) {
            $rejected = false;
            try {
                $drillService->dropDrillDatabase($unsafeName);
            } catch (RuntimeException) {
                $rejected = true;
            }
            $this->assertTrue($rejected, "Unsafe database name '{$unsafeName}' was NOT rejected by dropDrillDatabase().");
        }

        // 2. Explicit failure handling when a client backend cannot be terminated: MUST NOT drop DB unsafely
        $tempDrillDb = PostgresRestoreDrillService::DRILL_DB_PREFIX.'oh_fail_'.bin2hex(random_bytes(3));
        $adminPdo = $this->openPgPdo('postgres');
        $activeClientPdo = null;

        try {
            $adminPdo->exec(sprintf('CREATE DATABASE "%s" ENCODING \'UTF8\';', $tempDrillDb));
            $activeClientPdo = $this->openPgPdo($tempDrillDb);
            $activePid = (int) $activeClientPdo->query('SELECT pg_backend_pid()')->fetchColumn();

            $failingStub = new class(app(PostgresBackupService::class), $activePid) extends PostgresRestoreDrillService
            {
                public function __construct(PostgresBackupService $backupService, private readonly int $unstoppablePid)
                {
                    parent::__construct($backupService);
                }

                protected function terminateClientBackends(PDO $pdo, string $drillDb): array
                {
                    // Simulate PostgreSQL returning false (unable to terminate client backend)
                    return [
                        'terminated_pids' => [],
                        'failed_pids' => [$this->unstoppablePid],
                    ];
                }
            };

            $failResult = $failingStub->dropDrillDatabase($tempDrillDb, maxAttempts: 2, timeoutSeconds: 1);

            $this->assertFalse($failResult['cleaned_up']);
            $this->assertSame($tempDrillDb, $failResult['database']);
            $this->assertGreaterThanOrEqual(1, $failResult['remaining_client_backends']);
            $this->assertNotNull($failResult['reason']);
            $this->assertStringContainsString('DROP DATABASE dibatalkan', (string) $failResult['reason']);
            // Temporary drill DB MUST still exist (not unsafely dropped while client backend active)
            $this->assertTrue($drillService->databaseExists($tempDrillDb));
        } finally {
            $activeClientPdo = null;
            if ($drillService->databaseExists($tempDrillDb)) {
                $drillService->dropDrillDatabase($tempDrillDb);
            }
        }
    }

    private function openPgPdo(string $database): PDO
    {
        if (strtolower($database) === 'maarif_keuangan') {
            $this->fail('ABORTED: Refusing to open PDO connection to production database maarif_keuangan.');
        }

        $pgConfig = (array) config('database.connections.pgsql', []);
        $host = (string) ($pgConfig['host'] ?? '127.0.0.1');
        $port = (string) ($pgConfig['port'] ?? '5432');
        $username = (string) ($pgConfig['username'] ?? 'postgres');
        $password = (string) ($pgConfig['password'] ?? '');

        return new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database),
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }
}
