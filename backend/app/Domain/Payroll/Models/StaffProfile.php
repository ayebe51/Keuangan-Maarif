<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\EmploymentType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StaffProfile extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'staff_profiles';

    protected $fillable = [
        'organization_id',
        'counterparty_id',
        'user_id',
        'employee_code',
        'nik',
        'full_name',
        'position_title',
        'unit_name',
        'employment_type',
        'join_date',
        'end_date',
        'work_days_per_week',
        'default_shift_id',
        'assigned_location_id',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'npwp',
        'ptkp_status',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'counterparty_id' => 'integer',
        'user_id' => 'integer',
        'employment_type' => EmploymentType::class,
        'join_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'work_days_per_week' => 'integer',
        'default_shift_id' => 'integer',
        'assigned_location_id' => 'integer',
        'is_active' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function honorAssignments(): HasMany
    {
        return $this->hasMany(StaffHonorAssignment::class, 'staff_profile_id');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'staff_profile_id');
    }

    public function payrollRunItems(): HasMany
    {
        return $this->hasMany(PayrollRunItem::class, 'staff_profile_id');
    }

    public function defaultShift(): BelongsTo
    {
        return $this->belongsTo(AttendanceShift::class, 'default_shift_id');
    }

    public function assignedLocation(): BelongsTo
    {
        return $this->belongsTo(AttendanceLocation::class, 'assigned_location_id');
    }

    public function badges(): HasMany
    {
        return $this->hasMany(StaffBadge::class, 'staff_profile_id');
    }

    public function devices(): HasMany
    {
        return $this->hasMany(AttendanceDevice::class, 'bound_staff_profile_id');
    }

    public function scanEvents(): HasMany
    {
        return $this->hasMany(AttendanceScanEvent::class, 'staff_profile_id');
    }
}
