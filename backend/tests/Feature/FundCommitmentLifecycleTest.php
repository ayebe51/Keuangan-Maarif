<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundLedgerEventType;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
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

class FundCommitmentLifecycleTest extends TestCase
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

    private FundCommitmentService $commitmentService;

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
            'code' => 'ORG-P93-B',
            'name' => 'Organisasi P9.3 B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->superAdmin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->adminA = $this->createUser('admin-p93@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUser('operator-p93@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p93@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('viewer-p93@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->adminB = $this->createUser('admin-p93-b@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);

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
        $draft = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '25000000.00',
        ], $this->operatorA);
        $allocService->submit($draft->id, $this->operatorA);
        $this->activeAllocation = $allocService->approveAndPost($draft->id, $this->approverA);

        $this->commitmentService = app(FundCommitmentService::class);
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

    public function test_commitment_is_strictly_non_gl_locks_and_releases_available_balance_precisely(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];
        $initialJournalCount = JournalEntry::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count();
        $this->assertSame(1, $initialJournalCount);

        // 1. Operator creates DRAFT commitment for FK2MI Bantarsari Rp 6.069.000,00 (Skenario 4)
        Sanctum::actingAs($this->operatorA);
        $idemKey = 'p93-cmt-fk2mi-001';
        $payload = [
            'fund_allocation_id' => $this->activeAllocation->id,
            'commitment_date' => '2026-03-07',
            'expires_at' => '2026-03-31',
            'counterparty_id' => $this->fk2mi->id,
            'committed_amount' => '6069000.00',
            'reference_document' => 'PROP-FK2MI-004',
            'description' => 'Komitmen Alokasi Ops Modul II — FK2MI Bantarsari',
        ];

        $res = $this->postJson('/api/v1/fund-commitments', $payload, array_merge($headers, ['Idempotency-Key' => $idemKey]));
        $res->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.committed_amount', '6069000.00');

        $cmtId = $res->json('data.id');
        $this->assertStringStartsWith("FCM/LPM/{$this->orgA->id}/2026/03/", $res->json('data.commitment_number'));

        // Idempotency replay returns same record
        $replay = $this->postJson('/api/v1/fund-commitments', $payload, array_merge($headers, ['Idempotency-Key' => $idemKey]));
        $replay->assertStatus(201);
        $this->assertSame($cmtId, $replay->json('data.id'));

        // Draft has ZERO balance lock & ZERO subledger entry
        $this->activeAllocation->refresh();
        $this->assertSame('0.00', $this->activeAllocation->committed_amount);
        $this->assertSame('25000000.00', $this->activeAllocation->available_amount);

        // 2. Approver approves commitment -> available drops to 18.931.000,00; GL stays 25.000.000,00; 0 new journals!
        Sanctum::actingAs($this->approverA);
        $this->postJson("/api/v1/fund-commitments/{$cmtId}/approve", [], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.remaining_amount', '6069000.00');

        $this->activeAllocation->refresh();
        $this->assertSame('6069000.00', $this->activeAllocation->committed_amount);
        $this->assertSame('18931000.00', $this->activeAllocation->available_amount);
        $this->assertSame('25000000.00', $this->activeAllocation->gl_carrying_balance);

        // CRITICAL NON-GL INVARIANT: Journal count unchanged!
        $this->assertSame($initialJournalCount, JournalEntry::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count());

        // Verify memo subledger entry (COMMITMENT_ACTIVATED, journal_entry_id = null)
        $subBalances = app(FundSubledgerService::class)->reconstructFundBalances($this->orgA->id, $this->fundModul->id);
        $this->assertSame('25000000.00', $subBalances['gl_balance']);
        $this->assertSame('6069000.00', $subBalances['committed_balance']);
        $this->assertSame('18931000.00', $subBalances['available_balance']);

        // 3. Partial release Rp 1.069.000,00 -> remaining 5.000.000,00, available becomes 20.000.000,00
        $this->postJson("/api/v1/fund-commitments/{$cmtId}/release", [
            'amount' => '1069000.00',
            'reason' => 'Revisi RAB panitia',
            'release_date' => '2026-03-08',
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.released_amount', '1069000.00')
            ->assertJsonPath('data.remaining_amount', '5000000.00');

        // Over-release > 5.000.000,00 MUST fail with 422 FUND_COMMITMENT_EXCEEDED
        $this->postJson("/api/v1/fund-commitments/{$cmtId}/release", [
            'amount' => '5000001.00',
            'reason' => 'Over release test',
            'release_date' => '2026-03-08',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonFragment(['error' => 'FUND_COMMITMENT_EXCEEDED']);

        // 4. Full release of remaining 5.000.000,00 -> status = released, available back to 25.000.000,00
        $this->postJson("/api/v1/fund-commitments/{$cmtId}/release", [
            'reason' => 'Kegiatan ditunda',
            'release_date' => '2026-03-09',
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'released')
            ->assertJsonPath('data.released_amount', '6069000.00')
            ->assertJsonPath('data.remaining_amount', '0.00');

        $this->activeAllocation->refresh();
        $this->assertSame('0.00', $this->activeAllocation->committed_amount);
        $this->assertSame('25000000.00', $this->activeAllocation->available_amount);

        // Still ZERO new GL journals!
        $this->assertSame($initialJournalCount, JournalEntry::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count());

        $subAfter = app(FundSubledgerService::class)->reconstructFundBalances($this->orgA->id, $this->fundModul->id);
        $this->assertSame('25000000.00', $subAfter['gl_balance']);
        $this->assertSame('0.00', $subAfter['committed_balance']);
        $this->assertSame('25000000.00', $subAfter['available_balance']);

        $entries = FundLedgerEntry::withoutGlobalScopes()->where('fund_id', $this->fundModul->id)->orderBy('id')->get();
        $this->assertCount(4, $entries);
        $this->assertSame(FundLedgerEventType::COMMITMENT_ACTIVATED, $entries[1]->event_type);
        $this->assertNull($entries[1]->journal_entry_id);
        $this->assertSame(FundLedgerEventType::COMMITMENT_RELEASED, $entries[2]->event_type);
        $this->assertSame(FundLedgerEventType::COMMITMENT_RELEASED, $entries[3]->event_type);
    }

    public function test_over_commitment_blocked_at_draft_and_approval_time(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // 1. Draft exceeding available (30M > 25M) blocked immediately (422 NEGATIVE_FUND_BALANCE)
        Sanctum::actingAs($this->operatorA);
        $this->postJson('/api/v1/fund-commitments', [
            'fund_allocation_id' => $this->activeAllocation->id,
            'commitment_date' => '2026-03-07',
            'committed_amount' => '30000000.00',
            'description' => 'Over-commitment draft',
        ], $headers)->assertStatus(422)->assertJsonFragment(['error' => 'NEGATIVE_FUND_BALANCE']);

        // 2. Two drafts of 15M each against 25M: both drafts succeed, first approves, second MUST fail at approval!
        $c1 = $this->commitmentService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'commitment_date' => '2026-03-07',
            'committed_amount' => '15000000.00',
            'description' => 'Komitmen 15M pertama',
        ], $this->operatorA);

        $c2 = $this->commitmentService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'commitment_date' => '2026-03-07',
            'committed_amount' => '15000000.00',
            'description' => 'Komitmen 15M kedua',
        ], $this->operatorA);

        $this->commitmentService->approve($c1->id, $this->approverA);

        Sanctum::actingAs($this->approverA);
        $this->postJson("/api/v1/fund-commitments/{$c2->id}/approve", [], $headers)
            ->assertStatus(422)
            ->assertJsonFragment(['error' => 'NEGATIVE_FUND_BALANCE']);
    }

    public function test_maker_checker_rbac_cancel_closed_period_and_cross_tenant_guards(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // 1. Self-approval blocked even for SUPER_ADMIN (DEC-002)
        $saDraft = $this->commitmentService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'commitment_date' => '2026-03-07',
            'committed_amount' => '2000000.00',
            'description' => 'Komitmen oleh SuperAdmin',
        ], $this->superAdmin);

        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/fund-commitments/{$saDraft->id}/approve", [], $headers)
            ->assertStatus(403)
            ->assertJsonFragment(['error' => 'FUND_SELF_APPROVAL_VIOLATION']);

        // 2. Draft cancellation succeeds with 0 balance impact
        $this->postJson("/api/v1/fund-commitments/{$saDraft->id}/cancel", ['reason' => 'Batal sebelum approve'], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');

        // 3. Viewer can read (200) but is blocked from create/approve/release/cancel (403)
        Sanctum::actingAs($this->viewerA);
        $this->getJson('/api/v1/fund-commitments', $headers)->assertStatus(200);
        $this->postJson('/api/v1/fund-commitments', [
            'fund_allocation_id' => $this->activeAllocation->id,
            'commitment_date' => '2026-03-07',
            'committed_amount' => '1000000.00',
            'description' => 'Viewer ilegal',
        ], $headers)->assertStatus(403);

        // 4. Cross-tenant isolation (adminB -> 404)
        Sanctum::actingAs($this->adminB);
        $this->getJson("/api/v1/fund-commitments/{$saDraft->id}", ['X-Tenant-ID' => (string) $this->orgB->id])
            ->assertStatus(404);

        // 5. Closed fiscal period blocks approval
        $draft2 = $this->commitmentService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'commitment_date' => '2026-03-07',
            'committed_amount' => '1000000.00',
            'description' => 'Komitmen sebelum tutup periode',
        ], $this->operatorA);

        app(FiscalPeriodService::class)->closePeriod($this->periodA, $this->adminA);

        Sanctum::actingAs($this->approverA);
        $this->postJson("/api/v1/fund-commitments/{$draft2->id}/approve", [], $headers)
            ->assertStatus(422)
            ->assertJsonFragment(['error' => 'CLOSED_FISCAL_PERIOD']);
    }
}
