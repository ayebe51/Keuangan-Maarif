<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlInvoiceIntegrationTest extends TestCase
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

        $period = DB::connection('pgsql')->table('fiscal_periods')
            ->where('organization_id', $org->id)
            ->where('status', 'open')
            ->first();

        if (! $period) {
            $periodId = DB::connection('pgsql')->table('fiscal_periods')->insertGetId([
                'organization_id' => $org->id,
                'code' => 'FY'.uniqid(),
                'name' => 'Tahun Buku 2026',
                'period_type' => 'annual',
                'start_date' => '2026-01-01',
                'end_date' => '2026-12-31',
                'status' => 'open',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $period = DB::connection('pgsql')->table('fiscal_periods')->where('id', $periodId)->first();
        }

        $school = DB::connection('pgsql')->table('counterparties')
            ->where('organization_id', $org->id)
            ->where('role', 'school')
            ->first();

        if (! $school) {
            $schoolId = DB::connection('pgsql')->table('counterparties')->insertGetId([
                'organization_id' => $org->id,
                'role' => 'school',
                'name' => 'MI PG Integration School',
                'code' => 'MI-PG-'.uniqid(),
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $school = DB::connection('pgsql')->table('counterparties')->where('id', $schoolId)->first();
        }

        $user1 = DB::connection('pgsql')->table('users')->where('organization_id', $org->id)->first();
        if (! $user1) {
            $user1Id = DB::connection('pgsql')->table('users')->insertGetId([
                'name' => 'PG Maker User',
                'email' => 'maker_inv_'.uniqid().'@test.com',
                'password' => bcrypt('password'),
                'organization_id' => $org->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $user1 = DB::connection('pgsql')->table('users')->where('id', $user1Id)->first();
        }

        $billingType = DB::connection('pgsql')->table('billing_types')->where('organization_id', $org->id)->first();
        if (! $billingType) {
            $accRec = DB::connection('pgsql')->table('accounts')->where('organization_id', $org->id)->where('code', '1210')->first();
            $accRev = DB::connection('pgsql')->table('accounts')->where('organization_id', $org->id)->where('code', '4100')->first();

            $btId = DB::connection('pgsql')->table('billing_types')->insertGetId([
                'organization_id' => $org->id,
                'code' => 'BT_PG_'.uniqid(),
                'name' => 'Billing Type PG',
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
            'period_id' => $period->id,
            'school_id' => $school->id,
            'user1_id' => $user1->id,
            'billing_type_id' => $billingType->id,
        ];
    }

    public function test_receivables_table_has_upgraded_phase8_columns(): void
    {
        $this->skipIfNotPostgreSql();

        $columns = DB::connection('pgsql')
            ->select("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = 'receivables'");

        $this->assertNotEmpty($columns);
        $colNames = array_column($columns, 'column_name');

        $this->assertContains('subtotal_amount', $colNames);
        $this->assertContains('discount_amount', $colNames);
        $this->assertContains('paid_amount', $colNames);
        $this->assertContains('posted_journal_entry_id', $colNames);
        $this->assertContains('approved_by', $colNames);
        $this->assertContains('approved_at', $colNames);
        $this->assertContains('billing_period', $colNames);
    }

    public function test_invoice_items_table_exists_and_has_proper_columns(): void
    {
        $this->skipIfNotPostgreSql();

        $columns = DB::connection('pgsql')
            ->select("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = 'invoice_items'");

        $this->assertNotEmpty($columns);
        $colNames = array_column($columns, 'column_name');

        $this->assertContains('organization_id', $colNames);
        $this->assertContains('receivable_id', $colNames);
        $this->assertContains('billing_type_id', $colNames);
        $this->assertContains('tariff_version_id', $colNames);
        $this->assertContains('item_name', $colNames);
        $this->assertContains('quantity', $colNames);
        $this->assertContains('unit_price', $colNames);
        $this->assertContains('amount', $colNames);
    }

    public function test_receivable_ledger_entries_table_exists_and_has_proper_columns(): void
    {
        $this->skipIfNotPostgreSql();

        $columns = DB::connection('pgsql')
            ->select("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = 'receivable_ledger_entries'");

        $this->assertNotEmpty($columns);
        $colNames = array_column($columns, 'column_name');

        $this->assertContains('organization_id', $colNames);
        $this->assertContains('receivable_id', $colNames);
        $this->assertContains('counterparty_id', $colNames);
        $this->assertContains('entry_date', $colNames);
        $this->assertContains('entry_type', $colNames);
        $this->assertContains('debit_amount', $colNames);
        $this->assertContains('credit_amount', $colNames);
        $this->assertContains('running_balance', $colNames);
        $this->assertContains('reference_type', $colNames);
        $this->assertContains('reference_id', $colNames);
        $this->assertContains('journal_entry_id', $colNames);
    }

    public function test_postgresql_enforces_chk_receivables_paid_non_negative(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_receivables_paid_non_negative/');

        DB::connection('pgsql')->table('receivables')->insert([
            'organization_id' => $f['org_id'],
            'fiscal_period_id' => $f['period_id'],
            'counterparty_id' => $f['school_id'],
            'receivable_number' => 'INV/PG/TEST/'.uniqid(),
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'original_amount' => 100000.00,
            'outstanding_amount' => 100000.00,
            'paid_amount' => -500.00, // Negative paid_amount violates CHECK
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_enforces_chk_receivables_maker_checker(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_receivables_maker_checker/');

        DB::connection('pgsql')->table('receivables')->insert([
            'organization_id' => $f['org_id'],
            'fiscal_period_id' => $f['period_id'],
            'counterparty_id' => $f['school_id'],
            'receivable_number' => 'INV/PG/TEST/'.uniqid(),
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'original_amount' => 100000.00,
            'outstanding_amount' => 100000.00,
            'paid_amount' => 0.00,
            'status' => 'approved',
            'created_by' => $f['user1_id'],
            'approved_by' => $f['user1_id'], // Self-approval violates DB CHECK
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_enforces_chk_invoice_items_quantity_positive(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $rcvId = DB::connection('pgsql')->table('receivables')->insertGetId([
            'organization_id' => $f['org_id'],
            'fiscal_period_id' => $f['period_id'],
            'counterparty_id' => $f['school_id'],
            'receivable_number' => 'INV/PG/TEST/'.uniqid(),
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'original_amount' => 100000.00,
            'outstanding_amount' => 100000.00,
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->expectException(QueryException::class);
            $this->expectExceptionMessageMatches('/chk_invoice_items_quantity_positive/');

            DB::connection('pgsql')->table('invoice_items')->insert([
                'organization_id' => $f['org_id'],
                'receivable_id' => $rcvId,
                'billing_type_id' => $f['billing_type_id'],
                'item_name' => 'Item Zero Quantity',
                'quantity' => 0, // Quantity <= 0 violates CHECK
                'unit_price' => 50000.00,
                'amount' => 0.00,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::connection('pgsql')->table('receivables')->where('id', $rcvId)->delete();
        }
    }

    public function test_postgresql_enforces_chk_invoice_items_amount_formula(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $rcvId = DB::connection('pgsql')->table('receivables')->insertGetId([
            'organization_id' => $f['org_id'],
            'fiscal_period_id' => $f['period_id'],
            'counterparty_id' => $f['school_id'],
            'receivable_number' => 'INV/PG/TEST/'.uniqid(),
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'original_amount' => 100000.00,
            'outstanding_amount' => 100000.00,
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->expectException(QueryException::class);
            $this->expectExceptionMessageMatches('/chk_invoice_items_amount_formula/');

            DB::connection('pgsql')->table('invoice_items')->insert([
                'organization_id' => $f['org_id'],
                'receivable_id' => $rcvId,
                'billing_type_id' => $f['billing_type_id'],
                'item_name' => 'Item Bad Amount',
                'quantity' => 2,
                'unit_price' => 50000.00,
                'amount' => 88888.00, // 2 * 50000 != 88888 violates CHECK
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::connection('pgsql')->table('receivables')->where('id', $rcvId)->delete();
        }
    }

    public function test_postgresql_enforces_chk_rle_exactly_one_side(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $rcvId = DB::connection('pgsql')->table('receivables')->insertGetId([
            'organization_id' => $f['org_id'],
            'fiscal_period_id' => $f['period_id'],
            'counterparty_id' => $f['school_id'],
            'receivable_number' => 'INV/PG/TEST/'.uniqid(),
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'original_amount' => 100000.00,
            'outstanding_amount' => 100000.00,
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->expectException(QueryException::class);
            $this->expectExceptionMessageMatches('/chk_rle_exactly_one_side/');

            DB::connection('pgsql')->table('receivable_ledger_entries')->insert([
                'organization_id' => $f['org_id'],
                'receivable_id' => $rcvId,
                'counterparty_id' => $f['school_id'],
                'entry_date' => '2026-03-01',
                'entry_type' => 'INVOICE_ISSUED',
                'debit_amount' => 50000.00,
                'credit_amount' => 50000.00, // Both sides positive violates CHECK
                'running_balance' => 50000.00,
                'reference_type' => 'receivables',
                'reference_id' => $rcvId,
                'created_at' => now(),
            ]);
        } finally {
            DB::connection('pgsql')->table('receivables')->where('id', $rcvId)->delete();
        }
    }

    public function test_postgresql_permits_receivable_in_journal_entry_sources(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        // Ensure there is a journal entry
        $je = DB::connection('pgsql')->table('journal_entries')->where('organization_id', $f['org_id'])->first();
        if (! $je) {
            $jeId = DB::connection('pgsql')->table('journal_entries')->insertGetId([
                'organization_id' => $f['org_id'],
                'fiscal_period_id' => $f['period_id'],
                'entry_number' => 'JE-TEST-'.uniqid(),
                'entry_date' => '2026-03-01',
                'entry_type' => 'receivable',
                'description' => 'Test Journal',
                'status' => 'draft',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $je = DB::connection('pgsql')->table('journal_entries')->where('id', $jeId)->first();
        }

        $sourceId = DB::connection('pgsql')->table('journal_entry_sources')->insertGetId([
            'organization_id' => $f['org_id'],
            'journal_entry_id' => $je->id,
            'source_type' => 'receivable', // Validated against chk_je_sources_type
            'source_id' => 999999,
            'leg_role' => 'primary',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertGreaterThan(0, $sourceId);
        DB::connection('pgsql')->table('journal_entry_sources')->where('id', $sourceId)->delete();
    }
}
