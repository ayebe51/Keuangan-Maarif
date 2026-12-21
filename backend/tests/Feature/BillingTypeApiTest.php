<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Models\BillingType;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BillingTypeApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $userA;

    private User $userB;

    private Account $accReceivable1210;

    private Account $accRevenue4100;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);

        $this->orgA = Organization::first();
        $this->orgB = Organization::where('id', '!=', $this->orgA->id)->first() ?? Organization::create([
            'name' => 'Organisasi B',
            'code' => 'ORG-B',
            'is_active' => true,
        ]);

        $this->userA = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        $this->userA->assignRole(Role::ACCOUNTING_ADMIN);

        $this->userB = User::factory()->create([
            'organization_id' => $this->orgB->id,
            'is_active' => true,
        ]);
        $this->userB->assignRole(Role::ACCOUNTING_ADMIN);

        $this->accReceivable1210 = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $this->accRevenue4100 = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_can_list_billing_types_scoped_to_organization(): void
    {
        Sanctum::actingAs($this->userA);

        BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'TYPE_A1',
            'name' => 'Tagihan Org A 1',
            'category' => BillingCategory::ROUTINE,
            'billing_cycle' => BillingCycle::MONTHLY,
            'target_account_id' => $this->accRevenue4100->id,
            'receivable_account_id' => $this->accReceivable1210->id,
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/v1/billing-types');

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'code', 'name', 'category', 'billing_cycle']]]);
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('TYPE_A1', $response->json('data.0.code'));
    }

    public function test_can_create_billing_type_via_api(): void
    {
        Sanctum::actingAs($this->userA);

        $payload = [
            'code' => 'SYAHRIYAH_BULANAN',
            'name' => 'Syahriyah Pendidikan Kelembagaan',
            'category' => 'tuition',
            'billing_cycle' => 'monthly',
            'target_account_id' => $this->accRevenue4100->id,
            'receivable_account_id' => $this->accReceivable1210->id,
            'revenue_recognition_mode' => 'full_accrual',
            'description' => 'Kontribusi syahriyah madrasah',
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/billing-types', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('data.code', 'SYAHRIYAH_BULANAN')
            ->assertJsonPath('data.name', 'Syahriyah Pendidikan Kelembagaan');

        $this->assertDatabaseHas('billing_types', [
            'organization_id' => $this->orgA->id,
            'code' => 'SYAHRIYAH_BULANAN',
        ]);
    }

    public function test_validation_fails_on_missing_required_fields(): void
    {
        Sanctum::actingAs($this->userA);

        $response = $this->postJson('/api/v1/billing-types', [
            'code' => '',
            'name' => '',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['code', 'name', 'category', 'billing_cycle', 'target_account_id', 'receivable_account_id']);
    }

    public function test_can_update_billing_type(): void
    {
        Sanctum::actingAs($this->userA);

        $type = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'INITIAL_CODE',
            'name' => 'Nama Awal',
            'category' => BillingCategory::ROUTINE,
            'billing_cycle' => BillingCycle::MONTHLY,
            'target_account_id' => $this->accRevenue4100->id,
            'receivable_account_id' => $this->accReceivable1210->id,
            'is_active' => true,
        ]);

        $response = $this->putJson("/api/v1/billing-types/{$type->id}", [
            'name' => 'Nama Baru Diperbarui',
            'description' => 'Deskripsi baru',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'Nama Baru Diperbarui');

        $this->assertDatabaseHas('billing_types', [
            'id' => $type->id,
            'name' => 'Nama Baru Diperbarui',
        ]);
    }

    public function test_can_toggle_active_status(): void
    {
        Sanctum::actingAs($this->userA);

        $type = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'ACTIVE_TYPE',
            'name' => 'Tagihan Aktif',
            'category' => BillingCategory::ROUTINE,
            'billing_cycle' => BillingCycle::MONTHLY,
            'target_account_id' => $this->accRevenue4100->id,
            'receivable_account_id' => $this->accReceivable1210->id,
            'is_active' => true,
        ]);

        $response = $this->postJson("/api/v1/billing-types/{$type->id}/toggle-active");

        $response->assertStatus(200)
            ->assertJsonPath('data.is_active', false);
        $this->assertFalse($type->fresh()->is_active);
    }

    public function test_tenant_isolation_prevents_cross_tenant_access(): void
    {
        // Type created in Org A
        TenantContext::setTenantId($this->orgA->id);
        $typeA = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'PRIVATE_A',
            'name' => 'Tagihan Khusus Org A',
            'category' => BillingCategory::ROUTINE,
            'billing_cycle' => BillingCycle::MONTHLY,
            'target_account_id' => $this->accRevenue4100->id,
            'receivable_account_id' => $this->accReceivable1210->id,
            'is_active' => true,
        ]);

        // User B from Org B tries to access Org A's billing type
        Sanctum::actingAs($this->userB);
        TenantContext::setTenantId($this->orgB->id);

        $response = $this->getJson("/api/v1/billing-types/{$typeA->id}");
        $response->assertStatus(404);

        $updateResponse = $this->putJson("/api/v1/billing-types/{$typeA->id}", [
            'name' => 'Hacked Name',
        ]);
        $updateResponse->assertStatus(404);
    }
}
