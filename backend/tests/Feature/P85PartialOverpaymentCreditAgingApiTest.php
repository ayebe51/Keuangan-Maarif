<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\CreditBalanceStatus;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P85PartialOverpaymentCreditAgingApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $maker;

    private User $checker;

    private User $approver2;

    private User $viewer;

    private User $operator;

    private User $orgBUser;

    private BankAccount $bankAccount;

    private Counterparty $school;

    private BillingType $billingType;

    private FiscalPeriod $fiscalPeriodMar;

    private InvoiceService $invoiceService;

    private PaymentReceiptService $receiptService;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::setTenantId(null);

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);

        $this->orgA = Organization::first();
        $this->orgB = Organization::where('id', '!=', $this->orgA->id)->first() ?? Organization::create([
            'name' => 'Organisasi B',
            'code' => 'ORG-B',
            'is_active' => true,
        ]);

        $this->seed(CoaSeeder::class);

        $this->maker = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->maker->assignRole(Role::ACCOUNTING_ADMIN);

        $this->checker = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->checker->assignRole(Role::APPROVER);

        $this->approver2 = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->approver2->assignRole(Role::APPROVER);

        $this->viewer = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->viewer->assignRole(Role::REPORT_VIEWER);

        $this->operator = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->operator->assignRole(Role::ACCOUNTING_OPERATOR);

        $this->orgBUser = User::factory()->create(['organization_id' => $this->orgB->id, 'is_active' => true]);
        $this->orgBUser->assignRole(Role::ACCOUNTING_ADMIN);

        $accBank = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->bankAccount = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_number' => '1234567890',
            'bank_name' => 'Bank BRI',
            'account_name' => 'LP Ma\'arif NU PCNU Cilacap',
            'account_id' => $accBank->id,
            'is_active' => true,
        ]);

        $this->school = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MI Ma\'arif Sidareja',
            'code' => 'MI-SDR-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->fiscalPeriodMar = FiscalPeriod::where('organization_id', $this->orgA->id)
            ->where('code', '2026-03')
            ->firstOrFail();

        FiscalPeriod::firstOrCreate(
            ['organization_id' => $this->orgA->id, 'code' => '2026-04'],
            [
                'name' => 'April 2026',
                'period_type' => 'monthly',
                'start_date' => '2026-04-01',
                'end_date' => '2026-04-30',
                'status' => 'open',
            ]
        );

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

    private function createIssuedInvoice(string $amount, string $issueDate = '2026-03-01', string $dueDate = '2026-03-20'): Receivable
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->school->id,
            receivableType: 'school_fee',
            issueDate: $issueDate,
            dueDate: $dueDate,
            billingPeriod: substr($issueDate, 0, 7),
            items: [
                new InvoiceItemDTO($this->billingType->id, null, 'Iuran Madrasah', 1, $amount),
            ],
            bankAccountId: $this->bankAccount->id
        );

        $draft = $this->invoiceService->createDraft($dto, $this->maker);
        $submitted = $this->invoiceService->submitForApproval($draft, $this->maker);
        $approved = $this->invoiceService->approve($submitted, $this->checker);

        return $this->invoiceService->issue($approved, $this->checker);
    }

    private function createReceipt(string $amount, string $date = '2026-03-10'): PaymentReceipt
    {
        return $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => $date,
            'amount' => $amount,
            'counterparty_id' => $this->school->id,
        ]), $this->maker);
    }

    public function test_partial_payment_lifecycle_and_allocation_history_via_api(): void
    {
        $invoice = $this->createIssuedInvoice('10000000.00');
        $r1 = $this->createReceipt('4000000.00', '2026-03-10');
        $r2 = $this->createReceipt('3000000.00', '2026-03-15');
        $r3 = $this->createReceipt('3000000.00', '2026-03-20');

        Sanctum::actingAs($this->checker);

        // First partial payment
        $res1 = $this->postJson('/api/v1/receivable-allocations/partial', [
            'payment_receipt_id' => $r1->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-10',
        ], ['Idempotency-Key' => 'api-partial-1']);
        $res1->assertStatus(201);
        $res1->assertJsonPath('data.amount', '4000000.00');
        $res1->assertJsonPath('data.receivable.status', InvoiceStatus::PARTIALLY_PAID->value);
        $res1->assertJsonPath('data.receivable.outstanding_amount', '6000000.00');

        // Idempotent replay with same header returns identical allocation
        $replay1 = $this->postJson('/api/v1/receivable-allocations/partial', [
            'payment_receipt_id' => $r1->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-10',
        ], ['Idempotency-Key' => 'api-partial-1']);
        $replay1->assertStatus(201);
        $this->assertEquals($res1->json('data.id'), $replay1->json('data.id'));

        // Second partial payment
        $this->postJson('/api/v1/receivable-allocations/partial', [
            'payment_receipt_id' => $r2->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-15',
        ])->assertStatus(201)->assertJsonPath('data.receivable.outstanding_amount', '3000000.00');

        // Final settlement
        $this->postJson('/api/v1/receivable-allocations/partial', [
            'payment_receipt_id' => $r3->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-20',
        ])->assertStatus(201)
            ->assertJsonPath('data.receivable.status', InvoiceStatus::PAID->value)
            ->assertJsonPath('data.receivable.outstanding_amount', '0.00');

        // Invoice allocation history endpoint
        $historyRes = $this->getJson("/api/v1/receivables/{$invoice->id}/allocations");
        $historyRes->assertStatus(200);
        $historyRes->assertJsonCount(3, 'data.allocations');
        $historyRes->assertJsonPath('data.paid_amount', '10000000.00');

        // Receipt allocation history endpoint
        $receiptHistoryRes = $this->getJson("/api/v1/payment-receipts/{$r1->id}/allocations");
        $receiptHistoryRes->assertStatus(200);
        $receiptHistoryRes->assertJsonCount(1, 'data.allocations');
    }
}
