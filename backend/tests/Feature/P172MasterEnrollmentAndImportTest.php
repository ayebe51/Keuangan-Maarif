<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\TariffVersionDTO;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\EnrollmentStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TuitionImportStatus;
use App\Domain\Receivable\Enums\TuitionImportType;
use App\Domain\Receivable\Exceptions\EnrollmentSelfApprovalException;
use App\Domain\Receivable\Exceptions\ImmutableEnrollmentException;
use App\Domain\Receivable\Exceptions\InvalidTuitionImportException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Services\AcademicYearService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\SchoolProfileService;
use App\Domain\Receivable\Services\StudentEnrollmentService;
use App\Domain\Receivable\Services\TariffService;
use App\Domain\Receivable\Services\TuitionImportService;
use App\Models\User;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use ZipArchive;

class P172MasterEnrollmentAndImportTest extends TestCase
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
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    private function createOrgAndUsers(): array
    {
        $this->seed(RbacSeeder::class);

        $org = Organization::create([
            'code' => 'P172-ORG',
            'name' => 'Org Uji P17.2',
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
            'name' => 'Staff Maker',
            'email' => 'maker.p172@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::STAFF_KEUANGAN);

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'Sekretaris Checker',
            'email' => 'checker.p172@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::SEKRETARIS);

        $superAdmin = User::create([
            'organization_id' => $org->id,
            'name' => 'Super Admin P172',
            'email' => 'sa.p172@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $superAdmin->assignRole(Role::SUPER_ADMIN);

        return compact('org', 'maker', 'checker', 'superAdmin');
    }

    public function test_v_p17_02_tariff_affiliation_isolation_and_invoice_school_level_fix(): void
    {
        ['org' => $org, 'maker' => $maker, 'checker' => $checker] = $this->createOrgAndUsers();
        $tariffService = app(TariffService::class);
        $profileService = app(SchoolProfileService::class);
        $invoiceService = app(InvoiceService::class);

        $btRoutine = BillingType::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('code', 'IURAN_RUTIN')
            ->firstOrFail();

        // Create & activate BOTH murni and afiliasi for MI on same period without overlap exception
        $tMurni = $tariffService->createDraft(new TariffVersionDTO(
            organizationId: $org->id,
            billingTypeId: $btRoutine->id,
            schoolLevel: SchoolLevel::MI,
            amount: '500.00',
            effectiveFrom: '2026-07-01',
            affiliationStatus: AffiliationStatus::MURNI
        ), $maker);
        $tariffService->approve($tMurni, $checker);
        $tariffService->activate($tMurni->fresh(), $checker);

        $tAfiliasi = $tariffService->createDraft(new TariffVersionDTO(
            organizationId: $org->id,
            billingTypeId: $btRoutine->id,
            schoolLevel: SchoolLevel::MI,
            amount: '250.00',
            effectiveFrom: '2026-07-01',
            affiliationStatus: AffiliationStatus::AFILIASI
        ), $maker);
        $tariffService->approve($tAfiliasi, $checker);
        $tariffService->activate($tAfiliasi->fresh(), $checker);

        $btSiswa = BillingType::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('code', 'IURAN_SISWA')
            ->firstOrFail();

        // Test SMP MAARIF NU CIMANGGU without profile (word-boundary fallback fix: must be SMP, NOT MA!)
        $smpNoProfile = Counterparty::create([
            'organization_id' => $org->id,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => 'SMP-CMG-01',
            'name' => 'SMP MAARIF NU CIMANGGU',
            'is_active' => true,
        ]);

        $smpInvoice = $invoiceService->createDraft(CreateInvoiceDTO::fromArray([
            'counterparty_id' => $smpNoProfile->id,
            'issue_date' => '2026-07-10',
            'due_date' => '2026-07-25',
            'items' => [
                [
                    'billing_type_id' => $btRoutine->id,
                    'item_name' => 'Uji Resolusi SMP',
                    'quantity' => 10,
                    'unit_price' => '0.00',
                ],
            ],
        ], $org->id), $maker);

        // No SMP tariff on IURAN_RUTIN -> unit_price stays 0.00 (did not falsely match MA!)
        $this->assertSame('0.00', (string) $smpInvoice->items->first()->unit_price);

        // Now test with IURAN_SISWA and explicit SchoolProfile (MI + afiliasi = 250.00)
        $miAfiliasiProfile = $profileService->upsertProfile($org->id, [
            'name' => 'MI Al-Kholidiyah Widarapayung Wetan',
            'school_level' => 'MI',
            'affiliation_status' => 'afiliasi',
            'district_name' => 'Binangun',
            'briva_customer_id' => '98599',
            'briva_number' => '168100469100999',
        ], $maker);

        $invAfiliasi = $invoiceService->createDraft(CreateInvoiceDTO::fromArray([
            'counterparty_id' => $miAfiliasiProfile->counterparty_id,
            'issue_date' => '2026-07-10',
            'due_date' => '2026-07-25',
            'items' => [
                [
                    'billing_type_id' => $btSiswa->id,
                    'item_name' => 'Iuran Siswa Juli 2026',
                    'quantity' => 198,
                    'unit_price' => '0.00',
                ],
            ],
        ], $org->id), $maker);

        $this->assertSame('250.00', (string) $invAfiliasi->items->first()->unit_price);
        $this->assertSame('49500.00', (string) $invAfiliasi->original_amount);
    }

    public function test_v_p17_03_enrollment_computes_server_total_enforces_sod_and_blocks_locked_mutation(): void
    {
        ['org' => $org, 'maker' => $maker, 'checker' => $checker, 'superAdmin' => $superAdmin] = $this->createOrgAndUsers();
        $ayService = app(AcademicYearService::class);
        $profileService = app(SchoolProfileService::class);
        $enrollmentService = app(StudentEnrollmentService::class);

        $ay = $ayService->create($org->id, [
            'code' => '2025/2026',
            'name' => 'Tahun Pelajaran 2025/2026',
            'start_date' => '2025-07-01',
            'end_date' => '2026-06-30',
            'is_active' => true,
        ], $maker);

        $sp1 = $profileService->upsertProfile($org->id, [
            'name' => 'MI I\'anatul Muslimin Danasri Kidul',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
        ], $maker);

        // Even if client passes total_students = 148, server ignores it and computes sum = 159 (A3 mitigation)
        $e1 = $enrollmentService->saveDraft($org->id, [
            'counterparty_id' => $sp1->counterparty_id,
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'grade_counts' => ['1' => 17, '2' => 26, '3' => 36, '4' => 29, '5' => 23, '6' => 28],
            'total_students' => 148,
        ], $maker);

        $this->assertSame(159, $e1->total_students);
        $this->assertSame(EnrollmentStatus::DRAFT, $e1->status);

        $enrollmentService->submitForApproval($e1, $maker);

        // Self-approval blocked
        try {
            $enrollmentService->approve($e1->fresh(), $maker);
            $this->fail('Expected EnrollmentSelfApprovalException');
        } catch (EnrollmentSelfApprovalException) {
            $this->assertTrue(true);
        }

        // SUPER_ADMIN cannot self-approve their own created enrollment either
        $sp2 = $profileService->upsertProfile($org->id, [
            'name' => 'MI Ma\'arif NU 01 Sikanco',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
        ], $superAdmin);
        $eSelfSa = $enrollmentService->saveDraft($org->id, [
            'counterparty_id' => $sp2->counterparty_id,
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'grade_counts' => ['1' => 20, '2' => 17, '3' => 16, '4' => 6, '5' => 15, '6' => 17],
        ], $superAdmin);
        $enrollmentService->submitForApproval($eSelfSa, $superAdmin);

        try {
            $enrollmentService->approve($eSelfSa->fresh(), $superAdmin);
            $this->fail('SUPER_ADMIN self-approval must be blocked');
        } catch (EnrollmentSelfApprovalException) {
            $this->assertTrue(true);
        }

        // Bulk approve by checker approves $e1, skips none (or if superAdmin runs bulkApprove, $eSelfSa is skipped)
        $resSa = $enrollmentService->bulkApprove($org->id, $ay->id, 1, $superAdmin);
        $this->assertSame(1, $resSa['approved_count']); // approves $e1
        $this->assertSame(1, $resSa['skipped_self_approval_count']); // skips $eSelfSa

        // Locked enrollment cannot be modified
        $e1->status = EnrollmentStatus::LOCKED;
        $e1->locked_at = now();
        $e1->save();

        $this->expectException(ImmutableEnrollmentException::class);
        $enrollmentService->saveDraft($org->id, [
            'counterparty_id' => $sp1->counterparty_id,
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'grade_counts' => ['1' => 1, '2' => 1, '3' => 1, '4' => 1, '5' => 1, '6' => 1],
        ], $maker);
    }

    public function test_v_p17_04_briva_csv_import_deduplicates_existing_schools_and_sanitizes_apostrophes(): void
    {
        ['org' => $org, 'maker' => $maker] = $this->createOrgAndUsers();
        $importService = app(TuitionImportService::class);

        // Pre-seed SMK Ma'arif 1 Kroya (like MasterDataSeeder)
        $existingSmk = Counterparty::create([
            'organization_id' => $org->id,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => 'SMK-KROYA-01',
            'name' => 'SMK Ma\'arif 1 Kroya',
            'is_active' => true,
        ]);

        $csv = implode("\n", [
            'Pelanggan;;;;;;;;;;;;;',
            ';;;;;;;;;;;;;',
            'No; ID  Pelanggan ;Nama; ID  Grup  Pelanggan ;Grup;E-mail; No  Hp ;Alamat; Status  Validasi  Email ; Status  Upload ;Keterangan;BRIVA; Nomor  Registrasi ;Label',
            "1;950845; SMK  Ma'arif  1  Kroya ;36686; MA / SMA / SMK ;smk1kroya@gmail.com;'081234567890;Kroya; Email  Valid ;Aktif;;'168100469100201;'1234;",
            "2;54447; MI  Maarif  NU  Bantar ;36684;MI;dummymail@gmail.com;'081391172465; Bantar,  Wanareja ; Email  Tidak  Valid ;Aktif;;'168100469100079;'1234;",
        ]);

        $csvPath = $this->writeTempFile('briva_cust.csv', $csv);
        $preview = $importService->preview($org->id, TuitionImportType::BRIVA_CUSTOMERS, $csvPath, 'CUST BRIVA IURAN SISWA.csv', $maker);

        $this->assertSame(TuitionImportStatus::PREVIEW, $preview->status);
        $this->assertSame(2, $preview->total_rows);
        $this->assertSame(1, $preview->valid_rows);
        $this->assertSame(1, $preview->warning_rows);
        $this->assertSame(0, $preview->error_rows);

        $row1 = $preview->rows->firstWhere('row_number', 4);
        $this->assertSame($existingSmk->id, $row1->matched_counterparty_id);
        $this->assertSame('update', $row1->action);
        $this->assertSame('081234567890', $row1->normalized_payload['phone']);
        $this->assertSame('168100469100201', $row1->normalized_payload['briva_number']);

        $committed = $importService->commit($preview, $maker, includeWarnings: true);
        $this->assertSame(TuitionImportStatus::COMMITTED, $committed->status);
        $this->assertSame(2, $committed->summary['applied_count']);

        // Confirm no duplicate SMK Ma'arif 1 Kroya created
        $this->assertSame(2, Counterparty::withoutGlobalScopes()->where('organization_id', $org->id)->where('role', Counterparty::ROLE_SCHOOL)->count());
        $this->assertSame('168100469100201', $existingSmk->fresh('schoolProfile')->schoolProfile->briva_number);
    }

    public function test_v_p17_04_enrollment_xlsx_detects_ref_errors_and_total_mismatch_and_blocks_security_threats(): void
    {
        ['org' => $org, 'maker' => $maker] = $this->createOrgAndUsers();
        $ayService = app(AcademicYearService::class);
        $profileService = app(SchoolProfileService::class);
        $importService = app(TuitionImportService::class);

        $ay = $ayService->create($org->id, [
            'code' => '2025/2026',
            'name' => 'TP 2025/2026',
            'start_date' => '2025-07-01',
            'end_date' => '2026-06-30',
        ], $maker);

        $sp1 = $profileService->upsertProfile($org->id, [
            'name' => 'MI Danasri Kidul',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
        ], $maker);
        $sp2 = $profileService->upsertProfile($org->id, [
            'name' => 'MI Rusak Formula',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
        ], $maker);

        // Build XLSX with mismatch (row 7: sum 159 vs hardcoded 148) & #REF! error (row 8)
        $wb = new Spreadsheet;
        $sh = $wb->getActiveSheet();
        $sh->setTitle('IURAN SISWA');
        $sh->setCellValue('A5', 'NO.');
        $sh->setCellValue('B5', 'NAMA MADRASAH');
        $sh->setCellValue('C5', 'JUMLAH SISWA');
        $sh->setCellValue('I5', 'TOTAL');
        $sh->setCellValue('C6', '1');
        $sh->setCellValue('D6', '2');
        $sh->setCellValue('E6', '3');
        $sh->setCellValue('F6', '4');
        $sh->setCellValue('G6', '5');
        $sh->setCellValue('H6', '6');

        $sh->fromArray([1, 'MI Danasri Kidul', 17, 26, 36, 29, 23, 28, 148], null, 'A7');
        $sh->fromArray([2, 'MI Rusak Formula', '#REF!', 10, 10, 10, 10, 10, 50], null, 'A8');

        $xlsxPath = $this->tempFilePath('enroll_test.xlsx');
        (new Xlsx($wb))->save($xlsxPath);

        $preview = $importService->preview($org->id, TuitionImportType::SCHOOL_ENROLLMENTS, $xlsxPath, 'IURAN_MI.xls', $maker, [
            'academic_year_id' => $ay->id,
            'semester' => 1,
        ]);

        $this->assertSame(2, $preview->total_rows);
        $this->assertSame(1, $preview->warning_rows);
        $this->assertSame(1, $preview->error_rows);

        $committed = $importService->commit($preview, $maker, includeWarnings: true);
        $this->assertSame(1, $committed->summary['applied_count']);
        $this->assertSame(1, $committed->summary['skipped_invalid_count']);

        $e1 = $sp1->enrollments()->where('academic_year_id', $ay->id)->first();
        $this->assertNotNull($e1);
        $this->assertSame(159, $e1->total_students);
        $this->assertCount(0, $sp2->enrollments()->get());

        // Security checks: lock file, RINCIAN MAKMUR, macro vbaProject.bin, XXE DOCTYPE
        $lockPath = $this->writeTempFile('lock.xlsx', 'dummy');
        try {
            $importService->preview($org->id, TuitionImportType::BRIVA_CUSTOMERS, $lockPath, '~$1. IURAN.xlsx', $maker);
            $this->fail('Lock file should be rejected');
        } catch (InvalidTuitionImportException $e) {
            $this->assertStringContainsString('kunci sementara', $e->getMessage());
        }

        $r14Wb = new Spreadsheet;
        $r14Wb->getActiveSheet()->setTitle('RINCIAN MAKMUR');
        $r14Path = $this->tempFilePath('r14.xlsx');
        (new Xlsx($r14Wb))->save($r14Path);
        try {
            $importService->preview($org->id, TuitionImportType::BRIVA_CUSTOMERS, $r14Path, 'r14.xlsx', $maker);
            $this->fail('RINCIAN MAKMUR must be rejected');
        } catch (InvalidTuitionImportException $e) {
            $this->assertStringContainsString('RINCIAN MAKMUR', $e->getMessage());
        }

        $macroZipPath = $this->tempFilePath('macro.xlsx');
        $zip = new ZipArchive;
        $zip->open($macroZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/vbaProject.bin', 'MZ_FAKE_MACRO');
        $zip->addFromString('xl/workbook.xml', '<workbook/>');
        $zip->close();
        try {
            $importService->preview($org->id, TuitionImportType::BRIVA_CUSTOMERS, $macroZipPath, 'macro.xlsx', $maker);
            $this->fail('Macro workbook must be rejected');
        } catch (InvalidTuitionImportException $e) {
            $this->assertStringContainsString('macro', strtolower($e->getMessage()));
        }

        $xxeZipPath = $this->tempFilePath('xxe.xlsx');
        $zip2 = new ZipArchive;
        $zip2->open($xxeZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip2->addFromString('xl/workbook.xml', '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><workbook/>');
        $zip2->close();
        try {
            $importService->preview($org->id, TuitionImportType::BRIVA_CUSTOMERS, $xxeZipPath, 'xxe.xlsx', $maker);
            $this->fail('XXE workbook must be rejected');
        } catch (InvalidTuitionImportException $e) {
            $this->assertStringContainsString('XXE', $e->getMessage());
        }
    }

    private function writeTempFile(string $name, string $contents): string
    {
        $path = $this->tempFilePath($name);
        file_put_contents($path, $contents);

        return $path;
    }

    private function tempFilePath(string $name): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p172_'.uniqid().'_'.$name;
        $this->tempFiles[] = $path;

        return $path;
    }
}
