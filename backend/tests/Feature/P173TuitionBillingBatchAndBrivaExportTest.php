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
use App\Domain\Receivable\Enums\EnrollmentStatus;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\TuitionBillingBatchStatus;
use App\Domain\Receivable\Exceptions\DuplicateTuitionBillingException;
use App\Domain\Receivable\Exceptions\ImmutableEnrollmentException;
use App\Domain\Receivable\Exceptions\TuitionBatchSelfApprovalException;
use App\Domain\Receivable\Models\BrivaExportBatch;
use App\Domain\Receivable\Services\AcademicYearService;
use App\Domain\Receivable\Services\BrivaExportService;
use App\Domain\Receivable\Services\SchoolProfileService;
use App\Domain\Receivable\Services\StudentEnrollmentService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Domain\Receivable\Services\TuitionBillingBatchService;
use App\Models\User;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class P173TuitionBillingBatchAndBrivaExportTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    private function bootstrapFixtures(): array
    {
        $this->seed(RbacSeeder::class);

        $org = Organization::create([
            'code' => 'P173-ORG',
            'name' => 'Org Uji P17.3',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($org);
        (new BillingTypeSeeder)->seedBillingTypesForOrganization($org);

        FiscalPeriod::firstOrCreate(
            ['organization_id' => $org->id, 'code' => '2026-07'],
            [
                'name' => 'Juli 2026',
                'period_type' => 'monthly',
                'start_date' => '2026-07-01',
                'end_date' => '2026-07-31',
                'status' => FiscalPeriod::STATUS_OPEN,
                'is_current' => true,
            ]
        );

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'Staff Maker P173',
            'email' => 'maker.p173@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::STAFF_KEUANGAN);

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'Sekretaris Checker P173',
            'email' => 'checker.p173@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::SEKRETARIS);

        $ay = app(AcademicYearService::class)->create($org->id, [
            'code' => '2026/2027',
            'name' => 'TP 2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
        ], $maker);

        $profileSvc = app(SchoolProfileService::class);
        $enrollSvc = app(StudentEnrollmentService::class);

        // 1. MI Murni: 100 students * 500 = 50,000.00
        $miMurni = $profileSvc->upsertProfile($org->id, [
            'name' => 'MI Ma\'arif 01 Sikanco',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
            'district_name' => 'Nusawungu',
            'briva_customer_id' => '100404',
            'briva_number' => '168100469100404',
        ], $maker);
        $e1 = $enrollSvc->saveDraft($org->id, [
            'counterparty_id' => $miMurni->counterparty_id,
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'grade_counts' => ['1' => 20, '2' => 15, '3' => 15, '4' => 20, '5' => 15, '6' => 15],
        ], $maker);
        $enrollSvc->submitForApproval($e1, $maker);
        $enrollSvc->approve($e1->fresh(), $checker);

        // 2. MI Afiliasi: 80 students * 250 = 20,000.00
        $miAfiliasi = $profileSvc->upsertProfile($org->id, [
            'name' => 'MI Darwata Sikampuh',
            'school_level' => 'MI',
            'affiliation_status' => 'afiliasi',
            'district_name' => 'Kroya',
            'briva_customer_id' => '100420',
            'briva_number' => '168100469100420',
        ], $maker);
        $e2 = $enrollSvc->saveDraft($org->id, [
            'counterparty_id' => $miAfiliasi->counterparty_id,
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'grade_counts' => ['1' => 10, '2' => 10, '3' => 15, '4' => 15, '5' => 15, '6' => 15],
        ], $maker);
        $enrollSvc->submitForApproval($e2, $maker);
        $enrollSvc->approve($e2->fresh(), $checker);

        // 3. SMP Murni: 50 students * 700 = 35,000.00
        $smpMurni = $profileSvc->upsertProfile($org->id, [
            'name' => 'SMP Ma\'arif NU Cimanggu',
            'school_level' => 'SMP',
            'affiliation_status' => 'murni',
            'district_name' => 'Cimanggu',
            'briva_customer_id' => '98542',
            'briva_number' => '168100469100120',
        ], $maker);
        $e3 = $enrollSvc->saveDraft($org->id, [
            'counterparty_id' => $smpMurni->counterparty_id,
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'grade_counts' => ['VII' => 20, 'VIII' => 15, 'IX' => 15],
        ], $maker);
        $enrollSvc->submitForApproval($e3, $maker);
        $enrollSvc->approve($e3->fresh(), $checker);

        // 4. Zero-student school: must be skipped cleanly without crashing issue()
        $zeroSchool = $profileSvc->upsertProfile($org->id, [
            'name' => 'MI Ma\'arif NU Tritih Kulon',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
            'district_name' => 'Cilacap Utara',
            'briva_customer_id' => '100999',
            'briva_number' => '168100469100999',
        ], $maker);
        $eZero = $enrollSvc->saveDraft($org->id, [
            'counterparty_id' => $zeroSchool->counterparty_id,
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'grade_counts' => ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5' => 0, '6' => 0],
        ], $maker);
        $enrollSvc->submitForApproval($eZero, $maker);
        $enrollSvc->approve($eZero->fresh(), $checker);

        return compact('org', 'maker', 'checker', 'ay', 'miMurni', 'miAfiliasi', 'smpMurni', 'zeroSchool', 'e1');
    }

    public function test_v_p17_05_and_v_p17_06_batch_preview_sod_gl_posting_tieout_and_anti_double_billing(): void
    {
        ['org' => $org, 'maker' => $maker, 'checker' => $checker, 'ay' => $ay, 'e1' => $e1] = $this->bootstrapFixtures();

        $batchService = app(TuitionBillingBatchService::class);
        $reconService = app(SubledgerGlReconciliationService::class);

        $preview = $batchService->preview($org->id, [
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'billing_period' => '2026-07',
            'school_level_filter' => 'ALL',
            'issue_date' => '2026-07-05',
        ]);

        // 3 billable schools (50,000 + 20,000 + 35,000 = 105,000.00), 1 zero-student skipped
        $this->assertSame(3, $preview['total_schools']);
        $this->assertSame(1, $preview['skipped_zero_students']);
        $this->assertSame(230, $preview['total_students']);
        $this->assertSame('105000.00', $preview['total_amount']);

        $batch = $batchService->createDraft($org->id, [
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'billing_period' => '2026-07',
            'school_level_filter' => 'ALL',
            'issue_date' => '2026-07-05',
            'due_date' => '2026-07-25',
        ], $maker);

        $this->assertSame(TuitionBillingBatchStatus::DRAFT, $batch->status);
        $this->assertCount(4, $batch->items);

        $batch = $batchService->submitForApproval($batch, $maker);
        $this->assertSame(TuitionBillingBatchStatus::PENDING_APPROVAL, $batch->status);

        // Self-approval blocked (DEC-002)
        try {
            $batchService->approveAndIssue($batch, $maker);
            $this->fail('Expected TuitionBatchSelfApprovalException');
        } catch (TuitionBatchSelfApprovalException) {
            $this->assertTrue(true);
        }

        // Checker approves & issues -> posts Dr 1210 / Cr 4100 via Single Accounting Core
        $issuedBatch = $batchService->approveAndIssue($batch, $checker);
        $this->assertSame(TuitionBillingBatchStatus::ISSUED, $issuedBatch->status);

        $issuedItems = $issuedBatch->items->where('status', 'issued');
        $skippedItems = $issuedBatch->items->where('status', 'skipped');
        $this->assertCount(3, $issuedItems);
        $this->assertCount(1, $skippedItems);
        $this->assertSame('ZERO_STUDENTS', $skippedItems->first()->skip_reason);

        // Verify each issued receivable & GL journal source
        $acc1210 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1210')->firstOrFail();
        $acc4100 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '4100')->firstOrFail();

        foreach ($issuedItems as $item) {
            $rec = $item->receivable;
            $this->assertNotNull($rec);
            $this->assertSame(InvoiceStatus::ISSUED, $rec->status);
            $this->assertSame($maker->id, (int) $rec->created_by);
            $this->assertSame($checker->id, (int) $rec->approved_by);
            $this->assertNotNull($rec->posted_journal_entry_id);

            $je = JournalEntry::withoutGlobalScopes()->with('lines')->findOrFail($rec->posted_journal_entry_id);
            $this->assertSame(JournalEntry::STATUS_POSTED, $je->status);
            $debitLine = $je->lines->where('account_id', $acc1210->id)->first();
            $creditLine = $je->lines->where('account_id', $acc4100->id)->first();
            $this->assertNotNull($debitLine);
            $this->assertNotNull($creditLine);
            $this->assertSame((string) $item->computed_amount, (string) $debitLine->debit);
            $this->assertSame((string) $item->computed_amount, (string) $creditLine->credit);

            $src = JournalEntrySource::withoutGlobalScopes()
                ->where('organization_id', $org->id)
                ->where('source_type', 'receivable')
                ->where('source_id', $rec->id)
                ->first();
            $this->assertNotNull($src);
        }

        // Verify referenced enrollment is now LOCKED
        $this->assertSame(EnrollmentStatus::LOCKED, $e1->fresh()->status);

        try {
            app(StudentEnrollmentService::class)->saveDraft($org->id, [
                'counterparty_id' => $e1->counterparty_id,
                'academic_year_id' => $ay->id,
                'semester' => 1,
                'grade_counts' => ['1' => 1, '2' => 1, '3' => 1, '4' => 1, '5' => 1, '6' => 1],
            ], $maker);
            $this->fail('Expected ImmutableEnrollmentException after batch issuance');
        } catch (ImmutableEnrollmentException) {
            $this->assertTrue(true);
        }

        // Verify Subledger-to-GL 1210 reconciliation is 100% balanced (105,000.00 = 105,000.00)
        $recon = $reconService->reconcile($org->id, '2026-07-31', $checker);
        $this->assertTrue($recon['receivable_reconciliation']['is_balanced']);
        $this->assertSame('105000.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertSame('105000.00', $recon['receivable_reconciliation']['subledger_outstanding_total']);
        $this->assertSame('0.00', $recon['receivable_reconciliation']['discrepancy']);

        // Anti-double-billing guard: second batch for same billing_period 2026-07 is rejected
        $this->expectException(DuplicateTuitionBillingException::class);
        $batchService->createDraft($org->id, [
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'billing_period' => '2026-07',
            'school_level_filter' => 'ALL',
            'issue_date' => '2026-07-10',
            'due_date' => '2026-07-25',
            'skip_already_billed' => false,
        ], $maker);
    }

    public function test_v_p17_07_briva_export_produces_valid_biff8_xls_and_xlsx_with_zero_empty_amounts(): void
    {
        ['org' => $org, 'maker' => $maker, 'checker' => $checker, 'ay' => $ay] = $this->bootstrapFixtures();

        $batchService = app(TuitionBillingBatchService::class);
        $exportService = app(BrivaExportService::class);

        $batch = $batchService->createDraft($org->id, [
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'billing_period' => '2026-07',
            'school_level_filter' => 'ALL',
            'issue_date' => '2026-07-05',
            'due_date' => '2026-07-25',
        ], $maker);
        $issuedBatch = $batchService->approveAndIssue($batch, $checker);

        $xlsRes = $exportService->exportInvoiceUpload($issuedBatch, $maker, [
            'format' => 'xls',
            'billtype_id' => '113191',
        ]);

        // BIFF8 magic bytes check
        $this->assertSame("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", substr($xlsRes['content'], 0, 8));
        $this->assertSame(3, $xlsRes['export_batch']->row_count);
        $this->assertSame('105000.00', (string) $xlsRes['export_batch']->total_amount);

        $tmpXls = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p173_'.uniqid().'.xls';
        $this->tempFiles[] = $tmpXls;
        file_put_contents($tmpXls, $xlsRes['content']);

        $loaded = IOFactory::createReader('Xls')->load($tmpXls);
        $this->assertSame(['INVOICE', 'Worksheet 1'], $loaded->getSheetNames());
        $sh = $loaded->getSheetByName('INVOICE');
        $this->assertSame('CUSTOMER ID', $sh->getCell('B1')->getValue());
        $this->assertSame('Iuran Siswa Bulan Juli 2026', $sh->getCell('G2')->getValue());
        $this->assertSame(50000, (int) $sh->getCell('H2')->getValue());
        $this->assertSame('20260725', (string) $sh->getCell('J2')->getValue());
        $this->assertStringStartsWith('INV/LPM/', (string) $sh->getCell('K2')->getValue());
        $loaded->disconnectWorksheets();

        // Also test XLSX & Customer Export
        $xlsxRes = $exportService->exportInvoiceUpload($issuedBatch, $maker, ['format' => 'xlsx']);
        $this->assertSame("PK\x03\x04", substr($xlsxRes['content'], 0, 4));

        $custRes = $exportService->exportCustomerUpload($org->id, $maker, ['format' => 'xlsx']);
        $this->assertSame(4, $custRes['export_batch']->row_count);
        $this->assertSame(3, BrivaExportBatch::withoutGlobalScopes()->where('organization_id', $org->id)->count());
    }
}
