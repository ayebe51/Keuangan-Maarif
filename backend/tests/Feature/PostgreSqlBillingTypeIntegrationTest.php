<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlBillingTypeIntegrationTest extends TestCase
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

        $accReceivable = DB::connection('pgsql')->table('accounts')
            ->where('organization_id', $org->id)
            ->where('code', '1210')
            ->first();

        $accRevenue = DB::connection('pgsql')->table('accounts')
            ->where('organization_id', $org->id)
            ->where('code', '4100')
            ->first();

        return [
            'org_id' => $org->id,
            'receivable_account_id' => $accReceivable->id,
            'revenue_account_id' => $accRevenue->id,
        ];
    }

    public function test_billing_types_table_exists_and_has_proper_columns(): void
    {
        $this->skipIfNotPostgreSql();

        $columns = DB::connection('pgsql')
            ->select("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = 'billing_types'");

        $this->assertNotEmpty($columns, 'Tabel billing_types harus ada di PostgreSQL maarif_keuangan.');

        $colNames = array_column($columns, 'column_name');
        $this->assertContains('organization_id', $colNames);
        $this->assertContains('code', $colNames);
        $this->assertContains('name', $colNames);
        $this->assertContains('category', $colNames);
        $this->assertContains('billing_cycle', $colNames);
        $this->assertContains('target_account_id', $colNames);
        $this->assertContains('receivable_account_id', $colNames);
        $this->assertContains('revenue_recognition_mode', $colNames);
        $this->assertContains('is_active', $colNames);
    }

    public function test_postgresql_enforces_unique_organization_and_code(): void
    {
        $this->skipIfNotPostgreSql();
        $fixtures = $this->getOrCreateFixtures();

        $uniqueCode = 'PG_TEST_'.uniqid();

        // 1. First insert should succeed
        $id1 = DB::connection('pgsql')->table('billing_types')->insertGetId([
            'organization_id' => $fixtures['org_id'],
            'code' => $uniqueCode,
            'name' => 'PostgreSQL Integration Test Fee 1',
            'category' => 'routine',
            'billing_cycle' => 'monthly',
            'target_account_id' => $fixtures['revenue_account_id'],
            'receivable_account_id' => $fixtures['receivable_account_id'],
            'revenue_recognition_mode' => 'full_accrual',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertGreaterThan(0, $id1);

        // 2. Duplicate insert with same org_id and code must throw QueryException (23505 Unique Violation)
        try {
            DB::connection('pgsql')->table('billing_types')->insert([
                'organization_id' => $fixtures['org_id'],
                'code' => $uniqueCode,
                'name' => 'PostgreSQL Integration Test Fee 2',
                'category' => 'routine',
                'billing_cycle' => 'monthly',
                'target_account_id' => $fixtures['revenue_account_id'],
                'receivable_account_id' => $fixtures['receivable_account_id'],
                'revenue_recognition_mode' => 'full_accrual',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('PostgreSQL did not enforce unique constraint uk_billing_types_org_code.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23505', $e->getMessage(), 'Expected unique violation error 23505.');
        } finally {
            DB::connection('pgsql')->table('billing_types')->where('id', $id1)->delete();
        }
    }

    public function test_postgresql_enforces_foreign_key_on_target_account(): void
    {
        $this->skipIfNotPostgreSql();
        $fixtures = $this->getOrCreateFixtures();

        try {
            DB::connection('pgsql')->table('billing_types')->insert([
                'organization_id' => $fixtures['org_id'],
                'code' => 'FK_TARGET_FAIL',
                'name' => 'FK Target Test',
                'category' => 'routine',
                'billing_cycle' => 'monthly',
                'target_account_id' => 9999999, // Non-existent account ID
                'receivable_account_id' => $fixtures['receivable_account_id'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('PostgreSQL did not enforce foreign key constraint on target_account_id.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23503', $e->getMessage(), 'Expected foreign key violation error 23503.');
        }
    }

    public function test_postgresql_enforces_foreign_key_on_receivable_account(): void
    {
        $this->skipIfNotPostgreSql();
        $fixtures = $this->getOrCreateFixtures();

        try {
            DB::connection('pgsql')->table('billing_types')->insert([
                'organization_id' => $fixtures['org_id'],
                'code' => 'FK_REC_FAIL',
                'name' => 'FK Receivable Test',
                'category' => 'routine',
                'billing_cycle' => 'monthly',
                'target_account_id' => $fixtures['revenue_account_id'],
                'receivable_account_id' => 9999999, // Non-existent account ID
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('PostgreSQL did not enforce foreign key constraint on receivable_account_id.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23503', $e->getMessage(), 'Expected foreign key violation error 23503.');
        }
    }
}
