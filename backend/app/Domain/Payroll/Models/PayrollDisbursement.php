<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Payroll\Enums\PayrollDisbursementStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollDisbursement extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'payroll_disbursements';

    protected $fillable = [
        'organization_id',
        'disbursement_number',
        'payroll_run_id',
        'bank_account_id',
        'disbursement_date',
        'payment_method',
        'total_amount',
        'reference_no',
        'notes',
        'status',
        'journal_entry_id',
        'matched_business_transaction_id',
        'idempotency_key',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'payroll_run_id' => 'integer',
        'bank_account_id' => 'integer',
        'disbursement_date' => 'date:Y-m-d',
        'total_amount' => 'decimal:2',
        'status' => PayrollDisbursementStatus::class,
        'journal_entry_id' => 'integer',
        'matched_business_transaction_id' => 'integer',
        'created_by' => 'integer',
        'approved_by' => 'integer',
        'approved_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function matchedBusinessTransaction(): BelongsTo
    {
        return $this->belongsTo(BusinessTransaction::class, 'matched_business_transaction_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PayrollDisbursementItem::class, 'payroll_disbursement_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
