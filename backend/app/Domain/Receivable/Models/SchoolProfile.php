<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SchoolProfile extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'school_profiles';

    protected $fillable = [
        'organization_id',
        'counterparty_id',
        'school_level',
        'affiliation_status',
        'district_name',
        'region_group',
        'headmaster_name',
        'headmaster_phone',
        'briva_customer_id',
        'briva_group_id',
        'briva_group_name',
        'briva_number',
        'briva_registration_no',
        'briva_email_status',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'counterparty_id' => 'integer',
        'school_level' => SchoolLevel::class,
        'affiliation_status' => AffiliationStatus::class,
        'is_active' => 'boolean',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(SchoolStudentEnrollment::class, 'counterparty_id', 'counterparty_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
