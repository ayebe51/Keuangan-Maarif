<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Fund\Exceptions\FundGlDiscrepancyException;
use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Payroll\Exceptions\PayrollGlDiscrepancyException;
use App\Domain\Payroll\Services\PayrollGlReconciliationService;
use App\Domain\Receivable\Exceptions\SubledgerGlDiscrepancyException;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Domain\Reconciliation\Exceptions\BankReconciliationPeriodCloseException;
use App\Domain\Reconciliation\Services\ReconciliationPeriodCloseGuard;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class FiscalPeriodService
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    public function createPeriod(array $data, ?User $user = null): FiscalPeriod
    {
        return DB::transaction(function () use ($data, $user) {
            if (! empty($data['is_current'])) {
                // If setting as current, unset previous current for this tenant
                FiscalPeriod::where('organization_id', $data['organization_id'])
                    ->where('is_current', true)
                    ->update(['is_current' => false]);
            }

            $period = FiscalPeriod::create([
                'organization_id' => $data['organization_id'],
                'code' => $data['code'],
                'name' => $data['name'],
                'period_type' => $data['period_type'] ?? 'monthly',
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'status' => $data['status'] ?? FiscalPeriod::STATUS_OPEN,
                'is_current' => $data['is_current'] ?? false,
            ]);

            if ($user) {
                AuditService::log(
                    action: 'PERIOD_CREATED',
                    modelType: FiscalPeriod::class,
                    modelId: $period->id,
                    newValues: $period->toArray(),
                    userId: $user->id,
                    organizationId: $period->organization_id
                );
            }

            return $period;
        });
    }

    public function closePeriod(FiscalPeriod $period, User $user): FiscalPeriod
    {
        $discrepancyReport = null;
        $fundDiscrepancyReport = null;
        $bankReconBlockingReport = null;
        $payrollDiscrepancyReport = null;

        $closedPeriod = DB::transaction(function () use ($period, $user, &$discrepancyReport, &$fundDiscrepancyReport, &$bankReconBlockingReport, &$payrollDiscrepancyReport) {
            $lockedPeriod = FiscalPeriod::withoutGlobalScopes()
                ->where('id', $period->id)
                ->lockForUpdate()
                ->firstOrFail();

            $endDate = $lockedPeriod->end_date->format('Y-m-d');

            // P8.7 RSK-18 Gate: Block fiscal period close if Receivable Subledger vs GL Account 1210 has discrepancy
            $reconciliationService = app(SubledgerGlReconciliationService::class);
            $recon = $reconciliationService->reconcile(
                organizationId: (int) $lockedPeriod->organization_id,
                asOfDate: $endDate,
                actor: $user
            );

            $blockingExceptions = array_values(array_filter(
                $recon['exceptions'] ?? [],
                fn (array $ex) => in_array($ex['code'] ?? '', [
                    'SUBLEDGER_GL_1210_VARIANCE',
                    'INVOICE_CACHE_SUBLEDGER_MISMATCH',
                ], true)
            ));

            if (! ($recon['receivable_reconciliation']['is_balanced'] ?? true) || ! empty($blockingExceptions)) {
                $discrepancyReport = $recon;

                return null;
            }

            // P9.7 RSK-F09 / RSK-F16 Gate: Block fiscal period close if Fund Subledger vs GL 21xx has discrepancy
            $fundReconService = app(FundGlReconciliationService::class);
            $fundRecon = $fundReconService->reconcile(
                organizationId: (int) $lockedPeriod->organization_id,
                asOfDate: $endDate,
                actor: $user
            );

            $fundBlockingExceptions = array_values(array_filter(
                $fundRecon['exceptions'] ?? [],
                fn (array $ex) => in_array($ex['code'] ?? '', [
                    'FUND_SUBLEDGER_GL_VARIANCE',
                    'FUND_ALLOCATION_CACHE_MISMATCH',
                    'FUND_COMMITMENT_CACHE_MISMATCH',
                    'UNATTRIBUTED_FUND_GL_POSTING',
                ], true)
            ));

            if (! ($fundRecon['summary']['is_balanced'] ?? true) || ! empty($fundBlockingExceptions)) {
                $fundDiscrepancyReport = $fundRecon;

                return null;
            }

            // P10.7 RSK-R12 / GAP-R06 Gate: Block fiscal period close if Bank Reconciliation has open/unbalanced/pending items
            $bankReconGuard = app(ReconciliationPeriodCloseGuard::class);
            $bankReconEval = $bankReconGuard->evaluatePeriod($lockedPeriod);

            if (! ($bankReconEval['is_ready'] ?? true)) {
                $bankReconBlockingReport = $bankReconEval;

                return null;
            }

            // P18.5 OD-P18-04 Gate: Block fiscal period close if Payroll Subledger vs GL 2300 has discrepancy
            $payrollReconService = app(PayrollGlReconciliationService::class);
            $payrollRecon = $payrollReconService->reconcile(
                organizationId: (int) $lockedPeriod->organization_id,
                asOfDate: $endDate,
                actor: $user
            );

            if (! ($payrollRecon['is_balanced'] ?? true)) {
                $payrollDiscrepancyReport = $payrollRecon;

                return null;
            }

            $before = $lockedPeriod->toArray();

            $lockedPeriod->status = FiscalPeriod::STATUS_CLOSED;
            $lockedPeriod->closed_at = now();
            $lockedPeriod->closed_by = $user->id;
            $lockedPeriod->save();

            // Lock all business transactions in this period and organization
            BusinessTransaction::withoutGlobalScopes()
                ->where('organization_id', $lockedPeriod->organization_id)
                ->where(function ($q) use ($lockedPeriod) {
                    $q->where('fiscal_period_id', $lockedPeriod->id)
                        ->orWhereBetween('transaction_date', [
                            $lockedPeriod->start_date->format('Y-m-d'),
                            $lockedPeriod->end_date->format('Y-m-d'),
                        ]);
                })
                ->update([
                    'is_period_locked' => true,
                    'fiscal_period_id' => $lockedPeriod->id,
                ]);

            AuditService::log(
                action: 'PERIOD_CLOSED',
                modelType: FiscalPeriod::class,
                modelId: $lockedPeriod->id,
                oldValues: $before,
                newValues: $lockedPeriod->toArray(),
                userId: $user->id,
                organizationId: $lockedPeriod->organization_id
            );

            return $lockedPeriod;
        });

        if ($discrepancyReport !== null) {
            AuditService::log(
                action: 'PERIOD_CLOSE_BLOCKED_SUBLEDGER_DISCREPANCY',
                modelType: FiscalPeriod::class,
                modelId: $period->id,
                newValues: [
                    'period_code' => $period->code,
                    'as_of_date' => $period->end_date->format('Y-m-d'),
                    'discrepancy' => $discrepancyReport['receivable_reconciliation']['discrepancy'] ?? null,
                    'exceptions' => $discrepancyReport['exceptions'] ?? [],
                ],
                notes: "Penutupan periode fiskal {$period->code} diblokir karena terdapat selisih rekonsiliasi subledger piutang terhadap GL Akun 1210.",
                userId: $user->id,
                organizationId: $period->organization_id
            );

            $variance = $discrepancyReport['receivable_reconciliation']['discrepancy'] ?? '0.00';

            throw new SubledgerGlDiscrepancyException(
                "Penutupan periode fiskal '{$period->code}' diblokir: ditemukan selisih rekonsiliasi GL Akun 1210 terhadap Subledger Piutang sebesar Rp {$variance}.",
                $discrepancyReport
            );
        }

        if ($fundDiscrepancyReport !== null) {
            AuditService::log(
                action: 'PERIOD_CLOSE_BLOCKED_FUND_DISCREPANCY',
                modelType: FiscalPeriod::class,
                modelId: $period->id,
                newValues: [
                    'period_code' => $period->code,
                    'as_of_date' => $period->end_date->format('Y-m-d'),
                    'discrepancy' => $fundDiscrepancyReport['summary']['total_discrepancy'] ?? null,
                    'exceptions' => $fundDiscrepancyReport['exceptions'] ?? [],
                ],
                notes: "Penutupan periode fiskal {$period->code} diblokir karena terdapat selisih rekonsiliasi Fund Subledger terhadap GL Akun 21xx.",
                userId: $user->id,
                organizationId: $period->organization_id
            );

            $variance = $fundDiscrepancyReport['summary']['total_discrepancy'] ?? '0.00';

            throw new FundGlDiscrepancyException(
                "Penutupan periode fiskal '{$period->code}' diblokir: ditemukan selisih rekonsiliasi GL Akun 21xx terhadap Fund Subledger sebesar Rp {$variance}.",
                $fundDiscrepancyReport
            );
        }

        if ($bankReconBlockingReport !== null) {
            AuditService::log(
                action: 'PERIOD_CLOSE_BLOCKED_BANK_RECONCILIATION',
                modelType: FiscalPeriod::class,
                modelId: $period->id,
                newValues: [
                    'period_code' => $period->code,
                    'as_of_date' => $period->end_date->format('Y-m-d'),
                    'blocking_reasons' => $bankReconBlockingReport['blocking_reasons'] ?? [],
                    'sessions' => $bankReconBlockingReport['sessions'] ?? [],
                    'unreconciled_bank_accounts' => $bankReconBlockingReport['unreconciled_bank_accounts'] ?? [],
                ],
                notes: "Penutupan periode fiskal {$period->code} diblokir karena rekonsiliasi bank belum selesai atau masih memiliki selisih/exception tertunda.",
                userId: $user->id,
                organizationId: $period->organization_id
            );

            throw new BankReconciliationPeriodCloseException(
                $bankReconBlockingReport['message'] ?? "Penutupan periode fiskal '{$period->code}' diblokir oleh rekonsiliasi bank.",
                $bankReconBlockingReport
            );
        }

        if ($payrollDiscrepancyReport !== null) {
            AuditService::log(
                action: 'PERIOD_CLOSE_BLOCKED_PAYROLL_DISCREPANCY',
                modelType: FiscalPeriod::class,
                modelId: $period->id,
                newValues: [
                    'period_code' => $period->code,
                    'as_of_date' => $period->end_date->format('Y-m-d'),
                    'discrepancy' => $payrollDiscrepancyReport['discrepancy'] ?? null,
                    'exceptions' => $payrollDiscrepancyReport['exceptions'] ?? [],
                ],
                notes: "Penutupan periode fiskal {$period->code} diblokir karena terdapat selisih rekonsiliasi Subledger Utang Honor terhadap GL Akun 2300.",
                userId: $user->id,
                organizationId: $period->organization_id
            );

            $variance = $payrollDiscrepancyReport['discrepancy'] ?? '0.00';

            throw new PayrollGlDiscrepancyException(
                "Penutupan periode fiskal '{$period->code}' diblokir: ditemukan selisih rekonsiliasi GL Akun 2300 terhadap Subledger Honor sebesar Rp {$variance}.",
                $payrollDiscrepancyReport
            );
        }

        return $closedPeriod;
    }

    public function softClosePeriod(FiscalPeriod $period, User $user): FiscalPeriod
    {
        return DB::transaction(function () use ($period, $user) {
            $lockedPeriod = FiscalPeriod::withoutGlobalScopes()
                ->where('id', $period->id)
                ->lockForUpdate()
                ->firstOrFail();

            $before = $lockedPeriod->toArray();

            $lockedPeriod->status = FiscalPeriod::STATUS_SOFT_CLOSE;
            $lockedPeriod->save();

            AuditService::log(
                action: 'PERIOD_SOFT_CLOSED',
                modelType: FiscalPeriod::class,
                modelId: $lockedPeriod->id,
                oldValues: $before,
                newValues: $lockedPeriod->toArray(),
                userId: $user->id,
                organizationId: $lockedPeriod->organization_id
            );

            return $lockedPeriod;
        });
    }

    public function reopenPeriod(FiscalPeriod $period, User $user, string $reason): FiscalPeriod
    {
        if (empty(trim($reason))) {
            throw new InvalidArgumentException('Reopening a closed fiscal period requires an explicit audit reason.');
        }

        return DB::transaction(function () use ($period, $user, $reason) {
            $lockedPeriod = FiscalPeriod::withoutGlobalScopes()
                ->where('id', $period->id)
                ->lockForUpdate()
                ->firstOrFail();

            $before = $lockedPeriod->toArray();

            $lockedPeriod->status = FiscalPeriod::STATUS_OPEN;
            $lockedPeriod->closed_at = null;
            $lockedPeriod->closed_by = null;
            $lockedPeriod->save();

            // Unlock business transactions in this period and organization
            BusinessTransaction::withoutGlobalScopes()
                ->where('organization_id', $lockedPeriod->organization_id)
                ->where('fiscal_period_id', $lockedPeriod->id)
                ->update(['is_period_locked' => false]);

            AuditService::log(
                action: 'PERIOD_REOPENED',
                modelType: FiscalPeriod::class,
                modelId: $lockedPeriod->id,
                oldValues: $before,
                newValues: array_merge($lockedPeriod->toArray(), ['reopen_reason' => $reason]),
                notes: $reason,
                userId: $user->id,
                organizationId: $lockedPeriod->organization_id
            );

            return $lockedPeriod;
        });
    }

    public function ensureDateInOpenPeriod(string $date, int $organizationId, bool $lockForUpdate = false): FiscalPeriod
    {
        $query = FiscalPeriod::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->forDate($date);

        if ($lockForUpdate && DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        $period = $query->first();

        if (! $period) {
            throw new ClosedFiscalPeriodException($date, 'undefined', "No fiscal period defined for transaction date '{$date}'.");
        }

        if (! $period->isOpen()) {
            throw new ClosedFiscalPeriodException($date, $period->status);
        }

        return $period;
    }
}
