<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Services\BalanceSheetReportService;
use App\Domain\Report\Services\CashFlowReportService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportFinancialStatementsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $adminA;

    private User $operatorA;

    private User $approverA;

    private User $viewerA;

    private Account $acc1120;

    private Account $acc1130;

    private Account $acc1210;

    private Account $acc2200;

    private Account $acc3100;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private Fund $fundAbadi;

    private FiscalPeriod $periodFeb;

    private FiscalPeriod $periodMar;

    private JournalPostingService $journalPostingService;

    private BalanceSheetReportService $balanceSheetService;

    private CashFlowReportService $cashFlowService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->adminA = $this->createUser('admin-p113@test.org', Role::ACCOUNTING_ADMIN);
        $this->operatorA = $this->createUser('op-p113@test.org', Role::ACCOUNTING_OPERATOR);
        $this->approverA = $this->createUser('app-p113@test.org', Role::APPROVER);
        $this->viewerA = $this->createUser('view-p113@test.org', Role::REPORT_VIEWER);

        $this->acc1120 = $this->account('1120');
        $this->acc1130 = $this->account('1130');
        $this->acc1210 = $this->account('1210');
        $this->acc2200 = $this->account('2200');
        $this->acc3100 = $this->account('3100');
        $this->acc4100 = $this->account('4100');
        $this->acc5100 = $this->account('5100');

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->fundAbadi = Fund::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', 'DANA-ABADI')->firstOrFail();

        $this->periodFeb = FiscalPeriod::create([
            'organization_id' => $this->orgA->id,
            'code' => '2026-02',
            'name' => 'Februari 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-28',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => false,
        ]);
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

        $this->journalPostingService = app(JournalPostingService::class);
        $this->balanceSheetService = app(BalanceSheetReportService::class);
        $this->cashFlowService = app(CashFlowReportService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_balance_sheet_and_cash_flow_statement_tie_out_across_operating_restricted_funds_and_transfers(): void
    {
        TenantContext::setTenantId((int) $this->orgA->id);

        // 1. Feb 28 Opening Balance: Dr 1120 20,000,000.00 / Cr 3100 20,000,000.00
        $this->postEntry('2026-02-28', JournalEntry::TYPE_OPENING_BALANCE, 'OB-P113', 'Saldo Awal Bank 308', [
            ['account_id' => $this->acc1120->id, 'debit' => '20000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => '20000000.00'],
        ]);

        // 2. Mar 05 Operating Cash Inflow: Dr 1120 5,000,000.00 / Cr 4100 5,000,000.00
        $this->postEntry('2026-03-05', JournalEntry::TYPE_RECEIPT, 'INC-P113', 'Iuran Madrasah', [
            ['account_id' => $this->acc1120->id, 'debit' => '5000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '5000000.00'],
        ]);

        // 3. Mar 06 Non-cash AR invoice: Dr 1210 3,000,000.00 / Cr 4100 3,000,000.00 (MUST appear in Balance Sheet, NOT Cash Flow!)
        $this->postEntry('2026-03-06', JournalEntry::TYPE_ADJUSTMENT, 'AR-P113', 'Tagihan Piutang Non-Kas', [
            ['account_id' => $this->acc1210->id, 'debit' => '3000000.00', 'credit' => '0.00'],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '3000000.00'],
        ]);

        // 4. Mar 08 Operating Cash Outflow: Dr 5100 1,500,000.00 / Cr 1120 1,500,000.00
        $this->postEntry('2026-03-08', JournalEntry::TYPE_PAYMENT, 'EXP-P113', 'Biaya Operasional', [
            ['account_id' => $this->acc5100->id, 'debit' => '1500000.00', 'credit' => '0.00'],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '1500000.00', 'bank_account_id' => $this->giro308->id],
        ]);

        // 5. Mar 10 Unapplied cash receipt: Dr 1120 500,000.00 / Cr 2200 500,000.00
        $this->postEntry('2026-03-10', JournalEntry::TYPE_RECEIPT, 'UNP-P113', 'Titipan Belum Teridentifikasi', [
            ['account_id' => $this->acc1120->id, 'debit' => '500000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc2200->id, 'debit' => '0.00', 'credit' => '500000.00'],
        ]);

        // 6. Mar 12 Fund Allocation (+10,000,000 on 1130 & 2110) + Mar 15 Realization (-4,000,000 on 1130 & 2110) => net restricted +6,000,000.00
        $allocService = app(FundAllocationService::class);
        $allocDraft = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAbadi->id,
            'allocation_date' => '2026-03-12',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '10000000.00',
            'description' => 'Alokasi Dana Abadi',
        ], $this->operatorA);
        $allocService->submit($allocDraft->id, $this->operatorA);
        $alloc = $allocService->approveAndPost($allocDraft->id, $this->approverA);

        $realService = app(FundRealizationService::class);
        $realDraft = $realService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-15',
            'bank_account_id' => $this->giro304->id,
            'amount' => '4000000.00',
            'description' => 'Realisasi Dana Abadi',
        ], $this->operatorA);
        $realService->submit($realDraft->id, $this->operatorA);
        $realService->approveAndPost($realDraft->id, $this->approverA);

        // 7. Mar 18 Inter-Account Bank Transfer: Dr 1130 2,000,000.00 / Cr 1120 2,000,000.00 (org-wide net = 0.00!)
        $this->postEntry('2026-03-18', JournalEntry::TYPE_ADJUSTMENT, 'TRF-P113', 'Transfer Giro 308 ke 304', [
            ['account_id' => $this->acc1130->id, 'debit' => '2000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '2000000.00', 'bank_account_id' => $this->giro308->id],
        ]);

        // Verify Balance Sheet (#10)
        // Cash 1120 = 20M + 5M - 1.5M + 0.5M - 2M = 22,000,000.00
        // Cash 1130 = 10M - 4M + 2M = 8,000,000.00 -> Total Cash = 30,000,000.00
        // Receivables 1210 = 3,000,000.00 -> Total Assets = 33,000,000.00
        // Liabilities: 2110 = 6,000,000.00; 2200 = 500,000.00 -> Total Liabilities = 6,500,000.00
        // Equity: Base 3100 = 20,000,000.00; Revenue = 8,000,000.00; Expense = 1,500,000.00; Surplus = 6,500,000.00 -> Total Equity = 26,500,000.00
        // Liabilities + Equity = 6,500,000 + 26,500,000 = 33,000,000.00 === Total Assets!
        $bsFilter = ReportFilterDTO::fromArray($this->orgA->id, ['as_of_date' => '2026-03-31']);
        $bs = $this->balanceSheetService->generate($bsFilter, $this->viewerA);

        $this->assertTrue($bs['summary']['is_balanced']);
        $this->assertSame('0.00', $bs['summary']['variance']);
        $this->assertSame('30000000.00', $bs['assets']['cash_and_bank']['subtotal']);
        $this->assertSame('3000000.00', $bs['assets']['receivables']['subtotal']);
        $this->assertSame('33000000.00', $bs['assets']['total_assets']);
        $this->assertSame('6000000.00', $bs['liabilities']['restricted_funds']['subtotal']);
        $this->assertSame('500000.00', $bs['liabilities']['unapplied_cash']['subtotal']);
        $this->assertSame('6500000.00', $bs['liabilities']['total_liabilities']);
        $this->assertSame('20000000.00', $bs['equity']['base_equity_total']);
        $this->assertSame('6500000.00', $bs['equity']['current_period_surplus_deficit']);
        $this->assertSame('26500000.00', $bs['equity']['total_equity']);

        // Verify Org-Wide Cash Flow Statement (#11)
        $cfFilter = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);
        $cf = $this->cashFlowService->generate($cfFilter, $this->viewerA);

        $this->assertTrue($cf['summary']['is_reconciled_to_gl']);
        $this->assertSame('0.00', $cf['summary']['variance']);
        $this->assertSame('20000000.00', $cf['summary']['opening_cash_balance']);
        $this->assertSame('4000000.00', $cf['summary']['operating_net']); // +5M + 0.5M - 1.5M
        $this->assertSame('6000000.00', $cf['summary']['restricted_fund_net']); // +10M - 4M
        $this->assertSame('0.00', $cf['summary']['transfer_net']); // Internal 2M transfer nets to 0.00!
        $this->assertSame('2000000.00', $cf['sections']['inter_account_transfers']['gross_transfer_volume']);
        $this->assertSame('10000000.00', $cf['summary']['net_cash_change']);
        $this->assertSame('30000000.00', $cf['summary']['computed_ending_cash_balance']);
        $this->assertSame('30000000.00', $cf['summary']['gl_ending_cash_balance']);

        // Verify Single-Bank Cash Flow (Giro 308): transfer OUT (-2,000,000.00) keeps Opening + Net === Ending (22,000,000.00)
        $cf308Filter = ReportFilterDTO::fromArray($this->orgA->id, [
            'fiscal_period_id' => $this->periodMar->id,
            'bank_account_id' => $this->giro308->id,
        ]);
        $cf308 = $this->cashFlowService->generate($cf308Filter, $this->viewerA);
        $this->assertTrue($cf308['summary']['is_reconciled_to_gl']);
        $this->assertSame('20000000.00', $cf308['summary']['opening_cash_balance']);
        $this->assertSame('-2000000.00', $cf308['summary']['transfer_net']);
        $this->assertSame('22000000.00', $cf308['summary']['computed_ending_cash_balance']);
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
