<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

class PostgreSqlP133BankCashImportTest extends TestCase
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
                    $orgId = $this->tempOrgId;
                    PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn, $orgId) {
                        foreach ([
                            'audit_logs',
                            'bank_transactions',
                            'bank_raw_sources',
                            'bank_imports',
                            'billing_types',
                            'funds',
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
                    });
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P13.3 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }
            $this->tempOrgId = null;
        }

        parent::tearDown();
    }

    public function test_live_postgresql_p13_3_imports_314_rows_and_prevents_duplicates(): void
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
            'code' => 'ORG-P133-PG-'.uniqid(),
            'name' => 'Temp Org P13.3 PG Verification',
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgId = (int) $org->id;

        (new GoldenJuli2026BaselineSeeder)->seedForOrganization($org);

        $actor = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Operator P13.3',
            'email' => 'p133-operator-'.uniqid().'@test.org',
            'password' => bcrypt('secret123'),
            'is_active' => true,
        ]);
        $actor->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));

        TenantContext::setTenantId($org->id);

        /** @var Juli2026BankCashImportService $service */
        $service = app(Juli2026BankCashImportService::class);
        $result = $service->importAll($org->id, $actor);

        $this->assertFalse($result['already_imported']);
        $this->assertTrue($result['verification']['all_gates_passed']);
        $this->assertSame(314, $result['verification']['total_imported_transactions']);
        $this->assertSame('102043930.20', $result['verification']['streams']['giro_308']['last_balance']);
        $this->assertSame('672378216.00', $result['verification']['streams']['giro_304']['last_balance']);
        $this->assertSame('494968241.80', $result['verification']['streams']['tabungan_538']['last_balance']);
        $this->assertSame('77426250.00', $result['verification']['streams']['kas_tunai_1101']['out_amount']);
        $this->assertSame('55286200.00', $result['verification']['streams']['kas_tunai_1101']['in_amount']);

        // Replay must be strictly idempotent
        $replay = $service->importAll($org->id, $actor);
        $this->assertTrue($replay['already_imported']);
        $this->assertSame(314, $replay['verification']['total_imported_transactions']);
    }
}
