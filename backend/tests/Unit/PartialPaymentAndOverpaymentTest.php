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
use Tests\Support\VerifiedBankReceiptHelper;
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
        return VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankAccount->id,
            $amount,
            $date,
            $this->maker,
            $this->school->id,
            "Transfer Rp {$amount}"
        );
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

    public function test_overpayment_condition_a_creates_balanced_compound_journal_and_credit_balance(): void
    {
        // Outstanding: Rp 5.000.000, Payment Receipt: Rp 6.500.000 => Excess: Rp 1.500.000
        $invoice = $this->createIssuedInvoice('5000000.00');
        $receipt = $this->createReceipt('6500000.00', '2026-03-12');

        $allocation = $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-12', 'Pembayaran lebih', null, false, true, 'idem-overpay-a'),
            $this->checker
        );

        // Allocation & Invoice invariants (NEVER negative receivable!)
        $this->assertEquals('5000000.00', (string) $allocation->amount);
        $this->assertEquals('1500000.00', (string) $allocation->overpayment_amount);

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);
        $this->assertEquals('5000000.00', (string) $invoice->paid_amount);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);

        $receipt->refresh();
        $this->assertEquals(PaymentReceiptStatus::ALLOCATED, $receipt->status);
        $this->assertEquals('5000000.00', (string) $receipt->allocated_amount);
        $this->assertEquals('1500000.00', (string) $receipt->overpayment_amount);
        $this->assertEquals('0.00', (string) $receipt->unallocated_amount);

        // Compound Journal Entry verification: Dr 1120 6.5M / Cr 1210 5M / Cr 2200 1.5M
        $journal = $allocation->journalEntry;
        $this->assertNotNull($journal);
        $this->assertEquals(JournalEntry::STATUS_POSTED, $journal->status);
        $this->assertCount(3, $journal->lines);

        $bankLine = $journal->lines->first(fn ($l) => $l->account->code === '1120');
        $arLine = $journal->lines->first(fn ($l) => $l->account->code === '1210');
        $unappliedLine = $journal->lines->first(fn ($l) => $l->account->code === '2200');

        $this->assertEquals('6500000.00', (string) $bankLine->debit);
        $this->assertEquals('5000000.00', (string) $arLine->credit);
        $this->assertEquals('1500000.00', (string) $unappliedLine->credit);

        // Credit Balance created atomically with full traceability
        $credit = $allocation->generatedOverpaymentCredit;
        $this->assertNotNull($credit);
        $this->assertEquals(CreditBalanceType::OVERPAYMENT_CREDIT, $credit->credit_type);
        $this->assertEquals(CreditBalanceStatus::AVAILABLE, $credit->status);
        $this->assertEquals('1500000.00', (string) $credit->original_amount);
        $this->assertEquals('1500000.00', (string) $credit->available_amount);
        $this->assertEquals($receipt->id, $credit->source_payment_receipt_id);
        $this->assertEquals($invoice->id, $credit->source_receivable_id);
        $this->assertEquals($this->school->id, $credit->counterparty_id);
        $this->assertEquals($journal->id, $credit->source_journal_entry_id);

        // Duplicate replay via same idempotency key produces no duplicate credit balance
        $replayed = $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-12', 'Pembayaran lebih', null, false, true, 'idem-overpay-a'),
            $this->checker
        );
        $this->assertEquals($allocation->id, $replayed->id);
        $this->assertEquals(1, CounterpartyCreditBalance::where('source_payment_receipt_id', $receipt->id)->count());
    }

    public function test_overpayment_condition_b_unapplied_cash_posts_zero_second_bank_debit(): void
    {
        // Payment 6.5M actually posted as Unapplied Cash (Dr 1120 6.5M / Cr 2200 6.5M) in Phase 7
        $invoice = $this->createIssuedInvoice('5000000.00');
        $accBank = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $accUnapplied = Account::where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();

        $postingService = app(JournalPostingService::class);
        $uDraft = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-08',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'description' => 'Phase 7 Unapplied Cash 6.5M',
            'lines' => [
                ['account_id' => $accBank->id, 'debit' => '6500000.00', 'credit' => '0.00'],
                ['account_id' => $accUnapplied->id, 'debit' => '0.00', 'credit' => '6500000.00'],
            ],
        ], $this->maker);
        $uPosted = $postingService->post($uDraft, $this->checker);

        $businessTx = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $this->fiscalPeriod->id,
            'transaction_number' => 'BT-2026-OVERPAY-B',
            'transaction_date' => '2026-03-08',
            'transaction_type' => 'UNAPPLIED_CASH',
            'direction' => 'IN',
            'amount' => '6500000.00',
            'description' => 'Titipan kas sudah dibukukan ke 2200',
            'target_account_id' => $accUnapplied->id,
            'posted_journal_entry_id' => $uPosted->id,
            'status' => 'posted',
        ]);

        JournalEntrySource::create([
            'organization_id' => $this->orgA->id,
            'journal_entry_id' => $uPosted->id,
            'source_type' => JournalEntrySource::TYPE_BUSINESS_TRANSACTION,
            'source_id' => $businessTx->id,
            'business_transaction_id' => $businessTx->id,
            'leg_role' => JournalEntrySource::ROLE_PRIMARY,
        ]);

        $bankTx0888 = VerifiedBankReceiptHelper::createVerifiedBankTx($this->orgA->id, $this->bankAccount->id, '6500000.00', '2026-03-08', $this->school->id);

        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0888',
            'bank_transaction_id' => $bankTx0888->id,
            'business_transaction_id' => $businessTx->id,
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->school->id,
            'receipt_date' => '2026-03-08',
            'amount' => '6500000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '6500000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $this->maker->id,
        ]);

        $allocation = $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10', 'Alokasi dari unapplied cash', null, false, true),
            $this->checker
        );

        // Journal MUST be Dr 2200 Rp 5.000.000 / Cr 1210 Rp 5.000.000 — ZERO Bank debit!
        $journal = $allocation->journalEntry;
        $this->assertCount(2, $journal->lines);
        $debitLine = $journal->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $creditLine = $journal->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);

        $this->assertEquals('2200', $debitLine->account->code);
        $this->assertEquals('5000000.00', (string) $debitLine->debit);
        $this->assertEquals('1210', $creditLine->account->code);
        $this->assertEquals('5000000.00', (string) $creditLine->credit);

        // Strict invariant: zero debit to Bank 1120
        $bankDebit = $journal->lines->first(fn ($l) => $l->account->code === '1120' && bccomp((string) $l->debit, '0.00', 2) > 0);
        $this->assertNull($bankDebit, 'Condition B MUST NOT debit Bank a second time!');

        // Excess 1.5M stays tracked in CounterpartyCreditBalance
        $credit = $allocation->generatedOverpaymentCredit;
        $this->assertNotNull($credit);
        $this->assertEquals('1500000.00', (string) $credit->available_amount);
        $this->assertTrue($credit->metadata['source_already_in_gl']);
    }

    public function test_reversing_overpayment_allocation_reverses_unused_credit_balance(): void
    {
        $invoice = $this->createIssuedInvoice('5000000.00');
        $receipt = $this->createReceipt('6500000.00', '2026-03-12');

        $allocation = $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-12', null, null, false, true),
            $this->checker
        );

        $credit = $allocation->generatedOverpaymentCredit;
        $this->assertEquals('1500000.00', (string) $credit->available_amount);

        // Reverse allocation -> credit balance must become REVERSED with 0 available, receipt restored to 6.5M
        $this->allocationEngine->reverse($allocation->id, 'Batal alokasi overpayment', $this->checker, '2026-03-13');

        $credit->refresh();
        $receipt->refresh();
        $invoice->refresh();

        $this->assertEquals(CreditBalanceStatus::REVERSED, $credit->status);
        $this->assertEquals('0.00', (string) $credit->available_amount);
        $this->assertEquals('1500000.00', (string) $credit->reversed_amount);
        $this->assertEquals('0.00', $this->creditBalanceService->reconstructAvailableBalance($credit));

        $this->assertEquals('6500000.00', (string) $receipt->unallocated_amount);
        $this->assertEquals('0.00', (string) $receipt->allocated_amount);
        $this->assertEquals('0.00', (string) $receipt->overpayment_amount);

        $this->assertEquals(InvoiceStatus::ISSUED, $invoice->status);
        $this->assertEquals('5000000.00', (string) $invoice->outstanding_amount);
    }

    public function test_inactive_actor_is_rejected(): void
    {
        $invoice = $this->createIssuedInvoice('1000000.00');
        $receipt = $this->createReceipt('500000.00');

        $inactiveUser = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => false,
        ]);

        $this->expectException(InactiveActorException::class);

        $this->allocationEngine->allocatePartial(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10'),
            $inactiveUser
        );
    }

    public function test_posted_business_transaction_to_non_2200_account_is_rejected_and_never_debits_2200(): void
    {
        $invoice = $this->createIssuedInvoice('1000000.00');
        $accBank = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $accRev = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        // BusinessTransaction already posted to Revenue 4100 (NOT Account 2200!)
        $postingService = app(JournalPostingService::class);
        $revDraft = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-08',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'description' => 'Posted to Revenue 4100, NOT 2200',
            'lines' => [
                ['account_id' => $accBank->id, 'debit' => '1000000.00', 'credit' => '0.00'],
                ['account_id' => $accRev->id, 'debit' => '0.00', 'credit' => '1000000.00'],
            ],
        ], $this->maker);
        $revPosted = $postingService->post($revDraft, $this->checker);

        $businessTx = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $this->fiscalPeriod->id,
            'transaction_number' => 'BT-2026-NON2200',
            'transaction_date' => '2026-03-08',
            'transaction_type' => 'INCOME',
            'direction' => 'IN',
            'amount' => '1000000.00',
            'description' => 'Posted to 4100',
            'target_account_id' => $accRev->id,
            'posted_journal_entry_id' => $revPosted->id,
            'status' => 'posted',
        ]);

        $bankTx0991 = VerifiedBankReceiptHelper::createVerifiedBankTx($this->orgA->id, $this->bankAccount->id, '1000000.00', '2026-03-08', $this->school->id);

        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0991',
            'bank_transaction_id' => $bankTx0991->id,
            'business_transaction_id' => $businessTx->id,
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->school->id,
            'receipt_date' => '2026-03-08',
            'amount' => '1000000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '1000000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $this->maker->id,
        ]);

        $this->expectException(InvalidCreditBalanceUsageException::class);
        $this->allocationEngine->allocate(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10'),
            $this->checker
        );
    }

    public function test_business_transaction_posted_flag_without_verified_posted_journal_is_rejected(): void
    {
        $invoice = $this->createIssuedInvoice('1000000.00');
        $accUnapplied = Account::where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();

        // Status flag says 'posted' but NO posted JournalEntry exists in GL!
        $businessTx = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $this->fiscalPeriod->id,
            'transaction_number' => 'BT-2026-FAKEPOST',
            'transaction_date' => '2026-03-08',
            'transaction_type' => 'UNAPPLIED_CASH',
            'direction' => 'IN',
            'amount' => '1000000.00',
            'description' => 'Unverified posted flag without GL journal',
            'target_account_id' => $accUnapplied->id,
            'posted_journal_entry_id' => null,
            'status' => 'posted',
        ]);

        $bankTx0992 = VerifiedBankReceiptHelper::createVerifiedBankTx($this->orgA->id, $this->bankAccount->id, '1000000.00', '2026-03-08', $this->school->id);

        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0992',
            'bank_transaction_id' => $bankTx0992->id,
            'business_transaction_id' => $businessTx->id,
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->school->id,
            'receipt_date' => '2026-03-08',
            'amount' => '1000000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '1000000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $this->maker->id,
        ]);

        $this->expectException(InvalidCreditBalanceUsageException::class);
        $this->allocationEngine->allocate(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10'),
            $this->checker
        );
    }

    public function test_allocate_payment_dto_uses_exact_decimal_money_without_float_drift(): void
    {
        $dto = AllocatePaymentDTO::fromArray([
            'payment_receipt_id' => 1,
            'invoice_id' => 2,
            'amount' => '99999999999999.95',
            'allow_partial' => true,
        ]);

        $this->assertSame('99999999999999.95', $dto->allocationAmount);
    }
}
