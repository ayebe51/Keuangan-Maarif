<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentAllocationApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $maker;

    private User $checker;

    private BankAccount $bankAccount;

    private Counterparty $school;

    private BillingType $billingType;

    private FiscalPeriod $fiscalPeriod;

    private InvoiceService $invoiceService;

    private PaymentReceiptService $receiptService;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::setTenantId(null);

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);

        $this->orgA = Organization::first();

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

        $this->bankAccount = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_number' => '1234567890',
            'bank_name' => 'Bank BRI',
            'account_name' => 'LP Ma\'arif NU PCNU Cilacap',
            'is_active' => true,
        ]);

        $accBank = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->bankAccount->account_id = $accBank->id;
        $this->bankAccount->save();

        $this->school = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MI Ma\'arif Kroya',
            'code' => 'MI-KROYA-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->fiscalPeriod = FiscalPeriod::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Maret 2026',
            'code' => 'FP-2026-03',
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => 'open',
        ]);

        $accRec = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $accRev = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        $this->billingType = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'IURAN_RUTIN',
            'name' => 'Iuran Rutin Lembaga',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $accRev->id,
            'receivable_account_id' => $accRec->id,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);

        $this->invoiceService = app(InvoiceService::class);
        $this->receiptService = app(PaymentReceiptService::class);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function createIssuedInvoice(string $amount = '600000.00'): Receivable
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-05',
            dueDate: '2026-03-25',
            billingPeriod: '2026-03',
            items: [
                new InvoiceItemDTO(
                    billingTypeId: $this->billingType->id,
                    tariffVersionId: null,
                    itemName: 'Iuran Maret',
                    quantity: 1,
                    unitPrice: $amount
                ),
            ],
            bankAccountId: $this->bankAccount->id
        );

        $draft = $this->invoiceService->createDraft($dto, $this->maker);
        $submitted = $this->invoiceService->submitForApproval($draft, $this->maker);
        $approved = $this->invoiceService->approve($submitted, $this->checker);

        return $this->invoiceService->issue($approved, $this->checker);
    }

    public function test_can_allocate_payment_receipt_to_invoice_via_api(): void
    {
        $invoice = $this->createIssuedInvoice('600000.00');

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '600000.00',
            'counterparty_id' => $this->school->id,
            'description' => 'Transfer BRI MI Kroya',
        ]);
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        Sanctum::actingAs($this->checker);

        $payload = [
            'payment_receipt_id' => $receipt->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-10',
            'notes' => 'Pelunasan tagihan melalui API',
        ];

        $response = $this->postJson('/api/v1/receivable-allocations', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('data.amount', '600000.00');
        $response->assertJsonPath('data.status', AllocationStatus::ALLOCATED->value);

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
    }

    public function test_cannot_allocate_payment_with_amount_mismatch_via_api(): void
    {
        $invoice = $this->createIssuedInvoice('600000.00');

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '400000.00', // Mismatch!
            'counterparty_id' => $this->school->id,
        ]);
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        Sanctum::actingAs($this->checker);

        $payload = [
            'payment_receipt_id' => $receipt->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-10',
        ];

        $response = $this->postJson('/api/v1/receivable-allocations', $payload);

        $response->assertStatus(422);
        $response->assertJsonFragment([
            'message' => 'Nominal pembayaran (Rp 400000.00) tidak cocok dengan kewajiban tagihan (Rp 600000.00). Pada Subfase P8.4, hanya pelunasan pas 100% (Exact Settlement) yang diizinkan. Pembayaran parsial / berlebih memerlukan penanganan P8.5.',
        ]);
    }

    public function test_maker_checker_enforced_via_api_creator_cannot_self_allocate(): void
    {
        $invoice = $this->createIssuedInvoice('600000.00');

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '600000.00',
            'counterparty_id' => $this->school->id,
        ]);
        // Maker registers receipt
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        // Maker attempts self-allocation via API
        Sanctum::actingAs($this->maker);

        $payload = [
            'payment_receipt_id' => $receipt->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-10',
        ];

        $response = $this->postJson('/api/v1/receivable-allocations', $payload);

        $response->assertStatus(403);
        $response->assertJsonFragment([
            'message' => "Prinsip Segregation of Duties (Maker-Checker): Pengguna #{$this->maker->id} yang mencatat penerimaan dilarang mengalokasikan dan memposting jurnal pelunasan sendiri.",
        ]);
    }

    public function test_can_list_allocations_via_api(): void
    {
        $invoice = $this->createIssuedInvoice('600000.00');

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '600000.00',
            'counterparty_id' => $this->school->id,
        ]);
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        Sanctum::actingAs($this->checker);

        $this->postJson('/api/v1/receivable-allocations', [
            'payment_receipt_id' => $receipt->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-10',
        ])->assertStatus(201);

        $response = $this->getJson('/api/v1/receivable-allocations');

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
    }

    public function test_can_show_allocation_details_via_api(): void
    {
        $invoice = $this->createIssuedInvoice('600000.00');

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '600000.00',
            'counterparty_id' => $this->school->id,
        ]);
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        Sanctum::actingAs($this->checker);

        $created = $this->postJson('/api/v1/receivable-allocations', [
            'payment_receipt_id' => $receipt->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-10',
        ])->json('data');

        $response = $this->getJson("/api/v1/receivable-allocations/{$created['id']}");

        $response->assertStatus(200);
        $response->assertJsonPath('data.id', $created['id']);
        $response->assertJsonPath('data.amount', '600000.00');
    }

    public function test_can_reverse_allocation_via_api(): void
    {
        $invoice = $this->createIssuedInvoice('600000.00');

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '600000.00',
            'counterparty_id' => $this->school->id,
        ]);
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        Sanctum::actingAs($this->checker);

        $created = $this->postJson('/api/v1/receivable-allocations', [
            'payment_receipt_id' => $receipt->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-10',
        ])->json('data');

        $response = $this->postJson("/api/v1/receivable-allocations/{$created['id']}/reverse", [
            'reason' => 'Koreksi salah alokasi invoice',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.status', AllocationStatus::REVERSED->value);

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::ISSUED, $invoice->status);
        $this->assertEquals('600000.00', (string) $invoice->outstanding_amount);
    }
}
