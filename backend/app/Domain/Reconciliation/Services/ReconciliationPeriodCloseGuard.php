<?php

namespace App\Domain\Reconciliation\Services;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Exceptions\BankReconciliationPeriodCloseException;
use App\Domain\Reconciliation\Models\Reconciliation;
use Illuminate\Support\Facades\DB;

/**
 * Fiscal Period Close Gate for Bank Reconciliation (Subphase P10.7 — GAP-R06 & RSK-R12).
 *
 * Enforces AD-R01 Option 1 (Smart Strict Gate):
 * 1. Any non-cancelled Reconciliation session in the fiscal period MUST be COMPLETED.
 * 2. Every session MUST have 0.00 stored AND live unexplained_difference.
 * 3. Every session MUST have 0 pending exceptions / pending L4 manual matches.
 * 4. Optional strict coverage mode: any active bank account with imported bank_transactions in the period
 *    MUST have a completed Reconciliation session.
 *
 * Strictly adheres to canonical lock order: fiscal_periods (already locked by FiscalPeriodService) -> bank_accounts -> reconciliations.
 */
class ReconciliationPeriodCloseGuard
{
    public function __construct(
        protected ReconciliationLedgerResolver $ledgerResolver
    ) {}

    /**
     * Evaluates whether a FiscalPeriod passes Bank Reconciliation readiness checks.
     *
     * @return array<string, mixed>
     */
    public function evaluatePeriod(FiscalPeriod $period, ?bool $requireCompletedForActiveBankTx = null): array
    {
        $orgId = (int) $period->organization_id;
        $periodId = (int) $period->id;
        $periodStart = $period->start_date->format('Y-m-d');
        $periodEnd = $period->end_date->format('Y-m-d');
        $strictCoverage = $requireCompletedForActiveBankTx ?? (bool) config('reconciliation.require_completed_for_bank_mutations', false);

        $inTx = DB::transactionLevel() > 0;

        // Probe bank accounts referenced by non-cancelled sessions so we lock in canonical order:
        // fiscal_periods -> bank_accounts -> reconciliations
        $sessionBankIds = Reconciliation::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('fiscal_period_id', $periodId)
            ->where('status', '!=', Reconciliation::STATUS_CANCELLED)
            ->orderBy('bank_account_id')
            ->pluck('bank_account_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($inTx && ! empty($sessionBankIds)) {
            BankAccount::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->whereIn('id', $sessionBankIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
        }

        $sessionsQuery = Reconciliation::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('fiscal_period_id', $periodId)
            ->where('status', '!=', Reconciliation::STATUS_CANCELLED)
            ->orderBy('id');

        if ($inTx) {
            $sessionsQuery->lockForUpdate();
        }

        $sessions = $sessionsQuery->get();

        $blockingReasons = [];
        $sessionSummaries = [];
        $completedBankIds = [];

        foreach ($sessions as $session) {
            $summary = $this->ledgerResolver->computeSummary(
                organizationId: $orgId,
                bankAccountId: (int) $session->bank_account_id,
                periodStart: $session->period_start->format('Y-m-d'),
                periodEnd: $session->period_end->format('Y-m-d'),
                statementOpeningBalance: (string) $session->statement_opening_balance,
                explicitStatementEndingBalance: (string) $session->bank_balance,
                reconciliationId: $session->id
            );

            $storedUnexplained = Money::of($session->unexplained_difference)->getAmount();
            $liveUnexplained = $summary->unexplainedDifference;

            $sessionSummaries[] = [
                'reconciliation_id' => $session->id,
                'reconciliation_number' => $session->reconciliation_number,
                'bank_account_id' => (int) $session->bank_account_id,
                'status' => $session->status,
                'stored_unexplained_difference' => $storedUnexplained,
                'live_unexplained_difference' => $liveUnexplained,
                'pending_exceptions_count' => $summary->pendingExceptionsCount,
            ];

            if ($session->status !== Reconciliation::STATUS_COMPLETED) {
                $blockingReasons[] = [
                    'code' => 'INCOMPLETE_RECONCILIATION_SESSION',
                    'reconciliation_id' => $session->id,
                    'reconciliation_number' => $session->reconciliation_number,
                    'bank_account_id' => (int) $session->bank_account_id,
                    'status' => $session->status,
                    'unexplained_difference' => $liveUnexplained,
                    'message' => "Sesi rekonsiliasi {$session->reconciliation_number} masih berstatus '{$session->status}' (wajib 'completed').",
                ];
            } else {
                $completedBankIds[(int) $session->bank_account_id] = true;
            }

            if ($summary->pendingExceptionsCount > 0) {
                $blockingReasons[] = [
                    'code' => 'PENDING_RECONCILIATION_EXCEPTIONS',
                    'reconciliation_id' => $session->id,
                    'reconciliation_number' => $session->reconciliation_number,
                    'bank_account_id' => (int) $session->bank_account_id,
                    'pending_exceptions_count' => $summary->pendingExceptionsCount,
                    'message' => "Sesi rekonsiliasi {$session->reconciliation_number} masih memiliki {$summary->pendingExceptionsCount} exception/manual match pending approval.",
                ];
            }

            if (bccomp($storedUnexplained, '0.00', 2) !== 0 || bccomp($liveUnexplained, '0.00', 2) !== 0) {
                $blockingReasons[] = [
                    'code' => 'UNEXPLAINED_RECONCILIATION_DIFFERENCE',
                    'reconciliation_id' => $session->id,
                    'reconciliation_number' => $session->reconciliation_number,
                    'bank_account_id' => (int) $session->bank_account_id,
                    'stored_unexplained_difference' => $storedUnexplained,
                    'live_unexplained_difference' => $liveUnexplained,
                    'message' => "Sesi rekonsiliasi {$session->reconciliation_number} masih memiliki selisih tak terjelaskan (live: Rp {$liveUnexplained}, stored: Rp {$storedUnexplained}).",
                ];
            }
        }

        $unreconciledBankAccounts = [];
        if ($strictCoverage) {
            $mutatedBankIds = DB::table('bank_transactions')
                ->join('bank_accounts', 'bank_accounts.id', '=', 'bank_transactions.bank_account_id')
                ->where('bank_transactions.organization_id', $orgId)
                ->where('bank_accounts.organization_id', $orgId)
                ->where('bank_accounts.is_active', true)
                ->whereBetween('bank_transactions.transaction_date', [$periodStart, $periodEnd])
                ->where('bank_transactions.reconciliation_status', '!=', BankReconciliationStatus::EXCLUDED->value)
                ->distinct()
                ->pluck('bank_transactions.bank_account_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            foreach ($mutatedBankIds as $bankAccountId) {
                if (! isset($completedBankIds[$bankAccountId])) {
                    $bank = BankAccount::withoutGlobalScopes()->find($bankAccountId);
                    $unreconciledBankAccounts[] = [
                        'bank_account_id' => $bankAccountId,
                        'bank_name' => $bank?->bank_name,
                        'account_number' => $bank?->account_number,
                    ];

                    $blockingReasons[] = [
                        'code' => 'UNRECONCILED_BANK_ACCOUNT_MUTATIONS',
                        'bank_account_id' => $bankAccountId,
                        'account_number' => $bank?->account_number,
                        'message' => "Rekening bank {$bank?->account_number} memiliki mutasi pada periode '{$period->code}' namun belum memiliki rekonsiliasi berstatus 'completed'.",
                    ];
                }
            }
        }

        $isReady = empty($blockingReasons);
        $firstMessage = $blockingReasons[0]['message'] ?? "Periode fiskal '{$period->code}' siap ditutup dari sisi rekonsiliasi bank.";

        return [
            'is_ready' => $isReady,
            'fiscal_period_id' => $periodId,
            'fiscal_period_code' => $period->code,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'strict_bank_coverage' => $strictCoverage,
            'message' => $isReady
                ? $firstMessage
                : "Penutupan periode fiskal '{$period->code}' diblokir oleh rekonsiliasi bank: {$firstMessage}",
            'blocking_reasons' => $blockingReasons,
            'sessions' => $sessionSummaries,
            'unreconciled_bank_accounts' => $unreconciledBankAccounts,
        ];
    }

    /**
     * Asserts that the FiscalPeriod has no blocking Bank Reconciliation issues before closing.
     */
    public function assertPeriodReadyToClose(FiscalPeriod $period, ?bool $requireCompletedForActiveBankTx = null): void
    {
        $report = $this->evaluatePeriod($period, $requireCompletedForActiveBankTx);

        if (! $report['is_ready']) {
            throw new BankReconciliationPeriodCloseException($report['message'], $report);
        }
    }
}
