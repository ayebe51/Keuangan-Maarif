<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Organization\Services\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

class PostgreSqlP191PwaSchemaAndTriggersTest extends TestCase
{
    /** @var array<int> */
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
                $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
                Config::set('database.default', 'pgsql');
                Config::set('database.connections.pgsql.database', $expectedDb);
                DB::purge('pgsql');
                $conn = DB::connection('pgsql');
                $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');

                if ($currentDb === $expectedDb) {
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
                                'counterparties',
                                'fiscal_periods',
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
                        }
                    });
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P19.1 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }

            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    private function pgConn(): ConnectionInterface
    {
        $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $expectedDb);
        DB::purge('pgsql');

        $conn = DB::connection('pgsql');
        $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
        $this->assertSame($expectedDb, $currentDb);

        return $conn;
    }

    public function test_postgresql_p191_check_constraints_unique_indexes_and_immutable_trigger(): void
    {
        $conn = $this->pgConn();
        $now = now()->format('Y-m-d H:i:s');
        $suffix = uniqid('pg191_', true);

        $orgId = (int) $conn->table('organizations')->insertGetId([
            'code' => 'PG191-'.substr($suffix, -10),
            'name' => 'Org PG P19.1',
            'type' => 'cabang',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->tempOrgIds[] = $orgId;

        $makerId = (int) $conn->table('users')->insertGetId([
            'organization_id' => $orgId,
            'name' => 'Maker PG191',
            'email' => "maker_{$suffix}@example.org",
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $checkerId = (int) $conn->table('users')->insertGetId([
            'organization_id' => $orgId,
            'name' => 'Checker PG191',
            'email' => "checker_{$suffix}@example.org",
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $cpId = (int) $conn->table('counterparties')->insertGetId([
            'organization_id' => $orgId,
            'role' => 'internal',
            'code' => 'STF-191',
            'name' => 'Staff PG191',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $staffId = (int) $conn->table('staff_profiles')->insertGetId([
            'organization_id' => $orgId,
            'counterparty_id' => $cpId,
            'employee_code' => 'NIP-191',
            'full_name' => 'Staff PG191',
            'position_title' => 'Staf Absensi',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
            'work_days_per_week' => 5,
            'is_active' => true,
            'created_by' => $makerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 1. attendance_locations DEC-002 CHECK rejects created_by = approved_by
        try {
            $conn->table('attendance_locations')->insert([
                'organization_id' => $orgId,
                'code' => 'LOC-SELF',
                'name' => 'Lokasi Self Approve',
                'latitude' => '-7.7279890',
                'longitude' => '109.0059130',
                'radius_meters' => 100,
                'max_gps_accuracy_meters' => 150,
                'require_strict_geofence' => true,
                'status' => 'active',
                'created_by' => $makerId,
                'approved_by' => $makerId,
                'approved_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->fail('chk_att_locations_maker_checker MUST reject created_by = approved_by');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_att_locations_maker_checker', $e->getMessage());
        }

        // 2. attendance_locations radius CHECK rejects out-of-range radius (< 10)
        try {
            $conn->table('attendance_locations')->insert([
                'organization_id' => $orgId,
                'code' => 'LOC-RAD',
                'name' => 'Lokasi Radius Invalid',
                'latitude' => '-7.7279890',
                'longitude' => '109.0059130',
                'radius_meters' => 5,
                'status' => 'draft',
                'created_by' => $makerId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->fail('chk_att_locations_radius MUST reject radius_meters < 10');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_att_locations_radius', $e->getMessage());
        }

        $locationId = (int) $conn->table('attendance_locations')->insertGetId([
            'organization_id' => $orgId,
            'code' => 'LOC-PCNU',
            'name' => 'Kantor PCNU Cilacap',
            'latitude' => '-7.7279890',
            'longitude' => '109.0059130',
            'radius_meters' => 100,
            'max_gps_accuracy_meters' => 150,
            'require_strict_geofence' => true,
            'is_default' => true,
            'status' => 'active',
            'created_by' => $makerId,
            'approved_by' => $checkerId,
            'approved_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 3. attendance_devices personal_pwa MUST have bound_staff_profile_id + DEC-002 CHECK
        try {
            $conn->table('attendance_devices')->insert([
                'organization_id' => $orgId,
                'device_code' => 'DEV-UNBOUND',
                'device_name' => 'HP Tanpa Pemilik',
                'device_type' => 'personal_pwa',
                'bound_staff_profile_id' => null,
                'status' => 'pending_approval',
                'created_by' => $makerId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->fail('chk_att_devices_personal_bound MUST reject unbound personal_pwa');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_att_devices_personal_bound', $e->getMessage());
        }

        try {
            $conn->table('attendance_devices')->insert([
                'organization_id' => $orgId,
                'device_code' => 'DEV-SELF',
                'device_name' => 'HP Self Approve',
                'device_type' => 'personal_pwa',
                'bound_staff_profile_id' => $staffId,
                'status' => 'active',
                'created_by' => $makerId,
                'approved_by' => $makerId,
                'approved_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->fail('chk_att_devices_maker_checker MUST reject created_by = approved_by');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_att_devices_maker_checker', $e->getMessage());
        }

        $deviceId = (int) $conn->table('attendance_devices')->insertGetId([
            'organization_id' => $orgId,
            'device_code' => 'DEV-001',
            'device_name' => 'HP Staff PG191',
            'device_type' => 'personal_pwa',
            'bound_staff_profile_id' => $staffId,
            'attendance_location_id' => $locationId,
            'device_token_hash' => hash('sha256', 'secret-'.$suffix),
            'require_selfie' => true,
            'status' => 'active',
            'created_by' => $makerId,
            'approved_by' => $checkerId,
            'approved_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 4. staff_badges partial unique allows only 1 active badge per staff
        $badgeId = (int) $conn->table('staff_badges')->insertGetId([
            'organization_id' => $orgId,
            'staff_profile_id' => $staffId,
            'badge_uid' => 'BDG-PG-01',
            'badge_version' => 1,
            'hmac_digest' => hash('sha256', 'hmac1'),
            'status' => 'active',
            'issued_at' => $now,
            'issued_by' => $makerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $conn->table('staff_badges')->insert([
                'organization_id' => $orgId,
                'staff_profile_id' => $staffId,
                'badge_uid' => 'BDG-PG-02',
                'badge_version' => 2,
                'hmac_digest' => hash('sha256', 'hmac2'),
                'status' => 'active',
                'issued_at' => $now,
                'issued_by' => $makerId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->fail('uk_staff_badges_one_active MUST reject second active badge for same staff');
        } catch (QueryException $e) {
            $this->assertStringContainsString('uk_staff_badges_one_active', $e->getMessage());
        }

        // 5. Extended chk_att_records_source permits barcode_pwa
        $attPeriodId = (int) $conn->table('attendance_periods')->insertGetId([
            'organization_id' => $orgId,
            'code' => 'ATT-191',
            'name' => 'Desember 2026',
            'period_year' => 2026,
            'period_month' => 12,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'standard_working_days' => 22,
            'status' => 'open',
            'created_by' => $makerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $attRecordId = (int) $conn->table('attendance_records')->insertGetId([
            'organization_id' => $orgId,
            'attendance_period_id' => $attPeriodId,
            'staff_profile_id' => $staffId,
            'attendance_date' => '2026-12-17',
            'status' => 'hadir',
            'check_in_at' => '2026-12-17 00:25:00',
            'late_minutes' => 0,
            'overtime_hours' => '0.00',
            'is_half_day' => false,
            'import_source' => 'barcode_pwa',
            'created_by' => $makerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->assertGreaterThan(0, $attRecordId);

        // 6. attendance_scan_events is append-only (UPDATE & DELETE blocked with P0001)
        $eventId = (int) $conn->table('attendance_scan_events')->insertGetId([
            'organization_id' => $orgId,
            'attendance_period_id' => $attPeriodId,
            'attendance_record_id' => $attRecordId,
            'attendance_location_id' => $locationId,
            'staff_profile_id' => $staffId,
            'staff_badge_id' => $badgeId,
            'attendance_device_id' => $deviceId,
            'scan_action' => 'check_in',
            'verification_status' => 'accepted',
            'scanned_at' => $now,
            'computed_status' => 'hadir',
            'computed_late_minutes' => 0,
            'latitude' => '-7.7280000',
            'longitude' => '109.0059200',
            'gps_accuracy_meters' => '12.50',
            'distance_meters' => '5.40',
            'location_flag' => 'inside_radius',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $conn->table('attendance_scan_events')->where('id', $eventId)->update(['verification_status' => 'rejected']);
            $this->fail('trg_attendance_scan_events_immutable MUST reject UPDATE');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        try {
            $conn->table('attendance_scan_events')->where('id', $eventId)->delete();
            $this->fail('trg_attendance_scan_events_immutable MUST reject DELETE');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
    }
}
