<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Receivable\Enums\ReceivableLedgerEntryType;
use App\Domain\Receivable\Exceptions\ImmutableLedgerException;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceivableLedgerEntry extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'receivable_ledger_entries';

    protected $fillable = [
        'organization_id',
        'receivable_id',
        'counterparty_id',
        'entry_date',
        'entry_type',
        'debit_amount',
        'credit_amount',
        'running_balance',
        'reference_type',
        'reference_id',
        'journal_entry_id',
        'notes',
        'created_by',
        'created_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'receivable_id' => 'integer',
        'counterparty_id' => 'integer',
        'debit_amount' => 'decimal:2',
        'credit_amount' => 'decimal:2',
        'running_balance' => 'decimal:2',
        'entry_date' => 'date:Y-m-d',
        'created_at' => 'datetime',
        'entry_type' => ReceivableLedgerEntryType::class,
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new ImmutableLedgerException('receivable_ledger_entries');
        });

        static::deleting(function (): void {
            throw new ImmutableLedgerException('receivable_ledger_entries');
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(Receivable::class, 'receivable_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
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
