<?php

namespace App\Domain\Bank\Models;

use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationSuggestion;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationItem;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankTransaction extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'bank_transactions';

    protected $fillable = [
        'organization_id',
        'bank_account_id',
        'bank_import_id',
        'raw_source_id',
        'row_sequence',
        'transaction_date',
        'value_date',
        'direction',
        'amount',
        'balance_after',
        'description',
        'reference_number',
        'raw_counterparty_name',
        'counterparty_id',
        'fingerprint',
        'status',
        'reconciliation_status',
        'reconciliation_id',
        'reconciled_at',
        'classification_status',
        'business_transaction_id',
        'notes',
    ];

    protected $casts = [
        'direction' => BankTransactionDirection::class,
        'status' => BankTransactionStatus::class,
        'reconciliation_status' => BankReconciliationStatus::class,
        'classification_status' => ClassificationStatus::class,
        'transaction_date' => 'date:Y-m-d',
        'value_date' => 'date:Y-m-d',
        'reconciled_at' => 'datetime',
        'amount' => 'decimal:2',
        'balance_after' => 'decimal:2',
        'row_sequence' => 'integer',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function bankImport(): BelongsTo
    {
        return $this->belongsTo(BankImport::class, 'bank_import_id');
    }

    public function rawSource(): BelongsTo
    {
        return $this->belongsTo(BankRawSource::class, 'raw_source_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function businessTransaction(): BelongsTo
    {
        return $this->belongsTo(BusinessTransaction::class, 'business_transaction_id');
    }

    public function suggestions(): HasMany
    {
        return $this->hasMany(ClassificationSuggestion::class, 'bank_transaction_id');
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(Reconciliation::class, 'reconciliation_id');
    }

    public function reconciliationItems(): HasMany
    {
        return $this->hasMany(ReconciliationItem::class, 'bank_transaction_id');
    }

    public function splits(): HasMany
    {
        return $this->hasMany(BankTransactionSplit::class, 'bank_transaction_id')->orderBy('split_sequence');
    }

    public function isCashIn(): bool
    {
        return $this->direction === BankTransactionDirection::IN;
    }

    public function isCashOut(): bool
    {
        return $this->direction === BankTransactionDirection::OUT;
    }
}
