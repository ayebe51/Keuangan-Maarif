<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\BusinessTransactionPostingCoordinator;
use App\Domain\Accounting\Services\JournalDraftGenerator;
use App\Domain\Accounting\Services\JournalPostingService;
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
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Exceptions\InvalidReportFilterException;
use App\Domain\Report\Services\DashboardReportService;
use App\Domain\Report\Services\ReportDrillDownService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

class ReportDashboardAndDrillDownTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $operatorA;

    private User $reconcilerA;

    private User $approverA;

    private User $viewerA;

    private Account $acc1120;

    private Account $acc1130;

    private Account $acc1210;

    private Account $acc2200;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private Fund $fundAbadi;

    private FiscalPeriod $periodMar;

    private JournalPostingService $journalPostingService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::create([
            'code' => 'ORG-B-P115',
            'name' => 'Tenant B Isolation P11.5',
            'is_active' => true,
        ]);

        $this->adminA = $this->createUser('admin-p115@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUser('op-p115@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->reconcilerA = $this->createUser('rec-p115@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approverA = $this->createUser('app-p115@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('view-p115@test.org', Role::REPORT_VIEWER, $this->orgA->id);

        $this->acc1120 = $this->account('1120');
        $this->acc1130 = $this->account('1130');
        $this->acc1210 = $this->account('1210');
        $this->acc2200 = $this->account('2200');
        $this->acc4100 = $this->account('4100');
        $this->acc5100 = $this->account('5100');

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '010601003863308')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '010601002332304')->firstOrFail();
        $this->fundAbadi = Fund::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', 'DANA-ABADI')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

        $this->journalPostingService = app(JournalPostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_executive_dashboard_and_four_level_forensic_drill_down_trace_correctly(): void
    {
        TenantContext::setTenantId((int) $this->orgA->id);

        // 1. BankImport -> BankRawSource -> BankTransaction -> BusinessTransaction -> Posted JournalEntry (Giro 308: +15,000,000.00)
        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'filename' => 'rekening-koran-mar-2026.xlsx',
            'format' => 'xlsx',
            'file_hash' => hash('sha256', uniqid('p115-file-', true)),
            'status' => 'done',
            'imported_by' => $this->adminA->id,
        ]);

        $rawSource = BankRawSource::create([
            'organization_id' => $this->orgA->id,
            'bank_import_id' => $import->id,
            'bank_account_id' => $this->giro308->id,
            'source_file' => 'rekening-koran-mar-2026.xlsx',
            'source_sheet' => 'BRI_308',
            'source_row' => 14,
            'raw_data' => [
                'tanggal' => '2026-03-04',
                'uraian' => 'SETORAN IURAN MADRASAH ALIYAH',
                'kredit' => '15000000.00',
            ],
            'row_fingerprint' => hash('sha256', uniqid('p115-raw-', true)),
            'status' => BankRawSource::STATUS_NORMALIZED,
        ]);

        $btx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'bank_import_id' => $import->id,
            'raw_source_id' => $rawSource->id,
            'row_sequence' => 14,
            'transaction_date' => '2026-03-04',
            'value_date' => '2026-03-04',
            'direction' => BankTransactionDirection::IN,
            'amount' => '15000000.00',
            'balance_after' => '15000000.00',
            'description' => 'SETORAN IURAN MADRASAH ALIYAH',
            'reference_number' => 'REF-MA-014',
            'fingerprint' => hash('sha256', uniqid('p115-btx-', true)),
            'classification_status' => ClassificationStatus::APPROVED,
        ]);

        $bt = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'transaction_number' => 'BT-2026-00014',
            'bank_transaction_id' => $btx->id,
            'fiscal_period_id' => $this->periodMar->id,
            'transaction_date' => '2026-03-04',
            'value_date' => '2026-03-04',
            'transaction_type' => 'DIRECT_INCOME',
            'direction' => 'IN',
            'amount' => '15000000.00',
            'target_account_id' => $this->acc4100->id,
            'classification_status' => ClassificationStatus::APPROVED,
            'description' => 'Pendapatan Iuran MA Negeri Cilacap',
            'status' => 'approved',
        ]);
        $btx->update(['business_transaction_id' => $bt->id]);

        app(JournalDraftGenerator::class)->generate($bt->fresh(), $this->operatorA);
        $postResult = app(BusinessTransactionPostingCoordinator::class)->approveAndPost(
            $bt->fresh(),
            $this->approverA
        );
        /** @var JournalEntry $postedIncomeJe */
        $postedIncomeJe = $postResult['journal_entry'];

        // 2. Reconciliation on Giro 308
        $reconSession = app(ReconciliationSessionService::class)->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);
        app(ReconciliationMatchingEngine::class)->runAutoMatch($reconSession->id, $this->reconcilerA);
        app(ReconciliationSessionService::class)->submit($reconSession->id, $this->reconcilerA);
        app(ReconciliationSessionService::class)->approveAndFinalize($reconSession->id, $this->approverA);

        // 3. Unclassified bank row (counted in operational_queues, not in GL)
        BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro304->id,
            'bank_import_id' => $import->id,
            'transaction_date' => '2026-03-10',
            'value_date' => '2026-03-10',
            'direction' => BankTransactionDirection::IN,
            'amount' => '750000.00',
            'description' => 'MUTASI BELUM DIKLASIFIKASI',
            'reference_number' => 'REF-UNCL-01',
            'fingerprint' => hash('sha256', uniqid('p115-uncl-', true)),
            'classification_status' => ClassificationStatus::UNCLASSIFIED,
        ]);

        // 4. Restricted Fund Allocation on Giro 304 (+10,000,000.00)
        $allocService = app(FundAllocationService::class);
        $allocDraft = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAbadi->id,
            'allocation_date' => '2026-03-11',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '10000000.00',
            'description' => 'Alokasi Dana Abadi P11.5',
        ], $this->operatorA);
        $allocService->submit($allocDraft->id, $this->operatorA);
        $allocService->approveAndPost($allocDraft->id, $this->approverA);

        // 5. Operating Expense (-2,500,000.00 on Giro 308) + Reversible Expense (+500,000 / -500,000 net 0)
        $this->postEntry('2026-03-12', JournalEntry::TYPE_PAYMENT, 'EXP-308-01', 'Beban ATK Kantor', [
            ['account_id' => $this->acc5100->id, 'debit' => '2500000.00', 'credit' => '0.00'],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '2500000.00', 'bank_account_id' => $this->giro308->id],
        ]);
        $toReverseJe = $this->postEntry('2026-03-13', JournalEntry::TYPE_PAYMENT, 'EXP-308-REV', 'Koreksi Salah Input', [
            ['account_id' => $this->acc5100->id, 'debit' => '500000.00', 'credit' => '0.00'],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '500000.00', 'bank_account_id' => $this->giro308->id],
        ]);
        $reversalJe = $this->journalPostingService->reverse($toReverseJe, $this->approverA, '2026-03-13', 'Koreksi');

        // 6. Receivable Invoice (1210: 4,000,000.00)
        $school = Counterparty::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('role', Counterparty::ROLE_SCHOOL)->firstOrFail();
        $billingType = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'SPP-P115',
            'name' => 'Iuran Bulanan P115',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $this->acc4100->id,
            'receivable_account_id' => $this->acc1210->id,
            'is_active' => true,
            'created_by' => $this->adminA->id,
        ]);
        $invDraft = app(InvoiceService::class)->createDraft(new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-15',
            dueDate: '2026-03-31',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($billingType->id, null, 'SPP Maret P115', 1, '4000000.00')],
            bankAccountId: $this->giro308->id
        ), $this->operatorA);
        $invSub = app(InvoiceService::class)->submitForApproval($invDraft, $this->operatorA);
        $invApp = app(InvoiceService::class)->approve($invSub, $this->approverA);
        $issuedInvoice = app(InvoiceService::class)->issue($invApp, $this->approverA);

        // 7. DRAFT journal entry (MUST NOT contaminate financial KPIs or account drill-down!)
        $draftJe = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-20',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'DRAFT-NOISE-999',
            'description' => 'Draft tidak boleh tampil',
            'lines' => [
                ['account_id' => $this->acc1120->id, 'debit' => '99999999.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '99999999.00'],
            ],
        ], $this->adminA);

        // --- ASSERT #1 DASHBOARD ---
        $filterMar = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);
        $dashboard = app(DashboardReportService::class)->generate($filterMar, $this->viewerA);

        $this->assertSame('dashboard', $dashboard['report_type']);
        // Cash: Giro 308 (15M - 2.5M = 12.5M) + Giro 304 (10M) = 22.5M
        $this->assertSame('22500000.00', $dashboard['cash_position']['total_cash_and_bank_gl']);
        $this->assertSame('10000000.00', $dashboard['cash_position']['total_restricted_funds_21xx']);
        $this->assertSame('10000000.00', $dashboard['cash_position']['active_program_restricted_funds_21xx']);
        $this->assertSame('0.00', $dashboard['cash_position']['historical_restricted_funds_21xx']);
        $this->assertSame('12500000.00', $dashboard['cash_position']['total_unrestricted_cash']);
        $this->assertSame('12500000.00', $dashboard['cash_position']['spendable_free_cash']);
        $this->assertSame('12500000.00', $dashboard['cash_position']['cash_after_active_programs']);
        $this->assertSame('SURPLUS_AVAILABLE', $dashboard['cash_position']['liquidity_status']);
        $this->assertFalse($dashboard['cash_position']['is_bank_filtered']);
        $this->assertTrue($dashboard['cash_position']['is_tied_to_gl']);

        // Assets: 22.5M Cash + 4M AR = 26.5M; Liabilities: 10M Fund; Revenue: 15M + 4M = 19M; Expense: 2.5M; Surplus: 16.5M
        $this->assertSame('26500000.00', $dashboard['financial_position']['total_assets']);
        $this->assertSame('10000000.00', $dashboard['financial_position']['total_liabilities']);
        $this->assertSame('19000000.00', $dashboard['financial_position']['cumulative_revenue']);
        $this->assertSame('2500000.00', $dashboard['financial_position']['cumulative_expense']);
        $this->assertSame('16500000.00', $dashboard['financial_position']['cumulative_surplus_deficit']);
        $this->assertTrue($dashboard['financial_position']['is_balanced']);

        $this->assertSame('19000000.00', $dashboard['period_performance']['period_revenue']);
        $this->assertSame('2500000.00', $dashboard['period_performance']['period_expense']);
        $this->assertSame('16500000.00', $dashboard['period_performance']['period_surplus_deficit']);

        $this->assertSame(1, $dashboard['receivables_kpi']['total_receivables_count']);
        $this->assertSame('4000000.00', $dashboard['receivables_kpi']['total_outstanding_amount']);
        $this->assertSame('BALANCED', $dashboard['receivables_kpi']['reconciliation_status']);

        $this->assertSame(1, $dashboard['reconciliation_kpi']['completed_count']);
        $this->assertSame(1, $dashboard['operational_queues']['unclassified_bank_transactions_count']);
        $this->assertSame(1, $dashboard['operational_queues']['draft_journal_entries_count']);

        $this->assertTrue($dashboard['integrity_status']['all_ledgers_healthy']);
        $this->assertStringNotContainsStringIgnoringCase('RINCIAN MAKMUR', json_encode($dashboard));
        $this->assertStringNotContainsString('DRAFT-NOISE-999', json_encode($dashboard));

        // --- ASSERT #2 DRILL-DOWN: ACCOUNT (1120) -> JOURNAL -> BT -> BANK_TX -> RAW_SOURCE ---
        $drillService = app(ReportDrillDownService::class);
        $accDrill = $drillService->drillDown($filterMar, ReportDrillDownService::TARGET_ACCOUNT, $this->acc1120->id, $this->viewerA);

        $this->assertSame('12500000.00', $accDrill['account']['ending_balance']);
        $this->assertSame(4, $accDrill['movements_count']); // 1 income + 1 exp + 1 reversed + 1 reversal (DRAFT excluded!)
        $firstMovement = $accDrill['movements'][0];
        $this->assertSame($postedIncomeJe->id, $firstMovement['journal_entry']['id']);
        $this->assertSame('BT-2026-00014', $firstMovement['evidence_chain'][0]['business_transaction']['transaction_number']);
        $this->assertSame('REF-MA-014', $firstMovement['evidence_chain'][0]['bank_transaction']['reference_number']);
        $this->assertSame(14, $firstMovement['evidence_chain'][0]['raw_source']['source_row']);
        $this->assertSame('BRI_308', $firstMovement['evidence_chain'][0]['raw_source']['source_sheet']);

        // --- ASSERT #3 DRILL-DOWN: JOURNAL_ENTRY (normal + reversal chain) & JOURNAL_LINE ---
        $jeDrill = $drillService->drillDown($filterMar, ReportDrillDownService::TARGET_JOURNAL_ENTRY, $postedIncomeJe->id, $this->viewerA);
        $this->assertTrue($jeDrill['journal_entry']['is_balanced']);
        $this->assertSame('rekening-koran-mar-2026.xlsx', $jeDrill['evidence_chain'][0]['raw_source']['source_file']);

        $revOrigDrill = $drillService->drillDown($filterMar, ReportDrillDownService::TARGET_JOURNAL_ENTRY, $toReverseJe->id, $this->viewerA);
        $this->assertSame($reversalJe->id, $revOrigDrill['journal_entry']['reversed_by']['id']);
        $revEntryDrill = $drillService->drillDown($filterMar, ReportDrillDownService::TARGET_JOURNAL_ENTRY, $reversalJe->id, $this->viewerA);
        $this->assertSame($toReverseJe->id, $revEntryDrill['journal_entry']['reversed_entry']['id']);

        $firstLineId = (int) $postedIncomeJe->lines()->firstOrFail()->id;
        $jlDrill = $drillService->drillDown($filterMar, ReportDrillDownService::TARGET_JOURNAL_LINE, $firstLineId, $this->viewerA);
        $this->assertSame($firstLineId, $jlDrill['focused_line']['id']);
        $this->assertCount(2, $jlDrill['sibling_lines']);

        // --- ASSERT #4 DRILL-DOWN: BANK_TRANSACTION ---
        $btxDrill = $drillService->drillDown($filterMar, ReportDrillDownService::TARGET_BANK_TRANSACTION, $btx->id, $this->viewerA);
        $this->assertSame('reconciled', $btxDrill['bank_transaction']['reconciliation_status']);
        $this->assertSame('rekening-koran-mar-2026.xlsx', $btxDrill['raw_source']['source_file']);
        $this->assertSame('BT-2026-00014', $btxDrill['business_transaction']['transaction_number']);
        $this->assertCount(1, $btxDrill['journal_entries']);
        $this->assertCount(1, $btxDrill['reconciliation_items']);

        // --- ASSERT #5 DRILL-DOWN: FUND ---
        $fundDrill = $drillService->drillDown($filterMar, ReportDrillDownService::TARGET_FUND, $this->fundAbadi->id, $this->viewerA);
        $this->assertSame('10000000.00', $fundDrill['position_summary']['gl_carrying_balance']);
        $this->assertSame(1, $fundDrill['movements_count']);
        $this->assertSame('fund_allocation', $fundDrill['movements'][0]['evidence_chain'][0]['source_type']);

        // --- ASSERT #6 DRILL-DOWN: RECEIVABLE ---
        $recDrill = $drillService->drillDown($filterMar, ReportDrillDownService::TARGET_RECEIVABLE, $issuedInvoice->id, $this->viewerA);
        $this->assertSame('4000000.00', $recDrill['receivable']['outstanding_amount']);
        $this->assertCount(1, $recDrill['items']);
        $this->assertSame('receivable', $recDrill['receivable']['evidence_chain'][0]['source_type']);

        // --- ASSERT #7 DRAFT JOURNAL REJECTED IN DIRECT DRILL-DOWN ---
        try {
            $drillService->drillDown($filterMar, ReportDrillDownService::TARGET_JOURNAL_ENTRY, $draftJe->id, $this->viewerA);
            $this->fail('Expected InvalidReportFilterException for draft journal drill-down.');
        } catch (InvalidReportFilterException $e) {
            $this->assertStringContainsString('draft', strtolower($e->getMessage()));
        }
    }

    public function test_drill_down_enforces_strict_cross_tenant_isolation_and_validates_inputs(): void
    {
        TenantContext::setTenantId((int) $this->orgB->id);
        $accB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '1120-B',
            'name' => 'Bank Org B',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $accRevB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '4100-B',
            'name' => 'Rev Org B',
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $bankB = BankAccount::create([
            'organization_id' => $this->orgB->id,
            'account_name' => 'Bank B',
            'bank_name' => 'BRI',
            'account_number' => '9999-B-01',
            'account_id' => $accB->id,
            'is_active' => true,
        ]);
        $btxB = BankTransaction::create([
            'organization_id' => $this->orgB->id,
            'bank_account_id' => $bankB->id,
            'transaction_date' => '2026-03-05',
            'value_date' => '2026-03-05',
            'direction' => BankTransactionDirection::IN,
            'amount' => '1000000.00',
            'description' => 'Org B secret',
            'reference_number' => 'B-SEC-1',
            'fingerprint' => hash('sha256', uniqid('b-sec-', true)),
        ]);

        $adminB = $this->createUser('admin-b-p115@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);
        $approverB = $this->createUser('app-b-p115@test.org', Role::APPROVER, $this->orgB->id);
        $periodB = FiscalPeriod::create([
            'organization_id' => $this->orgB->id,
            'code' => '2026-03',
            'name' => 'Maret 2026 B',
            'fiscal_year' => 2026,
            'period_number' => 3,
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);

        $accFundB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '2110',
            'name' => 'Dana Terikat B',
            'account_type' => Account::TYPE_LIABILITY,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $fundB = Fund::create([
            'organization_id' => $this->orgB->id,
            'code' => 'FUND-B-01',
            'name' => 'Dana Org B',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $accFundB->id,
            'status' => Fund::STATUS_ACTIVE,
            'is_active' => true,
        ]);
        $cpB = Counterparty::create([
            'organization_id' => $this->orgB->id,
            'code' => 'MAD-B-01',
            'name' => 'Madrasah Org B',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);
        $recB = Receivable::create([
            'organization_id' => $this->orgB->id,
            'fiscal_period_id' => $periodB->id,
            'counterparty_id' => $cpB->id,
            'receivable_number' => 'INV-B-001',
            'receivable_type' => 'school_fee',
            'billing_period' => '2026-03',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '1000000.00',
            'discount_amount' => '0.00',
            'original_amount' => '1000000.00',
            'paid_amount' => '0.00',
            'waived_amount' => '0.00',
            'outstanding_amount' => '1000000.00',
            'status' => InvoiceStatus::ISSUED,
            'created_by' => $adminB->id,
        ]);

        $draftB = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgB->id,
            'entry_date' => '2026-03-05',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'B-JE-01',
            'description' => 'Org B JE',
            'lines' => [
                ['account_id' => $accB->id, 'debit' => '1000000.00', 'credit' => '0.00', 'bank_account_id' => $bankB->id],
                ['account_id' => $accRevB->id, 'debit' => '0.00', 'credit' => '1000000.00'],
            ],
        ], $adminB);
        $postedB = $this->journalPostingService->post($draftB, $approverB);
        $lineBId = (int) $postedB->lines()->firstOrFail()->id;

        // Switch back to Org A and attempt cross-tenant drill-down on every target type
        TenantContext::setTenantId((int) $this->orgA->id);
        $filterA = ReportFilterDTO::fromArray($this->orgA->id, ['as_of_date' => '2026-03-31']);
        $drillService = app(ReportDrillDownService::class);

        $crossTargets = [
            [ReportDrillDownService::TARGET_ACCOUNT, $accB->id],
            [ReportDrillDownService::TARGET_JOURNAL_ENTRY, $postedB->id],
            [ReportDrillDownService::TARGET_JOURNAL_LINE, $lineBId],
            [ReportDrillDownService::TARGET_BANK_TRANSACTION, $btxB->id],
            [ReportDrillDownService::TARGET_FUND, $fundB->id],
            [ReportDrillDownService::TARGET_RECEIVABLE, $recB->id],
        ];

        foreach ($crossTargets as [$type, $id]) {
            try {
                $drillService->drillDown($filterA, $type, $id, $this->viewerA);
                $this->fail("Expected CrossTenantViolationException for {$type} #{$id}.");
            } catch (CrossTenantViolationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        // Invalid target_type
        $this->expectException(InvalidReportFilterException::class);
        $drillService->drillDown($filterA, 'unknown_type', 1, $this->viewerA);
    }

    public function test_dashboard_cash_bridge_separates_historical_funds_active_deficit_and_bank_filter(): void
    {
        TenantContext::setTenantId((int) $this->orgA->id);

        $acc2150 = $this->account('2150');
        $acc3100 = $this->account('3100');

        // 1. Seed 10M cash receipt on Giro 308 (+10M Cash)
        $this->postEntry('2026-03-05', JournalEntry::TYPE_RECEIPT, 'INC-BR-01', 'Penerimaan Operasional', [
            ['account_id' => $this->acc1120->id, 'debit' => '10000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '10000000.00'],
        ]);

        // 2. Active Fund Allocation on Giro 304: +5M Cash, +5M Restricted Active 21xx (Total Cash = 15M)
        $allocService = app(FundAllocationService::class);
        $activeAlloc = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAbadi->id,
            'allocation_date' => '2026-03-06',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '5000000.00',
            'description' => 'Alokasi Program Aktif',
        ], $this->operatorA);
        $allocService->submit($activeAlloc->id, $this->operatorA);
        $allocService->approveAndPost($activeAlloc->id, $this->approverA);

        // 3. Historical Fund FND-HIST-BRIVA: +20M Earmark via Opening Balance 3100 (non-cash historical obligation)
        $histFund = Fund::create([
            'organization_id' => $this->orgA->id,
            'code' => 'FND-HIST-BRIVA',
            'name' => 'Akumulasi Historis BRIVA',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $acc2150->id,
            'academic_year' => '2016/2025',
            'legacy_code' => '21xx',
            'status' => 'active',
            'is_active' => true,
            'created_by' => $this->adminA->id,
        ]);

        $histAlloc = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $histFund->id,
            'allocation_date' => '2026-03-06',
            'source_type' => FundAllocation::SOURCE_OPENING_BALANCE,
            'source_account_id' => $acc3100->id,
            'allocated_amount' => '20000000.00',
            'description' => 'Kewajiban Dana Historis 2016-2025',
        ], $this->operatorA);
        $allocService->submit($histAlloc->id, $this->operatorA);
        $allocService->approveAndPost($histAlloc->id, $this->approverA);

        $dashboardService = app(DashboardReportService::class);
        $filterAll = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);
        $coveredActive = $dashboardService->generate($filterAll, $this->viewerA);

        // Cash 15M - Active 5M - Hist 20M = -10M Unrestricted; Cash 15M - Active 5M = +10M After Active Programs
        $this->assertFalse($coveredActive['cash_position']['is_bank_filtered']);
        $this->assertSame('15000000.00', $coveredActive['cash_position']['total_cash_and_bank_gl']);
        $this->assertSame('5000000.00', $coveredActive['cash_position']['active_program_restricted_funds_21xx']);
        $this->assertSame('20000000.00', $coveredActive['cash_position']['historical_restricted_funds_21xx']);
        $this->assertSame('-10000000.00', $coveredActive['cash_position']['total_unrestricted_cash']);
        $this->assertSame('0.00', $coveredActive['cash_position']['spendable_free_cash']);
        $this->assertSame('10000000.00', $coveredActive['cash_position']['cash_after_active_programs']);
        $this->assertSame('COVERED_ACTIVE_ONLY', $coveredActive['cash_position']['liquidity_status']);

        // Single-bank filter guard disables organization-wide AR/Bon bridge
        $filterBank = ReportFilterDTO::fromArray($this->orgA->id, [
            'fiscal_period_id' => $this->periodMar->id,
            'bank_account_id' => $this->giro308->id,
        ]);
        $filtered = $dashboardService->generate($filterBank, $this->viewerA);
        $this->assertTrue($filtered['cash_position']['is_bank_filtered']);
        $this->assertSame('BANK_FILTERED', $filtered['cash_position']['liquidity_status']);
        $this->assertNull($filtered['cash_position']['net_economic_liquidity_with_ar_and_bon']);

        // 4. Escalate active obligation (+12M -> 17M Active > 15M Cash) => TIGHT_DEFICIT
        $tightAlloc = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAbadi->id,
            'allocation_date' => '2026-03-07',
            'source_type' => FundAllocation::SOURCE_OPENING_BALANCE,
            'source_account_id' => $acc3100->id,
            'allocated_amount' => '12000000.00',
            'description' => 'Tambahan Kewajiban Aktif',
        ], $this->operatorA);
        $allocService->submit($tightAlloc->id, $this->operatorA);
        $allocService->approveAndPost($tightAlloc->id, $this->approverA);

        $tightDeficit = $dashboardService->generate($filterAll, $this->viewerA);
        $this->assertSame('-2000000.00', $tightDeficit['cash_position']['cash_after_active_programs']);
        $this->assertSame('0.00', $tightDeficit['cash_position']['spendable_free_cash']);
        $this->assertSame('TIGHT_DEFICIT', $tightDeficit['cash_position']['liquidity_status']);
    }

    public function test_receivable_allocation_drill_down_returns_exact_two_decimal_amount_enforces_isolation_and_is_read_only(): void
    {
        TenantContext::setTenantId((int) $this->orgA->id);

        // 1. Issue an invoice for Org A (Rp 250,000.50) and allocate a verified partial payment of Rp 125,000.50
        $school = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('role', Counterparty::ROLE_SCHOOL)
            ->firstOrFail();

        $billingType = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'SPP-P215A',
            'name' => 'Iuran Bulanan P21.5A',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $this->acc4100->id,
            'receivable_account_id' => $this->acc1210->id,
            'is_active' => true,
            'created_by' => $this->adminA->id,
        ]);

        $invoiceService = app(InvoiceService::class);
        $invDraft = $invoiceService->createDraft(new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-10',
            dueDate: '2026-03-31',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($billingType->id, null, 'SPP Maret P21.5A', 1, '250000.50')],
            bankAccountId: $this->giro308->id
        ), $this->operatorA);
        $invSub = $invoiceService->submitForApproval($invDraft, $this->operatorA);
        $invApp = $invoiceService->approve($invSub, $this->approverA);
        $issuedInvoice = $invoiceService->issue($invApp, $this->approverA);

        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            receiptService: app(PaymentReceiptService::class),
            organizationId: $this->orgA->id,
            bankAccountId: $this->giro308->id,
            amount: '125000.50',
            receiptDate: '2026-03-15',
            actor: $this->operatorA,
            counterpartyId: $school->id,
            description: 'Pembayaran parsial SPP P21.5A',
            payerName: $school->name,
            referenceNumber: 'REF-P215A-001',
        );

        $allocation = app(PaymentAllocationEngine::class)->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $issuedInvoice->id,
            allocationDate: '2026-03-15',
            notes: 'Alokasi parsial presisi 2 desimal',
            allocationAmount: '125000.50',
            allowPartial: true,
        ), $this->approverA);

        $this->assertSame('125000.50', (string) $allocation->amount);
        $this->assertNotNull($allocation->journal_entry_id);

        // Snapshot DB counts before GET drill-down calls to verify strict read-only behavior
        $beforeCounts = [
            'journal_entries' => DB::table('journal_entries')->count(),
            'receivable_allocations' => DB::table('receivable_allocations')->count(),
            'receivables' => DB::table('receivables')->count(),
            'audit_logs' => DB::table('audit_logs')->count(),
        ];

        $filterA = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);
        $drillService = app(ReportDrillDownService::class);

        // 2. Drill-down by journal_entry -> Level 3 domain_record must report exact 125000.50 (NOT 0.00!)
        $jeDrill = $drillService->drillDown(
            $filterA,
            ReportDrillDownService::TARGET_JOURNAL_ENTRY,
            (int) $allocation->journal_entry_id,
            $this->viewerA
        );

        $recAllocEvidence = collect($jeDrill['evidence_chain'])
            ->first(fn (array $node) => ($node['source_type'] ?? null) === 'receivable_allocation');

        $this->assertNotNull($recAllocEvidence, 'Expected receivable_allocation evidence node on settlement journal.');
        $this->assertSame('receivable_allocation', $recAllocEvidence['domain_record']['type']);
        $this->assertSame($allocation->id, $recAllocEvidence['domain_record']['id']);
        $this->assertSame('125000.50', $recAllocEvidence['domain_record']['allocated_amount']);
        $this->assertNotSame('0.00', $recAllocEvidence['domain_record']['allocated_amount']);
        $this->assertSame($issuedInvoice->receivable_number, $recAllocEvidence['domain_record']['receivable_number']);
        $this->assertSame($school->name, $recAllocEvidence['domain_record']['counterparty_name']);

        // 3. Drill-down by receivable -> allocations[] AND nested evidence_chain must both report exact 125000.50
        $recDrill = $drillService->drillDown(
            $filterA,
            ReportDrillDownService::TARGET_RECEIVABLE,
            $issuedInvoice->id,
            $this->viewerA
        );

        $this->assertCount(1, $recDrill['allocations']);
        $this->assertSame($allocation->id, $recDrill['allocations'][0]['id']);
        $this->assertSame('125000.50', $recDrill['allocations'][0]['allocated_amount']);
        $this->assertSame('allocated', $recDrill['allocations'][0]['status']);
        $nestedEvidence = collect($recDrill['allocations'][0]['evidence_chain'])
            ->first(fn (array $node) => ($node['source_type'] ?? null) === 'receivable_allocation');
        $this->assertNotNull($nestedEvidence);
        $this->assertSame('125000.50', $nestedEvidence['domain_record']['allocated_amount']);

        // 4. Drill-down via HTTP GET API endpoint (backward-compatible JSON key `allocated_amount`)
        $httpRes = $this->actingAs($this->viewerA, 'sanctum')
            ->withHeader('X-Organization-Id', (string) $this->orgA->id)
            ->getJson('/api/v1/reports/drill-down?target_type=journal_entry&target_id='.$allocation->journal_entry_id.'&fiscal_period_id='.$this->periodMar->id);

        $httpRes->assertOk();
        $httpEvidence = collect($httpRes->json('evidence_chain'))
            ->first(fn (array $node) => ($node['source_type'] ?? null) === 'receivable_allocation');
        $this->assertNotNull($httpEvidence);
        $this->assertSame('125000.50', $httpEvidence['domain_record']['allocated_amount']);

        // 5. Verify zero database mutations from GET drill-down
        $afterCounts = [
            'journal_entries' => DB::table('journal_entries')->count(),
            'receivable_allocations' => DB::table('receivable_allocations')->count(),
            'receivables' => DB::table('receivables')->count(),
            'audit_logs' => DB::table('audit_logs')->count(),
        ];
        $this->assertSame($beforeCounts, $afterCounts);

        // 6. Missing / non-existent receivable_allocation source_id degrades cleanly to domain_record = null
        $orphanSource = JournalEntrySource::create([
            'organization_id' => $this->orgA->id,
            'journal_entry_id' => $allocation->journal_entry_id,
            'source_type' => 'receivable_allocation',
            'source_id' => 999999999,
            'leg_role' => JournalEntrySource::ROLE_SECONDARY,
        ]);
        $jeDrillWithOrphan = $drillService->drillDown(
            $filterA,
            ReportDrillDownService::TARGET_JOURNAL_ENTRY,
            (int) $allocation->journal_entry_id,
            $this->viewerA
        );
        $orphanNode = collect($jeDrillWithOrphan['evidence_chain'])
            ->first(fn (array $node) => ($node['source_id'] ?? null) === 999999999);
        $this->assertNotNull($orphanNode);
        $this->assertNull($orphanNode['domain_record']);
        $orphanSource->delete();

        // 7. Cross-tenant isolation: Org B allocation cannot be resolved by Org A even if source_id points to Org B
        $cpB = Counterparty::create([
            'organization_id' => $this->orgB->id,
            'code' => 'MAD-B-P215A',
            'name' => 'Madrasah Rahasia Org B',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);
        $periodB = FiscalPeriod::create([
            'organization_id' => $this->orgB->id,
            'code' => '2026-03',
            'name' => 'Maret 2026 B',
            'fiscal_year' => 2026,
            'period_number' => 3,
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);
        $adminB = $this->createUser('admin-b-p215a@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);
        $approverB = $this->createUser('app-b-p215a@test.org', Role::APPROVER, $this->orgB->id);
        $accBankB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '1120-B215A',
            'name' => 'Bank B P215A',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $accArB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '1210-B215A',
            'name' => 'Piutang B P215A',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        TenantContext::setTenantId((int) $this->orgB->id);
        $draftB = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgB->id,
            'entry_date' => '2026-03-15',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'B-ALLOC-JE-01',
            'description' => 'Pelunasan Rahasia Org B',
            'lines' => [
                ['account_id' => $accBankB->id, 'debit' => '888888.88', 'credit' => '0.00'],
                ['account_id' => $accArB->id, 'debit' => '0.00', 'credit' => '888888.88'],
            ],
        ], $adminB);
        $postedB = $this->journalPostingService->post($draftB, $approverB);
        TenantContext::setTenantId((int) $this->orgA->id);

        $recB = Receivable::create([
            'organization_id' => $this->orgB->id,
            'fiscal_period_id' => $periodB->id,
            'counterparty_id' => $cpB->id,
            'receivable_number' => 'INV-B-P215A',
            'receivable_type' => 'school_fee',
            'billing_period' => '2026-03',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '888888.88',
            'discount_amount' => '0.00',
            'original_amount' => '888888.88',
            'paid_amount' => '888888.88',
            'waived_amount' => '0.00',
            'outstanding_amount' => '0.00',
            'status' => InvoiceStatus::PAID,
            'created_by' => $adminB->id,
        ]);
        $allocB = ReceivableAllocation::create([
            'organization_id' => $this->orgB->id,
            'receivable_id' => $recB->id,
            'journal_entry_id' => $postedB->id,
            'allocation_number' => 'ALLOC-B-P215A-001',
            'allocation_date' => '2026-03-15',
            'amount' => '888888.88',
            'overpayment_amount' => '0.00',
            'allocation_type' => 'payment_receipt',
            'status' => 'allocated',
            'created_by' => $adminB->id,
        ]);

        // Even if a JournalEntrySource in Org A erroneously referenced Org B's allocation ID, organization_id scoping blocks leakage
        $crossRefSource = JournalEntrySource::create([
            'organization_id' => $this->orgA->id,
            'journal_entry_id' => $allocation->journal_entry_id,
            'source_type' => 'receivable_allocation',
            'source_id' => $allocB->id,
            'leg_role' => JournalEntrySource::ROLE_SECONDARY,
        ]);
        $jeDrillCrossCheck = $drillService->drillDown(
            $filterA,
            ReportDrillDownService::TARGET_JOURNAL_ENTRY,
            (int) $allocation->journal_entry_id,
            $this->viewerA
        );
        $crossNode = collect($jeDrillCrossCheck['evidence_chain'])
            ->first(fn (array $node) => ($node['source_id'] ?? null) === $allocB->id);
        $this->assertNotNull($crossNode);
        $this->assertNull($crossNode['domain_record'], 'Org B ReceivableAllocation MUST NOT leak into Org A drill-down.');
        $this->assertStringNotContainsString('888888.88', json_encode($jeDrillCrossCheck));
        $this->assertStringNotContainsString('Madrasah Rahasia Org B', json_encode($jeDrillCrossCheck));
        $crossRefSource->delete();

        // Direct drill-down on Org B's receivable from Org A is rejected
        $this->expectException(CrossTenantViolationException::class);
        $drillService->drillDown($filterA, ReportDrillDownService::TARGET_RECEIVABLE, $recB->id, $this->viewerA);
    }

    private function account(string $code): Account
    {
        return Account::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('code', $code)
            ->firstOrFail();
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function postEntry(string $date, string $type, string $ref, string $desc, array $lines): JournalEntry
    {
        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => $date,
            'entry_type' => $type,
            'reference' => $ref,
            'description' => $desc,
            'lines' => $lines,
        ], $this->adminA);

        return $this->journalPostingService->post($draft, $this->approverA);
    }

    private function createUser(string $email, string $roleName, int $orgId): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password123'),
            'organization_id' => $orgId,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
