<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Operations\Services\PostgresBackupService;
use App\Domain\Organization\Services\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class P156DatabaseBackupTest extends TestCase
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

    public function test_ph_p15_11_live_pg_dump_backup_creates_verified_checksum_and_manifest_and_detects_tampering(): void
    {
        $this->withoutMockingConsoleOutput();
        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p156_backup_'.uniqid();
        $this->tempDirs[] = $tempDir;

        $pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        $buffer = new BufferedOutput;
        $exitCode = Artisan::call('maarif:db:backup', [
            '--database' => $pgTestDb,
            '--dir' => $tempDir,
            '--label' => 'p156test',
            '--no-audit' => true,
            '--json' => true,
        ], $buffer);

        $rawOutput = trim($buffer->fetch());
        $this->assertSame(0, $exitCode, 'Backup command failed: '.$rawOutput);
        $this->assertNotSame('', $rawOutput, 'Expected JSON output from maarif:db:backup');
        $output = json_decode($rawOutput, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('ok', $output['status']);
        $this->assertTrue($output['verified']);
        $this->assertFileExists($output['dump_path']);
        $this->assertFileExists($output['sha256_path']);
        $this->assertFileExists($output['manifest_path']);
        $this->assertGreaterThan(1024, (int) $output['manifest']['size_bytes']);
        $prevDb = config('database.connections.pgsql.database');
        Config::set('database.connections.pgsql.database', $pgTestDb);
        DB::purge('pgsql');
        $pgConn = DB::connection('pgsql');
        $expectedMigrations = (int) $pgConn->table('migrations')->count();
        $expectedTriggers = (int) ($pgConn->selectOne(
            "SELECT COUNT(*) AS cnt FROM pg_trigger t JOIN pg_class cl ON t.tgrelid = cl.oid JOIN pg_namespace n ON cl.relnamespace = n.oid WHERE n.nspname = 'public' AND NOT t.tgisinternal AND t.tgenabled = 'O'"
        )->cnt ?? 0);
        $expectedChecks = (int) ($pgConn->selectOne(
            "SELECT COUNT(*) AS cnt FROM pg_constraint con JOIN pg_namespace n ON con.connamespace = n.oid WHERE n.nspname = 'public' AND con.contype = 'c'"
        )->cnt ?? 0);
        Config::set('database.connections.pgsql.database', $prevDb);
        DB::purge('pgsql');

        $this->assertSame($pgTestDb, $output['manifest']['database']);
        $this->assertGreaterThanOrEqual(56, (int) ($output['manifest']['metadata']['migrations_count'] ?? 0));
        $this->assertGreaterThanOrEqual(8, (int) ($output['manifest']['metadata']['enabled_triggers_count'] ?? 0));
        $this->assertGreaterThanOrEqual(114, (int) ($output['manifest']['metadata']['check_constraints_count'] ?? 0));
        $this->assertSame($expectedMigrations, (int) ($output['manifest']['metadata']['migrations_count'] ?? 0));
        $this->assertSame($expectedTriggers, (int) ($output['manifest']['metadata']['enabled_triggers_count'] ?? 0));
        $this->assertSame($expectedChecks, (int) ($output['manifest']['metadata']['check_constraints_count'] ?? 0));

        // Verify-only command returns 0 for untampered backup
        $this->assertSame(0, Artisan::call('maarif:db:backup', [
            '--verify-only' => $output['dump_path'],
            '--json' => true,
        ]));

        // Tamper dump file -> verify-only MUST detect checksum mismatch and return exit code 1
        file_put_contents($output['dump_path'], 'CORRUPTED', FILE_APPEND);
        $this->assertSame(1, Artisan::call('maarif:db:backup', [
            '--verify-only' => $output['dump_path'],
            '--json' => true,
        ]));
    }

    public function test_ph_p15_12_gfs_retention_pruning_keeps_daily_weekly_monthly_and_min_keep_and_removes_expired(): void
    {
        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p156_prune_'.uniqid();
        mkdir($tempDir, 0750, true);
        $this->tempDirs[] = $tempDir;

        // Reference date: 2026-12-12 (Saturday)
        $now = CarbonImmutable::parse('2026-12-12 10:00:00', 'Asia/Jakarta');

        $fixtures = [
            'keep_daily_today' => '2026-12-12T02:00:00+07:00',
            'keep_daily_5d' => '2026-12-07T02:00:00+07:00',
            'keep_daily_14d' => '2026-11-28T02:00:00+07:00',
            'keep_weekly_sunday_20d' => '2026-11-22T02:00:00+07:00',   // Sunday within 8 weeks
            'keep_monthly_first_60d' => '2026-10-01T02:00:00+07:00',   // 1st of month within 12 months
            'prune_midweek_25d' => '2026-11-17T02:00:00+07:00',        // Tuesday >14d, not Sunday, not 1st
            'prune_ancient_400d' => '2025-11-05T02:00:00+07:00',       // >12 months old
        ];

        foreach ($fixtures as $name => $isoDate) {
            $dump = $tempDir.DIRECTORY_SEPARATOR.$name.'.dump';
            $sha = $tempDir.DIRECTORY_SEPARATOR.$name.'.sha256';
            $manifest = $tempDir.DIRECTORY_SEPARATOR.$name.'.manifest.json';

            file_put_contents($dump, "dummy-{$name}");
            $hash = hash_file('sha256', $dump);
            file_put_contents($sha, "{$hash}  {$name}.dump\n");
            file_put_contents($manifest, json_encode([
                'database' => 'maarif_keuangan',
                'created_at' => $isoDate,
                'filename' => "{$name}.dump",
                'sha256' => $hash,
            ]));
        }

        $service = app(PostgresBackupService::class);

        // Dry-run does not delete files
        $dry = $service->pruneBackups(
            backupDir: $tempDir,
            dailyDays: 14,
            weeklyWeeks: 8,
            monthlyMonths: 12,
            minKeep: 2,
            dryRun: true,
            now: $now
        );
        $this->assertSame(7, $dry['scanned']);
        $this->assertCount(5, $dry['kept']);
        $this->assertCount(2, $dry['pruned']);
        $this->assertFileExists($tempDir.DIRECTORY_SEPARATOR.'prune_midweek_25d.dump');

        // Real pruning deletes expired triplets and keeps GFS protected ones
        $applied = $service->pruneBackups(
            backupDir: $tempDir,
            dailyDays: 14,
            weeklyWeeks: 8,
            monthlyMonths: 12,
            minKeep: 2,
            dryRun: false,
            now: $now
        );
        $this->assertCount(5, $applied['kept']);
        $this->assertEqualsCanonicalizing(
            ['prune_midweek_25d.dump', 'prune_ancient_400d.dump'],
            $applied['pruned']
        );

        $this->assertFileExists($tempDir.DIRECTORY_SEPARATOR.'keep_daily_today.dump');
        $this->assertFileExists($tempDir.DIRECTORY_SEPARATOR.'keep_weekly_sunday_20d.dump');
        $this->assertFileExists($tempDir.DIRECTORY_SEPARATOR.'keep_monthly_first_60d.dump');
        $this->assertFileDoesNotExist($tempDir.DIRECTORY_SEPARATOR.'prune_midweek_25d.dump');
        $this->assertFileDoesNotExist($tempDir.DIRECTORY_SEPARATOR.'prune_midweek_25d.sha256');
        $this->assertFileDoesNotExist($tempDir.DIRECTORY_SEPARATOR.'prune_midweek_25d.manifest.json');
        $this->assertFileDoesNotExist($tempDir.DIRECTORY_SEPARATOR.'prune_ancient_400d.dump');
    }

    public function test_p15_6_scheduler_registers_daily_backup_and_weekly_queue_prune(): void
    {
        $exit = Artisan::call('schedule:list');
        $this->assertSame(0, $exit);
        $output = Artisan::output();
        $this->assertStringContainsString('maarif:db:backup --prune', $output);
        $this->assertStringContainsString('maarif:queue:prune-failed --hours=168', $output);
    }
}
