<?php

namespace App\Domain\Reconciliation\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReconciliationMatchGroup extends Model
{
    use BelongsToTenant, HasFactory;

    public const STATUS_SUGGESTED = 'suggested';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_UNMATCHED = 'unmatched';

    public const TYPE_MANY_BANK_TO_ONE_LEDGER = 'many_bank_to_one_ledger';

    public const TYPE_ONE_BANK_TO_MANY_LEDGER = 'one_bank_to_many_ledger';

    public const TYPE_MANY_TO_MANY = 'many_to_many';

    protected $table = 'reconciliation_match_groups';

    protected $fillable = [
        'organization_id',
        'reconciliation_id',
        'group_code',
        'match_level',
        'group_type',
        'bank_total',
        'ledger_total',
        'status',
        'evidence',
        'metadata',
        'created_by',
        'confirmed_by',
        'confirmed_at',
    ];

    protected $casts = [
        'bank_total' => 'decimal:2',
        'ledger_total' => 'decimal:2',
        'metadata' => 'array',
        'confirmed_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(Reconciliation::class, 'reconciliation_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReconciliationItem::class, 'match_group_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
