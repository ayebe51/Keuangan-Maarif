<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentMethod;
use App\Domain\Receivable\Enums\TuitionImportType;
use App\Domain\Receivable\Exceptions\AcademicYearClosedException;
use App\Domain\Receivable\Exceptions\DuplicateSchoolIdentityException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\TariffVersion;
use App\Domain\Receivable\Services\AcademicYearService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\SchoolProfileService;
use App\Domain\Receivable\Services\StudentEnrollmentService;
use App\Domain\Receivable\Services\TuitionBillingBatchService;
use App\Domain\Receivable\Services\TuitionImportService;
use App\Models\User;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class P221MasterMadrasahAndAcademicYearTest extends TestCase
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

    private function createOrgFixture(string $suffix = 'A'): array
    {
        $this->seed(RbacSeeder::class);

        $org = Organization::create([
            'code' => "P221-{$suffix}",
            'name' => "Org Uji P22.1 {$suffix}",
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
            'name' => "Maker {$suffix}",
            'email' => "maker.p221.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::STAFF_KEUANGAN);

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => "Checker {$suffix}",
            'email' => "checker.p221.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::SEKRETARIS);

        $viewer = User::create([
            'organization_id' => $org->id,
            'name' => "Viewer {$suffix}",
            'email' => "viewer.p221.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $viewer->assignRole(Role::REPORT_VIEWER);

        $tuitionOnlyUser = User::create([
            'organization_id' => $org->id,
            'name' => "Tuition Admin {$suffix}",
            'email' => "tuition.p221.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $tuitionOnlyUser->givePermissionTo(['tuition.view', 'tuition.manage_master']);

        return compact('org', 'maker', 'checker', 'viewer', 'tuitionOnlyUser');
    }

    public function test_p221_atomic_onboarding_code_hijack_protection_soft_duplicate_and_nullable_clearing(): void
    {
        ['org' => $orgA, 'maker' => $makerA, 'viewer' => $viewerA, 'tuitionOnlyUser' => $tuitionUser] = $this->createOrgFixture('A');
        ['org' => $orgB, 'maker' => $makerB] = $this->createOrgFixture('B');

        // DEC-W1-02 = DEFERRED BY OWNER: zero npsn/nsm columns in schema
        $this->assertFalse(Schema::hasColumn('school_profiles', 'npsn'));
        $this->assertFalse(Schema::hasColumn('school_profiles', 'nsm'));

        $headers = ['X-Tenant-ID' => (string) $orgA->id];

        // VIEWER cannot mutate canonical master-data school
        Sanctum::actingAs($viewerA);
        $this->postJson('/api/v1/master-data/schools', [
            'name' => 'MI Forbidden',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
        ], $headers)->assertStatus(403);

        // User with tuition.manage_master (without master_data.manage) CAN manage canonical /master-data/schools
        Sanctum::actingAs($tuitionUser);
        $resCreate = $this->postJson('/api/v1/master-data/schools', [
            'name' => "MI Ma'arif NU 01 Sikanco",
            'code' => 'MI-SIKANCO-01',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
            'district_name' => 'Nusawungu',
            'headmaster_name' => 'H. Ahmad',
            'headmaster_phone' => '081234567890 / 085612345678 (WA Kantor)', // > 30 chars (GAP-P221-04)
            'phone' => '0282-5551234 / 081298765432 (TU Madrasah)', // > 20 chars (GAP-P221-04)
            'briva_customer_id' => ' 99001 ',
            'briva_number' => '71177 00001001',
            'aliases' => ['MI SIKANCO I'],
        ], $headers);

        $resCreate->assertStatus(201);
        $cpId = (int) $resCreate->json('data.counterparty_id');
        $this->assertSame('MI-SIKANCO-01', $resCreate->json('data.counterparty.code'));
        $this->assertSame('7117700001001', $resCreate->json('data.briva_number'));
        $this->assertSame('36684', $resCreate->json('data.briva_group_id'));
        $this->assertSame('0282-5551234 / 081298765432 (TU Madrasah)', $resCreate->json('data.counterparty.phone'));

        // GAP-P221-01: Duplicate explicit code MUST return 422 (NOT silently hijack & overwrite existing school)
        Sanctum::actingAs($makerA);
        $this->postJson('/api/v1/master-data/schools', [
            'name' => 'MI Lain Berbeda',
            'code' => 'MI-SIKANCO-01',
            'school_level' => 'MTS',
            'affiliation_status' => 'afiliasi',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonPath('error', 'DUPLICATE_SCHOOL_IDENTITY');

        // Also test Duplicate BRIVA returns 422
        $this->postJson('/api/v1/master-data/schools', [
            'name' => 'MI Al Huda',
            'code' => 'MI-ALHUDA-99',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
            'briva_number' => '7117700001001',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonPath('error', 'DUPLICATE_SCHOOL_IDENTITY');

        // DEC-P22-002 + GAP-P221-06: Soft duplicate warning on Excel spelling variants ("MIS Ma’arif 1 Sikanco")
        $resSimilar = $this->postJson('/api/v1/master-data/schools', [
            'name' => 'MIS Ma’arif 1 Sikanco',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
        ], $headers);
        $resSimilar->assertStatus(422)
            ->assertJsonPath('error', 'SIMILAR_SCHOOL_EXISTS')
            ->assertJsonPath('requires_duplicate_confirmation', true);
        $this->assertCount(1, $resSimilar->json('similar_schools'));

        // Confirming soft duplicate creates second distinct school with unique auto code & non-colliding alias
        $this->postJson('/api/v1/master-data/schools', [
            'name' => 'MIS Ma’arif 1 Sikanco',
            'school_level' => 'RA',
            'affiliation_status' => 'afiliasi',
            'confirm_similar_name' => true,
        ], $headers)
            ->assertStatus(201)
            ->assertJsonPath('data.school_level', 'RA');

        // GAP-P221-02 & GAP-P221-03: Update school -> clears BRIVA/phone to NULL and recalculates group on level change
        $resUpdate = $this->putJson("/api/v1/master-data/schools/{$cpId}", [
            'school_level' => 'MTS',
            'affiliation_status' => 'murni',
            'briva_number' => null,
            'briva_customer_id' => '',
            'phone' => null,
        ], $headers);
        $resUpdate->assertStatus(200)
            ->assertJsonPath('data.school_level', 'MTS')
            ->assertJsonPath('data.briva_group_id', '36685')
            ->assertJsonPath('data.briva_number', null)
            ->assertJsonPath('data.briva_customer_id', null)
            ->assertJsonPath('data.counterparty.phone', null);

        // GAP-P221-07: School alias add/remove + guard against deleting ROLE_SCHOOL with profile
        $aliasRes = $this->postJson("/api/v1/master-data/schools/{$cpId}/aliases", [
            'alias_name' => 'MI SIKANCO BARU',
        ], $headers)->assertStatus(201);
        $aliasId = (int) $aliasRes->json('data.id');

        $this->getJson("/api/v1/master-data/schools/{$cpId}/aliases", $headers)
            ->assertStatus(200);

        $this->deleteJson("/api/v1/master-data/schools/{$cpId}/aliases/{$aliasId}", [], $headers)
            ->assertStatus(200);

        // Deleting school counterparty via /counterparties/{id} is blocked safely
        $this->deleteJson("/api/v1/counterparties/{$cpId}", [], $headers)
            ->assertStatus(422);

        // Cross-tenant isolation check (Org B cannot update or view aliases of Org A school)
        Sanctum::actingAs($makerB);
        $this->putJson("/api/v1/master-data/schools/{$cpId}", [
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
        ], ['X-Tenant-ID' => (string) $orgB->id])->assertStatus(403);
    }

    public function test_p221_academic_year_lifecycle_closing_guards_and_settlement_continuity(): void
    {
        ['org' => $org, 'maker' => $maker, 'checker' => $checker] = $this->createOrgFixture('AY');
        $ayService = app(AcademicYearService::class);
        $profileService = app(SchoolProfileService::class);
        $enrollmentService = app(StudentEnrollmentService::class);
        $batchService = app(TuitionBillingBatchService::class);
        $importService = app(TuitionImportService::class);
        $invoiceService = app(InvoiceService::class);
        $receiptService = app(PaymentReceiptService::class);
        $allocEngine = app(PaymentAllocationEngine::class);

        $headers = ['X-Tenant-ID' => (string) $org->id];
        Sanctum::actingAs($maker);

        // Create two AcademicYears -> only one stays active
        $ayOld = $ayService->create($org->id, [
            'code' => '2025/2026',
            'name' => 'TP 2025/2026',
            'start_date' => '2025-07-01',
            'end_date' => '2026-06-30',
            'is_active' => true,
        ], $maker);

        $ayNew = $ayService->create($org->id, [
            'code' => '2026/2027',
            'name' => 'TP 2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'is_active' => true,
        ], $maker);

        $this->assertFalse($ayOld->fresh()->is_active);
        $this->assertTrue($ayNew->fresh()->is_active);

        // Activate old via API -> deactivates new
        $this->postJson("/api/v1/master-data/academic-years/{$ayOld->id}/activate", [], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', true);
        $this->assertFalse($ayNew->fresh()->is_active);

        // Seed school + approved enrollment + issued receivable in ayOld BEFORE closing it
        $sp = $profileService->upsertProfile($org->id, [
            'name' => 'MI Ma\'arif NU 01 Danasri',
            'code' => 'MI-DANASRI-01',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
        ], $maker);

        $btSiswa = BillingType::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('code', 'IURAN_SISWA')
            ->firstOrFail();

        $t = TariffVersion::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('billing_type_id', $btSiswa->id)
            ->where('school_level', 'MI')
            ->where('affiliation_status', 'murni')
            ->firstOrFail();

        $enrollment = $enrollmentService->saveDraft($org->id, [
            'counterparty_id' => $sp->counterparty_id,
            'academic_year_id' => $ayOld->id,
            'semester' => 1,
            'grade_counts' => ['1' => 10, '2' => 10, '3' => 10, '4' => 10, '5' => 10, '6' => 10],
        ], $maker);

        // GAP-P221-11: Closing ayOld fails while draft enrollment exists
        $this->postJson("/api/v1/master-data/academic-years/{$ayOld->id}/close", [
            'reason' => 'Alasan lengkap penutupan tahun ajaran lama',
        ], $headers)->assertStatus(422);

        $enrollmentService->submitForApproval($enrollment, $maker);
        $enrollmentService->approve($enrollment->fresh(), $checker);

        // Issue a receivable inside open FiscalPeriod tied to ayOld school
        $draftInv = $invoiceService->createDraft(CreateInvoiceDTO::fromArray([
            'counterparty_id' => $sp->counterparty_id,
            'billing_period' => '2026-07',
            'issue_date' => '2026-07-10',
            'due_date' => '2026-07-25',
            'items' => [
                [
                    'billing_type_id' => $btSiswa->id,
                    'tariff_version_id' => $t->id,
                    'item_name' => 'Iuran Siswa Lama',
                    'quantity' => 60,
                    'unit_price' => '500.00',
                ],
            ],
        ], $org->id), $maker);
        $invoiceService->submitForApproval($draftInv, $maker);
        $invoiceService->approve($draftInv->fresh(), $checker);
        $issuedInv = $invoiceService->issue($draftInv->fresh(), $checker);

        // Validation: close reason < 10 chars rejected
        $this->postJson("/api/v1/master-data/academic-years/{$ayOld->id}/close", [
            'reason' => 'pendek',
        ], $headers)->assertStatus(422);

        // Close ayOld cleanly now that 0 draft enrollments/batches exist
        $closeRes = $this->postJson("/api/v1/master-data/academic-years/{$ayOld->id}/close", [
            'reason' => 'Tahun Pelajaran 2025/2026 selesai dan sudah tutup tagihan baru.',
        ], $headers);
        $closeRes->assertStatus(200)
            ->assertJsonPath('data.is_closed', true)
            ->assertJsonPath('data.is_active', false);

        // Cannot re-activate closed TA
        $this->postJson("/api/v1/master-data/academic-years/{$ayOld->id}/activate", [], $headers)
            ->assertStatus(422)
            ->assertJsonPath('error', 'ACADEMIC_YEAR_CLOSED');

        // GAP-P221-10: Closed TA blocks new enrollments, imports, & billing batches
        try {
            $enrollmentService->saveDraft($org->id, [
                'counterparty_id' => $sp->counterparty_id,
                'academic_year_id' => $ayOld->id,
                'semester' => 2,
                'grade_counts' => ['1' => 10],
            ], $maker);
            $this->fail('Expected AcademicYearClosedException for enrollment');
        } catch (AcademicYearClosedException) {
            $this->assertTrue(true);
        }

        try {
            $batchService->preview($org->id, [
                'academic_year_id' => $ayOld->id,
                'semester' => 1,
                'billing_period' => '2026-07',
            ]);
            $this->fail('Expected AcademicYearClosedException for billing batch preview');
        } catch (AcademicYearClosedException) {
            $this->assertTrue(true);
        }

        $xlsxPath = $this->createSampleEnrollmentXlsx("MI Ma'arif NU 01 Danasri");
        try {
            $importService->preview($org->id, TuitionImportType::SCHOOL_ENROLLMENTS, $xlsxPath, 'siswa.xlsx', $maker, [
                'academic_year_id' => $ayOld->id,
                'semester' => 2,
            ]);
            $this->fail('Expected AcademicYearClosedException for import preview');
        } catch (AcademicYearClosedException) {
            $this->assertTrue(true);
        }

        // DEC-P22-001 Option A: Existing issued receivable in closed TA CAN still be settled!
        $cashAccount = Account::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('code', '1110')
            ->firstOrFail();

        $bankAccount = BankAccount::create([
            'organization_id' => $org->id,
            'account_id' => $cashAccount->id,
            'bank_name' => 'Kas Tunai Operasional',
            'account_number' => 'KAS-'.$org->id,
            'account_name' => 'Kas Tunai LP Maarif',
            'type' => 'cash',
            'currency' => 'IDR',
            'is_active' => true,
        ]);

        $receipt = $receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $org->id,
            'bank_account_id' => $bankAccount->id,
            'counterparty_id' => $sp->counterparty_id,
            'receipt_date' => '2026-07-20',
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '30000.00',
            'reference_number' => 'PAY-CLOSED-AY-001',
        ]), $maker);

        $allocation = $allocEngine->allocate(AllocatePaymentDTO::fromArray([
            'payment_receipt_id' => $receipt->id,
            'invoice_id' => $issuedInv->id,
            'allocation_date' => '2026-07-20',
            'allocation_amount' => '30000.00',
        ]), $checker);
        $this->assertSame('30000.00', (string) $allocation->amount);
        $this->assertSame(InvoiceStatus::PAID, $issuedInv->fresh()->status);
    }

    public function test_p221_soft_delete_code_conflict_still_protected(): void
    {
        ['org' => $org, 'maker' => $maker] = $this->createOrgFixture('TRASH');
        TenantContext::setTenantId($org->id);

        $cp = Counterparty::create([
            'organization_id' => $org->id,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => 'SCH-DELETED-01',
            'name' => 'MI Lama Dihapus',
            'is_active' => false,
        ]);
        $cp->delete();

        $this->expectException(DuplicateSchoolIdentityException::class);
        app(SchoolProfileService::class)->upsertProfile($org->id, [
            'name' => 'MI Baru Pakai Kode Sama',
            'code' => 'SCH-DELETED-01',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
        ], $maker);
    }

    private function createSampleEnrollmentXlsx(string $schoolName): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['NO', 'NAMA MADRASAH', '1', '2', '3', '4', '5', '6', 'TOTAL'], null, 'A1');
        $sheet->fromArray([1, $schoolName, 10, 10, 10, 10, 10, 10, 60], null, 'A2');

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p221_import_'.uniqid('', true).'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->tempFiles[] = $path;

        return $path;
    }
}
