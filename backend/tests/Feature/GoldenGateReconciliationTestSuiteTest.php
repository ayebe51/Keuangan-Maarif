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
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankRawSource;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\MatchLevel;
use App\Domain\Reconciliation\Enums\ReconciliationItemType;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Exceptions\BankReconciliationPeriodCloseException;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationMatchGroup;
use App\Domain\Reconciliation\Services\ReconciliationExceptionService;
use App\Domain\Reconciliation\Services\ReconciliationItemService;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationReportService;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 10 Golden Gate End-to-End Suite (10 Canonical Scenarios — PHASE_10_ACCOUNTING_DESIGN.md).
 */
class GoldenGateReconciliationTestSuiteTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $reconciler;

    private User $approver;

    private Account $acc1120;

    private Account $acc1130;

    private Account $acc1140;

    private Account $acc3100;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private BankAccount $tabungan538;

    private FiscalPeriod $periodFeb;

    private FiscalPeriod $periodMar;

    private Counterparty $miDarwata;

    private Counterparty $fk2miBantarsari;

    private JournalPostingService $journalPostingService;

    private ReconciliationSessionService $sessionService;

    private ReconciliationMatchingEngine $matchingEngine;

    private ReconciliationItemService $itemService;

    private ReconciliationExceptionService $exceptionService;

    private ReconciliationReportService $reportService;

    private FiscalPeriodService $fiscalPeriodService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        config()->set('reconciliation.require_completed_for_bank_mutations', false);

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->admin = $this->createUser('gg10-admin@test.org', Role::ACCOUNTING_ADMIN);
        $this->reconciler = $this->createUser('gg10-reconciler@test.org', Role::RECONCILER);
        $this->approver = $this->createUser('gg10-approver@test.org', Role::APPROVER);

        $this->acc1120 = $this->account('1120');
        $this->acc1130 = $this->account('1130');
        $this->acc1140 = $this->account('1140');
        $this->acc3100 = $this->account('3100');
        $this->acc4100 = $this->account('4100');
        $this->acc5100 = $this->account('5100');

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->tabungan538 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('account_number', '0106-01-000538-53-8')->firstOrFail();

        $this->periodFeb = FiscalPeriod::create([
            'organization_id' => $this->org->id,
            'code' => '2026-02',
            'name' => 'Februari 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-28',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => false,
        ]);
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2026-03')->firstOrFail();

        $this->miDarwata = Counterparty::create([
            'organization_id' => $this->org->id,
            'code' => 'MI-DARWATA-SB',
            'name' => 'MI Darwata Sindangbarang',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);
        $this->fk2miBantarsari = Counterparty::create([
            'organization_id' => $this->org->id,
            'code' => 'FK2MI-BANTARSARI',
            'name' => 'FK2MI Bantarsari',
            'role' => Counterparty::ROLE_INTERNAL,
            'is_active' => true,
        ]);

        $this->journalPostingService = app(JournalPostingService::class);
        $this->sessionService = app(ReconciliationSessionService::class);
        $this->matchingEngine = app(ReconciliationMatchingEngine::class);
        $this->itemService = app(ReconciliationItemService::class);
        $this->exceptionService = app(ReconciliationExceptionService::class);
        $this->reportService = app(ReconciliationReportService::class);
        $this->fiscalPeriodService = app(FiscalPeriodService::class);
    }

    protected function tearDown(): void
    {
        config()->set('reconciliation.require_completed_for_bank_mutations', false);
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_scenario_01_golden_baseline_bri_giro_308_exact_reconciliation(): void
    {
        // Opening balance 72,125,396.20 posted prior to period_start (2026-02-28)
        $this->seedOpeningBalance($this->giro308, $this->acc1120, '72125396.20');

        // Period IN = 9,077,695.00; Period OUT = 5,539.00 -> Ending = 81,197,552.20
        $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '9077695.00', 'SETORAN GIRO 308 MARET', 'REF-308-IN');
        $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-10', 'IN', '9077695.00', 'REF-308-IN', 'Penerimaan Giro 308');

        $this->createBankRow($this->giro308, '2026-03-31', BankTransactionDirection::OUT, '5539.00', 'BIAYA ADM GIRO 308', 'REF-308-OUT');
        $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-31', 'OUT', '5539.00', 'REF-308-OUT', 'Biaya Adm Giro 308');

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
            'statement_opening_balance' => '72125396.20',
            'statement_ending_balance' => '81197552.20',
        ], $this->reconciler);

        $this->assertSame('81197552.20', (string) $recon->bank_balance);
        $this->assertSame('81197552.20', (string) $recon->book_balance);
        $this->assertSame('0.00', (string) $recon->unexplained_difference);

        $auto = $this->matchingEngine->runAutoMatch($recon->id, $this->reconciler);
        $this->assertSame(2, $auto['l1_matched_count']);
        $this->assertSame('0.00', $auto['unexplained_difference']);

        $this->sessionService->submit($recon->id, $this->reconciler);
        $completed = $this->sessionService->approveAndFinalize($recon->id, $this->approver);

        $this->assertSame(Reconciliation::STATUS_COMPLETED, $completed->status);
        $this->assertSame('81197552.20', (string) $completed->bank_balance);
        $this->assertSame('81197552.20', (string) $completed->book_balance);
        $this->assertSame('0.00', (string) $completed->unexplained_difference);
    }

    public function test_scenario_02_golden_baseline_bri_giro_304_and_tabungan_538_concurrent_accounts(): void
    {
        // Giro 304 (1130): Opening 452,580,340.00 + 852,000.00 (MI Darwata) - 6,069,000.00 (FK2MI Bantarsari) = 447,363,340.00
        $this->seedOpeningBalance($this->giro304, $this->acc1130, '452580340.00');
        $this->createBankRow($this->giro304, '2026-03-12', BankTransactionDirection::IN, '852000.00', 'MI DARWATA SINDANGBARANG', 'REF-304-DARWATA', $this->miDarwata->id);
        $this->postBankJournal($this->giro304, $this->acc1130, '2026-03-12', 'IN', '852000.00', 'REF-304-DARWATA', 'Setoran MI Darwata', $this->miDarwata->id);

        $this->createBankRow($this->giro304, '2026-03-18', BankTransactionDirection::OUT, '6069000.00', 'FK2MI BANTARSARI', 'REF-304-FK2MI', $this->fk2miBantarsari->id);
        $this->postBankJournal($this->giro304, $this->acc1130, '2026-03-18', 'OUT', '6069000.00', 'REF-304-FK2MI', 'Pencairan FK2MI Bantarsari', $this->fk2miBantarsari->id);

        // Tabungan 538 (1140): Opening 680,000,000.00 + 1,256,927.80 = 681,256,927.80
        $this->seedOpeningBalance($this->tabungan538, $this->acc1140, '680000000.00');
        $this->createBankRow($this->tabungan538, '2026-03-20', BankTransactionDirection::IN, '1256927.80', 'SETORAN TABUNGAN 538', 'REF-538-IN');
        $this->postBankJournal($this->tabungan538, $this->acc1140, '2026-03-20', 'IN', '1256927.80', 'REF-538-IN', 'Penerimaan Tabungan 538');

        $recon304 = $this->sessionService->create([
            'bank_account_id' => $this->giro304->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
            'statement_opening_balance' => '452580340.00',
            'statement_ending_balance' => '447363340.00',
        ], $this->reconciler);

        $recon538 = $this->sessionService->create([
            'bank_account_id' => $this->tabungan538->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
            'statement_opening_balance' => '680000000.00',
            'statement_ending_balance' => '681256927.80',
        ], $this->reconciler);

        $this->assertSame(2, $this->matchingEngine->runAutoMatch($recon304->id, $this->reconciler)['l1_matched_count']);
        $this->assertSame(1, $this->matchingEngine->runAutoMatch($recon538->id, $this->reconciler)['l1_matched_count']);

        $this->sessionService->submit($recon304->id, $this->reconciler);
        $final304 = $this->sessionService->approveAndFinalize($recon304->id, $this->approver);
        $this->sessionService->submit($recon538->id, $this->reconciler);
        $final538 = $this->sessionService->approveAndFinalize($recon538->id, $this->approver);

        $this->assertSame('447363340.00', (string) $final304->bank_balance);
        $this->assertSame('681256927.80', (string) $final538->bank_balance);
        $this->assertSame(Reconciliation::STATUS_COMPLETED, $final304->status);
        $this->assertSame(Reconciliation::STATUS_COMPLETED, $final538->status);
    }

    public function test_scenario_03_l1_exact_auto_match_via_linked_business_transaction_and_raw_row(): void
    {
        $btx = $this->createBankRow($this->giro308, '2026-03-08', BankTransactionDirection::IN, '1750000.00', 'SPP MARET LINKED BT', null);
        $bizTx = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'transaction_number' => 'BT-2026-GG10-03',
            'bank_transaction_id' => $btx->id,
            'fiscal_period_id' => $this->periodMar->id,
            'transaction_date' => '2026-03-08',
            'value_date' => '2026-03-08',
            'transaction_type' => 'RECEIPT_SPP',
            'direction' => 'IN',
            'amount' => '1750000.00',
            'target_account_id' => $this->acc4100->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'description' => 'SPP Terhubung',
            'status' => 'posted',
        ]);
        $btx->business_transaction_id = $bizTx->id;
        $btx->save();

        $je = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-08', 'IN', '1750000.00', null, 'Jurnal BT Linked', null, $bizTx->id);
        $bizTx->posted_journal_entry_id = $je->id;
        $bizTx->save();

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconciler);

        $res = $this->matchingEngine->runAutoMatch($recon->id, $this->reconciler);
        $this->assertSame(1, $res['l1_matched_count']);

        $report = $this->reportService->generate($recon->id, $this->reconciler);
        $this->assertSame('1.0000', $report['matched_items'][0]['confidence_score']);
        $this->assertSame($je->entry_number, $report['matched_items'][0]['drill_down']['journal_entry']['entry_number']);
        $this->assertSame($bizTx->transaction_number, $report['matched_items'][0]['drill_down']['business_transaction']['transaction_number']);
        $this->assertNotNull($report['matched_items'][0]['drill_down']['raw_bank_row']);
    }

    public function test_scenario_04_l2_strong_date_window_suggestion_requires_human_confirmation(): void
    {
        // Bank statement 12 Mar vs Journal 10 Mar (2 days apart, same counterparty, NO ref) -> L2 SUGGESTED only
        $btx = $this->createBankRow($this->giro308, '2026-03-12', BankTransactionDirection::IN, '2200000.00', 'SETORAN MI DARWATA', null, $this->miDarwata->id);
        $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-10', 'IN', '2200000.00', null, 'Penerimaan MI Darwata', $this->miDarwata->id);

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconciler);

        $res = $this->matchingEngine->runAutoMatch($recon->id, $this->reconciler, 3);
        $this->assertSame(0, $res['l1_matched_count']);
        $this->assertSame(1, $res['l2_suggested_count']);

        $item = $recon->items()->firstOrFail();
        $this->assertSame(MatchLevel::L2->value, $item->match_level);
        $this->assertSame(ReconciliationMatchStatus::SUGGESTED->value, $item->match_status);

        $confirmed = $this->itemService->confirmSuggestion($recon->id, $item->id, $this->reconciler);
        $this->assertSame(ReconciliationMatchStatus::MATCHED->value, $confirmed->match_status);
        $this->assertSame(BankReconciliationStatus::MATCHED, $btx->fresh()->reconciliation_status);
    }

    public function test_scenario_05_l3_aggregate_match_many_bank_to_one_ledger(): void
    {
        $btx1 = $this->createBankRow($this->giro308, '2026-03-14', BankTransactionDirection::IN, '1500000.00', 'SETORAN A');
        $btx2 = $this->createBankRow($this->giro308, '2026-03-14', BankTransactionDirection::IN, '2500000.00', 'SETORAN B');
        $je = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-14', 'IN', '4000000.00', 'REF-L3-N1', 'Jurnal Kolektif N:1');
        $jlId = (int) $je->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconciler);

        $group = $this->itemService->createAggregateMatch(
            reconciliationId: $recon->id,
            bankTransactionIds: [$btx1->id, $btx2->id],
            journalLineIds: [$jlId],
            actor: $this->reconciler,
            evidence: 'Gabungan 2 setoran bank menjadi 1 jurnal kolektif Rp 4.000.000'
        );

        $this->assertSame(ReconciliationMatchGroup::TYPE_MANY_BANK_TO_ONE_LEDGER, $group->group_type);
        $this->assertSame('4000000.00', (string) $group->bank_total);
        $this->assertSame('4000000.00', (string) $group->ledger_total);
        $this->assertSame('0.00', (string) $recon->fresh()->unexplained_difference);
    }

    public function test_scenario_06_l3_split_match_one_bank_to_many_ledger(): void
    {
        $btx = $this->createBankRow($this->giro308, '2026-03-16', BankTransactionDirection::OUT, '10000000.00', 'PEMBAYARAN GABUNGAN');
        $je1 = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-16', 'OUT', '6000000.00', 'REF-SPLIT-1', 'Pencairan A');
        $je2 = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-16', 'OUT', '4000000.00', 'REF-SPLIT-2', 'Pencairan B');
        $jl1Id = (int) $je1->lines->firstWhere('account_id', $this->acc1120->id)->id;
        $jl2Id = (int) $je2->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconciler);

        $group = $this->itemService->createAggregateMatch(
            reconciliationId: $recon->id,
            bankTransactionIds: [$btx->id],
            journalLineIds: [$jl1Id, $jl2Id],
            actor: $this->reconciler,
            evidence: '1 mutasi OUT bank Rp 10jt untuk 2 jurnal pencairan Rp 6jt + Rp 4jt'
        );

        $this->assertSame(ReconciliationMatchGroup::TYPE_ONE_BANK_TO_MANY_LEDGER, $group->group_type);
        $this->assertSame('10000000.00', (string) $group->bank_total);
        $this->assertSame('10000000.00', (string) $group->ledger_total);
        $this->assertSame('0.00', (string) $recon->fresh()->unexplained_difference);
    }

    public function test_scenario_07_l4_manual_force_match_with_documentary_evidence_and_checker_approval(): void
    {
        $btx = $this->createBankRow($this->giro308, '2026-03-05', BankTransactionDirection::IN, '750000.00', 'SETORAN TUNAI');
        $je = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-20', 'IN', '750000.00', 'REF-MANUAL', 'Keterlambatan input buku 15 hari');
        $jlId = (int) $je->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconciler);

        $pending = $this->itemService->createManualMatch(
            reconciliationId: $recon->id,
            bankTransactionId: $btx->id,
            journalLineId: $jlId,
            actor: $this->reconciler,
            evidence: 'Slip setoran bank nomor #SLIP-009 tertanggal 5 Maret 2026 telah diverifikasi'
        );
        $this->assertSame(ReconciliationMatchStatus::PENDING_APPROVAL->value, $pending->match_status);

        $approved = $this->itemService->approveManualMatch($recon->id, $pending->id, $this->approver);
        $this->assertSame(ReconciliationMatchStatus::MATCHED->value, $approved->match_status);
        $this->assertSame($this->approver->id, $approved->approved_by);
    }

    public function test_scenario_08_timing_differences_deposit_in_transit_and_outstanding_check(): void
    {
        // Matched baseline 5,000,000.00
        $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '5000000.00', 'SETORAN UTAMA', 'REF-BASE');
        $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-10', 'IN', '5000000.00', 'REF-BASE', 'Setoran Utama');

        // Deposit in transit in GL (+3,000,000.00 on bank side)
        $jeDit = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-31', 'IN', '3000000.00', 'REF-DIT', 'Deposit in Transit');
        $jlDitId = (int) $jeDit->lines->firstWhere('account_id', $this->acc1120->id)->id;

        // Outstanding check in GL (-1,250,000.00 on bank side)
        $jeOc = $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-31', 'OUT', '1250000.00', 'REF-OC', 'Outstanding Check');
        $jlOcId = (int) $jeOc->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconciler);

        $this->matchingEngine->runAutoMatch($recon->id, $this->reconciler);

        $dit = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::DEPOSIT_IN_TRANSIT->value,
            'journal_line_id' => $jlDitId,
            'evidence' => 'Bukti setor sore 31 Maret 2026 kliring 1 April 2026',
        ], $this->reconciler);
        $this->exceptionService->approveException($recon->id, $dit->id, $this->approver);

        $oc = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::OUTSTANDING_CHECK->value,
            'journal_line_id' => $jlOcId,
            'evidence' => 'Cek #CHK-088 belum dicairkan penerima per 31 Maret 2026',
        ], $this->reconciler);
        $this->exceptionService->approveException($recon->id, $oc->id, $this->approver);

        $report = $this->reportService->generate($recon->id, $this->reconciler);
        $this->assertSame('5000000.00', $report['balances']['statement_ending_balance']);
        $this->assertSame('6750000.00', $report['balances']['ledger_ending_balance']);
        $this->assertSame('6750000.00', $report['balances']['adjusted_bank_balance']);
        $this->assertSame('6750000.00', $report['balances']['adjusted_book_balance']);
        $this->assertSame('0.00', $report['balances']['unexplained_difference']);
        $this->assertTrue($report['two_way_proof']['is_balanced']);
    }

    public function test_scenario_09_unrecorded_bank_fee_and_interest_posted_via_journal_posting_service(): void
    {
        $btxFee = $this->createBankRow($this->giro308, '2026-03-31', BankTransactionDirection::OUT, '5539.00', 'BIAYA ADM GIRO BRI');
        $btxInterest = $this->createBankRow($this->giro308, '2026-03-31', BankTransactionDirection::IN, '125000.00', 'JASA GIRO / BUNGA BANK');

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconciler);

        $feeExc = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_FEE_UNRECORDED->value,
            'bank_transaction_id' => $btxFee->id,
            'evidence' => 'Biaya administrasi bank Maret 2026 Rp 5.539',
        ], $this->reconciler);
        $intExc = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_INTEREST_UNRECORDED->value,
            'bank_transaction_id' => $btxInterest->id,
            'evidence' => 'Pendapatan jasa giro bank Maret 2026 Rp 125.000',
        ], $this->reconciler);

        $feeMatched = $this->exceptionService->postAdjustmentJournal($recon->id, $feeExc->id, $this->approver);
        $intMatched = $this->exceptionService->postAdjustmentJournal($recon->id, $intExc->id, $this->approver);

        $this->assertSame(ReconciliationItemType::MATCHED_PAIR->value, $feeMatched->item_type);
        $this->assertSame(ReconciliationItemType::MATCHED_PAIR->value, $intMatched->item_type);
        $this->assertNotNull($feeMatched->adjustment_journal_entry_id);
        $this->assertNotNull($intMatched->adjustment_journal_entry_id);

        $this->assertSame(
            JournalEntrySource::TYPE_RECONCILIATION_ADJUSTMENT,
            JournalEntrySource::where('journal_entry_id', $feeMatched->adjustment_journal_entry_id)->value('source_type')
        );
        $this->assertSame(
            JournalEntrySource::TYPE_RECONCILIATION_ADJUSTMENT,
            JournalEntrySource::where('journal_entry_id', $intMatched->adjustment_journal_entry_id)->value('source_type')
        );

        $refreshed = $recon->fresh();
        $this->assertSame('119461.00', (string) $refreshed->bank_balance);
        $this->assertSame('119461.00', (string) $refreshed->book_balance);
        $this->assertSame('0.00', (string) $refreshed->unexplained_difference);
    }

    public function test_scenario_10_audited_reopen_period_close_gate_and_closed_period_reopen_rejection(): void
    {
        $this->createBankRow($this->giro308, '2026-03-10', BankTransactionDirection::IN, '1000000.00', 'SETORAN S10', 'REF-S10');
        $this->postBankJournal($this->giro308, $this->acc1120, '2026-03-10', 'IN', '1000000.00', 'REF-S10', 'Jurnal S10');
        $btxFee = $this->createBankRow($this->giro308, '2026-03-31', BankTransactionDirection::OUT, '5539.00', 'BIAYA ADM S10');

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconciler);

        $this->matchingEngine->runAutoMatch($recon->id, $this->reconciler);

        // Open unbalanced reconciliation blocks closePeriod()
        try {
            $this->fiscalPeriodService->closePeriod($this->periodMar, $this->admin);
            $this->fail('Expected BankReconciliationPeriodCloseException.');
        } catch (BankReconciliationPeriodCloseException) {
            $this->assertSame(FiscalPeriod::STATUS_OPEN, $this->periodMar->fresh()->status);
        }

        $feeExc = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_FEE_UNRECORDED->value,
            'bank_transaction_id' => $btxFee->id,
            'evidence' => 'Biaya admin S10 untuk pelunasan selisih rekonsiliasi',
        ], $this->reconciler);
        $this->exceptionService->postAdjustmentJournal($recon->id, $feeExc->id, $this->approver);
        $this->sessionService->submit($recon->id, $this->reconciler);
        $this->sessionService->approveAndFinalize($recon->id, $this->approver);

        // Reopen while period is OPEN succeeds
        $reopened = $this->sessionService->reopen($recon->id, $this->approver, 'Verifikasi ulang dokumen pendukung akhir bulan');
        $this->assertSame(Reconciliation::STATUS_IN_PROGRESS, $reopened->status);

        // Re-submit & re-finalize -> period close succeeds
        $this->sessionService->submit($recon->id, $this->reconciler);
        $this->sessionService->approveAndFinalize($recon->id, $this->approver);
        $closed = $this->fiscalPeriodService->closePeriod($this->periodMar, $this->admin);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $closed->status);

        // Attempting reopen on CLOSED period MUST be rejected (ClosedFiscalPeriodException)
        $this->expectException(ClosedFiscalPeriodException::class);
        $this->sessionService->reopen($recon->id, $this->approver, 'Percobaan reopen setelah periode fiskal ditutup');
    }

    private function account(string $code): Account
    {
        return Account::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', $code)
            ->firstOrFail();
    }

    private function seedOpeningBalance(BankAccount $bank, Account $coa, string $amount): void
    {
        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => '2026-02-28',
            'entry_type' => JournalEntry::TYPE_OPENING_BALANCE,
            'reference' => 'OB-'.$coa->code,
            'description' => "Saldo awal {$coa->code}",
            'lines' => [
                ['account_id' => $coa->id, 'debit' => $amount, 'credit' => '0.00', 'bank_account_id' => $bank->id],
                ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => $amount],
            ],
        ], $this->admin);
        $this->journalPostingService->post($draft, $this->approver);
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
            'organization_id' => $this->org->id,
            'bank_account_id' => $bank->id,
            'filename' => 'gg10-'.uniqid().'.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('gg10-file-', true)),
            'status' => 'done',
            'imported_by' => $this->admin->id,
        ]);

        $raw = BankRawSource::create([
            'organization_id' => $this->org->id,
            'bank_import_id' => $import->id,
            'bank_account_id' => $bank->id,
            'source_file' => $import->filename,
            'source_sheet' => 'SHEET1',
            'source_row' => 1,
            'raw_data' => ['date' => $date, 'desc' => $desc, 'amount' => $amount],
            'row_fingerprint' => hash('sha256', uniqid('gg10-raw-', true)),
            'status' => BankRawSource::STATUS_NORMALIZED,
        ]);

        return BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $bank->id,
            'bank_import_id' => $import->id,
            'raw_source_id' => $raw->id,
            'row_sequence' => 1,
            'transaction_date' => $date,
            'value_date' => $date,
            'direction' => $dir,
            'amount' => $amount,
            'description' => $desc,
            'reference_number' => $ref,
            'counterparty_id' => $counterpartyId,
            'fingerprint' => hash('sha256', uniqid('gg10-btx-', true)),
        ]);
    }

    private function postBankJournal(
        BankAccount $bank,
        Account $coa,
        string $date,
        string $direction,
        string $amount,
        ?string $ref,
        string $desc,
        ?int $counterpartyId = null,
        ?int $businessTransactionId = null
    ): JournalEntry {
        $lines = $direction === 'IN'
            ? [
                ['account_id' => $coa->id, 'debit' => $amount, 'credit' => '0.00', 'bank_account_id' => $bank->id, 'counterparty_id' => $counterpartyId],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => $amount, 'counterparty_id' => $counterpartyId],
            ]
            : [
                ['account_id' => $this->acc5100->id, 'debit' => $amount, 'credit' => '0.00', 'counterparty_id' => $counterpartyId],
                ['account_id' => $coa->id, 'debit' => '0.00', 'credit' => $amount, 'bank_account_id' => $bank->id, 'counterparty_id' => $counterpartyId],
            ];

        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $date,
            'entry_type' => $direction === 'IN' ? JournalEntry::TYPE_RECEIPT : JournalEntry::TYPE_PAYMENT,
            'reference' => $ref,
            'description' => $desc,
            'business_transaction_id' => $businessTransactionId,
            'lines' => $lines,
        ], $this->admin);

        return $this->journalPostingService->post($draft, $this->approver);
    }

    private function createUser(string $email, string $roleName): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password123'),
            'organization_id' => $this->org->id,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
