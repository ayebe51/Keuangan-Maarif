<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendanceDeviceType;
use App\Domain\Payroll\Enums\AttendanceStatus;
use App\Domain\Payroll\Enums\ScanLocationFlag;
use App\Domain\Payroll\Exceptions\ImmutablePayrollStateException;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\UnauthorizedAttendanceScanException;
use App\Domain\Payroll\Models\AttendanceDevice;
use App\Domain\Payroll\Models\AttendanceLocation;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Models\AttendanceScanEvent;
use App\Domain\Payroll\Models\StaffBadge;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Services\AttendanceDeviceService;
use App\Domain\Payroll\Services\AttendanceLocationService;
use App\Domain\Payroll\Services\BarcodeAttendanceProcessorService;
use App\Domain\Payroll\Services\StaffBadgeService;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\AttendanceShiftSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class P194BarcodeScanEngineTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $maker;

    private User $checker;

    private User $staffUser;

    private StaffProfile $staffA;

    private StaffProfile $staffB;

    private StaffBadge $badgeA;

    private StaffBadge $badgeB;

    private AttendanceLocation $location;

    private AttendanceDevice $personalDevice;

    private AttendancePeriod $openPeriod;

    private BarcodeAttendanceProcessorService $processor;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        Storage::fake('local');
        (new RbacSeeder)->run();

        $this->org = Organization::create([
            'code' => 'P194-ORG',
            'name' => "LP Ma'arif Uji P19.4",
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new AttendanceShiftSeeder)->seedForOrganization($this->org);

        $this->maker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Maker P19.4',
            'email' => 'maker.p194@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->maker->assignRole(Role::STAFF_KEUANGAN);

        $this->checker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Checker P19.4',
            'email' => 'checker.p194@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->checker->assignRole(Role::SEKRETARIS);

        $this->staffUser = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Ahmad PWA',
            'email' => 'ahmad.pwa@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->staffUser->assignRole(Role::STAFF_ABSENSI);

        $cpA = Counterparty::create([
            'organization_id' => $this->org->id,
            'role' => 'internal',
            'code' => 'STF-A',
            'name' => 'Ahmad PWA',
            'is_active' => true,
        ]);
        $cpB = Counterparty::create([
            'organization_id' => $this->org->id,
            'role' => 'internal',
            'code' => 'STF-B',
            'name' => 'Hasan Buddy',
            'is_active' => true,
        ]);

        $this->staffA = StaffProfile::create([
            'organization_id' => $this->org->id,
            'counterparty_id' => $cpA->id,
            'user_id' => $this->staffUser->id,
            'employee_code' => 'NIP-A',
            'full_name' => 'Ahmad PWA',
            'position_title' => 'Staf Umum',
            'employment_type' => 'tetap',
            'join_date' => '2025-01-01',
            'work_days_per_week' => 5,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);

        $this->staffB = StaffProfile::create([
            'organization_id' => $this->org->id,
            'counterparty_id' => $cpB->id,
            'employee_code' => 'NIP-B',
            'full_name' => 'Hasan Buddy',
            'position_title' => 'Staf Lapangan',
            'employment_type' => 'kontrak',
            'join_date' => '2025-01-01',
            'work_days_per_week' => 5,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);

        $badgeService = app(StaffBadgeService::class);
        $this->badgeA = $badgeService->issueBadge($this->staffA, $this->maker);
        $this->badgeB = $badgeService->issueBadge($this->staffB, $this->maker);

        $locService = app(AttendanceLocationService::class);
        $loc = $locService->saveLocationDraft($this->org->id, [
            'code' => 'LOC-PCNU',
            'name' => 'Kantor PCNU Cilacap',
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'radius_meters' => 100,
            'max_gps_accuracy_meters' => 150,
            'require_strict_geofence' => true,
            'is_default' => true,
            'submit' => true,
        ], $this->maker);
        $this->location = $locService->approve($loc, $this->checker);

        $devService = app(AttendanceDeviceService::class);
        $dev = $devService->registerDevice($this->org->id, [
            'device_code' => 'HP-AHMAD-01',
            'device_name' => 'HP Android Ahmad',
            'device_type' => AttendanceDeviceType::PERSONAL_PWA->value,
            'bound_staff_profile_id' => $this->staffA->id,
            'attendance_location_id' => $this->location->id,
            'require_selfie' => true,
        ], $this->maker);
        $this->personalDevice = $devService->approveAndIssueToken($dev, $this->checker)['device'];

        $this->openPeriod = AttendancePeriod::create([
            'organization_id' => $this->org->id,
            'code' => 'ATT-202612',
            'name' => 'Absensi Desember 2026',
            'period_year' => 2026,
            'period_month' => 12,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'standard_working_days' => 22,
            'status' => 'open',
            'created_by' => $this->maker->id,
        ]);

        $this->processor = app(BarcodeAttendanceProcessorService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::reset();
        parent::tearDown();
    }

    private function makeSelfie(string $name = 'selfie.jpg', int $seedRgb = 40): UploadedFile
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('selfie_', true).'.jpg';
        $img = imagecreatetruecolor(64, 64);
        $bg = imagecolorallocate($img, $seedRgb, ($seedRgb + 50) % 255, ($seedRgb + 110) % 255);
        imagefill($img, 0, 0, $bg);
        imagejpeg($img, $path, 90);
        imagedestroy($img);

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }

    public function test_wib_checkin_on_time_checkout_and_manual_overtime_preserved(): void
    {
        $badgeService = app(StaffBadgeService::class);
        $qrA = $badgeService->buildQrPayload($this->badgeA);

        // 07:25 WIB = 00:25 UTC -> Hadir (0 min late)
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 7, 25, 0, 'Asia/Jakarta'));
        $challenge1 = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);

        $inResult = $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
            'challenge_nonce' => $challenge1['challenge_nonce'],
            'qr_payload' => $qrA,
            'latitude' => '-7.7281000',
            'longitude' => '109.0059500',
            'gps_accuracy_meters' => '18.50',
            'idempotency_key' => 'SCAN-IN-001',
        ], $this->makeSelfie('in.jpg', 15), '10.0.0.5');

        $this->assertSame('check_in', $inResult['scan_action']);
        $this->assertSame('hadir', $inResult['computed_status']);
        $this->assertSame(0, $inResult['computed_late_minutes']);
        $this->assertSame('0.00', (string) $inResult['attendance_record']->overtime_hours);
        $this->assertSame('barcode_pwa', $inResult['attendance_record']->import_source);
        $this->assertNotNull($inResult['attendance_record']->evidence_path);
        Storage::disk('local')->assertExists($inResult['attendance_record']->evidence_path);

        // Idempotent replay with same key returns same record without creating duplicate event
        $replay = $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
            'idempotency_key' => 'SCAN-IN-001',
        ]);
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertCount(1, AttendanceScanEvent::withoutGlobalScopes()->where('organization_id', $this->org->id)->get());

        // Check-out at 17:15 WIB -> records check_out_at, keeps overtime_hours = 0.00 (manual input)
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 17, 15, 0, 'Asia/Jakarta'));
        $challenge2 = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);

        $outResult = $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
            'challenge_nonce' => $challenge2['challenge_nonce'],
            'qr_payload' => $qrA,
            'latitude' => '-7.7280000',
            'longitude' => '109.0059200',
            'gps_accuracy_meters' => '12.00',
        ], $this->makeSelfie('out.jpg', 95), '10.0.0.5');

        $this->assertSame('check_out', $outResult['scan_action']);
        $this->assertNotNull($outResult['attendance_record']->check_out_at);
        $this->assertSame('0.00', (string) $outResult['attendance_record']->overtime_hours);
        $this->assertSame(AttendanceStatus::HADIR, $outResult['attendance_record']->status);
    }

    public function test_wib_late_arrival_calculates_exact_late_minutes_even_under_utc_app_timezone(): void
    {
        $badgeService = app(StaffBadgeService::class);
        $qrA = $badgeService->buildQrPayload($this->badgeA);

        // Shift starts 07:30 + 10m grace. Scan at 07:55 WIB = 00:55 UTC -> terlambat 25 minutes
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 7, 55, 0, 'Asia/Jakarta'));
        $challenge = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);

        $result = $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
            'challenge_nonce' => $challenge['challenge_nonce'],
            'qr_payload' => $qrA,
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '10.00',
        ], $this->makeSelfie('late.jpg', 120));

        $this->assertSame('terlambat', $result['computed_status']);
        $this->assertSame(25, $result['computed_late_minutes']);
    }

    public function test_strict_geofencing_blocks_missing_low_accuracy_and_outside_radius_and_audits_them(): void
    {
        $badgeService = app(StaffBadgeService::class);
        $qrA = $badgeService->buildQrPayload($this->badgeA);
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 7, 25, 0, 'Asia/Jakarta'));

        // A. Missing GPS coordinates
        $c1 = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);
        try {
            $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
                'challenge_nonce' => $c1['challenge_nonce'],
                'qr_payload' => $qrA,
            ], $this->makeSelfie('nogps.jpg', 11));
            $this->fail('Scan without GPS MUST be rejected');
        } catch (InvalidPayrollWorkflowException $e) {
            $this->assertStringContainsString('GPS', $e->getMessage());
        }

        // B. Low GPS accuracy (> 150m max)
        $c2 = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);
        try {
            $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
                'challenge_nonce' => $c2['challenge_nonce'],
                'qr_payload' => $qrA,
                'latitude' => '-7.7279890',
                'longitude' => '109.0059130',
                'gps_accuracy_meters' => '320.00',
            ], $this->makeSelfie('lowacc.jpg', 22));
            $this->fail('Scan with GPS accuracy > max MUST be rejected');
        } catch (InvalidPayrollWorkflowException $e) {
            $this->assertStringContainsString('Akurasi GPS', $e->getMessage());
        }

        // C. Outside radius (~550m away from -7.7279890, 109.0059130)
        $c3 = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);
        try {
            $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
                'challenge_nonce' => $c3['challenge_nonce'],
                'qr_payload' => $qrA,
                'latitude' => '-7.7330000',
                'longitude' => '109.0059130',
                'gps_accuracy_meters' => '15.00',
            ], $this->makeSelfie('outside.jpg', 33));
            $this->fail('Scan outside radius MUST be rejected');
        } catch (InvalidPayrollWorkflowException $e) {
            $this->assertStringContainsString('Lokasi Anda berada', $e->getMessage());
        }

        $rejectedEvents = AttendanceScanEvent::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(3, $rejectedEvents);
        $this->assertSame('LOCATION_REQUIRED', $rejectedEvents[0]->rejection_reason);
        $this->assertSame(ScanLocationFlag::NOT_PROVIDED, $rejectedEvents[0]->location_flag);
        $this->assertSame('GPS_ACCURACY_TOO_LOW', $rejectedEvents[1]->rejection_reason);
        $this->assertSame(ScanLocationFlag::ACCURACY_REJECTED, $rejectedEvents[1]->location_flag);
        $this->assertSame('OUTSIDE_LOCATION_RADIUS', $rejectedEvents[2]->rejection_reason);
        $this->assertSame(ScanLocationFlag::OUTSIDE_RADIUS, $rejectedEvents[2]->location_flag);
        $this->assertTrue(bccomp((string) $rejectedEvents[2]->distance_meters, '500.00', 2) > 0);
    }

    public function test_anti_replay_nonce_anti_duplicate_selfie_shell_rejection_buddy_punch_and_closed_period(): void
    {
        $badgeService = app(StaffBadgeService::class);
        $qrA = $badgeService->buildQrPayload($this->badgeA);
        $qrB = $badgeService->buildQrPayload($this->badgeB);
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 7, 25, 0, 'Asia/Jakarta'));

        // 1. Buddy-punch: Staff A personal phone scanning Staff B QR MUST throw UnauthorizedAttendanceScanException (403)
        $c1 = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);
        try {
            $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
                'challenge_nonce' => $c1['challenge_nonce'],
                'qr_payload' => $qrB,
                'latitude' => '-7.7279890',
                'longitude' => '109.0059130',
                'gps_accuracy_meters' => '10.00',
            ], $this->makeSelfie('buddy.jpg', 44));
            $this->fail('Personal PWA scanning other staff badge MUST fail');
        } catch (UnauthorizedAttendanceScanException $e) {
            $this->assertSame('BUDDY_PUNCH_BLOCKED', $e->reasonCode);
        }

        // 2. Replay of consumed challenge_nonce c1 MUST fail REPLAY_CHALLENGE
        try {
            $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
                'challenge_nonce' => $c1['challenge_nonce'],
                'qr_payload' => $qrA,
                'latitude' => '-7.7279890',
                'longitude' => '109.0059130',
                'gps_accuracy_meters' => '10.00',
            ], $this->makeSelfie('replay.jpg', 55));
            $this->fail('Reused challenge nonce MUST fail');
        } catch (InvalidPayrollWorkflowException $e) {
            $this->assertStringContainsString('challenge nonce', $e->getMessage());
        }

        // 3. Disguised PHP payload uploaded with .jpg name MUST fail
        $fakePhpPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('shell_', true).'.jpg';
        file_put_contents($fakePhpPath, str_repeat('<?php echo "owned"; ?>', 10));
        $fakeSelfie = new UploadedFile($fakePhpPath, 'shell.jpg', 'image/jpeg', null, true);
        $c2 = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);
        try {
            $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
                'challenge_nonce' => $c2['challenge_nonce'],
                'qr_payload' => $qrA,
                'latitude' => '-7.7279890',
                'longitude' => '109.0059130',
                'gps_accuracy_meters' => '10.00',
            ], $fakeSelfie);
            $this->fail('Non-image disguised as JPEG MUST fail');
        } catch (InvalidPayrollWorkflowException $e) {
            $this->assertStringContainsString('gambar valid', $e->getMessage());
        }

        // 4. Anti-duplicate selfie SHA-256 across scans
        $selfie1 = $this->makeSelfie('same.jpg', 77);
        $rawBytes = file_get_contents($selfie1->getRealPath());
        $c3 = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);
        $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
            'challenge_nonce' => $c3['challenge_nonce'],
            'qr_payload' => $qrA,
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '10.00',
        ], $selfie1);

        Carbon::setTestNow(Carbon::create(2026, 12, 17, 17, 5, 0, 'Asia/Jakarta'));
        $clonePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('clone_', true).'.jpg';
        file_put_contents($clonePath, $rawBytes);
        $selfieClone = new UploadedFile($clonePath, 'clone.jpg', 'image/jpeg', null, true);
        $c4 = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);

        try {
            $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
                'challenge_nonce' => $c4['challenge_nonce'],
                'qr_payload' => $qrA,
                'latitude' => '-7.7279890',
                'longitude' => '109.0059130',
                'gps_accuracy_meters' => '10.00',
            ], $selfieClone);
            $this->fail('Duplicate selfie SHA-256 MUST fail');
        } catch (InvalidPayrollWorkflowException $e) {
            $this->assertStringContainsString('pernah digunakan sebelumnya', $e->getMessage());
        }

        // 5. Locked attendance period rejects scan via ImmutablePayrollStateException
        $this->openPeriod->update(['status' => 'locked']);
        $c5 = $this->processor->issueChallenge($this->org->id, $this->personalDevice, $this->staffUser);
        $this->expectException(ImmutablePayrollStateException::class);
        $this->processor->processScan($this->org->id, $this->personalDevice, $this->staffUser, [
            'challenge_nonce' => $c5['challenge_nonce'],
            'qr_payload' => $qrA,
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '10.00',
        ], $this->makeSelfie('fresh.jpg', 180));
    }
}
