<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Enums\ReportType;
use App\Domain\Report\Services\BalanceSheetReportService;
use App\Domain\Report\Services\CashFlowReportService;
use App\Domain\Report\Services\DashboardReportService;
use App\Domain\Report\Services\Export\ExcelReportExporter;
use App\Domain\Report\Services\Export\OfficialTabularReportFormatter;
use App\Domain\Report\Services\GeneralLedgerReportService;
use App\Domain\Report\Services\RealCashBreakdownReportService;
use App\Domain\Report\Services\ReportDrillDownService;
use App\Domain\Report\Services\TrialBalanceReportService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Reporting Integration, Index Plan & Beyond-Float64 Verification (Phase 11 P11.8).
 *
 * Targets ONLY `maarif_keuangan_test` (guarded by DB name verification) and rolls back / cleans up
 * every temporary test organization in tearDown().
 */
class PostgreSqlReportIntegrationTest extends TestCase
{
    private ?string $originalDefaultConnection = null;

    private ?int $tempOrgId = null;

    /** @var list<int> */
    private array $tempUserIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->originalDefaultConnection = config('database.default');
    }

    protected function tearDown(): void
    {
        if ($this->tempOrgId !== null) {
            try {
                $pg = DB::connection('pgsql');
                \Tests\Support\PostgresTestCleanup::withoutImmutabilityTriggers($pg, function () use ($pg) {
                    $pg->table('audit_logs')->where('organization_id', $this->tempOrgId)->delete();
                    $pg->table('journal_entry_sources')->where('organization_id', $this->tempOrgId)->delete();
                    $pg->table('journal_lines')->where('organization_id', $this->tempOrgId)->delete();
                    $pg->table('journal_entries')->where('organization_id', $this->tempOrgId)->delete();
                    $pg->table('bank_accounts')->where('organization_id', $this->tempOrgId)->delete();
                    $pg->table('fiscal_periods')->where('organization_id', $this->tempOrgId)->delete();
                    $pg->table('accounts')->where('organization_id', $this->tempOrgId)->delete();
                    $pg->table('organizations')->where('id', $this->tempOrgId)->delete();
                });
            } catch (\Throwable) {
                // Best effort cleanup
            }
        }

        if (! empty($this->tempUserIds)) {
            try {
                $pg = DB::connection('pgsql');
                $pg->table('model_has_roles')->whereIn('model_id', $this->tempUserIds)->delete();
                $pg->table('users')->whereIn('id', $this->tempUserIds)->delete();
            } catch (\Throwable) {
                // Best effort cleanup
            }
        }

        if ($this->originalDefaultConnection !== null) {
            config(['database.default' => $this->originalDefaultConnection]);
            DB::purge('pgsql');
        }

        TenantContext::reset();
        parent::tearDown();
    }

    public function test_live_postgresql_schema_indexes_query_plan_and_beyond_float64_ninety_trillion_precision(): void
    {
        $pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        if ($pgTestDb !== 'maarif_keuangan_test') {
            $this->markTestSkipped('Refusing to run PG integration test outside maarif_keuangan_test.');
        }

        try {
            config([
                'database.default' => 'pgsql',
                'database.connections.pgsql.database' => $pgTestDb,
            ]);
            DB::purge('pgsql');
            $pg = DB::connection('pgsql');
            if ($pg->getDriverName() !== 'pgsql') {
                $this->markTestSkipped('PostgreSQL driver not active.');
            }
            $currentDb = $pg->selectOne('SELECT current_database() AS db')->db ?? '';
            if ($currentDb !== 'maarif_keuangan_test') {
                $this->markTestSkipped("Unexpected PG database: {$currentDb}");
            }
        } catch (\Throwable $e) {
            $this->markTestSkipped('PostgreSQL server not reachable: '.$e->getMessage());
        }

        // 1. Verify Phase 11 Migration, CHECK constraints, and Composite Indexes on live PG 16.11
        $migCount = (int) $pg->table('migrations')->count();
        $this->assertGreaterThanOrEqual(53, $migCount);

        $constraints = collect($pg->select("
            SELECT conname FROM pg_constraint
            WHERE conname IN ('chk_accounts_cash_flow_section', 'chk_tx_cat_cash_flow_section')
        "))->pluck('conname')->all();
        $this->assertContains('chk_accounts_cash_flow_section', $constraints);
        $this->assertContains('chk_tx_cat_cash_flow_section', $constraints);

        $indexes = collect($pg->select("
            SELECT indexname FROM pg_indexes
            WHERE indexname IN (
                'idx_je_org_status_date_id',
                'idx_jl_org_account_entry',
                'idx_jl_org_bank_entry',
                'idx_btx_org_bank_date_id'
            )
        "))->pluck('indexname')->all();
        $this->assertCount(4, $indexes);

        // 2. Create isolated temporary test org on maarif_keuangan_test & test > Rp 90 Triliun precision
        $org = Organization::create([
            'code' => 'P118-PG-'.uniqid(),
            'name' => 'Temporary PG P11.8 Verification Org',
            'is_active' => true,
        ]);
        $this->tempOrgId = (int) $org->id;

        $admin = $this->createPgUser('admin-pg118-'.uniqid().'@test.org', Role::ACCOUNTING_ADMIN, $this->tempOrgId);
        $approver = $this->createPgUser('app-pg118-'.uniqid().'@test.org', Role::APPROVER, $this->tempOrgId);
        $viewer = $this->createPgUser('view-pg118-'.uniqid().'@test.org', Role::REPORT_VIEWER, $this->tempOrgId);

        $period = FiscalPeriod::create([
            'organization_id' => $this->tempOrgId,
            'code' => '2026-03',
            'name' => 'Maret 2026 PG',
            'fiscal_year' => 2026,
            'period_number' => 3,
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);

        $acc1120 = Account::create([
            'organization_id' => $this->tempOrgId,
            'code' => '1120',
            'name' => 'Bank BRI 308 PG',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $acc4100 = Account::create([
            'organization_id' => $this->tempOrgId,
            'code' => '4100',
            'name' => 'Pendapatan Iuran PG',
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $bank308 = BankAccount::create([
            'organization_id' => $this->tempOrgId,
            'account_name' => 'Bank BRI 308 PG',
            'bank_name' => 'BRI',
            'account_number' => 'PG-308-'.uniqid(),
            'account_id' => $acc1120->id,
            'is_active' => true,
        ]);

        TenantContext::setTenantId($this->tempOrgId);
        $postingSvc = app(JournalPostingService::class);

        // Beyond-IEEE-754 float64 exact cents (> Rp 95 Triliun + 73 sen!)
        $hugeAmount = '95123456789012.73';
        $draft = $postingSvc->createDraft([
            'organization_id' => $this->tempOrgId,
            'entry_date' => '2026-03-15',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'PG-95T',
            'description' => 'Live PG 16.11 Beyond-Float64 Precision Test',
            'lines' => [
                ['account_id' => $acc1120->id, 'debit' => $hugeAmount, 'credit' => '0.00', 'bank_account_id' => $bank308->id],
                ['account_id' => $acc4100->id, 'debit' => '0.00', 'credit' => $hugeAmount],
            ],
        ], $admin);
        $posted = $postingSvc->post($draft, $approver);

        // 3. Verify EXPLAIN query plan executes cleanly over Phase 11 composite columns
        $plan = $pg->select("
            EXPLAIN SELECT jl.account_id, jl.debit, jl.credit
            FROM journal_lines jl
            INNER JOIN journal_entries je ON je.id = jl.journal_entry_id
            WHERE je.organization_id = ?
              AND jl.organization_id = ?
              AND je.status IN ('posted', 'reversed')
              AND je.entry_date BETWEEN '2026-03-01' AND '2026-03-31'
        ", [$this->tempOrgId, $this->tempOrgId]);
        $this->assertNotEmpty($plan);

        // 4. Verify exact 95123456789012.73 across ALL GL/Statement/Dashboard/DrillDown/XLSX layers on Live PG!
        $filter = ReportFilterDTO::fromArray($this->tempOrgId, ['fiscal_period_id' => $period->id]);

        $tb = app(TrialBalanceReportService::class)->generate($filter, $viewer);
        $gl = app(GeneralLedgerReportService::class)->generate($filter, $viewer);
        $bs = app(BalanceSheetReportService::class)->generate($filter, $viewer);
        $cf = app(CashFlowReportService::class)->generate($filter, $viewer);
        $rcb = app(RealCashBreakdownReportService::class)->generate($filter, $viewer);
        $dash = app(DashboardReportService::class)->generate($filter, $viewer);
        $drill = app(ReportDrillDownService::class)->drillDown($filter, ReportDrillDownService::TARGET_JOURNAL_ENTRY, $posted->id, $viewer);

        $this->assertSame($hugeAmount, $tb['summary']['total_ending_debit']);
        $this->assertTrue($tb['summary']['is_balanced']);
        $this->assertSame($hugeAmount, $gl['summary']['total_period_debit']);
        $this->assertSame($hugeAmount, $bs['summary']['total_assets']);
        $this->assertTrue($bs['summary']['is_balanced']);
        $this->assertSame($hugeAmount, $cf['summary']['gl_ending_cash_balance']);
        $this->assertSame($hugeAmount, $rcb['summary']['total_unrestricted_cash']);
        $this->assertSame($hugeAmount, $dash['cash_position']['total_cash_and_bank_gl']);
        $this->assertSame($hugeAmount, $drill['journal_entry']['total_debit']);

        $formatted = app(OfficialTabularReportFormatter::class)->format(ReportType::BALANCE_SHEET, $bs);
        $xlsxBin = app(ExcelReportExporter::class)->export($formatted);
        $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pg118-95t-'.uniqid().'.xlsx';
        file_put_contents($tmp, $xlsxBin);
        $foundExact = false;
        try {
            $ss = IOFactory::load($tmp);
            $sheet = $ss->getActiveSheet();
            foreach ($sheet->getCoordinates() as $coord) {
                if ((string) $sheet->getCell($coord)->getValue() === $hugeAmount) {
                    $foundExact = true;
                    break;
                }
            }
            $ss->disconnectWorksheets();
        } finally {
            @unlink($tmp);
        }
        $this->assertTrue($foundExact, "Live PG -> XLSX must preserve exact {$hugeAmount} without float64 rounding.");
    }

    private function createPgUser(string $email, string $roleName, int $orgId): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password123'),
            'organization_id' => $orgId,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));
        $this->tempUserIds[] = (int) $user->id;

        return $user;
    }
}
