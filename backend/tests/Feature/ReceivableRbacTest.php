<?php

namespace Tests\Feature;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReceivableRbacTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $viewer;

    private User $plainUser;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();

        $this->viewer = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Viewer Receivable Test',
            'email' => 'viewer-ar@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->viewer->assignRole(Role::REPORT_VIEWER);

        $this->plainUser = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Plain User Receivable Test',
            'email' => 'plain-ar@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_receivable_controllers_enforce_rbac_permissions(): void
    {
        // Plain user without any permission gets 403 FORBIDDEN everywhere
        Sanctum::actingAs($this->plainUser);
        $this->getJson('/api/v1/billing-types')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->getJson('/api/v1/tariffs')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->getJson('/api/v1/receivables')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->getJson('/api/v1/payment-receipts')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson('/api/v1/receivables', [])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // REPORT_VIEWER has report.view (read-only), cannot mutate billing types, tariffs, receivables, or receipts
        Sanctum::actingAs($this->viewer);
        $this->getJson('/api/v1/billing-types')->assertStatus(200);
        $this->getJson('/api/v1/tariffs')->assertStatus(200);
        $this->getJson('/api/v1/receivables')->assertStatus(200);
        $this->getJson('/api/v1/payment-receipts')->assertStatus(200);
        $this->postJson('/api/v1/billing-types', [])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson('/api/v1/tariffs', [])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson('/api/v1/receivables', [])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson('/api/v1/payment-receipts', [])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // ACCOUNTING_OPERATOR cannot approve tariffs or receivables (lacks journal.approve / receivable.approve)
        Sanctum::actingAs($this->operator);
        $this->postJson('/api/v1/tariffs/1/approve')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson('/api/v1/receivables/1/approve')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
    }
}
