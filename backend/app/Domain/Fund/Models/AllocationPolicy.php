<?php

namespace App\Domain\Fund\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AllocationPolicy extends Model
{
    use BelongsToTenant;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_ARCHIVED = 'archived';

    protected $table = 'allocation_policies';

    protected $fillable = [
        'organization_id',
        'policy_code',
        'name',
        'academic_year',
        'effective_from',
        'effective_to',
        'source_type',
        'allocation_model',
        'calculation_basis',
        'requires_full_settlement',
        'allow_supplier_advance',
        'status',
        'notes',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'effective_from' => 'date:Y-m-d',
        'effective_to' => 'date:Y-m-d',
        'requires_full_settlement' => 'boolean',
        'allow_supplier_advance' => 'boolean',
        'approved_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function rules(): HasMany
    {
        return $this->hasMany(AllocationPolicyRule::class, 'allocation_policy_id')->orderBy('layer_level')->orderBy('sort_order');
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
