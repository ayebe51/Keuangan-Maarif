<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\HonorCalculationMode;
use App\Domain\Payroll\Enums\HonorComponentType;
use App\Domain\Payroll\Enums\HonorSchemeStatus;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Models\HonorComponent;
use App\Domain\Payroll\Models\StaffHonorAssignment;
use App\Domain\Payroll\Services\HonorComponentService;
use App\Domain\Payroll\Services\HonorSchemeService;
use App\Domain\Payroll\Services\StaffProfileService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class P182MasterAndSchemeTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $maker;

    private User $checker;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        (new RbacSeeder)->run();

        $this->org = Organization::create([
            'code' => 'P182-ORG',
            'name' => 'Org Uji P18.2',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($this->org);
        (new HonorComponentSeeder)->seedForOrganization($this->org);

        $this->maker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Staff Keuangan',
            'email' => 'maker-p182@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->maker->assignRole(Role::STAFF_KEUANGAN);

        $this->checker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Sekretaris',
            'email' => 'checker-p182@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->checker->assignRole(Role::SEKRETARIS);

        $this->superAdmin = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Super Admin',
            'email' => 'superadmin-p182@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->superAdmin->assignRole(Role::SUPER_ADMIN);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_staff_profile_auto_provisions_internal_counterparty_and_blocks_r14_l3(): void
    {
        TenantContext::setTenant($this->org);

        $service = app(StaffProfileService::class);
        $staff = $service->upsert($this->org->id, [
            'employee_code' => 'STF-2026-01',
            'full_name' => 'Siti Aminah, S.Pd.',
            'position_title' => 'Staff Sekretariat',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-05',
            'work_days_per_week' => 5,
            'bank_name' => 'BRI',
            'bank_account_number' => '0123456789',
            'bank_account_holder' => 'Siti Aminah',
            'user_id' => $this->maker->id,
        ], $this->maker);

        $this->assertNotNull($staff->counterparty_id);
        $this->assertSame(Counterparty::ROLE_INTERNAL, $staff->counterparty->role);
        $this->assertSame('STF-STF-2026-01', $staff->counterparty->code);
        $this->assertSame($this->maker->id, $staff->user_id);

        $this->expectException(InvalidPayrollWorkflowException::class);
        $service->upsert($this->org->id, [
            'employee_code' => 'RM-999',
            'full_name' => 'RINCIAN MAKMUR Staff',
            'position_title' => 'Staf',
            'employment_type' => 'honorer',
            'join_date' => '2026-01-05',
        ], $this->maker);
    }

    public function test_honor_component_blocks_isolated_control_accounts(): void
    {
        TenantContext::setTenant($this->org);
        $service = app(HonorComponentService::class);

        foreach (['1210', '2110', '2200', '2300'] as $blockedCode) {
            $acc = Account::withoutGlobalScopes()
                ->where('organization_id', $this->org->id)
                ->where('code', $blockedCode)
                ->firstOrFail();

            try {
                $service->upsert($this->org->id, [
                    'code' => 'BAD-'.$blockedCode,
                    'name' => 'Invalid Component '.$blockedCode,
                    'component_type' => HonorComponentType::EARNING->value,
                    'calculation_mode' => HonorCalculationMode::FIXED_MONTHLY->value,
                    'default_amount' => '100000.00',
                    'expense_account_id' => $acc->id,
                ], $this->maker);
                $this->fail("Control account {$blockedCode} MUST be rejected.");
            } catch (InvalidPayrollWorkflowException $e) {
                $this->assertStringContainsString($blockedCode, $e->getMessage());
            }
        }
    }

    public function test_honor_scheme_and_assignment_enforce_strict_dec002_even_for_super_admin(): void
    {
        TenantContext::setTenant($this->org);

        $staffService = app(StaffProfileService::class);
        $staff = $staffService->upsert($this->org->id, [
            'employee_code' => 'NIP-002',
            'full_name' => 'Budi Santoso',
            'position_title' => 'Bendahara Operasional',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
        ], $this->maker);

        $hpPokok = HonorComponent::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', 'HP-POKOK')
            ->firstOrFail();
        $tjHadir = HonorComponent::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', 'TJ-HADIR')
            ->firstOrFail();

        $schemeService = app(HonorSchemeService::class);
        $scheme = $schemeService->saveSchemeDraft($this->org->id, [
            'code' => 'SKM-STAF-2026',
            'name' => 'Skema Honor Staff Tetap 2026',
            'effective_from' => '2026-07-01',
            'submit' => true,
            'items' => [
                ['honor_component_id' => $hpPokok->id, 'amount' => '2000000.00'],
                ['honor_component_id' => $tjHadir->id, 'amount' => '25000.00'],
            ],
        ], $this->superAdmin);

        // SUPER_ADMIN cannot self-approve own scheme
        try {
            $schemeService->approveScheme($scheme, $this->superAdmin);
            $this->fail('SUPER_ADMIN MUST NOT self-approve own scheme.');
        } catch (PayrollSelfApprovalException $e) {
            $this->assertStringContainsString('DEC-002', $e->getMessage());
        }

        // Different Checker approves scheme
        $approvedScheme = $schemeService->approveScheme($scheme, $this->checker);
        $this->assertSame(HonorSchemeStatus::ACTIVE, $approvedScheme->status);

        // Assignment also enforces DEC-002 and supersedes previous active assignment cleanly
        $a1 = $schemeService->createAssignmentDraft($this->org->id, [
            'staff_profile_id' => $staff->id,
            'honor_scheme_id' => $approvedScheme->id,
            'effective_from' => '2026-07-01',
            'custom_overrides' => [$hpPokok->id => '2250000.00'],
            'submit' => true,
        ], $this->maker);

        try {
            $schemeService->approveAssignment($a1, $this->maker);
            $this->fail('Maker MUST NOT self-approve assignment.');
        } catch (PayrollSelfApprovalException $e) {
            $this->assertStringContainsString('DEC-002', $e->getMessage());
        }

        $approvedA1 = $schemeService->approveAssignment($a1, $this->checker);
        $this->assertSame(StaffHonorAssignment::STATUS_ACTIVE, $approvedA1->status);

        $a2 = $schemeService->createAssignmentDraft($this->org->id, [
            'staff_profile_id' => $staff->id,
            'honor_scheme_id' => $approvedScheme->id,
            'effective_from' => '2026-07-01',
            'custom_overrides' => [$hpPokok->id => '2500000.00'],
            'submit' => true,
        ], $this->maker);
        $approvedA2 = $schemeService->approveAssignment($a2, $this->checker);

        $this->assertSame(StaffHonorAssignment::STATUS_SUPERSEDED, $approvedA1->fresh()->status);
        $this->assertSame(StaffHonorAssignment::STATUS_ACTIVE, $approvedA2->status);
        $resolved = $schemeService->resolveEffectiveAssignment($this->org->id, $staff->id, '2026-07-15');
        $this->assertSame($approvedA2->id, $resolved?->id);
    }
}
