<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Migration\Services\Juli2026ClassificationAndSettlementService;
use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
use App\Domain\Migration\Services\Juli2026PostingService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Models\User;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class P135PostingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private User $superAdmin;

    private Juli2026PostingService $service;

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
        $this->superAdmin = User::where('email', 'superadmin@maarif.org')->firstOrFail();

        TenantContext::setTenantId($this->org->id);
        app(Juli2026OpeningMigrationService::class)->migrate($this->org->id, $this->operator, $this->approver);
        app(Juli2026BankCashImportService::class)->importAll($this->org->id, $this->operator);
        app(Juli2026ClassificationAndSettlementService::class)->execute($this->org->id, $this->operator, $this->approver);

        $this->service = app(Juli2026PostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_p13_5_posts_all_315_transactions_with_exact_ending_balances_and_tieouts(): void
    {
        $result = $this->service->execute($this->org->id, $this->operator, $this->approver);

        $this->assertFalse($result['already_posted']);
        $this->assertSame(237, $result['posted_counts']['direct_standard']);
        $this->assertSame(2, $result['posted_counts']['internal_transfers']);
        $this->assertSame(26, $result['posted_counts']['matched_receivables']);
        $this->assertSame(4, $result['posted_counts']['unapplied_1315']);
        $this->assertSame(44, $result['posted_counts']['fund_realizations']);
        $this->assertSame(313, $result['posted_counts']['total_operations']);

        $v = $result['verification'];
        $this->assertTrue($v['all_gates_passed']);
        $this->assertSame(315, $v['counts']['business_transactions']);
        $this->assertSame(315, $v['counts']['posted_business_transactions']);
        $this->assertSame(0, $v['counts']['unposted_business_transactions']);
        $this->assertSame(402, $v['counts']['posted_journals_total']);
        $this->assertSame(26, $v['counts']['allocated_receipts']);
        $this->assertSame(4, $v['counts']['review_receipts_1315']);
        $this->assertSame(44, $v['counts']['posted_fund_realizations']);

        // Exact ending balances as of 2026-07-31
        $this->assertSame('0.00', $v['trial_balance']['difference']);
        $this->assertSame('96845917.00', $v['balances']['1110_kas_tunai']);
        $this->assertSame('102043930.20', $v['balances']['1120_giro_308']);
        $this->assertSame('672378216.00', $v['balances']['1130_giro_304']);
        $this->assertSame('494968241.80', $v['balances']['1140_tabungan_538']);
        $this->assertSame('1366236305.00', $v['balances']['total_cash_bank']);
        $this->assertSame('516738078.00', $v['balances']['1210_piutang_madrasah']);
        $this->assertSame('2996500.00', $v['balances']['2200_unapplied_cash']);
        $this->assertSame('1938883482.00', $v['balances']['21xx_fund_control']);

        $this->assertSame('BALANCED', $v['subledger_reconciliations']['receivable_status']);
        $this->assertSame('0.00', $v['subledger_reconciliations']['receivable_discrepancy']);
        $this->assertSame('0.00', $v['subledger_reconciliations']['unapplied_2200_other']);
        $this->assertSame('BALANCED', $v['subledger_reconciliations']['fund_status']);
        $this->assertSame('0.00', $v['subledger_reconciliations']['fund_discrepancy']);

        // Idempotent replay produces zero duplicate postings
        $replay = $this->service->execute($this->org->id, $this->operator, $this->approver);
        $this->assertTrue($replay['already_posted']);
        $this->assertSame(0, $replay['posted_counts']['total_operations']);
        $this->assertSame(402, $replay['verification']['counts']['posted_journals_total']);

        // Verify Maker-Checker DEC-002 on posted journals (created_by != approved_by, zero self-approval)
        $selfApproved = JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->whereColumn('created_by', 'approved_by')
            ->count();
        $this->assertSame(0, $selfApproved);

        // Verify zero unposted FundRealization & all 26 receipts fully allocated
        $this->assertSame(0, FundRealization::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('status', '!=', FundRealization::STATUS_POSTED)->count());
        $this->assertSame(26, PaymentReceipt::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('status', PaymentReceiptStatus::ALLOCATED->value)->count());
        $this->assertSame(0, BusinessTransaction::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('status', '!=', 'posted')->count());
    }

    public function test_p13_5_blocks_self_approval_and_has_zero_float_casts(): void
    {
        $source = file_get_contents(app_path('Domain/Migration/Services/Juli2026PostingService.php')) ?: '';
        $this->assertDoesNotMatchRegularExpression('/\(\s*(float|double)\s*\)|floatval\s*\(/i', $source);

        $this->expectException(InvalidArgumentException::class);
        $this->service->execute($this->org->id, $this->superAdmin, $this->superAdmin);
    }
}
