<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use App\Support\Logging\StructuredJsonTap;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P154LoggingAndHealthTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tempLogFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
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

    public function test_ph_p15_07_structured_json_channels_emit_valid_json_with_correlation_and_tenant_context(): void
    {
        $tempSecurityLog = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p154_security_'.uniqid().'.log';
        $this->tempLogFiles[] = $tempSecurityLog;

        Config::set('logging.channels.security', [
            'driver' => 'single',
            'path' => $tempSecurityLog,
            'level' => 'info',
            'tap' => [StructuredJsonTap::class],
            'replace_placeholders' => true,
        ]);
        Log::forgetChannel('security');

        $org = Organization::create([
            'code' => 'P154-ORG',
            'name' => 'P154 Telemetry Org',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        $operator = User::create([
            'organization_id' => $org->id,
            'name' => 'Operator P154',
            'email' => 'p154.op@test.local',
            'password' => Hash::make('secret-pass-999'),
            'is_active' => true,
        ]);
        $operator->assignRole(Role::ACCOUNTING_OPERATOR);

        // 1. Failed login emits structured JSON security warning without leaking password
        $this->withHeader('X-Correlation-ID', 'cid-p154-login-fail')
            ->postJson('/api/v1/auth/login', [
                'email' => $operator->email,
                'password' => 'wrong-secret-xyz',
            ])
            ->assertStatus(422)
            ->assertHeader('X-Correlation-ID', 'cid-p154-login-fail');

        // 2. Denied 403 admin route emits structured JSON security log with user + organization + correlation_id
        Sanctum::actingAs($operator);
        TenantContext::setTenantId((int) $org->id);

        $this->withHeader('X-Correlation-ID', 'cid-p154-forbidden')
            ->getJson('/api/v1/admin/system-health')
            ->assertStatus(403)
            ->assertHeader('X-Correlation-ID', 'cid-p154-forbidden');

        $this->assertFileExists($tempSecurityLog);
        $rawContent = (string) file_get_contents($tempSecurityLog);
        $this->assertStringNotContainsString('wrong-secret-xyz', $rawContent);

        $lines = array_values(array_filter(array_map('trim', explode("\n", $rawContent))));
        $this->assertGreaterThanOrEqual(2, count($lines));

        $records = array_map(fn (string $line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines);
        $failedAuth = collect($records)->firstWhere('message', 'Failed authentication attempt');
        $this->assertNotNull($failedAuth);
        $this->assertSame('cid-p154-login-fail', $failedAuth['context']['correlation_id'] ?? null);
        $this->assertSame($operator->email, $failedAuth['context']['email'] ?? null);

        $denied = collect($records)->firstWhere('message', 'HTTP access denied');
        $this->assertNotNull($denied);
        $this->assertSame('cid-p154-forbidden', $denied['context']['correlation_id'] ?? null);
        $this->assertSame(403, $denied['context']['status'] ?? null);
        $this->assertSame($operator->id, $denied['context']['user_id'] ?? null);
        $this->assertSame($org->id, $denied['context']['organization_id'] ?? null);
    }

    public function test_ph_p15_08_public_liveness_and_rbac_gated_system_health_endpoints(): void
    {
        // 1. Public liveness endpoint returns minimal status without leaking credentials/env
        $liveness = $this->getJson('/api/v1/health');
        $liveness->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('service', 'maarif-keuangan-api')
            ->assertJsonPath('checks.database', 'ok');

        $rawLiveness = (string) $liveness->getContent();
        $this->assertStringNotContainsString('DB_PASSWORD', $rawLiveness);
        $this->assertStringNotContainsString('APP_KEY', $rawLiveness);
        $this->assertArrayNotHasKey('runtime', $liveness->json());

        // 2. Unauthenticated access to /admin/system-health is rejected 401
        $this->getJson('/api/v1/admin/system-health')->assertStatus(401);

        $org = Organization::create([
            'code' => 'P154-HEALTH',
            'name' => 'P154 Health Org',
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

        $operator = User::create([
            'organization_id' => $org->id,
            'name' => 'Operator Health',
            'email' => 'op.health@test.local',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $operator->assignRole(Role::ACCOUNTING_OPERATOR);

        $auditor = User::create([
            'organization_id' => $org->id,
            'name' => 'Auditor Health',
            'email' => 'auditor.health@test.local',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $auditor->assignRole(Role::AUDITOR);

        $superAdmin = User::create([
            'organization_id' => null,
            'name' => 'SuperAdmin Health',
            'email' => 'sa.health@test.local',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $superAdmin->assignRole(Role::SUPER_ADMIN);

        // Operator -> 403 FORBIDDEN
        Sanctum::actingAs($operator);
        TenantContext::setTenantId((int) $org->id);
        $this->getJson('/api/v1/admin/system-health')
            ->assertStatus(403)
            ->assertJsonPath('error', 'FORBIDDEN');

        // Auditor (has audit.view) -> 200 with full readiness snapshot
        Sanctum::actingAs($auditor);
        TenantContext::setTenantId((int) $org->id);
        $this->getJson('/api/v1/admin/system-health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('database.status', 'ok')
            ->assertJsonPath('storage.logs_writable', true)
            ->assertJsonPath('queue.failed_jobs_count', 0)
            ->assertJsonPath('accounting.active_organization_id', $org->id)
            ->assertJsonPath('accounting.open_fiscal_periods_count', 1)
            ->assertJsonPath('accounting.current_fiscal_period.code', '2026-07');

        // SuperAdmin (global, no tenant header needed) -> 200
        TenantContext::reset();
        Sanctum::actingAs($superAdmin);
        $this->getJson('/api/v1/admin/system-health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('database.status', 'ok')
            ->assertJsonPath('accounting.active_organization_id', null);
    }
}
