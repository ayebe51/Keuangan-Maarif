<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\AttendancePeriodStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AttendancePeriod extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'attendance_periods';

    protected $fillable = [
        'organization_id',
        'code',
        'name',
        'period_year',
        'period_month',
        'start_date',
        'end_date',
        'fiscal_period_id',
        'standard_working_days',
        'status',
        'notes',
        'created_by',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'locked_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'period_year' => 'integer',
        'period_month' => 'integer',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'fiscal_period_id' => 'integer',
        'standard_working_days' => 'integer',
        'status' => AttendancePeriodStatus::class,
        'created_by' => 'integer',
        'submitted_by' => 'integer',
        'submitted_at' => 'datetime',
        'approved_by' => 'integer',
        'approved_at' => 'datetime',
        'locked_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'attendance_period_id');
    }

    public function payrollRun(): HasOne
    {
        return $this->hasOne(PayrollRun::class, 'attendance_period_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
