<?php

namespace App\Domain\Reconciliation\Models;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Reconciliation\Exceptions\ImmutableReconciliationException;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReconciliationItem extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'reconciliation_items';

    protected $fillable = [
        'organization_id',
        'reconciliation_id',
        'match_group_id',
        'bank_transaction_id',
        'journal_entry_id',
        'journal_line_id',
        'item_type',
        'reconciliation_side',
        'match_level',
        'match_status',
        'amount',
        'signed_adjustment_amount',
        'confidence_score',
        'evidence',
        'match_metadata',
        'adjustment_journal_entry_id',
        'matched_by',
        'matched_at',
        'created_by',
        'approved_by',
        'approved_at',
        'rejection_reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'signed_adjustment_amount' => 'decimal:2',
        'confidence_score' => 'decimal:4',
        'match_metadata' => 'array',
        'matched_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        $guardCompleted = function (ReconciliationItem $item, string $operation): void {
            $parent = Reconciliation::withoutGlobalScopes()->find($item->reconciliation_id);
            if ($parent && $parent->isCompleted()) {
                throw new ImmutableReconciliationException(
                    $parent->reconciliation_number,
                    "Tidak diizinkan {$operation} item pada rekonsiliasi {$parent->reconciliation_number} yang sudah berstatus completed."
                );
            }
        };

        static::creating(fn (ReconciliationItem $item) => $guardCompleted($item, 'menambah'));
        static::updating(fn (ReconciliationItem $item) => $guardCompleted($item, 'mengubah'));
        static::deleting(fn (ReconciliationItem $item) => $guardCompleted($item, 'menghapus'));
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(Reconciliation::class, 'reconciliation_id');
    }

    public function matchGroup(): BelongsTo
    {
        return $this->belongsTo(ReconciliationMatchGroup::class, 'match_group_id');
    }

    public function bankTransaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function journalLine(): BelongsTo
    {
        return $this->belongsTo(JournalLine::class, 'journal_line_id');
    }

    public function adjustmentJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'adjustment_journal_entry_id');
    }

    public function matchedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'matched_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
