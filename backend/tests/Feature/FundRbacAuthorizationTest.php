<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FundRbacAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $operatorA;

    private User $approverA;

    private User $viewerA;

    private User $auditorA;

    private User $reconcilerA;

    private User $adminB;

    private Account $acc2110;

    private FiscalPeriod $periodA;

    private Fund $fundA;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::create([
            'code' => 'ORG-RBAC-B',
            'name' => 'Organisasi RBAC B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->adminA = $this->createUserWithRole('admin-fund@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUserWithRole('operator-fund@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->approverA = $this->createUserWithRole('approver-fund@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUserWithRole('viewer-fund@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->auditorA = $this->createUserWithRole('auditor-fund@test.org', Role::AUDITOR, $this->orgA->id);
        $this->reconcilerA = $this->createUserWithRole('reconciler-fund@test.org', Role::RECONCILER, $this->orgA->id);
        $this->adminB = $this->createUserWithRole('admin-b-fund@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);

        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2110')->firstOrFail();
        $this->periodA = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();
        $this->fundA = Fund::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', 'DANA-ABADI')->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function createUserWithRole(string $email, string $roleName, int $orgId): User
    {
        $user = User::create([
            'organization_id' => $orgId,
            'name' => $roleName,
            'email' => $email,
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $user->assignRole($roleName);

        return $user;
    }

    public function test_bd_f04_canonical_role_fund_permissions_matrix(): void
    {
        // ACCOUNTING_ADMIN: full fund suite
        foreach (['fund.view', 'fund.manage', 'fund.allocate', 'fund.realize', 'fund.return', 'fund.approve', 'fund.reverse'] as $perm) {
            $this->assertTrue($this->adminA->hasPermissionTo($perm, 'sanctum'), "ACCOUNTING_ADMIN should have {$perm}");
        }

        // ACCOUNTING_OPERATOR: Maker permissions only (no manage, no approve, no reverse)
        foreach (['fund.view', 'fund.allocate', 'fund.realize', 'fund.return'] as $perm) {
            $this->assertTrue($this->operatorA->hasPermissionTo($perm, 'sanctum'), "ACCOUNTING_OPERATOR should have {$perm}");
        }
        foreach (['fund.manage', 'fund.approve', 'fund.reverse'] as $perm) {
            $this->assertFalse($this->operatorA->hasPermissionTo($perm, 'sanctum'), "ACCOUNTING_OPERATOR must NOT have {$perm}");
        }

        // APPROVER: view & approve only (Checker)
        $this->assertTrue($this->approverA->hasPermissionTo('fund.view', 'sanctum'));
        $this->assertTrue($this->approverA->hasPermissionTo('fund.approve', 'sanctum'));
        foreach (['fund.manage', 'fund.allocate', 'fund.realize', 'fund.return', 'fund.reverse'] as $perm) {
            $this->assertFalse($this->approverA->hasPermissionTo($perm, 'sanctum'), "APPROVER must NOT have {$perm}");
        }

        // REPORT_VIEWER, AUDITOR, RECONCILER: read-only fund.view
        foreach ([$this->viewerA, $this->auditorA, $this->reconcilerA] as $readOnlyUser) {
            $this->assertTrue($readOnlyUser->hasPermissionTo('fund.view', 'sanctum'));
            foreach (['fund.manage', 'fund.allocate', 'fund.realize', 'fund.return', 'fund.approve', 'fund.reverse'] as $perm) {
                $this->assertFalse($readOnlyUser->hasPermissionTo($perm, 'sanctum'));
            }
        }
    }

    public function test_rsk_f07_read_only_roles_blocked_from_all_fund_mutations(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        $allocationService = app(FundAllocationService::class);
        $draftAlloc = $allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundA->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '10000000.00',
        ], $this->operatorA);
        $allocationService->submit($draftAlloc->id, $this->operatorA);
        $allocation = $allocationService->approveAndPost($draftAlloc->id, $this->approverA);

        $bankAccount = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->firstOrFail();

        $realizationService = app(FundRealizationService::class);
        $draftReal = $realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocation->id,
            'realization_date' => '2026-03-06',
            'bank_account_id' => $bankAccount->id,
            'amount' => '1000000.00',
            'description' => 'Pencairan awal uji RBAC',
        ], $this->operatorA);
        $realizationService->submit($draftReal->id, $this->operatorA);
        $realization = $realizationService->approveAndPost($draftReal->id, $this->approverA);

        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        foreach ([$this->viewerA, $this->auditorA, $this->reconcilerA, $this->approverA] as $nonMutatingUser) {
            Sanctum::actingAs($nonMutatingUser);

            // Read endpoints MUST succeed (200)
            $this->getJson('/api/v1/funds', $headers)->assertStatus(200);
            $this->getJson("/api/v1/funds/{$this->fundA->id}", $headers)->assertStatus(200);
            $this->getJson("/api/v1/funds/{$this->fundA->id}/summary", $headers)->assertStatus(200);

            // All master fund write endpoints MUST return 403 Forbidden
            $this->postJson('/api/v1/funds', [
                'code' => 'UNAUTH-FUND',
                'name' => 'Ilegal',
                'account_id' => $this->acc2110->id,
            ], $headers)->assertStatus(403);

            $this->putJson("/api/v1/funds/{$this->fundA->id}", ['name' => 'Hijacked'], $headers)->assertStatus(403);
            $this->deleteJson("/api/v1/funds/{$this->fundA->id}", [], $headers)->assertStatus(403);
            $this->postJson("/api/v1/funds/{$this->fundA->id}/close", [], $headers)->assertStatus(403);

            // Canonical Phase 9 mutation endpoints MUST return 403 Forbidden for read-only & non-maker roles
            $this->postJson('/api/v1/fund-allocations', [
                'fund_id' => $this->fundA->id,
                'allocation_date' => '2026-03-07',
                'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
                'allocated_amount' => '100000.00',
            ], $headers)->assertStatus(403);

            $this->postJson('/api/v1/fund-commitments', [
                'fund_allocation_id' => $allocation->id,
                'commitment_date' => '2026-03-07',
                'committed_amount' => '100000.00',
                'description' => 'Komitmen ilegal',
            ], $headers)->assertStatus(403);

            $this->postJson('/api/v1/fund-realizations', [
                'fund_allocation_id' => $allocation->id,
                'realization_date' => '2026-03-07',
                'bank_account_id' => $bankAccount->id,
                'amount' => '100000.00',
                'description' => 'Realisasi ilegal',
            ], $headers)->assertStatus(403);

            $this->postJson('/api/v1/fund-returns', [
                'fund_realization_id' => $realization->id,
                'return_date' => '2026-03-08',
                'bank_account_id' => $bankAccount->id,
                'amount' => '100000.00',
                'reason' => 'Pengembalian ilegal',
            ], $headers)->assertStatus(403);

            // Legacy Phase 4 endpoints MUST return 410 Gone (TD-F03)
            $this->postJson("/api/v1/funds/{$this->fundA->id}/allocate", [
                'fiscal_period_id' => $this->periodA->id,
                'allocated_amount' => '100000.00',
            ], $headers)->assertStatus(410)->assertJsonFragment(['error' => 'LEGACY_FUND_ENDPOINT_GONE']);

            $this->postJson("/api/v1/funds/allocations/{$allocation->id}/commit", ['amount' => '100000.00'], $headers)
                ->assertStatus(410)->assertJsonFragment(['error' => 'LEGACY_FUND_ENDPOINT_GONE']);
            $this->postJson("/api/v1/funds/allocations/{$allocation->id}/disburse", ['amount' => '100000.00'], $headers)
                ->assertStatus(410)->assertJsonFragment(['error' => 'LEGACY_FUND_ENDPOINT_GONE']);
            $this->postJson("/api/v1/funds/allocations/{$allocation->id}/return", ['amount' => '100000.00'], $headers)
                ->assertStatus(410)->assertJsonFragment(['error' => 'LEGACY_FUND_ENDPOINT_GONE']);
        }
    }

    public function test_operator_cannot_manage_fund_master_but_can_operate_allocations(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];
        $bankAccount = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->firstOrFail();

        Sanctum::actingAs($this->operatorA);

        // Blocked from master CRUD & close
        $this->postJson('/api/v1/funds', [
            'code' => 'OP-FUND',
            'name' => 'Operator Cannot Create Master Fund',
            'account_id' => $this->acc2110->id,
        ], $headers)->assertStatus(403);

        $this->putJson("/api/v1/funds/{$this->fundA->id}", ['name' => 'Changed'], $headers)->assertStatus(403);
        $this->deleteJson("/api/v1/funds/{$this->fundA->id}", [], $headers)->assertStatus(403);
        $this->postJson("/api/v1/funds/{$this->fundA->id}/close", [], $headers)->assertStatus(403);

        // Legacy Phase 4 endpoint returns 410 Gone
        $this->postJson("/api/v1/funds/{$this->fundA->id}/allocate", [
            'fiscal_period_id' => $this->periodA->id,
            'allocated_amount' => '2000000.00',
        ], $headers)->assertStatus(410)->assertJsonFragment(['error' => 'LEGACY_FUND_ENDPOINT_GONE']);

        // Allowed to operate via canonical Phase 9 Maker-Checker endpoints
        $allocRes = $this->postJson('/api/v1/fund-allocations', [
            'fund_id' => $this->fundA->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '2000000.00',
            'description' => 'Alokasi kanonik Phase 9 oleh operator',
        ], $headers)->assertStatus(201);

        $allocId = $allocRes->json('data.id');
        $this->postJson("/api/v1/fund-allocations/{$allocId}/submit", [], $headers)->assertStatus(200);

        // Checker approves allocation
        Sanctum::actingAs($this->approverA);
        $this->postJson("/api/v1/fund-allocations/{$allocId}/approve", [], $headers)->assertStatus(200);

        // Operator creates & submits realization
        Sanctum::actingAs($this->operatorA);
        $realRes = $this->postJson('/api/v1/fund-realizations', [
            'fund_allocation_id' => $allocId,
            'realization_date' => '2026-03-06',
            'bank_account_id' => $bankAccount->id,
            'amount' => '1000000.00',
            'description' => 'Pencairan kanonik Phase 9 oleh operator',
        ], $headers)->assertStatus(201);

        $realId = $realRes->json('data.id');
        $this->postJson("/api/v1/fund-realizations/{$realId}/submit", [], $headers)->assertStatus(200);

        // Checker approves realization
        Sanctum::actingAs($this->approverA);
        $this->postJson("/api/v1/fund-realizations/{$realId}/approve", [], $headers)->assertStatus(200);

        // Operator creates return draft within disbursed amount
        Sanctum::actingAs($this->operatorA);
        $this->postJson('/api/v1/fund-returns', [
            'fund_realization_id' => $realId,
            'return_date' => '2026-03-07',
            'bank_account_id' => $bankAccount->id,
            'amount' => '250000.00',
            'reason' => 'Pengembalian sisa dana LPJ kanonik Phase 9',
        ], $headers)->assertStatus(201);
    }

    public function test_cross_tenant_api_isolation_on_fund_endpoints(): void
    {
        Sanctum::actingAs($this->adminB);
        $headersB = ['X-Tenant-ID' => (string) $this->orgB->id];

        $this->getJson("/api/v1/funds/{$this->fundA->id}", $headersB)->assertStatus(404);
        $this->putJson("/api/v1/funds/{$this->fundA->id}", ['name' => 'Cross Tenant Attack'], $headersB)->assertStatus(404);
        $this->deleteJson("/api/v1/funds/{$this->fundA->id}", [], $headersB)->assertStatus(404);
        $this->postJson("/api/v1/funds/{$this->fundA->id}/close", [], $headersB)->assertStatus(404);
    }
}
