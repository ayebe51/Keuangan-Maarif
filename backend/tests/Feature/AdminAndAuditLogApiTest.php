<?php

namespace Tests\Feature;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAndAuditLogApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $admin;

    private User $operator;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::create([
            'code' => 'ORG-AUDIT-B',
            'name' => 'Org B Test',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->admin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();

        $this->auditor = User::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Auditor Eksternal Test',
            'email' => 'auditor-p127@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->auditor->assignRole(Role::AUDITOR);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_audit_logs_enforce_rbac_and_tenant_isolation(): void
    {
        AuditLog::create([
            'organization_id' => $this->orgA->id,
            'user_id' => $this->admin->id,
            'action' => 'JOURNAL_POSTED',
            'model_type' => 'JournalEntry',
            'model_id' => 10,
            'notes' => 'Log Org A',
            'occurred_at' => now(),
        ]);

        AuditLog::create([
            'organization_id' => $this->orgB->id,
            'user_id' => $this->admin->id,
            'action' => 'SECRET_ORG_B_ACTION',
            'model_type' => 'JournalEntry',
            'model_id' => 20,
            'notes' => 'Log Org B',
            'occurred_at' => now(),
        ]);

        // Unauthenticated -> 401
        $this->getJson('/api/v1/audit-logs')->assertStatus(401);

        // ACCOUNTING_OPERATOR lacks audit.view -> 403
        Sanctum::actingAs($this->operator);
        $this->getJson('/api/v1/audit-logs')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // AUDITOR has audit.view -> 200 and strictly scoped to Org A
        Sanctum::actingAs($this->auditor);
        $res = $this->getJson('/api/v1/audit-logs');
        $res->assertStatus(200);
        $actions = collect($res->json('data'))->pluck('action')->all();
        $this->assertContains('JOURNAL_POSTED', $actions);
        $this->assertNotContains('SECRET_ORG_B_ACTION', $actions);
    }

    public function test_user_controller_enforces_rbac_and_blocks_super_admin_escalation(): void
    {
        // ACCOUNTING_OPERATOR cannot list or create users
        Sanctum::actingAs($this->operator);
        $this->getJson('/api/v1/users')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson('/api/v1/users', [
            'name' => 'Escalate',
            'email' => 'esc@test.org',
            'password' => 'password123',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // ACCOUNTING_ADMIN cannot assign SUPER_ADMIN role
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/users', [
            'name' => 'Fake SA',
            'email' => 'fakesa@test.org',
            'password' => 'password123',
            'roles' => [Role::SUPER_ADMIN],
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
    }
}
