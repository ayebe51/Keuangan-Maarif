<?php

namespace Tests\Feature;

use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Bank\Services\RunningBalanceValidator;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\ReconciliationEventType;
use App\Domain\Reconciliation\Exceptions\ImmutableReconciliationException;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationEvent;
use App\Domain\Reconciliation\Models\ReconciliationItem;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReconciliationSchemaAndRemediationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $adminA;

    private User $viewerA;

    private User $noPermUser;

    private BankAccount $giro308;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->adminA = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();

        $this->viewerA = User::create([
            'name' => 'Viewer P10.1',
            'email' => 'viewer-p101@test.org',
            'password' => bcrypt('password123'),
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        $this->viewerA->assignRole(Role::findByName(Role::REPORT_VIEWER, 'sanctum'));

        $this->noPermUser = User::create([
            'name' => 'No Perm P10.1',
            'email' => 'noperm-p101@test.org',
            'password' => bcrypt('password123'),
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);

        $this->giro308 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('account_number', '0106-01-000308-30-8')
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_bank_transaction_hydrates_classified_status_and_uses_bcmath_without_float_drift(): void
    {
        $tx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'transaction_date' => '2026-03-10',
            'value_date' => '2026-03-10',
            'direction' => BankTransactionDirection::IN,
            'amount' => '852000.00',
            'balance_after' => '72977396.20',
            'description' => 'MI Darwata Classified Status Test',
            'fingerprint' => hash('sha256', 'p101-classified-'.uniqid()),
            'status' => BankTransactionStatus::CLASSIFIED,
            'reconciliation_status' => BankReconciliationStatus::UNRECONCILED,
        ]);

        $fresh = BankTransaction::withoutGlobalScopes()->findOrFail($tx->id);
        $this->assertSame(BankTransactionStatus::CLASSIFIED, $fresh->status);
        $this->assertSame(BankReconciliationStatus::UNRECONCILED, $fresh->reconciliation_status);
        $this->assertSame('852000.00', (string) $fresh->amount);
        $this->assertSame('72977396.20', (string) $fresh->balance_after);
    }

    public function test_running_balance_validator_operates_with_exact_bcmath_precision(): void
    {
        $validator = app(RunningBalanceValidator::class);

        // Exact Golden Giro 308 arithmetic: 72125396.20 + 9077695.00 - 5539.00 = 81197552.20
        $discrepancies = $validator->validate([
            [
                'row_index' => 1,
                'direction' => BankTransactionDirection::IN,
                'amount' => '9077695.00',
                'balance_after' => '81203091.20',
                'date' => '2026-03-01',
            ],
            [
                'row_index' => 2,
                'direction' => BankTransactionDirection::OUT,
                'amount' => '5539.00',
                'balance_after' => '81197552.20',
                'date' => '2026-03-02',
            ],
        ]);
        $this->assertEmpty($discrepancies);

        // Gap of 0.02 must trigger discrepancy cleanly with exact decimal formatting
        $errors = $validator->validate([
            [
                'row_index' => 1,
                'direction' => BankTransactionDirection::IN,
                'amount' => '100.00',
                'balance_after' => '100.00',
                'date' => '2026-03-01',
            ],
            [
                'row_index' => 2,
                'direction' => BankTransactionDirection::IN,
                'amount' => '50.00',
                'balance_after' => '150.02',
                'date' => '2026-03-02',
            ],
        ]);

        $this->assertCount(1, $errors);
        $this->assertSame('150.00', $errors[0]['expected_balance']);
        $this->assertSame('150.02', $errors[0]['reported_balance']);
        $this->assertSame('0.02', $errors[0]['discrepancy']);
    }

    public function test_reconciliation_events_and_completed_items_are_strictly_immutable_in_models(): void
    {
        $periodId = DB::table('fiscal_periods')->where('organization_id', $this->orgA->id)->value('id');

        $recon = Reconciliation::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $periodId,
            'reconciliation_number' => 'REC/LPM/1/2026/03/00001',
            'reconciliation_date' => '2026-03-31',
            'period_start' => '2026-03-01',
            'period_end' => '2026-03-31',
            'statement_opening_balance' => '1000000.00',
            'bank_balance' => '1000000.00',
            'ledger_opening_balance' => '1000000.00',
            'book_balance' => '1000000.00',
            'difference' => '0.00',
            'unexplained_difference' => '0.00',
            'status' => Reconciliation::STATUS_COMPLETED,
            'created_by' => $this->adminA->id,
        ]);

        $event = ReconciliationEvent::create([
            'organization_id' => $this->orgA->id,
            'reconciliation_id' => $recon->id,
            'event_type' => ReconciliationEventType::COMPLETED,
            'actor_id' => $this->adminA->id,
            'payload' => ['unexplained_difference' => '0.00'],
        ]);

        // Event update/delete blocked
        try {
            $event->update(['reason' => 'Tamper']);
            $this->fail('ReconciliationEvent update MUST throw ImmutableReconciliationException.');
        } catch (ImmutableReconciliationException) {
            $this->assertTrue(true);
        }

        try {
            $event->delete();
            $this->fail('ReconciliationEvent delete MUST throw ImmutableReconciliationException.');
        } catch (ImmutableReconciliationException) {
            $this->assertTrue(true);
        }

        // Completed Reconciliation item creation & deletion blocked
        $this->expectException(ImmutableReconciliationException::class);
        ReconciliationItem::create([
            'organization_id' => $this->orgA->id,
            'reconciliation_id' => $recon->id,
            'item_type' => 'timing_difference',
            'reconciliation_side' => 'bank',
            'match_level' => 'L4',
            'match_status' => 'pending_approval',
            'amount' => '50000.00',
            'signed_adjustment_amount' => '50000.00',
        ]);
    }

    public function test_rbac_readiness_and_bank_endpoints_enforce_permissions(): void
    {
        // REPORT_VIEWER now holds reconciliation.view per BD-R04
        $this->assertTrue($this->viewerA->hasPermissionTo('reconciliation.view', 'sanctum'));
        $this->assertFalse($this->viewerA->hasPermissionTo('reconciliation.execute', 'sanctum'));

        // Unprivileged user is blocked 403 on bank-transactions & bank-imports
        Sanctum::actingAs($this->noPermUser);
        $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson('/api/v1/bank-transactions')
            ->assertStatus(403);

        $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson('/api/v1/bank-imports')
            ->assertStatus(403);

        // Authorized admin succeeds 200
        Sanctum::actingAs($this->adminA);
        $this->withHeaders(['X-Organization-Id' => (string) $this->orgA->id])
            ->getJson('/api/v1/bank-transactions')
            ->assertStatus(200);
    }
}
