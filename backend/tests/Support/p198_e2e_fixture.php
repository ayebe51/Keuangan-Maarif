<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Services\StaffBadgeService;
use App\Models\User;
use Database\Seeders\AttendanceShiftSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PostgresTestCleanup;

$backendRoot = dirname(__DIR__, 2);
require $backendRoot.'/vendor/autoload.php';
$app = require $backendRoot.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
Config::set('database.default', 'pgsql');
Config::set('database.connections.pgsql.database', $pgTestDb);
DB::purge('pgsql');
DB::reconnect('pgsql');

$conn = DB::connection('pgsql');
$currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');

if ($currentDb !== 'maarif_keuangan_test') {
    fwrite(STDERR, "Refusing P19.8 E2E fixture on non-test DB '{$currentDb}'.\n");
    exit(1);
}

$action = $argv[1] ?? '';

if ($action === 'setup') {
    TenantContext::reset();
    app(RbacSeeder::class)->run();

    $suffix = bin2hex(random_bytes(4));
    TenantContext::setBypassScoping(true);

    $org = Organization::create([
        'code' => "P198-E2E-{$suffix}",
        'name' => "P198 E2E Org {$suffix}",
        'type' => 'cabang',
        'is_active' => true,
    ]);

    (new CoaSeeder)->seedCoaForOrganization($org);
    (new HonorComponentSeeder)->seedForOrganization($org);
    (new AttendanceShiftSeeder)->seedForOrganization($org);

    $nowWib = now()->timezone('Asia/Jakarta');
    FiscalPeriod::create([
        'organization_id' => $org->id,
        'code' => $nowWib->format('Y-m'),
        'name' => $nowWib->translatedFormat('F Y'),
        'period_type' => 'monthly',
        'start_date' => $nowWib->copy()->startOfMonth()->format('Y-m-d'),
        'end_date' => $nowWib->copy()->endOfMonth()->format('Y-m-d'),
        'status' => FiscalPeriod::STATUS_OPEN,
        'is_current' => true,
    ]);

    $users = [];
    foreach ([
        Role::STAFF_KEUANGAN => "p19e2e.maker.{$suffix}@test.local",
        Role::SEKRETARIS => "p19e2e.checker.{$suffix}@test.local",
        Role::STAFF_ABSENSI => "p19e2e.absensi.{$suffix}@test.local",
    ] as $roleName => $email) {
        $u = User::create([
            'organization_id' => $org->id,
            'name' => "P19 E2E {$roleName}",
            'email' => $email,
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $u->assignRole($roleName);
        $users[$roleName] = $u;
    }

    TenantContext::setTenantId((int) $org->id);

    $maker = $users[Role::STAFF_KEUANGAN];
    $absensiUser = $users[Role::STAFF_ABSENSI];

    $cp = Counterparty::create([
        'organization_id' => $org->id,
        'role' => 'internal',
        'code' => 'E2E-P19-01',
        'name' => 'Siti Rohmah E2E',
        'is_active' => true,
    ]);

    $staff = StaffProfile::create([
        'organization_id' => $org->id,
        'counterparty_id' => $cp->id,
        'user_id' => $absensiUser->id,
        'employee_code' => 'NIP-E2E-19',
        'full_name' => 'Siti Rohmah E2E',
        'position_title' => 'Staf Administrasi',
        'employment_type' => 'tetap',
        'join_date' => '2026-01-01',
        'is_active' => true,
        'created_by' => $maker->id,
    ]);

    AttendancePeriod::create([
        'organization_id' => $org->id,
        'code' => 'ATT-'.$nowWib->format('Ym'),
        'name' => 'Absensi '.$nowWib->format('Y-m'),
        'period_year' => (int) $nowWib->year,
        'period_month' => (int) $nowWib->month,
        'start_date' => $nowWib->copy()->startOfMonth()->format('Y-m-d'),
        'end_date' => $nowWib->copy()->endOfMonth()->format('Y-m-d'),
        'standard_working_days' => 22,
        'status' => 'open',
        'created_by' => $maker->id,
    ]);

    $badgeService = app(StaffBadgeService::class);
    $badge = $badgeService->issueBadge($staff, $maker);
    $qrDataUri = $badgeService->renderBadgeQrPngDataUri($badge);

    echo json_encode([
        'org_id' => $org->id,
        'staff_id' => $staff->id,
        'staff_name' => $staff->full_name,
        'badge_uid' => $badge->badge_uid,
        'qr_data_uri' => $qrDataUri,
        'users' => [
            'STAFF_KEUANGAN' => $users[Role::STAFF_KEUANGAN]->email,
            'SEKRETARIS' => $users[Role::SEKRETARIS]->email,
            'STAFF_ABSENSI' => $users[Role::STAFF_ABSENSI]->email,
        ],
    ], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

if ($action === 'teardown') {
    $orgId = (int) ($argv[2] ?? 0);
    if ($orgId <= 0) {
        fwrite(STDERR, "Invalid org_id for teardown.\n");
        exit(1);
    }

    PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn, $orgId): void {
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
            'honor_components',
            'audit_logs',
            'counterparties',
            'accounts',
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

        $snapshotDir = storage_path("app/private/attendance-snapshots/{$orgId}");
        if (is_dir($snapshotDir)) {
            File::deleteDirectory($snapshotDir);
        }
    });

    echo "OK\n";
    exit(0);
}

fwrite(STDERR, "Unknown action '{$action}'.\n");
exit(1);
