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
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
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
        $receipt = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => $receiptAmt,
            'counterparty_id' => $this->schoolA->id,
        ]), $this->maker);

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
}
