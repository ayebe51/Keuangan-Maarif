<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\MatchLevel;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationItem;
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

class ReconciliationL1L2MatchingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $adminA;

    private User $reconcilerA;

    private User $approverA;

    private Account $acc1120;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private Counterparty $miDarwata;

    private Counterparty $fk2mi;

    private FiscalPeriod $periodMar;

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
        $this->adminA = $this->createUser('admin-p103@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->reconcilerA = $this->createUser('reconciler-p103@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p103@test.org', Role::APPROVER, $this->orgA->id);

        $this->acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->acc4100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->acc5100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '5100')->firstOrFail();

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

        $this->miDarwata = Counterparty::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', 'MI-DARWATA-01')->firstOrFail();
        $this->fk2mi = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'FK2MI-P103',
            'role' => Counterparty::ROLE_PAYEE,
            'name' => 'FK2MI P10.3',
            'is_active' => true,
        ]);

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

    public function test_l1_exact_auto_match_via_bt_lineage_and_reference_plus_zero_guessing_when_ambiguous(): void
    {
        // 1A: Bank IN Rp 852.000 (MI Darwata) linked to posted BT & JournalEntry
        $btx1 = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '852000.00', 'TRF MI DARWATA', null, $this->miDarwata->id);
        $je1 = $this->postBankJournal('2026-03-10', true, '852000.00', $this->giro308->id, null, $this->miDarwata->id, 'MI Darwata Infaq');
        $bt1 = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'transaction_number' => 'BT-P103-01',
            'bank_transaction_id' => $btx1->id,
            'fiscal_period_id' => $this->periodMar->id,
            'transaction_date' => '2026-03-10',
            'value_date' => '2026-03-10',
            'transaction_type' => 'DIRECT_INCOME',
            'direction' => 'IN',
            'amount' => '852000.00',
            'counterparty_id' => $this->miDarwata->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'description' => 'MI Darwata Direct',
            'status' => 'posted',
            'posted_journal_entry_id' => $je1->id,
        ]);
        $btx1->business_transaction_id = $bt1->id;
        $btx1->save();

        // 1B: Bank OUT Rp 5.539 (Adm Cek) matched uniquely by reference + date + amount
        $btx2 = $this->createBankRow($this->giro308, '2026-03-11', BankTransactionDirection::OUT, '5539.00', 'BIAYA ADM BUKU CEK', 'REF-ADM-308');
        $je2 = $this->postBankJournal('2026-03-11', false, '5539.00', $this->giro308->id, 'REF-ADM-308', null, 'Adm Buku Cek');

        // 1C (Zero-Guessing RSK-R20): Same ref + date + amount appearing TWICE on GL -> L1 MUST NOT auto-match (downcasts to L2 suggested)!
        $btxAmbig = $this->createBankRow($this->giro308, '2026-03-12', BankTransactionDirection::OUT, '2500.00', 'ADM SAMA', 'REF-DUP');
        $this->postBankJournal('2026-03-12', false, '2500.00', $this->giro308->id, 'REF-DUP', null, 'Adm Dup 1');
        $this->postBankJournal('2026-03-12', false, '2500.00', $this->giro308->id, 'REF-DUP', null, 'Adm Dup 2');

        $recon = $this->sessionService->create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        $run = $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);

        $this->assertSame(Reconciliation::STATUS_IN_PROGRESS, $run['status']);
        $this->assertSame(2, $run['l1_matched_count']);
        $this->assertSame(1, $run['l2_suggested_count']);

        $btx1->refresh();
        $btx2->refresh();
        $btxAmbig->refresh();
        $this->assertSame(BankReconciliationStatus::MATCHED, $btx1->reconciliation_status);
        $this->assertSame(BankReconciliationStatus::MATCHED, $btx2->reconciliation_status);
        $this->assertSame(BankReconciliationStatus::SUGGESTED, $btxAmbig->reconciliation_status);

        // Matched bank total = 852,000 + 5,539 = 857,539.00
        $this->assertSame('857539.00', $run['matched_bank_total']);
        $this->assertSame('857539.00', $run['matched_ledger_total']);

        // Re-running runAutoMatch is idempotent: preserves L1 matched (0 new L1) and regenerates L2 suggestion cleanly
        $rerun = $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);
        $this->assertSame(0, $rerun['l1_matched_count']);
        $this->assertSame(1, $rerun['l2_suggested_count']);
        $this->assertSame('857539.00', $rerun['matched_bank_total']);
    }

    public function test_l2_strong_date_window_suggestion_confirm_and_unmatch_cycle(): void
    {
        // Bank statement dated 2026-03-15, Journal posted 2026-03-13 (2 days apart <= 3-day window), same counterparty fk2mi
        $btx = $this->createBankRow($this->giro308, '2026-03-15', BankTransactionDirection::OUT, '6069000.00', 'PENYALURAN FK2MI', null, $this->fk2mi->id);
        $je = $this->postBankJournal('2026-03-13', false, '6069000.00', $this->giro308->id, 'BKK-012', $this->fk2mi->id, 'Penyaluran FK2MI');

        $recon = $this->sessionService->create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'statement_opening_balance' => '10000000.00',
        ], $this->reconcilerA);

        $run = $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA, l2WindowDays: 3);
        $this->assertSame(0, $run['l1_matched_count']);
        $this->assertSame(1, $run['l2_suggested_count']);
        $this->assertSame('0.00', $run['matched_bank_total']);

        $suggested = ReconciliationItem::withoutGlobalScopes()
            ->where('reconciliation_id', $recon->id)
            ->firstOrFail();

        $this->assertSame(MatchLevel::L2->value, $suggested->match_level);
        $this->assertSame(ReconciliationMatchStatus::SUGGESTED->value, $suggested->match_status);
        $this->assertSame('0.9000', (string) $suggested->confidence_score);

        // Confirm suggestion -> becomes MATCHED & updates session matched_bank_total
        $confirmed = $this->itemService->confirmSuggestion($recon->id, $suggested->id, $this->reconcilerA);
        $this->assertSame(ReconciliationMatchStatus::MATCHED->value, $confirmed->match_status);

        $btx->refresh();
        $this->assertSame(BankReconciliationStatus::MATCHED, $btx->reconciliation_status);

        $recon->refresh();
        $this->assertSame('6069000.00', (string) $recon->matched_bank_total);
        $this->assertSame('6069000.00', (string) $recon->matched_ledger_total);

        // Unmatch -> releases BankTransaction back to UNRECONCILED and resets matched_bank_total
        $unmatched = $this->itemService->unmatch($recon->id, $confirmed->id, $this->reconcilerA, 'Salah pasangan L2');
        $this->assertSame(ReconciliationMatchStatus::UNMATCHED->value, $unmatched->match_status);

        $btx->refresh();
        $this->assertSame(BankReconciliationStatus::UNRECONCILED, $btx->reconciliation_status);
        $this->assertNull($btx->reconciliation_id);

        $recon->refresh();
        $this->assertSame('0.00', (string) $recon->matched_bank_total);

        // Re-running auto-match finds it cleanly again!
        $rerun = $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA, 3);
        $this->assertSame(1, $rerun['l2_suggested_count']);
    }

    public function test_guards_exclude_draft_journals_opposite_direction_and_cross_bank_lines(): void
    {
        // 1. Bank IN Rp 1.000.000 with REF-G1
        $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '1000000.00', 'Setoran IN', 'REF-G1');

        // Matching amount & date, EXCEPT:
        // a) Draft journal (RSK-R08)
        $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-10',
            'entry_type' => 'receipt',
            'reference' => 'REF-G1',
            'description' => 'Draft should be ignored',
            'lines' => [
                ['account_id' => $this->acc1120->id, 'debit' => '1000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '1000000.00'],
            ],
        ], $this->adminA);

        // b) Posted journal on WRONG direction (CREDIT 1120 instead of DEBIT — RSK-R01)
        $this->postBankJournal('2026-03-10', false, '1000000.00', $this->giro308->id, 'REF-G1', null, 'Wrong Direction Credit');

        // c) Posted journal belonging to DIFFERENT bank_account_id (giro304 — RSK-R09)
        $this->postBankJournal('2026-03-10', true, '1000000.00', $this->giro304->id, 'REF-G1', null, 'Wrong Bank Account');

        $recon = $this->sessionService->create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);

        $run = $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);

        $this->assertSame(0, $run['l1_matched_count']);
        $this->assertSame(0, $run['l2_suggested_count']);
        $this->assertSame(0, ReconciliationItem::withoutGlobalScopes()->where('reconciliation_id', $recon->id)->count());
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
            'filename' => 'p103-'.uniqid().'.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('p103-file-', true)),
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
            'fingerprint' => hash('sha256', uniqid('p103-btx-', true)),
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
