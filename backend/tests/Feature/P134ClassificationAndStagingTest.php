<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\BusinessTransactionType;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Migration\Services\Juli2026ClassificationAndSettlementService;
use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class P134ClassificationAndStagingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private User $superAdmin;

    private Juli2026ClassificationAndSettlementService $service;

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

        $this->service = app(Juli2026ClassificationAndSettlementService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_p13_4_classifies_pairs_transfers_matches_ar_and_stages_fund_realizations(): void
    {
        $result = $this->service->execute($this->org->id, $this->operator, $this->approver);

        $this->assertFalse($result['already_staged']);
        $this->assertSame(2, $result['rules_created']);
        $this->assertSame(1, $result['mirror_created']);

        $v = $result['verification'];
        $this->assertTrue($v['all_gates_passed']);
        $this->assertSame(315, $v['counts']['business_transactions']);
        $this->assertSame(0, $v['counts']['unclassified']);
        $this->assertSame(0, $v['counts']['suggested']);
        $this->assertSame(4, $v['counts']['paired_transfer_legs']);
        $this->assertSame(0, $v['counts']['unpaired_transfer_legs']);
        $this->assertSame(26, $v['counts']['identified_receipts']);
        $this->assertSame(26, $v['counts']['matched_receivable_biz_txs']);
        $this->assertSame(4, $v['counts']['review_receipts_1315']);
        $this->assertSame(44, $v['counts']['fund_disbursement_txs']);
        $this->assertSame(44, $v['counts']['matched_fund_txs']);
        $this->assertSame(44, $v['counts']['staged_fund_realizations']);

        $this->assertSame('450000000.00', $v['amounts']['internal_transfers_out']);
        $this->assertSame('89665400.00', $v['amounts']['receivable_matched_settlements']);
        $this->assertSame('2996500.00', $v['amounts']['receivable_1315_review_queue']);
        $this->assertSame('92661900.00', $v['amounts']['total_receivable_cash_in']);
        $this->assertSame('221858450.00', $v['amounts']['fund_disbursements_total']);

        // Verify D-P13-06 special legacy overrides
        $acc4200 = Account::where('organization_id', $this->org->id)->where('code', '4200')->firstOrFail();
        $acc5300 = Account::where('organization_id', $this->org->id)->where('code', '5300')->firstOrFail();
        $acc5120 = Account::where('organization_id', $this->org->id)->where('code', '5120')->firstOrFail();
        $acc5400 = Account::where('organization_id', $this->org->id)->where('code', '5400')->firstOrFail();

        $interestG308 = BusinessTransaction::where('organization_id', $this->org->id)
            ->where('amount', '41255.00')
            ->firstOrFail();
        $this->assertSame(BusinessTransactionType::BANK_INTEREST->value, $interestG308->transaction_type);
        $this->assertSame($acc4200->id, $interestG308->target_account_id);

        $taxG308 = BusinessTransaction::where('organization_id', $this->org->id)
            ->where('amount', '8251.00')
            ->firstOrFail();
        $this->assertSame(BusinessTransactionType::BANK_FEE_TAX->value, $taxG308->transaction_type);
        $this->assertSame($acc5300->id, $taxG308->target_account_id);

        $sakoma = BusinessTransaction::where('organization_id', $this->org->id)
            ->where('description', 'LIKE', '[4126]%')
            ->firstOrFail();
        $this->assertSame(BusinessTransactionType::OPERATING_EXPENSE->value, $sakoma->transaction_type);
        $this->assertSame($acc5120->id, $sakoma->target_account_id);

        $batikOut = BusinessTransaction::where('organization_id', $this->org->id)
            ->where('description', 'LIKE', '[3110]%')
            ->firstOrFail();
        $this->assertSame(BusinessTransactionType::OPERATING_EXPENSE->value, $batikOut->transaction_type);
        $this->assertSame($acc5400->id, $batikOut->target_account_id);

        // Ensure zero July GL journals posted prematurely in P13.4 (only 89 opening JEs from P13.2 exist)
        $this->assertSame(89, JournalEntry::where('organization_id', $this->org->id)->count());

        // Ensure P13.3 statement import verification STILL passes after adding the 50jt mirror leg
        $p133Check = app(Juli2026BankCashImportService::class)->verifyImportedStatements($this->org->id);
        $this->assertTrue($p133Check['all_gates_passed']);
        $this->assertSame(314, $p133Check['total_imported_transactions']);
        $this->assertSame(315, BankTransaction::where('organization_id', $this->org->id)->count());

        // Replay must be strictly idempotent
        $replay = $this->service->execute($this->org->id, $this->operator, $this->approver);
        $this->assertTrue($replay['already_staged']);
        $this->assertTrue($replay['verification']['all_gates_passed']);
    }

    public function test_p13_4_enforces_maker_checker_and_zero_float_casts(): void
    {
        $src = file_get_contents(base_path('app/Domain/Migration/Services/Juli2026ClassificationAndSettlementService.php'));
        $this->assertSame(0, preg_match('/\((?:float|double)\)|\bfloatval\s*\(/i', $src));

        try {
            $this->service->execute($this->org->id, $this->superAdmin, $this->superAdmin);
            $this->fail('SuperAdmin self-approval MUST be blocked by DEC-002.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('DEC-002', $e->getMessage());
        }
    }
}
