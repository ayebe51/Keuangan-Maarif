<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Models\User;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

class P175TuitionMatrixReportAndApiTest extends TestCase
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

    /**
     * @return array<string, mixed>
     */
    private function bootstrapFixtures(): array
    {
        $this->seed(RbacSeeder::class);

        $org = Organization::create([
            'code' => 'P175-ORG',
            'name' => 'PC LP Ma\'arif NU Cilacap Uji P17.5',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($org);
        (new BillingTypeSeeder)->seedBillingTypesForOrganization($org);

        foreach ([
            ['2026-07', 'Juli 2026', '2026-07-01', '2026-07-31'],
            ['2026-08', 'Agustus 2026', '2026-08-01', '2026-08-31'],
        ] as [$code, $name, $start, $end]) {
            FiscalPeriod::firstOrCreate(
                ['organization_id' => $org->id, 'code' => $code],
                [
                    'name' => $name,
                    'period_type' => 'monthly',
                    'start_date' => $start,
                    'end_date' => $end,
                    'status' => FiscalPeriod::STATUS_OPEN,
                    'is_current' => $code === '2026-07',
                ]
            );
        }

        $accBank = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1120')->firstOrFail();
        $bankAccount = BankAccount::create([
            'organization_id' => $org->id,
            'account_number' => '030801000777888',
            'bank_name' => 'Bank BRI',
            'account_name' => 'BRI Giro Operasional',
            'account_id' => $accBank->id,
            'is_active' => true,
        ]);

        $mkUser = function (string $prefix, string $roleName) use ($org): User {
            $u = User::create([
                'organization_id' => $org->id,
                'name' => "User {$prefix}",
                'email' => strtolower($prefix).'.p175@test.local',
                'password' => Hash::make('Secret#123'),
                'is_active' => true,
            ]);
            $u->assignRole($roleName);

            return $u;
        };

        $staff = $mkUser('staff', Role::STAFF_KEUANGAN);
        $sekretaris = $mkUser('sekretaris', Role::SEKRETARIS);
        $ketua = $mkUser('ketua', Role::KETUA);
        $viewer = $mkUser('viewer', Role::REPORT_VIEWER);
        $auditor = $mkUser('auditor', Role::AUDITOR);
        $reconciler = $mkUser('reconciler', Role::RECONCILER);
        $superAdmin = $mkUser('superadmin', Role::SUPER_ADMIN);

        return compact('org', 'bankAccount', 'staff', 'sekretaris', 'ketua', 'viewer', 'auditor', 'reconciler', 'superAdmin');
    }

    private function headersFor(Organization $org): array
    {
        return ['X-Organization-Id' => (string) $org->id, 'Accept' => 'application/json'];
    }

    public function test_matrix_report_and_pdf_xlsx_exports_tie_out_to_subledger_with_murni_vs_afiliasi_and_district_grouping(): void
    {
        $f = $this->bootstrapFixtures();
        $headers = $this->headersFor($f['org']);

        Sanctum::actingAs($f['staff']);

        // 1. Academic Year
        $ayRes = $this->postJson('/api/v1/tuition/academic-years', [
            'code' => '2026/2027',
            'name' => 'Tahun Pelajaran 2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'is_active' => true,
        ], $headers)->assertStatus(201);
        $ayId = (int) $ayRes->json('data.id');

        // 2. Schools across 2 districts, 2 levels, Murni + Afiliasi
        $miKroyaMurni = $this->postJson('/api/v1/tuition/schools', [
            'name' => 'MI Ma\'arif 01 Kroya',
            'code' => 'MI-KRY-01',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
            'district_name' => 'Kroya',
            'briva_customer_id' => '10001',
            'briva_number' => '168100469110001',
        ], $headers)->assertStatus(201)->json('data');

        $miKroyaAfiliasi = $this->postJson('/api/v1/tuition/schools', [
            'name' => 'MI Al-Hidayah Kroya',
            'code' => 'MI-KRY-02',
            'school_level' => 'MI',
            'affiliation_status' => 'afiliasi',
            'district_name' => 'Kroya',
            'briva_customer_id' => '10002',
            'briva_number' => '168100469110002',
        ], $headers)->assertStatus(201)->json('data');

        $mtsCimangguMurni = $this->postJson('/api/v1/tuition/schools', [
            'name' => 'MTs Ma\'arif NU Cimanggu',
            'code' => 'MTS-CMG-01',
            'school_level' => 'MTS',
            'affiliation_status' => 'murni',
            'district_name' => 'Cimanggu',
            'briva_customer_id' => '10003',
            'briva_number' => '168100469110003',
        ], $headers)->assertStatus(201)->json('data');

        // Update headmaster metadata via PUT
        $this->putJson("/api/v1/tuition/schools/{$miKroyaMurni['counterparty_id']}", [
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
            'district_name' => 'Kroya',
            'headmaster_name' => 'H. Ahmad Fauzi',
        ], $headers)->assertStatus(200)->assertJsonPath('data.headmaster_name', 'H. Ahmad Fauzi');

        // 3. Enrollments + submit + bulk approve
        $enrInputs = [
            [$miKroyaMurni['counterparty_id'], ['1' => 20, '2' => 20, '3' => 15, '4' => 15, '5' => 15, '6' => 15]], // 100 * 500 = 50,000/mo
            [$miKroyaAfiliasi['counterparty_id'], ['1' => 10, '2' => 10, '3' => 10, '4' => 10, '5' => 20, '6' => 20]], // 80 * 250 = 20,000/mo
            [$mtsCimangguMurni['counterparty_id'], ['7' => 36, '8' => 36, '9' => 36]], // 108 * 700 = 75,600/mo
        ];

        foreach ($enrInputs as [$cpId, $grades]) {
            $enrId = (int) $this->postJson('/api/v1/tuition/enrollments', [
                'counterparty_id' => $cpId,
                'academic_year_id' => $ayId,
                'semester' => 1,
                'grade_counts' => $grades,
            ], $headers)->assertStatus(201)->json('data.id');

            $this->postJson("/api/v1/tuition/enrollments/{$enrId}/submit", [], $headers)->assertStatus(200);
        }

        Sanctum::actingAs($f['sekretaris']);
        $this->postJson('/api/v1/tuition/enrollments/bulk-approve', [
            'academic_year_id' => $ayId,
            'semester' => 1,
        ], $headers)->assertStatus(200)->assertJsonPath('data.approved_count', 3);

        // 4. Generate & Issue 2 monthly billing batches (2026-07 & 2026-08) -> each 145,600.00 (total 291,200.00)
        $batchIds = [];
        foreach (['2026-07', '2026-08'] as $period) {
            Sanctum::actingAs($f['staff']);
            $this->postJson('/api/v1/tuition/billing-batches/preview', [
                'academic_year_id' => $ayId,
                'semester' => 1,
                'billing_period' => $period,
                'issue_date' => "{$period}-01",
            ], $headers)->assertStatus(200)->assertJsonPath('data.total_amount', '145600.00');

            $batchId = (int) $this->postJson('/api/v1/tuition/billing-batches', [
                'academic_year_id' => $ayId,
                'semester' => 1,
                'billing_period' => $period,
                'issue_date' => "{$period}-01",
                'due_date' => "{$period}-20",
                'bank_account_id' => $f['bankAccount']->id,
                'idempotency_key' => "batch-p175-{$period}",
            ], $headers)->assertStatus(201)->json('data.id');

            $this->postJson("/api/v1/tuition/billing-batches/{$batchId}/submit", [], $headers)->assertStatus(200);

            Sanctum::actingAs($f['sekretaris']);
            $this->postJson("/api/v1/tuition/billing-batches/{$batchId}/approve-issue", [], $headers)
                ->assertStatus(200)
                ->assertJsonPath('data.status', 'issued');

            $batchIds[] = $batchId;
        }

        // Export BRIVA XLS & Customer XLSX via API
        $xlsRes = $this->get("/api/v1/tuition/billing-batches/{$batchIds[0]}/export-briva?format=xls", $headers);
        $xlsRes->assertStatus(200);
        $this->assertStringStartsWith("\xD0\xCF\x11\xE0", $xlsRes->getContent());

        $custRes = $this->get('/api/v1/tuition/schools/export-briva?format=xlsx', $headers);
        $custRes->assertStatus(200);
        $this->assertStringStartsWith('PK', $custRes->getContent());

        // 5. Pay MI Ma'arif 01 Kroya 2 months (100,000.00) via API allocate-multi
        $btP175 = VerifiedBankReceiptHelper::createVerifiedBankTx($f['org']->id, $f['bankAccount']->id, '100000.00', '2026-08-18', (int) $miKroyaMurni['counterparty_id']);
        $receipt = PaymentReceipt::create([
            'organization_id' => $f['org']->id,
            'receipt_number' => 'REC-P175-001',
            'bank_transaction_id' => $btP175->id,
            'bank_account_id' => $f['bankAccount']->id,
            'counterparty_id' => $miKroyaMurni['counterparty_id'],
            'receipt_date' => '2026-08-18',
            'amount' => '100000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '100000.00',
            'currency' => 'IDR',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $f['staff']->id,
        ]);

        Sanctum::actingAs($f['sekretaris']);
        $this->postJson('/api/v1/tuition/payments/preview-allocation', [
            'payment_receipt_id' => $receipt->id,
        ], $headers)->assertStatus(200)->assertJsonPath('data.total_planned_allocated_amount', '100000.00');

        $this->postJson('/api/v1/tuition/payments/allocate-multi', [
            'payment_receipt_id' => $receipt->id,
            'allocation_date' => '2026-08-18',
            'idempotency_key' => 'p175-api-multi-1',
        ], $headers)->assertStatus(201)->assertJsonPath('data.allocated_count', 2);

        // 6. Query Matrix Report as REPORT_VIEWER (read-only!)
        Sanctum::actingAs($f['viewer']);
        $matrixRes = $this->getJson("/api/v1/tuition/reports/matrix?academic_year_id={$ayId}&semester=1&as_of_date=2026-08-31", $headers);
        $matrixRes->assertStatus(200);

        $matrix = $matrixRes->json('data');
        $this->assertSame(3, $matrix['totals']['school_count']);
        $this->assertSame(288, $matrix['totals']['total_students']);
        $this->assertSame('291200.00', $matrix['totals']['total_billed']);
        $this->assertSame('100000.00', $matrix['totals']['total_paid']);
        $this->assertSame('191200.00', $matrix['totals']['total_outstanding']);
        $this->assertTrue($matrix['reconciliation_tie_out']['is_balanced']);
        $this->assertSame('0.00', $matrix['reconciliation_tie_out']['discrepancy']);

        // Assert Murni vs Afiliasi summary math
        $byAff = collect($matrix['summary_by_affiliation'])->keyBy('affiliation_status');
        $this->assertSame('251200.00', $byAff['murni']['total_billed']);
        $this->assertSame('100000.00', $byAff['murni']['total_paid']);
        $this->assertSame('151200.00', $byAff['murni']['total_outstanding']);
        $this->assertSame('40000.00', $byAff['afiliasi']['total_billed']);
        $this->assertSame('0.00', $byAff['afiliasi']['total_paid']);
        $this->assertSame('40000.00', $byAff['afiliasi']['total_outstanding']);

        // Assert Kecamatan summary math (Kroya = MI Murni 100k + MI Afiliasi 40k; Cimanggu = MTs 151.2k)
        $byDistrict = collect($matrix['summary_by_district'])->keyBy('district_name');
        $this->assertSame('140000.00', $byDistrict['Kroya']['total_billed']);
        $this->assertSame('40000.00', $byDistrict['Kroya']['total_outstanding']);
        $this->assertSame('151200.00', $byDistrict['Cimanggu']['total_outstanding']);

        // 7. Export Matrix to XLSX & PDF per Kecamatan (requires report.export -> KETUA holds report.export)
        Sanctum::actingAs($f['ketua']);
        $xlsxRes = $this->get("/api/v1/tuition/reports/matrix/export?academic_year_id={$ayId}&semester=1&as_of_date=2026-08-31&format=xlsx&group_by=district", $headers);
        $xlsxRes->assertStatus(200);
        $tmpXlsx = sys_get_temp_dir().'/p175_matrix_'.uniqid().'.xlsx';
        file_put_contents($tmpXlsx, $xlsxRes->getContent());
        $this->tempFiles[] = $tmpXlsx;
        $loaded = IOFactory::load($tmpXlsx);
        $sheetText = implode(' ', array_map('strval', array_merge(...$loaded->getActiveSheet()->toArray())));
        $this->assertStringContainsString('Kroya', $sheetText);
        $this->assertStringContainsString('Cimanggu', $sheetText);

        $pdfRes = $this->get("/api/v1/tuition/reports/matrix/export?academic_year_id={$ayId}&semester=1&as_of_date=2026-08-31&format=pdf&group_by=district", $headers);
        $pdfRes->assertStatus(200);
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        // Audit trail check
        $this->assertTrue(
            AuditLog::withoutGlobalScopes()
                ->where('organization_id', $f['org']->id)
                ->where('action', 'REPORT_EXPORTED')
                ->where('model_type', 'tuition_matrix_report')
                ->exists()
        );
    }

    public function test_imports_preview_and_commit_api_handles_staging_and_rejects_rincian_makmur(): void
    {
        $f = $this->bootstrapFixtures();
        $headers = ['X-Organization-Id' => (string) $f['org']->id];

        Sanctum::actingAs($f['staff']);

        $csvPath = sys_get_temp_dir().'/p175_import_'.uniqid().'.csv';
        file_put_contents($csvPath, implode("\n", [
            'NO,NAMA(*),ID PELANGGAN,BRIVA,ID GRUP PELANGGAN,GRUP,ALAMAT,STATUS AFILIASI',
            "1,MI Ma'arif Api Import,90001,168100469190001,36684,MI,Kec. Kesugihan,murni",
        ]));
        $this->tempFiles[] = $csvPath;

        $upload = new UploadedFile($csvPath, 'customers.csv', 'text/csv', null, true);

        $previewRes = $this->post('/api/v1/tuition/imports/preview', [
            'import_type' => 'briva_customers',
            'file' => $upload,
        ], $headers);
        $previewRes->assertStatus(201)->assertJsonPath('data.valid_rows', 1);
        $batchId = (int) $previewRes->json('data.id');

        $this->getJson("/api/v1/tuition/imports/{$batchId}", $headers)
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.rows');

        $this->postJson("/api/v1/tuition/imports/{$batchId}/commit", ['include_warnings' => true], $headers)
            ->assertStatus(200);

        $this->getJson('/api/v1/tuition/schools?search=90001', $headers)
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Reject RINCIAN MAKMUR file (R14/L3)
        $badPath = sys_get_temp_dir().'/p175_rincian_makmur_'.uniqid().'.csv';
        file_put_contents($badPath, "NO,RINCIAN MAKMUR\n1,100000\n");
        $this->tempFiles[] = $badPath;
        $badUpload = new UploadedFile($badPath, 'RINCIAN MAKMUR 2026.csv', 'text/csv', null, true);

        $this->post('/api/v1/tuition/imports/preview', [
            'import_type' => 'briva_customers',
            'file' => $badUpload,
        ], array_merge($headers, ['Accept' => 'application/json']))
            ->assertStatus(422)
            ->assertJsonPath('error', 'INVALID_TUITION_IMPORT');
    }

    public function test_rbac_matrix_and_cross_tenant_isolation_across_all_roles(): void
    {
        $f = $this->bootstrapFixtures();
        $headers = $this->headersFor($f['org']);

        // Seed 1 academic year, 1 school, 1 pending enrollment, 1 pending billing batch created by STAFF
        Sanctum::actingAs($f['staff']);
        $ayId = (int) $this->postJson('/api/v1/tuition/academic-years', [
            'code' => '2026/2027',
            'name' => 'TP 2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
        ], $headers)->assertStatus(201)->json('data.id');

        $school = $this->postJson('/api/v1/tuition/schools', [
            'name' => 'SD Ma\'arif RBAC',
            'school_level' => 'SD',
            'affiliation_status' => 'murni',
        ], $headers)->assertStatus(201)->json('data');

        $enrId = (int) $this->postJson('/api/v1/tuition/enrollments', [
            'counterparty_id' => $school['counterparty_id'],
            'academic_year_id' => $ayId,
            'semester' => 1,
            'grade_counts' => ['1' => 10, '2' => 10, '3' => 10, '4' => 10, '5' => 10, '6' => 10],
        ], $headers)->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/tuition/enrollments/{$enrId}/submit", [], $headers)->assertStatus(200);

        // STAFF cannot approve own or any enrollment (missing tuition.approve -> 403)
        $this->postJson("/api/v1/tuition/enrollments/{$enrId}/approve", [], $headers)->assertStatus(403);
        $this->postJson('/api/v1/tuition/enrollments/bulk-approve', [
            'academic_year_id' => $ayId,
            'semester' => 1,
        ], $headers)->assertStatus(403);

        // READ-ONLY ROLES (REPORT_VIEWER & AUDITOR): GET 200, ALL MUTATIONS 403
        foreach ([$f['viewer'], $f['auditor']] as $roUser) {
            Sanctum::actingAs($roUser);
            $this->getJson('/api/v1/tuition/schools', $headers)->assertStatus(200);
            $this->getJson('/api/v1/tuition/academic-years', $headers)->assertStatus(200);
            $this->getJson('/api/v1/tuition/enrollments', $headers)->assertStatus(200);
            $this->getJson('/api/v1/tuition/billing-batches', $headers)->assertStatus(200);
            $this->getJson('/api/v1/tuition/reports/matrix', $headers)->assertStatus(200);

            $this->postJson('/api/v1/tuition/schools', ['name' => 'X', 'school_level' => 'MI', 'affiliation_status' => 'murni'], $headers)->assertStatus(403);
            $this->putJson("/api/v1/tuition/schools/{$school['counterparty_id']}", ['school_level' => 'MI', 'affiliation_status' => 'murni'], $headers)->assertStatus(403);
            $this->postJson('/api/v1/tuition/academic-years', ['code' => '2027/2028', 'name' => 'X', 'start_date' => '2027-07-01', 'end_date' => '2028-06-30'], $headers)->assertStatus(403);
            $this->postJson('/api/v1/tuition/enrollments', ['counterparty_id' => $school['counterparty_id'], 'academic_year_id' => $ayId, 'semester' => 2, 'grade_counts' => ['1' => 1]], $headers)->assertStatus(403);
            $this->postJson("/api/v1/tuition/enrollments/{$enrId}/submit", [], $headers)->assertStatus(403);
            $this->postJson("/api/v1/tuition/enrollments/{$enrId}/approve", [], $headers)->assertStatus(403);
            $this->postJson('/api/v1/tuition/billing-batches', ['academic_year_id' => $ayId, 'semester' => 1, 'billing_period' => '2026-07'], $headers)->assertStatus(403);
            $this->postJson('/api/v1/tuition/payments/allocate-multi', ['payment_receipt_id' => 1], $headers)->assertStatus(403);
        }

        // RECONCILER has no tuition permissions -> 403
        Sanctum::actingAs($f['reconciler']);
        $this->getJson('/api/v1/tuition/schools', $headers)->assertStatus(403);

        // Even SUPER_ADMIN cannot self-approve an enrollment/batch created by itself (DEC-002!)
        Sanctum::actingAs($f['superAdmin']);
        $selfEnrId = (int) $this->postJson('/api/v1/tuition/enrollments', [
            'counterparty_id' => $school['counterparty_id'],
            'academic_year_id' => $ayId,
            'semester' => 2,
            'grade_counts' => ['1' => 12],
        ], $headers)->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/tuition/enrollments/{$selfEnrId}/submit", [], $headers)->assertStatus(200);
        $this->postJson("/api/v1/tuition/enrollments/{$selfEnrId}/approve", [], $headers)
            ->assertStatus(422)
            ->assertJsonPath('error', 'MAKER_CHECKER_SELF_APPROVAL');

        // Cross-tenant header rejected for tenant-bound user
        Sanctum::actingAs($f['staff']);
        $otherOrg = Organization::create([
            'code' => 'P175-OTHER',
            'name' => 'Org Lain P175',
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->getJson('/api/v1/tuition/schools', [
            'X-Organization-Id' => (string) $otherOrg->id,
            'Accept' => 'application/json',
        ])->assertStatus(403);
    }
}
