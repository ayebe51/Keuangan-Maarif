<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankRawSource;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Migration\Services\Juli2026ClassificationAndSettlementService;
use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
use App\Domain\Migration\Services\Juli2026PostingService;
use App\Domain\Migration\Services\Juli2026ReconciliationService;
use App\Domain\Migration\Services\Juli2026ReportVerificationService;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookData;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Models\User;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class P138GoldenGateE2ETest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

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
        $this->admin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->approver = User::where('email', 'approver@maarif-cilacap.org')->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_p13_8_full_golden_gate_july_2026_pipeline_idempotency_security_and_period_close(): void
    {
        TenantContext::setTenantId($this->org->id);

        // 1. Execute P13.2 -> P13.7 End-to-End Pipeline with per-stage idempotent replay
        $p132 = app(Juli2026OpeningMigrationService::class)->migrate($this->org->id, $this->operator, $this->approver);
        $this->assertFalse($p132['already_migrated']);
        $this->assertTrue(app(Juli2026OpeningMigrationService::class)->migrate($this->org->id, $this->operator, $this->approver)['already_migrated']);

        $p133 = app(Juli2026BankCashImportService::class)->importAll($this->org->id, $this->operator);
        $this->assertFalse($p133['already_imported']);
        $this->assertTrue(app(Juli2026BankCashImportService::class)->importAll($this->org->id, $this->operator)['already_imported']);

        $p134 = app(Juli2026ClassificationAndSettlementService::class)->execute($this->org->id, $this->operator, $this->approver);
        $this->assertFalse($p134['already_staged']);
        $this->assertTrue($p134['verification']['all_gates_passed']);
        $this->assertTrue(app(Juli2026ClassificationAndSettlementService::class)->execute($this->org->id, $this->operator, $this->approver)['already_staged']);

        $p135 = app(Juli2026PostingService::class)->execute($this->org->id, $this->operator, $this->approver);
        $this->assertFalse($p135['already_posted']);
        $this->assertTrue($p135['verification']['all_gates_passed']);
        $this->assertTrue(app(Juli2026PostingService::class)->execute($this->org->id, $this->operator, $this->approver)['already_posted']);

        $p136 = app(Juli2026ReconciliationService::class)->execute($this->org->id, $this->operator, $this->approver);
        $this->assertFalse($p136['already_reconciled']);
        $this->assertTrue($p136['verification']['all_gates_passed']);
        $this->assertTrue(app(Juli2026ReconciliationService::class)->execute($this->org->id, $this->operator, $this->approver)['already_reconciled']);

        $p137 = app(Juli2026ReportVerificationService::class)->verifyAll($this->org->id, $this->approver);
        $this->assertTrue($p137['all_gates_passed']);
        $this->assertSame('0.00', $p137['unexplained_discrepancy']);
        $this->assertSame('1882974383.00', $p137['key_figures']['balance_sheet_total_assets']);
        $this->assertSame('1366236305.00', $p137['key_figures']['cash_flow_ending']);
        $this->assertSame('516738078.00', $p137['key_figures']['receivables_outstanding']);
        $this->assertSame('1938883482.00', $p137['key_figures']['funds_carrying_balance']);

        // 3. Adversarial Security & Invariant Gates
        // 3a. Strict DEC-002 (zero self-approval across all domain workflows)
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->whereColumn('created_by', 'approved_by')->count());
        $this->assertSame(0, ClassificationRule::withoutGlobalScopes()->where('organization_id', $this->org->id)->whereColumn('created_by', 'approved_by')->count());
        $this->assertSame(0, FundRealization::withoutGlobalScopes()->where('organization_id', $this->org->id)->whereColumn('created_by', 'approved_by')->count());
        $this->assertSame(0, Reconciliation::withoutGlobalScopes()->where('organization_id', $this->org->id)->where(function ($q) {
            $q->whereColumn('created_by', 'completed_by')->orWhereColumn('submitted_by', 'completed_by');
        })->count());

        // 3b. Permanent R14/L3 exclusion in persisted DB + migration services & Zero-Float check
        $excludedNeedle = 'RINCIAN'.' '.'MAKMUR';
        $this->assertSame(0, BankRawSource::where('organization_id', $this->org->id)->where('sheet_name', 'LIKE', "%{$excludedNeedle}%")->count());
        $this->assertSame(0, Fund::where('organization_id', $this->org->id)->where('name', 'LIKE', "%{$excludedNeedle}%")->count());

        $migrationDir = base_path('app/Domain/Migration/Services');
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($migrationDir));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $src = file_get_contents($file->getPathname()) ?: '';
                $this->assertSame(0, preg_match('/\((?:float|double)\)|\bfloatval\s*\(/i', $src), "Float cast forbidden in {$file->getFilename()}");
                $this->assertStringNotContainsStringIgnoringCase($excludedNeedle, $src);
            }
        }

        // 3c. Cross-Tenant Isolation on Report Verifier
        $foreignOrg = Organization::create([
            'code' => 'ORG-FOREIGN-P138',
            'name' => 'Foreign Tenant',
            'type' => 'cabang',
            'is_active' => true,
        ]);
        try {
            app(Juli2026ReportVerificationService::class)->verifyAll($foreignOrg->id, $this->approver);
            $this->fail('Expected CrossTenantViolationException when querying another tenant.');
        } catch (CrossTenantViolationException $e) {
            $this->assertStringContainsString((string) $foreignOrg->id, $e->getMessage());
        }

        // 4. Period Close Gate (2026-07 -> CLOSED) & Post-Close Mutation Block
        $period = FiscalPeriod::where('organization_id', $this->org->id)
            ->where('code', Juli2026GoldenWorkbookData::PERIOD_CODE)
            ->firstOrFail();

        $closed = app(FiscalPeriodService::class)->closePeriod($period, $this->admin);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $closed->status);

        $acc1110 = Account::where('organization_id', $this->org->id)->where('code', '1110')->firstOrFail();
        $acc4100 = Account::where('organization_id', $this->org->id)->where('code', '4100')->firstOrFail();

        $this->expectException(ClosedFiscalPeriodException::class);
        app(JournalPostingService::class)->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => '2026-07-15',
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Attempted post-close mutation',
            'lines' => [
                ['account_id' => $acc1110->id, 'debit' => '1000.00', 'credit' => '0.00'],
                ['account_id' => $acc4100->id, 'debit' => '0.00', 'credit' => '1000.00'],
            ],
        ], $this->operator);
    }
}
