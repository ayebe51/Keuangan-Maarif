<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendanceDeviceStatus;
use App\Domain\Payroll\Enums\AttendanceDeviceType;
use App\Domain\Payroll\Enums\AttendanceLocationStatus;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Services\AttendanceDeviceService;
use App\Domain\Payroll\Services\AttendanceLocationService;
use App\Domain\Payroll\Services\AttendanceShiftService;
use App\Domain\Payroll\Support\GeofenceCalculator;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Tests\TestCase;

class P193LocationShiftAndDeviceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $maker;

    private User $checker;

    private User $superAdmin;

    private StaffProfile $staff;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        (new RbacSeeder)->run();

        $this->org = Organization::create([
            'code' => 'P193-ORG',
            'name' => "LP Ma'arif Uji P19.3",
            'type' => 'cabang',
            'is_active' => true,
        ]);

        $this->maker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Maker P19.3',
            'email' => 'maker.p193@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->maker->assignRole(Role::STAFF_KEUANGAN);

        $this->checker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Checker P19.3',
            'email' => 'checker.p193@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->checker->assignRole(Role::SEKRETARIS);

        $this->superAdmin = User::create([
            'organization_id' => $this->org->id,
            'name' => 'SuperAdmin P19.3',
            'email' => 'super.p193@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->superAdmin->assignRole(Role::SUPER_ADMIN);

        $cp = Counterparty::create([
            'organization_id' => $this->org->id,
            'role' => 'internal',
            'code' => 'STF-193',
            'name' => 'Budi Santoso',
            'is_active' => true,
        ]);

        $this->staff = StaffProfile::create([
            'organization_id' => $this->org->id,
            'counterparty_id' => $cp->id,
            'employee_code' => 'NIP-193',
            'full_name' => 'Budi Santoso',
            'position_title' => 'Bendahara Operasional',
            'employment_type' => 'tetap',
            'join_date' => '2025-01-01',
            'work_days_per_week' => 5,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_geofence_calculator_validates_bounds_and_computes_accurate_haversine(): void
    {
        $zero = GeofenceCalculator::distanceMeters('-7.7279890', '109.0059130', '-7.7279890', '109.0059130');
        $this->assertSame('0.00', $zero);
        $this->assertTrue(GeofenceCalculator::isWithinRadius($zero, 100));

        // Approx ~55m offset
        $near = GeofenceCalculator::distanceMeters('-7.7279890', '109.0059130', '-7.7284500', '109.0059130');
        $this->assertTrue(bccomp($near, '40.00', 2) > 0 && bccomp($near, '65.00', 2) < 0);
        $this->assertTrue(GeofenceCalculator::isWithinRadius($near, 100));

        // Approx ~550m away -> outside 100m radius
        $far = GeofenceCalculator::distanceMeters('-7.7279890', '109.0059130', '-7.7330000', '109.0059130');
        $this->assertFalse(GeofenceCalculator::isWithinRadius($far, 100));

        $this->expectException(InvalidArgumentException::class);
        GeofenceCalculator::validateCoordinates('91.0', '109.0');
    }

    public function test_location_lifecycle_enforces_strict_dec002_even_for_super_admin_and_on_coordinate_edits(): void
    {
        $locService = app(AttendanceLocationService::class);

        $loc = $locService->saveLocationDraft($this->org->id, [
            'code' => 'LOC-PCNU',
            'name' => 'Kantor PCNU Cilacap',
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'radius_meters' => 100,
            'max_gps_accuracy_meters' => 150,
            'is_default' => true,
            'submit' => true,
        ], $this->superAdmin);

        $this->assertSame(AttendanceLocationStatus::PENDING_APPROVAL, $loc->status);

        // Even SUPER_ADMIN cannot self-approve own location
        try {
            $locService->approve($loc, $this->superAdmin);
            $this->fail('SUPER_ADMIN self-approval on location MUST fail DEC-002');
        } catch (PayrollSelfApprovalException $e) {
            $this->assertStringContainsString('DEC-002', $e->getMessage());
        }

        // Checker approves -> ACTIVE
        $approved = $locService->approve($loc, $this->checker);
        $this->assertSame(AttendanceLocationStatus::ACTIVE, $approved->status);

        // Editing coordinates resets status to pending_approval and clears approved_by -> requires fresh Checker
        $reopened = $locService->saveLocationDraft($this->org->id, [
            'latitude' => '-7.7281000',
            'longitude' => '109.0060000',
            'radius_meters' => 80,
            'submit' => true,
        ], $this->maker, $approved);

        $this->assertSame(AttendanceLocationStatus::PENDING_APPROVAL, $reopened->status);
        $this->assertNull($reopened->approved_by);

        $reapproved = $locService->approve($reopened, $this->checker);
        $this->assertSame(AttendanceLocationStatus::ACTIVE, $reapproved->status);
    }

    public function test_shift_and_device_dec002_hashing_and_revocation(): void
    {
        $shiftService = app(AttendanceShiftService::class);
        $locService = app(AttendanceLocationService::class);
        $deviceService = app(AttendanceDeviceService::class);

        $shift = $shiftService->upsertShift($this->org->id, [
            'code' => 'SHIFT-PAGI',
            'name' => 'Shift Pagi',
            'timezone' => 'Asia/Jakarta',
            'work_start_time' => '07:30',
            'work_end_time' => '16:00',
            'late_grace_minutes' => 10,
            'is_default' => true,
        ], $this->maker);

        $this->assertSame('Asia/Jakarta', $shift->timezone);
        $this->assertSame($shift->id, $shiftService->resolveEffectiveShift($this->org->id, $this->staff)?->id);

        $loc = $locService->saveLocationDraft($this->org->id, [
            'code' => 'LOC-MAIN',
            'name' => 'Kantor Pusat',
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'submit' => true,
        ], $this->maker);
        $loc = $locService->approve($loc, $this->checker);

        $device = $deviceService->registerDevice($this->org->id, [
            'device_code' => 'HP-BUDI-01',
            'device_name' => 'Samsung A55 Budi',
            'device_type' => AttendanceDeviceType::PERSONAL_PWA->value,
            'bound_staff_profile_id' => $this->staff->id,
            'attendance_location_id' => $loc->id,
        ], $this->maker);

        $this->assertSame(AttendanceDeviceStatus::PENDING_APPROVAL, $device->status);

        // Maker cannot self-approve device
        try {
            $deviceService->approveAndIssueToken($device, $this->maker);
            $this->fail('Maker self-approval on device MUST fail DEC-002');
        } catch (PayrollSelfApprovalException $e) {
            $this->assertStringContainsString('DEC-002', $e->getMessage());
        }

        // Checker approves & gets one-time plain token
        $result = $deviceService->approveAndIssueToken($device, $this->checker);
        $plainToken = $result['plain_token'];
        $activeDevice = $result['device'];

        $this->assertStringStartsWith('MDEV-', $plainToken);
        $this->assertSame(AttendanceDeviceStatus::ACTIVE, $activeDevice->status);
        $this->assertArrayNotHasKey('device_token_hash', $activeDevice->toArray());

        // Token authentication succeeds and resolves location
        $authed = $deviceService->authenticateByToken($plainToken, $this->org->id);
        $this->assertNotNull($authed);
        $this->assertSame($activeDevice->id, $authed->id);
        $this->assertSame($loc->id, $locService->resolveEffectiveLocation($this->org->id, $authed, $this->staff)?->id);

        // Revocation invalidates token immediately
        $deviceService->revoke($activeDevice, $this->checker, 'HP diganti');
        $this->assertNull($deviceService->authenticateByToken($plainToken, $this->org->id));
    }

    public function test_location_deactivate_endpoint_enforces_trimmed_reason_min_10_and_logs_audit(): void
    {
        $locService = app(AttendanceLocationService::class);

        $loc = $locService->saveLocationDraft($this->org->id, [
            'code' => 'LOC-DEACT',
            'name' => 'Kantor Cabang Lama',
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'radius_meters' => 100,
            'max_gps_accuracy_meters' => 150,
            'submit' => true,
        ], $this->maker);
        $loc = $locService->approve($loc, $this->checker);

        $headers = ['X-Organization-Id' => (string) $this->org->id];

        // Missing reason -> 422
        $this->actingAs($this->maker, 'sanctum')
            ->withHeaders($headers)
            ->postJson("/api/v1/payroll/locations/{$loc->id}/deactivate", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        // Whitespace-only or < 10 trimmed chars -> 422
        $this->actingAs($this->maker, 'sanctum')
            ->withHeaders($headers)
            ->postJson("/api/v1/payroll/locations/{$loc->id}/deactivate", ['reason' => '          '])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->actingAs($this->maker, 'sanctum')
            ->withHeaders($headers)
            ->postJson("/api/v1/payroll/locations/{$loc->id}/deactivate", ['reason' => '  123456789  '])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->assertSame(AttendanceLocationStatus::ACTIVE, $loc->fresh()->status);

        // Exact 10 trimmed chars -> 200 & audit log captures reason
        $this->actingAs($this->maker, 'sanctum')
            ->withHeaders($headers)
            ->postJson("/api/v1/payroll/locations/{$loc->id}/deactivate", [
                'reason' => '  Pindah gedung kantor baru  ',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', AttendanceLocationStatus::INACTIVE->value);

        $audit = DB::table('audit_logs')
            ->where('action', 'payroll.location.deactivated')
            ->where('model_id', $loc->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertStringContainsString('Pindah gedung kantor baru', (string) $audit->notes);
    }
}
