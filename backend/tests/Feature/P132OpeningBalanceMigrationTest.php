<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\OpeningBalanceSource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use App\Domain\Receivable\Services\ReceivableAgingService;
use App\Models\User;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class P132OpeningBalanceMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private User $admin;

    private User $superAdmin;

    private Juli2026OpeningMigrationService $service;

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
        $this->approver = User::where('email', 'approver@maarif-cilacap.org')->firstOrFail();
        $this->admin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->superAdmin = User::where('email', 'superadmin@maarif.org')->firstOrFail();

        $this->service = app(Juli2026OpeningMigrationService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_opening_specs_sum_matches_juli_2026_workbook_without_float_drift(): void
    {
        $arSpecs = Juli2026OpeningMigrationService::openingReceivableSpecs();
        $this->assertCount(74, $arSpecs);

        $arTotal = '0.00';
        $byCode = [];
        foreach ($arSpecs as $spec) {
            $arTotal = bcadd($arTotal, $spec['amount'], 2);
            $c = $spec['legacy_code'];
            $byCode[$c] = bcadd($byCode[$c] ?? '0.00', $spec['amount'], 2);
        }

        $this->assertSame('606403478.00', $arTotal);
        $this->assertSame('155510520.00', $byCode['1314']);
        $this->assertSame('11986500.00', $byCode['1316']);
        $this->assertSame('94621500.00', $byCode['1317']);
        $this->assertArrayNotHasKey('1315', $byCode, 'D-P13-03: 1315 is absent from NERACA AWAL BULAN.');

        $fundSpecs = Juli2026OpeningMigrationService::openingFundSpecs();
        $this->assertCount(11, $fundSpecs);

        $fundTotal = '0.00';
        foreach ($fundSpecs as $f) {
            $fundTotal = bcadd($fundTotal, $f['amount'], 2);
        }

        $this->assertSame('2160741932.00', $fundTotal);
    }

    public function test_p13_2_opening_migration_posts_balanced_gl_ar_funds_and_is_idempotent(): void
    {
        TenantContext::setTenantId($this->org->id);

        $result = $this->service->migrate($this->org->id, $this->operator, $this->approver);

        $this->assertFalse($result['already_migrated']);
        $this->assertSame(4, $result['cash_and_bank']['created_count']);
        $this->assertSame('1481391404.00', $result['cash_and_bank']['total_amount']);

        $this->assertSame(74, $result['receivables']['created_count']);
        $this->assertSame('606403478.00', $result['receivables']['total_amount']);

        $this->assertSame(11, $result['funds']['created_count']);
        $this->assertSame('2160741932.00', $result['funds']['total_amount']);

        $v = $result['verification'];
        $this->assertTrue($v['all_gates_passed']);
        $this->assertSame('2087794882.00', $v['total_assets']);
        $this->assertSame('2160741932.00', $v['total_fund_liabilities']);
        $this->assertSame('-72947050.00', $v['equity_3100_credit_net']);
        $this->assertSame('2087794882.00', $v['total_pasiva_plus_equity']);
        $this->assertSame('BALANCED', $v['ar_reconciliation_status']);
        $this->assertSame('BALANCED', $v['fund_reconciliation_status']);

        foreach ($v['checks'] as $gate => $ok) {
            $this->assertTrue($ok, "Verification gate '{$gate}' failed.");
        }

        // Verify persisted subledger records
        $this->assertSame(4, OpeningBalanceSource::where('organization_id', $this->org->id)->where('status', 'posted')->count());
        $this->assertSame(74, Receivable::where('organization_id', $this->org->id)->where('receivable_type', ReceivableType::OPENING_BALANCE->value)->where('status', InvoiceStatus::ISSUED->value)->count());
        $this->assertSame(74, ReceivableLedgerEntry::where('organization_id', $this->org->id)->count());
        $this->assertSame(11, FundAllocation::where('organization_id', $this->org->id)->where('source_type', FundAllocation::SOURCE_OPENING_BALANCE)->where('status', FundAllocation::STATUS_ACTIVE)->count());
        $this->assertSame(11, FundLedgerEntry::where('organization_id', $this->org->id)->count());
        $this->assertSame(89, JournalEntry::where('organization_id', $this->org->id)->where('entry_type', JournalEntry::TYPE_OPENING_BALANCE)->where('status', JournalEntry::STATUS_POSTED)->count());

        // AR Aging per 2026-07-01 reconstructs exact Rp 606.403.478,00
        $aging = app(ReceivableAgingService::class)->getAgingSummary($this->org->id, '2026-07-01');
        $this->assertSame('606403478.00', $aging['summary']['total_outstanding']);

        // Replay must be strictly idempotent
        $replay = $this->service->migrate($this->org->id, $this->operator, $this->approver);
        $this->assertTrue($replay['already_migrated']);
        $this->assertSame(0, $replay['cash_and_bank']['created_count']);
        $this->assertSame(4, $replay['cash_and_bank']['skipped_count']);
        $this->assertSame(0, $replay['receivables']['created_count']);
        $this->assertSame(74, $replay['receivables']['skipped_count']);
        $this->assertSame(0, $replay['funds']['created_count']);
        $this->assertSame(11, $replay['funds']['skipped_count']);
        $this->assertSame(89, JournalEntry::where('organization_id', $this->org->id)->count());

        // FiscalPeriod 2026-07 close gate must recognize balanced 1210 & 21xx subledgers
        $period = FiscalPeriod::where('organization_id', $this->org->id)->where('code', '2026-07')->firstOrFail();
        $closed = app(FiscalPeriodService::class)->closePeriod($period, $this->admin);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $closed->status);
    }

    public function test_p13_2_enforces_maker_checker_excludes_makmur_and_has_zero_float_casts(): void
    {
        // Self-approval blocked even for SUPER_ADMIN
        try {
            $this->service->migrate($this->org->id, $this->superAdmin, $this->superAdmin);
            $this->fail('SuperAdmin self-approval MUST be blocked by DEC-002.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('DEC-002', $e->getMessage());
        }

        // Zero RINCIAN MAKMUR in seeded/migrated data or Migration services
        $migrationDir = base_path('app/Domain/Migration/Services');
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($migrationDir));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $src = file_get_contents($file->getPathname());
                $this->assertSame(0, preg_match('/\((?:float|double)\)|\bfloatval\s*\(/i', $src), "Float cast forbidden in {$file->getFilename()}");
                $this->assertStringNotContainsStringIgnoringCase('RINCIAN MAKMUR', $src);
            }
        }
    }
}
