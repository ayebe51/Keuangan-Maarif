<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\StaffBadgeStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StaffBadge extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'staff_badges';

    protected $fillable = [
        'organization_id',
        'staff_profile_id',
        'badge_uid',
        'badge_version',
        'hmac_digest',
        'status',
        'issued_at',
        'expires_at',
        'revoked_at',
        'revocation_reason',
        'issued_by',
        'revoked_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'staff_profile_id' => 'integer',
        'badge_version' => 'integer',
        'status' => StaffBadgeStatus::class,
        'issued_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'issued_by' => 'integer',
        'revoked_by' => 'integer',
    ];

    protected $hidden = [
        'hmac_digest',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function staffProfile(): BelongsTo
    {
        return $this->belongsTo(StaffProfile::class, 'staff_profile_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function scanEvents(): HasMany
    {
        return $this->hasMany(AttendanceScanEvent::class, 'staff_badge_id');
    }
}
