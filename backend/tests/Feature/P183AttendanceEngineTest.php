<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendancePeriodStatus;
use App\Domain\Payroll\Exceptions\ImmutablePayrollStateException;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Services\AttendanceImportService;
use App\Domain\Payroll\Services\AttendancePeriodService;
use App\Domain\Payroll\Services\AttendanceRecordService;
use App\Domain\Payroll\Services\StaffProfileService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class P183AttendanceEngineTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $maker;

    private User $checker;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        (new RbacSeeder)->run();
        $this->org = Organization::create([
            'code' => 'P183-ORG',
            'name' => 'Org Uji P18.3',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($this->org);
        (new HonorComponentSeeder)->seedForOrganization($this->org);

        $this->maker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Maker P183',
            'email' => 'maker-p183@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->maker->assignRole(Role::STAFF_KEUANGAN);

        $this->checker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Checker P183',
            'email' => 'checker-p183@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->checker->assignRole(Role::SEKRETARIS);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_attendance_period_records_recap_maker_checker_and_immutability(): void
    {
        TenantContext::setTenant($this->org);

        $staff = app(StaffProfileService::class)->upsert($this->org->id, [
            'employee_code' => 'STF-001',
            'full_name' => 'Nur Hidayah',
            'position_title' => 'Staff Administrasi',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
        ], $this->maker);

        $periodService = app(AttendancePeriodService::class);
        $recordService = app(AttendanceRecordService::class);

        // Flexible cut-off period per OD-P18-03
        $period = $periodService->openPeriod($this->org->id, [
            'period_year' => 2026,
            'period_month' => 8,
            'start_date' => '2026-07-26',
            'end_date' => '2026-08-25',
            'standard_working_days' => 22,
        ], $this->maker);

        $recordService->bulkUpsert($period, [
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-07-26', 'status' => 'hadir', 'overtime_hours' => '2.50'],
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-07-27', 'status' => 'terlambat', 'late_minutes' => 15],
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-07-28', 'status' => 'tugas_luar'],
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-07-29', 'status' => 'sakit'],
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-07-30', 'status' => 'alpa'],
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-07-31', 'status' => 'hadir', 'is_half_day' => true],
        ], $this->maker);

        $summary = $recordService->computeStaffSummary($this->org->id, $period->id, $staff->id);
        $this->assertSame(2, $summary['days_hadir']);
        $this->assertSame(1, $summary['days_terlambat']);
        $this->assertSame(15, $summary['total_late_minutes']);
        $this->assertSame(1, $summary['days_tugas_luar']);
        $this->assertSame(1, $summary['days_sakit']);
        $this->assertSame(1, $summary['days_alpa']);
        $this->assertSame('2.50', $summary['total_overtime_hours']);
        // hadir(1 + 0.5) + terlambat(1) + tugas_luar(1) = 3.50 (OD-P18-02)
        $this->assertSame('3.50', $summary['effective_attendance_days']);

        $periodService->submitPeriod($period, $this->maker);

        // Self-approval blocked
        try {
            $periodService->approvePeriod($period->fresh(), $this->maker);
            $this->fail('Maker MUST NOT approve own attendance period.');
        } catch (PayrollSelfApprovalException $e) {
            $this->assertStringContainsString('DEC-002', $e->getMessage());
        }

        $approved = $periodService->approvePeriod($period->fresh(), $this->checker);
        $this->assertSame(AttendancePeriodStatus::APPROVED, $approved->status);

        // Mutating records after approval rejected cleanly
        $this->expectException(ImmutablePayrollStateException::class);
        $recordService->bulkUpsert($approved, [
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-08-01', 'status' => 'hadir'],
        ], $this->maker);
    }

    public function test_attendance_csv_import_works_and_blocks_formula_injection(): void
    {
        TenantContext::setTenant($this->org);

        app(StaffProfileService::class)->upsert($this->org->id, [
            'employee_code' => 'STF-010',
            'full_name' => 'Imam Mahdi',
            'position_title' => 'Teknisi',
            'employment_type' => 'kontrak',
            'join_date' => '2026-01-01',
        ], $this->maker);

        $period = app(AttendancePeriodService::class)->openPeriod($this->org->id, [
            'period_year' => 2026,
            'period_month' => 9,
        ], $this->maker);

        $csvValid = tempnam(sys_get_temp_dir(), 'att_ok_').'.csv';
        file_put_contents($csvValid, "employee_code,attendance_date,status,late_minutes,overtime_hours,notes\nSTF-010,2026-09-01,hadir,0,1.50,Shift pagi\n");

        $importService = app(AttendanceImportService::class);
        $res = $importService->importFromFile($period, $csvValid, 'absen_sept.csv', $this->maker);
        @unlink($csvValid);

        $this->assertSame(1, $res['saved_count']);
        $this->assertSame('Csv', $res['detected_format']);

        $csvEvil = tempnam(sys_get_temp_dir(), 'att_evil_').'.csv';
        file_put_contents($csvEvil, "employee_code,attendance_date,status,late_minutes,overtime_hours,notes\nSTF-010,2026-09-02,hadir,0,0,=CMD|'/C calc'!A0\n");

        try {
            $importService->importFromFile($period, $csvEvil, 'absen_evil.csv', $this->maker);
            $this->fail('CSV formula injection MUST be rejected.');
        } catch (InvalidPayrollWorkflowException $e) {
            $this->assertStringContainsString('formula injection', strtolower($e->getMessage()));
        } finally {
            @unlink($csvEvil);
        }
    }
}
