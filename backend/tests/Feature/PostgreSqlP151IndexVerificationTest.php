<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Organization\Services\TenantContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgreSqlP151IndexVerificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_live_postgresql_p15_1_indexes_exist_and_serve_tenant_query_plans(): void
    {
        $pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $pgTestDb);
        DB::purge('pgsql');
        DB::reconnect('pgsql');

        $conn = DB::connection('pgsql');
        $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
        $this->assertSame('maarif_keuangan_test', $currentDb);

        $expectedByTable = [
            'audit_logs' => ['idx_audit_logs_org_occurred_id'],
            'business_transactions' => ['idx_biz_tx_org_status_date_id', 'idx_biz_tx_org_date_id'],
            'bank_transactions' => ['idx_btx_org_date_id', 'idx_btx_org_dir_date'],
            'bank_imports' => ['idx_bank_imports_org_id', 'idx_bank_imports_org_created_id'],
            'payment_receipts' => ['idx_pr_org_status_date'],
        ];

        $pgIndexes = $conn->select(
            "SELECT tablename, indexname FROM pg_indexes WHERE schemaname = 'public'"
        );
        $indexSet = [];
        foreach ($pgIndexes as $row) {
            $indexSet[$row->tablename][] = $row->indexname;
        }

        foreach ($expectedByTable as $table => $names) {
            foreach ($names as $indexName) {
                $this->assertContains(
                    $indexName,
                    $indexSet[$table] ?? [],
                    "Missing index {$indexName} on {$table} in maarif_keuangan_test"
                );
            }
        }

        $orgId = (int) ($conn->table('organizations')->value('id') ?? 1);

        $queries = [
            'idx_audit_logs_org_occurred_id' => [
                'SELECT id, occurred_at FROM audit_logs WHERE organization_id = ? ORDER BY occurred_at DESC, id DESC LIMIT 25',
                [$orgId],
            ],
            'idx_biz_tx_org_status_date_id' => [
                'SELECT id, transaction_date FROM business_transactions WHERE organization_id = ? AND status = ? ORDER BY transaction_date DESC, id DESC LIMIT 25',
                [$orgId, 'posted'],
            ],
            'idx_biz_tx_org_date_id' => [
                'SELECT id, transaction_date FROM business_transactions WHERE organization_id = ? AND transaction_date >= ? ORDER BY transaction_date DESC, id DESC LIMIT 25',
                [$orgId, '2026-07-01'],
            ],
            'idx_btx_org_date_id' => [
                'SELECT id, transaction_date FROM bank_transactions WHERE organization_id = ? AND transaction_date >= ? ORDER BY transaction_date DESC, id DESC LIMIT 25',
                [$orgId, '2026-07-01'],
            ],
            'idx_btx_org_dir_date' => [
                'SELECT id, transaction_date FROM bank_transactions WHERE organization_id = ? AND direction = ? AND transaction_date >= ? LIMIT 25',
                [$orgId, 'IN', '2026-07-01'],
            ],
            'idx_bank_imports_org_id' => [
                'SELECT id FROM bank_imports WHERE organization_id = ? ORDER BY id DESC LIMIT 15',
                [$orgId],
            ],
            'idx_pr_org_status_date' => [
                'SELECT id, receipt_date FROM payment_receipts WHERE organization_id = ? AND status = ? AND receipt_date >= ? LIMIT 25',
                [$orgId, 'confirmed', '2026-07-01'],
            ],
        ];

        $conn->transaction(function () use ($conn, $queries) {
            $conn->statement('SET LOCAL enable_seqscan = off');
            foreach ($queries as $expectedIndex => [$sql, $bindings]) {
                $planRows = $conn->select('EXPLAIN (FORMAT JSON) '.$sql, $bindings);
                $planJson = (string) ($planRows[0]->{'QUERY PLAN'} ?? '');
                $this->assertStringContainsString(
                    $expectedIndex,
                    $planJson,
                    "Expected planner to utilize {$expectedIndex}; got plan: {$planJson}"
                );
            }
        });
    }
}
