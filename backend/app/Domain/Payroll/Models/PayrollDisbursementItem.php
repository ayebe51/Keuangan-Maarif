<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollDisbursementItem extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'payroll_disbursement_items';

    protected $fillable = [
        'organization_id',
        'payroll_disbursement_id',
        'payroll_run_item_id',
        'amount',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'payroll_disbursement_id' => 'integer',
        'payroll_run_item_id' => 'integer',
        'amount' => 'decimal:2',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function disbursement(): BelongsTo
    {
        return $this->belongsTo(PayrollDisbursement::class, 'payroll_disbursement_id');
    }

    public function runItem(): BelongsTo
    {
        return $this->belongsTo(PayrollRunItem::class, 'payroll_run_item_id');
    }
}
