<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlFundReturnIntegrationTest extends TestCase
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

    public function test_postgresql_enforces_fund_returns_constraints_and_return_then_redisburse_flow(): void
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
                'allocation_number' => 'FAL-PG95-'.uniqid(),
                'allocated_amount' => '10000000.00',
                'committed_amount' => '0.00',
                'disbursed_amount' => '8000000.00',
                'returned_amount' => '0.00',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $frlId = $pg->table('fund_realizations')->insertGetId([
                'organization_id' => $org->id,
                'fund_id' => $fund->id,
                'fund_allocation_id' => $allocId,
                'fiscal_period_id' => $period->id,
                'realization_number' => 'FRL-PG95-'.uniqid(),
                'realization_date' => '2026-03-12',
                'bank_account_id' => $bank->id,
                'amount' => '8000000.00',
                'returned_amount' => '0.00',
                'from_committed' => false,
                'description' => 'PG95 Realization',
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $btId = $pg->table('business_transactions')->insertGetId([
                'organization_id' => $org->id,
                'transaction_number' => 'BT-PG95-'.uniqid(),
                'fiscal_period_id' => $period->id,
                'transaction_date' => '2026-03-20',
                'value_date' => '2026-03-20',
                'transaction_type' => 'DIRECT_INCOME',
                'direction' => 'IN',
                'amount' => '3000000.00',
                'classification_status' => 'classified',
                'description' => 'PG95 Return BT',
                'status' => 'draft',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 1. chk_frt_amount_positive -> 23514
            $pg->statement('SAVEPOINT sp_amt');
            try {
                $pg->table('fund_returns')->insert([
                    'organization_id' => $org->id,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocId,
                    'fund_realization_id' => $frlId,
                    'fiscal_period_id' => $period->id,
                    'return_number' => 'FRT-PG95-ZERO-'.uniqid(),
                    'return_date' => '2026-03-20',
                    'bank_account_id' => $bank->id,
                    'amount' => '0.00',
                    'reason' => 'Zero return illegal',
                    'status' => 'draft',
                    'created_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_frt_amount_positive violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_amt');
            }

            // 2. chk_frt_maker_checker -> 23514
            $pg->statement('SAVEPOINT sp_sod');
            try {
                $pg->table('fund_returns')->insert([
                    'organization_id' => $org->id,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocId,
                    'fund_realization_id' => $frlId,
                    'fiscal_period_id' => $period->id,
                    'return_number' => 'FRT-PG95-SOD-'.uniqid(),
                    'return_date' => '2026-03-20',
                    'bank_account_id' => $bank->id,
                    'amount' => '1000000.00',
                    'reason' => 'Self approval',
                    'status' => 'posted',
                    'created_by' => $user->id,
                    'approved_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_frt_maker_checker violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_sod');
            }

            // 3. Valid return + uk_frt_org_bt_posted partial unique index
            $frt1 = $pg->table('fund_returns')->insertGetId([
                'organization_id' => $org->id,
                'fund_id' => $fund->id,
                'fund_allocation_id' => $allocId,
                'fund_realization_id' => $frlId,
                'fiscal_period_id' => $period->id,
                'return_number' => 'FRT-PG95-OK-'.uniqid(),
                'return_date' => '2026-03-20',
                'bank_account_id' => $bank->id,
                'business_transaction_id' => $btId,
                'amount' => '3000000.00',
                'reason' => 'LPJ sisa dana 3M',
                'status' => 'posted',
                'created_by' => $user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertGreaterThan(0, $frt1);

            $pg->statement('SAVEPOINT sp_dup_bt');
            try {
                $pg->table('fund_returns')->insert([
                    'organization_id' => $org->id,
                    'fund_id' => $fund->id,
                    'fund_allocation_id' => $allocId,
                    'fund_realization_id' => $frlId,
                    'fiscal_period_id' => $period->id,
                    'return_number' => 'FRT-PG95-DUP-'.uniqid(),
                    'return_date' => '2026-03-20',
                    'bank_account_id' => $bank->id,
                    'business_transaction_id' => $btId,
                    'amount' => '1000000.00',
                    'reason' => 'Duplicate posted return on same BT',
                    'status' => 'posted',
                    'created_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected uk_frt_org_bt_posted unique violation 23505.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23505', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_dup_bt');
            }

            // 4. Verify live PostgreSQL return-then-redisburse update on fund_allocations succeeds (RSK-F04):
            // returned=3M, then redisburse 4M -> gross disbursed=12M (>10M), net=9M (<=10M), available=1M (>=0)
            $pg->table('fund_allocations')->where('id', $allocId)->update([
                'returned_amount' => '3000000.00',
                'disbursed_amount' => '12000000.00',
            ]);
            $updated = $pg->table('fund_allocations')->where('id', $allocId)->first();
            $this->assertSame('12000000.00', $updated->disbursed_amount);
            $this->assertSame('3000000.00', $updated->returned_amount);
        } finally {
            $pg->rollBack();
        }
    }
}
