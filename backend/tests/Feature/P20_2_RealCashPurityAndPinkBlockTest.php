<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Services\RealCashBreakdownReportService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class P20_2_RealCashPurityAndPinkBlockTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private Account $acc1130;

    private Account $acc1210;

    private Account $acc3100;

    private Account $acc2110;

    private BankAccount $giro304;

    private Fund $fund;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = $this->createUser('op-p202@test.org', Role::ACCOUNTING_OPERATOR);
        $this->approver = $this->createUser('app-p202@test.org', Role::APPROVER);

        $this->acc1130 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1130')->firstOrFail();
        $this->acc1210 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1210')->firstOrFail();
        $this->acc3100 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '3100')->firstOrFail();
        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2110')->firstOrFail();

        $this->giro304 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('account_number', '010601002332304')
            ->firstOrFail();

        $this->fund = Fund::create([
            'organization_id' => $this->org->id,
            'code' => 'FND-TEST-P202',
            'name' => 'Dana Test P20.2',
            'account_id' => $this->acc2110->id,
            'status' => Fund::STATUS_ACTIVE,
        ]);

        FiscalPeriod::create([
            'organization_id' => $this->org->id,
            'code' => '2026-07',
            'name' => 'Juli 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_real_cash_breakdown_is_strictly_read_only_and_includes_pink_block_bridge(): void
    {
        TenantContext::setTenantId((int) $this->org->id);

        $posting = app(JournalPostingService::class);
        $draft = $posting->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => '2026-07-01',
            'entry_type' => JournalEntry::TYPE_OPENING_BALANCE,
            'reference' => 'OB-P202',
            'description' => 'Saldo Awal Kas & Piutang',
            'lines' => [
                ['account_id' => $this->acc1130->id, 'debit' => '5000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
                ['account_id' => $this->acc1210->id, 'debit' => '3000000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => '8000000.00'],
            ],
        ], $this->operator);
        $posting->post($draft, $this->approver);

        $allocService = app(FundAllocationService::class);
        $alloc = $allocService->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $this->fund->id,
            'allocation_date' => '2026-07-01',
            'source_type' => 'opening_balance',
            'source_account_id' => $this->acc3100->id,
            'allocated_amount' => '6000000.00',
            'description' => 'Alokasi Dana Test',
        ], $this->operator);
        $allocService->submit($alloc->id, $this->operator);
        $allocService->approveAndPost($alloc->id, $this->approver);

        $auditCountBefore = AuditLog::withoutGlobalScopes()->where('organization_id', $this->org->id)->count();

        $report = app(RealCashBreakdownReportService::class)->generate(
            ReportFilterDTO::fromArray((int) $this->org->id, ['as_of_date' => '2026-07-31']),
            $this->approver
        );

        $auditCountAfter = AuditLog::withoutGlobalScopes()->where('organization_id', $this->org->id)->count();

        // Read-only report MUST write zero audit_logs rows
        $this->assertSame($auditCountBefore, $auditCountAfter);

        // Pink Block bridge checks
        $this->assertSame('5000000.00', $report['summary']['total_cash_and_bank_gl']);
        $this->assertSame('6000000.00', $report['summary']['total_restricted_funds_21xx']);
        $this->assertSame('-1000000.00', $report['summary']['total_unrestricted_cash']);
        $this->assertTrue($report['summary']['is_tied_to_gl']);

        $pink = $report['pink_block_breakdown'];
        $this->assertSame('3000000.00', $pink['compartment_3_cash_and_non_cash_bridge']['receivables_1210_backing_21xx']);
        $this->assertSame('2000000.00', $pink['compartment_3_cash_and_non_cash_bridge']['economic_cash_plus_receivables_less_21xx_2200']);

        // Explicit reconcile() without writeAudit=false still writes audit_logs
        app(FundGlReconciliationService::class)->reconcile((int) $this->org->id, '2026-07-31', $this->approver);
        $this->assertSame(
            $auditCountAfter + 1,
            AuditLog::withoutGlobalScopes()->where('organization_id', $this->org->id)->count()
        );
    }

    private function createUser(string $email, string $roleName): User
    {
        $user = User::factory()->create([
            'organization_id' => $this->org->id,
            'email' => $email,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
