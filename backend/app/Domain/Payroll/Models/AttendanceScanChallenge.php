<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceScanChallenge extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'attendance_scan_challenges';

    protected $fillable = [
        'organization_id',
        'attendance_device_id',
        'user_id',
        'nonce_hash',
        'expires_at',
        'consumed_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'attendance_device_id' => 'integer',
        'user_id' => 'integer',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    protected $hidden = [
        'nonce_hash',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'attendance_device_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
