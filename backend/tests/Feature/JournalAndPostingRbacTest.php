<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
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

class JournalAndPostingRbacTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private User $viewer;

    private User $plainUser;

    private Account $accKas;

    private Account $accBeban;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->approver = User::where('email', 'approver@maarif-cilacap.org')->firstOrFail();

        $this->viewer = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Report Viewer Journal Test',
            'email' => 'viewer-jrn@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);
        $this->viewer->assignRole(Role::REPORT_VIEWER);

        $this->plainUser = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Plain User Journal Test',
            'email' => 'plain-jrn@test.org',
            'password' => bcrypt('password123'),
            'is_active' => true,
        ]);

        $this->accKas = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1110')->firstOrFail();
        $this->accBeban = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '5100')->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_journal_and_business_transaction_endpoints_enforce_rbac(): void
    {
        // Plain user without permissions is blocked from journal & business-transaction endpoints
        Sanctum::actingAs($this->plainUser);
        $this->getJson('/api/v1/journal-entries')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->getJson('/api/v1/business-transactions')->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson('/api/v1/journal-entries', [])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // REPORT_VIEWER has journal.view so index works, but cannot create draft journal
        Sanctum::actingAs($this->viewer);
        $this->getJson('/api/v1/journal-entries')->assertStatus(200);
        $this->getJson('/api/v1/business-transactions')->assertStatus(200);
        $this->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-03-10',
            'description' => 'Viewer coba buat draft',
            'lines' => [
                ['account_id' => $this->accBeban->id, 'debit' => 100000, 'credit' => 0],
                ['account_id' => $this->accKas->id, 'debit' => 0, 'credit' => 100000],
            ],
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // ACCOUNTING_OPERATOR can create draft, but cannot post (lacks journal.post/approve) or reverse (lacks journal.reverse)
        Sanctum::actingAs($this->operator);
        $draftResponse = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-03-10',
            'entry_type' => 'adjustment',
            'description' => 'Draft operator sah',
            'lines' => [
                ['account_id' => $this->accBeban->id, 'debit' => 150000, 'credit' => 0],
                ['account_id' => $this->accKas->id, 'debit' => 0, 'credit' => 150000],
            ],
        ]);
        $draftResponse->assertStatus(201);
        $journalId = (int) $draftResponse->json('data.id');

        $this->postJson("/api/v1/journal-entries/{$journalId}/post")->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson("/api/v1/journal-entries/{$journalId}/reverse", ['reason' => 'Tidak punya izin reverse'])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');

        // APPROVER can post operator's draft (Maker != Checker & has journal.post), but cannot create draft or reverse
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/journal-entries/{$journalId}/post")->assertStatus(200);
        $this->postJson("/api/v1/journal-entries/{$journalId}/reverse", ['reason' => 'Approver tidak punya izin reverse'])
            ->assertStatus(403)
            ->assertJsonPath('error', 'FORBIDDEN');
        $this->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-03-10',
            'description' => 'Approver tidak boleh create draft',
            'lines' => [
                ['account_id' => $this->accBeban->id, 'debit' => 100000, 'credit' => 0],
                ['account_id' => $this->accKas->id, 'debit' => 0, 'credit' => 100000],
            ],
        ])->assertStatus(403)->assertJsonPath('error', 'FORBIDDEN');
    }
}
