<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundLedgerEventType;
use App\Domain\Fund\Enums\FundMatchStatus;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundCommitment;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Models\FundReturn;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundBankMatchingService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Fund\Services\FundPositionService;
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
use Tests\TestCase;

/**
 * Phase 9 Golden Gate Test Suite (Subphase P9.8).
 *
 * Verifies all 10 canonical end-to-end accounting scenarios defined in
 * docs/phase_9/PHASE_9_ACCOUNTING_DESIGN.md Section 3 with exact Rp 0.00
 * Fund Subledger-to-GL tie-out on every scenario.
 */
class GoldenGateFundTestSuiteTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $operator;

    private User $approver;

    private Account $acc1130;

    private Account $acc2110;

    private Account $acc2120;

    private Account $acc3100;

    private Account $acc3200;

    private BankAccount $giro304;

    private BankAccount $giro308;

    private Counterparty $fk2miBantarsari;

    private Counterparty $fk2miKroya;

    private FiscalPeriod $period;

    private Program $programModul;

    private Fund $fundModul;

    private Fund $fundAsas;

    private Fund $fundRamadhan;

    private FundAllocationService $allocationService;

    private FundCommitmentService $commitmentService;

    private FundRealizationService $realizationService;

    private FundReturnService $returnService;

    private FundBankMatchingService $bankMatchingService;

    private FundGlReconciliationService $reconciliationService;

    private FundPositionService $positionService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->admin = $this->createUser('gg9-admin@test.org', Role::ACCOUNTING_ADMIN, $this->org->id);
        $this->operator = $this->createUser('gg9-operator@test.org', Role::ACCOUNTING_OPERATOR, $this->org->id);
        $this->approver = $this->createUser('gg9-approver@test.org', Role::APPROVER, $this->org->id);

        $this->acc1130 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1130')->firstOrFail();
        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2110')->firstOrFail();
        $this->acc2120 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2120')->firstOrFail();
        $this->acc3100 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '3100')->firstOrFail();
        $this->acc3200 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '3200')->firstOrFail();

        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->period = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->org->id)->firstOrFail();

        $this->fk2miBantarsari = Counterparty::create([
            'organization_id' => $this->org->id,
            'code' => 'FK2MI-BANTARSARI',
            'role' => Counterparty::ROLE_PAYEE,
            'name' => 'FK2MI Bantarsari',
            'is_active' => true,
        ]);

        $this->fk2miKroya = Counterparty::create([
            'organization_id' => $this->org->id,
            'code' => 'FK2MI-KROYA',
            'role' => Counterparty::ROLE_PAYEE,
            'name' => 'FK2MI Kroya',
            'is_active' => true,
        ]);

        $this->programModul = Program::create([
            'organization_id' => $this->org->id,
            'code' => 'PROG-MODUL-II-2526',
            'name' => 'Operasional Modul II 2025/2026',
            'is_active' => true,
        ]);

        $fundService = app(FundService::class);
        $this->fundModul = $fundService->createFund([
            'organization_id' => $this->org->id,
            'code' => 'MODUL-II-2526',
            'name' => 'Alokasi Ops Modul II 2025/2026',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc2110->id,
            'program_id' => $this->programModul->id,
            'academic_year' => '2025/2026',
            'legacy_code' => '2216',
        ], $this->admin);

        $this->fundAsas = $fundService->createFund([
            'organization_id' => $this->org->id,
            'code' => 'ALOKASI-ASAS',
            'name' => 'Alokasi ASAS',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc2120->id,
            'academic_year' => '2025/2026',
        ], $this->admin);

        $this->fundRamadhan = Fund::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', 'DANA-RAMADHAN')
            ->firstOrFail();

        $this->allocationService = app(FundAllocationService::class);
        $this->commitmentService = app(FundCommitmentService::class);
        $this->realizationService = app(FundRealizationService::class);
        $this->returnService = app(FundReturnService::class);
        $this->bankMatchingService = app(FundBankMatchingService::class);
        $this->reconciliationService = app(FundGlReconciliationService::class);
        $this->positionService = app(FundPositionService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    /**
     * Scenario 1: Cash Receipt Allocation (Dr 1130 Giro 304 / Cr 2110 Ops Modul Rp 25.000.000,00).
     */
    public function test_scenario_01_cash_receipt_fund_allocation_end_to_end(): void
    {
        $draft = $this->allocationService->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '25000000.00',
            'description' => 'Skenario 1: Setoran Kas Terikat Ops Modul II',
        ], $this->operator);

        // Draft stage: 0 GL journals & 0 subledger entries
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count());
        $this->assertSame(0, FundLedgerEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count());

        $this->allocationService->submit($draft->id, $this->operator);
        $active = $this->allocationService->approveAndPost($draft->id, $this->approver);

        $this->assertSame(FundAllocation::STATUS_ACTIVE, $active->status);
        $this->assertSame('25000000.00', $active->available_amount);

        $je = JournalEntry::withoutGlobalScopes()->with('lines')->findOrFail($active->posted_journal_entry_id);
        $debit = $je->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $credit = $je->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);
        $this->assertSame($this->acc1130->id, (int) $debit->account_id);
        $this->assertSame($this->acc2110->id, (int) $credit->account_id);
        $this->assertSame('25000000.00', (string) $credit->credit);

        $this->assertBalancedReconciliation('25000000.00');
    }

    /**
     * Scenario 2: Internal Earmark Allocation (Dr 3200 Surplus / Cr 2110 Dana Ramadhan Rp 10.000.000,00).
     */
    public function test_scenario_02_internal_earmark_fund_allocation_end_to_end(): void
    {
        $draft = $this->allocationService->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $this->fundRamadhan->id,
            'allocation_date' => '2026-03-06',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'source_account_id' => $this->acc3200->id,
            'allocated_amount' => '10000000.00',
            'reference_document' => 'SK-012/LPM/2026',
            'description' => 'Skenario 2: Penyisihan Internal Dana Ramadhan 1447H',
        ], $this->operator);

        $this->allocationService->submit($draft->id, $this->operator);
        $active = $this->allocationService->approveAndPost($draft->id, $this->approver);

        $je = JournalEntry::withoutGlobalScopes()->with('lines')->findOrFail($active->posted_journal_entry_id);
        $debit = $je->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $credit = $je->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);
        $this->assertSame($this->acc3200->id, (int) $debit->account_id);
        $this->assertSame($this->fundRamadhan->account_id, (int) $credit->account_id);
        $this->assertSame('10000000.00', (string) $credit->credit);

        $this->assertBalancedReconciliation('10000000.00');
    }

    /**
     * Scenario 3: Opening Balance Allocation (Dr 3100 Ekuitas Awal / Cr 2120 Alokasi ASAS Rp 15.000.000,00).
     */
    public function test_scenario_03_opening_balance_fund_allocation_end_to_end(): void
    {
        $draft = $this->allocationService->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $this->fundAsas->id,
            'allocation_date' => '2026-03-01',
            'source_type' => FundAllocation::SOURCE_OPENING_BALANCE,
            'source_account_id' => $this->acc3100->id,
            'allocated_amount' => '15000000.00',
            'description' => 'Skenario 3: Saldo Awal Neraca Awal Alokasi ASAS',
        ], $this->operator);

        $this->allocationService->submit($draft->id, $this->operator);
        $active = $this->allocationService->approveAndPost($draft->id, $this->approver);

        $je = JournalEntry::withoutGlobalScopes()->with('lines')->findOrFail($active->posted_journal_entry_id);
        $debit = $je->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $credit = $je->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);
        $this->assertSame($this->acc3100->id, (int) $debit->account_id);
        $this->assertSame($this->acc2120->id, (int) $credit->account_id);
        $this->assertSame('15000000.00', (string) $credit->credit);

        $this->assertBalancedReconciliation('15000000.00');
    }

    /**
     * Scenario 4: Non-GL Fund Commitment Encumbrance (Rp 6.069.000,00 — 0 GL journals emitted).
     */
    public function test_scenario_04_non_gl_fund_commitment_locks_available_without_gl_entries(): void
    {
        $alloc = $this->createActiveCashAllocation($this->fundModul, $this->giro304, '25000000.00', '2026-03-05');
        $jeCountBefore = JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count();

        $cmt = $this->commitmentService->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $alloc->id,
            'commitment_date' => '2026-03-10',
            'counterparty_id' => $this->fk2miBantarsari->id,
            'committed_amount' => '6069000.00',
            'description' => 'Skenario 4: Komitmen FK2MI Bantarsari',
        ], $this->operator);
        $cmt = $this->commitmentService->approve($cmt->id, $this->approver);

        $this->assertSame(FundCommitment::STATUS_ACTIVE, $cmt->status);
        $this->assertSame($jeCountBefore, JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count());

        $alloc->refresh();
        $this->assertSame('6069000.00', (string) $alloc->committed_amount);
        $this->assertSame('18931000.00', $alloc->available_amount);

        $entry = FundLedgerEntry::withoutGlobalScopes()
            ->where('source_type', 'fund_commitment')
            ->where('source_id', $cmt->id)
            ->firstOrFail();
        $this->assertNull($entry->journal_entry_id);
        $this->assertSame('25000000.00', (string) $entry->running_gl_balance);
        $this->assertSame('18931000.00', (string) $entry->running_available_balance);

        $this->assertBalancedReconciliation('25000000.00');
    }

    /**
     * Scenario 5: Realization from Commitment — Canonical Workbook Maret 2026 FK2MI Bantarsari Rp 6.069.000,00.
     */
    public function test_scenario_05_realization_from_commitment_fk2mi_bantarsari_canonical_case(): void
    {
        $alloc = $this->createActiveCashAllocation($this->fundModul, $this->giro304, '25000000.00', '2026-03-05');

        $cmt = $this->commitmentService->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $alloc->id,
            'commitment_date' => '2026-03-10',
            'counterparty_id' => $this->fk2miBantarsari->id,
            'committed_amount' => '6069000.00',
            'description' => 'Proposal FK2MI Bantarsari',
        ], $this->operator);
        $cmt = $this->commitmentService->approve($cmt->id, $this->approver);

        $frl = $this->realizationService->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $alloc->id,
            'fund_commitment_id' => $cmt->id,
            'from_committed' => true,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'counterparty_id' => $this->fk2miBantarsari->id,
            'amount' => '6069000.00',
            'description' => 'Skenario 5: Penyaluran Alokasi Ops Modul II FK2MI Bantarsari',
        ], $this->operator);
        $this->realizationService->submit($frl->id, $this->operator);
        $posted = $this->realizationService->approveAndPost($frl->id, $this->approver);

        $cmt->refresh();
        $alloc->refresh();
        $this->assertSame(FundCommitment::STATUS_REALIZED, $cmt->status);
        $this->assertSame('0.00', (string) $alloc->committed_amount);
        $this->assertSame('6069000.00', (string) $alloc->disbursed_amount);
        $this->assertSame('18931000.00', $alloc->available_amount);

        $je = JournalEntry::withoutGlobalScopes()->with('lines')->findOrFail($posted->posted_journal_entry_id);
        $debit = $je->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $credit = $je->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);
        $this->assertSame($this->acc2110->id, (int) $debit->account_id);
        $this->assertSame($this->fundModul->id, (int) $debit->fund_id);
        $this->assertSame($this->fk2miBantarsari->id, (int) $debit->counterparty_id);
        $this->assertSame($this->acc1130->id, (int) $credit->account_id);
        $this->assertSame($this->giro304->id, (int) $credit->bank_account_id);

        $this->assertBalancedReconciliation('18931000.00');
    }

    /**
     * Scenario 6: Direct Realization without Commitment (FK2MI Kroya Rp 3.000.000,00).
     */
    public function test_scenario_06_direct_realization_without_commitment(): void
    {
        $alloc = $this->createActiveCashAllocation($this->fundModul, $this->giro304, '18931000.00', '2026-03-05');

        $frl = $this->realizationService->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-14',
            'bank_account_id' => $this->giro304->id,
            'counterparty_id' => $this->fk2miKroya->id,
            'amount' => '3000000.00',
            'description' => 'Skenario 6: Pencairan Langsung FK2MI Kroya',
        ], $this->operator);
        $this->realizationService->submit($frl->id, $this->operator);
        $this->realizationService->approveAndPost($frl->id, $this->approver);

        $alloc->refresh();
        $this->assertSame('3000000.00', (string) $alloc->disbursed_amount);
        $this->assertSame('15931000.00', $alloc->available_amount);

        $this->assertBalancedReconciliation('15931000.00');
    }

    /**
     * Scenario 7: Fund Return LPJ Sisa Dana + Return-then-Redisburse to Rp 0.00 (RSK-F04).
     */
    public function test_scenario_07_fund_return_lpj_and_return_then_redisburse_to_zero(): void
    {
        $alloc = $this->createActiveCashAllocation($this->fundModul, $this->giro304, '25000000.00', '2026-03-05');

        $frl1 = $this->postDirectRealization($alloc, '6069000.00', '2026-03-12', $this->fk2miBantarsari->id);
        $this->postDirectRealization($alloc, '3000000.00', '2026-03-14', $this->fk2miKroya->id);

        // Return LPJ Rp 569.000,00 against frl1 -> net_realized=8.500.000, available=16.500.000
        $ret = $this->returnService->createDraft([
            'organization_id' => $this->org->id,
            'fund_realization_id' => $frl1->id,
            'return_date' => '2026-03-20',
            'bank_account_id' => $this->giro304->id,
            'amount' => '569000.00',
            'reason' => 'Skenario 7: Pengembalian Sisa Dana LPJ FK2MI Bantarsari',
        ], $this->operator);
        $this->returnService->submit($ret->id, $this->operator);
        $postedRet = $this->returnService->approveAndPost($ret->id, $this->approver);

        $this->assertSame(FundReturn::STATUS_POSTED, $postedRet->status);
        $alloc->refresh();
        $this->assertSame('16500000.00', $alloc->available_amount);
        $this->assertBalancedReconciliation('16500000.00');

        // Redisburse full Rp 16.500.000,00 -> gross disbursed = 25.569.000 (> 25M), net = 25.000.000, available = 0.00!
        $this->postDirectRealization($alloc, '16500000.00', '2026-03-25', $this->fk2miKroya->id);

        $alloc->refresh();
        $this->assertSame('25569000.00', (string) $alloc->disbursed_amount);
        $this->assertSame('569000.00', (string) $alloc->returned_amount);
        $this->assertSame('0.00', $alloc->available_amount);
        $this->assertBalancedReconciliation('0.00');
    }

    /**
     * Scenario 8: Partial Commitment Realization + Release Unused Commitment (0 GL on release).
     */
    public function test_scenario_08_partial_commitment_realization_and_release_unused(): void
    {
        $alloc = $this->createActiveCashAllocation($this->fundModul, $this->giro304, '10000000.00', '2026-03-05');

        $cmt = $this->commitmentService->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $alloc->id,
            'commitment_date' => '2026-03-06',
            'committed_amount' => '4000000.00',
            'description' => 'Skenario 8: Komitmen Rp 4 Juta',
        ], $this->operator);
        $cmt = $this->commitmentService->approve($cmt->id, $this->approver);

        $frl = $this->realizationService->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $alloc->id,
            'fund_commitment_id' => $cmt->id,
            'from_committed' => true,
            'realization_date' => '2026-03-10',
            'bank_account_id' => $this->giro304->id,
            'amount' => '2500000.00',
            'description' => 'Realisasi Parsial Rp 2,5 Juta',
        ], $this->operator);
        $this->realizationService->submit($frl->id, $this->operator);
        $this->realizationService->approveAndPost($frl->id, $this->approver);

        $jeCountBeforeRelease = JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count();
        $released = $this->commitmentService->release($cmt->id, $this->approver, 'Sisa Rp 1,5 Juta tidak terpakai', null, '2026-03-18');

        $this->assertSame(FundCommitment::STATUS_RELEASED, $released->status);
        $this->assertSame('1500000.00', (string) $released->released_amount);
        $this->assertSame($jeCountBeforeRelease, JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count());

        $alloc->refresh();
        $this->assertSame('0.00', (string) $alloc->committed_amount);
        $this->assertSame('7500000.00', $alloc->available_amount);
        $this->assertBalancedReconciliation('7500000.00');
    }

    /**
     * Scenario 9: Safe Realization Reversal via JournalPostingService::reverse() & Append-Only Subledger.
     */
    public function test_scenario_09_realization_reversal_restores_gl_and_append_only_subledger(): void
    {
        $alloc = $this->createActiveCashAllocation($this->fundModul, $this->giro304, '10000000.00', '2026-03-05');
        $frl = $this->postDirectRealization($alloc, '3000000.00', '2026-03-14', $this->fk2miKroya->id);

        $reversed = $this->realizationService->reverse($frl->id, $this->admin, 'Salah pilih rekening bank', '2026-03-15');
        $this->assertSame(FundRealization::STATUS_REVERSED, $reversed->status);
        $this->assertNotNull($reversed->reversal_journal_entry_id);

        $alloc->refresh();
        $this->assertSame('0.00', (string) $alloc->disbursed_amount);
        $this->assertSame('10000000.00', $alloc->available_amount);

        // Append-only: both REALIZATION_POSTED and REALIZATION_REVERSED preserved in fund_ledger_entries
        $events = FundLedgerEntry::withoutGlobalScopes()
            ->where('source_type', 'fund_realization')
            ->where('source_id', $frl->id)
            ->orderBy('id')
            ->pluck('event_type')
            ->all();
        $this->assertSame([FundLedgerEventType::REALIZATION_POSTED, FundLedgerEventType::REALIZATION_REVERSED], $events);

        $this->assertBalancedReconciliation('10000000.00');
    }

    /**
     * Scenario 10: Automated Bank OUT Matching -> Auto-Post (Zero Spoofing) -> Dimensional Position -> Period Close.
     */
    public function test_scenario_10_automated_bank_out_auto_post_dimensional_position_and_period_close(): void
    {
        $alloc = $this->createActiveCashAllocation($this->fundModul, $this->giro304, '25000000.00', '2026-03-05');

        $rule = ClassificationRule::create([
            'organization_id' => $this->org->id,
            'name' => 'Golden Gate Auto-Post Modul II',
            'priority' => 10,
            'is_active' => true,
            'rule_type' => 'keyword',
            'direction' => 'OUT',
            'bank_account_id' => $this->giro304->id,
            'pattern' => 'ALOKASI OPS MODUL',
            'pattern_type' => 'contains',
            'transaction_type' => 'ALLOCATION_DISBURSEMENT',
            'target_account_id' => $this->acc2110->id,
            'fund_id' => $this->fundModul->id,
            'auto_post' => true,
            'confidence' => 1.00,
            'version' => 1,
            'created_by' => $this->operator->id,
            'approved_by' => $this->approver->id,
            'approved_at' => now(),
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
            'max_auto_post_amount' => '5000000.00',
        ]);

        $import = BankImport::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro304->id,
            'filename' => 'gg9-s10.xlsx',
            'format' => 'xlsx',
            'file_hash' => hash('sha256', 'gg9-s10-'.uniqid()),
            'status' => 'done',
            'imported_by' => $this->operator->id,
        ]);

        $bankTx = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro304->id,
            'bank_import_id' => $import->id,
            'transaction_date' => '2026-03-18',
            'value_date' => '2026-03-18',
            'direction' => BankTransactionDirection::OUT,
            'amount' => '2000000.00',
            'description' => "TRF ALOKASI OPS MODUL {$alloc->allocation_number}",
            'reference_number' => 'REF-GG9-S10',
            'fingerprint' => hash('sha256', 'gg9-s10-btx-'.uniqid()),
        ]);

        $bizTx = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'transaction_number' => 'BT-GG9-S10',
            'bank_transaction_id' => $bankTx->id,
            'fiscal_period_id' => $this->period->id,
            'transaction_date' => '2026-03-18',
            'value_date' => '2026-03-18',
            'transaction_type' => 'ALLOCATION_DISBURSEMENT',
            'direction' => 'OUT',
            'amount' => '2000000.00',
            'counterparty_id' => $this->fk2miBantarsari->id,
            'target_account_id' => $this->acc2110->id,
            'fund_id' => $this->fundModul->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'classification_method' => 'deterministic_rule',
            'classification_confidence' => 1.0,
            'auto_post_eligible' => true,
            'description' => "TRF ALOKASI OPS MODUL {$alloc->allocation_number}",
            'status' => 'draft',
            'rule_snapshot' => [
                'rule_id' => $rule->id,
                'version' => $rule->version,
                'approved_by' => $rule->approved_by,
            ],
        ]);

        $result = $this->bankMatchingService->matchAndAutoPost($bizTx, true, $this->operator);
        $this->assertSame(FundMatchStatus::EXACT_MATCH->value, $result['match_status']);
        $this->assertTrue($result['auto_posted']);

        $realization = FundRealization::withoutGlobalScopes()->findOrFail($result['fund_realization_id']);
        $this->assertNull($realization->approved_by);
        $this->assertSame($rule->id, (int) $realization->posted_by_rule_id);

        // Dimensional Position (Rincian Kas Riil) ties out 100% to Rp 23.000.000,00
        $pos = $this->positionService->getPosition($this->org->id, ['as_of_date' => '2026-03-31']);
        $this->assertSame('23000000.00', $pos['totals']['gl_carrying_balance']);
        $this->assertSame('23000000.00', $pos['totals']['available_balance']);

        $this->assertBalancedReconciliation('23000000.00');

        // Fiscal Period closes cleanly after full reconciliation
        $closed = app(FiscalPeriodService::class)->closePeriod($this->period, $this->admin);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $closed->status);
    }

    private function createActiveCashAllocation(Fund $fund, BankAccount $bank, string $amount, string $date): FundAllocation
    {
        $draft = $this->allocationService->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $fund->id,
            'allocation_date' => $date,
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $bank->id,
            'allocated_amount' => $amount,
            'description' => "Alokasi {$fund->code} {$date}",
        ], $this->operator);
        $this->allocationService->submit($draft->id, $this->operator);

        return $this->allocationService->approveAndPost($draft->id, $this->approver);
    }

    private function postDirectRealization(FundAllocation $alloc, string $amount, string $date, ?int $counterpartyId = null): FundRealization
    {
        $frl = $this->realizationService->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => $date,
            'bank_account_id' => $this->giro304->id,
            'counterparty_id' => $counterpartyId,
            'amount' => $amount,
            'description' => "Realisasi {$date} Rp {$amount}",
        ], $this->operator);
        $this->realizationService->submit($frl->id, $this->operator);

        return $this->realizationService->approveAndPost($frl->id, $this->approver);
    }

    private function assertBalancedReconciliation(string $expectedTotal): void
    {
        $recon = $this->reconciliationService->reconcile($this->org->id);
        $this->assertSame('BALANCED', $recon['reconciliation_status']);
        $this->assertTrue($recon['summary']['is_balanced']);
        $this->assertSame($expectedTotal, $recon['summary']['total_gl_control_balance']);
        $this->assertSame($expectedTotal, $recon['summary']['total_fund_subledger_balance']);
        $this->assertSame('0.00', $recon['summary']['total_discrepancy']);
        $this->assertEmpty($recon['exceptions']);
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
