<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlTariffIntegrationTest extends TestCase
{
    private function skipIfNotPostgreSql(): void
    {
        try {
            config(['database.connections.pgsql.database' => env('PG_TEST_DATABASE', 'maarif_keuangan_test')]);
            DB::purge('pgsql');
            $driver = DB::connection('pgsql')->getDriverName();
            if ($driver !== 'pgsql') {
                $this->markTestSkipped('PostgreSQL connection is not active.');
            }
            DB::connection('pgsql')->select('SELECT 1');
        } catch (\Throwable $e) {
            $this->markTestSkipped('PostgreSQL server is not reachable: '.$e->getMessage());
        }
    }

    private function getOrCreateFixtures(): array
    {
        $org = DB::connection('pgsql')->table('organizations')->first();
        if (! $org) {
            $orgId = DB::connection('pgsql')->table('organizations')->insertGetId([
                'name' => 'LP Ma\'arif NU PCNU Cilacap',
                'code' => 'LP-MAARIF-CLP',
                'type' => 'cabang',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $org = DB::connection('pgsql')->table('organizations')->where('id', $orgId)->first();
        }

        $user1 = DB::connection('pgsql')->table('users')->where('organization_id', $org->id)->first();
        if (! $user1) {
            $user1Id = DB::connection('pgsql')->table('users')->insertGetId([
                'name' => 'Test Maker User',
                'email' => 'maker_'.uniqid().'@test.com',
                'password' => bcrypt('password'),
                'organization_id' => $org->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $user1 = DB::connection('pgsql')->table('users')->where('id', $user1Id)->first();
        }

        $user2 = DB::connection('pgsql')->table('users')->where('organization_id', $org->id)->where('id', '!=', $user1->id)->first();
        if (! $user2) {
            $user2Id = DB::connection('pgsql')->table('users')->insertGetId([
                'name' => 'Test Checker User',
                'email' => 'checker_'.uniqid().'@test.com',
                'password' => bcrypt('password'),
                'organization_id' => $org->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $user2 = DB::connection('pgsql')->table('users')->where('id', $user2Id)->first();
        }

        $billingType = DB::connection('pgsql')->table('billing_types')
            ->where('organization_id', $org->id)
            ->first();

        if (! $billingType) {
            $accRec = DB::connection('pgsql')->table('accounts')->where('organization_id', $org->id)->where('code', '1210')->first();
            $accRev = DB::connection('pgsql')->table('accounts')->where('organization_id', $org->id)->where('code', '4100')->first();

            $btId = DB::connection('pgsql')->table('billing_types')->insertGetId([
                'organization_id' => $org->id,
                'code' => 'PG_TEST_BT_'.uniqid(),
                'name' => 'Test Billing Type PG',
                'category' => 'routine',
                'billing_cycle' => 'monthly',
                'target_account_id' => $accRev->id,
                'receivable_account_id' => $accRec->id,
                'revenue_recognition_mode' => 'full_accrual',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $billingType = DB::connection('pgsql')->table('billing_types')->where('id', $btId)->first();
        }

        return [
            'org_id' => $org->id,
            'user1_id' => $user1->id,
            'user2_id' => $user2->id,
            'billing_type_id' => $billingType->id,
        ];
    }

    public function test_tariff_versions_table_exists_and_has_proper_columns(): void
    {
        $this->skipIfNotPostgreSql();

        $columns = DB::connection('pgsql')
            ->select("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = 'tariff_versions'");

        $this->assertNotEmpty($columns, 'Tabel tariff_versions harus ada di PostgreSQL maarif_keuangan.');

        $colNames = array_column($columns, 'column_name');
        $this->assertContains('organization_id', $colNames);
        $this->assertContains('billing_type_id', $colNames);
        $this->assertContains('school_level', $colNames);
        $this->assertContains('amount', $colNames);
        $this->assertContains('effective_from', $colNames);
        $this->assertContains('effective_to', $colNames);
        $this->assertContains('version', $colNames);
        $this->assertContains('status', $colNames);
        $this->assertContains('sk_reference', $colNames);
        $this->assertContains('description', $colNames);
        $this->assertContains('created_by', $colNames);
        $this->assertContains('approved_by', $colNames);
        $this->assertContains('approved_at', $colNames);
        $this->assertContains('activated_by', $colNames);
        $this->assertContains('activated_at', $colNames);
    }

    public function test_postgresql_enforces_unique_version_constraint(): void
    {
        $this->skipIfNotPostgreSql();
        $fixtures = $this->getOrCreateFixtures();

        $prefix = 'PG_TEST_'.uniqid();
        $btId = DB::connection('pgsql')->table('billing_types')->insertGetId([
            'organization_id' => $fixtures['org_id'],
            'code' => $prefix,
            'name' => 'Unique Version Test',
            'category' => 'routine',
            'billing_cycle' => 'monthly',
            'target_account_id' => DB::connection('pgsql')->table('accounts')->where('organization_id', $fixtures['org_id'])->where('code', '4100')->value('id'),
            'receivable_account_id' => DB::connection('pgsql')->table('accounts')->where('organization_id', $fixtures['org_id'])->where('code', '1210')->value('id'),
            'revenue_recognition_mode' => 'full_accrual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            DB::connection('pgsql')->table('tariff_versions')->insert([
                'organization_id' => $fixtures['org_id'],
                'billing_type_id' => $btId,
                'school_level' => 'MI',
                'amount' => 50000.00,
                'effective_from' => '2026-01-01',
                'version' => 1,
                'status' => 'draft',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->expectException(QueryException::class);
            DB::connection('pgsql')->table('tariff_versions')->insert([
                'organization_id' => $fixtures['org_id'],
                'billing_type_id' => $btId,
                'school_level' => 'MI',
                'amount' => 55000.00,
                'effective_from' => '2026-07-01',
                'version' => 1, // Duplicate version for same org+billing_type+school_level
                'status' => 'draft',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::connection('pgsql')->table('tariff_versions')->where('billing_type_id', $btId)->delete();
            DB::connection('pgsql')->table('billing_types')->where('id', $btId)->delete();
        }
    }

    public function test_postgresql_enforces_chk_tariff_amount_positive(): void
    {
        $this->skipIfNotPostgreSql();
        $fixtures = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_tariff_amount_positive/');

        DB::connection('pgsql')->table('tariff_versions')->insert([
            'organization_id' => $fixtures['org_id'],
            'billing_type_id' => $fixtures['billing_type_id'],
            'school_level' => 'MI',
            'amount' => -100.00, // Negative amount violates CHECK
            'effective_from' => '2026-01-01',
            'version' => 9999,
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_enforces_chk_tariff_effective_range(): void
    {
        $this->skipIfNotPostgreSql();
        $fixtures = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_tariff_effective_range/');

        DB::connection('pgsql')->table('tariff_versions')->insert([
            'organization_id' => $fixtures['org_id'],
            'billing_type_id' => $fixtures['billing_type_id'],
            'school_level' => 'MTS',
            'amount' => 75000.00,
            'effective_from' => '2026-06-01',
            'effective_to' => '2026-05-01', // effective_to < effective_from violates CHECK
            'version' => 9999,
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_enforces_chk_tariff_maker_checker(): void
    {
        $this->skipIfNotPostgreSql();
        $fixtures = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_tariff_maker_checker/');

        DB::connection('pgsql')->table('tariff_versions')->insert([
            'organization_id' => $fixtures['org_id'],
            'billing_type_id' => $fixtures['billing_type_id'],
            'school_level' => 'MA',
            'amount' => 100000.00,
            'effective_from' => '2026-01-01',
            'version' => 9999,
            'status' => 'approved',
            'created_by' => $fixtures['user1_id'],
            'approved_by' => $fixtures['user1_id'], // Self-approval violates DB CHECK
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_enforces_chk_tariff_school_level(): void
    {
        $this->skipIfNotPostgreSql();
        $fixtures = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_tariff_school_level/');

        DB::connection('pgsql')->table('tariff_versions')->insert([
            'organization_id' => $fixtures['org_id'],
            'billing_type_id' => $fixtures['billing_type_id'],
            'school_level' => 'KAMPUS', // Invalid level violates CHECK
            'amount' => 100000.00,
            'effective_from' => '2026-01-01',
            'version' => 9999,
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_enforces_chk_tariff_status(): void
    {
        $this->skipIfNotPostgreSql();
        $fixtures = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_tariff_status/');

        DB::connection('pgsql')->table('tariff_versions')->insert([
            'organization_id' => $fixtures['org_id'],
            'billing_type_id' => $fixtures['billing_type_id'],
            'school_level' => 'SMP',
            'amount' => 60000.00,
            'effective_from' => '2026-01-01',
            'version' => 9999,
            'status' => 'in_limbo', // Invalid status violates CHECK
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
