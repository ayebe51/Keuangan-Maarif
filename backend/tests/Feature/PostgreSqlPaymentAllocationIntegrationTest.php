<?php

namespace Tests\Feature;

use App\Domain\Counterparty\Models\Counterparty;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlPaymentAllocationIntegrationTest extends TestCase
{
    private function skipIfNotPostgreSql(): void
    {
        try {
            config([
                'database.default' => 'pgsql',
                'database.connections.pgsql.database' => env('PG_TEST_DATABASE', 'maarif_keuangan_test'),
            ]);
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
                'code' => 'FP-2026-03',
                'name' => 'Maret 2026',
                'period_type' => 'monthly',
                'start_date' => '2026-03-01',
                'end_date' => '2026-03-31',
                'status' => 'open',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $period = DB::connection('pgsql')->table('fiscal_periods')->where('id', $periodId)->first();
        }

        $school = DB::connection('pgsql')->table('counterparties')
            ->where('organization_id', $org->id)
            ->where('role', Counterparty::ROLE_SCHOOL)
            ->first();

        if (! $school) {
            $schoolId = DB::connection('pgsql')->table('counterparties')->insertGetId([
                'organization_id' => $org->id,
                'name' => 'MI Ma\'arif 01 Kesugihan PG',
                'code' => 'MI-KSG-PG-'.uniqid(),
                'role' => Counterparty::ROLE_SCHOOL,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $school = DB::connection('pgsql')->table('counterparties')->where('id', $schoolId)->first();
        }

        $bankAcc = DB::connection('pgsql')->table('bank_accounts')->where('organization_id', $org->id)->first();
        if (! $bankAcc) {
            $acc1120 = DB::connection('pgsql')->table('accounts')->where('organization_id', $org->id)->where('code', '1120')->first();
            $bankAccId = DB::connection('pgsql')->table('bank_accounts')->insertGetId([
                'organization_id' => $org->id,
                'account_number' => '1234567890',
                'bank_name' => 'Bank BRI',
                'account_name' => 'LP Ma\'arif NU PCNU Cilacap',
                'account_id' => $acc1120?->id,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $bankAcc = DB::connection('pgsql')->table('bank_accounts')->where('id', $bankAccId)->first();
        }

        return [
            'org' => $org,
            'period' => $period,
            'school' => $school,
            'bank_account' => $bankAcc,
        ];
    }

    public function test_postgresql_payment_receipts_table_has_proper_columns(): void
    {
        $this->skipIfNotPostgreSql();

        $columns = DB::connection('pgsql')->getSchemaBuilder()->getColumnListing('payment_receipts');

        $this->assertContains('organization_id', $columns);
        $this->assertContains('receipt_number', $columns);
        $this->assertContains('bank_transaction_id', $columns);
        $this->assertContains('business_transaction_id', $columns);
        $this->assertContains('bank_account_id', $columns);
        $this->assertContains('counterparty_id', $columns);
        $this->assertContains('receipt_date', $columns);
        $this->assertContains('amount', $columns);
        $this->assertContains('unallocated_amount', $columns);
        $this->assertContains('currency', $columns);
        $this->assertContains('payment_method', $columns);
        $this->assertContains('status', $columns);
        $this->assertContains('review_reason', $columns);
    }

    public function test_postgresql_receivable_allocations_table_has_phase8_columns(): void
    {
        $this->skipIfNotPostgreSql();

        $columns = DB::connection('pgsql')->getSchemaBuilder()->getColumnListing('receivable_allocations');

        $this->assertContains('payment_receipt_id', $columns);
        $this->assertContains('business_transaction_id', $columns);
        $this->assertContains('allocation_number', $columns);
        $this->assertContains('status', $columns);
        $this->assertContains('reversal_journal_entry_id', $columns);
        $this->assertContains('reversed_at', $columns);
        $this->assertContains('reversed_by', $columns);
    }

    public function test_postgresql_blocks_non_positive_payment_receipt_amount(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_pr_amount_positive/i');

        DB::connection('pgsql')->table('payment_receipts')->insert([
            'organization_id' => $f['org']->id,
            'receipt_number' => 'REC-TEST-ZERO-'.uniqid(),
            'bank_account_id' => $f['bank_account']->id,
            'receipt_date' => '2026-03-10',
            'amount' => 0.00, // Invalid! <= 0
            'unallocated_amount' => 0.00,
            'currency' => 'IDR',
            'payment_method' => 'bank_transfer',
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_blocks_negative_unallocated_amount(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_pr_unallocated_non_negative/i');

        DB::connection('pgsql')->table('payment_receipts')->insert([
            'organization_id' => $f['org']->id,
            'receipt_number' => 'REC-TEST-NEG-'.uniqid(),
            'bank_account_id' => $f['bank_account']->id,
            'receipt_date' => '2026-03-10',
            'amount' => 100000.00,
            'unallocated_amount' => -50.00, // Invalid! < 0
            'currency' => 'IDR',
            'payment_method' => 'bank_transfer',
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_blocks_unallocated_greater_than_total_amount(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_pr_unallocated_le_amount/i');

        DB::connection('pgsql')->table('payment_receipts')->insert([
            'organization_id' => $f['org']->id,
            'receipt_number' => 'REC-TEST-OVER-'.uniqid(),
            'bank_account_id' => $f['bank_account']->id,
            'receipt_date' => '2026-03-10',
            'amount' => 100000.00,
            'unallocated_amount' => 150000.00, // Invalid! > amount
            'currency' => 'IDR',
            'payment_method' => 'bank_transfer',
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_blocks_invalid_payment_receipt_status(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_pr_status/i');

        DB::connection('pgsql')->table('payment_receipts')->insert([
            'organization_id' => $f['org']->id,
            'receipt_number' => 'REC-TEST-STATUS-'.uniqid(),
            'bank_account_id' => $f['bank_account']->id,
            'receipt_date' => '2026-03-10',
            'amount' => 100000.00,
            'unallocated_amount' => 100000.00,
            'currency' => 'IDR',
            'payment_method' => 'bank_transfer',
            'status' => 'invalid_status_xyz', // Invalid!
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_unique_bank_transaction_receipt_enforcement(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $bankTxId = DB::connection('pgsql')->table('bank_transactions')->insertGetId([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank_account']->id,
            'transaction_date' => '2026-03-10',
            'direction' => 'IN',
            'amount' => 500000.00,
            'fingerprint' => 'fp-uniq-'.uniqid(),
            'status' => 'unmatched',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // First receipt succeeds
        DB::connection('pgsql')->table('payment_receipts')->insert([
            'organization_id' => $f['org']->id,
            'receipt_number' => 'REC-UK-1-'.uniqid(),
            'bank_transaction_id' => $bankTxId,
            'bank_account_id' => $f['bank_account']->id,
            'receipt_date' => '2026-03-10',
            'amount' => 500000.00,
            'unallocated_amount' => 500000.00,
            'currency' => 'IDR',
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Second receipt for same bank_transaction_id MUST be blocked by unique index uk_pr_org_bank_tx
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/uk_pr_org_bank_tx/i');

        DB::connection('pgsql')->table('payment_receipts')->insert([
            'organization_id' => $f['org']->id,
            'receipt_number' => 'REC-UK-2-'.uniqid(),
            'bank_transaction_id' => $bankTxId,
            'bank_account_id' => $f['bank_account']->id,
            'receipt_date' => '2026-03-10',
            'amount' => 500000.00,
            'unallocated_amount' => 500000.00,
            'currency' => 'IDR',
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_blocks_non_positive_receivable_allocation_amount(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        // Create a test invoice
        $invoiceId = DB::connection('pgsql')->table('receivables')->insertGetId([
            'organization_id' => $f['org']->id,
            'fiscal_period_id' => $f['period']->id,
            'counterparty_id' => $f['school']->id,
            'receivable_number' => 'INV-ALLOC-TEST-'.uniqid(),
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-05',
            'due_date' => '2026-03-25',
            'original_amount' => 500000.00,
            'outstanding_amount' => 500000.00,
            'status' => 'issued',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Create dummy journal entry
        $jeId = DB::connection('pgsql')->table('journal_entries')->insertGetId([
            'organization_id' => $f['org']->id,
            'fiscal_period_id' => $f['period']->id,
            'entry_number' => 'JRN-ALLOC-'.uniqid(),
            'entry_date' => '2026-03-10',
            'entry_type' => 'payment',
            'description' => 'Dummy payment journal',
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_alloc_amount_positive/i');

        DB::connection('pgsql')->table('receivable_allocations')->insert([
            'organization_id' => $f['org']->id,
            'receivable_id' => $invoiceId,
            'journal_entry_id' => $jeId,
            'allocation_date' => '2026-03-10',
            'amount' => 0.00, // Invalid! <= 0
            'allocation_type' => 'payment',
            'status' => 'allocated',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_postgresql_permits_receivable_allocation_in_journal_entry_sources(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->getOrCreateFixtures();

        $jeId = DB::connection('pgsql')->table('journal_entries')->insertGetId([
            'organization_id' => $f['org']->id,
            'fiscal_period_id' => $f['period']->id,
            'entry_number' => 'JRN-SRC-'.uniqid(),
            'entry_date' => '2026-03-10',
            'entry_type' => 'payment',
            'description' => 'Test source journal',
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Test inserting source_type = 'receivable_allocation'
        $sourceId = DB::connection('pgsql')->table('journal_entry_sources')->insertGetId([
            'organization_id' => $f['org']->id,
            'journal_entry_id' => $jeId,
            'source_type' => 'receivable_allocation',
            'source_id' => rand(1000000, 9999999),
            'leg_role' => 'primary',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertGreaterThan(0, $sourceId);
    }
}
