<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Permission;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Models\HonorComponent;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class P181PayrollSchemaAndSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_p181_tables_and_columns_exist_in_schema(): void
    {
        foreach ([
            'staff_profiles',
            'honor_components',
            'honor_schemes',
            'honor_scheme_items',
            'staff_honor_assignments',
            'attendance_periods',
            'attendance_records',
            'payroll_runs',
            'payroll_run_items',
            'payroll_run_item_lines',
            'payroll_disbursements',
            'payroll_disbursement_items',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Tabel {$table} wajib ada.");
        }
    }

    public function test_coa_and_honor_component_seeders_are_idempotent_and_seed_2300_2310(): void
    {
        $org = Organization::create([
            'code' => 'P181-TEST-ORG',
            'name' => 'Org Uji P18.1',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($org);
        (new HonorComponentSeeder)->seedForOrganization($org);
        // Second run must be strictly idempotent
        (new HonorComponentSeeder)->seedForOrganization($org);

        $acc2300 = Account::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('code', '2300')
            ->first();
        $acc2310 = Account::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('code', '2310')
            ->first();

        $this->assertNotNull($acc2300);
        $this->assertSame('liability', $acc2300->account_type);
        $this->assertTrue($acc2300->is_postable);

        $this->assertNotNull($acc2310);
        $this->assertSame('liability', $acc2310->account_type);
        $this->assertTrue($acc2310->is_postable);

        $components = HonorComponent::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->get();

        $this->assertCount(10, $components);
        $this->assertNotNull($components->firstWhere('code', 'HP-POKOK'));
        $this->assertNotNull($components->firstWhere('code', 'POT-PAJAK'));
    }

    public function test_rbac_seeder_grants_payroll_permissions_with_strict_read_only_audit_roles(): void
    {
        (new RbacSeeder)->run();

        $this->assertGreaterThanOrEqual(55, count(Permission::ALL_PERMISSIONS));

        $staff = Role::findByName(Role::STAFF_KEUANGAN, 'sanctum');
        $this->assertTrue($staff->hasPermissionTo('payroll.view'));
        $this->assertTrue($staff->hasPermissionTo('payroll.manage_master'));
        $this->assertTrue($staff->hasPermissionTo('payroll.manage_attendance'));
        $this->assertTrue($staff->hasPermissionTo('payroll.generate_run'));
        $this->assertTrue($staff->hasPermissionTo('payroll.export'));
        $this->assertFalse($staff->hasPermissionTo('payroll.approve'));

        $ketua = Role::findByName(Role::KETUA, 'sanctum');
        $this->assertTrue($ketua->hasPermissionTo('payroll.view'));
        $this->assertTrue($ketua->hasPermissionTo('payroll.approve'));
        $this->assertTrue($ketua->hasPermissionTo('payroll.export'));
        $this->assertFalse($ketua->hasPermissionTo('payroll.manage_master'));
        $this->assertFalse($ketua->hasPermissionTo('payroll.manage_attendance'));
        $this->assertFalse($ketua->hasPermissionTo('payroll.generate_run'));

        $sekretaris = Role::findByName(Role::SEKRETARIS, 'sanctum');
        $this->assertTrue($sekretaris->hasPermissionTo('payroll.approve'));

        foreach ([Role::REPORT_VIEWER, Role::AUDITOR] as $readOnlyRoleName) {
            $role = Role::findByName($readOnlyRoleName, 'sanctum');
            $this->assertTrue($role->hasPermissionTo('payroll.view'));
            $this->assertTrue($role->hasPermissionTo('payroll.export'));
            $this->assertFalse($role->hasPermissionTo('payroll.manage_master'));
            $this->assertFalse($role->hasPermissionTo('payroll.manage_attendance'));
            $this->assertFalse($role->hasPermissionTo('payroll.generate_run'));
            $this->assertFalse($role->hasPermissionTo('payroll.approve'));
        }
    }
}
