<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P142TenantIsolationMatrixTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $superAdmin;

    private User $adminA;

    private User $operatorA;

    private User $adminB;

    private FiscalPeriod $periodA;

    private FiscalPeriod $periodB;

    private Account $cashA;

    private Account $revA;

    private Account $cashB;

    private Account $revB;

    private Account $fundCtrlB;

    private BankAccount $bankB;

    private Counterparty $counterpartyB;

    private Program $programB;

    private Fund $fundB;

    private Receivable $receivableB;

    private JournalEntry $journalB;

    private BankTransaction $bankTxB;

    private Reconciliation $reconB;

    private int $auditLogBId;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->superAdmin = User::where('email', 'superadmin@maarif.org')->firstOrFail();
        $this->adminA = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->operatorA = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();

        $this->periodA = FiscalPeriod::where('organization_id', $this->orgA->id)->firstOrFail();
        $this->cashA = Account::where('organization_id', $this->orgA->id)->where('code', '1110')->firstOrFail();
        $this->revA = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        // Build complete isolated Tenant B fixture set
        TenantContext::setBypassScoping(true);

        $this->orgB = Organization::create([
            'code' => 'ORG-P142-B',
            'name' => 'LP Maarif Cabang B (Isolated)',
            'type' => 'madrasah',
            'is_active' => true,
        ]);

        $this->adminB = User::create([
            'organization_id' => $this->orgB->id,
            'name' => 'Admin Org B',
            'email' => 'admin.b@p142.test',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $this->adminB->assignRole(Role::ACCOUNTING_ADMIN);

        $this->periodB = FiscalPeriod::create([
            'organization_id' => $this->orgB->id,
            'code' => '2026-03',
            'name' => 'Maret 2026 Org B',
            'year' => 2026,
            'month' => 3,
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        $this->cashB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '1110',
            'name' => 'Kas Org B',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $this->revB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '4100',
            'name' => 'Pendapatan Org B',
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $this->fundCtrlB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '2110',
            'name' => 'Dana Alokasi Org B',
            'account_type' => Account::TYPE_LIABILITY,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $this->bankB = BankAccount::create([
            'organization_id' => $this->orgB->id,
            'bank_name' => 'BRI Org B',
            'account_number' => '9988-01-000111-50-1',
            'account_name' => 'Rekening Rahasia Org B',
            'branch' => 'Banyumas',
            'type' => 'giro',
            'account_id' => $this->cashB->id,
            'is_active' => true,
        ]);

        $this->counterpartyB = Counterparty::create([
            'organization_id' => $this->orgB->id,
            'code' => 'SCH-B-001',
            'name' => 'MI Rahasia Org B',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->programB = Program::create([
            'organization_id' => $this->orgB->id,
            'code' => 'PRG-B-01',
            'name' => 'Program Rahasia Org B',
            'is_active' => true,
        ]);

        $this->fundB = Fund::create([
            'organization_id' => $this->orgB->id,
            'code' => 'FND-B-01',
            'name' => 'Dana Rahasia Org B',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->fundCtrlB->id,
            'program_id' => $this->programB->id,
            'budget_amount' => '1000000.00',
            'status' => Fund::STATUS_ACTIVE,
            'is_active' => true,
        ]);

        $this->receivableB = Receivable::create([
            'organization_id' => $this->orgB->id,
            'fiscal_period_id' => $this->periodB->id,
            'counterparty_id' => $this->counterpartyB->id,
            'receivable_number' => 'INV-B-2026-0001',
            'receivable_type' => 'billing',
            'issue_date' => '2026-03-05',
            'due_date' => '2026-03-25',
            'subtotal_amount' => '500000.00',
            'discount_amount' => '0.00',
            'original_amount' => '500000.00',
            'outstanding_amount' => '500000.00',
            'paid_amount' => '0.00',
            'waived_amount' => '0.00',
            'status' => 'issued',
            'description' => 'Tagihan Rahasia Org B',
            'created_by' => $this->adminB->id,
        ]);

        TenantContext::setBypassScoping(false);
        TenantContext::setTenantId($this->orgB->id);

        $this->journalB = app(JournalPostingService::class)->createDraft([
            'organization_id' => $this->orgB->id,
            'entry_date' => '2026-03-10',
            'description' => 'Jurnal Rahasia Org B',
            'lines' => [
                ['account_id' => $this->cashB->id, 'debit' => '250000.00', 'credit' => '0.00'],
                ['account_id' => $this->revB->id, 'debit' => '0.00', 'credit' => '250000.00'],
            ],
        ], $this->adminB);

        $this->bankTxB = BankTransaction::create([
            'organization_id' => $this->orgB->id,
            'bank_account_id' => $this->bankB->id,
            'transaction_date' => '2026-03-10',
            'direction' => BankTransactionDirection::IN->value,
            'amount' => '250000.00',
            'description' => 'Mutasi Rahasia Org B',
            'fingerprint' => hash('sha256', 'p142-org-b-tx-1'),
            'status' => BankTransactionStatus::UNMATCHED->value,
        ]);

        $this->reconB = Reconciliation::create([
            'organization_id' => $this->orgB->id,
            'bank_account_id' => $this->bankB->id,
            'fiscal_period_id' => $this->periodB->id,
            'reconciliation_number' => 'REC/ORGB/2026/03/00001',
            'reconciliation_date' => '2026-03-31',
            'period_start' => '2026-03-01',
            'period_end' => '2026-03-31',
            'bank_balance' => '250000.00',
            'book_balance' => '250000.00',
            'difference' => '0.00',
            'unexplained_difference' => '0.00',
            'status' => 'draft',
            'created_by' => $this->adminB->id,
        ]);

        $auditB = AuditService::log(
            action: 'ORG_B_SECRET_ACTION',
            modelType: Organization::class,
            modelId: $this->orgB->id,
            notes: 'Catatan Audit Rahasia Org B',
            userId: $this->adminB->id,
            organizationId: $this->orgB->id
        );
        $this->auditLogBId = (int) $auditB->id;

        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_sec_p14_06_dual_vector_header_and_body_or_query_tenant_spoofing_is_blocked(): void
    {
        Sanctum::actingAs($this->adminA);

        // 1. Header alone pointing to Org B -> 403 CROSS_TENANT_VIOLATION
        $this->withHeader('X-Organization-ID', (string) $this->orgB->id)
            ->getJson('/api/v1/journal-entries')
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // 2. Dual-vector attack: VALID header (Org A) + SPOOFED query param (organization_id=Org B) -> 403!
        $this->withHeader('X-Organization-ID', (string) $this->orgA->id)
            ->getJson('/api/v1/journal-entries?organization_id='.$this->orgB->id)
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // 3. Dual-vector attack: VALID header (Org A) + SPOOFED JSON body (organization_id=Org B) -> 403!
        $this->withHeader('X-Organization-ID', (string) $this->orgA->id)
            ->postJson('/api/v1/programs', [
                'organization_id' => $this->orgB->id,
                'code' => 'PRG-SPOOF',
                'name' => 'Spoofed Org B Program',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // 4. Legitimate dual header + matching body succeeds
        $this->withHeader('X-Organization-ID', (string) $this->orgA->id)
            ->postJson('/api/v1/programs', [
                'organization_id' => $this->orgA->id,
                'code' => 'PRG-LEGIT-A',
                'name' => 'Program Sah Org A',
            ])
            ->assertStatus(201);
    }

    public function test_sec_p14_07_direct_url_idor_and_list_leakage_blocked_across_all_ten_modules(): void
    {
        Sanctum::actingAs($this->adminA);

        // Direct show/read of Org B resources MUST return 403 or 404 (never 200)
        $forbiddenOrMissing = [
            '/api/v1/organizations/'.$this->orgB->id,
            '/api/v1/users/'.$this->adminB->id,
            '/api/v1/bank-accounts/'.$this->bankB->id,
            '/api/v1/counterparties/'.$this->counterpartyB->id,
            '/api/v1/programs/'.$this->programB->id,
            '/api/v1/funds/'.$this->fundB->id,
            '/api/v1/journal-entries/'.$this->journalB->id,
            '/api/v1/receivables/'.$this->receivableB->id,
            '/api/v1/bank-transactions/'.$this->bankTxB->id,
            '/api/v1/reconciliations/'.$this->reconB->id,
            '/api/v1/audit-logs/'.$this->auditLogBId,
        ];

        foreach ($forbiddenOrMissing as $uri) {
            $status = $this->getJson($uri)->getStatusCode();
            $this->assertTrue(
                in_array($status, [403, 404], true),
                "Org A user accessing Org B URI {$uri} returned HTTP {$status}, expected 403 or 404."
            );
        }

        // Direct mutations against Org B resources MUST fail (403/404)
        $this->assertContains($this->putJson('/api/v1/accounts/'.$this->cashB->id, ['name' => 'Hacked'])->getStatusCode(), [403, 404]);
        $this->assertContains($this->postJson('/api/v1/fiscal-periods/'.$this->periodB->id.'/close')->getStatusCode(), [403, 404]);
        $this->assertContains($this->postJson('/api/v1/journal-entries/'.$this->journalB->id.'/post')->getStatusCode(), [403, 404]);
        $this->assertContains($this->putJson('/api/v1/funds/'.$this->fundB->id, ['name' => 'Hacked'])->getStatusCode(), [403, 404]);
        $this->assertContains($this->putJson('/api/v1/users/'.$this->adminB->id, ['name' => 'Hacked'])->getStatusCode(), [403, 404]);

        // List endpoints for Org A MUST NEVER contain any Org B strings/records
        foreach ([
            '/api/v1/organizations',
            '/api/v1/users',
            '/api/v1/bank-accounts',
            '/api/v1/counterparties',
            '/api/v1/programs',
            '/api/v1/funds',
            '/api/v1/journal-entries',
            '/api/v1/receivables',
            '/api/v1/bank-transactions',
            '/api/v1/reconciliations',
            '/api/v1/audit-logs',
        ] as $listUri) {
            $body = $this->getJson($listUri)->assertStatus(200)->getContent();
            $this->assertStringNotContainsString('Rahasia Org B', (string) $body, "Leak detected on {$listUri}");
            $this->assertStringNotContainsString('ORG_B_SECRET_ACTION', (string) $body, "Audit leak detected on {$listUri}");
            $this->assertStringNotContainsString('INV-B-2026-0001', (string) $body, "Receivable leak detected on {$listUri}");
            $this->assertStringNotContainsString('REC/ORGB/2026/03/00001', (string) $body, "Recon leak detected on {$listUri}");
        }
    }

    public function test_sec_p14_08_cross_tenant_dimension_injection_on_manual_journal_is_rejected(): void
    {
        Sanctum::actingAs($this->operatorA);

        $baseLines = fn (array $extraDebitLine) => [
            'entry_date' => $this->periodA->start_date->format('Y-m-d'),
            'description' => 'Cross-tenant dimension attack test',
            'lines' => [
                array_merge(['account_id' => $this->cashA->id, 'debit' => '50000.00', 'credit' => '0.00'], $extraDebitLine),
                ['account_id' => $this->revA->id, 'debit' => '0.00', 'credit' => '50000.00'],
            ],
        ];

        // 1. Cross-tenant account_id (Org B cash account)
        $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $this->periodA->start_date->format('Y-m-d'),
            'description' => 'Attack account_id',
            'lines' => [
                ['account_id' => $this->cashB->id, 'debit' => '50000.00', 'credit' => '0.00'],
                ['account_id' => $this->revA->id, 'debit' => '0.00', 'credit' => '50000.00'],
            ],
        ])->assertStatus(403)->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // 2. Cross-tenant bank_account_id
        $this->postJson('/api/v1/journal-entries', $baseLines(['bank_account_id' => $this->bankB->id]))
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // 3. Cross-tenant counterparty_id
        $this->postJson('/api/v1/journal-entries', $baseLines(['counterparty_id' => $this->counterpartyB->id]))
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // 4. Cross-tenant fund_id
        $this->postJson('/api/v1/journal-entries', $baseLines(['fund_id' => $this->fundB->id]))
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // 5. Cross-tenant receivable_id (GAP-P14-05a)
        $this->postJson('/api/v1/journal-entries', $baseLines(['receivable_id' => $this->receivableB->id]))
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // 6. Cross-tenant program_id (GAP-P14-05a)
        $this->postJson('/api/v1/journal-entries', $baseLines(['program_id' => $this->programB->id]))
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        // Verify zero journals were created in Org A
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count());
    }

    public function test_sec_p14_09_super_admin_tenant_switching_enforces_strict_boundary(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // 1. Switch to Org B -> sees ONLY Org B's journal and audit logs
        $journalsBody = $this->withHeader('X-Organization-ID', (string) $this->orgB->id)
            ->getJson('/api/v1/journal-entries')
            ->assertStatus(200)
            ->getContent();
        $this->assertStringContainsString('Jurnal Rahasia Org B', (string) $journalsBody);

        $auditBody = $this->withHeader('X-Organization-ID', (string) $this->orgB->id)
            ->getJson('/api/v1/audit-logs')
            ->assertStatus(200)
            ->getContent();
        $this->assertStringContainsString('ORG_B_SECRET_ACTION', (string) $auditBody);

        // 2. Switch to Org A -> Org B data completely invisible
        $orgAJournals = $this->withHeader('X-Organization-ID', (string) $this->orgA->id)
            ->getJson('/api/v1/journal-entries')
            ->assertStatus(200)
            ->getContent();
        $this->assertStringNotContainsString('Jurnal Rahasia Org B', (string) $orgAJournals);

        // 3. Invalid X-Organization-ID returns 404
        $this->withHeader('X-Organization-ID', '9999999')
            ->getJson('/api/v1/journal-entries')
            ->assertStatus(404);
    }
}
