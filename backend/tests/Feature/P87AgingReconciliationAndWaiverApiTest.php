<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\InvoiceService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P87AgingReconciliationAndWaiverApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $operator;

    private User $checker;

    private User $viewer;

    private User $superAdmin;

    private User $orgBAdmin;

    private BankAccount $bankAccount;

    private Counterparty $school;

    private BillingType $billingType;

    private FiscalPeriod $periodMar;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::setTenantId(null);

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);

        $this->orgA = Organization::first();
        $this->orgB = Organization::create([
            'name' => 'PCNU Tenant B P87',
            'code' => 'ORG-B-P87',
            'is_active' => true,
        ]);

        $this->seed(CoaSeeder::class);

        $this->operator = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->operator->assignRole(Role::ACCOUNTING_OPERATOR);

        $this->checker = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->checker->assignRole(Role::ACCOUNTING_ADMIN);

        $this->viewer = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->viewer->assignRole(Role::REPORT_VIEWER);

        $this->superAdmin = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->superAdmin->assignRole(Role::SUPER_ADMIN);

        $this->orgBAdmin = User::factory()->create(['organization_id' => $this->orgB->id, 'is_active' => true]);
        $this->orgBAdmin->assignRole(Role::ACCOUNTING_ADMIN);

        $accBank = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->bankAccount = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_number' => '8880001234',
            'bank_name' => 'Bank BRI',
            'account_name' => 'LP Ma\'arif P87',
            'account_id' => $accBank->id,
            'is_active' => true,
        ]);

        $this->school = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MI Ma\'arif 07 Cilacap',
            'code' => 'MI-07',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->periodMar = FiscalPeriod::firstOrCreate(
            ['organization_id' => $this->orgA->id, 'code' => '2026-03'],
            ['name' => 'Maret 2026', 'period_type' => 'monthly', 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'status' => 'open']
        );

        $accRec = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $accRev = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        $this->billingType = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'IURAN_P87',
            'name' => 'Iuran P87',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $accRev->id,
            'receivable_account_id' => $accRec->id,
            'is_active' => true,
            'created_by' => $this->operator->id,
        ]);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function createIssuedInvoice(string $amount, string $issueDate = '2026-03-01', string $dueDate = '2026-03-15'): Receivable
    {
        $svc = app(InvoiceService::class);
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->school->id,
            receivableType: 'school_fee',
            issueDate: $issueDate,
            dueDate: $dueDate,
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($this->billingType->id, null, 'Iuran P87', 1, $amount)],
            bankAccountId: $this->bankAccount->id
        );

        $draft = $svc->createDraft($dto, $this->operator);
        $submitted = $svc->submitForApproval($draft, $this->operator);
        $approved = $svc->approve($submitted, $this->checker);

        return $svc->issue($approved, $this->checker);
    }

    public function test_aging_detail_counterparty_balance_and_reconciliation_endpoints_work_and_enforce_tenant_isolation(): void
    {
        $this->createIssuedInvoice('3500000.00', '2026-03-01', '2026-03-10');

        Sanctum::actingAs($this->checker);

        $this->getJson('/api/v1/reports/receivable-aging?as_of_date=2026-03-31')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.days_1_30', '3500000.00')
            ->assertJsonPath('data.summary.total_outstanding', '3500000.00')
            ->assertJsonPath('data.aggregation_integrity.is_balanced', true);

        $this->getJson('/api/v1/reports/receivable-aging/detail?as_of_date=2026-03-31&aging_bucket=days_1_30')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.outstanding_as_of_date', '3500000.00');

        $this->getJson("/api/v1/counterparties/{$this->school->id}/receivable-balance?as_of_date=2026-03-31")
            ->assertStatus(200)
            ->assertJsonPath('data.total_outstanding_receivables', '3500000.00')
            ->assertJsonPath('data.net_receivable_exposure', '3500000.00');

        $this->getJson('/api/v1/reports/subledger-reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('data.reconciliation_status', 'BALANCED')
            ->assertJsonPath('data.receivable_reconciliation.general_ledger_1210_balance', '3500000.00')
            ->assertJsonPath('data.receivable_reconciliation.discrepancy', '0.00');

        // Cross-tenant isolation: Tenant B cannot view Tenant A's school or invoices
        Sanctum::actingAs($this->orgBAdmin);
        TenantContext::setTenantId($this->orgB->id);

        $this->getJson('/api/v1/reports/receivable-aging?as_of_date=2026-03-31')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_outstanding', '0.00');

        $this->getJson("/api/v1/counterparties/{$this->school->id}/receivable-balance")
            ->assertStatus(404);
    }

    public function test_waiver_workflow_api_enforces_rbac_maker_checker_and_posts_gl(): void
    {
        $invoice = $this->createIssuedInvoice('2000000.00');

        // REPORT_VIEWER cannot propose waiver (403)
        Sanctum::actingAs($this->viewer);
        $this->postJson("/api/v1/receivables/{$invoice->id}/waivers", [
            'waiver_amount' => '500000.00',
            'waiver_reason' => 'Bencana alam',
            'legal_basis_document' => 'SK-042/III/2026',
        ])->assertStatus(403);

        // ACCOUNTING_OPERATOR proposes waiver (201)
        Sanctum::actingAs($this->operator);
        $proposeRes = $this->postJson("/api/v1/receivables/{$invoice->id}/waivers", [
            'waiver_amount' => '500000.00',
            'waiver_reason' => 'Terdampak banjir bandang rekomendasi MWC',
            'legal_basis_document' => 'SK-042/PC-LPM/III/2026',
            'waiver_date' => '2026-03-22',
        ]);
        $proposeRes->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.waiver_amount', '500000.00');

        $waiverId = $proposeRes->json('data.id');

        // Operator cannot approve waiver (403 RBAC)
        $this->postJson("/api/v1/receivable-waivers/{$waiverId}/approve")
            ->assertStatus(403);

        // Checker approves waiver (200) -> GL posted & subledger balanced
        Sanctum::actingAs($this->checker);
        $approveRes = $this->postJson("/api/v1/receivable-waivers/{$waiverId}/approve");
        $approveRes->assertStatus(200)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.receivable.waived_amount', '500000.00')
            ->assertJsonPath('data.receivable.outstanding_amount', '1500000.00');

        $this->assertNotNull($approveRes->json('data.journal_entry_id'));

        // List waivers returns 1 approved waiver
        $this->getJson("/api/v1/receivables/{$invoice->id}/waivers")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Reconciliation remains strictly BALANCED at Rp 1.500.000
        $this->getJson('/api/v1/reports/subledger-reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('data.reconciliation_status', 'BALANCED')
            ->assertJsonPath('data.receivable_reconciliation.general_ledger_1210_balance', '1500000.00');

        // SuperAdmin self-approval MUST return 403 (DEC-002)
        Sanctum::actingAs($this->superAdmin);
        $saWaiverId = $this->postJson("/api/v1/receivables/{$invoice->id}/waivers", [
            'waiver_amount' => '100000.00',
            'waiver_reason' => 'Tes maker-checker superadmin',
            'legal_basis_document' => 'SK-SA-99',
            'waiver_date' => '2026-03-23',
        ])->assertStatus(201)->json('data.id');

        $this->postJson("/api/v1/receivable-waivers/{$saWaiverId}/approve")
            ->assertStatus(403);

        // Checker rejects SuperAdmin's waiver (200)
        Sanctum::actingAs($this->checker);
        $this->postJson("/api/v1/receivable-waivers/{$saWaiverId}/reject", [
            'rejection_reason' => 'Tidak memenuhi kriteria pemutihan',
        ])->assertStatus(200)->assertJsonPath('data.status', 'rejected');
    }

    public function test_fiscal_period_close_endpoint_returns_409_on_subledger_discrepancy_and_200_when_resolved(): void
    {
        $this->createIssuedInvoice('1000000.00');

        $acc1210 = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $acc4100 = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $posting = app(JournalPostingService::class);

        $rogue = $posting->post(
            $posting->createDraft([
                'organization_id' => $this->orgA->id,
                'entry_date' => '2026-03-20',
                'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
                'description' => 'Direct 1210 adjustment without subledger',
                'lines' => [
                    ['account_id' => $acc1210->id, 'debit' => '25000.00', 'credit' => '0.00'],
                    ['account_id' => $acc4100->id, 'debit' => '0.00', 'credit' => '25000.00'],
                ],
            ], $this->operator),
            $this->checker
        );

        Sanctum::actingAs($this->checker);

        $this->postJson("/api/v1/fiscal-periods/{$this->periodMar->id}/close")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'SUBLEDGER_GL_DISCREPANCY')
            ->assertJsonPath('reconciliation.receivable_reconciliation.discrepancy', '25000.00');

        // Reverse rogue journal -> period close succeeds with 200
        $posting->reverse($rogue, $this->checker, '2026-03-21', 'Koreksi selisih 1210');

        $this->postJson("/api/v1/fiscal-periods/{$this->periodMar->id}/close")
            ->assertStatus(200)
            ->assertJsonPath('data.status', FiscalPeriod::STATUS_CLOSED);
    }
}
