<?php

namespace App\Domain\Reconciliation\Models;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Reconciliation\Exceptions\ImmutableReconciliationException;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reconciliation extends Model
{
    use BelongsToTenant, HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'reconciliations';

    protected $fillable = [
        'organization_id',
        'bank_account_id',
        'fiscal_period_id',
        'reconciliation_number',
        'reconciliation_date',
        'period_start',
        'period_end',
        'statement_opening_balance',
        'statement_total_debits',
        'statement_total_credits',
        'bank_balance',
        'ledger_opening_balance',
        'ledger_total_debits',
        'ledger_total_credits',
        'book_balance',
        'difference',
        'matched_bank_total',
        'matched_ledger_total',
        'reconciling_items_net',
        'unexplained_difference',
        'status',
        'notes',
        'created_by',
        'submitted_by',
        'submitted_at',
        'completed_by',
        'completed_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'reopened_by',
        'reopened_at',
        'reopen_reason',
        'idempotency_key',
    ];

    protected $casts = [
        'reconciliation_date' => 'date:Y-m-d',
        'period_start' => 'date:Y-m-d',
        'period_end' => 'date:Y-m-d',
        'statement_opening_balance' => 'decimal:2',
        'statement_total_debits' => 'decimal:2',
        'statement_total_credits' => 'decimal:2',
        'bank_balance' => 'decimal:2',
        'ledger_opening_balance' => 'decimal:2',
        'ledger_total_debits' => 'decimal:2',
        'ledger_total_credits' => 'decimal:2',
        'book_balance' => 'decimal:2',
        'difference' => 'decimal:2',
        'matched_bank_total' => 'decimal:2',
        'matched_ledger_total' => 'decimal:2',
        'reconciling_items_net' => 'decimal:2',
        'unexplained_difference' => 'decimal:2',
        'submitted_at' => 'datetime',
        'completed_at' => 'datetime',
        'rejected_at' => 'datetime',
        'reopened_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (Reconciliation $reconciliation) {
            // Once COMPLETED, header is strictly immutable except via authorized reopen() transitioning completed -> in_progress
            if (
                $reconciliation->getOriginal('status') === self::STATUS_COMPLETED
                && $reconciliation->status !== self::STATUS_IN_PROGRESS
            ) {
                throw new ImmutableReconciliationException(
                    $reconciliation->reconciliation_number,
                    "Rekonsiliasi {$reconciliation->reconciliation_number} sudah final (completed) dan tidak dapat diubah tanpa reopen resmi."
                );
            }
        });

        static::deleting(function (Reconciliation $reconciliation) {
            if ($reconciliation->isCompleted()) {
                throw new ImmutableReconciliationException(
                    $reconciliation->reconciliation_number,
                    "Rekonsiliasi {$reconciliation->reconciliation_number} sudah final (completed) dan tidak dapat dihapus."
                );
            }
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function reopenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReconciliationItem::class, 'reconciliation_id');
    }

    public function matchGroups(): HasMany
    {
        return $this->hasMany(ReconciliationMatchGroup::class, 'reconciliation_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ReconciliationEvent::class, 'reconciliation_id');
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isMutable(): bool
    {
        return in_array($this->status, [
            self::STATUS_DRAFT,
            self::STATUS_IN_PROGRESS,
            self::STATUS_REJECTED,
        ], true);
    }
}
