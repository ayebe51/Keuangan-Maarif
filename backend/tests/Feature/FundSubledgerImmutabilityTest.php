<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Fund\Enums\FundLedgerEventType;
use App\Domain\Fund\Exceptions\ImmutableFundLedgerException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundService;
use App\Domain\Fund\Services\FundSubledgerService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class FundSubledgerImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $adminA;

    private User $operatorA;

    private User $approverA;

    private Fund $fundModul;

    private FundAllocationService $allocationService;

    private FundSubledgerService $subledgerService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();

        $this->adminA = User::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Admin Subledger',
            'email' => 'admin-sub@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->adminA->assignRole(Role::ACCOUNTING_ADMIN);

        $this->operatorA = User::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Operator Subledger',
            'email' => 'op-sub@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->operatorA->assignRole(Role::ACCOUNTING_OPERATOR);

        $this->approverA = User::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Approver Subledger',
            'email' => 'app-sub@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->approverA->assignRole(Role::APPROVER);

        $acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2110')->firstOrFail();
        $this->fundModul = app(FundService::class)->createFund([
            'organization_id' => $this->orgA->id,
            'code' => 'FUND-SUB-01',
            'name' => 'Fund Subledger Immutability Test',
            'account_id' => $acc2110->id,
        ], $this->adminA);

        $this->allocationService = app(FundAllocationService::class);
        $this->subledgerService = app(FundSubledgerService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_rsk_f17_fund_ledger_entries_blocks_eloquent_update_and_delete(): void
    {
        $draft = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '12000000.00',
        ], $this->operatorA);
        $this->allocationService->submit($draft->id, $this->operatorA);
        $this->allocationService->approveAndPost($draft->id, $this->approverA);

        $entry = FundLedgerEntry::withoutGlobalScopes()->firstOrFail();

        // Attempt UPDATE -> MUST throw ImmutableFundLedgerException
        try {
            $entry->credit_amount = '1.00';
            $entry->save();
            $this->fail('Expected ImmutableFundLedgerException on UPDATE.');
        } catch (ImmutableFundLedgerException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        // Attempt DELETE -> MUST throw ImmutableFundLedgerException
        $this->expectException(ImmutableFundLedgerException::class);
        $entry->delete();
    }

    public function test_point_in_time_balance_reconstruction_and_gl_linkage_requirement(): void
    {
        // Allocation 1 on 2026-03-05: +10.000.000
        $d1 = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '10000000.00',
        ], $this->operatorA);
        $this->allocationService->submit($d1->id, $this->operatorA);
        $a1 = $this->allocationService->approveAndPost($d1->id, $this->approverA);

        // Allocation 2 on 2026-03-15: +5.000.000
        $d2 = $this->allocationService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'allocation_date' => '2026-03-15',
            'source_type' => FundAllocation::SOURCE_INTERNAL_EARMARK,
            'allocated_amount' => '5000000.00',
        ], $this->operatorA);
        $this->allocationService->submit($d2->id, $this->operatorA);
        $this->allocationService->approveAndPost($d2->id, $this->approverA);

        // Reverse Allocation 1 on 2026-03-20: -10.000.000
        $this->allocationService->reverse($a1->id, $this->adminA, 'Koreksi tanggal 20', '2026-03-20');

        // Reconstruct as of 2026-03-10 -> 10.000.000
        $bal10 = $this->subledgerService->reconstructFundBalances($this->orgA->id, $this->fundModul->id, '2026-03-10');
        $this->assertSame('10000000.00', $bal10['gl_balance']);
        $this->assertSame('10000000.00', $bal10['available_balance']);

        // Reconstruct as of 2026-03-18 -> 15.000.000
        $bal18 = $this->subledgerService->reconstructFundBalances($this->orgA->id, $this->fundModul->id, '2026-03-18');
        $this->assertSame('15000000.00', $bal18['gl_balance']);

        // Reconstruct as of 2026-03-31 -> 5.000.000
        $bal31 = $this->subledgerService->reconstructFundBalances($this->orgA->id, $this->fundModul->id, '2026-03-31');
        $this->assertSame('5000000.00', $bal31['gl_balance']);
        $this->assertSame(3, $bal31['entries_count']);

        // Financial event without journal_entry_id MUST be rejected
        $this->expectException(InvalidArgumentException::class);
        $this->subledgerService->append([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundModul->id,
            'fund_allocation_id' => $d2->id,
            'entry_date' => '2026-03-21',
            'event_type' => FundLedgerEventType::ALLOCATION_POSTED,
            'source_type' => 'fund_allocation',
            'source_id' => $d2->id,
            'journal_entry_id' => null,
            'credit_amount' => '1000.00',
            'description' => 'Illegal financial event without journal',
        ]);
    }
}
