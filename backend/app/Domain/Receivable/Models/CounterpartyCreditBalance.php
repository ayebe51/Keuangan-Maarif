<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Receivable\Enums\CreditBalanceStatus;
use App\Domain\Receivable\Enums\CreditBalanceType;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CounterpartyCreditBalance extends Model
{
    use HasFactory;

    protected $table = 'counterparty_credit_balances';

    protected $fillable = [
        'organization_id',
        'counterparty_id',
        'credit_number',
        'credit_type',
        'source_payment_receipt_id',
        'source_bank_transaction_id',
        'source_business_transaction_id',
        'source_receivable_id',
        'source_allocation_id',
        'source_journal_entry_id',
        'currency',
        'original_amount',
        'applied_amount',
        'reversed_amount',
        'available_amount',
        'status',
        'credit_date',
        'notes',
        'metadata',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'counterparty_id' => 'integer',
        'source_payment_receipt_id' => 'integer',
        'source_bank_transaction_id' => 'integer',
        'source_business_transaction_id' => 'integer',
        'source_receivable_id' => 'integer',
        'source_allocation_id' => 'integer',
        'source_journal_entry_id' => 'integer',
        'original_amount' => 'decimal:2',
        'applied_amount' => 'decimal:2',
        'reversed_amount' => 'decimal:2',
        'available_amount' => 'decimal:2',
        'refundable_amount' => 'decimal:2',
        'credit_type' => CreditBalanceType::class,
        'status' => CreditBalanceStatus::class,
        'credit_date' => 'date:Y-m-d',
        'metadata' => 'array',
        'created_by' => 'integer',
        'approved_by' => 'integer',
        'approved_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function sourcePaymentReceipt(): BelongsTo
    {
        return $this->belongsTo(PaymentReceipt::class, 'source_payment_receipt_id');
    }

    public function sourceBankTransaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class, 'source_bank_transaction_id');
    }

    public function sourceBusinessTransaction(): BelongsTo
    {
        return $this->belongsTo(BusinessTransaction::class, 'source_business_transaction_id');
    }

    public function sourceReceivable(): BelongsTo
    {
        return $this->belongsTo(Receivable::class, 'source_receivable_id');
    }

    public function sourceAllocation(): BelongsTo
    {
        return $this->belongsTo(ReceivableAllocation::class, 'source_allocation_id');
    }

    public function sourceJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'source_journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(CreditBalanceLedgerEntry::class, 'credit_balance_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(ReceivableAllocation::class, 'credit_balance_id');
    }

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('organization_id', $tenantId);
    }

    public function scopeForCounterparty(Builder $query, int $counterpartyId): Builder
    {
        return $query->where('counterparty_id', $counterpartyId);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->whereIn('status', [
            CreditBalanceStatus::AVAILABLE->value,
            CreditBalanceStatus::PARTIALLY_APPLIED->value,
        ])->where('available_amount', '>', '0.00');
    }

    public function hasAvailableBalance(): bool
    {
        return $this->status->canBeApplied() && bccomp((string) $this->available_amount, '0.00', 2) > 0;
    }
}
