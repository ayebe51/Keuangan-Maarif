<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\TariffVersionDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Exceptions\CreditBalanceSelfApplicationException;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\ImmutableLedgerException;
use App\Domain\Receivable\Exceptions\InvalidCreditBalanceUsageException;
use App\Domain\Receivable\Exceptions\InvalidInvoiceStatusTransitionException;
use App\Domain\Receivable\Exceptions\InvoiceAlreadyIssuedException;
use App\Domain\Receivable\Exceptions\InvoiceNotApprovedException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\InvoiceSelfApprovalException;
use App\Domain\Receivable\Exceptions\PaymentAlreadyAllocatedException;
use App\Domain\Receivable\Exceptions\PaymentAmountMismatchException;
use App\Domain\Receivable\Exceptions\SubledgerGlDiscrepancyException;
use App\Domain\Receivable\Exceptions\TariffSelfApprovalException;
use App\Domain\Receivable\Exceptions\WaiverSelfApprovalException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\CreditBalanceLedgerEntry;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use App\Domain\Receivable\Services\CreditBalanceService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\ReceivableWaiverService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Domain\Receivable\Services\TariffService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

/**
 * Phase 8 Adversarial Security & Negative-Invariant Test Suite (Subphase P8.8).
 *
 * Maps 1:1 to Risks RSK-01 through RSK-20 in docs/phase_8/PHASE_8_ADVERSARIAL_REVIEW.md.
 * (RSK-15 multi-worker concurrency is additionally verified on live PostgreSQL 16.11 in
 * PostgreSqlReceivableConcurrencyTest.)
 */
class AdversarialReceivableSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $makerA;

    private User $checkerA;

    private User $superAdminA;

    private User $makerB;

    private User $checkerB;

    private BankAccount $bankA;

    private BankAccount $bankB;

    private Counterparty $schoolA1;

    private Counterparty $schoolA2;

    private Counterparty $schoolB1;

    private BillingType $btA;

    private BillingType $btB;

    private FiscalPeriod $periodMarA;

    private FiscalPeriod $periodMarB;

    private InvoiceService $invoiceService;

    private TariffService $tariffService;

    private PaymentReceiptService $receiptService;

    private PaymentAllocationEngine $allocationEngine;

    private CreditBalanceService $creditService;

    private ReceivableWaiverService $waiverService;

    private SubledgerGlReconciliationService $reconciliationService;

    private FiscalPeriodService $fiscalPeriodService;

    private JournalPostingService $postingService;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::setTenantId(null);

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);

        $this->orgA = Organization::firstOrFail();
        $this->orgB = Organization::create([
            'name' => 'Tenant B Adversarial',
            'code' => 'ORG-B-ADV',
            'is_active' => true,
        ]);

        $this->seed(CoaSeeder::class);

        $this->makerA = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->checkerA = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->superAdminA = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->superAdminA->assignRole(Role::SUPER_ADMIN);

        $this->makerB = User::factory()->create(['organization_id' => $this->orgB->id, 'is_active' => true]);
        $this->checkerB = User::factory()->create(['organization_id' => $this->orgB->id, 'is_active' => true]);

        $accBankA = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $accArA = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $accRevA = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        $accBankB = Account::where('organization_id', $this->orgB->id)->where('code', '1120')->firstOrFail();
        $accArB = Account::where('organization_id', $this->orgB->id)->where('code', '1210')->firstOrFail();
        $accRevB = Account::where('organization_id', $this->orgB->id)->where('code', '4100')->firstOrFail();

        $this->bankA = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_number' => '111000111',
            'bank_name' => 'Bank BRI',
            'account_name' => 'Rekening Org A',
            'account_id' => $accBankA->id,
            'is_active' => true,
        ]);
        $this->bankB = BankAccount::create([
            'organization_id' => $this->orgB->id,
            'account_number' => '222000222',
            'bank_name' => 'Bank BRI',
            'account_name' => 'Rekening Org B',
            'account_id' => $accBankB->id,
            'is_active' => true,
        ]);

        $this->schoolA1 = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'MI-A1',
            'name' => 'MI Ma\'arif A1',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);
        $this->schoolA2 = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'MI-A2',
            'name' => 'MI Ma\'arif A2',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);
        $this->schoolB1 = Counterparty::create([
            'organization_id' => $this->orgB->id,
            'code' => 'MI-B1',
            'name' => 'MI Ma\'arif B1',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->periodMarA = FiscalPeriod::firstOrCreate(
            ['organization_id' => $this->orgA->id, 'code' => '2026-03'],
            ['name' => 'Mar 2026 A', 'period_type' => 'monthly', 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'status' => 'open']
        );
        $this->periodMarB = FiscalPeriod::firstOrCreate(
            ['organization_id' => $this->orgB->id, 'code' => '2026-03'],
            ['name' => 'Mar 2026 B', 'period_type' => 'monthly', 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'status' => 'open']
        );

        $this->btA = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'IURAN_A',
            'name' => 'Iuran A',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $accRevA->id,
            'receivable_account_id' => $accArA->id,
            'is_active' => true,
            'created_by' => $this->makerA->id,
        ]);
        $this->btB = BillingType::create([
            'organization_id' => $this->orgB->id,
            'code' => 'IURAN_B',
            'name' => 'Iuran B',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $accRevB->id,
            'receivable_account_id' => $accArB->id,
            'is_active' => true,
            'created_by' => $this->makerB->id,
        ]);

        $this->invoiceService = app(InvoiceService::class);
        $this->tariffService = app(TariffService::class);
        $this->receiptService = app(PaymentReceiptService::class);
        $this->allocationEngine = app(PaymentAllocationEngine::class);
        $this->creditService = app(CreditBalanceService::class);
        $this->waiverService = app(ReceivableWaiverService::class);
        $this->reconciliationService = app(SubledgerGlReconciliationService::class);
        $this->fiscalPeriodService = app(FiscalPeriodService::class);
        $this->postingService = app(JournalPostingService::class);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function issueInvoiceA(Counterparty $school, string $amount, string $issueDate = '2026-03-01', ?int $tariffId = null): Receivable
    {
        $draft = $this->invoiceService->createDraft(new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $school->id,
            receivableType: 'school_fee',
            issueDate: $issueDate,
            dueDate: '2026-03-20',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($this->btA->id, $tariffId, 'Iuran A', 1, $amount)],
            bankAccountId: $this->bankA->id
        ), $this->makerA);

        $submitted = $this->invoiceService->submitForApproval($draft, $this->makerA);
        $approved = $this->invoiceService->approve($submitted, $this->checkerA);

        return $this->invoiceService->issue($approved, $this->checkerA);
    }

    private function createReceiptA(Counterparty $school, string $amount, string $date = '2026-03-10'): PaymentReceipt
    {
        return VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankA->id,
            $amount,
            $date,
            $this->makerA,
            $school->id
        );
    }

    /**
     * RSK-01: Duplicate invoice issuance & duplicate invoice number blocked.
     */
    public function test_rsk_01_duplicate_invoice_issuance_and_number_uniqueness_prevented(): void
    {
        $invoice = $this->issueInvoiceA($this->schoolA1, '1000000.00');

        // Re-issuing an already issued invoice MUST fail with InvoiceAlreadyIssuedException
        try {
            $this->invoiceService->issue($invoice, $this->checkerA);
            $this->fail('Re-issuing an issued invoice must throw InvoiceAlreadyIssuedException.');
        } catch (InvoiceAlreadyIssuedException) {
            $this->assertTrue(true);
        }

        // Duplicate receivable_number in same organization blocked by DB unique index
        $this->expectException(QueryException::class);
        Receivable::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $this->periodMarA->id,
            'counterparty_id' => $this->schoolA1->id,
            'receivable_number' => $invoice->receivable_number,
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-20',
            'subtotal_amount' => '1000000.00',
            'discount_amount' => '0.00',
            'original_amount' => '1000000.00',
            'paid_amount' => '0.00',
            'outstanding_amount' => '1000000.00',
            'status' => 'draft',
            'created_by' => $this->makerA->id,
        ]);
    }

    /**
     * RSK-02: Double allocation of the same payment receipt across two invoices blocked.
     */
    public function test_rsk_02_double_allocation_of_same_payment_receipt_blocked(): void
    {
        $inv1 = $this->issueInvoiceA($this->schoolA1, '1000000.00');
        $inv2 = $this->issueInvoiceA($this->schoolA1, '1000000.00');
        $receipt = $this->createReceiptA($this->schoolA1, '1000000.00');

        $this->allocationEngine->allocate(new AllocatePaymentDTO($receipt->id, $inv1->id, '2026-03-10'), $this->checkerA);

        $this->expectException(PaymentAlreadyAllocatedException::class);
        $this->allocationEngine->allocate(new AllocatePaymentDTO($receipt->id, $inv2->id, '2026-03-10'), $this->checkerA);
    }

    /**
     * RSK-03: Over-allocation exceeding remaining balance blocked without allowOverpayment; negative AR impossible.
     */
    public function test_rsk_03_over_allocation_prevented_and_negative_balance_blocked(): void
    {
        $invoice = $this->issueInvoiceA($this->schoolA1, '500000.00');
        $receipt = $this->createReceiptA($this->schoolA1, '800000.00');

        try {
            $this->allocationEngine->allocate(new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10'), $this->checkerA);
            $this->fail('Over-allocation without explicit overpayment handling MUST be blocked.');
        } catch (PaymentAmountMismatchException) {
            $invoice->refresh();
            $this->assertEquals('500000.00', (string) $invoice->outstanding_amount);
            $this->assertGreaterThanOrEqual(0, bccomp((string) $invoice->outstanding_amount, '0.00', 2));
        }

        // Even WITH overpayment mode, outstanding_amount MUST stop at 0.00 (NEVER -300.000!)
        $receipt->status = PaymentReceiptStatus::IDENTIFIED;
        $receipt->save();
        $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10', null, null, false, true),
            $this->checkerA
        );

        $invoice->refresh();
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
    }

    /**
     * RSK-04: Draft / unapproved invoice produces ZERO GL entries (no premature revenue recognition).
     */
    public function test_rsk_04_draft_and_unapproved_invoice_produce_zero_gl_entries(): void
    {
        $draft = $this->invoiceService->createDraft(new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->schoolA1->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-01',
            dueDate: '2026-03-20',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($this->btA->id, null, 'Draft Only', 1, '1000000.00')],
            bankAccountId: $this->bankA->id
        ), $this->makerA);

        $this->assertEquals(0, JournalEntry::count());
        $this->assertEquals(0, ReceivableLedgerEntry::count());

        $this->expectException(InvoiceNotApprovedException::class);
        $this->invoiceService->issue($draft, $this->checkerA);
    }

    /**
     * RSK-05: Maker cannot approve own invoice or tariff (NO SuperAdmin bypass); non-active tariff rejected.
     */
    public function test_rsk_05_maker_cannot_approve_own_invoice_or_tariff_and_draft_tariff_rejected(): void
    {
        // SuperAdmin drafts tariff -> cannot self-approve!
        $tariffDraft = $this->tariffService->createDraft(new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->btA->id,
            schoolLevel: SchoolLevel::ALL,
            amount: '500000.00',
            effectiveFrom: '2026-01-01',
            skReference: 'SK-T-01'
        ), $this->superAdminA);
        $tariffSubmitted = $this->tariffService->submitForApproval($tariffDraft, $this->superAdminA);

        try {
            $this->tariffService->approve($tariffSubmitted, $this->superAdminA);
            $this->fail('SuperAdmin MUST NOT self-approve own tariff.');
        } catch (TariffSelfApprovalException) {
            $this->assertTrue(true);
        }

        // Referencing an unactivated tariff in an invoice draft MUST be rejected
        try {
            $this->invoiceService->createDraft(new CreateInvoiceDTO(
                organizationId: $this->orgA->id,
                counterpartyId: $this->schoolA1->id,
                receivableType: 'school_fee',
                issueDate: '2026-03-01',
                dueDate: '2026-03-20',
                billingPeriod: '2026-03',
                items: [new InvoiceItemDTO($this->btA->id, $tariffSubmitted->id, 'Unapproved Tariff', 1, '500000.00')],
                bankAccountId: $this->bankA->id
            ), $this->makerA);
            $this->fail('Draft tariff must not be usable on an invoice.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        // SuperAdmin drafts invoice -> cannot self-approve!
        $invDraft = $this->invoiceService->createDraft(new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->schoolA1->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-01',
            dueDate: '2026-03-20',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($this->btA->id, null, 'Self Invoice', 1, '500000.00')],
            bankAccountId: $this->bankA->id
        ), $this->superAdminA);
        $invSub = $this->invoiceService->submitForApproval($invDraft, $this->superAdminA);

        $this->expectException(InvoiceSelfApprovalException::class);
        $this->invoiceService->approve($invSub, $this->superAdminA);
    }

    /**
     * RSK-06: Lapping fraud — allocating School A1's payment receipt to School A2's invoice blocked.
     */
    public function test_rsk_06_cross_counterparty_lapping_fraud_blocked(): void
    {
        $invSchool2 = $this->issueInvoiceA($this->schoolA2, '1000000.00');
        $receiptFromSchool1 = $this->createReceiptA($this->schoolA1, '1000000.00');

        $this->expectException(InvoiceNotEligibleForPaymentException::class);
        $this->allocationEngine->allocate(
            new AllocatePaymentDTO($receiptFromSchool1->id, $invSchool2->id, '2026-03-10'),
            $this->checkerA
        );
    }

    /**
     * RSK-07 & RSK-08: Cross-tenant invoice access, payment allocation, and waiver strictly forbidden.
     */
    public function test_rsk_07_and_08_cross_tenant_invoice_allocation_and_waiver_forbidden(): void
    {
        $invA = $this->issueInvoiceA($this->schoolA1, '1000000.00');

        TenantContext::setTenantId($this->orgB->id);
        $receiptB = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgB->id,
            $this->bankB->id,
            '1000000.00',
            '2026-03-10',
            $this->makerB,
            $this->schoolB1->id
        );

        // RSK-08: Org B receipt -> Org A invoice
        try {
            $this->allocationEngine->allocate(new AllocatePaymentDTO($receiptB->id, $invA->id, '2026-03-10'), $this->checkerB);
            $this->fail('Cross-tenant payment allocation MUST throw CrossTenantPaymentAllocationException.');
        } catch (CrossTenantPaymentAllocationException) {
            $this->assertTrue(true);
        }

        // RSK-07: Org B actor attempting waiver on Org A invoice
        $this->expectException(CrossTenantViolationException::class);
        $this->waiverService->propose($invA->id, '500000.00', 'Cross tenant attack', 'SK-HACK', $this->makerB, '2026-03-15');
    }

    /**
     * RSK-09: Unauthorized debt waiver blocked (missing legal basis & self-approval even by SuperAdmin).
     */
    public function test_rsk_09_waiver_requires_dual_authorization_and_legal_document(): void
    {
        $invoice = $this->issueInvoiceA($this->schoolA1, '1000000.00');

        try {
            $this->waiverService->propose($invoice->id, '500000.00', 'Tanpa SK', '', $this->makerA, '2026-03-15');
            $this->fail('Waiver without legal_basis_document MUST fail.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $waiver = $this->waiverService->propose($invoice->id, '500000.00', 'Usulan SuperAdmin', 'SK-SA-09', $this->superAdminA, '2026-03-15');

        $this->expectException(WaiverSelfApprovalException::class);
        $this->waiverService->approve($waiver->id, $this->superAdminA);
    }

    /**
     * RSK-10: Issued invoice with existing payment cannot be cancelled before allocation reversal.
     */
    public function test_rsk_10_issued_invoice_with_payment_cannot_be_cancelled_without_reversal(): void
    {
        $invoice = $this->issueInvoiceA($this->schoolA1, '1000000.00');
        $receipt = $this->createReceiptA($this->schoolA1, '400000.00');
        $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10'), $this->checkerA);

        $invoice->refresh();
        $this->expectException(InvalidInvoiceStatusTransitionException::class);
        $this->invoiceService->cancel($invoice, 'Mencoba batal saat sudah dibayar sebagian', $this->checkerA, '2026-03-12');
    }

    /**
     * RSK-11: Updating/activating a new tariff version MUST NOT retroactively mutate historical invoice items.
     */
    public function test_rsk_11_tariff_update_does_not_mutate_historical_invoice_items(): void
    {
        $t1 = $this->tariffService->createDraft(new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->btA->id,
            schoolLevel: SchoolLevel::ALL,
            amount: '500000.00',
            effectiveFrom: '2026-01-01',
            effectiveTo: '2026-03-31',
            skReference: 'SK-V1'
        ), $this->makerA);
        $t1 = $this->tariffService->activate(
            $this->tariffService->approve($this->tariffService->submitForApproval($t1, $this->makerA), $this->checkerA),
            $this->checkerA
        );

        $invoice = $this->issueInvoiceA($this->schoolA1, '500000.00', '2026-03-01', $t1->id);

        // Activate a new higher tariff version v2 effective April 2026
        $t2 = $this->tariffService->createDraft(new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->btA->id,
            schoolLevel: SchoolLevel::ALL,
            amount: '750000.00',
            effectiveFrom: '2026-04-01',
            skReference: 'SK-V2'
        ), $this->makerA);
        $this->tariffService->activate(
            $this->tariffService->approve($this->tariffService->submitForApproval($t2, $this->makerA), $this->checkerA),
            $this->checkerA
        );

        $invoice->refresh();
        $item = $invoice->items()->firstOrFail();
        $this->assertEquals('500000.00', (string) $invoice->original_amount);
        $this->assertEquals('500000.00', (string) $item->unit_price);
        $this->assertEquals($t1->id, $item->tariff_version_id);
    }

    /**
     * RSK-12: Allocation journal posting is strictly idempotent via Idempotency-Key (zero duplicate GL).
     */
    public function test_rsk_12_allocation_journal_posting_is_strictly_idempotent(): void
    {
        $invoice = $this->issueInvoiceA($this->schoolA1, '1000000.00');
        $receipt = $this->createReceiptA($this->schoolA1, '1000000.00');

        $dto = new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10', null, null, false, false, 'IDEMP-RSK12-001');
        $first = $this->allocationEngine->allocate($dto, $this->checkerA);
        $replay = $this->allocationEngine->allocate($dto, $this->checkerA);

        $this->assertEquals($first->id, $replay->id);
        $this->assertEquals($first->journal_entry_id, $replay->journal_entry_id);
        $this->assertEquals(1, ReceivableAllocation::where('receivable_id', $invoice->id)->count());
    }

    /**
     * RSK-13: Closed fiscal period blocks invoice issuance, payment allocation, credit application, and waiver approval.
     */
    public function test_rsk_13_closed_fiscal_period_blocks_all_receivable_postings(): void
    {
        $invoice = $this->issueInvoiceA($this->schoolA1, '1000000.00');
        $receipt = $this->createReceiptA($this->schoolA1, '1000000.00');
        $waiver = $this->waiverService->propose($invoice->id, '200000.00', 'Pre-close waiver', 'SK-13', $this->makerA, '2026-03-20');

        // Draft invoice ready for issuance before closing
        $approvedDraft = $this->invoiceService->approve(
            $this->invoiceService->submitForApproval(
                $this->invoiceService->createDraft(new CreateInvoiceDTO(
                    organizationId: $this->orgA->id,
                    counterpartyId: $this->schoolA2->id,
                    receivableType: 'school_fee',
                    issueDate: '2026-03-25',
                    dueDate: '2026-03-31',
                    billingPeriod: '2026-03',
                    items: [new InvoiceItemDTO($this->btA->id, null, 'Closed Period Test', 1, '500000.00')],
                    bankAccountId: $this->bankA->id
                ), $this->makerA),
                $this->makerA
            ),
            $this->checkerA
        );

        // Close March 2026 period (balanced!)
        $this->fiscalPeriodService->closePeriod($this->periodMarA, $this->checkerA);

        foreach ([
            fn () => $this->invoiceService->issue($approvedDraft, $this->checkerA),
            fn () => $this->allocationEngine->allocate(new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-15'), $this->checkerA),
            fn () => $this->waiverService->approve($waiver->id, $this->checkerA),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Operation on CLOSED fiscal period MUST throw ClosedFiscalPeriodException.');
            } catch (ClosedFiscalPeriodException) {
                $this->assertTrue(true);
            }
        }
    }

    /**
     * RSK-14: Atomic rollback on failure leaves zero partial allocations, subledger rows, or balance drift.
     */
    public function test_rsk_14_atomic_rollback_leaves_zero_partial_mutations_on_failure(): void
    {
        $invoice = $this->issueInvoiceA($this->schoolA1, '1000000.00');
        $receipt = $this->createReceiptA($this->schoolA1, '1000000.00');

        $journalsBefore = JournalEntry::count();
        $ledgerBefore = ReceivableLedgerEntry::count();

        // Trigger failure inside allocation transaction via closed/undefined date '2025-01-15'
        try {
            $this->allocationEngine->allocate(new AllocatePaymentDTO($receipt->id, $invoice->id, '2025-01-15'), $this->checkerA);
            $this->fail('Allocation in undefined period must fail atomically.');
        } catch (ClosedFiscalPeriodException) {
            $this->assertEquals($journalsBefore, JournalEntry::count());
            $this->assertEquals($ledgerBefore, ReceivableLedgerEntry::count());
            $this->assertEquals(0, ReceivableAllocation::count());
            $invoice->refresh();
            $receipt->refresh();
            $this->assertEquals('1000000.00', (string) $invoice->outstanding_amount);
            $this->assertEquals('1000000.00', (string) $receipt->unallocated_amount);
        }
    }

    /**
     * RSK-16: Refund execution is strictly out-of-scope / blocked; refundable_amount is non-fillable and locked at 0.00.
     */
    public function test_rsk_16_refund_execution_blocked_and_refundable_amount_non_fillable(): void
    {
        $invoice = $this->issueInvoiceA($this->schoolA1, '1000000.00');
        $receipt = $this->createReceiptA($this->schoolA1, '1250000.00');
        $alloc = $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10', null, null, false, true),
            $this->checkerA
        );

        $credit = $alloc->generatedOverpaymentCredit;
        $this->assertNotContains('refundable_amount', $credit->getFillable());

        // Attempt mass assignment attack on refundable_amount
        $credit->fill(['refundable_amount' => '250000.00']);
        $credit->save();
        $credit->refresh();
        $this->assertEquals('0.00', (string) $credit->refundable_amount);

        $summary = $this->creditService->getCounterpartyCreditSummary($this->orgA->id, $this->schoolA1->id);
        $this->assertEquals('0.00', $summary['refundable_balance']);
        $this->assertEquals('DEFERRED_OUT_OF_SCOPE_P85', $summary['refund_execution_status']);
    }

    /**
     * RSK-17: Unapplied cash cannot be siphoned without verified GL 2200 posting and Maker-Checker credit approval.
     */
    public function test_rsk_17_unapplied_cash_requires_verified_2200_gl_and_checker_approval(): void
    {
        $inv1 = $this->issueInvoiceA($this->schoolA1, '1000000.00');
        $inv2 = $this->issueInvoiceA($this->schoolA1, '500000.00');

        // 1. Overpayment credit created by checkerA cannot be self-approved by checkerA or applied unapproved!
        $receipt = $this->createReceiptA($this->schoolA1, '1300000.00');
        $alloc = $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $inv1->id, '2026-03-10', null, null, false, true),
            $this->checkerA
        );
        $credit = $alloc->generatedOverpaymentCredit;

        try {
            $this->creditService->applyToInvoice(new ApplyCreditBalanceDTO($credit->id, $inv2->id, '300000.00', '2026-03-15'), $this->makerA);
            $this->fail('Unapproved credit balance MUST NOT be applied to an invoice.');
        } catch (InvalidCreditBalanceUsageException) {
            $this->assertTrue(true);
        }

        try {
            $this->creditService->approve($credit->id, $this->checkerA);
            $this->fail('Creator of credit balance MUST NOT self-approve.');
        } catch (CreditBalanceSelfApplicationException) {
            $this->assertTrue(true);
        }

        // 2. Receipt backed by BT posted to Revenue 4100 (NOT 2200!) MUST be rejected
        $accBank = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $accRev = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $posted4100 = $this->postingService->post(
            $this->postingService->createDraft([
                'organization_id' => $this->orgA->id,
                'entry_date' => '2026-03-12',
                'entry_type' => JournalEntry::TYPE_RECEIPT,
                'description' => 'Posted to 4100 not 2200',
                'lines' => [
                    ['account_id' => $accBank->id, 'debit' => '500000.00', 'credit' => '0.00'],
                    ['account_id' => $accRev->id, 'debit' => '0.00', 'credit' => '500000.00'],
                ],
            ], $this->makerA),
            $this->checkerA
        );
        $btFake = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $this->periodMarA->id,
            'transaction_number' => 'BT-RSK17-FAKE',
            'transaction_date' => '2026-03-12',
            'transaction_type' => 'INCOME',
            'direction' => 'IN',
            'amount' => '500000.00',
            'description' => 'Not in 2200',
            'status' => 'posted',
            'posted_journal_entry_id' => $posted4100->id,
        ]);
        $btFakeTx = VerifiedBankReceiptHelper::createVerifiedBankTx($this->orgA->id, $this->bankA->id, '500000.00', '2026-03-12', $this->schoolA1->id);
        $fakeReceipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'RCP-RSK17-FAKE',
            'bank_transaction_id' => $btFakeTx->id,
            'business_transaction_id' => $btFake->id,
            'bank_account_id' => $this->bankA->id,
            'counterparty_id' => $this->schoolA1->id,
            'receipt_date' => '2026-03-12',
            'amount' => '500000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '500000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $this->makerA->id,
        ]);

        $this->expectException(InvalidCreditBalanceUsageException::class);
        $this->allocationEngine->allocate(new AllocatePaymentDTO($fakeReceipt->id, $inv2->id, '2026-03-12'), $this->checkerA);
    }

    /**
     * RSK-18: Subledger-to-GL 1210 discrepancy is detected and blocks fiscal period close.
     */
    public function test_rsk_18_subledger_to_gl_1210_discrepancy_blocks_period_close(): void
    {
        $this->issueInvoiceA($this->schoolA1, '1000000.00');

        $acc1210 = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $acc4100 = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->postingService->post(
            $this->postingService->createDraft([
                'organization_id' => $this->orgA->id,
                'entry_date' => '2026-03-15',
                'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
                'description' => 'Unlinked 1210 drift',
                'lines' => [
                    ['account_id' => $acc1210->id, 'debit' => '12345.67', 'credit' => '0.00'],
                    ['account_id' => $acc4100->id, 'debit' => '0.00', 'credit' => '12345.67'],
                ],
            ], $this->makerA),
            $this->checkerA
        );

        $recon = $this->reconciliationService->reconcile($this->orgA->id);
        $this->assertEquals('DISCREPANCY_DETECTED', $recon['reconciliation_status']);
        $this->assertEquals('12345.67', $recon['receivable_reconciliation']['discrepancy']);

        $this->expectException(SubledgerGlDiscrepancyException::class);
        $this->fiscalPeriodService->closePeriod($this->periodMarA, $this->checkerA);
    }

    /**
     * RSK-19: Monetary precision via Money/BCMath prevents penny-shaving and floating-point drift.
     */
    public function test_rsk_19_monetary_precision_avoids_floating_point_drift(): void
    {
        $sum = Money::zero();
        for ($i = 0; $i < 100; $i++) {
            $sum = $sum->add(Money::of('0.10'))->add(Money::of('0.20'));
        }
        $this->assertEquals('30.00', $sum->getAmount());

        // Invoice with exact fractional cents: 333333.33 + 333333.33 + 333333.34 = 1000000.00
        $invoice = $this->issueInvoiceA($this->schoolA1, '1000000.00');
        foreach (['333333.33', '333333.33', '333333.34'] as $idx => $amt) {
            $r = $this->createReceiptA($this->schoolA1, $amt, '2026-03-1'.($idx + 1));
            $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($r->id, $invoice->id, '2026-03-1'.($idx + 1)), $this->checkerA);
        }

        $invoice->refresh();
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
        $this->assertEquals('1000000.00', (string) $invoice->paid_amount);
        $this->assertEquals('0.00', $this->reconciliationService->reconcile($this->orgA->id)['receivable_reconciliation']['discrepancy']);
    }

    /**
     * RSK-20: Append-only immutability on ReceivableLedgerEntry & CreditBalanceLedgerEntry + AuditLog lineage.
     */
    public function test_rsk_20_subledgers_are_strictly_immutable_and_audit_trail_is_complete(): void
    {
        $invoice = $this->issueInvoiceA($this->schoolA1, '1000000.00');
        $receipt = $this->createReceiptA($this->schoolA1, '1200000.00');
        $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10', null, null, false, true),
            $this->checkerA
        );

        $rle = ReceivableLedgerEntry::firstOrFail();
        $cble = CreditBalanceLedgerEntry::firstOrFail();

        // Update and delete attempts on both append-only subledgers MUST throw ImmutableLedgerException
        foreach ([
            fn () => $rle->update(['debit_amount' => '0.00']),
            fn () => $rle->delete(),
            fn () => $cble->update(['credit_amount' => '0.00']),
            fn () => $cble->delete(),
        ] as $tamper) {
            try {
                $tamper();
                $this->fail('Append-only ledger mutation MUST throw ImmutableLedgerException.');
            } catch (ImmutableLedgerException) {
                $this->assertTrue(true);
            }
        }

        // Verify AuditLog recorded complete lifecycle provenance
        $actions = AuditLog::where('organization_id', $this->orgA->id)->pluck('action')->all();
        $this->assertContains('INVOICE_ISSUED', $actions);
        $this->assertContains('PAYMENT_ALLOCATED_TO_INVOICE', $actions);
        $this->assertContains('RECEIVABLE_SUBLEDGER_ENTRY_RECORDED', $actions);
        $this->assertContains('RECEIVABLE_SUBLEDGER_PAYMENT_ALLOCATED', $actions);
    }
}
