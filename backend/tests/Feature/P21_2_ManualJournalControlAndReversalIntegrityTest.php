<?php

namespace Tests\Feature;

use App\Domain\Accounting\DTOs\AutomationPostingAuthorization;
use App\Domain\Accounting\Exceptions\AlreadyReversedException;
use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Exceptions\SegregationOfDutiesException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P21_2_ManualJournalControlAndReversalIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private User $admin;

    private User $superAdmin;

    private FiscalPeriod $openPeriod;

    private Account $acc1110;

    private Account $acc1210;

    private Account $acc2110;

    private Account $acc2200;

    private Account $acc2300;

    private Account $acc4100;

    private Account $acc5100;

    private JournalPostingService $postingService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->approver = User::where('email', 'approver@maarif-cilacap.org')->firstOrFail();
        $this->admin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();

        $this->superAdmin = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Super Admin P21.2',
            'email' => 'superadmin.p212@maarif-cilacap.org',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $this->superAdmin->assignRole(Role::SUPER_ADMIN);

        TenantContext::setTenantId($this->org->id);

        $this->openPeriod = FiscalPeriod::where('organization_id', $this->org->id)
            ->where('status', FiscalPeriod::STATUS_OPEN)
            ->firstOrFail();

        $this->acc1110 = $this->findAccount('1110');
        $this->acc1210 = $this->findAccount('1210');
        $this->acc2110 = $this->findAccount('2110');
        $this->acc2200 = $this->findAccount('2200');
        $this->acc2300 = $this->findAccount('2300');
        $this->acc4100 = $this->findAccount('4100');
        $this->acc5100 = $this->findAccount('5100');

        $this->postingService = app(JournalPostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function findAccount(string $code): Account
    {
        return Account::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', $code)
            ->firstOrFail();
    }

    private function entryDate(): string
    {
        return $this->openPeriod->start_date->format('Y-m-d');
    }

    public function test_manual_journal_to_1210_is_blocked_with_422(): void
    {
        Sanctum::actingAs($this->operator);

        $beforeCount = JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count();

        $res = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $this->entryDate(),
            'entry_type' => 'adjustment',
            'description' => 'Bypass manual ke 1210 Piutang Madrasah',
            'lines' => [
                ['account_id' => $this->acc1210->id, 'debit' => '500000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '500000.00'],
            ],
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('error', 'DIRECT_CONTROL_ACCOUNT_POSTING_BLOCKED')
            ->assertJsonPath('account_code', '1210')
            ->assertJsonPath('required_module', 'receivable_subledger');

        $this->assertSame(
            $beforeCount,
            JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count()
        );
    }

    public function test_manual_journal_to_2200_is_blocked_with_422(): void
    {
        Sanctum::actingAs($this->operator);

        $beforeCount = JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count();

        $res = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $this->entryDate(),
            'entry_type' => 'receipt',
            'description' => 'Bypass manual ke 2200 Unapplied Cash',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => '250000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc2200->id, 'debit' => '0.00', 'credit' => '250000.00'],
            ],
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('error', 'DIRECT_CONTROL_ACCOUNT_POSTING_BLOCKED')
            ->assertJsonPath('account_code', '2200')
            ->assertJsonPath('required_module', 'unapplied_cash_credit_balance');

        $this->assertSame(
            $beforeCount,
            JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count()
        );
    }

    public function test_manual_journal_to_21xx_and_2300_remain_blocked(): void
    {
        Sanctum::actingAs($this->operator);

        $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $this->entryDate(),
            'entry_type' => 'adjustment',
            'description' => 'Bypass manual ke 2110 Dana Terikat',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => '100000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc2110->id, 'debit' => '0.00', 'credit' => '100000.00'],
            ],
        ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'DIRECT_FUND_CONTROL_ACCOUNT_POSTING_BLOCKED')
            ->assertJsonPath('account_code', '2110');

        $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $this->entryDate(),
            'entry_type' => 'adjustment',
            'description' => 'Bypass manual ke 2300 Utang Honor',
            'lines' => [
                ['account_id' => $this->acc5100->id, 'debit' => '100000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc2300->id, 'debit' => '0.00', 'credit' => '100000.00'],
            ],
        ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'INVALID_PAYROLL_WORKFLOW');
    }

    public function test_mixed_multi_line_manual_journal_inspects_all_lines_and_blocks_control_accounts(): void
    {
        Sanctum::actingAs($this->operator);

        // Control account placed on 3rd line (not first line) must still be caught
        $res1210 = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $this->entryDate(),
            'entry_type' => 'adjustment',
            'description' => 'Mixed journal with 1210 on line 3',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => '300000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc5100->id, 'debit' => '200000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc1210->id, 'debit' => '0.00', 'credit' => '500000.00'],
            ],
        ]);
        $res1210->assertStatus(422)->assertJsonPath('account_code', '1210');

        $res2200 = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $this->entryDate(),
            'entry_type' => 'adjustment',
            'description' => 'Mixed journal with 2200 on line 3',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => '150000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '100000.00'],
                ['account_id' => $this->acc2200->id, 'debit' => '0.00', 'credit' => '50000.00'],
            ],
        ]);
        $res2200->assertStatus(422)->assertJsonPath('account_code', '2200');
    }

    public function test_manual_journal_with_valid_operational_accounts_succeeds(): void
    {
        Sanctum::actingAs($this->operator);

        $res = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $this->entryDate(),
            'entry_type' => 'adjustment',
            'reference' => 'MEMO-P212-01',
            'description' => 'Penyesuaian beban operasional sah',
            'lines' => [
                ['account_id' => $this->acc5100->id, 'debit' => '350000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc1110->id, 'debit' => '0.00', 'credit' => '350000.00'],
            ],
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.status', JournalEntry::STATUS_DRAFT);
    }

    public function test_automated_posting_and_canonical_core_service_remain_unaffected(): void
    {
        // Canonical system automated posting path (postSystemAutomated) must continue to work cleanly
        $rule = ClassificationRule::create([
            'organization_id' => $this->org->id,
            'name' => 'Rule Auto Direct Income P21.2',
            'priority' => 10,
            'is_active' => true,
            'rule_type' => 'KEYWORD',
            'direction' => 'IN',
            'pattern' => 'IURAN P212',
            'pattern_type' => 'contains',
            'transaction_type' => 'DIRECT_INCOME',
            'target_account_id' => $this->acc4100->id,
            'auto_post' => true,
            'max_auto_post_amount' => '1000000.00',
            'confidence' => 1.00,
            'version' => 1,
            'created_by' => $this->operator->id,
            'approved_by' => $this->approver->id,
            'approved_at' => now(),
        ]);

        $bt = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->openPeriod->id,
            'transaction_number' => 'BT-P212-AUTO-001',
            'transaction_date' => $this->entryDate(),
            'transaction_type' => 'DIRECT_INCOME',
            'direction' => 'IN',
            'amount' => '400000.00',
            'target_account_id' => $this->acc4100->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'classification_method' => 'RULE',
            'classification_rule_id' => $rule->id,
            'rule_snapshot' => $rule->toSnapshot(),
            'auto_post_eligible' => true,
            'description' => 'Setoran IURAN P212 otomatis',
            'status' => 'draft',
            'created_by' => $this->operator->id,
        ]);

        $draft = $this->postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->entryDate(),
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'description' => 'Auto-post P21.2 test',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => '400000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '400000.00'],
            ],
        ], $this->operator);

        JournalEntrySource::create([
            'organization_id' => $this->org->id,
            'journal_entry_id' => $draft->id,
            'source_type' => 'business_transaction',
            'source_id' => $bt->id,
            'leg_role' => JournalEntrySource::ROLE_PRIMARY,
        ]);

        $auth = AutomationPostingAuthorization::fromEntities($draft, $bt, $rule);

        $posted = $this->postingService->postSystemAutomated($draft, $auth);

        $this->assertTrue($posted->isPosted());
        $this->assertNull($posted->posted_by);
        $this->assertSame($rule->id, (int) $posted->posted_by_rule_id);

        // Canonical subledger service postings hitting 1210 and 2200 via JournalPostingService remain permitted
        $subledger1210Draft = $this->postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->entryDate(),
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Canonical subledger accrual to 1210',
            'lines' => [
                ['account_id' => $this->acc1210->id, 'debit' => '250000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '250000.00'],
            ],
        ], $this->operator);
        $this->assertTrue($this->postingService->post($subledger1210Draft, $this->approver)->isPosted());

        $subledger2200Draft = $this->postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->entryDate(),
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'description' => 'Canonical unapplied cash receipt to 2200',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => '150000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc2200->id, 'debit' => '0.00', 'credit' => '150000.00'],
            ],
        ], $this->operator);
        $this->assertTrue($this->postingService->post($subledger2200Draft, $this->approver)->isPosted());
    }

    public function test_maker_and_super_admin_cannot_self_reverse_own_journal(): void
    {
        // Case 1: ACCOUNTING_ADMIN creates a draft (has journal.reverse), posted by Approver -> Admin CANNOT self-reverse
        $adminDraft = $this->postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->entryDate(),
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Jurnal dibuat Admin untuk uji self-reversal',
            'lines' => [
                ['account_id' => $this->acc5100->id, 'debit' => '200000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc1110->id, 'debit' => '0.00', 'credit' => '200000.00'],
            ],
        ], $this->admin);
        $adminPosted = $this->postingService->post($adminDraft, $this->approver);

        $makerBlocked = false;
        try {
            $this->postingService->reverse($adminPosted, $this->admin, $this->entryDate(), 'Admin mencoba self-reverse');
        } catch (SegregationOfDutiesException) {
            $makerBlocked = true;
        }
        $this->assertTrue($makerBlocked, 'Maker (Admin) must be blocked from self-reversal.');

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/journal-entries/{$adminPosted->id}/reverse", [
            'reason' => 'Admin mencoba self-reverse via API',
        ])
            ->assertStatus(403)
            ->assertJsonPath('error', 'SEGREGATION_OF_DUTIES_VIOLATION');

        $this->assertSame(JournalEntry::STATUS_POSTED, $adminPosted->fresh()->status);

        // Case 2: SUPER_ADMIN creates a draft, posted by Approver -> SUPER_ADMIN CANNOT self-reverse (zero bypass!)
        $saDraft = $this->postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->entryDate(),
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Jurnal dibuat SuperAdmin untuk uji zero bypass',
            'lines' => [
                ['account_id' => $this->acc5100->id, 'debit' => '300000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc1110->id, 'debit' => '0.00', 'credit' => '300000.00'],
            ],
        ], $this->superAdmin);
        $saPosted = $this->postingService->post($saDraft, $this->approver);

        $saBlocked = false;
        try {
            $this->postingService->reverse($saPosted, $this->superAdmin, $this->entryDate(), 'SuperAdmin mencoba self-reverse');
        } catch (SegregationOfDutiesException) {
            $saBlocked = true;
        }
        $this->assertTrue($saBlocked, 'SUPER_ADMIN must be blocked from self-reversal with zero bypass (DEC-002).');

        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/journal-entries/{$saPosted->id}/reverse", [
            'reason' => 'SuperAdmin mencoba self-reverse via API',
        ], [
            'X-Organization-ID' => (string) $this->org->id,
        ])
            ->assertStatus(403)
            ->assertJsonPath('error', 'SEGREGATION_OF_DUTIES_VIOLATION');

        $this->assertSame(JournalEntry::STATUS_POSTED, $saPosted->fresh()->status);

        // Case 3: Different authorized user (Admin != SuperAdmin) CAN reverse SuperAdmin's posted journal
        Sanctum::actingAs($this->admin);
        $revRes = $this->postJson("/api/v1/journal-entries/{$saPosted->id}/reverse", [
            'reason' => 'Reversal sah oleh Checker berbeda dari Maker',
            'reversal_date' => $this->entryDate(),
        ]);

        $revRes->assertStatus(200)
            ->assertJsonPath('data.entry_type', JournalEntry::TYPE_REVERSAL)
            ->assertJsonPath('data.status', JournalEntry::STATUS_POSTED);

        $saPosted->refresh();
        $this->assertTrue($saPosted->isReversed());
        $this->assertSame((int) $revRes->json('data.id'), (int) $saPosted->reversed_entry_id);
    }

    public function test_reversal_enforces_permission_period_lock_and_double_reversal_guards(): void
    {
        $draft = $this->postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->entryDate(),
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Jurnal untuk uji permission, period lock, dan idempotency reversal',
            'lines' => [
                ['account_id' => $this->acc5100->id, 'debit' => '125000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc1110->id, 'debit' => '0.00', 'credit' => '125000.00'],
            ],
        ], $this->operator);
        $posted = $this->postingService->post($draft, $this->approver);

        // 1. User without journal.reverse permission (operator / approver) is rejected 403 FORBIDDEN
        Sanctum::actingAs($this->operator);
        $this->postJson("/api/v1/journal-entries/{$posted->id}/reverse", [
            'reason' => 'Operator tanpa izin reverse',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/journal-entries/{$posted->id}/reverse", [
            'reason' => 'Approver tanpa izin reverse',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // 2. Reversal into closed / undefined fiscal period rejected 422 CLOSED_FISCAL_PERIOD
        $periodBlocked = false;
        try {
            $this->postingService->reverse($posted, $this->admin, '2024-01-15', 'Tanggal periode tertutup');
        } catch (ClosedFiscalPeriodException) {
            $periodBlocked = true;
        }
        $this->assertTrue($periodBlocked, 'Reversal into closed/non-existent fiscal period must be rejected.');

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/journal-entries/{$posted->id}/reverse", [
            'reversal_date' => '2024-01-15',
            'reason' => 'Reversal ke periode tertutup via API',
        ])->assertStatus(422)->assertJsonPath('error', 'CLOSED_FISCAL_PERIOD');

        // 3. Valid reversal succeeds once, then second reversal fails with 422 ALREADY_REVERSED
        $this->postJson("/api/v1/journal-entries/{$posted->id}/reverse", [
            'reversal_date' => $this->entryDate(),
            'reason' => 'Reversal sah pertama kali',
        ])->assertStatus(200);

        $this->postJson("/api/v1/journal-entries/{$posted->id}/reverse", [
            'reversal_date' => $this->entryDate(),
            'reason' => 'Percobaan reversal kedua kali',
        ])->assertStatus(422)->assertJsonPath('error', 'ALREADY_REVERSED');

        $doubleBlocked = false;
        try {
            $this->postingService->reverse($posted->fresh(['lines']), $this->admin, $this->entryDate(), 'Double reversal service');
        } catch (AlreadyReversedException) {
            $doubleBlocked = true;
        }
        $this->assertTrue($doubleBlocked);
    }

    public function test_reversal_preserves_program_id_across_single_null_and_multi_line_journals(): void
    {
        $programA = Program::create([
            'organization_id' => $this->org->id,
            'code' => 'PRG-P212-A',
            'name' => 'Program Modul Pembelajaran A',
            'is_active' => true,
        ]);

        $programB = Program::create([
            'organization_id' => $this->org->id,
            'code' => 'PRG-P212-B',
            'name' => 'Program SAKOMA B',
            'is_active' => true,
        ]);

        // 1. Multi-line journal with mixed program_id (Program A, Program B, NULL, Program A)
        $multiDraft = $this->postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->entryDate(),
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'reference' => 'PRG-MULTI-01',
            'description' => 'Jurnal multi-baris dengan dimensi program berbeda',
            'lines' => [
                ['account_id' => $this->acc5100->id, 'debit' => '150000.50', 'credit' => '0.00', 'program_id' => $programA->id],
                ['account_id' => $this->acc5100->id, 'debit' => '249999.50', 'credit' => '0.00', 'program_id' => $programB->id],
                ['account_id' => $this->acc1110->id, 'debit' => '0.00', 'credit' => '150000.50', 'program_id' => $programA->id],
                ['account_id' => $this->acc1110->id, 'debit' => '0.00', 'credit' => '249999.50', 'program_id' => null],
            ],
        ], $this->operator);

        $multiPosted = $this->postingService->post($multiDraft, $this->approver);
        $sourceLinesBefore = $multiPosted->lines()->orderBy('line_number')->get();

        $reversal = $this->postingService->reverse(
            originalEntry: $multiPosted,
            user: $this->admin,
            reversalDate: $this->entryDate(),
            reason: 'Koreksi dimensi program multi-baris'
        );

        $reversalLines = $reversal->lines()->orderBy('line_number')->get();
        $this->assertCount(4, $reversalLines);

        $totalDebit = '0.00';
        $totalCredit = '0.00';

        foreach ($sourceLinesBefore as $idx => $srcLine) {
            $revLine = $reversalLines[$idx];
            $this->assertSame($srcLine->line_number, $revLine->line_number);
            $this->assertSame((int) $srcLine->account_id, (int) $revLine->account_id);
            $this->assertSame($srcLine->credit, $revLine->debit);
            $this->assertSame($srcLine->debit, $revLine->credit);
            $this->assertSame($srcLine->program_id, $revLine->program_id);
            $this->assertSame($srcLine->bank_account_id, $revLine->bank_account_id);
            $this->assertSame($srcLine->counterparty_id, $revLine->counterparty_id);
            $this->assertSame($srcLine->fund_id, $revLine->fund_id);
            $this->assertSame($srcLine->receivable_id, $revLine->receivable_id);

            $totalDebit = bcadd($totalDebit, $revLine->debit, 2);
            $totalCredit = bcadd($totalCredit, $revLine->credit, 2);
        }

        // Exact BCMath Debit == Credit balance on reversal
        $this->assertSame('400000.00', $totalDebit);
        $this->assertSame('400000.00', $totalCredit);

        // Explicit per-line program_id assertions
        $this->assertSame($programA->id, (int) $reversalLines[0]->program_id);
        $this->assertSame($programB->id, (int) $reversalLines[1]->program_id);
        $this->assertSame($programA->id, (int) $reversalLines[2]->program_id);
        $this->assertNull($reversalLines[3]->program_id);

        // Source journal remains intact and linked; audit log recorded
        $multiPosted->refresh();
        $this->assertSame(JournalEntry::STATUS_REVERSED, $multiPosted->status);
        $this->assertSame($reversal->id, (int) $multiPosted->reversed_entry_id);
        $this->assertSame($multiPosted->id, (int) $reversal->reversed_entry_id);
        $this->assertSame(
            $sourceLinesBefore->pluck('program_id')->all(),
            $multiPosted->lines()->orderBy('line_number')->pluck('program_id')->all()
        );

        $audit = AuditLog::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('action', 'JOURNAL_REVERSED')
            ->where('model_id', $multiPosted->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->admin->id, (int) $audit->user_id);

        // 2. Source journal without any program_id preserves NULL on all reversal lines
        $nullDraft = $this->postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->entryDate(),
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Jurnal tanpa program_id',
            'lines' => [
                ['account_id' => $this->acc5100->id, 'debit' => '75000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc1110->id, 'debit' => '0.00', 'credit' => '75000.00'],
            ],
        ], $this->operator);
        $nullPosted = $this->postingService->post($nullDraft, $this->approver);
        $nullReversal = $this->postingService->reverse($nullPosted, $this->admin, $this->entryDate(), 'Reversal tanpa program');

        foreach ($nullReversal->lines as $line) {
            $this->assertNull($line->program_id);
        }
    }
}
