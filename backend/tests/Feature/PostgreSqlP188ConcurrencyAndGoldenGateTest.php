<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\PayrollRunStatus;
use App\Domain\Payroll\Models\HonorComponent;
use App\Domain\Payroll\Services\AttendancePeriodService;
use App\Domain\Payroll\Services\AttendanceRecordService;
use App\Domain\Payroll\Services\HonorSchemeService;
use App\Domain\Payroll\Services\PayrollDisbursementService;
use App\Domain\Payroll\Services\PayrollGlReconciliationService;
use App\Domain\Payroll\Services\PayrollRunService;
use App\Domain\Payroll\Services\StaffProfileService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Concurrency, Row Locking & Golden End-to-End Integration Suite for P18.8.
 * Targets ONLY maarif_keuangan_test and cleans up all temporary organizations & rows in tearDown().
 */
class PostgreSqlP188ConcurrencyAndGoldenGateTest extends TestCase
{
    /** @var list<int> */
    private array $tempOrgIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if (! empty($this->tempOrgIds)) {
            try {
                $this->connectLivePgTestDb();
                $conn = DB::connection('pgsql');

                PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn): void {
                    foreach ($this->tempOrgIds as $orgId) {
                        foreach ([
                            'payroll_disbursement_items',
                            'payroll_disbursements',
                            'payroll_run_item_lines',
                            'payroll_run_items',
                            'payroll_runs',
                            'attendance_records',
                            'attendance_periods',
                            'staff_honor_assignments',
                            'honor_scheme_items',
                            'honor_schemes',
                            'honor_components',
                            'staff_profiles',
                            'journal_entry_sources',
                            'journal_lines',
                            'journal_entries',
                            'audit_logs',
                            'bank_accounts',
                            'counterparties',
                            'accounts',
                            'fiscal_periods',
                        ] as $table) {
                            if (Schema::connection('pgsql')->hasTable($table)) {
                                $conn->table($table)->where('organization_id', $orgId)->delete();
                            }
                        }

                        $userIds = $conn->table('users')->where('organization_id', $orgId)->pluck('id');
                        if ($userIds->isNotEmpty()) {
                            $conn->table('personal_access_tokens')->whereIn('tokenable_id', $userIds)->delete();
                            $conn->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
                            $conn->table('users')->whereIn('id', $userIds)->delete();
                        }

                        $conn->table('organizations')->where('id', $orgId)->delete();
                    }
                });
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P18.8 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }

            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    private function connectLivePgTestDb(): void
    {
        $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $expectedDb);
        DB::purge('pgsql');
        DB::reconnect('pgsql');

        $currentDb = (string) (DB::connection('pgsql')->selectOne('SELECT current_database() AS db')->db ?? '');
        $this->assertSame('maarif_keuangan_test', $currentDb);
    }

    public function test_live_postgresql_row_lock_contention_and_golden_payroll_end_to_end_cycle(): void
    {
        $this->connectLivePgTestDb();
        (new RbacSeeder)->run();

        $suffix = uniqid();
        $org = Organization::create([
            'code' => "PG188-{$suffix}",
            'name' => "Org PG P18.8 {$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgIds[] = (int) $org->id;

        (new CoaSeeder)->seedCoaForOrganization($org);
        (new HonorComponentSeeder)->seedForOrganization($org);

        $fp = FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-12',
            'name' => 'Desember 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        $acc1120 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1120')->firstOrFail();
        $bankBri = BankAccount::create([
            'organization_id' => $org->id,
            'account_id' => $acc1120->id,
            'bank_name' => 'Bank BRI',
            'account_number' => '0308'.str_pad((string) $org->id, 11, '0', STR_PAD_LEFT),
            'account_name' => 'Giro Operasional PG188',
            'type' => BankAccount::TYPE_GIRO,
            'is_active' => true,
        ]);

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Maker 188',
            'email' => "pg188.maker.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::STAFF_KEUANGAN);

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Checker 188',
            'email' => "pg188.checker.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::SEKRETARIS);

        TenantContext::setTenantId((int) $org->id);

        $staff = app(StaffProfileService::class)->upsert($org->id, [
            'employee_code' => 'PG-STF-01',
            'full_name' => 'Fauzan Hakim',
            'position_title' => 'Staff IT',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
        ], $maker);

        $hpPokok = HonorComponent::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', 'HP-POKOK')->firstOrFail();
        $schemeService = app(HonorSchemeService::class);
        $scheme = $schemeService->saveSchemeDraft($org->id, [
            'code' => 'SKM-PG188',
            'name' => 'Skema PG 18.8',
            'effective_from' => '2026-12-01',
            'submit' => true,
            'items' => [['honor_component_id' => $hpPokok->id, 'amount' => '2500000.00']],
        ], $maker);
        $schemeService->approveScheme($scheme, $checker);

        $assign = $schemeService->createAssignmentDraft($org->id, [
            'staff_profile_id' => $staff->id,
            'honor_scheme_id' => $scheme->id,
            'effective_from' => '2026-12-01',
            'submit' => true,
        ], $maker);
        $schemeService->approveAssignment($assign, $checker);

        $attPeriodService = app(AttendancePeriodService::class);
        $attPeriod = $attPeriodService->openPeriod($org->id, [
            'period_year' => 2026,
            'period_month' => 12,
        ], $maker);

        app(AttendanceRecordService::class)->bulkUpsert($attPeriod, [
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-12-02', 'status' => 'hadir'],
        ], $maker);
        $attPeriodService->submitPeriod($attPeriod, $maker);
        $attPeriod = $attPeriodService->approvePeriod($attPeriod, $checker);

        $run = app(PayrollRunService::class)->createDraft($org->id, [
            'attendance_period_id' => $attPeriod->id,
            'accrual_date' => '2026-12-28',
            'submit' => true,
        ], $maker, 'pg188-run');
        $run = app(PayrollRunService::class)->approveAndPost($run, $checker);
        $this->assertSame(PayrollRunStatus::APPROVED, $run->status);

        // Live PostgreSQL Row-Lock Contention Test via concurrent second PDO connection (NOWAIT)
        $pgHost = (string) Config::get('database.connections.pgsql.host', '127.0.0.1');
        $pgPort = (string) Config::get('database.connections.pgsql.port', '5432');
        $pgUser = (string) Config::get('database.connections.pgsql.username', 'maarif');
        $pgPass = (string) Config::get('database.connections.pgsql.password', '');

        $pdo2 = new PDO("pgsql:host={$pgHost};port={$pgPort};dbname=maarif_keuangan_test", $pgUser, $pgPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        DB::connection('pgsql')->beginTransaction();
        try {
            DB::connection('pgsql')->table('payroll_runs')->where('id', $run->id)->lockForUpdate()->first();

            $pdo2->beginTransaction();
            $lockBlocked = false;
            try {
                $stmt = $pdo2->prepare('SELECT id FROM payroll_runs WHERE id = ? FOR UPDATE NOWAIT');
                $stmt->execute([$run->id]);
            } catch (\PDOException $e) {
                $lockBlocked = str_contains($e->getMessage(), '55P03') || str_contains(strtolower($e->getMessage()), 'could not obtain lock');
            } finally {
                if ($pdo2->inTransaction()) {
                    $pdo2->rollBack();
                }
            }
            $this->assertTrue($lockBlocked, 'Concurrent PG transaction MUST observe row lock contention (SQLSTATE 55P03).');
        } finally {
            if (DB::connection('pgsql')->transactionLevel() > 0) {
                DB::connection('pgsql')->rollBack();
            }
        }

        // Disburse full net pay and close fiscal period (verifying 2300 tie-out = 0.00)
        $disb = app(PayrollDisbursementService::class)->createDraft($org->id, [
            'payroll_run_id' => $run->id,
            'bank_account_id' => $bankBri->id,
            'disbursement_date' => '2026-12-30',
            'submit' => true,
        ], $maker, 'pg188-disb');
        app(PayrollDisbursementService::class)->approveAndPost($disb, $checker);

        $recon = app(PayrollGlReconciliationService::class)->reconcile($org->id, '2026-12-31', $checker);
        $this->assertTrue($recon['is_balanced']);
        $this->assertSame('0.00', $recon['subledger_outstanding_balance']);
        $this->assertSame('0.00', $recon['gl_2300_balance']);

        $closed = app(FiscalPeriodService::class)->closePeriod($fp, $checker);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $closed->status);
    }
}
