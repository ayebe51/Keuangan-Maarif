<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\AttendancePeriodStatus;
use App\Domain\Payroll\Enums\HonorComponentType;
use App\Domain\Payroll\Enums\PayrollPaymentStatus;
use App\Domain\Payroll\Enums\PayrollRunStatus;
use App\Domain\Payroll\Exceptions\ImmutablePayrollStateException;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\PayrollRunItem;
use App\Domain\Payroll\Models\PayrollRunItemLine;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PayrollRunService
{
    public function __construct(
        protected PayrollCalculationService $calculationService,
        protected FiscalPeriodService $fiscalPeriodService,
        protected JournalPostingService $journalPostingService
    ) {}

    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = PayrollRun::withoutGlobalScopes()
            ->with(['attendancePeriod:id,code,name,period_year,period_month,status', 'fiscalPeriod:id,code,name', 'journalEntry:id,entry_number,status', 'creator:id,name', 'approver:id,name'])
            ->where('organization_id', $organizationId);

        if (! empty($filters['status'])) {
            $query->where('status', PayrollRunStatus::from((string) $filters['status'])->value);
        }

        if (! empty($filters['attendance_period_id'])) {
            $query->where('attendance_period_id', (int) $filters['attendance_period_id']);
        }

        return $query->orderByDesc('accrual_date')->orderByDesc('id');
    }

    public function createDraft(
        int $organizationId,
        array $data,
        User $maker,
        ?string $idempotencyKey = null
    ): PayrollRun {
        return DB::transaction(function () use ($organizationId, $data, $maker, $idempotencyKey) {
            $this->ensureTenantAccess($organizationId);

            if ((int) $maker->organization_id !== $organizationId) {
                throw new CrossTenantViolationException('Maker lintas organisasi ditolak.');
            }

            $idemKey = $idempotencyKey ? trim($idempotencyKey) : ($data['idempotency_key'] ?? null);
            $idemKey = ($idemKey !== null && $idemKey !== '') ? $idemKey : null;

            if ($idemKey !== null) {
                $existing = PayrollRun::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('idempotency_key', $idemKey)
                    ->first();
                if ($existing) {
                    return $existing->fresh(['attendancePeriod', 'items.lines', 'items.staffProfile']);
                }
            }

            $periodId = (int) ($data['attendance_period_id'] ?? 0);
            $period = AttendancePeriod::withoutGlobalScopes()
                ->where('id', $periodId)
                ->lockForUpdate()
                ->first();

            if (! $period || (int) $period->organization_id !== $organizationId) {
                throw new CrossTenantViolationException('Periode absensi tidak ditemukan atau lintas organisasi.');
            }

            if ($period->status !== AttendancePeriodStatus::APPROVED) {
                throw new InvalidPayrollWorkflowException(
                    "Periode absensi '{$period->code}' harus berstatus 'approved' sebelum menghitung batch honor (saat ini: '{$period->status->value}')."
                );
            }

            $activeRunExists = PayrollRun::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('attendance_period_id', $period->id)
                ->where('status', '!=', PayrollRunStatus::CANCELLED->value)
                ->lockForUpdate()
                ->exists();

            if ($activeRunExists) {
                throw new InvalidPayrollWorkflowException(
                    "Periode absensi '{$period->code}' sudah memiliki batch honor aktif. Batalkan draf lama terlebih dahulu jika ingin menghitung ulang."
                );
            }

            $accrualDate = Carbon::parse((string) ($data['accrual_date'] ?? $period->end_date->format('Y-m-d')))->format('Y-m-d');
            $fiscalPeriod = $this->fiscalPeriodService->ensureDateInOpenPeriod($accrualDate, $organizationId, lockForUpdate: true);

            $manualAdjustments = is_array($data['manual_adjustments'] ?? null) ? $data['manual_adjustments'] : [];
            $calc = $this->calculationService->calculateForPeriod($period, $manualAdjustments);

            if ($calc['staff_count'] === 0) {
                throw new InvalidPayrollWorkflowException('Tidak ada staff aktif yang memiliki penetapan skema honor aktif pada periode ini.');
            }

            if (bccomp($calc['total_recognized_expense'], '0.00', 2) <= 0) {
                throw new InvalidPayrollWorkflowException('Total beban honorarium yang diakui harus lebih besar dari Rp 0,00.');
            }

            $runNumber = $this->allocateRunNumber($organizationId, $period->period_year, $period->period_month);
            $targetStatus = ! empty($data['submit']) ? PayrollRunStatus::PENDING_APPROVAL : PayrollRunStatus::DRAFT;

            $run = PayrollRun::create([
                'organization_id' => $organizationId,
                'run_number' => $runNumber,
                'attendance_period_id' => $period->id,
                'fiscal_period_id' => $fiscalPeriod->id,
                'accrual_date' => $accrualDate,
                'description' => trim((string) ($data['description'] ?? "Honor Staff {$period->name}")),
                'staff_count' => $calc['staff_count'],
                'total_gross_amount' => $calc['total_gross_amount'],
                'total_penalty_amount' => $calc['total_penalty_amount'],
                'total_recognized_expense' => $calc['total_recognized_expense'],
                'total_withholding_amount' => $calc['total_withholding_amount'],
                'total_net_payable' => $calc['total_net_payable'],
                'total_disbursed_amount' => '0.00',
                'status' => $targetStatus,
                'idempotency_key' => $idemKey,
                'created_by' => $maker->id,
            ]);

            $seq = 1;
            foreach ($calc['items'] as $itemData) {
                $slipNumber = sprintf('SLIP-%04d%02d-%03d', $period->period_year, $period->period_month, $seq++);
                $summary = $itemData['summary'];

                $runItem = PayrollRunItem::create([
                    'organization_id' => $organizationId,
                    'payroll_run_id' => $run->id,
                    'staff_profile_id' => $itemData['staff_profile_id'],
                    'staff_honor_assignment_id' => $itemData['staff_honor_assignment_id'],
                    'slip_number' => $slipNumber,
                    'days_hadir' => $summary['days_hadir'],
                    'days_terlambat' => $summary['days_terlambat'],
                    'total_late_minutes' => $summary['total_late_minutes'],
                    'days_izin' => $summary['days_izin'],
                    'days_sakit' => $summary['days_sakit'],
                    'days_cuti' => $summary['days_cuti'],
                    'days_alpa' => $summary['days_alpa'],
                    'days_tugas_luar' => $summary['days_tugas_luar'],
                    'total_overtime_hours' => $summary['total_overtime_hours'],
                    'effective_attendance_days' => $summary['effective_attendance_days'],
                    'gross_earning_amount' => $itemData['gross_earning_amount'],
                    'attendance_penalty_amount' => $itemData['attendance_penalty_amount'],
                    'recognized_expense_amount' => $itemData['recognized_expense_amount'],
                    'withholding_amount' => $itemData['withholding_amount'],
                    'net_payable_amount' => $itemData['net_payable_amount'],
                    'disbursed_amount' => '0.00',
                    'payment_status' => bccomp($itemData['net_payable_amount'], '0.00', 2) === 0
                        ? PayrollPaymentStatus::PAID
                        : PayrollPaymentStatus::UNPAID,
                ]);

                foreach ($itemData['lines'] as $lineData) {
                    PayrollRunItemLine::create(array_merge($lineData, [
                        'organization_id' => $organizationId,
                        'payroll_run_item_id' => $runItem->id,
                    ]));
                }
            }

            AuditService::log(
                action: 'PAYROLL_RUN_DRAFT_CREATED',
                modelType: PayrollRun::class,
                modelId: $run->id,
                newValues: $run->toArray(),
                userId: $maker->id,
                organizationId: $organizationId
            );

            return $run->fresh(['attendancePeriod', 'fiscalPeriod', 'items.lines', 'items.staffProfile', 'creator']);
        });
    }

    /**
     * Maker-Checker approves a draft/pending payroll run and posts the accrual GL entry
     * exclusively via JournalPostingService (Dr 5110 / Cr 2300 / Cr 2310), locking the
     * underlying attendance period permanently.
     */
    public function approveAndPost(PayrollRun $run, User $checker): PayrollRun
    {
        return DB::transaction(function () use ($run, $checker) {
            // Canonical Deadlock Order: lock fiscal_periods FIRST, then attendance_period, then payroll_run
            $runProbe = PayrollRun::withoutGlobalScopes()->where('id', $run->id)->firstOrFail();
            $orgId = (int) $runProbe->organization_id;
            $this->ensureTenantAccess($orgId);

            if ((int) $checker->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Checker batch honor lintas organisasi ditolak.');
            }

            $fiscalPeriod = $this->fiscalPeriodService->ensureDateInOpenPeriod(
                $runProbe->accrual_date->format('Y-m-d'),
                $orgId,
                lockForUpdate: true
            );

            $lockedPeriod = AttendancePeriod::withoutGlobalScopes()
                ->where('id', $runProbe->attendance_period_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRun = PayrollRun::withoutGlobalScopes()
                ->with(['items.staffProfile', 'items.lines'])
                ->where('id', $runProbe->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Strict DEC-002 (no SUPER_ADMIN bypass)
            if ((int) $lockedRun->created_by === (int) $checker->id) {
                throw new PayrollSelfApprovalException(
                    'Pembuat draf batch honor tidak boleh menyetujui dan memposting batchnya sendiri (Maker-Checker DEC-002).'
                );
            }

            if (! in_array($lockedRun->status, [PayrollRunStatus::DRAFT, PayrollRunStatus::PENDING_APPROVAL], true)) {
                throw new InvalidPayrollWorkflowException(
                    "Batch honor '{$lockedRun->run_number}' berstatus '{$lockedRun->status->value}' dan tidak dapat diposting ulang."
                );
            }

            $makerUser = $lockedRun->created_by
                ? User::query()->where('id', $lockedRun->created_by)->firstOrFail()
                : $checker;

            $acc2300 = $this->requireOrgAccount($orgId, '2300');
            $acc2310 = $this->requireOrgAccount($orgId, '2310');
            $acc5110 = $this->requireOrgAccount($orgId, '5110');

            $journalLines = $this->buildAccrualJournalLines($lockedRun, $acc5110, $acc2300, $acc2310);

            $draftJournal = $this->journalPostingService->createDraft([
                'organization_id' => $orgId,
                'entry_date' => $lockedRun->accrual_date->format('Y-m-d'),
                'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
                'reference' => $lockedRun->run_number,
                'description' => "Pengakuan Honor Staff - {$lockedRun->description} ({$lockedRun->run_number})",
                'lines' => $journalLines,
            ], $makerUser);

            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $draftJournal->id,
                'source_type' => JournalEntrySource::TYPE_PAYROLL_RUN,
                'source_id' => $lockedRun->id,
                'business_transaction_id' => null,
                'leg_role' => JournalEntrySource::ROLE_PRIMARY,
            ]);

            $postedJournal = $this->journalPostingService->post($draftJournal, $checker);

            $allZeroPayable = bccomp((string) $lockedRun->total_net_payable, '0.00', 2) === 0;
            $nextStatus = $allZeroPayable ? PayrollRunStatus::DISBURSED : PayrollRunStatus::APPROVED;

            $lockedRun->update([
                'fiscal_period_id' => $fiscalPeriod->id,
                'status' => $nextStatus,
                'journal_entry_id' => $postedJournal->id,
                'approved_by' => $checker->id,
                'approved_at' => now(),
            ]);

            $lockedPeriod->update([
                'status' => AttendancePeriodStatus::LOCKED,
                'locked_at' => now(),
            ]);

            AuditService::log(
                action: 'PAYROLL_RUN_APPROVED_AND_POSTED',
                modelType: PayrollRun::class,
                modelId: $lockedRun->id,
                newValues: [
                    'status' => $nextStatus->value,
                    'journal_entry_id' => $postedJournal->id,
                    'journal_entry_number' => $postedJournal->entry_number,
                ],
                userId: $checker->id,
                organizationId: $orgId
            );

            return $lockedRun->fresh(['attendancePeriod', 'fiscalPeriod', 'journalEntry.lines', 'items.staffProfile', 'items.lines', 'creator', 'approver']);
        });
    }

    public function cancelDraft(PayrollRun $run, User $actor, string $reason): PayrollRun
    {
        return DB::transaction(function () use ($run, $actor, $reason) {
            $locked = PayrollRun::withoutGlobalScopes()->where('id', $run->id)->lockForUpdate()->firstOrFail();
            $orgId = (int) $locked->organization_id;
            $this->ensureTenantAccess($orgId);

            if ((int) $actor->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Aktor lintas organisasi ditolak.');
            }

            if (! in_array($locked->status, [PayrollRunStatus::DRAFT, PayrollRunStatus::PENDING_APPROVAL], true)) {
                throw new ImmutablePayrollStateException(
                    "Batch honor berstatus '{$locked->status->value}' sudah terposting/terkunci dan tidak dapat dibatalkan."
                );
            }

            $trimmedReason = trim($reason);
            if ($trimmedReason === '') {
                throw new InvalidArgumentException('Alasan pembatalan batch honor wajib diisi.');
            }

            $locked->update([
                'status' => PayrollRunStatus::CANCELLED,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $trimmedReason,
            ]);

            AuditService::log(
                action: 'PAYROLL_RUN_CANCELLED',
                modelType: PayrollRun::class,
                modelId: $locked->id,
                newValues: ['cancellation_reason' => $trimmedReason],
                userId: $actor->id,
                organizationId: $orgId
            );

            return $locked->fresh();
        });
    }

    /**
     * Builds balanced double-entry journal lines per staff counterparty:
     * Dr Expense (5110 / component account) = recognized_expense_amount
     * Cr Utang Honor Staff (2300) = net_payable_amount
     * Cr Utang Pajak & Potongan (2310 / component account) = withholding_amount
     *
     * @return list<array<string, mixed>>
     */
    private function buildAccrualJournalLines(PayrollRun $run, Account $acc5110, Account $acc2300, Account $acc2310): array
    {
        $journalLines = [];

        foreach ($run->items as $item) {
            $staffName = $item->staffProfile?->full_name ?? "Staff #{$item->staff_profile_id}";
            $cpId = $item->staffProfile?->counterparty_id;

            $recognized = Money::of((string) $item->recognized_expense_amount);
            $netPayable = Money::of((string) $item->net_payable_amount);
            $withholding = Money::of((string) $item->withholding_amount);

            if ($recognized->isPositive()) {
                // Allocate recognized expense across earning expense accounts proportionally if needed,
                // or directly by dominant earning account (normally 5110) while keeping exact recognized sum.
                $expenseAccountId = $this->resolvePrimaryEarningAccountId($item, $acc5110->id);
                $journalLines[] = [
                    'account_id' => $expenseAccountId,
                    'debit' => $recognized->getAmount(),
                    'credit' => '0.00',
                    'counterparty_id' => $cpId,
                    'description' => "Beban Honor {$staffName} ({$item->slip_number})",
                ];
            }

            if ($netPayable->isPositive()) {
                $journalLines[] = [
                    'account_id' => $acc2300->id,
                    'debit' => '0.00',
                    'credit' => $netPayable->getAmount(),
                    'counterparty_id' => $cpId,
                    'description' => "Utang Honor {$staffName} ({$item->slip_number})",
                ];
            }

            if ($withholding->isPositive()) {
                $remainingWht = $withholding;
                foreach ($item->lines as $line) {
                    if ($line->component_type === HonorComponentType::DEDUCTION
                        && $line->deduction_category?->value !== 'attendance_penalty') {
                        $lineAmt = Money::of((string) $line->line_amount);
                        if ($lineAmt->isPositive()) {
                            $whtAccountId = $line->account_id ?: $acc2310->id;
                            $journalLines[] = [
                                'account_id' => $whtAccountId,
                                'debit' => '0.00',
                                'credit' => $lineAmt->getAmount(),
                                'counterparty_id' => $cpId,
                                'description' => "{$line->component_name} - {$staffName} ({$item->slip_number})",
                            ];
                            $remainingWht = $remainingWht->subtract($lineAmt);
                        }
                    }
                }

                if ($remainingWht->isPositive()) {
                    $journalLines[] = [
                        'account_id' => $acc2310->id,
                        'debit' => '0.00',
                        'credit' => $remainingWht->getAmount(),
                        'counterparty_id' => $cpId,
                        'description' => "Potongan Honor {$staffName} ({$item->slip_number})",
                    ];
                }
            }
        }

        return $journalLines;
    }

    private function resolvePrimaryEarningAccountId(PayrollRunItem $item, int $default5110Id): int
    {
        foreach ($item->lines as $line) {
            if ($line->component_type === HonorComponentType::EARNING && $line->account_id) {
                return (int) $line->account_id;
            }
        }

        return $default5110Id;
    }

    private function requireOrgAccount(int $organizationId, string $code): Account
    {
        $acc = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', $code)
            ->first();

        if (! $acc) {
            throw new InvalidPayrollWorkflowException("Akun COA kanonikal '{$code}' belum tersedia pada organisasi ini.");
        }

        return $acc;
    }

    private function allocateRunNumber(int $organizationId, int $year, int $month): string
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(?, ?)', [$organizationId, 1800000 + ($year * 100) + $month]);
        }

        $prefix = sprintf('HNR-%04d%02d-', $year, $month);
        $last = PayrollRun::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('run_number', 'LIKE', "{$prefix}%")
            ->orderByDesc('run_number')
            ->lockForUpdate()
            ->first();

        $seq = 1;
        if ($last) {
            $tail = substr($last->run_number, strlen($prefix));
            if (is_numeric($tail)) {
                $seq = ((int) $tail) + 1;
            }
        }

        return sprintf('%s%03d', $prefix, $seq);
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses batch honor lintas organisasi ditolak.');
        }
    }
}
