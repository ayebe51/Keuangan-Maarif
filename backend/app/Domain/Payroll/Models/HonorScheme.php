<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\HonorSchemeStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HonorScheme extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'honor_schemes';

    protected $fillable = [
        'organization_id',
        'code',
        'name',
        'description',
        'effective_from',
        'effective_to',
        'status',
        'rejection_reason',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'effective_from' => 'date:Y-m-d',
        'effective_to' => 'date:Y-m-d',
        'status' => HonorSchemeStatus::class,
        'created_by' => 'integer',
        'approved_by' => 'integer',
        'approved_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(HonorSchemeItem::class, 'honor_scheme_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(StaffHonorAssignment::class, 'honor_scheme_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
