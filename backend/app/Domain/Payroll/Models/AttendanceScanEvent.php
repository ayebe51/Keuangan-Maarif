<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\AttendanceMode;
use App\Domain\Payroll\Enums\AttendanceScanAction;
use App\Domain\Payroll\Enums\ScanLocationFlag;
use App\Domain\Payroll\Enums\ScanVerificationStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceScanEvent extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'attendance_scan_events';

    protected $fillable = [
        'organization_id',
        'attendance_period_id',
        'attendance_record_id',
        'attendance_location_id',
        'staff_profile_id',
        'staff_badge_id',
        'attendance_device_id',
        'attendance_mode',
        'external_duty_reason',
        'scan_action',
        'verification_status',
        'rejection_reason',
        'scanned_at',
        'computed_status',
        'computed_late_minutes',
        'snapshot_path',
        'snapshot_sha256',
        'latitude',
        'longitude',
        'gps_accuracy_meters',
        'distance_meters',
        'location_flag',
        'ip_address',
        'idempotency_key',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'attendance_period_id' => 'integer',
        'attendance_record_id' => 'integer',
        'attendance_location_id' => 'integer',
        'staff_profile_id' => 'integer',
        'staff_badge_id' => 'integer',
        'attendance_device_id' => 'integer',
        'attendance_mode' => AttendanceMode::class,
        'scan_action' => AttendanceScanAction::class,
        'verification_status' => ScanVerificationStatus::class,
        'scanned_at' => 'datetime',
        'computed_late_minutes' => 'integer',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'gps_accuracy_meters' => 'decimal:2',
        'distance_meters' => 'decimal:2',
        'location_flag' => ScanLocationFlag::class,
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function attendancePeriod(): BelongsTo
    {
        return $this->belongsTo(AttendancePeriod::class, 'attendance_period_id');
    }

    public function attendanceRecord(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'attendance_record_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(AttendanceLocation::class, 'attendance_location_id');
    }

    public function staffProfile(): BelongsTo
    {
        return $this->belongsTo(StaffProfile::class, 'staff_profile_id');
    }

    public function badge(): BelongsTo
    {
        return $this->belongsTo(StaffBadge::class, 'staff_badge_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'attendance_device_id');
    }
}
