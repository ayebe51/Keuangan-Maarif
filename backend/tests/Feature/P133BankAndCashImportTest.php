<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Bank\Enums\BankImportStatus;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankRawSource;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class P133BankAndCashImportTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private Juli2026BankCashImportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed([
            RbacSeeder::class,
            OrganizationSeeder::class,
            GoldenJuli2026BaselineSeeder::class,
        ]);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->service = app(Juli2026BankCashImportService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_p13_3_imports_all_3_bri_accounts_and_kas_tunai_with_exact_bcmath_parity(): void
    {
        TenantContext::setTenantId($this->org->id);

        $result = $this->service->importAll($this->org->id, $this->operator);

        $this->assertFalse($result['already_imported']);

        $v = $result['verification'];
        $this->assertTrue($v['all_gates_passed']);
        $this->assertSame(314, $v['total_imported_transactions']);

        // Giro 308: 3 rows
        $g308 = $v['streams']['giro_308'];
        $this->assertTrue($g308['passed']);
        $this->assertSame(3, $g308['count']);
        $this->assertSame('8251.00', $g308['out_amount']);
        $this->assertSame('96255.00', $g308['in_amount']);
        $this->assertSame('102043930.20', $g308['last_balance']);
        $this->assertFalse($g308['has_discrepancies']);

        // Giro 304: 87 rows
        $g304 = $v['streams']['giro_304'];
        $this->assertTrue($g304['passed']);
        $this->assertSame(87, $g304['count']);
        $this->assertSame('250390800.00', $g304['out_amount']);
        $this->assertSame('418728460.00', $g304['in_amount']);
        $this->assertSame('672378216.00', $g304['last_balance']);
        $this->assertFalse($g304['has_discrepancies']);

        // Tabungan 538: 91 rows
        $t538 = $v['streams']['tabungan_538'];
        $this->assertTrue($t538['passed']);
        $this->assertSame(91, $t538['count']);
        $this->assertSame('450080697.00', $t538['out_amount']);
        $this->assertSame('138639984.00', $t538['in_amount']);
        $this->assertSame('494968241.80', $t538['last_balance']);
        $this->assertFalse($t538['has_discrepancies']);

        // Kas Tunai 1101: 133 contra-aligned voucher lines
        $kas = $v['streams']['kas_tunai_1101'];
        $this->assertTrue($kas['passed']);
        $this->assertSame(133, $kas['count']);
        $this->assertSame('77426250.00', $kas['out_amount']);
        $this->assertSame('55286200.00', $kas['in_amount']);
        $this->assertFalse($kas['has_discrepancies']);

        // Verify persisted raw preservation + sheet/row traceability
        $this->assertSame(4, BankImport::where('organization_id', $this->org->id)->where('status', BankImportStatus::DONE)->count());
        $this->assertSame(314, BankRawSource::where('organization_id', $this->org->id)->count());
        $this->assertSame(314, BankTransaction::where('organization_id', $this->org->id)->count());

        // Every bank tx preserves [legacy_code] token & links rawSource with source_sheet
        $sampleG308 = BankTransaction::where('organization_id', $this->org->id)
            ->where('amount', '55000.00')
            ->with('rawSource')
            ->firstOrFail();
        $this->assertStringStartsWith('[4135]', $sampleG308->description);
        $this->assertSame('REKAP REK GIRO 308', $sampleG308->rawSource->source_sheet);
        $this->assertSame(10, $sampleG308->rawSource->source_row);

        // Zero RINCIAN MAKMUR sheet contamination in raw sources
        $makmurRawCount = BankRawSource::where('organization_id', $this->org->id)
            ->whereRaw('UPPER(source_sheet) LIKE ?', ['%MAKMUR%'])
            ->count();
        $this->assertSame(0, $makmurRawCount);

        // Idempotent replay produces 0 duplicate transactions
        $replay = $this->service->importAll($this->org->id, $this->operator);
        $this->assertTrue($replay['already_imported']);
        $this->assertSame(4, BankImport::where('organization_id', $this->org->id)->count());
        $this->assertSame(314, BankTransaction::where('organization_id', $this->org->id)->count());
    }

    public function test_p13_3_blocks_cross_tenant_import_and_has_zero_float_casts(): void
    {
        $src = file_get_contents(base_path('app/Domain/Migration/Services/Juli2026BankCashImportService.php'));
        $this->assertSame(0, preg_match('/\((?:float|double)\)|\bfloatval\s*\(/i', $src));

        TenantContext::setTenantId($this->org->id + 999);

        $this->expectException(CrossTenantViolationException::class);
        $this->service->importAll($this->org->id, $this->operator);
    }
}
