<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Models\Receivable;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

class PostgreSqlP142TenantIsolationTest extends TestCase
{
    /** @var array<int, int> */
    private array $tempOrgIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if (! empty($this->tempOrgIds)) {
            try {
                $conn = DB::connection('pgsql');
                $dbName = $conn->selectOne('SELECT current_database() AS db')->db ?? '';
                if ($dbName === 'maarif_keuangan_test') {
                    PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn) {
                        foreach ($this->tempOrgIds as $orgId) {
                            foreach ([
                                'audit_logs',
                                'receivable_ledger_entries',
                                'invoice_items',
                                'receivables',
                                'journal_entry_sources',
                                'journal_lines',
                                'journal_entries',
                                'journal_sequences',
                                'counterparties',
                                'programs',
                                'accounts',
                                'fiscal_periods',
                            ] as $table) {
                                if (Schema::connection('pgsql')->hasTable($table)) {
                                    $conn->table($table)->where('organization_id', $orgId)->delete();
                                }
                            }
                            $userIds = $conn->table('users')->where('organization_id', $orgId)->pluck('id');
                            if ($userIds->isNotEmpty()) {
                                $conn->table('personal_access_tokens')->whereIn('tokenable_id', $userIds)->delete();
                                $conn->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
                                $conn->table('users')->whereIn('id', $userIds)->delete();
                            }
                            $conn->table('organizations')->where('id', $orgId)->delete();
                        }
                    });
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P14.2 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }
            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    public function test_live_postgresql_p14_2_multi_tenant_isolation_and_dimension_guards(): void
    {
        $pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        if ($pgTestDb !== 'maarif_keuangan_test') {
            $this->markTestSkipped("Refusing live PG test on non-test DB '{$pgTestDb}'.");
        }

        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $pgTestDb);
        DB::purge('pgsql');
        DB::reconnect('pgsql');

        $currentDb = DB::connection('pgsql')->selectOne('SELECT current_database() AS db')->db ?? '';
        $this->assertSame('maarif_keuangan_test', $currentDb);

        $this->seed(RbacSeeder::class);

        $suffix = bin2hex(random_bytes(4));
        TenantContext::setBypassScoping(true);

        $orgA = Organization::create([
            'code' => "P142-A-{$suffix}",
            'name' => "P142 Tenant A {$suffix}",
            'type' => 'madrasah',
            'is_active' => true,
        ]);
        $orgB = Organization::create([
            'code' => "P142-B-{$suffix}",
            'name' => "P142 Tenant B {$suffix}",
            'type' => 'madrasah',
            'is_active' => true,
        ]);
        $this->tempOrgIds = [$orgA->id, $orgB->id];

        $adminA = User::create([
            'organization_id' => $orgA->id,
            'name' => 'PG Admin A',
            'email' => "p142.admin.a.{$suffix}@test.local",
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $adminA->assignRole(Role::ACCOUNTING_ADMIN);

        $adminB = User::create([
            'organization_id' => $orgB->id,
            'name' => 'PG Admin B',
            'email' => "p142.admin.b.{$suffix}@test.local",
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $adminB->assignRole(Role::ACCOUNTING_ADMIN);

        $periodA = FiscalPeriod::create([
            'organization_id' => $orgA->id,
            'code' => '2026-07',
            'name' => 'Juli 2026 A',
            'year' => 2026,
            'month' => 7,
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);
        $periodB = FiscalPeriod::create([
            'organization_id' => $orgB->id,
            'code' => '2026-07',
            'name' => 'Juli 2026 B',
            'year' => 2026,
            'month' => 7,
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        $cashA = Account::create([
            'organization_id' => $orgA->id,
            'code' => '1110',
            'name' => 'Kas A',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $revA = Account::create([
            'organization_id' => $orgA->id,
            'code' => '4100',
            'name' => 'Pendapatan A',
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $cashB = Account::create([
            'organization_id' => $orgB->id,
            'code' => '1110',
            'name' => 'Kas B',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $revB = Account::create([
            'organization_id' => $orgB->id,
            'code' => '4100',
            'name' => 'Pendapatan B',
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $cpB = Counterparty::create([
            'organization_id' => $orgB->id,
            'code' => "CP-B-{$suffix}",
            'name' => 'Madrasah Rahasia PG B',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $programB = Program::create([
            'organization_id' => $orgB->id,
            'code' => "PRG-B-{$suffix}",
            'name' => 'Program Rahasia PG B',
            'is_active' => true,
        ]);

        $receivableB = Receivable::create([
            'organization_id' => $orgB->id,
            'fiscal_period_id' => $periodB->id,
            'counterparty_id' => $cpB->id,
            'receivable_number' => "INV-PGB-{$suffix}",
            'receivable_type' => 'billing',
            'issue_date' => '2026-07-05',
            'due_date' => '2026-07-25',
            'subtotal_amount' => '300000.00',
            'discount_amount' => '0.00',
            'original_amount' => '300000.00',
            'outstanding_amount' => '300000.00',
            'paid_amount' => '0.00',
            'waived_amount' => '0.00',
            'status' => 'issued',
            'description' => 'Piutang Rahasia PG B',
            'created_by' => $adminB->id,
        ]);

        TenantContext::setBypassScoping(false);
        TenantContext::setTenantId($orgB->id);

        $journalB = app(JournalPostingService::class)->createDraft([
            'organization_id' => $orgB->id,
            'entry_date' => '2026-07-10',
            'description' => "Jurnal Rahasia PG B {$suffix}",
            'lines' => [
                ['account_id' => $cashB->id, 'debit' => '150000.00', 'credit' => '0.00'],
                ['account_id' => $revB->id, 'debit' => '0.00', 'credit' => '150000.00'],
            ],
        ], $adminB);

        AuditService::log(
            action: "P142_SECRET_PG_{$suffix}",
            modelType: Organization::class,
            modelId: $orgB->id,
            notes: 'PG Secret Audit B',
            userId: $adminB->id,
            organizationId: $orgB->id
        );

        TenantContext::reset();

        // Act as Admin A on Live PostgreSQL 16.11
        Sanctum::actingAs($adminA);

        // 1. Dual-vector spoofing rejected
        $this->withHeader('X-Organization-ID', (string) $orgA->id)
            ->getJson('/api/v1/journal-entries?organization_id='.$orgB->id)
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // 2. Direct IDOR blocked on journal, receivable, program
        $this->assertContains($this->getJson('/api/v1/journal-entries/'.$journalB->id)->getStatusCode(), [403, 404]);
        $this->assertContains($this->getJson('/api/v1/receivables/'.$receivableB->id)->getStatusCode(), [403, 404]);
        $this->assertContains($this->getJson('/api/v1/programs/'.$programB->id)->getStatusCode(), [403, 404]);

        // 3. Cross-tenant receivable_id & program_id rejected on manual journal creation
        $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $periodA->start_date->format('Y-m-d'),
            'description' => 'PG cross-tenant receivable attack',
            'lines' => [
                ['account_id' => $cashA->id, 'debit' => '10000.00', 'credit' => '0.00', 'receivable_id' => $receivableB->id],
                ['account_id' => $revA->id, 'debit' => '0.00', 'credit' => '10000.00'],
            ],
        ])->assertStatus(403)->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $periodA->start_date->format('Y-m-d'),
            'description' => 'PG cross-tenant program attack',
            'lines' => [
                ['account_id' => $cashA->id, 'debit' => '10000.00', 'credit' => '0.00', 'program_id' => $programB->id],
                ['account_id' => $revA->id, 'debit' => '0.00', 'credit' => '10000.00'],
            ],
        ])->assertStatus(403)->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // 4. Audit logs & journals list for Org A contain ZERO Org B records
        $auditContent = (string) $this->getJson('/api/v1/audit-logs')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString("P142_SECRET_PG_{$suffix}", $auditContent);

        $journalContent = (string) $this->getJson('/api/v1/journal-entries')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString("Jurnal Rahasia PG B {$suffix}", $journalContent);
    }
}
