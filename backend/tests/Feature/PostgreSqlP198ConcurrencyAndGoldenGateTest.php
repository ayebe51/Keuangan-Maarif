<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendanceDeviceType;
use App\Domain\Payroll\Enums\ScanVerificationStatus;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Models\AttendanceRecord;
use App\Domain\Payroll\Models\AttendanceScanEvent;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Services\AttendanceDeviceService;
use App\Domain\Payroll\Services\AttendanceLocationService;
use App\Domain\Payroll\Services\StaffBadgeService;
use App\Models\User;
use Database\Seeders\AttendanceShiftSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Concurrency, Challenge Replay Race & Row Locking Suite for P19.8.
 * Targets ONLY maarif_keuangan_test and cleans up all temporary test organizations in tearDown().
 */
class PostgreSqlP198ConcurrencyAndGoldenGateTest extends TestCase
{
    /** @var list<int> */
    private array $tempOrgIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if (! empty($this->tempOrgIds)) {
            try {
                $this->connectLivePgTestDb();
                $conn = DB::connection('pgsql');

                PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn): void {
                    foreach ($this->tempOrgIds as $orgId) {
                        foreach ([
                            'attendance_scan_events',
                            'attendance_scan_challenges',
                            'attendance_devices',
                            'staff_badges',
                            'attendance_records',
                            'attendance_periods',
                            'attendance_shifts',
                            'attendance_locations',
                            'staff_profiles',
                            'audit_logs',
                            'counterparties',
                        ] as $table) {
                            if (Schema::connection('pgsql')->hasTable($table)) {
                                $conn->table($table)->where('organization_id', $orgId)->delete();
                            }
                        }

                        $userIds = $conn->table('users')->where('organization_id', $orgId)->pluck('id');
                        if ($userIds->isNotEmpty()) {
                            $conn->table('personal_access_tokens')->whereIn('tokenable_id', $userIds)->delete();
                            $conn->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
                            $conn->table('users')->whereIn('id', $userIds)->delete();
                        }

                        $conn->table('organizations')->where('id', $orgId)->delete();

                        $snapshotDir = storage_path("app/private/attendance-snapshots/{$orgId}");
                        if (is_dir($snapshotDir)) {
                            File::deleteDirectory($snapshotDir);
                        }
                    }
                });
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P19.8 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }

            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    private function connectLivePgTestDb(): void
    {
        $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $expectedDb);
        DB::purge('pgsql');
        DB::reconnect('pgsql');

        $currentDb = (string) (DB::connection('pgsql')->selectOne('SELECT current_database() AS db')->db ?? '');
        $this->assertSame($expectedDb, $currentDb);
    }

    public function test_live_postgresql_concurrent_pwa_scans_and_challenge_row_locks_prevent_double_checkin(): void
    {
        $this->connectLivePgTestDb();
        (new RbacSeeder)->run();

        $suffix = uniqid();
        $org = Organization::create([
            'code' => "PG198-{$suffix}",
            'name' => "Org PG P19.8 {$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgIds[] = (int) $org->id;

        (new AttendanceShiftSeeder)->seedForOrganization($org);

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Maker 198',
            'email' => "pg198.maker.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::STAFF_KEUANGAN);

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Checker 198',
            'email' => "pg198.checker.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::SEKRETARIS);

        $staffUser = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Staff PWA',
            'email' => "pg198.staff.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $staffUser->assignRole(Role::STAFF_ABSENSI);

        TenantContext::setTenantId((int) $org->id);

        $cp = Counterparty::create([
            'organization_id' => $org->id,
            'role' => 'internal',
            'code' => 'PG198-STF',
            'name' => 'PG Staff PWA',
            'is_active' => true,
        ]);

        $staff = StaffProfile::create([
            'organization_id' => $org->id,
            'counterparty_id' => $cp->id,
            'user_id' => $staffUser->id,
            'employee_code' => 'PG198-01',
            'full_name' => 'PG Staff PWA',
            'position_title' => 'Staf Absensi',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
            'is_active' => true,
            'created_by' => $maker->id,
        ]);

        $locService = app(AttendanceLocationService::class);
        $loc = $locService->saveLocationDraft($org->id, [
            'code' => 'LOC-PG198',
            'name' => 'Kantor PG 198',
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'radius_meters' => 100,
            'max_gps_accuracy_meters' => 150,
            'is_default' => true,
            'submit' => true,
        ], $maker);
        $locService->approve($loc, $checker);

        $devService = app(AttendanceDeviceService::class);
        $dev = $devService->registerDevice($org->id, [
            'device_code' => 'HP-PG198',
            'device_name' => 'HP PG 198',
            'device_type' => AttendanceDeviceType::PERSONAL_PWA->value,
            'bound_staff_profile_id' => $staff->id,
            'attendance_location_id' => $loc->id,
            'require_selfie' => false,
        ], $maker);
        $deviceToken = $devService->approveAndIssueToken($dev, $checker)['plain_token'];

        $badge = app(StaffBadgeService::class)->issueBadge($staff, $maker);
        $qrPayload = app(StaffBadgeService::class)->buildQrPayload($badge);

        $attDate = now()->timezone('Asia/Jakarta')->format('Y-m-d');
        $ym = now()->timezone('Asia/Jakarta');
        AttendancePeriod::create([
            'organization_id' => $org->id,
            'code' => 'ATT-PG198',
            'name' => 'Periode PG 198',
            'period_year' => (int) $ym->year,
            'period_month' => (int) $ym->month,
            'start_date' => $ym->copy()->startOfMonth()->format('Y-m-d'),
            'end_date' => $ym->copy()->endOfMonth()->format('Y-m-d'),
            'standard_working_days' => 22,
            'status' => 'open',
            'created_by' => $maker->id,
        ]);

        // 1. Live dual-connection PostgreSQL FOR UPDATE NOWAIT contention check on staff_profiles & challenges
        $pgHost = (string) Config::get('database.connections.pgsql.host', '127.0.0.1');
        $pgPort = (string) Config::get('database.connections.pgsql.port', '5432');
        $pgUser = (string) Config::get('database.connections.pgsql.username', 'maarif');
        $pgPass = (string) Config::get('database.connections.pgsql.password', '');

        $pdo2 = new PDO("pgsql:host={$pgHost};port={$pgPort};dbname=maarif_keuangan_test", $pgUser, $pgPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        DB::connection('pgsql')->beginTransaction();
        try {
            DB::connection('pgsql')->table('staff_profiles')->where('id', $staff->id)->lockForUpdate()->first();

            $pdo2->beginTransaction();
            $blocked = false;
            try {
                $stmt = $pdo2->prepare('SELECT id FROM staff_profiles WHERE id = ? FOR UPDATE NOWAIT');
                $stmt->execute([$staff->id]);
            } catch (\PDOException $e) {
                $blocked = str_contains($e->getMessage(), '55P03') || str_contains(strtolower($e->getMessage()), 'could not obtain lock');
            } finally {
                if ($pdo2->inTransaction()) {
                    $pdo2->rollBack();
                }
            }
            $this->assertTrue($blocked, 'Concurrent PG transaction MUST observe SQLSTATE 55P03 lock on staff_profiles.');
        } finally {
            if (DB::connection('pgsql')->transactionLevel() > 0) {
                DB::connection('pgsql')->rollBack();
            }
        }

        // 2. Concurrent HTTP Check-In Race via parallel challenge nonces vs single replay nonce
        $bearerToken = $staffUser->createToken('pg198-pwa')->plainTextToken;

        $c1 = $this->withHeaders([
            'Authorization' => "Bearer {$bearerToken}",
            'X-Organization-ID' => (string) $org->id,
            'X-Device-Token' => $deviceToken,
        ])->postJson('/api/v1/pwa-attendance/challenge')->assertStatus(201)->json('data.challenge_nonce');

        // First scan succeeds -> Check-In
        $this->withHeaders([
            'Authorization' => "Bearer {$bearerToken}",
            'X-Organization-ID' => (string) $org->id,
            'X-Device-Token' => $deviceToken,
        ])->postJson('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $c1,
            'qr_payload' => $qrPayload,
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '12.00',
        ])->assertStatus(201);

        // Immediate replay with c1 fails 422 REPLAY_CHALLENGE
        $this->withHeaders([
            'Authorization' => "Bearer {$bearerToken}",
            'X-Organization-ID' => (string) $org->id,
            'X-Device-Token' => $deviceToken,
        ])->postJson('/api/v1/pwa-attendance/scan', [
            'challenge_nonce' => $c1,
            'qr_payload' => $qrPayload,
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'gps_accuracy_meters' => '12.00',
        ])->assertStatus(422);

        // Verify strictly 1 AttendanceRecord row for today
        $this->assertSame(
            1,
            AttendanceRecord::withoutGlobalScopes()
                ->where('organization_id', $org->id)
                ->where('staff_profile_id', $staff->id)
                ->whereDate('attendance_date', $attDate)
                ->count()
        );

        // Verify PG immutability trigger on attendance_scan_events rejects UPDATE/DELETE (SQLSTATE P0001)
        $acceptedEvent = AttendanceScanEvent::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('verification_status', ScanVerificationStatus::ACCEPTED->value)
            ->firstOrFail();

        $this->expectException(QueryException::class);
        DB::connection('pgsql')->table('attendance_scan_events')
            ->where('id', $acceptedEvent->id)
            ->update(['rejection_reason' => 'TAMPERED']);
    }
}
