<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Enums\ReportType;
use App\Domain\Report\Services\BalanceSheetReportService;
use App\Domain\Report\Services\CashFlowReportService;
use App\Domain\Report\Services\Export\ExcelReportExporter;
use App\Domain\Report\Services\Export\OfficialTabularReportFormatter;
use App\Domain\Report\Services\GeneralJournalReportService;
use App\Domain\Report\Services\GeneralLedgerReportService;
use App\Domain\Report\Services\RealCashBreakdownReportService;
use App\Domain\Report\Services\ReportDrillDownService;
use App\Domain\Report\Services\TrialBalanceReportService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Phase 11 Adversarial Security & Integrity Suite (RSK-P01 through RSK-P20).
 */
class AdversarialReportSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    private User $operatorA;

    private User $reconcilerA;

    private User $approverA;

    private User $viewerA;

    private User $auditorA;

    private Account $acc1120;

    private Account $acc1130;

    private Account $acc2110;

    private Account $acc2200;

    private Account $acc4100;

    private Account $acc5100;

    private BankAccount $giro308;

    private BankAccount $giro304;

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
        $this->orgB = Organization::create([
            'code' => 'ORG-B-ADV11',
            'name' => 'Tenant B Adversarial P11',
            'is_active' => true,
        ]);

        $this->adminA = $this->createUser('admin-adv11@test.org', Role::ACCOUNTING_ADMIN, $this->orgA->id);
        $this->operatorA = $this->createUser('op-adv11@test.org', Role::ACCOUNTING_OPERATOR, $this->orgA->id);
        $this->reconcilerA = $this->createUser('rec-adv11@test.org', Role::RECONCILER, $this->orgA->id);
        $this->approverA = $this->createUser('app-adv11@test.org', Role::APPROVER, $this->orgA->id);
        $this->viewerA = $this->createUser('view-adv11@test.org', Role::REPORT_VIEWER, $this->orgA->id);
        $this->auditorA = $this->createUser('aud-adv11@test.org', Role::AUDITOR, $this->orgA->id);

        $this->acc1120 = $this->account('1120');
        $this->acc1130 = $this->account('1130');
        $this->acc2110 = $this->account('2110');
        $this->acc2200 = $this->account('2200');
        $this->acc4100 = $this->account('4100');
        $this->acc5100 = $this->account('5100');

        $this->giro308 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->giro304 = BankAccount::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('account_number', '0106-01-000304-30-0')->firstOrFail();
        $this->periodMar = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2026-03')->firstOrFail();

        $this->journalPostingService = app(JournalPostingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_rsk_p01_and_rsk_p11_cross_tenant_filter_and_drill_down_ids_blocked(): void
    {
        $accB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '1120-B',
            'name' => 'Bank B',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $accFundB = Account::create([
            'organization_id' => $this->orgB->id,
            'code' => '2110',
            'name' => 'Dana B',
            'account_type' => Account::TYPE_LIABILITY,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $bankB = BankAccount::create([
            'organization_id' => $this->orgB->id,
            'account_name' => 'Bank B',
            'bank_name' => 'BRI',
            'account_number' => '7777-B',
            'account_id' => $accB->id,
            'is_active' => true,
        ]);
        $cpB = Counterparty::create([
            'organization_id' => $this->orgB->id,
            'code' => 'CP-B',
            'name' => 'Madrasah B',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);
        $fundB = Fund::create([
            'organization_id' => $this->orgB->id,
            'code' => 'F-B',
            'name' => 'Fund B',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $accFundB->id,
            'status' => Fund::STATUS_ACTIVE,
            'is_active' => true,
        ]);
        $progB = Program::create([
            'organization_id' => $this->orgB->id,
            'code' => 'PRG-B',
            'name' => 'Program B',
            'is_active' => true,
        ]);
        $periodB = FiscalPeriod::create([
            'organization_id' => $this->orgB->id,
            'code' => '2026-03',
            'name' => 'Mar B',
            'fiscal_year' => 2026,
            'period_number' => 3,
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);
        $btxB = BankTransaction::create([
            'organization_id' => $this->orgB->id,
            'bank_account_id' => $bankB->id,
            'transaction_date' => '2026-03-05',
            'value_date' => '2026-03-05',
            'direction' => BankTransactionDirection::IN,
            'amount' => '100000.00',
            'description' => 'B',
            'fingerprint' => hash('sha256', uniqid('adv-btx-', true)),
        ]);
        $adminB = $this->createUser('adm-b-adv@test.org', Role::ACCOUNTING_ADMIN, $this->orgB->id);
        $recB = Receivable::create([
            'organization_id' => $this->orgB->id,
            'fiscal_period_id' => $periodB->id,
            'counterparty_id' => $cpB->id,
            'receivable_number' => 'INV-B-ADV',
            'receivable_type' => 'school_fee',
            'billing_period' => '2026-03',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '500000.00',
            'discount_amount' => '0.00',
            'original_amount' => '500000.00',
            'paid_amount' => '0.00',
            'waived_amount' => '0.00',
            'outstanding_amount' => '500000.00',
            'status' => InvoiceStatus::ISSUED,
            'created_by' => $adminB->id,
        ]);

        TenantContext::setTenantId((int) $this->orgA->id);

        foreach ([
            ['account_id' => $accB->id],
            ['bank_account_id' => $bankB->id],
            ['counterparty_id' => $cpB->id],
            ['fund_id' => $fundB->id],
            ['program_id' => $progB->id],
            ['fiscal_period_id' => $periodB->id],
        ] as $crossFilter) {
            try {
                ReportFilterDTO::fromArray($this->orgA->id, $crossFilter);
                $this->fail('Expected CrossTenantViolationException for '.json_encode($crossFilter));
            } catch (CrossTenantViolationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        $filterA = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);
        $drill = app(ReportDrillDownService::class);
        foreach ([
            [ReportDrillDownService::TARGET_ACCOUNT, $accB->id],
            [ReportDrillDownService::TARGET_BANK_TRANSACTION, $btxB->id],
            [ReportDrillDownService::TARGET_FUND, $fundB->id],
            [ReportDrillDownService::TARGET_RECEIVABLE, $recB->id],
        ] as [$type, $id]) {
            try {
                $drill->drillDown($filterA, $type, $id, $this->viewerA);
                $this->fail("Expected CrossTenantViolationException for drill {$type}#{$id}");
            } catch (CrossTenantViolationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function test_rsk_p02_p14_p15_p16_p18_api_rbac_audit_and_validation_guards(): void
    {
        // RSK-P15: Unauthenticated & Inactive
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(401);
        $inactive = $this->createUser('inact-adv@test.org', Role::REPORT_VIEWER, $this->orgA->id, false);
        Sanctum::actingAs($inactive);
        $this->getJson('/api/v1/reports/dashboard')->assertStatus(403);

        // RSK-P02: Operational roles denied report.export (both /export and ?format=)
        foreach ([$this->operatorA, $this->reconcilerA, $this->approverA] as $deniedUser) {
            Sanctum::actingAs($deniedUser);
            $this->getJson('/api/v1/reports/balance-sheet/export?format=pdf')->assertStatus(403);
            $this->getJson('/api/v1/reports/balance-sheet/export?format=xlsx')->assertStatus(403);
            $this->getJson('/api/v1/reports/balance-sheet?format=pdf')->assertStatus(403);
        }

        // RSK-P14, RSK-P16, RSK-P18
        Sanctum::actingAs($this->auditorA);
        $before = AuditLog::where('organization_id', $this->orgA->id)->where('action', 'REPORT_EXPORTED')->count();
        $this->get('/api/v1/reports/trial-balance/export?format=pdf')->assertStatus(200);
        $this->assertSame($before + 1, AuditLog::where('organization_id', $this->orgA->id)->where('action', 'REPORT_EXPORTED')->count());

        $this->getJson('/api/v1/reports/trial-balance?date_from=2026-03-31&date_to=2026-03-01')
            ->assertStatus(422)
            ->assertJsonPath('error', 'INVALID_REPORT_FILTER');

        $this->getJson('/api/v1/reports/trial-balance/export?format=xml')
            ->assertStatus(422)
            ->assertJsonPath('error', 'UNSUPPORTED_EXPORT_FORMAT');

        $this->getJson('/api/v1/reports/invalid_sql_drop_table/export?format=pdf')
            ->assertStatus(422)
            ->assertJsonPath('error', 'INVALID_REPORT_FILTER');

        $this->getJson('/api/v1/reports/general-journal?entry_type=SELECT+*+FROM+users')
            ->assertStatus(422);
    }

    public function test_rsk_p03_and_rsk_p09_zero_float_casts_and_zero_rincian_makmur_static_audit(): void
    {
        $scanDirs = [
            app_path('Domain/Report'),
            app_path('Http/Controllers/Api/ReportController.php'),
            resource_path('views/reports'),
        ];

        $floatViolations = [];
        $makmurViolations = [];

        foreach ($scanDirs as $path) {
            $files = is_file($path)
                ? [new \SplFileInfo($path)]
                : iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path)));

            foreach ($files as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $content = file_get_contents($file->getPathname()) ?: '';
                if (preg_match('/\(\s*(float|double)\s*\)|floatval\s*\(/i', $content)) {
                    $floatViolations[] = $file->getPathname();
                }
                if (stripos($content, 'RINCIAN MAKMUR') !== false) {
                    $makmurViolations[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $floatViolations, 'Zero (float)/(double)/floatval casts allowed in Report domain/controller.');
        $this->assertSame([], $makmurViolations, 'Zero RINCIAN MAKMUR allowed in Report domain/controller/views.');
    }

    public function test_rsk_p04_p05_p06_p07_p08_p12_p13_accounting_integrity_invariants(): void
    {
        TenantContext::setTenantId((int) $this->orgA->id);

        // RSK-P04: Draft entry MUST be ignored in all reports
        $this->journalPostingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-05',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'DRAFT-ATTACK',
            'description' => 'Draft tidak sah',
            'lines' => [
                ['account_id' => $this->acc1120->id, 'debit' => '500000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '500000000.00'],
            ],
        ], $this->adminA);

        // RSK-P05: Reversed entry cancels identically
        $revOrig = $this->postEntry('2026-03-06', JournalEntry::TYPE_RECEIPT, 'REV-A1', 'Salah Catat', [
            ['account_id' => $this->acc1120->id, 'debit' => '3000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '3000000.00'],
        ]);
        $this->journalPostingService->reverse($revOrig, $this->approverA, '2026-03-06', 'Reversal');

        // RSK-P06 & RSK-P12: Revenue + Expense + Unapplied 2200 -> normal signs positive & unclosed P&L balances BS
        $this->postEntry('2026-03-07', JournalEntry::TYPE_RECEIPT, 'INC-A1', 'Pendapatan Valid', [
            ['account_id' => $this->acc1120->id, 'debit' => '10000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
            ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '10000000.00'],
        ]);
        $this->postEntry('2026-03-08', JournalEntry::TYPE_PAYMENT, 'EXP-A1', 'Beban Valid', [
            ['account_id' => $this->acc5100->id, 'debit' => '2000000.00', 'credit' => '0.00'],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '2000000.00', 'bank_account_id' => $this->giro308->id],
        ]);
        $this->postEntry('2026-03-09', JournalEntry::TYPE_RECEIPT, 'UNP-A1', 'Titipan 2200', [
            ['account_id' => $this->acc1130->id, 'debit' => '1500000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
            ['account_id' => $this->acc2200->id, 'debit' => '0.00', 'credit' => '1500000.00'],
        ]);

        // RSK-P07: Inter-account transfer 1120 -> 1130 must net 0.00 in Cash Flow
        $this->postEntry('2026-03-10', JournalEntry::TYPE_ADJUSTMENT, 'TRF-A1', 'Transfer Internal', [
            ['account_id' => $this->acc1130->id, 'debit' => '4000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
            ['account_id' => $this->acc1120->id, 'debit' => '0.00', 'credit' => '4000000.00', 'bank_account_id' => $this->giro308->id],
        ]);

        $filter = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);
        $tb = app(TrialBalanceReportService::class)->generate($filter, $this->viewerA);
        $bs = app(BalanceSheetReportService::class)->generate($filter, $this->viewerA);
        $cf = app(CashFlowReportService::class)->generate($filter, $this->viewerA);
        $rcb = app(RealCashBreakdownReportService::class)->generate($filter, $this->viewerA);

        // Cash = 10M - 2M + 1.5M = 9,500,000.00 (Draft 500M excluded!)
        $this->assertSame('9500000.00', $bs['summary']['total_assets']);
        $this->assertSame('1500000.00', $bs['liabilities']['unapplied_cash']['subtotal']); // Positive normal balance (RSK-P12)
        $this->assertSame('8000000.00', $bs['equity']['current_period_surplus_deficit']); // RSK-P06
        $this->assertTrue($bs['summary']['is_balanced']);
        $this->assertTrue($tb['summary']['is_balanced']);
        $this->assertSame('0.00', $cf['summary']['transfer_net']); // RSK-P07
        $this->assertSame('9500000.00', $cf['summary']['gl_ending_cash_balance']);
        $this->assertTrue($rcb['summary']['is_tied_to_gl']); // RSK-P08
        $this->assertSame('8000000.00', $rcb['summary']['total_unrestricted_cash']);
    }

    public function test_rsk_p10_p17_p19_export_sanitization_precision_and_xss_protection(): void
    {
        $payload = [
            'report_type' => 'general-journal',
            'filters' => ['organization_id' => $this->orgA->id, 'as_of_date' => '2026-03-31'],
            'summary' => ['entry_count' => 1, 'line_count' => 2, 'total_debit' => '95000000000000.75', 'total_credit' => '95000000000000.75', 'is_balanced' => true],
            'entries' => [
                [
                    'entry_date' => '2026-03-15',
                    'entry_number' => "=CMD|' /C calc'!A0",
                    'entry_type' => 'receipt',
                    'status' => 'posted',
                    'description' => 'Formula Injection Test',
                    'lines' => [
                        [
                            'account_code' => '1120',
                            'account_name' => '+SUM(1,2)',
                            'description' => '@HYPERLINK("http://evil.local")',
                            'debit' => '95000000000000.75',
                            'credit' => '0.00',
                        ],
                        [
                            'account_code' => '4100',
                            'account_name' => '-2+3',
                            'description' => "<script>alert('xss')</script><img src=x onerror=alert(1)>",
                            'debit' => '0.00',
                            'credit' => '95000000000000.75',
                        ],
                    ],
                ],
            ],
        ];

        $formatted = app(OfficialTabularReportFormatter::class)->format(ReportType::GENERAL_JOURNAL, $payload);
        $xlsxBin = app(ExcelReportExporter::class)->export($formatted);

        $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'adv-p11-'.uniqid().'.xlsx';
        file_put_contents($tmp, $xlsxBin);
        $found95T = false;
        $sanitizedCells = 0;

        try {
            $ss = IOFactory::load($tmp);
            $sheet = $ss->getActiveSheet();
            foreach ($sheet->getCoordinates() as $coord) {
                $cell = $sheet->getCell($coord);
                $this->assertFalse($cell->isFormula(), "Formula cell detected at {$coord}");
                $v = (string) $cell->getValue();
                if ($v === '95000000000000.75') {
                    $found95T = true;
                }
                if (str_starts_with($v, "'=") || str_starts_with($v, "'+") || str_starts_with($v, "'-") || str_starts_with($v, "'@")) {
                    $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
                    $sanitizedCells++;
                }
            }
            $ss->disconnectWorksheets();
        } finally {
            @unlink($tmp);
        }

        $this->assertTrue($found95T);
        $this->assertGreaterThanOrEqual(4, $sanitizedCells);

        // RSK-P19: Blade HTML escaped & Dompdf options disabled remote/php
        $html = view('reports.official', ['report' => $formatted, 'actorName' => '<b>Admin</b>'])->render();
        $this->assertStringNotContainsString("<script>alert('xss')</script>", $html);
        $this->assertStringNotContainsString('<b>Admin</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_rsk_p20_n_plus_one_query_count_remains_bounded_across_thirty_entries(): void
    {
        TenantContext::setTenantId((int) $this->orgA->id);

        for ($i = 1; $i <= 30; $i++) {
            $this->postEntry('2026-03-'.str_pad((string) min($i, 28), 2, '0', STR_PAD_LEFT), JournalEntry::TYPE_RECEIPT, "BULK-{$i}", "Transaksi {$i}", [
                ['account_id' => $this->acc1120->id, 'debit' => '100000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro308->id],
                ['account_id' => $this->acc4100->id, 'debit' => '0.00', 'credit' => '100000.00'],
            ]);
        }

        $filter = ReportFilterDTO::fromArray($this->orgA->id, ['fiscal_period_id' => $this->periodMar->id]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(GeneralJournalReportService::class)->generate($filter, $this->viewerA);
        $gjQueries = count(DB::getQueryLog());

        DB::flushQueryLog();
        app(GeneralLedgerReportService::class)->generate($filter, $this->viewerA);
        $glQueries = count(DB::getQueryLog());

        DB::flushQueryLog();
        app(ReportDrillDownService::class)->drillDown($filter, ReportDrillDownService::TARGET_ACCOUNT, $this->acc1120->id, $this->viewerA);
        $drillQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Must be O(1) batched queries (far below 30!)
        $this->assertLessThan(15, $gjQueries, "GeneralJournal executed {$gjQueries} queries for 30 entries (N+1 risk).");
        $this->assertLessThan(15, $glQueries, "GeneralLedger executed {$glQueries} queries for 30 entries (N+1 risk).");
        $this->assertLessThan(15, $drillQueries, "DrillDown executed {$drillQueries} queries for 30 entries (N+1 risk).");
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

    private function createUser(string $email, string $roleName, int $orgId, bool $isActive = true): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password123'),
            'organization_id' => $orgId,
            'is_active' => $isActive,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
