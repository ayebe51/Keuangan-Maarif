<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TariffStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\TariffVersion;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InvoiceApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $maker;

    private User $checker;

    private User $userB;

    private Counterparty $schoolA;

    private BillingType $billingTypeA;

    private TariffVersion $tariffA;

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

        $this->schoolA = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MI Ma\'arif Kroya',
            'code' => 'MI-KROYA-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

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

        $this->tariffA = TariffVersion::create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'school_level' => SchoolLevel::MI->value,
            'amount' => '50000.00',
            'effective_from' => '2026-01-01',
            'version' => 1,
            'status' => TariffStatus::ACTIVE->value,
            'created_by' => $this->maker->id,
            'approved_by' => $this->checker->id,
            'approved_at' => now(),
            'activated_by' => $this->checker->id,
            'activated_at' => now(),
        ]);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_can_create_draft_invoice(): void
    {
        Sanctum::actingAs($this->maker);

        $payload = [
            'counterparty_id' => $this->schoolA->id,
            'receivable_type' => 'school_fee',
            'billing_period' => '2026-03',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'description' => 'Tagihan Maret',
            'items' => [
                [
                    'billing_type_id' => $this->billingTypeA->id,
                    'tariff_version_id' => $this->tariffA->id,
                    'item_name' => 'Iuran Rutin Maret',
                    'quantity' => 10,
                    'unit_price' => 50000,
                ],
            ],
        ];

        $response = $this->postJson('/api/v1/receivables', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.original_amount', '500000.00')
            ->assertJsonPath('data.outstanding_amount', '500000.00')
            ->assertJsonPath('data.paid_amount', '0.00');
    }

    public function test_create_invoice_validation_failures(): void
    {
        Sanctum::actingAs($this->maker);

        // Missing items
        $response = $this->postJson('/api/v1/receivables', [
            'counterparty_id' => $this->schoolA->id,
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'items' => [],
        ]);
        $response->assertStatus(422);

        // Due date before issue date
        $response = $this->postJson('/api/v1/receivables', [
            'counterparty_id' => $this->schoolA->id,
            'issue_date' => '2026-03-31',
            'due_date' => '2026-03-01',
            'items' => [
                [
                    'billing_type_id' => $this->billingTypeA->id,
                    'item_name' => 'Iuran',
                    'quantity' => 1,
                    'unit_price' => 50000,
                ],
            ],
        ]);
        $response->assertStatus(422);
    }

    public function test_can_list_invoices_for_tenant(): void
    {
        Sanctum::actingAs($this->maker);

        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/001',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '100000.00',
            'original_amount' => '100000.00',
            'outstanding_amount' => '100000.00',
            'status' => InvoiceStatus::DRAFT->value,
            'created_by' => $this->maker->id,
        ]);

        $response = $this->getJson('/api/v1/receivables');

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'receivable_number', 'original_amount', 'status']]]);
    }

    public function test_can_show_invoice_detail(): void
    {
        Sanctum::actingAs($this->maker);

        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $invoice = Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/002',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '100000.00',
            'original_amount' => '100000.00',
            'outstanding_amount' => '100000.00',
            'status' => InvoiceStatus::DRAFT->value,
            'created_by' => $this->maker->id,
        ]);

        $response = $this->getJson("/api/v1/receivables/{$invoice->id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.id', $invoice->id)
            ->assertJsonPath('data.receivable_number', 'INV/TEST/002');
    }

    public function test_can_update_draft_invoice(): void
    {
        Sanctum::actingAs($this->maker);

        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $invoice = Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/003',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '100000.00',
            'original_amount' => '100000.00',
            'outstanding_amount' => '100000.00',
            'status' => InvoiceStatus::DRAFT->value,
            'created_by' => $this->maker->id,
        ]);

        $response = $this->putJson("/api/v1/receivables/{$invoice->id}", [
            'description' => 'Update deskripsi draf',
            'discount_amount' => 15000,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.description', 'Update deskripsi draf')
            ->assertJsonPath('data.discount_amount', '15000.00');
    }

    public function test_can_submit_invoice_for_approval(): void
    {
        Sanctum::actingAs($this->maker);

        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $invoice = Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/004',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '50000.00',
            'original_amount' => '50000.00',
            'outstanding_amount' => '50000.00',
            'status' => InvoiceStatus::DRAFT->value,
            'created_by' => $this->maker->id,
        ]);

        $invoice->items()->create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'item_name' => 'Iuran Item',
            'quantity' => 1,
            'unit_price' => '50000.00',
            'amount' => '50000.00',
        ]);

        $response = $this->postJson("/api/v1/receivables/{$invoice->id}/submit");

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'pending_approval');
    }

    public function test_maker_cannot_approve_own_invoice(): void
    {
        Sanctum::actingAs($this->maker);

        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $invoice = Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/005',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '50000.00',
            'original_amount' => '50000.00',
            'outstanding_amount' => '50000.00',
            'status' => InvoiceStatus::PENDING_APPROVAL->value,
            'created_by' => $this->maker->id,
        ]);

        $invoice->items()->create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'item_name' => 'Item',
            'quantity' => 1,
            'unit_price' => '50000.00',
            'amount' => '50000.00',
        ]);

        $response = $this->postJson("/api/v1/receivables/{$invoice->id}/approve");

        $response->assertStatus(403);
    }

    public function test_separate_checker_can_approve_invoice(): void
    {
        Sanctum::actingAs($this->checker);

        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $invoice = Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/006',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '50000.00',
            'original_amount' => '50000.00',
            'outstanding_amount' => '50000.00',
            'status' => InvoiceStatus::PENDING_APPROVAL->value,
            'created_by' => $this->maker->id,
        ]);

        $invoice->items()->create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'item_name' => 'Item',
            'quantity' => 1,
            'unit_price' => '50000.00',
            'amount' => '50000.00',
        ]);

        $response = $this->postJson("/api/v1/receivables/{$invoice->id}/approve");

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_by', $this->checker->id);
    }

    public function test_can_issue_approved_invoice(): void
    {
        Sanctum::actingAs($this->checker);

        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $invoice = Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/007',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '50000.00',
            'original_amount' => '50000.00',
            'outstanding_amount' => '50000.00',
            'status' => InvoiceStatus::APPROVED->value,
            'created_by' => $this->maker->id,
            'approved_by' => $this->checker->id,
            'approved_at' => now(),
        ]);

        $invoice->items()->create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'item_name' => 'Iuran Rutin',
            'quantity' => 1,
            'unit_price' => '50000.00',
            'amount' => '50000.00',
        ]);

        $response = $this->postJson("/api/v1/receivables/{$invoice->id}/issue");

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonStructure(['data' => ['posted_journal_entry_id']]);
    }

    public function test_can_cancel_invoice(): void
    {
        Sanctum::actingAs($this->maker);

        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $invoice = Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/008',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '50000.00',
            'original_amount' => '50000.00',
            'outstanding_amount' => '50000.00',
            'status' => InvoiceStatus::DRAFT->value,
            'created_by' => $this->maker->id,
        ]);

        $response = $this->postJson("/api/v1/receivables/{$invoice->id}/cancel", [
            'reason' => 'Dibatalkan karena salah input',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_physical_destroy_is_prohibited(): void
    {
        Sanctum::actingAs($this->maker);

        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $invoice = Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/009',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '50000.00',
            'original_amount' => '50000.00',
            'outstanding_amount' => '50000.00',
            'status' => InvoiceStatus::DRAFT->value,
            'created_by' => $this->maker->id,
        ]);

        $response = $this->deleteJson("/api/v1/receivables/{$invoice->id}");

        $response->assertStatus(405);
    }

    public function test_can_view_invoice_ledger(): void
    {
        Sanctum::actingAs($this->checker);

        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $invoice = Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/010',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '50000.00',
            'original_amount' => '50000.00',
            'outstanding_amount' => '50000.00',
            'status' => InvoiceStatus::APPROVED->value,
            'created_by' => $this->maker->id,
            'approved_by' => $this->checker->id,
            'approved_at' => now(),
        ]);

        $invoice->items()->create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingTypeA->id,
            'item_name' => 'Iuran Rutin',
            'quantity' => 1,
            'unit_price' => '50000.00',
            'amount' => '50000.00',
        ]);

        // Issue via API
        $this->postJson("/api/v1/receivables/{$invoice->id}/issue");

        $response = $this->getJson("/api/v1/receivables/{$invoice->id}/ledger");

        $response->assertStatus(200)
            ->assertJsonPath('data.receivable_number', 'INV/TEST/010')
            ->assertJsonPath('data.reconstructed_outstanding', '50000.00')
            ->assertJsonCount(1, 'data.entries');
    }

    public function test_tenant_isolation_prevents_viewing_other_tenant_invoice(): void
    {
        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $invoiceA = Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $this->schoolA->id,
            'receivable_number' => 'INV/TEST/011',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '50000.00',
            'original_amount' => '50000.00',
            'outstanding_amount' => '50000.00',
            'status' => InvoiceStatus::DRAFT->value,
            'created_by' => $this->maker->id,
        ]);

        Sanctum::actingAs($this->userB);
        TenantContext::setTenantId($this->orgB->id);

        $response = $this->getJson("/api/v1/receivables/{$invoiceA->id}");
        $response->assertStatus(404);
    }
}
