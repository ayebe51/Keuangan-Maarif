<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\AttendanceShiftSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P195PwaAttendanceApiAndPayrollIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $maker;

    private User $checker;

    private User $staffAbsensi;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        Storage::fake('local');

        (new RbacSeeder)->run();

        $this->org = Organization::create([
            'code' => 'P195-ORG',
            'name' => "LP Ma'arif Uji P19.5",
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($this->org);
        (new HonorComponentSeeder)->seedForOrganization($this->org);
        (new AttendanceShiftSeeder)->seedForOrganization($this->org);

        FiscalPeriod::create([
            'organization_id' => $this->org->id,
            'code' => '2026-12',
            'name' => 'Desember 2026',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
        ]);

        $this->maker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Staff Keuangan P195',
            'email' => 'maker.p195@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->maker->assignRole(Role::STAFF_KEUANGAN);

        $this->checker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Sekretaris P195',
            'email' => 'checker.p195@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->checker->assignRole(Role::SEKRETARIS);

        $this->staffAbsensi = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Siti Staff Absensi',
            'email' => 'siti.absensi@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->staffAbsensi->assignRole(Role::STAFF_ABSENSI);

        $this->auditor = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Auditor P195',
            'email' => 'auditor.p195@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->auditor->assignRole(Role::AUDITOR);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::reset();
        parent::tearDown();
    }

    private function makeSelfie(int $rgb = 50): UploadedFile
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('api_selfie_', true).'.jpg';
        $img = imagecreatetruecolor(64, 64);
        $bg = imagecolorallocate($img, $rgb, ($rgb + 70) % 255, ($rgb + 130) % 255);
        imagefill($img, 0, 0, $bg);
        imagejpeg($img, $path, 90);
        imagedestroy($img);

        return new UploadedFile($path, 'selfie.jpg', 'image/jpeg', null, true);
    }

    public function test_full_pwa_qr_attendance_to_phase18_payroll_gl_posting_and_rbac_isolation(): void
    {
        // 1. Maker creates staff linked to Siti (STAFF_ABSENSI), honor scheme, and assigns it
        Sanctum::actingAs($this->maker);

        $staffRes = $this->postJson('/api/v1/payroll/staff', [
            'employee_code' => 'STF-P195',
            'full_name' => 'Siti Staff Absensi',
            'position_title' => 'Staf Administrasi',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
            'work_days_per_week' => 5,
            'user_id' => $this->staffAbsensi->id,
        ])->assertStatus(201);
        $staffId = (int) $staffRes->json('data.id');

        $components = $this->getJson('/api/v1/payroll/components')->assertStatus(200)->json('data');
        $hpPokok = collect($components)->firstWhere('code', 'HP-POKOK');
        $tjHadir = collect($components)->firstWhere('code', 'TJ-HADIR');
        $potTerlambat = collect($components)->firstWhere('code', 'POT-TERLAMBAT');

        $schemeRes = $this->postJson('/api/v1/payroll/schemes', [
            'code' => 'SKM-P195',
            'name' => 'Skema Honor P195',
            'effective_from' => '2026-12-01',
            'submit' => true,
            'items' => [
                ['honor_component_id' => $hpPokok['id'], 'amount' => '1000000.00'],
                ['honor_component_id' => $tjHadir['id'], 'amount' => '50000.00'],
                ['honor_component_id' => $potTerlambat['id'], 'amount' => '10000.00'],
            ],
        ])->assertStatus(201);
        $schemeId = (int) $schemeRes->json('data.id');

        // 2. Maker creates geofenced location (-7.7279890, 109.0059130 r=100m), QR Badge, and Personal PWA device
        $locRes = $this->postJson('/api/v1/payroll/locations', [
            'code' => 'LOC-KANTOR',
            'name' => 'Kantor PCNU Cilacap',
            'latitude' => -7.7279890,
            'longitude' => 109.0059130,
            'radius_meters' => 100,
            'max_gps_accuracy_meters' => 150,
            'is_default' => true,
            'submit' => true,
        ])->assertStatus(201);
        $locationId = (int) $locRes->json('data.id');

        // Maker CANNOT self-approve location (DEC-002 -> 403)
        $this->postJson("/api/v1/payroll/locations/{$locationId}/approve")->assertStatus(403);

        $badgeRes = $this->postJson('/api/v1/payroll/badges/issue', [
            'staff_profile_id' => $staffId,
        ])->assertStatus(201);
        $badgeId = (int) $badgeRes->json('data.id');
        $qrPayload = (string) $badgeRes->json('qr_payload');

        $this->get("/api/v1/payroll/badges/{$badgeId}/card-pdf")->assertStatus(200);

        $devRes = $this->postJson('/api/v1/payroll/devices', [
            'device_code' => 'HP-SITI-01',
            'device_name' => 'HP Redmi Siti',
            'device_type' => 'personal_pwa',
            'bound_staff_profile_id' => $staffId,
            'attendance_location_id' => $locationId,
        ])->assertStatus(201);
        $deviceId = (int) $devRes->json('data.id');

        // Maker CANNOT self-approve device (DEC-002 -> 403)
        $this->postJson("/api/v1/payroll/devices/{$deviceId}/approve")->assertStatus(403);

        $attPeriodRes = $this->postJson('/api/v1/payroll/attendance/periods', [
            'code' => 'ATT-202612',
            'name' => 'Absensi Desember 2026',
            'period_year' => 2026,
            'period_month' => 12,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'standard_working_days' => 22,
        ])->assertStatus(201);
        $attPeriodId = (int) $attPeriodRes->json('data.id');

        // 3. Auditor strictly read-only on Phase 19 endpoints
        Sanctum::actingAs($this->auditor);
        $this->getJson('/api/v1/payroll/locations')->assertStatus(200);
        $this->postJson('/api/v1/payroll/locations', [
            'code' => 'LOC-AUD',
            'name' => 'No Write',
            'latitude' => -7.7,
            'longitude' => 109.0,
        ])->assertStatus(403);
        $this->postJson('/api/v1/payroll/badges/issue', ['staff_profile_id' => $staffId])->assertStatus(403);

        // 4. Checker (Sekretaris) approves scheme, location, and device -> obtains one-time plain_token
        Sanctum::actingAs($this->checker);
        $this->postJson("/api/v1/payroll/schemes/{$schemeId}/approve")->assertStatus(200);
        $this->postJson("/api/v1/payroll/locations/{$locationId}/approve")->assertStatus(200);
        $approveDev = $this->postJson("/api/v1/payroll/devices/{$deviceId}/approve")->assertStatus(200);
        $deviceToken = (string) $approveDev->json('plain_token');
        $this->assertStringStartsWith('MDEV-', $deviceToken);

        // Maker creates assignment from active scheme, then Checker approves it
        Sanctum::actingAs($this->maker);
        $assignRes = $this->postJson('/api/v1/payroll/assignments', [
            'staff_profile_id' => $staffId,
            'honor_scheme_id' => $schemeId,
            'effective_from' => '2026-12-01',
            'submit' => true,
        ])->assertStatus(201);
        $assignmentId = (int) $assignRes->json('data.id');

        Sanctum::actingAs($this->checker);
        $this->postJson("/api/v1/payroll/assignments/{$assignmentId}/approve")->assertStatus(200);

        // 5. Minimal role STAFF_ABSENSI isolation check: blocked from all finance/admin routes, allowed on PWA
        Sanctum::actingAs($this->staffAbsensi);
        $this->getJson('/api/v1/journal-entries')->assertStatus(403);
        $this->getJson('/api/v1/bank-accounts')->assertStatus(403);
        $this->getJson('/api/v1/reports/trial-balance')->assertStatus(403);
        $this->getJson('/api/v1/payroll/locations')->assertStatus(403);
        $this->getJson('/api/v1/payroll/staff')->assertStatus(403);
        $this->getJson('/api/v1/pwa-attendance/context')->assertStatus(200)
            ->assertJsonPath('data.device_paired', false);

        // Challenge & scan fail without valid X-Device-Token
        $this->postJson('/api/v1/pwa-attendance/challenge')->assertStatus(401);
        $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => 'MDEV-FAKE'])->assertStatus(403);

        // Day 1 (17 Dec 2026 07:20 WIB): On-time scan inside radius
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 7, 20, 0, 'Asia/Jakarta'));
        $ctx1 = $this->getJson('/api/v1/pwa-attendance/context', ['X-Device-Token' => $deviceToken])
            ->assertStatus(200)
            ->assertJsonPath('data.device_paired', true);
        $this->assertSame('LOC-KANTOR', $ctx1->json('data.location.code'));

        // First test outside-radius HTTP rejection -> 422
        $chOut = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $deviceToken])
            ->assertStatus(201)->json('data.challenge_nonce');
        $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $chOut,
            'qr_payload' => $qrPayload,
            'latitude' => '-7.7340000',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '12.00',
            'snapshot' => $this->makeSelfie(12),
        ], ['X-Device-Token' => $deviceToken, 'Accept' => 'application/json'])->assertStatus(422);

        // Valid Day 1 Check-In inside radius -> 201 (hadir)
        $chIn1 = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $deviceToken])
            ->assertStatus(201)->json('data.challenge_nonce');
        $scan1 = $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $chIn1,
            'qr_payload' => $qrPayload,
            'latitude' => '-7.7280100',
            'longitude' => '109.0059300',
            'gps_accuracy_meters' => '10.00',
            'snapshot' => $this->makeSelfie(30),
        ], ['X-Device-Token' => $deviceToken, 'Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame('hadir', $scan1->json('data.computed_status'));

        // Day 2 (18 Dec 2026 07:50 WIB): Late arrival (20m late) -> terlambat
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 7, 50, 0, 'Asia/Jakarta'));
        $chIn2 = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $deviceToken])
            ->assertStatus(201)->json('data.challenge_nonce');
        $scan2 = $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $chIn2,
            'qr_payload' => $qrPayload,
            'latitude' => '-7.7280000',
            'longitude' => '109.0059100',
            'gps_accuracy_meters' => '14.00',
            'snapshot' => $this->makeSelfie(90),
        ], ['X-Device-Token' => $deviceToken, 'Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame('terlambat', $scan2->json('data.computed_status'));
        $this->assertSame(20, $scan2->json('data.computed_late_minutes'));

        $this->getJson('/api/v1/pwa-attendance/my-history')->assertStatus(200)
            ->assertJsonCount(3, 'data'); // 1 rejected outside-radius + 2 accepted check-ins

        // 6. Maker reviews scan events & snapshot image, submits & approves Period -> generates PayrollRun
        Sanctum::actingAs($this->maker);
        $eventsRes = $this->getJson('/api/v1/payroll/scan-events')->assertStatus(200);
        $acceptedEvent = collect($eventsRes->json('data'))->firstWhere('verification_status', 'accepted');
        $this->assertNotNull($acceptedEvent);
        $this->get("/api/v1/payroll/scan-events/{$acceptedEvent['id']}/snapshot")->assertStatus(200);

        $this->postJson("/api/v1/payroll/attendance/periods/{$attPeriodId}/submit")->assertStatus(200);

        Sanctum::actingAs($this->checker);
        $this->postJson("/api/v1/payroll/attendance/periods/{$attPeriodId}/approve")->assertStatus(200);

        Sanctum::actingAs($this->maker);
        // Net honor for Siti:
        // Pokok (1,000,000) + TJ-HADIR (2 days present [1 hadir + 1 terlambat] * 50,000 = 100,000)
        // Minus POT-TERLAMBAT (1 occurrence * 10,000 = 10,000) => 1,090,000.00!
        $runRes = $this->postJson('/api/v1/payroll/runs', [
            'attendance_period_id' => $attPeriodId,
            'accrual_date' => '2026-12-30',
            'description' => 'Honor Desember 2026 dari Scan PWA',
        ])->assertStatus(201);
        $runId = (int) $runRes->json('data.id');
        $this->assertSame('1090000.00', $runRes->json('data.total_net_payable'));

        Sanctum::actingAs($this->checker);
        $approvedRun = $this->postJson("/api/v1/payroll/runs/{$runId}/approve-and-post")->assertStatus(200);
        $journalId = (int) $approvedRun->json('data.journal_entry_id');
        $this->assertGreaterThan(0, $journalId);

        $je = JournalEntry::with('lines.account')->findOrFail($journalId);
        $this->assertSame('posted', $je->status);
        $src = JournalEntrySource::where('journal_entry_id', $je->id)->first();
        $this->assertSame(JournalEntrySource::TYPE_PAYROLL_RUN, $src?->source_type);

        $acc5110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '5110')->firstOrFail();
        $acc2300 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2300')->firstOrFail();
        $this->assertSame('1090000.00', (string) $je->lines->firstWhere('account_id', $acc5110->id)?->debit);
        $this->assertSame('1090000.00', (string) $je->lines->firstWhere('account_id', $acc2300->id)?->credit);

        // STAFF_ABSENSI can also view/download own posted slip (self-service)!
        Sanctum::actingAs($this->staffAbsensi);
        $mySlips = $this->getJson('/api/v1/payroll/my-slips')->assertStatus(200)->json('data');
        $this->assertCount(1, $mySlips);
        $this->get("/api/v1/payroll/my-slips/{$mySlips[0]['id']}/pdf")->assertStatus(200);
    }

    public function test_public_pwa_attendance_without_login_supports_office_and_field_duty_with_reason(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 8, 15, 0, 'Asia/Jakarta'));

        // Setup staff, active location, badge, open period & approved MDEV device as Maker/Checker
        Sanctum::actingAs($this->maker);
        $staffRes = $this->postJson('/api/v1/payroll/staff', [
            'employee_code' => 'NIP-PUB-01',
            'full_name' => 'Ahmad Dinas Luar',
            'position_title' => 'Koordinator Lapangan',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
        ])->assertStatus(201);
        $staffId = (int) $staffRes->json('data.id');

        $locRes = $this->postJson('/api/v1/payroll/locations', [
            'code' => 'LOC-PUB-01',
            'name' => 'Kantor PCNU Publik',
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'radius_meters' => 100,
            'max_gps_accuracy_meters' => 150,
            'require_strict_geofence' => true,
            'is_default' => true,
            'submit' => true,
        ])->assertStatus(201);
        $locId = (int) $locRes->json('data.id');

        $badgeRes = $this->postJson('/api/v1/payroll/badges/issue', [
            'staff_profile_id' => $staffId,
        ])->assertStatus(201);
        $qrPayload = (string) $badgeRes->json('qr_payload');

        $devRes = $this->postJson('/api/v1/payroll/devices', [
            'device_code' => 'HP-PUB-01',
            'device_name' => 'HP Publik Staff',
            'device_type' => 'personal_pwa',
            'bound_staff_profile_id' => $staffId,
            'attendance_location_id' => $locId,
        ])->assertStatus(201);
        $devId = (int) $devRes->json('data.id');

        $this->postJson('/api/v1/payroll/attendance/periods', [
            'code' => 'ATT-202612-PUB',
            'name' => 'Absensi Desember 2026 Publik',
            'period_year' => 2026,
            'period_month' => 12,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'standard_working_days' => 22,
        ])->assertStatus(201);

        Sanctum::actingAs($this->checker);
        $this->postJson("/api/v1/payroll/locations/{$locId}/approve")->assertStatus(200);
        $deviceToken = (string) $this->postJson("/api/v1/payroll/devices/{$devId}/approve")
            ->assertStatus(200)
            ->json('plain_token');

        // Clear authentication completely to simulate public unauthenticated mobile PWA access
        Auth::guard('sanctum')->forgetUser();
        Auth::forgetGuards();
        TenantContext::reset();

        // Unpaired public context returns zero org data; /my-history remains 401 protected (Privacy Mode)
        $this->getJson('/api/v1/pwa-attendance/context')
            ->assertStatus(200)
            ->assertJsonPath('data.device_paired', false)
            ->assertJsonPath('data.location', null);
        $this->getJson('/api/v1/pwa-attendance/my-history')->assertStatus(401);

        // Paired public context resolves org/device without user login
        $this->getJson('/api/v1/pwa-attendance/context', ['X-Device-Token' => $deviceToken])
            ->assertStatus(200)
            ->assertJsonPath('data.device_paired', true)
            ->assertJsonPath('data.location.code', 'LOC-PUB-01')
            ->assertJsonPath('data.staff.full_name', 'Ahmad Dinas Luar');

        // 1. Public scan in 'office' mode outside radius -> blocked 422
        $ch1 = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $deviceToken])
            ->assertStatus(201)->json('data.challenge_nonce');
        $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $ch1,
            'qr_payload' => $qrPayload,
            'attendance_mode' => 'office',
            'latitude' => '-7.7340000',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '12.00',
            'snapshot' => $this->makeSelfie(10),
        ], ['X-Device-Token' => $deviceToken, 'Accept' => 'application/json'])->assertStatus(422);

        // 2. Public scan in 'field_duty' mode WITHOUT reason -> blocked 422
        $ch2 = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $deviceToken])
            ->assertStatus(201)->json('data.challenge_nonce');
        $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $ch2,
            'qr_payload' => $qrPayload,
            'attendance_mode' => 'field_duty',
            'external_duty_reason' => 'abc',
            'latitude' => '-7.7340000',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '12.00',
            'snapshot' => $this->makeSelfie(20),
        ], ['X-Device-Token' => $deviceToken, 'Accept' => 'application/json'])->assertStatus(422);

        // 3. Public scan in 'field_duty' mode WITH valid reason outside radius -> 201 Accepted as tugas_luar!
        $ch3 = $this->postJson('/api/v1/pwa-attendance/challenge', [], ['X-Device-Token' => $deviceToken])
            ->assertStatus(201)->json('data.challenge_nonce');
        $dutyScan = $this->post('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $ch3,
            'qr_payload' => $qrPayload,
            'attendance_mode' => 'field_duty',
            'external_duty_reason' => 'Visitasi MTs Ma\'arif NU Kroya',
            'latitude' => '-7.7340000',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '12.00',
            'snapshot' => $this->makeSelfie(55),
        ], ['X-Device-Token' => $deviceToken, 'Accept' => 'application/json'])->assertStatus(201);

        $this->assertSame('field_duty', $dutyScan->json('data.attendance_mode'));
        $this->assertSame('tugas_luar', $dutyScan->json('data.computed_status'));
        $this->assertSame(0, $dutyScan->json('data.computed_late_minutes'));
        $this->assertSame('Visitasi MTs Ma\'arif NU Kroya', $dutyScan->json('data.external_duty_reason'));
        $this->assertSame('field_duty_outside', $dutyScan->json('data.event.location_flag'));
        $this->assertSame('Dinas Luar: Visitasi MTs Ma\'arif NU Kroya', $dutyScan->json('data.attendance_record.notes'));
        $this->assertNull($dutyScan->json('data.attendance_record.created_by'));
    }
}
