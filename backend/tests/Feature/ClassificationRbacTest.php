<?php

namespace Tests\Feature;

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

class ClassificationRbacTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $reconciler;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();

        $this->reconciler = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Reconciler Test',
            'email' => 'reconciler-cls@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->reconciler->assignRole(Role::RECONCILER);

        $this->viewer = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Viewer Test',
            'email' => 'viewer-cls@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->viewer->assignRole(Role::REPORT_VIEWER);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_classification_endpoints_enforce_rbac(): void
    {
        // REPORT_VIEWER lacks classification.* and bank.* permissions
        Sanctum::actingAs($this->viewer);
        $this->getJson('/api/v1/classification-rules')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->getJson('/api/v1/transactions/unclassified')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->getJson('/api/v1/transactions/suggestions')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // RECONCILER can view bank-transactions/bank-imports, but NOT classification rules or queue
        Sanctum::actingAs($this->reconciler);
        $this->getJson('/api/v1/bank-transactions')->assertStatus(200);
        $this->getJson('/api/v1/classification-rules')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson('/api/v1/classification-rules', [
            'name' => 'Rule Reconciler',
            'pattern' => 'TEST',
            'transaction_type' => 'DIRECT_INCOME',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson('/api/v1/transactions/classify-batch', [
            'bank_transaction_ids' => [],
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // ACCOUNTING_OPERATOR has classification.view & classification.review
        Sanctum::actingAs($this->operator);
        $this->getJson('/api/v1/classification-rules')->assertStatus(200);
        $this->getJson('/api/v1/transactions/unclassified')->assertStatus(200);
        $this->getJson('/api/v1/transactions/suggestions')->assertStatus(200);
        $this->postJson('/api/v1/classification-rules', [
            'name' => 'Rule Operator Sah',
            'priority' => 20,
            'direction' => 'IN',
            'pattern' => 'IURAN',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
        ])->assertStatus(201);
    }
}
