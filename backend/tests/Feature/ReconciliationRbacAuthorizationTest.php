<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconciliationRbacAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $reconcilerA;

    private User $approverA;

    private User $adminA;

    private User $operatorA;

    private User $viewerA;

    private User $auditorA;

    private User $reconcilerB;

    private BankAccount $giro308;

    private FiscalPeriod $periodMar;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::where('code', '!=', 'LP-MAARIF-CLP')->first()
            ?? Organization::create([
                'code' => 'ORG-B-RBAC',
                'name' => 'Madrasah Tenant B',
                'type' => 'madrasah',
                'is_active' => true,
            ]);

        $this->reconcilerA = $this->createUser('rec-rbac@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approverA = $this->createUser('app-rbac@test.org', Role::APPROVER, $this->orgA->id);
        $this->adminA = $this->createUser('adm-rbac@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUser('op-rbac@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->viewerA = $this->createUser('view-rbac@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->auditorA = $this->createUser('aud-rbac@test.org', Role::AUDITOR, $this->orgA->id);
        $this->reconcilerB = $this->createUser('rec-b-rbac@test.org', Role::RECONCILER, $this->orgB->id);

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_unauthenticated_and_read_only_roles_cannot_execute_or_approve_reconciliations(): void
    {
        $sessionService = app(ReconciliationSessionService::class);
        $recon = $sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
        ], $this->reconcilerA);

        $headersA = ['X-Organization-Id' => (string) $this->orgA->id];

        // 1. Unauthenticated rejected -> 401
        $this->getJson('/api/v1/reconciliations', $headersA)->assertStatus(401);

        // 2. REPORT_VIEWER, AUDITOR, ACCOUNTING_OPERATOR can read view endpoints, MUST get 403 on all mutations
        foreach ([$this->viewerA, $this->auditorA, $this->operatorA] as $readOnlyUser) {
            $this->actingAs($readOnlyUser, 'sanctum')->withHeaders($headersA)
                ->getJson('/api/v1/reconciliations')->assertStatus(200);
            $this->actingAs($readOnlyUser, 'sanctum')->withHeaders($headersA)
                ->getJson("/api/v1/reconciliations/{$recon->id}")->assertStatus(200);
            $this->actingAs($readOnlyUser, 'sanctum')->withHeaders($headersA)
                ->getJson("/api/v1/reconciliations/{$recon->id}/unmatched")->assertStatus(200);
            $this->actingAs($readOnlyUser, 'sanctum')->withHeaders($headersA)
                ->getJson("/api/v1/reconciliations/{$recon->id}/report")->assertStatus(200);

            $this->actingAs($readOnlyUser, 'sanctum')->withHeaders($headersA)
                ->postJson('/api/v1/reconciliations', ['bank_account_id' => $this->giro308->id, 'fiscal_period_id' => $this->periodMar->id])
                ->assertStatus(403);
            $this->actingAs($readOnlyUser, 'sanctum')->withHeaders($headersA)
                ->postJson("/api/v1/reconciliations/{$recon->id}/auto-match")->assertStatus(403);
            $this->actingAs($readOnlyUser, 'sanctum')->withHeaders($headersA)
                ->postJson("/api/v1/reconciliations/{$recon->id}/submit")->assertStatus(403);
            $this->actingAs($readOnlyUser, 'sanctum')->withHeaders($headersA)
                ->postJson("/api/v1/reconciliations/{$recon->id}/approve")->assertStatus(403);
            $this->actingAs($readOnlyUser, 'sanctum')->withHeaders($headersA)
                ->postJson("/api/v1/reconciliations/{$recon->id}/reopen", ['reason' => 'Unauthorized reopen attempt'])
                ->assertStatus(403);
        }
    }

    public function test_reconciler_and_approver_role_boundaries_and_cross_tenant_isolation(): void
    {
        $sessionService = app(ReconciliationSessionService::class);
        $recon = $sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
        ], $this->reconcilerA);

        $headersA = ['X-Organization-Id' => (string) $this->orgA->id];

        // RECONCILER cannot approve exceptions, post adjustments, approve, reject, or reopen -> 403
        $this->actingAs($this->reconcilerA, 'sanctum')->withHeaders($headersA)
            ->postJson("/api/v1/reconciliations/{$recon->id}/approve")->assertStatus(403);
        $this->actingAs($this->reconcilerA, 'sanctum')->withHeaders($headersA)
            ->postJson("/api/v1/reconciliations/{$recon->id}/reject", ['reason' => 'No permission'])->assertStatus(403);
        $this->actingAs($this->reconcilerA, 'sanctum')->withHeaders($headersA)
            ->postJson("/api/v1/reconciliations/{$recon->id}/reopen", ['reason' => 'No permission reason here'])->assertStatus(403);
        $this->actingAs($this->reconcilerA, 'sanctum')->withHeaders($headersA)
            ->postJson("/api/v1/reconciliations/{$recon->id}/exceptions/1/approve")->assertStatus(403);
        $this->actingAs($this->reconcilerA, 'sanctum')->withHeaders($headersA)
            ->postJson("/api/v1/reconciliations/{$recon->id}/exceptions/1/post-adjustment")->assertStatus(403);

        // APPROVER cannot create sessions, execute auto-match, manual-match, aggregate-match, exceptions, or submit -> 403
        $this->actingAs($this->approverA, 'sanctum')->withHeaders($headersA)
            ->postJson('/api/v1/reconciliations', ['bank_account_id' => $this->giro308->id, 'fiscal_period_id' => $this->periodMar->id])
            ->assertStatus(403);
        $this->actingAs($this->approverA, 'sanctum')->withHeaders($headersA)
            ->postJson("/api/v1/reconciliations/{$recon->id}/auto-match")->assertStatus(403);
        $this->actingAs($this->approverA, 'sanctum')->withHeaders($headersA)
            ->postJson("/api/v1/reconciliations/{$recon->id}/submit")->assertStatus(403);
        $this->actingAs($this->approverA, 'sanctum')->withHeaders($headersA)
            ->postJson("/api/v1/reconciliations/{$recon->id}/cancel", ['reason' => 'Not reconciler'])->assertStatus(403);

        // Cross-tenant isolation (RSK-R13): Tenant B user spoofing X-Organization-Id: OrgA -> 403
        $this->actingAs($this->reconcilerB, 'sanctum')->withHeaders($headersA)
            ->getJson("/api/v1/reconciliations/{$recon->id}")
            ->assertStatus(403);

        // Tenant B user in their own tenant querying OrgA's reconciliation ID -> 404 (not found in Tenant B scope)
        $this->actingAs($this->reconcilerB, 'sanctum')->withHeaders(['X-Organization-Id' => (string) $this->orgB->id])
            ->getJson("/api/v1/reconciliations/{$recon->id}")
            ->assertStatus(404);
    }

    private function createUser(string $email, string $roleName, int $orgId): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password123'),
            'organization_id' => $orgId,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
