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

class PostgreSqlP171TuitionSchemaAndTriggersTest extends TestCase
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
                                'briva_export_batches',
                                'tuition_import_rows',
                                'tuition_import_batches',
                                'tuition_billing_batch_items',
                                'tuition_billing_batches',
                                'school_student_enrollments',
                                'academic_years',
                                'school_profiles',
                                'tariff_versions',
                                'billing_types',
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
                fwrite(STDERR, 'P17.1 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }

            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    /**
     * @return array{conn: ConnectionInterface, org_id: int, maker_id: int, checker_id: int, cp_id: int, ay_id: int, fp_id: int}
     */
    private function bootstrapPgFixtures(): array
    {
        $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $expectedDb);
        DB::purge('pgsql');

        $conn = DB::connection('pgsql');
        $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
        if ($currentDb !== 'maarif_keuangan_test') {
            $this->markTestSkipped("Target DB bukan maarif_keuangan_test ({$currentDb}).");
        }

        $suffix = uniqid('p171_', true);
        $orgId = (int) $conn->table('organizations')->insertGetId([
            'code' => 'P171-'.$suffix,
            'name' => 'Org PG P171 '.$suffix,
            'type' => 'cabang',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->tempOrgIds[] = $orgId;

        $makerId = (int) $conn->table('users')->insertGetId([
            'organization_id' => $orgId,
            'name' => 'Maker P171',
            'email' => "maker_{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $checkerId = (int) $conn->table('users')->insertGetId([
            'organization_id' => $orgId,
            'name' => 'Checker P171',
            'email' => "checker_{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cpId = (int) $conn->table('counterparties')->insertGetId([
            'organization_id' => $orgId,
            'role' => 'school',
            'code' => 'SCH-'.$suffix,
            'name' => 'MI Uji PG '.$suffix,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ayId = (int) $conn->table('academic_years')->insertGetId([
            'organization_id' => $orgId,
            'code' => '2026/2027',
            'name' => 'TP 2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'is_active' => true,
            'created_by' => $makerId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fpId = (int) $conn->table('fiscal_periods')->insertGetId([
            'organization_id' => $orgId,
            'code' => '2026-07',
            'name' => 'Juli 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => 'open',
            'is_current' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'conn' => $conn,
            'org_id' => $orgId,
            'maker_id' => $makerId,
            'checker_id' => $checkerId,
            'cp_id' => $cpId,
            'ay_id' => $ayId,
            'fp_id' => $fpId,
        ];
    }

    public function test_postgresql_enforces_p171_check_constraints_and_partial_unique_indexes(): void
    {
        $f = $this->bootstrapPgFixtures();
        $conn = $f['conn'];

        // 1. chk_school_profiles_affiliation
        try {
            $conn->table('school_profiles')->insert([
                'organization_id' => $f['org_id'],
                'counterparty_id' => $f['cp_id'],
                'school_level' => 'MI',
                'affiliation_status' => 'swasta_liar',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected chk_school_profiles_affiliation violation');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_school_profiles_affiliation', $e->getMessage());
        }

        // 2. Partial unique index uk_sp_org_briva_no_active
        $conn->table('school_profiles')->insert([
            'organization_id' => $f['org_id'],
            'counterparty_id' => $f['cp_id'],
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
            'briva_customer_id' => '54447',
            'briva_number' => '168100469100079',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cp2Id = (int) $conn->table('counterparties')->insertGetId([
            'organization_id' => $f['org_id'],
            'role' => 'school',
            'code' => 'SCH-2-'.uniqid(),
            'name' => 'MI Uji 2',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $conn->table('school_profiles')->insert([
                'organization_id' => $f['org_id'],
                'counterparty_id' => $cp2Id,
                'school_level' => 'MI',
                'affiliation_status' => 'afiliasi',
                'briva_number' => '168100469100079',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected uk_sp_org_briva_no_active violation');
        } catch (QueryException $e) {
            $this->assertStringContainsString('uk_sp_org_briva_no_active', $e->getMessage());
        }

        // 3. chk_enrollments_maker_checker
        try {
            $conn->table('school_student_enrollments')->insert([
                'organization_id' => $f['org_id'],
                'counterparty_id' => $f['cp_id'],
                'academic_year_id' => $f['ay_id'],
                'semester' => 1,
                'grade_counts' => json_encode(['1' => 10]),
                'total_students' => 10,
                'status' => 'approved',
                'created_by' => $f['maker_id'],
                'approved_by' => $f['maker_id'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected chk_enrollments_maker_checker violation');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_enrollments_maker_checker', $e->getMessage());
        }

        // 4. chk_tbb_maker_checker
        try {
            $conn->table('tuition_billing_batches')->insert([
                'organization_id' => $f['org_id'],
                'batch_number' => 'TBB-SELF-1',
                'academic_year_id' => $f['ay_id'],
                'semester' => 1,
                'billing_period' => '2026-07',
                'school_level_filter' => 'ALL',
                'issue_date' => '2026-07-01',
                'due_date' => '2026-07-25',
                'fiscal_period_id' => $f['fp_id'],
                'status' => 'issued',
                'created_by' => $f['maker_id'],
                'approved_by' => $f['maker_id'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected chk_tbb_maker_checker violation');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_tbb_maker_checker', $e->getMessage());
        }
    }

    public function test_postgresql_immutability_triggers_block_mutation_of_locked_enrollments_and_issued_batches(): void
    {
        $f = $this->bootstrapPgFixtures();
        $conn = $f['conn'];

        $enrollmentId = (int) $conn->table('school_student_enrollments')->insertGetId([
            'organization_id' => $f['org_id'],
            'counterparty_id' => $f['cp_id'],
            'academic_year_id' => $f['ay_id'],
            'semester' => 1,
            'grade_counts' => json_encode(['1' => 20, '2' => 22]),
            'total_students' => 42,
            'status' => 'locked',
            'created_by' => $f['maker_id'],
            'approved_by' => $f['checker_id'],
            'approved_at' => now(),
            'locked_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $conn->table('school_student_enrollments')->where('id', $enrollmentId)->update(['total_students' => 99]);
            $this->fail('Expected immutability trigger on locked enrollment');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        $batchId = (int) $conn->table('tuition_billing_batches')->insertGetId([
            'organization_id' => $f['org_id'],
            'batch_number' => 'TBB-IMMUTABLE-1',
            'academic_year_id' => $f['ay_id'],
            'semester' => 1,
            'billing_period' => '2026-07',
            'school_level_filter' => 'MI',
            'issue_date' => '2026-07-01',
            'due_date' => '2026-07-25',
            'fiscal_period_id' => $f['fp_id'],
            'total_schools' => 1,
            'total_students' => 42,
            'total_amount' => '21000.00',
            'status' => 'issued',
            'created_by' => $f['maker_id'],
            'approved_by' => $f['checker_id'],
            'approved_at' => now(),
            'issued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $conn->table('tuition_billing_batches')->where('id', $batchId)->update(['total_amount' => '1.00']);
            $this->fail('Expected immutability trigger on issued batch');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        try {
            $conn->table('tuition_billing_batch_items')->insert([
                'organization_id' => $f['org_id'],
                'batch_id' => $batchId,
                'counterparty_id' => $f['cp_id'],
                'enrollment_id' => $enrollmentId,
                'student_count' => 42,
                'unit_tariff' => '500.00',
                'computed_amount' => '21000.00',
                'status' => 'issued',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected immutability trigger inserting into issued batch');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
    }
}
