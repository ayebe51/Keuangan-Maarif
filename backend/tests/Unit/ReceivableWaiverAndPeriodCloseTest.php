<?php

namespace Tests\Unit;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableLedgerEntryType;
use App\Domain\Receivable\Enums\WaiverStatus;
use App\Domain\Receivable\Exceptions\InsufficientOutstandingAmountException;
use App\Domain\Receivable\Exceptions\SubledgerGlDiscrepancyException;
use App\Domain\Receivable\Exceptions\WaiverSelfApprovalException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\ReceivableAgingService;
use App\Domain\Receivable\Services\ReceivableWaiverService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class ReceivableWaiverAndPeriodCloseTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $maker;

    private User $checker;

    private User $superAdmin;

    private BankAccount $bankAccount;

    private Counterparty $school;

    private BillingType $btIuran;

    private FiscalPeriod $periodMar;

    private InvoiceService $invoiceService;

    private PaymentReceiptService $receiptService;

    private PaymentAllocationEngine $allocationEngine;

    private ReceivableWaiverService $waiverService;

    private SubledgerGlReconciliationService $reconciliationService;

    private ReceivableAgingService $agingService;

    private FiscalPeriodService $fiscalPeriodService;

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
        $this->superAdmin = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->superAdmin->assignRole(Role::SUPER_ADMIN);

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
            'name' => 'MI Prasejahtera Cilacap',
            'code' => 'MI-PRA-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->periodMar = FiscalPeriod::firstOrCreate(
            ['organization_id' => $this->orgA->id, 'code' => '2026-03'],
            ['name' => 'Periode 2026-03', 'period_type' => 'monthly', 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'status' => 'open']
        );

        $accRec = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $accRev = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        $this->btIuran = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'IURAN_RUTIN',
            'name' => 'Iuran Rutin',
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
        $this->waiverService = app(ReceivableWaiverService::class);
        $this->reconciliationService = app(SubledgerGlReconciliationService::class);
        $this->agingService = app(ReceivableAgingService::class);
        $this->fiscalPeriodService = app(FiscalPeriodService::class);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function issueInvoice(string $amount, string $issueDate = '2026-03-01', string $dueDate = '2026-03-20'): Receivable
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->school->id,
            receivableType: 'school_fee',
            issueDate: $issueDate,
            dueDate: $dueDate,
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($this->btIuran->id, null, 'Iuran Rutin', 1, $amount)],
            bankAccountId: $this->bankAccount->id
        );

        $draft = $this->invoiceService->createDraft($dto, $this->maker);
        $submitted = $this->invoiceService->submitForApproval($draft, $this->maker);
        $approved = $this->invoiceService->approve($submitted, $this->checker);

        return $this->invoiceService->issue($approved, $this->checker);
    }

    public function test_partial_waiver_posts_dr_5100_cr_1210_updates_subledger_and_keeps_gl_reconciled(): void
    {
        // Invoice Rp 2.000.000
        $invoice = $this->issueInvoice('2000000.00');

        // Partial payment Rp 600.000 -> outstanding Rp 1.400.000
        $r1 = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '600000.00',
            'counterparty_id' => $this->school->id,
        ]), $this->maker);
        $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($r1->id, $invoice->id, '2026-03-10'), $this->checker);

        // Propose & approve partial waiver Rp 500.000 (Scenario 9)
        $proposed = $this->waiverService->propose(
            receivableId: $invoice->id,
            waiverAmount: '500000.00',
            waiverReason: 'Terdampak bencana banjir bandang, rekomendasi MWC',
            legalBasisDocument: 'SK-042/PC-LPM/III/2026',
            proposer: $this->maker,
            waiverDate: '2026-03-20'
        );

        $this->assertEquals(WaiverStatus::PENDING, $proposed->status);
        $this->assertNull($proposed->journal_entry_id);

        $approved = $this->waiverService->approve($proposed->id, $this->checker);
        $this->assertEquals(WaiverStatus::APPROVED, $approved->status);
        $this->assertNotNull($approved->journal_entry_id);

        // Verify GL journal lines: Dr 5100 (500k) / Cr 1210 (500k)
        $journal = JournalEntry::with('lines.account')->findOrFail($approved->journal_entry_id);
        $this->assertEquals(JournalEntry::STATUS_POSTED, $journal->status);
        $debitLine = $journal->lines->firstWhere('debit', '500000.00');
        $creditLine = $journal->lines->firstWhere('credit', '500000.00');
        $this->assertNotNull($debitLine);
        $this->assertNotNull($creditLine);
        $this->assertEquals('5100', $debitLine->account->code);
        $this->assertEquals('1210', $creditLine->account->code);
        $this->assertEquals($invoice->id, $creditLine->receivable_id);

        // Verify subledger WAIVER entry
        $waiverLedger = ReceivableLedgerEntry::where('receivable_id', $invoice->id)
            ->where('entry_type', ReceivableLedgerEntryType::WAIVER->value)
            ->first();
        $this->assertNotNull($waiverLedger);
        $this->assertEquals('500000.00', (string) $waiverLedger->credit_amount);
        $this->assertEquals('900000.00', (string) $waiverLedger->running_balance);

        // Verify invoice cached balances: paid=600k, waived=500k, outstanding=900k
        $invoice->refresh();
        $this->assertEquals('600000.00', (string) $invoice->paid_amount);
        $this->assertEquals('500000.00', (string) $invoice->waived_amount);
        $this->assertEquals('900000.00', (string) $invoice->outstanding_amount);
        $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $invoice->status);

        // Verify Subledger-to-GL Reconciliation == BALANCED (900k == 900k, 0.00 variance)
        $recon = $this->reconciliationService->reconcile($this->orgA->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('900000.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertEquals('900000.00', $recon['receivable_reconciliation']['subledger_outstanding_total']);
        $this->assertEquals('0.00', $recon['receivable_reconciliation']['discrepancy']);

        // Verify Aging as of 2026-03-31 reflects exact Rp 900.000
        $aging = $this->agingService->getAgingSummary($this->orgA->id, '2026-03-31');
        $this->assertEquals('900000.00', $aging['summary']['total_outstanding']);

        // Settle remaining Rp 900.000 -> PAID (paid=1.5M, waived=500k, outstanding=0)
        $r2 = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-25',
            'amount' => '900000.00',
            'counterparty_id' => $this->school->id,
        ]), $this->maker);
        $alloc2 = $this->allocationEngine->allocate(new AllocatePaymentDTO($r2->id, $invoice->id, '2026-03-25'), $this->checker);

        $invoice->refresh();
        $this->assertEquals('1500000.00', (string) $invoice->paid_amount);
        $this->assertEquals('500000.00', (string) $invoice->waived_amount);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);

        // Reverse second payment -> MUST restore outstanding to 900k (NOT 1.4M!), respecting waived_amount!
        $this->allocationEngine->reverse($alloc2->id, 'Salah bayar', $this->checker, '2026-03-26');
        $invoice->refresh();
        $this->assertEquals('600000.00', (string) $invoice->paid_amount);
        $this->assertEquals('500000.00', (string) $invoice->waived_amount);
        $this->assertEquals('900000.00', (string) $invoice->outstanding_amount);

        $reconAfterRev = $this->reconciliationService->reconcile($this->orgA->id);
        $this->assertEquals('BALANCED', $reconAfterRev['reconciliation_status']);
        $this->assertEquals('900000.00', $reconAfterRev['receivable_reconciliation']['general_ledger_1210_balance']);
    }

    public function test_full_waiver_on_unpaid_invoice_transitions_status_to_reversed_and_reconciles_to_zero(): void
    {
        $invoice = $this->issueInvoice('1000000.00');

        $waiver = $this->waiverService->propose(
            receivableId: $invoice->id,
            waiverAmount: '1000000.00',
            waiverReason: 'Pembebasan penuh madrasah prasejahtera',
            legalBasisDocument: 'SK-099/PC-LPM/III/2026',
            proposer: $this->maker,
            waiverDate: '2026-03-18'
        );

        $this->waiverService->approve($waiver->id, $this->checker);

        $invoice->refresh();
        $this->assertEquals('1000000.00', (string) $invoice->waived_amount);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
        $this->assertEquals(InvoiceStatus::REVERSED, $invoice->status);

        $recon = $this->reconciliationService->reconcile($this->orgA->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('0.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertEquals('0.00', $recon['receivable_reconciliation']['subledger_outstanding_total']);

        $aging = $this->agingService->getAgingSummary($this->orgA->id, '2026-03-31');
        $this->assertEquals('0.00', $aging['summary']['total_outstanding']);
        $this->assertEquals(0, $aging['summary']['invoice_count']);
    }

    public function test_waiver_enforces_strict_maker_checker_with_no_superadmin_bypass(): void
    {
        $invoice = $this->issueInvoice('1000000.00');

        $waiver = $this->waiverService->propose(
            receivableId: $invoice->id,
            waiverAmount: '300000.00',
            waiverReason: 'Usulan oleh SuperAdmin',
            legalBasisDocument: 'SK-SA-001',
            proposer: $this->superAdmin,
            waiverDate: '2026-03-15'
        );

        try {
            $this->waiverService->approve($waiver->id, $this->superAdmin);
            $this->fail('SuperAdmin MUST NOT bypass Maker-Checker on waiver approval.');
        } catch (WaiverSelfApprovalException) {
            $this->assertTrue(true);
        }

        try {
            $this->waiverService->reject($waiver->id, 'Mencoba self-reject', $this->superAdmin);
            $this->fail('SuperAdmin MUST NOT self-reject own waiver proposal.');
        } catch (WaiverSelfApprovalException) {
            $this->assertTrue(true);
        }
    }

    public function test_waiver_rejection_leaves_invoice_and_gl_untouched(): void
    {
        $invoice = $this->issueInvoice('1000000.00');

        $waiver = $this->waiverService->propose(
            receivableId: $invoice->id,
            waiverAmount: '400000.00',
            waiverReason: 'Permohonan keringanan',
            legalBasisDocument: 'BA-01/III/2026',
            proposer: $this->maker,
            waiverDate: '2026-03-15'
        );

        $rejected = $this->waiverService->reject($waiver->id, 'Dokumen pendukung belum lengkap', $this->checker);

        $this->assertEquals(WaiverStatus::REJECTED, $rejected->status);
        $this->assertNull($rejected->journal_entry_id);
        $this->assertEquals($this->checker->id, $rejected->rejected_by);

        $invoice->refresh();
        $this->assertEquals('0.00', (string) $invoice->waived_amount);
        $this->assertEquals('1000000.00', (string) $invoice->outstanding_amount);
    }

    public function test_waiver_approval_is_blocked_on_closed_fiscal_period(): void
    {
        $invoice = $this->issueInvoice('1000000.00');

        $waiver = $this->waiverService->propose(
            receivableId: $invoice->id,
            waiverAmount: '250000.00',
            waiverReason: 'Keringanan akhir bulan',
            legalBasisDocument: 'SK-055/III/2026',
            proposer: $this->maker,
            waiverDate: '2026-03-28'
        );

        // Close March period (balanced -> succeeds)
        $this->fiscalPeriodService->closePeriod($this->periodMar, $this->checker);

        $this->expectException(ClosedFiscalPeriodException::class);
        $this->waiverService->approve($waiver->id, $this->checker);
    }

    public function test_waiver_rejects_excess_over_outstanding_and_missing_legal_basis(): void
    {
        $invoice = $this->issueInvoice('1000000.00');

        try {
            $this->waiverService->propose($invoice->id, '100000.00', 'Alasan valid', '   ', $this->maker, '2026-03-15');
            $this->fail('Blank legal basis document must be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        try {
            $this->waiverService->propose($invoice->id, '1500000.00', 'Melebihi saldo', 'SK-01', $this->maker, '2026-03-15');
            $this->fail('Waiver exceeding outstanding must be rejected.');
        } catch (InsufficientOutstandingAmountException) {
            $this->assertTrue(true);
        }

        // First pending waiver 700k succeeds; second pending waiver 400k (cumulative 1.1M > 1M) MUST fail
        $this->waiverService->propose($invoice->id, '700000.00', 'Tahap 1', 'SK-01', $this->maker, '2026-03-15');
        $this->expectException(InsufficientOutstandingAmountException::class);
        $this->waiverService->propose($invoice->id, '400000.00', 'Tahap 2 over', 'SK-02', $this->maker, '2026-03-16');
    }

    public function test_fiscal_period_close_is_blocked_when_gl_1210_differs_from_subledger_and_succeeds_once_resolved(): void
    {
        $this->issueInvoice('1000000.00');

        // Inject unlinked manual GL journal hitting Account 1210 directly (Rp 75.000 discrepancy)
        $acc1210 = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $acc4100 = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $postingService = app(JournalPostingService::class);
        $rogueDraft = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-18',
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Unlinked direct 1210 entry causing discrepancy',
            'lines' => [
                ['account_id' => $acc1210->id, 'debit' => '75000.00', 'credit' => '0.00'],
                ['account_id' => $acc4100->id, 'debit' => '0.00', 'credit' => '75000.00'],
            ],
        ], $this->maker);
        $roguePosted = $postingService->post($rogueDraft, $this->checker);

        // Attempt to close March period -> MUST be blocked by RSK-18 gate!
        try {
            $this->fiscalPeriodService->closePeriod($this->periodMar, $this->checker);
            $this->fail('Period close MUST be blocked when GL 1210 has discrepancy against Receivable Subledger.');
        } catch (SubledgerGlDiscrepancyException $e) {
            $this->assertEquals('75000.00', $e->reconciliationReport['receivable_reconciliation']['discrepancy']);
        }

        // Period remains OPEN and both audit logs were durably persisted
        $this->periodMar->refresh();
        $this->assertEquals(FiscalPeriod::STATUS_OPEN, $this->periodMar->status);
        $this->assertTrue(
            AuditLog::where('organization_id', $this->orgA->id)
                ->where('action', 'SUBLEDGER_GL_DISCREPANCY_DETECTED')
                ->exists()
        );
        $this->assertTrue(
            AuditLog::where('organization_id', $this->orgA->id)
                ->where('action', 'PERIOD_CLOSE_BLOCKED_SUBLEDGER_DISCREPANCY')
                ->exists()
        );

        // Resolve discrepancy by reversing the rogue GL entry -> Period close NOW succeeds!
        $postingService->reverse($roguePosted, $this->checker, '2026-03-20', 'Koreksi jurnal 1210 tidak tertaut');
        $closed = $this->fiscalPeriodService->closePeriod($this->periodMar, $this->checker);
        $this->assertEquals(FiscalPeriod::STATUS_CLOSED, $closed->status);
    }
}
