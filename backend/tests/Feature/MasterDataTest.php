<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\OpeningBalanceConfigurationException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Services\BankAccountService;
use App\Domain\Classification\Models\TransactionCategory;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Counterparty\Models\CounterpartyAlias;
use App\Domain\Counterparty\Services\CounterpartyService;
use App\Domain\Fund\Exceptions\NegativeFundBalanceException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Fund\Services\FundService;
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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MasterDataTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $adminB;

    private BankAccountService $bankAccountService;

    private CounterpartyService $counterpartyService;

    private FundService $fundService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::create([
            'code' => 'ORG-TEST-B',
            'name' => 'Organisasi Test B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->adminA = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();

        $this->adminB = User::create([
            'organization_id' => $this->orgB->id,
            'name' => 'Admin Org B',
            'email' => 'admin-b@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->adminB->assignRole(Role::ACCOUNTING_ADMIN);

        $this->bankAccountService = app(BankAccountService::class);
        $this->counterpartyService = app(CounterpartyService::class);
        $this->fundService = app(FundService::class);
    }

    public function test_master_data_seeder_populates_golden_dataset(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        // 1. Bank Accounts (3 BRI + 1 Kas Tunai)
        $accounts = BankAccount::where('organization_id', $this->orgA->id)->get();
        $this->assertCount(4, $accounts);

        $giro308 = $accounts->firstWhere('account_number', '010601003863308');
        $this->assertNotNull($giro308);
        $this->assertEquals(BankAccount::TYPE_GIRO, $giro308->type);
        $this->assertNotNull($giro308->account_id);

        // 2. System Counterparties
        $bankBri = Counterparty::where('organization_id', $this->orgA->id)
            ->where('code', 'BANK-BRI')
            ->first();
        $this->assertNotNull($bankBri);
        $this->assertEquals(Counterparty::ROLE_BANK, $bankBri->role);

        // Aliases attached
        $this->assertTrue(
            CounterpartyAlias::where('counterparty_id', $bankBri->id)
                ->where('alias_name', 'Bunga Rekening (Bank)')
                ->exists()
        );

        // 3. Golden School: MI Darwata Sindangbarang
        $darwata = Counterparty::where('organization_id', $this->orgA->id)
            ->where('code', 'MI-DARWATA-01')
            ->first();
        $this->assertNotNull($darwata);

        // 4. Categories & Funds
        $this->assertTrue(TransactionCategory::where('organization_id', $this->orgA->id)->where('code', 'IN-BOS')->exists());
        $this->assertTrue(Fund::where('organization_id', $this->orgA->id)->where('code', 'DANA-ABADI')->exists());
        $this->assertTrue(Program::where('organization_id', $this->orgA->id)->where('code', 'PROG-BOS')->exists());
    }

    public function test_bank_account_opening_balance_prohibited(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        // Guard via Service
        $this->expectException(OpeningBalanceConfigurationException::class);
        $this->bankAccountService->create([
            'organization_id' => $this->orgA->id,
            'bank_name' => 'Bank Mandiri',
            'account_number' => '1234567890',
            'account_name' => 'Rekening Tes',
            'opening_balance' => 50000000,
        ]);
    }

    public function test_bank_account_opening_balance_prohibited_via_api(): void
    {
        Sanctum::actingAs($this->adminA);

        $response = $this->postJson('/api/v1/bank-accounts', [
            'bank_name' => 'Bank Mandiri',
            'account_number' => '1234567890',
            'account_name' => 'Rekening Tes',
            'opening_balance' => 50000000,
        ], [
            'X-Tenant-ID' => (string) $this->orgA->id,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['opening_balance']);
    }

    public function test_bank_account_tenant_isolation(): void
    {
        Sanctum::actingAs($this->adminA);

        // Create bank account in Org A
        $createRes = $this->postJson('/api/v1/bank-accounts', [
            'bank_name' => 'Bank Jateng',
            'account_number' => '9988776655',
            'account_name' => 'Kas Cabang Khusus',
            'type' => 'current',
        ], [
            'X-Tenant-ID' => (string) $this->orgA->id,
        ]);
        $createRes->assertStatus(201);
        $accId = $createRes->json('data.id');

        // Admin B trying to access Org A's bank account
        Sanctum::actingAs($this->adminB);
        $getRes = $this->getJson("/api/v1/bank-accounts/{$accId}", [
            'X-Tenant-ID' => (string) $this->orgB->id,
        ]);
        $getRes->assertStatus(404);
    }

    public function test_counterparty_resolution_engine(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        // 1. Exact Name Match
        $resolved1 = $this->counterpartyService->resolve($this->orgA->id, 'Bank BRI');
        $this->assertNotNull($resolved1);
        $this->assertEquals('BANK-BRI', $resolved1->code);

        // 2. Alias Match
        $resolved2 = $this->counterpartyService->resolve($this->orgA->id, 'Bunga Rekening (Bank)');
        $this->assertNotNull($resolved2);
        $this->assertEquals('BANK-BRI', $resolved2->code);

        // 3. Substring match inside mutation description: MI Darwata
        $resolved3 = $this->counterpartyService->resolve(
            $this->orgA->id,
            'SETORAN KAS MI DARWATA SINDANGBARANG TAHAP 1'
        );
        $this->assertNotNull($resolved3);
        $this->assertEquals('MI-DARWATA-01', $resolved3->code);

        // 4. Unknown string returns null
        $resolved4 = $this->counterpartyService->resolve($this->orgA->id, 'NAMA TIDAK DIKENAL XYZ');
        $this->assertNull($resolved4);
    }

    public function test_counterparty_resolve_via_api(): void
    {
        Sanctum::actingAs($this->adminA);

        $response = $this->postJson('/api/v1/counterparties/resolve', [
            'name' => 'Adm Bank',
        ], [
            'X-Tenant-ID' => (string) $this->orgA->id,
        ]);

        $response->assertStatus(200);
        $this->assertEquals('BANK-BRI', $response->json('data.code'));
    }

    public function test_fund_allocation_and_negative_balance_guard(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        $fund = Fund::where('organization_id', $this->orgA->id)->where('code', 'DANA-RAMADHAN')->firstOrFail();
        $bankAccount = BankAccount::where('organization_id', $this->orgA->id)->firstOrFail();
        $operatorA = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();

        $allocationService = app(FundAllocationService::class);
        $commitmentService = app(FundCommitmentService::class);
        $realizationService = app(FundRealizationService::class);

        // 1. Create & Approve Canonical Allocation Rp10.000.000
        $draftAlloc = $allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $fund->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '10000000.00',
        ], $operatorA);
        $allocationService->submit($draftAlloc->id, $operatorA);
        $allocation = $allocationService->approveAndPost($draftAlloc->id, $this->adminA);

        $this->assertEquals('10000000.00', $allocation->allocated_amount);
        $this->assertEquals('10000000.00', $allocation->available_amount);

        // 2. Commit Rp4.000.000 -> Available becomes Rp6.000.000
        $draftCommit = $commitmentService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocation->id,
            'commitment_date' => '2026-03-06',
            'committed_amount' => '4000000.00',
            'description' => 'Komitmen kegiatan Ramadhan',
        ], $operatorA);
        $commitmentService->approve($draftCommit->id, $this->adminA);
        $allocation->refresh();
        $this->assertEquals('6000000.00', $allocation->available_amount);

        // 3. Disburse Rp3.000.000 -> Available becomes Rp3.000.000
        $draftReal = $realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocation->id,
            'realization_date' => '2026-03-07',
            'bank_account_id' => $bankAccount->id,
            'amount' => '3000000.00',
            'description' => 'Pencairan tahap 1 Ramadhan',
        ], $operatorA);
        $realizationService->submit($draftReal->id, $operatorA);
        $realizationService->approveAndPost($draftReal->id, $this->adminA);
        $allocation->refresh();
        $this->assertEquals('3000000.00', $allocation->available_amount);

        // 4. Over-disbursement guard: Attempt to disburse Rp5.000.000 when only Rp3.000.000 is available
        $this->expectException(NegativeFundBalanceException::class);
        $realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocation->id,
            'realization_date' => '2026-03-08',
            'bank_account_id' => $bankAccount->id,
            'amount' => '5000000.00',
            'description' => 'Pencairan melebihi saldo tersedia',
        ], $operatorA);
    }

    public function test_fund_disbursement_guard_via_api(): void
    {
        $operatorA = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $fund = Fund::where('organization_id', $this->orgA->id)->where('code', 'DANA-BEASISWA')->firstOrFail();
        $period = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $bankAccount = BankAccount::where('organization_id', $this->orgA->id)->firstOrFail();
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // Legacy Phase 4 allocate endpoint MUST return 410 Gone (TD-F03)
        Sanctum::actingAs($this->adminA);
        $this->postJson("/api/v1/funds/{$fund->id}/allocate", [
            'fiscal_period_id' => $period->id,
            'allocated_amount' => 5000000,
        ], $headers)
            ->assertStatus(410)
            ->assertJsonFragment(['error' => 'LEGACY_FUND_ENDPOINT_GONE']);

        // Create & submit canonical allocation via Phase 9 API (Maker: operatorA)
        Sanctum::actingAs($operatorA);
        $allocRes = $this->postJson('/api/v1/fund-allocations', [
            'fund_id' => $fund->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '5000000.00',
            'description' => 'Alokasi Semester Genap',
        ], $headers);
        $allocRes->assertStatus(201);
        $allocationId = $allocRes->json('data.id');
        $this->postJson("/api/v1/fund-allocations/{$allocationId}/submit", [], $headers)->assertStatus(200);

        // Approve canonical allocation (Checker: adminA != operatorA)
        Sanctum::actingAs($this->adminA);
        $this->postJson("/api/v1/fund-allocations/{$allocationId}/approve", [], $headers)->assertStatus(200);

        // Attempt over-disbursement via canonical Phase 9 API -> Expect 422 with NEGATIVE_FUND_BALANCE
        Sanctum::actingAs($operatorA);
        $disburseRes = $this->postJson('/api/v1/fund-realizations', [
            'fund_allocation_id' => $allocationId,
            'realization_date' => '2026-03-06',
            'bank_account_id' => $bankAccount->id,
            'amount' => '7000000.00',
            'description' => 'Pencairan Beasiswa Berlebih',
        ], $headers);

        $disburseRes->assertStatus(422);
        $disburseRes->assertJsonFragment(['error' => 'NEGATIVE_FUND_BALANCE']);
    }

    public function test_program_crud_via_api(): void
    {
        Sanctum::actingAs($this->adminA);

        $response = $this->postJson('/api/v1/programs', [
            'code' => 'PROG-SARPRAS',
            'name' => 'Program Bantuan Sarana Prasarana',
            'description' => 'Rehab gedung madrasah',
        ], [
            'X-Tenant-ID' => (string) $this->orgA->id,
        ]);

        $response->assertStatus(201);
        $this->assertEquals('PROG-SARPRAS', $response->json('data.code'));
    }
}
