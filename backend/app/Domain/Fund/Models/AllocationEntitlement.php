<?php

namespace App\Domain\Fund\Models;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Receivable\Models\Receivable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AllocationEntitlement extends Model
{
    use BelongsToTenant;

    public const GATE_WAITING_SETTLEMENT = 'WAITING_SETTLEMENT';

    public const GATE_ELIGIBLE = 'ELIGIBLE';

    public const GATE_ADVANCE_PAID = 'ADVANCE_PAID';

    public const GATE_DISBURSED = 'DISBURSED';

    protected $table = 'allocation_entitlements';

    protected $fillable = [
        'organization_id',
        'allocation_policy_id',
        'allocation_policy_rule_id',
        'receivable_id',
        'fund_allocation_id',
        'counterparty_id',
        'recipient_code',
        'grade_band',
        'units_count',
        'base_amount',
        'entitled_amount',
        'disbursed_amount',
        'is_supplier_advance_eligible',
        'settlement_gate_status',
        'idempotency_key',
    ];

    protected $casts = [
        'units_count' => 'integer',
        'base_amount' => 'decimal:2',
        'entitled_amount' => 'decimal:2',
        'disbursed_amount' => 'decimal:2',
        'is_supplier_advance_eligible' => 'boolean',
    ];

    public function policy(): BelongsTo
    {
        return $this->belongsTo(AllocationPolicy::class, 'allocation_policy_id');
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AllocationPolicyRule::class, 'allocation_policy_rule_id');
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(Receivable::class, 'receivable_id');
    }

    public function fundAllocation(): BelongsTo
    {
        return $this->belongsTo(FundAllocation::class, 'fund_allocation_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }
}
