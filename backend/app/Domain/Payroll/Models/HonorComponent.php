<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\DeductionCategory;
use App\Domain\Payroll\Enums\HonorCalculationMode;
use App\Domain\Payroll\Enums\HonorComponentType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HonorComponent extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'honor_components';

    protected $fillable = [
        'organization_id',
        'code',
        'name',
        'component_type',
        'deduction_category',
        'calculation_mode',
        'default_amount',
        'expense_account_id',
        'is_taxable',
        'sort_order',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'component_type' => HonorComponentType::class,
        'deduction_category' => DeductionCategory::class,
        'calculation_mode' => HonorCalculationMode::class,
        'default_amount' => 'decimal:2',
        'expense_account_id' => 'integer',
        'is_taxable' => 'boolean',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
