<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\PayrollRunStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollRun extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'payroll_runs';

    protected $fillable = [
        'organization_id',
        'run_number',
        'attendance_period_id',
        'fiscal_period_id',
        'accrual_date',
        'description',
        'staff_count',
        'total_gross_amount',
        'total_penalty_amount',
        'total_recognized_expense',
        'total_withholding_amount',
        'total_net_payable',
        'total_disbursed_amount',
        'status',
        'journal_entry_id',
        'idempotency_key',
        'created_by',
        'approved_by',
        'approved_at',
        'cancelled_by',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'attendance_period_id' => 'integer',
        'fiscal_period_id' => 'integer',
        'accrual_date' => 'date:Y-m-d',
        'staff_count' => 'integer',
        'total_gross_amount' => 'decimal:2',
        'total_penalty_amount' => 'decimal:2',
        'total_recognized_expense' => 'decimal:2',
        'total_withholding_amount' => 'decimal:2',
        'total_net_payable' => 'decimal:2',
        'total_disbursed_amount' => 'decimal:2',
        'status' => PayrollRunStatus::class,
        'journal_entry_id' => 'integer',
        'created_by' => 'integer',
        'approved_by' => 'integer',
        'approved_at' => 'datetime',
        'cancelled_by' => 'integer',
        'cancelled_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function attendancePeriod(): BelongsTo
    {
        return $this->belongsTo(AttendancePeriod::class, 'attendance_period_id');
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PayrollRunItem::class, 'payroll_run_id');
    }

    public function disbursements(): HasMany
    {
        return $this->hasMany(PayrollDisbursement::class, 'payroll_run_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
