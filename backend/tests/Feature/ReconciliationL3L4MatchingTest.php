<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\MatchLevel;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Exceptions\AggregateMatchImbalanceException;
use App\Domain\Reconciliation\Exceptions\AlreadyReconciledTransactionException;
use App\Domain\Reconciliation\Exceptions\InvalidReconciliationWorkflowException;
use App\Domain\Reconciliation\Exceptions\ReconciliationSelfApprovalException;
use App\Domain\Reconciliation\Models\ReconciliationMatchGroup;
use App\Domain\Reconciliation\Services\ReconciliationItemService;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconciliationL3L4MatchingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $adminA;

    private User $reconcilerA;

    private User $approverA;

    private User $superAdmin;

    private Account $acc1120;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private FiscalPeriod $periodMar;

    private Counterparty $miDarwata;

    private ReconciliationSessionService $sessionService;

    private ReconciliationMatchingEngine $matchingEngine;

    private ReconciliationItemService $itemService;

    private JournalPostingService $journalPostingService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->adminA = $this->createUser('admin-p104@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->reconcilerA = $this->createUser('reconciler-p104@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p104@test.org', Role::APPROVER, $this->orgA->id);
        $this->superAdmin = $this->createUser('super-p104@test.org', Role::SUPER_ADMIN, $this->orgA->id);

        $this->acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->acc4100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->acc5100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '5100')->firstOrFail();

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();
        $this->miDarwata = Counterparty::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', 'MI-DARWATA-01')->firstOrFail();

        $this->sessionService = app(ReconciliationSessionService::class);
        $this->matchingEngine = app(ReconciliationMatchingEngine::class);
        $this->itemService = app(ReconciliationItemService::class);
        $this->journalPostingService = app(JournalPostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_l3_candidate_detector_discovers_n_to_1_and_1_to_n_and_blocks_ambiguous_zero_guessing(): void
    {
        // N:1 Scenario (2 deposits: 1.5M + 2.5M -> 1 collective GL DEBIT 4.0M)
        $btxIn1 = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '1500000.00', 'SETORAN BATCH 1', null, $this->miDarwata->id);
        $btxIn2 = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '2500000.00', 'SETORAN BATCH 2', null, $this->miDarwata->id);
        $this->postBankJournal('2026-03-11', true, '4000000.00', $this->giro308->id, null, $this->miDarwata->id, 'Penerimaan Kolektif Batch');

        // 1:N Scenario (1 OUT withdrawal 10.0M -> 2 GL CREDIT entries 6.0M + 4.0M)
        $btxOut = $this->createBankRow($this->giro308, '2026-03-15', BankTransactionDirection::OUT, '10000000.00', 'TRF SPLIT OPERASIONAL');
        $this->postBankJournal('2026-03-15', false, '6000000.00', $this->giro308->id, null, null, 'Beban Honor Split A');
        $this->postBankJournal('2026-03-16', false, '4000000.00', $this->giro308->id, null, null, 'Beban Honor Split B');

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
            'statement_opening_balance' => '0.00',
        ], $this->reconcilerA);

        $run = $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);

        $this->assertSame(0, $run['l1_matched_count']);
        $this->assertSame(0, $run['l2_suggested_count']);
        $this->assertSame(2, $run['l3_suggested_groups_count']);
        // Must NOT auto-match L3 silently
        $this->assertSame('0.00', $run['matched_bank_total']);

        $groups = ReconciliationMatchGroup::withoutGlobalScopes()
            ->where('reconciliation_id', $recon->id)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $groups);

        $nTo1 = $groups->firstWhere('group_type', ReconciliationMatchGroup::TYPE_MANY_BANK_TO_ONE_LEDGER);
        $oneToN = $groups->firstWhere('group_type', ReconciliationMatchGroup::TYPE_ONE_BANK_TO_MANY_LEDGER);
        $this->assertNotNull($nTo1);
        $this->assertNotNull($oneToN);
        $this->assertSame(ReconciliationMatchGroup::STATUS_SUGGESTED, $nTo1->status);
        $this->assertSame('4000000.00', (string) $nTo1->bank_total);
        $this->assertSame('10000000.00', (string) $oneToN->ledger_total);

        // Confirm both suggested L3 groups
        $confirmedNTo1 = $this->itemService->confirmAggregateGroup($recon->id, $nTo1->id, $this->reconcilerA);
        $this->assertSame(ReconciliationMatchGroup::STATUS_MATCHED, $confirmedNTo1->status);
        $this->assertCount(2, $confirmedNTo1->items);

        $confirmedOneToN = $this->itemService->confirmAggregateGroup($recon->id, $oneToN->id, $this->reconcilerA);
        $this->assertSame(ReconciliationMatchGroup::STATUS_MATCHED, $confirmedOneToN->status);
        $this->assertCount(2, $confirmedOneToN->items);

        $btxIn1->refresh();
        $btxIn2->refresh();
        $btxOut->refresh();
        $this->assertSame(BankReconciliationStatus::MATCHED, $btxIn1->reconciliation_status);
        $this->assertSame(BankReconciliationStatus::MATCHED, $btxIn2->reconciliation_status);
        $this->assertSame(BankReconciliationStatus::MATCHED, $btxOut->reconciliation_status);

        $refreshed = $recon->fresh();
        // Verify ReconciliationLedgerResolver deduplicated shared journal_line & bank_tx IDs accurately!
        $this->assertSame('14000000.00', (string) $refreshed->matched_bank_total);
        $this->assertSame('14000000.00', (string) $refreshed->matched_ledger_total);
        $this->assertSame('0.00', (string) $refreshed->unexplained_difference);

        // Now add ambiguous identical deposits (3x 1,000,000 vs 1x 2,000,000 GL) on fresh bank rows
        $this->createBankRow($this->giro308, '2026-03-20', BankTransactionDirection::IN, '1000000.00', 'IDENTIK 1');
        $this->createBankRow($this->giro308, '2026-03-20', BankTransactionDirection::IN, '1000000.00', 'IDENTIK 2');
        $this->createBankRow($this->giro308, '2026-03-20', BankTransactionDirection::IN, '1000000.00', 'IDENTIK 3');
        $this->postBankJournal('2026-03-20', true, '2000000.00', $this->giro308->id, null, null, 'Target Ambigu 2M');

        $runAmbig = $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);
        // Zero-guessing blocks suggesting arbitrary 2 out of 3 identical deposits
        $this->assertSame(0, $runAmbig['l3_suggested_groups_count']);
    }

    public function test_l3_create_aggregate_match_enforces_exact_bcmath_equality_direction_anti_double_match_and_unmatch_group(): void
    {
        $b1 = $this->createBankRow($this->giro308, '2026-03-05', BankTransactionDirection::IN, '1500000.00', 'DEPOSIT A');
        $b2 = $this->createBankRow($this->giro308, '2026-03-05', BankTransactionDirection::IN, '2500000.00', 'DEPOSIT B');
        $bOut = $this->createBankRow($this->giro308, '2026-03-05', BankTransactionDirection::OUT, '500000.00', 'TARIK TUNAI');

        $jeImbalanced = $this->postBankJournal('2026-03-05', true, '4000000.01', $this->giro308->id, null, null, 'Selisih 1 Sen');
        $jlImbalanced = $jeImbalanced->lines()->where('account_id', $this->acc1120->id)->firstOrFail();

        $jeExact = $this->postBankJournal('2026-03-05', true, '4000000.00', $this->giro308->id, null, null, 'Kolektif Pas 4M');
        $jlExact = $jeExact->lines()->where('account_id', $this->acc1120->id)->firstOrFail();

        $jeCredit = $this->postBankJournal('2026-03-05', false, '4000000.00', $this->giro308->id, null, null, 'Credit Salah Arah');
        $jlCredit = $jeCredit->lines()->where('account_id', $this->acc1120->id)->firstOrFail();

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
        ], $this->reconcilerA);

        // 1. 1-cent imbalance -> AggregateMatchImbalanceException
        try {
            $this->itemService->createAggregateMatch($recon->id, [$b1->id, $b2->id], [$jlImbalanced->id], $this->reconcilerA);
            $this->fail('Expected AggregateMatchImbalanceException for 0.01 difference.');
        } catch (AggregateMatchImbalanceException $e) {
            $this->assertSame('4000000.00', $e->bankTotal);
            $this->assertSame('4000000.01', $e->ledgerTotal);
        }

        // 2. Mixing IN and OUT bank rows blocked
        try {
            $this->itemService->createAggregateMatch($recon->id, [$b1->id, $bOut->id], [$jlExact->id], $this->reconcilerA);
            $this->fail('Expected mixed IN/OUT rejection.');
        } catch (InvalidReconciliationWorkflowException $e) {
            $this->assertStringContainsString('IN dan OUT', $e->getMessage());
        }

        // 3. Rule R01/R02 opposite direction check blocked
        try {
            $this->itemService->createAggregateMatch($recon->id, [$b1->id, $b2->id], [$jlCredit->id], $this->reconcilerA);
            $this->fail('Expected Rule R01 violation.');
        } catch (InvalidReconciliationWorkflowException $e) {
            $this->assertStringContainsString('Rule R01', $e->getMessage());
        }

        // 4. Valid N:1 Aggregate Match succeeds
        $group = $this->itemService->createAggregateMatch($recon->id, [$b1->id, $b2->id], [$jlExact->id], $this->reconcilerA, 'Rekap setoran loket pagi & siang');
        $this->assertSame(ReconciliationMatchGroup::TYPE_MANY_BANK_TO_ONE_LEDGER, $group->group_type);
        $this->assertSame('4000000.00', (string) $group->bank_total);

        // 5. Anti-double-matching: cannot reuse b1 OR jlExact in another match!
        $b3 = $this->createBankRow($this->giro308, '2026-03-06', BankTransactionDirection::IN, '1500000.00', 'DEPOSIT EXTRA');
        try {
            $this->itemService->createAggregateMatch($recon->id, [$b1->id, $b3->id], [$jlImbalanced->id], $this->reconcilerA);
            $this->fail('Expected AlreadyReconciledTransactionException for claimed bank_transaction.');
        } catch (AlreadyReconciledTransactionException $e) {
            $this->assertSame('bank_transaction', $e->sourceType);
            $this->assertSame($b1->id, $e->sourceId);
        }

        try {
            $this->itemService->createAggregateMatch($recon->id, [$b3->id, $bOut->id === $bOut->id ? $this->createBankRow($this->giro308, '2026-03-06', BankTransactionDirection::IN, '2500000.00', 'DEPOSIT C')->id : 0], [$jlExact->id], $this->reconcilerA);
            $this->fail('Expected AlreadyReconciledTransactionException for claimed journal_line.');
        } catch (AlreadyReconciledTransactionException $e) {
            $this->assertSame('journal_line', $e->sourceType);
            $this->assertSame($jlExact->id, $e->sourceId);
        }

        // 6. Unmatch group releases all sibling items and BankTransactions
        $unmatchedGroup = $this->itemService->unmatchGroup($recon->id, $group->id, $this->reconcilerA, 'Koreksi kelompok setoran');
        $this->assertSame(ReconciliationMatchGroup::STATUS_UNMATCHED, $unmatchedGroup->status);
        $this->assertTrue($unmatchedGroup->items->every(fn ($i) => $i->match_status === ReconciliationMatchStatus::UNMATCHED->value));

        $b1->refresh();
        $b2->refresh();
        $this->assertSame(BankReconciliationStatus::UNRECONCILED, $b1->reconciliation_status);
        $this->assertSame(BankReconciliationStatus::UNRECONCILED, $b2->reconciliation_status);

        // 7. Re-create as Many-to-Many (2 bank rows 1.5M + 2.5M === 2 journal lines 1.0M + 3.0M)
        $jeSplit1 = $this->postBankJournal('2026-03-07', true, '1000000.00', $this->giro308->id, null, null, 'M:N Part 1');
        $jeSplit2 = $this->postBankJournal('2026-03-07', true, '3000000.00', $this->giro308->id, null, null, 'M:N Part 2');
        $jlS1 = $jeSplit1->lines()->where('account_id', $this->acc1120->id)->firstOrFail();
        $jlS2 = $jeSplit2->lines()->where('account_id', $this->acc1120->id)->firstOrFail();

        $mnGroup = $this->itemService->createAggregateMatch($recon->id, [$b1->id, $b2->id], [$jlS1->id, $jlS2->id], $this->reconcilerA, 'Setoran batch vs split piutang');
        $this->assertSame(ReconciliationMatchGroup::TYPE_MANY_TO_MANY, $mnGroup->group_type);
        $this->assertCount(4, $mnGroup->items);
        $this->assertSame('4000000.00', (string) $recon->fresh()->matched_bank_total);
        $this->assertSame('4000000.00', (string) $recon->fresh()->matched_ledger_total);
    }

    public function test_l4_manual_force_match_requires_evidence_and_strict_maker_checker_without_superadmin_bypass(): void
    {
        $btx = $this->createBankRow($this->giro308, '2026-03-22', BankTransactionDirection::OUT, '775000.00', 'BIAYA MANUAL TANPA REF');
        $jeDebitWrong = $this->postBankJournal('2026-03-22', true, '775000.00', $this->giro308->id, null, null, 'Arah Salah IN');
        $jlWrong = $jeDebitWrong->lines()->where('account_id', $this->acc1120->id)->firstOrFail();

        $jeValid = $this->postBankJournal('2026-03-14', false, '775000.00', $this->giro308->id, null, null, 'Pembayaran Lintas Minggu');
        $jlValid = $jeValid->lines()->where('account_id', $this->acc1120->id)->firstOrFail();

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
        ], $this->reconcilerA);

        // 1. Evidence < 10 chars rejected (RSK-R17)
        try {
            $this->itemService->createManualMatch($recon->id, $btx->id, $jlValid->id, $this->reconcilerA, 'terlalu');
            $this->fail('Expected InvalidReconciliationWorkflowException for short evidence.');
        } catch (InvalidReconciliationWorkflowException $e) {
            $this->assertStringContainsString('minimal 10 karakter', $e->getMessage());
        }

        // 2. Rule R02 wrong direction rejected
        try {
            $this->itemService->createManualMatch($recon->id, $btx->id, $jlWrong->id, $this->reconcilerA, 'Bukti kuitansi sah nomor KWT-2026-009');
            $this->fail('Expected Rule R02 rejection.');
        } catch (InvalidReconciliationWorkflowException $e) {
            $this->assertStringContainsString('Rule R02', $e->getMessage());
        }

        // 3. SuperAdmin creates L4 proposal -> enters PENDING_APPROVAL (not matched yet!)
        $proposal = $this->itemService->createManualMatch(
            $recon->id,
            $btx->id,
            $jlValid->id,
            $this->superAdmin,
            'Kuitansi transfer manual nomor KWT-2026-009 tertanggal 14 Maret'
        );

        $this->assertSame(MatchLevel::L4->value, $proposal->match_level);
        $this->assertSame(ReconciliationMatchStatus::PENDING_APPROVAL->value, $proposal->match_status);
        $this->assertSame('0.00', (string) $recon->fresh()->matched_bank_total);
        $this->assertSame(BankReconciliationStatus::UNRECONCILED, $btx->fresh()->reconciliation_status);

        // 4. Even SuperAdmin CANNOT self-approve own L4 proposal (DEC-002)
        try {
            $this->itemService->approveManualMatch($recon->id, $proposal->id, $this->superAdmin);
            $this->fail('Expected ReconciliationSelfApprovalException even for SuperAdmin.');
        } catch (ReconciliationSelfApprovalException $e) {
            $this->assertSame($this->superAdmin->id, $e->actorId);
        }

        // 5. Distinct Checker rejects first -> cleanly marked REJECTED, row stays unlocked
        $rejected = $this->itemService->rejectManualMatch($recon->id, $proposal->id, $this->approverA, 'Scan bukti kuitansi buram, mohon unggah ulang');
        $this->assertSame(ReconciliationMatchStatus::REJECTED->value, $rejected->match_status);
        $this->assertSame(BankReconciliationStatus::UNRECONCILED, $btx->fresh()->reconciliation_status);

        // 6. Reconciler re-proposes & Approver approves -> MATCHED
        $proposal2 = $this->itemService->createManualMatch(
            $recon->id,
            $btx->id,
            $jlValid->id,
            $this->reconcilerA,
            'Lampiran rekening koran + berita acara transfer #BA-009 terverifikasi'
        );
        $approved = $this->itemService->approveManualMatch($recon->id, $proposal2->id, $this->approverA);

        $this->assertSame(ReconciliationMatchStatus::MATCHED->value, $approved->match_status);
        $this->assertSame($this->approverA->id, (int) $approved->approved_by);
        $this->assertSame(BankReconciliationStatus::MATCHED, $btx->fresh()->reconciliation_status);
        $this->assertSame('775000.00', (string) $recon->fresh()->matched_bank_total);
        $this->assertSame('775000.00', (string) $recon->fresh()->matched_ledger_total);
    }

    private function createBankRow(
        BankAccount $bank,
        string $date,
        BankTransactionDirection $dir,
        string $amount,
        string $desc,
        ?string $ref = null,
        ?int $counterpartyId = null
    ): BankTransaction {
        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $bank->id,
            'filename' => 'p104-'.uniqid().'.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('p104-file-', true)),
            'status' => 'done',
            'imported_by' => $this->adminA->id,
        ]);

        return BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $bank->id,
            'bank_import_id' => $import->id,
            'transaction_date' => $date,
            'value_date' => $date,
            'direction' => $dir,
            'amount' => $amount,
            'description' => $desc,
            'reference_number' => $ref,
            'counterparty_id' => $counterpartyId,
            'fingerprint' => hash('sha256', uniqid('p104-btx-', true)),
        ]);
    }

    private function postBankJournal(
        string $date,
        bool $isDebitBank,
        string $amount,
        int $bankAccountId,
        ?string $ref,
        ?int $counterpartyId,
        string $desc
    ) {
        $lines = $isDebitBank
            ? [
                ['account_id' => $this->acc1120->id, 'debit' => $amount, 'credit' => '0.00', 'bank_account_id' => $bankAccountId, 'counterparty_id' => $counterpartyId],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => $amount, 'counterparty_id' => $counterpartyId],
            ]
            : [
                ['account_id' => $this->acc5100->id, 'debit' => $amount, 'credit' => '0.00', 'counterparty_id' => $counterpartyId],
                ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => $amount, 'bank_account_id' => $bankAccountId, 'counterparty_id' => $counterpartyId],
            ];

        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => $date,
            'entry_type' => $isDebitBank ? 'receipt' : 'payment',
            'reference' => $ref,
            'description' => $desc,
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
