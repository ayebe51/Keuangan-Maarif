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
use App\Domain\Payroll\Enums\AttendancePeriodStatus;
use App\Domain\Payroll\Enums\PayrollRunStatus;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Models\HonorComponent;
use App\Domain\Payroll\Services\AttendancePeriodService;
use App\Domain\Payroll\Services\AttendanceRecordService;
use App\Domain\Payroll\Services\HonorSchemeService;
use App\Domain\Payroll\Services\PayrollRunService;
use App\Domain\Payroll\Services\PayrollSlipPdfService;
use App\Domain\Payroll\Services\StaffProfileService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class P184PayrollCalculationAndPostingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $maker;

    private User $checker;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        (new RbacSeeder)->run();
        $this->org = Organization::create([
            'code' => 'P184-ORG',
            'name' => 'Org Uji P18.4',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($this->org);
        (new HonorComponentSeeder)->seedForOrganization($this->org);

        FiscalPeriod::create([
            'organization_id' => $this->org->id,
            'code' => '2026-08',
            'name' => 'Agustus 2026',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        $this->maker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Maker P184',
            'email' => 'maker-p184@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->maker->assignRole(Role::STAFF_KEUANGAN);

        $this->checker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Checker P184',
            'email' => 'checker-p184@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->checker->assignRole(Role::SEKRETARIS);

        $this->superAdmin = User::create([
            'organization_id' => $this->org->id,
            'name' => 'SuperAdmin P184',
            'email' => 'sa-p184@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->superAdmin->assignRole(Role::SUPER_ADMIN);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_payroll_run_calculates_bcmath_posts_balanced_gl_locks_attendance_and_renders_pdf_slip(): void
    {
        TenantContext::setTenant($this->org);

        $staff = app(StaffProfileService::class)->upsert($this->org->id, [
            'employee_code' => 'NIP-100',
            'full_name' => 'H. Abdul Karim',
            'position_title' => 'Sekretaris Eksekutif',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
        ], $this->maker);

        $comps = HonorComponent::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->get()
            ->keyBy('code');

        $schemeService = app(HonorSchemeService::class);
        $scheme = $schemeService->saveSchemeDraft($this->org->id, [
            'code' => 'SKM-EXEC',
            'name' => 'Skema Staff Inti',
            'effective_from' => '2026-08-01',
            'submit' => true,
            'items' => [
                ['honor_component_id' => $comps['HP-POKOK']->id, 'amount' => '1500000.00'],
                ['honor_component_id' => $comps['TJ-HADIR']->id, 'amount' => '30000.00'],
                ['honor_component_id' => $comps['LB-LEMBUR']->id, 'amount' => '20000.00'],
                ['honor_component_id' => $comps['POT-TERLAMBAT']->id, 'amount' => '15000.00'],
                ['honor_component_id' => $comps['POT-ALPA']->id, 'amount' => '50000.00'],
            ],
        ], $this->maker);
        $schemeService->approveScheme($scheme, $this->checker);

        $assignment = $schemeService->createAssignmentDraft($this->org->id, [
            'staff_profile_id' => $staff->id,
            'honor_scheme_id' => $scheme->id,
            'effective_from' => '2026-08-01',
            'submit' => true,
        ], $this->maker);
        $schemeService->approveAssignment($assignment, $this->checker);

        $attPeriodService = app(AttendancePeriodService::class);
        $attPeriod = $attPeriodService->openPeriod($this->org->id, [
            'period_year' => 2026,
            'period_month' => 8,
        ], $this->maker);

        app(AttendanceRecordService::class)->bulkUpsert($attPeriod, [
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-08-03', 'status' => 'hadir', 'overtime_hours' => '3.00'],
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-08-04', 'status' => 'terlambat', 'late_minutes' => 10],
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-08-05', 'status' => 'alpa'],
        ], $this->maker);

        $attPeriodService->submitPeriod($attPeriod, $this->maker);
        $attPeriod = $attPeriodService->approvePeriod($attPeriod, $this->checker);

        $runService = app(PayrollRunService::class);

        // Earnings: Pokok 1,500,000 + Hadir (2 eff days * 30,000 = 60,000) + Lembur (3 * 20,000 = 60,000) = 1,620,000.00
        // Penalty: 1 terlambat * 15,000 + 1 alpa * 50,000 = 65,000.00
        // Recognized Expense (5110): 1,620,000 - 65,000 = 1,555,000.00
        // Tax Withholding (POT-PAJAK -> 2310): 55,000.00
        // Net Payable (2300): 1,500,000.00
        $run = $runService->createDraft($this->org->id, [
            'attendance_period_id' => $attPeriod->id,
            'accrual_date' => '2026-08-31',
            'manual_adjustments' => [
                $staff->id => [$comps['POT-PAJAK']->id => '55000.00'],
            ],
            'submit' => true,
        ], $this->maker, 'idem-aug-2026');

        // Idempotent replay returns exact same run
        $replayed = $runService->createDraft($this->org->id, [
            'attendance_period_id' => $attPeriod->id,
        ], $this->maker, 'idem-aug-2026');
        $this->assertSame($run->id, $replayed->id);

        // Second run for same attendance period without idempotency key is rejected
        try {
            $runService->createDraft($this->org->id, [
                'attendance_period_id' => $attPeriod->id,
            ], $this->maker, 'different-key');
            $this->fail('Duplicate active payroll run for same attendance period MUST be rejected.');
        } catch (InvalidPayrollWorkflowException $e) {
            $this->assertStringContainsString('sudah memiliki batch honor aktif', $e->getMessage());
        }

        $this->assertSame('1620000.00', (string) $run->total_gross_amount);
        $this->assertSame('65000.00', (string) $run->total_penalty_amount);
        $this->assertSame('1555000.00', (string) $run->total_recognized_expense);
        $this->assertSame('55000.00', (string) $run->total_withholding_amount);
        $this->assertSame('1500000.00', (string) $run->total_net_payable);

        // Self-approval blocked (even when maker is SUPER_ADMIN if created_by matches, test checker != maker)
        try {
            $runService->approveAndPost($run, $this->maker);
            $this->fail('Maker MUST NOT approve own payroll run.');
        } catch (PayrollSelfApprovalException $e) {
            $this->assertStringContainsString('DEC-002', $e->getMessage());
        }

        $postedRun = $runService->approveAndPost($run, $this->checker);
        $this->assertSame(PayrollRunStatus::APPROVED, $postedRun->status);
        $this->assertNotNull($postedRun->journal_entry_id);
        $this->assertSame(AttendancePeriodStatus::LOCKED, $attPeriod->fresh()->status);

        $je = JournalEntry::withoutGlobalScopes()->with('lines.account')->findOrFail($postedRun->journal_entry_id);
        $this->assertSame(JournalEntry::STATUS_POSTED, $je->status);

        $source = JournalEntrySource::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('journal_entry_id', $je->id)
            ->first();
        $this->assertNotNull($source);
        $this->assertSame(JournalEntrySource::TYPE_PAYROLL_RUN, $source->source_type);
        $this->assertSame($postedRun->id, $source->source_id);

        $acc5110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '5110')->firstOrFail();
        $acc2300 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2300')->firstOrFail();
        $acc2310 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2310')->firstOrFail();

        $this->assertSame('1555000.00', (string) $je->lines->firstWhere('account_id', $acc5110->id)?->debit);
        $this->assertSame('1500000.00', (string) $je->lines->firstWhere('account_id', $acc2300->id)?->credit);
        $this->assertSame('55000.00', (string) $je->lines->firstWhere('account_id', $acc2310->id)?->credit);

        // PDF Slip rendering works
        $pdfService = app(PayrollSlipPdfService::class);
        $item = $postedRun->items->firstOrFail();
        $singlePdf = $pdfService->renderSingleSlipPdf($item);
        $this->assertSame(200, $singlePdf->getStatusCode());
        $this->assertStringStartsWith('%PDF-', (string) $singlePdf->getContent());

        $batchPdf = $pdfService->renderBatchSlipsPdf($postedRun);
        $this->assertSame(200, $batchPdf->getStatusCode());
        $this->assertStringStartsWith('%PDF-', (string) $batchPdf->getContent());
    }
}
