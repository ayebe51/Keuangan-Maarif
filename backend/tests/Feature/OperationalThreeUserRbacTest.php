<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\OpeningBalanceSource;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Operations\Services\ReleasePreflightService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OperationalUsersSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class OperationalThreeUserRbacTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $ketua;

    private User $sekretaris;

    private User $keuangan;

    private User $superAdmin;

    private FiscalPeriod $period;

    private Account $cashAccount;

    private Account $revenueAccount;

    private BankAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(OperationalUsersSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->ketua = User::where('email', 'ketua@maarif-cilacap.org')->firstOrFail();
        $this->sekretaris = User::where('email', 'sekretaris@maarif-cilacap.org')->firstOrFail();
        $this->keuangan = User::where('email', 'keuangan@maarif-cilacap.org')->firstOrFail();
        $this->superAdmin = User::where('email', 'superadmin@maarif.org')->firstOrFail();

        $this->period = FiscalPeriod::where('organization_id', $this->org->id)
            ->where('code', '2026-03')
            ->firstOrFail();
        $this->cashAccount = Account::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', '1110')
            ->firstOrFail();
        $this->revenueAccount = Account::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('is_postable', true)
            ->where('account_type', 'revenue')
            ->firstOrFail();
        $this->bankAccount = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_unauthenticated_requests_to_financial_endpoints_are_strictly_blocked_401(): void
    {
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(401);
        $this->getJson('/api/v1/reports/balance-sheet')->assertStatus(401);
        $this->getJson('/api/v1/journal-entries')->assertStatus(401);
        $this->getJson('/api/v1/audit-logs')->assertStatus(401);
        $this->getJson('/api/v1/users')->assertStatus(401);
    }

    public function test_staff_keuangan_is_full_operational_maker_with_zero_approval_or_admin_rights(): void
    {
        Sanctum::actingAs($this->keuangan);

        // Allowed operational Maker endpoints
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(200);
        $this->getJson('/api/v1/reports/balance-sheet/export?format=xlsx')->assertStatus(200);
        $this->getJson('/api/v1/accounts')->assertStatus(200);
        $this->getJson('/api/v1/bank-accounts')->assertStatus(200);

        $draftRes = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-03-10',
            'description' => 'Draf jurnal oleh Staff Keuangan',
            'lines' => [
                ['account_id' => $this->cashAccount->id, 'debit' => '500000.00', 'credit' => '0.00'],
                ['account_id' => $this->revenueAccount->id, 'debit' => '0.00', 'credit' => '500000.00'],
            ],
        ])->assertStatus(201);
        $journalId = (int) $draftRes->json('data.id');

        $obRes = $this->postJson('/api/v1/opening-balances', [
            'bank_account_id' => $this->bankAccount->id,
            'effective_date' => '2026-03-01',
            'amount' => '250000.00',
            'direction' => 'debit',
            'description' => 'Draf saldo awal oleh Staff Keuangan',
        ])->assertStatus(201);
        $obId = (int) $obRes->json('data.id');

        // Forbidden Checker / Admin / Close / Audit endpoints
        $this->postJson("/api/v1/journal-entries/{$journalId}/post")->assertStatus(403);
        $this->postJson("/api/v1/journal-entries/{$journalId}/reverse", ['reason' => 'Coba reverse'])->assertStatus(403);
        $this->postJson('/api/v1/business-transactions/auto-post-batch')->assertStatus(403);
        $this->postJson("/api/v1/opening-balances/{$obId}/process")->assertStatus(403);
        $this->postJson("/api/v1/fiscal-periods/{$this->period->id}/close")->assertStatus(403);
        $this->postJson("/api/v1/fiscal-periods/{$this->period->id}/reopen", ['reason' => 'No'])->assertStatus(403);
        $this->getJson('/api/v1/users')->assertStatus(403);
        $this->getJson('/api/v1/audit-logs')->assertStatus(403);
        $this->getJson('/api/v1/admin/system-health')->assertStatus(403);
    }

    public function test_sekretaris_approves_maker_work_runs_batch_and_is_blocked_from_self_approval_and_lockout(): void
    {
        // 1. Staff Keuangan creates draft journal & opening balance source
        Sanctum::actingAs($this->keuangan);
        $draftId = (int) $this->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-03-11',
            'description' => 'Draf Maker untuk Sekretaris',
            'lines' => [
                ['account_id' => $this->cashAccount->id, 'debit' => '300000.00', 'credit' => '0.00'],
                ['account_id' => $this->revenueAccount->id, 'debit' => '0.00', 'credit' => '300000.00'],
            ],
        ])->assertStatus(201)->json('data.id');

        $obId = (int) $this->postJson('/api/v1/opening-balances', [
            'bank_account_id' => $this->bankAccount->id,
            'effective_date' => '2026-03-01',
            'amount' => '150000.00',
            'direction' => 'debit',
            'description' => 'Saldo awal Maker untuk Sekretaris',
        ])->assertStatus(201)->json('data.id');

        // 2. Sekretaris approves & posts Staff Keuangan's records + runs auto-post-batch + views audit & health
        Sanctum::actingAs($this->sekretaris);
        $this->postJson("/api/v1/journal-entries/{$draftId}/post")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'posted');

        $this->postJson("/api/v1/opening-balances/{$obId}/process")
            ->assertStatus(200)
            ->assertJsonPath('data.source.status', OpeningBalanceSource::STATUS_POSTED);

        $this->postJson('/api/v1/business-transactions/auto-post-batch', ['limit' => 5])
            ->assertStatus(200);

        $this->getJson('/api/v1/users')->assertStatus(200);
        $this->getJson('/api/v1/audit-logs')->assertStatus(200);
        $this->getJson('/api/v1/admin/system-health')->assertStatus(200);

        // 3. Strict DEC-002: Sekretaris creates own journal & OB source -> CANNOT self-post either
        $ownDraftId = (int) $this->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-03-12',
            'description' => 'Draf darurat oleh Sekretaris',
            'lines' => [
                ['account_id' => $this->cashAccount->id, 'debit' => '200000.00', 'credit' => '0.00'],
                ['account_id' => $this->revenueAccount->id, 'debit' => '0.00', 'credit' => '200000.00'],
            ],
        ])->assertStatus(201)->json('data.id');

        $ownObId = (int) $this->postJson('/api/v1/opening-balances', [
            'bank_account_id' => $this->bankAccount->id,
            'effective_date' => '2026-03-02',
            'amount' => '120000.00',
            'direction' => 'debit',
            'description' => 'Saldo awal oleh Sekretaris',
        ])->assertStatus(201)->json('data.id');

        $this->postJson("/api/v1/journal-entries/{$ownDraftId}/post")->assertStatus(403);
        $this->postJson("/api/v1/opening-balances/{$ownObId}/process")
            ->assertStatus(403)
            ->assertJsonPath('error', 'MAKER_CHECKER_VIOLATION');

        // 4. Anti-lockout & privilege escalation guards
        $this->putJson("/api/v1/users/{$this->sekretaris->id}", ['is_active' => false])->assertStatus(422);
        $this->putJson("/api/v1/users/{$this->keuangan->id}", ['roles' => [Role::SUPER_ADMIN]])->assertStatus(403);
        $this->deleteJson("/api/v1/users/{$this->keuangan->id}")->assertStatus(403);

        // Even SUPER_ADMIN cannot hard-delete user with historical journal/audit references
        Sanctum::actingAs($this->superAdmin);
        $this->deleteJson("/api/v1/users/{$this->keuangan->id}")->assertStatus(422);
    }

    public function test_ketua_has_executive_monitoring_and_backup_checker_authority_with_zero_maker_rights(): void
    {
        // Sekretaris creates draft journal & OB source (fallback Maker scenario)
        Sanctum::actingAs($this->sekretaris);
        $sekDraftId = (int) $this->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-03-13',
            'description' => 'Draf Sekretaris menunggu Ketua',
            'lines' => [
                ['account_id' => $this->cashAccount->id, 'debit' => '400000.00', 'credit' => '0.00'],
                ['account_id' => $this->revenueAccount->id, 'debit' => '0.00', 'credit' => '400000.00'],
            ],
        ])->assertStatus(201)->json('data.id');

        $sekObId = (int) $this->postJson('/api/v1/opening-balances', [
            'bank_account_id' => $this->bankAccount->id,
            'effective_date' => '2026-03-03',
            'amount' => '175000.00',
            'direction' => 'debit',
            'description' => 'Saldo awal Sekretaris menunggu Ketua',
        ])->assertStatus(201)->json('data.id');

        // Ketua monitors dashboard, 12 reports + export, audit trail, health, AND approves Sekretaris's work
        Sanctum::actingAs($this->ketua);
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(200);
        $this->getJson('/api/v1/reports/balance-sheet')->assertStatus(200);
        $this->getJson('/api/v1/reports/balance-sheet/export?format=xlsx')->assertStatus(200);
        $this->getJson('/api/v1/audit-logs')->assertStatus(200);
        $this->getJson('/api/v1/admin/system-health')->assertStatus(200);
        $this->getJson('/api/v1/accounts')->assertStatus(200);
        $this->getJson('/api/v1/fiscal-periods')->assertStatus(200);

        $this->postJson("/api/v1/journal-entries/{$sekDraftId}/post")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'posted');

        $this->postJson("/api/v1/opening-balances/{$sekObId}/process")
            ->assertStatus(200)
            ->assertJsonPath('data.source.status', OpeningBalanceSource::STATUS_POSTED);

        // Ketua CANNOT act as Maker or Admin
        $this->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-03-14',
            'description' => 'Ketua tidak boleh membuat jurnal',
            'lines' => [
                ['account_id' => $this->cashAccount->id, 'debit' => '100000.00', 'credit' => '0.00'],
                ['account_id' => $this->revenueAccount->id, 'debit' => '0.00', 'credit' => '100000.00'],
            ],
        ])->assertStatus(403);
        $this->postJson('/api/v1/opening-balances', [
            'bank_account_id' => $this->bankAccount->id,
            'effective_date' => '2026-03-04',
            'amount' => '50000.00',
            'direction' => 'debit',
        ])->assertStatus(403);
        $this->postJson("/api/v1/fiscal-periods/{$this->period->id}/close")->assertStatus(403);
        $this->postJson('/api/v1/users', [
            'name' => 'No',
            'email' => 'no-ketua@maarif-cilacap.org',
            'password' => 'secret1234',
        ])->assertStatus(403);
    }

    public function test_self_service_change_password_works_for_all_users_and_revokes_other_tokens(): void
    {
        // Create two tokens for Ketua (simulate 2 devices)
        $otherToken = $this->ketua->createToken('Old Device');
        $currentToken = $this->ketua->createToken('Current Browser');

        // Wrong current password rejected
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'salah-banget',
                'password' => 'MaarifBaru2026!',
                'password_confirmation' => 'MaarifBaru2026!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        // Same password rejected
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'password123',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        // Valid password change succeeds, keeps current token, revokes other token
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'password123',
                'password' => 'MaarifBaru2026!',
                'password_confirmation' => 'MaarifBaru2026!',
            ])
            ->assertStatus(200);

        $this->ketua->refresh();
        $this->assertTrue(Hash::check('MaarifBaru2026!', $this->ketua->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherToken->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $currentToken->accessToken->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'AUTH_PASSWORD_CHANGED',
            'user_id' => $this->ketua->id,
        ]);
    }

    public function test_provision_command_deactivates_legacy_accounts_safely_and_preflight_flags_default_passwords(): void
    {
        $this->withoutMockingConsoleOutput();

        // Give legacy admin a live token to verify token revocation
        $legacyAdmin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $legacyAdmin->createToken('Legacy Session');
        $this->assertGreaterThan(0, $legacyAdmin->tokens()->count());

        $buffer = new BufferedOutput;
        $exitCode = Artisan::call('maarif:users:provision-operational', [
            '--deactivate-legacy' => true,
            '--password' => 'MaarifKuat#2026',
            '--reset-passwords' => true,
            '--json' => true,
        ], $buffer);

        $this->assertSame(0, $exitCode);
        $payload = json_decode(trim($buffer->fetch()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(3, $payload['provisioned']);
        $this->assertCount(5, $payload['deactivated_legacy']);
        $this->assertFalse($payload['weak_default_password_warning']);

        // Legacy demo users remain in DB (no hard delete) but cannot log in and have zero tokens
        foreach (OperationalUsersSeeder::LEGACY_DEMO_EMAILS as $legacyEmail) {
            $u = User::where('email', $legacyEmail)->firstOrFail();
            $this->assertFalse((bool) $u->is_active);
            $this->assertSame(0, $u->tokens()->count());
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@maarif-cilacap.org',
            'password' => 'password123',
        ])->assertStatus(403);

        // Operational accounts can log in with the new strong password
        $this->postJson('/api/v1/auth/login', [
            'email' => 'ketua@maarif-cilacap.org',
            'password' => 'MaarifKuat#2026',
        ])->assertStatus(200)->assertJsonPath('user.roles.0', Role::KETUA);

        // ReleasePreflightService flags superadmin@maarif.org if still on password123 under strictProd
        /** @var ReleasePreflightService $preflight */
        $preflight = app(ReleasePreflightService::class);
        $reportBefore = $preflight->runPreflight(strictProd: true);
        $this->assertFalse($reportBefore['checks']['strict_no_default_passwords']);
        $this->assertContains('superadmin@maarif.org', $reportBefore['details']['account_hygiene']['weak_default_password_emails']);

        // Rotate superadmin password -> strict_no_default_passwords becomes true
        $this->superAdmin->password = Hash::make('SuperAdminKuat#2026');
        $this->superAdmin->save();

        $reportAfter = $preflight->runPreflight(strictProd: true);
        $this->assertTrue($reportAfter['checks']['strict_no_default_passwords']);
        $this->assertSame(0, $reportAfter['details']['account_hygiene']['weak_default_password_count']);
    }
}
