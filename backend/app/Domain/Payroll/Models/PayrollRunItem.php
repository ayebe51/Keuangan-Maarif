<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\PayrollPaymentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollRunItem extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'payroll_run_items';

    protected $fillable = [
        'organization_id',
        'payroll_run_id',
        'staff_profile_id',
        'staff_honor_assignment_id',
        'slip_number',
        'days_hadir',
        'days_terlambat',
        'total_late_minutes',
        'days_izin',
        'days_sakit',
        'days_cuti',
        'days_alpa',
        'days_tugas_luar',
        'total_overtime_hours',
        'effective_attendance_days',
        'gross_earning_amount',
        'attendance_penalty_amount',
        'recognized_expense_amount',
        'withholding_amount',
        'net_payable_amount',
        'disbursed_amount',
        'payment_status',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'payroll_run_id' => 'integer',
        'staff_profile_id' => 'integer',
        'staff_honor_assignment_id' => 'integer',
        'days_hadir' => 'integer',
        'days_terlambat' => 'integer',
        'total_late_minutes' => 'integer',
        'days_izin' => 'integer',
        'days_sakit' => 'integer',
        'days_cuti' => 'integer',
        'days_alpa' => 'integer',
        'days_tugas_luar' => 'integer',
        'total_overtime_hours' => 'decimal:2',
        'effective_attendance_days' => 'decimal:2',
        'gross_earning_amount' => 'decimal:2',
        'attendance_penalty_amount' => 'decimal:2',
        'recognized_expense_amount' => 'decimal:2',
        'withholding_amount' => 'decimal:2',
        'net_payable_amount' => 'decimal:2',
        'disbursed_amount' => 'decimal:2',
        'payment_status' => PayrollPaymentStatus::class,
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function staffProfile(): BelongsTo
    {
        return $this->belongsTo(StaffProfile::class, 'staff_profile_id');
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(StaffHonorAssignment::class, 'staff_honor_assignment_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollRunItemLine::class, 'payroll_run_item_id');
    }

    public function disbursementItems(): HasMany
    {
        return $this->hasMany(PayrollDisbursementItem::class, 'payroll_run_item_id');
    }
}
