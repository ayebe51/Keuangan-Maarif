<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Permission;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Models\AttendanceDevice;
use App\Domain\Payroll\Models\AttendanceLocation;
use App\Domain\Payroll\Models\AttendanceShift;
use App\Domain\Payroll\Models\StaffBadge;
use Database\Seeders\AttendanceShiftSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class P191PwaAttendanceSchemaAndSeederTest extends TestCase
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

    public function test_p191_tables_and_staff_profile_extensions_exist_in_schema(): void
    {
        foreach ([
            'attendance_locations',
            'attendance_shifts',
            'staff_badges',
            'attendance_devices',
            'attendance_scan_challenges',
            'attendance_scan_events',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Tabel {$table} wajib ada.");
        }

        $this->assertTrue(Schema::hasColumn('staff_profiles', 'default_shift_id'));
        $this->assertTrue(Schema::hasColumn('staff_profiles', 'assigned_location_id'));
    }

    public function test_attendance_shift_seeder_is_idempotent_and_uses_asia_jakarta(): void
    {
        $org = Organization::create([
            'code' => 'P191-TEST-ORG',
            'name' => 'Org Uji P19.1',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        $seeder = new AttendanceShiftSeeder;
        $first = $seeder->seedForOrganization($org);
        $second = $seeder->seedForOrganization($org);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('SHIFT-REGULER', $first->code);
        $this->assertSame('Asia/Jakarta', $first->timezone);
        $this->assertSame('07:30', $first->work_start_time);
        $this->assertSame('16:00', $first->work_end_time);
        $this->assertSame(10, $first->late_grace_minutes);
        $this->assertSame(5, $first->scan_cooldown_minutes);
        $this->assertSame(30, $first->min_checkout_minutes_after_checkin);
        $this->assertTrue($first->is_default);
        $this->assertTrue($first->is_active);
        $this->assertCount(1, AttendanceShift::withoutGlobalScopes()->where('organization_id', $org->id)->get());
    }

    public function test_rbac_seeder_adds_p19_permissions_and_isolates_staff_absensi_role(): void
    {
        (new RbacSeeder)->run();

        $this->assertCount(57, Permission::ALL_PERMISSIONS);
        $this->assertContains('payroll.pwa_scan', Permission::ALL_PERMISSIONS);
        $this->assertContains('payroll.manage_devices', Permission::ALL_PERMISSIONS);

        $staffAbsensi = Role::findByName(Role::STAFF_ABSENSI, 'sanctum');
        $this->assertTrue($staffAbsensi->hasPermissionTo('payroll.pwa_scan'));
        foreach ([
            'payroll.view',
            'payroll.manage_master',
            'payroll.manage_attendance',
            'payroll.manage_devices',
            'payroll.generate_run',
            'payroll.approve',
            'journal.view',
            'bank.view',
            'report.view',
            'tuition.view',
            'fund.view',
            'receivable.view',
            'audit.view',
        ] as $forbidden) {
            $this->assertFalse(
                $staffAbsensi->hasPermissionTo($forbidden),
                "Role STAFF_ABSENSI tidak boleh memiliki permission {$forbidden}."
            );
        }

        $staffKeuangan = Role::findByName(Role::STAFF_KEUANGAN, 'sanctum');
        $this->assertTrue($staffKeuangan->hasPermissionTo('payroll.manage_devices'));
        $this->assertTrue($staffKeuangan->hasPermissionTo('payroll.pwa_scan'));
        $this->assertFalse($staffKeuangan->hasPermissionTo('payroll.approve'));

        $sekretaris = Role::findByName(Role::SEKRETARIS, 'sanctum');
        $this->assertTrue($sekretaris->hasPermissionTo('payroll.manage_devices'));
        $this->assertTrue($sekretaris->hasPermissionTo('payroll.approve'));

        foreach ([Role::REPORT_VIEWER, Role::AUDITOR] as $readOnlyRoleName) {
            $roRole = Role::findByName($readOnlyRoleName, 'sanctum');
            $this->assertFalse($roRole->hasPermissionTo('payroll.manage_devices'));
            $this->assertFalse($roRole->hasPermissionTo('payroll.pwa_scan'));
        }
    }

    public function test_models_preserve_decimal_precision_and_hide_sensitive_hashes(): void
    {
        $location = new AttendanceLocation([
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
        ]);
        $this->assertSame('-7.7279890', (string) $location->latitude);
        $this->assertSame('109.0059130', (string) $location->longitude);

        $badge = new StaffBadge([
            'badge_uid' => 'BDG-123456',
            'hmac_digest' => str_repeat('a', 64),
        ]);
        $this->assertArrayNotHasKey('hmac_digest', $badge->toArray());

        $device = new AttendanceDevice([
            'device_code' => 'DEV-01',
            'device_token_hash' => str_repeat('b', 64),
        ]);
        $this->assertArrayNotHasKey('device_token_hash', $device->toArray());
    }
}
