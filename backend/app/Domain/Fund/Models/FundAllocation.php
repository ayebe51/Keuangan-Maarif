<?php

namespace App\Domain\Fund\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Fund\Enums\FundAllocationSourceType;
use App\Domain\Fund\Enums\FundAllocationStatus;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FundAllocation extends Model
{
    use BelongsToTenant, HasFactory;

    public const STATUS_DRAFT = FundAllocationStatus::DRAFT->value;

    public const STATUS_PENDING_APPROVAL = FundAllocationStatus::PENDING_APPROVAL->value;

    public const STATUS_ACTIVE = FundAllocationStatus::ACTIVE->value;

    public const STATUS_COMPLETED = FundAllocationStatus::COMPLETED->value;

    public const STATUS_CANCELLED = FundAllocationStatus::CANCELLED->value;

    public const STATUS_REJECTED = FundAllocationStatus::REJECTED->value;

    public const STATUS_REVERSED = FundAllocationStatus::REVERSED->value;

    public const SOURCE_CASH_RECEIPT = FundAllocationSourceType::CASH_RECEIPT->value;

    public const SOURCE_INTERNAL_EARMARK = FundAllocationSourceType::INTERNAL_EARMARK->value;

    public const SOURCE_OPENING_BALANCE = FundAllocationSourceType::OPENING_BALANCE->value;

    public const SOURCE_REALLOCATION = FundAllocationSourceType::REALLOCATION->value;

    protected $table = 'fund_allocations';

    protected $fillable = [
        'organization_id',
        'fund_id',
        'fiscal_period_id',
        'allocation_number',
        'allocation_date',
        'source_type',
        'source_account_id',
        'bank_account_id',
        'business_transaction_id',
        'description',
        'reference_document',
        'allocated_amount',
        'committed_amount',
        'disbursed_amount',
        'returned_amount',
        'status',
        'created_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'posted_journal_entry_id',
        'reversal_journal_entry_id',
        'idempotency_key',
    ];

    protected $casts = [
        'allocated_amount' => 'decimal:2',
        'committed_amount' => 'decimal:2',
        'disbursed_amount' => 'decimal:2',
        'returned_amount' => 'decimal:2',
        'allocation_date' => 'date:Y-m-d',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    protected $appends = [
        'available_amount',
        'gl_carrying_balance',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class, 'fund_id');
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    public function sourceAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'source_account_id');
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

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function postedJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'posted_journal_entry_id');
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(FundLedgerEntry::class, 'fund_allocation_id');
    }

    public function commitments(): HasMany
    {
        return $this->hasMany(FundCommitment::class, 'fund_allocation_id');
    }

    public function realizations(): HasMany
    {
        return $this->hasMany(FundRealization::class, 'fund_allocation_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(FundReturn::class, 'fund_allocation_id');
    }

    /**
     * Invariant: available = allocated - committed - disbursed + returned
     * Reversed/cancelled/draft/pending/rejected allocations have 0.00 spendable available when not active,
     * while preserving exact mathematical calculation for active/completed allocations.
     */
    public function getAvailableAmountAttribute(): string
    {
        if (in_array($this->status, [self::STATUS_CANCELLED, self::STATUS_REVERSED], true)) {
            return '0.00';
        }

        $allocated = Money::of($this->allocated_amount ?? '0.00');
        $committed = Money::of($this->committed_amount ?? '0.00');
        $disbursed = Money::of($this->disbursed_amount ?? '0.00');
        $returned = Money::of($this->returned_amount ?? '0.00');

        return $allocated
            ->subtract($committed)
            ->subtract($disbursed)
            ->add($returned)
            ->getAmount();
    }

    /**
     * Invariant: gl_carrying_balance = allocated - disbursed + returned
     * Only active/completed posted allocations carry GL balance.
     */
    public function getGlCarryingBalanceAttribute(): string
    {
        if (in_array($this->status, [self::STATUS_DRAFT, self::STATUS_PENDING_APPROVAL, self::STATUS_REJECTED, self::STATUS_CANCELLED, self::STATUS_REVERSED], true)) {
            return '0.00';
        }

        $allocated = Money::of($this->allocated_amount ?? '0.00');
        $disbursed = Money::of($this->disbursed_amount ?? '0.00');
        $returned = Money::of($this->returned_amount ?? '0.00');

        return $allocated
            ->subtract($disbursed)
            ->add($returned)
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

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isReversed(): bool
    {
        return $this->status === self::STATUS_REVERSED;
    }
}
