<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlReconciliationSchemaIntegrationTest extends TestCase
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

    public function test_postgresql_enforces_phase10_check_constraints_unique_indexes_and_immutability_triggers(): void
    {
        $this->skipIfNotPostgreSql();
        $pg = DB::connection('pgsql');

        $org = $pg->table('organizations')->first();
        $bank = $pg->table('bank_accounts')->where('organization_id', $org->id)->first();
        $period = $pg->table('fiscal_periods')->where('organization_id', $org->id)->first();
        $users = $pg->table('users')->where('organization_id', $org->id)->limit(2)->get();

        $this->assertNotNull($org);
        $this->assertNotNull($bank);
        $this->assertNotNull($period);
        $makerId = $users[0]->id;
        $checkerId = isset($users[1]) ? $users[1]->id : null;

        // Verify journal_entry_sources constraint accepts 'reconciliation_adjustment'
        $jeCheck = $pg->selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'chk_je_sources_type'");
        $this->assertNotNull($jeCheck);
        $this->assertStringContainsString('reconciliation_adjustment', $jeCheck->def);

        $pg->beginTransaction();
        try {
            // 1. Completed reconciliation with unexplained_difference != 0.00 -> blocked 23514
            $pg->statement('SAVEPOINT sp_unexplained');
            try {
                $pg->table('reconciliations')->insert([
                    'organization_id' => $org->id,
                    'bank_account_id' => $bank->id,
                    'fiscal_period_id' => $period->id,
                    'reconciliation_number' => 'REC-PG10-UNEXP-'.uniqid(),
                    'reconciliation_date' => '2026-03-31',
                    'period_start' => '2026-03-01',
                    'period_end' => '2026-03-31',
                    'bank_balance' => '1000000.00',
                    'book_balance' => '950000.00',
                    'difference' => '50000.00',
                    'unexplained_difference' => '50000.00',
                    'status' => 'completed',
                    'created_by' => $makerId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_recon_completed_zero_unexplained violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_unexplained');
            }

            // 2. Self-approval on reconciliation -> blocked 23514
            $pg->statement('SAVEPOINT sp_sod');
            try {
                $pg->table('reconciliations')->insert([
                    'organization_id' => $org->id,
                    'bank_account_id' => $bank->id,
                    'fiscal_period_id' => $period->id,
                    'reconciliation_number' => 'REC-PG10-SOD-'.uniqid(),
                    'reconciliation_date' => '2026-03-31',
                    'period_start' => '2026-03-01',
                    'period_end' => '2026-03-31',
                    'bank_balance' => '1000000.00',
                    'book_balance' => '1000000.00',
                    'difference' => '0.00',
                    'unexplained_difference' => '0.00',
                    'status' => 'completed',
                    'created_by' => $makerId,
                    'completed_by' => $makerId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_recon_maker_checker violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_sod');
            }

            // 3. Insert valid in_progress reconciliation + test duplicate active session partial unique index -> 23505
            $recId = $pg->table('reconciliations')->insertGetId([
                'organization_id' => $org->id,
                'bank_account_id' => $bank->id,
                'fiscal_period_id' => $period->id,
                'reconciliation_number' => 'REC-PG10-OK-'.uniqid(),
                'reconciliation_date' => '2026-03-31',
                'period_start' => '2026-03-01',
                'period_end' => '2026-03-31',
                'bank_balance' => '1000000.00',
                'book_balance' => '1000000.00',
                'difference' => '0.00',
                'unexplained_difference' => '0.00',
                'status' => 'in_progress',
                'created_by' => $makerId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $pg->statement('SAVEPOINT sp_dup_session');
            try {
                $pg->table('reconciliations')->insert([
                    'organization_id' => $org->id,
                    'bank_account_id' => $bank->id,
                    'fiscal_period_id' => $period->id,
                    'reconciliation_number' => 'REC-PG10-DUP-'.uniqid(),
                    'reconciliation_date' => '2026-03-31',
                    'period_start' => '2026-03-01',
                    'period_end' => '2026-03-31',
                    'bank_balance' => '1000000.00',
                    'book_balance' => '1000000.00',
                    'difference' => '0.00',
                    'unexplained_difference' => '0.00',
                    'status' => 'draft',
                    'created_by' => $makerId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected uk_recon_org_bank_period_active violation 23505.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23505', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_dup_session');
            }

            // 4. Test append-only trigger trg_reconciliation_events_immutable -> P0001
            $evtId = $pg->table('reconciliation_events')->insertGetId([
                'organization_id' => $org->id,
                'reconciliation_id' => $recId,
                'event_type' => 'SESSION_CREATED',
                'actor_id' => $makerId,
                'payload' => json_encode(['status' => 'in_progress']),
                'created_at' => now(),
            ]);

            $pg->statement('SAVEPOINT sp_evt_immutable');
            try {
                $pg->table('reconciliation_events')->where('id', $evtId)->update(['reason' => 'Tampered']);
                $this->fail('Expected P0001 from trg_reconciliation_events_immutable.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('P0001', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_evt_immutable');
            }

            // 5. Finalize reconciliation to completed, then test trg_reconciliation_items_lock_on_completed -> P0001
            $pg->table('reconciliations')->where('id', $recId)->update([
                'status' => 'completed',
                'completed_by' => $checkerId,
                'completed_at' => now(),
            ]);

            $pg->statement('SAVEPOINT sp_item_lock');
            try {
                $pg->table('reconciliation_items')->insert([
                    'organization_id' => $org->id,
                    'reconciliation_id' => $recId,
                    'item_type' => 'timing_difference',
                    'reconciliation_side' => 'bank',
                    'match_level' => 'L4',
                    'match_status' => 'pending_approval',
                    'amount' => '10000.00',
                    'signed_adjustment_amount' => '10000.00',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected P0001 from trg_reconciliation_items_lock_on_completed.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('P0001', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_item_lock');
            }
        } finally {
            $pg->rollBack();
        }
    }
}
