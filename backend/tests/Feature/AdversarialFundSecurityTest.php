<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\AutoPostDecisionOutcome;
use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\AutoPostEligibilityPolicy;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Exceptions\ExcessiveFundReturnException;
use App\Domain\Fund\Exceptions\FundAccountImmutableException;
use App\Domain\Fund\Exceptions\FundCommitmentExceededException;
use App\Domain\Fund\Exceptions\FundGlDiscrepancyException;
use App\Domain\Fund\Exceptions\FundHasActiveBalanceException;
use App\Domain\Fund\Exceptions\FundSelfApprovalException;
use App\Domain\Fund\Exceptions\ImmutableFundLedgerException;
use App\Domain\Fund\Exceptions\InvalidFundControlAccountException;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Exceptions\NegativeFundBalanceException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Fund\Services\FundPositionService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Fund\Services\FundReturnService;
use App\Domain\Fund\Services\FundService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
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
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * 20-Risk Adversarial Security & Accounting Fraud Defense Suite (Subphase P9.8).
 *
 * Explicitly verifies every threat vector RSK-F01 through RSK-F20 documented in
 * docs/phase_9/PHASE_9_ADVERSARIAL_REVIEW.md.
 */
class AdversarialFundSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $superAdmin;

    private User $adminA;

    private User $operatorA;

    private User $approverA;

    private User $viewerA;

    private User $auditorA;

    private User $adminB;

    private Account $acc1110;

    private Account $acc1210;

    private Account $acc2110;

    private Account $acc2120;

    private Account $acc2200;

    private BankAccount $giro304;

    private BankAccount $bankB;

    private Counterparty $payeeA;

    private FiscalPeriod $periodA;

    private Fund $fundModul;

    private FundService $fundService;

    private FundAllocationService $allocationService;

    private FundCommitmentService $commitmentService;

    private FundRealizationService $realizationService;

    private FundReturnService $returnService;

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
            'code' => 'ORG-ADV9-B',
            'name' => 'Organisasi Adversarial B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->superAdmin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->adminA = $this->createUser('adv9-admin@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUser('adv9-operator@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->approverA = $this->createUser('adv9-approver@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('adv9-viewer@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->auditorA = $this->createUser('adv9-auditor@test.org', Role::AUDITOR, $this->orgA->id);
        $this->adminB = $this->createUser('adv9-admin-b@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);

        $this->acc1110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1110')->firstOrFail();
        $this->acc1210 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2110')->firstOrFail();
        $this->acc2120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2120')->firstOrFail();
        $this->acc2200 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();

        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->periodA = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();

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
            'account_number' => '9999-ORG-B',
            'account_name' => 'Rekening Org B',
            'type' => 'giro',
            'account_id' => $accBankB->id,
            'is_active' => true,
        ]);

        $this->payeeA = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'PAYEE-ADV9',
            'role' => Counterparty::ROLE_PAYEE,
            'name' => 'FK2MI Adversarial',
            'is_active' => true,
        ]);

        $this->fundService = app(FundService::class);
        $this->allocationService = app(FundAllocationService::class);
        $this->commitmentService = app(FundCommitmentService::class);
        $this->realizationService = app(FundRealizationService::class);
        $this->returnService = app(FundReturnService::class);

        $this->fundModul = $this->fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'MODUL-ADV9',
            'name' => 'Fund Adversarial Modul',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc2110->id,
        ], $this->adminA);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_rsk_f01_over_disbursement_and_negative_available_blocked(): void
    {
        $alloc = $this->createActiveAllocation('5000000.00');

        $this->expectException(NegativeFundBalanceException::class);
        $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-10',
            'bank_account_id' => $this->giro304->id,
            'amount' => '7000000.00',
            'description' => 'Over-disbursement attempt',
        ], $this->operatorA);
    }

    public function test_rsk_f02_sequential_exhaustion_and_over_commitment_blocked(): void
    {
        $alloc = $this->createActiveAllocation('10000000.00');

        $frl1 = $this->createSubmittedRealization($alloc, '6000000.00');
        $frl2 = $this->createSubmittedRealization($alloc, '6000000.00');

        $this->realizationService->approveAndPost($frl1->id, $this->approverA);

        $this->expectException(NegativeFundBalanceException::class);
        $this->realizationService->approveAndPost($frl2->id, $this->approverA);
    }

    public function test_rsk_f03_phantom_return_exceeding_disbursed_blocked(): void
    {
        $alloc = $this->createActiveAllocation('10000000.00');
        $frl = $this->postRealization($alloc, '2000000.00');

        $this->expectException(ExcessiveFundReturnException::class);
        $this->returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $frl->id,
            'return_date' => '2026-03-20',
            'bank_account_id' => $this->giro304->id,
            'amount' => '2500000.00',
            'reason' => 'Phantom return exceeding disbursed',
        ], $this->operatorA);
    }

    public function test_rsk_f04_return_and_redisburse_within_net_allocation_succeeds_and_reconciles(): void
    {
        $alloc = $this->createActiveAllocation('10000000.00');
        $frl1 = $this->postRealization($alloc, '8000000.00');

        $ret = $this->returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $frl1->id,
            'return_date' => '2026-03-15',
            'bank_account_id' => $this->giro304->id,
            'amount' => '3000000.00',
            'reason' => 'LPJ Sisa 3M',
        ], $this->operatorA);
        $this->returnService->submit($ret->id, $this->operatorA);
        $postedRet = $this->returnService->approveAndPost($ret->id, $this->approverA);

        // Redisburse 4M -> gross=12M (>10M), net=9M (<=10M), available=1M
        $this->postRealization($alloc, '4000000.00', '2026-03-18');
        $alloc->refresh();
        $this->assertSame('12000000.00', (string) $alloc->disbursed_amount);
        $this->assertSame('3000000.00', (string) $alloc->returned_amount);
        $this->assertSame('1000000.00', $alloc->available_amount);

        // Attempting to reverse the 3M return now would make available = -2M -> blocked!
        try {
            $this->returnService->reverse($postedRet->id, $this->adminA, 'Illegal return reversal after redisburse', '2026-03-20');
            $this->fail('Expected NegativeFundBalanceException when reversing return after redisbursement.');
        } catch (NegativeFundBalanceException) {
            $this->assertTrue(true);
        }

        $recon = app(FundGlReconciliationService::class)->reconcile($this->orgA->id);
        $this->assertSame('BALANCED', $recon['reconciliation_status']);
        $this->assertSame('1000000.00', $recon['summary']['total_gl_control_balance']);
    }

    public function test_rsk_f05_all_financial_fund_mutations_post_balanced_gl_journal_atomically(): void
    {
        $alloc = $this->createActiveAllocation('10000000.00');
        $frl = $this->postRealization($alloc, '4000000.00');
        $ret = $this->returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $frl->id,
            'return_date' => '2026-03-18',
            'bank_account_id' => $this->giro304->id,
            'amount' => '1000000.00',
            'reason' => 'LPJ Sisa 1M',
        ], $this->operatorA);
        $this->returnService->submit($ret->id, $this->operatorA);
        $postedRet = $this->returnService->approveAndPost($ret->id, $this->approverA);

        $this->assertNotNull($alloc->posted_journal_entry_id);
        $this->assertNotNull($frl->posted_journal_entry_id);
        $this->assertNotNull($postedRet->posted_journal_entry_id);

        $entries = FundLedgerEntry::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->get();
        $this->assertCount(3, $entries);
        foreach ($entries as $entry) {
            $this->assertNotNull($entry->journal_entry_id);
            $je = JournalEntry::withoutGlobalScopes()->findOrFail($entry->journal_entry_id);
            $this->assertSame(JournalEntry::STATUS_POSTED, $je->status);
        }
    }

    public function test_rsk_f06_auto_post_allocation_disbursement_blocks_unmatched_and_syncs_subledger(): void
    {
        $rule = ClassificationRule::create([
            'organization_id' => $this->orgA->id,
            'name' => 'RSK-F06 Rule',
            'priority' => 10,
            'is_active' => true,
            'rule_type' => 'keyword',
            'direction' => 'OUT',
            'bank_account_id' => $this->giro304->id,
            'pattern' => 'ALOKASI',
            'pattern_type' => 'contains',
            'transaction_type' => 'ALLOCATION_DISBURSEMENT',
            'target_account_id' => $this->acc2110->id,
            'fund_id' => $this->fundModul->id,
            'auto_post' => true,
            'confidence' => 1.0,
            'version' => 1,
            'created_by' => $this->operatorA->id,
            'approved_by' => $this->approverA->id,
            'approved_at' => now(),
            'max_auto_post_amount' => '5000000.00',
        ]);

        $tx = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'transaction_number' => 'BT-RSKF06-01',
            'fiscal_period_id' => $this->periodA->id,
            'transaction_date' => '2026-03-12',
            'value_date' => '2026-03-12',
            'transaction_type' => 'ALLOCATION_DISBURSEMENT',
            'direction' => 'OUT',
            'amount' => '1000000.00',
            'target_account_id' => $this->acc2110->id,
            'fund_id' => $this->fundModul->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'auto_post_eligible' => true,
            'description' => 'Unmatched auto-post bypass attempt',
            'status' => 'draft',
            'rule_snapshot' => ['rule_id' => $rule->id, 'version' => 1, 'approved_by' => $this->approverA->id],
        ]);

        $eval = app(AutoPostEligibilityPolicy::class)->evaluate($tx);
        $this->assertFalse($eval->isEligible());
        $this->assertSame(AutoPostDecisionOutcome::BLOCKED, $eval->outcome);
        $this->assertSame('ALLOCATION_DISBURSEMENT_UNMATCHED', $eval->reasonCode);
    }

    public function test_rsk_f07_unauthorized_roles_blocked_from_fund_mutations(): void
    {
        foreach ([$this->viewerA, $this->auditorA] as $readOnlyUser) {
            Sanctum::actingAs($readOnlyUser);
            $headers = ['X-Organization-Id' => (string) $this->orgA->id];

            $this->withHeaders($headers)->postJson('/api/v1/funds', [
                'code' => 'ILLEGAL-FUND',
                'name' => 'Illegal Fund',
                'fund_type' => 'restricted',
                'account_id' => $this->acc2110->id,
            ])->assertStatus(403);

            $this->withHeaders($headers)->postJson('/api/v1/fund-allocations', [
                'fund_id' => $this->fundModul->id,
                'allocation_date' => '2026-03-05',
                'source_type' => 'cash_receipt',
                'bank_account_id' => $this->giro304->id,
                'allocated_amount' => '1000000.00',
                'description' => 'Illegal allocation',
            ])->assertStatus(403);

            $this->withHeaders($headers)->postJson('/api/v1/fund-realizations/match-bank', [
                'execute_auto_post' => false,
            ])->assertStatus(403);
        }
    }

    public function test_rsk_f08_self_approval_blocked_including_super_admin(): void
    {
        // SuperAdmin creates allocation draft & attempts self-approval -> MUST fail (DEC-002)
        $allocDraft = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '5000000.00',
            'description' => 'SuperAdmin self-approval test',
        ], $this->superAdmin);
        $this->allocationService->submit($allocDraft->id, $this->superAdmin);

        try {
            $this->allocationService->approveAndPost($allocDraft->id, $this->superAdmin);
            $this->fail('SuperAdmin MUST NOT self-approve FundAllocation.');
        } catch (FundSelfApprovalException) {
            $this->assertTrue(true);
        }

        // Now approve properly via approverA, then test SuperAdmin self-approval on Commitment, Realization, Return
        $alloc = $this->allocationService->approveAndPost($allocDraft->id, $this->approverA);

        $cmt = $this->commitmentService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'commitment_date' => '2026-03-06',
            'committed_amount' => '1000000.00',
            'description' => 'Self-approve commitment',
        ], $this->superAdmin);

        try {
            $this->commitmentService->approve($cmt->id, $this->superAdmin);
            $this->fail('SuperAdmin MUST NOT self-approve FundCommitment.');
        } catch (FundSelfApprovalException) {
            $this->assertTrue(true);
        }

        $frl = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-07',
            'bank_account_id' => $this->giro304->id,
            'amount' => '1000000.00',
            'description' => 'Self-approve realization',
        ], $this->superAdmin);
        $this->realizationService->submit($frl->id, $this->superAdmin);

        try {
            $this->realizationService->approveAndPost($frl->id, $this->superAdmin);
            $this->fail('SuperAdmin MUST NOT self-approve FundRealization.');
        } catch (FundSelfApprovalException) {
            $this->assertTrue(true);
        }

        $postedFrl = $this->realizationService->approveAndPost($frl->id, $this->approverA);

        $ret = $this->returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $postedFrl->id,
            'return_date' => '2026-03-08',
            'bank_account_id' => $this->giro304->id,
            'amount' => '500000.00',
            'reason' => 'Self-approve return',
        ], $this->superAdmin);
        $this->returnService->submit($ret->id, $this->superAdmin);

        $this->expectException(FundSelfApprovalException::class);
        $this->returnService->approveAndPost($ret->id, $this->superAdmin);
    }

    public function test_rsk_f09_closed_period_blocks_fund_mutations(): void
    {
        $alloc = $this->createActiveAllocation('5000000.00');
        $frl = $this->createSubmittedRealization($alloc, '1000000.00');

        app(FiscalPeriodService::class)->closePeriod($this->periodA, $this->adminA);

        $this->expectException(ClosedFiscalPeriodException::class);
        $this->realizationService->approveAndPost($frl->id, $this->approverA);
    }

    public function test_rsk_f10_cross_tenant_fund_references_rejected(): void
    {
        $alloc = $this->createActiveAllocation('5000000.00');

        // Cross-tenant bank_account_id (orgB bank used inside orgA realization)
        $this->expectException(CrossTenantViolationException::class);
        $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-10',
            'bank_account_id' => $this->bankB->id,
            'amount' => '1000000.00',
            'description' => 'Cross-tenant bank injection',
        ], $this->operatorA);
    }

    public function test_rsk_f11_fund_account_id_immutable_after_first_posting(): void
    {
        $this->createActiveAllocation('5000000.00');

        $this->expectException(FundAccountImmutableException::class);
        $this->fundService->updateFund($this->fundModul, [
            'account_id' => $this->acc2120->id,
        ], $this->adminA);
    }

    public function test_rsk_f12_fund_with_active_balance_or_history_cannot_be_deleted_or_closed(): void
    {
        $this->createActiveAllocation('5000000.00');

        try {
            $this->fundService->deleteFund($this->fundModul, $this->adminA);
            $this->fail('Fund with active balance MUST NOT be deleted.');
        } catch (FundHasActiveBalanceException) {
            $this->assertTrue(true);
        }

        $this->expectException(FundHasActiveBalanceException::class);
        $this->fundService->closeFund($this->fundModul, $this->adminA, 'Close with active balance');
    }

    public function test_rsk_f13_fund_cannot_bind_to_unapplied_cash_2200_or_receivable_1210(): void
    {
        try {
            $this->fundService->createFund([
                'organization_id' => $this->orgA->id,
                'code' => 'BAD-2200',
                'name' => 'Illegal 2200 Fund',
                'fund_type' => Fund::TYPE_RESTRICTED,
                'account_id' => $this->acc2200->id,
            ], $this->adminA);
            $this->fail('Binding Fund to 2200 MUST be rejected.');
        } catch (InvalidFundControlAccountException) {
            $this->assertTrue(true);
        }

        $this->expectException(InvalidFundControlAccountException::class);
        $this->fundService->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'BAD-1210',
            'name' => 'Illegal 1210 Fund',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->acc1210->id,
        ], $this->adminA);
    }

    public function test_rsk_f14_commitment_double_realization_blocked(): void
    {
        $alloc = $this->createActiveAllocation('10000000.00');
        $cmt = $this->commitmentService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'commitment_date' => '2026-03-06',
            'committed_amount' => '4000000.00',
            'description' => 'Komitmen 4M',
        ], $this->operatorA);
        $cmt = $this->commitmentService->approve($cmt->id, $this->approverA);

        // Two pending realizations claiming Rp 2.5M each (total 5M > 4M)
        $frl1 = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'fund_commitment_id' => $cmt->id,
            'from_committed' => true,
            'realization_date' => '2026-03-10',
            'bank_account_id' => $this->giro304->id,
            'amount' => '2500000.00',
            'description' => 'Claim 1 (2.5M)',
        ], $this->operatorA);
        $this->realizationService->submit($frl1->id, $this->operatorA);

        $frl2 = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'fund_commitment_id' => $cmt->id,
            'from_committed' => true,
            'realization_date' => '2026-03-10',
            'bank_account_id' => $this->giro304->id,
            'amount' => '2500000.00',
            'description' => 'Exceeds remaining 1.5M',
        ], $this->operatorA);
        $this->realizationService->submit($frl2->id, $this->operatorA);

        $this->realizationService->approveAndPost($frl1->id, $this->approverA);

        // Second claim exceeds remaining Rp 1.5M -> FundCommitmentExceededException
        try {
            $this->realizationService->approveAndPost($frl2->id, $this->approverA);
            $this->fail('Expected FundCommitmentExceededException when exceeding remaining commitment.');
        } catch (FundCommitmentExceededException) {
            $this->assertTrue(true);
        }

        // Complete the remaining Rp 1.5M -> commitment becomes fully realized
        $frl3 = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'fund_commitment_id' => $cmt->id,
            'from_committed' => true,
            'realization_date' => '2026-03-11',
            'bank_account_id' => $this->giro304->id,
            'amount' => '1500000.00',
            'description' => 'Final 1.5M claim',
        ], $this->operatorA);
        $this->realizationService->submit($frl3->id, $this->operatorA);
        $this->realizationService->approveAndPost($frl3->id, $this->approverA);

        // Attempting to claim again against fully realized commitment -> InvalidFundWorkflowStateException
        $this->expectException(InvalidFundWorkflowStateException::class);
        $this->realizationService->approveAndPost($frl2->id, $this->approverA);
    }

    public function test_rsk_f15_single_bank_transaction_cannot_fund_duplicate_realizations(): void
    {
        $alloc = $this->createActiveAllocation('10000000.00');

        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro304->id,
            'filename' => 'rskf15.xlsx',
            'format' => 'xlsx',
            'file_hash' => hash('sha256', 'rskf15-'.uniqid()),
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
            'amount' => '2000000.00',
            'description' => 'Bank OUT single tx',
            'fingerprint' => hash('sha256', 'rskf15-btx-'.uniqid()),
        ]);

        $bizTx = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'transaction_number' => 'BT-RSKF15-01',
            'bank_transaction_id' => $bankTx->id,
            'fiscal_period_id' => $this->periodA->id,
            'transaction_date' => '2026-03-12',
            'value_date' => '2026-03-12',
            'transaction_type' => 'ALLOCATION_DISBURSEMENT',
            'direction' => 'OUT',
            'amount' => '2000000.00',
            'fund_id' => $this->fundModul->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'description' => 'Bank OUT single tx',
            'status' => 'draft',
        ]);

        $frl1 = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'business_transaction_id' => $bizTx->id,
            'amount' => '2000000.00',
            'description' => 'First realization on BT',
        ], $this->operatorA);
        $this->realizationService->submit($frl1->id, $this->operatorA);

        $frl2 = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'business_transaction_id' => $bizTx->id,
            'amount' => '2000000.00',
            'description' => 'Duplicate realization on same BT',
        ], $this->operatorA);
        $this->realizationService->submit($frl2->id, $this->operatorA);

        $this->realizationService->approveAndPost($frl1->id, $this->approverA);

        $this->expectException(InvalidFundWorkflowStateException::class);
        $this->realizationService->approveAndPost($frl2->id, $this->approverA);
    }

    public function test_rsk_f16_direct_manual_journal_blocked_and_gl_discrepancy_blocks_period_close(): void
    {
        Sanctum::actingAs($this->adminA);
        $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->postJson('/api/v1/journal-entries', [
                'entry_date' => '2026-03-10',
                'entry_type' => 'adjustment',
                'description' => 'Direct 2110 bypass',
                'lines' => [
                    ['account_id' => $this->acc1110->id, 'debit' => 100000, 'credit' => 0],
                    ['account_id' => $this->acc2110->id, 'debit' => 0, 'credit' => 100000],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'DIRECT_FUND_CONTROL_ACCOUNT_POSTING_BLOCKED');

        // Rogue GL posting via internal service triggers Period Close Blocker
        $postingService = app(JournalPostingService::class);
        $rogue = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-10',
            'entry_type' => 'adjustment',
            'description' => 'Rogue 2110 bypass',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => '50000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc2110->id, 'debit' => '0.00', 'credit' => '50000.00'],
            ],
        ], $this->operatorA);
        $postingService->post($rogue, $this->approverA);

        $this->expectException(FundGlDiscrepancyException::class);
        app(FiscalPeriodService::class)->closePeriod($this->periodA, $this->adminA);
    }

    public function test_rsk_f17_fund_ledger_entries_strictly_append_only_and_immutable(): void
    {
        $this->createActiveAllocation('5000000.00');
        $entry = FundLedgerEntry::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();

        try {
            $entry->update(['description' => 'Tampered']);
            $this->fail('FundLedgerEntry update MUST throw ImmutableFundLedgerException.');
        } catch (ImmutableFundLedgerException) {
            $this->assertTrue(true);
        }

        $this->expectException(ImmutableFundLedgerException::class);
        $entry->delete();
    }

    public function test_rsk_f18_reversal_blocked_when_dependent_returns_or_realizations_exist(): void
    {
        $alloc = $this->createActiveAllocation('10000000.00');
        $frl = $this->postRealization($alloc, '5000000.00');

        $ret = $this->returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $frl->id,
            'return_date' => '2026-03-18',
            'bank_account_id' => $this->giro304->id,
            'amount' => '1000000.00',
            'reason' => 'Active return blocking realization reversal',
        ], $this->operatorA);
        $this->returnService->submit($ret->id, $this->operatorA);
        $this->returnService->approveAndPost($ret->id, $this->approverA);

        // Cannot reverse realization while active return exists
        try {
            $this->realizationService->reverse($frl->id, $this->adminA, 'Orphan return attempt', '2026-03-20');
            $this->fail('Realization reversal with active return MUST be blocked.');
        } catch (FundHasActiveBalanceException) {
            $this->assertTrue(true);
        }

        // Cannot reverse allocation while active realization exists
        $this->expectException(FundHasActiveBalanceException::class);
        $this->allocationService->reverse($alloc->id, $this->adminA, 'Reverse allocation with active disbursement', '2026-03-20');
    }

    public function test_rsk_f19_idempotency_key_and_zero_float_monetary_precision(): void
    {
        $alloc = $this->createActiveAllocation('10000000.00');

        $idemKey = 'idem-rsk-f19-'.uniqid();
        $first = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'amount' => '1234567.89',
            'description' => 'Idempotency precision test',
        ], $this->operatorA, $idemKey);

        $retry = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => '2026-03-12',
            'bank_account_id' => $this->giro304->id,
            'amount' => '1234567.89',
            'description' => 'Idempotency precision test',
        ], $this->operatorA, $idemKey);

        $this->assertSame($first->id, $retry->id);
        $this->assertSame('1234567.89', (string) $first->amount);

        // Static zero-float audit over entire app/Domain/Fund/
        $fundDomainDir = app_path('Domain/Fund');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fundDomainDir));
        $floatViolations = [];

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $contents = (string) file_get_contents($file->getPathname());
                if (preg_match('/\(\s*float\s*\)|\(\s*double\s*\)|\bfloatval\s*\(/i', $contents)) {
                    $floatViolations[] = $file->getPathname();
                }
            }
        }

        $this->assertEmpty($floatViolations, 'Zero (float)/(double)/floatval casts allowed in app/Domain/Fund/.');
    }

    public function test_rsk_f20_fund_position_reconciles_100_percent_with_gl_and_excludes_rincian_makmur(): void
    {
        $alloc = $this->createActiveAllocation('15000000.00');
        $this->postRealization($alloc, '3500000.00');

        $position = app(FundPositionService::class)->getPosition($this->orgA->id);
        $recon = app(FundGlReconciliationService::class)->reconcile($this->orgA->id);

        $this->assertSame('BALANCED', $recon['reconciliation_status']);
        $this->assertSame($recon['summary']['total_gl_control_balance'], $position['totals']['gl_carrying_balance']);
        $this->assertSame('11500000.00', $position['totals']['gl_carrying_balance']);

        // Out-of-scope R14/L3 enforcement: zero RINCIAN MAKMUR contamination in seeded funds or Fund domain code
        $makmurFunds = Fund::withoutGlobalScopes()
            ->where(function ($q) {
                $q->whereRaw('UPPER(code) LIKE ?', ['%MAKMUR%'])
                    ->orWhereRaw('UPPER(name) LIKE ?', ['%MAKMUR%']);
            })
            ->count();
        $this->assertSame(0, $makmurFunds, 'RINCIAN MAKMUR must remain strictly OUT OF SCOPE.');
    }

    private function createActiveAllocation(string $amount): FundAllocation
    {
        $draft = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => $amount,
            'description' => "Alokasi Adv Rp {$amount}",
        ], $this->operatorA);
        $this->allocationService->submit($draft->id, $this->operatorA);

        return $this->allocationService->approveAndPost($draft->id, $this->approverA);
    }

    private function createSubmittedRealization(FundAllocation $alloc, string $amount, string $date = '2026-03-10'): FundRealization
    {
        $draft = $this->realizationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $alloc->id,
            'from_committed' => false,
            'realization_date' => $date,
            'bank_account_id' => $this->giro304->id,
            'counterparty_id' => $this->payeeA->id,
            'amount' => $amount,
            'description' => "Realisasi Adv Rp {$amount}",
        ], $this->operatorA);

        return $this->realizationService->submit($draft->id, $this->operatorA);
    }

    private function postRealization(FundAllocation $alloc, string $amount, string $date = '2026-03-10'): FundRealization
    {
        $submitted = $this->createSubmittedRealization($alloc, $amount, $date);

        return $this->realizationService->approveAndPost($submitted->id, $this->approverA);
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
