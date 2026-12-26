<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TariffStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\TariffVersion;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TariffApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $maker;

    private User $checker;

    private User $userB;

    private BillingType $billingTypeA;

    private BillingType $billingTypeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);

        $this->orgA = Organization::first();
        $this->orgB = Organization::where('id', '!=', $this->orgA->id)->first() ?? Organization::create([
            'name' => 'Organisasi B',
            'code' => 'ORG-B',
            'is_active' => true,
        ]);

        $this->seed(CoaSeeder::class);

        $this->maker = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        $this->maker->assignRole(Role::ACCOUNTING_ADMIN);

        $this->checker = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        $this->checker->assignRole(Role::APPROVER);

        $this->userB = User::factory()->create([
            'organization_id' => $this->orgB->id,
            'is_active' => true,
        ]);
        $this->userB->assignRole(Role::ACCOUNTING_ADMIN);

        $accRecA = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $accRevA = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        $this->billingTypeA = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'IURAN_RUTIN',
            'name' => 'Iuran Rutin Lembaga',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $accRevA->id,
            'receivable_account_id' => $accRecA->id,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);

        $accRecB = Account::where('organization_id', $this->orgB->id)->where('code', '1210')->firstOrFail();
        $accRevB = Account::where('organization_id', $this->orgB->id)->where('code', '4100')->firstOrFail();

        $this->billingTypeB = BillingType::create([
            'organization_id' => $this->orgB->id,
            'code' => 'IURAN_RUTIN_B',
            'name' => 'Iuran Rutin Org B',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $accRevB->id,
            'receivable_account_id' => $accRecB->id,
            'is_active' => true,
            'created_by' => $this->userB->id,
        ]);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_can_list_tariffs_for_tenant(): void
    {
        Sanctum::actingAs($this->maker);

        TariffVersion::create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'school_level' => SchoolLevel::MI->value,
            'amount' => '50000.00',
            'effective_from' => '2026-01-01',
            'version' => 1,
            'status' => TariffStatus::ACTIVE->value,
        ]);

        $response = $this->getJson('/api/v1/tariffs');

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'school_level', 'amount', 'status', 'version']]]);
    }

    public function test_can_show_tariff_by_id(): void
    {
        Sanctum::actingAs($this->maker);

        $tariff = TariffVersion::create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'school_level' => SchoolLevel::MTS->value,
            'amount' => '75000.00',
            'effective_from' => '2026-01-01',
            'version' => 1,
            'status' => TariffStatus::DRAFT->value,
            'created_by' => $this->maker->id,
        ]);

        $response = $this->getJson("/api/v1/tariffs/{$tariff->id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.id', $tariff->id)
            ->assertJsonPath('data.amount', '75000.00');
    }

    public function test_can_create_draft_tariff(): void
    {
        Sanctum::actingAs($this->maker);

        $payload = [
            'billing_type_id' => $this->billingTypeA->id,
            'school_level' => 'MA',
            'amount' => 100000,
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
            'sk_reference' => 'SK-01/MA/2026',
            'description' => 'Tarif MA 2026',
        ];

        $response = $this->postJson('/api/v1/tariffs', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.amount', '100000.00');
    }

    public function test_create_tariff_validation_failures(): void
    {
        Sanctum::actingAs($this->maker);

        // Invalid negative amount
        $response = $this->postJson('/api/v1/tariffs', [
            'billing_type_id' => $this->billingTypeA->id,
            'school_level' => 'MA',
            'amount' => -100,
            'effective_from' => '2026-01-01',
        ]);
        $response->assertStatus(422);

        // Invalid school level
        $response = $this->postJson('/api/v1/tariffs', [
            'billing_type_id' => $this->billingTypeA->id,
            'school_level' => 'UNIVERSITAS',
            'amount' => 100000,
            'effective_from' => '2026-01-01',
        ]);
        $response->assertStatus(422);

        // Invalid effective_to < effective_from
        $response = $this->postJson('/api/v1/tariffs', [
            'billing_type_id' => $this->billingTypeA->id,
            'school_level' => 'MA',
            'amount' => 100000,
            'effective_from' => '2026-06-01',
            'effective_to' => '2026-05-01',
        ]);
        $response->assertStatus(422);
    }

    public function test_can_update_draft_tariff(): void
    {
        Sanctum::actingAs($this->maker);

        $tariff = TariffVersion::create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'school_level' => SchoolLevel::SMA->value,
            'amount' => '110000.00',
            'effective_from' => '2026-01-01',
            'version' => 1,
            'status' => TariffStatus::DRAFT->value,
            'created_by' => $this->maker->id,
        ]);

        $response = $this->putJson("/api/v1/tariffs/{$tariff->id}", [
            'amount' => 125000,
            'description' => 'Draf disesuaikan',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.amount', '125000.00')
            ->assertJsonPath('data.description', 'Draf disesuaikan');
    }

    public function test_cannot_update_non_draft_tariff(): void
    {
        Sanctum::actingAs($this->maker);

        $tariff = TariffVersion::create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'school_level' => SchoolLevel::SMA->value,
            'amount' => '110000.00',
            'effective_from' => '2026-01-01',
            'version' => 1,
            'status' => TariffStatus::APPROVED->value,
            'created_by' => $this->maker->id,
            'approved_by' => $this->checker->id,
        ]);

        $response = $this->putJson("/api/v1/tariffs/{$tariff->id}", [
            'amount' => 130000,
        ]);

        $response->assertStatus(422);
    }

    public function test_can_submit_draft_tariff(): void
    {
        Sanctum::actingAs($this->maker);

        $tariff = TariffVersion::create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'school_level' => SchoolLevel::SMK->value,
            'amount' => '130000.00',
            'effective_from' => '2026-01-01',
            'version' => 1,
            'status' => TariffStatus::DRAFT->value,
            'created_by' => $this->maker->id,
        ]);

        $response = $this->postJson("/api/v1/tariffs/{$tariff->id}/submit");

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'pending_approval');
    }

    public function test_maker_cannot_approve_own_tariff(): void
