<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Payroll\Enums\DeductionCategory;
use App\Domain\Payroll\Enums\HonorCalculationMode;
use App\Domain\Payroll\Enums\HonorComponentType;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Models\AttendancePeriod;
use App\Domain\Payroll\Models\HonorComponent;
use App\Domain\Payroll\Models\StaffProfile;

class PayrollCalculationService
{
    public function __construct(
        protected AttendanceRecordService $attendanceRecordService,
        protected HonorSchemeService $honorSchemeService
    ) {}

    /**
     * Computes deterministic server-authoritative honorarium figures (BCMath / Money, zero float)
     * for all eligible active staff in the given approved attendance period.
     *
     * @param  array<int|string, array<int|string, string|int>>  $manualAdjustments  Map: staff_profile_id => [honor_component_id => amount]
     * @return array{
     *     staff_count: int,
     *     total_gross_amount: string,
     *     total_penalty_amount: string,
     *     total_recognized_expense: string,
     *     total_withholding_amount: string,
     *     total_net_payable: string,
     *     items: list<array<string, mixed>>
     * }
     */
    public function calculateForPeriod(AttendancePeriod $period, array $manualAdjustments = []): array
    {
        $orgId = (int) $period->organization_id;
        $asOfDate = $period->end_date->format('Y-m-d');

        $staffList = StaffProfile::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->orderBy('employee_code')
            ->get();

        $extraComponentIds = [];
        foreach ($manualAdjustments as $compMap) {
            if (is_array($compMap)) {
                foreach (array_keys($compMap) as $compId) {
                    $extraComponentIds[] = (int) $compId;
                }
            }
        }
        $extraComponents = empty($extraComponentIds)
            ? collect()
            : HonorComponent::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->whereIn('id', array_unique($extraComponentIds))
                ->get()
                ->keyBy('id');

        $account5110 = Account::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('code', '5110')
            ->first();

        $items = [];
        $totalGross = Money::zero();
        $totalPenalty = Money::zero();
        $totalRecognized = Money::zero();
        $totalWithholding = Money::zero();
        $totalNet = Money::zero();

        foreach ($staffList as $staff) {
            $assignment = $this->honorSchemeService->resolveEffectiveAssignment($orgId, $staff->id, $asOfDate);
            if (! $assignment || ! $assignment->scheme) {
                continue;
            }

            $summary = $this->attendanceRecordService->computeStaffSummary($orgId, $period->id, $staff->id);
            $overrides = is_array($assignment->custom_overrides) ? $assignment->custom_overrides : [];
            $staffManual = is_array($manualAdjustments[(string) $staff->id] ?? null)
                ? $manualAdjustments[(string) $staff->id]
                : (is_array($manualAdjustments[$staff->id] ?? null) ? $manualAdjustments[$staff->id] : []);

            $lines = [];
            $processedCompIds = [];

            foreach ($assignment->scheme->items as $schemeItem) {
                $comp = $schemeItem->component;
                if (! $comp || ! $comp->is_active) {
                    continue;
                }

                $compId = (int) $comp->id;
                $processedCompIds[] = $compId;

                $rateRaw = $staffManual[(string) $compId] ?? $staffManual[$compId] ?? $overrides[(string) $compId] ?? $overrides[$compId] ?? $schemeItem->amount;
                $unitRate = Money::of((string) $rateRaw);

                $quantity = $this->resolveQuantity($comp->calculation_mode, $summary);
                $lineMoney = $unitRate->multiply($quantity);

                $lines[] = $this->buildLineArray($comp, $quantity, $unitRate->getAmount(), $lineMoney->getAmount(), $account5110?->id);
            }

            // Include explicit manual adjustments for components outside the base scheme (e.g. POT-PAJAK / bonus)
            foreach ($staffManual as $compIdKey => $adjRaw) {
                $compId = (int) $compIdKey;
                if (in_array($compId, $processedCompIds, true)) {
                    continue;
                }
                $comp = $extraComponents->get($compId);
                if (! $comp || ! $comp->is_active) {
                    throw new InvalidPayrollWorkflowException("Komponen penyesuaian manual ID #{$compId} tidak valid atau nonaktif.");
                }
                $unitRate = Money::of((string) $adjRaw);
                if (bccomp($unitRate->getAmount(), '0.00', 2) < 0) {
                    throw new InvalidPayrollWorkflowException("Nominal penyesuaian '{$comp->code}' tidak boleh negatif.");
                }
                if ($unitRate->isZero()) {
                    continue;
                }

                $lines[] = $this->buildLineArray($comp, '1.00', $unitRate->getAmount(), $unitRate->getAmount(), $account5110?->id);
            }

            $grossMoney = Money::zero();
            $rawPenaltyMoney = Money::zero();
            $withholdingMoney = Money::zero();

            foreach ($lines as $line) {
                $amt = Money::of($line['line_amount']);
                if ($line['component_type'] === HonorComponentType::EARNING->value) {
                    $grossMoney = $grossMoney->add($amt);
                } elseif ($line['deduction_category'] === DeductionCategory::ATTENDANCE_PENALTY->value) {
                    $rawPenaltyMoney = $rawPenaltyMoney->add($amt);
                } else {
                    $withholdingMoney = $withholdingMoney->add($amt);
                }
            }

            // Clamp effective attendance penalty so recognized expense never turns negative
            $effectivePenalty = bccomp($rawPenaltyMoney->getAmount(), $grossMoney->getAmount(), 2) > 0
                ? $grossMoney
                : $rawPenaltyMoney;

            $recognizedMoney = $grossMoney->subtract($effectivePenalty);

            if (bccomp($withholdingMoney->getAmount(), $recognizedMoney->getAmount(), 2) > 0) {
                throw new InvalidPayrollWorkflowException(
                    "Total potongan pihak ketiga/pajak staff '{$staff->full_name}' ({$withholdingMoney->getAmount()}) melebihi honor yang diakui ({$recognizedMoney->getAmount()})."
                );
            }

            $netMoney = $recognizedMoney->subtract($withholdingMoney);

            $totalGross = $totalGross->add($grossMoney);
            $totalPenalty = $totalPenalty->add($effectivePenalty);
            $totalRecognized = $totalRecognized->add($recognizedMoney);
            $totalWithholding = $totalWithholding->add($withholdingMoney);
            $totalNet = $totalNet->add($netMoney);

            $items[] = [
                'staff_profile_id' => $staff->id,
                'counterparty_id' => $staff->counterparty_id,
                'staff_honor_assignment_id' => $assignment->id,
                'employee_code' => $staff->employee_code,
                'full_name' => $staff->full_name,
                'summary' => $summary,
                'gross_earning_amount' => $grossMoney->getAmount(),
                'attendance_penalty_amount' => $effectivePenalty->getAmount(),
                'recognized_expense_amount' => $recognizedMoney->getAmount(),
                'withholding_amount' => $withholdingMoney->getAmount(),
                'net_payable_amount' => $netMoney->getAmount(),
                'lines' => $lines,
            ];
        }

        return [
            'staff_count' => count($items),
            'total_gross_amount' => $totalGross->getAmount(),
            'total_penalty_amount' => $totalPenalty->getAmount(),
            'total_recognized_expense' => $totalRecognized->getAmount(),
            'total_withholding_amount' => $totalWithholding->getAmount(),
            'total_net_payable' => $totalNet->getAmount(),
            'items' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function resolveQuantity(HonorCalculationMode $mode, array $summary): string
    {
        return match ($mode) {
            HonorCalculationMode::FIXED_MONTHLY, HonorCalculationMode::MANUAL_ADJUSTMENT => '1.00',
            HonorCalculationMode::PER_ATTENDANCE_DAY => (string) $summary['effective_attendance_days'],
            HonorCalculationMode::PER_TUGAS_LUAR_DAY => bcadd((string) $summary['days_tugas_luar'], '0.00', 2),
            HonorCalculationMode::PER_OVERTIME_HOUR => (string) $summary['total_overtime_hours'],
            HonorCalculationMode::PER_LATE_OCCURRENCE => bcadd((string) $summary['days_terlambat'], '0.00', 2),
            HonorCalculationMode::PER_LATE_MINUTE => bcadd((string) $summary['total_late_minutes'], '0.00', 2),
            HonorCalculationMode::PER_ALPA_DAY => bcadd((string) $summary['days_alpa'], '0.00', 2),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLineArray(
        HonorComponent $comp,
        string $quantity,
        string $unitRate,
        string $lineAmount,
        ?int $fallbackExpenseId
    ): array {
        return [
            'honor_component_id' => $comp->id,
            'component_code' => $comp->code,
            'component_name' => $comp->name,
            'component_type' => $comp->component_type->value,
            'deduction_category' => $comp->deduction_category?->value,
            'calculation_mode' => $comp->calculation_mode->value,
            'quantity' => $quantity,
            'unit_rate' => $unitRate,
            'line_amount' => $lineAmount,
            'account_id' => $comp->expense_account_id ?: $fallbackExpenseId,
        ];
    }
}
