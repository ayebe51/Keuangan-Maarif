<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Exceptions\FundGlDiscrepancyException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Fund\Services\FundReturnService;
use App\Domain\Fund\Services\FundService;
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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FundReconciliationAndPositionTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $operatorA;

    private User $approverA;

    private User $viewerA;

    private User $auditorA;

    private User $noPermUserA;

    private User $adminB;

    private Account $acc1110;

    private Account $acc2110;

    private Account $acc2120;

    private Account $acc4100;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private Counterparty $fk2mi;

    private FiscalPeriod $periodA;

    private Program $programModul;

    private Fund $fundModul;

    private Fund $fundAsas;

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
            'code' => 'ORG-P97-B',
            'name' => 'Organisasi P9.7 B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->adminA = $this->createUser('admin-p97@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUser('operator-p97@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p97@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('viewer-p97@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->auditorA = $this->createUser('auditor-p97@test.org', Role::AUDITOR, $this->orgA->id);
        $this->noPermUserA = User::create([
            'name' => 'No Perm User',
            'email' => 'noperm-p97@test.org',
            'password' => bcrypt('password123'),
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        $this->adminB = $this->createUser('admin-p97-b@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);

        $this->acc1110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1110')->firstOrFail();
        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2110')->firstOrFail();
        $this->acc2120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2120')->firstOrFail();
        $this->acc4100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->periodA = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();

        $this->fk2mi = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'FK2MI-BANTARSARI',
            'role' => Counterparty::ROLE_PAYEE,
            'name' => 'FK2MI Bantarsari',
            'is_active' => true,
        ]);

        $this->programModul = Program::create([
            'organization_id' => $this->orgA->id,
            'code' => 'PROG-MODUL-2526',
            'name' => 'Program Operasional Modul 2025/2026',
            'is_active' => true,
        ]);

        $fundService = app(FundService::class);

        $this->fundModul = $fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'MODUL-II-2526',
            'name' => 'Alokasi Ops Modul II 2025/2026',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc2110->id,
            'program_id' => $this->programModul->id,
            'academic_year' => '2025/2026',
            'legacy_code' => '2216',
        ], $this->adminA);

        $this->fundAsas = $fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'ASAS-GENAP-2526',
            'name' => 'Alokasi ASAS Genap 2025/2026',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc2120->id,
            'academic_year' => '2025/2026',
        ], $this->adminA);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_fund_gl_reconciliation_balances_across_full_lifecycle_and_historical_as_of_date(): void
    {
        $allocService = app(FundAllocationService::class);
        $commitService = app(FundCommitmentService::class);
        $realizeService = app(FundRealizationService::class);
        $returnService = app(FundReturnService::class);

        // 1. Allocate Rp 25M to fundModul (2110, giro304) on 2026-03-05
        $allocModul = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '25000000.00',
            'description' => 'Alokasi Ops Modul II',
        ], $this->operatorA);
        $allocService->submit($allocModul->id, $this->operatorA);
        $allocModul = $allocService->approveAndPost($allocModul->id, $this->approverA);

        // 2. Allocate Rp 10M to fundAsas (2120, giro308) on 2026-03-08
        $allocAsas = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAsas->id,
            'allocation_date' => '2026-03-08',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro308->id,
            'allocated_amount' => '10000000.00',
            'description' => 'Alokasi ASAS Genap',
        ], $this->operatorA);
        $allocService->submit($allocAsas->id, $this->operatorA);
        $allocAsas = $allocService->approveAndPost($allocAsas->id, $this->approverA);

        // 3. Commit Rp 6.069.000 on 2026-03-10 (non-GL) & Realize on 2026-03-12
        $cmt = $commitService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocModul->id,
            'commitment_date' => '2026-03-10',
            'counterparty_id' => $this->fk2mi->id,
            'committed_amount' => '6069000.00',
            'description' => 'Komitmen FK2MI Bantarsari',
        ], $this->operatorA);
        $cmt = $commitService->approve($cmt->id, $this->approverA);

        $frlModul = $realizeService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocModul->id,
            'fund_commitment_id' => $cmt->id,
            'from_committed' => true,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'counterparty_id' => $this->fk2mi->id,
            'amount' => '6069000.00',
            'description' => 'Realisasi FK2MI Bantarsari',
        ], $this->operatorA);
        $realizeService->submit($frlModul->id, $this->operatorA);
        $frlModul = $realizeService->approveAndPost($frlModul->id, $this->approverA);

        // 4. Direct Realization Rp 2.500.000 on fundAsas on 2026-03-15
        $frlAsas = $realizeService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocAsas->id,
            'from_committed' => false,
            'realization_date' => '2026-03-15',
            'bank_account_id' => $this->giro308->id,
            'amount' => '2500000.00',
            'description' => 'Realisasi ASAS Tahap 1',
        ], $this->operatorA);
        $realizeService->submit($frlAsas->id, $this->operatorA);
        $realizeService->approveAndPost($frlAsas->id, $this->approverA);

        // 5. Return LPJ sisa dana Rp 1.069.000 on 2026-03-20 -> fundModul net = Rp 20.000.000,00
        $frt = $returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $frlModul->id,
            'return_date' => '2026-03-20',
            'bank_account_id' => $this->giro304->id,
            'amount' => '1069000.00',
            'reason' => 'LPJ Sisa Dana Modul II',
        ], $this->operatorA);
        $returnService->submit($frt->id, $this->operatorA);
        $returnService->approveAndPost($frt->id, $this->approverA);

        // Current full reconciliation via API
        Sanctum::actingAs($this->auditorA);
        $res = $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson('/api/v1/reports/fund-gl-reconciliation');

        $res->assertStatus(200)
            ->assertJsonPath('reconciliation_status', 'BALANCED')
            ->assertJsonPath('summary.total_gl_control_balance', '27500000.00')
            ->assertJsonPath('summary.total_fund_subledger_balance', '27500000.00')
            ->assertJsonPath('summary.total_cached_allocation_balance', '27500000.00')
            ->assertJsonPath('summary.total_discrepancy', '0.00')
            ->assertJsonPath('summary.is_balanced', true)
            ->assertJsonCount(0, 'exceptions');

        // Historical point-in-time reconciliation as_of_date=2026-03-12 (before 2026-03-15 realization & 2026-03-20 return)
        // fundModul = 25M - 6.069M = 18.931M; fundAsas = 10M; total = 28.931M
        $histRes = $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson('/api/v1/reports/fund-gl-reconciliation?as_of_date=2026-03-12');

        $histRes->assertStatus(200)
            ->assertJsonPath('reconciliation_status', 'BALANCED')
            ->assertJsonPath('summary.total_gl_control_balance', '28931000.00')
            ->assertJsonPath('summary.total_fund_subledger_balance', '28931000.00')
            ->assertJsonPath('summary.total_discrepancy', '0.00')
            ->assertJsonPath('summary.is_balanced', true);

        // Period close MUST succeed cleanly when balanced
        $closed = app(FiscalPeriodService::class)->closePeriod($this->periodA, $this->adminA);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $closed->status);
    }

    public function test_period_close_is_blocked_on_one_cent_fund_gl_discrepancy_rsk_f09_f16(): void
    {
        $allocService = app(FundAllocationService::class);
        $alloc = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '10000000.00',
            'description' => 'Alokasi Uji Selisih 1 Sen',
        ], $this->operatorA);
        $allocService->submit($alloc->id, $this->operatorA);
        $allocService->approveAndPost($alloc->id, $this->approverA);

        // Inject rogue Rp 0.01 GL posting to 2110 directly via JournalPostingService (bypassing FundSubledgerService)
        $postingService = app(JournalPostingService::class);
        $rogueDraft = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-18',
            'entry_type' => 'adjustment',
            'description' => 'Rogue unattributed 2110 posting Rp 0.01',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => '0.01', 'credit' => '0.00'],
                ['account_id' => $this->acc2110->id, 'debit' => '0.00', 'credit' => '0.01'],
            ],
        ], $this->operatorA);
        $postingService->post($rogueDraft, $this->approverA);

        Sanctum::actingAs($this->auditorA);
        $res = $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson('/api/v1/reports/fund-gl-reconciliation');

        $res->assertStatus(200)
            ->assertJsonPath('reconciliation_status', 'DISCREPANCY_DETECTED')
            ->assertJsonPath('summary.total_gl_control_balance', '10000000.01')
            ->assertJsonPath('summary.total_fund_subledger_balance', '10000000.00')
            ->assertJsonPath('summary.total_discrepancy', '0.01')
            ->assertJsonPath('summary.is_balanced', false);

        $exceptionCodes = collect($res->json('exceptions'))->pluck('code')->all();
        $this->assertContains('FUND_SUBLEDGER_GL_VARIANCE', $exceptionCodes);
        $this->assertContains('UNATTRIBUTED_FUND_GL_POSTING', $exceptionCodes);

        // Period close MUST be blocked with FundGlDiscrepancyException
        try {
            app(FiscalPeriodService::class)->closePeriod($this->periodA, $this->adminA);
            $this->fail('Expected FundGlDiscrepancyException to block period close.');
        } catch (FundGlDiscrepancyException $e) {
            $this->assertStringContainsString('0.01', $e->getMessage());
            $this->assertSame('DISCREPANCY_DETECTED', $e->reconciliationReport['reconciliation_status'] ?? null);
        }

        // Period MUST remain OPEN and audit log MUST record PERIOD_CLOSE_BLOCKED_FUND_DISCREPANCY
        $this->periodA->refresh();
        $this->assertSame(FiscalPeriod::STATUS_OPEN, $this->periodA->status);
        $this->assertTrue(
            AuditLog::withoutGlobalScopes()
                ->where('organization_id', $this->orgA->id)
                ->where('action', 'PERIOD_CLOSE_BLOCKED_FUND_DISCREPANCY')
                ->exists()
        );
    }

    public function test_direct_manual_journal_api_blocks_fund_control_accounts_ad_f05(): void
    {
        Sanctum::actingAs($this->adminA);

        // Attempt direct manual journal touching 2110 -> HTTP 422 DIRECT_FUND_CONTROL_ACCOUNT_POSTING_BLOCKED
        $blocked = $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->postJson('/api/v1/journal-entries', [
                'entry_date' => '2026-03-10',
                'entry_type' => 'adjustment',
                'description' => 'Bypass manual ke 2110',
                'lines' => [
                    ['account_id' => $this->acc1110->id, 'debit' => 500000, 'credit' => 0],
                    ['account_id' => $this->acc2110->id, 'debit' => 0, 'credit' => 500000],
                ],
            ]);

        $blocked->assertStatus(422)
            ->assertJsonPath('error', 'DIRECT_FUND_CONTROL_ACCOUNT_POSTING_BLOCKED')
            ->assertJsonPath('account_code', '2110');

        // Normal non-fund manual journal (1110 / 4100) still succeeds with HTTP 201
        $allowed = $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->postJson('/api/v1/journal-entries', [
                'entry_date' => '2026-03-10',
                'entry_type' => 'receipt',
                'description' => 'Penerimaan biasa bukan akun 21xx',
                'lines' => [
                    ['account_id' => $this->acc1110->id, 'debit' => 500000, 'credit' => 0],
                    ['account_id' => $this->acc4100->id, 'debit' => 0, 'credit' => 500000],
                ],
            ]);

        $allowed->assertStatus(201);
    }

    public function test_dimensional_fund_position_ties_out_100_percent_for_rincian_kas_riil(): void
    {
        $allocService = app(FundAllocationService::class);
        $commitService = app(FundCommitmentService::class);
        $realizeService = app(FundRealizationService::class);

        // Fund Modul (Program PROG-MODUL-2526) on giro304: +20M, -6M disbursed, 4M active commitment -> GL=14M, Avail=10M
        $allocModul = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '20000000.00',
            'description' => 'Alokasi Modul II Giro 304',
        ], $this->operatorA);
        $allocService->submit($allocModul->id, $this->operatorA);
        $allocModul = $allocService->approveAndPost($allocModul->id, $this->approverA);

        $frl = $realizeService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocModul->id,
            'from_committed' => false,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'amount' => '6000000.00',
            'description' => 'Pencairan Modul II',
        ], $this->operatorA);
        $realizeService->submit($frl->id, $this->operatorA);
        $realizeService->approveAndPost($frl->id, $this->approverA);

        $cmt = $commitService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocModul->id,
            'commitment_date' => '2026-03-14',
            'committed_amount' => '4000000.00',
            'description' => 'Komitmen Modul II Tahap 2',
        ], $this->operatorA);
        $commitService->approve($cmt->id, $this->approverA);

        // Fund ASAS on giro308: +10M -> GL=10M, Avail=10M
        $allocAsas = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAsas->id,
            'allocation_date' => '2026-03-08',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro308->id,
            'allocated_amount' => '10000000.00',
            'description' => 'Alokasi ASAS Giro 308',
        ], $this->operatorA);
        $allocService->submit($allocAsas->id, $this->operatorA);
        $allocService->approveAndPost($allocAsas->id, $this->approverA);

        Sanctum::actingAs($this->viewerA);
        $res = $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson('/api/v1/reports/fund-position');

        $res->assertStatus(200)
            ->assertJsonPath('totals.allocated', '30000000.00')
            ->assertJsonPath('totals.disbursed', '6000000.00')
            ->assertJsonPath('totals.returned', '0.00')
            ->assertJsonPath('totals.net_realized', '6000000.00')
            ->assertJsonPath('totals.committed', '4000000.00')
            ->assertJsonPath('totals.gl_carrying_balance', '24000000.00')
            ->assertJsonPath('totals.available_balance', '20000000.00');

        $data = $res->json();

        // Exact mathematical tie-out across ALL 4 dimensional views
        $sumByFund = '0.00';
        foreach ($data['by_fund'] as $row) {
            $sumByFund = bcadd($sumByFund, (string) $row['gl_carrying_balance'], 2);
        }
        $sumByBank = '0.00';
        foreach ($data['by_bank_account'] as $row) {
            $sumByBank = bcadd($sumByBank, (string) $row['net_fund_balance'], 2);
        }
        $sumMatrix = '0.00';
        foreach ($data['fund_x_bank_matrix'] as $row) {
            $sumMatrix = bcadd($sumMatrix, (string) $row['net_balance'], 2);
        }
        $sumByProgram = '0.00';
        foreach ($data['by_program'] as $row) {
            $sumByProgram = bcadd($sumByProgram, (string) $row['gl_carrying_balance'], 2);
        }

        $this->assertSame('24000000.00', $sumByFund);
        $this->assertSame('24000000.00', $sumByBank);
        $this->assertSame('24000000.00', $sumMatrix);
        $this->assertSame('24000000.00', $sumByProgram);

        // Filter by program_id returns only fundModul (14M GL, 10M available)
        $progRes = $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson("/api/v1/reports/fund-position?program_id={$this->programModul->id}");

        $progRes->assertStatus(200)
            ->assertJsonPath('totals.gl_carrying_balance', '14000000.00')
            ->assertJsonPath('totals.available_balance', '10000000.00')
            ->assertJsonCount(1, 'by_fund');

        // Filter by bank_account_id=giro308 returns only 10M
        $bankRes = $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson("/api/v1/reports/fund-position?bank_account_id={$this->giro308->id}");

        $bankRes->assertStatus(200)
            ->assertJsonPath('totals.gl_carrying_balance', '10000000.00');
    }

    public function test_fund_closure_blocks_active_balance_and_succeeds_when_zeroed_rsk_f20(): void
    {
        $allocService = app(FundAllocationService::class);
        $realizeService = app(FundRealizationService::class);

        $alloc = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAsas->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro308->id,
            'allocated_amount' => '5000000.00',
            'description' => 'Alokasi ASAS Tutup',
        ], $this->operatorA);
        $allocService->submit($alloc->id, $this->operatorA);
        $alloc = $allocService->approveAndPost($alloc->id, $this->approverA);

        Sanctum::actingAs($this->adminA);

        // Closing while available=5M MUST fail with HTTP 422 FUND_HAS_ACTIVE_BALANCE
        $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->postJson("/api/v1/funds/{$this->fundAsas->id}/close", [
                'reason' => 'Coba tutup saat masih bersaldo',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'FUND_HAS_ACTIVE_BALANCE');

        // Realize full Rp 5M so available=0.00, committed=0.00
        $frl = $realizeService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-15',
            'bank_account_id' => $this->giro308->id,
            'amount' => '5000000.00',
            'description' => 'Pencairan penuh ASAS',
        ], $this->operatorA);
        $realizeService->submit($frl->id, $this->operatorA);
        $realizeService->approveAndPost($frl->id, $this->approverA);

        // Now closure succeeds cleanly
        $closeRes = $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->postJson("/api/v1/funds/{$this->fundAsas->id}/close", [
                'reason' => 'Kegiatan ASAS selesai 100% dan seluruh dana telah dicairkan.',
            ]);

        $closeRes->assertStatus(200)
            ->assertJsonPath('data.status', Fund::STATUS_COMPLETED)
            ->assertJsonPath('data.closed_by', $this->adminA->id);

        // Reconciliation remains 100% BALANCED
        $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson('/api/v1/reports/fund-gl-reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('reconciliation_status', 'BALANCED')
            ->assertJsonPath('summary.total_discrepancy', '0.00');
    }

    public function test_fund_reports_enforce_rbac_and_tenant_isolation(): void
    {
        // User with zero permissions denied 403
        Sanctum::actingAs($this->noPermUserA);
        $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson('/api/v1/reports/fund-gl-reconciliation')
            ->assertStatus(403);
        $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson('/api/v1/reports/fund-position')
            ->assertStatus(403);

        // Org B admin sees 0.00 balance (strict tenant isolation)
        Sanctum::actingAs($this->adminB);
        $this->withHeaders(['X-Organization-Id' => (string) $this->orgB->id])
            ->getJson('/api/v1/reports/fund-gl-reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('organization_id', $this->orgB->id)
            ->assertJsonPath('summary.total_gl_control_balance', '0.00');

        $this->withHeaders(['X-Organization-Id' => (string) $this->orgB->id])
            ->getJson('/api/v1/reports/fund-position')
            ->assertStatus(200)
            ->assertJsonPath('organization_id', $this->orgB->id)
            ->assertJsonPath('totals.gl_carrying_balance', '0.00');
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
