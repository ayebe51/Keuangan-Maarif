<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlFundAllocationAndLedgerIntegrationTest extends TestCase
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
        $acc2110 = $pg->table('accounts')->where('organization_id', $org->id)->where('code', '2110')->first();
        $period = $pg->table('fiscal_periods')->where('organization_id', $org->id)->first();
        $user = $pg->table('users')->where('organization_id', $org->id)->first();
        $fund = $pg->table('funds')->where('organization_id', $org->id)->first();

        $this->assertNotNull($org);
        $this->assertNotNull($acc2110);
        $this->assertNotNull($period);
        $this->assertNotNull($user);
        $this->assertNotNull($fund);

        return [
            'org_id' => $org->id,
            'account_2110_id' => $acc2110->id,
            'period_id' => $period->id,
            'user_id' => $user->id,
            'fund_id' => $fund->id,
        ];
    }

    public function test_postgresql_remediated_fund_allocations_constraints_and_rsk_f04_return_redisburse(): void
    {
        $this->skipIfNotPostgreSql();
        $pg = DB::connection('pgsql');
        $fx = $this->getFixtures();

        $pg->beginTransaction();
        try {
            // 1. RSK-F04 FIXED: Return-then-redisburse (allocated=10M, disbursed=12M, returned=3M -> net=9M <= 10M, available=1M >= 0) MUST SUCCEED!
            $validId = $pg->table('fund_allocations')->insertGetId([
                'organization_id' => $fx['org_id'],
                'fund_id' => $fx['fund_id'],
                'fiscal_period_id' => $fx['period_id'],
                'allocation_number' => 'FAL-PG92-VALID-'.uniqid(),
                'allocation_date' => '2026-03-05',
                'source_type' => 'internal_earmark',
                'allocated_amount' => '10000000.00',
                'committed_amount' => '0.00',
                'disbursed_amount' => '12000000.00',
                'returned_amount' => '3000000.00',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertGreaterThan(0, $validId);

            // 2. RSK-F03: Phantom return (returned > disbursed) MUST fail with 23514
            $pg->statement('SAVEPOINT sp_phantom');
            try {
                $pg->table('fund_allocations')->insert([
                    'organization_id' => $fx['org_id'],
                    'fund_id' => $fx['fund_id'],
                    'fiscal_period_id' => $fx['period_id'],
                    'allocation_number' => 'FAL-PG92-PHANTOM-'.uniqid(),
                    'allocated_amount' => '10000000.00',
                    'committed_amount' => '0.00',
                    'disbursed_amount' => '1000000.00',
                    'returned_amount' => '2000000.00',
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_fund_alloc_returned_lte_disbursed violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_phantom');
            }

            // 3. GAP-06: Negative committed_amount MUST fail with 23514
            $pg->statement('SAVEPOINT sp_neg_cmt');
            try {
                $pg->table('fund_allocations')->insert([
                    'organization_id' => $fx['org_id'],
                    'fund_id' => $fx['fund_id'],
                    'fiscal_period_id' => $fx['period_id'],
                    'allocation_number' => 'FAL-PG92-NEGCMT-'.uniqid(),
                    'allocated_amount' => '10000000.00',
                    'committed_amount' => '-500.00',
                    'disbursed_amount' => '0.00',
                    'returned_amount' => '0.00',
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_fund_alloc_amounts_non_neg violation for negative committed_amount.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_neg_cmt');
            }

            // 4. RSK-F01: Negative available (allocated - committed - disbursed + returned < 0) MUST fail with 23514
            $pg->statement('SAVEPOINT sp_neg_avail');
            try {
                $pg->table('fund_allocations')->insert([
                    'organization_id' => $fx['org_id'],
                    'fund_id' => $fx['fund_id'],
                    'fiscal_period_id' => $fx['period_id'],
                    'allocation_number' => 'FAL-PG92-NEGAVAIL-'.uniqid(),
                    'allocated_amount' => '10000000.00',
                    'committed_amount' => '6000000.00',
                    'disbursed_amount' => '5000000.00',
                    'returned_amount' => '0.00',
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_fund_alloc_available_non_neg violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_neg_avail');
            }

            // 5. RSK-F08: Maker == Checker (created_by = approved_by) MUST fail with 23514
            $pg->statement('SAVEPOINT sp_sod');
            try {
                $pg->table('fund_allocations')->insert([
                    'organization_id' => $fx['org_id'],
                    'fund_id' => $fx['fund_id'],
                    'fiscal_period_id' => $fx['period_id'],
                    'allocation_number' => 'FAL-PG92-SOD-'.uniqid(),
                    'allocated_amount' => '1000000.00',
                    'committed_amount' => '0.00',
                    'disbursed_amount' => '0.00',
                    'returned_amount' => '0.00',
                    'status' => 'active',
                    'created_by' => $fx['user_id'],
                    'approved_by' => $fx['user_id'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_fund_alloc_maker_checker violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_sod');
            }
        } finally {
            $pg->rollBack();
        }
    }

    public function test_postgresql_rsk_f17_fund_ledger_entries_immutability_trigger_blocks_raw_sql_update_and_delete(): void
    {
        $this->skipIfNotPostgreSql();
        $pg = DB::connection('pgsql');
        $fx = $this->getFixtures();

        $pg->beginTransaction();
        try {
            $allocId = $pg->table('fund_allocations')->insertGetId([
                'organization_id' => $fx['org_id'],
                'fund_id' => $fx['fund_id'],
                'fiscal_period_id' => $fx['period_id'],
                'allocation_number' => 'FAL-PG92-TRG-'.uniqid(),
                'allocated_amount' => '5000000.00',
                'committed_amount' => '0.00',
                'disbursed_amount' => '0.00',
                'returned_amount' => '0.00',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $jeId = $pg->table('journal_entries')->insertGetId([
                'organization_id' => $fx['org_id'],
                'fiscal_period_id' => $fx['period_id'],
                'entry_number' => 'JE-PG92-'.uniqid(),
                'entry_date' => '2026-03-05',
                'entry_type' => 'adjustment',
                'description' => 'PG trigger test',
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Verify journal_entry_sources accepts 'fund_allocation'
            $pg->table('journal_entry_sources')->insert([
                'organization_id' => $fx['org_id'],
                'journal_entry_id' => $jeId,
                'source_type' => 'fund_allocation',
                'source_id' => $allocId,
                'leg_role' => 'primary',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Verify financial event with NULL journal_entry_id is rejected by chk_fle_gl_events_require_je
            $pg->statement('SAVEPOINT sp_je_req');
            try {
                $pg->table('fund_ledger_entries')->insert([
                    'organization_id' => $fx['org_id'],
                    'fund_id' => $fx['fund_id'],
                    'fund_allocation_id' => $allocId,
                    'entry_date' => '2026-03-05',
                    'event_type' => 'ALLOCATION_POSTED',
                    'source_type' => 'fund_allocation',
                    'source_id' => $allocId,
                    'journal_entry_id' => null,
                    'credit_amount' => '5000000.00',
                    'debit_amount' => '0.00',
                    'commitment_delta' => '0.00',
                    'running_gl_balance' => '5000000.00',
                    'running_available_balance' => '5000000.00',
                    'description' => 'Should fail without journal_entry_id',
                    'created_at' => now(),
                ]);
                $this->fail('Expected chk_fle_gl_events_require_je violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_je_req');
            }

            // Insert valid append-only entry
            $entryId = $pg->table('fund_ledger_entries')->insertGetId([
                'organization_id' => $fx['org_id'],
                'fund_id' => $fx['fund_id'],
                'fund_allocation_id' => $allocId,
                'entry_date' => '2026-03-05',
                'event_type' => 'ALLOCATION_POSTED',
                'source_type' => 'fund_allocation',
                'source_id' => $allocId,
                'journal_entry_id' => $jeId,
                'credit_amount' => '5000000.00',
                'debit_amount' => '0.00',
                'commitment_delta' => '0.00',
                'running_gl_balance' => '5000000.00',
                'running_available_balance' => '5000000.00',
                'description' => 'Valid immutable entry',
                'created_at' => now(),
            ]);

            // Raw SQL UPDATE MUST be rejected by PostgreSQL trigger with SQLSTATE P0001
            $pg->statement('SAVEPOINT sp_upd');
            try {
                $pg->table('fund_ledger_entries')->where('id', $entryId)->update(['credit_amount' => '1.00']);
                $this->fail('Expected PostgreSQL immutability trigger violation on UPDATE.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('P0001', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_upd');
            }

            // Raw SQL DELETE MUST be rejected by PostgreSQL trigger with SQLSTATE P0001
            $pg->statement('SAVEPOINT sp_del');
            try {
                $pg->table('fund_ledger_entries')->where('id', $entryId)->delete();
                $this->fail('Expected PostgreSQL immutability trigger violation on DELETE.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('P0001', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_del');
            }
        } finally {
            $pg->rollBack();
        }
    }
}
