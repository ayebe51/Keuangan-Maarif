<?php

namespace Tests\Unit;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\CreditBalanceStatus;
use App\Domain\Receivable\Enums\CreditBalanceType;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\InsufficientOutstandingAmountException;
use App\Domain\Receivable\Exceptions\InsufficientReceiptBalanceException;
use App\Domain\Receivable\Exceptions\InvalidCreditBalanceUsageException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\CreditBalanceService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartialPaymentAndOverpaymentTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $maker;

    private User $checker;

    private User $approver2;

    private BankAccount $bankAccount;

    private Counterparty $school;

    private BillingType $billingType;

    private FiscalPeriod $fiscalPeriod;

    private InvoiceService $invoiceService;

    private PaymentReceiptService $receiptService;

    private PaymentAllocationEngine $allocationEngine;

    private CreditBalanceService $creditBalanceService;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::setTenantId(null);

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->orgA = Organization::first();
        $this->seed(CoaSeeder::class);

        $this->maker = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->checker = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->approver2 = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);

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
            'name' => 'MTs Ma\'arif 01 Cilacap',
            'code' => 'MTS-CLP-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->fiscalPeriod = FiscalPeriod::where('organization_id', $this->orgA->id)
            ->where('code', '2026-03')
            ->first() ?? FiscalPeriod::create([
                'organization_id' => $this->orgA->id,
                'name' => 'Maret 2026',
                'code' => '2026-03',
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
        $this->allocationEngine = app(PaymentAllocationEngine::class);
        $this->creditBalanceService = app(CreditBalanceService::class);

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
                new InvoiceItemDTO(
                    billingTypeId: $this->billingType->id,
                    tariffVersionId: null,
                    itemName: 'Tagihan Iuran Madrasah',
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

    private function createReceipt(string $amount, string $date = '2026-03-10'): PaymentReceipt
    {
        $dto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => $date,
            'amount' => $amount,
            'counterparty_id' => $this->school->id,
            'description' => "Transfer Rp {$amount}",
        ]);

        return $this->receiptService->registerManual($dto, $this->maker);
    }

    public function test_partial_payment_transitions_invoice_from_issued_to_partially_paid_to_paid(): void
    {
        // Invoice Rp 10.000.000 -> Payment 1: 4M (rem 6M) -> Payment 2: 3M (rem 3M) -> Payment 3: 3M (rem 0M)
        $invoice = $this->createIssuedInvoice('10000000.00');
        $r1 = $this->createReceipt('4000000.00', '2026-03-10');
        $r2 = $this->createReceipt('3000000.00', '2026-03-15');
        $r3 = $this->createReceipt('3000000.00', '2026-03-20');

        // Payment 1: 4M
        $a1 = $this->allocationEngine->allocatePartial(
            new AllocatePaymentDTO($r1->id, $invoice->id, '2026-03-10', 'Cicilan 1'),
            $this->checker
        );
        $invoice->refresh();
        $r1->refresh();
        $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $invoice->status);
        $this->assertEquals('4000000.00', (string) $invoice->paid_amount);
        $this->assertEquals('6000000.00', (string) $invoice->outstanding_amount);
        $this->assertEquals(PaymentReceiptStatus::ALLOCATED, $r1->status);
        $this->assertEquals('0.00', (string) $r1->unallocated_amount);
        $this->assertEquals('4000000.00', (string) $r1->allocated_amount);

        // Payment 2: 3M
        $a2 = $this->allocationEngine->allocatePartial(
            new AllocatePaymentDTO($r2->id, $invoice->id, '2026-03-15', 'Cicilan 2'),
            $this->checker
        );
        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $invoice->status);
        $this->assertEquals('7000000.00', (string) $invoice->paid_amount);
        $this->assertEquals('3000000.00', (string) $invoice->outstanding_amount);

        // Payment 3: 3M (final settlement)
        $a3 = $this->allocationEngine->allocatePartial(
            new AllocatePaymentDTO($r3->id, $invoice->id, '2026-03-20', 'Pelunasan akhir'),
            $this->checker
        );
        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);
        $this->assertEquals('10000000.00', (string) $invoice->paid_amount);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);

        // Verify allocation history has all 3 distinct allocations
        $history = $this->allocationEngine->getInvoiceAllocationHistory($invoice->id, $this->orgA->id);
        $this->assertCount(3, $history);
        $this->assertEquals([$a1->id, $a2->id, $a3->id], $history->pluck('id')->all());
    }

    public function test_single_receipt_split_across_multiple_invoices_tracks_available_balance(): void
    {
        $inv1 = $this->createIssuedInvoice('2000000.00');
        $inv2 = $this->createIssuedInvoice('3000000.00');
        $receipt = $this->createReceipt('5000000.00');

        // Allocate 2M to inv1
        $this->allocationEngine->allocatePartial(
            new AllocatePaymentDTO($receipt->id, $inv1->id, '2026-03-12', 'Bagian 1', '2000000.00', true),
            $this->checker
        );

        $receipt->refresh();
        $inv1->refresh();
        $this->assertEquals(PaymentReceiptStatus::PARTIALLY_ALLOCATED, $receipt->status);
        $this->assertEquals('2000000.00', (string) $receipt->allocated_amount);
        $this->assertEquals('3000000.00', (string) $receipt->unallocated_amount);
        $this->assertEquals(InvoiceStatus::PAID, $inv1->status);

        // Allocate remaining 3M to inv2
        $this->allocationEngine->allocatePartial(
            new AllocatePaymentDTO($receipt->id, $inv2->id, '2026-03-12', 'Bagian 2', '3000000.00', true),
            $this->checker
        );

        $receipt->refresh();
        $inv2->refresh();
        $this->assertEquals(PaymentReceiptStatus::ALLOCATED, $receipt->status);
        $this->assertEquals('5000000.00', (string) $receipt->allocated_amount);
        $this->assertEquals('0.00', (string) $receipt->unallocated_amount);
        $this->assertEquals(InvoiceStatus::PAID, $inv2->status);
    }

    public function test_cannot_allocate_more_than_receipt_available_balance(): void
    {
        $invoice = $this->createIssuedInvoice('5000000.00');
        $receipt = $this->createReceipt('2000000.00');

        $this->expectException(InsufficientReceiptBalanceException::class);

        $this->allocationEngine->allocatePartial(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10', null, '2500000.00', true),
            $this->checker
        );
    }

    public function test_cannot_over_allocate_invoice_without_overpayment_flag(): void
    {
        $invoice = $this->createIssuedInvoice('5000000.00');
        $receipt = $this->createReceipt('6500000.00');

        $this->expectException(InsufficientOutstandingAmountException::class);

        $this->allocationEngine->allocatePartial(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10', null, '6500000.00', true, false),
            $this->checker
        );
    }

    public function test_duplicate_partial_allocation_is_idempotent_with_same_idempotency_key(): void
    {
        $invoice = $this->createIssuedInvoice('5000000.00');
        $receipt = $this->createReceipt('2000000.00');

        $dto = new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $invoice->id,
            allocationDate: '2026-03-10',
            notes: 'Cicilan idempoten',
            allocationAmount: '2000000.00',
            allowPartial: true,
            idempotencyKey: 'idem-partial-001'
        );

        $first = $this->allocationEngine->allocate($dto, $this->checker);
        $second = $this->allocationEngine->allocate($dto, $this->checker);

        $this->assertEquals($first->id, $second->id);
        $invoice->refresh();
        $this->assertEquals('2000000.00', (string) $invoice->paid_amount);
        $this->assertEquals('3000000.00', (string) $invoice->outstanding_amount);
    }

    public function test_partial_allocation_reversal_restores_partially_paid_and_then_issued(): void
    {
        $invoice = $this->createIssuedInvoice('10000000.00');
        $r1 = $this->createReceipt('4000000.00', '2026-03-10');
        $r2 = $this->createReceipt('6000000.00', '2026-03-15');

        $a1 = $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($r1->id, $invoice->id, '2026-03-10'), $this->checker);
        $a2 = $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($r2->id, $invoice->id, '2026-03-15'), $this->checker);

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);

        // Reverse second allocation -> invoice goes back to PARTIALLY_PAID (4M paid, 6M outstanding)
        $rev2 = $this->allocationEngine->reverse($a2->id, 'Salah nominal transfer', $this->checker, '2026-03-16');
        $this->assertEquals(AllocationStatus::REVERSED, $rev2->status);

        $invoice->refresh();
        $r2->refresh();
        $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $invoice->status);
        $this->assertEquals('4000000.00', (string) $invoice->paid_amount);
        $this->assertEquals('6000000.00', (string) $invoice->outstanding_amount);
        $this->assertEquals('6000000.00', (string) $r2->unallocated_amount);
        $this->assertEquals(PaymentReceiptStatus::IDENTIFIED, $r2->status);

        // Reverse first allocation -> invoice goes back to ISSUED (0 paid, 10M outstanding)
        $this->allocationEngine->reverse($a1->id, 'Koreksi lanjutan', $this->checker, '2026-03-17');
        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::ISSUED, $invoice->status);
        $this->assertEquals('0.00', (string) $invoice->paid_amount);
        $this->assertEquals('10000000.00', (string) $invoice->outstanding_amount);
    }
}
