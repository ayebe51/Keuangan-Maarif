<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlFundCommitmentIntegrationTest extends TestCase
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

    public function test_postgresql_enforces_fund_commitments_constraints_and_allows_non_gl_ledger_memo(): void
    {
        $this->skipIfNotPostgreSql();
        $pg = DB::connection('pgsql');

        $org = $pg->table('organizations')->first();
        $fund = $pg->table('funds')->where('organization_id', $org->id)->first();
        $period = $pg->table('fiscal_periods')->where('organization_id', $org->id)->first();
        $user = $pg->table('users')->where('organization_id', $org->id)->first();

        $this->assertNotNull($org);
        $this->assertNotNull($fund);
        $this->assertNotNull($period);
        $this->assertNotNull($user);

        $pg->beginTransaction();
        try {
            $allocId = $pg->table('fund_allocations')->insertGetId([
                'organization_id' => $org->id,
                'fund_id' => $fund->id,
                'fiscal_period_id' => $period->id,
                'allocation_number' => 'FAL-PG93-'.uniqid(),
                'allocated_amount' => '10000000.00',
                'committed_amount' => '0.00',
                'disbursed_amount' => '0.00',
                'returned_amount' => '0.00',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 1. Valid commitment + non-GL COMMITMENT_ACTIVATED ledger entry (journal_entry_id = NULL) MUST succeed
            $cmtId = $pg->table('fund_commitments')->insertGetId([
                'organization_id' => $org->id,
                'fund_id' => $fund->id,
                'fund_allocation_id' => $allocId,
                'commitment_number' => 'FCM-PG93-OK-'.uniqid(),
                'commitment_date' => '2026-03-07',
                'expires_at' => '2026-03-31',
                'description' => 'PG Valid Commitment',
                'committed_amount' => '4000000.00',
                'realized_amount' => '0.00',
                'released_amount' => '0.00',
                'status' => 'active',
                'created_by' => $user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertGreaterThan(0, $cmtId);

            $ledgerId = $pg->table('fund_ledger_entries')->insertGetId([
                'organization_id' => $org->id,
                'fund_id' => $fund->id,
                'fund_allocation_id' => $allocId,
                'entry_date' => '2026-03-07',
                'event_type' => 'COMMITMENT_ACTIVATED',
                'source_type' => 'fund_commitment',
                'source_id' => $cmtId,
                'journal_entry_id' => null,
                'credit_amount' => '0.00',
                'debit_amount' => '0.00',
                'commitment_delta' => '4000000.00',
                'running_gl_balance' => '10000000.00',
                'running_available_balance' => '6000000.00',
                'description' => 'Non-GL commitment memo',
                'created_at' => now(),
            ]);
            $this->assertGreaterThan(0, $ledgerId);

            // 2. (realized + released) > committed -> 23514 chk_fcm_amounts_valid
            $pg->statement('SAVEPOINT sp_amt');
            try {
                $pg->table('fund_commitments')->insert([
                    'organization_id' => $org->id,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocId,
                    'commitment_number' => 'FCM-PG93-OVER-'.uniqid(),
                    'commitment_date' => '2026-03-07',
                    'description' => 'Over realized+released',
                    'committed_amount' => '1000.00',
                    'realized_amount' => '600.00',
                    'released_amount' => '500.00',
                    'status' => 'active',
                    'created_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_fcm_amounts_valid violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_amt');
            }

            // 3. Maker == Checker -> 23514 chk_fcm_maker_checker
            $pg->statement('SAVEPOINT sp_sod');
            try {
                $pg->table('fund_commitments')->insert([
                    'organization_id' => $org->id,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocId,
                    'commitment_number' => 'FCM-PG93-SOD-'.uniqid(),
                    'commitment_date' => '2026-03-07',
                    'description' => 'Self approved commitment',
                    'committed_amount' => '1000.00',
                    'realized_amount' => '0.00',
                    'released_amount' => '0.00',
                    'status' => 'active',
                    'created_by' => $user->id,
                    'approved_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_fcm_maker_checker violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_sod');
            }

            // 4. expires_at < commitment_date -> 23514 chk_fcm_expiry_range
            $pg->statement('SAVEPOINT sp_exp');
            try {
                $pg->table('fund_commitments')->insert([
                    'organization_id' => $org->id,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocId,
                    'commitment_number' => 'FCM-PG93-EXP-'.uniqid(),
                    'commitment_date' => '2026-03-10',
                    'expires_at' => '2026-03-01',
                    'description' => 'Invalid expiry',
                    'committed_amount' => '1000.00',
                    'status' => 'draft',
                    'created_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_fcm_expiry_range violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_exp');
            }
        } finally {
            $pg->rollBack();
        }
    }
}
