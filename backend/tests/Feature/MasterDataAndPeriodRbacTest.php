<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\OpeningBalanceSource;
use App\Domain\Bank\Models\BankAccount;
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

class MasterDataAndPeriodRbacTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $operator;

    private User $reconciler;

    private User $approver;

    private User $viewer;

    private FiscalPeriod $period;

    private Account $leafAccount;

    private BankAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();

        $this->admin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->reconciler = $this->createRoleUser('reconciler-rbac@test.org', Role::RECONCILER);
        $this->approver = $this->createRoleUser('approver-rbac@test.org', Role::APPROVER);
        $this->viewer = $this->createRoleUser('viewer-rbac@test.org', Role::REPORT_VIEWER);

        $this->period = FiscalPeriod::where('organization_id', $this->org->id)->where('code', '2026-03')->firstOrFail();
        $this->leafAccount = Account::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', '1110')
            ->firstOrFail();
        $this->bankAccount = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function createRoleUser(string $email, string $role): User
    {
        $user = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Test '.$role,
            'email' => $email,
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_account_controller_enforces_coa_view_and_manage_permissions(): void
    {
        // REPORT_VIEWER has coa.view but NOT coa.manage
        Sanctum::actingAs($this->viewer);
        $this->getJson('/api/v1/accounts')->assertStatus(200);
        $this->getJson('/api/v1/accounts/tree')->assertStatus(200);
        $this->getJson('/api/v1/accounts/mappings')->assertStatus(200);

        $this->postJson('/api/v1/accounts', [
            'account_type' => 'expense',
            'code' => '5999',
            'name' => 'Beban Test RBAC',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        $this->putJson("/api/v1/accounts/{$this->leafAccount->id}", [
            'name' => 'Kas Tunai Diubah',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        $this->postJson('/api/v1/accounts/mappings', [
            'account_id' => $this->leafAccount->id,
            'mapping_type' => 'custom',
            'mapping_key' => 'k1',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // RECONCILER has neither coa.view nor coa.manage
        Sanctum::actingAs($this->reconciler);
        $this->getJson('/api/v1/accounts')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // ACCOUNTING_OPERATOR has coa.view but NOT coa.manage
        Sanctum::actingAs($this->operator);
        $this->getJson('/api/v1/accounts')->assertStatus(200);
        $this->postJson('/api/v1/accounts', [
            'account_type' => 'expense',
            'code' => '5998',
            'name' => 'Beban Operator',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // ACCOUNTING_ADMIN has coa.manage -> allowed
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/accounts', [
            'account_type' => 'expense',
            'code' => '5997',
            'name' => 'Beban Admin Sah',
        ])->assertStatus(201);
    }

    public function test_fiscal_period_controller_enforces_granular_period_permissions(): void
    {
        // REPORT_VIEWER lacks period.view
        Sanctum::actingAs($this->viewer);
        $this->getJson('/api/v1/fiscal-periods')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // ACCOUNTING_OPERATOR has period.view ONLY (cannot store, close, or reopen)
        Sanctum::actingAs($this->operator);
        $this->getJson('/api/v1/fiscal-periods')->assertStatus(200);
        $this->postJson('/api/v1/fiscal-periods', [
            'code' => '2026-04',
            'name' => 'April 2026',
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-30',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson("/api/v1/fiscal-periods/{$this->period->id}/close")->assertStatus(403);
        $this->postJson("/api/v1/fiscal-periods/{$this->period->id}/reopen", [
            'reason' => 'Coba buka tanpa izin',
        ])->assertStatus(403);

        // ACCOUNTING_ADMIN has period.manage, period.close, period.reopen
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/fiscal-periods', [
            'code' => '2026-04',
            'name' => 'April 2026',
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-30',
        ])->assertStatus(201);
    }

    public function test_master_data_and_opening_balance_controllers_enforce_rbac(): void
    {
        // APPROVER lacks master_data.manage, bank.manage, period.manage, journal.create
        Sanctum::actingAs($this->approver);
        $this->postJson('/api/v1/bank-accounts', [
            'bank_name' => 'Bank BRI',
            'account_number' => '99990001',
            'account_name' => 'Uji RBAC',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        $this->postJson('/api/v1/counterparties', [
            'role' => 'school',
            'name' => 'MI Uji RBAC',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        $this->postJson('/api/v1/transaction-categories', [
            'code' => 'CAT-RBAC',
            'name' => 'Kategori Uji',
            'direction' => 'IN',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        $this->postJson('/api/v1/programs', [
            'code' => 'PRG-RBAC',
            'name' => 'Program Uji',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        $this->postJson('/api/v1/opening-balances', [
            'bank_account_id' => $this->bankAccount->id,
            'effective_date' => '2026-03-01',
            'amount' => '100000.00',
            'direction' => 'debit',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // ACCOUNTING_OPERATOR can record opening balance source (journal.create)
        // but CANNOT process/post it (lacks journal.post / period.manage / coa.manage)
        Sanctum::actingAs($this->operator);
        $obRes = $this->postJson('/api/v1/opening-balances', [
            'bank_account_id' => $this->bankAccount->id,
            'effective_date' => '2026-03-01',
            'amount' => '100000.00',
            'direction' => 'debit',
            'description' => 'Saldo awal uji RBAC',
        ]);
        $obRes->assertStatus(201);
        $obsId = (int) $obRes->json('data.id');

        $this->postJson("/api/v1/opening-balances/{$obsId}/process")
            ->assertStatus(403)
            ->assertJsonPath('error', 'FORBIDDEN');

        // ACCOUNTING_ADMIN can process opening balance source created by operator
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/opening-balances/{$obsId}/process")
            ->assertStatus(200)
            ->assertJsonPath('data.source.status', OpeningBalanceSource::STATUS_POSTED);
    }
}
