<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Enums\ReportType;
use App\Domain\Report\Exceptions\UnsupportedExportFormatException;
use App\Domain\Report\Services\Export\ExcelCellSanitizer;
use App\Domain\Report\Services\Export\ExcelReportExporter;
use App\Domain\Report\Services\Export\OfficialTabularReportFormatter;
use App\Domain\Report\Services\Export\ReportExportService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ReportExportEngineTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private User $adminA;

    private User $operatorA;

    private User $reconcilerA;

    private User $approverA;

    private User $viewerA;

    private Account $acc1120;

    private Account $acc1130;

    private Account $acc1210;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private Fund $fundAbadi;

    private FiscalPeriod $periodMar;

    private JournalPostingService $journalPostingService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->adminA = $this->createUser('admin-p116@test.org', Role::ACCOUNTING_ADMIN);
        $this->operatorA = $this->createUser('op-p116@test.org', Role::ACCOUNTING_OPERATOR);
        $this->reconcilerA = $this->createUser('rec-p116@test.org', Role::RECONCILER);
        $this->approverA = $this->createUser('app-p116@test.org', Role::APPROVER);
        $this->viewerA = $this->createUser('view-p116@test.org', Role::REPORT_VIEWER);

        $this->acc1120 = $this->account('1120');
        $this->acc1130 = $this->account('1130');
        $this->acc1210 = $this->account('1210');
        $this->acc4100 = $this->account('4100');
        $this->acc5100 = $this->account('5100');

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '010601003863308')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '010601002332304')->firstOrFail();
        $this->fundAbadi = Fund::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', 'DANA-ABADI')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

        $this->journalPostingService = app(JournalPostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_all_twelve_reports_export_valid_xlsx_and_pdf_with_audit_logs(): void
    {
        TenantContext::setTenantId((int) $this->orgA->id);

        // Seed realistic multi-domain data
        $this->postEntry('2026-03-04', JournalEntry::TYPE_RECEIPT, 'EXP-IN-01', 'Iuran Madrasah', [
            ['account_id' => $this->acc1120->id, 'debit' => '12000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '12000000.00'],
        ]);
        $this->postEntry('2026-03-05', JournalEntry::TYPE_PAYMENT, 'EXP-OUT-01', 'Beban Operasional', [
            ['account_id' => $this->acc5100->id, 'debit' => '1500000.00', 'credit' => '0.00'],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '1500000.00', 'bank_account_id' => $this->giro308->id],
        ]);

        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'filename' => 'p116-bank.csv',
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('p116-', true)),
            'status' => 'done',
            'imported_by' => $this->adminA->id,
        ]);
        BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->giro308->id,
            'bank_import_id' => $import->id,
            'transaction_date' => '2026-03-04',
            'value_date' => '2026-03-04',
            'direction' => BankTransactionDirection::IN,
            'amount' => '12000000.00',
            'description' => 'SETORAN IURAN',
            'reference_number' => 'EXP-IN-01',
            'fingerprint' => hash('sha256', uniqid('p116-btx-', true)),
        ]);
        $recon = app(ReconciliationSessionService::class)->create([
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $this->periodMar->id,
        ], $this->reconcilerA);
        app(ReconciliationMatchingEngine::class)->runAutoMatch($recon->id, $this->reconcilerA);

        $allocService = app(FundAllocationService::class);
        $allocDraft = $allocService->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $this->fundAbadi->id,
            'allocation_date' => '2026-03-10',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '5000000.00',
            'description' => 'Alokasi Dana Abadi',
        ], $this->operatorA);
        $allocService->submit($allocDraft->id, $this->operatorA);
        $allocService->approveAndPost($allocDraft->id, $this->approverA);

        $school = Counterparty::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('role', Counterparty::ROLE_SCHOOL)->firstOrFail();
        $bt = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'SPP-P116',
            'name' => 'Iuran P116',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $this->acc4100->id,
            'receivable_account_id' => $this->acc1210->id,
            'is_active' => true,
            'created_by' => $this->adminA->id,
        ]);
        $invDraft = app(InvoiceService::class)->createDraft(new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-12',
            dueDate: '2026-03-31',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($bt->id, null, 'SPP P116', 1, '2000000.00')],
            bankAccountId: $this->giro308->id
        ), $this->operatorA);
        $invSub = app(InvoiceService::class)->submitForApproval($invDraft, $this->operatorA);
        $invApp = app(InvoiceService::class)->approve($invSub, $this->approverA);
        app(InvoiceService::class)->issue($invApp, $this->approverA);

        $filter = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);
        $exportService = app(ReportExportService::class);
        $tmpDir = sys_get_temp_dir();

        foreach (ReportType::cases() as $reportType) {
            // 1. XLSX Export + IOFactory Re-Read
            $xlsx = $exportService->export($reportType, $filter, 'xlsx', [], $this->viewerA);
            $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $xlsx['mime_type']);
            $this->assertStringStartsWith('PK', $xlsx['content'], "XLSX {$reportType->value} must start with ZIP signature.");

            $tmpPath = $tmpDir.DIRECTORY_SEPARATOR.'test-p116-'.$reportType->value.'-'.uniqid().'.xlsx';
            file_put_contents($tmpPath, $xlsx['content']);
            try {
                $spreadsheet = IOFactory::load($tmpPath);
                $sheet = $spreadsheet->getActiveSheet();
                $rows = $sheet->toArray();
                $this->assertNotEmpty($rows);
                $this->assertStringContainsString('Ma', (string) ($rows[0][0] ?? ''));
                $this->assertStringNotContainsStringIgnoringCase('RINCIAN MAKMUR', json_encode($rows));
                $spreadsheet->disconnectWorksheets();
            } finally {
                @unlink($tmpPath);
            }

            // 2. PDF Export + %PDF-1. Header Check
            $pdf = $exportService->export($reportType, $filter, 'pdf', [], $this->viewerA);
            $this->assertSame('application/pdf', $pdf['mime_type']);
            $this->assertStringStartsWith('%PDF-1.', $pdf['content'], "PDF {$reportType->value} must start with %PDF-1.");
            $this->assertGreaterThan(1500, strlen($pdf['content']));

            unset($xlsx, $pdf, $rows, $sheet, $spreadsheet);
            gc_collect_cycles();
        }

        // Verify 2 * ReportType::cases() (26) REPORT_EXPORTED audit logs recorded
        $auditCount = AuditLog::where('organization_id', $this->orgA->id)
            ->where('action', 'REPORT_EXPORTED')
            ->where('user_id', $this->viewerA->id)
            ->count();
        $this->assertSame(count(ReportType::cases()) * 2, $auditCount);
    }

    public function test_excel_formula_injection_xss_escaping_and_beyond_float64_precision_are_preserved(): void
    {
        TenantContext::setTenantId((int) $this->orgA->id);

        $formulaPayloads = [
            "=CMD|' /C calc'!A0",
            '+SUM(1,2)',
            '-2+3',
            '@SUM(A1:A2)',
            "\t=1+1",
            "\r+1+1",
            '  =HYPERLINK("http://evil.test","click")',
        ];

        foreach ($formulaPayloads as $idx => $payload) {
            $this->postEntry('2026-03-15', JournalEntry::TYPE_RECEIPT, "INJ-{$idx}", $payload, [
                ['account_id' => $this->acc1120->id, 'debit' => '100000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '100000.00'],
            ]);
        }

        // XSS & Large precision in DB (SQLite-safe) + > Rp 90T beyond-float64 precision on ExcelReportExporter
        $this->postEntry('2026-03-16', JournalEntry::TYPE_RECEIPT, 'XSS-BIG', "<script>alert('xss')</script>", [
            ['account_id' => $this->acc1120->id, 'debit' => '1250000000.75', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '1250000000.75'],
        ]);

        $filter = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);
        $exportService = app(ReportExportService::class);

        // 1. Verify XLSX reloads with 0 formula cells & exact DB precision
        $xlsx = $exportService->export(ReportType::GENERAL_JOURNAL, $filter, 'xlsx', [], $this->viewerA);
        $tmpPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'test-p116-inj-'.uniqid().'.xlsx';
        file_put_contents($tmpPath, $xlsx['content']);

        $foundSanitizedCount = 0;
        $foundDbPrecision = false;

        try {
            $spreadsheet = IOFactory::load($tmpPath);
            $sheet = $spreadsheet->getActiveSheet();

            foreach ($sheet->getCoordinates() as $coord) {
                $cell = $sheet->getCell($coord);
                $this->assertFalse($cell->isFormula(), "Cell {$coord} must never be interpreted as an Excel formula.");

                $val = (string) $cell->getValue();
                if (str_starts_with($val, "'=") || str_starts_with($val, "'+") || str_starts_with($val, "'-") || str_starts_with($val, "'@") || str_starts_with($val, "'\t") || str_starts_with($val, "'\r") || str_starts_with($val, "'  =")) {
                    $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
                    $foundSanitizedCount++;
                }
                if ($val === '1250000000.75') {
                    $foundDbPrecision = true;
                }
            }
            $spreadsheet->disconnectWorksheets();
        } finally {
            @unlink($tmpPath);
        }

        $this->assertGreaterThanOrEqual(count($formulaPayloads), $foundSanitizedCount);
        $this->assertTrue($foundDbPrecision, 'DB-backed amount 1250000000.75 must preserve exact .75 sen in XLSX.');

        // 1b. Verify beyond-float64 precision (> Rp 90T) through OfficialTabularReportFormatter + ExcelReportExporter
        $payload = $exportService->generateReportPayload(ReportType::GENERAL_JOURNAL, $filter, [], $this->viewerA);
        $payload['entries'][] = [
            'entry_date' => '2026-03-17',
            'entry_number' => 'JE-95T',
            'entry_type' => 'receipt',
            'status' => 'posted',
            'description' => 'Triliun Precision Test',
            'lines' => [
                [
                    'account_code' => '1120',
                    'account_name' => 'Bank BRI 308',
                    'description' => 'Nominal > 90T',
                    'debit' => '95000000000000.75',
                    'credit' => '0.00',
                ],
            ],
        ];
        $formatted95T = app(OfficialTabularReportFormatter::class)->format(ReportType::GENERAL_JOURNAL, $payload);
        $xlsx95T = app(ExcelReportExporter::class)->export($formatted95T);
        $tmpPath95T = sys_get_temp_dir().DIRECTORY_SEPARATOR.'test-p116-95t-'.uniqid().'.xlsx';
        file_put_contents($tmpPath95T, $xlsx95T);
        $found95T = false;
        try {
            $ss95 = IOFactory::load($tmpPath95T);
            $s95 = $ss95->getActiveSheet();
            foreach ($s95->getCoordinates() as $coord) {
                if ((string) $s95->getCell($coord)->getValue() === '95000000000000.75') {
                    $found95T = true;
                    break;
                }
            }
            $ss95->disconnectWorksheets();
        } finally {
            @unlink($tmpPath95T);
        }
        $this->assertTrue($found95T, 'Large amount > Rp 90T must keep exact .75 sen precision in XLSX.');

        // 2. Verify Blade HTML escaping for PDF (RSK-P19)
        $formatted = app(OfficialTabularReportFormatter::class)->format(ReportType::GENERAL_JOURNAL, $exportService->generateReportPayload(ReportType::GENERAL_JOURNAL, $filter, [], $this->viewerA));
        $html = view('reports.official', ['report' => $formatted, 'actorName' => $this->viewerA->name])->render();
        $this->assertStringNotContainsString("<script>alert('xss')</script>", $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;xss&#039;)&lt;/script&gt;', $html);
        $this->assertSame('95.000.000.000.000,75', ExcelCellSanitizer::formatMoneyDisplay('95000000000000.75'));

        // 3. Unsupported format rejected cleanly
        $this->expectException(UnsupportedExportFormatException::class);
        $exportService->export(ReportType::TRIAL_BALANCE, $filter, 'csv', [], $this->viewerA);
    }

    private function account(string $code): Account
    {
        return Account::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('code', $code)
            ->firstOrFail();
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function postEntry(string $date, string $type, string $ref, string $desc, array $lines): JournalEntry
    {
        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => $date,
            'entry_type' => $type,
            'reference' => $ref,
            'description' => $desc,
            'lines' => $lines,
        ], $this->adminA);

        return $this->journalPostingService->post($draft, $this->approverA);
    }

    private function createUser(string $email, string $roleName): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password123'),
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
