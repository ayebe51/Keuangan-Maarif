<?php

declare(strict_types=1);

namespace App\Domain\Migration\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Enums\BankImportStatus;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Exceptions\DuplicateImportException;
use App\Domain\Bank\Exceptions\InvalidBankStatementFormatException;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Bank\Services\BankImportService;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookData;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;

/**
 * Orchestrates Subphase P13.3 (Full Import 3 Rekening Bank & Kas Tunai Juli 2026):
 * - BRI Giro 308 (REKAP REK GIRO 308): 3 rows, D 8.251,00 / C 96.255,00 / End 102.043.930,20
 * - BRI Giro 304 (REKAP REK GIRO 304): 87 rows, D 250.390.800,00 / C 418.728.460,00 / End 672.378.216,00
 * - BRI Tabungan 538 (REKAP REK TABUNGAN 538): 91 rows, D 450.080.697,00 / C 138.639.984,00 / End 494.968.241,80
 * - Kas Tunai 1101 (JURNAL UMUM & REKAPITULASI): 133 contra-aligned voucher rows, OUT 77.426.250,00 / IN 55.286.200,00
 *
 * Strictly zero float casts (BCMath only) and full row traceability via BankRawSource + BankImportService.
 */
class Juli2026BankCashImportService
{
    public const DEFAULT_WORKBOOK_RELATIVE_PATH = 'database/fixtures/JULI_2026_GOLDEN.xlsx';

    public function __construct(
        protected BankImportService $bankImportService,
    ) {}

    /**
     * Imports all 4 July 2026 statement streams idempotently and verifies exact BCMath parity.
     *
     * @return array<string, mixed>
     */
    public function importAll(int $organizationId, User $actor, ?string $workbookPath = null): array
    {
        $this->assertValidActor($organizationId, $actor);

        $path = $workbookPath ?? base_path(self::DEFAULT_WORKBOOK_RELATIVE_PATH);
        if (! file_exists($path) || ! is_readable($path)) {
            throw new InvalidBankStatementFormatException(basename($path), "File workbook '{$path}' tidak ditemukan atau tidak terbaca.");
        }

        $fileHash = hash_file('sha256', $path);
        $streams = self::streamSpecs();
        $results = [];
        $didImportAny = false;

        foreach ($streams as $key => $spec) {
            $bankAccount = BankAccount::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('account_number', $spec['account_number'])
                ->first();

            if (! $bankAccount) {
                throw new RuntimeException("BankAccount '{$spec['account_number']}' tidak ditemukan pada organisasi #{$organizationId}.");
            }

            $existing = BankImport::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('bank_account_id', $bankAccount->id)
                ->where('file_hash', $fileHash)
                ->where('status', BankImportStatus::DONE->value)
                ->first();

            if ($existing) {
                $results[$key] = [
                    'bank_import_id' => $existing->id,
                    'status' => 'already_imported',
                    'total_rows' => $existing->total_rows,
                    'imported_rows' => $existing->imported_rows,
                    'skipped_rows' => $existing->skipped_rows,
                    'error_rows' => $existing->error_rows,
                    'has_discrepancies' => (bool) $existing->has_discrepancies,
                ];

                continue;
            }

            try {
                $bankImport = $this->bankImportService->importFile($path, $bankAccount->id, $actor, [
                    'sheet_name' => $spec['sheet_name'],
                    'mapping_version' => $spec['mapping_version'],
                    'fiscal_year' => 2026,
                    'fiscal_month' => 7,
                ]);
                $didImportAny = true;

                $results[$key] = [
                    'bank_import_id' => $bankImport->id,
                    'status' => 'imported',
                    'total_rows' => $bankImport->total_rows,
                    'imported_rows' => $bankImport->imported_rows,
                    'skipped_rows' => $bankImport->skipped_rows,
                    'error_rows' => $bankImport->error_rows,
                    'has_discrepancies' => (bool) $bankImport->has_discrepancies,
                ];
            } catch (DuplicateImportException) {
                $dup = BankImport::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('bank_account_id', $bankAccount->id)
                    ->where('file_hash', $fileHash)
                    ->where('status', BankImportStatus::DONE->value)
                    ->firstOrFail();

                $results[$key] = [
                    'bank_import_id' => $dup->id,
                    'status' => 'already_imported',
                    'total_rows' => $dup->total_rows,
                    'imported_rows' => $dup->imported_rows,
                    'skipped_rows' => $dup->skipped_rows,
                    'error_rows' => $dup->error_rows,
                    'has_discrepancies' => (bool) $dup->has_discrepancies,
                ];
            }
        }

        $verification = $this->verifyImportedStatements($organizationId);
        if (! $verification['all_gates_passed']) {
            throw new RuntimeException('Verifikasi gate P13.3 gagal setelah import rekening/kas Juli 2026: '.json_encode($verification));
        }

        if ($didImportAny) {
            AuditService::log(
                action: 'GOLDEN_JULI_2026_STATEMENTS_IMPORTED',
                modelType: BankImport::class,
                modelId: $organizationId,
                newValues: [
                    'workbook' => basename($path),
                    'file_hash' => $fileHash,
                    'streams' => $results,
                    'verification' => $verification,
                ],
                notes: 'Import penuh mutasi 3 rekening BRI (Giro 308, Giro 304, Tabungan 538) dan Jurnal Kas Tunai (1101) Juli 2026 terverifikasi 0 selisih.',
                userId: $actor->id,
                organizationId: $organizationId
            );
        }

        return [
            'already_imported' => ! $didImportAny,
            'file_hash' => $fileHash,
            'streams' => $results,
            'verification' => $verification,
        ];
    }

    /**
     * Read-only BCMath verification across all 4 imported statement streams.
     *
     * @return array<string, mixed>
     */
    public function verifyImportedStatements(int $organizationId): array
    {
        $specs = self::streamSpecs();
        $streamSummary = [];
        $allPassed = true;
        $totalRowsImported = 0;

        foreach ($specs as $key => $spec) {
            $bankAccount = BankAccount::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('account_number', $spec['account_number'])
                ->first();

            if (! $bankAccount) {
                $allPassed = false;
                $streamSummary[$key] = ['passed' => false, 'error' => 'missing_bank_account'];

                continue;
            }

            $txs = BankTransaction::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('bank_account_id', $bankAccount->id)
                ->whereNotNull('bank_import_id')
                ->whereBetween('transaction_date', [Juli2026GoldenWorkbookData::PERIOD_START, Juli2026GoldenWorkbookData::PERIOD_END])
                ->orderBy('transaction_date')
                ->orderBy('row_sequence')
                ->orderBy('id')
                ->get();

            $sumOut = '0.00';
            $sumIn = '0.00';
            $lastBalance = null;
            $missingRawSourceCount = 0;

            foreach ($txs as $tx) {
                $amt = Money::of((string) $tx->amount)->getAmount();
                $dir = $tx->direction instanceof BankTransactionDirection
                    ? $tx->direction->value
                    : strtoupper((string) $tx->direction);

                if ($dir === BankTransactionDirection::IN->value) {
                    $sumIn = bcadd($sumIn, $amt, 2);
                } else {
                    $sumOut = bcadd($sumOut, $amt, 2);
                }

                if ($tx->balance_after !== null) {
                    $lastBalance = Money::of((string) $tx->balance_after)->getAmount();
                }

                if ($tx->raw_source_id === null) {
                    $missingRawSourceCount++;
                }
            }

            $latestImport = BankImport::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('bank_account_id', $bankAccount->id)
                ->where('status', BankImportStatus::DONE->value)
                ->latest('id')
                ->first();

            $countMatch = $txs->count() === $spec['expected_rows'];
            $outMatch = bccomp($sumOut, $spec['expected_out'], 2) === 0;
            $inMatch = bccomp($sumIn, $spec['expected_in'], 2) === 0;
            $endBalMatch = $spec['expected_ending_balance'] === null
                || ($lastBalance !== null && bccomp($lastBalance, $spec['expected_ending_balance'], 2) === 0);
            $noErrors = $latestImport !== null
                && (int) $latestImport->error_rows === 0
                && ! (bool) $latestImport->has_discrepancies
                && $missingRawSourceCount === 0;

            $streamPassed = $countMatch && $outMatch && $inMatch && $endBalMatch && $noErrors;
            if (! $streamPassed) {
                $allPassed = false;
            }

            $totalRowsImported += $txs->count();

            $streamSummary[$key] = [
                'passed' => $streamPassed,
                'count' => $txs->count(),
                'expected_count' => $spec['expected_rows'],
                'out_amount' => $sumOut,
                'expected_out' => $spec['expected_out'],
                'in_amount' => $sumIn,
                'expected_in' => $spec['expected_in'],
                'last_balance' => $lastBalance,
                'expected_ending_balance' => $spec['expected_ending_balance'],
                'has_discrepancies' => $latestImport ? (bool) $latestImport->has_discrepancies : null,
                'error_rows' => $latestImport ? (int) $latestImport->error_rows : null,
                'missing_raw_source_count' => $missingRawSourceCount,
            ];
        }

        return [
            'all_gates_passed' => $allPassed && $totalRowsImported === 314,
            'total_imported_transactions' => $totalRowsImported,
            'streams' => $streamSummary,
        ];
    }

    /**
     * @return array<string, array{account_number: string, sheet_name: string, mapping_version: string, expected_rows: int, expected_out: string, expected_in: string, expected_ending_balance: ?string}>
     */
    public static function streamSpecs(): array
    {
        $summary = Juli2026GoldenWorkbookData::cashFlowAndEndingSummary();

        return [
            'giro_308' => [
                'account_number' => '0106-01-000308-30-8',
                'sheet_name' => 'REKAP REK GIRO 308',
                'mapping_version' => 'bri_giro_v1',
                'expected_rows' => 3,
                'expected_out' => '8251.00',
                'expected_in' => '96255.00',
                'expected_ending_balance' => $summary['ending_balance']['bri_giro_308'],
            ],
            'giro_304' => [
                'account_number' => '0106-01-000304-30-0',
                'sheet_name' => 'REKAP REK GIRO 304',
                'mapping_version' => 'bri_giro_v1',
                'expected_rows' => 87,
                'expected_out' => '250390800.00',
                'expected_in' => '418728460.00',
                'expected_ending_balance' => $summary['ending_balance']['bri_giro_304'],
            ],
            'tabungan_538' => [
                'account_number' => '0106-01-000538-53-8',
                'sheet_name' => 'REKAP REK TABUNGAN 538',
                'mapping_version' => 'bri_tabungan_v1',
                'expected_rows' => 91,
                'expected_out' => '450080697.00',
                'expected_in' => '138639984.00',
                'expected_ending_balance' => $summary['ending_balance']['bri_tabungan_538'],
            ],
            'kas_tunai_1101' => [
                'account_number' => 'KAS-TUNAI-01',
                'sheet_name' => 'JURNAL UMUM & REKAPITULASI',
                'mapping_version' => 'buku_kas_v1',
                'expected_rows' => 133,
                'expected_out' => $summary['journal_recap']['kas_credit'],
                'expected_in' => '55286200.00', // 105286200.00 excl. 50000000.00 internal withdrawal from Tabungan 538
                'expected_ending_balance' => null,
            ],
        ];
    }

    private function assertValidActor(int $organizationId, User $actor): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                'Tenant aktif #'.TenantContext::getTenantId()." tidak cocok dengan organisasi target #{$organizationId}."
            );
        }

        if (! $actor->is_active) {
            throw new InvalidArgumentException("Actor User #{$actor->id} tidak aktif.");
        }

        if ((int) $actor->organization_id !== $organizationId) {
            throw new InvalidArgumentException("Actor User #{$actor->id} wajib terikat langsung pada organisasi #{$organizationId}.");
        }
    }
}
