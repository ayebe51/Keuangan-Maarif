<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Services\AcademicYearService;
use App\Domain\Receivable\Services\SchoolProfileService;
use App\Domain\Receivable\Services\StudentEnrollmentService;
use App\Models\User;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CoaSeeder;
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
    fwrite(STDERR, "Refusing E2E fixture operation on non-test DB '{$currentDb}'.\n");
    exit(1);
}

$action = $argv[1] ?? '';

if ($action === 'setup') {
    TenantContext::reset();
    app(RbacSeeder::class)->run();

    $suffix = bin2hex(random_bytes(4));
    TenantContext::setBypassScoping(true);

    $org = Organization::create([
        'code' => "P178-E2E-{$suffix}",
        'name' => "P178 E2E Test Org {$suffix}",
        'type' => 'cabang',
        'is_active' => true,
    ]);

    (new CoaSeeder)->seedCoaForOrganization($org);
    (new BillingTypeSeeder)->seedBillingTypesForOrganization($org);

    FiscalPeriod::create([
        'organization_id' => $org->id,
        'code' => '2026-07',
        'name' => 'Juli 2026',
        'period_type' => 'monthly',
        'start_date' => '2026-07-01',
        'end_date' => '2026-07-31',
        'status' => FiscalPeriod::STATUS_OPEN,
        'is_current' => true,
    ]);

    $accBank = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1120')->firstOrFail();
    $bankAccount = BankAccount::create([
        'organization_id' => $org->id,
        'account_number' => '03089999'.substr((string) $org->id, 0, 6),
        'bank_name' => 'Bank BRI',
        'account_name' => 'BRI E2E P178',
        'account_id' => $accBank->id,
        'is_active' => true,
    ]);

    $makeUser = function (string $prefix, string $role) use ($org, $suffix): User {
        $u = User::create([
            'organization_id' => $org->id,
            'name' => "E2E {$prefix}",
            'email' => "p178.{$prefix}.{$suffix}@test.local",
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $u->assignRole($role);

        return $u;
    };

    $staff = $makeUser('staff', Role::STAFF_KEUANGAN);
    $sekretaris = $makeUser('sekretaris', Role::SEKRETARIS);
    $viewer = $makeUser('viewer', Role::REPORT_VIEWER);

    TenantContext::setTenantId((int) $org->id);

    $ay = app(AcademicYearService::class)->create($org->id, [
        'code' => '2026/2027',
        'name' => 'TP 2026/2027 E2E',
        'start_date' => '2026-07-01',
        'end_date' => '2027-06-30',
        'is_active' => true,
    ], $staff);

    $profile = app(SchoolProfileService::class)->upsertProfile($org->id, [
        'name' => 'MI Ma\'arif E2E Kroya',
        'code' => "MI-E2E-{$suffix}",
        'school_level' => 'MI',
        'affiliation_status' => 'murni',
        'district_name' => 'Kroya',
        'briva_customer_id' => '77'.substr($suffix, 0, 4),
        'briva_number' => '1681004691'.substr((string) random_int(10000, 99999), 0, 5),
    ], $staff);

    $enrService = app(StudentEnrollmentService::class);
    $enr = $enrService->saveDraft($org->id, [
        'counterparty_id' => $profile->counterparty_id,
        'academic_year_id' => $ay->id,
        'semester' => 1,
        'grade_counts' => ['1' => 20, '2' => 20, '3' => 15, '4' => 15, '5' => 15, '6' => 15],
    ], $staff);
    $enr = $enrService->submitForApproval($enr, $staff);
    $enrService->approve($enr, $sekretaris);

    echo json_encode([
        'org_id' => $org->id,
        'bank_account_id' => $bankAccount->id,
        'academic_year_id' => $ay->id,
        'users' => [
            'STAFF_KEUANGAN' => $staff->email,
            'SEKRETARIS' => $sekretaris->email,
            'REPORT_VIEWER' => $viewer->email,
        ],
    ]);
    exit(0);
}

if ($action === 'teardown') {
    $orgId = (int) ($argv[2] ?? 0);
    PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn, $orgId) {
        if ($orgId > 0) {
            foreach ([
                'audit_logs',
                'briva_export_batches',
                'tuition_import_rows',
                'tuition_import_batches',
                'tuition_billing_batch_items',
                'tuition_billing_batches',
                'school_student_enrollments',
                'academic_years',
                'school_profiles',
                'receivable_allocations',
                'receivable_ledger_entries',
                'invoice_items',
                'payment_receipts',
                'receivables',
                'journal_entry_sources',
                'journal_lines',
                'journal_entries',
                'tariff_versions',
                'billing_types',
                'counterparty_aliases',
                'counterparties',
                'bank_accounts',
                'accounts',
                'fiscal_periods',
            ] as $table) {
                if (Schema::connection('pgsql')->hasTable($table)) {
                    $conn->table($table)->where('organization_id', $orgId)->delete();
                }
            }

            $userIds = $conn->table('users')->where('organization_id', $orgId)->pluck('id')->all();
            if (! empty($userIds)) {
                $conn->table('audit_logs')->whereIn('user_id', $userIds)->delete();
                $conn->table('personal_access_tokens')->whereIn('tokenable_id', $userIds)->delete();
                $conn->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
                $conn->table('model_has_permissions')->whereIn('model_id', $userIds)->delete();
                $conn->table('users')->whereIn('id', $userIds)->delete();
            }

            $conn->table('organizations')->where('id', $orgId)->delete();
        }
    });

    echo json_encode(['cleaned_org_id' => $orgId]);
    exit(0);
}

fwrite(STDERR, "Usage: php p178_e2e_fixture.php [setup|teardown <orgId>]\n");
exit(1);
