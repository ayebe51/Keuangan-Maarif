<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\DTOs\BankTransferContext;
use App\Domain\Accounting\Enums\TransferPairingStatus;
use App\Domain\Accounting\Exceptions\InvalidBankTransferContextException;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\BankTransferPostingCoordinator;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Fund\Services\FundReturnService;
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
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P21_1_LegacyFundDecommissionAndBankTransferExceptionTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $operatorA;

    private User $approverA;

    private User $adminB;

    private FiscalPeriod $periodA;

    private Fund $fundA;

    private BankAccount $bank308;

    private BankAccount $bank304;

    private Counterparty $cpInternal;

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
            'code' => 'ORG-P211-B',
            'name' => 'Organisasi Uji P21.1 B',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->adminA = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->operatorA = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->approverA = User::where('email', 'approver@maarif-cilacap.org')->firstOrFail();

        $this->adminB = User::create([
            'organization_id' => $this->orgB->id,
            'name' => 'Admin Org B P211',
            'email' => 'admin-p211-b@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->adminB->assignRole(Role::ACCOUNTING_ADMIN);

        $this->periodA = FiscalPeriod::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->firstOrFail();
        $this->fundA = Fund::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('code', 'DANA-ABADI')
            ->firstOrFail();
        $this->bank308 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('account_number', 'LIKE', '%308%')
            ->firstOrFail();
        $this->bank304 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('account_number', 'LIKE', '%304%')
            ->firstOrFail();
        $this->cpInternal = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('code', 'INTERNAL-MAARIF')
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_p0_01_all_four_legacy_fund_endpoints_return_410_gone_with_zero_side_effects(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        // Prepare one canonical allocation so allocationId exists
        $allocService = app(FundAllocationService::class);
        $draft = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundA->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '5000000.00',
        ], $this->operatorA);
        $allocService->submit($draft->id, $this->operatorA);
        $allocation = $allocService->approveAndPost($draft->id, $this->approverA);

        $beforeAllocCount = FundAllocation::withoutGlobalScopes()->count();
        $beforeAllocSnapshot = $allocation->fresh()->only(['allocated_amount', 'committed_amount', 'disbursed_amount', 'returned_amount', 'status']);
        $beforeJeCount = JournalEntry::withoutGlobalScopes()->count();
        $beforeLedgerCount = FundLedgerEntry::withoutGlobalScopes()->count();
        $beforeAuditCount = AuditLog::withoutGlobalScopes()->count();

        Sanctum::actingAs($this->adminA);
        $headers = ['X-Tenant-ID' => (string) $this->orgA->id];

        $cases = [
            [
                'url' => "/api/v1/funds/{$this->fundA->id}/allocate",
                'payload' => ['fiscal_period_id' => $this->periodA->id, 'allocated_amount' => '1000000.00'],
                'deprecated' => 'POST /api/v1/funds/{id}/allocate',
                'replacement' => 'POST /api/v1/fund-allocations',
            ],
            [
                'url' => "/api/v1/funds/allocations/{$allocation->id}/commit",
                'payload' => ['amount' => '500000.00'],
                'deprecated' => 'POST /api/v1/funds/allocations/{allocationId}/commit',
                'replacement' => 'POST /api/v1/fund-commitments',
            ],
            [
                'url' => "/api/v1/funds/allocations/{$allocation->id}/disburse",
                'payload' => ['amount' => '500000.00'],
                'deprecated' => 'POST /api/v1/funds/allocations/{allocationId}/disburse',
                'replacement' => 'POST /api/v1/fund-realizations',
            ],
            [
                'url' => "/api/v1/funds/allocations/{$allocation->id}/return",
                'payload' => ['amount' => '100000.00'],
                'deprecated' => 'POST /api/v1/funds/allocations/{allocationId}/return',
                'replacement' => 'POST /api/v1/fund-returns',
            ],
        ];

        foreach ($cases as $case) {
            $res = $this->postJson($case['url'], $case['payload'], $headers);
            $res->assertStatus(410)
                ->assertJson([
                    'error' => 'LEGACY_FUND_ENDPOINT_GONE',
                    'code' => 'LEGACY_FUND_ENDPOINT_GONE',
                    'deprecated_endpoint' => $case['deprecated'],
                    'replacement_endpoint' => $case['replacement'],
                ])
                ->assertJsonStructure([
                    'error',
                    'code',
                    'message',
                    'deprecated_endpoint',
                    'replacement_endpoint',
                    'canonical_workflow',
                ]);
        }

        // Verify ZERO DB side effects (no fund_allocations mutation, no JE, no ledger, no audit)
        $this->assertSame($beforeAllocCount, FundAllocation::withoutGlobalScopes()->count());
        $this->assertSame(
            $beforeAllocSnapshot,
            $allocation->fresh()->only(['allocated_amount', 'committed_amount', 'disbursed_amount', 'returned_amount', 'status'])
        );
        $this->assertSame($beforeJeCount, JournalEntry::withoutGlobalScopes()->count());
        $this->assertSame($beforeLedgerCount, FundLedgerEntry::withoutGlobalScopes()->count());
        $this->assertSame($beforeAuditCount, AuditLog::withoutGlobalScopes()->count());
    }

    public function test_p0_01_legacy_endpoints_preserve_auth_and_tenant_isolation_guards(): void
    {
        // Unauthenticated -> 401
        $this->postJson("/api/v1/funds/{$this->fundA->id}/allocate", [])->assertStatus(401);

        // Cross-tenant header tampering -> 403 CROSS_TENANT_VIOLATION before reaching controller
        Sanctum::actingAs($this->adminB);
        $this->postJson("/api/v1/funds/{$this->fundA->id}/allocate", [], [
            'X-Organization-ID' => (string) $this->orgA->id,
        ])->assertStatus(403)->assertJsonFragment(['error' => 'CROSS_TENANT_VIOLATION']);
    }

    public function test_p0_01_fund_service_legacy_mutation_methods_are_hard_blocked_internally(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        $allocService = app(FundAllocationService::class);
        $draft = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundA->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '3000000.00',
        ], $this->operatorA);
        $allocService->submit($draft->id, $this->operatorA);
        $allocation = $allocService->approveAndPost($draft->id, $this->approverA);

        $fundService = app(FundService::class);
        $beforeAllocCount = FundAllocation::withoutGlobalScopes()->count();
        $beforeSnapshot = $allocation->fresh()->only(['allocated_amount', 'committed_amount', 'disbursed_amount', 'returned_amount']);

        foreach ([
            fn () => $fundService->createAllocation([
                'organization_id' => $this->orgA->id,
                'fund_id' => $this->fundA->id,
                'fiscal_period_id' => $this->periodA->id,
                'allocated_amount' => '1000000.00',
            ], $this->adminA),
            fn () => $fundService->commit($allocation, '500000.00', $this->adminA),
            fn () => $fundService->disburse($allocation, '500000.00', false, $this->adminA),
            fn () => $fundService->returnFunds($allocation, '100000.00', $this->adminA),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected InvalidFundWorkflowStateException for disabled legacy FundService method.');
            } catch (InvalidFundWorkflowStateException $e) {
                $this->assertStringContainsString('TD-F03', $e->getMessage());
            }
        }

        $this->assertSame($beforeAllocCount, FundAllocation::withoutGlobalScopes()->count());
        $this->assertSame(
            $beforeSnapshot,
            $allocation->fresh()->only(['allocated_amount', 'committed_amount', 'disbursed_amount', 'returned_amount'])
        );
    }

    public function test_p0_01_canonical_phase_9_lifecycle_remains_fully_operational(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        $allocService = app(FundAllocationService::class);
        $commitService = app(FundCommitmentService::class);
        $realService = app(FundRealizationService::class);
        $returnService = app(FundReturnService::class);

        $aDraft = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundA->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '4000000.00',
        ], $this->operatorA);
        $allocService->submit($aDraft->id, $this->operatorA);
        $allocation = $allocService->approveAndPost($aDraft->id, $this->approverA);

        $cDraft = $commitService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocation->id,
            'commitment_date' => '2026-03-06',
            'committed_amount' => '1500000.00',
            'description' => 'Komitmen kanonik P21.1',
        ], $this->operatorA);
        $commitment = $commitService->approve($cDraft->id, $this->approverA);

        $rDraft = $realService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_allocation_id' => $allocation->id,
            'fund_commitment_id' => $commitment->id,
            'from_committed' => true,
            'realization_date' => '2026-03-07',
            'bank_account_id' => $this->bank304->id,
            'amount' => '1500000.00',
            'description' => 'Realisasi kanonik P21.1',
        ], $this->operatorA);
        $realService->submit($rDraft->id, $this->operatorA);
        $realization = $realService->approveAndPost($rDraft->id, $this->approverA);

        $retDraft = $returnService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_realization_id' => $realization->id,
            'return_date' => '2026-03-08',
            'bank_account_id' => $this->bank304->id,
            'amount' => '250000.00',
            'reason' => 'LPJ sisa kegiatan P21.1',
        ], $this->operatorA);
        $returnService->submit($retDraft->id, $this->operatorA);
        $returnService->approveAndPost($retDraft->id, $this->approverA);

        $allocation->refresh();
        $this->assertSame('4000000.00', $allocation->allocated_amount);
        $this->assertSame('0.00', $allocation->committed_amount);
        $this->assertSame('1500000.00', $allocation->disbursed_amount);
        $this->assertSame('250000.00', $allocation->returned_amount);
        $this->assertSame('2750000.00', $allocation->available_amount);
    }

    public function test_p0_06_source_bank_account_null_throws_invalid_bank_transfer_context_exception(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        $legOut = $this->createPairedTransferLeg(bankAccount: null, direction: 'OUT', amount: '1500000.00');
        $legIn = $this->createPairedTransferLeg(bankAccount: $this->bank304, direction: 'IN', amount: '1500000.00');
        $this->linkTransferPair($legOut, $legIn);

        $this->expectException(InvalidBankTransferContextException::class);
        $this->expectExceptionMessage('Source bank account or destination bank account could not be resolved');

        app(BankTransferPostingCoordinator::class)->createTransferJournalDraft($legOut, $this->operatorA);
    }

    public function test_p0_06_destination_bank_account_null_throws_invalid_bank_transfer_context_exception(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        $legOut = $this->createPairedTransferLeg(bankAccount: $this->bank308, direction: 'OUT', amount: '1500000.00');
        $legIn = $this->createPairedTransferLeg(bankAccount: null, direction: 'IN', amount: '1500000.00');
        $this->linkTransferPair($legOut, $legIn);

        $this->expectException(InvalidBankTransferContextException::class);
        $this->expectExceptionMessage('Source bank account or destination bank account could not be resolved');

        app(BankTransferPostingCoordinator::class)->createTransferJournalDraft($legOut, $this->operatorA);
    }

    public function test_p0_06_identical_source_and_destination_bank_accounts_throw_invalid_bank_transfer_context(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        // 1. Direct DTO validation
        try {
            new BankTransferContext(
                sourceBankAccountId: $this->bank308->id,
                destinationBankAccountId: $this->bank308->id
            );
            $this->fail('Expected InvalidBankTransferContextException for identical accounts.');
        } catch (InvalidBankTransferContextException $e) {
            $this->assertStringContainsString('cannot be identical', $e->getMessage());
        }

        // 2. Coordinator validation on paired legs pointing to identical bank account
        $legOut = $this->createPairedTransferLeg(bankAccount: $this->bank308, direction: 'OUT', amount: '900000.00');
        $legIn = $this->createPairedTransferLeg(bankAccount: $this->bank308, direction: 'IN', amount: '900000.00');
        $this->linkTransferPair($legOut, $legIn);

        $this->expectException(InvalidBankTransferContextException::class);
        app(BankTransferPostingCoordinator::class)->createTransferJournalDraft($legOut, $this->operatorA);
    }

    public function test_p0_06_invalid_bank_transfer_context_renders_http_422_json_via_api(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        $legOut = $this->createPairedTransferLeg(bankAccount: null, direction: 'OUT', amount: '2000000.00');
        $legIn = $this->createPairedTransferLeg(bankAccount: $this->bank304, direction: 'IN', amount: '2000000.00');
        $this->linkTransferPair($legOut, $legIn);

        // Exercise canonical Laravel HTTP exception rendering pipeline in bootstrap/app.php
        Route::post('/api/v1/_p211_test_invalid_transfer_context', function () use ($legOut) {
            app(BankTransferPostingCoordinator::class)->createTransferJournalDraft($legOut, $this->operatorA);
        });

        Sanctum::actingAs($this->approverA);
        $res = $this->postJson('/api/v1/_p211_test_invalid_transfer_context', [], [
            'X-Organization-ID' => (string) $this->orgA->id,
        ]);

        $res->assertStatus(422)
            ->assertJsonFragment(['error' => 'INVALID_BANK_TRANSFER_CONTEXT']);
    }

    public function test_p0_06_valid_bank_transfer_pairing_and_compound_draft_still_succeeds(): void
    {
        TenantContext::setTenantId($this->orgA->id);

        $legOut = $this->createPairedTransferLeg(bankAccount: $this->bank308, direction: 'OUT', amount: '2500000.00', paired: false);
        $legIn = $this->createPairedTransferLeg(bankAccount: $this->bank304, direction: 'IN', amount: '2500000.00', paired: false);

        $coordinator = app(BankTransferPostingCoordinator::class);
        $pairResult = $coordinator->detectAndPair($legOut, $this->operatorA);
        $this->assertTrue($pairResult->isPaired());

        $draft = $coordinator->createTransferJournalDraft($legOut->fresh(), $this->operatorA);
        $this->assertSame(JournalEntry::STATUS_DRAFT, $draft->status);
        $this->assertCount(2, $draft->lines);
        $this->assertCount(2, $draft->sources);
    }

    private function createPairedTransferLeg(
        ?BankAccount $bankAccount,
        string $direction,
        string $amount,
        bool $paired = true
    ): BusinessTransaction {
        $bankTxId = null;
        if ($bankAccount !== null) {
            $bankTx = BankTransaction::create([
                'organization_id' => $this->orgA->id,
                'bank_account_id' => $bankAccount->id,
                'transaction_date' => '2026-03-15',
                'value_date' => '2026-03-15',
                'description' => "Transfer P21.1 {$direction}",
                'reference_number' => 'REF-P211-'.uniqid(),
                'direction' => $direction === 'OUT' ? BankTransactionDirection::OUT : BankTransactionDirection::IN,
                'amount' => $amount,
                'fingerprint' => hash('sha256', uniqid('fp_p211_', true)),
                'balance_after' => '10000000.00',
            ]);
            $bankTxId = $bankTx->id;
        }

        return BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'transaction_number' => 'BT-P211-'.uniqid(),
            'bank_transaction_id' => $bankTxId,
            'fiscal_period_id' => $this->periodA->id,
            'transaction_date' => '2026-03-15',
            'value_date' => '2026-03-15',
            'transaction_type' => 'BANK_TRANSFER',
            'direction' => $direction,
            'amount' => $amount,
            'counterparty_id' => $this->cpInternal->id,
            'description' => "Transfer P21.1 {$direction}",
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'transfer_pairing_status' => $paired ? TransferPairingStatus::PAIRED->value : TransferPairingStatus::PENDING_PAIRING->value,
            'status' => 'pending_approval',
            'created_by' => $this->operatorA->id,
        ]);
    }

    private function linkTransferPair(BusinessTransaction $legOut, BusinessTransaction $legIn): void
    {
        $legOut->update([
            'paired_business_transaction_id' => $legIn->id,
            'transfer_pairing_status' => TransferPairingStatus::PAIRED->value,
        ]);
        $legIn->update([
            'paired_business_transaction_id' => $legOut->id,
            'transfer_pairing_status' => TransferPairingStatus::PAIRED->value,
        ]);
    }
}
