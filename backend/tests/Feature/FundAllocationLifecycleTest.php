<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Fund\Enums\FundLedgerEventType;
use App\Domain\Fund\Exceptions\FundHasActiveBalanceException;
use App\Domain\Fund\Exceptions\FundSelfApprovalException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundService;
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

class FundAllocationLifecycleTest extends TestCase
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

    private Account $acc2110;

    private Account $acc2120;

    private BankAccount $giro304;

    private FiscalPeriod $periodA;

    private Fund $fundModul;

    private Fund $fundAsas;

    private FundAllocationService $allocationService;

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
            'code' => 'ORG-P92-B',
            'name' => 'Organisasi P9.2 B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->superAdmin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->adminA = $this->createUser('admin-p92@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUser('operator-p92@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p92@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('viewer-p92@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->adminB = $this->createUser('admin-p92-b@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);

        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2110')->firstOrFail();
        $this->acc2120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2120')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '010601002332304')->firstOrFail();
        $this->periodA = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();

        $fundService = app(FundService::class);
        $this->fundModul = $fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'MODUL-II-2526',
            'name' => 'Alokasi Ops Modul II 2025/2026',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc2110->id,
            'academic_year' => '2025/2026',
            'legacy_code' => '2216',
        ], $this->adminA);

        $this->fundAsas = $fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'ASAS-2526',
            'name' => 'Alokasi ASAS 2025/2026',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc2120->id,
            'academic_year' => '2025/2026',
        ], $this->adminA);

        $this->allocationService = app(FundAllocationService::class);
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

    public function test_rsk_f05_cash_receipt_allocation_draft_produces_zero_gl_and_approve_posts_balanced_journal_and_subledger(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // 1. Maker (Operator) creates DRAFT allocation via API with Idempotency-Key
        Sanctum::actingAs($this->operatorA);
        $idemKey = 'p92-alloc-cash-001';
        $payload = [
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => 'cash_receipt',
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '25000000.00',
            'reference_document' => 'SK-MODUL-II-001',
            'description' => 'Alokasi Ops Modul II dari setoran madrasah',
        ];

        $createRes = $this->postJson('/api/v1/fund-allocations', $payload, array_merge($headers, ['Idempotency-Key' => $idemKey]));
        $createRes->assertStatus(201);
        $allocId = $createRes->json('data.id');
        $allocNo = $createRes->json('data.allocation_number');

        $this->assertStringStartsWith("FAL/LPM/{$this->orgA->id}/2026/03/", $allocNo);
        $this->assertSame('draft', $createRes->json('data.status'));
        $this->assertNull($createRes->json('data.posted_journal_entry_id'));

        // Idempotency replay returns exact same record (RSK-F19)
        $replayRes = $this->postJson('/api/v1/fund-allocations', $payload, array_merge($headers, ['Idempotency-Key' => $idemKey]));
        $replayRes->assertStatus(201);
        $this->assertSame($allocId, $replayRes->json('data.id'));

        // ZERO GL entries and ZERO subledger entries in DRAFT status!
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count());
        $this->assertSame(0, FundLedgerEntry::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count());

        // 2. Maker submits allocation -> PENDING_APPROVAL (still 0 GL entries)
        $this->postJson("/api/v1/fund-allocations/{$allocId}/submit", [], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'pending_approval');

        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count());

        // 3. Checker (Approver) approves & posts -> ACTIVE + Balanced GL Journal + Append-Only Subledger
        Sanctum::actingAs($this->approverA);
        $approveRes = $this->postJson("/api/v1/fund-allocations/{$allocId}/approve", [], $headers);
        $approveRes->assertStatus(200)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.approved_by', $this->approverA->id);

        $jeId = $approveRes->json('data.posted_journal_entry_id');
        $this->assertNotNull($jeId);

        // Verify GL journal: Dr 1130 Bank BRI Giro 304 / Cr 2110 Alokasi Operasional Modul
        $je = JournalEntry::withoutGlobalScopes()->with('lines.account')->findOrFail($jeId);
        $this->assertSame(JournalEntry::STATUS_POSTED, $je->status);
        $this->assertSame($this->operatorA->id, $je->created_by);
        $this->assertSame($this->approverA->id, $je->posted_by);
        $this->assertCount(2, $je->lines);

        $debitLine = $je->lines->firstWhere('debit', '25000000.00');
        $creditLine = $je->lines->firstWhere('credit', '25000000.00');
        $this->assertNotNull($debitLine);
        $this->assertNotNull($creditLine);
        $this->assertSame('1130', $debitLine->account->code);
        $this->assertSame($this->giro304->id, $debitLine->bank_account_id);
        $this->assertSame('2110', $creditLine->account->code);
        $this->assertSame($this->fundModul->id, $creditLine->fund_id);

        // Verify canonical JournalEntrySource
        $this->assertDatabaseHas('journal_entry_sources', [
            'organization_id' => $this->orgA->id,
            'journal_entry_id' => $je->id,
            'source_type' => JournalEntrySource::TYPE_FUND_ALLOCATION,
            'source_id' => $allocId,
        ]);

        // Verify Append-Only FundLedgerEntry
        $ledger = FundLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('fund_id', $this->fundModul->id)
            ->get();
        $this->assertCount(1, $ledger);
        $this->assertSame(FundLedgerEventType::ALLOCATION_POSTED, $ledger->first()->event_type);
        $this->assertSame('25000000.00', $ledger->first()->credit_amount);
        $this->assertSame('0.00', $ledger->first()->debit_amount);
        $this->assertSame('25000000.00', $ledger->first()->running_gl_balance);
        $this->assertSame('25000000.00', $ledger->first()->running_available_balance);
        $this->assertSame($je->id, $ledger->first()->journal_entry_id);

        // Verify GET /api/v1/funds/{id}/ledger endpoint (read-only viewer allowed)
        Sanctum::actingAs($this->viewerA);
        $ledgerRes = $this->getJson("/api/v1/funds/{$this->fundModul->id}/ledger", $headers);
        $ledgerRes->assertStatus(200)
            ->assertJsonPath('balances.gl_balance', '25000000.00')
            ->assertJsonPath('balances.available_balance', '25000000.00')
            ->assertJsonCount(1, 'data');
    }

    public function test_internal_earmark_opening_balance_and_reallocation_journal_sources(): void
    {
        // 1. internal_earmark -> defaults to Dr 3200 / Cr 2110
        $earmark = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-06',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '10000000.00',
        ], $this->operatorA);
        $this->allocationService->submit($earmark->id, $this->operatorA);
        $postedEarmark = $this->allocationService->approveAndPost($earmark->id, $this->approverA);

        $lines1 = $postedEarmark->postedJournalEntry->lines()->with('account')->get();
        $this->assertSame('3200', $lines1->firstWhere('debit', '10000000.00')->account->code);
        $this->assertSame('2110', $lines1->firstWhere('credit', '10000000.00')->account->code);

        // 2. opening_balance -> defaults to Dr 3100 / Cr 2120
        $opening = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAsas->id,
            'allocation_date' => '2026-03-01',
            'source_type' => FundAllocation::SOURCE_OPENING_BALANCE,
            'allocated_amount' => '15000000.00',
        ], $this->operatorA);
        $this->allocationService->submit($opening->id, $this->operatorA);
        $postedOpening = $this->allocationService->approveAndPost($opening->id, $this->approverA);

        $lines2 = $postedOpening->postedJournalEntry->lines()->with('account')->get();
        $this->assertSame('3100', $lines2->firstWhere('debit', '15000000.00')->account->code);
        $this->assertSame('2120', $lines2->firstWhere('credit', '15000000.00')->account->code);

        // 3. reallocation -> Dr 2110 / Cr 2120
        $realloc = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAsas->id,
            'allocation_date' => '2026-03-08',
            'source_type' => FundAllocation::SOURCE_REALLOCATION,
            'source_account_id' => $this->acc2110->id,
            'allocated_amount' => '2000000.00',
        ], $this->operatorA);
        $this->allocationService->submit($realloc->id, $this->operatorA);
        $postedRealloc = $this->allocationService->approveAndPost($realloc->id, $this->approverA);

        $lines3 = $postedRealloc->postedJournalEntry->lines()->with('account')->get();
        $this->assertSame('2110', $lines3->firstWhere('debit', '2000000.00')->account->code);
        $this->assertSame('2120', $lines3->firstWhere('credit', '2000000.00')->account->code);
    }

    public function test_rsk_f08_strict_maker_checker_blocks_self_approval_including_super_admin(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // Even SUPER_ADMIN cannot approve or reject their own allocation draft!
        $draft = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '5000000.00',
        ], $this->superAdmin);
        $this->allocationService->submit($draft->id, $this->superAdmin);

        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/fund-allocations/{$draft->id}/approve", [], $headers)
            ->assertStatus(403)
            ->assertJsonFragment(['error' => 'FUND_SELF_APPROVAL_VIOLATION']);

        $this->postJson("/api/v1/fund-allocations/{$draft->id}/reject", ['reason' => 'Self reject'], $headers)
            ->assertStatus(403)
            ->assertJsonFragment(['error' => 'FUND_SELF_APPROVAL_VIOLATION']);

        $this->expectException(FundSelfApprovalException::class);
        $this->allocationService->approveAndPost($draft->id, $this->superAdmin);
    }

    public function test_reject_resubmit_cancel_and_reversal_with_rsk_f18_dependent_guard(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // 1. Draft -> Submit -> Reject -> Resubmit -> Approve
        $draft = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-10',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '8000000.00',
        ], $this->operatorA);

        $this->allocationService->submit($draft->id, $this->operatorA);
        $rejected = $this->allocationService->reject($draft->id, $this->approverA, 'Nominal SK belum terlampir');
        $this->assertSame(FundAllocation::STATUS_REJECTED, $rejected->status);
        $this->assertSame('Nominal SK belum terlampir', $rejected->rejection_reason);

        // Resubmit & approve
        $this->allocationService->submit($draft->id, $this->operatorA);
        $active = $this->allocationService->approveAndPost($draft->id, $this->approverA);
        $this->assertSame(FundAllocation::STATUS_ACTIVE, $active->status);

        // 2. Reversal via API (ACCOUNTING_ADMIN has fund.reverse)
        Sanctum::actingAs($this->adminA);
        $revRes = $this->postJson("/api/v1/fund-allocations/{$active->id}/reverse", [
            'reason' => 'Salah pemilihan program dana',
            'reversal_date' => '2026-03-11',
        ], $headers);

        $revRes->assertStatus(200)
            ->assertJsonPath('data.status', 'reversed');
        $this->assertNotNull($revRes->json('data.reversal_journal_entry_id'));

        // Subledger has 2 append-only entries (ALLOCATION_POSTED + ALLOCATION_REVERSED) and running balance = 0.00
        $entries = FundLedgerEntry::withoutGlobalScopes()
            ->where('fund_allocation_id', $active->id)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $entries);
        $this->assertSame(FundLedgerEventType::ALLOCATION_POSTED, $entries[0]->event_type);
        $this->assertSame(FundLedgerEventType::ALLOCATION_REVERSED, $entries[1]->event_type);
        $this->assertSame('0.00', $entries[1]->running_gl_balance);
        $this->assertSame('0.00', $entries[1]->running_available_balance);

        // 3. RSK-F18: Allocation with active commitment/disbursement CANNOT be reversed!
        $draft2 = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-12',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '6000000.00',
        ], $this->operatorA);
        $this->allocationService->submit($draft2->id, $this->operatorA);
        $active2 = $this->allocationService->approveAndPost($draft2->id, $this->approverA);

        $commitmentService = app(FundCommitmentService::class);
        $draftCommit = $commitmentService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $active2->id,
            'commitment_date' => '2026-03-12',
            'committed_amount' => '1000000.00',
            'description' => 'Komitmen aktif uji RSK-F18',
        ], $this->operatorA);
        $commitmentService->approve($draftCommit->id, $this->approverA);

        $this->expectException(FundHasActiveBalanceException::class);
        $this->allocationService->reverse($active2->id, $this->adminA, 'Coba reverse saat ada komitmen', '2026-03-13');
    }

    public function test_rsk_f09_closed_period_and_rbac_enforcement_on_fund_allocation_api(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // Viewer cannot create or approve
        Sanctum::actingAs($this->viewerA);
        $this->postJson('/api/v1/fund-allocations', [
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => 'internal_earmark',
            'allocated_amount' => '1000000.00',
        ], $headers)->assertStatus(403);

        // Operator creates & submits
        $draft = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '3000000.00',
        ], $this->operatorA);
        $this->allocationService->submit($draft->id, $this->operatorA);

        // Operator cannot approve (lacks fund.approve / journal.approve)
        Sanctum::actingAs($this->operatorA);
        $this->postJson("/api/v1/fund-allocations/{$draft->id}/approve", [], $headers)->assertStatus(403);

        // Cross-tenant adminB cannot see or touch orgA allocation
        Sanctum::actingAs($this->adminB);
        $this->getJson("/api/v1/fund-allocations/{$draft->id}", ['X-Tenant-ID' => (string) $this->orgB->id])
            ->assertStatus(404);

        // Close fiscal period -> approval in closed period MUST fail with 422 CLOSED_FISCAL_PERIOD
        app(FiscalPeriodService::class)->closePeriod($this->periodA, $this->adminA);

        Sanctum::actingAs($this->approverA);
        $this->postJson("/api/v1/fund-allocations/{$draft->id}/approve", [], $headers)
            ->assertStatus(422)
            ->assertJsonFragment(['error' => 'CLOSED_FISCAL_PERIOD']);
    }
}
