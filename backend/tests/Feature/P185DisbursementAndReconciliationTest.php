<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\PayrollDisbursementStatus;
use App\Domain\Payroll\Enums\PayrollPaymentStatus;
use App\Domain\Payroll\Enums\PayrollRunStatus;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollGlDiscrepancyException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Models\HonorComponent;
use App\Domain\Payroll\Services\AttendancePeriodService;
use App\Domain\Payroll\Services\AttendanceRecordService;
use App\Domain\Payroll\Services\HonorSchemeService;
use App\Domain\Payroll\Services\PayrollDisbursementService;
use App\Domain\Payroll\Services\PayrollGlReconciliationService;
use App\Domain\Payroll\Services\PayrollRunService;
use App\Domain\Payroll\Services\StaffProfileService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\HonorComponentSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class P185DisbursementAndReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private FiscalPeriod $fp;

    private BankAccount $bankGiro308;

    private BankAccount $cashAccount;

    private User $maker;

    private User $checker;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        (new RbacSeeder)->run();
        $this->org = Organization::create([
            'code' => 'P185-ORG',
            'name' => 'Org Uji P18.5',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($this->org);
        (new HonorComponentSeeder)->seedForOrganization($this->org);

        $this->fp = FiscalPeriod::create([
            'organization_id' => $this->org->id,
            'code' => '2026-09',
            'name' => 'September 2026',
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        $acc1110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1110')->firstOrFail();
        $acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1120')->firstOrFail();

        $this->cashAccount = BankAccount::create([
            'organization_id' => $this->org->id,
            'account_id' => $acc1110->id,
            'bank_name' => 'Kas Tunai LP Maarif',
            'account_number' => 'KAS-1110',
            'account_name' => 'Kas Tunai LP Maarif',
            'type' => BankAccount::TYPE_CASH,
            'is_active' => true,
        ]);

        $this->bankGiro308 = BankAccount::create([
            'organization_id' => $this->org->id,
            'account_id' => $acc1120->id,
            'bank_name' => 'Bank BRI Giro 308',
            'account_number' => '308-0001',
            'account_name' => 'Giro BRI 308',
            'type' => BankAccount::TYPE_GIRO,
            'is_active' => true,
        ]);

        $this->maker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Maker P185',
            'email' => 'maker-p185@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $this->maker->assignRole(Role::STAFF_KEUANGAN);

        $this->checker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Checker P185',
            'email' => 'checker-p185@example.org',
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

    public function test_partial_and_full_disbursements_bank_link_and_2300_period_close_gate(): void
    {
        TenantContext::setTenant($this->org);

        $staff = app(StaffProfileService::class)->upsert($this->org->id, [
            'employee_code' => 'NIP-201',
            'full_name' => 'Zainal Abidin',
            'position_title' => 'Staff Keuangan',
            'employment_type' => 'tetap',
            'join_date' => '2026-01-01',
        ], $this->maker);

        $hpPokok = HonorComponent::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', 'HP-POKOK')
            ->firstOrFail();

        $schemeService = app(HonorSchemeService::class);
        $scheme = $schemeService->saveSchemeDraft($this->org->id, [
            'code' => 'SKM-P185',
            'name' => 'Skema Uji Pencairan',
            'effective_from' => '2026-09-01',
            'submit' => true,
            'items' => [['honor_component_id' => $hpPokok->id, 'amount' => '1000000.00']],
        ], $this->maker);
        $schemeService->approveScheme($scheme, $this->checker);

        $assign = $schemeService->createAssignmentDraft($this->org->id, [
            'staff_profile_id' => $staff->id,
            'honor_scheme_id' => $scheme->id,
            'effective_from' => '2026-09-01',
            'submit' => true,
        ], $this->maker);
        $schemeService->approveAssignment($assign, $this->checker);

        $attPeriodService = app(AttendancePeriodService::class);
        $attPeriod = $attPeriodService->openPeriod($this->org->id, [
            'period_year' => 2026,
            'period_month' => 9,
        ], $this->maker);

        app(AttendanceRecordService::class)->bulkUpsert($attPeriod, [
            ['staff_profile_id' => $staff->id, 'attendance_date' => '2026-09-02', 'status' => 'hadir'],
        ], $this->maker);
        $attPeriodService->submitPeriod($attPeriod, $this->maker);
        $attPeriod = $attPeriodService->approvePeriod($attPeriod, $this->checker);

        $runService = app(PayrollRunService::class);
        $run = $runService->createDraft($this->org->id, [
            'attendance_period_id' => $attPeriod->id,
            'accrual_date' => '2026-09-25',
            'submit' => true,
        ], $this->maker);
        $run = $runService->approveAndPost($run, $this->checker);
        $runItem = $run->items->firstOrFail();

        $disbService = app(PayrollDisbursementService::class);

        // 1. Over-disbursement attempt rejected
        try {
            $disbService->createDraft($this->org->id, [
                'payroll_run_id' => $run->id,
                'bank_account_id' => $this->cashAccount->id,
                'disbursement_date' => '2026-09-26',
                'items' => [['payroll_run_item_id' => $runItem->id, 'amount' => '1200000.00']],
            ], $this->maker);
            $this->fail('Over-disbursement MUST be rejected.');
        } catch (InvalidPayrollWorkflowException $e) {
            $this->assertStringContainsString('melebihi sisa hak', $e->getMessage());
        }

        // 2. Partial disbursement via Cash (400,000.00) with strict DEC-002 check
        $disb1 = $disbService->createDraft($this->org->id, [
            'payroll_run_id' => $run->id,
            'bank_account_id' => $this->cashAccount->id,
            'disbursement_date' => '2026-09-26',
            'items' => [['payroll_run_item_id' => $runItem->id, 'amount' => '400000.00']],
            'submit' => true,
        ], $this->maker, 'disb-1');

        try {
            $disbService->approveAndPost($disb1, $this->maker);
            $this->fail('Self-approval on disbursement MUST fail.');
        } catch (PayrollSelfApprovalException $e) {
            $this->assertStringContainsString('DEC-002', $e->getMessage());
        }

        $postedDisb1 = $disbService->approveAndPost($disb1, $this->checker);
        $this->assertSame(PayrollDisbursementStatus::POSTED, $postedDisb1->status);
        $this->assertSame(PayrollRunStatus::PARTIALLY_DISBURSED, $run->fresh()->status);
        $this->assertSame('400000.00', (string) $runItem->fresh()->disbursed_amount);
        $this->assertSame(PayrollPaymentStatus::PARTIAL, $runItem->fresh()->payment_status);

        $reconPartial = app(PayrollGlReconciliationService::class)->reconcile($this->org->id, '2026-09-30', $this->checker);
        $this->assertTrue($reconPartial['is_balanced']);
        $this->assertSame('600000.00', $reconPartial['subledger_outstanding_balance']);
        $this->assertSame('600000.00', $reconPartial['gl_2300_balance']);

        // 3. Remaining 600,000.00 via Bank BRI Giro 308 (auto-fill remaining items)
        $disb2 = $disbService->createDraft($this->org->id, [
            'payroll_run_id' => $run->id,
            'bank_account_id' => $this->bankGiro308->id,
            'disbursement_date' => '2026-09-28',
            'submit' => true,
        ], $this->maker, 'disb-2');
        $postedDisb2 = $disbService->approveAndPost($disb2, $this->checker);

        $this->assertSame(PayrollRunStatus::DISBURSED, $run->fresh()->status);
        $this->assertSame(PayrollPaymentStatus::PAID, $runItem->fresh()->payment_status);

        $src2 = JournalEntrySource::withoutGlobalScopes()
            ->where('journal_entry_id', $postedDisb2->journal_entry_id)
            ->firstOrFail();
        $this->assertSame(JournalEntrySource::TYPE_PAYROLL_DISBURSEMENT, $src2->source_type);

        // 4. Link BankTransaction OUT mutation to prevent double posting
        $import = BankImport::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bankGiro308->id,
            'filename' => 'bri_sept.csv',
            'file_hash' => hash('sha256', 'bri_sept_p185'),
            'file_path' => 'imports/bri_sept.csv',
            'format' => 'csv',
            'status' => 'done',
            'imported_by' => $this->maker->id,
        ]);
        $btx = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bankGiro308->id,
            'bank_import_id' => $import->id,
            'row_sequence' => 1,
            'transaction_date' => '2026-09-28',
            'description' => 'TRF HONOR ZAINAL',
            'amount' => '600000.00',
            'direction' => 'OUT',
            'fingerprint' => hash('sha256', 'row_p185_1'),
        ]);
        $bt = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'transaction_number' => 'BT-P185-001',
            'bank_transaction_id' => $btx->id,
            'fiscal_period_id' => $this->fp->id,
            'transaction_date' => '2026-09-28',
            'transaction_type' => 'OPERATING_EXPENSE',
            'direction' => 'OUT',
            'amount' => '600000.00',
            'classification_status' => ClassificationStatus::SUGGESTED,
            'description' => 'TRF HONOR ZAINAL',
            'status' => 'draft',
        ]);

        $linkedDisb2 = $disbService->linkBankTransaction($postedDisb2, $bt, $this->maker);
        $this->assertSame($bt->id, $linkedDisb2->matched_business_transaction_id);
        $this->assertSame('posted', $bt->fresh()->status);
        $this->assertSame($postedDisb2->journal_entry_id, $bt->fresh()->posted_journal_entry_id);

        // 5. Direct manual journal hitting 2300 MUST be blocked by API controller
        $acc2300 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2300')->firstOrFail();
        $acc1110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1110')->firstOrFail();

        $this->actingAs($this->maker, 'sanctum');
        $resManual2300 = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => '2026-09-29',
            'entry_type' => 'adjustment',
            'description' => 'Coba jurnal manual 2300',
            'lines' => [
                ['account_id' => $acc1110->id, 'debit' => '100000.00', 'credit' => '0.00'],
                ['account_id' => $acc2300->id, 'debit' => '0.00', 'credit' => '100000.00'],
            ],
        ]);
        $resManual2300->assertStatus(422)
            ->assertJsonPath('error', 'INVALID_PAYROLL_WORKFLOW');

        // 6. Unattributed GL posting to 2300 blocks FiscalPeriodService::closePeriod()
        $badJe = app(JournalPostingService::class)->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => '2026-09-29',
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Backdoor 2300 bypass',
            'lines' => [
                ['account_id' => $acc1110->id, 'debit' => '50000.00', 'credit' => '0.00'],
                ['account_id' => $acc2300->id, 'debit' => '0.00', 'credit' => '50000.00'],
            ],
        ], $this->maker);
        app(JournalPostingService::class)->post($badJe, $this->checker);

        $this->expectException(PayrollGlDiscrepancyException::class);
        app(FiscalPeriodService::class)->closePeriod($this->fp, $this->checker);
    }
}
