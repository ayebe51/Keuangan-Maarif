<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\AttendanceLocationStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceLocation extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'attendance_locations';

    protected $fillable = [
        'organization_id',
        'code',
        'name',
        'address',
        'latitude',
        'longitude',
        'radius_meters',
        'max_gps_accuracy_meters',
        'require_strict_geofence',
        'is_default',
        'status',
        'rejection_reason',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'radius_meters' => 'integer',
        'max_gps_accuracy_meters' => 'integer',
        'require_strict_geofence' => 'boolean',
        'is_default' => 'boolean',
        'status' => AttendanceLocationStatus::class,
        'created_by' => 'integer',
        'approved_by' => 'integer',
        'approved_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function devices(): HasMany
    {
        return $this->hasMany(AttendanceDevice::class, 'attendance_location_id');
    }

    public function scanEvents(): HasMany
    {
        return $this->hasMany(AttendanceScanEvent::class, 'attendance_location_id');
    }

    public function assignedStaffProfiles(): HasMany
    {
        return $this->hasMany(StaffProfile::class, 'assigned_location_id');
    }
}
