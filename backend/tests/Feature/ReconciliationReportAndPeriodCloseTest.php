<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankRawSource;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\ReconciliationItemType;
use App\Domain\Reconciliation\Exceptions\BankReconciliationPeriodCloseException;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Services\ReconciliationExceptionService;
use App\Domain\Reconciliation\Services\ReconciliationItemService;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationPeriodCloseGuard;
use App\Domain\Reconciliation\Services\ReconciliationReportService;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconciliationReportAndPeriodCloseTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $reconcilerA;

    private User $approverA;

    private User $viewerA;

    private User $reconcilerB;

    private Account $acc1120;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private FiscalPeriod $periodMar;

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

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::where('code', '!=', 'LP-MAARIF-CLP')->first()
            ?? Organization::create([
                'code' => 'ORG-B-P107',
                'name' => 'Madrasah Tenant B P10.7',
                'type' => 'madrasah',
                'is_active' => true,
            ]);

        $this->adminA = $this->createUser('admin-p107@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->reconcilerA = $this->createUser('reconciler-p107@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p107@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('viewer-p107@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->reconcilerB = $this->createUser('reconciler-b-p107@test.org', Role::RECONCILER, $this->orgB->id);

        $this->acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->acc4100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->acc5100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '5100')->firstOrFail();
        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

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

    public function test_official_reconciliation_report_provides_two_way_proof_and_full_forensic_drill_down(): void
    {
        // 1. L1 matched chain: Raw Bank Row -> BankTransaction -> BusinessTransaction -> JournalEntry/Line
        [$btxMatched, $rawMatched] = $this->createBankRowWithRawSource(
            $this->giro308,
            '2026-03-10',
            BankTransactionDirection::IN,
            '852000.00',
            'SETORAN MI DARWATA SINDANGBARANG',
            'REF-P107-L1',
            12
        );

        $bizMatched = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'transaction_number' => 'BT-2026-01001',
            'bank_transaction_id' => $btxMatched->id,
            'fiscal_period_id' => $this->periodMar->id,
            'transaction_date' => '2026-03-10',
            'value_date' => '2026-03-10',
            'transaction_type' => 'RECEIPT_SPP',
            'direction' => 'IN',
            'amount' => '852000.00',
            'target_account_id' => $this->acc4100->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'description' => 'Penerimaan MI Darwata',
            'status' => 'posted',
        ]);
        $btxMatched->business_transaction_id = $bizMatched->id;
        $btxMatched->save();

        $jeMatched = $this->postBankJournal(
            date: '2026-03-10',
            direction: 'IN',
            amount: '852000.00',
            ref: 'REF-P107-L1',
            desc: 'Jurnal MI Darwata',
            businessTransactionId: $bizMatched->id
        );
        $bizMatched->posted_journal_entry_id = $jeMatched->id;
        $bizMatched->save();

        // 2. Unrecorded bank fee on statement (will be posted as adjustment journal -> matched_pair)
        [$btxFee, $rawFee] = $this->createBankRowWithRawSource(
            $this->giro308,
            '2026-03-31',
            BankTransactionDirection::OUT,
            '5539.00',
            'BIAYA ADM GIRO BRI MARET 2026',
            null,
            25
        );

        // 3. Deposit in transit in GL only (cash in booked 31 Mar, not yet cleared on bank statement)
        $jeDit = $this->postBankJournal(
            date: '2026-03-31',
            direction: 'IN',
            amount: '1500000.00',
            ref: 'REF-P107-DIT',
            desc: 'Setoran akhir bulan belum masuk rekening koran'
        );
        $jlDitId = (int) $jeDit->lines->firstWhere('account_id', $this->acc1120->id)->id;

        // 4. Unmatched bank row & unmatched journal line (to verify unmatched drill-down arrays)
        [$btxUnmatched, $rawUnmatched] = $this->createBankRowWithRawSource(
            $this->giro308,
            '2026-03-29',
            BankTransactionDirection::IN,
            '250000.00',
            'TRANSFER ANONIM BELUM DIIDENTIFIKASI',
            null,
            22
        );
        $jeUnmatched = $this->postBankJournal(
            date: '2026-03-28',
            direction: 'OUT',
            amount: '100000.00',
            ref: 'REF-P107-UNM',
            desc: 'Pengeluaran buku belum cocok'
        );

        // Create session (opening = 72,125,396.20; bank IN = 1,102,000.00; bank OUT = 5,539.00 -> bank ending = 73,221,857.20)
        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
            'statement_opening_balance' => '72125396.20',
            'notes' => 'Sesi laporan resmi P10.7',
        ], $this->reconcilerA);

        $auto = $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);
        $this->assertSame(1, $auto['l1_matched_count']);

        // Record & approve Deposit in Transit (+1,500,000.00 on bank side)
        $ditItem = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::DEPOSIT_IN_TRANSIT->value,
            'journal_line_id' => $jlDitId,
            'evidence' => 'Setoran tunai sore 31 Maret 2026 tercatat bank 1 April 2026',
        ], $this->reconcilerA);
        $this->exceptionService->approveException($recon->id, $ditItem->id, $this->approverA);

        // Record & post adjustment for Bank Fee (5,539.00)
        $feeItem = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_FEE_UNRECORDED->value,
            'bank_transaction_id' => $btxFee->id,
            'evidence' => 'Biaya admin giro BRI Maret 2026 belum dijurnal',
        ], $this->reconcilerA);
        $this->exceptionService->postAdjustmentJournal($recon->id, $feeItem->id, $this->approverA);

        // Request report via API as REPORT_VIEWER (read-only authorized)
        $response = $this->actingAs($this->viewerA, 'sanctum')
            ->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson("/api/v1/reconciliations/{$recon->id}/report");

        $response->assertStatus(200)
            ->assertJsonPath('reconciliation.reconciliation_number', $recon->reconciliation_number)
            ->assertJsonPath('reconciliation.bank_account.coa_code', '1120')
            ->assertJsonPath('reconciliation.fiscal_period.code', '2026-03')
            ->assertJsonPath('balances.statement_opening_balance', '72125396.20')
            ->assertJsonPath('balances.statement_total_debits', '5539.00')
            ->assertJsonPath('balances.statement_total_credits', '1102000.00')
            ->assertJsonPath('balances.statement_ending_balance', '73221857.20')
            ->assertJsonPath('two_way_proof.bank_side.add_deposits_in_transit', '1500000.00')
            ->assertJsonPath('two_way_proof.bank_side.adjusted_bank_balance', '74721857.20')
            ->assertJsonPath('statistics.matched_l1_count', 1)
            ->assertJsonPath('statistics.matched_l4_count', 1)
            ->assertJsonPath('statistics.approved_exceptions_count', 1)
            ->assertJsonPath('statistics.unmatched_bank_count', 1)
            ->assertJsonPath('statistics.unmatched_ledger_count', 1);

        $payload = $response->json();

        // Verify full drill-down chain on matched item: Report -> JournalLine/Entry -> BusinessTransaction -> BankTransaction -> Raw Bank Row
        $matchedL1 = collect($payload['matched_items'])->firstWhere('match_level', 'L1');
        $this->assertNotNull($matchedL1);
        $this->assertSame($jeMatched->entry_number, $matchedL1['drill_down']['journal_entry']['entry_number']);
        $this->assertSame('852000.00', $matchedL1['drill_down']['journal_line']['debit']);
        $this->assertSame('BT-2026-01001', $matchedL1['drill_down']['business_transaction']['transaction_number']);
        $this->assertSame($btxMatched->id, $matchedL1['drill_down']['bank_transaction']['id']);
        $this->assertSame($rawMatched->id, $matchedL1['drill_down']['raw_bank_row']['id']);
        $this->assertSame(12, $matchedL1['drill_down']['raw_bank_row']['source_row']);
        $this->assertSame('bri-giro-308-mar-2026.csv', $matchedL1['drill_down']['raw_bank_row']['source_file']);

        // Verify adjustment item drill-down (posted via JournalPostingService)
        $matchedFee = collect($payload['matched_items'])->firstWhere('match_level', 'L4');
        $this->assertNotNull($matchedFee);
        $this->assertNotNull($matchedFee['adjustment_journal_entry']);
        $this->assertSame($rawFee->id, $matchedFee['raw_bank_row']['id']);

        // Verify unmatched arrays carry raw bank row & journal entry metadata
        $this->assertSame($btxUnmatched->id, $payload['unmatched_bank_transactions'][0]['id']);
        $this->assertSame($rawUnmatched->id, $payload['unmatched_bank_transactions'][0]['raw_bank_row']['id']);
        $this->assertSame($jeUnmatched->entry_number, $payload['unmatched_journal_lines'][0]['journal_entry']['entry_number']);
        $this->assertNotEmpty($payload['audit_events']);

        // Cross-tenant isolation on report endpoint
        $this->actingAs($this->reconcilerB, 'sanctum')
            ->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson("/api/v1/reconciliations/{$recon->id}/report")
            ->assertStatus(403);
    }

    public function test_period_close_gate_blocks_incomplete_unbalanced_or_pending_reconciliations_and_passes_once_completed(): void
    {
        [$btx1] = $this->createBankRowWithRawSource(
            $this->giro308,
            '2026-03-10',
            BankTransactionDirection::IN,
            '852000.00',
            'SETORAN MI DARWATA',
            'REF-GATE-01',
            1
        );
        $this->postBankJournal('2026-03-10', 'IN', '852000.00', 'REF-GATE-01', 'Jurnal MI Darwata');

        [$btxFee] = $this->createBankRowWithRawSource(
            $this->giro308,
            '2026-03-31',
            BankTransactionDirection::OUT,
            '5539.00',
            'BIAYA ADM BRI',
            null,
            2
        );

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
        ], $this->reconcilerA);

        $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);

        // 1. In-progress & unbalanced session MUST block period close (API HTTP 422 + audit log)
        $apiBlock = $this->actingAs($this->adminA, 'sanctum')
            ->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->postJson("/api/v1/fiscal-periods/{$this->periodMar->id}/close");

        $apiBlock->assertStatus(422)
            ->assertJsonPath('error', 'BANK_RECONCILIATION_PERIOD_CLOSE_BLOCKED')
            ->assertJsonPath('blocking_details.is_ready', false);

        $this->assertSame(FiscalPeriod::STATUS_OPEN, $this->periodMar->fresh()->status);

        $auditBlocked = AuditLog::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('action', 'PERIOD_CLOSE_BLOCKED_BANK_RECONCILIATION')
            ->latest('id')
            ->first();
        $this->assertNotNull($auditBlocked);

        // 2. Add pending exception (even if balanced after adjustment? First while pending_approval -> blocked!)
        $exc = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_FEE_UNRECORDED->value,
            'bank_transaction_id' => $btxFee->id,
            'evidence' => 'Biaya admin giro BRI Maret 2026 menunggu approval',
        ], $this->reconcilerA);

        try {
            $this->fiscalPeriodService->closePeriod($this->periodMar, $this->adminA);
            $this->fail('Expected BankReconciliationPeriodCloseException for pending exception.');
        } catch (BankReconciliationPeriodCloseException $e) {
            $codes = array_column($e->blockingDetails['blocking_reasons'] ?? [], 'code');
            $this->assertContains('INCOMPLETE_RECONCILIATION_SESSION', $codes);
            $this->assertContains('PENDING_RECONCILIATION_EXCEPTIONS', $codes);
            $this->assertContains('UNEXPLAINED_RECONCILIATION_DIFFERENCE', $codes);
        }

        // 3. Post adjustment & submit -> PENDING_APPROVAL (still not completed -> blocked!)
        $this->exceptionService->postAdjustmentJournal($recon->id, $exc->id, $this->approverA);
        $this->sessionService->submit($recon->id, $this->reconcilerA);

        try {
            $this->fiscalPeriodService->closePeriod($this->periodMar, $this->adminA);
            $this->fail('Expected BankReconciliationPeriodCloseException for pending_approval session.');
        } catch (BankReconciliationPeriodCloseException $e) {
            $codes = array_column($e->blockingDetails['blocking_reasons'] ?? [], 'code');
            $this->assertSame(['INCOMPLETE_RECONCILIATION_SESSION'], $codes);
        }

        // 4. Approve & finalize -> COMPLETED with 0.00 unexplained -> period close SUCCEEDS!
        $this->sessionService->approveAndFinalize($recon->id, $this->approverA);

        $closedRes = $this->actingAs($this->adminA, 'sanctum')
            ->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->postJson("/api/v1/fiscal-periods/{$this->periodMar->id}/close");

        $closedRes->assertStatus(200)
            ->assertJsonPath('data.status', FiscalPeriod::STATUS_CLOSED);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $this->periodMar->fresh()->status);

        // 5. Reopen period + reopen reconciliation -> blocks closePeriod again until re-finalized
        $this->fiscalPeriodService->reopenPeriod($this->periodMar->fresh(), $this->adminA, 'Pemeriksaan tambahan akhir bulan');
        $this->sessionService->reopen($recon->id, $this->approverA, 'Reopen sesi untuk verifikasi tambahan bukti bank');

        try {
            $this->fiscalPeriodService->closePeriod($this->periodMar->fresh(), $this->adminA);
            $this->fail('Expected BankReconciliationPeriodCloseException after reconciliation reopen.');
        } catch (BankReconciliationPeriodCloseException $e) {
            $this->assertFalse($e->blockingDetails['is_ready']);
        }
    }

    public function test_period_close_guard_detects_post_completion_drift_and_strict_bank_mutation_coverage(): void
    {
        // 1. Strict coverage mode: active bank account with imported bank_transactions and no completed reconciliation blocks closePeriod
        [$btx] = $this->createBankRowWithRawSource(
            $this->giro304,
            '2026-03-15',
            BankTransactionDirection::IN,
            '500000.00',
            'SETORAN GIRO 304 TANPA SESI REKON',
            'REF-STRICT-01',
            1
        );

        config()->set('reconciliation.require_completed_for_bank_mutations', true);
        $guard = app(ReconciliationPeriodCloseGuard::class);
        $eval = $guard->evaluatePeriod($this->periodMar);
        $this->assertFalse($eval['is_ready']);
        $this->assertSame('UNRECONCILED_BANK_ACCOUNT_MUTATIONS', $eval['blocking_reasons'][0]['code']);

        // Create & complete reconciliation for Giro 304
        config()->set('reconciliation.require_completed_for_bank_mutations', false);
        $this->postBankJournal('2026-03-15', 'IN', '500000.00', 'REF-STRICT-01', 'Jurnal Giro 304', bankAccountId: $this->giro304->id);
        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro304->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
        ], $this->reconcilerA);
        $this->matchingEngine->runAutoMatch($recon->id, $this->reconcilerA);
        $this->sessionService->submit($recon->id, $this->reconcilerA);
        $this->sessionService->approveAndFinalize($recon->id, $this->approverA);

        // Now even with strict coverage = true, Giro 304 is completed -> ready!
        config()->set('reconciliation.require_completed_for_bank_mutations', true);
        $this->assertTrue($guard->evaluatePeriod($this->periodMar)['is_ready']);

        // 2. Post-completion drift: a backdated journal entry posted into 2026-03 on Giro 304 COA after session COMPLETED
        // MUST be caught by live computeSummary() inside ReconciliationPeriodCloseGuard!
        $this->postBankJournal('2026-03-25', 'OUT', '75000.00', 'REF-DRIFT-01', 'Posting susulan setelah rekonsiliasi final', bankAccountId: $this->giro304->id);

        $driftEval = $guard->evaluatePeriod($this->periodMar);
        $this->assertFalse($driftEval['is_ready']);
        $this->assertSame('UNEXPLAINED_RECONCILIATION_DIFFERENCE', $driftEval['blocking_reasons'][0]['code']);
        $this->assertSame('75000.00', $driftEval['blocking_reasons'][0]['live_unexplained_difference']);

        $this->expectException(BankReconciliationPeriodCloseException::class);
        $this->fiscalPeriodService->closePeriod($this->periodMar, $this->adminA);
    }

    public function test_report_service_drill_down_item_l3_groups_excluded_counts_and_cancelled_session_allows_period_close(): void
    {
        // L3 Aggregate N:1 (2 bank deposits -> 1 journal line)
        [$btxA, $rawA] = $this->createBankRowWithRawSource(
            $this->giro308,
            '2026-03-11',
            BankTransactionDirection::IN,
            '1500000.00',
            'SETORAN L3 BAGIAN A',
            'REF-L3-A',
            10
        );
        [$btxB, $rawB] = $this->createBankRowWithRawSource(
            $this->giro308,
            '2026-03-11',
            BankTransactionDirection::IN,
            '2500000.00',
            'SETORAN L3 BAGIAN B',
            'REF-L3-B',
            11
        );
        [$btxExcluded] = $this->createBankRowWithRawSource(
            $this->giro308,
            '2026-03-12',
            BankTransactionDirection::IN,
            '99000.00',
            'KOREKSI DUPLIKAT BANK EXCLUDED',
            null,
            12
        );

        $jeL3 = $this->postBankJournal('2026-03-11', 'IN', '4000000.00', 'REF-L3-SUM', 'Penerimaan kolektif L3');
        $jlL3Id = (int) $jeL3->lines->firstWhere('account_id', $this->acc1120->id)->id;

        $recon = $this->sessionService->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
            'reconciliation_date' => '2026-03-31',
        ], $this->reconcilerA);

        $group = $this->itemService->createAggregateMatch(
            reconciliationId: $recon->id,
            bankTransactionIds: [$btxA->id, $btxB->id],
            journalLineIds: [$jlL3Id],
            actor: $this->reconcilerA,
            evidence: 'Gabungan 2 setoran siswa ke 1 jurnal kolektif'
        );

        $excludedItem = $this->exceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::EXCLUDED->value,
            'bank_transaction_id' => $btxExcluded->id,
            'evidence' => 'Baris koreksi balik intra-hari dari bank yang dikecualikan',
        ], $this->reconcilerA);
        $this->exceptionService->approveException($recon->id, $excludedItem->id, $this->approverA);

        $report = $this->reportService->generate($recon->id, $this->viewerA);

        $this->assertSame(1, $report['statistics']['matched_l3_groups_count']);
        $this->assertSame(1, $report['statistics']['excluded_bank_count']);
        $this->assertSame(0, $report['statistics']['unmatched_bank_count']);
        $this->assertSame(0, $report['statistics']['unmatched_ledger_count']);
        $this->assertCount(1, $report['match_groups']);
        $this->assertSame($group->group_code, $report['match_groups'][0]['group_code']);

        // Direct item drill-down check
        $firstMatchedItemId = (int) $report['matched_items'][0]['id'];
        $drill = $this->reportService->drillDownItem($recon->id, $firstMatchedItemId, $this->viewerA);
        $this->assertSame($group->group_code, $drill['group_code']);
        $this->assertContains($drill['raw_bank_row']['id'], [$rawA->id, $rawB->id]);
        $this->assertSame($jeL3->entry_number, $drill['drill_down']['journal_entry']['entry_number']);

        // Cancelled session does NOT block closePeriod()
        $this->sessionService->cancel($recon->id, $this->reconcilerA, 'Sesi dibatalkan untuk pengujian closePeriod');
        $closed = $this->fiscalPeriodService->closePeriod($this->periodMar, $this->adminA);
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $closed->status);
    }

    /**
     * @return array{0: BankTransaction, 1: BankRawSource}
     */
    private function createBankRowWithRawSource(
        BankAccount $bank,
        string $date,
        BankTransactionDirection $dir,
        string $amount,
        string $desc,
        ?string $ref,
        int $sourceRow
    ): array {
        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $bank->id,
            'filename' => 'bri-giro-308-mar-2026.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('p107-file-', true)),
            'status' => 'done',
            'imported_by' => $this->adminA->id,
        ]);

        $raw = BankRawSource::create([
            'organization_id' => $this->orgA->id,
            'bank_import_id' => $import->id,
            'bank_account_id' => $bank->id,
            'source_file' => 'bri-giro-308-mar-2026.csv',
            'source_sheet' => 'MUTASI_MAR_2026',
            'source_row' => $sourceRow,
            'raw_data' => [
                'tanggal' => $date,
                'uraian' => $desc,
                'nominal' => $amount,
                'arah' => $dir->value,
            ],
            'row_fingerprint' => hash('sha256', uniqid('p107-raw-', true)),
            'status' => BankRawSource::STATUS_NORMALIZED,
        ]);

        $btx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $bank->id,
            'bank_import_id' => $import->id,
            'raw_source_id' => $raw->id,
            'row_sequence' => $sourceRow,
            'transaction_date' => $date,
            'value_date' => $date,
            'direction' => $dir,
            'amount' => $amount,
            'description' => $desc,
            'reference_number' => $ref,
            'fingerprint' => hash('sha256', uniqid('p107-btx-', true)),
        ]);

        return [$btx, $raw];
    }

    private function postBankJournal(
        string $date,
        string $direction,
        string $amount,
        string $ref,
        string $desc,
        ?int $businessTransactionId = null,
        ?int $bankAccountId = null
    ): JournalEntry {
        $bankId = $bankAccountId ?? $this->giro308->id;
        $coaId = $bankId === $this->giro304->id
            ? Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1130')->value('id')
            : $this->acc1120->id;

        $lines = $direction === 'IN'
            ? [
                ['account_id' => $coaId, 'debit' => $amount, 'credit' => '0.00', 'bank_account_id' => $bankId],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => $amount],
            ]
            : [
                ['account_id' => $this->acc5100->id, 'debit' => $amount, 'credit' => '0.00'],
                ['account_id' => $coaId, 'debit' => '0.00', 'credit' => $amount, 'bank_account_id' => $bankId],
            ];

        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => $date,
            'entry_type' => $direction === 'IN' ? JournalEntry::TYPE_RECEIPT : JournalEntry::TYPE_PAYMENT,
            'reference' => $ref,
            'description' => $desc,
            'business_transaction_id' => $businessTransactionId,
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
