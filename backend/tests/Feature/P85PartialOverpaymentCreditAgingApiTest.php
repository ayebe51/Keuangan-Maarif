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
use Tests\Support\VerifiedBankReceiptHelper;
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
        return VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankAccount->id,
            $amount,
            $date,
            $this->maker,
            $this->school->id
        );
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

    public function test_overpayment_and_credit_balance_application_via_api(): void
    {
        $invMar = $this->createIssuedInvoice('5000000.00', '2026-03-01', '2026-03-20');
        $invApr = $this->createIssuedInvoice('2000000.00', '2026-04-01', '2026-04-20');
        $receipt = $this->createReceipt('6500000.00', '2026-03-10');

        Sanctum::actingAs($this->checker);

        // Overpayment allocation via API
        $overRes = $this->postJson('/api/v1/receivable-allocations/overpayment', [
            'payment_receipt_id' => $receipt->id,
            'invoice_id' => $invMar->id,
            'allocation_date' => '2026-03-10',
        ], ['Idempotency-Key' => 'api-overpay-1']);
        $overRes->assertStatus(201);
        $overRes->assertJsonPath('data.amount', '5000000.00');
        $overRes->assertJsonPath('data.overpayment_amount', '1500000.00');
        $overRes->assertJsonPath('data.receivable.outstanding_amount', '0.00');

        $creditId = $overRes->json('data.generated_overpayment_credit.id');
        $this->assertNotNull($creditId);

        // List & show credit balance
        $this->getJson('/api/v1/credit-balances')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/credit-balances/{$creditId}")
            ->assertStatus(200)
            ->assertJsonPath('data.available_amount', '1500000.00')
            ->assertJsonPath('reconstructed_available_balance', '1500000.00');

        // Counterparty credit summary
        $this->getJson("/api/v1/counterparties/{$this->school->id}/credit-balances")
            ->assertStatus(200)
            ->assertJsonPath('data.overpayment_credit_amount', '1500000.00')
            ->assertJsonPath('data.available_credit_balance', '1500000.00');

        // Creator (checker) CANNOT self-approve or self-apply credit balance -> 403
        $this->postJson("/api/v1/credit-balances/{$creditId}/approve")->assertStatus(403);
        $this->postJson('/api/v1/credit-balances/apply', [
            'credit_balance_id' => $creditId,
            'invoice_id' => $invApr->id,
            'amount' => '1500000.00',
            'application_date' => '2026-04-05',
        ])->assertStatus(403);

        // Distinct approver2 CANNOT apply credit balance BEFORE explicit approval -> 422 (M-05 / Governance 2A)
        Sanctum::actingAs($this->approver2);
        $this->postJson('/api/v1/credit-balances/apply', [
            'credit_balance_id' => $creditId,
            'invoice_id' => $invApr->id,
            'amount' => '1500000.00',
            'application_date' => '2026-04-05',
        ])->assertStatus(422);

        // Authorized distinct approver2 explicitly approves credit balance -> 200 (approved_by != created_by)
        $this->postJson("/api/v1/credit-balances/{$creditId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.approved_by', $this->approver2->id);

        // Authorized credit application by approver2 via canonical /unapplied-cash/allocate-to-receivable
        $applyRes = $this->postJson('/api/v1/unapplied-cash/allocate-to-receivable', [
            'credit_balance_id' => $creditId,
            'receivable_id' => $invApr->id,
            'allocation_amount' => '1500000.00',
            'allocation_date' => '2026-04-05',
            'notes' => 'Pemotongan kredit Maret ke tagihan April',
        ], ['Idempotency-Key' => 'api-credit-apply-1']);
        $applyRes->assertStatus(200);
        $applyRes->assertJsonPath('data.amount', '1500000.00');
        $applyRes->assertJsonPath('data.credit_balance.status', CreditBalanceStatus::FULLY_APPLIED->value);
        $applyRes->assertJsonPath('data.receivable.outstanding_amount', '500000.00');

        // Verify GL Account 1210 (500k) and Account 2200 (0.00) directly from posted journal_lines
        $acc1210 = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $acc2200 = Account::where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();

        $arNet = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.organization_id', $this->orgA->id)
            ->where('journal_lines.account_id', $acc1210->id)
            ->where('journal_entries.status', JournalEntry::STATUS_POSTED)
            ->get()
            ->reduce(fn (string $carry, $l) => bcadd($carry, bcsub((string) $l->debit, (string) $l->credit, 2), 2), '0.00');

        $u2200Net = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.organization_id', $this->orgA->id)
            ->where('journal_lines.account_id', $acc2200->id)
            ->where('journal_entries.status', JournalEntry::STATUS_POSTED)
            ->get()
            ->reduce(fn (string $carry, $l) => bcadd($carry, bcsub((string) $l->credit, (string) $l->debit, 2), 2), '0.00');

        $this->assertEquals('500000.00', $arNet);
        $this->assertEquals('0.00', $u2200Net);
    }

    public function test_unapplied_payment_resolution_without_second_bank_debit_via_api(): void
    {
        $invoice = $this->createIssuedInvoice('3000000.00', '2026-03-01', '2026-03-20');
        $acc1120 = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $acc2200 = Account::where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();

        // Post actual Phase 7 Unapplied Cash Journal: Dr 1120 3.5M / Cr 2200 3.5M
        $postingService = app(JournalPostingService::class);
        $uDraft = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-09',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'description' => 'Phase 7 Unapplied Cash 3.5M',
            'lines' => [
                ['account_id' => $acc1120->id, 'debit' => '3500000.00', 'credit' => '0.00'],
                ['account_id' => $acc2200->id, 'debit' => '0.00', 'credit' => '3500000.00'],
            ],
        ], $this->maker);
        $uPosted = $postingService->post($uDraft, $this->checker);

        $bt = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $this->fiscalPeriodMar->id,
            'transaction_number' => 'BT-UNAPP-API-1',
            'transaction_date' => '2026-03-09',
            'transaction_type' => 'UNAPPLIED_CASH',
            'direction' => 'IN',
            'amount' => '3500000.00',
            'description' => 'Unapplied cash receipt already posted to 2200',
            'target_account_id' => $acc2200->id,
            'posted_journal_entry_id' => $uPosted->id,
            'status' => 'posted',
        ]);

        JournalEntrySource::create([
            'organization_id' => $this->orgA->id,
            'journal_entry_id' => $uPosted->id,
            'source_type' => JournalEntrySource::TYPE_BUSINESS_TRANSACTION,
            'source_id' => $bt->id,
            'business_transaction_id' => $bt->id,
            'leg_role' => JournalEntrySource::ROLE_PRIMARY,
        ]);

        $bt9001 = VerifiedBankReceiptHelper::createVerifiedBankTx($this->orgA->id, $this->bankAccount->id, '3500000.00', '2026-03-09');
        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/9001',
            'bank_transaction_id' => $bt9001->id,
            'business_transaction_id' => $bt->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-09',
            'amount' => '3500000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '3500000.00',
            'status' => PaymentReceiptStatus::REQUIRES_REVIEW,
            'review_reason' => 'UNKNOWN_PAYER',
            'created_by' => $this->maker->id,
        ]);

        Sanctum::actingAs($this->checker);

        $this->getJson('/api/v1/payment-receipts/unapplied-summary')
            ->assertStatus(200)
            ->assertJsonPath('data.posted_in_gl_2200_total', '3500000.00');

        $res = $this->postJson("/api/v1/payment-receipts/{$receipt->id}/resolve-unapplied", [
            'counterparty_id' => $this->school->id,
            'invoice_id' => $invoice->id,
            'resolution_date' => '2026-03-12',
            'allow_overpayment' => true,
            'notes' => 'Diverifikasi dari bukti transfer',
        ]);

        $res->assertStatus(200);
        $res->assertJsonPath('data.allocation.amount', '3000000.00');
        $res->assertJsonPath('data.allocation.overpayment_amount', '500000.00');
        $res->assertJsonPath('data.credit_balance.available_amount', '500000.00');
    }

    public function test_p87_aging_reconciliation_routes_and_credit_endpoints_enforce_tenant_isolation(): void
    {
        $invoice = $this->createIssuedInvoice('4000000.00', '2026-03-01', '2026-03-15');
        $r1 = $this->createReceipt('4500000.00', '2026-03-18');

        Sanctum::actingAs($this->checker);
        $this->postJson('/api/v1/receivable-allocations/overpayment', [
            'payment_receipt_id' => $r1->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-18',
        ])->assertStatus(201);

        // Verify all 4 P8.7 endpoints (AR Aging & Subledger Reconciliation) are active in P8.7
        $this->getJson('/api/v1/reports/receivable-aging?as_of_date=2026-03-31')->assertStatus(200);
        $this->getJson('/api/v1/reports/receivable-aging/detail?as_of_date=2026-03-31')->assertStatus(200);
        $this->getJson("/api/v1/counterparties/{$this->school->id}/receivable-balance")->assertStatus(200);
        $this->getJson('/api/v1/reports/subledger-reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('data.reconciliation_status', 'BALANCED');

        // Tenant B isolation check on P8.5 credit balances and P8.7 counterparty balance
        Sanctum::actingAs($this->orgBUser);
        TenantContext::setTenantId($this->orgB->id);

        $this->getJson('/api/v1/credit-balances')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        $this->getJson("/api/v1/counterparties/{$this->school->id}/credit-balances")
            ->assertStatus(200)
            ->assertJsonPath('data.available_credit_balance', '0.00');

        $this->getJson("/api/v1/counterparties/{$this->school->id}/receivable-balance")
            ->assertStatus(404);
    }

    public function test_rbac_and_period_lock_enforcement_via_api(): void
    {
        $invoice = $this->createIssuedInvoice('1000000.00', '2026-03-01', '2026-03-20');
        $receipt = $this->createReceipt('500000.00', '2026-03-10');

        // REPORT_VIEWER cannot allocate partial payment (403)
        Sanctum::actingAs($this->viewer);
        $this->postJson('/api/v1/receivable-allocations/partial', [
            'payment_receipt_id' => $receipt->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-10',
        ])->assertStatus(403);

        // REPORT_VIEWER CAN view P8.5 credit balances (200)
        $this->getJson('/api/v1/credit-balances')->assertStatus(200);

        // ACCOUNTING_OPERATOR cannot apply credit balance (requires journal.approve / approver) -> 403
        Sanctum::actingAs($this->operator);
        $this->postJson('/api/v1/credit-balances/apply', [
            'credit_balance_id' => 999,
            'invoice_id' => $invoice->id,
            'amount' => '100000.00',
        ])->assertStatus(403);

        // Close March fiscal period -> allocation on March date MUST return 409 Conflict
        app(FiscalPeriodService::class)->closePeriod($this->fiscalPeriodMar, $this->maker);

        Sanctum::actingAs($this->checker);
        $this->postJson('/api/v1/receivable-allocations/partial', [
            'payment_receipt_id' => $receipt->id,
            'invoice_id' => $invoice->id,
            'allocation_date' => '2026-03-15',
        ])->assertStatus(409);
    }

    public function test_unapplied_credit_reverse_endpoint_enforces_rbac_and_maker_checker(): void
    {
        $receipt = $this->createReceipt('750000.00', '2026-03-11');

        // Park as UNAPPLIED_CREDIT by checker (creator = checker)
        Sanctum::actingAs($this->checker);
        $parkRes = $this->postJson("/api/v1/payment-receipts/{$receipt->id}/resolve-unapplied", [
            'counterparty_id' => $this->school->id,
            'park_as_credit' => true,
            'resolution_date' => '2026-03-12',
            'notes' => 'Titipan sementara',
        ]);
        $parkRes->assertStatus(200);
        $creditId = $parkRes->json('data.credit_balance.id');
        $this->assertNotNull($creditId);

        // REPORT_VIEWER cannot reverse credit balance -> 403
        Sanctum::actingAs($this->viewer);
        $this->postJson("/api/v1/credit-balances/{$creditId}/reverse", [
            'reason' => 'Unauthorized attempt',
        ])->assertStatus(403);

        // Creator (checker) cannot self-reverse their own credit balance -> 403 (DEC-002)
        Sanctum::actingAs($this->checker);
        $this->postJson("/api/v1/credit-balances/{$creditId}/reverse", [
            'reason' => 'Self-reversal attempt',
        ])->assertStatus(403);

        // Distinct authorized Checker (approver2) succeeds -> 200 and restores receipt
        Sanctum::actingAs($this->approver2);
        $revRes = $this->postJson("/api/v1/credit-balances/{$creditId}/reverse", [
            'reason' => 'Koreksi salah park titipan kas',
            'reversal_date' => '2026-03-14',
        ]);
        $revRes->assertStatus(200)
            ->assertJsonPath('data.status', CreditBalanceStatus::REVERSED->value)
            ->assertJsonPath('data.available_amount', '0.00');

        $receipt->refresh();
        $this->assertEquals('750000.00', (string) $receipt->unallocated_amount);
        $this->assertEquals(PaymentReceiptStatus::IDENTIFIED, $receipt->status);
    }
}
