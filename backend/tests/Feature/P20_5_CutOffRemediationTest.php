<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Migration\Services\Juli2026ClassificationAndSettlementService;
use App\Domain\Migration\Services\Juli2026CutOffRemediationService;
use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
use App\Domain\Migration\Services\Juli2026PostingService;
use App\Domain\Migration\Services\Juli2026ReconciliationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Services\ActivityStatementReportService;
use App\Domain\Report\Services\BalanceSheetReportService;
use App\Domain\Report\Services\CashFlowReportService;
use App\Domain\Report\Services\RealCashBreakdownReportService;
use App\Domain\Report\Services\TrialBalanceReportService;
use App\Models\User;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class P20_5_CutOffRemediationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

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
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_cutoff_remediation_is_idempotent_balances_all_subledgers_and_allows_period_close(): void
    {
        $service = app(Juli2026CutOffRemediationService::class);
        $result = $service->execute($this->org->id, $this->operator, $this->approver);

        $this->assertTrue($result['gates']['ar_subledger_balanced']);
        $this->assertTrue($result['gates']['fund_subledger_balanced']);
        $this->assertSame('2996500.00', $result['ar_1315']['resolved_total']);
        $this->assertSame(9, $result['ar_1315']['opening_invoices_created']);

        // Idempotent second run creates zero duplicates
        $second = $service->execute($this->org->id, $this->operator, $this->approver);
        $this->assertSame(0, $second['ar_1315']['opening_invoices_created']);
        $this->assertSame(0, $second['ar_1315']['receipts_resolved']);
        $this->assertSame(0, $second['reclassifications']['posted']);
        $this->assertSame(0, $second['cash_and_kasbon']['posted']);

        // Verify Trial Balance & Balance Sheet exact Cut-Off ending figures per 2026-07-31
        $filter = ReportFilterDTO::fromArray($this->org->id, [
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'as_of_date' => '2026-07-31',
        ]);

        $tb = app(TrialBalanceReportService::class)->generate($filter, $this->approver);
        $this->assertTrue($tb['summary']['is_balanced']);
        $byCode = collect($tb['rows'])->keyBy('account_code');

        // Cash 1110 = 89,544,000.00 (physical drawer B88) + Kasbon 1220 = 14,150,000.00 (= 103,694,000.00 Pink K70)
        $this->assertSame('89544000.00', $byCode['1110']['ending_normal_balance']);
        $this->assertSame('14150000.00', $byCode['1220']['ending_normal_balance']);

        // Receivables 1210 = 516,738,078.00 + 14,760,500.00 (1314) + 8,112,000.00 (1315 unpaid) = 539,610,578.00
        $this->assertSame('539610578.00', $byCode['1210']['ending_normal_balance']);

        // Unapplied Cash 2200: 1315 cleared (0), remaining = Welahan OB (50k) + Muktisari/Panisihan overpay (51k) - refunds (100k) = 1,000.00
        $this->assertSame('1000.00', $byCode['2200']['ending_normal_balance']);

        // FND-2217-LKS2-25 allocated = 18,123,300.00, disbursed = 8,995,500.00 -> net 9,127,800.00
        $fnd2217 = Fund::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', 'FND-2217-LKS2-25')->firstOrFail();
        $alloc2217Sum = (string) FundAllocation::withoutGlobalScopes()->where('fund_id', $fnd2217->id)->sum('allocated_amount');
        $this->assertSame('18123300.00', Money::of($alloc2217Sum)->getAmount());

        // Balance Sheet & Cash Flow & Activity Statement ISAK 35
        $bs = app(BalanceSheetReportService::class)->generate($filter, $this->approver);
        $this->assertTrue($bs['summary']['is_balanced']);
        $this->assertSame('0.00', $bs['summary']['variance']);

        $cf = app(CashFlowReportService::class)->generate($filter, $this->approver);
        $this->assertSame('1481391404.00', $cf['summary']['opening_cash_balance']);
        $this->assertTrue($cf['summary']['is_reconciled_to_gl']);

        $act = app(ActivityStatementReportService::class)->generate($filter, $this->approver);
        // Net activity surplus changes: -22,550,000 (SK 50%) + 3,000,000 (SAKOMA out of 5120) - 51,000 (overpay) + 100,000 (refund)
        // Original surplus was +14,041,451.00 -> adjusted = 14,041,451 - 22,550,000 + 3,000,000 - 51,000 + 100,000 = -5,459,549.00
        $this->assertSame('-5459549.00', $act['summary']['surplus_deficit']);

        // Real Cash Breakdown is tied 0.00 & BALANCED
        $rcb = app(RealCashBreakdownReportService::class)->generate($filter, $this->approver);
        $this->assertTrue($rcb['summary']['is_tied_to_gl']);
        $this->assertSame('BALANCED', $rcb['summary']['fund_subledger_gl_status']);
        $this->assertSame('14150000.00', $rcb['pink_block_breakdown']['compartment_3_cash_and_non_cash_bridge']['employee_advances_1220_kasbon']);

        // All 4 July Reconciliations have true Opening Balance (> 0) and difference = 0.00
        $recons = Reconciliation::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->orderBy('id')
            ->get();
        $this->assertCount(4, $recons);
        foreach ($recons as $recon) {
            $this->assertSame('completed', $recon->status);
            $this->assertSame('0.00', $recon->difference);
            $this->assertSame('0.00', $recon->unexplained_difference);
            $this->assertNotSame('0.00', $recon->ledger_opening_balance);
        }

        // Period Close July 2026 succeeds cleanly without blocker!
        $periodJuly = FiscalPeriod::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', '2026-07')
            ->firstOrFail();

        $closed = app(FiscalPeriodService::class)->closePeriod($periodJuly, $this->approver);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $closed->status);
    }
}
