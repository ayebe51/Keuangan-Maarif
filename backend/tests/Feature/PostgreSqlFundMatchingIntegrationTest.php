<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlFundMatchingIntegrationTest extends TestCase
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

    public function test_postgresql_enforces_fund_match_status_constraint_and_program_id_column(): void
    {
        $this->skipIfNotPostgreSql();
        $pg = DB::connection('pgsql');

        $org = $pg->table('organizations')->first();
        $fund = $pg->table('funds')->where('organization_id', $org->id)->first();
        $period = $pg->table('fiscal_periods')->where('organization_id', $org->id)->first();

        $this->assertNotNull($org);
        $this->assertNotNull($fund);
        $this->assertNotNull($period);

        // Verify journal_lines.program_id column exists in PostgreSQL
        $hasProgramCol = $pg->selectOne(
            "SELECT column_name FROM information_schema.columns WHERE table_name = 'journal_lines' AND column_name = 'program_id'"
        );
        $this->assertNotNull($hasProgramCol);

        $pg->beginTransaction();
        try {
            $allocId = $pg->table('fund_allocations')->insertGetId([
                'organization_id' => $org->id,
                'fund_id' => $fund->id,
                'fiscal_period_id' => $period->id,
                'allocation_number' => 'FAL-PG96-'.uniqid(),
                'allocated_amount' => '10000000.00',
                'committed_amount' => '0.00',
                'disbursed_amount' => '0.00',
                'returned_amount' => '0.00',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 1. chk_biz_tx_fund_match_status rejects invalid match status -> SQLSTATE 23514
            $pg->statement('SAVEPOINT sp_bad_status');
            try {
                $pg->table('business_transactions')->insert([
                    'organization_id' => $org->id,
                    'transaction_number' => 'BT-PG96-BAD-'.uniqid(),
                    'fiscal_period_id' => $period->id,
                    'transaction_date' => '2026-03-12',
                    'value_date' => '2026-03-12',
                    'transaction_type' => 'ALLOCATION_DISBURSEMENT',
                    'direction' => 'OUT',
                    'amount' => '1000000.00',
                    'fund_id' => $fund->id,
                    'matched_fund_allocation_id' => $allocId,
                    'fund_match_status' => 'INVALID_MATCH_STATE',
                    'classification_status' => 'classified',
                    'description' => 'PG96 Invalid Status',
                    'status' => 'draft',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_biz_tx_fund_match_status violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_bad_status');
            }

            // 2. Valid EXACT_MATCH + JSONB metadata inserts cleanly and updates to AUTO_REALIZED
            $btId = $pg->table('business_transactions')->insertGetId([
                'organization_id' => $org->id,
                'transaction_number' => 'BT-PG96-OK-'.uniqid(),
                'fiscal_period_id' => $period->id,
                'transaction_date' => '2026-03-12',
                'value_date' => '2026-03-12',
                'transaction_type' => 'ALLOCATION_DISBURSEMENT',
                'direction' => 'OUT',
                'amount' => '1000000.00',
                'fund_id' => $fund->id,
                'matched_fund_allocation_id' => $allocId,
                'fund_match_status' => 'EXACT_MATCH',
                'fund_match_metadata' => json_encode(['match_tier' => 'TIER_1_EXPLICIT_ALLOCATION_TOKEN']),
                'classification_status' => 'classified',
                'description' => 'PG96 Valid Match',
                'status' => 'draft',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertGreaterThan(0, $btId);

            $pg->table('business_transactions')->where('id', $btId)->update([
                'fund_match_status' => 'AUTO_REALIZED',
            ]);
            $row = $pg->table('business_transactions')->where('id', $btId)->first();
            $this->assertSame('AUTO_REALIZED', $row->fund_match_status);
            $this->assertSame($allocId, (int) $row->matched_fund_allocation_id);
        } finally {
            $pg->rollBack();
        }
    }
}
