<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Models\Organization;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ReceivableAllocation extends Model
{
    use HasFactory;

    protected $table = 'receivable_allocations';

    protected $fillable = [
        'organization_id',
        'receivable_id',
        'payment_receipt_id',
        'credit_balance_id',
        'business_transaction_id',
        'journal_entry_id',
        'journal_line_id',
        'allocation_number',
        'idempotency_key',
        'allocation_date',
        'amount',
        'overpayment_amount',
        'allocation_type',
        'status',
        'notes',
        'reversal_journal_entry_id',
        'reversed_at',
        'reversed_by',
        'created_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'receivable_id' => 'integer',
        'payment_receipt_id' => 'integer',
        'credit_balance_id' => 'integer',
        'business_transaction_id' => 'integer',
        'journal_entry_id' => 'integer',
        'journal_line_id' => 'integer',
        'amount' => 'decimal:2',
        'overpayment_amount' => 'decimal:2',
        'allocation_date' => 'date:Y-m-d',
        'status' => AllocationStatus::class,
        'reversed_at' => 'datetime',
        'created_by' => 'integer',
        'reversed_by' => 'integer',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(Receivable::class, 'receivable_id');
    }

    public function paymentReceipt(): BelongsTo
    {
        return $this->belongsTo(PaymentReceipt::class, 'payment_receipt_id');
    }

    public function creditBalance(): BelongsTo
    {
        return $this->belongsTo(CounterpartyCreditBalance::class, 'credit_balance_id');
    }

    public function generatedOverpaymentCredit(): HasOne
    {
        return $this->hasOne(CounterpartyCreditBalance::class, 'source_allocation_id');
    }

    public function businessTransaction(): BelongsTo
    {
        return $this->belongsTo(BusinessTransaction::class, 'business_transaction_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('organization_id', $tenantId);
    }

    public function isAllocated(): bool
    {
        return $this->status === AllocationStatus::ALLOCATED;
    }

    public function isReversed(): bool
    {
        return $this->status === AllocationStatus::REVERSED;
    }
}
