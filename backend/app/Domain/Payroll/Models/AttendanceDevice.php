<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\AttendanceDeviceStatus;
use App\Domain\Payroll\Enums\AttendanceDeviceType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceDevice extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'attendance_devices';

    protected $fillable = [
        'organization_id',
        'device_code',
        'device_name',
        'device_type',
        'bound_staff_profile_id',
        'attendance_location_id',
        'device_token_hash',
        'require_selfie',
        'status',
        'rejection_reason',
        'last_seen_at',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'device_type' => AttendanceDeviceType::class,
        'bound_staff_profile_id' => 'integer',
        'attendance_location_id' => 'integer',
        'require_selfie' => 'boolean',
        'status' => AttendanceDeviceStatus::class,
        'last_seen_at' => 'datetime',
        'created_by' => 'integer',
        'approved_by' => 'integer',
        'approved_at' => 'datetime',
    ];

    protected $hidden = [
        'device_token_hash',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function boundStaffProfile(): BelongsTo
    {
        return $this->belongsTo(StaffProfile::class, 'bound_staff_profile_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(AttendanceLocation::class, 'attendance_location_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function scanEvents(): HasMany
    {
        return $this->hasMany(AttendanceScanEvent::class, 'attendance_device_id');
    }
}
