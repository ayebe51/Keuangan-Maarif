<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\SegregationOfDutiesException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Bank\Models\BankTransactionSplit;
use App\Domain\Bank\Services\BankTransactionSplitService;
use App\Domain\Fund\Models\Fund;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Reconciliation\Enums\MatchLevel;
use App\Domain\Reconciliation\Models\ReconciliationMatchGroup;
use App\Domain\Reconciliation\Services\ReconciliationItemService;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P20_7_BankTransactionSplitTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private BankAccount $giro304;

    private Account $acc1210;

    private Account $acc1220;

    private Account $acc2110;

    private Account $acc2200;

    private Account $acc4110;

    private Account $acc4120;

    private Account $acc5110;

    private Fund $fund2110;

    private FiscalPeriod $periodJuly;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(GoldenJuli2026BaselineSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();

        $this->operator = User::factory()->create([
            'organization_id' => $this->org->id,
            'email' => 'maker-p207@test.org',
            'is_active' => true,
        ]);
        $this->operator->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));

        $this->approver = User::factory()->create([
            'organization_id' => $this->org->id,
            'email' => 'checker-p207@test.org',
            'is_active' => true,
        ]);
        $this->approver->assignRole(Role::findByName(Role::ACCOUNTING_ADMIN, 'sanctum'));

        $this->giro304 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('account_number', '010601002332304')
            ->firstOrFail();

        $this->acc1210 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1210')->firstOrFail();
        $this->acc1220 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1220')->firstOrFail();
        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2110')->firstOrFail();
        $this->acc2200 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2200')->firstOrFail();
        $this->acc4110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '4110')->firstOrFail();
        $this->acc4120 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '4120')->firstOrFail();
        $this->acc5110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '5110')->firstOrFail();

        $this->fund2110 = Fund::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('account_id', $this->acc2110->id)->firstOrFail();

        $this->periodJuly = FiscalPeriod::withoutGlobalScopes()->updateOrCreate(
            ['organization_id' => $this->org->id, 'code' => '2026-07'],
            ['name' => 'Juli 2026', 'start_date' => '2026-07-01', 'end_date' => '2026-07-31', 'status' => FiscalPeriod::STATUS_OPEN]
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function createBankTx(BankTransactionDirection $direction, string $amount, string $desc): BankTransaction
    {
        return BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro304->id,
            'transaction_date' => '2026-07-15',
            'value_date' => '2026-07-15',
            'description' => $desc,
            'reference_number' => 'REF-P207-'.uniqid(),
            'direction' => $direction,
            'amount' => $amount,
            'fingerprint' => hash('sha256', uniqid('fp_p207_', true)),
            'balance_after' => '50000000.00',
        ]);
    }

    public function test_split_enforces_exact_bcmath_sum_and_coa_control_isolation(): void
    {
        TenantContext::setTenantId($this->org->id);
        $svc = app(BankTransactionSplitService::class);
        $bankTx = $this->createBankTx(BankTransactionDirection::IN, '5000000.00', 'Setoran Gabungan Modul + SK');

        // Reject fewer than 2 lines
        try {
            $svc->split($bankTx->id, [
                ['amount' => '5000000.00', 'target_account_id' => $this->acc4110->id],
            ], $this->operator);
            $this->fail('Expected exception for single-line split');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('minimal 2', $e->getMessage());
        }

        // Reject sum mismatch
        try {
            $svc->split($bankTx->id, [
                ['amount' => '3000000.00', 'target_account_id' => $this->acc4110->id],
                ['amount' => '1999999.00', 'target_account_id' => $this->acc4120->id],
            ], $this->operator);
            $this->fail('Expected exception for split sum mismatch');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('tidak sama dengan nominal mutasi bank induk', $e->getMessage());
        }

        // Reject COA 1210 control account leakage
        try {
            $svc->split($bankTx->id, [
                ['amount' => '3000000.00', 'target_account_id' => $this->acc1210->id],
                ['amount' => '2000000.00', 'target_account_id' => $this->acc4120->id],
            ], $this->operator);
            $this->fail('Expected exception for COA 1210 direct split');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('1210', $e->getMessage());
        }

        // Reject COA 2110 fund control account leakage
        try {
            $svc->split($bankTx->id, [
                ['amount' => '3000000.00', 'target_account_id' => $this->acc2110->id],
                ['amount' => '2000000.00', 'target_account_id' => $this->acc4120->id],
            ], $this->operator);
            $this->fail('Expected exception for COA 2110 direct split');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('2110', $e->getMessage());
        }

        // Reject binding Fund to 2200
        try {
            $svc->split($bankTx->id, [
                ['amount' => '3000000.00', 'target_account_id' => $this->acc2200->id, 'fund_id' => $this->fund2110->id],
                ['amount' => '2000000.00', 'target_account_id' => $this->acc4120->id],
            ], $this->operator);
            $this->fail('Expected exception for Fund bound to 2200');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('2200', $e->getMessage());
        }

        // Valid 2-line split persists cleanly
        $splits = $svc->split($bankTx->id, [
            ['amount' => '3000000.00', 'target_account_id' => $this->acc4110->id, 'classification_type' => 'PENDAPATAN_MODUL', 'description' => 'Bagian Modul'],
            ['amount' => '2000000.00', 'target_account_id' => $this->acc4120->id, 'classification_type' => 'PENDAPATAN_LAIN', 'description' => 'Bagian Administrasi'],
        ], $this->operator);

        $this->assertCount(2, $splits);
        $this->assertSame('3000000.00', (string) $splits[0]->amount);
        $this->assertSame('2000000.00', (string) $splits[1]->amount);
        $this->assertSame(BankTransactionSplit::STATUS_DRAFT, $splits[0]->status);
    }

    public function test_approve_and_post_composite_enforces_sod_preserves_parent_and_supports_l3_reconciliation(): void
    {
        TenantContext::setTenantId($this->org->id);
        $svc = app(BankTransactionSplitService::class);
        $bankTx = $this->createBankTx(BankTransactionDirection::OUT, '5000000.00', 'Penarikan Gabungan Operasional & Bon Karyawan');

        $svc->split($bankTx->id, [
            ['amount' => '3500000.00', 'target_account_id' => $this->acc5110->id, 'classification_type' => 'EXPENSE', 'description' => 'Beban Operasional'],
            ['amount' => '1500000.00', 'target_account_id' => $this->acc1220->id, 'classification_type' => 'BON_KARYAWAN', 'description' => 'Bon Staf'],
        ], $this->operator);

        // DEC-002: Authorized approver who created their own split cannot self-approve
        $selfTx = $this->createBankTx(BankTransactionDirection::IN, '2000000.00', 'Self Approval Guard Test');
        $svc->split($selfTx->id, [
            ['amount' => '1000000.00', 'target_account_id' => $this->acc4110->id, 'description' => 'S1'],
            ['amount' => '1000000.00', 'target_account_id' => $this->acc4120->id, 'description' => 'S2'],
        ], $this->approver);
        try {
            $svc->approveAndPostComposite($selfTx->id, $this->approver);
            $this->fail('Expected SegregationOfDutiesException when maker approves own split');
        } catch (SegregationOfDutiesException $e) {
            $this->assertStringContainsString((string) $this->approver->id, $e->getMessage());
        }

        // Approver posts composite journal entry
        $result = $svc->approveAndPostComposite($bankTx->id, $this->approver);
        $entry = $result['journal_entry'];

        $this->assertSame(JournalEntry::STATUS_POSTED, $entry->status);
        $this->assertCount(4, $entry->lines);
        $this->assertCount(2, $result['bank_journal_line_ids']);

        // Total Debit == Total Credit == 5,000,000.00
        $sumDebit = '0.00';
        $sumCredit = '0.00';
        foreach ($entry->lines as $line) {
            $sumDebit = bcadd($sumDebit, (string) $line->debit, 2);
            $sumCredit = bcadd($sumCredit, (string) $line->credit, 2);
        }
        $this->assertSame('5000000.00', $sumDebit);
        $this->assertSame('5000000.00', $sumCredit);

        // Canonical journal_entry_sources recorded per split
        $srcCount = JournalEntrySource::withoutGlobalScopes()
            ->where('journal_entry_id', $entry->id)
            ->where('source_type', JournalEntrySource::TYPE_BANK_TRANSACTION_SPLIT)
            ->count();
        $this->assertSame(2, $srcCount);

        // Parent BankTransaction nominal remains untouched
        $this->assertSame('5000000.00', (string) $bankTx->fresh()->amount);

        // L3 Aggregate Match connects the 1 BankTransaction with the 2 posted Bank COA lines
        $recon = app(ReconciliationSessionService::class)->create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro304->id,
            'fiscal_period_id' => $this->periodJuly->id,
            'reconciliation_date' => '2026-07-31',
            'statement_opening_balance' => '55000000.00',
            'statement_ending_balance' => '50000000.00',
        ], $this->approver);

        $group = app(ReconciliationItemService::class)->createAggregateMatch(
            reconciliationId: $recon->id,
            bankTransactionIds: [$bankTx->id],
            journalLineIds: $result['bank_journal_line_ids'],
            actor: $this->approver,
            evidence: 'L3 Aggregate Split 1-to-N Verification'
        );

        $this->assertSame(MatchLevel::L3->value, $group->match_level);
        $this->assertSame(ReconciliationMatchGroup::TYPE_ONE_BANK_TO_MANY_LEDGER, $group->group_type);
        $this->assertSame('5000000.00', (string) $group->bank_total);
        $this->assertSame('5000000.00', (string) $group->ledger_total);
    }

    public function test_split_http_endpoints_enforce_rbac_and_sod(): void
    {
        TenantContext::setTenantId($this->org->id);
        $bankTx = $this->createBankTx(BankTransactionDirection::IN, '4000000.00', 'Transfer HTTP Split Test');

        $this->postJson("/api/v1/bank-transactions/{$bankTx->id}/splits", [])->assertStatus(401);

        Sanctum::actingAs($this->operator);
        $this->postJson("/api/v1/bank-transactions/{$bankTx->id}/splits", [
            'lines' => [
                ['amount' => '2500000.00', 'target_account_id' => $this->acc4110->id, 'description' => 'Split A'],
                ['amount' => '1500000.00', 'target_account_id' => $this->acc4120->id, 'description' => 'Split B'],
            ],
        ])->assertStatus(201);

        // Operator lacks journal.approve/post
        $this->postJson("/api/v1/bank-transactions/{$bankTx->id}/splits/approve-post")
            ->assertStatus(403);

        // Checker approves cleanly
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/bank-transactions/{$bankTx->id}/splits/approve-post")
            ->assertStatus(200)
            ->assertJsonPath('data.journal_entry.status', JournalEntry::STATUS_POSTED);

        $this->getJson("/api/v1/bank-transactions/{$bankTx->id}/splits")
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        // Posted split cannot be cancelled
        Sanctum::actingAs($this->operator);
        $this->deleteJson("/api/v1/bank-transactions/{$bankTx->id}/splits")
            ->assertStatus(422);
    }

    public function test_cancel_draft_splits_and_payment_receipt_conflict_guard(): void
    {
        TenantContext::setTenantId($this->org->id);
        $draftTx = $this->createBankTx(BankTransactionDirection::OUT, '3000000.00', 'Draft Split Cancel Test');

        Sanctum::actingAs($this->operator);
        $this->postJson("/api/v1/bank-transactions/{$draftTx->id}/splits", [
            'lines' => [
                ['amount' => '2000000.00', 'target_account_id' => $this->acc5110->id, 'description' => 'Part 1'],
                ['amount' => '1000000.00', 'target_account_id' => $this->acc1220->id, 'description' => 'Part 2'],
            ],
        ])->assertStatus(201);

        $this->deleteJson("/api/v1/bank-transactions/{$draftTx->id}/splits")
            ->assertStatus(200)
            ->assertJsonPath('deleted_count', 2);

        $this->getJson("/api/v1/bank-transactions/{$draftTx->id}/splits")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // Guard against splitting a BankTransaction already tied to a PaymentReceipt
        $inTx = $this->createBankTx(BankTransactionDirection::IN, '1500000.00', 'Receipt Linked BankTx');
        app(PaymentReceiptService::class)->registerFromBankTransaction($inTx->id, $this->operator);

        $this->postJson("/api/v1/bank-transactions/{$inTx->id}/splits", [
            'lines' => [
                ['amount' => '1000000.00', 'target_account_id' => $this->acc4110->id],
                ['amount' => '500000.00', 'target_account_id' => $this->acc4120->id],
            ],
        ])->assertStatus(422);
    }
}
