<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\ReconciliationEventType;
use App\Domain\Reconciliation\Exceptions\DuplicateBankReconciliationException;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationEvent;
use App\Domain\Reconciliation\Services\ReconciliationLedgerResolver;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReconciliationSessionAndBalanceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $reconcilerA;

    private User $approverA;

    private User $adminB;

    private Account $acc1120;

    private Account $acc1130;

    private Account $acc1140;

    private Account $acc3100;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private BankAccount $tab538;

    private BankAccount $bankB;

    private FiscalPeriod $periodMar;

    private FiscalPeriod $periodApr;

    private ReconciliationSessionService $sessionService;

    private ReconciliationLedgerResolver $ledgerResolver;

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
        $this->orgB = Organization::create([
            'code' => 'ORG-P102-B',
            'name' => 'Organisasi P10.2 B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->adminA = $this->createUser('admin-p102@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->reconcilerA = $this->createUser('reconciler-p102@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p102@test.org', Role::APPROVER, $this->orgA->id);
        $this->adminB = $this->createUser('admin-p102-b@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);

        $this->acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->acc1130 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1130')->firstOrFail();
        $this->acc1140 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1140')->firstOrFail();
        $this->acc3100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '3100')->firstOrFail();
        $this->acc4100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->acc5100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '5100')->firstOrFail();

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->tab538 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000538-53-8')->firstOrFail();

        $accBankB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '1120',
            'name' => 'Bank B',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $this->bankB = BankAccount::create([
            'organization_id' => $this->orgB->id,
            'bank_name' => 'Bank Org B',
            'account_number' => '8888-P102-B',
            'account_name' => 'Rekening Org B',
            'type' => 'giro',
            'account_id' => $accBankB->id,
            'is_active' => true,
        ]);

        // Ensure Feb, Mar, Apr 2026 periods exist for historical opening tests
        FiscalPeriod::create([
            'organization_id' => $this->orgA->id,
            'code' => '2026-02',
            'name' => 'Februari 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-28',
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();
        $this->periodApr = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-04')->first()
            ?? FiscalPeriod::create([
                'organization_id' => $this->orgA->id,
                'code' => '2026-04',
                'name' => 'April 2026',
                'period_type' => 'monthly',
                'start_date' => '2026-04-01',
                'end_date' => '2026-04-30',
                'status' => FiscalPeriod::STATUS_OPEN,
            ]);

        $this->sessionService = app(ReconciliationSessionService::class);
        $this->ledgerResolver = app(ReconciliationLedgerResolver::class);
        $this->journalPostingService = app(JournalPostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_golden_baseline_three_bri_accounts_compute_exact_bcmath_statement_and_ledger_balances(): void
    {
        $goldenCases = [
            [
                'bank' => $this->giro308,
                'coa' => $this->acc1120,
                'opening' => '72125396.20',
                'bank_in' => '9077695.00',
                'bank_out' => '5539.00',
                'expected_ending' => '81197552.20',
                'null_account_id' => true, // Test GAP-R03 resolution via account_mappings!
            ],
            [
                'bank' => $this->giro304,
                'coa' => $this->acc1130,
                'opening' => '469776285.00',
                'bank_in' => '101846004.00',
                'bank_out' => '124258949.00',
                'expected_ending' => '447363340.00',
                'null_account_id' => false,
            ],
            [
                'bank' => $this->tab538,
                'coa' => $this->acc1140,
                'opening' => '571955656.80',
                'bank_in' => '109362464.00',
                'bank_out' => '61193.00',
                'expected_ending' => '681256927.80',
                'null_account_id' => false,
            ],
        ];

        foreach ($goldenCases as $case) {
            /** @var BankAccount $bank */
            $bank = $case['bank'];
            /** @var Account $coa */
            $coa = $case['coa'];

            if ($case['null_account_id']) {
                // Simulate live DB GAP-R03 state where account_id = NULL and resolution relies on account_mappings
                DB::table('bank_accounts')->where('id', $bank->id)->update(['account_id' => null]);
                $bank->refresh();
            }

            // 1. Opening GL journal dated in Feb 2026 (< 2026-03-01)
            $this->postSimpleJournal('2026-02-28', $coa->id, $this->acc3100->id, $case['opening'], $bank->id, 'Opening '.$coa->code);

            // 2. March Bank IN + GL Debit
            $this->createBankRow($bank, '2026-03-10', BankTransactionDirection::IN, $case['bank_in']);
            $this->postSimpleJournal('2026-03-10', $coa->id, $this->acc4100->id, $case['bank_in'], $bank->id, 'Cash In '.$coa->code);

            // 3. March Bank OUT + GL Credit
            $this->createBankRow($bank, '2026-03-15', BankTransactionDirection::OUT, $case['bank_out']);
            $this->postSimpleJournal('2026-03-15', $this->acc5100->id, $coa->id, $case['bank_out'], $bank->id, 'Cash Out '.$coa->code);

            $recon = $this->sessionService->create([
                'organization_id' => $this->orgA->id,
                'bank_account_id' => $bank->id,
                'fiscal_period_id' => $this->periodMar->id,
                'statement_opening_balance' => $case['opening'],
            ], $this->reconcilerA);

            $this->assertStringStartsWith('REC/LPM/1/2026/03/', $recon->reconciliation_number);
            $this->assertSame(Reconciliation::STATUS_DRAFT, $recon->status);
            $this->assertSame($case['opening'], (string) $recon->statement_opening_balance);
            $this->assertSame($case['bank_out'], (string) $recon->statement_total_debits);
            $this->assertSame($case['bank_in'], (string) $recon->statement_total_credits);
            $this->assertSame($case['expected_ending'], (string) $recon->bank_balance);
            $this->assertSame($case['opening'], (string) $recon->ledger_opening_balance);
            $this->assertSame($case['bank_in'], (string) $recon->ledger_total_debits);
            $this->assertSame($case['bank_out'], (string) $recon->ledger_total_credits);
            $this->assertSame($case['expected_ending'], (string) $recon->book_balance);
            $this->assertSame('0.00', (string) $recon->difference);
            $this->assertSame('0.00', (string) $recon->unexplained_difference);
        }

        // Verify unique sequential allocation numbers across the 3 sessions
        $numbers = Reconciliation::withoutGlobalScopes()->orderBy('id')->pluck('reconciliation_number')->all();
        $this->assertSame([
            'REC/LPM/1/2026/03/00001',
            'REC/LPM/1/2026/03/00002',
            'REC/LPM/1/2026/03/00003',
        ], $numbers);
    }

    public function test_refresh_balances_updates_ledger_and_statement_and_detects_explicit_statement_warning(): void
    {
        $this->postSimpleJournal('2026-02-28', $this->acc1120->id, $this->acc3100->id, '10000000.00', $this->giro308->id, 'Opening');
        $this->createBankRow($this->giro308, '2026-03-05', BankTransactionDirection::IN, '2500000.00');

        // Explicit statement_ending_balance is 12,000,000 while rows sum to 12,500,000 -> warning surfaced
        $summary = $this->ledgerResolver->computeSummary(
            organizationId: $this->orgA->id,
            bankAccountId: $this->giro308->id,
            periodStart: '2026-03-01',
            periodEnd: '2026-03-31',
            statementOpeningBalance: '10000000.00',
            explicitStatementEndingBalance: '12000000.00'
        );
        $this->assertNotNull($summary->statementEndingWarning);
        $this->assertSame('12500000.00', $summary->statementComputedEndingBalance);
        $this->assertSame('12000000.00', $summary->statementEndingBalance);

        // Create session without explicit ending (computed = 12,500,000; ledger = 10,000,000 -> diff = 2,500,000)
        $recon = $this->sessionService->create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'statement_opening_balance' => '10000000.00',
        ], $this->reconcilerA);

        $this->assertSame('12500000.00', (string) $recon->bank_balance);
        $this->assertSame('10000000.00', (string) $recon->book_balance);
        $this->assertSame('2500000.00', (string) $recon->difference);

        // Post the missing Rp 2.500.000,00 journal, then refreshBalances -> diff becomes 0.00
        $this->postSimpleJournal('2026-03-05', $this->acc1120->id, $this->acc4100->id, '2500000.00', $this->giro308->id, 'Posted Setoran');
        $refreshed = $this->sessionService->refreshBalances($recon->id, $this->reconcilerA);

        $this->assertSame('12500000.00', (string) $refreshed->book_balance);
        $this->assertSame('0.00', (string) $refreshed->difference);
        $this->assertSame('0.00', (string) $refreshed->unexplained_difference);
    }

    public function test_idempotency_key_duplicate_session_guard_cancel_release_and_period_continuity(): void
    {
        $idem = 'idem-p102-'.uniqid();
        $first = $this->sessionService->create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'statement_opening_balance' => '5000000.00',
        ], $this->reconcilerA, $idem);

        // Same Idempotency-Key returns same session without error
        $retry = $this->sessionService->create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'statement_opening_balance' => '5000000.00',
        ], $this->reconcilerA, $idem);
        $this->assertSame($first->id, $retry->id);

        // Second session for same bank + period without same idempotency key -> DuplicateBankReconciliationException
        try {
            $this->sessionService->create([
                'organization_id' => $this->orgA->id,
                'bank_account_id' => $this->giro308->id,
                'fiscal_period_id' => $this->periodMar->id,
                'statement_opening_balance' => '5000000.00',
            ], $this->reconcilerA);
            $this->fail('Expected DuplicateBankReconciliationException.');
        } catch (DuplicateBankReconciliationException) {
            $this->assertTrue(true);
        }

        // Link a bank transaction to this session then cancel -> bank_transaction must be released cleanly
        $btx = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '1000000.00');
        $btx->reconciliation_id = $first->id;
        $btx->reconciliation_status = BankReconciliationStatus::MATCHED;
        $btx->save();

        $cancelled = $this->sessionService->cancel($first->id, $this->reconcilerA, 'Uji pembatalan sesi');
        $this->assertSame(Reconciliation::STATUS_CANCELLED, $cancelled->status);

        $btx->refresh();
        $this->assertNull($btx->reconciliation_id);
        $this->assertSame(BankReconciliationStatus::UNRECONCILED, $btx->reconciliation_status);
        $this->assertTrue(
            ReconciliationEvent::withoutGlobalScopes()
                ->where('reconciliation_id', $first->id)
                ->where('event_type', ReconciliationEventType::CANCELLED)
                ->exists()
        );

        // Now creating a new session for March succeeds and can become COMPLETED -> April inherits ending balance!
        $second = $this->sessionService->create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'statement_opening_balance' => '7500000.00',
        ], $this->reconcilerA);

        $second->update([
            'status' => Reconciliation::STATUS_COMPLETED,
            'completed_by' => $this->approverA->id,
            'completed_at' => now(),
        ]);

        // April session WITHOUT explicit opening_balance automatically inherits March's bank_balance (8,500,000.00) per AD-R04!
        $aprilRecon = $this->sessionService->create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodApr->id,
        ], $this->reconcilerA);

        $this->assertSame('8500000.00', (string) $aprilRecon->statement_opening_balance);
        $this->assertSame('8500000.00', (string) $aprilRecon->bank_balance);
    }

    public function test_closed_period_and_cross_tenant_bank_account_rejected(): void
    {
        // Cross-tenant bank account rejected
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

        // Closed period rejected
        app(FiscalPeriodService::class)->closePeriod($this->periodMar, $this->adminA);
        $this->expectException(ClosedFiscalPeriodException::class);
        $this->sessionService->create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);
    }

    private function createBankRow(BankAccount $bank, string $date, BankTransactionDirection $dir, string $amount): BankTransaction
    {
        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $bank->id,
            'filename' => 'p102-'.uniqid().'.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('p102-file-', true)),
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
            'description' => "P10.2 Mutasi {$dir->value} {$amount}",
            'fingerprint' => hash('sha256', uniqid('p102-btx-', true)),
        ]);
    }

    private function postSimpleJournal(
        string $date,
        int $debitAccountId,
        int $creditAccountId,
        string $amount,
        int $bankAccountId,
        string $desc
    ): void {
        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => $date,
            'entry_type' => 'adjustment',
            'description' => $desc,
            'lines' => [
                [
                    'account_id' => $debitAccountId,
                    'debit' => $amount,
                    'credit' => '0.00',
                    'bank_account_id' => $bankAccountId,
                ],
                [
                    'account_id' => $creditAccountId,
                    'debit' => '0.00',
                    'credit' => $amount,
                    'bank_account_id' => $bankAccountId,
                ],
            ],
        ], $this->adminA);

        $this->journalPostingService->post($draft, $this->approverA);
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
