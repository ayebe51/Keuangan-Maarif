<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Models\HonorComponent;
use App\Domain\Payroll\Services\AttendancePeriodService;
use App\Domain\Payroll\Services\AttendanceRecordService;
use App\Domain\Payroll\Services\HonorSchemeService;
use App\Domain\Payroll\Services\StaffProfileService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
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
    fwrite(STDERR, "Refusing P18.8 E2E fixture on non-test DB '{$currentDb}'.\n");
    exit(1);
}

$action = $argv[1] ?? '';

if ($action === 'setup') {
    TenantContext::reset();
    app(RbacSeeder::class)->run();

    $suffix = bin2hex(random_bytes(4));
    TenantContext::setBypassScoping(true);

    $org = Organization::create([
        'code' => "P188-E2E-{$suffix}",
        'name' => "P188 E2E Test Org {$suffix}",
        'type' => 'cabang',
        'is_active' => true,
    ]);

    (new CoaSeeder)->seedCoaForOrganization($org);
    (new HonorComponentSeeder)->seedForOrganization($org);

    FiscalPeriod::create([
        'organization_id' => $org->id,
        'code' => '2026-12',
        'name' => 'Desember 2026',
        'period_type' => 'monthly',
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-31',
        'status' => FiscalPeriod::STATUS_OPEN,
        'is_current' => true,
    ]);

    $acc1120 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1120')->firstOrFail();
    $bankBri = BankAccount::create([
        'organization_id' => $org->id,
        'account_id' => $acc1120->id,
        'bank_name' => 'Bank BRI',
        'account_number' => '0308'.str_pad((string) $org->id, 11, '0', STR_PAD_LEFT),
        'account_name' => 'Giro BRI E2E P18',
        'type' => BankAccount::TYPE_GIRO,
        'is_active' => true,
    ]);

    $users = [];
    foreach ([
        Role::STAFF_KEUANGAN => "p18e2e.staff.{$suffix}@test.local",
        Role::SEKRETARIS => "p18e2e.sekretaris.{$suffix}@test.local",
        Role::REPORT_VIEWER => "p18e2e.viewer.{$suffix}@test.local",
    ] as $roleName => $email) {
        $u = User::create([
            'organization_id' => $org->id,
            'name' => "P18 E2E {$roleName}",
            'email' => $email,
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $u->assignRole($roleName);
        $users[$roleName] = $u;
    }

    TenantContext::setTenantId((int) $org->id);

    $maker = $users[Role::STAFF_KEUANGAN];
    $checker = $users[Role::SEKRETARIS];

    $staff = app(StaffProfileService::class)->upsert($org->id, [
        'employee_code' => 'E2E-STF-01',
        'full_name' => 'Ahmad Muzakki E2E',
        'position_title' => 'Staf Administrasi',
        'employment_type' => 'tetap',
        'join_date' => '2026-01-01',
        'bank_name' => 'BRI',
        'bank_account_number' => '1122334455',
        'bank_account_holder' => 'Ahmad Muzakki',
    ], $maker);

    $hpPokok = HonorComponent::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', 'HP-POKOK')->firstOrFail();
    $schemeService = app(HonorSchemeService::class);
    $scheme = $schemeService->saveSchemeDraft($org->id, [
        'code' => 'SKM-E2E-18',
        'name' => 'Skema E2E Phase 18',
        'effective_from' => '2026-12-01',
        'submit' => true,
        'items' => [['honor_component_id' => $hpPokok->id, 'amount' => '1750000.00']],
    ], $maker);
    $schemeService->approveScheme($scheme, $checker);

    $assign = $schemeService->createAssignmentDraft($org->id, [
        'staff_profile_id' => $staff->id,
        'honor_scheme_id' => $scheme->id,
        'effective_from' => '2026-12-01',
        'submit' => true,
    ], $maker);
    $schemeService->approveAssignment($assign, $checker);

    $attPeriodService = app(AttendancePeriodService::class);
    $attPeriod = $attPeriodService->openPeriod($org->id, [
        'period_year' => 2026,
        'period_month' => 12,
    ], $maker);
    app(AttendanceRecordService::class)->bulkUpsert($attPeriod, [
        ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-12-02', 'status' => 'hadir'],
    ], $maker);
    $attPeriodService->submitPeriod($attPeriod, $maker);
    $attPeriodService->approvePeriod($attPeriod, $checker);

    echo json_encode([
        'org_id' => $org->id,
        'bank_account_id' => $bankBri->id,
        'attendance_period_id' => $attPeriod->id,
        'users' => [
            'STAFF_KEUANGAN' => $users[Role::STAFF_KEUANGAN]->email,
            'SEKRETARIS' => $users[Role::SEKRETARIS]->email,
            'REPORT_VIEWER' => $users[Role::REPORT_VIEWER]->email,
        ],
    ], JSON_THROW_ON_ERROR);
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
            'payroll_disbursement_items',
            'payroll_disbursements',
            'payroll_run_item_lines',
            'payroll_run_items',
            'payroll_runs',
            'attendance_records',
            'attendance_periods',
            'staff_honor_assignments',
            'honor_scheme_items',
            'honor_schemes',
            'honor_components',
            'staff_profiles',
            'journal_entry_sources',
            'journal_lines',
            'journal_entries',
            'audit_logs',
            'bank_accounts',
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
    });

    echo "OK\n";
    exit(0);
}

fwrite(STDERR, "Unknown action '{$action}'.\n");
exit(1);
