<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Migration\Services\Juli2026ClassificationAndSettlementService;
use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
use App\Domain\Migration\Services\Juli2026PostingService;
use App\Domain\Migration\Services\Juli2026ReconciliationService;
use App\Domain\Migration\Services\Juli2026ReportVerificationService;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookData;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Enums\ReportType;
use App\Domain\Report\Services\Export\ReportExportService;
use App\Models\User;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class P137ReportingTieOutTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private Juli2026ReportVerificationService $service;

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

        TenantContext::setTenantId($this->org->id);
        app(Juli2026OpeningMigrationService::class)->migrate($this->org->id, $this->operator, $this->approver);
        app(Juli2026BankCashImportService::class)->importAll($this->org->id, $this->operator);
        app(Juli2026ClassificationAndSettlementService::class)->execute($this->org->id, $this->operator, $this->approver);
        app(Juli2026PostingService::class)->execute($this->org->id, $this->operator, $this->approver);
        app(Juli2026ReconciliationService::class)->execute($this->org->id, $this->operator, $this->approver);

        $this->service = app(Juli2026ReportVerificationService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_p13_7_verifies_all_12_reports_drilldown_exports_and_workbook_tieout(): void
    {
        $source = file_get_contents(app_path('Domain/Migration/Services/Juli2026ReportVerificationService.php')) ?: '';
        $this->assertDoesNotMatchRegularExpression('/\(\s*(float|double)\s*\)|floatval\s*\(/i', $source);

        $result = $this->service->verifyAll($this->org->id, $this->approver);

        $this->assertTrue($result['all_gates_passed']);
        $this->assertSame('0.00', $result['unexplained_discrepancy']);
        $this->assertCount(12, $result['report_types_verified']);

        // Key figures exact tie-out
        $k = $result['key_figures'];
        $this->assertSame(89, $k['opening_journals_count']);
        $this->assertSame(402, $k['total_posted_journals_july']);
        $this->assertSame($k['trial_balance_ending_debit'], $k['trial_balance_ending_credit']);
        $this->assertSame('1882974383.00', $k['balance_sheet_total_assets']);
        $this->assertSame('1366236305.00', $k['cash_flow_ending']);
        $this->assertSame('516738078.00', $k['receivables_outstanding']);
        $this->assertSame('1938883482.00', $k['funds_carrying_balance']);
        $this->assertSame(4, $k['bank_reconciliations_completed']);

        // Check every tie_out_table item has 0.00 variance / unexplained_variance
        $tieMap = collect($result['tie_out_table'])->keyBy('id');
        $this->assertSame('0.00', $tieMap['ACT-TOTAL-ASSETS']['variance']);
        $this->assertSame('0.00', $tieMap['ACT-1210-AR']['variance']);
        $this->assertSame('0.00', $tieMap['D-P13-01']['unexplained_variance']);
        $this->assertSame('0.00', $tieMap['D-P13-02']['unexplained_variance']);
        $this->assertSame('0.00', $tieMap['D-P13-03']['unexplained_variance']);
        $this->assertSame('0.00', $tieMap['D-P13-04']['unexplained_variance']);
        $this->assertSame('0.00', $tieMap['D-P13-05']['unexplained_variance']);
        $this->assertSame('0.00', $tieMap['D-P13-06']['unexplained_variance']);

        // Verify XLSX & PDF export work cleanly on real July 2026 Balance Sheet without MAKMUR
        $period = FiscalPeriod::where('organization_id', $this->org->id)
            ->where('code', Juli2026GoldenWorkbookData::PERIOD_CODE)
            ->firstOrFail();

        $filter = ReportFilterDTO::fromArray($this->org->id, [
            'fiscal_period_id' => $period->id,
            'date_from' => Juli2026GoldenWorkbookData::PERIOD_START,
            'date_to' => Juli2026GoldenWorkbookData::PERIOD_END,
            'as_of_date' => Juli2026GoldenWorkbookData::PERIOD_END,
        ]);

        /** @var ReportExportService $exporter */
        $exporter = app(ReportExportService::class);
        $xlsx = $exporter->export(ReportType::BALANCE_SHEET, $filter, 'xlsx', [], $this->approver);
        $pdf = $exporter->export(ReportType::BALANCE_SHEET, $filter, 'pdf', [], $this->approver);

        $this->assertNotEmpty($xlsx['content']);
        $this->assertNotEmpty($pdf['content']);
        $this->assertStringStartsWith('%PDF', $pdf['content']);
    }
}
