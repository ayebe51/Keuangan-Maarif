<?php

namespace App\Domain\Fund\Models;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundRealizationStatus;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FundRealization extends Model
{
    use BelongsToTenant, HasFactory;

    public const STATUS_DRAFT = FundRealizationStatus::DRAFT->value;

    public const STATUS_PENDING_APPROVAL = FundRealizationStatus::PENDING_APPROVAL->value;

    public const STATUS_POSTED = FundRealizationStatus::POSTED->value;

    public const STATUS_REVERSED = FundRealizationStatus::REVERSED->value;

    public const STATUS_REJECTED = FundRealizationStatus::REJECTED->value;

    public const STATUS_CANCELLED = FundRealizationStatus::CANCELLED->value;

    protected $table = 'fund_realizations';

    protected $fillable = [
        'organization_id',
        'fund_id',
        'fund_allocation_id',
        'fund_commitment_id',
        'allocation_entitlement_id',
        'fiscal_period_id',
        'realization_number',
        'realization_date',
        'counterparty_id',
        'bank_account_id',
        'business_transaction_id',
        'amount',
        'returned_amount',
        'from_committed',
        'description',
        'reference_document',
        'gate_override_reason',
        'status',
        'created_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'posted_by_rule_id',
        'posted_journal_entry_id',
        'reversal_journal_entry_id',
        'reversed_by',
        'reversed_at',
        'reversal_reason',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'idempotency_key',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'returned_amount' => 'decimal:2',
        'from_committed' => 'boolean',
        'realization_date' => 'date:Y-m-d',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'reversed_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    protected $appends = [
        'returnable_amount',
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

    public function commitment(): BelongsTo
    {
        return $this->belongsTo(FundCommitment::class, 'fund_commitment_id');
    }

    public function allocationEntitlement(): BelongsTo
    {
        return $this->belongsTo(AllocationEntitlement::class, 'allocation_entitlement_id');
    }

    public function entitlement(): BelongsTo
    {
        return $this->allocationEntitlement();
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function businessTransaction(): BelongsTo
    {
        return $this->belongsTo(BusinessTransaction::class, 'business_transaction_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function postedByRule(): BelongsTo
    {
        return $this->belongsTo(ClassificationRule::class, 'posted_by_rule_id');
    }

    public function postedJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'posted_journal_entry_id');
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(FundReturn::class, 'fund_realization_id');
    }

    public function getReturnableAmountAttribute(): string
    {
        if ($this->status !== self::STATUS_POSTED) {
            return '0.00';
        }

        return Money::of($this->amount ?? '0.00')
            ->subtract(Money::of($this->returned_amount ?? '0.00'))
            ->getAmount();
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isPendingApproval(): bool
    {
        return $this->status === self::STATUS_PENDING_APPROVAL;
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    public function isReversed(): bool
    {
        return $this->status === self::STATUS_REVERSED;
    }
}
