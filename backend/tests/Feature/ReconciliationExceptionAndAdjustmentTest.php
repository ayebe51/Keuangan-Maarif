<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\ReconciliationItemType;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Exceptions\InvalidReconciliationWorkflowException;
use App\Domain\Reconciliation\Exceptions\ReconciliationSelfApprovalException;
use App\Domain\Reconciliation\Services\ReconciliationExceptionService;
use App\Domain\Reconciliation\Services\ReconciliationItemService;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconciliationExceptionAndAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $adminA;

    private User $reconcilerA;

    private User $approverA;

    private User $superAdmin;

    private Account $acc1120;

    private Account $acc1210;

    private Account $acc2110;

    private Account $acc2200;

    private Account $acc4100;

    private Account $acc4200;

    private Account $acc5100;

    private Account $acc5200;

    private BankAccount $giro308;

    private FiscalPeriod $periodMar;

    private ReconciliationSessionService $sessionService;

    private ReconciliationExceptionService $exceptionService;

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
        $this->adminA = $this->createUser('admin-p105@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->reconcilerA = $this->createUser('reconciler-p105@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p105@test.org', Role::APPROVER, $this->orgA->id);
        $this->superAdmin = $this->createUser('super-p105@test.org', Role::SUPER_ADMIN, $this->orgA->id);

        $this->acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->acc1210 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2110')->firstOrFail();
        $this->acc2200 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();
        $this->acc4100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->acc4200 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4200')->firstOrFail();
        $this->acc5100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '5100')->firstOrFail();
        $this->acc5200 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '5200')->firstOrFail();

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

        $this->sessionService = app(ReconciliationSessionService::class);
        $this->exceptionService = app(ReconciliationExceptionService::class);
        $this->itemService = app(ReconciliationItemService::class);
        $this->journalPostingService = app(JournalPostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_timing_differences_deposit_in_transit_and_outstanding_check_balance_two_way_proof(): void
    {
        // GL records month-end receipt (+3M) & disbursement (-1.25M) not yet cleared at bank -> Ledger Ending = 1,750,000.00
        $jeDit = $this->postBankJournal('2026-03-31', true, '3000000.00', 'Setoran Akhir Bulan Belum Kliring');
        $jlDit = $jeDit->lines()->where('account_id', $this->acc1120->id)->firstOrFail();

        $jeOc = $this->postBankJournal('2026-03-31', false, '1250000.00', 'Cek Beredar Belum Dicairkan');
        $jlOc = $jeOc->lines()->where('account_id', $this->acc1120->id)->firstOrFail();

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
            'statement_opening_balance' => '0.00',
        ], $this->reconcilerA);

        // Before exceptions: Statement = 0.00, Ledger = 1,750,000.00 -> unexplained = -1,750,000.00
        $this->assertSame('-1750000.00', (string) $recon->unexplained_difference);

        // Short evidence blocked (RSK-R17)
        try {
            $this->exceptionService->addException($recon->id, [
                'item_type' => ReconciliationItemType::DEPOSIT_IN_TRANSIT->value,
                'journal_line_id' => $jlDit->id,
                'evidence' => 'pendek',
            ], $this->reconcilerA);
            $this->fail('Expected short evidence validation rejection.');
        } catch (InvalidReconciliationWorkflowException $e) {
            $this->assertStringContainsString('minimal 10 karakter', $e->getMessage());
        }

        // Propose Deposit in Transit (+3M bank side) & Outstanding Check (-1.25M bank side)
        $dit = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::DEPOSIT_IN_TRANSIT->value,
            'journal_line_id' => $jlDit->id,
            'evidence' => 'Slip setoran kliring sore 31 Maret 2026 #SLIP-0331 masih dalam perjalanan',
            'document_reference' => 'SLIP-0331',
        ], $this->superAdmin);

        $oc = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::OUTSTANDING_CHECK->value,
            'journal_line_id' => $jlOc->id,
            'evidence' => 'Cek nomor CHK-2026-018 diserahkan ke vendor 31 Maret belum dikliring',
        ], $this->reconcilerA);

        $this->assertSame('bank', $dit->reconciliation_side);
        $this->assertSame('3000000.00', (string) $dit->signed_adjustment_amount);
        $this->assertSame('bank', $oc->reconciliation_side);
        $this->assertSame('-1250000.00', (string) $oc->signed_adjustment_amount);
        $this->assertSame(ReconciliationMatchStatus::PENDING_APPROVAL->value, $dit->match_status);

        // Unapproved exceptions MUST NOT adjust unexplained_difference yet (RSK-R17)
        $this->assertSame('-1750000.00', (string) $recon->fresh()->unexplained_difference);

        // SuperAdmin CANNOT self-approve own exception proposal (DEC-002)
        try {
            $this->exceptionService->approveException($recon->id, $dit->id, $this->superAdmin);
            $this->fail('Expected ReconciliationSelfApprovalException even for SuperAdmin.');
        } catch (ReconciliationSelfApprovalException $e) {
            $this->assertSame($this->superAdmin->id, $e->actorId);
        }

        // Checker approves both -> Two-Way Adjusted Bank === Adjusted Book = 1,750,000.00 -> Unexplained = 0.00!
        $approvedDit = $this->exceptionService->approveException($recon->id, $dit->id, $this->approverA);
        $approvedOc = $this->exceptionService->approveException($recon->id, $oc->id, $this->approverA);

        $this->assertSame(ReconciliationMatchStatus::APPROVED_EXCEPTION->value, $approvedDit->match_status);
        $this->assertSame(ReconciliationMatchStatus::APPROVED_EXCEPTION->value, $approvedOc->match_status);

        $afterApprove = $recon->fresh();
        $this->assertSame('0.00', (string) $afterApprove->unexplained_difference);
        $this->assertSame('-1750000.00', (string) $afterApprove->reconciling_items_net);

        // Test reject path cleanly
        $extra = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_ERROR->value,
            'amount' => '50000.00',
            'reconciliation_side' => 'bank',
            'adjustment_direction' => 'increase',
            'evidence' => 'Dugaan koreksi salah catat mutasi kliring cabang #ERR-01',
        ], $this->reconcilerA);

        $rejected = $this->exceptionService->rejectException($recon->id, $extra->id, $this->approverA, 'Sudah terkonfirmasi bukan selisih bank');
        $this->assertSame(ReconciliationMatchStatus::REJECTED->value, $rejected->match_status);
        $this->assertSame('0.00', (string) $recon->fresh()->unexplained_difference);
    }

    public function test_unrecorded_bank_fee_and_interest_post_gl_adjustment_via_journal_posting_service_and_convert_to_matched_pair(): void
    {
        // Bank statement has unrecorded Bank Admin Fee OUT 5,539.00 & Bank Interest IN 125,000.00
        $btxFee = $this->createBankRow($this->giro308, '2026-03-31', BankTransactionDirection::OUT, '5539.00', 'BIAYA ADM GIRO BRI');
        $btxInterest = $this->createBankRow($this->giro308, '2026-03-31', BankTransactionDirection::IN, '125000.00', 'JASA GIRO MARET 2026');

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
            'statement_opening_balance' => '0.00',
        ], $this->reconcilerA);

        $this->assertSame('119461.00', (string) $recon->bank_balance);
        $this->assertSame('0.00', (string) $recon->book_balance);
        $this->assertSame('119461.00', (string) $recon->unexplained_difference);

        $feeItem = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_FEE_UNRECORDED->value,
            'bank_transaction_id' => $btxFee->id,
            'evidence' => 'Potongan biaya administrasi bank Maret 2026 Rp 5.539 sesuai rekening koran',
        ], $this->reconcilerA);

        $intItem = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_INTEREST_UNRECORDED->value,
            'bank_transaction_id' => $btxInterest->id,
            'evidence' => 'Pendapatan jasa giro Maret 2026 Rp 125.000 belum dicatat di buku besar',
        ], $this->reconcilerA);

        // Approve fee exception first, leave interest in pending_approval -> test both paths of postAdjustmentJournal!
        $this->exceptionService->approveException($recon->id, $feeItem->id, $this->approverA);

        // Book-side approved fee adjustment (-5,539) balances fee portion immediately
        $this->assertSame('125000.00', (string) $recon->fresh()->unexplained_difference);

        // Post Adjustment Journal for Fee (default COA 5200 Beban Administrasi Bank)
        $adjustedFee = $this->exceptionService->postAdjustmentJournal($recon->id, $feeItem->id, $this->approverA);
        $this->assertSame(ReconciliationItemType::MATCHED_PAIR->value, $adjustedFee->item_type);
        $this->assertSame('both', $adjustedFee->reconciliation_side);
        $this->assertSame('0.00', (string) $adjustedFee->signed_adjustment_amount);
        $this->assertSame(ReconciliationMatchStatus::MATCHED->value, $adjustedFee->match_status);
        $this->assertNotNull($adjustedFee->adjustment_journal_entry_id);

        $feeJe = JournalEntry::withoutGlobalScopes()->with('lines')->findOrFail($adjustedFee->adjustment_journal_entry_id);
        $this->assertSame(JournalEntry::STATUS_POSTED, $feeJe->status);
        $this->assertSame($this->reconcilerA->id, (int) $feeJe->created_by);
        $this->assertSame($this->approverA->id, (int) $feeJe->posted_by);

        $feeSource = JournalEntrySource::withoutGlobalScopes()->where('journal_entry_id', $feeJe->id)->first();
        $this->assertNotNull($feeSource);
        $this->assertSame(JournalEntrySource::TYPE_RECONCILIATION_ADJUSTMENT, $feeSource->source_type);
        $this->assertSame($adjustedFee->id, (int) $feeSource->source_id);

        $debit5200 = $feeJe->lines->firstWhere('account_id', $this->acc5200->id);
        $credit1120 = $feeJe->lines->firstWhere('account_id', $this->acc1120->id);
        $this->assertSame('5539.00', (string) $debit5200->debit);
        $this->assertSame('5539.00', (string) $credit1120->credit);
        $this->assertSame($this->giro308->id, (int) $credit1120->bank_account_id);

        // Post Adjustment Journal for Bank Interest (default COA 4200 Pendapatan Jasa Giro & Bunga Bank) directly from pending_approval
        $adjustedInt = $this->exceptionService->postAdjustmentJournal($recon->id, $intItem->id, $this->approverA);
        $this->assertSame(ReconciliationItemType::MATCHED_PAIR->value, $adjustedInt->item_type);
        $this->assertSame(ReconciliationMatchStatus::MATCHED->value, $adjustedInt->match_status);

        $intJe = JournalEntry::withoutGlobalScopes()->with('lines')->findOrFail($adjustedInt->adjustment_journal_entry_id);
        $debit1120 = $intJe->lines->firstWhere('account_id', $this->acc1120->id);
        $credit4200 = $intJe->lines->firstWhere('account_id', $this->acc4200->id);
        $this->assertSame('125000.00', (string) $debit1120->debit);
        $this->assertSame('125000.00', (string) $credit4200->credit);

        // Both BankTransactions are now MATCHED and Statement Ending === Ledger Ending === 119,461.00!
        $this->assertSame(BankReconciliationStatus::MATCHED, $btxFee->fresh()->reconciliation_status);
        $this->assertSame(BankReconciliationStatus::MATCHED, $btxInterest->fresh()->reconciliation_status);

        $final = $recon->fresh();
        $this->assertSame('119461.00', (string) $final->bank_balance);
        $this->assertSame('119461.00', (string) $final->book_balance);
        $this->assertSame('0.00', (string) $final->difference);
        $this->assertSame('0.00', (string) $final->unexplained_difference);
        $this->assertSame('130539.00', (string) $final->matched_bank_total);
        $this->assertSame('130539.00', (string) $final->matched_ledger_total);

        // Double Adjustment Posting Guard (RSK-R11)
        try {
            $this->exceptionService->postAdjustmentJournal($recon->id, $adjustedFee->id, $this->approverA);
            $this->fail('Expected duplicate GL adjustment rejection.');
        } catch (InvalidReconciliationWorkflowException $e) {
            $this->assertStringContainsString('sudah memiliki jurnal penyesuaian', $e->getMessage());
        }
    }

    public function test_adjustment_journal_blocks_control_accounts_1210_21xx_2200_and_enforces_sod_and_excluded_item(): void
    {
        $btxFee = $this->createBankRow($this->giro308, '2026-03-18', BankTransactionDirection::OUT, '10000.00', 'BIAYA BANK TEST');
        $btxDup = $this->createBankRow($this->giro308, '2026-03-19', BankTransactionDirection::IN, '25000.00', 'DUPLIKAT MEMO BANK');

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
        ], $this->reconcilerA);

        $fee = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_FEE_UNRECORDED->value,
            'bank_transaction_id' => $btxFee->id,
            'evidence' => 'Uji blokir akun pengendali 1210, 2110, dan 2200 pada jurnal penyesuaian',
        ], $this->reconcilerA);

        // 1. Maker self-posting rejected (DEC-002)
        try {
            $this->exceptionService->postAdjustmentJournal($recon->id, $fee->id, $this->reconcilerA);
            $this->fail('Expected ReconciliationSelfApprovalException.');
        } catch (ReconciliationSelfApprovalException $e) {
            $this->assertSame($this->reconcilerA->id, $e->actorId);
        }

        // 2. Forbidden control accounts 1210, 2110, 2200 blocked (RSK-R11)
        foreach ([$this->acc1210, $this->acc2110, $this->acc2200] as $forbidden) {
            try {
                $this->exceptionService->postAdjustmentJournal($recon->id, $fee->id, $this->approverA, [
                    'counter_account_id' => $forbidden->id,
                ]);
                $this->fail("Expected RSK-R11 rejection for control account {$forbidden->code}.");
            } catch (InvalidReconciliationWorkflowException $e) {
                $this->assertStringContainsString($forbidden->code, $e->getMessage());
            }
        }

        // 3. Valid adjustment succeeds & blocks subsequent direct unmatch()
        $postedFee = $this->exceptionService->postAdjustmentJournal($recon->id, $fee->id, $this->approverA);
        try {
            $this->itemService->unmatch($recon->id, $postedFee->id, $this->reconcilerA, 'Coba lepas paksa jurnal penyesuaian');
            $this->fail('Expected unmatch guard on adjustment-generated item.');
        } catch (InvalidReconciliationWorkflowException $e) {
            $this->assertStringContainsString('jurnal penyesuaian GL', $e->getMessage());
        }

        // 4. Excluded bank row marks bank_transaction as EXCLUDED on approval
        $excluded = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::EXCLUDED->value,
            'bank_transaction_id' => $btxDup->id,
            'evidence' => 'Baris duplikat memo bank hasil impor ulang sistem dikecualikan',
        ], $this->reconcilerA);

        $approvedExcluded = $this->exceptionService->approveException($recon->id, $excluded->id, $this->approverA);
        $this->assertSame(ReconciliationMatchStatus::APPROVED_EXCEPTION->value, $approvedExcluded->match_status);
        $this->assertSame(BankReconciliationStatus::EXCLUDED, $btxDup->fresh()->reconciliation_status);
    }

    private function createBankRow(
        BankAccount $bank,
        string $date,
        BankTransactionDirection $dir,
        string $amount,
        string $desc
    ): BankTransaction {
        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $bank->id,
            'filename' => 'p105-'.uniqid().'.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('p105-file-', true)),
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
            'fingerprint' => hash('sha256', uniqid('p105-btx-', true)),
        ]);
    }

    private function postBankJournal(string $date, bool $isDebitBank, string $amount, string $desc): JournalEntry
    {
        $lines = $isDebitBank
            ? [
                ['account_id' => $this->acc1120->id, 'debit' => $amount, 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => $amount],
            ]
            : [
                ['account_id' => $this->acc5100->id, 'debit' => $amount, 'credit' => '0.00'],
                ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => $amount, 'bank_account_id' => $this->giro308->id],
            ];

        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => $date,
            'entry_type' => $isDebitBank ? 'receipt' : 'payment',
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
