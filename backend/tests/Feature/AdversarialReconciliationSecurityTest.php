<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Bank\Services\RunningBalanceValidator;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\MatchLevel;
use App\Domain\Reconciliation\Enums\ReconciliationItemType;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Exceptions\AggregateMatchImbalanceException;
use App\Domain\Reconciliation\Exceptions\AlreadyReconciledTransactionException;
use App\Domain\Reconciliation\Exceptions\BankReconciliationPeriodCloseException;
use App\Domain\Reconciliation\Exceptions\DuplicateBankReconciliationException;
use App\Domain\Reconciliation\Exceptions\ImmutableReconciliationException;
use App\Domain\Reconciliation\Exceptions\InvalidReconciliationWorkflowException;
use App\Domain\Reconciliation\Exceptions\ReconciliationImbalanceException;
use App\Domain\Reconciliation\Exceptions\ReconciliationSelfApprovalException;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationEvent;
use App\Domain\Reconciliation\Services\ReconciliationExceptionService;
use App\Domain\Reconciliation\Services\ReconciliationItemService;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Phase 10 Adversarial Security & Integrity Suite (RSK-R01 through RSK-R20).
 */
class AdversarialReconciliationSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $reconcilerA;

    private User $approverA;

    private User $superAdmin;

    private User $viewerA;

    private User $auditorA;

    private User $operatorA;

    private User $reconcilerB;

    private Account $acc1120;

    private Account $acc1130;

    private Account $acc1210;

    private Account $acc2110;

    private Account $acc2200;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private BankAccount $bankB;

    private FiscalPeriod $periodMar;

    private FiscalPeriod $periodApr;

    private JournalPostingService $journalPostingService;

    private ReconciliationSessionService $sessionService;

    private ReconciliationMatchingEngine $matchingEngine;

    private ReconciliationItemService $itemService;

    private ReconciliationExceptionService $exceptionService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        config()->set('reconciliation.require_completed_for_bank_mutations', false);

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::where('code', '!=', 'LP-MAARIF-CLP')->first()
            ?? Organization::create([
                'code' => 'ORG-B-ADV10',
                'name' => 'Madrasah Tenant B ADV10',
                'type' => 'madrasah',
                'is_active' => true,
            ]);

        $this->adminA = $this->createUser('adv10-admin@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->reconcilerA = $this->createUser('adv10-reconciler@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approverA = $this->createUser('adv10-approver@test.org', Role::APPROVER, $this->orgA->id);
        $this->superAdmin = $this->createUser('adv10-super@test.org', Role::SUPER_ADMIN, $this->orgA->id);
        $this->viewerA = $this->createUser('adv10-viewer@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->auditorA = $this->createUser('adv10-auditor@test.org', Role::AUDITOR, $this->orgA->id);
        $this->operatorA = $this->createUser('adv10-operator@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->reconcilerB = $this->createUser('adv10-rec-b@test.org', Role::RECONCILER, $this->orgB->id);

        $this->acc1120 = $this->account($this->orgA->id, '1120');
        $this->acc1130 = $this->account($this->orgA->id, '1130');
        $this->acc1210 = $this->account($this->orgA->id, '1210');
        $this->acc2110 = $this->account($this->orgA->id, '2110');
        $this->acc2200 = $this->account($this->orgA->id, '2200');
        $this->acc4100 = $this->account($this->orgA->id, '4100');
        $this->acc5100 = $this->account($this->orgA->id, '5100');

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();

        $acc1120B = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '1120',
            'name' => 'Bank BRI Tenant B',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $this->bankB = BankAccount::create([
            'organization_id' => $this->orgB->id,
            'bank_name' => 'Bank BRI',
            'account_number' => '0106-ADV10-B',
            'account_name' => 'Tenant B Bank',
            'account_type' => BankAccount::TYPE_GIRO,
            'account_id' => $acc1120B->id,
            'is_active' => true,
        ]);

        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();
        $this->periodApr = FiscalPeriod::create([
            'organization_id' => $this->orgA->id,
            'code' => '2026-04',
            'name' => 'April 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-30',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => false,
        ]);

        $this->journalPostingService = app(JournalPostingService::class);
        $this->sessionService = app(ReconciliationSessionService::class);
        $this->matchingEngine = app(ReconciliationMatchingEngine::class);
        $this->itemService = app(ReconciliationItemService::class);
        $this->exceptionService = app(ReconciliationExceptionService::class);
    }

    protected function tearDown(): void
    {
        config()->set('reconciliation.require_completed_for_bank_mutations', false);
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_rsk_r01_direction_reversal_in_vs_credit_and_out_vs_debit_blocked(): void
    {
        $btxIn = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '500000.00');
        $jeOut = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-10', 'OUT', '500000.00', 'REV-01');
        $jlCreditId = (int) $jeOut->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        $this->expectException(InvalidReconciliationWorkflowException::class);
        $this->itemService->createManualMatch($recon->id, $btxIn->id, $jlCreditId, $this->reconcilerA, 'Mencoba membalik arah R01 IN vs Credit');
    }

    public function test_rsk_r02_and_rsk_r03_double_matching_same_bank_tx_or_journal_line_blocked(): void
    {
        $btx1 = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '1000000.00', 'REF-DM-1');
        $btx2 = $this->createBankRow($this->giro308, '2026-03-11', BankTransactionDirection::IN, '1000000.00', 'REF-DM-2');
        $je1 = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-10', 'IN', '1000000.00', 'REF-DM-1');
        $je2 = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-11', 'IN', '1000000.00', 'REF-DM-X');
        $jl1Id = (int) $je1->lines->firstWhere('account_id', $this->acc1120->id)->id;
        $jl2Id = (int) $je2->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);
        $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);

        // RSK-R02: reuse already matched bank_transaction_id
        try {
            $this->itemService->createManualMatch($recon->id, $btx1->id, $jl2Id, $this->reconcilerA, 'Double claim bank transaction #1');
            $this->fail('Expected AlreadyReconciledTransactionException for RSK-R02.');
        } catch (AlreadyReconciledTransactionException) {
            $this->assertTrue(true);
        }

        // RSK-R03: reuse already matched journal_line_id
        $this->expectException(AlreadyReconciledTransactionException::class);
        $this->itemService->createManualMatch($recon->id, $btx2->id, $jl1Id, $this->reconcilerA, 'Double claim journal line #1');
    }

    public function test_rsk_r04_fake_finalization_with_one_cent_unexplained_difference_blocked(): void
    {
        $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '1000000.01', 'REF-CENT');
        $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-10', 'IN', '1000000.00', 'REF-CENT');

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        $this->assertSame('0.01', (string) $recon->unexplained_difference);

        $this->expectException(ReconciliationImbalanceException::class);
        $this->sessionService->submit($recon->id, $this->reconcilerA);
    }

    public function test_rsk_r05_strict_maker_checker_blocks_self_approval_without_super_admin_bypass(): void
    {
        $btx = $this->createBankRow($this->giro308, '2026-03-12', BankTransactionDirection::OUT, '5539.00');
        $je = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-20', 'OUT', '5539.00', null);
        $jlId = (int) $je->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->superAdmin);

        // SuperAdmin proposes L4 manual match & tries to self-approve -> blocked
        $manual = $this->itemService->createManualMatch($recon->id, $btx->id, $jlId, $this->superAdmin, 'SuperAdmin mencoba self-approve manual match');
        try {
            $this->itemService->approveManualMatch($recon->id, $manual->id, $this->superAdmin);
            $this->fail('Expected ReconciliationSelfApprovalException on L4 manual match.');
        } catch (ReconciliationSelfApprovalException) {
            $this->assertTrue(true);
        }
        $this->itemService->approveManualMatch($recon->id, $manual->id, $this->approverA);

        // SuperAdmin submits own session & tries to self-finalize -> blocked
        $this->sessionService->submit($recon->id, $this->superAdmin);
        $this->expectException(ReconciliationSelfApprovalException::class);
        $this->sessionService->approveAndFinalize($recon->id, $this->superAdmin);
    }

    public function test_rsk_r06_and_rsk_r15_completed_reconciliation_and_events_are_strictly_immutable(): void
    {
        $btx = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '400000.00', 'REF-IMM');
        $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-10', 'IN', '400000.00', 'REF-IMM');

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);
        $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);
        $this->sessionService->submit($recon->id, $this->reconcilerA);
        $completed = $this->sessionService->approveAndFinalize($recon->id, $this->approverA);

        // RSK-R06: tamper completed header & item
        try {
            $completed->notes = 'Tampered after close';
            $completed->save();
            $this->fail('Expected ImmutableReconciliationException on header update.');
        } catch (ImmutableReconciliationException) {
            $this->assertTrue(true);
        }

        $item = $completed->items()->firstOrFail();
        try {
            $item->delete();
            $this->fail('Expected ImmutableReconciliationException on item delete.');
        } catch (ImmutableReconciliationException) {
            $this->assertTrue(true);
        }

        // RSK-R15: tamper append-only reconciliation_events
        $event = ReconciliationEvent::withoutGlobalScopes()->where('reconciliation_id', $completed->id)->firstOrFail();
        $this->expectException(ImmutableReconciliationException::class);
        $event->delete();
    }

    public function test_rsk_r07_imbalanced_l3_aggregate_match_blocked(): void
    {
        $btx1 = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '1000000.00');
        $btx2 = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '2000000.00');
        $je = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-10', 'IN', '3050000.00', 'REF-L3-BAD');
        $jlId = (int) $je->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        $this->expectException(AggregateMatchImbalanceException::class);
        $this->itemService->createAggregateMatch($recon->id, [$btx1->id, $btx2->id], [$jlId], $this->reconcilerA, 'L3 tidak imbang');
    }

    public function test_rsk_r08_draft_or_rejected_journal_entries_never_matched(): void
    {
        $btx = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '900000.00', 'REF-DRAFT');
        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-10',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'REF-DRAFT',
            'description' => 'Draft journal not posted',
            'lines' => [
                ['account_id' => $this->acc1120->id, 'debit' => '900000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '900000.00'],
            ],
        ], $this->adminA);
        $draftLineId = (int) $draft->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        $auto = $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);
        $this->assertSame(0, $auto['l1_matched_count']);
        $this->assertSame(0, $auto['l2_suggested_count']);

        $this->expectException(InvalidReconciliationWorkflowException::class);
        $this->itemService->createManualMatch($recon->id, $btx->id, $draftLineId, $this->reconcilerA, 'Mencoba mencocokkan jurnal draft');
    }

    public function test_rsk_r09_cross_bank_account_matching_blocked(): void
    {
        $btx308 = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '500000.00', 'REF-CB');
        $je304 = $this->postBankJournal($this->giro304, $this->acc1130, '2026-03-10', 'IN', '500000.00', 'REF-CB');
        $jl304Id = (int) $je304->lines->firstWhere('account_id', $this->acc1130->id)->id;

        $recon308 = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        $this->expectException(InvalidReconciliationWorkflowException::class);
        $this->itemService->createManualMatch($recon308->id, $btx308->id, $jl304Id, $this->reconcilerA, 'Mencoba mencocokkan Giro 308 dengan GL Giro 304');
    }

    public function test_rsk_r10_duplicate_active_session_blocked_with_idempotency_support(): void
    {
        $first = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA, 'idem-rsk-r10');

        $replay = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA, 'idem-rsk-r10');
        $this->assertSame($first->id, $replay->id);

        $this->expectException(DuplicateBankReconciliationException::class);
        $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA, 'different-key');
    }

    public function test_rsk_r11_adjustment_blocks_prohibited_control_accounts_and_double_posting(): void
    {
        $btxFee = $this->createBankRow($this->giro308, '2026-03-31', BankTransactionDirection::OUT, '5539.00');
        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        $exc = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_FEE_UNRECORDED->value,
            'bank_transaction_id' => $btxFee->id,
            'evidence' => 'Biaya administrasi bank Maret 2026 belum dicatat',
        ], $this->reconcilerA);

        // Prohibited control accounts 1210, 2110, 2200 MUST be blocked
        foreach ([$this->acc1210, $this->acc2110, $this->acc2200] as $prohibited) {
            try {
                $this->exceptionService->postAdjustmentJournal($recon->id, $exc->id, $this->approverA, [
                    'counter_account_id' => $prohibited->id,
                ]);
                $this->fail("Expected InvalidReconciliationWorkflowException for prohibited account {$prohibited->code}");
            } catch (InvalidReconciliationWorkflowException) {
                $this->assertTrue(true);
            }
        }

        // Valid posting succeeds once via JournalPostingService
        $posted = $this->exceptionService->postAdjustmentJournal($recon->id, $exc->id, $this->approverA);
        $this->assertSame(
            JournalEntrySource::TYPE_RECONCILIATION_ADJUSTMENT,
            JournalEntrySource::where('journal_entry_id', $posted->adjustment_journal_entry_id)->value('source_type')
        );

        // Second posting on same item blocked
        $this->expectException(InvalidReconciliationWorkflowException::class);
        $this->exceptionService->postAdjustmentJournal($recon->id, $exc->id, $this->approverA);
    }

    public function test_rsk_r12_and_rsk_r18_period_close_gate_and_closed_period_reopen_blocked(): void
    {
        $btx = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '750000.00');
        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        $periodService = app(FiscalPeriodService::class);
        try {
            $periodService->closePeriod($this->periodMar, $this->adminA);
            $this->fail('Expected BankReconciliationPeriodCloseException.');
        } catch (BankReconciliationPeriodCloseException) {
            $this->assertSame(FiscalPeriod::STATUS_OPEN, $this->periodMar->fresh()->status);
        }

        // Balance and finalize -> close succeeds
        $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-10', 'IN', '750000.00', null);
        $jeLineId = (int) DB::table('journal_lines')->where('account_id', $this->acc1120->id)->orderByDesc('id')->value('id');
        $manual = $this->itemService->createManualMatch($recon->id, $btx->id, $jeLineId, $this->reconcilerA, 'Bukti setoran valid untuk RSK-R12');
        $this->itemService->approveManualMatch($recon->id, $manual->id, $this->approverA);
        $this->sessionService->submit($recon->id, $this->reconcilerA);
        $this->sessionService->approveAndFinalize($recon->id, $this->approverA);

        $closed = $periodService->closePeriod($this->periodMar, $this->adminA);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $closed->status);

        // RSK-R18: reopen on CLOSED period blocked
        $this->expectException(ClosedFiscalPeriodException::class);
        $this->sessionService->reopen($recon->id, $this->approverA, 'Mencoba reopen setelah periode ditutup');
    }

    public function test_rsk_r13_and_rsk_r14_cross_tenant_isolation_and_rbac_fail_closed(): void
    {
        $reconA = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        // RSK-R14: unauthenticated (401) checked before actingAs
        $this->getJson("/api/v1/reconciliations/{$reconA->id}", ['X-Organization-Id' => (string) $this->orgA->id])->assertStatus(401);

        // RSK-R13: cross-tenant access blocked
        try {
            $this->sessionService->create([
                'organization_id' => $this->orgA->id,
                'bank_account_id' => $this->bankB->id,
                'fiscal_period_id' => $this->periodMar->id,
            ], $this->reconcilerA);
            $this->fail('Expected CrossTenantViolationException.');
        } catch (CrossTenantViolationException) {
            $this->assertTrue(true);
        }

        $this->actingAs($this->reconcilerB, 'sanctum')
            ->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson("/api/v1/reconciliations/{$reconA->id}")
            ->assertStatus(403);

        // RSK-R14: read-only / cross-role RBAC fail-closed (403)
        foreach ([$this->viewerA, $this->auditorA, $this->operatorA] as $readOnly) {
            $this->actingAs($readOnly, 'sanctum')
                ->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
                ->postJson("/api/v1/reconciliations/{$reconA->id}/auto-match")
                ->assertStatus(403);
        }

        $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->postJson("/api/v1/reconciliations/{$reconA->id}/approve")
            ->assertStatus(403);
    }

    public function test_rsk_r16_zero_float_casts_in_reconciliation_domain_and_bcmath_running_balance(): void
    {
        // Static audit: 0 (float) / (double) / floatval casts in app/Domain/Reconciliation/
        $domainPath = app_path('Domain/Reconciliation');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($domainPath));
        $violations = [];
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $content = file_get_contents($file->getPathname());
                if (preg_match('/\(\s*float\s*\)|\(\s*double\s*\)|\bfloatval\s*\(/i', (string) $content)) {
                    $violations[] = $file->getPathname();
                }
            }
        }
        $this->assertSame([], $violations, 'Zero float casts allowed in Domain/Reconciliation.');

        // RunningBalanceValidator detects 0.02 gap accurately using BCMath
        $validator = app(RunningBalanceValidator::class);
        $rows = [
            ['row_index' => 1, 'date' => '2026-03-01', 'direction' => 'IN', 'amount' => '100.00', 'balance_after' => '100.00'],
            ['row_index' => 2, 'date' => '2026-03-02', 'direction' => 'IN', 'amount' => '50.00', 'balance_after' => '150.02'],
        ];
        $errors = $validator->validate($rows);
        $this->assertCount(1, $errors);
        $this->assertSame('150.02', $errors[0]['reported_balance']);
    }

    public function test_rsk_r17_l4_manual_and_exceptions_require_evidence_and_approval_before_net_impact(): void
    {
        $btx = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::OUT, '250000.00');
        $je = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-20', 'OUT', '250000.00', null);
        $jlId = (int) $je->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        try {
            $this->itemService->createManualMatch($recon->id, $btx->id, $jlId, $this->reconcilerA, 'pendek');
            $this->fail('Expected InvalidReconciliationWorkflowException for short L4 evidence.');
        } catch (InvalidReconciliationWorkflowException) {
            $this->assertTrue(true);
        }

        $exc = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::OUTSTANDING_CHECK->value,
            'journal_line_id' => $jlId,
            'evidence' => 'Cek #CHK-991 belum dicairkan penerima akhir bulan',
        ], $this->reconcilerA);

        // Pending exception must NOT modify reconciling_items_net yet
        $this->assertSame('0.00', (string) $recon->fresh()->reconciling_items_net);
        $this->assertSame(ReconciliationMatchStatus::PENDING_APPROVAL->value, $exc->match_status);
    }

    public function test_rsk_r19_and_rsk_r20_classified_status_hydration_zero_guessing_and_no_rincian_makmur(): void
    {
        // RSK-R19: classified bank_transactions hydrate safely alongside independent reconciliation_status
        $btx = $this->createBankRow($this->giro308, '2026-03-15', BankTransactionDirection::IN, '1000000.00', 'REF-AMBIG');
        DB::table('bank_transactions')->where('id', $btx->id)->update(['status' => 'classified']);
        $hydrated = BankTransaction::withoutGlobalScopes()->findOrFail($btx->id);
        $this->assertSame(BankTransactionStatus::CLASSIFIED, $hydrated->status);
        $this->assertSame(BankReconciliationStatus::UNRECONCILED, $hydrated->reconciliation_status);

        // RSK-R20A: Two identical journals on same date/amount/ref -> L1 MUST NOT guess silently!
        $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-15', 'IN', '1000000.00', 'REF-AMBIG');
        $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-15', 'IN', '1000000.00', 'REF-AMBIG');

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);
        $auto = $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);
        $this->assertSame(0, $auto['l1_matched_count'], 'Ambiguous candidates MUST NEVER auto-match silently.');
        $this->assertSame(MatchLevel::L2->value, $recon->items()->first()?->match_level);

        // RSK-R20B: Zero RINCIAN MAKMUR contamination in app/Domain/Reconciliation
        $domainPath = app_path('Domain/Reconciliation');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($domainPath));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $content = (string) file_get_contents($file->getPathname());
                $this->assertStringNotContainsStringIgnoringCase('RINCIAN MAKMUR', $content);
            }
        }
    }

    private function account(int $orgId, string $code): Account
    {
        return Account::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('code', $code)
            ->firstOrFail();
    }

    private function createBankRow(
        BankAccount $bank,
        string $date,
        BankTransactionDirection $dir,
        string $amount,
        ?string $ref = null
    ): BankTransaction {
        $import = BankImport::create([
            'organization_id' => $bank->organization_id,
            'bank_account_id' => $bank->id,
            'filename' => 'adv10-'.uniqid().'.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('adv10-file-', true)),
            'status' => 'done',
            'imported_by' => $this->adminA->id,
        ]);

        return BankTransaction::create([
            'organization_id' => $bank->organization_id,
            'bank_account_id' => $bank->id,
            'bank_import_id' => $import->id,
            'transaction_date' => $date,
            'value_date' => $date,
            'direction' => $dir,
            'amount' => $amount,
            'description' => "ADV10 {$dir->value} {$amount}",
            'reference_number' => $ref,
            'fingerprint' => hash('sha256', uniqid('adv10-btx-', true)),
        ]);
    }

    private function postBankJournal(
        BankAccount $bank,
        Account $coa,
        string $date,
        string $direction,
        string $amount,
        ?string $ref
    ): JournalEntry {
        $lines = $direction === 'IN'
            ? [
                ['account_id' => $coa->id, 'debit' => $amount, 'credit' => '0.00', 'bank_account_id' => $bank->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => $amount],
            ]
            : [
                ['account_id' => $this->acc5100->id, 'debit' => $amount, 'credit' => '0.00'],
                ['account_id' => $coa->id, 'debit' => '0.00', 'credit' => $amount, 'bank_account_id' => $bank->id],
            ];

        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $bank->organization_id,
            'entry_date' => $date,
            'entry_type' => $direction === 'IN' ? JournalEntry::TYPE_RECEIPT : JournalEntry::TYPE_PAYMENT,
            'reference' => $ref,
            'description' => "ADV10 JE {$direction} {$amount}",
            'lines' => $lines,
        ], $this->adminA);

        return $this->journalPostingService->post($draft, $this->approverA);
    }

    private function createUser(string $email, string $roleName, int $orgId): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password123'),
            'organization_id' => $orgId,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
