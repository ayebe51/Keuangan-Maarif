<?php

namespace Tests\Unit;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\ResolveUnappliedPaymentDTO;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\CreditBalanceStatus;
use App\Domain\Receivable\Enums\CreditLedgerEventType;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\CreditBalanceSelfApplicationException;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\ImmutableLedgerException;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\InsufficientCreditBalanceException;
use App\Domain\Receivable\Exceptions\InvalidCreditBalanceUsageException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\CreditBalanceService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\UnappliedPaymentResolutionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

class CreditBalanceServiceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $maker;

    private User $checker;

    private User $approver2;

    private BankAccount $bankAccount;

    private Counterparty $schoolA;

    private Counterparty $schoolB;

    private BillingType $billingType;

    private InvoiceService $invoiceService;

    private PaymentReceiptService $receiptService;

    private PaymentAllocationEngine $allocationEngine;

    private CreditBalanceService $creditService;

    private UnappliedPaymentResolutionService $unappliedService;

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

        $this->schoolA = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'SMK Ma\'arif 1 Kroya',
            'code' => 'SMK-KRY-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->schoolB = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MI Ma\'arif 02 Kroya',
            'code' => 'MI-KRY-02',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        // Ensure April 2026 period also exists for carry-forward testing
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
        $this->allocationEngine = app(PaymentAllocationEngine::class);
        $this->creditService = app(CreditBalanceService::class);
        $this->unappliedService = app(UnappliedPaymentResolutionService::class);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function createIssuedInvoice(Counterparty $school, string $amount, string $issueDate = '2026-03-01', string $dueDate = '2026-03-20'): Receivable
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $school->id,
            receivableType: 'school_fee',
            issueDate: $issueDate,
            dueDate: $dueDate,
            billingPeriod: substr($issueDate, 0, 7),
            items: [
                new InvoiceItemDTO(
                    billingTypeId: $this->billingType->id,
                    tariffVersionId: null,
                    itemName: 'Iuran Madrasah',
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

    private function createOverpaymentCredit(string $invoiceAmt = '1000000.00', string $receiptAmt = '1300000.00', bool $approve = true): CounterpartyCreditBalance
    {
        $inv = $this->createIssuedInvoice($this->schoolA, $invoiceAmt);
        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankAccount->id,
            $receiptAmt,
            '2026-03-10',
            $this->maker,
            $this->schoolA->id
        );

        $alloc = $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $inv->id, '2026-03-10', null, null, false, true),
            $this->checker
        );

        $credit = $alloc->generatedOverpaymentCredit;

        if ($approve) {
            return $this->creditService->approve($credit->id, $this->approver2);
        }

        return $credit;
    }

    public function test_credit_balance_application_posts_dr_2200_cr_1210_without_bank_debit(): void
    {
        $credit = $this->createOverpaymentCredit('1000000.00', '1300000.00'); // Rp 300.000 credit
        $aprilInvoice = $this->createIssuedInvoice($this->schoolA, '500000.00', '2026-04-01', '2026-04-20');

        // Apply Rp 300.000 credit to April invoice (authorized by approver2 != checker)
        $alloc = $this->creditService->applyToInvoice(
            new ApplyCreditBalanceDTO(
                creditBalanceId: $credit->id,
                invoiceId: $aprilInvoice->id,
                amount: '300000.00',
                applicationDate: '2026-04-05',
                notes: 'Carry forward saldo kredit Maret ke tagihan April',
                idempotencyKey: 'idem-credit-apply-01'
            ),
            $this->approver2
        );

        // Verify Journal: Dr 2200 300k / Cr 1210 300k — ZERO Bank debit!
        $journal = $alloc->journalEntry;
        $this->assertCount(2, $journal->lines);
        $debitLine = $journal->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $creditLine = $journal->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);
        $this->assertEquals('2200', $debitLine->account->code);
        $this->assertEquals('300000.00', (string) $debitLine->debit);
        $this->assertEquals('1210', $creditLine->account->code);
        $this->assertEquals('300000.00', (string) $creditLine->credit);
        $this->assertNull($journal->lines->first(fn ($l) => $l->account->code === '1120'));

        // Verify Credit Balance fully applied
        $credit->refresh();
        $this->assertEquals(CreditBalanceStatus::FULLY_APPLIED, $credit->status);
        $this->assertEquals('300000.00', (string) $credit->applied_amount);
        $this->assertEquals('0.00', (string) $credit->available_amount);
        $this->assertEquals('0.00', $this->creditService->reconstructAvailableBalance($credit));

        // Verify April Invoice is PARTIALLY_PAID with 200k remaining
        $aprilInvoice->refresh();
        $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $aprilInvoice->status);
        $this->assertEquals('300000.00', (string) $aprilInvoice->paid_amount);
        $this->assertEquals('200000.00', (string) $aprilInvoice->outstanding_amount);

        // Verify idempotent replay does not apply twice
        $replay = $this->creditService->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $aprilInvoice->id, '300000.00', '2026-04-05', null, 'idem-credit-apply-01'),
            $this->approver2
        );
        $this->assertEquals($alloc->id, $replay->id);
    }

    public function test_credit_balance_insufficiency_throws_exception(): void
    {
        $credit = $this->createOverpaymentCredit('1000000.00', '1300000.00'); // 300k available
        $invoice2 = $this->createIssuedInvoice($this->schoolA, '500000.00');

        $this->expectException(InsufficientCreditBalanceException::class);

        $this->creditService->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $invoice2->id, '400000.00', '2026-03-15'),
            $this->approver2
        );
    }

    public function test_credit_balance_cannot_be_applied_to_another_school(): void
    {
        $credit = $this->createOverpaymentCredit('1000000.00', '1300000.00'); // belongs to schoolA
        $schoolBInvoice = $this->createIssuedInvoice($this->schoolB, '500000.00');

        $this->expectException(InvalidCreditBalanceUsageException::class);

        $this->creditService->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $schoolBInvoice->id, '300000.00', '2026-03-15'),
            $this->approver2
        );
    }

    public function test_credit_balance_cannot_be_applied_cross_tenant(): void
    {
        $credit = $this->createOverpaymentCredit('1000000.00', '1300000.00');

        TenantContext::setTenantId($this->orgB->id);
        $periodB = FiscalPeriod::where('organization_id', $this->orgB->id)->first();
        $schoolOrgB = Counterparty::create([
            'organization_id' => $this->orgB->id,
            'name' => 'MI Org B',
            'code' => 'MI-ORGB-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $invoiceOrgB = Receivable::create([
            'organization_id' => $this->orgB->id,
            'fiscal_period_id' => $periodB->id,
            'counterparty_id' => $schoolOrgB->id,
            'receivable_number' => 'INV/ORGB/2026/03/001',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-05',
            'due_date' => '2026-03-25',
            'original_amount' => '500000.00',
            'outstanding_amount' => '500000.00',
            'status' => InvoiceStatus::ISSUED,
        ]);

        TenantContext::setTenantId($this->orgA->id);

        $this->expectException(CrossTenantPaymentAllocationException::class);

        $this->creditService->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $invoiceOrgB->id, '300000.00', '2026-03-15'),
            $this->approver2
        );
    }

    public function test_credit_balance_creator_cannot_self_apply_maker_checker(): void
    {
        $credit = $this->createOverpaymentCredit('1000000.00', '1300000.00'); // created_by = checker
        $invoice2 = $this->createIssuedInvoice($this->schoolA, '500000.00');

        $this->expectException(CreditBalanceSelfApplicationException::class);

        $this->creditService->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $invoice2->id, '300000.00', '2026-03-15'),
            $this->checker // Same user who created the credit!
        );
    }

    public function test_credit_application_reversal_restores_credit_balance_and_appends_ledger_entry(): void
    {
        $credit = $this->createOverpaymentCredit('1000000.00', '1500000.00'); // 500k credit
        $invoice2 = $this->createIssuedInvoice($this->schoolA, '500000.00');

        $alloc = $this->creditService->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $invoice2->id, '300000.00', '2026-03-15'),
            $this->approver2
        );

        $credit->refresh();
        $this->assertEquals(CreditBalanceStatus::PARTIALLY_APPLIED, $credit->status);
        $this->assertEquals('200000.00', (string) $credit->available_amount);

        // Reverse credit application
        $reversed = $this->allocationEngine->reverse($alloc->id, 'Batal penggunaan kredit', $this->approver2, '2026-03-16');
        $this->assertEquals(AllocationStatus::REVERSED, $reversed->status);

        $credit->refresh();
        $this->assertEquals(CreditBalanceStatus::AVAILABLE, $credit->status);
        $this->assertEquals('500000.00', (string) $credit->available_amount);
        $this->assertEquals('0.00', (string) $credit->applied_amount);
        $this->assertEquals('500000.00', $this->creditService->reconstructAvailableBalance($credit));

        $lastLedger = $credit->ledgerEntries()->orderByDesc('id')->first();
        $this->assertEquals(CreditLedgerEventType::CREDIT_APPLICATION_REVERSED, $lastLedger->event_type);
        $this->assertEquals('300000.00', (string) $lastLedger->credit_amount);
        $this->assertEquals('500000.00', (string) $lastLedger->running_balance);
    }

    public function test_credit_balance_ledger_is_strictly_append_only_immutable(): void
    {
        $credit = $this->createOverpaymentCredit('1000000.00', '1200000.00');
        $ledgerEntry = $credit->ledgerEntries()->first();

        $this->expectException(ImmutableLedgerException::class);
        $ledgerEntry->notes = 'Tampered note';
        $ledgerEntry->save();
    }

    public function test_domain_separation_distinguishes_unapplied_cash_vs_overpayment_credit(): void
    {
        // 1. Overpayment credit: Rp 300.000
        $this->createOverpaymentCredit('1000000.00', '1300000.00');

        // 2. Unallocated receipt still in review: Rp 450.000
        $unappliedReceipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankAccount->id,
            '450000.00',
            '2026-03-14',
            $this->maker,
            $this->schoolA->id
        );
        $this->receiptService->markRequiresReview($unappliedReceipt, 'AMBIGUOUS_INVOICE', $this->checker);

        $summary = $this->creditService->getCounterpartyCreditSummary($this->orgA->id, $this->schoolA->id);

        $this->assertEquals('450000.00', $summary['unapplied_cash_amount']);
        $this->assertEquals('300000.00', $summary['overpayment_credit_amount']);
        $this->assertEquals('300000.00', $summary['available_credit_balance']);
        $this->assertEquals('0.00', $summary['refundable_balance']);
        $this->assertEquals('DEFERRED_OUT_OF_SCOPE_P85', $summary['refund_execution_status']);
    }

    public function test_unapplied_payment_resolution_requires_explicit_invoice_or_credit_park(): void
    {
        $invoice = $this->createIssuedInvoice($this->schoolA, '750000.00');

        // Unidentified receipt in review queue
        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankAccount->id,
            '750000.00',
            '2026-03-11',
            $this->maker,
            null,
            null,
            'NN / Transfer Tanpa Berita'
        );
        $this->receiptService->markRequiresReview($receipt, 'UNKNOWN_PAYER', $this->checker);

        $result = $this->unappliedService->resolve(
            new ResolveUnappliedPaymentDTO(
                paymentReceiptId: $receipt->id,
                counterpartyId: $this->schoolA->id,
                invoiceId: $invoice->id,
                resolutionDate: '2026-03-14',
                allowPartial: true,
                notes: 'Bukti transfer dikonfirmasi oleh Kepala SMK Ma\'arif 1 Kroya'
            ),
            $this->checker
        );

        $this->assertEquals('allocated_to_invoice', $result['resolution_type']);
        $this->assertNotNull($result['allocation']);

        $receipt->refresh();
        $invoice->refresh();
        $this->assertEquals(PaymentReceiptStatus::ALLOCATED, $receipt->status);
        $this->assertEquals($this->schoolA->id, $receipt->counterparty_id);
        $this->assertNull($receipt->review_reason);
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
    }

    public function test_credit_creation_does_not_self_approve_and_maker_checker_blocks_even_super_admin(): void
    {
        // Credit created by checker must NOT have approved_by == created_by
        $credit = $this->createOverpaymentCredit('1000000.00', '1300000.00', approve: false);
        $this->assertEquals($this->checker->id, $credit->created_by);
        $this->assertNull($credit->approved_by);
        $this->assertNull($credit->approved_at);

        // Unapproved credit CANNOT be applied until explicit Checker approval (M-05 / Governance 2A)
        $invoice2 = $this->createIssuedInvoice($this->schoolA, '500000.00');
        $unapprovedBlocked = false;
        try {
            $this->creditService->applyToInvoice(
                new ApplyCreditBalanceDTO($credit->id, $invoice2->id, '300000.00', '2026-03-15'),
                $this->approver2
            );
        } catch (InvalidCreditBalanceUsageException) {
            $unapprovedBlocked = true;
        }
        $this->assertTrue($unapprovedBlocked, 'Unapproved credit balance must be rejected until explicitly approved.');

        // Even if creator is assigned SUPER_ADMIN, self-approval MUST be blocked (DEC-002)
        $this->checker->assignRole(Role::SUPER_ADMIN);
        $selfApproveBlocked = false;
        try {
            $this->creditService->approve($credit->id, $this->checker);
        } catch (CreditBalanceSelfApplicationException) {
            $selfApproveBlocked = true;
        }
        $this->assertTrue($selfApproveBlocked, 'Maker cannot self-approve credit balance even as SUPER_ADMIN.');

        // Distinct approver succeeds
        $approved = $this->creditService->approve($credit->id, $this->approver2);
        $this->assertEquals($this->approver2->id, $approved->approved_by);
        $this->assertNotNull($approved->approved_at);
        $this->assertNotEquals($approved->created_by, $approved->approved_by);
    }

    public function test_historical_as_of_credit_balance_reconstructs_creation_application_and_reversal(): void
    {
        // Mar 10: Overpayment creates Rp 500.000 credit
        $credit = $this->createOverpaymentCredit('1000000.00', '1500000.00');
        $invoice2 = $this->createIssuedInvoice($this->schoolA, '500000.00', '2026-03-11', '2026-03-25');

        // Mar 15: Apply Rp 300.000 credit to invoice2 (remaining 200k)
        $alloc = $this->creditService->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $invoice2->id, '300000.00', '2026-03-15'),
            $this->approver2
        );

        // Mar 20: Reverse the Rp 300.000 application (restores back to 500k)
        $this->allocationEngine->reverse($alloc->id, 'Reversal historical check', $this->approver2, '2026-03-20');

        // As of Mar 09 (before creation): 0.00
        $asOfMar09 = $this->creditService->reconstructCounterpartyCreditBalanceAsOf($this->orgA->id, $this->schoolA->id, '2026-03-09');
        $this->assertEquals('0.00', $asOfMar09['total_available_credit_as_of']);

        // As of Mar 12 (after creation, before application): 500.000
        $asOfMar12 = $this->creditService->reconstructCounterpartyCreditBalanceAsOf($this->orgA->id, $this->schoolA->id, '2026-03-12');
        $this->assertEquals('500000.00', $asOfMar12['total_available_credit_as_of']);
        $this->assertEquals('500000.00', $asOfMar12['overpayment_credit_as_of']);

        // As of Mar 17 (after 300k application, before reversal): 200.000
        $asOfMar17 = $this->creditService->reconstructCounterpartyCreditBalanceAsOf($this->orgA->id, $this->schoolA->id, '2026-03-17');
        $this->assertEquals('200000.00', $asOfMar17['total_available_credit_as_of']);

        // As of Mar 22 (after reversal): 500.000 restored!
        $asOfMar22 = $this->creditService->reconstructCounterpartyCreditBalanceAsOf($this->orgA->id, $this->schoolA->id, '2026-03-22');
        $this->assertEquals('500000.00', $asOfMar22['total_available_credit_as_of']);
    }

    public function test_unapplied_credit_can_be_reversed_cleanly_restoring_payment_receipt(): void
    {
        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankAccount->id,
            '600000.00',
            '2026-03-11',
            $this->maker,
            $this->schoolA->id
        );

        $credit = $this->creditService->recordFromUnappliedReceipt(
            paymentReceiptId: $receipt->id,
            counterpartyId: $this->schoolA->id,
            amount: '600000.00',
            actor: $this->checker,
            creditDate: '2026-03-12',
            notes: 'Titipan dana belum ada tagihan'
        );

        $receipt->refresh();
        $this->assertEquals('0.00', (string) $receipt->unallocated_amount);
        $this->assertEquals(PaymentReceiptStatus::ALLOCATED, $receipt->status);

        // Reverse unused unapplied credit -> restores receipt & reverses Condition A GL journal
        $reversed = $this->creditService->reverseUnappliedCredit($credit->id, 'Koreksi salah park kredit', $this->approver2, '2026-03-14');
        $this->assertEquals(CreditBalanceStatus::REVERSED, $reversed->status);
        $this->assertEquals('0.00', (string) $reversed->available_amount);
        $this->assertEquals('0.00', $this->creditService->reconstructAvailableBalance($reversed));

        $receipt->refresh();
        $this->assertEquals('600000.00', (string) $receipt->unallocated_amount);
        $this->assertEquals('0.00', (string) $receipt->overpayment_amount);
        $this->assertEquals(PaymentReceiptStatus::IDENTIFIED, $receipt->status);
    }

    public function test_h01_fail_closed_blocks_null_and_cross_tenant_creator_without_fallback(): void
    {
        $orgBUser = User::factory()->create(['organization_id' => $this->orgB->id, 'is_active' => true]);
        $invoice = $this->createIssuedInvoice($this->schoolA, '500000.00');

        // 1. Receipt with NULL created_by must fail closed on allocation (no cross-tenant fallback)
        $btNull = VerifiedBankReceiptHelper::createVerifiedBankTx($this->orgA->id, $this->bankAccount->id, '500000.00', '2026-03-11', $this->schoolA->id);
        $nullReceipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC-NULL-MAKER-1',
            'bank_transaction_id' => $btNull->id,
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->schoolA->id,
            'receipt_date' => '2026-03-11',
            'amount' => '500000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '500000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => null,
        ]);

        $nullBlocked = false;
        try {
            $this->allocationEngine->allocate(new AllocatePaymentDTO($nullReceipt->id, $invoice->id, '2026-03-11'), $this->checker);
        } catch (InactiveActorException) {
            $nullBlocked = true;
        }
        $this->assertTrue($nullBlocked, 'Receipt with null created_by must fail closed.');

        // 2. Receipt referencing a user from Org B must fail closed (no cross-tenant maker fabrication)
        $btCross = VerifiedBankReceiptHelper::createVerifiedBankTx($this->orgA->id, $this->bankAccount->id, '500000.00', '2026-03-11', $this->schoolA->id);
        $crossTenantReceipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC-XTENANT-MAKER-1',
            'bank_transaction_id' => $btCross->id,
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->schoolA->id,
            'receipt_date' => '2026-03-11',
            'amount' => '500000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '500000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $orgBUser->id,
        ]);

        $crossBlocked = false;
        try {
            $this->allocationEngine->allocate(new AllocatePaymentDTO($crossTenantReceipt->id, $invoice->id, '2026-03-11'), $this->checker);
        } catch (InactiveActorException) {
            $crossBlocked = true;
        }
        $this->assertTrue($crossBlocked, 'Receipt whose created_by belongs to another tenant must fail closed.');

        // 3. CreditBalance with cross-tenant created_by must fail closed on applyToInvoice
        $credit = $this->createOverpaymentCredit('1000000.00', '1300000.00');
        $credit->created_by = $orgBUser->id;
        $credit->save();

        $creditCrossBlocked = false;
        try {
            $this->creditService->applyToInvoice(
                new ApplyCreditBalanceDTO($credit->id, $invoice->id, '300000.00', '2026-03-15'),
                $this->approver2
            );
        } catch (InactiveActorException) {
            $creditCrossBlocked = true;
        }
        $this->assertTrue($creditCrossBlocked, 'Credit balance with cross-tenant created_by must fail closed.');
    }

    public function test_m02_rejects_partial_account_2200_gl_credit_coverage(): void
    {
        $invoice = $this->createIssuedInvoice($this->schoolA, '1000000.00');
        $acc1120 = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $acc2200 = Account::where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();
        $acc4100 = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

        // Compound Phase 7 journal: Dr 1120 1,000,000 / Cr 2200 400,000 / Cr 4100 600,000
        // Account 2200 only holds 400k, NOT full receipt amount 1,000,000!
        $posting = app(JournalPostingService::class);
        $draft = $posting->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-10',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'description' => 'Split 2200/4100 deposit',
            'lines' => [
                ['account_id' => $acc1120->id, 'debit' => '1000000.00', 'credit' => '0.00'],
                ['account_id' => $acc2200->id, 'debit' => '0.00', 'credit' => '400000.00'],
                ['account_id' => $acc4100->id, 'debit' => '0.00', 'credit' => '600000.00'],
            ],
        ], $this->maker);
        $posted = $posting->post($draft, $this->checker);

        $bt = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $period->id,
            'transaction_number' => 'BT-PARTIAL-2200-1',
            'transaction_date' => '2026-03-10',
            'transaction_type' => 'UNAPPLIED_CASH',
            'direction' => 'IN',
            'amount' => '1000000.00',
            'description' => 'Partial 2200 deposit',
            'target_account_id' => $acc2200->id,
            'posted_journal_entry_id' => $posted->id,
            'status' => 'posted',
        ]);

        $btPartial = VerifiedBankReceiptHelper::createVerifiedBankTx($this->orgA->id, $this->bankAccount->id, '1000000.00', '2026-03-10', $this->schoolA->id);
        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC-PARTIAL-2200-1',
            'bank_transaction_id' => $btPartial->id,
            'business_transaction_id' => $bt->id,
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->schoolA->id,
            'receipt_date' => '2026-03-10',
            'amount' => '1000000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '1000000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $this->maker->id,
        ]);

        $this->expectException(InvalidCreditBalanceUsageException::class);
        $this->allocationEngine->allocate(new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-11'), $this->checker);
    }

    public function test_m03_idempotency_replay_rejects_mismatched_amount_on_allocate_and_unapplied_park(): void
    {
        $invoice = $this->createIssuedInvoice($this->schoolA, '1000000.00');
        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankAccount->id,
            '600000.00',
            '2026-03-10',
            $this->maker,
            $this->schoolA->id
        );

        // 1. Allocate 300k with idempotency key
        $this->allocationEngine->allocatePartial(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10', null, '300000.00', true, false, 'idem-alloc-m03'),
            $this->checker
        );

        // Replay same key with DIFFERENT amount (200k) MUST throw InvalidArgumentException
        $allocMismatchRejected = false;
        try {
            $this->allocationEngine->allocatePartial(
                new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10', null, '200000.00', true, false, 'idem-alloc-m03'),
                $this->checker
            );
        } catch (\InvalidArgumentException) {
            $allocMismatchRejected = true;
        }
        $this->assertTrue($allocMismatchRejected, 'Idempotency replay with different allocation amount must be rejected.');

        // 2. Park 200k unapplied credit with idempotency key
        $this->creditService->recordFromUnappliedReceipt(
            paymentReceiptId: $receipt->id,
            counterpartyId: $this->schoolA->id,
            amount: '200000.00',
            actor: $this->checker,
            creditDate: '2026-03-11',
            idempotencyKey: 'idem-park-m03'
        );

        // Replay same key with DIFFERENT amount (100k) MUST throw InvalidCreditBalanceUsageException
        $parkMismatchRejected = false;
        try {
            $this->creditService->recordFromUnappliedReceipt(
                paymentReceiptId: $receipt->id,
                counterpartyId: $this->schoolA->id,
                amount: '100000.00',
                actor: $this->checker,
                creditDate: '2026-03-11',
                idempotencyKey: 'idem-park-m03'
            );
        } catch (InvalidCreditBalanceUsageException) {
            $parkMismatchRejected = true;
        }
        $this->assertTrue($parkMismatchRejected, 'Idempotency replay with different credit amount must be rejected.');
    }
}
