<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundLedgerEventType;
use App\Domain\Fund\Exceptions\FundHasActiveBalanceException;
use App\Domain\Fund\Exceptions\NegativeFundBalanceException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Fund\Services\FundReturnService;
use App\Domain\Fund\Services\FundService;
use App\Domain\Fund\Services\FundSubledgerService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FundReturnLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $superAdmin;

    private User $adminA;

    private User $operatorA;

    private User $approverA;

    private User $viewerA;

    private User $adminB;

    private BankAccount $giro304;

    private Counterparty $fk2mi;

    private FiscalPeriod $periodA;

    private Fund $fundModul;

    private FundAllocation $activeAllocation;

    private FundRealization $fk2miRealization;

    private FundRealizationService $realizationService;

    private FundReturnService $returnService;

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
            'code' => 'ORG-P95-B',
            'name' => 'Organisasi P9.5 B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->superAdmin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->adminA = $this->createUser('admin-p95@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUser('operator-p95@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p95@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('viewer-p95@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->adminB = $this->createUser('admin-p95-b@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);

        $acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2110')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->periodA = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();

        $this->fk2mi = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'FK2MI-BANTARSARI',
            'role' => Counterparty::ROLE_PAYEE,
            'name' => 'FK2MI Bantarsari',
            'is_active' => true,
        ]);

        $this->fundModul = app(FundService::class)->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'MODUL-II-2526',
            'name' => 'Alokasi Ops Modul II 2025/2026',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $acc2110->id,
            'academic_year' => '2025/2026',
            'legacy_code' => '2216',
        ], $this->adminA);

        $allocService = app(FundAllocationService::class);
        $allocDraft = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '25000000.00',
        ], $this->operatorA);
        $allocService->submit($allocDraft->id, $this->operatorA);
        $this->activeAllocation = $allocService->approveAndPost($allocDraft->id, $this->approverA);

        $this->realizationService = app(FundRealizationService::class);
        $frlDraft = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'from_committed' => false,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'counterparty_id' => $this->fk2mi->id,
            'amount' => '6069000.00',
            'description' => 'Penyaluran Alokasi Ops Modul II — FK2MI Bantarsari',
        ], $this->operatorA);
        $this->realizationService->submit($frlDraft->id, $this->operatorA);
        $this->fk2miRealization = $this->realizationService->approveAndPost($frlDraft->id, $this->approverA);

        // Second direct realization Rp 3.000.000,00 -> total disbursed = 9.069.000, available = 15.931.000
        $frl2 = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'from_committed' => false,
            'realization_date' => '2026-03-14',
            'bank_account_id' => $this->giro304->id,
            'amount' => '3000000.00',
            'description' => 'Penyaluran Alokasi Ops Modul II — FK2MI Kroya',
        ], $this->operatorA);
        $this->realizationService->submit($frl2->id, $this->operatorA);
        $this->realizationService->approveAndPost($frl2->id, $this->approverA);

        $this->returnService = app(FundReturnService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function createUser(string $email, string $role, int $orgId): User
    {
        $u = User::create([
            'organization_id' => $orgId,
            'name' => $role,
            'email' => $email,
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $u->assignRole($role);

        return $u;
    }

    public function test_scenario_7_and_rsk_f04_lpj_return_posts_gl_and_enables_full_return_then_redisburse(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // 1. Operator creates DRAFT return Rp 569.000,00 against FK2MI Bantarsari realization (Skenario 7)
        Sanctum::actingAs($this->operatorA);
        $idemKey = 'p95-return-fk2mi-001';
        $payload = [
            'fund_realization_id' => $this->fk2miRealization->id,
            'return_date' => '2026-03-20',
            'bank_account_id' => $this->giro304->id,
            'amount' => '569000.00',
            'reason' => 'LPJ Sisa Dana Alokasi Ops Modul II — FK2MI Bantarsari',
            'reference_document' => 'LPJ-FK2MI-001',
        ];

        $res = $this->postJson('/api/v1/fund-returns', $payload, array_merge($headers, ['Idempotency-Key' => $idemKey]));
        $res->assertStatus(201)->assertJsonPath('data.status', 'draft');
        $frtId = $res->json('data.id');
        $this->assertStringStartsWith("FRT/LPM/{$this->orgA->id}/2026/03/", $res->json('data.return_number'));

        // Idempotency replay returns same record
        $replay = $this->postJson('/api/v1/fund-returns', $payload, array_merge($headers, ['Idempotency-Key' => $idemKey]));
        $replay->assertStatus(201);
        $this->assertSame($frtId, $replay->json('data.id'));

        // Submit -> Approve & Post by Approver
        $this->postJson("/api/v1/fund-returns/{$frtId}/submit", [], $headers)->assertStatus(200);

        Sanctum::actingAs($this->approverA);
        $approveRes = $this->postJson("/api/v1/fund-returns/{$frtId}/approve", [], $headers);
        $approveRes->assertStatus(200)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.approved_by', $this->approverA->id);

        $jeId = $approveRes->json('data.posted_journal_entry_id');
        $je = JournalEntry::withoutGlobalScopes()->with('lines.account')->findOrFail($jeId);
        $this->assertSame(JournalEntry::STATUS_POSTED, $je->status);

        // Verify double-entry: Dr 1130 Bank BRI Giro 304 / Cr 2110 Alokasi Ops Modul
        $debitLine = $je->lines->firstWhere('debit', '569000.00');
        $creditLine = $je->lines->firstWhere('credit', '569000.00');
        $this->assertSame('1130', $debitLine->account->code);
        $this->assertSame($this->giro304->id, $debitLine->bank_account_id);
        $this->assertSame('2110', $creditLine->account->code);
        $this->assertSame($this->fundModul->id, $creditLine->fund_id);
        $this->assertSame($this->fk2mi->id, $creditLine->counterparty_id);

        $this->assertDatabaseHas('journal_entry_sources', [
            'organization_id' => $this->orgA->id,
            'journal_entry_id' => $je->id,
            'source_type' => JournalEntrySource::TYPE_FUND_RETURN,
            'source_id' => $frtId,
        ]);

        // Verify balances: allocated=25M, disbursed=9.069M, returned=569k, available=16.5M
        $this->fk2miRealization->refresh();
        $this->assertSame('569000.00', $this->fk2miRealization->returned_amount);
        $this->assertSame('5500000.00', $this->fk2miRealization->returnable_amount);

        $this->activeAllocation->refresh();
        $this->assertSame('569000.00', $this->activeAllocation->returned_amount);
        $this->assertSame('16500000.00', $this->activeAllocation->available_amount);
        $this->assertSame('16500000.00', $this->activeAllocation->gl_carrying_balance);

        // 2. RSK-F04: Re-disburse ENTIRE remaining Rp 16.500.000,00 (gross disbursed = 25.569.000 > allocated 25.000.000, net realized = 25.000.000!)
        $redisburseDraft = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'from_committed' => false,
            'realization_date' => '2026-03-22',
            'bank_account_id' => $this->giro304->id,
            'amount' => '16500000.00',
            'description' => 'Pencairan ulang penuh saldo tersedia pasca return',
        ], $this->operatorA);
        $this->realizationService->submit($redisburseDraft->id, $this->operatorA);
        $this->realizationService->approveAndPost($redisburseDraft->id, $this->approverA);

        $this->activeAllocation->refresh();
        $this->assertSame('25569000.00', $this->activeAllocation->disbursed_amount);
        $this->assertSame('569000.00', $this->activeAllocation->returned_amount);
        $this->assertSame('0.00', $this->activeAllocation->available_amount);
        $this->assertSame('0.00', $this->activeAllocation->gl_carrying_balance);

        $subBalances = app(FundSubledgerService::class)->reconstructFundBalances($this->orgA->id, $this->fundModul->id);
        $this->assertSame('0.00', $subBalances['gl_balance']);
        $this->assertSame('0.00', $subBalances['available_balance']);

        // 3. Attempting to reverse the return AFTER funds were re-disbursed MUST fail with NegativeFundBalanceException!
        $this->expectException(NegativeFundBalanceException::class);
        $this->returnService->reverse($frtId, $this->adminA, 'Coba reverse return yang sudah dipakai lagi', '2026-03-23');
    }

    public function test_rsk_f03_phantom_return_blocked_at_draft_and_approval_time(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // 1. Draft exceeding realization amount (7M > 6.069M) blocked immediately (422 EXCESSIVE_FUND_RETURN)
        Sanctum::actingAs($this->operatorA);
        $this->postJson('/api/v1/fund-returns', [
            'fund_realization_id' => $this->fk2miRealization->id,
            'return_date' => '2026-03-20',
            'bank_account_id' => $this->giro304->id,
            'amount' => '7000000.00',
            'reason' => 'Phantom return melebihi pencairan',
        ], $headers)->assertStatus(422)->assertJsonFragment(['error' => 'EXCESSIVE_FUND_RETURN']);

        // 2. Two drafts of 4M each against 6.069M realization: both drafts succeed, first approves, second fails at approval!
        $r1 = $this->returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $this->fk2miRealization->id,
            'return_date' => '2026-03-20',
            'bank_account_id' => $this->giro304->id,
            'amount' => '4000000.00',
            'reason' => 'Return tahap 1 (4M)',
        ], $this->operatorA);
        $r2 = $this->returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $this->fk2miRealization->id,
            'return_date' => '2026-03-20',
            'bank_account_id' => $this->giro304->id,
            'amount' => '4000000.00',
            'reason' => 'Return tahap 2 melebihi sisa (4M)',
        ], $this->operatorA);

        $this->returnService->submit($r1->id, $this->operatorA);
        $this->returnService->submit($r2->id, $this->operatorA);
        $this->returnService->approveAndPost($r1->id, $this->approverA);

        Sanctum::actingAs($this->approverA);
        $this->postJson("/api/v1/fund-returns/{$r2->id}/approve", [], $headers)
            ->assertStatus(422)
            ->assertJsonFragment(['error' => 'EXCESSIVE_FUND_RETURN']);
    }

    public function test_rsk_f18_dependent_reversal_chain_return_first_then_realization(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        $ret = $this->returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $this->fk2miRealization->id,
            'return_date' => '2026-03-20',
            'bank_account_id' => $this->giro304->id,
            'amount' => '569000.00',
            'reason' => 'LPJ Sisa Dana',
        ], $this->operatorA);
        $this->returnService->submit($ret->id, $this->operatorA);
        $postedRet = $this->returnService->approveAndPost($ret->id, $this->approverA);

        // 1. Reversing parent realization while posted return exists MUST fail (RSK-F18)
        try {
            $this->realizationService->reverse($this->fk2miRealization->id, $this->adminA, 'Coba reverse parent dulu', '2026-03-21');
            $this->fail('Expected FundHasActiveBalanceException when reversing realization with active return.');
        } catch (FundHasActiveBalanceException $e) {
            $this->assertStringContainsString('569000.00', $e->getMessage());
        }

        // 2. Reverse FundReturn first via API -> succeeds and writes RETURN_REVERSED
        Sanctum::actingAs($this->adminA);
        $this->postJson("/api/v1/fund-returns/{$postedRet->id}/reverse", [
            'reason' => 'Koreksi bukti setor LPJ',
            'reversal_date' => '2026-03-21',
        ], $headers)->assertStatus(200)->assertJsonPath('data.status', 'reversed');

        $this->fk2miRealization->refresh();
        $this->assertSame('0.00', $this->fk2miRealization->returned_amount);

        $lastEntry = FundLedgerEntry::withoutGlobalScopes()->where('fund_id', $this->fundModul->id)->orderByDesc('id')->first();
        $this->assertSame(FundLedgerEventType::RETURN_REVERSED, $lastEntry->event_type);
        $this->assertSame('15931000.00', $lastEntry->running_gl_balance);

        // 3. Now reversing parent FundRealization SUCCEEDS cleanly!
        $reversedFrl = $this->realizationService->reverse($this->fk2miRealization->id, $this->adminA, 'Reverse setelah return dibalik', '2026-03-21');
        $this->assertSame(FundRealization::STATUS_REVERSED, $reversedFrl->status);

        $subAfter = app(FundSubledgerService::class)->reconstructFundBalances($this->orgA->id, $this->fundModul->id);
        $this->assertSame('22000000.00', $subAfter['gl_balance']);
        $this->assertSame('22000000.00', $subAfter['available_balance']);
    }

    public function test_rsk_f08_rsk_f09_self_approval_rbac_closed_period_and_cross_tenant_guards(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // SuperAdmin self-approval blocked (DEC-002)
        $saDraft = $this->returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $this->fk2miRealization->id,
            'return_date' => '2026-03-20',
            'bank_account_id' => $this->giro304->id,
            'amount' => '100000.00',
            'reason' => 'Return oleh SuperAdmin',
        ], $this->superAdmin);
        $this->returnService->submit($saDraft->id, $this->superAdmin);

        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/fund-returns/{$saDraft->id}/approve", [], $headers)
            ->assertStatus(403)
            ->assertJsonFragment(['error' => 'FUND_SELF_APPROVAL_VIOLATION']);

        // Viewer read-only (200 on GET, 403 on POST)
        Sanctum::actingAs($this->viewerA);
        $this->getJson('/api/v1/fund-returns', $headers)->assertStatus(200);
        $this->postJson('/api/v1/fund-returns', [
            'fund_realization_id' => $this->fk2miRealization->id,
            'return_date' => '2026-03-20',
            'bank_account_id' => $this->giro304->id,
            'amount' => '100000.00',
            'reason' => 'Viewer ilegal',
        ], $headers)->assertStatus(403);

        // Cross-tenant adminB -> 404
        Sanctum::actingAs($this->adminB);
        $this->getJson("/api/v1/fund-returns/{$saDraft->id}", ['X-Tenant-ID' => (string) $this->orgB->id])
            ->assertStatus(404);

        // Closed period blocks approval
        app(FiscalPeriodService::class)->closePeriod($this->periodA, $this->adminA);
        Sanctum::actingAs($this->approverA);
        $this->postJson("/api/v1/fund-returns/{$saDraft->id}/approve", [], $headers)
            ->assertStatus(422)
            ->assertJsonFragment(['error' => 'CLOSED_FISCAL_PERIOD']);
    }
}
