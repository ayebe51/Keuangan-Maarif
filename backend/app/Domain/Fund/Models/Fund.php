<?php

namespace App\Domain\Fund\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Fund\Enums\FundStatus;
use App\Domain\Fund\Enums\FundType;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Program\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Fund extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    public const TYPE_RESTRICTED = FundType::RESTRICTED->value;

    public const TYPE_UNRESTRICTED = FundType::UNRESTRICTED->value;

    public const TYPE_TEMPORARILY_RESTRICTED = FundType::TEMPORARILY_RESTRICTED->value;

    public const STATUS_ACTIVE = FundStatus::ACTIVE->value;

    public const STATUS_COMPLETED = FundStatus::COMPLETED->value;

    public const STATUS_CANCELLED = FundStatus::CANCELLED->value;

    public const ALL_TYPES = [
        self::TYPE_RESTRICTED,
        self::TYPE_UNRESTRICTED,
        self::TYPE_TEMPORARILY_RESTRICTED,
    ];

    public const ALL_STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    /**
     * Reserved GL control account codes belonging exclusively to other domains
     * (2200 = Phase 7/8 Unapplied Cash / Credit Balance; 1210 = Phase 8 Receivable).
     */
    public const RESERVED_NON_FUND_ACCOUNT_CODES = ['2200', '1210'];

    protected $table = 'funds';

    protected $fillable = [
        'organization_id',
        'code',
        'name',
        'fund_type',
        'account_id',
        'program_id',
        'academic_year',
        'legacy_code',
        'start_date',
        'end_date',
        'budget_amount',
        'allow_deficit',
        'description',
        'status',
        'is_active',
        'closed_at',
        'closed_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'allow_deficit' => 'boolean',
        'budget_amount' => 'string',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'closed_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(FundAllocation::class, 'fund_id');
    }

    public function isActive(): bool
    {
        return $this->is_active && $this->status === self::STATUS_ACTIVE;
    }

    public function isClosed(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_CANCELLED], true);
    }
}
