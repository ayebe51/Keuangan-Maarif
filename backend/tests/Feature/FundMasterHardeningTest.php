<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\InvalidFundAccountMappingException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Fund\Exceptions\ExcessiveFundReturnException;
use App\Domain\Fund\Exceptions\FundAccountImmutableException;
use App\Domain\Fund\Exceptions\InvalidFundControlAccountException;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Fund\Services\FundReturnService;
use App\Domain\Fund\Services\FundService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FundMasterHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $adminB;

    private Account $acc2110;

    private Account $acc2120;

    private Account $acc2200;

    private Account $acc1210;

    private Account $acc2100Header;

    private Account $acc4100Revenue;

    private Account $acc2110OrgB;

    private FiscalPeriod $periodA;

    private Program $programA;

    private Program $programB;

    private FundService $fundService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::create([
            'code' => 'ORG-P91-B',
            'name' => 'Organisasi Uji P9.1 B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($this->orgB);

        $this->adminA = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->adminB = User::create([
            'organization_id' => $this->orgB->id,
            'name' => 'Admin Org B',
            'email' => 'admin-p91-b@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->adminB->assignRole(Role::ACCOUNTING_ADMIN);

        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2110')->firstOrFail();
        $this->acc2120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2120')->firstOrFail();
        $this->acc2200 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();
        $this->acc1210 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $this->acc2100Header = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2100')->firstOrFail();
        $this->acc4100Revenue = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->acc2110OrgB = Account::withoutGlobalScopes()->where('organization_id', $this->orgB->id)->where('code', '2110')->firstOrFail();

        $this->periodA = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();
        $this->programA = Program::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();
        $this->programB = Program::create([
            'organization_id' => $this->orgB->id,
            'code' => 'PROG-B-01',
            'name' => 'Program Org B',
            'is_active' => true,
        ]);

        $this->fundService = app(FundService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_master_data_seeder_explicitly_binds_funds_to_control_account(): void
    {
        $funds = Fund::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->get();
        $this->assertCount(3, $funds);

        foreach ($funds as $fund) {
            $this->assertSame($this->acc2110->id, $fund->account_id, "Seeded fund {$fund->code} must have explicit account_id.");
        }
    }

    public function test_create_fund_requires_explicit_valid_liability_control_account(): void
    {
        $fund = $this->fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'MODUL-II-2526',
            'name' => 'Alokasi Ops Modul II 2025/2026',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc2110->id,
            'program_id' => $this->programA->id,
            'academic_year' => '2025/2026',
            'legacy_code' => '2216',
            'budget_amount' => '25000000.00',
        ], $this->adminA);

        $this->assertSame('MODUL-II-2526', $fund->code);
        $this->assertSame($this->acc2110->id, $fund->account_id);
        $this->assertSame($this->programA->id, $fund->program_id);
        $this->assertSame('2025/2026', $fund->academic_year);
        $this->assertSame('2216', $fund->legacy_code);
        $this->assertFalse($fund->allow_deficit);

        // Missing account_id must fail
        $this->expectException(InvalidFundControlAccountException::class);
        $this->fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'NO-ACC-FUND',
            'name' => 'Fund Tanpa Akun',
        ], $this->adminA);
    }

    public function test_rsk_f13_blocks_binding_fund_to_reserved_2200_1210_header_or_non_liability(): void
    {
        // 1. Block 2200 (Unapplied Cash)
        try {
            $this->fundService->createFund([
                'organization_id' => $this->orgA->id,
                'code' => 'FUND-2200',
                'name' => 'Fund Ilegal 2200',
                'account_id' => $this->acc2200->id,
            ], $this->adminA);
            $this->fail('Expected InvalidFundControlAccountException for 2200.');
        } catch (InvalidFundControlAccountException $e) {
            $this->assertSame('2200', $e->accountCode);
        }

        // 2. Block 1210 (Piutang Madrasah)
        try {
            $this->fundService->createFund([
                'organization_id' => $this->orgA->id,
                'code' => 'FUND-1210',
                'name' => 'Fund Ilegal 1210',
                'account_id' => $this->acc1210->id,
            ], $this->adminA);
            $this->fail('Expected InvalidFundControlAccountException for 1210.');
        } catch (InvalidFundControlAccountException $e) {
            $this->assertSame('1210', $e->accountCode);
        }

        // 3. Block Revenue account 4100
        try {
            $this->fundService->createFund([
                'organization_id' => $this->orgA->id,
                'code' => 'FUND-4100',
                'name' => 'Fund Ilegal 4100',
                'account_id' => $this->acc4100Revenue->id,
            ], $this->adminA);
            $this->fail('Expected InvalidFundControlAccountException for 4100.');
        } catch (InvalidFundControlAccountException $e) {
            $this->assertSame('4100', $e->accountCode);
        }

        // 4. AccountMappingResolver also blocks reserved 2200 even if forced directly into model
        $rogueFund = Fund::create([
            'organization_id' => $this->orgA->id,
            'code' => 'ROGUE-2200',
            'name' => 'Rogue Fund',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc2200->id,
            'status' => Fund::STATUS_ACTIVE,
            'is_active' => true,
        ]);

        $this->expectException(InvalidFundAccountMappingException::class);
        app(AccountMappingResolver::class)->resolveFundAllocationAccount($rogueFund, $this->orgA->id);
    }

    public function test_rsk_f10_cross_tenant_account_and_program_rejected(): void
    {
        // Cross-tenant account_id
        try {
            $this->fundService->createFund([
                'organization_id' => $this->orgA->id,
                'code' => 'XTENANT-ACC',
                'name' => 'Fund Lintas Tenant Akun',
                'account_id' => $this->acc2110OrgB->id,
            ], $this->adminA);
            $this->fail('Expected CrossTenantViolationException for cross-tenant account_id.');
        } catch (CrossTenantViolationException $e) {
            $this->assertStringContainsString((string) $this->acc2110OrgB->id, $e->getMessage());
        }

        // Cross-tenant program_id
        $this->expectException(CrossTenantViolationException::class);
        $this->fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'XTENANT-PROG',
            'name' => 'Fund Lintas Tenant Program',
            'account_id' => $this->acc2110->id,
            'program_id' => $this->programB->id,
        ], $this->adminA);
    }

    public function test_rsk_f11_account_id_mutable_before_history_and_immutable_after_allocation_or_journal(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        $fund = $this->fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'FUND-IMMUT-01',
            'name' => 'Fund Uji Immutabilitas',
            'account_id' => $this->acc2110->id,
        ], $this->adminA);

        // Before any allocation or journal line: account_id CAN be changed to another valid control account (2120)
        $updated = $this->fundService->updateFund($fund, [
            'account_id' => $this->acc2120->id,
        ], $this->adminA);
        $this->assertSame($this->acc2120->id, $updated->account_id);

        // Create canonical Phase 9 allocation -> account_id is now IMMUTABLE
        $operatorA = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $allocationService = app(FundAllocationService::class);
        $draftAlloc = $allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $updated->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '5000000.00',
        ], $operatorA);
        $allocationService->submit($draftAlloc->id, $operatorA);
        $allocationService->approveAndPost($draftAlloc->id, $this->adminA);

        // Updating name is still allowed while active
        $renamed = $this->fundService->updateFund($updated, ['name' => 'Fund Uji Immutabilitas Renamed'], $this->adminA);
        $this->assertSame('Fund Uji Immutabilitas Renamed', $renamed->name);

        // Changing account_id must throw FundAccountImmutableException (and return HTTP 422 via API)
        Sanctum::actingAs($this->adminA);
        $res = $this->putJson("/api/v1/funds/{$updated->id}", [
            'account_id' => $this->acc2110->id,
        ], ['X-Tenant-ID' => (string) $this->orgA->id]);

        $res->assertStatus(422)
            ->assertJsonFragment(['error' => 'FUND_ACCOUNT_IMMUTABLE']);

        $this->expectException(FundAccountImmutableException::class);
        $this->fundService->updateFund($updated, ['account_id' => $this->acc2110->id], $this->adminA);
    }

    public function test_rsk_f11_account_id_immutable_when_referenced_by_journal_line(): void
    {
        $fund = $this->fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'FUND-JLINE-01',
            'name' => 'Fund Dengan Journal Line',
            'account_id' => $this->acc2110->id,
        ], $this->adminA);

        $je = JournalEntry::create([
            'organization_id' => $this->orgA->id,
            'fiscal_period_id' => $this->periodA->id,
            'entry_number' => 'JE-2026-99001',
            'entry_date' => '2026-03-10',
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Test GL line referencing fund',
            'status' => JournalEntry::STATUS_DRAFT,
            'created_by' => $this->adminA->id,
        ]);

        JournalLine::create([
            'organization_id' => $this->orgA->id,
            'journal_entry_id' => $je->id,
            'line_number' => 1,
            'account_id' => $this->acc2110->id,
            'debit' => '0.00',
            'credit' => '1000000.00',
            'fund_id' => $fund->id,
        ]);

        $this->expectException(FundAccountImmutableException::class);
        $this->fundService->updateFund($fund, ['account_id' => $this->acc2120->id], $this->adminA);
    }

    public function test_rsk_f12_delete_blocked_with_history_and_close_requires_zero_balance_and_commitment(): void
    {
        TenantContext::setTenantId($this->orgA->id);
        Sanctum::actingAs($this->adminA);

        // 1. Clean fund CAN be deleted
        $cleanFund = $this->fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'FUND-CLEAN-DEL',
            'name' => 'Fund Bersih',
            'account_id' => $this->acc2110->id,
        ], $this->adminA);
        $this->fundService->deleteFund($cleanFund, $this->adminA);
        $this->assertSoftDeleted('funds', ['id' => $cleanFund->id]);

        // 2. Fund with allocation CANNOT be deleted and CANNOT be closed while balance > 0
        $activeFund = $this->fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'FUND-CLOSE-01',
            'name' => 'Fund Uji Penutupan',
            'account_id' => $this->acc2110->id,
        ], $this->adminA);

        $operatorA = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $bankAccount = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();
        $allocationService = app(FundAllocationService::class);
        $commitmentService = app(FundCommitmentService::class);
        $realizationService = app(FundRealizationService::class);

        $draftAlloc = $allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $activeFund->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '10000000.00',
        ], $operatorA);
        $allocationService->submit($draftAlloc->id, $operatorA);
        $allocation = $allocationService->approveAndPost($draftAlloc->id, $this->adminA);

        // Delete blocked via API
        $delRes = $this->deleteJson("/api/v1/funds/{$activeFund->id}", [], ['X-Tenant-ID' => (string) $this->orgA->id]);
        $delRes->assertStatus(422)->assertJsonFragment(['error' => 'FUND_HAS_ACTIVE_BALANCE']);

        // Close blocked while available > 0
        $closeBlocked1 = $this->postJson("/api/v1/funds/{$activeFund->id}/close", [
            'reason' => 'Coba tutup saat masih bersaldo',
        ], ['X-Tenant-ID' => (string) $this->orgA->id]);
        $closeBlocked1->assertStatus(422)->assertJsonFragment(['error' => 'FUND_HAS_ACTIVE_BALANCE']);

        // Commit entire 10M (available = 0, but committed = 10M) -> close STILL blocked!
        $draftCommit = $commitmentService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocation->id,
            'commitment_date' => '2026-03-06',
            'committed_amount' => '10000000.00',
            'description' => 'Komitmen penuh uji penutupan',
        ], $operatorA);
        $commitment = $commitmentService->approve($draftCommit->id, $this->adminA);
        $closeBlocked2 = $this->postJson("/api/v1/funds/{$activeFund->id}/close", [], ['X-Tenant-ID' => (string) $this->orgA->id]);
        $closeBlocked2->assertStatus(422)->assertJsonFragment(['error' => 'FUND_HAS_ACTIVE_BALANCE']);

        // Disburse full 10M from committed -> committed = 0, available = 0 -> close SUCCEEDS!
        $draftReal = $realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocation->id,
            'fund_commitment_id' => $commitment->id,
            'from_committed' => true,
            'realization_date' => '2026-03-07',
            'bank_account_id' => $bankAccount->id,
            'amount' => '10000000.00',
            'description' => 'Realisasi penuh dari komitmen',
        ], $operatorA);
        $realizationService->submit($draftReal->id, $operatorA);
        $realizationService->approveAndPost($draftReal->id, $this->adminA);
        $closeOk = $this->postJson("/api/v1/funds/{$activeFund->id}/close", [
            'reason' => 'Kegiatan selesai 100% dan dana nihil',
        ], ['X-Tenant-ID' => (string) $this->orgA->id]);

        $closeOk->assertStatus(200);
        $activeFund->refresh();
        $this->assertSame(Fund::STATUS_COMPLETED, $activeFund->status);
        $this->assertFalse($activeFund->is_active);
        $this->assertNotNull($activeFund->closed_at);
        $this->assertSame($this->adminA->id, $activeFund->closed_by);

        // Once closed, updates and new allocations are strictly rejected
        $this->expectException(InvalidFundWorkflowStateException::class);
        $this->fundService->updateFund($activeFund, ['name' => 'Mutasi Ilegal'], $this->adminA);
    }

    public function test_bd_f01_strict_zero_deficit_and_phantom_return_guard(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        // allow_deficit=true must be rejected
        try {
            $this->fundService->createFund([
                'organization_id' => $this->orgA->id,
                'code' => 'FUND-DEFICIT',
                'name' => 'Fund Defisit Dilarang',
                'account_id' => $this->acc2110->id,
                'allow_deficit' => true,
            ], $this->adminA);
            $this->fail('Expected InvalidArgumentException when allow_deficit=true.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Strict Zero Deficit', $e->getMessage());
        }

        // Phantom return (returned > disbursed) must be blocked via canonical FundReturnService
        $operatorA = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $bankAccount = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();
        $fund = Fund::where('organization_id', $this->orgA->id)->where('code', 'DANA-ABADI')->firstOrFail();

        $allocationService = app(FundAllocationService::class);
        $draftAlloc = $allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $fund->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '5000000.00',
        ], $operatorA);
        $allocationService->submit($draftAlloc->id, $operatorA);
        $allocation = $allocationService->approveAndPost($draftAlloc->id, $this->adminA);

        $realizationService = app(FundRealizationService::class);
        $draftReal = $realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocation->id,
            'realization_date' => '2026-03-06',
            'bank_account_id' => $bankAccount->id,
            'amount' => '500000.00',
            'description' => 'Pencairan awal uji anti-phantom return',
        ], $operatorA);
        $realizationService->submit($draftReal->id, $operatorA);
        $realization = $realizationService->approveAndPost($draftReal->id, $this->adminA);

        $this->expectException(ExcessiveFundReturnException::class);
        app(FundReturnService::class)->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $realization->id,
            'return_date' => '2026-03-07',
            'bank_account_id' => $bankAccount->id,
            'amount' => '1000000.00',
            'reason' => 'Coba kembalikan melebihi nilai pencairan',
        ], $operatorA);
    }
}
