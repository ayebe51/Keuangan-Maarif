<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Services\ReconciliationLedgerResolver;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Services\BankBookReportService;
use App\Domain\Report\Services\CashFlowReportService;
use App\Domain\Report\Services\DashboardReportService;
use App\Domain\Report\Services\GeneralLedgerReportService;
use App\Domain\Report\Services\TrialBalanceReportService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class P20_1_OpeningBalanceBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private Account $acc1120;

    private Account $acc3100;

    private Account $acc4110;

    private Account $acc5100;

    private BankAccount $giro308;

    private FiscalPeriod $periodJuly;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = $this->createUser('op-p201@test.org', Role::ACCOUNTING_OPERATOR);
        $this->approver = $this->createUser('app-p201@test.org', Role::APPROVER);

        $this->acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1120')->firstOrFail();
        $this->acc3100 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '3100')->firstOrFail();
        $this->acc4110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '4110')->firstOrFail();
        $this->acc5100 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '5100')->firstOrFail();

        $this->giro308 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('account_number', '010601003863308')
            ->firstOrFail();

        $this->periodJuly = FiscalPeriod::create([
            'organization_id' => $this->org->id,
            'code' => '2026-07',
            'name' => 'Juli 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_opening_balance_dated_on_period_start_is_treated_as_opening_not_period_activity(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        // 1. Opening Balance dated ON 2026-07-01 (exact period start date): 101,955,926.20
        $this->postEntry('2026-07-01', JournalEntry::TYPE_OPENING_BALANCE, 'OB-308', 'Saldo Awal Giro 308', [
            ['account_id' => $this->acc1120->id, 'debit' => '101955926.20', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => '101955926.20'],
        ]);

        // 2. Actual July cash receipt on 2026-07-01 (same day, receipt entry_type): +55,000.00
        $this->postEntry('2026-07-01', JournalEntry::TYPE_RECEIPT, 'INC-308', 'Iuran Panisihan', [
            ['account_id' => $this->acc1120->id, 'debit' => '55000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4110->id, 'debit' => '0.00', 'credit' => '55000.00'],
        ]);

        // 3. Actual July payment on 2026-07-25: -8,251.00
        $this->postEntry('2026-07-25', JournalEntry::TYPE_PAYMENT, 'PAY-308', 'Pajak Bank Giro 308', [
            ['account_id' => $this->acc5100->id, 'debit' => '8251.00', 'credit' => '0.00'],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '8251.00', 'bank_account_id' => $this->giro308->id],
        ]);

        $filter = ReportFilterDTO::fromArray((int) $this->org->id, [
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'as_of_date' => '2026-07-31',
        ]);

        // A. CashFlowReportService
        $cf = app(CashFlowReportService::class)->generate($filter, $this->approver);
        $this->assertSame('101955926.20', $cf['summary']['opening_cash_balance']);
        $this->assertSame('55000.00', $cf['summary']['total_inflows']);
        $this->assertSame('8251.00', $cf['summary']['total_outflows']);
        $this->assertSame('46749.00', $cf['summary']['net_cash_change']);
        $this->assertSame('102002675.20', $cf['summary']['computed_ending_cash_balance']);
        $this->assertSame('102002675.20', $cf['summary']['gl_ending_cash_balance']);
        $this->assertTrue($cf['summary']['is_reconciled_to_gl']);

        // B. ReconciliationLedgerResolver
        $reconSummary = app(ReconciliationLedgerResolver::class)->computeSummary(
            organizationId: (int) $this->org->id,
            bankAccountId: (int) $this->giro308->id,
            periodStart: '2026-07-01',
            periodEnd: '2026-07-31',
            statementOpeningBalance: '101955926.20',
            reconciliationId: null
        );
        $this->assertSame('101955926.20', $reconSummary->ledgerOpeningBalance);
        $this->assertSame('55000.00', $reconSummary->ledgerTotalDebits);
        $this->assertSame('8251.00', $reconSummary->ledgerTotalCredits);
        $this->assertSame('102002675.20', $reconSummary->ledgerEndingBalance);

        // C. TrialBalanceReportService & GeneralLedgerReportService & BankBookReportService
        $tb = app(TrialBalanceReportService::class)->generate($filter, $this->approver);
        $row1120 = collect($tb['rows'])->firstWhere('account_code', '1120');
        $this->assertSame('101955926.20', $row1120['opening_debit']);
        $this->assertSame('55000.00', $row1120['period_debit']);
        $this->assertSame('8251.00', $row1120['period_credit']);
        $this->assertSame('102002675.20', $row1120['ending_debit']);

        $gl = app(GeneralLedgerReportService::class)->generate($filter, $this->approver);
        $gl1120 = collect($gl['accounts'])->firstWhere('account_code', '1120');
        $this->assertSame('101955926.20', $gl1120['opening_balance']);
        $this->assertSame('55000.00', $gl1120['period_debit']);
        $this->assertSame('8251.00', $gl1120['period_credit']);
        $this->assertSame('102002675.20', $gl1120['closing_balance']);
        $this->assertCount(2, $gl1120['movements']);

        $bb = app(BankBookReportService::class)->generate(
            ReportFilterDTO::fromArray((int) $this->org->id, [
                'date_from' => '2026-07-01',
                'date_to' => '2026-07-31',
                'as_of_date' => '2026-07-31',
                'bank_account_id' => $this->giro308->id,
            ]),
            $this->approver
        );
        $this->assertSame('101955926.20', $bb['bank_books'][0]['gl_summary']['opening_balance']);
        $this->assertSame('55000.00', $bb['bank_books'][0]['gl_summary']['total_debit_in']);
        $this->assertSame('8251.00', $bb['bank_books'][0]['gl_summary']['total_credit_out']);
        $this->assertSame('102002675.20', $bb['bank_books'][0]['gl_summary']['closing_balance']);

        // D. DashboardReportService period performance excludes opening_balance
        $dash = app(DashboardReportService::class)->generate($filter, $this->approver);
        $this->assertSame('55000.00', $dash['period_performance']['period_revenue']);
        $this->assertSame('8251.00', $dash['period_performance']['period_expense']);
        $this->assertSame('46749.00', $dash['period_performance']['period_surplus_deficit']);
    }

    private function createUser(string $email, string $roleName): User
    {
        $user = User::factory()->create([
            'organization_id' => $this->org->id,
            'email' => $email,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function postEntry(string $date, string $entryType, string $ref, string $desc, array $lines): JournalEntry
    {
        $posting = app(JournalPostingService::class);
        $draft = $posting->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $date,
            'entry_type' => $entryType,
            'reference' => $ref,
            'description' => $desc,
            'lines' => $lines,
        ], $this->operator);

        return $posting->post($draft, $this->approver);
    }
}
