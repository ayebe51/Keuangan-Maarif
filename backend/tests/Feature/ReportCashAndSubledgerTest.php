<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Services\BankBookReportService;
use App\Domain\Report\Services\BankReconciliationSummaryService;
use App\Domain\Report\Services\FundAllocationReportService;
use App\Domain\Report\Services\RealCashBreakdownReportService;
use App\Domain\Report\Services\ReceivableSummaryReportService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportCashAndSubledgerTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $adminA;

    private User $operatorA;

    private User $reconcilerA;

    private User $approverA;

    private User $viewerA;

    private Account $acc1110;

    private Account $acc1120;

    private Account $acc1130;

    private Account $acc2200;

    private Account $acc4100;

    private BankAccount $kasTunai;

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
        $this->adminA = $this->createUser('admin-p114@test.org', Role::ACCOUNTING_ADMIN);
        $this->operatorA = $this->createUser('op-p114@test.org', Role::ACCOUNTING_OPERATOR);
        $this->reconcilerA = $this->createUser('rec-p114@test.org', Role::RECONCILER);
        $this->approverA = $this->createUser('app-p114@test.org', Role::APPROVER);
        $this->viewerA = $this->createUser('view-p114@test.org', Role::REPORT_VIEWER);

        $this->acc1110 = $this->account('1110');
        $this->acc1120 = $this->account('1120');
        $this->acc1130 = $this->account('1130');
        $this->acc2200 = $this->account('2200');
        $this->acc4100 = $this->account('4100');

        $this->kasTunai = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', 'KAS-TUNAI-01')->firstOrFail();
        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->fundAbadi = Fund::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', 'DANA-ABADI')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

        $this->journalPostingService = app(JournalPostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_bank_book_real_cash_breakdown_and_subledger_reports_tie_out_to_gl(): void
    {
        TenantContext::setTenantId((int) $this->orgA->id);

        // 1. Kas Tunai (1110): +5,000,000.00
        $this->postEntry('2026-03-02', JournalEntry::TYPE_RECEIPT, 'KAS-01', 'Penerimaan Kas Tunai', [
            ['account_id' => $this->acc1110->id, 'debit' => '5000000.00', 'credit' => '0.00', 'bank_account_id' => $this->kasTunai->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '5000000.00'],
        ]);

        // 2. Giro 308 (1120): +18,000,000.00 unrestricted + 2,000,000.00 unapplied cash (2200) = 20,000,000.00
        $this->postEntry('2026-03-05', JournalEntry::TYPE_RECEIPT, 'REF-308-A', 'Penerimaan Iuran Giro 308', [
            ['account_id' => $this->acc1120->id, 'debit' => '18000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '18000000.00'],
        ]);
        $this->postEntry('2026-03-06', JournalEntry::TYPE_RECEIPT, 'REF-308-UNP', 'Titipan Unapplied 2200', [
            ['account_id' => $this->acc1120->id, 'debit' => '2000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc2200->id, 'debit' => '0.00', 'credit' => '2000000.00'],
        ]);

        // Statement rows on Giro 308 + Reconciliation session
        $this->createBankRow($this->giro308, '2026-03-05', BankTransactionDirection::IN, '18000000.00', 'SETORAN IURAN', 'REF-308-A');
        $this->createBankRow($this->giro308, '2026-03-06', BankTransactionDirection::IN, '2000000.00', 'TITIPAN', 'REF-308-UNP');
        $reconSession = app(ReconciliationSessionService::class)->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);
        app(ReconciliationMatchingEngine::class)->runAutoMatch($reconSession->id, $this->reconcilerA);
        app(ReconciliationSessionService::class)->submit($reconSession->id, $this->reconcilerA);
        app(ReconciliationSessionService::class)->approveAndFinalize($reconSession->id, $this->approverA);

        // 3. Giro 304 (1130): +10,000,000.00 unrestricted + Fund Allocation 20M - Realization 5M = 25,000,000.00 total on 1130 (15M restricted)
        $this->postEntry('2026-03-08', JournalEntry::TYPE_RECEIPT, 'REF-304-FREE', 'Iuran Giro 304', [
            ['account_id' => $this->acc1130->id, 'debit' => '10000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '10000000.00'],
        ]);

        $allocService = app(FundAllocationService::class);
        $allocDraft = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAbadi->id,
            'allocation_date' => '2026-03-10',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '20000000.00',
            'description' => 'Alokasi Dana Abadi',
        ], $this->operatorA);
        $allocService->submit($allocDraft->id, $this->operatorA);
        $alloc = $allocService->approveAndPost($allocDraft->id, $this->approverA);

        $realService = app(FundRealizationService::class);
        $realDraft = $realService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'amount' => '5000000.00',
            'description' => 'Realisasi Dana Abadi',
        ], $this->operatorA);
        $realService->submit($realDraft->id, $this->operatorA);
        $realService->approveAndPost($realDraft->id, $this->approverA);

        // 4. Receivable Invoice (1210): 3,500,000.00
        $school = Counterparty::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('role', Counterparty::ROLE_SCHOOL)->firstOrFail();
        $acc1210 = $this->account('1210');
        $bt = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'SPP-P114',
            'name' => 'Iuran Bulanan P114',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $this->acc4100->id,
            'receivable_account_id' => $acc1210->id,
            'is_active' => true,
            'created_by' => $this->adminA->id,
        ]);
        $invoiceService = app(InvoiceService::class);
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-14',
            dueDate: '2026-03-31',
            billingPeriod: '2026-03',
            items: [
                new InvoiceItemDTO($bt->id, null, 'SPP Maret', 1, '3500000.00'),
            ],
            bankAccountId: $this->giro308->id
        );
        $invDraft = $invoiceService->createDraft($dto, $this->operatorA);
        $invSub = $invoiceService->submitForApproval($invDraft, $this->operatorA);
        $invApp = $invoiceService->approve($invSub, $this->approverA);
        $invoiceService->issue($invApp, $this->approverA);

        $filterMar = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);

        // Verify #2 Bank Book
        $bb = app(BankBookReportService::class)->generate($filterMar, $this->viewerA);
        $this->assertSame('50000000.00', $bb['summary']['total_closing_balance']);
        $book308 = collect($bb['bank_books'])->firstWhere('bank_account.id', $this->giro308->id);
        $this->assertSame('20000000.00', $book308['gl_summary']['closing_balance']);
        $this->assertSame(2, $book308['statement_summary']['reconciliation_status_counts']['reconciled']);
        $this->assertSame('completed', $book308['statement_summary']['latest_reconciliation']['status']);

        // Verify #12 Rincian Kas Riil
        $rcb = app(RealCashBreakdownReportService::class)->generate($filterMar, $this->viewerA);
        $this->assertTrue($rcb['summary']['is_tied_to_gl']);
        $this->assertSame('0.00', $rcb['summary']['gl_tie_out_variance']);
        $this->assertSame('BALANCED', $rcb['summary']['fund_subledger_gl_status']);
        $this->assertSame('50000000.00', $rcb['summary']['total_cash_and_bank_gl']);
        $this->assertSame('15000000.00', $rcb['summary']['total_restricted_funds_21xx']);
        $this->assertSame('2000000.00', $rcb['summary']['total_unapplied_cash_2200']);
        $this->assertSame('33000000.00', $rcb['summary']['total_unrestricted_cash']);
        $this->assertStringNotContainsStringIgnoringCase('RINCIAN MAKMUR', json_encode($rcb));

        // Verify #6 & #7 Receivables
        $recReport = app(ReceivableSummaryReportService::class)->generateSummary($filterMar, [], $this->viewerA);
        $this->assertSame('BALANCED', $recReport['reconciliation_status']);
        $this->assertSame('3500000.00', $recReport['summary']['total_outstanding']);
        $agingReport = app(ReceivableSummaryReportService::class)->generateAging($filterMar, [], $this->viewerA);
        $this->assertSame('3500000.00', $agingReport['summary']['total_outstanding']);

        // Verify #8 Fund Allocations
        $fundReport = app(FundAllocationReportService::class)->generate($filterMar, [], $this->viewerA);
        $this->assertSame('BALANCED', $fundReport['reconciliation_status']);
        $this->assertSame('15000000.00', $fundReport['summary']['gl_carrying_balance']);
        $this->assertCount(1, $fundReport['allocations']);

        // Verify #9 Bank Reconciliation Summary (index + detail)
        $reconSummary = app(BankReconciliationSummaryService::class)->generate($filterMar, [], $this->viewerA);
        $this->assertSame(1, $reconSummary['summary']['completed_count']);
        $this->assertSame(1, $reconSummary['summary']['balanced_count']);
        $reconDetail = app(BankReconciliationSummaryService::class)->generate($filterMar, ['reconciliation_id' => $reconSession->id], $this->viewerA);
        $this->assertArrayHasKey('detail', $reconDetail);
        $this->assertTrue($reconDetail['detail']['two_way_proof']['is_balanced']);
    }

    private function account(string $code): Account
    {
        return Account::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('code', $code)
            ->firstOrFail();
    }

    private function createBankRow(BankAccount $bank, string $date, BankTransactionDirection $dir, string $amount, string $desc, string $ref): BankTransaction
    {
        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $bank->id,
            'filename' => 'p114-'.uniqid().'.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('p114-file-', true)),
            'status' => 'done',
            'imported_by' => $this->adminA->id,
        ]);

        return BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $bank->id,
            'bank_import_id' => $import->id,
            'transaction_date' => $date,
            'value_date' => $date,
            'direction' => $dir,
            'amount' => $amount,
            'description' => $desc,
            'reference_number' => $ref,
            'fingerprint' => hash('sha256', uniqid('p114-btx-', true)),
        ]);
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

    private function createUser(string $email, string $roleName): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password123'),
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
