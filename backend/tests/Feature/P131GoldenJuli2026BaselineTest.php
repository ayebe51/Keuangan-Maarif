<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountMapping;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\TransactionCategory;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookBuilder;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookData;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Models\BillingType;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class P131GoldenJuli2026BaselineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed([
            RbacSeeder::class,
            OrganizationSeeder::class,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_golden_juli_2026_dataset_has_exact_bcmath_parity(): void
    {
        $opening = Juli2026GoldenWorkbookData::openingBalance();
        $summary = Juli2026GoldenWorkbookData::cashFlowAndEndingSummary();

        // 1. Opening AR sums
        $miPre = '0.00';
        foreach ($opening['receivables_pre_briva_mi'] as $item) {
            $miPre = bcadd($miPre, $item['amount'], 2);
        }
        $mtsPre = '0.00';
        foreach ($opening['receivables_pre_briva_mts'] as $item) {
            $mtsPre = bcadd($mtsPre, $item['amount'], 2);
        }
        $postAr = '0.00';
        foreach ($opening['receivables_post_briva'] as $item) {
            $postAr = bcadd($postAr, $item['amount'], 2);
        }

        $this->assertSame('58946500.00', $miPre);
        $this->assertSame('56519300.00', $mtsPre);
        $this->assertSame('115465800.00', bcadd($miPre, $mtsPre, 2));
        $this->assertSame('490937678.00', $postAr);
        $totalAr = bcadd(bcadd($miPre, $mtsPre, 2), $postAr, 2);
        $this->assertSame('606403478.00', $totalAr);

        // 2. Total Aktiva per 1 Juli 2026
        $totalAktiva = bcadd(
            bcadd($opening['cash'], $totalAr, 2),
            bcadd(
                $opening['bank_accounts']['1103']['balance'],
                bcadd(
                    $opening['bank_accounts']['1104']['balance'],
                    $opening['bank_accounts']['1105']['balance'],
                    2
                ),
                2
            ),
            2
        );
        $this->assertSame('2087794882.00', $totalAktiva);

        // 3. Bank sheet movements & ending balances
        $checkBank = function (string $open, array $rows, string $expDebit, string $expCredit, string $expEnd): void {
            $d = '0.00';
            $c = '0.00';
            $bal = $open;
            foreach ($rows as $row) {
                $d = bcadd($d, $row['debit'], 2);
                $c = bcadd($c, $row['credit'], 2);
                $bal = bcadd(bcsub($bal, $row['debit'], 2), $row['credit'], 2);
                $this->assertSame($row['balance'], $bal, "Running balance mismatch at row {$row['row']}");
            }
            $this->assertSame($expDebit, $d);
            $this->assertSame($expCredit, $c);
            $this->assertSame($expEnd, $bal);
        };

        $checkBank('101955926.20', Juli2026GoldenWorkbookData::giro308Rows(), '8251.00', '96255.00', '102043930.20');
        $checkBank('504040556.00', Juli2026GoldenWorkbookData::giro304Rows(), '250390800.00', '418728460.00', '672378216.00');
        $checkBank('806408954.80', Juli2026GoldenWorkbookData::tabungan538Rows(), '450080697.00', '138639984.00', '494968241.80');

        // 4. Cash Journal Vouchers (must be double-entry balanced and match Kas D/K)
        $kasIn = '50000000.00'; // includes row 468 Penarikan Tunai Rp50jt from Tabungan 538
        $kasOut = '0.00';
        foreach (Juli2026GoldenWorkbookData::cashJournalEntries() as $voucher) {
            $ld = '0.00';
            $lc = '0.00';
            foreach ($voucher['lines'] as $line) {
                $ld = bcadd($ld, $line['debit'], 2);
                $lc = bcadd($lc, $line['credit'], 2);
                if ($line['code'] === '1101') {
                    $kasIn = bcadd($kasIn, $line['debit'], 2);
                    $kasOut = bcadd($kasOut, $line['credit'], 2);
                }
            }
            $this->assertSame($ld, $lc, "Unbalanced cash voucher {$voucher['date']} {$voucher['memo']}");
        }
        $this->assertSame($summary['journal_recap']['kas_debit'], $kasIn);
        $this->assertSame($summary['journal_recap']['kas_credit'], $kasOut);
        $this->assertSame(
            $summary['ending_balance']['cash'],
            bcsub(bcadd($opening['cash'], $kasIn, 2), $kasOut, 2)
        );
    }

    public function test_golden_xlsx_fixture_contains_8_in_scope_sheets_only(): void
    {
        $tempPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'juli_2026_test_'.uniqid().'.xlsx';
        try {
            $builtPath = Juli2026GoldenWorkbookBuilder::buildToPath($tempPath);
            $this->assertFileExists($builtPath);

            $spreadsheet = IOFactory::load($builtPath);
            $names = $spreadsheet->getSheetNames();

            $this->assertCount(8, $names);
            $this->assertSame([
                'NERACA AWAL BULAN',
                'REKAP REK GIRO 308',
                'REKAP REK GIRO 304',
                'REKAP REK TABUNGAN 538',
                'JURNAL UMUM & REKAPITULASI',
                'NERACA AKHIR BULAN ',
                'LAP. ARUS KAS',
                'RINCIAN KAS RIIL ',
            ], $names);

            $this->assertSame(
                '102043930.20',
                number_format((float) $spreadsheet->getSheetByName('REKAP REK GIRO 308')->getCell('G13')->getCalculatedValue(), 2, '.', '')
            );
            $this->assertSame(
                '672378216.00',
                number_format((float) $spreadsheet->getSheetByName('REKAP REK GIRO 304')->getCell('G95')->getCalculatedValue(), 2, '.', '')
            );
            $this->assertSame(
                '494968241.80',
                number_format((float) $spreadsheet->getSheetByName('REKAP REK TABUNGAN 538')->getCell('G99')->getCalculatedValue(), 2, '.', '')
            );
        } finally {
            @unlink($tempPath);
        }
    }

    public function test_golden_juli_2026_baseline_seeder_is_idempotent_and_satisfies_coa_invariants(): void
    {
        $seeder = new GoldenJuli2026BaselineSeeder;
        $seeder->run();

        $org = Organization::firstOrFail();

        $accCount1 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->count();
        $mapCount1 = AccountMapping::withoutGlobalScopes()->where('organization_id', $org->id)->count();
        $cpCount1 = Counterparty::withoutGlobalScopes()->where('organization_id', $org->id)->count();
        $catCount1 = TransactionCategory::withoutGlobalScopes()->where('organization_id', $org->id)->count();
        $fundCount1 = Fund::withoutGlobalScopes()->where('organization_id', $org->id)->count();
        $btCount1 = BillingType::withoutGlobalScopes()->where('organization_id', $org->id)->count();

        // Re-run to verify strict idempotency
        $seeder->run();

        $this->assertSame($accCount1, Account::withoutGlobalScopes()->where('organization_id', $org->id)->count());
        $this->assertSame($mapCount1, AccountMapping::withoutGlobalScopes()->where('organization_id', $org->id)->count());
        $this->assertSame($cpCount1, Counterparty::withoutGlobalScopes()->where('organization_id', $org->id)->count());
        $this->assertSame($catCount1, TransactionCategory::withoutGlobalScopes()->where('organization_id', $org->id)->count());
        $this->assertSame($fundCount1, Fund::withoutGlobalScopes()->where('organization_id', $org->id)->count());
        $this->assertSame($btCount1, BillingType::withoutGlobalScopes()->where('organization_id', $org->id)->count());

        // Verify active fiscal period is 2026-07 (Juli 2026)
        $currentPeriod = FiscalPeriod::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('is_current', true)
            ->firstOrFail();
        $this->assertSame('2026-07', $currentPeriod->code);
        $this->assertSame('Juli 2026', $currentPeriod->name);
        $this->assertSame(FiscalPeriod::STATUS_OPEN, $currentPeriod->status);

        // Verify BankAccounts are linked cleanly to canonical COA 1110..1140
        $expectedBankCoa = [
            'KAS-TUNAI-01' => '1110',
            '0106-01-000308-30-8' => '1120',
            '0106-01-000304-30-0' => '1130',
            '0106-01-000538-53-8' => '1140',
        ];
        foreach ($expectedBankCoa as $accNum => $coaCode) {
            $bank = BankAccount::withoutGlobalScopes()
                ->where('organization_id', $org->id)
                ->where('account_number', $accNum)
                ->firstOrFail();
            $this->assertNotNull($bank->account_id);
            $this->assertSame($coaCode, $bank->account->code);
        }

        // Verify strict COA control isolation on Funds (never 2200 or 1210; always 21xx)
        $funds = Fund::withoutGlobalScopes()->where('organization_id', $org->id)->with('account')->get();
        $this->assertGreaterThanOrEqual(11, $funds->count());
        foreach ($funds as $fund) {
            $this->assertNotNull($fund->account);
            $this->assertStringStartsWith('21', $fund->account->code);
            $this->assertNotContains($fund->account->code, Fund::RESERVED_NON_FUND_ACCOUNT_CODES);
        }

        // Verify every BillingType maps receivable strictly to 1210
        $billingTypes = BillingType::withoutGlobalScopes()->where('organization_id', $org->id)->with('receivableAccount')->get();
        foreach ($billingTypes as $bt) {
            $this->assertSame('1210', $bt->receivableAccount->code);
        }

        // Verify all workbook legacy codes exist in AccountMapping
        foreach (Juli2026GoldenWorkbookData::legacyCodeMappings() as $map) {
            $exists = AccountMapping::withoutGlobalScopes()
                ->where('organization_id', $org->id)
                ->where('mapping_type', AccountMapping::TYPE_LEGACY_CODE)
                ->where('mapping_key', $map['legacy_code'])
                ->where('is_active', true)
                ->exists();
            $this->assertTrue($exists, "Missing active AccountMapping for legacy code {$map['legacy_code']}");
        }
    }
}
