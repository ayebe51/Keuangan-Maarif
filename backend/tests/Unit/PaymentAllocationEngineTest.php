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
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableLedgerEntryType;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\PaymentAlreadyAllocatedException;
use App\Domain\Receivable\Exceptions\PaymentAmountMismatchException;
use App\Domain\Receivable\Exceptions\PaymentReceiptSelfApprovalException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentAllocationEngineTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $maker;

    private User $checker;

    private BankAccount $bankAccount;

    private Counterparty $school;

    private BillingType $billingType;

    private InvoiceService $invoiceService;

    private PaymentReceiptService $receiptService;

    private PaymentAllocationEngine $allocationEngine;

    private FiscalPeriod $fiscalPeriod;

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

        $this->maker = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);

        $this->checker = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);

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
            'name' => 'MI Ma\'arif 01 Kesugihan',
            'code' => 'MI-KSG-01',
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
        $this->allocationEngine = app(PaymentAllocationEngine::class);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function createIssuedInvoice(string $amount = '850000.00'): Receivable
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
                    itemName: 'Iuran Rutin Maret',
                    quantity: 1,
                    unitPrice: $amount
                ),
            ],
            bankAccountId: $this->bankAccount->id
        );

        $invoice = $this->invoiceService->createDraft($dto, $this->maker);
        $submitted = $this->invoiceService->submitForApproval($invoice, $this->maker);
        $approved = $this->invoiceService->approve($submitted, $this->checker);

        return $this->invoiceService->issue($approved, $this->checker);
    }

    public function test_can_allocate_direct_bank_payment_to_issued_invoice(): void
    {
        $invoice = $this->createIssuedInvoice('850000.00');

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '850000.00',
            'counterparty_id' => $this->school->id,
            'description' => 'Pelunasan transfer Bank BRI',
        ]);
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        $allocDto = new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $invoice->id,
            allocationDate: '2026-03-10',
            notes: 'Pelunasan pas 100%'
        );

        $allocation = $this->allocationEngine->allocate($allocDto, $this->checker);

        $this->assertInstanceOf(ReceivableAllocation::class, $allocation);
        $this->assertEquals(AllocationStatus::ALLOCATED, $allocation->status);
        $this->assertEquals('850000.00', (string) $allocation->amount);

        // Verify Invoice state
        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);
        $this->assertEquals('850000.00', (string) $invoice->paid_amount);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);

        // Verify Receipt state
        $receipt->refresh();
        $this->assertEquals(PaymentReceiptStatus::ALLOCATED, $receipt->status);
        $this->assertEquals('0.00', (string) $receipt->unallocated_amount);
        $this->assertEquals($this->checker->id, $receipt->confirmed_by);

        // Verify Single Accounting Core GL Posting (Condition A: Dr 1120 / Cr 1210)
        $journal = $allocation->journalEntry;
        $this->assertNotNull($journal);
        $this->assertEquals(JournalEntry::STATUS_POSTED, $journal->status);
        $this->assertCount(2, $journal->lines);

        $debitLine = $journal->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $creditLine = $journal->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);

        $this->assertEquals('1120', $debitLine->account->code);
        $this->assertEquals('850000.00', (string) $debitLine->debit);

        $this->assertEquals('1210', $creditLine->account->code);
        $this->assertEquals('850000.00', (string) $creditLine->credit);

        // Verify Journal Source Linkage
        $source = JournalEntrySource::where('journal_entry_id', $journal->id)->first();
        $this->assertNotNull($source);
        $this->assertEquals('receivable_allocation', $source->source_type);
        $this->assertEquals($allocation->id, $source->source_id);

        // Verify Subledger running balance is now 0.00
        $subledger = $invoice->ledgerEntries()->orderByDesc('id')->first();
        $this->assertNotNull($subledger);
        $this->assertEquals(ReceivableLedgerEntryType::PAYMENT_ALLOCATED, $subledger->entry_type);
        $this->assertEquals('850000.00', (string) $subledger->credit_amount);
        $this->assertEquals('0.00', (string) $subledger->running_balance);
    }

    public function test_can_allocate_unapplied_cash_to_issued_invoice_without_double_bank_debit(): void
    {
        $invoice = $this->createIssuedInvoice('1000000.00');

        $accBank = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $accUnapplied = Account::where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();

        // Post actual Phase 7 Unapplied Cash Journal: Dr 1120 Bank / Cr 2200 Unapplied Cash
        $postingService = app(JournalPostingService::class);
        $unappliedDraft = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-08',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'description' => 'Phase 7 Unapplied Cash Posting 1M',
            'lines' => [
                ['account_id' => $accBank->id, 'debit' => '1000000.00', 'credit' => '0.00'],
                ['account_id' => $accUnapplied->id, 'debit' => '0.00', 'credit' => '1000000.00'],
            ],
        ], $this->maker);
        $unappliedPosted = $postingService->post($unappliedDraft, $this->checker);

        // BusinessTransaction representing unapplied cash actually posted to Account 2200 in Phase 7
        $businessTx = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $this->fiscalPeriod->id,
            'transaction_number' => 'BT-2026-00050',
            'transaction_date' => '2026-03-08',
            'transaction_type' => 'UNAPPLIED_CASH',
            'direction' => 'IN',
            'amount' => '1000000.00',
            'description' => 'Penerimaan dana belum teridentifikasi',
            'target_account_id' => $accUnapplied->id,
            'posted_journal_entry_id' => $unappliedPosted->id,
            'status' => 'posted',
        ]);

        JournalEntrySource::create([
            'organization_id' => $this->orgA->id,
            'journal_entry_id' => $unappliedPosted->id,
            'source_type' => JournalEntrySource::TYPE_BUSINESS_TRANSACTION,
            'source_id' => $businessTx->id,
            'business_transaction_id' => $businessTx->id,
            'leg_role' => JournalEntrySource::ROLE_PRIMARY,
        ]);

        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0099',
            'business_transaction_id' => $businessTx->id,
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->school->id,
            'receipt_date' => '2026-03-08',
            'amount' => '1000000.00',
            'unallocated_amount' => '1000000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $this->maker->id,
        ]);

        $allocDto = new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $invoice->id,
            allocationDate: '2026-03-10',
            notes: 'Resolusi unapplied cash titipan kas'
        );

        $allocation = $this->allocationEngine->allocate($allocDto, $this->checker);

        $journal = $allocation->journalEntry;
        $this->assertNotNull($journal);
        $this->assertEquals(JournalEntry::STATUS_POSTED, $journal->status);

        $debitLine = $journal->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $creditLine = $journal->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);

        // Must debit 2200 Unapplied Cash and credit 1210 Receivable
        $this->assertEquals('2200', $debitLine->account->code);
        $this->assertEquals('1000000.00', (string) $debitLine->debit);

        $this->assertEquals('1210', $creditLine->account->code);
        $this->assertEquals('1000000.00', (string) $creditLine->credit);

        // STRICT INVARIANT: ZERO DEBIT TO BANK!
        $bankDebit = $journal->lines->first(fn ($l) => (int) $l->account_id === (int) $this->bankAccount->account_id && bccomp((string) $l->debit, '0.00', 2) > 0);
        $this->assertNull($bankDebit, 'TIDAK BOLEH ADA DEBIT KEDUA KE AKUN BANK UNTUK UNAPPLIED CASH!');
    }

    public function test_cannot_allocate_to_unissued_invoice(): void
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
                    itemName: 'Iuran Rutin',
                    quantity: 1,
                    unitPrice: '500000.00'
                ),
            ],
            bankAccountId: $this->bankAccount->id
        );

        // Draft invoice
        $draftInvoice = $this->invoiceService->createDraft($dto, $this->maker);

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '500000.00',
            'counterparty_id' => $this->school->id,
        ]);
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        $allocDto = new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $draftInvoice->id,
            allocationDate: '2026-03-10'
        );

        $this->expectException(InvoiceNotEligibleForPaymentException::class);
        $this->allocationEngine->allocate($allocDto, $this->checker);
    }

    public function test_cannot_allocate_with_amount_mismatch_boundary_p84(): void
    {
        $invoice = $this->createIssuedInvoice('850000.00');

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '500000.00', // Mismatch!
            'counterparty_id' => $this->school->id,
        ]);
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        $allocDto = new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $invoice->id,
            allocationDate: '2026-03-10'
        );

        try {
            $this->allocationEngine->allocate($allocDto, $this->checker);
            $this->fail('Harus gagal karena nominal pembayaran tidak pas 100% pada P8.4');
        } catch (PaymentAmountMismatchException $e) {
            $receipt->refresh();
            $this->assertEquals(PaymentReceiptStatus::REQUIRES_REVIEW, $receipt->status);
            $this->assertStringContainsString('AMOUNT_MISMATCH', $receipt->review_reason);
        }
    }

    public function test_cannot_allocate_already_allocated_payment(): void
    {
        $invoice = $this->createIssuedInvoice('850000.00');

        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0010',
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->school->id,
            'receipt_date' => '2026-03-10',
            'amount' => '850000.00',
            'unallocated_amount' => '0.00', // Already 0
            'status' => PaymentReceiptStatus::ALLOCATED,
            'created_by' => $this->maker->id,
        ]);

        $allocDto = new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $invoice->id,
            allocationDate: '2026-03-10'
        );

        $this->expectException(PaymentAlreadyAllocatedException::class);
        $this->allocationEngine->allocate($allocDto, $this->checker);
    }

    public function test_maker_checker_enforcement_creator_cannot_self_allocate(): void
    {
        $invoice = $this->createIssuedInvoice('850000.00');

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '850000.00',
            'counterparty_id' => $this->school->id,
        ]);
        // Maker creates receipt
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        $allocDto = new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $invoice->id,
            allocationDate: '2026-03-10'
        );

        // Maker attempts self-allocation!
        $this->expectException(PaymentReceiptSelfApprovalException::class);
        $this->allocationEngine->allocate($allocDto, $this->maker);
    }

    public function test_cross_tenant_allocation_rejected(): void
    {
        TenantContext::setTenantId($this->orgB->id);
        $invoiceB = Receivable::create([
            'organization_id' => $this->orgB->id,
            'fiscal_period_id' => $this->fiscalPeriod->id,
            'counterparty_id' => $this->school->id,
            'receivable_number' => 'INV/ORG-B/2026/03/001',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-05',
            'due_date' => '2026-03-25',
            'original_amount' => '850000.00',
            'outstanding_amount' => '850000.00',
            'status' => InvoiceStatus::ISSUED,
        ]);

        TenantContext::setTenantId($this->orgA->id);
        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '850000.00',
            'counterparty_id' => $this->school->id,
        ]);
        $receiptA = $this->receiptService->registerManual($receiptDto, $this->maker);

        $allocDto = new AllocatePaymentDTO(
            paymentReceiptId: $receiptA->id,
            invoiceId: $invoiceB->id,
            allocationDate: '2026-03-10'
        );

        $this->expectException(CrossTenantPaymentAllocationException::class);
        $this->allocationEngine->allocate($allocDto, $this->checker);
    }

    public function test_can_reverse_payment_allocation(): void
    {
        $invoice = $this->createIssuedInvoice('850000.00');

        $receiptDto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '850000.00',
            'counterparty_id' => $this->school->id,
        ]);
        $receipt = $this->receiptService->registerManual($receiptDto, $this->maker);

        $allocDto = new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $invoice->id,
            allocationDate: '2026-03-10'
        );
        $allocation = $this->allocationEngine->allocate($allocDto, $this->checker);

        // Reverse allocation
        $reversed = $this->allocationEngine->reverse($allocation->id, 'Koreksi salah alokasi', $this->checker);

        $this->assertEquals(AllocationStatus::REVERSED, $reversed->status);
        $this->assertNotNull($reversed->reversal_journal_entry_id);

        // Invoice balance restored
        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::ISSUED, $invoice->status);
        $this->assertEquals('850000.00', (string) $invoice->outstanding_amount);
        $this->assertEquals('0.00', (string) $invoice->paid_amount);

        // Receipt balance restored
        $receipt->refresh();
        $this->assertEquals(PaymentReceiptStatus::IDENTIFIED, $receipt->status);
        $this->assertEquals('850000.00', (string) $receipt->unallocated_amount);

        // Subledger reversal entry recorded
        $reversalLedger = $invoice->ledgerEntries()->orderByDesc('id')->first();
        $this->assertEquals(ReceivableLedgerEntryType::REVERSAL, $reversalLedger->entry_type);
        $this->assertEquals('850000.00', (string) $reversalLedger->debit_amount);
        $this->assertEquals('850000.00', (string) $reversalLedger->running_balance);
    }

    public function test_resolve_candidates_identifies_exact_match(): void
    {
        $invoice = $this->createIssuedInvoice('850000.00');

        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0011',
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->school->id,
            'receipt_date' => '2026-03-10',
            'amount' => '850000.00',
            'unallocated_amount' => '850000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $this->maker->id,
        ]);

        $result = $this->allocationEngine->resolveCandidates($receipt);

        $this->assertEquals('exact_match', $result['status']);
        $this->assertEquals(1, $result['candidate_count']);
        $this->assertEquals($invoice->id, $result['candidate']->id);
    }

    public function test_resolve_candidates_identifies_ambiguous_matches(): void
    {
        // Create 2 invoices with the same amount for the same school
        $inv1 = $this->createIssuedInvoice('850000.00');
        $inv2 = $this->createIssuedInvoice('850000.00');

        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0012',
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->school->id,
            'receipt_date' => '2026-03-10',
            'amount' => '850000.00',
            'unallocated_amount' => '850000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $this->maker->id,
        ]);

        $result = $this->allocationEngine->resolveCandidates($receipt);

        $this->assertEquals('ambiguous', $result['status']);
        $this->assertEquals(2, $result['candidate_count']);
    }
}
