<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlFundRealizationIntegrationTest extends TestCase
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

    public function test_postgresql_enforces_fund_realizations_constraints_and_rsk_f15_partial_unique_index(): void
    {
        $this->skipIfNotPostgreSql();
        $pg = DB::connection('pgsql');

        $org = $pg->table('organizations')->first();
        $fund = $pg->table('funds')->where('organization_id', $org->id)->first();
        $period = $pg->table('fiscal_periods')->where('organization_id', $org->id)->first();
        $bank = $pg->table('bank_accounts')->where('organization_id', $org->id)->first();
        $user = $pg->table('users')->where('organization_id', $org->id)->first();

        $this->assertNotNull($org);
        $this->assertNotNull($fund);
        $this->assertNotNull($period);
        $this->assertNotNull($bank);
        $this->assertNotNull($user);

        $pg->beginTransaction();
        try {
            $allocId = $pg->table('fund_allocations')->insertGetId([
                'organization_id' => $org->id,
                'fund_id' => $fund->id,
                'fiscal_period_id' => $period->id,
                'allocation_number' => 'FAL-PG94-'.uniqid(),
                'allocated_amount' => '20000000.00',
                'committed_amount' => '0.00',
                'disbursed_amount' => '0.00',
                'returned_amount' => '0.00',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $btId = $pg->table('business_transactions')->insertGetId([
                'organization_id' => $org->id,
                'transaction_number' => 'BT-PG94-'.uniqid(),
                'fiscal_period_id' => $period->id,
                'transaction_date' => '2026-03-12',
                'value_date' => '2026-03-12',
                'transaction_type' => 'ALLOCATION_DISBURSEMENT',
                'direction' => 'OUT',
                'amount' => '5000000.00',
                'classification_status' => 'classified',
                'description' => 'PG94 BT Fixture',
                'status' => 'draft',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 1. chk_frl_from_committed_link: from_committed=true with NULL fund_commitment_id -> 23514
            $pg->statement('SAVEPOINT sp_cmt_link');
            try {
                $pg->table('fund_realizations')->insert([
                    'organization_id' => $org->id,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocId,
                    'fund_commitment_id' => null,
                    'fiscal_period_id' => $period->id,
                    'realization_number' => 'FRL-PG94-CMT-'.uniqid(),
                    'realization_date' => '2026-03-12',
                    'bank_account_id' => $bank->id,
                    'amount' => '1000000.00',
                    'from_committed' => true,
                    'description' => 'Missing commitment link',
                    'status' => 'draft',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_frl_from_committed_link violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_cmt_link');
            }

            // 2. chk_frl_maker_checker: created_by = approved_by -> 23514
            $pg->statement('SAVEPOINT sp_sod');
            try {
                $pg->table('fund_realizations')->insert([
                    'organization_id' => $org->id,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocId,
                    'fiscal_period_id' => $period->id,
                    'realization_number' => 'FRL-PG94-SOD-'.uniqid(),
                    'realization_date' => '2026-03-12',
                    'bank_account_id' => $bank->id,
                    'amount' => '1000000.00',
                    'from_committed' => false,
                    'description' => 'Self approval violation',
                    'status' => 'posted',
                    'created_by' => $user->id,
                    'approved_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_frl_maker_checker violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_sod');
            }

            // 3. chk_frl_returned_bounds: returned_amount > amount -> 23514
            $pg->statement('SAVEPOINT sp_ret');
            try {
                $pg->table('fund_realizations')->insert([
                    'organization_id' => $org->id,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocId,
                    'fiscal_period_id' => $period->id,
                    'realization_number' => 'FRL-PG94-RET-'.uniqid(),
                    'realization_date' => '2026-03-12',
                    'bank_account_id' => $bank->id,
                    'amount' => '1000000.00',
                    'returned_amount' => '1500000.00',
                    'from_committed' => false,
                    'description' => 'Excessive returned amount',
                    'status' => 'posted',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_frl_returned_bounds violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_ret');
            }

            // 4. RSK-F15 Partial Unique Index uk_frl_org_bt_posted:
            // First posted realization on btId succeeds
            $frl1 = $pg->table('fund_realizations')->insertGetId([
                'organization_id' => $org->id,
                'fund_id' => $fund->id,
                'fund_allocation_id' => $allocId,
                'fiscal_period_id' => $period->id,
                'realization_number' => 'FRL-PG94-BT1-'.uniqid(),
                'realization_date' => '2026-03-12',
                'bank_account_id' => $bank->id,
                'business_transaction_id' => $btId,
                'amount' => '5000000.00',
                'from_committed' => false,
                'description' => 'First posted realization',
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertGreaterThan(0, $frl1);

            // Second posted realization on SAME btId MUST fail with 23505 unique violation
            $pg->statement('SAVEPOINT sp_dup_bt');
            try {
                $pg->table('fund_realizations')->insert([
                    'organization_id' => $org->id,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocId,
                    'fiscal_period_id' => $period->id,
                    'realization_number' => 'FRL-PG94-BT2-'.uniqid(),
                    'realization_date' => '2026-03-12',
                    'bank_account_id' => $bank->id,
                    'business_transaction_id' => $btId,
                    'amount' => '5000000.00',
                    'from_committed' => false,
                    'description' => 'Duplicate posted realization on same BT',
                    'status' => 'posted',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected uk_frl_org_bt_posted unique violation 23505.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23505', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_dup_bt');
            }

            // Reversing frl1 allows a new posted realization on btId
            $pg->table('fund_realizations')->where('id', $frl1)->update(['status' => 'reversed']);
            $frl3 = $pg->table('fund_realizations')->insertGetId([
                'organization_id' => $org->id,
                'fund_id' => $fund->id,
                'fund_allocation_id' => $allocId,
                'fiscal_period_id' => $period->id,
                'realization_number' => 'FRL-PG94-BT3-'.uniqid(),
                'realization_date' => '2026-03-13',
                'bank_account_id' => $bank->id,
                'business_transaction_id' => $btId,
                'amount' => '5000000.00',
                'from_committed' => false,
                'description' => 'Re-posted realization after reversal',
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertGreaterThan(0, $frl3);
        } finally {
            $pg->rollBack();
        }
    }
}
