<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Jobs\TenantAwareJob;
use App\Support\Logging\StructuredJsonTap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class P155QueueGovernanceTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tempLogFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        P155ProbeTenantJob::$observedTenantId = null;
        P155ProbeTenantJob::$observedCorrelationId = null;
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        foreach ($this->tempLogFiles as $file) {
            if (file_exists($file)) {
                @unlink($file);
            }
        }
        parent::tearDown();
    }

    public function test_ph_p15_09_tenant_aware_job_propagates_and_resets_context_and_logs_failures(): void
    {
        $tempJobsLog = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p155_jobs_'.uniqid().'.log';
        $tempSecLog = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p155_sec_'.uniqid().'.log';
        $this->tempLogFiles[] = $tempJobsLog;
        $this->tempLogFiles[] = $tempSecLog;

        foreach (['jobs' => $tempJobsLog, 'security' => $tempSecLog] as $channel => $path) {
            Config::set("logging.channels.{$channel}", [
                'driver' => 'single',
                'path' => $path,
                'level' => 'info',
                'tap' => [StructuredJsonTap::class],
                'replace_placeholders' => true,
            ]);
            Log::forgetChannel($channel);
        }

        Config::set('queue.default', 'database');

        $org = Organization::create([
            'code' => 'P155-ORG',
            'name' => 'P155 Queue Org',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        // 1. Successful TenantAwareJob propagates tenant ID and cleans up after execution
        TenantContext::setTenantId((int) $org->id);
        $job = new P155ProbeTenantJob(null, 'cid-p155-ok');
        $this->assertSame(3, $job->tries);
        $this->assertSame([10, 60, 300], $job->backoff());
        $this->assertSame((int) $org->id, $job->organizationId);
        dispatch($job);

        TenantContext::reset();
        $this->assertFalse(TenantContext::hasTenant());

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 1,
        ]);

        $this->assertSame((int) $org->id, P155ProbeTenantJob::$observedTenantId);
        $this->assertSame('cid-p155-ok', P155ProbeTenantJob::$observedCorrelationId);
        $this->assertFalse(TenantContext::hasTenant(), 'TenantContext must be reset after job execution');

        // 2. Failing TenantAwareJob triggers Queue::failing -> failed_jobs, JSON logs, and audit_logs (user_id=null)
        TenantContext::setTenantId((int) $org->id);
        dispatch(new P155FailingTenantJob((int) $org->id, 'cid-p155-fail'));
        TenantContext::reset();

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 1,
        ]);

        $this->assertFalse(TenantContext::hasTenant(), 'TenantContext must be reset even when job throws');
        $this->assertSame(1, DB::table('failed_jobs')->count());

        $audit = AuditLog::where('action', 'BACKGROUND_JOB_FAILED')->first();
        $this->assertNotNull($audit);
        $this->assertNull($audit->user_id, 'Automated job failure audit must keep user_id = null');
        $this->assertSame((int) $org->id, (int) $audit->organization_id);

        $this->assertFileExists($tempJobsLog);
        $this->assertFileExists($tempSecLog);
        $jobsRecord = json_decode(trim((string) file_get_contents($tempJobsLog)), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Background job failed permanently', $jobsRecord['message'] ?? null);
        $this->assertSame((int) $org->id, $jobsRecord['context']['organization_id'] ?? null);
        $this->assertStringContainsString('Simulated P155 failure', (string) ($jobsRecord['context']['exception_message'] ?? ''));

        $secRecord = json_decode(trim((string) file_get_contents($tempSecLog)), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Background job failure alert', $secRecord['message'] ?? null);
    }

    public function test_ph_p15_10_queue_health_and_prune_failed_commands_operate_deterministically(): void
    {
        // Healthy when empty
        $this->artisan('maarif:queue:health', ['--json' => true])
            ->assertExitCode(0);

        // Seed 1 expired failed job (200h ago) and 1 recent failed job (2h ago)
        DB::table('failed_jobs')->insert([
            [
                'uuid' => (string) Str::uuid(),
                'connection' => 'database',
                'queue' => 'default',
                'payload' => json_encode(['displayName' => 'ExpiredJob']),
                'exception' => "RuntimeException: Old failure\n#0 stack",
                'failed_at' => now()->subHours(200),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'connection' => 'database',
                'queue' => 'default',
                'payload' => json_encode(['displayName' => 'RecentJob']),
                'exception' => "RuntimeException: Recent failure\n#0 stack",
                'failed_at' => now()->subHours(2),
            ],
        ]);

        // Exceeds default --max-failed=0 -> exit code 1 (unhealthy)
        $this->artisan('maarif:queue:health', ['--max-failed' => 0, '--json' => true])
            ->assertExitCode(1);

        // Within higher threshold --max-failed=5 -> exit code 0
        $this->artisan('maarif:queue:health', ['--max-failed' => 5, '--json' => true])
            ->assertExitCode(0);

        // Dry-run pruning leaves both rows intact
        $this->artisan('maarif:queue:prune-failed', ['--hours' => 168, '--dry-run' => true, '--json' => true])
            ->assertExitCode(0);
        $this->assertSame(2, DB::table('failed_jobs')->count());

        // Real pruning deletes only the 200h-old row and logs system audit trail
        $this->artisan('maarif:queue:prune-failed', ['--hours' => 168, '--json' => true])
            ->assertExitCode(0);
        $this->assertSame(1, DB::table('failed_jobs')->count());

        $pruneAudit = AuditLog::where('action', 'QUEUE_FAILED_JOBS_PRUNED')->first();
        $this->assertNotNull($pruneAudit);
        $this->assertNull($pruneAudit->user_id);
        $this->assertSame(1, $pruneAudit->new_values['deleted_count'] ?? null);
    }
}

class P155ProbeTenantJob extends TenantAwareJob
{
    public static ?int $observedTenantId = null;

    public static ?string $observedCorrelationId = null;

    public function handle(): void
    {
        self::$observedTenantId = TenantContext::hasTenant() ? (int) TenantContext::getTenantId() : null;
        self::$observedCorrelationId = $this->correlationId;
    }
}

class P155FailingTenantJob extends TenantAwareJob
{
    public int $tries = 1;

    public function handle(): void
    {
        throw new RuntimeException('Simulated P155 failure in worker');
    }
}
