<?php

namespace App\Domain\Fund\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AllocationPolicyRule extends Model
{
    use BelongsToTenant;

    public const RATE_FIXED_PER_UNIT = 'FIXED_PER_UNIT';

    public const RATE_PERCENTAGE = 'PERCENTAGE';

    protected $table = 'allocation_policy_rules';

    protected $fillable = [
        'organization_id',
        'allocation_policy_id',
        'layer_level',
        'grade_band',
        'recipient_code',
        'recipient_name',
        'is_supplier_advance_eligible',
        'rate_mode',
        'rate_value',
        'target_fund_id',
        'target_account_id',
        'sort_order',
    ];

    protected $casts = [
        'layer_level' => 'integer',
        'is_supplier_advance_eligible' => 'boolean',
        'rate_value' => 'decimal:4',
        'sort_order' => 'integer',
    ];

    public function policy(): BelongsTo
    {
        return $this->belongsTo(AllocationPolicy::class, 'allocation_policy_id');
    }

    public function targetFund(): BelongsTo
    {
        return $this->belongsTo(Fund::class, 'target_fund_id');
    }

    public function targetAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'target_account_id');
    }
}
