<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Migration\Services\Juli2026ClassificationAndSettlementService;
use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
use App\Domain\Migration\Services\Juli2026PostingService;
use App\Domain\Migration\Services\Juli2026ReconciliationService;
use App\Domain\Migration\Services\Juli2026ReportVerificationService;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookData;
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

class PostgreSqlP138GoldenGateConcurrencyTest extends TestCase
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
                        $userIds = $conn->table('users')->where('organization_id', $orgId)->pluck('id');
                        if ($userIds->isNotEmpty()) {
                            $conn->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
                            $conn->table('model_has_permissions')->whereIn('model_id', $userIds)->delete();
                        }
                        $conn->table('users')->where('organization_id', $orgId)->delete();
                        $conn->table('organizations')->where('id', $orgId)->delete();
                    } finally {
                        $conn->statement('ALTER TABLE reconciliation_items ENABLE TRIGGER trg_reconciliation_items_lock_on_completed');
                        $conn->statement('ALTER TABLE reconciliation_events ENABLE TRIGGER trg_reconciliation_events_immutable');
                        $conn->statement('ALTER TABLE fund_ledger_entries ENABLE TRIGGER trg_fund_ledger_entries_immutable');
                    }
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P13.8 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }
            $this->tempOrgId = null;
        }

        parent::tearDown();
    }

    public function test_live_postgresql_p13_8_golden_gate_e2e_and_period_close_enforcement(): void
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
            'code' => 'ORG-P138-PG-'.uniqid(),
            'name' => 'Temp Org P13.8 Golden Gate PG',
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgId = (int) $org->id;

        (new GoldenJuli2026BaselineSeeder)->seedForOrganization($org);

        $admin = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Admin P13.8',
            'email' => 'p138-admin-'.uniqid().'@test.org',
            'password' => bcrypt('secret123'),
            'is_active' => true,
        ]);
        $admin->assignRole(Role::findByName(Role::ACCOUNTING_ADMIN, 'sanctum'));

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Maker P13.8',
            'email' => 'p138-maker-'.uniqid().'@test.org',
            'password' => bcrypt('secret123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Checker P13.8',
            'email' => 'p138-checker-'.uniqid().'@test.org',
            'password' => bcrypt('secret123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::findByName(Role::APPROVER, 'sanctum'));

        TenantContext::setTenantId($org->id);

        app(Juli2026OpeningMigrationService::class)->migrate($org->id, $maker, $checker);
        app(Juli2026BankCashImportService::class)->importAll($org->id, $maker);
        app(Juli2026ClassificationAndSettlementService::class)->execute($org->id, $maker, $checker);
        app(Juli2026PostingService::class)->execute($org->id, $maker, $checker);
        app(Juli2026ReconciliationService::class)->execute($org->id, $maker, $checker);

        $verification = app(Juli2026ReportVerificationService::class)->verifyAll($org->id, $checker);
        $this->assertTrue($verification['all_gates_passed']);
        $this->assertSame('0.00', $verification['unexplained_discrepancy']);
        $this->assertSame('1882974383.00', $verification['key_figures']['balance_sheet_total_assets']);
        $this->assertSame('1366236305.00', $verification['key_figures']['cash_flow_ending']);
        $this->assertSame('516738078.00', $verification['key_figures']['receivables_outstanding']);
        $this->assertSame('1938883482.00', $verification['key_figures']['funds_carrying_balance']);

        // Close 2026-07 on Live PostgreSQL & verify immutable lock against post-close mutations
        $period = FiscalPeriod::where('organization_id', $org->id)
            ->where('code', Juli2026GoldenWorkbookData::PERIOD_CODE)
            ->firstOrFail();

        $closed = app(FiscalPeriodService::class)->closePeriod($period, $admin);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $closed->status);

        $acc1110 = Account::where('organization_id', $org->id)->where('code', '1110')->firstOrFail();
        $acc4100 = Account::where('organization_id', $org->id)->where('code', '4100')->firstOrFail();

        $this->expectException(ClosedFiscalPeriodException::class);
        app(JournalPostingService::class)->createDraft([
            'organization_id' => $org->id,
            'entry_date' => '2026-07-20',
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'PG post-close lock verification',
            'lines' => [
                ['account_id' => $acc1110->id, 'debit' => '5000.00', 'credit' => '0.00'],
                ['account_id' => $acc4100->id, 'debit' => '0.00', 'credit' => '5000.00'],
            ],
        ], $maker);
    }
}
