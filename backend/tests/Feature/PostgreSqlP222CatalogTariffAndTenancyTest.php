<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\TariffVersionDTO;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\GradeBand;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Services\CatalogProductService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\TariffService;
use App\Models\User;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

class PostgreSqlP222CatalogTariffAndTenancyTest extends TestCase
{
    /** @var array<int> */
    private array $tempOrgIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->useIsolatedPostgresTestDb();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if (! empty($this->tempOrgIds)) {
            $conn = DB::connection('pgsql');
            $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
            if ($currentDb === 'maarif_keuangan_test') {
                PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn): void {
                    foreach ($this->tempOrgIds as $orgId) {
                        foreach ([
                            'journal_entry_sources',
                            'journal_lines',
                            'journal_entries',
                            'receivable_ledger_entries',
                            'invoice_items',
                            'receivables',
                            'tariff_components',
                            'tariff_versions',
                            'catalog_products',
                            'billing_types',
                            'school_profiles',
                            'counterparties',
                            'fiscal_periods',
                            'programs',
                            'fund_allocations',
                            'funds',
                            'transaction_categories',
                            'account_mappings',
                            'bank_accounts',
                            'accounts',
                            'audit_logs',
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
            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    private function useIsolatedPostgresTestDb(): void
    {
        $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $expectedDb);
        DB::purge('pgsql');
        DB::reconnect('pgsql');

        $currentDb = (string) (DB::connection('pgsql')->selectOne('SELECT current_database() AS db')->db ?? '');
        $this->assertSame('maarif_keuangan_test', $currentDb, 'PG tests must run strictly on maarif_keuangan_test!');
    }

    private function createPgOrgFixture(string $tag): array
    {
        $this->seed(RbacSeeder::class);

        $org = Organization::create([
            'code' => "PG222-{$tag}-".uniqid(),
            'name' => 'PG Test Org P22.2 '.$tag,
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgIds[] = (int) $org->id;

        (new CoaSeeder)->seedCoaForOrganization($org);
        (new MasterDataSeeder)->seedMasterDataForOrganization($org);
        (new BillingTypeSeeder)->seedBillingTypesForOrganization($org);

        FiscalPeriod::create([
            'organization_id' => $org->id,
            'year' => 2026,
            'month' => 7,
            'code' => '2026-07',
            'name' => 'Juli 2026',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Maker '.$tag,
            'email' => "pg-maker-{$tag}-".uniqid().'@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::STAFF_KEUANGAN);

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Checker '.$tag,
            'email' => "pg-checker-{$tag}-".uniqid().'@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::APPROVER);

        $school = Counterparty::create([
            'organization_id' => $org->id,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => "PG-SCH-{$tag}-".uniqid(),
            'name' => 'MI PG Test '.$tag,
            'is_active' => true,
        ]);
        SchoolProfile::create([
            'organization_id' => $org->id,
            'counterparty_id' => $school->id,
            'school_level' => SchoolLevel::MI->value,
            'affiliation_status' => AffiliationStatus::MURNI->value,
            'is_active' => true,
        ]);

        return compact('org', 'maker', 'checker', 'school');
    }

    public function test_pg_p222_constraints_scope_signature_and_cross_tenant_h02_protection(): void
    {
        ['org' => $orgA, 'maker' => $makerA, 'checker' => $checkerA, 'school' => $schoolA] = $this->createPgOrgFixture('A');
        ['org' => $orgB, 'maker' => $makerB] = $this->createPgOrgFixture('B');

        TenantContext::setTenantId($orgA->id);

        $btA = BillingType::withoutGlobalScopes()->where('organization_id', $orgA->id)->where('code', 'SWL_ASAS')->firstOrFail();
        $this->assertSame('4100', Account::withoutGlobalScopes()->findOrFail($btA->target_account_id)->code);

        $btB = BillingType::withoutGlobalScopes()->where('organization_id', $orgB->id)->where('code', 'SWL_ASAS')->firstOrFail();
        $programA = Program::withoutGlobalScopes()->where('organization_id', $orgA->id)->firstOrFail();

        $catalogSvc = app(CatalogProductService::class);
        $tariffSvc = app(TariffService::class);
        $invoiceSvc = app(InvoiceService::class);

        $product = $catalogSvc->create($orgA->id, [
            'code' => 'PG_MODUL',
            'name' => 'Modul PG Test',
            'billing_type_id' => $btA->id,
            'default_program_id' => $programA->id,
            'unit_measure' => 'per_siswa',
            'school_level_scope' => 'MI',
        ], $makerA);

        $tA = $tariffSvc->createDraft(TariffVersionDTO::fromArray([
            'billing_type_id' => $btA->id,
            'catalog_product_id' => $product->id,
            'unit_measure' => 'per_siswa',
            'school_level' => 'MI',
            'grade_band' => 'I_III',
            'program_id' => $programA->id,
            'amount' => '21100.00',
            'effective_from' => '2026-07-01',
            'components' => [
                ['component_code' => 'CETAK_NET', 'component_name' => 'Cetak 70%', 'layer_visibility' => 'public_layer1', 'amount' => '7000.00'],
                ['component_code' => 'DISKON_30', 'component_name' => 'Diskon Cetak 30%', 'layer_visibility' => 'internal_layer2', 'amount' => '3000.00'],
                ['component_code' => 'MITRA_PC', 'component_name' => 'Mitra & PC', 'layer_visibility' => 'public_layer1', 'amount' => '11100.00'],
            ],
        ], $orgA->id), $makerA);

        $tA = $tariffSvc->approve($tA, $checkerA);
        $tA = $tariffSvc->activate($tA, $checkerA);

        $tOverride = $tariffSvc->createDraft(TariffVersionDTO::fromArray([
            'billing_type_id' => $btA->id,
            'catalog_product_id' => $product->id,
            'unit_measure' => 'per_siswa',
            'school_level' => 'MI',
            'grade_band' => 'I_III',
            'counterparty_id' => $schoolA->id,
            'program_id' => $programA->id,
            'amount' => '18000.00',
            'effective_from' => '2026-07-01',
        ], $orgA->id), $makerA);
        $tOverride = $tariffSvc->approve($tOverride, $checkerA);
        $tOverride = $tariffSvc->activate($tOverride, $checkerA);

        $resolved = $tariffSvc->resolveApplicableTariffOrFail(
            $orgA->id,
            $btA->id,
            SchoolLevel::MI,
            '2026-07-10',
            AffiliationStatus::MURNI,
            $product->id,
            GradeBand::I_III,
            $schoolA->id
        );
        $this->assertSame($tOverride->id, $resolved->id);

        // PG CHECK constraint blocks negative component at DB level
        try {
            DB::connection('pgsql')->table('tariff_components')->insert([
                'organization_id' => $orgA->id,
                'tariff_version_id' => $tA->id,
                'component_code' => 'NEG_TEST',
                'component_name' => 'Invalid Neg',
                'layer_visibility' => 'public_layer1',
                'amount' => '-10.00',
                'sort_order' => 99,
            ]);
            $this->fail('Expected QueryException from chk_tc_amount_non_negative');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // H-02 cross-tenant guard in PostgreSQL updateDraft + clean GL program_id issue
        $draft = $invoiceSvc->createDraft(CreateInvoiceDTO::fromArray([
            'counterparty_id' => $schoolA->id,
            'issue_date' => '2026-07-12',
            'due_date' => '2026-07-26',
            'items' => [
                [
                    'billing_type_id' => $btA->id,
                    'catalog_product_id' => $product->id,
                    'tariff_version_id' => $resolved->id,
                    'item_name' => 'Paket PG Test',
                    'quantity' => 5,
                    'unit_price' => '18000.00',
                ],
            ],
        ], $orgA->id), $makerA);

        try {
            $invoiceSvc->updateDraft($draft, [
                'items' => [
                    [
                        'billing_type_id' => $btB->id,
                        'item_name' => 'Cross Tenant Attack',
                        'quantity' => 1,
                        'unit_price' => '100.00',
                    ],
                ],
            ], $makerA);
            $this->fail('Expected CrossTenantViolationException for H-02 updateDraft');
        } catch (CrossTenantViolationException) {
            $this->assertTrue(true);
        }

        $invoiceSvc->submitForApproval($draft, $makerA);
        $approved = $invoiceSvc->approve($draft->fresh(), $checkerA);
        $issued = $invoiceSvc->issue($approved->fresh(), $checkerA);

        $journal = JournalEntry::withoutGlobalScopes()->with('lines')->findOrFail($issued->posted_journal_entry_id);
        foreach ($journal->lines as $line) {
            $this->assertSame($programA->id, (int) $line->program_id);
        }
    }
}
