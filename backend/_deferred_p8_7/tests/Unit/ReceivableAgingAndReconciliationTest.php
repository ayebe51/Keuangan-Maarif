<?php

namespace Tests\Unit;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\AgingBucket;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\CreditBalanceService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\ReceivableAgingService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceivableAgingAndReconciliationTest extends TestCase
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

    private BillingType $btIuran;

    private BillingType $btSwl;

    private InvoiceService $invoiceService;

    private PaymentReceiptService $receiptService;

    private PaymentAllocationEngine $allocationEngine;

    private CreditBalanceService $creditService;

    private ReceivableAgingService $agingService;

    private SubledgerGlReconciliationService $reconciliationService;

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
            'name' => 'MI Ma\'arif 01 Cilacap',
            'code' => 'MI-CLP-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->schoolB = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MTs Ma\'arif 02 Cilacap',
            'code' => 'MTS-CLP-02',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        // Open periods covering Nov 2025 through Apr 2026 for historical aging & bucket tests
        $periods = [
            ['2025-11', '2025-11-01', '2025-11-30'],
            ['2025-12', '2025-12-01', '2025-12-31'],
            ['2026-01', '2026-01-01', '2026-01-31'],
            ['2026-02', '2026-02-01', '2026-02-28'],
            ['2026-03', '2026-03-01', '2026-03-31'],
            ['2026-04', '2026-04-01', '2026-04-30'],
        ];
        foreach ($periods as [$code, $start, $end]) {
            FiscalPeriod::firstOrCreate(
                ['organization_id' => $this->orgA->id, 'code' => $code],
                ['name' => "Periode {$code}", 'period_type' => 'monthly', 'start_date' => $start, 'end_date' => $end, 'status' => 'open']
            );
        }

        $accRec = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $accRev = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $accAsas = Account::where('organization_id', $this->orgA->id)->where('code', '2120')->firstOrFail();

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

        $this->btSwl = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'SWL_ASAS',
            'name' => 'Alokasi ASAS',
            'category' => BillingCategory::MANDATORY_CONTRIBUTION->value,
            'billing_cycle' => BillingCycle::SEMESTER->value,
            'target_account_id' => $accAsas->id,
            'receivable_account_id' => $accRec->id,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);

        $this->invoiceService = app(InvoiceService::class);
        $this->receiptService = app(PaymentReceiptService::class);
        $this->allocationEngine = app(PaymentAllocationEngine::class);
        $this->creditService = app(CreditBalanceService::class);
        $this->agingService = app(ReceivableAgingService::class);
        $this->reconciliationService = app(SubledgerGlReconciliationService::class);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function issueInvoice(Counterparty $school, BillingType $bt, string $amount, string $issueDate, string $dueDate): Receivable
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $school->id,
            receivableType: 'school_fee',
            issueDate: $issueDate,
            dueDate: $dueDate,
            billingPeriod: substr($issueDate, 0, 7),
            items: [
                new InvoiceItemDTO($bt->id, null, $bt->name, 1, $amount),
            ],
            bankAccountId: $this->bankAccount->id
        );

        $draft = $this->invoiceService->createDraft($dto, $this->maker);
        $submitted = $this->invoiceService->submitForApproval($draft, $this->maker);
        $approved = $this->invoiceService->approve($submitted, $this->checker);

        return $this->invoiceService->issue($approved, $this->checker);
    }

    public function test_bucket_boundaries_are_non_overlapping_and_exact(): void
    {
        $asOf = '2026-03-31';

        // Due on 2026-04-10 (-10 days) & 2026-03-31 (0 days) -> NOT_YET_DUE
        $this->assertEquals(AgingBucket::NOT_YET_DUE, $this->agingService->classifyBucket('2026-04-10', $asOf)['bucket']);
        $this->assertEquals(AgingBucket::NOT_YET_DUE, $this->agingService->classifyBucket('2026-03-31', $asOf)['bucket']);

        // 1 day (2026-03-30) & 30 days (2026-03-01) -> DAYS_1_30
        $this->assertEquals(AgingBucket::DAYS_1_30, $this->agingService->classifyBucket('2026-03-30', $asOf)['bucket']);
        $this->assertEquals(AgingBucket::DAYS_1_30, $this->agingService->classifyBucket('2026-03-01', $asOf)['bucket']);

        // 31 days (2026-02-28) & 60 days (2026-01-30) -> DAYS_31_60
        $this->assertEquals(AgingBucket::DAYS_31_60, $this->agingService->classifyBucket('2026-02-28', $asOf)['bucket']);
        $this->assertEquals(AgingBucket::DAYS_31_60, $this->agingService->classifyBucket('2026-01-30', $asOf)['bucket']);

        // 61 days (2026-01-29) & 90 days (2025-12-31) -> DAYS_61_90
        $this->assertEquals(AgingBucket::DAYS_61_90, $this->agingService->classifyBucket('2026-01-29', $asOf)['bucket']);
        $this->assertEquals(AgingBucket::DAYS_61_90, $this->agingService->classifyBucket('2025-12-31', $asOf)['bucket']);

        // 91 days (2025-12-30) -> DAYS_OVER_90
        $this->assertEquals(AgingBucket::DAYS_OVER_90, $this->agingService->classifyBucket('2025-12-30', $asOf)['bucket']);
    }

    public function test_aging_covers_all_five_buckets_and_excludes_paid_cancelled_and_draft(): void
    {
        $asOf = '2026-03-31';

        // 1. Not Yet Due (due 2026-04-15): Rp 1.000.000
        $this->issueInvoice($this->schoolA, $this->btIuran, '1000000.00', '2026-03-25', '2026-04-15');

        // 2. 1-30 Days (due 2026-03-15 -> 16 days overdue): Rp 2.000.000, partially paid 500k => 1.500.000
        $invPartial = $this->issueInvoice($this->schoolA, $this->btIuran, '2000000.00', '2026-03-01', '2026-03-15');
        $rPartial = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-20',
            'amount' => '500000.00',
            'counterparty_id' => $this->schoolA->id,
        ]), $this->maker);
        $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($rPartial->id, $invPartial->id, '2026-03-20'), $this->checker);

        // 3. 31-60 Days (due 2026-02-15 -> 44 days overdue): Rp 3.000.000
        $this->issueInvoice($this->schoolB, $this->btSwl, '3000000.00', '2026-02-01', '2026-02-15');

        // 4. 61-90 Days (due 2026-01-15 -> 75 days overdue): Rp 4.000.000
        $this->issueInvoice($this->schoolA, $this->btIuran, '4000000.00', '2026-01-01', '2026-01-15');

        // 5. > 90 Days (due 2025-12-15 -> 106 days overdue): Rp 5.000.000
        $this->issueInvoice($this->schoolB, $this->btSwl, '5000000.00', '2025-11-20', '2025-12-15');

        // 6. Fully paid invoice (with overpayment!) -> MUST be excluded and NEVER negative
        $invPaid = $this->issueInvoice($this->schoolA, $this->btIuran, '1000000.00', '2026-03-01', '2026-03-10');
        $rOver = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '1250000.00',
            'counterparty_id' => $this->schoolA->id,
        ]), $this->maker);
        $this->allocationEngine->allocateWithOverpayment(new AllocatePaymentDTO($rOver->id, $invPaid->id, '2026-03-10', null, null, false, true), $this->checker);

        // 7. Cancelled invoice -> MUST be excluded
        $invCancel = $this->issueInvoice($this->schoolB, $this->btIuran, '800000.00', '2026-03-01', '2026-03-15');
        $this->invoiceService->cancel($invCancel, 'Dibatalkan salah input', $this->checker, '2026-03-05');

        // 8. Draft invoice -> MUST be excluded
        $this->invoiceService->createDraft(new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->schoolA->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-05',
            dueDate: '2026-03-20',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($this->btIuran->id, null, 'Draft', 1, '999000.00')],
            bankAccountId: $this->bankAccount->id
        ), $this->maker);

        $report = $this->agingService->getAgingSummary($this->orgA->id, $asOf);

        $this->assertEquals('1000000.00', $report['summary']['not_yet_due']);
        $this->assertEquals('1500000.00', $report['summary']['days_1_30']);
        $this->assertEquals('3000000.00', $report['summary']['days_31_60']);
        $this->assertEquals('4000000.00', $report['summary']['days_61_90']);
        $this->assertEquals('5000000.00', $report['summary']['days_over_90']);
        $this->assertEquals('14500000.00', $report['summary']['total_outstanding']);
        $this->assertEquals(5, $report['summary']['invoice_count']);
        $this->assertTrue($report['aggregation_integrity']['is_balanced']);
        $this->assertEquals('0.00', $report['aggregation_integrity']['variance']);

        // Verify dimensional breakdowns
        $this->assertCount(2, $report['by_counterparty']);
        $this->assertCount(2, $report['by_billing_type']);
    }

    public function test_historical_as_of_aging_reconstructs_past_point_in_time_accurately(): void
    {
        // Issued 2026-03-01 (due 2026-03-10): Rp 10.000.000
        $invoice = $this->issueInvoice($this->schoolA, $this->btIuran, '10000000.00', '2026-03-01', '2026-03-10');

        // Payment 1 on 2026-03-15: Rp 4.000.000
        $r1 = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-15',
            'amount' => '4000000.00',
            'counterparty_id' => $this->schoolA->id,
        ]), $this->maker);
        $a1 = $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($r1->id, $invoice->id, '2026-03-15'), $this->checker);

        // Payment 2 on 2026-03-25: Rp 6.000.000 (now PAID today!)
        $r2 = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-25',
            'amount' => '6000000.00',
            'counterparty_id' => $this->schoolA->id,
        ]), $this->maker);
        $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($r2->id, $invoice->id, '2026-03-25'), $this->checker);

        // As of 2026-03-05 (before due date, before payments): Rp 10.000.000 in NOT_YET_DUE
        $asOfMar05 = $this->agingService->getAgingSummary($this->orgA->id, '2026-03-05');
        $this->assertEquals('10000000.00', $asOfMar05['summary']['not_yet_due']);
        $this->assertEquals('10000000.00', $asOfMar05['summary']['total_outstanding']);

        // As of 2026-03-20 (10 days overdue, after 4M payment, before 6M payment): Rp 6.000.000 in DAYS_1_30
        $asOfMar20 = $this->agingService->getAgingSummary($this->orgA->id, '2026-03-20');
        $this->assertEquals('6000000.00', $asOfMar20['summary']['days_1_30']);
        $this->assertEquals('6000000.00', $asOfMar20['summary']['total_outstanding']);

        // As of 2026-03-31 (after final payment): Rp 0.00 (excluded!)
        $asOfMar31 = $this->agingService->getAgingSummary($this->orgA->id, '2026-03-31');
        $this->assertEquals('0.00', $asOfMar31['summary']['total_outstanding']);
        $this->assertEquals(0, $asOfMar31['summary']['invoice_count']);

        // Reverse Payment 1 on 2026-03-28 -> As of 2026-03-26 still 0, as of 2026-03-29 back to 4M!
        $this->allocationEngine->reverse($a1->id, 'Reversal audit test', $this->checker, '2026-03-28');
        $asOfMar26 = $this->agingService->getAgingSummary($this->orgA->id, '2026-03-26');
        $this->assertEquals('0.00', $asOfMar26['summary']['total_outstanding']);

        $asOfMar29 = $this->agingService->getAgingSummary($this->orgA->id, '2026-03-29');
        $this->assertEquals('4000000.00', $asOfMar29['summary']['days_1_30']);
        $this->assertEquals('4000000.00', $asOfMar29['summary']['total_outstanding']);
    }

    public function test_subledger_to_gl_reconciliation_balances_1210_and_2200_attribution(): void
    {
        // Invoice 1: 5M -> Overpaid with 6.5M (1.5M credit balance in GL 2200)
        $inv1 = $this->issueInvoice($this->schoolA, $this->btIuran, '5000000.00', '2026-03-01', '2026-03-20');
        $r1 = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '6500000.00',
            'counterparty_id' => $this->schoolA->id,
        ]), $this->maker);
        $alloc1 = $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($r1->id, $inv1->id, '2026-03-10', null, null, false, true),
            $this->checker
        );
        $credit = $alloc1->generatedOverpaymentCredit;

        // Invoice 2: 4M -> Apply 1M from credit balance (remaining AR = 3M, remaining credit = 500k)
        $inv2 = $this->issueInvoice($this->schoolA, $this->btIuran, '4000000.00', '2026-03-12', '2026-03-25');
        $this->creditService->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $inv2->id, '1000000.00', '2026-03-15'),
            $this->approver2
        );

        // Non-customer Phase 7 Unapplied Cash entry in Account 2200 (Rp 200.000) -> MUST appear in other_gl_2200_components
        $accBank = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $acc2200 = Account::where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();
        $postingService = app(JournalPostingService::class);
        $otherDraft = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-18',
            'entry_type' => 'receipt',
            'description' => 'Titipan non-piutang Phase 7',
            'lines' => [
                ['account_id' => $accBank->id, 'debit' => '200000.00', 'credit' => '0.00'],
                ['account_id' => $acc2200->id, 'debit' => '0.00', 'credit' => '200000.00'],
            ],
        ], $this->maker);
        $postingService->post($otherDraft, $this->checker);

        $recon = $this->reconciliationService->reconcile($this->orgA->id);

        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('3000000.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertEquals('3000000.00', $recon['receivable_reconciliation']['subledger_outstanding_total']);
        $this->assertEquals('3000000.00', $recon['receivable_reconciliation']['cached_invoice_outstanding_total']);
        $this->assertEquals('0.00', $recon['receivable_reconciliation']['discrepancy']);
        $this->assertTrue($recon['receivable_reconciliation']['is_balanced']);

        // Verify Account 2200 attribution: GL 2200 = 700k (500k customer credit + 200k other Phase 7 component)
        $this->assertEquals('700000.00', $recon['liability_2200_attribution']['general_ledger_2200_balance']);
        $this->assertEquals('500000.00', $recon['liability_2200_attribution']['attributed_credit_balance_subledger']);
        $this->assertEquals('200000.00', $recon['liability_2200_attribution']['other_gl_2200_components']);
        $this->assertTrue($recon['liability_2200_attribution']['is_attribution_within_gl']);
        $this->assertEmpty($recon['exceptions']);

        // Aging total as of 2026-03-31 MUST equal subledger total (3M)
        $aging = $this->agingService->getAgingSummary($this->orgA->id, '2026-03-31');
        $this->assertEquals(
            $recon['receivable_reconciliation']['subledger_outstanding_total'],
            $aging['summary']['total_outstanding']
        );
    }

    public function test_reconciliation_reports_exception_without_mutating_when_gl_discrepancy_exists(): void
    {
        $this->issueInvoice($this->schoolA, $this->btIuran, '1000000.00', '2026-03-01', '2026-03-20');

        // Unlinked manual GL journal hitting 1210 directly (Rp 50.000)
        $acc1210 = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $acc4100 = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $postingService = app(JournalPostingService::class);
        $rogue = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-10',
            'entry_type' => 'adjustment',
            'description' => 'Manual unlinked 1210 entry',
            'lines' => [
                ['account_id' => $acc1210->id, 'debit' => '50000.00', 'credit' => '0.00'],
                ['account_id' => $acc4100->id, 'debit' => '0.00', 'credit' => '50000.00'],
            ],
        ], $this->maker);
        $postingService->post($rogue, $this->checker);

        $recon = $this->reconciliationService->reconcile($this->orgA->id);

        $this->assertEquals('DISCREPANCY_DETECTED', $recon['reconciliation_status']);
        $this->assertEquals('50000.00', $recon['receivable_reconciliation']['discrepancy']);
        $this->assertNotEmpty($recon['exceptions']);
        $this->assertEquals('SUBLEDGER_GL_1210_VARIANCE', $recon['exceptions'][0]['code']);
    }
}
