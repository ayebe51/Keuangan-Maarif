<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Services\GeneralJournalReportService;
use App\Domain\Report\Services\GeneralLedgerReportService;
use App\Domain\Report\Services\TrialBalanceReportService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportCoreLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $approverA;

    private User $viewerA;

    private User $viewerB;

    private Account $acc1120;

    private Account $acc3100;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private FiscalPeriod $periodFeb;

    private FiscalPeriod $periodMar;

    private JournalPostingService $journalPostingService;

    private GeneralJournalReportService $journalReport;

    private GeneralLedgerReportService $ledgerReport;

    private TrialBalanceReportService $trialBalanceReport;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::where('code', '!=', 'LP-MAARIF-CLP')->first()
            ?? Organization::create([
                'code' => 'ORG-B-P112',
                'name' => 'Madrasah Tenant B P11.2',
                'type' => 'madrasah',
                'is_active' => true,
            ]);

        $this->adminA = $this->createUser('admin-p112@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p112@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('viewer-p112@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->viewerB = $this->createUser('viewer-b-p112@test.org', Role::REPORT_VIEWER, $this->orgB->id);

        $this->acc1120 = $this->account('1120');
        $this->acc3100 = $this->account('3100');
        $this->acc4100 = $this->account('4100');
        $this->acc5100 = $this->account('5100');

        $this->giro308 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('account_number', '0106-01-000308-30-8')
            ->firstOrFail();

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
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('code', '2026-03')
            ->firstOrFail();

        $this->journalPostingService = app(JournalPostingService::class);
        $this->journalReport = app(GeneralJournalReportService::class);
        $this->ledgerReport = app(GeneralLedgerReportService::class);
        $this->trialBalanceReport = app(TrialBalanceReportService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_general_journal_general_ledger_and_trial_balance_tie_out_with_opening_and_reversal(): void
    {
        // Feb opening balance: Dr 1120 / Cr 3100 = 10,000,000.00
        $this->postEntry('2026-02-28', JournalEntry::TYPE_OPENING_BALANCE, 'OB-FEB', 'Saldo awal Februari', [
            ['account_id' => $this->acc1120->id, 'debit' => '10000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => '10000000.00'],
        ]);

        // Mar 05 receipt: Dr 1120 / Cr 4100 = 2,500,000.00
        $this->postEntry('2026-03-05', JournalEntry::TYPE_RECEIPT, 'REC-01', 'Iuran Madrasah', [
            ['account_id' => $this->acc1120->id, 'debit' => '2500000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '2500000.00'],
        ]);

        // Mar 10 expense: Dr 5100 / Cr 1120 = 750,000.00
        $this->postEntry('2026-03-10', JournalEntry::TYPE_PAYMENT, 'PAY-01', 'Beban Operasional', [
            ['account_id' => $this->acc5100->id, 'debit' => '750000.00', 'credit' => '0.00'],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '750000.00', 'bank_account_id' => $this->giro308->id],
        ]);

        // Mar 15 receipt 400,000.00 -> reversed on Mar 16 (net effect = 0.00)
        $wrongReceipt = $this->postEntry('2026-03-15', JournalEntry::TYPE_RECEIPT, 'REC-ERR', 'Salah input', [
            ['account_id' => $this->acc1120->id, 'debit' => '400000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '400000.00'],
        ]);
        $this->journalPostingService->reverse($wrongReceipt, $this->approverA, '2026-03-16', 'Koreksi salah nominal');

        // Unposted DRAFT entry in Mar (MUST NEVER appear in any report)
        $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-20',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'DRAFT-EXCL',
            'description' => 'Draft belum diposting',
            'lines' => [
                ['account_id' => $this->acc1120->id, 'debit' => '888888.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '888888.00'],
            ],
        ], $this->adminA);

        $filterMar = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);

        // 1. General Journal (#3)
        $gj = $this->journalReport->generate($filterMar, $this->viewerA);
        $this->assertSame(4, $gj['summary']['entry_count']); // REC-01, PAY-01, REC-ERR, Reversal
        $this->assertSame('4050000.00', $gj['summary']['total_debit']);
        $this->assertSame('4050000.00', $gj['summary']['total_credit']);
        $this->assertTrue($gj['summary']['is_balanced']);

        // 2. General Ledger (#4)
        $gl = $this->ledgerReport->generate($filterMar, $this->viewerA);
        $this->assertTrue($gl['summary']['is_balanced']);
        $this->assertSame('4050000.00', $gl['summary']['total_period_debit']);
        $this->assertSame('4050000.00', $gl['summary']['total_period_credit']);

        $gl1120 = collect($gl['accounts'])->firstWhere('account_code', '1120');
        $this->assertNotNull($gl1120);
        $this->assertSame('10000000.00', $gl1120['opening_balance']);
        $this->assertSame('2900000.00', $gl1120['period_debit']);
        $this->assertSame('1150000.00', $gl1120['period_credit']);
        $this->assertSame('11750000.00', $gl1120['closing_balance']);
        $this->assertSame('12500000.00', $gl1120['movements'][0]['running_balance']);
        $this->assertSame('11750000.00', $gl1120['movements'][1]['running_balance']);
        $this->assertSame('12150000.00', $gl1120['movements'][2]['running_balance']);
        $this->assertSame('11750000.00', $gl1120['movements'][3]['running_balance']);

        $gl4100 = collect($gl['accounts'])->firstWhere('account_code', '4100');
        $this->assertSame('0.00', $gl4100['opening_balance']);
        $this->assertSame('2500000.00', $gl4100['closing_balance']);

        // 3. Trial Balance (#5)
        $tb = $this->trialBalanceReport->generate($filterMar, $this->viewerA);
        $this->assertTrue($tb['summary']['is_balanced']);
        $this->assertSame('10000000.00', $tb['summary']['total_opening_debit']);
        $this->assertSame('10000000.00', $tb['summary']['total_opening_credit']);
        $this->assertSame('4050000.00', $tb['summary']['total_period_debit']);
        $this->assertSame('4050000.00', $tb['summary']['total_period_credit']);
        $this->assertSame('12500000.00', $tb['summary']['total_ending_debit']); // 11,750,000 (1120) + 750,000 (5100)
        $this->assertSame('12500000.00', $tb['summary']['total_ending_credit']); // 10,000,000 (3100) + 2,500,000 (4100)

        $tb1120 = collect($tb['rows'])->firstWhere('account_code', '1120');
        $this->assertSame($gl1120['closing_balance'], $tb1120['ending_normal_balance']);
        $tb4100 = collect($tb['rows'])->firstWhere('account_code', '4100');
        $this->assertSame($gl4100['closing_balance'], $tb4100['ending_normal_balance']);

        // Include zero balance shows all 16 postable COA accounts
        $filterZero = ReportFilterDTO::fromArray($this->orgA->id, [
            'fiscal_period_id' => $this->periodMar->id,
            'include_zero_balance' => true,
        ]);
        $tbFull = $this->trialBalanceReport->generate($filterZero, $this->viewerA);
        $this->assertGreaterThanOrEqual(15, $tbFull['summary']['account_count']);
    }

    public function test_core_ledger_reports_enforce_cross_tenant_isolation(): void
    {
        $filterA = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);

        $this->expectException(CrossTenantViolationException::class);
        $this->trialBalanceReport->generate($filterA, $this->viewerB);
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
