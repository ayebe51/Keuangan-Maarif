<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Migration\Services\Juli2026ClassificationAndSettlementService;
use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
use App\Domain\Migration\Services\Juli2026PostingService;
use App\Domain\Migration\Services\Juli2026ReconciliationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PostgreSqlP136ReconciliationTest extends TestCase
{
    private ?int $tempOrgId = null;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if ($this->tempOrgId !== null) {
            try {
                $conn = DB::connection('pgsql');
                $dbName = $conn->selectOne('SELECT current_database() AS db')->db ?? '';
                if ($dbName === 'maarif_keuangan_test') {
                    $conn->statement('ALTER TABLE fund_ledger_entries DISABLE TRIGGER trg_fund_ledger_entries_immutable');
                    $conn->statement('ALTER TABLE reconciliation_events DISABLE TRIGGER trg_reconciliation_events_immutable');
                    $conn->statement('ALTER TABLE reconciliation_items DISABLE TRIGGER trg_reconciliation_items_lock_on_completed');
                    try {
                        $orgId = $this->tempOrgId;
                        foreach ([
                            'audit_logs',
                            'reconciliation_events',
                            'reconciliation_items',
                            'reconciliation_match_groups',
                            'reconciliations',
                            'fund_realizations',
                            'fund_ledger_entries',
                            'fund_allocations',
                            'funds',
                            'receivable_allocations',
                            'credit_balance_ledger_entries',
                            'counterparty_credit_balances',
                            'receivable_ledger_entries',
                            'payment_receipts',
                            'invoice_items',
                            'receivables',
                            'billing_types',
                            'classification_suggestions',
                            'classification_rules',
                            'journal_entry_sources',
                            'journal_lines',
                            'journal_entries',
                            'business_transactions',
                            'bank_transactions',
                            'bank_raw_sources',
                            'bank_imports',
                            'opening_balance_sources',
                            'bank_accounts',
                            'counterparty_aliases',
                            'counterparties',
                            'transaction_categories',
                            'account_mappings',
                            'programs',
                            'accounts',
                            'fiscal_periods',
                        ] as $table) {
                            if (Schema::connection('pgsql')->hasTable($table)) {
                                $conn->table($table)->where('organization_id', $orgId)->delete();
                            }
                        }
                        $conn->table('model_has_roles')
                            ->whereIn('model_id', $conn->table('users')->where('organization_id', $orgId)->pluck('id'))
                            ->delete();
                        $conn->table('users')->where('organization_id', $orgId)->delete();
                        $conn->table('organizations')->where('id', $orgId)->delete();
                    } finally {
                        $conn->statement('ALTER TABLE reconciliation_items ENABLE TRIGGER trg_reconciliation_items_lock_on_completed');
                        $conn->statement('ALTER TABLE reconciliation_events ENABLE TRIGGER trg_reconciliation_events_immutable');
                        $conn->statement('ALTER TABLE fund_ledger_entries ENABLE TRIGGER trg_fund_ledger_entries_immutable');
                    }
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P13.6 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }
            $this->tempOrgId = null;
        }

        parent::tearDown();
    }

    public function test_live_postgresql_p13_6_reconciles_all_accounts_and_is_idempotent(): void
    {
        $pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        if ($pgTestDb !== 'maarif_keuangan_test') {
            $this->markTestSkipped("Refusing live PG test on non-test DB '{$pgTestDb}'.");
        }

        try {
            Config::set('database.default', 'pgsql');
            Config::set('database.connections.pgsql.database', $pgTestDb);
            DB::purge('pgsql');
            DB::reconnect('pgsql');

            $actualDb = DB::connection('pgsql')->selectOne('SELECT current_database() AS db')->db ?? '';
            if ($actualDb !== 'maarif_keuangan_test') {
                $this->markTestSkipped("PostgreSQL test DB unavailable ({$actualDb}).");
            }
        } catch (\Throwable $e) {
            $this->markTestSkipped('PostgreSQL not reachable: '.$e->getMessage());
        }

        $this->seed(RbacSeeder::class);

        $org = Organization::create([
            'code' => 'ORG-P136-PG-'.uniqid(),
            'name' => 'Temp Org P13.6 PG Verification',
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgId = (int) $org->id;

        (new GoldenJuli2026BaselineSeeder)->seedForOrganization($org);

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Maker P13.6',
            'email' => 'p136-maker-'.uniqid().'@test.org',
            'password' => bcrypt('secret123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Checker P13.6',
            'email' => 'p136-checker-'.uniqid().'@test.org',
            'password' => bcrypt('secret123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::findByName(Role::APPROVER, 'sanctum'));

        TenantContext::setTenantId($org->id);

        app(Juli2026OpeningMigrationService::class)->migrate($org->id, $maker, $checker);
        app(Juli2026BankCashImportService::class)->importAll($org->id, $maker);
        app(Juli2026ClassificationAndSettlementService::class)->execute($org->id, $maker, $checker);
        app(Juli2026PostingService::class)->execute($org->id, $maker, $checker);

        /** @var Juli2026ReconciliationService $service */
        $service = app(Juli2026ReconciliationService::class);
        $result = $service->execute($org->id, $maker, $checker);

        $this->assertFalse($result['already_reconciled']);
        $this->assertSame(4, $result['completed_sessions']);
        $this->assertTrue($result['verification']['all_gates_passed']);
        $this->assertSame(315, $result['verification']['counts']['reconciled_bank_transactions']);
        $this->assertTrue($result['verification']['period_close_guard']['is_ready']);

        $this->assertSame('102043930.20', $result['verification']['accounts']['0106-01-000308-30-8']['bank_balance']);
        $this->assertSame('672378216.00', $result['verification']['accounts']['0106-01-000304-30-0']['bank_balance']);
        $this->assertSame('494968241.80', $result['verification']['accounts']['0106-01-000538-53-8']['bank_balance']);
        $this->assertSame('96845917.00', $result['verification']['accounts']['KAS-TUNAI-01']['bank_balance']);

        // Idempotent replay on Live PostgreSQL
        $replay = $service->execute($org->id, $maker, $checker);
        $this->assertTrue($replay['already_reconciled']);
        $this->assertTrue($replay['verification']['all_gates_passed']);
    }
}
