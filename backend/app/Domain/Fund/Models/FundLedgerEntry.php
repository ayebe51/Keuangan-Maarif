<?php

namespace App\Domain\Fund\Models;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundLedgerEventType;
use App\Domain\Fund\Exceptions\ImmutableFundLedgerException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FundLedgerEntry extends Model
{
    use BelongsToTenant, HasFactory;

    public $timestamps = false;

    protected $table = 'fund_ledger_entries';

    protected $fillable = [
        'organization_id',
        'fund_id',
        'fund_allocation_id',
        'entry_date',
        'event_type',
        'source_type',
        'source_id',
        'journal_entry_id',
        'bank_account_id',
        'counterparty_id',
        'credit_amount',
        'debit_amount',
        'commitment_delta',
        'running_gl_balance',
        'running_available_balance',
        'description',
        'created_by',
        'created_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'fund_id' => 'integer',
        'fund_allocation_id' => 'integer',
        'source_id' => 'integer',
        'journal_entry_id' => 'integer',
        'bank_account_id' => 'integer',
        'counterparty_id' => 'integer',
        'credit_amount' => 'decimal:2',
        'debit_amount' => 'decimal:2',
        'commitment_delta' => 'decimal:2',
        'running_gl_balance' => 'decimal:2',
        'running_available_balance' => 'decimal:2',
        'entry_date' => 'date:Y-m-d',
        'created_at' => 'datetime',
        'event_type' => FundLedgerEventType::class,
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new ImmutableFundLedgerException;
        });

        static::deleting(function (): void {
            throw new ImmutableFundLedgerException;
        });
    }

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

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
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
}
