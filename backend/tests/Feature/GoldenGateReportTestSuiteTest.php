<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\BusinessTransactionPostingCoordinator;
use App\Domain\Accounting\Services\JournalDraftGenerator;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankRawSource;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Fund\Services\FundReturnService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Reconciliation\Enums\ReconciliationItemType;
use App\Domain\Reconciliation\Services\ReconciliationExceptionService;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Enums\ReportType;
use App\Domain\Report\Services\BalanceSheetReportService;
use App\Domain\Report\Services\BankBookReportService;
use App\Domain\Report\Services\BankReconciliationSummaryService;
use App\Domain\Report\Services\CashFlowReportService;
use App\Domain\Report\Services\DashboardReportService;
use App\Domain\Report\Services\Export\ReportExportService;
use App\Domain\Report\Services\FundAllocationReportService;
use App\Domain\Report\Services\GeneralJournalReportService;
use App\Domain\Report\Services\GeneralLedgerReportService;
use App\Domain\Report\Services\RealCashBreakdownReportService;
use App\Domain\Report\Services\ReceivableSummaryReportService;
use App\Domain\Report\Services\ReportDrillDownService;
use App\Domain\Report\Services\TrialBalanceReportService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Phase 11 Golden Gate End-to-End Suite (10 Canonical Scenarios & Full 12-Report Tie-Out).
 */
class GoldenGateReportTestSuiteTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $operator;

    private User $reconciler;

    private User $approver;

    private User $viewer;

    private Account $acc1110;

    private Account $acc1120;

    private Account $acc1130;

    private Account $acc1210;

    private Account $acc2200;

    private Account $acc3100;

    private Account $acc4100;

    private Account $acc5100;

    private Account $acc5300;

    private BankAccount $kasTunai;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private Fund $fundAbadi;

    private FiscalPeriod $periodFeb;

    private FiscalPeriod $periodMar;

    private Counterparty $school;

    private JournalPostingService $journalPostingService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->admin = $this->createUser('admin-gg11@test.org', Role::ACCOUNTING_ADMIN);
        $this->operator = $this->createUser('op-gg11@test.org', Role::ACCOUNTING_OPERATOR);
        $this->reconciler = $this->createUser('rec-gg11@test.org', Role::RECONCILER);
        $this->approver = $this->createUser('app-gg11@test.org', Role::APPROVER);
        $this->viewer = $this->createUser('view-gg11@test.org', Role::REPORT_VIEWER);

        $this->acc1110 = $this->account('1110');
        $this->acc1120 = $this->account('1120');
        $this->acc1130 = $this->account('1130');
        $this->acc1210 = $this->account('1210');
        $this->acc2200 = $this->account('2200');
        $this->acc3100 = $this->account('3100');
        $this->acc4100 = $this->account('4100');
        $this->acc5100 = $this->account('5100');
        $this->acc5300 = $this->account('5300');

        $this->kasTunai = BankAccount::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('account_number', 'KAS-TUNAI-01')->firstOrFail();
        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->fundAbadi = Fund::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', 'DANA-ABADI')->firstOrFail();
        $this->periodFeb = FiscalPeriod::firstOrCreate(
            ['organization_id' => $this->org->id, 'code' => '2026-02'],
            [
                'name' => 'Februari 2026',
                'period_type' => 'monthly',
                'start_date' => '2026-02-01',
                'end_date' => '2026-02-28',
                'status' => FiscalPeriod::STATUS_OPEN,
                'is_current' => false,
            ]
        );
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2026-03')->firstOrFail();
        $this->school = Counterparty::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('role', Counterparty::ROLE_SCHOOL)->firstOrFail();

        $this->journalPostingService = app(JournalPostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_scenario_01_golden_opening_and_operating_cycle_across_core_statements(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        // Opening Balance in Feb 2026: Giro 308 = 50,000,000.00 | Equity 3100 = 50,000,000.00
        $this->postEntry('2026-02-28', JournalEntry::TYPE_OPENING_BALANCE, 'OB-2026', 'Saldo Awal Bank Giro 308', [
            ['account_id' => $this->acc1120->id, 'debit' => '50000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => '50000000.00'],
        ]);

        // March Operating Receipt (+15,000,000.00) & Expense (-4,250,000.00)
        $this->postEntry('2026-03-05', JournalEntry::TYPE_RECEIPT, 'INC-01', 'Iuran Madrasah Maret', [
            ['account_id' => $this->acc1120->id, 'debit' => '15000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '15000000.00'],
        ]);
        $this->postEntry('2026-03-10', JournalEntry::TYPE_PAYMENT, 'EXP-01', 'Honorarium Kegiatan', [
            ['account_id' => $this->acc5100->id, 'debit' => '4250000.00', 'credit' => '0.00'],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '4250000.00', 'bank_account_id' => $this->giro308->id],
        ]);

        $filter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodMar->id]);

        $gj = app(GeneralJournalReportService::class)->generate($filter, $this->viewer);
        $gl = app(GeneralLedgerReportService::class)->generate($filter, $this->viewer);
        $tb = app(TrialBalanceReportService::class)->generate($filter, $this->viewer);
        $bs = app(BalanceSheetReportService::class)->generate($filter, $this->viewer);
        $cf = app(CashFlowReportService::class)->generate($filter, $this->viewer);
        $rcb = app(RealCashBreakdownReportService::class)->generate($filter, $this->viewer);

        $this->assertTrue($gj['summary']['is_balanced']);
        $this->assertTrue($gl['summary']['is_balanced']);
        $this->assertTrue($tb['summary']['is_balanced']);
        $this->assertTrue($bs['summary']['is_balanced']);
        $this->assertTrue($cf['summary']['is_reconciled_to_gl']);
        $this->assertTrue($rcb['summary']['is_tied_to_gl']);

        // Ending Cash 1120 = 50M + 15M - 4.25M = 60,750,000.00
        $this->assertSame('50000000.00', $cf['summary']['opening_cash_balance']);
        $this->assertSame('10750000.00', $cf['summary']['net_cash_change']);
        $this->assertSame('60750000.00', $cf['summary']['gl_ending_cash_balance']);
        $this->assertSame('60750000.00', $bs['summary']['total_assets']);
        $this->assertSame('10750000.00', $bs['equity']['current_period_surplus_deficit']);
        $this->assertSame('60750000.00', $rcb['summary']['total_unrestricted_cash']);
    }

    public function test_scenario_02_reversal_symmetry_leaves_exact_net_zero_across_all_reports(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        $orig = $this->postEntry('2026-03-04', JournalEntry::TYPE_RECEIPT, 'REV-TEST-1', 'Salah Input Penerimaan', [
            ['account_id' => $this->acc1120->id, 'debit' => '7777777.77', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '7777777.77'],
        ]);
        $this->journalPostingService->reverse($orig, $this->approver, '2026-03-04', 'Salah nominal');

        $filter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodMar->id]);
        $tb = app(TrialBalanceReportService::class)->generate($filter, $this->viewer);
        $bs = app(BalanceSheetReportService::class)->generate($filter, $this->viewer);
        $cf = app(CashFlowReportService::class)->generate($filter, $this->viewer);
        $dash = app(DashboardReportService::class)->generate($filter, $this->viewer);

        $this->assertTrue($tb['summary']['is_balanced']);
        $this->assertSame('0.00', $tb['summary']['total_ending_debit']);
        $this->assertSame('0.00', $bs['summary']['total_assets']);
        $this->assertSame('0.00', $cf['summary']['gl_ending_cash_balance']);
        $this->assertSame('0.00', $dash['cash_position']['total_cash_and_bank_gl']);
    }

    public function test_scenario_03_accrual_receivable_vs_cash_flow_strict_cash_isolation(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        $bt = $this->createBillingType('SPP-GG03');
        $invDraft = app(InvoiceService::class)->createDraft(new CreateInvoiceDTO(
            organizationId: $this->org->id,
            counterpartyId: $this->school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-06',
            dueDate: '2026-03-20',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($bt->id, null, 'Tagihan SPP Maret', 1, '6500000.00')],
            bankAccountId: $this->giro308->id
        ), $this->operator);
        $invSub = app(InvoiceService::class)->submitForApproval($invDraft, $this->operator);
        $invApp = app(InvoiceService::class)->approve($invSub, $this->approver);
        app(InvoiceService::class)->issue($invApp, $this->approver);

        $filter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodMar->id]);
        $bs = app(BalanceSheetReportService::class)->generate($filter, $this->viewer);
        $cf = app(CashFlowReportService::class)->generate($filter, $this->viewer);
        $ar = app(ReceivableSummaryReportService::class)->generateSummary($filter, [], $this->viewer);

        // Balance Sheet shows 6.5M AR Asset & 6.5M Surplus; Cash Flow remains 0.00 (no cash moved!)
        $this->assertSame('6500000.00', $bs['assets']['receivables']['subtotal']);
        $this->assertSame('6500000.00', $bs['equity']['current_period_surplus_deficit']);
        $this->assertTrue($bs['summary']['is_balanced']);
        $this->assertSame('0.00', $cf['summary']['gl_ending_cash_balance']);
        $this->assertTrue($cf['summary']['is_reconciled_to_gl']);
        $this->assertSame('BALANCED', $ar['reconciliation_status']);
        $this->assertSame('6500000.00', $ar['summary']['total_outstanding']);
    }

    public function test_scenario_04_receivable_overpayment_and_unapplied_cash_2200_deducted_from_free_cash(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        $bt = $this->createBillingType('SPP-GG04');
        $invDraft = app(InvoiceService::class)->createDraft(new CreateInvoiceDTO(
            organizationId: $this->org->id,
            counterpartyId: $this->school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-02',
            dueDate: '2026-03-25',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($bt->id, null, 'SPP Maret', 1, '3000000.00')],
            bankAccountId: $this->giro308->id
        ), $this->operator);
        $invSub = app(InvoiceService::class)->submitForApproval($invDraft, $this->operator);
        $invApp = app(InvoiceService::class)->approve($invSub, $this->approver);
        $invoice = app(InvoiceService::class)->issue($invApp, $this->approver);

        // School pays 4,000,000.00 for a 3,000,000.00 invoice -> 3M settles 1210, 1M enters Unapplied Cash 2200
        $receipt = app(PaymentReceiptService::class)->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro308->id,
            'counterparty_id' => $this->school->id,
            'receipt_date' => '2026-03-08',
            'amount' => '4000000.00',
            'reference_number' => 'PAY-OVER-04',
            'description' => 'Pembayaran Lebih SPP',
        ]), $this->operator);

        app(PaymentAllocationEngine::class)->allocateWithOverpayment(
            AllocatePaymentDTO::fromArray([
                'payment_receipt_id' => $receipt->id,
                'invoice_id' => $invoice->id,
                'allocation_date' => '2026-03-08',
                'allocation_amount' => '4000000.00',
                'allow_overpayment' => true,
            ]),
            $this->approver
        );

        $filter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodMar->id]);
        $rcb = app(RealCashBreakdownReportService::class)->generate($filter, $this->viewer);
        $bs = app(BalanceSheetReportService::class)->generate($filter, $this->viewer);

        $this->assertTrue($rcb['summary']['is_tied_to_gl']);
        $this->assertSame('4000000.00', $rcb['summary']['total_cash_and_bank_gl']);
        $this->assertSame('1000000.00', $rcb['summary']['total_unapplied_cash_2200']);
        $this->assertSame('3000000.00', $rcb['summary']['total_unrestricted_cash']);
        $this->assertSame('1000000.00', $bs['liabilities']['unapplied_cash']['subtotal']);
        $this->assertTrue($bs['summary']['is_balanced']);
    }

    public function test_scenario_05_full_restricted_fund_lifecycle_across_subledger_cash_flow_and_balance_sheet(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        // 1. Allocate 20M into Dana Abadi on Giro 304
        $allocSvc = app(FundAllocationService::class);
        $allocDraft = $allocSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $this->fundAbadi->id,
            'allocation_date' => '2026-03-03',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '20000000.00',
            'description' => 'Alokasi Dana Abadi GG05',
        ], $this->operator);
        $allocSvc->submit($allocDraft->id, $this->operator);
        $alloc = $allocSvc->approveAndPost($allocDraft->id, $this->approver);

        // 2. Commit 5M (non-GL encumbrance)
        $commSvc = app(FundCommitmentService::class);
        $commDraft = $commSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $alloc->id,
            'commitment_date' => '2026-03-05',
            'committed_amount' => '5000000.00',
            'description' => 'Komitmen Beasiswa',
        ], $this->operator);
        $commSvc->approve($commDraft->id, $this->approver);

        // 3. Realize 8M direct (non-committed)
        $realSvc = app(FundRealizationService::class);
        $realDraft = $realSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-07',
            'bank_account_id' => $this->giro304->id,
            'amount' => '8000000.00',
            'description' => 'Penyaluran Beasiswa',
        ], $this->operator);
        $realSvc->submit($realDraft->id, $this->operator);
        $real = $realSvc->approveAndPost($realDraft->id, $this->approver);

        // 4. Return 1M unused disbursement
        $retSvc = app(FundReturnService::class);
        $retDraft = $retSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $alloc->id,
            'fund_realization_id' => $real->id,
            'return_date' => '2026-03-09',
            'bank_account_id' => $this->giro304->id,
            'amount' => '1000000.00',
            'reason' => 'Sisa LPJ dikembalikan',
        ], $this->operator);
        $retSvc->submit($retDraft->id, $this->operator);
        $retSvc->approveAndPost($retDraft->id, $this->approver);

        // Net Restricted 21xx = 20M - 8M + 1M = 13,000,000.00 (Committed = 5M, Available = 8M)
        $filter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodMar->id]);
        $fundRpt = app(FundAllocationReportService::class)->generate($filter, [], $this->viewer);
        $rcb = app(RealCashBreakdownReportService::class)->generate($filter, $this->viewer);
        $cf = app(CashFlowReportService::class)->generate($filter, $this->viewer);
        $bs = app(BalanceSheetReportService::class)->generate($filter, $this->viewer);

        $this->assertSame('BALANCED', $fundRpt['reconciliation_status']);
        $this->assertSame('13000000.00', $fundRpt['summary']['gl_carrying_balance']);
        $this->assertSame('5000000.00', $fundRpt['summary']['committed']);
        $this->assertSame('8000000.00', $fundRpt['summary']['available_balance']);
        $this->assertSame('13000000.00', $rcb['summary']['total_restricted_funds_21xx']);
        $this->assertSame('0.00', $rcb['summary']['total_unrestricted_cash']);
        $this->assertSame('13000000.00', $cf['sections']['restricted_fund_flows']['total']);
        $this->assertSame('13000000.00', $bs['liabilities']['restricted_funds']['subtotal']);
    }

    public function test_scenario_06_inter_account_transfer_net_zero_org_wide_and_signed_per_bank(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        $this->postEntry('2026-03-02', JournalEntry::TYPE_RECEIPT, 'SEED-308', 'Saldo Masuk Giro 308', [
            ['account_id' => $this->acc1120->id, 'debit' => '25000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '25000000.00'],
        ]);

        // Transfer 9,000,000.00 from Giro 308 (1120) -> Giro 304 (1130)
        $this->postEntry('2026-03-06', JournalEntry::TYPE_ADJUSTMENT, 'TRF-308-304', 'Pemindahan Dana Operasional', [
            ['account_id' => $this->acc1130->id, 'debit' => '9000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '9000000.00', 'bank_account_id' => $this->giro308->id],
        ]);

        $orgFilter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodMar->id]);
        $cfOrg = app(CashFlowReportService::class)->generate($orgFilter, $this->viewer);
        $this->assertSame('0.00', $cfOrg['summary']['transfer_net']);
        $this->assertSame('25000000.00', $cfOrg['summary']['gl_ending_cash_balance']);
        $this->assertTrue($cfOrg['summary']['is_reconciled_to_gl']);

        // Single-bank filter on Giro 308 shows -9,000,000.00 transfer outflow -> ending 16M
        $bank308Filter = ReportFilterDTO::fromArray($this->org->id, [
            'fiscal_period_id' => $this->periodMar->id,
            'bank_account_id' => $this->giro308->id,
        ]);
        $cf308 = app(CashFlowReportService::class)->generate($bank308Filter, $this->viewer);
        $this->assertSame('-9000000.00', $cf308['summary']['transfer_net']);
        $this->assertSame('16000000.00', $cf308['summary']['gl_ending_cash_balance']);
        $this->assertTrue($cf308['summary']['is_reconciled_to_gl']);
    }

    public function test_scenario_07_bank_reconciliation_with_fee_adjustment_syncs_bank_book_and_summary(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        $this->postEntry('2026-03-04', JournalEntry::TYPE_RECEIPT, 'REC-GG07', 'Setoran Iuran', [
            ['account_id' => $this->acc1120->id, 'debit' => '10000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '10000000.00'],
        ]);

        $import = BankImport::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro308->id,
            'filename' => 'gg07.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('gg07-', true)),
            'status' => 'done',
            'imported_by' => $this->admin->id,
        ]);
        BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro308->id,
            'bank_import_id' => $import->id,
            'transaction_date' => '2026-03-04',
            'value_date' => '2026-03-04',
            'direction' => BankTransactionDirection::IN,
            'amount' => '10000000.00',
            'balance_after' => '10000000.00',
            'description' => 'SETORAN IURAN',
            'reference_number' => 'REC-GG07',
            'fingerprint' => hash('sha256', uniqid('gg07-b1-', true)),
        ]);
        $feeRow = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro308->id,
            'bank_import_id' => $import->id,
            'transaction_date' => '2026-03-28',
            'value_date' => '2026-03-28',
            'direction' => BankTransactionDirection::OUT,
            'amount' => '25000.00',
            'balance_after' => '9975000.00',
            'description' => 'BIAYA ADM BANK',
            'reference_number' => 'ADM-0328',
            'fingerprint' => hash('sha256', uniqid('gg07-b2-', true)),
        ]);

        $reconSvc = app(ReconciliationSessionService::class);
        $session = $reconSvc->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconciler);

        app(ReconciliationMatchingEngine::class)->runAutoMatch($session->id, $this->reconciler);

        $excSvc = app(ReconciliationExceptionService::class);
        $excItem = $excSvc->addException($session->id, [
            'bank_transaction_id' => $feeRow->id,
            'item_type' => ReconciliationItemType::BANK_FEE_UNRECORDED->value,
            'evidence' => 'Biaya admin rekening koran Maret 2026',
        ], $this->reconciler);
        $approvedItem = $excSvc->approveException($session->id, $excItem->id, $this->approver);
        $excSvc->postAdjustmentJournal($session->id, $approvedItem->id, $this->approver, [
            'counter_account_id' => $this->acc5300->id,
        ]);

        $reconSvc->submit($session->id, $this->reconciler);
        $reconSvc->approveAndFinalize($session->id, $this->approver);

        $filter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodMar->id]);
        $bankBook = app(BankBookReportService::class)->generate($filter, $this->viewer);
        $reconSum = app(BankReconciliationSummaryService::class)->generate($filter, [], $this->viewer);

        $book308 = collect($bankBook['bank_books'])->firstWhere('bank_account.id', $this->giro308->id);
        $this->assertSame('9975000.00', $book308['gl_summary']['closing_balance']);
        $this->assertSame('completed', $book308['statement_summary']['latest_reconciliation']['status']);
        $this->assertSame(1, $reconSum['summary']['completed_count']);
        $this->assertSame(1, $reconSum['summary']['balanced_count']);
    }

    public function test_scenario_08_multi_period_carryover_opening_balances_match_prior_closing(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        // Feb activity
        $this->postEntry('2026-02-15', JournalEntry::TYPE_RECEIPT, 'FEB-01', 'Penerimaan Februari', [
            ['account_id' => $this->acc1110->id, 'debit' => '8000000.00', 'credit' => '0.00', 'bank_account_id' => $this->kasTunai->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '8000000.00'],
        ]);
        // Mar activity
        $this->postEntry('2026-03-10', JournalEntry::TYPE_RECEIPT, 'MAR-01', 'Penerimaan Maret', [
            ['account_id' => $this->acc1110->id, 'debit' => '2000000.00', 'credit' => '0.00', 'bank_account_id' => $this->kasTunai->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '2000000.00'],
        ]);

        $febFilter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodFeb->id]);
        $marFilter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodMar->id]);

        $tbFeb = app(TrialBalanceReportService::class)->generate($febFilter, $this->viewer);
        $tbMar = app(TrialBalanceReportService::class)->generate($marFilter, $this->viewer);
        $cfMar = app(CashFlowReportService::class)->generate($marFilter, $this->viewer);

        $row1110Feb = collect($tbFeb['rows'])->firstWhere('account_id', $this->acc1110->id);
        $row1110Mar = collect($tbMar['rows'])->firstWhere('account_id', $this->acc1110->id);

        $this->assertSame($row1110Feb['ending_debit'], $row1110Mar['opening_debit']);
        $this->assertSame('8000000.00', $row1110Mar['opening_debit']);
        $this->assertSame('10000000.00', $row1110Mar['ending_debit']);
        $this->assertSame('8000000.00', $cfMar['summary']['opening_cash_balance']);
        $this->assertSame('10000000.00', $cfMar['summary']['gl_ending_cash_balance']);
    }

    public function test_scenario_09_four_level_forensic_drill_down_and_official_pdf_xlsx_exports(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        $import = BankImport::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro308->id,
            'filename' => 'gg09-statement.xlsx',
            'format' => 'xlsx',
            'file_hash' => hash('sha256', uniqid('gg09-', true)),
            'status' => 'done',
            'imported_by' => $this->admin->id,
        ]);
        $raw = BankRawSource::create([
            'organization_id' => $this->org->id,
            'bank_import_id' => $import->id,
            'bank_account_id' => $this->giro308->id,
            'source_file' => 'gg09-statement.xlsx',
            'source_sheet' => 'MAR_2026',
            'source_row' => 22,
            'raw_data' => ['uraian' => 'IURAN GOLDEN GATE', 'nominal' => '14500000.00'],
            'row_fingerprint' => hash('sha256', uniqid('gg09-raw-', true)),
            'status' => BankRawSource::STATUS_NORMALIZED,
        ]);
        $btx = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro308->id,
            'bank_import_id' => $import->id,
            'raw_source_id' => $raw->id,
            'row_sequence' => 22,
            'transaction_date' => '2026-03-11',
            'value_date' => '2026-03-11',
            'direction' => BankTransactionDirection::IN,
            'amount' => '14500000.00',
            'description' => 'IURAN GOLDEN GATE',
            'reference_number' => 'GG09-REF',
            'fingerprint' => hash('sha256', uniqid('gg09-btx-', true)),
            'classification_status' => ClassificationStatus::APPROVED,
        ]);
        $bt = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'transaction_number' => 'BT-2026-00099',
            'bank_transaction_id' => $btx->id,
            'fiscal_period_id' => $this->periodMar->id,
            'transaction_date' => '2026-03-11',
            'value_date' => '2026-03-11',
            'transaction_type' => 'DIRECT_INCOME',
            'direction' => 'IN',
            'amount' => '14500000.00',
            'target_account_id' => $this->acc4100->id,
            'classification_status' => ClassificationStatus::APPROVED,
            'description' => 'Iuran Golden Gate 09',
            'status' => 'approved',
        ]);
        $btx->update(['business_transaction_id' => $bt->id]);

        app(JournalDraftGenerator::class)->generate($bt->fresh(), $this->operator);
        $postRes = app(BusinessTransactionPostingCoordinator::class)->approveAndPost($bt->fresh(), $this->approver);
        $je = $postRes['journal_entry'];

        $filter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodMar->id]);
        $drill = app(ReportDrillDownService::class)->drillDown($filter, ReportDrillDownService::TARGET_JOURNAL_ENTRY, $je->id, $this->viewer);
        $this->assertSame('BT-2026-00099', $drill['evidence_chain'][0]['business_transaction']['transaction_number']);
        $this->assertSame('GG09-REF', $drill['evidence_chain'][0]['bank_transaction']['reference_number']);
        $this->assertSame(22, $drill['evidence_chain'][0]['raw_source']['source_row']);

        $exportSvc = app(ReportExportService::class);
        $xlsx = $exportSvc->export(ReportType::BALANCE_SHEET, $filter, 'xlsx', [], $this->viewer);
        $pdf = $exportSvc->export(ReportType::BALANCE_SHEET, $filter, 'pdf', [], $this->viewer);

        $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gg09-'.uniqid().'.xlsx';
        file_put_contents($tmp, $xlsx['content']);
        try {
            $ss = IOFactory::load($tmp);
            $this->assertNotEmpty($ss->getActiveSheet()->toArray());
            $ss->disconnectWorksheets();
        } finally {
            @unlink($tmp);
        }

        $this->assertStringStartsWith('%PDF-1.', $pdf['content']);
        $this->assertSame(2, AuditLog::where('organization_id', $this->org->id)->where('action', 'REPORT_EXPORTED')->count());
    }

    public function test_scenario_10_complete_twelve_report_cross_tie_out_and_dashboard_health_gate(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        // Combine Operating, Fund, Receivable, and Cash transactions
        $this->postEntry('2026-03-01', JournalEntry::TYPE_RECEIPT, 'GG10-KAS', 'Kas Tunai Masuk', [
            ['account_id' => $this->acc1110->id, 'debit' => '5000000.00', 'credit' => '0.00', 'bank_account_id' => $this->kasTunai->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '5000000.00'],
        ]);
        $this->postEntry('2026-03-02', JournalEntry::TYPE_RECEIPT, 'GG10-UNP', 'Titipan 2200', [
            ['account_id' => $this->acc1120->id, 'debit' => '2500000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc2200->id, 'debit' => '0.00', 'credit' => '2500000.00'],
        ]);

        $allocSvc = app(FundAllocationService::class);
        $allocDraft = $allocSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $this->fundAbadi->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '12000000.00',
            'description' => 'Dana Terikat GG10',
        ], $this->operator);
        $allocSvc->submit($allocDraft->id, $this->operator);
        $allocSvc->approveAndPost($allocDraft->id, $this->approver);

        $bt = $this->createBillingType('SPP-GG10');
        $invDraft = app(InvoiceService::class)->createDraft(new CreateInvoiceDTO(
            organizationId: $this->org->id,
            counterpartyId: $this->school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-06',
            dueDate: '2026-03-28',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($bt->id, null, 'SPP GG10', 1, '3500000.00')],
            bankAccountId: $this->giro308->id
        ), $this->operator);
        $invSub = app(InvoiceService::class)->submitForApproval($invDraft, $this->operator);
        $invApp = app(InvoiceService::class)->approve($invSub, $this->approver);
        app(InvoiceService::class)->issue($invApp, $this->approver);

        $filter = ReportFilterDTO::fromArray($this->org->id, ['fiscal_period_id' => $this->periodMar->id]);

        $dash = app(DashboardReportService::class)->generate($filter, $this->viewer);
        $bb = app(BankBookReportService::class)->generate($filter, $this->viewer);
        $gj = app(GeneralJournalReportService::class)->generate($filter, $this->viewer);
        $gl = app(GeneralLedgerReportService::class)->generate($filter, $this->viewer);
        $tb = app(TrialBalanceReportService::class)->generate($filter, $this->viewer);
        $rec = app(ReceivableSummaryReportService::class)->generateSummary($filter, [], $this->viewer);
        $aging = app(ReceivableSummaryReportService::class)->generateAging($filter, [], $this->viewer);
        $fund = app(FundAllocationReportService::class)->generate($filter, [], $this->viewer);
        $bs = app(BalanceSheetReportService::class)->generate($filter, $this->viewer);
        $cf = app(CashFlowReportService::class)->generate($filter, $this->viewer);
        $rcb = app(RealCashBreakdownReportService::class)->generate($filter, $this->viewer);

        // Cross-report exact 2-decimal tie-out (RSK-P13)
        // Total Cash 11xx = 5M + 2.5M + 12M = 19,500,000.00
        $expectedCash = '19500000.00';
        $this->assertSame($expectedCash, $dash['cash_position']['total_cash_and_bank_gl']);
        $this->assertSame($expectedCash, $rcb['summary']['total_cash_and_bank_gl']);
        $this->assertSame($expectedCash, $bs['assets']['cash_and_bank']['subtotal']);
        $this->assertSame($expectedCash, $bb['summary']['total_closing_balance']);
        $this->assertSame($expectedCash, $cf['summary']['gl_ending_cash_balance']);

        // Restricted Funds 21xx = 12,000,000.00
        $this->assertSame('12000000.00', $dash['cash_position']['total_restricted_funds_21xx']);
        $this->assertSame('12000000.00', $fund['summary']['gl_carrying_balance']);
        $this->assertSame('12000000.00', $bs['liabilities']['restricted_funds']['subtotal']);

        // Receivables 1210 = 3,500,000.00
        $this->assertSame('3500000.00', $dash['receivables_kpi']['total_outstanding_amount']);
        $this->assertSame('3500000.00', $rec['summary']['total_outstanding']);
        $this->assertSame('3500000.00', $aging['summary']['total_outstanding']);
        $this->assertSame('3500000.00', $bs['assets']['receivables']['subtotal']);

        // Unrestricted Cash = 19.5M - 12M - 2.5M = 5,000,000.00
        $this->assertSame('5000000.00', $rcb['summary']['total_unrestricted_cash']);
        $this->assertTrue($gj['summary']['is_balanced']);
        $this->assertTrue($gl['summary']['is_balanced']);
        $this->assertTrue($tb['summary']['is_balanced']);
        $this->assertTrue($bs['summary']['is_balanced']);
        $this->assertTrue($dash['integrity_status']['all_ledgers_healthy']);
        $this->assertStringNotContainsStringIgnoringCase('RINCIAN MAKMUR', json_encode($dash));
    }

    private function account(string $code): Account
    {
        return Account::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', $code)
            ->firstOrFail();
    }

    private function createBillingType(string $code): BillingType
    {
        return BillingType::create([
            'organization_id' => $this->org->id,
            'code' => $code,
            'name' => 'Iuran '.$code,
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $this->acc4100->id,
            'receivable_account_id' => $this->acc1210->id,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function postEntry(string $date, string $type, string $ref, string $desc, array $lines): JournalEntry
    {
        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $date,
            'entry_type' => $type,
            'reference' => $ref,
            'description' => $desc,
            'lines' => $lines,
        ], $this->admin);

        return $this->journalPostingService->post($draft, $this->approver);
    }

    private function createUser(string $email, string $roleName): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password123'),
            'organization_id' => $this->org->id,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
