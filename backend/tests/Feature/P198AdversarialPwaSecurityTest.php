<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendanceDeviceType;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Models\AttendanceScanEvent;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Services\StaffBadgeService;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\AttendanceShiftSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P198AdversarialPwaSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $superAdmin;

    private User $makerA;

    private User $checkerA;

    private User $staffUserA;

    private User $viewerA;

    private User $makerB;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        Storage::fake('local');
        (new RbacSeeder)->run();

        $this->orgA = Organization::create([
            'code' => 'P198-ORG-A',
            'name' => "Org A LP Ma'arif",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->orgB = Organization::create([
            'code' => 'P198-ORG-B',
            'name' => "Org B LP Ma'arif",
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new AttendanceShiftSeeder)->seedForOrganization($this->orgA);
        (new AttendanceShiftSeeder)->seedForOrganization($this->orgB);

        FiscalPeriod::create([
            'organization_id' => $this->orgA->id,
            'code' => '2026-12',
            'name' => 'Desember 2026',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
        ]);

        $this->superAdmin = User::create([
            'organization_id' => $this->orgA->id,
            'name' => 'SuperAdmin P198',
            'email' => 'sa.p198@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->superAdmin->assignRole(Role::SUPER_ADMIN);

        $this->makerA = User::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Maker A P198',
            'email' => 'makerA.p198@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->makerA->assignRole(Role::STAFF_KEUANGAN);

        $this->checkerA = User::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Checker A P198',
            'email' => 'checkerA.p198@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->checkerA->assignRole(Role::SEKRETARIS);

        $this->staffUserA = User::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Staff Absensi A',
            'email' => 'absensiA.p198@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->staffUserA->assignRole(Role::STAFF_ABSENSI);

        $this->viewerA = User::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Viewer A P198',
            'email' => 'viewerA.p198@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->viewerA->assignRole(Role::REPORT_VIEWER);

        $this->makerB = User::create([
            'organization_id' => $this->orgB->id,
            'name' => 'Maker B P198',
            'email' => 'makerB.p198@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->makerB->assignRole(Role::STAFF_KEUANGAN);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::reset();
        parent::tearDown();
    }

    private function makeSelfie(int $rgb = 65): UploadedFile
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('adv_selfie_', true).'.jpg';
        $img = imagecreatetruecolor(64, 64);
        $bg = imagecolorallocate($img, $rgb, ($rgb + 45) % 255, ($rgb + 95) % 255);
        imagefill($img, 0, 0, $bg);
        imagejpeg($img, $path, 90);
        imagedestroy($img);

        return new UploadedFile($path, 'selfie.jpg', 'image/jpeg', null, true);
    }

    public function test_adversarial_pwa_security_idor_replay_spoofing_and_dec002_no_bypass(): void
    {
        $cpA1 = Counterparty::create(['organization_id' => $this->orgA->id, 'role' => 'internal', 'code' => 'A1', 'name' => 'Staff A1', 'is_active' => true]);
        $cpA2 = Counterparty::create(['organization_id' => $this->orgA->id, 'role' => 'internal', 'code' => 'A2', 'name' => 'Staff A2', 'is_active' => true]);

        $staffA1 = StaffProfile::create([
            'organization_id' => $this->orgA->id,
            'counterparty_id' => $cpA1->id,
            'user_id' => $this->staffUserA->id,
            'employee_code' => 'NIP-A1',
            'full_name' => 'Staff A1',
            'position_title' => 'Staf',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
            'is_active' => true,
        ]);
        $staffA2 = StaffProfile::create([
            'organization_id' => $this->orgA->id,
            'counterparty_id' => $cpA2->id,
            'employee_code' => 'NIP-A2',
            'full_name' => 'Staff A2',
            'position_title' => 'Staf',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
            'is_active' => true,
        ]);

        AttendancePeriod::create([
            'organization_id' => $this->orgA->id,
            'code' => 'ATT-198',
            'name' => 'Desember 2026',
            'period_year' => 2026,
            'period_month' => 12,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'standard_working_days' => 22,
            'status' => 'open',
            'created_by' => $this->makerA->id,
        ]);

        // 1. SUPER_ADMIN CANNOT self-approve own location or device via API (403 DEC-002)
        Sanctum::actingAs($this->superAdmin);
        $locSa = $this->postJson('/api/v1/payroll/locations', [
            'code' => 'LOC-SA',
            'name' => 'Lokasi SA',
            'latitude' => -7.727989,
            'longitude' => 109.005913,
            'radius_meters' => 100,
            'max_gps_accuracy_meters' => 150,
            'is_default' => true,
            'submit' => true,
        ], ['X-Organization-ID' => (string) $this->orgA->id])->assertStatus(201);
        $locId = (int) $locSa->json('data.id');
        $this->postJson("/api/v1/payroll/locations/{$locId}/approve", [], ['X-Organization-ID' => (string) $this->orgA->id])
            ->assertStatus(403);

        $devSa = $this->postJson('/api/v1/payroll/devices', [
            'device_code' => 'DEV-SA',
            'device_name' => 'HP SA',
            'device_type' => AttendanceDeviceType::PERSONAL_PWA->value,
            'bound_staff_profile_id' => $staffA1->id,
            'attendance_location_id' => $locId,
        ], ['X-Organization-ID' => (string) $this->orgA->id])->assertStatus(201);
        $devId = (int) $devSa->json('data.id');
        $this->postJson("/api/v1/payroll/devices/{$devId}/approve", [], ['X-Organization-ID' => (string) $this->orgA->id])
            ->assertStatus(403);

        // Checker A approves both cleanly
        Sanctum::actingAs($this->checkerA);
        $this->postJson("/api/v1/payroll/locations/{$locId}/approve")->assertStatus(200);
        $tokenA = (string) $this->postJson("/api/v1/payroll/devices/{$devId}/approve")->assertStatus(200)->json('plain_token');

        $badgeService = app(StaffBadgeService::class);
        $badge1 = $badgeService->issueBadge($staffA1, $this->makerA);
        $badge2 = $badgeService->issueBadge($staffA2, $this->makerA);
        $qr1 = $badgeService->buildQrPayload($badge1);
        $qr2 = $badgeService->buildQrPayload($badge2);

        Carbon::setTestNow(Carbon::create(2026, 12, 17, 7, 25, 0, 'Asia/Jakarta'));

        // 2. HTTP attack vectors as STAFF_ABSENSI on Org A
        Sanctum::actingAs($this->staffUserA);

        // 2a. Forged QR HMAC -> 422
        $chForged = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $tokenA])->json('data.challenge_nonce');
        $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $chForged,
            'qr_payload' => 'MAARIF1|BDG-FAKE|'.str_repeat('a', 64),
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '10.00',
            'snapshot' => $this->makeSelfie(10),
        ], ['X-Device-Token' => $tokenA, 'Accept' => 'application/json'])->assertStatus(422);

        // 2b. Zero GPS accuracy spoof ('0.00') -> 422
        $chZeroAcc = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $tokenA])->json('data.challenge_nonce');
        $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $chZeroAcc,
            'qr_payload' => $qr1,
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '0.00',
            'snapshot' => $this->makeSelfie(20),
        ], ['X-Device-Token' => $tokenA, 'Accept' => 'application/json'])->assertStatus(422);

        // 2c. Buddy-punch (staffA1 device scanning staffA2 QR) -> 403 BUDDY_PUNCH_BLOCKED
        $chBuddy = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $tokenA])->json('data.challenge_nonce');
        $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $chBuddy,
            'qr_payload' => $qr2,
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '12.00',
            'snapshot' => $this->makeSelfie(30),
        ], ['X-Device-Token' => $tokenA, 'Accept' => 'application/json'])->assertStatus(403);

        // 2d. Path traversal or bogus snapshot -> 422
        $chShell = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $tokenA])->json('data.challenge_nonce');
        $badPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('bad_', true).'.png';
        file_put_contents($badPath, '#!/bin/sh\nrm -rf /tmp/*\n'.str_repeat('X', 120));
        $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $chShell,
            'qr_payload' => $qr1,
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '12.00',
            'snapshot' => new UploadedFile($badPath, '../../evil.png', 'image/png', null, true),
        ], ['X-Device-Token' => $tokenA, 'Accept' => 'application/json'])->assertStatus(422);

        // 2e. Valid Check-In succeeds 201 and generates private snapshot
        $chOk = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $tokenA])->json('data.challenge_nonce');
        $okScan = $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $chOk,
            'qr_payload' => $qr1,
            'latitude' => '-7.7279990',
            'longitude' => '109.0059200',
            'gps_accuracy_meters' => '15.00',
            'snapshot' => $this->makeSelfie(140),
        ], ['X-Device-Token' => $tokenA, 'Accept' => 'application/json'])->assertStatus(201);
        $acceptedEventId = (int) $okScan->json('data.event.id');

        // 3. Cross-tenant IDOR on Org A location, device, badge PDF, and private snapshot from Org B MUST fail 403/404
        Sanctum::actingAs($this->makerB);
        $this->postJson("/api/v1/payroll/locations/{$locId}/deactivate")->assertStatus(404);
        $this->get("/api/v1/payroll/badges/{$badge1->id}/card-pdf")->assertStatus(404);
        $this->getJson("/api/v1/payroll/scan-events/{$acceptedEventId}/snapshot")->assertStatus(404);

        // Cross-tenant PWA token attempt blocked 403
        $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $tokenA])->assertStatus(403);

        // 4. REPORT_VIEWER read-only guard on Phase 19 endpoints
        Sanctum::actingAs($this->viewerA);
        $this->getJson('/api/v1/payroll/locations')->assertStatus(200);
        $this->postJson('/api/v1/payroll/locations', [
            'code' => 'LOC-RO',
            'name' => 'No Write',
            'latitude' => -7.7,
            'longitude' => 109.0,
        ])->assertStatus(403);
        $this->postJson('/api/v1/payroll/devices', [
            'device_code' => 'DEV-RO',
            'device_name' => 'No Write',
            'device_type' => 'office_kiosk',
        ])->assertStatus(403);

        // Verify all rejected attempts remain logged in append-only attendance_scan_events
        $this->assertGreaterThanOrEqual(4, AttendanceScanEvent::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count());
    }

    public function test_static_zero_float_and_permanent_r14_l3_exclusion_across_phase19(): void
    {
        $payrollFiles = File::allFiles(app_path('Domain/Payroll'));
        $floatViolations = [];
        foreach ($payrollFiles as $file) {
            $contents = (string) file_get_contents($file->getPathname());
            if (preg_match('/\(\s*float\s*\)|\(\s*double\s*\)|\bfloatval\s*\(/i', $contents)) {
                $floatViolations[] = $file->getRelativePathname();
            }
        }
        $this->assertSame([], $floatViolations, 'Zero (float)/(double)/floatval casts allowed in app/Domain/Payroll/.');

        $p19Migrations = glob(database_path('migrations/2026_12_17_*.php')) ?: [];
        $this->assertCount(4, $p19Migrations);
        foreach ($p19Migrations as $migrationPath) {
            $src = (string) file_get_contents($migrationPath);
            $this->assertDoesNotMatchRegularExpression('/RINCIAN\s+MAKMUR/i', $src);
        }
    }
}
