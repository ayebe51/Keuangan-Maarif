<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\AutoPostDecisionOutcome;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\AutoPostEligibilityPolicy;
use App\Domain\Accounting\Services\AutoPostExecutionCoordinator;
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
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundBankMatchingService;
use App\Domain\Fund\Services\FundService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FundBankMatchingAndAutoPostTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $operatorA;

    private User $approverA;

    private User $viewerA;

    private User $adminB;

    private Account $acc2110;

    private BankAccount $giro304;

    private Counterparty $fk2mi;

    private FiscalPeriod $periodA;

    private Fund $fundModul;

    private FundAllocation $activeAllocation;

    private ClassificationRule $autoPostRule;

    private FundBankMatchingService $matchingService;

    private AutoPostEligibilityPolicy $eligibilityPolicy;

    private AutoPostExecutionCoordinator $autoPostCoordinator;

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
            'code' => 'ORG-P96-B',
            'name' => 'Organisasi P9.6 B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->adminA = $this->createUser('admin-p96@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUser('operator-p96@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->approverA = $this->createUser('approver-p96@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('viewer-p96@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->adminB = $this->createUser('admin-p96-b@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);

        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2110')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->periodA = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();

        $this->fk2mi = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'FK2MI-BANTARSARI',
            'role' => Counterparty::ROLE_PAYEE,
            'name' => 'FK2MI Bantarsari',
            'is_active' => true,
        ]);

        $this->fundModul = app(FundService::class)->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'MODUL-II-2526',
            'name' => 'Alokasi Ops Modul II 2025/2026',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc2110->id,
            'academic_year' => '2025/2026',
            'legacy_code' => '2216',
        ], $this->adminA);

        $this->activeAllocation = $this->createActiveAllocation('25000000.00', '2026-03-05');

        $this->autoPostRule = ClassificationRule::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Auto-Post Alokasi Ops Modul II',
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
            'created_by' => $this->operatorA->id,
            'approved_by' => $this->approverA->id,
            'approved_at' => now(),
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
            'max_auto_post_amount' => '10000000.00',
        ]);

        $this->matchingService = app(FundBankMatchingService::class);
        $this->eligibilityPolicy = app(AutoPostEligibilityPolicy::class);
        $this->autoPostCoordinator = app(AutoPostExecutionCoordinator::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_deterministic_bank_out_exact_match_by_fal_token_and_auto_post_with_zero_spoofing(): void
    {
        $tx = $this->createBankOutTransaction(
            amount: '6069000.00',
            description: "TRF ALOKASI OPS MODUL II FK2MI BANTARSARI REF {$this->activeAllocation->allocation_number}",
            fundId: null,
            rule: $this->autoPostRule
        );

        Sanctum::actingAs($this->operatorA);

        $res = $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->postJson('/api/v1/fund-realizations/match-bank', [
                'business_transaction_id' => $tx->id,
                'execute_auto_post' => true,
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.match_status', FundMatchStatus::EXACT_MATCH->value)
            ->assertJsonPath('data.match_reason_code', 'EXACT_FUND_ALLOCATION_MATCH')
            ->assertJsonPath('data.auto_post_attempted', true)
            ->assertJsonPath('data.auto_posted', true)
            ->assertJsonPath('data.auto_post_outcome', AutoPostDecisionOutcome::ELIGIBLE->value);

        $tx->refresh();
        $this->assertSame('posted', $tx->status);
        $this->assertSame(FundMatchStatus::AUTO_REALIZED->value, $tx->fund_match_status);
        $this->assertSame($this->activeAllocation->id, (int) $tx->matched_fund_allocation_id);
        $this->assertSame($this->fundModul->id, (int) $tx->fund_id);
        $this->assertNotNull($tx->posted_journal_entry_id);

        // Verify GL journal: Dr 2110 (fund_id, counterparty_id) / Cr 1130 (bank_account_id)
        $je = JournalEntry::withoutGlobalScopes()->with('lines')->findOrFail($tx->posted_journal_entry_id);
        $this->assertSame(JournalEntry::STATUS_POSTED, $je->status);
        $this->assertNull($je->posted_by);
        $this->assertSame($this->autoPostRule->id, (int) $je->posted_by_rule_id);
        $this->assertCount(2, $je->lines);

        $debitLine = $je->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $creditLine = $je->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);
        $this->assertSame($this->acc2110->id, (int) $debitLine->account_id);
        $this->assertSame($this->fundModul->id, (int) $debitLine->fund_id);
        $this->assertSame($this->fk2mi->id, (int) $debitLine->counterparty_id);
        $this->assertSame('6069000.00', (string) $debitLine->debit);
        $this->assertSame($this->giro304->id, (int) $creditLine->bank_account_id);
        $this->assertSame('6069000.00', (string) $creditLine->credit);

        // Verify Zero Identity Spoofing on FundRealization (RSK-F15): approved_by=NULL, posted_by_rule_id=rule.id
        $realization = FundRealization::withoutGlobalScopes()
            ->where('business_transaction_id', $tx->id)
            ->firstOrFail();

        $this->assertSame(FundRealization::STATUS_POSTED, $realization->status);
        $this->assertNull($realization->approved_by);
        $this->assertNull($realization->approved_at);
        $this->assertSame($this->autoPostRule->id, (int) $realization->posted_by_rule_id);
        $this->assertSame($je->id, (int) $realization->posted_journal_entry_id);
        $this->assertSame('6069000.00', (string) $realization->amount);

        // Verify JournalEntrySource linkage for fund_realization
        $this->assertTrue(
            JournalEntrySource::withoutGlobalScopes()
                ->where('organization_id', $this->orgA->id)
                ->where('source_type', JournalEntrySource::TYPE_FUND_REALIZATION)
                ->where('source_id', $realization->id)
                ->where('journal_entry_id', $je->id)
                ->exists()
        );

        // Verify FundAllocation balance & immutable FundLedgerEntry (created_by = NULL)
        $this->activeAllocation->refresh();
        $this->assertSame('6069000.00', (string) $this->activeAllocation->disbursed_amount);
        $this->assertSame('18931000.00', $this->activeAllocation->available_amount);

        $ledgerEntry = FundLedgerEntry::withoutGlobalScopes()
            ->where('source_type', 'fund_realization')
            ->where('source_id', $realization->id)
            ->firstOrFail();

        $this->assertSame(FundLedgerEventType::REALIZATION_POSTED, $ledgerEntry->event_type);
        $this->assertSame('6069000.00', (string) $ledgerEntry->debit_amount);
        $this->assertSame('18931000.00', (string) $ledgerEntry->running_gl_balance);
        $this->assertSame('18931000.00', (string) $ledgerEntry->running_available_balance);
        $this->assertNull($ledgerEntry->created_by);

        // Idempotency re-execution: must return ALREADY_POSTED with zero duplicates
        $secondExec = $this->autoPostCoordinator->execute($tx->id);
        $this->assertTrue($secondExec['success']);
        $this->assertTrue($secondExec['is_duplicate']);
        $this->assertSame(AutoPostDecisionOutcome::ALREADY_POSTED->value, $secondExec['outcome']);
        $this->assertSame(1, FundRealization::withoutGlobalScopes()->where('business_transaction_id', $tx->id)->count());
    }

    public function test_auto_post_blocks_unmatched_and_insufficient_balance_allocation_disbursement(): void
    {
        // Case A (RSK-F06): ALLOCATION_DISBURSEMENT with auto_post_eligible=true but NO deterministic match
        $unmatchedTx = $this->createBankOutTransaction(
            amount: '5000000.00',
            description: 'TRF ALOKASI OPS MODUL TANPA MATCH',
            fundId: $this->fundModul->id,
            rule: $this->autoPostRule
        );

        $evalUnmatched = $this->eligibilityPolicy->evaluate($unmatchedTx);
        $this->assertFalse($evalUnmatched->isEligible());
        $this->assertSame(AutoPostDecisionOutcome::BLOCKED, $evalUnmatched->outcome);
        $this->assertSame('ALLOCATION_DISBURSEMENT_UNMATCHED', $evalUnmatched->reasonCode);

        // Candidate query MUST exclude unmatched ALLOCATION_DISBURSEMENT
        $candidateIds = $this->eligibilityPolicy->getEligibleCandidatesQuery($this->orgA->id)->pluck('id')->all();
        $this->assertNotContains($unmatchedTx->id, $candidateIds);

        // Case B: Bank OUT exceeds allocation available_amount (Rp 30M > Rp 25M) -> INSUFFICIENT_BALANCE
        $overTx = $this->createBankOutTransaction(
            amount: '30000000.00',
            description: "TRF ALOKASI OPS MODUL OVER LIMIT {$this->activeAllocation->allocation_number}",
            fundId: $this->fundModul->id,
            rule: $this->autoPostRule
        );

        $matchOver = $this->matchingService->matchBusinessTransaction($overTx, $this->operatorA);
        $this->assertSame(FundMatchStatus::INSUFFICIENT_BALANCE, $matchOver->status);
        $this->assertSame('NEGATIVE_FUND_BALANCE', $matchOver->reasonCode);
        $this->assertFalse($matchOver->autoPostCandidate);

        $overTx->refresh();
        $this->assertFalse($overTx->auto_post_eligible);
        $this->assertNull($overTx->matched_fund_allocation_id);
        $this->assertSame(FundMatchStatus::INSUFFICIENT_BALANCE->value, $overTx->fund_match_status);

        // Even if someone forcibly flips auto_post_eligible=true, policy still blocks with NEGATIVE_FUND_BALANCE
        $overTx->auto_post_eligible = true;
        $overTx->save();

        $evalOver = $this->eligibilityPolicy->evaluate($overTx);
        $this->assertSame(AutoPostDecisionOutcome::BLOCKED, $evalOver->outcome);
        $this->assertSame('NEGATIVE_FUND_BALANCE', $evalOver->reasonCode);

        $this->assertSame(0, FundRealization::withoutGlobalScopes()->count());
    }

    public function test_ambiguous_multiple_allocations_and_multiple_fal_tokens_route_to_human_review(): void
    {
        $secondAllocation = $this->createActiveAllocation('15000000.00', '2026-03-08');

        // 1. Fund has 2 active allocations, no explicit FAL token -> AMBIGUOUS (Zero-Guessing)
        $ambigFundTx = $this->createBankOutTransaction(
            amount: '4000000.00',
            description: 'TRF ALOKASI OPS MODUL TANPA NOMOR FAL',
            fundId: $this->fundModul->id,
            rule: $this->autoPostRule
        );

        $res1 = $this->matchingService->matchAndAutoPost($ambigFundTx, true, $this->operatorA);
        $this->assertSame(FundMatchStatus::AMBIGUOUS->value, $res1['match_status']);
        $this->assertSame('MULTIPLE_ACTIVE_ALLOCATIONS_FOR_FUND', $res1['match_reason_code']);
        $this->assertCount(2, $res1['candidate_allocation_ids']);
        $this->assertFalse($res1['auto_post_attempted']);
        $this->assertFalse($res1['auto_posted']);

        // 2. Narrative mentions TWO different FAL tokens -> AMBIGUOUS
        $multiTokenTx = $this->createBankOutTransaction(
            amount: '4000000.00',
            description: "TRF GABUNGAN {$this->activeAllocation->allocation_number} DAN {$secondAllocation->allocation_number}",
            fundId: $this->fundModul->id,
            rule: $this->autoPostRule
        );

        $res2 = $this->matchingService->matchBusinessTransaction($multiTokenTx, $this->operatorA);
        $this->assertSame(FundMatchStatus::AMBIGUOUS, $res2->status);
        $this->assertSame('MULTIPLE_ALLOCATION_REFERENCES', $res2->reasonCode);

        // 3. No FAL token and fund_id = null -> UNMATCHED
        $noFundTx = $this->createBankOutTransaction(
            amount: '2000000.00',
            description: 'TRANSFER KELUAR TIDAK TERIDENTIFIKASI',
            fundId: null,
            rule: $this->autoPostRule
        );

        $res3 = $this->matchingService->matchBusinessTransaction($noFundTx, $this->operatorA);
        $this->assertSame(FundMatchStatus::UNMATCHED, $res3->status);
        $this->assertSame('NO_ALLOCATION_OR_FUND_IDENTIFIED', $res3->reasonCode);

        $this->assertSame(0, FundRealization::withoutGlobalScopes()->count());
    }

    public function test_tier2_unique_active_allocation_matches_and_respects_disabled_auto_post_rule(): void
    {
        // Rule with auto_post = false (Safe Default AD-F04)
        $disabledRule = ClassificationRule::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Manual Review Alokasi Ops Modul II',
            'priority' => 20,
            'is_active' => true,
            'rule_type' => 'keyword',
            'direction' => 'OUT',
            'bank_account_id' => $this->giro304->id,
            'pattern' => 'ALOKASI OPS',
            'pattern_type' => 'contains',
            'transaction_type' => 'ALLOCATION_DISBURSEMENT',
            'target_account_id' => $this->acc2110->id,
            'fund_id' => $this->fundModul->id,
            'auto_post' => false,
            'confidence' => 1.00,
            'version' => 1,
            'created_by' => $this->operatorA->id,
            'approved_by' => $this->approverA->id,
            'approved_at' => now(),
            'max_auto_post_amount' => '0.00',
        ]);

        // Only 1 active allocation exists for fundModul -> Tier 2 EXACT_MATCH
        $tx = $this->createBankOutTransaction(
            amount: '3000000.00',
            description: 'PENYALURAN ALOKASI OPS MODUL FK2MI',
            fundId: $this->fundModul->id,
            rule: $disabledRule
        );

        $res = $this->matchingService->matchAndAutoPost($tx, true, $this->operatorA);
        $this->assertSame(FundMatchStatus::EXACT_MATCH->value, $res['match_status']);
        $this->assertSame($this->activeAllocation->id, $res['matched_fund_allocation_id']);
        $this->assertTrue($res['auto_post_attempted']);
        $this->assertFalse($res['auto_posted']);
        $this->assertSame('AUTO_POST_DISABLED', $res['auto_post_reason_code']);

        $tx->refresh();
        $this->assertSame('draft', $tx->status);
        $this->assertNull($tx->posted_journal_entry_id);
        $this->assertSame(0, FundRealization::withoutGlobalScopes()->count());
    }

    public function test_match_bank_endpoint_enforces_rbac_and_cross_tenant_isolation(): void
    {
        $tx = $this->createBankOutTransaction(
            amount: '2500000.00',
            description: "TRF {$this->activeAllocation->allocation_number}",
            fundId: $this->fundModul->id,
            rule: $this->autoPostRule
        );

        // REPORT_VIEWER denied 403
        Sanctum::actingAs($this->viewerA);
        $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->postJson('/api/v1/fund-realizations/match-bank', [
                'business_transaction_id' => $tx->id,
            ])
            ->assertStatus(403);

        // Cross-tenant adminB denied 403
        Sanctum::actingAs($this->adminB);
        $this->withHeaders(['X-Organization-Id' => (string) $this->orgB->id])
            ->postJson('/api/v1/fund-realizations/match-bank', [
                'business_transaction_id' => $tx->id,
            ])
            ->assertStatus(403);
    }

    private function createActiveAllocation(string $amount, string $date): FundAllocation
    {
        $allocService = app(FundAllocationService::class);
        $draft = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => $date,
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => $amount,
            'description' => "Alokasi Modul II {$date}",
        ], $this->operatorA);

        $allocService->submit($draft->id, $this->operatorA);

        return $allocService->approveAndPost($draft->id, $this->approverA);
    }

    private function createBankOutTransaction(
        string $amount,
        string $description,
        ?int $fundId,
        ClassificationRule $rule
    ): BusinessTransaction {
        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro304->id,
            'filename' => 'mutasi-p96-'.uniqid().'.xlsx',
            'format' => 'xlsx',
            'file_hash' => hash('sha256', uniqid('p96-', true)),
            'status' => 'done',
            'imported_by' => $this->operatorA->id,
        ]);

        $bankTx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro304->id,
            'bank_import_id' => $import->id,
            'transaction_date' => '2026-03-12',
            'value_date' => '2026-03-12',
            'direction' => BankTransactionDirection::OUT,
            'amount' => $amount,
            'description' => $description,
            'reference_number' => 'REF-P96-'.uniqid(),
            'fingerprint' => hash('sha256', uniqid('btx-p96-', true)),
        ]);

        return BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'transaction_number' => 'BT-P96-'.strtoupper(substr(uniqid(), -6)),
            'bank_transaction_id' => $bankTx->id,
            'fiscal_period_id' => $this->periodA->id,
            'transaction_date' => '2026-03-12',
            'value_date' => '2026-03-12',
            'transaction_type' => 'ALLOCATION_DISBURSEMENT',
            'direction' => 'OUT',
            'amount' => $amount,
            'counterparty_id' => $this->fk2mi->id,
            'target_account_id' => $this->acc2110->id,
            'fund_id' => $fundId,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'classification_method' => 'deterministic_rule',
            'classification_confidence' => 1.0,
            'auto_post_eligible' => true,
            'description' => $description,
            'status' => 'draft',
            'rule_snapshot' => [
                'rule_id' => $rule->id,
                'version' => $rule->version,
                'approved_by' => $rule->approved_by,
            ],
        ]);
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
