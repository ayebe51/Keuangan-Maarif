<?php

declare(strict_types=1);

namespace App\Domain\Fund\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Fund\Enums\AllocationModel;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Models\AllocationEntitlement;
use App\Domain\Fund\Models\AllocationPolicy;
use App\Domain\Fund\Models\AllocationPolicyRule;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Models\Receivable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Deterministic Pure-BCMath Calculator & Entitlement Ledger Service for Allocation Models A–E (P20.6):
 * - Model A: PER_UNIT_TARIFF (e.g., Modul MI 2-tier Grade I-III/IV-VI, LKS per eks)
 * - Model B: GROSS_REVENUE_PERCENT (e.g., SK Guru 50/10/10/15/15%)
 * - Model C: SUB_ALLOCATION_INTERNAL (e.g., Bidmi 75% Pelaksana / 25% Sekretariat)
 * - Model D: SUPPLIER_DISCOUNT_CASHBACK (e.g., Diskon Percetakan 30% Naskah)
 * - Model E: COMMERCIAL_MARGIN (Margin = Gross Sales - Cost of Goods - Direct Costs)
 */
class AllocationCalculationService
{
    /**
     * Pure deterministic calculation across all 5 allocation models & Layer 1/Layer 2 rules.
     *
     * @param  array{
     *     units_count?: int,
     *     grade_band?: string,
     *     gross_revenue?: string|int,
     *     cost_of_goods?: string|int,
     *     direct_costs?: string|int,
     *     pool_amount?: string|int,
     *     layer_level?: int|null
     * }  $input
     * @return array{
     *     policy_code: string,
     *     academic_year: string,
     *     allocation_model: string,
     *     calculation_basis_amount: string,
     *     total_allocated: string,
     *     lines: list<array{
     *         rule_id: int,
     *         layer_level: int,
     *         grade_band: string,
     *         recipient_code: string,
     *         recipient_name: string,
     *         is_supplier_advance_eligible: bool,
     *         rate_mode: string,
     *         rate_value: string,
     *         target_fund_id: int|null,
     *         target_account_id: int,
     *         computed_amount: string
     *     }>
     * }
     */
    public function calculate(AllocationPolicy $policy, array $input): array
    {
        if ($policy->status !== AllocationPolicy::STATUS_APPROVED) {
            throw new InvalidFundWorkflowStateException(
                "Kebijakan '{$policy->policy_code}' belum berstatus APPROVED."
            );
        }

        $gradeBand = strtoupper(trim((string) ($input['grade_band'] ?? 'ALL')));
        $units = max(0, (int) ($input['units_count'] ?? 0));
        $layerFilter = isset($input['layer_level']) ? (int) $input['layer_level'] : null;

        $basisAmount = $this->resolveCalculationBasis($policy, $input);

        $rules = $policy->rules()
            ->when($layerFilter !== null, fn ($q) => $q->where('layer_level', $layerFilter))
            ->whereIn('grade_band', ['ALL', $gradeBand])
            ->get();

        $lines = [];
        $totalAllocated = '0.00';

        foreach ($rules as $rule) {
            $computed = '0.00';

            if ($rule->rate_mode === AllocationPolicyRule::RATE_FIXED_PER_UNIT) {
                $computed = bcmul((string) $units, (string) $rule->rate_value, 4);
                $computed = $this->roundHalfUp($computed);
            } else {
                // PERCENTAGE (rate_value 0..100, e.g. 50.0000 for 50%)
                $fraction = bcdiv((string) $rule->rate_value, '100', 8);
                $computed = $this->roundHalfUp(bcmul($basisAmount, $fraction, 6));
            }

            $totalAllocated = bcadd($totalAllocated, $computed, 2);

            $lines[] = [
                'rule_id' => (int) $rule->id,
                'layer_level' => (int) $rule->layer_level,
                'grade_band' => (string) $rule->grade_band,
                'recipient_code' => (string) $rule->recipient_code,
                'recipient_name' => (string) $rule->recipient_name,
                'is_supplier_advance_eligible' => (bool) $rule->is_supplier_advance_eligible,
                'rate_mode' => (string) $rule->rate_mode,
                'rate_value' => (string) $rule->rate_value,
                'target_fund_id' => $rule->target_fund_id ? (int) $rule->target_fund_id : null,
                'target_account_id' => (int) $rule->target_account_id,
                'computed_amount' => $computed,
            ];
        }

        return [
            'policy_code' => $policy->policy_code,
            'academic_year' => $policy->academic_year,
            'allocation_model' => $policy->allocation_model,
            'calculation_basis_amount' => $basisAmount,
            'total_allocated' => $totalAllocated,
            'lines' => $lines,
        ];
    }

    /**
     * Generates/retrieves idempotent AllocationEntitlement records linked to a Policy & optional Receivable.
     *
     * @param  array<string, mixed>  $input
     * @return list<AllocationEntitlement>
     */
    public function accrueEntitlements(
        AllocationPolicy $policy,
        array $input,
        ?int $receivableId = null,
        ?int $fundAllocationId = null,
        ?int $counterpartyId = null,
        ?string $batchKey = null
    ): array {
        $calc = $this->calculate($policy, $input);

        return DB::transaction(function () use ($policy, $calc, $input, $receivableId, $fundAllocationId, $counterpartyId, $batchKey): array {
            $receivable = $receivableId ? Receivable::withoutGlobalScopes()->find($receivableId) : null;
            $isReceivablePaid = $receivable && $receivable->status === InvoiceStatus::PAID;

            $results = [];
            foreach ($calc['lines'] as $line) {
                if (bccomp($line['computed_amount'], '0.00', 2) <= 0) {
                    continue;
                }

                $idemKey = $batchKey ? "{$batchKey}:R{$line['rule_id']}" : null;
                if ($idemKey !== null) {
                    $existing = AllocationEntitlement::withoutGlobalScopes()
                        ->where('organization_id', $policy->organization_id)
                        ->where('idempotency_key', $idemKey)
                        ->first();
                    if ($existing) {
                        $results[] = $existing;

                        continue;
                    }
                }

                $initialGateStatus = ($line['is_supplier_advance_eligible'] || ! $policy->requires_full_settlement || $isReceivablePaid)
                    ? AllocationEntitlement::GATE_ELIGIBLE
                    : AllocationEntitlement::GATE_WAITING_SETTLEMENT;

                $results[] = AllocationEntitlement::create([
                    'organization_id' => $policy->organization_id,
                    'allocation_policy_id' => $policy->id,
                    'allocation_policy_rule_id' => $line['rule_id'],
                    'receivable_id' => $receivableId,
                    'fund_allocation_id' => $fundAllocationId,
                    'counterparty_id' => $counterpartyId,
                    'recipient_code' => $line['recipient_code'],
                    'grade_band' => $line['grade_band'],
                    'units_count' => (int) ($input['units_count'] ?? 0),
                    'base_amount' => $calc['calculation_basis_amount'],
                    'entitled_amount' => $line['computed_amount'],
                    'disbursed_amount' => '0.00',
                    'is_supplier_advance_eligible' => $line['is_supplier_advance_eligible'],
                    'settlement_gate_status' => $initialGateStatus,
                    'idempotency_key' => $idemKey,
                ]);
            }

            return $results;
        });
    }

    /**
     * Synchronizes entitlement gates when a Receivable reaches PAID (LUNAS).
     */
    public function releaseGatesForPaidReceivable(int $receivableId, int $organizationId): int
    {
        return AllocationEntitlement::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('receivable_id', $receivableId)
            ->where('settlement_gate_status', AllocationEntitlement::GATE_WAITING_SETTLEMENT)
            ->update([
                'settlement_gate_status' => AllocationEntitlement::GATE_ELIGIBLE,
                'updated_at' => now(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resolveCalculationBasis(AllocationPolicy $policy, array $input): string
    {
        $model = AllocationModel::from($policy->allocation_model);

        return match ($model) {
            AllocationModel::PER_UNIT_TARIFF => isset($input['gross_revenue'])
                ? Money::of($input['gross_revenue'])->getAmount()
                : '0.00',
            AllocationModel::GROSS_REVENUE_PERCENT => Money::of($input['gross_revenue'] ?? '0.00')->getAmount(),
            AllocationModel::SUB_ALLOCATION_INTERNAL,
            AllocationModel::SUPPLIER_DISCOUNT_CASHBACK => Money::of($input['pool_amount'] ?? ($input['gross_revenue'] ?? '0.00'))->getAmount(),
            AllocationModel::COMMERCIAL_MARGIN => $this->computeCommercialMargin($input),
        };
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function computeCommercialMargin(array $input): string
    {
        $gross = Money::of($input['gross_revenue'] ?? '0.00')->getAmount();
        $cogs = Money::of($input['cost_of_goods'] ?? '0.00')->getAmount();
        $directCosts = Money::of($input['direct_costs'] ?? '0.00')->getAmount();

        $net = bcsub(bcsub($gross, $cogs, 2), $directCosts, 2);
        if (bccomp($net, '0.00', 2) < 0) {
            throw new InvalidArgumentException("Margin komersial bernilai negatif (Rp {$net}); pembagian keuntungan tidak dapat dilakukan.");
        }

        return $net;
    }

    private function roundHalfUp(string $decimal): string
    {
        $isNegative = str_starts_with($decimal, '-');
        $abs = $isNegative ? substr($decimal, 1) : $decimal;
        $scaled = bcadd($abs, '0.005', 2);

        return ($isNegative && bccomp($scaled, '0.00', 2) > 0) ? "-{$scaled}" : $scaled;
    }
}
