<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Operations\Services\PostgresRestoreDrillService;
use App\Domain\Organization\Services\TenantContext;
use Illuminate\Support\Facades\Artisan;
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
}
