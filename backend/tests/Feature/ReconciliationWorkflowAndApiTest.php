<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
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
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReconciliationWorkflowAndApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $adminA;

    private User $reconcilerA;

    private User $approverA;

    private User $superAdmin;

    private Account $acc1120;

    private Account $acc4100;

    private BankAccount $giro308;

    private FiscalPeriod $periodMar;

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
        $this->adminA = $this->createUser('admin-p106@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->reconcilerA = $this->createUser('reconciler-p106@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p106@test.org', Role::APPROVER, $this->orgA->id);
        $this->superAdmin = $this->createUser('super-p106@test.org', Role::SUPER_ADMIN, $this->orgA->id);

        $this->acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->acc4100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

        $this->journalPostingService = app(JournalPostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_end_to_end_api_reconciliation_lifecycle_immutability_and_reopen_guards(): void
    {
        $btx1 = $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '852000.00', 'SETORAN MI DARWATA', 'REF-P106-01');
        $this->postBankDebitJournal('2026-03-10', '852000.00', 'REF-P106-01', 'Penerimaan MI Darwata');
        $btxFee = $this->createBankRow($this->giro308, '2026-03-31', BankTransactionDirection::OUT, '5539.00', 'BIAYA ADM GIRO BRI');

        $headersReconciler = ['X-Organization-Id' => (string) $this->orgA->id];

        // 1. Create session via REST API with Idempotency-Key
        $createRes = $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders(array_merge($headersReconciler, ['Idempotency-Key' => 'idem-p106-001']))
            ->postJson('/api/v1/reconciliations', [
                'bank_account_id' => $this->giro308->id,
                'fiscal_period_id' => $this->periodMar->id,
                'reconciliation_date' => '2026-03-31',
                'statement_opening_balance' => '0.00',
                'notes' => 'Rekonsiliasi Maret API E2E',
            ]);
        $createRes->assertStatus(201);
        $recId = (int) $createRes->json('data.id');

        // Replay with same Idempotency-Key returns same ID cleanly
        $replayRes = $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders(array_merge($headersReconciler, ['Idempotency-Key' => 'idem-p106-001']))
            ->postJson('/api/v1/reconciliations', [
                'bank_account_id' => $this->giro308->id,
                'fiscal_period_id' => $this->periodMar->id,
            ]);
        $replayRes->assertStatus(201);
        $this->assertSame($recId, (int) $replayRes->json('data.id'));

        // 2. Run auto-match via API (matches L1 852,000, leaves 5,539 unexplained)
        $autoRes = $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/auto-match");
        $autoRes->assertStatus(200)
            ->assertJsonPath('data.l1_matched_count', 1)
            ->assertJsonPath('data.unexplained_difference', '-5539.00');

        // 3. Submitting while unexplained_difference != 0.00 is blocked -> 422 RECONCILIATION_IMBALANCE
        $badSubmit = $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/submit");
        $badSubmit->assertStatus(422)
            ->assertJsonPath('error', 'RECONCILIATION_IMBALANCE');

        // 4. Add bank_fee_unrecorded exception (pending_approval) -> submit blocked due to pending exception
        $excRes = $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/exceptions", [
                'item_type' => ReconciliationItemType::BANK_FEE_UNRECORDED->value,
                'bank_transaction_id' => $btxFee->id,
                'evidence' => 'Potongan biaya administrasi giro BRI 31 Maret 2026 Rp 5.539',
            ]);
        $excRes->assertStatus(201);
        $excItemId = (int) $excRes->json('data.id');

        $pendingSubmit = $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/submit");
        $pendingSubmit->assertStatus(422)
            ->assertJsonPath('error', 'INVALID_RECONCILIATION_WORKFLOW');

        // 5. Approver posts adjustment journal via API -> balances unexplained_difference = 0.00!
        $adjRes = $this->actingAs($this->approverA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/exceptions/{$excItemId}/post-adjustment");
        $adjRes->assertStatus(200)
            ->assertJsonPath('data.match_status', 'matched')
            ->assertJsonPath('data.item_type', 'matched_pair');

        // 6. Reconciler submits -> PENDING_APPROVAL
        $submitRes = $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/submit");
        $submitRes->assertStatus(200)
            ->assertJsonPath('data.status', Reconciliation::STATUS_PENDING_APPROVAL);

        // 7. Reject workflow test: Approver rejects -> REJECTED -> Reconciler re-submits -> PENDING_APPROVAL
        $rejectRes = $this->actingAs($this->approverA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/reject", [
                'reason' => 'Mohon lampirkan catatan tambahan pada deskripsi sesi',
            ]);
        $rejectRes->assertStatus(200)
            ->assertJsonPath('data.status', Reconciliation::STATUS_REJECTED);

        $resubmitRes = $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/submit");
        $resubmitRes->assertStatus(200)
            ->assertJsonPath('data.status', Reconciliation::STATUS_PENDING_APPROVAL);

        // 8. Finalize by Approver -> COMPLETED & immutable
        $approveRes = $this->actingAs($this->approverA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/approve");
        $approveRes->assertStatus(200)
            ->assertJsonPath('data.status', Reconciliation::STATUS_COMPLETED)
            ->assertJsonPath('data.unexplained_difference', '0.00');

        $this->assertSame(BankReconciliationStatus::RECONCILED, $btx1->fresh()->reconciliation_status);
        $this->assertSame(BankReconciliationStatus::RECONCILED, $btxFee->fresh()->reconciliation_status);

        // Immutability check on COMPLETED session -> HTTP 403 IMMUTABLE_RECONCILIATION_VIOLATION
        $mutRes = $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/auto-match");
        $mutRes->assertStatus(403)
            ->assertJsonPath('error', 'IMMUTABLE_RECONCILIATION_VIOLATION');

        // Reopen on OPEN fiscal period requires >= 10 chars reason -> IN_PROGRESS, downgrades RECONCILED -> MATCHED
        $shortReopen = $this->actingAs($this->approverA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/reopen", ['reason' => 'kurang']);
        $shortReopen->assertStatus(422)
            ->assertJsonPath('error', 'INVALID_RECONCILIATION_WORKFLOW');

        $reopenRes = $this->actingAs($this->approverA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/reopen", [
                'reason' => 'Perlu verifikasi tambahan lampiran bukti transfer giro 308',
            ]);
        $reopenRes->assertStatus(200)
            ->assertJsonPath('data.status', Reconciliation::STATUS_IN_PROGRESS);
        $this->assertSame(BankReconciliationStatus::MATCHED, $btx1->fresh()->reconciliation_status);

        // Re-submit & re-finalize cleanly
        $this->actingAs($this->reconcilerA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/submit")
            ->assertStatus(200);
        $this->actingAs($this->approverA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/approve")
            ->assertStatus(200);

        // Reopen on CLOSED fiscal period MUST fail (RSK-R18 -> HTTP 422 CLOSED_FISCAL_PERIOD)
        DB::table('fiscal_periods')->where('id', $this->periodMar->id)->update(['status' => FiscalPeriod::STATUS_CLOSED]);
        $closedReopen = $this->actingAs($this->approverA, 'sanctum')
            ->withHeaders($headersReconciler)
            ->postJson("/api/v1/reconciliations/{$recId}/reopen", [
                'reason' => 'Percobaan reopen setelah periode fiskal ditutup',
            ]);
        $closedReopen->assertStatus(422)
            ->assertJsonPath('error', 'CLOSED_FISCAL_PERIOD');
    }

    public function test_strict_maker_checker_blocks_super_admin_self_approval_and_self_rejection(): void
    {
        $sessionService = app(ReconciliationSessionService::class);
        $recon = $sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
        ], $this->superAdmin);

        $sessionService->submit($recon->id, $this->superAdmin);

        $headers = ['X-Organization-Id' => (string) $this->orgA->id];

        // Even SuperAdmin CANNOT self-approve their own created/submitted session (DEC-002 -> HTTP 403)
        $selfApprove = $this->actingAs($this->superAdmin, 'sanctum')
            ->withHeaders($headers)
            ->postJson("/api/v1/reconciliations/{$recon->id}/approve");
        $selfApprove->assertStatus(403)
            ->assertJsonPath('error', 'RECONCILIATION_SELF_APPROVAL_VIOLATION');

        // Distinct Reconciler submits vs SuperAdmin cannot reject/approve own created session either
        $selfReject = $this->actingAs($this->superAdmin, 'sanctum')
            ->withHeaders($headers)
            ->postJson("/api/v1/reconciliations/{$recon->id}/reject", [
                'reason' => 'Coba tolak sesi buatan sendiri',
            ]);
        $selfReject->assertStatus(403)
            ->assertJsonPath('error', 'RECONCILIATION_SELF_APPROVAL_VIOLATION');

        // Distinct Approver succeeds cleanly
        $okApprove = $this->actingAs($this->approverA, 'sanctum')
            ->withHeaders($headers)
            ->postJson("/api/v1/reconciliations/{$recon->id}/approve");
        $okApprove->assertStatus(200)
            ->assertJsonPath('data.status', Reconciliation::STATUS_COMPLETED);
    }

    private function createBankRow(
        BankAccount $bank,
        string $date,
        BankTransactionDirection $dir,
        string $amount,
        string $desc,
        ?string $ref = null
    ): BankTransaction {
        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $bank->id,
            'filename' => 'p106-'.uniqid().'.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('p106-file-', true)),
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
            'fingerprint' => hash('sha256', uniqid('p106-btx-', true)),
        ]);
    }

    private function postBankDebitJournal(string $date, string $amount, string $ref, string $desc): void
    {
        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => $date,
            'entry_type' => 'receipt',
            'reference' => $ref,
            'description' => $desc,
            'lines' => [
                ['account_id' => $this->acc1120->id, 'debit' => $amount, 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => $amount],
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
