<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Models\HonorComponent;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class P186PayrollApiAndRbacTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private BankAccount $bankGiro;

    private User $staffKeuangan;

    private User $sekretaris;

    private User $ketua;

    private User $auditor;

    private User $reportViewer;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        (new RbacSeeder)->run();

        $this->org = Organization::create([
            'code' => 'P186-ORG',
            'name' => 'Org Uji P18.6',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($this->org);
        (new HonorComponentSeeder)->seedForOrganization($this->org);

        FiscalPeriod::create([
            'organization_id' => $this->org->id,
            'code' => '2026-10',
            'name' => 'Oktober 2026',
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        $acc1120 = Account::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', '1120')
            ->firstOrFail();

        $this->bankGiro = BankAccount::create([
            'organization_id' => $this->org->id,
            'account_id' => $acc1120->id,
            'bank_name' => 'Bank BRI Giro 308',
            'account_number' => '308-9999',
            'account_name' => 'Giro Operasional',
            'type' => BankAccount::TYPE_GIRO,
            'is_active' => true,
        ]);

        $this->staffKeuangan = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Staff Keuangan',
            'email' => 'sk-p186@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->staffKeuangan->assignRole(Role::STAFF_KEUANGAN);

        $this->sekretaris = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Sekretaris',
            'email' => 'sek-p186@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->sekretaris->assignRole(Role::SEKRETARIS);

        $this->ketua = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Ketua',
            'email' => 'ketua-p186@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->ketua->assignRole(Role::KETUA);

        $this->auditor = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Auditor',
            'email' => 'auditor-p186@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->auditor->assignRole(Role::AUDITOR);

        $this->reportViewer = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Report Viewer',
            'email' => 'viewer-p186@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->reportViewer->assignRole(Role::REPORT_VIEWER);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_end_to_end_payroll_api_rbac_self_service_and_drilldown(): void
    {
        // 1. Read-only roles cannot mutate master or attendance
        foreach ([$this->auditor, $this->reportViewer, $this->ketua] as $nonMaker) {
            $this->actingAs($nonMaker, 'sanctum');
            $this->postJson('/api/v1/payroll/staff', [
                'employee_code' => 'NIP-999',
                'full_name' => 'Blocked Staff',
                'position_title' => 'Staf',
                'employment_type' => 'tetap',
                'join_date' => '2026-01-01',
            ])->assertStatus(403);
        }

        // 2. Staff Keuangan (Maker) creates staff linked to own user_id for my-slips testing
        $this->actingAs($this->staffKeuangan, 'sanctum');
        $staffRes = $this->postJson('/api/v1/payroll/staff', [
            'employee_code' => 'NIP-501',
            'full_name' => '=FormulaNameTest',
            'position_title' => 'Bendahara Harian',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
            'bank_name' => 'BRI',
            'bank_account_number' => '0011223344',
            'bank_account_holder' => 'Staff Keuangan',
            'user_id' => $this->staffKeuangan->id,
        ])->assertStatus(201);
        $staffId = (int) $staffRes->json('data.id');

        $hpPokok = HonorComponent::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', 'HP-POKOK')
            ->firstOrFail();

        $schemeRes = $this->postJson('/api/v1/payroll/schemes', [
            'code' => 'SKM-API-01',
            'name' => 'Skema API Test',
            'effective_from' => '2026-10-01',
            'submit' => true,
            'items' => [
                ['honor_component_id' => $hpPokok->id, 'amount' => '2000000.00'],
            ],
        ])->assertStatus(201);
        $schemeId = (int) $schemeRes->json('data.id');

        // Maker cannot self-approve scheme
        $this->postJson("/api/v1/payroll/schemes/{$schemeId}/approve")->assertStatus(403);

        // Ketua approves scheme
        $this->actingAs($this->ketua, 'sanctum');
        $this->postJson("/api/v1/payroll/schemes/{$schemeId}/approve")->assertStatus(200);

        // Maker creates assignment -> Ketua approves
        $this->actingAs($this->staffKeuangan, 'sanctum');
        $assignRes = $this->postJson('/api/v1/payroll/assignments', [
            'staff_profile_id' => $staffId,
            'honor_scheme_id' => $schemeId,
            'effective_from' => '2026-10-01',
            'submit' => true,
        ])->assertStatus(201);
        $assignId = (int) $assignRes->json('data.id');

        $this->actingAs($this->ketua, 'sanctum');
        $this->postJson("/api/v1/payroll/assignments/{$assignId}/approve")->assertStatus(200);

        // 3. Attendance Period & Records
        $this->actingAs($this->staffKeuangan, 'sanctum');
        $periodRes = $this->postJson('/api/v1/payroll/attendance/periods', [
            'period_year' => 2026,
            'period_month' => 10,
        ])->assertStatus(201);
        $periodId = (int) $periodRes->json('data.id');

        $this->postJson("/api/v1/payroll/attendance/periods/{$periodId}/bulk-upsert", [
            'entries' => [
                ['staff_profile_id' => $staffId, 'attendance_date' => '2026-10-05', 'status' => 'hadir'],
            ],
        ])->assertStatus(200);

        $this->postJson("/api/v1/payroll/attendance/periods/{$periodId}/submit")->assertStatus(200);

        $this->actingAs($this->sekretaris, 'sanctum');
        $this->postJson("/api/v1/payroll/attendance/periods/{$periodId}/approve")->assertStatus(200);

        // 4. Payroll Run Creation & Approval (Maker -> Ketua)
        $this->actingAs($this->staffKeuangan, 'sanctum');
        $runRes = $this->postJson('/api/v1/payroll/runs', [
            'attendance_period_id' => $periodId,
            'accrual_date' => '2026-10-30',
            'submit' => true,
        ], ['Idempotency-Key' => 'api-run-oct-2026'])->assertStatus(201);
        $runId = (int) $runRes->json('data.id');
        $itemId = (int) $runRes->json('data.items.0.id');

        // Maker cannot approve/post payroll run
        $this->postJson("/api/v1/payroll/runs/{$runId}/approve-and-post")->assertStatus(403);

        $this->actingAs($this->ketua, 'sanctum');
        $postedRunRes = $this->postJson("/api/v1/payroll/runs/{$runId}/approve-and-post")->assertStatus(200);
        $accrualJeId = (int) $postedRunRes->json('data.journal_entry_id');

        // Self-service slips: Staff Keuangan sees own slip; Sekretaris (unlinked) cannot download it via my-slips
        $this->actingAs($this->staffKeuangan, 'sanctum');
        $this->getJson('/api/v1/payroll/my-slips')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
        $this->get("/api/v1/payroll/my-slips/{$itemId}/pdf")->assertStatus(200);

        $this->actingAs($this->sekretaris, 'sanctum');
        $this->get("/api/v1/payroll/my-slips/{$itemId}/pdf")->assertStatus(404);

        // 5. Disbursement + XLSX Export + Reconciliation + Drill-Down
        $this->actingAs($this->staffKeuangan, 'sanctum');
        $disbRes = $this->postJson('/api/v1/payroll/disbursements', [
            'payroll_run_id' => $runId,
            'bank_account_id' => $this->bankGiro->id,
            'disbursement_date' => '2026-10-31',
            'submit' => true,
        ], ['Idempotency-Key' => 'api-disb-oct-2026'])->assertStatus(201);
        $disbId = (int) $disbRes->json('data.id');

        $this->actingAs($this->ketua, 'sanctum');
        $this->postJson("/api/v1/payroll/disbursements/{$disbId}/approve-and-post")->assertStatus(200);

        // Auditor can view reconciliation & export XLSX/PDF, but cannot approve or create
        $this->actingAs($this->auditor, 'sanctum');
        $this->getJson('/api/v1/payroll/reconciliation?as_of_date=2026-10-31')
            ->assertStatus(200)
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancy', '0.00');

        $this->get("/api/v1/payroll/disbursements/{$disbId}/export-xlsx")->assertStatus(200);
        $this->get("/api/v1/payroll/runs/{$runId}/slips-pdf")->assertStatus(200);

        // ReportDrillDown traces accrual JE back to payroll_run domain_record
        $drillRes = $this->getJson("/api/v1/reports/drill-down?target_type=journal_entry&target_id={$accrualJeId}&date_from=2026-10-01&date_to=2026-10-31");
        $drillRes->assertStatus(200);
        $this->assertSame('payroll_run', $drillRes->json('evidence_chain.0.domain_record.type'));
    }
}
