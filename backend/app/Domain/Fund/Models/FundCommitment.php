<?php

namespace App\Domain\Fund\Models;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundCommitmentStatus;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FundCommitment extends Model
{
    use BelongsToTenant, HasFactory;

    public const STATUS_DRAFT = FundCommitmentStatus::DRAFT->value;

    public const STATUS_ACTIVE = FundCommitmentStatus::ACTIVE->value;

    public const STATUS_PARTIALLY_REALIZED = FundCommitmentStatus::PARTIALLY_REALIZED->value;

    public const STATUS_REALIZED = FundCommitmentStatus::REALIZED->value;

    public const STATUS_RELEASED = FundCommitmentStatus::RELEASED->value;

    public const STATUS_CANCELLED = FundCommitmentStatus::CANCELLED->value;

    protected $table = 'fund_commitments';

    protected $fillable = [
        'organization_id',
        'fund_id',
        'fund_allocation_id',
        'commitment_number',
        'commitment_date',
        'expires_at',
        'counterparty_id',
        'description',
        'reference_document',
        'committed_amount',
        'realized_amount',
        'released_amount',
        'status',
        'created_by',
        'approved_by',
        'approved_at',
        'released_by',
        'released_at',
        'release_reason',
        'idempotency_key',
    ];

    protected $casts = [
        'committed_amount' => 'decimal:2',
        'realized_amount' => 'decimal:2',
        'released_amount' => 'decimal:2',
        'commitment_date' => 'date:Y-m-d',
        'expires_at' => 'date:Y-m-d',
        'approved_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    protected $appends = [
        'remaining_amount',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class, 'fund_id');
    }

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(FundAllocation::class, 'fund_allocation_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function realizations(): HasMany
    {
        return $this->hasMany(FundRealization::class, 'fund_commitment_id');
    }

    public function getRemainingAmountAttribute(): string
    {
        if (in_array($this->status, [self::STATUS_CANCELLED, self::STATUS_RELEASED, self::STATUS_REALIZED], true)) {
            return '0.00';
        }

        $committed = Money::of($this->committed_amount ?? '0.00');
        $realized = Money::of($this->realized_amount ?? '0.00');
        $released = Money::of($this->released_amount ?? '0.00');

        return $committed->subtract($realized)->subtract($released)->getAmount();
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isReleasable(): bool
    {
        return in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_PARTIALLY_REALIZED], true);
    }

    public function isRealizable(): bool
    {
        return in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_PARTIALLY_REALIZED], true);
    }
}
