<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\DeductionCategory;
use App\Domain\Payroll\Enums\HonorCalculationMode;
use App\Domain\Payroll\Enums\HonorComponentType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollRunItemLine extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'payroll_run_item_lines';

    protected $fillable = [
        'organization_id',
        'payroll_run_item_id',
        'honor_component_id',
        'component_code',
        'component_name',
        'component_type',
        'deduction_category',
        'calculation_mode',
        'quantity',
        'unit_rate',
        'line_amount',
        'account_id',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'payroll_run_item_id' => 'integer',
        'honor_component_id' => 'integer',
        'component_type' => HonorComponentType::class,
        'deduction_category' => DeductionCategory::class,
        'calculation_mode' => HonorCalculationMode::class,
        'quantity' => 'decimal:2',
        'unit_rate' => 'decimal:2',
        'line_amount' => 'decimal:2',
        'account_id' => 'integer',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function runItem(): BelongsTo
    {
        return $this->belongsTo(PayrollRunItem::class, 'payroll_run_item_id');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(HonorComponent::class, 'honor_component_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }
}
