<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\RevenueRecognitionMode;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingType extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'billing_types';

    protected $fillable = [
        'organization_id',
        'code',
        'name',
        'category',
        'billing_cycle',
        'target_account_id',
        'receivable_account_id',
        'default_program_id',
        'revenue_recognition_mode',
        'description',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'default_program_id' => 'integer',
        'is_active' => 'boolean',
        'category' => BillingCategory::class,
        'billing_cycle' => BillingCycle::class,
        'revenue_recognition_mode' => RevenueRecognitionMode::class,
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function targetAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'target_account_id');
    }

    public function receivableAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'receivable_account_id');
    }

    public function defaultProgram(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'default_program_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
