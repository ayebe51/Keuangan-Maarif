<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\TransactionCategory;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Enums\CashFlowSection;
use App\Domain\Report\Enums\ExportFormat;
use App\Domain\Report\Enums\ReportType;
use App\Domain\Report\Exceptions\InvalidReportFilterException;
use App\Domain\Report\Services\GlReportQueryHelper;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class ReportCoreFoundationAndRemediationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $approverA;

    private Account $acc1120;

    private Account $acc4100;

    private FiscalPeriod $periodMar;

    private BankAccount $giro308;

    private BankAccount $bankB;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::where('code', '!=', 'LP-MAARIF-CLP')->first()
            ?? Organization::create([
                'code' => 'ORG-B-P111',
                'name' => 'Madrasah Tenant B P11.1',
                'type' => 'madrasah',
                'is_active' => true,
            ]);

        $this->adminA = User::create([
            'name' => 'Admin P11.1',
            'email' => 'admin-p111@test.org',
            'password' => bcrypt('password123'),
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        $this->adminA->assignRole(Role::findByName(Role::ACCOUNTING_ADMIN, 'sanctum'));

        $this->approverA = User::create([
            'name' => 'Approver P11.1',
            'email' => 'approver-p111@test.org',
            'password' => bcrypt('password123'),
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        $this->approverA->assignRole(Role::findByName(Role::APPROVER, 'sanctum'));

        $this->acc1120 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->acc4100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();
        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();

        $this->bankB = BankAccount::create([
            'organization_id' => $this->orgB->id,
            'bank_name' => 'Bank BRI',
            'account_number' => '0106-P111-B',
            'account_name' => 'Tenant B Bank',
            'type' => 'giro',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_journal_line_and_business_transaction_preserve_bcmath_precision_beyond_float64(): void
    {
        $largeAmount = '100071992547409.94'; // Exceeds IEEE-754 float64 exact integer cents!

        $line = new JournalLine([
            'debit' => $largeAmount,
            'credit' => '0.00',
        ]);
        $this->assertSame($largeAmount, $line->debit);
        $this->assertSame('0.00', $line->credit);

        $biz = new BusinessTransaction([
            'amount' => $largeAmount,
        ]);
        $this->assertSame($largeAmount, $biz->amount);
    }

    public function test_reporting_metadata_columns_enums_and_export_libraries_are_operational(): void
    {
        $this->acc4100->cash_flow_section = CashFlowSection::OPERATING_IN->value;
        $this->acc4100->report_group = 'PENDAPATAN_UTAMA';
        $this->acc4100->save();

        $cat = TransactionCategory::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->firstOrFail();
        $cat->cash_flow_section = CashFlowSection::OPERATING_IN->value;
        $cat->save();

        $this->assertSame(CashFlowSection::OPERATING_IN->value, $this->acc4100->fresh()->cash_flow_section);
        $this->assertSame('PENDAPATAN_UTAMA', $this->acc4100->fresh()->report_group);
        $this->assertSame(CashFlowSection::OPERATING_IN->value, $cat->fresh()->cash_flow_section);

        $this->assertCount(12, ReportType::cases());
        $this->assertSame(ExportFormat::PDF, ExportFormat::fromExportInput('pdf'));
        $this->assertSame(ExportFormat::XLSX, ExportFormat::fromExportInput('excel'));
        $this->assertNull(ExportFormat::fromExportInput('csv'));

        // Verify PhpSpreadsheet & Dompdf load cleanly
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'LP Maarif NU Cilacap');
        $this->assertSame('LP Maarif NU Cilacap', $spreadsheet->getActiveSheet()->getCell('A1')->getValue());

        $pdfBytes = Pdf::loadHTML('<html><body><h1>Laporan Uji P11.1</h1></body></html>')->output();
        $this->assertStringStartsWith('%PDF-1.', $pdfBytes);
    }

    public function test_report_filter_dto_and_gl_query_helper_enforce_tenant_and_posted_only_invariants(): void
    {
        $jps = app(JournalPostingService::class);

        // Posted entry
        $je1 = $jps->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-10',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'P111-POSTED',
            'description' => 'Penerimaan Sah',
            'lines' => [
                ['account_id' => $this->acc1120->id, 'debit' => '500000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '500000.00'],
            ],
        ], $this->adminA);
        $jps->post($je1, $this->approverA);

        // Draft entry (MUST be excluded from GL helper)
        $jps->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-11',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'P111-DRAFT',
            'description' => 'Draft Belum Posting',
            'lines' => [
                ['account_id' => $this->acc1120->id, 'debit' => '999999.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '999999.00'],
            ],
        ], $this->adminA);

        $helper = app(GlReportQueryHelper::class);
        $activity = $helper->aggregateAccountActivity($this->orgA->id, '2026-03-01', '2026-03-31');

        $this->assertSame('500000.00', $activity[$this->acc1120->id]['debit']);
        $this->assertSame('0.00', $activity[$this->acc1120->id]['credit']);
        $this->assertSame('500000.00', $activity[$this->acc4100->id]['credit']);

        $filter = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);
        $this->assertSame('2026-03-01', $filter->dateFrom);
        $this->assertSame('2026-03-31', $filter->dateTo);
        $this->assertSame('2026-03-31', $filter->asOfDate);

        // Invalid date range rejected
        try {
            ReportFilterDTO::fromArray($this->orgA->id, ['date_from' => '2026-03-31', 'date_to' => '2026-03-01']);
            $this->fail('Expected InvalidReportFilterException.');
        } catch (InvalidReportFilterException) {
            $this->assertTrue(true);
        }

        // Cross-tenant bank_account_id rejected
        $this->expectException(CrossTenantViolationException::class);
        ReportFilterDTO::fromArray($this->orgA->id, ['bank_account_id' => $this->bankB->id]);
    }
}
