<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Migration\Services\Juli2026ClassificationAndSettlementService;
use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
use App\Domain\Migration\Services\Juli2026PostingService;
use App\Domain\Migration\Services\Juli2026ReconciliationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Models\User;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class P136ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private User $superAdmin;

    private Juli2026ReconciliationService $service;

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
        app(Juli2026PostingService::class)->execute($this->org->id, $this->operator, $this->approver);

        $this->service = app(Juli2026ReconciliationService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_p13_6_reconciles_all_3_banks_and_cash_control_to_zero_variance(): void
    {
        $result = $this->service->execute($this->org->id, $this->operator, $this->approver);

        $this->assertFalse($result['already_reconciled']);
        $this->assertSame(4, $result['created_sessions']);
        $this->assertSame(4, $result['completed_sessions']);
        $this->assertSame(0, $result['skipped_existing_completed']);

        $v = $result['verification'];
        $this->assertTrue($v['all_gates_passed']);
        $this->assertSame(4, $v['counts']['completed_sessions']);
        $this->assertSame(315, $v['counts']['bank_transactions_july']);
        $this->assertSame(315, $v['counts']['reconciled_bank_transactions']);
        $this->assertTrue($v['period_close_guard']['is_ready']);
        $this->assertSame(0, $v['period_close_guard']['blocking_reasons_count']);
        $this->assertSame(0, $v['period_close_guard']['unreconciled_bank_accounts_count']);

        // Verify exact statement vs book parity across all 4 accounts
        $giro308 = $v['accounts']['0106-01-000308-30-8'];
        $this->assertSame('102043930.20', $giro308['bank_balance']);
        $this->assertSame('102043930.20', $giro308['book_balance']);
        $this->assertSame('0.00', $giro308['unexplained_difference']);
        $this->assertSame(3, $giro308['reconciled_rows']);

        $giro304 = $v['accounts']['0106-01-000304-30-0'];
        $this->assertSame('672378216.00', $giro304['bank_balance']);
        $this->assertSame('672378216.00', $giro304['book_balance']);
        $this->assertSame('0.00', $giro304['unexplained_difference']);
        $this->assertSame(87, $giro304['reconciled_rows']);

        $tab538 = $v['accounts']['0106-01-000538-53-8'];
        $this->assertSame('494968241.80', $tab538['bank_balance']);
        $this->assertSame('494968241.80', $tab538['book_balance']);
        $this->assertSame('0.00', $tab538['unexplained_difference']);
        $this->assertSame(91, $tab538['reconciled_rows']);

        $kas = $v['accounts']['KAS-TUNAI-01'];
        $this->assertSame('96845917.00', $kas['bank_balance']);
        $this->assertSame('96845917.00', $kas['book_balance']);
        $this->assertSame('0.00', $kas['unexplained_difference']);
        $this->assertSame(134, $kas['reconciled_rows']);

        // D-P13-05 physical cash disclosure
        $this->assertSame('96845917.00', $v['d_p13_05_cash_control']['book_cash_1101']);
        $this->assertSame('103694000.00', $v['d_p13_05_cash_control']['physical_cash_riil']);
        $this->assertSame('6848083.00', $v['d_p13_05_cash_control']['explained_variance_c76']);

        // Idempotent replay creates zero duplicate sessions
        $replay = $this->service->execute($this->org->id, $this->operator, $this->approver);
        $this->assertTrue($replay['already_reconciled']);
        $this->assertSame(0, $replay['created_sessions']);
        $this->assertSame(0, $replay['completed_sessions']);
        $this->assertSame(4, $replay['skipped_existing_completed']);

        // DEC-002 check: no session created/submitted and completed by same actor
        $selfApproved = Reconciliation::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where(function ($q) {
                $q->whereColumn('created_by', 'completed_by')
                    ->orWhereColumn('submitted_by', 'completed_by');
            })
            ->count();
        $this->assertSame(0, $selfApproved);

        $this->assertSame(0, BankTransaction::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('reconciliation_status', '!=', BankReconciliationStatus::RECONCILED->value)
            ->count());
    }

    public function test_p13_6_blocks_self_approval_and_has_zero_float_casts(): void
    {
        $source = file_get_contents(app_path('Domain/Migration/Services/Juli2026ReconciliationService.php')) ?: '';
        $this->assertDoesNotMatchRegularExpression('/\(\s*(float|double)\s*\)|floatval\s*\(/i', $source);

        $this->expectException(InvalidArgumentException::class);
        $this->service->execute($this->org->id, $this->superAdmin, $this->superAdmin);
    }
}
