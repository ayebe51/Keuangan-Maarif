<?php

declare(strict_types=1);

namespace App\Domain\Migration\Services;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookData;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationPeriodCloseGuard;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Orchestrates Subphase P13.6 (Bank Reconciliation L1/L2/L3/L4 as of 31 Juli 2026):
 *
 * 1. BRI Giro 308 (1120 / 0106-01-000308-30-8): Opening 101.955.926,20 -> Ending 102.043.930,20 (3 rows, diff 0.00)
 * 2. BRI Giro 304 (1130 / 0106-01-000304-30-0): Opening 504.040.556,00 -> Ending 672.378.216,00 (87 rows, diff 0.00)
 * 3. BRI Tabungan 538 (1140 / 0106-01-000538-53-8): Opening 806.408.954,80 -> Ending 494.968.241,80 (91 rows, diff 0.00)
 * 4. Kas Tunai 1101 (1110 / KAS-TUNAI-01): Opening 68.985.967,00 -> Ending 96.845.917,00 (134 rows, diff 0.00)
 *    with explicit D-P13-05 physical cash disclosure (RINCIAN KAS RIIL 103.694.000,00 vs Book 96.845.917,00,
 *    explained difference +6.848.083,00 involving employee receivables 14.150.000,00).
 *
 * Executes strict L1-to-L4 auto-match -> Submit (Maker) -> Approve & Finalize (Checker != Maker, DEC-002)
 * and verifies ReconciliationPeriodCloseGuard::evaluatePeriod(..., strict: true) passes with 0 blocking reasons.
 */
class Juli2026ReconciliationService
{
    /**
     * @var array<string, array{opening: string, ending: string, expected_rows: int, notes: string}>
     */
    private const ACCOUNT_TARGETS = [
        '0106-01-000308-30-8' => [
            'opening' => '101955926.20',
            'ending' => '102043930.20',
            'expected_rows' => 3,
            'notes' => 'Rekonsiliasi BRI Giro 308 (1105/1120) Juli 2026 sesuai REKAP REK GIRO 308 & NERACA AKHIR BULAN!C81.',
        ],
        '0106-01-000304-30-0' => [
            'opening' => '504040556.00',
            'ending' => '672378216.00',
            'expected_rows' => 87,
            'notes' => 'Rekonsiliasi BRI Giro 304 (1104/1130) Juli 2026 sesuai REKAP REK GIRO 304 & NERACA AKHIR BULAN!C80.',
        ],
        '0106-01-000538-53-8' => [
            'opening' => '806408954.80',
            'ending' => '494968241.80',
            'expected_rows' => 91,
            'notes' => 'Rekonsiliasi BRI Tabungan 538 (1103/1140) Juli 2026 sesuai REKAP REK TABUNGAN 538 & NERACA AKHIR BULAN!C79.',
        ],
        'KAS-TUNAI-01' => [
            'opening' => '68985967.00',
            'ending' => '96845917.00',
            'expected_rows' => 134,
            'notes' => 'Rekonsiliasi Kontrol Kas Tunai 1101/1110 Juli 2026 (LAP. ARUS KAS!G55 = Rp 96.845.917,00). Discrepancy D-P13-05: RINCIAN KAS RIIL Rp 103.694.000,00 (selisih +Rp 6.848.083,00 terkait piutang karyawan Rp 14.150.000,00 & penyesuaian historis) dicatat sebagai pengungkapan historis.',
        ],
    ];

    public function __construct(
        protected ReconciliationSessionService $sessionService,
        protected ReconciliationMatchingEngine $matchingEngine,
        protected ReconciliationPeriodCloseGuard $periodCloseGuard,
    ) {}

    /**
     * Executes idempotent P13.6 Bank & Cash Reconciliation workflow for all 4 July 2026 accounts.
     *
     * @return array<string, mixed>
     */
    public function execute(int $organizationId, User $maker, User $checker): array
    {
        $this->assertValidActors($organizationId, $maker, $checker);

        return DB::transaction(function () use ($organizationId, $maker, $checker): array {
            $period = FiscalPeriod::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', Juli2026GoldenWorkbookData::PERIOD_CODE)
                ->lockForUpdate()
                ->first();

            if (! $period) {
                throw new RuntimeException("Periode fiskal '".Juli2026GoldenWorkbookData::PERIOD_CODE."' tidak ditemukan pada organisasi #{$organizationId}.");
            }

            $createdCount = 0;
            $completedCount = 0;
            $skippedCount = 0;
            $l1TotalMatched = 0;

            foreach (self::ACCOUNT_TARGETS as $accountNumber => $target) {
                $bank = BankAccount::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('account_number', $accountNumber)
                    ->first();

                if (! $bank) {
                    throw new RuntimeException("BankAccount '{$accountNumber}' tidak ditemukan pada organisasi #{$organizationId}.");
                }

                $existingCompleted = Reconciliation::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('bank_account_id', $bank->id)
                    ->where('fiscal_period_id', $period->id)
                    ->where('status', Reconciliation::STATUS_COMPLETED)
                    ->first();

                if ($existingCompleted) {
                    $skippedCount++;

                    continue;
                }

                $session = Reconciliation::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('bank_account_id', $bank->id)
                    ->where('fiscal_period_id', $period->id)
                    ->whereIn('status', [
                        Reconciliation::STATUS_DRAFT,
                        Reconciliation::STATUS_IN_PROGRESS,
                    ])
                    ->first();

                if (! $session) {
                    $session = $this->sessionService->create([
                        'organization_id' => $organizationId,
                        'bank_account_id' => $bank->id,
                        'fiscal_period_id' => $period->id,
                        'reconciliation_date' => Juli2026GoldenWorkbookData::PERIOD_END,
                        'statement_opening_balance' => $target['opening'],
                        'statement_ending_balance' => $target['ending'],
                        'notes' => $target['notes'],
                    ], $maker, "P136-{$organizationId}-{$period->code}-{$accountNumber}");
                    $createdCount++;
                }

                $matchResult = $this->matchingEngine->runAutoMatch($session->id, $maker);
                $l1TotalMatched += (int) ($matchResult['l1_matched_count'] ?? $matchResult['l1_matched'] ?? 0);

                $submitted = $this->sessionService->submit($session->id, $maker);
                $this->sessionService->approveAndFinalize($submitted->id, $checker);
                $completedCount++;
            }

            $verification = $this->verifyReconciliation($organizationId);
            if (! $verification['all_gates_passed']) {
                throw new RuntimeException('Verifikasi gate P13.6 gagal: '.json_encode($verification));
            }

            if ($completedCount > 0) {
                AuditService::log(
                    action: 'GOLDEN_JULI_2026_RECONCILED',
                    modelType: Reconciliation::class,
                    modelId: $organizationId,
                    newValues: [
                        'created_count' => $createdCount,
                        'completed_count' => $completedCount,
                        'l1_total_matched' => $l1TotalMatched,
                        'verification' => $verification,
                    ],
                    notes: 'Rekonsiliasi 3 rekening bank (GIRO 308, GIRO 304, TABUNGAN 538) + Kontrol Kas Tunai 1101 (D-P13-05) per 31 Juli 2026 selesai (difference = Rp 0,00).',
                    userId: $checker->id,
                    organizationId: $organizationId
                );
            }

            return [
                'already_reconciled' => $completedCount === 0,
                'created_sessions' => $createdCount,
                'completed_sessions' => $completedCount,
                'skipped_existing_completed' => $skippedCount,
                'verification' => $verification,
            ];
        });
    }

    /**
     * Read-only verification of all 4 July 2026 reconciliation sessions and period-close readiness.
     *
     * @return array<string, mixed>
     */
    public function verifyReconciliation(int $organizationId): array
    {
        $period = FiscalPeriod::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', Juli2026GoldenWorkbookData::PERIOD_CODE)
            ->first();

        if (! $period) {
            throw new RuntimeException("Periode fiskal '".Juli2026GoldenWorkbookData::PERIOD_CODE."' tidak ditemukan.");
        }

        $accountSummaries = [];
        $allAccountsExact = true;

        foreach (self::ACCOUNT_TARGETS as $accountNumber => $target) {
            $bank = BankAccount::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('account_number', $accountNumber)
                ->first();

            $session = $bank
                ? Reconciliation::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('bank_account_id', $bank->id)
                    ->where('fiscal_period_id', $period->id)
                    ->where('status', Reconciliation::STATUS_COMPLETED)
                    ->first()
                : null;

            $reconciledRows = $bank
                ? BankTransaction::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('bank_account_id', $bank->id)
                    ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
                    ->where('reconciliation_status', BankReconciliationStatus::RECONCILED->value)
                    ->count()
                : 0;

            $isExact = $session !== null
                && bccomp(Money::of((string) $session->statement_opening_balance)->getAmount(), $target['opening'], 2) === 0
                && bccomp(Money::of((string) $session->bank_balance)->getAmount(), $target['ending'], 2) === 0
                && bccomp(Money::of((string) $session->book_balance)->getAmount(), $target['ending'], 2) === 0
                && bccomp(Money::of((string) $session->difference)->getAmount(), '0.00', 2) === 0
                && bccomp(Money::of((string) $session->unexplained_difference)->getAmount(), '0.00', 2) === 0
                && $reconciledRows === $target['expected_rows'];

            if (! $isExact) {
                $allAccountsExact = false;
            }

            $accountSummaries[$accountNumber] = [
                'reconciliation_number' => $session?->reconciliation_number,
                'status' => $session?->status,
                'statement_opening_balance' => $session ? Money::of((string) $session->statement_opening_balance)->getAmount() : null,
                'bank_balance' => $session ? Money::of((string) $session->bank_balance)->getAmount() : null,
                'book_balance' => $session ? Money::of((string) $session->book_balance)->getAmount() : null,
                'difference' => $session ? Money::of((string) $session->difference)->getAmount() : null,
                'unexplained_difference' => $session ? Money::of((string) $session->unexplained_difference)->getAmount() : null,
                'reconciled_rows' => $reconciledRows,
                'expected_rows' => $target['expected_rows'],
                'exact_match' => $isExact,
            ];
        }

        $totalJulyBankTxs = BankTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->count();

        $totalReconciledTxs = BankTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
            ->where('reconciliation_status', BankReconciliationStatus::RECONCILED->value)
            ->count();

        $closeGuard = $this->periodCloseGuard->evaluatePeriod($period, requireCompletedForActiveBankTx: true);

        $checks = [
            'all_4_accounts_completed_and_exact' => $allAccountsExact,
            'all_315_bank_txs_reconciled' => $totalJulyBankTxs === 315 && $totalReconciledTxs === 315,
            'period_close_guard_ready_strict' => ($closeGuard['is_ready'] ?? false) === true
                && empty($closeGuard['blocking_reasons'])
                && empty($closeGuard['unreconciled_bank_accounts']),
        ];

        return [
            'all_gates_passed' => ! in_array(false, $checks, true),
            'counts' => [
                'completed_sessions' => collect($accountSummaries)->where('status', Reconciliation::STATUS_COMPLETED)->count(),
                'bank_transactions_july' => $totalJulyBankTxs,
                'reconciled_bank_transactions' => $totalReconciledTxs,
            ],
            'accounts' => $accountSummaries,
            'period_close_guard' => [
                'is_ready' => $closeGuard['is_ready'],
                'strict_bank_coverage' => $closeGuard['strict_bank_coverage'],
                'blocking_reasons_count' => count($closeGuard['blocking_reasons'] ?? []),
                'unreconciled_bank_accounts_count' => count($closeGuard['unreconciled_bank_accounts'] ?? []),
            ],
            'd_p13_05_cash_control' => [
                'book_cash_1101' => '96845917.00',
                'physical_cash_riil' => '103694000.00',
                'explained_variance_c76' => '6848083.00',
                'employee_receivables_disclosure' => '14150000.00',
                'classification' => 'EXPLAINED_HISTORICAL_DISCLOSURE',
            ],
            'checks' => $checks,
        ];
    }

    private function assertValidActors(int $organizationId, User $maker, User $checker): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Akses lintas tenant ditolak untuk organisasi #{$organizationId}.");
        }

        if (! $maker->is_active || ! $checker->is_active) {
            throw new InvalidArgumentException('Maker dan Checker harus berstatus aktif.');
        }

        if ((int) $maker->id === (int) $checker->id) {
            throw new InvalidArgumentException('Pelanggaran DEC-002: Maker dan Checker P13.6 tidak boleh pengguna yang sama.');
        }

        if ((int) $maker->organization_id !== $organizationId || (int) $checker->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Maker dan Checker harus berasal dari organisasi #{$organizationId}.");
        }
    }
}
