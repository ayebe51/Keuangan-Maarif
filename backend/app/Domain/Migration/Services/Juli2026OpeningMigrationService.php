<?php

declare(strict_types=1);

namespace App\Domain\Migration\Services;

use App\Domain\Accounting\Exceptions\OpeningBalanceConfigurationException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Models\OpeningBalanceSource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\OpeningBalanceService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookData;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Orchestrates Subphase P13.2 (Golden Migration Juli 2026 — Per 1 Juli 2026):
 * 1. Cash & Bank Opening Balances via OpeningBalanceService (1110..1140 -> Rp 1.481.391.404,00)
 * 2. Opening Receivables via InvoiceService + ReceivableSubledgerService (1210 -> Rp 606.403.478,00 across 74 documents)
 * 3. Opening Funds via FundAllocationService (2110..2150 -> Rp 2.160.741.932,00 across 11 Funds)
 * 4. Official D-P13-01 Equity 3100 Reconciliation (-Rp 72.947.050,00) & D-P13-03 check (1315 = Rp 0,00)
 * 5. Subledger-to-GL Reconciliation Gates (1210 & 21xx = Rp 0,00 variance)
 *
 * Strictly zero direct SQL journal_lines mutations and zero float casts (BCMath only).
 */
class Juli2026OpeningMigrationService
{
    public const EFFECTIVE_DATE = '2026-07-01';

    public const HISTORICAL_DUE_DATE = '2026-06-30';

    public const OBS_MARKER_PREFIX = 'P13_2_JULI_2026_OBS:';

    public const AR_MARKER_PREFIX = '[P13.2-AR:';

    public const FUND_MARKER_PREFIX = 'P13.2-FND-';

    public function __construct(
        protected FiscalPeriodService $fiscalPeriodService,
        protected OpeningBalanceService $openingBalanceService,
        protected InvoiceService $invoiceService,
        protected FundAllocationService $fundAllocationService,
        protected SubledgerGlReconciliationService $receivableReconciliationService,
        protected FundGlReconciliationService $fundReconciliationService,
    ) {}

    /**
     * Executes idempotent Opening Balance migration per 1 Juli 2026 for an organization.
     *
     * @return array<string, mixed>
     */
    public function migrate(int $organizationId, User $maker, User $checker): array
    {
        $this->assertValidActors($organizationId, $maker, $checker);

        $period = $this->fiscalPeriodService->ensureDateInOpenPeriod(self::EFFECTIVE_DATE, $organizationId);
        if ($period->code !== Juli2026GoldenWorkbookData::PERIOD_CODE) {
            throw new OpeningBalanceConfigurationException(
                'Periode aktif untuk tanggal '.self::EFFECTIVE_DATE." adalah '{$period->code}', diharapkan '".Juli2026GoldenWorkbookData::PERIOD_CODE."'."
            );
        }

        return DB::transaction(function () use ($organizationId, $maker, $checker): array {
            // 1. Cash & Bank Opening Balances (Rp 1.481.391.404,00)
            $cashBankResult = $this->migrateCashAndBank($organizationId, $maker, $checker);

            // 2. Opening Receivables (Rp 606.403.478,00 across 74 documents)
            $receivableResult = $this->migrateOpeningReceivables($organizationId, $maker, $checker);

            // 3. Opening Funds (Rp 2.160.741.932,00 across 11 canonical funds on 2110..2150)
            $fundResult = $this->migrateOpeningFunds($organizationId, $maker, $checker);

            // 4. Verify Subledger-to-GL parity + GL Equity 3100 balance (D-P13-01)
            $verification = $this->verifyOpeningPosition($organizationId, $checker);

            if (! $verification['all_gates_passed']) {
                throw new RuntimeException(
                    'Verifikasi gate P13.2 gagal setelah migrasi saldo awal 1 Juli 2026: '.json_encode($verification)
                );
            }

            $didMutate = $cashBankResult['created_count'] > 0
                || $receivableResult['created_count'] > 0
                || $fundResult['created_count'] > 0;

            if ($didMutate) {
                AuditService::log(
                    action: 'GOLDEN_JULI_2026_OPENING_MIGRATED',
                    modelType: Account::class,
                    modelId: $organizationId,
                    newValues: [
                        'effective_date' => self::EFFECTIVE_DATE,
                        'cash_and_bank' => $cashBankResult,
                        'receivables' => $receivableResult,
                        'funds' => $fundResult,
                        'verification' => $verification,
                        'decisions' => [
                            'D-P13-01' => 'E9:E24 (Rp 72.947.050,00) diakui penuh ke Fund Subledger 2150; Ekuitas Saldo Awal 3100 tercatat neto Debet Rp 72.947.050,00.',
                            'D-P13-03' => 'Kode 1315 tidak memiliki saldo awal di NERACA AWAL BULAN (Opening AR 1315 = Rp 0,00).',
                        ],
                    ],
                    notes: 'Migrasi Saldo Awal Resmi Juli 2026 (P13.2) selesai dan terverifikasi seimbang pada GL, AR Subledger (1210), dan Fund Subledger (21xx).',
                    userId: $checker->id,
                    organizationId: $organizationId
                );
            }

            return [
                'already_migrated' => ! $didMutate,
                'effective_date' => self::EFFECTIVE_DATE,
                'cash_and_bank' => $cashBankResult,
                'receivables' => $receivableResult,
                'funds' => $fundResult,
                'verification' => $verification,
            ];
        });
    }

    /**
     * Read-only verification of all P13.2 accounting gates as of 2026-07-01.
     *
     * @return array<string, mixed>
     */
    public function verifyOpeningPosition(int $organizationId, ?User $actor = null): array
    {
        $arRecon = $this->receivableReconciliationService->reconcile($organizationId, self::EFFECTIVE_DATE, $actor);
        $fundRecon = $this->fundReconciliationService->reconcile($organizationId, self::EFFECTIVE_DATE, $actor);

        $glBalances = $this->computeGlOpeningBalances($organizationId);
        $expected = Juli2026GoldenWorkbookData::openingBalance();

        $totalAssets = bcadd(
            bcadd($glBalances['1110'], $glBalances['1120'], 2),
            bcadd(
                bcadd($glBalances['1130'], $glBalances['1140'], 2),
                $glBalances['1210'],
                2
            ),
            2
        );

        $totalFundLiabilities = bcadd(
            bcadd($glBalances['2110'], $glBalances['2120'], 2),
            bcadd(
                $glBalances['2130'],
                bcadd($glBalances['2140'], $glBalances['2150'], 2),
                2
            ),
            2
        );

        // Equity 3100 normal credit balance = Credit - Debit (expected = -72947050.00 per D-P13-01)
        $equity3100CreditNet = $glBalances['3100_credit_net'];
        $totalPasivaPlusEquity = bcadd($totalFundLiabilities, $equity3100CreditNet, 2);

        $openingCashMatch = bccomp($glBalances['1110'], $expected['cash'], 2) === 0;
        $openingTab538Match = bccomp($glBalances['1140'], $expected['bank_accounts']['1103']['balance'], 2) === 0;
        $openingGiro304Match = bccomp($glBalances['1130'], $expected['bank_accounts']['1104']['balance'], 2) === 0;
        $openingGiro308Match = bccomp($glBalances['1120'], $expected['bank_accounts']['1105']['balance'], 2) === 0;
        $openingArMatch = bccomp($glBalances['1210'], $expected['excel_totals']['total_receivables'], 2) === 0;
        $openingFundsMatch = bccomp($totalFundLiabilities, $expected['excel_totals']['full_allocations_sum'], 2) === 0;
        $dP1301EquityMatch = bccomp($equity3100CreditNet, '-'.$expected['excel_totals']['d_p13_01_omitted_e9_to_e24'], 2) === 0;
        $accountingEquationBalanced = bccomp($totalAssets, $totalPasivaPlusEquity, 2) === 0
            && bccomp($totalAssets, $expected['excel_totals']['total_aktiva'], 2) === 0;

        $arBalanced = ($arRecon['receivable_reconciliation']['is_balanced'] ?? false) === true;
        $fundBalanced = ($fundRecon['summary']['is_balanced'] ?? false) === true;
        $zero2200OrRevenue = bccomp($glBalances['2200'], '0.00', 2) === 0
            && bccomp($glBalances['4xxx'], '0.00', 2) === 0;

        $allPassed = $openingCashMatch
            && $openingTab538Match
            && $openingGiro304Match
            && $openingGiro308Match
            && $openingArMatch
            && $openingFundsMatch
            && $dP1301EquityMatch
            && $accountingEquationBalanced
            && $arBalanced
            && $fundBalanced
            && $zero2200OrRevenue;

        return [
            'all_gates_passed' => $allPassed,
            'gl_balances' => $glBalances,
            'total_assets' => $totalAssets,
            'total_fund_liabilities' => $totalFundLiabilities,
            'equity_3100_credit_net' => $equity3100CreditNet,
            'total_pasiva_plus_equity' => $totalPasivaPlusEquity,
            'ar_reconciliation_status' => $arRecon['reconciliation_status'] ?? null,
            'fund_reconciliation_status' => $fundRecon['reconciliation_status'] ?? null,
            'checks' => [
                'cash_1110' => $openingCashMatch,
                'tabungan_538_1140' => $openingTab538Match,
                'giro_304_1130' => $openingGiro304Match,
                'giro_308_1120' => $openingGiro308Match,
                'receivables_1210' => $openingArMatch,
                'funds_21xx' => $openingFundsMatch,
                'd_p13_01_equity_3100' => $dP1301EquityMatch,
                'accounting_equation_balanced' => $accountingEquationBalanced,
                'ar_subledger_tie_out' => $arBalanced,
                'fund_subledger_tie_out' => $fundBalanced,
                'zero_unintended_2200_or_revenue' => $zero2200OrRevenue,
            ],
        ];
    }

    /**
     * Builds the canonical 74 Opening Receivable specifications (exact sum = Rp 606.403.478,00),
     * decomposing active July 2026 paying cohorts (1314, 1316, 1317) into school-level slices +
     * aggregate residual cohort invoices for P13.4 Anti-Lapping compatibility.
     *
     * @return list<array{key: string, legacy_code: string, billing_type_code: string, counterparty_code: string, billing_period: string, label: string, amount: string}>
     */
    public static function openingReceivableSpecs(): array
    {
        $opening = Juli2026GoldenWorkbookData::openingBalance();
        $specs = [];

        foreach ($opening['receivables_pre_briva_mi'] as $item) {
            $specs[] = [
                'key' => 'PRE-MI-R'.$item['row'].'-'.$item['legacy_code'],
                'legacy_code' => $item['legacy_code'],
                'billing_type_code' => 'AR_HIST_PRE_BRIVA',
                'counterparty_code' => 'SCH-COHORT-LPM',
                'billing_period' => 'OP-PRE-'.$item['legacy_code'],
                'label' => $item['label'],
                'amount' => $item['amount'],
            ];
        }

        foreach ($opening['receivables_pre_briva_mts'] as $item) {
            $specs[] = [
                'key' => 'PRE-MTS-R'.$item['row'].'-'.$item['legacy_code'],
                'legacy_code' => $item['legacy_code'],
                'billing_type_code' => 'AR_HIST_PRE_BRIVA',
                'counterparty_code' => 'SCH-COHORT-LPM',
                'billing_period' => 'OP-PRE-MTS-'.$item['legacy_code'],
                'label' => $item['label'],
                'amount' => $item['amount'],
            ];
        }

        $slicedCohorts = [
            '1314' => [
                'billing_type_code' => 'AR_1314_MODUL2_2526',
                'slices' => [
                    ['suffix' => 'MI-WDK02', 'counterparty_code' => 'MI-WIDARAPAYUNG-K02', 'amount' => '4960500.00', 'note' => "MI Ma'arif NU 02 Widarapayung Kulon"],
                    ['suffix' => 'MI-KUNANTA', 'counterparty_code' => 'MI-KUN-ANTA', 'amount' => '2776500.00', 'note' => 'MI Kun Anta Cilongkrang'],
                    ['suffix' => 'MI-PANISIHAN', 'counterparty_code' => 'MI-PANISIHAN-01', 'amount' => '4533000.00', 'note' => "MI Ma'arif NU 01 Panisihan"],
                    ['suffix' => 'MI-KUNCI', 'counterparty_code' => 'MI-KUNCI-ISL', 'amount' => '6872000.00', 'note' => 'MI Islamiyah Kunci (2 termin)'],
                    ['suffix' => 'MI-ELBAYAN', 'counterparty_code' => 'MI-PADANGSARI-ELB', 'amount' => '5000000.00', 'note' => 'MI PP El Bayan Padangsari'],
                    ['suffix' => 'MI-PUCUNG09', 'counterparty_code' => 'MI-PUCUNG-LOR-09', 'amount' => '7375500.00', 'note' => "MI Ma'arif 09 Pucung Lor"],
                    ['suffix' => 'MI-JERUKLEGI02', 'counterparty_code' => 'MI-JERUKLEGI-WT02', 'amount' => '2538000.00', 'note' => "MI Ma'arif 02 Jeruklegi Wetan"],
                    ['suffix' => 'MI-SALEBU02', 'counterparty_code' => 'MI-SALEBU-02', 'amount' => '2582500.00', 'note' => "MI Ma'arif 02 Salebu"],
                ],
            ],
            '1316' => [
                'billing_type_code' => 'AR_1316_PAT_UM_2526',
                'slices' => [
                    ['suffix' => 'MI-WDW', 'counterparty_code' => 'MI-WIDARAPAYUNG-W', 'amount' => '775500.00', 'note' => 'MI Al Kholidiyah Widarapayung Wetan'],
                    ['suffix' => 'MI-WDK02', 'counterparty_code' => 'MI-WIDARAPAYUNG-K02', 'amount' => '564000.00', 'note' => "MI Ma'arif NU 02 Widarapayung Kulon"],
                    ['suffix' => 'MI-KROYA', 'counterparty_code' => 'MI-KROYA-ISL', 'amount' => '1081000.00', 'note' => 'MI Islamiyah Kroya'],
                    ['suffix' => 'MI-PUCUNG09', 'counterparty_code' => 'MI-PUCUNG-LOR-09', 'amount' => '681500.00', 'note' => "MI Ma'arif 09 Pucung Lor"],
                    ['suffix' => 'MI-JERUKLEGI02', 'counterparty_code' => 'MI-JERUKLEGI-WT02', 'amount' => '376000.00', 'note' => "MI Ma'arif 02 Jeruklegi Wetan"],
                    ['suffix' => 'MI-SALEBU01', 'counterparty_code' => 'MI-SALEBU-01', 'amount' => '775500.00', 'note' => "MI Ma'arif 01 Salebu"],
                ],
            ],
            '1317' => [
                'billing_type_code' => 'AR_1317_PAT15_2526',
                'slices' => [
                    ['suffix' => 'MI-SIDAURIP', 'counterparty_code' => 'MI-SIDAURIP-01', 'amount' => '2755400.00', 'note' => "MI Ma'arif NU 01 Sidaurip"],
                    ['suffix' => 'MI-WDW', 'counterparty_code' => 'MI-WIDARAPAYUNG-W', 'amount' => '3450300.00', 'note' => 'MI Al Kholidiyah Widarapayung Wetan'],
                    ['suffix' => 'MI-WDK02', 'counterparty_code' => 'MI-WIDARAPAYUNG-K02', 'amount' => '2241500.00', 'note' => "MI Ma'arif NU 02 Widarapayung Kulon"],
                    ['suffix' => 'MI-KUNANTA', 'counterparty_code' => 'MI-KUN-ANTA', 'amount' => '1388400.00', 'note' => 'MI Kun Anta Cilongkrang'],
                    ['suffix' => 'MI-WELAHAN', 'counterparty_code' => 'MI-WELAHAN-WT', 'amount' => '9714000.00', 'note' => 'MI Ya Bakii Welahan Wetan'],
                    ['suffix' => 'MI-KROYA', 'counterparty_code' => 'MI-KROYA-ISL', 'amount' => '3942900.00', 'note' => 'MI Islamiyah Kroya'],
                    ['suffix' => 'MI-GENTASARI04', 'counterparty_code' => 'MI-GENTASARI-04', 'amount' => '7110400.00', 'note' => "MI Ma'arif NU 04 Gentasari"],
                    ['suffix' => 'MI-PUCUNG09', 'counterparty_code' => 'MI-PUCUNG-LOR-09', 'amount' => '3378400.00', 'note' => "MI Ma'arif 09 Pucung Lor"],
                    ['suffix' => 'MI-JERUKLEGI02', 'counterparty_code' => 'MI-JERUKLEGI-WT02', 'amount' => '1143900.00', 'note' => "MI Ma'arif 02 Jeruklegi Wetan"],
                ],
            ],
        ];

        foreach ($opening['receivables_post_briva'] as $item) {
            $code = $item['legacy_code'];
            if (! isset($slicedCohorts[$code])) {
                $specs[] = [
                    'key' => 'POST-R'.$item['row'].'-'.$code,
                    'legacy_code' => $code,
                    'billing_type_code' => 'AR_HIST_POST_BRIVA',
                    'counterparty_code' => 'SCH-COHORT-LPM',
                    'billing_period' => 'OP-POST-'.$code,
                    'label' => $item['label'],
                    'amount' => $item['amount'],
                ];

                continue;
            }

            $cfg = $slicedCohorts[$code];
            $allocatedToSchools = '0.00';
            foreach ($cfg['slices'] as $slice) {
                $allocatedToSchools = bcadd($allocatedToSchools, $slice['amount'], 2);
                $specs[] = [
                    'key' => 'POST-'.$code.'-'.$slice['suffix'],
                    'legacy_code' => $code,
                    'billing_type_code' => $cfg['billing_type_code'],
                    'counterparty_code' => $slice['counterparty_code'],
                    'billing_period' => 'OP-'.$code,
                    'label' => "{$item['label']} — {$slice['note']}",
                    'amount' => $slice['amount'],
                ];
            }

            $remainder = bcsub($item['amount'], $allocatedToSchools, 2);
            if (bccomp($remainder, '0.00', 2) <= 0) {
                throw new RuntimeException("Residual saldo awal piutang kode {$code} harus positif, hasil: {$remainder}");
            }

            $specs[] = [
                'key' => 'POST-'.$code.'-COHORT',
                'legacy_code' => $code,
                'billing_type_code' => $cfg['billing_type_code'],
                'counterparty_code' => 'SCH-COHORT-LPM',
                'billing_period' => 'OP-'.$code,
                'label' => "{$item['label']} — Sisa Kolektif Madrasah",
                'amount' => $remainder,
            ];
        }

        return $specs;
    }

    /**
     * Returns canonical Opening Fund allocation specs summing strictly to Rp 2.160.741.932,00.
     *
     * @return list<array{fund_code: string, amount: string, note: string}>
     */
    public static function openingFundSpecs(): array
    {
        return [
            ['fund_code' => 'FND-2204-ASAS24', 'amount' => '54126786.20', 'note' => 'Saldo awal Alokasi Ops PAS ASAS MI 2024/2025 (2204)'],
            ['fund_code' => 'FND-2206-MOD2-24', 'amount' => '48068760.00', 'note' => 'Saldo awal Alokasi Ops Modul II 2024/2025 (2206)'],
            ['fund_code' => 'FND-2210-PAT-24', 'amount' => '44468470.00', 'note' => 'Saldo awal Alokasi Ops PAT MI 2024/2025 (2210)'],
            ['fund_code' => 'FND-2211-MOD1-25', 'amount' => '22566242.00', 'note' => 'Saldo awal Alokasi Ops Modul I 2025/2026 (2211)'],
            ['fund_code' => 'FND-2214-ASAS-25', 'amount' => '200213118.00', 'note' => 'Saldo awal Alokasi Ops ASAS MI 2025/2026 (2214)'],
            ['fund_code' => 'FND-2215-SK-2025', 'amount' => '64862500.00', 'note' => 'Saldo awal Alokasi Ops SK 2025 (2215)'],
            ['fund_code' => 'FND-2216-MOD2-25', 'amount' => '443581250.00', 'note' => 'Saldo awal Alokasi Ops Modul II 2025/2026 (2216)'],
            ['fund_code' => 'FND-2217-LKS2-25', 'amount' => '9000000.00', 'note' => 'Saldo awal Alokasi Ops LKS Ke-NU-an II MTs 2025/2026 (2217)'],
            ['fund_code' => 'FND-2218-PATUM-25', 'amount' => '17232412.00', 'note' => 'Saldo awal Alokasi Ops PAT & UM ke-NU-an MI 2025/2026 (2218)'],
            ['fund_code' => 'FND-2220-PAT15-25', 'amount' => '233793700.00', 'note' => 'Saldo awal Alokasi Ops PAT MI kls 1-5 2025/2026 (2220)'],
            ['fund_code' => 'FND-HIST-BRIVA', 'amount' => '1022828693.80', 'note' => 'Saldo awal Akumulasi Alokasi Ops Historis 2016-2025 incl. E9:E24 (D-P13-01)'],
        ];
    }

    /**
     * @return array{created_count: int, skipped_count: int, total_amount: string}
     */
    private function migrateCashAndBank(int $organizationId, User $maker, User $checker): array
    {
        $opening = Juli2026GoldenWorkbookData::openingBalance();
        $streams = [
            [
                'account_number' => 'KAS-TUNAI-01',
                'amount' => $opening['cash'],
                'description' => 'Saldo Awal Kas Tunai (1101 -> 1110) per 1 Juli 2026',
            ],
            [
                'account_number' => '0106-01-000538-53-8',
                'amount' => $opening['bank_accounts']['1103']['balance'],
                'description' => 'Saldo Awal BRI Tabungan 538 (1103 -> 1140) per 1 Juli 2026',
            ],
            [
                'account_number' => '0106-01-000304-30-0',
                'amount' => $opening['bank_accounts']['1104']['balance'],
                'description' => 'Saldo Awal BRI Giro 304 (1104 -> 1130) per 1 Juli 2026',
            ],
            [
                'account_number' => '0106-01-000308-30-8',
                'amount' => $opening['bank_accounts']['1105']['balance'],
                'description' => 'Saldo Awal BRI Giro 308 (1105 -> 1120) per 1 Juli 2026',
            ],
        ];

        $created = 0;
        $skipped = 0;
        $total = '0.00';

        foreach ($streams as $item) {
            $bank = BankAccount::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('account_number', $item['account_number'])
                ->first();

            if (! $bank) {
                throw new OpeningBalanceConfigurationException(
                    "BankAccount '{$item['account_number']}' tidak ditemukan pada organisasi #{$organizationId}."
                );
            }

            $marker = self::OBS_MARKER_PREFIX.$item['account_number'];
            $existing = OpeningBalanceSource::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('fixture_note', $marker)
                ->first();

            if ($existing) {
                if (! $existing->isPosted()) {
                    $this->openingBalanceService->processToJournal($existing, $maker, $checker);
                    $created++;
                } else {
                    $skipped++;
                }
                $total = bcadd($total, (string) $existing->amount, 2);

                continue;
            }

            $source = $this->openingBalanceService->recordSource([
                'organization_id' => $organizationId,
                'bank_account_id' => $bank->id,
                'effective_date' => self::EFFECTIVE_DATE,
                'amount' => $item['amount'],
                'direction' => OpeningBalanceSource::DIRECTION_DEBIT,
                'description' => $item['description'],
                'is_fixture' => false,
                'fixture_note' => $marker,
            ], $maker);

            $this->openingBalanceService->processToJournal($source, $maker, $checker);
            $created++;
            $total = bcadd($total, $item['amount'], 2);
        }

        return [
            'created_count' => $created,
            'skipped_count' => $skipped,
            'total_amount' => $total,
        ];
    }

    /**
     * @return array{created_count: int, skipped_count: int, total_amount: string}
     */
    private function migrateOpeningReceivables(int $organizationId, User $maker, User $checker): array
    {
        $specs = self::openingReceivableSpecs();

        /** @var array<string, Counterparty> $counterparties */
        $counterparties = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->get()
            ->keyBy('code')
            ->all();

        /** @var array<string, BillingType> $billingTypes */
        $billingTypes = BillingType::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->get()
            ->keyBy('code')
            ->all();

        $created = 0;
        $skipped = 0;
        $total = '0.00';

        foreach ($specs as $spec) {
            $marker = self::AR_MARKER_PREFIX.$spec['key'].']';
            $existing = Receivable::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('description', 'LIKE', $marker.'%')
                ->first();

            if ($existing) {
                $skipped++;
                $total = bcadd($total, (string) $existing->original_amount, 2);

                continue;
            }

            $school = $counterparties[$spec['counterparty_code']] ?? null;
            if (! $school) {
                throw new OpeningBalanceConfigurationException(
                    "Counterparty sekolah '{$spec['counterparty_code']}' belum tersedia pada organisasi #{$organizationId}."
                );
            }

            $billingType = $billingTypes[$spec['billing_type_code']] ?? null;
            if (! $billingType) {
                throw new OpeningBalanceConfigurationException(
                    "BillingType '{$spec['billing_type_code']}' belum tersedia pada organisasi #{$organizationId}."
                );
            }

            $dto = new CreateInvoiceDTO(
                organizationId: $organizationId,
                counterpartyId: $school->id,
                bankAccountId: null,
                receivableType: ReceivableType::OPENING_BALANCE->value,
                billingPeriod: substr($spec['billing_period'], 0, 20),
                issueDate: self::EFFECTIVE_DATE,
                dueDate: self::HISTORICAL_DUE_DATE,
                description: "{$marker} {$spec['label']}",
                items: [
                    new InvoiceItemDTO(
                        billingTypeId: $billingType->id,
                        itemName: $spec['label'],
                        quantity: 1,
                        unitPrice: $spec['amount'],
                        tariffVersionId: null,
                        notes: "Saldo awal piutang kode legacy {$spec['legacy_code']} per 1 Juli 2026"
                    ),
                ],
                discountAmount: '0.00'
            );

            $draft = $this->invoiceService->createDraft($dto, $maker);
            $approved = $this->invoiceService->approve($draft, $checker);
            $this->invoiceService->issue($approved, $checker);

            $created++;
            $total = bcadd($total, $spec['amount'], 2);
        }

        return [
            'created_count' => $created,
            'skipped_count' => $skipped,
            'total_amount' => $total,
        ];
    }

    /**
     * @return array{created_count: int, skipped_count: int, total_amount: string}
     */
    private function migrateOpeningFunds(int $organizationId, User $maker, User $checker): array
    {
        $specs = self::openingFundSpecs();

        /** @var array<string, Fund> $funds */
        $funds = Fund::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->get()
            ->keyBy('code')
            ->all();

        $acc3100 = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', '3100')
            ->where('is_postable', true)
            ->first();

        if (! $acc3100) {
            throw new OpeningBalanceConfigurationException("Akun Ekuitas Saldo Awal (3100) tidak ditemukan untuk organisasi #{$organizationId}.");
        }

        $created = 0;
        $skipped = 0;
        $total = '0.00';

        foreach ($specs as $spec) {
            $fund = $funds[$spec['fund_code']] ?? null;
            if (! $fund) {
                throw new OpeningBalanceConfigurationException(
                    "Master Fund '{$spec['fund_code']}' belum tersedia pada organisasi #{$organizationId}."
                );
            }

            $marker = self::FUND_MARKER_PREFIX.$spec['fund_code'];
            $existing = FundAllocation::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('reference_document', $marker)
                ->where('status', '!=', FundAllocation::STATUS_CANCELLED)
                ->where('status', '!=', FundAllocation::STATUS_REVERSED)
                ->first();

            if ($existing) {
                if ($existing->status !== FundAllocation::STATUS_ACTIVE) {
                    if ($existing->status === FundAllocation::STATUS_DRAFT) {
                        $this->fundAllocationService->submit($existing->id, $maker);
                    }
                    $this->fundAllocationService->approveAndPost($existing->id, $checker, self::EFFECTIVE_DATE);
                    $created++;
                } else {
                    $skipped++;
                }
                $total = bcadd($total, (string) $existing->allocated_amount, 2);

                continue;
            }

            $draft = $this->fundAllocationService->createDraft([
                'organization_id' => $organizationId,
                'fund_id' => $fund->id,
                'allocation_date' => self::EFFECTIVE_DATE,
                'source_type' => FundAllocation::SOURCE_OPENING_BALANCE,
                'source_account_id' => $acc3100->id,
                'allocated_amount' => $spec['amount'],
                'reference_document' => $marker,
                'description' => $spec['note'],
            ], $maker);

            $this->fundAllocationService->submit($draft->id, $maker);
            $this->fundAllocationService->approveAndPost($draft->id, $checker, self::EFFECTIVE_DATE);

            $created++;
            $total = bcadd($total, $spec['amount'], 2);
        }

        return [
            'created_count' => $created,
            'skipped_count' => $skipped,
            'total_amount' => $total,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function computeGlOpeningBalances(int $organizationId): array
    {
        $rows = JournalLine::query()
            ->join('journal_entries as je', 'journal_lines.journal_entry_id', '=', 'je.id')
            ->join('accounts as acc', 'journal_lines.account_id', '=', 'acc.id')
            ->where('journal_lines.organization_id', $organizationId)
            ->where('je.organization_id', $organizationId)
            ->whereDate('je.entry_date', '<=', self::EFFECTIVE_DATE)
            ->whereIn('je.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->select([
                'acc.code as account_code',
                'journal_lines.debit as line_debit',
                'journal_lines.credit as line_credit',
            ])
            ->cursor();

        $totals = [];
        foreach ($rows as $row) {
            $code = (string) $row->account_code;
            $d = Money::of($row->line_debit ?? '0.00')->getAmount();
            $c = Money::of($row->line_credit ?? '0.00')->getAmount();

            if (! isset($totals[$code])) {
                $totals[$code] = ['debit' => '0.00', 'credit' => '0.00'];
            }

            $totals[$code]['debit'] = bcadd($totals[$code]['debit'], $d, 2);
            $totals[$code]['credit'] = bcadd($totals[$code]['credit'], $c, 2);
        }

        $byCode = [];
        $rev4xxx = '0.00';

        foreach ($totals as $code => $pair) {
            $d = $pair['debit'];
            $c = $pair['credit'];

            $byCode[$code] = [
                'debit_net' => bcsub($d, $c, 2),
                'credit_net' => bcsub($c, $d, 2),
            ];

            if (str_starts_with((string) $code, '4')) {
                $rev4xxx = bcadd($rev4xxx, bcsub($c, $d, 2), 2);
            }
        }

        return [
            '1110' => $byCode['1110']['debit_net'] ?? '0.00',
            '1120' => $byCode['1120']['debit_net'] ?? '0.00',
            '1130' => $byCode['1130']['debit_net'] ?? '0.00',
            '1140' => $byCode['1140']['debit_net'] ?? '0.00',
            '1210' => $byCode['1210']['debit_net'] ?? '0.00',
            '2110' => $byCode['2110']['credit_net'] ?? '0.00',
            '2120' => $byCode['2120']['credit_net'] ?? '0.00',
            '2130' => $byCode['2130']['credit_net'] ?? '0.00',
            '2140' => $byCode['2140']['credit_net'] ?? '0.00',
            '2150' => $byCode['2150']['credit_net'] ?? '0.00',
            '2200' => $byCode['2200']['credit_net'] ?? '0.00',
            '3100_credit_net' => $byCode['3100']['credit_net'] ?? '0.00',
            '4xxx' => $rev4xxx,
        ];
    }

    private function assertValidActors(int $organizationId, User $maker, User $checker): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                'Tenant aktif #'.TenantContext::getTenantId()." tidak cocok dengan organisasi target #{$organizationId}."
            );
        }

        if (! $maker->is_active || ! $checker->is_active) {
            throw new InvalidArgumentException('Maker dan Checker wajib berstatus aktif.');
        }

        if (! $maker->isSuperAdmin() && $maker->organization_id !== null && (int) $maker->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Maker User #{$maker->id} bukan milik organisasi #{$organizationId}.");
        }

        if (! $checker->isSuperAdmin() && $checker->organization_id !== null && (int) $checker->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Checker User #{$checker->id} bukan milik organisasi #{$organizationId}.");
        }

        if ((int) $maker->id === (int) $checker->id) {
            throw new InvalidArgumentException('Pelanggaran Segregation of Duties (DEC-002): Maker dan Checker tidak boleh sama.');
        }
    }
}
