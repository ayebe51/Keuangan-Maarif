<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\AttendanceStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceRecord extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'attendance_records';

    protected $fillable = [
        'organization_id',
        'attendance_period_id',
        'staff_profile_id',
        'attendance_date',
        'status',
        'check_in_at',
        'check_out_at',
        'late_minutes',
        'overtime_hours',
        'is_half_day',
        'notes',
        'evidence_path',
        'import_source',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'attendance_period_id' => 'integer',
        'staff_profile_id' => 'integer',
        'attendance_date' => 'date:Y-m-d',
        'status' => AttendanceStatus::class,
        'check_in_at' => 'datetime',
        'check_out_at' => 'datetime',
        'late_minutes' => 'integer',
        'overtime_hours' => 'decimal:2',
        'is_half_day' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AttendancePeriod::class, 'attendance_period_id');
    }

    public function staffProfile(): BelongsTo
    {
        return $this->belongsTo(StaffProfile::class, 'staff_profile_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
