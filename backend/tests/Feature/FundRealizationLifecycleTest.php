<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\BusinessTransactionPostingCoordinator;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalDraftGenerator;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundLedgerEventType;
use App\Domain\Fund\Exceptions\FundHasActiveBalanceException;
use App\Domain\Fund\Exceptions\NegativeFundBalanceException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundCommitment;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundRealizationService;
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

class FundRealizationLifecycleTest extends TestCase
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

    private FundRealizationService $realizationService;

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
            'code' => 'ORG-P94-B',
            'name' => 'Organisasi P9.4 B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->superAdmin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->adminA = $this->createUser('admin-p94@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUser('operator-p94@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p94@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('viewer-p94@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->adminB = $this->createUser('admin-p94-b@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);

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

        $this->realizationService = app(FundRealizationService::class);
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

    public function test_scenario_5_and_6_fk2mi_bantarsari_committed_and_direct_realization_gl_and_subledger(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // 1. Create & Approve Commitment Rp 6.069.000,00 for FK2MI Bantarsari
        $cmtService = app(FundCommitmentService::class);
        $cmtDraft = $cmtService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'commitment_date' => '2026-03-07',
            'counterparty_id' => $this->fk2mi->id,
            'committed_amount' => '6069000.00',
            'description' => 'Komitmen Alokasi Ops Modul II — FK2MI Bantarsari',
        ], $this->operatorA);
        $commitment = $cmtService->approve($cmtDraft->id, $this->approverA);

        // 2. Scenario 5: Realize full Rp 6.069.000,00 from commitment via API with Idempotency-Key
        Sanctum::actingAs($this->operatorA);
        $idemKey = 'p94-fk2mi-001';
        $payload = [
            'fund_allocation_id' => $this->activeAllocation->id,
            'fund_commitment_id' => $commitment->id,
            'from_committed' => true,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'counterparty_id' => $this->fk2mi->id,
            'amount' => '6069000.00',
            'reference_document' => 'BKK-MODUL-II-012',
            'description' => 'Penyaluran Alokasi Ops Modul II 2025/2026 — FK2MI Bantarsari',
        ];

        $res = $this->postJson('/api/v1/fund-realizations', $payload, array_merge($headers, ['Idempotency-Key' => $idemKey]));
        $res->assertStatus(201)->assertJsonPath('data.status', 'draft');
        $frlId = $res->json('data.id');
        $this->assertStringStartsWith("FRL/LPM/{$this->orgA->id}/2026/03/", $res->json('data.realization_number'));

        // Idempotency replay returns same record
        $replay = $this->postJson('/api/v1/fund-realizations', $payload, array_merge($headers, ['Idempotency-Key' => $idemKey]));
        $replay->assertStatus(201);
        $this->assertSame($frlId, $replay->json('data.id'));

        // Submit -> Approve & Post by Approver
        $this->postJson("/api/v1/fund-realizations/{$frlId}/submit", [], $headers)->assertStatus(200);

        Sanctum::actingAs($this->approverA);
        $approveRes = $this->postJson("/api/v1/fund-realizations/{$frlId}/approve", [], $headers);
        $approveRes->assertStatus(200)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.approved_by', $this->approverA->id);

        $jeId = $approveRes->json('data.posted_journal_entry_id');
        $je = JournalEntry::withoutGlobalScopes()->with('lines.account')->findOrFail($jeId);
        $this->assertSame(JournalEntry::STATUS_POSTED, $je->status);

        // Verify exact double-entry: Dr 2110 (fund_id, counterparty_id) / Cr 1130 Bank BRI Giro 304
        $debitLine = $je->lines->firstWhere('debit', '6069000.00');
        $creditLine = $je->lines->firstWhere('credit', '6069000.00');
        $this->assertSame('2110', $debitLine->account->code);
        $this->assertSame($this->fundModul->id, $debitLine->fund_id);
        $this->assertSame($this->fk2mi->id, $debitLine->counterparty_id);
        $this->assertSame('1130', $creditLine->account->code);
        $this->assertSame($this->giro304->id, $creditLine->bank_account_id);

        $this->assertDatabaseHas('journal_entry_sources', [
            'organization_id' => $this->orgA->id,
            'journal_entry_id' => $je->id,
            'source_type' => JournalEntrySource::TYPE_FUND_REALIZATION,
            'source_id' => $frlId,
        ]);

        // Verify Commitment & Allocation state
        $commitment->refresh();
        $this->assertSame(FundCommitment::STATUS_REALIZED, $commitment->status);
        $this->assertSame('6069000.00', $commitment->realized_amount);
        $this->assertSame('0.00', $commitment->remaining_amount);

        $this->activeAllocation->refresh();
        $this->assertSame('0.00', $this->activeAllocation->committed_amount);
        $this->assertSame('6069000.00', $this->activeAllocation->disbursed_amount);
        $this->assertSame('18931000.00', $this->activeAllocation->available_amount);
        $this->assertSame('18931000.00', $this->activeAllocation->gl_carrying_balance);

        // 3. Scenario 6: Direct disbursement Rp 3.000.000,00 (from_committed = false)
        $directDraft = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'from_committed' => false,
            'realization_date' => '2026-03-14',
            'bank_account_id' => $this->giro304->id,
            'amount' => '3000000.00',
            'description' => 'Pencairan langsung FK2MI Kroya',
        ], $this->operatorA);
        $this->realizationService->submit($directDraft->id, $this->operatorA);
        $this->realizationService->approveAndPost($directDraft->id, $this->approverA);

        $this->activeAllocation->refresh();
        $this->assertSame('9069000.00', $this->activeAllocation->disbursed_amount);
        $this->assertSame('15931000.00', $this->activeAllocation->available_amount);

        // Subledger tie-out = 15.931.000,00
        $subBalances = app(FundSubledgerService::class)->reconstructFundBalances($this->orgA->id, $this->fundModul->id);
        $this->assertSame('15931000.00', $subBalances['gl_balance']);
        $this->assertSame('0.00', $subBalances['committed_balance']);
        $this->assertSame('15931000.00', $subBalances['available_balance']);
    }

    public function test_rsk_f01_rsk_f14_over_disbursement_and_commitment_double_spend_blocked(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // 1. Direct over-disbursement (30M > 25M) -> 422 NEGATIVE_FUND_BALANCE
        Sanctum::actingAs($this->operatorA);
        $this->postJson('/api/v1/fund-realizations', [
            'fund_allocation_id' => $this->activeAllocation->id,
            'from_committed' => false,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'amount' => '30000000.00',
            'description' => 'Over-disbursement attempt',
        ], $headers)->assertStatus(422)->assertJsonFragment(['error' => 'NEGATIVE_FUND_BALANCE']);

        // 2. RSK-F14: Commitment double-spend (two drafts of 4M each against 5M commitment: first posts, second fails at approve!)
        $cmtService = app(FundCommitmentService::class);
        $cmt = $cmtService->approve(
            $cmtService->createDraft([
                'organization_id' => $this->orgA->id,
                'fund_allocation_id' => $this->activeAllocation->id,
                'commitment_date' => '2026-03-07',
                'committed_amount' => '5000000.00',
                'description' => 'Komitmen 5M',
            ], $this->operatorA)->id,
            $this->approverA
        );

        $r1 = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'fund_commitment_id' => $cmt->id,
            'from_committed' => true,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'amount' => '4000000.00',
            'description' => 'Realisasi komitmen #1 (4M)',
        ], $this->operatorA);
        $r2 = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'fund_commitment_id' => $cmt->id,
            'from_committed' => true,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'amount' => '4000000.00',
            'description' => 'Realisasi komitmen #2 (4M — double spend)',
        ], $this->operatorA);

        $this->realizationService->submit($r1->id, $this->operatorA);
        $this->realizationService->submit($r2->id, $this->operatorA);
        $this->realizationService->approveAndPost($r1->id, $this->approverA);

        Sanctum::actingAs($this->approverA);
        $this->postJson("/api/v1/fund-realizations/{$r2->id}/approve", [], $headers)
            ->assertStatus(422)
            ->assertJsonFragment(['error' => 'FUND_COMMITMENT_EXCEEDED']);
    }

    public function test_scenario_9_reversal_restores_commitment_and_blocks_if_return_exists(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        $cmtService = app(FundCommitmentService::class);
        $cmt = $cmtService->approve(
            $cmtService->createDraft([
                'organization_id' => $this->orgA->id,
                'fund_allocation_id' => $this->activeAllocation->id,
                'commitment_date' => '2026-03-07',
                'committed_amount' => '5000000.00',
                'description' => 'Komitmen 5M untuk reversal test',
            ], $this->operatorA)->id,
            $this->approverA
        );

        $r = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'fund_commitment_id' => $cmt->id,
            'from_committed' => true,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'amount' => '5000000.00',
            'description' => 'Realisasi 5M',
        ], $this->operatorA);
        $this->realizationService->submit($r->id, $this->operatorA);
        $posted = $this->realizationService->approveAndPost($r->id, $this->approverA);

        // Reverse via API (adminA has fund.reverse)
        Sanctum::actingAs($this->adminA);
        $this->postJson("/api/v1/fund-realizations/{$posted->id}/reverse", [
            'reason' => 'Salah rekening tujuan',
            'reversal_date' => '2026-03-13',
        ], $headers)->assertStatus(200)->assertJsonPath('data.status', 'reversed');

        // Commitment & allocation restored accurately
        $cmt->refresh();
        $this->assertSame(FundCommitment::STATUS_ACTIVE, $cmt->status);
        $this->assertSame('0.00', $cmt->realized_amount);
        $this->assertSame('5000000.00', $cmt->remaining_amount);

        $this->activeAllocation->refresh();
        $this->assertSame('0.00', $this->activeAllocation->disbursed_amount);
        $this->assertSame('5000000.00', $this->activeAllocation->committed_amount);
        $this->assertSame('20000000.00', $this->activeAllocation->available_amount);

        $subBalances = app(FundSubledgerService::class)->reconstructFundBalances($this->orgA->id, $this->fundModul->id);
        $this->assertSame('25000000.00', $subBalances['gl_balance']);
        $this->assertSame('5000000.00', $subBalances['committed_balance']);
        $this->assertSame('20000000.00', $subBalances['available_balance']);

        // RSK-F18: Realization with returned_amount > 0 CANNOT be reversed
        $rDirect = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'from_committed' => false,
            'realization_date' => '2026-03-14',
            'bank_account_id' => $this->giro304->id,
            'amount' => '2000000.00',
            'description' => 'Realisasi langsung 2M',
        ], $this->operatorA);
        $this->realizationService->submit($rDirect->id, $this->operatorA);
        $postedDirect = $this->realizationService->approveAndPost($rDirect->id, $this->approverA);

        $postedDirect->returned_amount = '500000.00';
        $postedDirect->save();

        $this->expectException(FundHasActiveBalanceException::class);
        $this->realizationService->reverse($postedDirect->id, $this->adminA, 'Coba reverse padahal ada return', '2026-03-15');
    }

    public function test_gap_03_business_transaction_posting_coordinator_syncs_and_reverses_allocation_disbursement(): void
    {
        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro304->id,
            'filename' => 'giro304_p94.xlsx',
            'format' => 'xlsx',
            'file_hash' => hash('sha256', 'p94-file'),
            'status' => 'done',
            'imported_by' => $this->operatorA->id,
        ]);

        // 1. Over-balance ALLOCATION_DISBURSEMENT (30M > 25M) MUST fail and roll back GL posting!
        $bankTxOver = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_import_id' => $import->id,
            'bank_account_id' => $this->giro304->id,
            'transaction_date' => '2026-03-15',
            'value_date' => '2026-03-15',
            'description' => 'Pencairan melebihi saldo',
            'reference_number' => 'REF-OVER-P94',
            'direction' => BankTransactionDirection::OUT,
            'amount' => '30000000.00',
            'fingerprint' => hash('sha256', 'fp-over-p94'),
            'balance_after' => '100000000.00',
        ]);

        $btOver = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'transaction_number' => BusinessTransaction::generateTransactionNumber($this->orgA->id, 2026),
            'bank_transaction_id' => $bankTxOver->id,
            'fiscal_period_id' => $this->periodA->id,
            'transaction_date' => '2026-03-15',
            'value_date' => '2026-03-15',
            'transaction_type' => 'ALLOCATION_DISBURSEMENT',
            'direction' => 'OUT',
            'amount' => '30000000.00',
            'counterparty_id' => $this->fk2mi->id,
            'fund_id' => $this->fundModul->id,
            'classification_status' => ClassificationStatus::CLASSIFIED->value,
            'auto_post_eligible' => false,
            'description' => 'Over-disbursement via BT Coordinator',
            'status' => 'draft',
        ]);

        app(JournalDraftGenerator::class)->generate($btOver, $this->operatorA);

        $coordinator = app(BusinessTransactionPostingCoordinator::class);
        try {
            $coordinator->approveAndPost($btOver, $this->approverA);
            $this->fail('Expected NegativeFundBalanceException when posting ALLOCATION_DISBURSEMENT exceeding fund balance.');
        } catch (NegativeFundBalanceException $e) {
            $this->assertSame('MODUL-II-2526', $e->fundCode);
        }

        // Verify rollback: BT is NOT posted!
        $btOver->refresh();
        $this->assertFalse($btOver->isPosted());

        // 2. Valid ALLOCATION_DISBURSEMENT (6.069.000,00 <= 25M) posts GL AND atomically creates FundRealization + FundLedgerEntry!
        $bankTxOk = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_import_id' => $import->id,
            'bank_account_id' => $this->giro304->id,
            'transaction_date' => '2026-03-16',
            'value_date' => '2026-03-16',
            'description' => 'Alokasi Ops Modul II 2025/2026 — FK2MI Bantarsari',
            'reference_number' => 'REF-OK-P94',
            'direction' => BankTransactionDirection::OUT,
            'amount' => '6069000.00',
            'fingerprint' => hash('sha256', 'fp-ok-p94'),
            'balance_after' => '93931000.00',
        ]);

        $btOk = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'transaction_number' => BusinessTransaction::generateTransactionNumber($this->orgA->id, 2026),
            'bank_transaction_id' => $bankTxOk->id,
            'fiscal_period_id' => $this->periodA->id,
            'transaction_date' => '2026-03-16',
            'value_date' => '2026-03-16',
            'transaction_type' => 'ALLOCATION_DISBURSEMENT',
            'direction' => 'OUT',
            'amount' => '6069000.00',
            'counterparty_id' => $this->fk2mi->id,
            'fund_id' => $this->fundModul->id,
            'classification_status' => ClassificationStatus::CLASSIFIED->value,
            'auto_post_eligible' => false,
            'description' => 'FK2MI Bantarsari via BT Coordinator',
            'status' => 'draft',
        ]);

        app(JournalDraftGenerator::class)->generate($btOk, $this->operatorA);
        $postResult = $coordinator->approveAndPost($btOk, $this->approverA);
        $this->assertTrue($postResult['success']);

        $syncedFrl = FundRealization::withoutGlobalScopes()
            ->where('business_transaction_id', $btOk->id)
            ->first();
        $this->assertNotNull($syncedFrl);
        $this->assertSame(FundRealization::STATUS_POSTED, $syncedFrl->status);
        $this->assertSame('6069000.00', $syncedFrl->amount);

        $this->activeAllocation->refresh();
        $this->assertSame('6069000.00', $this->activeAllocation->disbursed_amount);
        $this->assertSame('18931000.00', $this->activeAllocation->available_amount);

        // 3. Reversing BT atomically reverses synced FundRealization & writes REALIZATION_REVERSED
        $coordinator->reverse($btOk, $this->adminA, 'Reversal koreksi bank OUT', '2026-03-17');

        $syncedFrl->refresh();
        $this->assertSame(FundRealization::STATUS_REVERSED, $syncedFrl->status);

        $this->activeAllocation->refresh();
        $this->assertSame('0.00', $this->activeAllocation->disbursed_amount);
        $this->assertSame('25000000.00', $this->activeAllocation->available_amount);

        $lastLedger = FundLedgerEntry::withoutGlobalScopes()->where('fund_id', $this->fundModul->id)->orderByDesc('id')->first();
        $this->assertSame(FundLedgerEventType::REALIZATION_REVERSED, $lastLedger->event_type);
        $this->assertSame('25000000.00', $lastLedger->running_gl_balance);
    }

    public function test_rsk_f08_rsk_f09_self_approval_rbac_closed_period_and_cross_tenant_guards(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        // SuperAdmin self-approval blocked (DEC-002)
        $saDraft = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $this->activeAllocation->id,
            'from_committed' => false,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'amount' => '1000000.00',
            'description' => 'Realisasi oleh SuperAdmin',
        ], $this->superAdmin);
        $this->realizationService->submit($saDraft->id, $this->superAdmin);

        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/fund-realizations/{$saDraft->id}/approve", [], $headers)
            ->assertStatus(403)
            ->assertJsonFragment(['error' => 'FUND_SELF_APPROVAL_VIOLATION']);

        // Viewer read-only (200 on GET, 403 on POST)
        Sanctum::actingAs($this->viewerA);
        $this->getJson('/api/v1/fund-realizations', $headers)->assertStatus(200);
        $this->postJson('/api/v1/fund-realizations', [
            'fund_allocation_id' => $this->activeAllocation->id,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'amount' => '100000.00',
            'description' => 'Viewer ilegal',
        ], $headers)->assertStatus(403);

        // Cross-tenant adminB -> 404
        Sanctum::actingAs($this->adminB);
        $this->getJson("/api/v1/fund-realizations/{$saDraft->id}", ['X-Tenant-ID' => (string) $this->orgB->id])
            ->assertStatus(404);

        // Closed period blocks approval
        app(FiscalPeriodService::class)->closePeriod($this->periodA, $this->adminA);
        Sanctum::actingAs($this->approverA);
        $this->postJson("/api/v1/fund-realizations/{$saDraft->id}/approve", [], $headers)
            ->assertStatus(422)
            ->assertJsonFragment(['error' => 'CLOSED_FISCAL_PERIOD']);
    }
}
