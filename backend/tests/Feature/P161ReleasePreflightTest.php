<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class P161ReleasePreflightTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_uat_p16_01_backend_env_example_contains_all_hardening_keys_without_secrets(): void
    {
        $envPath = base_path('.env.example');
        $this->assertFileExists($envPath);

        $content = (string) file_get_contents($envPath);
        $requiredEntries = [
            'APP_ENV=production',
            'APP_DEBUG=false',
            'APP_TIMEZONE=Asia/Jakarta',
            'APP_LOCALE=id',
            'TRUSTED_PROXIES=',
            'SECURITY_HSTS_ENABLED=true',
            'CORS_ALLOWED_ORIGINS=',
            'SANCTUM_TOKEN_EXPIRATION=480',
            'RATE_LIMIT_AUTH_PER_MIN=10',
            'RATE_LIMIT_IMPORT_PER_MIN=15',
            'RATE_LIMIT_EXPORT_PER_MIN=30',
            'RATE_LIMIT_BATCH_PER_MIN=20',
            'DB_SLOW_QUERY_MS=1000',
            'HTTP_SLOW_REQUEST_MS=1500',
            'LOG_CHANNEL=json_structured',
            'LOG_SECURITY_DAYS=90',
            'DB_CONNECTION=pgsql',
            'DB_DATABASE=maarif_keuangan',
            'PG_TEST_DATABASE=maarif_keuangan_test',
            'QUEUE_CONNECTION=database',
            'BACKUP_DIR=',
            'BACKUP_RETENTION_DAILY_DAYS=14',
            'BACKUP_RETENTION_MIN_KEEP=3',
        ];

        foreach ($requiredEntries as $entry) {
            $this->assertStringContainsString($entry, $content, "Missing .env.example entry: {$entry}");
        }

        // Ensure zero real passwords or keys are committed in .env.example
        $this->assertStringContainsString("DB_PASSWORD=\n", str_replace("\r\n", "\n", $content));
        $this->assertStringContainsString("APP_KEY=\n", str_replace("\r\n", "\n", $content));
        $this->assertStringContainsString("GEMINI_API_KEY=\n", str_replace("\r\n", "\n", $content));
        $this->assertStringNotContainsString('maarif_secret', $content);
    }

    public function test_uat_p16_02_release_preflight_passes_with_clean_state_and_valid_backup_artifact(): void
    {
        $this->withoutMockingConsoleOutput();
        $org = Organization::create([
            'code' => 'P161-ORG',
            'name' => 'P161 Preflight Org',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-07',
            'name' => 'Juli 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        $tempDir = $this->createTempBackupArtifact(tampered: false);

        $buffer = new BufferedOutput;
        $exitCode = Artisan::call('maarif:release:preflight', [
            '--backup-dir' => $tempDir,
            '--json' => true,
        ], $buffer);

        $payload = json_decode(trim($buffer->fetch()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $exitCode);
        $this->assertSame('ready', $payload['status']);
        $this->assertEmpty($payload['blockers']);

        foreach ($payload['checks'] as $check => $passed) {
            $this->assertTrue($passed, "Expected preflight check '{$check}' to pass.");
        }
    }

    public function test_uat_p16_02_release_preflight_blocks_strict_prod_under_test_env_and_rejects_tampered_backup(): void
    {
        $this->withoutMockingConsoleOutput();
        $org = Organization::create([
            'code' => 'P161-STRICT',
            'name' => 'P161 Strict Org',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-07',
            'name' => 'Juli 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        // 1. Strict production check under testing env MUST fail cleanly with explicit blockers
        $validDir = $this->createTempBackupArtifact(tampered: false);
        $strictBuffer = new BufferedOutput;
        $strictExit = Artisan::call('maarif:release:preflight', [
            '--strict-prod' => true,
            '--backup-dir' => $validDir,
            '--json' => true,
        ], $strictBuffer);

        $strictPayload = json_decode(trim($strictBuffer->fetch()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $strictExit);
        $this->assertSame('blocked', $strictPayload['status']);
        $this->assertFalse($strictPayload['checks']['strict_app_env_production']);
        $this->assertNotEmpty($strictPayload['blockers']);

        // 2. Tampered backup artifact MUST fail preflight even without --strict-prod
        $tamperedDir = $this->createTempBackupArtifact(tampered: true);
        $tamperedBuffer = new BufferedOutput;
        $tamperedExit = Artisan::call('maarif:release:preflight', [
            '--backup-dir' => $tamperedDir,
            '--json' => true,
        ], $tamperedBuffer);

        $tamperedPayload = json_decode(trim($tamperedBuffer->fetch()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $tamperedExit);
        $this->assertSame('blocked', $tamperedPayload['status']);
        $this->assertFalse($tamperedPayload['checks']['backup_verified']);
    }

    private function createTempBackupArtifact(bool $tampered): string
    {
        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p161_backup_'.uniqid();
        mkdir($tempDir, 0750, true);
        $this->tempDirs[] = $tempDir;

        $dump = $tempDir.DIRECTORY_SEPARATOR.'maarif_keuangan_test_sample.dump';
        $sha = $tempDir.DIRECTORY_SEPARATOR.'maarif_keuangan_test_sample.sha256';
        $manifest = $tempDir.DIRECTORY_SEPARATOR.'maarif_keuangan_test_sample.manifest.json';

        file_put_contents($dump, 'sample-pg-custom-dump-payload');
        $hash = hash_file('sha256', $dump);
        file_put_contents($sha, "{$hash}  maarif_keuangan_test_sample.dump\n");
        file_put_contents($manifest, json_encode([
            'database' => 'maarif_keuangan',
            'created_at' => '2026-12-12T08:10:34+00:00',
            'filename' => 'maarif_keuangan_test_sample.dump',
            'size_bytes' => filesize($dump),
            'sha256' => $hash,
        ]));

        if ($tampered) {
            file_put_contents($dump, '_CORRUPTED', FILE_APPEND);
        }

        return $tempDir;
    }
}
