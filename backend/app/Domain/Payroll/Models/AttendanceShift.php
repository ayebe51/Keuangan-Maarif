<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceShift extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'attendance_shifts';

    protected $fillable = [
        'organization_id',
        'code',
        'name',
        'timezone',
        'work_start_time',
        'work_end_time',
        'late_grace_minutes',
        'scan_cooldown_minutes',
        'min_checkout_minutes_after_checkin',
        'is_default',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'late_grace_minutes' => 'integer',
        'scan_cooldown_minutes' => 'integer',
        'min_checkout_minutes_after_checkin' => 'integer',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function staffProfiles(): HasMany
    {
        return $this->hasMany(StaffProfile::class, 'default_shift_id');
    }
}
