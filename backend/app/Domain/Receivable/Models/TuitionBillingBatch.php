<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TuitionBillingBatchStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TuitionBillingBatch extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'tuition_billing_batches';

    protected $fillable = [
        'organization_id',
        'batch_number',
        'academic_year_id',
        'semester',
        'billing_period',
        'school_level_filter',
        'issue_date',
        'due_date',
        'fiscal_period_id',
        'total_schools',
        'total_students',
        'total_amount',
        'status',
        'cancellation_reason',
        'notes',
        'created_by',
        'approved_by',
        'approved_at',
        'issued_at',
        'cancelled_by',
        'cancelled_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'academic_year_id' => 'integer',
        'semester' => 'integer',
        'fiscal_period_id' => 'integer',
        'school_level_filter' => SchoolLevel::class,
        'issue_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'total_schools' => 'integer',
        'total_students' => 'integer',
        'total_amount' => 'decimal:2',
        'status' => TuitionBillingBatchStatus::class,
        'approved_at' => 'datetime',
        'issued_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'academic_year_id');
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TuitionBillingBatchItem::class, 'batch_id');
    }

    public function brivaExports(): HasMany
    {
        return $this->hasMany(BrivaExportBatch::class, 'batch_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
