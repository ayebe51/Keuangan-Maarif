<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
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

class PostgreSqlP132OpeningMigrationTest extends TestCase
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
                    try {
                        $orgId = $this->tempOrgId;
                        foreach ([
                            'audit_logs',
                            'fund_ledger_entries',
                            'fund_allocations',
                            'funds',
                            'receivable_ledger_entries',
                            'invoice_items',
                            'receivables',
                            'billing_types',
                            'opening_balance_sources',
                            'journal_entry_sources',
                            'journal_lines',
                            'journal_entries',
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
                        $conn->statement('ALTER TABLE fund_ledger_entries ENABLE TRIGGER trg_fund_ledger_entries_immutable');
                    }
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P13.2 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }
            $this->tempOrgId = null;
        }

        parent::tearDown();
    }

    public function test_live_postgresql_p13_2_opening_balance_ar_and_fund_migration(): void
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
            'code' => 'ORG-P132-PG-'.uniqid(),
            'name' => 'Temp Org P13.2 PG Verification',
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgId = (int) $org->id;

        (new GoldenJuli2026BaselineSeeder)->seedForOrganization($org);

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Maker P13.2',
            'email' => 'p132-maker-'.uniqid().'@test.org',
            'password' => bcrypt('secret123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Checker P13.2',
            'email' => 'p132-checker-'.uniqid().'@test.org',
            'password' => bcrypt('secret123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::findByName(Role::APPROVER, 'sanctum'));

        TenantContext::setTenantId($org->id);

        /** @var Juli2026OpeningMigrationService $service */
        $service = app(Juli2026OpeningMigrationService::class);
        $result = $service->migrate($org->id, $maker, $checker);

        $this->assertFalse($result['already_migrated']);
        $this->assertSame('1481391404.00', $result['cash_and_bank']['total_amount']);
        $this->assertSame('606403478.00', $result['receivables']['total_amount']);
        $this->assertSame('2160741932.00', $result['funds']['total_amount']);
        $this->assertTrue($result['verification']['all_gates_passed']);
        $this->assertSame('2087794882.00', $result['verification']['total_assets']);
        $this->assertSame('-72947050.00', $result['verification']['equity_3100_credit_net']);
        $this->assertSame('BALANCED', $result['verification']['ar_reconciliation_status']);
        $this->assertSame('BALANCED', $result['verification']['fund_reconciliation_status']);

        // Idempotent replay on live PostgreSQL
        $replay = $service->migrate($org->id, $maker, $checker);
        $this->assertTrue($replay['already_migrated']);
        $this->assertSame(0, $replay['receivables']['created_count']);
        $this->assertSame(0, $replay['funds']['created_count']);
    }
}
