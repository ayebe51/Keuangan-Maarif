<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Receivable\Enums\PaymentMethod;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentReceipt extends Model
{
    use HasFactory;

    protected $table = 'payment_receipts';

    protected $fillable = [
        'organization_id',
        'receipt_number',
        'bank_transaction_id',
        'business_transaction_id',
        'gl_journal_entry_id',
        'bank_account_id',
        'counterparty_id',
        'receipt_date',
        'amount',
        'allocated_amount',
        'overpayment_amount',
        'unallocated_amount',
        'currency',
        'payment_method',
        'status',
        'reference_number',
        'payer_name',
        'payer_account',
        'description',
        'review_reason',
        'metadata',
        'created_by',
        'confirmed_by',
        'confirmed_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'bank_transaction_id' => 'integer',
        'business_transaction_id' => 'integer',
        'gl_journal_entry_id' => 'integer',
        'bank_account_id' => 'integer',
        'counterparty_id' => 'integer',
        'amount' => 'decimal:2',
        'allocated_amount' => 'decimal:2',
        'overpayment_amount' => 'decimal:2',
        'unallocated_amount' => 'decimal:2',
        'receipt_date' => 'date:Y-m-d',
        'payment_method' => PaymentMethod::class,
        'status' => PaymentReceiptStatus::class,
        'metadata' => 'array',
        'confirmed_at' => 'datetime',
        'created_by' => 'integer',
        'confirmed_by' => 'integer',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function bankTransaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function businessTransaction(): BelongsTo
    {
        return $this->belongsTo(BusinessTransaction::class, 'business_transaction_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ReceivableAllocation::class, 'payment_receipt_id');
    }

    public function creditBalances(): HasMany
    {
        return $this->hasMany(CounterpartyCreditBalance::class, 'source_payment_receipt_id');
    }

    public function glJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'gl_journal_entry_id');
    }

    public function getAvailableBalance(): string
    {
        return (string) $this->unallocated_amount;
    }

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('organization_id', $tenantId);
    }

    public function scopeStatus(Builder $query, PaymentReceiptStatus|string $status): Builder
    {
        $val = $status instanceof PaymentReceiptStatus ? $status->value : $status;

        return $query->where('status', $val);
    }

    public function isFullyAllocated(): bool
    {
        return $this->status === PaymentReceiptStatus::ALLOCATED || bccomp((string) $this->unallocated_amount, '0.00', 2) <= 0;
    }
}
