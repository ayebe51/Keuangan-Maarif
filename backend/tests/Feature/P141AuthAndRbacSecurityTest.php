<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P141AuthAndRbacSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $superAdmin;

    private User $orgSuperAdmin;

    private User $accountingAdmin;

    private User $operator;

    private User $reconciler;

    private User $approver;

    private User $auditor;

    private User $reportViewer;

    private User $plainUser;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();

        $this->superAdmin = User::where('email', 'superadmin@maarif.org')->firstOrFail();
        $this->accountingAdmin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->reconciler = User::where('email', 'reconciler@maarif-cilacap.org')->firstOrFail();
        $this->approver = User::where('email', 'approver@maarif-cilacap.org')->firstOrFail();
        $this->auditor = User::where('email', 'auditor@maarif-cilacap.org')->firstOrFail();

        $this->orgSuperAdmin = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Org-Bound Super Admin',
            'email' => 'org.superadmin@maarif-cilacap.org',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $this->orgSuperAdmin->assignRole(Role::SUPER_ADMIN);

        $this->reportViewer = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Report Viewer P14',
            'email' => 'viewer.p14@maarif-cilacap.org',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $this->reportViewer->assignRole(Role::REPORT_VIEWER);

        $this->plainUser = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Plain Roleless User',
            'email' => 'plain.p14@maarif-cilacap.org',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);

        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_sec_p14_01_auth_lifecycle_rejects_invalid_inactive_and_revoked_tokens(): void
    {
        // 1. Unauthenticated access rejected with 401
        $this->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->getJson('/api/v1/journal-entries')->assertStatus(401);

        // 2. Bad password / unknown email rejected with 422
        $this->postJson('/api/v1/auth/login', [
            'email' => $this->operator->email,
            'password' => 'wrong-password',
        ])->assertStatus(422);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'nonexistent@maarif-cilacap.org',
            'password' => 'password123',
        ])->assertStatus(422);

        // 3. Valid login returns real Bearer token
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => $this->operator->email,
            'password' => 'password123',
            'device_name' => 'P14-Security-Suite',
        ])->assertStatus(200);

        $token = (string) $loginRes->json('token');
        $this->assertNotEmpty($token);

        // 4. Bearer token accesses protected endpoint
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('user.email', $this->operator->email);

        // 5. Logout revokes Bearer token
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/logout')
            ->assertStatus(200);

        $this->assertSame(0, $this->operator->tokens()->count());
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        // 6. Inactive user rejected on login and on existing token
        $inactiveToken = $this->operator->createToken('PreDeactivation')->plainTextToken;
        $this->operator->update(['is_active' => false]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $this->operator->email,
            'password' => 'password123',
        ])->assertStatus(403);

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$inactiveToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(403)
            ->assertJsonPath('error', 'ACCOUNT_INACTIVE');

        // 7. Inactive organization blocks non-superadmin login & API, but allows SUPER_ADMIN
        $this->operator->update(['is_active' => true]);
        $approverToken = $this->approver->createToken('PreOrgDisable')->plainTextToken;
        $this->org->update(['is_active' => false]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $this->approver->email,
            'password' => 'password123',
        ])->assertStatus(403);

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$approverToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(403)
            ->assertJsonPath('error', 'ORGANIZATION_INACTIVE');

        app('auth')->forgetGuards();
        $this->flushHeaders();
        $this->postJson('/api/v1/auth/login', [
            'email' => $this->superAdmin->email,
            'password' => 'password123',
        ])->assertStatus(200);
    }

    public function test_sec_p14_02_password_change_and_deactivation_revoke_existing_sanctum_tokens(): void
    {
        // 1. Operator logs in and gets a real Sanctum token
        $token1 = (string) $this->postJson('/api/v1/auth/login', [
            'email' => $this->operator->email,
            'password' => 'password123',
        ])->assertStatus(200)->json('token');

        $this->assertSame(1, $this->operator->tokens()->count());

        // 2. Admin changes operator's password -> existing tokens must be revoked
        $adminToken = (string) $this->postJson('/api/v1/auth/login', [
            'email' => $this->accountingAdmin->email,
            'password' => 'password123',
        ])->assertStatus(200)->json('token');

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->putJson('/api/v1/users/'.$this->operator->id, [
                'password' => 'newSecurePass456!',
            ])
            ->assertStatus(200);

        $this->assertSame(0, $this->operator->tokens()->count());

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token1)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        // 3. Operator logs in with the new password
        app('auth')->forgetGuards();
        $token2 = (string) $this->postJson('/api/v1/auth/login', [
            'email' => $this->operator->email,
            'password' => 'newSecurePass456!',
        ])->assertStatus(200)->json('token');

        $this->assertSame(1, $this->operator->tokens()->count());

        // 4. Admin deactivates operator -> token2 must be revoked immediately
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->putJson('/api/v1/users/'.$this->operator->id, [
                'is_active' => false,
            ])
            ->assertStatus(200);

        $this->assertSame(0, $this->operator->tokens()->count());

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token2)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }

    public function test_sec_p14_03_non_super_admin_cannot_escalate_or_tamper_with_super_admin_account(): void
    {
        Sanctum::actingAs($this->accountingAdmin);

        // 1. Cannot overwrite SUPER_ADMIN password (even in the same organization!)
        $this->putJson('/api/v1/users/'.$this->orgSuperAdmin->id, [
            'password' => 'hijacked999!',
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // 2. Cannot deactivate SUPER_ADMIN
        $this->putJson('/api/v1/users/'.$this->orgSuperAdmin->id, [
            'is_active' => false,
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // 3. Cannot strip SUPER_ADMIN role
        $this->putJson('/api/v1/users/'.$this->orgSuperAdmin->id, [
            'roles' => [Role::REPORT_VIEWER],
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // 4. Cannot delete SUPER_ADMIN
        $this->deleteJson('/api/v1/users/'.$this->orgSuperAdmin->id)
            ->assertStatus(403)
            ->assertJsonPath('error', 'FORBIDDEN');

        // 5. Cannot create a new SUPER_ADMIN user
        $this->postJson('/api/v1/users', [
            'name' => 'Fake Super Admin',
            'email' => 'fake.super@maarif-cilacap.org',
            'password' => 'password123',
            'roles' => [Role::SUPER_ADMIN],
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // 6. Cannot promote an existing user to SUPER_ADMIN
        $this->putJson('/api/v1/users/'.$this->operator->id, [
            'roles' => [Role::SUPER_ADMIN],
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // Verify SUPER_ADMIN account remains completely intact
        $this->orgSuperAdmin->refresh();
        $this->assertTrue(Hash::check('password123', $this->orgSuperAdmin->password));
        $this->assertTrue((bool) $this->orgSuperAdmin->is_active);
        $this->assertTrue($this->orgSuperAdmin->isSuperAdmin());
        $this->assertDatabaseHas('users', ['id' => $this->orgSuperAdmin->id]);
    }

    public function test_sec_p14_04_seven_role_rbac_matrix_across_all_ten_modules(): void
    {
        // Prepare a draft journal & open period for post/reverse/close RBAC checks
        TenantContext::setTenantId($this->org->id);
        $period = FiscalPeriod::where('organization_id', $this->org->id)->firstOrFail();
        $cashAccount = Account::where('organization_id', $this->org->id)->where('code', '1110')->firstOrFail();
        $revAccount = Account::where('organization_id', $this->org->id)->where('code', '4100')->firstOrFail();

        $draft = app(JournalPostingService::class)->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $period->start_date->format('Y-m-d'),
            'description' => 'Draft for P14.1 RBAC verification',
            'lines' => [
                ['account_id' => $cashAccount->id, 'debit' => '50000.00', 'credit' => '0.00'],
                ['account_id' => $revAccount->id, 'debit' => '0.00', 'credit' => '50000.00'],
            ],
        ], $this->operator);
        TenantContext::reset();

        $manualJournalPayload = [
            'entry_date' => $period->start_date->format('Y-m-d'),
            'description' => 'RBAC test draft',
            'lines' => [
                ['account_id' => $cashAccount->id, 'debit' => '10000.00', 'credit' => '0.00'],
                ['account_id' => $revAccount->id, 'debit' => '0.00', 'credit' => '10000.00'],
            ],
        ];

        // 1. Plain roleless user: fail-closed 403 across ALL modules
        Sanctum::actingAs($this->plainUser);
        foreach ([
            '/api/v1/reports/dashboard',
            '/api/v1/accounts',
            '/api/v1/fiscal-periods',
            '/api/v1/bank-transactions',
            '/api/v1/journal-entries',
            '/api/v1/receivables',
            '/api/v1/funds',
            '/api/v1/reconciliations',
            '/api/v1/audit-logs',
            '/api/v1/users',
        ] as $getEndpoint) {
            $this->getJson($getEndpoint)->assertStatus(403, "Plain user should get 403 on GET {$getEndpoint}");
        }
        $this->postJson('/api/v1/journal-entries', $manualJournalPayload)->assertStatus(403);
        $this->postJson('/api/v1/organizations', ['code' => 'NOPE', 'name' => 'Nope'])->assertStatus(403);

        // 2. REPORT_VIEWER: strictly read-only + report export, zero audit/user/write access
        Sanctum::actingAs($this->reportViewer);
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(200);
        $this->getJson('/api/v1/reports/balance-sheet')->assertStatus(200);
        $this->getJson('/api/v1/reports/balance-sheet/export?format=pdf')->assertStatus(200);
        $this->getJson('/api/v1/accounts')->assertStatus(200);
        $this->getJson('/api/v1/journal-entries')->assertStatus(200);
        $this->getJson('/api/v1/funds')->assertStatus(200);
        $this->getJson('/api/v1/reconciliations')->assertStatus(200);
        $this->getJson('/api/v1/audit-logs')->assertStatus(403);
        $this->getJson('/api/v1/users')->assertStatus(403);
        $this->postJson('/api/v1/journal-entries', $manualJournalPayload)->assertStatus(403);
        $this->postJson('/api/v1/journal-entries/'.$draft->id.'/post')->assertStatus(403);
        $this->postJson('/api/v1/funds', ['code' => 'F-NO', 'name' => 'No'])->assertStatus(403);
        $this->postJson('/api/v1/reconciliations', [])->assertStatus(403);
        $this->postJson('/api/v1/fiscal-periods/'.$period->id.'/close')->assertStatus(403);

        // 3. AUDITOR: read-only + audit trail + export, zero write/approve access
        Sanctum::actingAs($this->auditor);
        $this->getJson('/api/v1/audit-logs')->assertStatus(200);
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(200);
        $this->getJson('/api/v1/reports/balance-sheet/export?format=xlsx')->assertStatus(200);
        $this->getJson('/api/v1/journal-entries')->assertStatus(200);
        $this->getJson('/api/v1/funds')->assertStatus(200);
        $this->getJson('/api/v1/reconciliations')->assertStatus(200);
        $this->postJson('/api/v1/journal-entries', $manualJournalPayload)->assertStatus(403);
        $this->postJson('/api/v1/journal-entries/'.$draft->id.'/post')->assertStatus(403);
        $this->postJson('/api/v1/funds', ['code' => 'F-AUD', 'name' => 'No'])->assertStatus(403);
        $this->postJson('/api/v1/users', ['name' => 'No', 'email' => 'no@x.id', 'password' => '12345678'])->assertStatus(403);
        $this->postJson('/api/v1/fiscal-periods/'.$period->id.'/close')->assertStatus(403);

        // 4. ACCOUNTING_OPERATOR: creator rights, zero post/reverse/export/audit/admin/close rights
        Sanctum::actingAs($this->operator);
        $this->getJson('/api/v1/accounts')->assertStatus(200);
        $this->getJson('/api/v1/bank-transactions')->assertStatus(200);
        $this->getJson('/api/v1/receivables')->assertStatus(200);
        $this->getJson('/api/v1/funds')->assertStatus(200);
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(200);
        $this->postJson('/api/v1/journal-entries', $manualJournalPayload)->assertStatus(201);
        $this->postJson('/api/v1/journal-entries/'.$draft->id.'/post')->assertStatus(403);
        $this->postJson('/api/v1/journal-entries/'.$draft->id.'/reverse', ['reason' => 'Not allowed'])->assertStatus(403);
        $this->getJson('/api/v1/reports/balance-sheet/export?format=pdf')->assertStatus(403);
        $this->getJson('/api/v1/audit-logs')->assertStatus(403);
        $this->getJson('/api/v1/users')->assertStatus(403);
        $this->postJson('/api/v1/fiscal-periods/'.$period->id.'/close')->assertStatus(403);
        $this->postJson('/api/v1/reconciliations', [])->assertStatus(403);

        // 5. RECONCILER: bank & reconciliation views/exec, zero journal create/audit/admin/close
        Sanctum::actingAs($this->reconciler);
        $this->getJson('/api/v1/bank-transactions')->assertStatus(200);
        $this->getJson('/api/v1/reconciliations')->assertStatus(200);
        $this->getJson('/api/v1/journal-entries')->assertStatus(200);
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(200);
        $this->postJson('/api/v1/journal-entries', $manualJournalPayload)->assertStatus(403);
        $this->getJson('/api/v1/audit-logs')->assertStatus(403);
        $this->getJson('/api/v1/users')->assertStatus(403);
        $this->postJson('/api/v1/fiscal-periods/'.$period->id.'/close')->assertStatus(403);

        // 6. APPROVER: can approve/post journal created by operator (DEC-002), cannot create manual journal/users/audit
        Sanctum::actingAs($this->approver);
        $this->getJson('/api/v1/journal-entries')->assertStatus(200);
        $this->getJson('/api/v1/funds')->assertStatus(200);
        $this->getJson('/api/v1/reconciliations')->assertStatus(200);
        $this->postJson('/api/v1/journal-entries', $manualJournalPayload)->assertStatus(403);
        $this->postJson('/api/v1/journal-entries/'.$draft->id.'/post')->assertStatus(200);
        $this->getJson('/api/v1/audit-logs')->assertStatus(403);
        $this->getJson('/api/v1/users')->assertStatus(403);

        // 7. ACCOUNTING_ADMIN: full org-scoped access including audit & export, zero org creation
        Sanctum::actingAs($this->accountingAdmin);
        $this->getJson('/api/v1/audit-logs')->assertStatus(200);
        $this->getJson('/api/v1/users')->assertStatus(200);
        $this->getJson('/api/v1/reports/balance-sheet/export?format=pdf')->assertStatus(200);
        $this->postJson('/api/v1/organizations', ['code' => 'NO-ORG', 'name' => 'Forbidden Org'])->assertStatus(403);

        // 8. SUPER_ADMIN: full platform access including organization creation & tenant switching
        Sanctum::actingAs($this->superAdmin);
        $this->withHeader('X-Organization-ID', (string) $this->org->id)
            ->getJson('/api/v1/audit-logs')
            ->assertStatus(200);
        $this->postJson('/api/v1/organizations', [
            'code' => 'ORG-P14-SUPER',
            'name' => 'Organisasi Baru P14',
            'type' => 'madrasah',
        ])->assertStatus(201);
    }

    public function test_sec_p14_05_organization_hard_delete_is_prohibited_with_405(): void
    {
        // Unauthenticated -> 401
        $this->deleteJson('/api/v1/organizations/'.$this->org->id)->assertStatus(401);

        // SUPER_ADMIN -> 405 Method Not Allowed (never 500 or 200)
        Sanctum::actingAs($this->superAdmin);
        $this->deleteJson('/api/v1/organizations/'.$this->org->id)
            ->assertStatus(405)
            ->assertJsonPath('error', 'METHOD_NOT_ALLOWED');

        // ACCOUNTING_ADMIN -> 405 Method Not Allowed
        Sanctum::actingAs($this->accountingAdmin);
        $this->deleteJson('/api/v1/organizations/'.$this->org->id)
            ->assertStatus(405)
            ->assertJsonPath('error', 'METHOD_NOT_ALLOWED');

        // Organization remains intact in DB
        $this->assertDatabaseHas('organizations', ['id' => $this->org->id, 'code' => 'LP-MAARIF-CLP']);
    }
}
