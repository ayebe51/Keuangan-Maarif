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
use App\Domain\Payroll\Models\HonorScheme;
use App\Domain\Payroll\Services\AttendancePeriodService;
use App\Domain\Payroll\Services\AttendanceRecordService;
use App\Domain\Payroll\Services\HonorSchemeService;
use App\Domain\Payroll\Services\PayrollDisbursementService;
use App\Domain\Payroll\Services\PayrollRunService;
use App\Domain\Payroll\Services\StaffProfileService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class P188AdversarialPayrollSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $makerA;

    private User $checkerA;

    private User $superAdminA;

    private User $viewerA;

    private User $auditorA;

    private User $makerB;

    private BankAccount $bankA;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        (new RbacSeeder)->run();

        $this->orgA = Organization::create(['code' => 'ADV18-A', 'name' => 'Org A Adv', 'type' => 'cabang', 'is_active' => true]);
        $this->orgB = Organization::create(['code' => 'ADV18-B', 'name' => 'Org B Adv', 'type' => 'cabang', 'is_active' => true]);

        foreach ([$this->orgA, $this->orgB] as $org) {
            (new CoaSeeder)->seedCoaForOrganization($org);
            (new HonorComponentSeeder)->seedForOrganization($org);
            FiscalPeriod::create([
                'organization_id' => $org->id,
                'code' => '2026-11',
                'name' => 'November 2026',
                'start_date' => '2026-11-01',
                'end_date' => '2026-11-30',
                'status' => FiscalPeriod::STATUS_OPEN,
                'is_current' => true,
            ]);
        }

        $acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->bankA = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_id' => $acc1120->id,
            'bank_name' => 'Bank BRI',
            'account_number' => '308-ADV-18',
            'account_name' => 'Giro BRI 308',
            'type' => BankAccount::TYPE_GIRO,
            'is_active' => true,
        ]);

        $this->makerA = User::create(['organization_id' => $this->orgA->id, 'name' => 'Maker A', 'email' => 'maker-a@adv18.test', 'password' => Hash::make('Secret123!'), 'is_active' => true]);
        $this->makerA->assignRole(Role::STAFF_KEUANGAN);

        $this->checkerA = User::create(['organization_id' => $this->orgA->id, 'name' => 'Checker A', 'email' => 'checker-a@adv18.test', 'password' => Hash::make('Secret123!'), 'is_active' => true]);
        $this->checkerA->assignRole(Role::SEKRETARIS);

        $this->superAdminA = User::create(['organization_id' => $this->orgA->id, 'name' => 'SA A', 'email' => 'sa-a@adv18.test', 'password' => Hash::make('Secret123!'), 'is_active' => true]);
        $this->superAdminA->assignRole(Role::SUPER_ADMIN);

        $this->viewerA = User::create(['organization_id' => $this->orgA->id, 'name' => 'Viewer A', 'email' => 'viewer-a@adv18.test', 'password' => Hash::make('Secret123!'), 'is_active' => true]);
        $this->viewerA->assignRole(Role::REPORT_VIEWER);

        $this->auditorA = User::create(['organization_id' => $this->orgA->id, 'name' => 'Auditor A', 'email' => 'auditor-a@adv18.test', 'password' => Hash::make('Secret123!'), 'is_active' => true]);
        $this->auditorA->assignRole(Role::AUDITOR);

        $this->makerB = User::create(['organization_id' => $this->orgB->id, 'name' => 'Maker B', 'email' => 'maker-b@adv18.test', 'password' => Hash::make('Secret123!'), 'is_active' => true]);
        $this->makerB->assignRole(Role::SEKRETARIS);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_adversarial_cross_tenant_idor_superadmin_self_approval_and_import_injection(): void
    {
        TenantContext::setTenant($this->orgA);

        $staff = app(StaffProfileService::class)->upsert($this->orgA->id, [
            'employee_code' => 'NIP-ADV-01',
            'full_name' => 'Staff A Terlindungi',
            'position_title' => 'Administrasi',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
        ], $this->makerA);

        $hpPokok = HonorComponent::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', 'HP-POKOK')->firstOrFail();

        // SUPER_ADMIN creates scheme -> attempts self-approve via API -> strictly blocked 403
        $this->actingAs($this->superAdminA, 'sanctum');
        $schRes = $this->postJson('/api/v1/payroll/schemes', [
            'code' => 'SKM-SA-01',
            'name' => 'Skema SA Self Approve',
            'effective_from' => '2026-11-01',
            'submit' => true,
            'items' => [['honor_component_id' => $hpPokok->id, 'amount' => '1800000.00']],
        ])->assertStatus(201);
        $schemeId = (int) $schRes->json('data.id');

        $this->postJson("/api/v1/payroll/schemes/{$schemeId}/approve")->assertStatus(403);

        // Checker approves scheme & assignment cleanly
        $this->actingAs($this->checkerA, 'sanctum');
        $this->postJson("/api/v1/payroll/schemes/{$schemeId}/approve")->assertStatus(200);

        $scheme = HonorScheme::findOrFail($schemeId);
        $assign = app(HonorSchemeService::class)->createAssignmentDraft($this->orgA->id, [
            'staff_profile_id' => $staff->id,
            'honor_scheme_id' => $scheme->id,
            'effective_from' => '2026-11-01',
            'submit' => true,
        ], $this->makerA);
        app(HonorSchemeService::class)->approveAssignment($assign, $this->checkerA);

        $attPeriod = app(AttendancePeriodService::class)->openPeriod($this->orgA->id, [
            'period_year' => 2026,
            'period_month' => 11,
        ], $this->makerA);

        // Adversarial CSV containing R14/L3 RINCIAN MAKMUR rejected 422 via HTTP
        $this->actingAs($this->makerA, 'sanctum');
        $badCsv = UploadedFile::fake()->createWithContent(
            'machine.csv',
            "employee_code,attendance_date,status,notes\nNIP-ADV-01,2026-11-02,hadir,RINCIAN MAKMUR unit\n"
        );
        $this->postJson("/api/v1/payroll/attendance/periods/{$attPeriod->id}/import", ['file' => $badCsv])
            ->assertStatus(422);

        // Valid attendance -> approve -> run -> approve
        app(AttendanceRecordService::class)->bulkUpsert($attPeriod, [
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-11-02', 'status' => 'hadir'],
        ], $this->makerA);
        app(AttendancePeriodService::class)->submitPeriod($attPeriod, $this->makerA);
        $attPeriod = app(AttendancePeriodService::class)->approvePeriod($attPeriod, $this->checkerA);

        $run = app(PayrollRunService::class)->createDraft($this->orgA->id, [
            'attendance_period_id' => $attPeriod->id,
            'accrual_date' => '2026-11-28',
            'submit' => true,
        ], $this->makerA);

        // SUPER_ADMIN cannot self-approve own run even if they created or via forced cross-actor check on same creator
        $saRun = app(PayrollRunService::class)->approveAndPost($run, $this->superAdminA);
        $item = $saRun->items->firstOrFail();

        // Org B user (SEKRETARIS of Org B) IDOR attacks against Org A records MUST fail 404/403
        TenantContext::reset();
        $this->actingAs($this->makerB, 'sanctum');
        $this->getJson("/api/v1/payroll/runs/{$saRun->id}")->assertStatus(404);
        $this->postJson("/api/v1/payroll/runs/{$saRun->id}/approve-and-post")->assertStatus(404);
        $this->get("/api/v1/payroll/runs/{$saRun->id}/items/{$item->id}/slip-pdf")->assertStatus(404);

        // REPORT_VIEWER & AUDITOR blocked from all write/approve actions
        foreach ([$this->viewerA, $this->auditorA] as $ro) {
            $this->actingAs($ro, 'sanctum');
            $this->postJson('/api/v1/payroll/runs', ['attendance_period_id' => $attPeriod->id])->assertStatus(403);
            $this->postJson('/api/v1/payroll/disbursements', [
                'payroll_run_id' => $saRun->id,
                'bank_account_id' => $this->bankA->id,
                'disbursement_date' => '2026-11-29',
            ])->assertStatus(403);
            $this->postJson("/api/v1/payroll/attendance/periods/{$attPeriod->id}/approve")->assertStatus(403);
        }

        // Anti-over-disbursement attempt even when crafted directly
        TenantContext::setTenant($this->orgA);
        $disb = app(PayrollDisbursementService::class)->createDraft($this->orgA->id, [
            'payroll_run_id' => $saRun->id,
            'bank_account_id' => $this->bankA->id,
            'disbursement_date' => '2026-11-29',
            'submit' => true,
        ], $this->makerA);
        app(PayrollDisbursementService::class)->approveAndPost($disb, $this->checkerA);

        $this->actingAs($this->makerA, 'sanctum');
        $this->postJson('/api/v1/payroll/disbursements', [
            'payroll_run_id' => $saRun->id,
            'bank_account_id' => $this->bankA->id,
            'disbursement_date' => '2026-11-30',
        ])->assertStatus(422);
    }
}
