<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Organization\Models\Organization;
use App\Domain\Receivable\Enums\WaiverStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceivableWaiver extends Model
{
    use HasFactory;

    protected $table = 'receivable_waivers';

    protected $fillable = [
        'organization_id',
        'receivable_id',
        'waiver_number',
        'waiver_date',
        'waiver_amount',
        'waiver_reason',
        'legal_basis_document',
        'expense_account_id',
        'status',
        'proposed_by',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'journal_entry_id',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'receivable_id' => 'integer',
        'expense_account_id' => 'integer',
        'proposed_by' => 'integer',
        'approved_by' => 'integer',
        'rejected_by' => 'integer',
        'journal_entry_id' => 'integer',
        'waiver_date' => 'date:Y-m-d',
        'waiver_amount' => 'decimal:2',
        'status' => WaiverStatus::class,
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(Receivable::class, 'receivable_id');
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('organization_id', $tenantId);
    }

    public function isPending(): bool
    {
        return $this->status === WaiverStatus::PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === WaiverStatus::APPROVED;
    }
}
