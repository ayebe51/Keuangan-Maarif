<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlFundMasterIntegrationTest extends TestCase
{
    private function skipIfNotPostgreSql(): void
    {
        try {
            config(['database.connections.pgsql.database' => env('PG_TEST_DATABASE', 'maarif_keuangan_test')]);
            DB::purge('pgsql');
            if (DB::connection('pgsql')->getDriverName() !== 'pgsql') {
                $this->markTestSkipped('PostgreSQL connection is not active.');
            }
            DB::connection('pgsql')->select('SELECT 1');
        } catch (\Throwable $e) {
            $this->markTestSkipped('PostgreSQL server is not reachable: '.$e->getMessage());
        }
    }

    private function getFixtures(): array
    {
        $pg = DB::connection('pgsql');
        $org = $pg->table('organizations')->first();
        $this->assertNotNull($org, 'Organization fixture must exist in maarif_keuangan_test.');

        $acc2110 = $pg->table('accounts')
            ->where('organization_id', $org->id)
            ->where('code', '2110')
            ->first();
        $this->assertNotNull($acc2110, 'Account 2110 must exist in maarif_keuangan_test.');

        $period = $pg->table('fiscal_periods')
            ->where('organization_id', $org->id)
            ->first();
        $this->assertNotNull($period, 'FiscalPeriod fixture must exist in maarif_keuangan_test.');

        return [
            'org_id' => $org->id,
            'account_2110_id' => $acc2110->id,
            'period_id' => $period->id,
        ];
    }

    public function test_postgresql_funds_table_has_phase_9_1_columns_and_constraints(): void
    {
        $this->skipIfNotPostgreSql();
        $pg = DB::connection('pgsql');

        $columns = array_column(
            $pg->select("SELECT column_name FROM information_schema.columns WHERE table_name = 'funds'"),
            'column_name'
        );

        foreach (['program_id', 'academic_year', 'legacy_code', 'allow_deficit', 'closed_at', 'closed_by'] as $col) {
            $this->assertContains($col, $columns, "Column '{$col}' missing on PostgreSQL funds table.");
        }

        $constraints = array_column(
            $pg->select("SELECT conname FROM pg_constraint WHERE conrelid = 'funds'::regclass"),
            'conname'
        );

        foreach (['chk_funds_type', 'chk_funds_status', 'chk_funds_budget_non_neg', 'chk_funds_date_range'] as $con) {
            $this->assertContains($con, $constraints, "Constraint '{$con}' missing on PostgreSQL funds table.");
        }
    }

    public function test_postgresql_enforces_funds_check_constraints(): void
    {
        $this->skipIfNotPostgreSql();
        $pg = DB::connection('pgsql');
        $fx = $this->getFixtures();

        // 1. Invalid fund_type -> 23514 CHECK violation
        try {
            $pg->table('funds')->insert([
                'organization_id' => $fx['org_id'],
                'code' => 'PG91-TYPE-'.uniqid(),
                'name' => 'Invalid Type Test',
                'fund_type' => 'illegal_type',
                'account_id' => $fx['account_2110_id'],
                'budget_amount' => '1000.00',
                'status' => 'active',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected chk_funds_type violation.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23514', $e->getMessage());
        }

        // 2. Invalid status -> 23514 CHECK violation
        try {
            $pg->table('funds')->insert([
                'organization_id' => $fx['org_id'],
                'code' => 'PG91-STAT-'.uniqid(),
                'name' => 'Invalid Status Test',
                'fund_type' => 'restricted',
                'account_id' => $fx['account_2110_id'],
                'budget_amount' => '1000.00',
                'status' => 'unknown_status',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected chk_funds_status violation.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23514', $e->getMessage());
        }

        // 3. Negative budget_amount -> 23514 CHECK violation
        try {
            $pg->table('funds')->insert([
                'organization_id' => $fx['org_id'],
                'code' => 'PG91-NEG-'.uniqid(),
                'name' => 'Negative Budget Test',
                'fund_type' => 'restricted',
                'account_id' => $fx['account_2110_id'],
                'budget_amount' => '-100.00',
                'status' => 'active',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected chk_funds_budget_non_neg violation.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23514', $e->getMessage());
        }

        // 4. end_date < start_date -> 23514 CHECK violation
        try {
            $pg->table('funds')->insert([
                'organization_id' => $fx['org_id'],
                'code' => 'PG91-DATE-'.uniqid(),
                'name' => 'Invalid Date Range Test',
                'fund_type' => 'restricted',
                'account_id' => $fx['account_2110_id'],
                'start_date' => '2026-06-01',
                'end_date' => '2026-05-01',
                'budget_amount' => '0.00',
                'status' => 'active',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected chk_funds_date_range violation.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23514', $e->getMessage());
        }
    }

    public function test_postgresql_enforces_restrict_foreign_keys_on_fund_and_account(): void
    {
        $this->skipIfNotPostgreSql();
        $pg = DB::connection('pgsql');
        $fx = $this->getFixtures();

        $code = 'PG91-FK-'.uniqid();
        $fundId = null;
        $allocId = null;

        try {
            $fundId = $pg->table('funds')->insertGetId([
                'organization_id' => $fx['org_id'],
                'code' => $code,
                'name' => 'PG FK Restrict Test',
                'fund_type' => 'restricted',
                'account_id' => $fx['account_2110_id'],
                'budget_amount' => '5000000.00',
                'status' => 'active',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $allocId = $pg->table('fund_allocations')->insertGetId([
                'organization_id' => $fx['org_id'],
                'fund_id' => $fundId,
                'fiscal_period_id' => $fx['period_id'],
                'allocated_amount' => '1000000.00',
                'committed_amount' => '0.00',
                'disbursed_amount' => '0.00',
                'returned_amount' => '0.00',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Deleting Fund while FundAllocation exists MUST fail with 23503 Foreign Key Restrict
            try {
                $pg->table('funds')->where('id', $fundId)->delete();
                $this->fail('Expected FK RESTRICT violation 23503 when deleting fund with allocations.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23503', $e->getMessage());
            }

            // Deleting Account while Fund references it MUST fail with 23503 Foreign Key Restrict
            try {
                $pg->table('accounts')->where('id', $fx['account_2110_id'])->delete();
                $this->fail('Expected FK RESTRICT violation 23503 when deleting account referenced by fund.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23503', $e->getMessage());
            }
        } finally {
            if ($allocId) {
                $pg->table('fund_allocations')->where('id', $allocId)->delete();
            }
            if ($fundId) {
                $pg->table('funds')->where('id', $fundId)->delete();
            }
        }
    }
}
