<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Exceptions\AcademicYearClosedException;
use App\Domain\Receivable\Exceptions\DuplicateSchoolIdentityException;
use App\Domain\Receivable\Models\AcademicYear;
use App\Domain\Receivable\Services\AcademicYearService;
use App\Domain\Receivable\Services\SchoolProfileService;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

class PostgreSqlP221MasterAndAcademicYearConcurrencyTest extends TestCase
{
    /** @var array<int> */
    private array $tempOrgIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->useIsolatedPostgresTestDb();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if (! empty($this->tempOrgIds)) {
            $conn = DB::connection('pgsql');
            $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
            if ($currentDb === 'maarif_keuangan_test') {
                PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn): void {
                    foreach ($this->tempOrgIds as $orgId) {
                        foreach ([
                            'school_student_enrollments',
                            'academic_years',
                            'school_profiles',
                            'counterparty_aliases',
                            'counterparties',
                        ] as $table) {
                            if (Schema::connection('pgsql')->hasTable($table)) {
                                $conn->table($table)->where('organization_id', $orgId)->delete();
                            }
                        }
                        $conn->table('audit_logs')->where('organization_id', $orgId)->delete();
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
            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    private function useIsolatedPostgresTestDb(): void
    {
        $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $expectedDb);
        DB::purge('pgsql');
        DB::reconnect('pgsql');

        $currentDb = (string) (DB::connection('pgsql')->selectOne('SELECT current_database() AS db')->db ?? '');
        $this->assertSame('maarif_keuangan_test', $currentDb, 'PG tests must run strictly on maarif_keuangan_test!');
    }

    private function createPgOrgAndMaker(): array
    {
        $this->seed(RbacSeeder::class);

        $org = Organization::create([
            'code' => 'PG221-'.uniqid(),
            'name' => 'PG Test Org P22.1',
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgIds[] = (int) $org->id;

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Maker P221',
            'email' => 'pg-maker-'.uniqid().'@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::STAFF_KEUANGAN);

        return compact('org', 'maker');
    }

    public function test_pg_single_active_academic_year_and_close_constraints_and_long_phone_width(): void
    {
        ['org' => $org, 'maker' => $maker] = $this->createPgOrgAndMaker();
        TenantContext::setTenantId($org->id);

        $ayService = app(AcademicYearService::class);
        $profileService = app(SchoolProfileService::class);

        // 1. Wide 50-char phone numbers persist in PG 16.11 without SQLSTATE 22001 truncation
        $profile = $profileService->upsertProfile($org->id, [
            'name' => 'MI Ma\'arif PG Wide Phone Test',
            'code' => 'PG-WIDE-01',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
            'phone' => '0282-5559999 / 081234567890 (TU Sekolah Cil)', // 44 chars
            'headmaster_phone' => '081234567890 / 085612345678 (Kepala Sekolah)', // 44 chars
            'briva_number' => '711779990001234',
        ], $maker);
        $this->assertSame(44, strlen((string) $profile->counterparty->phone));
        $this->assertSame(44, strlen((string) $profile->headmaster_phone));

        // 2. Duplicate code & duplicate BRIVA throw clean domain exception (not raw 23505)
        try {
            $profileService->upsertProfile($org->id, [
                'name' => 'MI Lain PG',
                'code' => 'PG-WIDE-01',
                'school_level' => 'MI',
                'affiliation_status' => 'murni',
            ], $maker);
            $this->fail('Expected DuplicateSchoolIdentityException on duplicate code');
        } catch (DuplicateSchoolIdentityException) {
            $this->assertTrue(true);
        }

        // 3. Single active AcademicYear enforced by both service & uk_academic_years_org_single_active
        $ay1 = $ayService->create($org->id, [
            'code' => '2025/2026',
            'name' => 'TP 2025/2026',
            'start_date' => '2025-07-01',
            'end_date' => '2026-06-30',
            'is_active' => true,
        ], $maker);
        $ay2 = $ayService->create($org->id, [
            'code' => '2026/2027',
            'name' => 'TP 2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'is_active' => true,
        ], $maker);

        $activeCount = AcademicYear::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('is_active', true)
            ->count();
        $this->assertSame(1, $activeCount);

        // PG partial unique index blocks raw second active row at DB level
        try {
            DB::connection('pgsql')->table('academic_years')->where('id', $ay1->id)->update(['is_active' => true]);
            $this->fail('Expected QueryException from uk_academic_years_org_single_active');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // PG check constraint blocks active + closed simultaneously at DB level
        try {
            DB::connection('pgsql')->table('academic_years')->where('id', $ay2->id)->update([
                'is_active' => true,
                'is_closed' => true,
                'closed_at' => now(),
            ]);
            $this->fail('Expected QueryException from chk_academic_years_not_active_when_closed');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // Closing ay1 via service sets is_closed=true, is_active=false and blocks subsequent activate
        $closed = $ayService->close($org->id, $ay1->id, 'Penutupan resmi TP 2025/2026 pada PG test.', $maker);
        $this->assertTrue($closed->is_closed);
        $this->assertFalse($closed->is_active);

        $this->expectException(AcademicYearClosedException::class);
        $ayService->activate($org->id, $ay1->id, $maker);
    }
}
