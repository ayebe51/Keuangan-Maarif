<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\GradeBand;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TariffStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\CatalogProduct;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Models\TariffVersion;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\TariffService;
use App\Models\User;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CatalogProductSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P222CatalogProductAndTariffResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function createOrgFixture(string $suffix): array
    {
        $org = Organization::create([
            'code' => 'ORG222-'.$suffix,
            'name' => 'Org Uji P22.2 '.$suffix,
            'type' => 'cabang',
            'is_active' => true,
        ]);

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
            'name' => 'Maker '.$suffix,
            'email' => "maker222.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::STAFF_KEUANGAN);

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'Checker '.$suffix,
            'email' => "checker222.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::APPROVER);

        $schoolA = Counterparty::create([
            'organization_id' => $org->id,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => "MI-01-{$suffix}",
            'name' => "MI Ma'arif NU 01 {$suffix}",
            'is_active' => true,
        ]);
        SchoolProfile::create([
            'organization_id' => $org->id,
            'counterparty_id' => $schoolA->id,
            'school_level' => SchoolLevel::MI->value,
            'affiliation_status' => AffiliationStatus::MURNI->value,
            'district_name' => 'Kesugihan',
            'is_active' => true,
        ]);

        $schoolOverride = Counterparty::create([
            'organization_id' => $org->id,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => "MI-OVR-{$suffix}",
            'name' => "MI Sultan Agung {$suffix}",
            'is_active' => true,
        ]);
        SchoolProfile::create([
            'organization_id' => $org->id,
            'counterparty_id' => $schoolOverride->id,
            'school_level' => SchoolLevel::MI->value,
            'affiliation_status' => AffiliationStatus::MURNI->value,
            'district_name' => 'Cilacap Tengah',
            'is_active' => true,
        ]);

        return compact('org', 'maker', 'checker', 'schoolA', 'schoolOverride');
    }

    public function test_p222_swl_asas_maps_to_4100_and_seeder_seeds_kelompok_1_only(): void
    {
        ['org' => $org] = $this->createOrgFixture('SEED');

        $swl = BillingType::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('code', 'SWL_ASAS')
            ->firstOrFail();
        $this->assertSame('4100', $swl->targetAccount?->code);

        // Run CatalogProductSeeder twice -> strictly 5 Kelompok 1 products, idempotent
        (new CatalogProductSeeder)->seedForOrganization($org);
        (new CatalogProductSeeder)->seedForOrganization($org);

        $products = CatalogProduct::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->orderBy('code')
            ->get();

        $this->assertCount(5, $products);
        $this->assertSame(
            ['BUKU_KENUAN', 'BUKU_RAMADHAN', 'LKS_KENUAN', 'MOPDIK', 'SAKOMA'],
            $products->pluck('code')->all()
        );
        $this->assertTrue($products->every(fn (CatalogProduct $p): bool => $p->product_group === CatalogProduct::GROUP_1));
    }

    public function test_p222_h01_tariff_organization_and_h02_cross_tenant_update_draft_blocked(): void
    {
        ['org' => $orgA, 'maker' => $makerA, 'schoolA' => $schoolA] = $this->createOrgFixture('TEN-A');
        ['org' => $orgB, 'maker' => $makerB] = $this->createOrgFixture('TEN-B');

        $btA = BillingType::withoutGlobalScopes()->where('organization_id', $orgA->id)->where('code', 'IURAN_RUTIN')->firstOrFail();
        $btB = BillingType::withoutGlobalScopes()->where('organization_id', $orgB->id)->where('code', 'IURAN_RUTIN')->firstOrFail();
        $progB = Program::withoutGlobalScopes()->where('organization_id', $orgB->id)->firstOrFail();

        // H-01 verification: TariffVersion belongs to App\Domain\Organization\Models\Organization
        $tariffA = TariffVersion::create([
            'organization_id' => $orgA->id,
            'billing_type_id' => $btA->id,
            'school_level' => SchoolLevel::MI->value,
            'affiliation_status' => AffiliationStatus::MURNI->value,
            'amount' => '500.00',
            'effective_from' => '2026-07-01',
            'version' => 99,
            'status' => TariffStatus::ACTIVE->value,
            'created_by' => $makerA->id,
        ]);
        $this->assertSame($orgA->id, $tariffA->fresh('organization')->organization->id);

        // Tenant-B active tariff & product for H-02 cross-tenant attack attempt
        $tariffB = TariffVersion::create([
            'organization_id' => $orgB->id,
            'billing_type_id' => $btB->id,
            'school_level' => SchoolLevel::MI->value,
            'affiliation_status' => AffiliationStatus::MURNI->value,
            'amount' => '999.00',
            'effective_from' => '2026-07-01',
            'version' => 99,
            'status' => TariffStatus::ACTIVE->value,
            'created_by' => $makerB->id,
        ]);

        TenantContext::setTenantId($orgA->id);
        Sanctum::actingAs($makerA);
        $headersA = ['X-Tenant-ID' => (string) $orgA->id];

        // Create clean draft invoice in Org A
        $createRes = $this->postJson('/api/v1/receivables', [
            'counterparty_id' => $schoolA->id,
            'issue_date' => '2026-07-10',
            'due_date' => '2026-07-25',
            'items' => [
                [
                    'billing_type_id' => $btA->id,
                    'item_name' => 'Iuran Juli',
                    'quantity' => 10,
                    'unit_price' => '500.00',
                ],
            ],
        ], $headersA);
        $createRes->assertStatus(201);
        $invoiceId = (int) $createRes->json('data.id');

        // H-02 Attack 1: inject Tenant B billing_type_id into PUT /receivables/{id} -> MUST 403 & keep Org A items untouched
        $this->putJson("/api/v1/receivables/{$invoiceId}", [
            'items' => [
                [
                    'billing_type_id' => $btB->id,
                    'item_name' => 'Injected Cross-Tenant BT',
                    'quantity' => 1,
                    'unit_price' => '100.00',
                ],
            ],
        ], $headersA)->assertStatus(403);

        // H-02 Attack 2: inject Tenant B tariff_version_id into PUT /receivables/{id} -> MUST 403
        $this->putJson("/api/v1/receivables/{$invoiceId}", [
            'items' => [
                [
                    'billing_type_id' => $btA->id,
                    'tariff_version_id' => $tariffB->id,
                    'item_name' => 'Injected Cross-Tenant Tariff',
                    'quantity' => 1,
                    'unit_price' => '100.00',
                ],
            ],
        ], $headersA)->assertStatus(403);

        // H-02 Attack 3: inject Tenant B program_id -> MUST 403
        $this->putJson("/api/v1/receivables/{$invoiceId}", [
            'program_id' => $progB->id,
        ], $headersA)->assertStatus(403);

        $freshInv = Receivable::withoutGlobalScopes()->with('items')->findOrFail($invoiceId);
        $this->assertCount(1, $freshInv->items);
        $this->assertSame($btA->id, $freshInv->items->first()->billing_type_id);
        $this->assertSame('5000.00', (string) $freshInv->original_amount);
    }

    public function test_p222_catalog_product_components_bcmath_resolution_override_and_program_gl_propagation(): void
    {
        ['org' => $org, 'maker' => $maker, 'checker' => $checker, 'schoolA' => $schoolA, 'schoolOverride' => $schoolOverride] = $this->createOrgFixture('FLOW');
        TenantContext::setTenantId($org->id);

        $acc4120 = Account::where('organization_id', $org->id)->where('code', '4120')->firstOrFail();
        $acc1210 = Account::where('organization_id', $org->id)->where('code', '1210')->firstOrFail();
        $program = Program::where('organization_id', $org->id)->where('code', 'PROG-KURIKULUM')->firstOrFail();

        $btModul = BillingType::create([
            'organization_id' => $org->id,
            'code' => 'PENGADAAN_MODUL',
            'name' => 'Pengadaan Modul Semester',
            'category' => 'incidental',
            'billing_cycle' => 'semester',
            'target_account_id' => $acc4120->id,
            'receivable_account_id' => $acc1210->id,
            'default_program_id' => $program->id,
            'is_active' => true,
            'created_by' => $maker->id,
        ]);

        Sanctum::actingAs($maker);
        $headers = ['X-Tenant-ID' => (string) $org->id];

        // 1. Create CatalogProduct via API
        $prodRes = $this->postJson('/api/v1/catalog-products', [
            'code' => 'MODUL_MI_S1',
            'name' => 'Modul MI Semester 1',
            'billing_type_id' => $btModul->id,
            'default_program_id' => $program->id,
            'unit_measure' => 'per_siswa',
            'school_level_scope' => 'MI',
            'product_group' => 'group_2',
        ], $headers);
        $prodRes->assertStatus(201);
        $productId = (int) $prodRes->json('data.id');

        // 2. Reject tariff draft when BCMath sum(components) != amount (63000 != 63500)
        $this->postJson('/api/v1/tariffs', [
            'billing_type_id' => $btModul->id,
            'catalog_product_id' => $productId,
            'unit_measure' => 'per_siswa',
            'school_level' => 'MI',
            'grade_band' => 'I_III',
            'program_id' => $program->id,
            'amount' => '63500.00',
            'effective_from' => '2026-07-01',
            'components' => [
                ['component_code' => 'CETAK', 'component_name' => 'Cetak', 'layer_visibility' => 'public_layer1', 'amount' => '50000.00'],
                ['component_code' => 'SAVE', 'component_name' => 'Save Internal', 'layer_visibility' => 'internal_layer2', 'amount' => '13000.00'],
            ],
        ], $headers)->assertStatus(422);

        // 3. Create valid tariffs across Grade Band I_III (63.500), IV_VI (69.500), and School Override (43.000)
        $t1 = $this->postJson('/api/v1/tariffs', [
            'billing_type_id' => $btModul->id,
            'catalog_product_id' => $productId,
            'unit_measure' => 'per_siswa',
            'school_level' => 'MI',
            'grade_band' => 'I_III',
            'program_id' => $program->id,
            'amount' => '63500.00',
            'effective_from' => '2026-07-01',
            'components' => [
                ['component_code' => 'CETAK', 'component_name' => 'Cetak & Kertas', 'recipient_label' => 'Percetakan', 'layer_visibility' => 'public_layer1', 'amount' => '33000.00'],
                ['component_code' => 'ALOKASI_MITRA', 'component_name' => 'Hak Mitra', 'recipient_label' => 'Kamad/FK2MI', 'layer_visibility' => 'public_layer1', 'amount' => '18000.00'],
                ['component_code' => 'OPS_MAARIF', 'component_name' => 'Operasional PC', 'recipient_label' => 'PC Maarif', 'layer_visibility' => 'public_layer1', 'amount' => '8500.00'],
                ['component_code' => 'SAVE_DISKON', 'component_name' => 'Save / Selisih Kontrak', 'recipient_label' => 'Cadangan PC', 'layer_visibility' => 'internal_layer2', 'amount' => '4000.00'],
            ],
        ], $headers)->assertStatus(201)->json('data.id');

        $t2 = $this->postJson('/api/v1/tariffs', [
            'billing_type_id' => $btModul->id,
            'catalog_product_id' => $productId,
            'unit_measure' => 'per_siswa',
            'school_level' => 'MI',
            'grade_band' => 'IV_VI',
            'program_id' => $program->id,
            'amount' => '69500.00',
            'effective_from' => '2026-07-01',
        ], $headers)->assertStatus(201)->json('data.id');

        $tOverride = $this->postJson('/api/v1/tariffs', [
            'billing_type_id' => $btModul->id,
            'catalog_product_id' => $productId,
            'unit_measure' => 'per_siswa',
            'school_level' => 'MI',
            'grade_band' => 'I_III',
            'counterparty_id' => $schoolOverride->id,
            'program_id' => $program->id,
            'amount' => '43000.00',
            'effective_from' => '2026-07-01',
        ], $headers)->assertStatus(201)->json('data.id');

        // Maker cannot self-approve
        $this->postJson("/api/v1/tariffs/{$t1}/approve", [], $headers)->assertStatus(403);

        // Checker approves & activates all three distinct dimensions without overlap error
        Sanctum::actingAs($checker);
        foreach ([$t1, $t2, $tOverride] as $tid) {
            $this->postJson("/api/v1/tariffs/{$tid}/approve", [], $headers)->assertStatus(200);
            $this->postJson("/api/v1/tariffs/{$tid}/activate", [], $headers)->assertStatus(200);
        }

        // Verify deterministic resolution
        $tariffService = app(TariffService::class);
        $resolvedI = $tariffService->resolveApplicableTariffOrFail($org->id, $btModul->id, SchoolLevel::MI, '2026-07-15', AffiliationStatus::MURNI, $productId, GradeBand::I_III, $schoolA->id);
        $resolvedIV = $tariffService->resolveApplicableTariffOrFail($org->id, $btModul->id, SchoolLevel::MI, '2026-07-15', AffiliationStatus::MURNI, $productId, GradeBand::IV_VI, $schoolA->id);
        $resolvedOvr = $tariffService->resolveApplicableTariffOrFail($org->id, $btModul->id, SchoolLevel::MI, '2026-07-15', AffiliationStatus::MURNI, $productId, GradeBand::I_III, $schoolOverride->id);

        $this->assertSame((int) $t1, $resolvedI->id);
        $this->assertSame('63500.00', (string) $resolvedI->amount);
        $this->assertSame((int) $t2, $resolvedIV->id);
        $this->assertSame('69500.00', (string) $resolvedIV->amount);
        $this->assertSame((int) $tOverride, $resolvedOvr->id);
        $this->assertSame('43000.00', (string) $resolvedOvr->amount);

        // Non-GL boundary check: approving/activating tariff with components creates ZERO JournalEntry
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('organization_id', $org->id)->count());

        // 4. Create Invoice with discount_amount (DEC-W1-09) & Program -> Issue -> verify GL JournalLine.program_id & Reversal preservation
        Sanctum::actingAs($maker);
        $invRes = $this->postJson('/api/v1/receivables', [
            'counterparty_id' => $schoolA->id,
            'issue_date' => '2026-07-15',
            'due_date' => '2026-07-30',
            'discount_amount' => '3500.00',
            'items' => [
                [
                    'billing_type_id' => $btModul->id,
                    'catalog_product_id' => $productId,
                    'tariff_version_id' => $t1,
                    'item_name' => 'Modul MI Kelas I-III',
                    'quantity' => 10,
                    'unit_price' => '63500.00',
                ],
            ],
        ], $headers)->assertStatus(201);

        $invoiceId = (int) $invRes->json('data.id');
        $this->assertSame($program->id, (int) $invRes->json('data.program_id'));
        $this->assertSame('631500.00', $invRes->json('data.original_amount'));

        $invoiceService = app(InvoiceService::class);
        $invModel = Receivable::findOrFail($invoiceId);
        $invoiceService->submitForApproval($invModel, $maker);
        $invModel = $invoiceService->approve($invModel->fresh(), $checker);
        $issued = $invoiceService->issue($invModel->fresh(), $checker);

        $journal = JournalEntry::withoutGlobalScopes()->with('lines')->findOrFail($issued->posted_journal_entry_id);
        $this->assertCount(2, $journal->lines);
        foreach ($journal->lines as $line) {
            $this->assertSame($program->id, (int) $line->program_id);
        }

        $debitLine = $journal->lines->firstWhere('debit', '631500.00');
        $creditLine = $journal->lines->firstWhere('credit', '631500.00');
        $this->assertNotNull($debitLine);
        $this->assertNotNull($creditLine);

        // Reversal preserves program_id on every mirrored journal line (Maker-Checker SoD requires non-creator/non-poster actor)
        $reverser = User::create([
            'organization_id' => $org->id,
            'name' => 'Reverser P222',
            'email' => 'reverser222@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $reverser->assignRole(Role::APPROVER);

        $reversed = app(JournalPostingService::class)->reverse($journal, $reverser, '2026-07-20', 'Koreksi uji P22.2');
        $revLines = JournalLine::where('journal_entry_id', $reversed->id)->get();
        $this->assertCount(2, $revLines);
        foreach ($revLines as $rl) {
            $this->assertSame($program->id, (int) $rl->program_id);
        }
    }
}
