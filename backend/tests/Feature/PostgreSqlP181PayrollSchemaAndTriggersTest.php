<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Organization\Services\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

class PostgreSqlP181PayrollSchemaAndTriggersTest extends TestCase
{
    /** @var array<int> */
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
                $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
                Config::set('database.default', 'pgsql');
                Config::set('database.connections.pgsql.database', $expectedDb);
                DB::purge('pgsql');
                $conn = DB::connection('pgsql');
                $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');

                if ($currentDb === 'maarif_keuangan_test') {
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
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P18.1 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }

            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    private function pgConn(): ConnectionInterface
    {
        $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $expectedDb);
        DB::purge('pgsql');

        $conn = DB::connection('pgsql');
        $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
        $this->assertSame('maarif_keuangan_test', $currentDb);

        return $conn;
    }

    public function test_postgresql_p181_check_constraints_and_immutability_triggers_enforce_invariants(): void
    {
        $conn = $this->pgConn();
        $now = now()->format('Y-m-d H:i:s');
        $suffix = uniqid('pg181_', true);

        $orgId = (int) $conn->table('organizations')->insertGetId([
            'code' => 'PG181-'.substr($suffix, -10),
            'name' => 'Org PG P18.1',
            'type' => 'cabang',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->tempOrgIds[] = $orgId;

        $makerId = (int) $conn->table('users')->insertGetId([
            'organization_id' => $orgId,
            'name' => 'Maker PG181',
            'email' => "maker_{$suffix}@example.org",
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $checkerId = (int) $conn->table('users')->insertGetId([
            'organization_id' => $orgId,
            'name' => 'Checker PG181',
            'email' => "checker_{$suffix}@example.org",
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $fpId = (int) $conn->table('fiscal_periods')->insertGetId([
            'organization_id' => $orgId,
            'code' => '2026-12',
            'name' => 'Desember 2026',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $cpId = (int) $conn->table('counterparties')->insertGetId([
            'organization_id' => $orgId,
            'role' => 'internal',
            'code' => 'STF-001',
            'name' => 'Ahmad Staff PG181',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $staffId = (int) $conn->table('staff_profiles')->insertGetId([
            'organization_id' => $orgId,
            'counterparty_id' => $cpId,
            'employee_code' => 'NIP-001',
            'full_name' => 'Ahmad Staff PG181',
            'position_title' => 'Staf Administrasi',
            'employment_type' => 'tetap',
            'join_date' => '2025-01-01',
            'work_days_per_week' => 5,
            'is_active' => true,
            'created_by' => $makerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 1. HonorScheme DEC-002 PG CHECK rejects self-approval
        try {
            $conn->table('honor_schemes')->insert([
                'organization_id' => $orgId,
                'code' => 'SKM-SELF',
                'name' => 'Skema Self Approve',
                'effective_from' => '2026-12-01',
                'status' => 'active',
                'created_by' => $makerId,
                'approved_by' => $makerId,
                'approved_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->fail('chk_honor_schemes_maker_checker MUST reject created_by = approved_by');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_honor_schemes_maker_checker', $e->getMessage());
        }

        // 2. Attendance period approved -> attendance_records locked by trigger P0001
        $attPeriodId = (int) $conn->table('attendance_periods')->insertGetId([
            'organization_id' => $orgId,
            'code' => 'ATT-202612',
            'name' => 'Absensi Desember 2026',
            'period_year' => 2026,
            'period_month' => 12,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'fiscal_period_id' => $fpId,
            'standard_working_days' => 22,
            'status' => 'open',
            'created_by' => $makerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $attRecordId = (int) $conn->table('attendance_records')->insertGetId([
            'organization_id' => $orgId,
            'attendance_period_id' => $attPeriodId,
            'staff_profile_id' => $staffId,
            'attendance_date' => '2026-12-01',
            'status' => 'hadir',
            'late_minutes' => 0,
            'overtime_hours' => '0.00',
            'is_half_day' => false,
            'import_source' => 'manual',
            'created_by' => $makerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $conn->table('attendance_periods')->where('id', $attPeriodId)->update([
            'status' => 'locked',
            'submitted_by' => $makerId,
            'approved_by' => $checkerId,
            'approved_at' => $now,
            'locked_at' => $now,
        ]);

        try {
            $conn->table('attendance_records')->where('id', $attRecordId)->update(['status' => 'alpa']);
            $this->fail('trg_attendance_records_locked_immutable MUST reject UPDATE on locked attendance period');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        // 3. Approved payroll_run financial fields immutable via PG trigger, status progression allowed
        $runId = (int) $conn->table('payroll_runs')->insertGetId([
            'organization_id' => $orgId,
            'run_number' => 'HNR-202612-001',
            'attendance_period_id' => $attPeriodId,
            'fiscal_period_id' => $fpId,
            'accrual_date' => '2026-12-30',
            'description' => 'Honor Desember 2026',
            'staff_count' => 1,
            'total_gross_amount' => '1500000.00',
            'total_penalty_amount' => '0.00',
            'total_recognized_expense' => '1500000.00',
            'total_withholding_amount' => '0.00',
            'total_net_payable' => '1500000.00',
            'total_disbursed_amount' => '0.00',
            'status' => 'approved',
            'created_by' => $makerId,
            'approved_by' => $checkerId,
            'approved_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $conn->table('payroll_runs')->where('id', $runId)->update(['total_net_payable' => '2000000.00']);
            $this->fail('trg_payroll_runs_approved_immutable MUST reject financial tampering after approval');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        // Allowed transition: approved -> disbursed
        $conn->table('payroll_runs')->where('id', $runId)->update([
            'total_disbursed_amount' => '1500000.00',
            'status' => 'disbursed',
        ]);
        $this->assertSame('disbursed', $conn->table('payroll_runs')->where('id', $runId)->value('status'));
    }
}
