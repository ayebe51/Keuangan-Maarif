<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\AllocationModel;
use App\Domain\Fund\Models\AllocationEntitlement;
use App\Domain\Fund\Models\AllocationPolicy;
use App\Domain\Fund\Models\AllocationPolicyRule;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AllocationPolicyApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private User $viewer;

    private BankAccount $giro304;

    private Account $acc1130;

    private Account $acc2110;

    private Account $acc3100;

    private Fund $fund2216;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(GoldenJuli2026BaselineSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();

        $this->operator = User::factory()->create([
            'organization_id' => $this->org->id,
            'email' => 'op-pol-api@test.org',
            'is_active' => true,
        ]);
        $this->operator->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));

        $this->approver = User::factory()->create([
            'organization_id' => $this->org->id,
            'email' => 'app-pol-api@test.org',
            'is_active' => true,
        ]);
        $this->approver->assignRole(Role::findByName(Role::ACCOUNTING_ADMIN, 'sanctum'));

        $this->viewer = User::factory()->create([
            'organization_id' => $this->org->id,
            'email' => 'view-pol-api@test.org',
            'is_active' => true,
        ]);
        $this->viewer->assignRole(Role::findByName(Role::REPORT_VIEWER, 'sanctum'));

        $this->giro304 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('account_number', '010601002332304')
            ->firstOrFail();

        $this->acc1130 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1130')->firstOrFail();
        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2110')->firstOrFail();
        $this->acc3100 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '3100')->firstOrFail();
        $this->fund2216 = Fund::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', 'FND-2216-MOD2-25')->firstOrFail();

        FiscalPeriod::withoutGlobalScopes()->updateOrCreate(
            ['organization_id' => $this->org->id, 'code' => '2026-07'],
            ['name' => 'Juli 2026', 'start_date' => '2026-07-01', 'end_date' => '2026-07-31', 'status' => FiscalPeriod::STATUS_OPEN]
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_allocation_policy_api_enforces_rbac_sod_and_full_settlement_gate_422(): void
    {
        $this->getJson('/api/v1/allocation-policies')->assertStatus(401);

        TenantContext::setTenantId($this->org->id);

        // Seed opening cash on Giro 304 and fund allocation for disbursement tests
        $posting = app(JournalPostingService::class);
        $ob = $posting->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => '2026-07-01',
            'entry_type' => JournalEntry::TYPE_OPENING_BALANCE,
            'reference' => 'OB-POL-API',
            'description' => 'Saldo Awal Giro 304 Policy API',
            'lines' => [
                ['account_id' => $this->acc1130->id, 'debit' => '50000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
                ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => '50000000.00'],
            ],
        ], $this->operator);
        $posting->post($ob, $this->approver);

        $allocSvc = app(FundAllocationService::class);
        $fundAlloc = $allocSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $this->fund2216->id,
            'allocation_date' => '2026-07-01',
            'source_type' => 'opening_balance',
            'source_account_id' => $this->acc3100->id,
            'allocated_amount' => '10000000.00',
            'description' => 'Alokasi Modul API Test',
        ], $this->operator);
        $allocSvc->submit($fundAlloc->id, $this->operator);
        $allocSvc->approveAndPost($fundAlloc->id, $this->approver);

        $school = Counterparty::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', 'MI-PADANGSARI-ELB')->firstOrFail();
        $bt = BillingType::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', 'AR_1314_MODUL2_2526')->firstOrFail();

        $invSvc = app(InvoiceService::class);
        $invDraft = $invSvc->createDraft(new CreateInvoiceDTO(
            organizationId: $this->org->id,
            counterpartyId: $school->id,
            bankAccountId: null,
            receivableType: ReceivableType::OPENING_BALANCE->value,
            billingPeriod: 'OP-ELB-API',
            issueDate: '2026-07-01',
            dueDate: '2026-07-31',
            description: 'Tagihan Modul MI API',
            items: [new InvoiceItemDTO(billingTypeId: $bt->id, tariffVersionId: null, itemName: 'Modul MI', quantity: 100, unitPrice: '56500.00')],
        ), $this->operator);
        $invoice = $invSvc->issue($invSvc->approve($invDraft, $this->approver), $this->approver);

        $payload = [
            'policy_code' => 'API-POL-2526',
            'name' => 'Kebijakan Modul MI via API',
            'academic_year' => '2025/2026',
            'effective_from' => '2026-07-01',
            'source_type' => 'MODUL_MI',
            'allocation_model' => AllocationModel::PER_UNIT_TARIFF->value,
            'calculation_basis' => 'UNIT_QUANTITY',
            'requires_full_settlement' => true,
            'allow_supplier_advance' => true,
            'rules' => [
                [
                    'layer_level' => 1,
                    'recipient_code' => 'KAMAD',
                    'recipient_name' => 'Kamad',
                    'is_supplier_advance_eligible' => false,
                    'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT,
                    'rate_value' => '5000.0000',
                    'target_fund_id' => $this->fund2216->id,
                    'target_account_id' => $this->acc2110->id,
                ],
                [
                    'layer_level' => 2,
                    'recipient_code' => 'SUPPLIER_CETAK',
                    'recipient_name' => 'Percetakan',
                    'is_supplier_advance_eligible' => true,
                    'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT,
                    'rate_value' => '10000.0000',
                    'target_fund_id' => $this->fund2216->id,
                    'target_account_id' => $this->acc2110->id,
                ],
            ],
        ];

        // Viewer cannot create
        Sanctum::actingAs($this->viewer);
        $this->postJson('/api/v1/allocation-policies', $payload)->assertStatus(403);

        // Operator creates & submits policy
        Sanctum::actingAs($this->operator);
        $createRes = $this->postJson('/api/v1/allocation-policies', $payload)->assertStatus(201);
        $policyId = (int) $createRes->json('data.id');
        $this->postJson("/api/v1/allocation-policies/{$policyId}/submit")
            ->assertStatus(200)
            ->assertJsonPath('data.status', AllocationPolicy::STATUS_PENDING_APPROVAL);

        // Operator lacks fund.approve -> 403
        $this->postJson("/api/v1/allocation-policies/{$policyId}/approve")->assertStatus(403);

        // Even if approver creates their own policy, self-approval throws 403 FUND_SELF_APPROVAL_VIOLATION
        Sanctum::actingAs($this->approver);
        $selfCreate = $this->postJson('/api/v1/allocation-policies', array_merge($payload, ['policy_code' => 'SELF-POL']))->assertStatus(201);
        $selfId = (int) $selfCreate->json('data.id');
        $this->postJson("/api/v1/allocation-policies/{$selfId}/submit")->assertStatus(200);
        $this->postJson("/api/v1/allocation-policies/{$selfId}/approve")
            ->assertStatus(403)
            ->assertJsonPath('error', 'FUND_SELF_APPROVAL_VIOLATION');
        // Reject works from another checker
        Sanctum::actingAs($this->operator);
        $this->postJson("/api/v1/allocation-policies/{$selfId}/reject", ['reason' => 'No perm'])->assertStatus(403);

        // Approver approves operator's policy
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/allocation-policies/{$policyId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', AllocationPolicy::STATUS_APPROVED);

        // Preview calculation
        $this->postJson("/api/v1/allocation-policies/{$policyId}/preview-calculation", ['units_count' => 100])
            ->assertStatus(200)
            ->assertJsonPath('data.total_allocated', '1500000.00');

        // Operator accrues entitlements idempotently
        Sanctum::actingAs($this->operator);
        $accrueRes = $this->postJson("/api/v1/allocation-policies/{$policyId}/accrue-entitlements", [
            'fund_allocation_id' => $fundAlloc->id,
            'receivable_id' => $invoice->id,
            'counterparty_id' => $school->id,
            'batch_key' => 'API-BATCH-01',
            'units_count' => 100,
        ])->assertStatus(201);

        $entitlements = $accrueRes->json('data');
        $kamadEnt = collect($entitlements)->firstWhere('recipient_code', 'KAMAD');
        $supplierEnt = collect($entitlements)->firstWhere('recipient_code', 'SUPPLIER_CETAK');

        $this->getJson('/api/v1/allocation-entitlements')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        // Internal KAMAD blocked cleanly with HTTP 422 ALLOCATION_FULL_SETTLEMENT_REQUIRED before invoice PAID
        $this->postJson('/api/v1/fund-realizations', [
            'fund_allocation_id' => $fundAlloc->id,
            'allocation_entitlement_id' => $kamadEnt['id'],
            'realization_date' => '2026-07-14',
            'bank_account_id' => $this->giro304->id,
            'amount' => '500000.00',
            'description' => 'Cair Kamad sebelum Lunas',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'ALLOCATION_FULL_SETTLEMENT_REQUIRED');

        // Supplier advance succeeds cleanly
        $supCreate = $this->postJson('/api/v1/fund-realizations', [
            'fund_allocation_id' => $fundAlloc->id,
            'allocation_entitlement_id' => $supplierEnt['id'],
            'realization_date' => '2026-07-14',
            'bank_account_id' => $this->giro304->id,
            'amount' => '1000000.00',
            'description' => 'Advance Cetak via API',
        ])->assertStatus(201);
        $supId = (int) $supCreate->json('data.id');
        $this->postJson("/api/v1/fund-realizations/{$supId}/submit")->assertStatus(200);
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/fund-realizations/{$supId}/approve")->assertStatus(200);

        // Settle invoice -> KAMAD unlocks -> realizes cleanly
        $receipt = app(PaymentReceiptService::class)->registerManual(new RegisterPaymentReceiptDTO(
            organizationId: $this->org->id,
            bankAccountId: $this->giro304->id,
            receiptDate: '2026-07-20',
            amount: '5650000.00',
            counterpartyId: $school->id,
            paymentMethod: 'bank_transfer',
            payerName: $school->name,
        ), $this->operator);
        app(PaymentAllocationEngine::class)->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $invoice->id,
            allocationDate: '2026-07-20'
        ), $this->approver);

        $this->assertSame(
            AllocationEntitlement::GATE_ELIGIBLE,
            AllocationEntitlement::withoutGlobalScopes()->findOrFail($kamadEnt['id'])->settlement_gate_status
        );

        Sanctum::actingAs($this->operator);
        $this->postJson('/api/v1/fund-realizations', [
            'fund_allocation_id' => $fundAlloc->id,
            'allocation_entitlement_id' => $kamadEnt['id'],
            'realization_date' => '2026-07-25',
            'bank_account_id' => $this->giro304->id,
            'amount' => '500000.00',
            'description' => 'Cair Kamad setelah LUNAS',
        ])->assertStatus(201);
    }
}
