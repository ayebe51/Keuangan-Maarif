<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Receivable\Enums\CreditLedgerEventType;
use App\Domain\Receivable\Exceptions\ImmutableLedgerException;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditBalanceLedgerEntry extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'credit_balance_ledger_entries';

    protected $fillable = [
        'organization_id',
        'credit_balance_id',
        'counterparty_id',
        'payment_receipt_id',
        'bank_transaction_id',
        'receivable_id',
        'receivable_allocation_id',
        'journal_entry_id',
        'entry_date',
        'event_type',
        'credit_amount',
        'debit_amount',
        'running_balance',
        'currency',
        'idempotency_key',
        'notes',
        'metadata',
        'created_by',
        'created_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'credit_balance_id' => 'integer',
        'counterparty_id' => 'integer',
        'payment_receipt_id' => 'integer',
        'bank_transaction_id' => 'integer',
        'receivable_id' => 'integer',
        'receivable_allocation_id' => 'integer',
        'journal_entry_id' => 'integer',
        'credit_amount' => 'decimal:2',
        'debit_amount' => 'decimal:2',
        'running_balance' => 'decimal:2',
        'entry_date' => 'date:Y-m-d',
        'event_type' => CreditLedgerEventType::class,
        'metadata' => 'array',
        'created_by' => 'integer',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new ImmutableLedgerException('credit_balance_ledger_entries');
        });

        static::deleting(function (): void {
            throw new ImmutableLedgerException('credit_balance_ledger_entries');
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function creditBalance(): BelongsTo
    {
        return $this->belongsTo(CounterpartyCreditBalance::class, 'credit_balance_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function paymentReceipt(): BelongsTo
    {
        return $this->belongsTo(PaymentReceipt::class, 'payment_receipt_id');
    }

    public function bankTransaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(Receivable::class, 'receivable_id');
    }

    public function receivableAllocation(): BelongsTo
    {
        return $this->belongsTo(ReceivableAllocation::class, 'receivable_allocation_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
