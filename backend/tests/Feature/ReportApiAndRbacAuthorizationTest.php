<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Models\BankAccount;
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

class ReportApiAndRbacAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $superAdmin;

    private User $accountingAdmin;

    private User $operator;

    private User $reconciler;

    private User $approver;

    private User $viewer;

    private User $auditor;

    private Account $acc1120;

    private Account $acc4100;

    private BankAccount $giro308;

    private FiscalPeriod $periodMar;

    private JournalEntry $postedJe;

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
            'code' => 'ORG-B-P117',
            'name' => 'Tenant B P11.7',
            'is_active' => true,
        ]);

        $this->superAdmin = $this->createUser('sa-p117@test.org', Role::SUPER_ADMIN, null);
        $this->accountingAdmin = $this->createUser('admin-p117@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operator = $this->createUser('op-p117@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->reconciler = $this->createUser('rec-p117@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approver = $this->createUser('app-p117@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewer = $this->createUser('view-p117@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->auditor = $this->createUser('aud-p117@test.org', Role::AUDITOR, $this->orgA->id);

        $this->acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->acc4100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

        TenantContext::setTenantId((int) $this->orgA->id);
        $postingService = app(JournalPostingService::class);
        $draft = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-05',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'API-117',
            'description' => 'Penerimaan API Test',
            'lines' => [
                ['account_id' => $this->acc1120->id, 'debit' => '7500000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '7500000.00'],
            ],
        ], $this->accountingAdmin);
        $this->postedJe = $postingService->post($draft, $this->approver);
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_unauthenticated_and_inactive_users_are_blocked_fail_closed(): void
    {
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(401);
        $this->getJson('/api/v1/reports/drill-down?target_type=account&target_id='.$this->acc1120->id)->assertStatus(401);
        $this->getJson('/api/v1/reports/trial-balance/export?format=pdf')->assertStatus(401);

        $inactive = $this->createUser('inactive-p117@test.org', Role::REPORT_VIEWER, $this->orgA->id, false);
        Sanctum::actingAs($inactive);

        $this->getJson('/api/v1/reports/dashboard')->assertStatus(403);
        $this->getJson('/api/v1/reports/drill-down?target_type=account&target_id='.$this->acc1120->id)->assertStatus(403);
        $this->getJson('/api/v1/reports/trial-balance/export?format=pdf')->assertStatus(403);

        // User with zero roles/permissions is also denied 403
        $noRole = User::create([
            'name' => 'norole-p117',
            'email' => 'norole-p117@test.org',
            'password' => bcrypt('password123'),
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        Sanctum::actingAs($noRole);
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(403);
    }

    public function test_all_seven_rbac_roles_enforce_strict_view_vs_export_matrix(): void
    {
        $exportAllowedUsers = [
            [$this->superAdmin, ['X-Organization-ID' => (string) $this->orgA->id]],
            [$this->accountingAdmin, []],
            [$this->viewer, []],
            [$this->auditor, []],
        ];

        foreach ($exportAllowedUsers as [$user, $headers]) {
            Sanctum::actingAs($user);
            $this->withHeaders($headers)
                ->getJson('/api/v1/reports/trial-balance?fiscal_period_id='.$this->periodMar->id)
                ->assertStatus(200)
                ->assertJsonPath('summary.is_balanced', true);

            $this->withHeaders($headers)
                ->getJson('/api/v1/reports/drill-down?target_type=journal_entry&target_id='.$this->postedJe->id)
                ->assertStatus(200);

            $pdfRes = $this->withHeaders($headers)
                ->get('/api/v1/reports/trial-balance/export?format=pdf&fiscal_period_id='.$this->periodMar->id);
            $pdfRes->assertStatus(200);
            $pdfRes->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-1.', $pdfRes->getContent());

            $xlsxRes = $this->withHeaders($headers)
                ->get('/api/v1/reports/trial-balance/export?format=xlsx&fiscal_period_id='.$this->periodMar->id);
            $xlsxRes->assertStatus(200);
            $xlsxRes->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $this->assertStringStartsWith('PK', $xlsxRes->getContent());
        }

        // Strict fail-closed on operational roles lacking report.export
        $exportDeniedUsers = [
            $this->operator,
            $this->reconciler,
            $this->approver,
        ];

        foreach ($exportDeniedUsers as $user) {
            Sanctum::actingAs($user);

            // Allowed to view reports & drill-down (report.view)
            $this->getJson('/api/v1/reports/dashboard?fiscal_period_id='.$this->periodMar->id)->assertStatus(200);
            $this->getJson('/api/v1/reports/drill-down?target_type=account&target_id='.$this->acc1120->id)->assertStatus(200);

            // Strictly DENIED 403 on export endpoint AND ?format=pdf|xlsx bypass attempt (RSK-P02)
            $this->getJson('/api/v1/reports/trial-balance/export?format=pdf')->assertStatus(403);
            $this->getJson('/api/v1/reports/trial-balance/export?format=xlsx')->assertStatus(403);
            $this->getJson('/api/v1/reports/trial-balance?format=pdf')->assertStatus(403);
            $this->getJson('/api/v1/reports/balance-sheet?format=xlsx')->assertStatus(403);
        }
    }

    public function test_all_report_endpoints_backward_compatibility_and_audit_logging(): void
    {
        Sanctum::actingAs($this->viewer);
        $q = '?fiscal_period_id='.$this->periodMar->id;

        $endpoints = [
            '/api/v1/reports/dashboard'.$q => 'dashboard',
            '/api/v1/reports/bank-book'.$q => 'bank-book',
            '/api/v1/reports/general-journal'.$q => 'general-journal',
            '/api/v1/reports/general-ledger'.$q => 'general-ledger',
            '/api/v1/reports/trial-balance'.$q => 'trial-balance',
            '/api/v1/reports/receivables'.$q => 'receivables',
            '/api/v1/reports/fund-allocations'.$q => 'fund-allocations',
            '/api/v1/reports/bank-reconciliations'.$q => 'bank-reconciliations',
            '/api/v1/reports/balance-sheet'.$q => 'balance-sheet',
            '/api/v1/reports/cash-flow'.$q => 'cash-flow',
            '/api/v1/reports/real-cash-breakdown'.$q => 'real-cash-breakdown',
        ];

        foreach ($endpoints as $url => $expectedType) {
            $res = $this->getJson($url)->assertStatus(200);
            $this->assertSame($expectedType, $res->json('report_type'));
        }

        // Backward-compatible Phase 8 & Phase 9 endpoints remain intact (TD-P03)
        $this->getJson('/api/v1/reports/receivable-aging')->assertStatus(200)->assertJsonStructure(['data']);
        $this->getJson('/api/v1/reports/receivable-aging/detail')->assertStatus(200)->assertJsonStructure(['data']);
        $this->getJson('/api/v1/reports/subledger-reconciliation')->assertStatus(200);
        $this->getJson('/api/v1/reports/fund-gl-reconciliation')->assertStatus(200);
        $this->getJson('/api/v1/reports/fund-position')->assertStatus(200);

        // Export of backward-compatible receivable-aging via unified export endpoint + audit log
        $exportCountBefore = AuditLog::where('organization_id', $this->orgA->id)
            ->where('action', 'REPORT_EXPORTED')
            ->count();

        $this->get('/api/v1/reports/receivable-aging/export?format=pdf&fiscal_period_id='.$this->periodMar->id)
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame(
            $exportCountBefore + 1,
            AuditLog::where('organization_id', $this->orgA->id)->where('action', 'REPORT_EXPORTED')->count()
        );
    }

    public function test_cross_tenant_filters_and_invalid_parameters_are_rejected(): void
    {
        $accB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '1120-B',
            'name' => 'Bank Org B',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $bankB = BankAccount::create([
            'organization_id' => $this->orgB->id,
            'account_name' => 'Bank B',
            'bank_name' => 'BRI',
            'account_number' => '8888-B-01',
            'account_id' => $accB->id,
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->viewer);

        // Cross-tenant account_id, bank_account_id, drill-down, and X-Organization-ID header (RSK-P01, RSK-P11)
        $this->getJson('/api/v1/reports/general-ledger?account_id='.$accB->id)
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        $this->getJson('/api/v1/reports/bank-book?bank_account_id='.$bankB->id)
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        $this->getJson('/api/v1/reports/drill-down?target_type=account&target_id='.$accB->id)
            ->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');

        $this->withHeaders(['X-Organization-ID' => (string) $this->orgB->id])
            ->getJson('/api/v1/reports/dashboard')
            ->assertStatus(403);
        $this->flushHeaders();

        // Invalid date range (RSK-P16)
        $this->getJson('/api/v1/reports/trial-balance?date_from=2026-03-31&date_to=2026-03-01')
            ->assertStatus(422)
            ->assertJsonPath('error', 'INVALID_REPORT_FILTER');

        // Unsupported export format & unknown report type (RSK-P18)
        $this->getJson('/api/v1/reports/trial-balance/export?format=csv')
            ->assertStatus(422)
            ->assertJsonPath('error', 'UNSUPPORTED_EXPORT_FORMAT');

        $this->getJson('/api/v1/reports/rincian-makmur/export?format=pdf')
            ->assertStatus(422)
            ->assertJsonPath('error', 'INVALID_REPORT_FILTER');
    }

    private function createUser(string $email, string $roleName, ?int $orgId, bool $isActive = true): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password123'),
            'organization_id' => $orgId,
            'is_active' => $isActive,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
