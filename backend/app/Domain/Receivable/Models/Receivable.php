<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Receivable extends Model
{
    use HasFactory;

    protected $table = 'receivables';

    protected $fillable = [
        'organization_id',
        'fiscal_period_id',
        'counterparty_id',
        'bank_account_id',
        'program_id',
        'receivable_number',
        'receivable_type',
        'billing_period',
        'issue_date',
        'due_date',
        'subtotal_amount',
        'discount_amount',
        'original_amount',
        'paid_amount',
        'waived_amount',
        'outstanding_amount',
        'status',
        'description',
        'posted_journal_entry_id',
        'approved_by',
        'approved_at',
        'created_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'fiscal_period_id' => 'integer',
        'counterparty_id' => 'integer',
        'bank_account_id' => 'integer',
        'program_id' => 'integer',
        'subtotal_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'original_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'waived_amount' => 'decimal:2',
        'outstanding_amount' => 'decimal:2',
        'issue_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'approved_at' => 'datetime',
        'status' => InvoiceStatus::class,
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class);
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class, 'receivable_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(ReceivableLedgerEntry::class, 'receivable_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ReceivableAllocation::class, 'receivable_id');
    }

    public function waivers(): HasMany
    {
        return $this->hasMany(ReceivableWaiver::class, 'receivable_id');
    }

    public function postedJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'posted_journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('organization_id', $tenantId);
    }

    public function scopeStatus(Builder $query, InvoiceStatus|string $status): Builder
    {
        $val = $status instanceof InvoiceStatus ? $status->value : $status;

        return $query->where('status', $val);
    }

    public function scopeForCounterparty(Builder $query, int $counterpartyId): Builder
    {
        return $query->where('counterparty_id', $counterpartyId);
    }

    public function isIssued(): bool
    {
        return in_array($this->status, [
            InvoiceStatus::ISSUED,
            InvoiceStatus::PARTIALLY_PAID,
            InvoiceStatus::PAID,
            InvoiceStatus::OVERDUE,
            InvoiceStatus::OUTSTANDING,
        ], true);
    }

    public function recalculateTotals(): void
    {
        $subtotal = '0.00';
        foreach ($this->items as $item) {
            $subtotal = bcadd($subtotal, (string) $item->amount, 2);
        }

        $discount = (string) ($this->discountAmount ?? $this->discount_amount ?? '0.00');
        $original = bcsub($subtotal, $discount, 2);
        if (bccomp($original, '0.00', 2) < 0) {
            $original = '0.00';
        }

        $paid = (string) ($this->paid_amount ?? '0.00');
        $waived = (string) ($this->waived_amount ?? '0.00');
        $outstanding = bcsub(bcsub($original, $paid, 2), $waived, 2);
        if (bccomp($outstanding, '0.00', 2) < 0) {
            $outstanding = '0.00';
        }

        $this->subtotal_amount = $subtotal;
        $this->discount_amount = $discount;
        $this->original_amount = $original;
        $this->outstanding_amount = $outstanding;
    }
}
