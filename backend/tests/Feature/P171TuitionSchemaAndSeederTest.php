<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Permission;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\TariffVersion;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class P171TuitionSchemaAndSeederTest extends TestCase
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

    public function test_p171_tables_and_columns_exist_in_schema(): void
    {
        foreach ([
            'school_profiles',
            'academic_years',
            'school_student_enrollments',
            'tuition_billing_batches',
            'tuition_billing_batch_items',
            'tuition_import_batches',
            'tuition_import_rows',
            'briva_export_batches',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Tabel {$table} wajib ada.");
        }

        $this->assertTrue(Schema::hasColumn('tariff_versions', 'affiliation_status'));
    }

    public function test_billing_type_seeder_seeds_iuran_siswa_and_14_tariff_versions_idempotently(): void
    {
        $org = Organization::create([
            'code' => 'P171-TEST-ORG',
            'name' => 'Org Uji P17.1',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($org);
        (new BillingTypeSeeder)->seedBillingTypesForOrganization($org);
        // Run twice to verify idempotency
        (new BillingTypeSeeder)->seedBillingTypesForOrganization($org);

        $bt = BillingType::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('code', 'IURAN_SISWA')
            ->first();

        $this->assertNotNull($bt);
        $this->assertSame('1210', $bt->receivableAccount?->code);
        $this->assertSame('4100', $bt->targetAccount?->code);

        $tariffs = TariffVersion::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('billing_type_id', $bt->id)
            ->get();

        $this->assertCount(14, $tariffs);

        $expectedRates = [
            'MI|murni' => '500.00',
            'MI|afiliasi' => '250.00',
            'SD|murni' => '500.00',
            'SD|afiliasi' => '250.00',
            'MTS|murni' => '700.00',
            'MTS|afiliasi' => '350.00',
            'SMP|murni' => '700.00',
            'SMP|afiliasi' => '350.00',
            'MA|murni' => '1000.00',
            'MA|afiliasi' => '500.00',
            'SMA|murni' => '1000.00',
            'SMA|afiliasi' => '500.00',
            'SMK|murni' => '1000.00',
            'SMK|afiliasi' => '500.00',
        ];

        foreach ($tariffs as $t) {
            $key = $t->school_level->value.'|'.$t->affiliation_status->value;
            $this->assertArrayHasKey($key, $expectedRates);
            $this->assertSame($expectedRates[$key], (string) $t->amount);
            $this->assertTrue($t->isActive());
        }

        $this->assertSame(SchoolLevel::SD, SchoolLevel::fromString('SD'));
        $this->assertSame(AffiliationStatus::AFILIASI, AffiliationStatus::fromString('afiliasi'));
    }

    public function test_rbac_seeder_assigns_tuition_permissions_with_strict_sod_and_readonly_roles(): void
    {
        $this->seed(RbacSeeder::class);

        $this->assertGreaterThanOrEqual(49, count(Permission::ALL_PERMISSIONS));

        $staff = Role::findByName(Role::STAFF_KEUANGAN, 'sanctum');
        $this->assertTrue($staff->hasPermissionTo('tuition.view'));
        $this->assertTrue($staff->hasPermissionTo('tuition.manage_master'));
        $this->assertTrue($staff->hasPermissionTo('tuition.manage_enrollment'));
        $this->assertTrue($staff->hasPermissionTo('tuition.generate_batch'));
        $this->assertFalse($staff->hasPermissionTo('tuition.approve'));

        $sekretaris = Role::findByName(Role::SEKRETARIS, 'sanctum');
        $this->assertTrue($sekretaris->hasPermissionTo('tuition.approve'));

        $ketua = Role::findByName(Role::KETUA, 'sanctum');
        $this->assertTrue($ketua->hasPermissionTo('tuition.view'));
        $this->assertTrue($ketua->hasPermissionTo('tuition.approve'));
        $this->assertFalse($ketua->hasPermissionTo('tuition.generate_batch'));

        foreach ([Role::REPORT_VIEWER, Role::AUDITOR] as $roRoleName) {
            $roRole = Role::findByName($roRoleName, 'sanctum');
            $this->assertTrue($roRole->hasPermissionTo('tuition.view'));
            $this->assertFalse($roRole->hasPermissionTo('tuition.manage_master'));
            $this->assertFalse($roRole->hasPermissionTo('tuition.manage_enrollment'));
            $this->assertFalse($roRole->hasPermissionTo('tuition.generate_batch'));
            $this->assertFalse($roRole->hasPermissionTo('tuition.approve'));
        }
    }
}
