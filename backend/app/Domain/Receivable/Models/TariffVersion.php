<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TariffStatus;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TariffVersion extends Model
{
    use HasFactory;

    protected $table = 'tariff_versions';

    protected $fillable = [
        'organization_id',
        'billing_type_id',
        'school_level',
        'affiliation_status',
        'amount',
        'effective_from',
        'effective_to',
        'version',
        'status',
        'sk_reference',
        'description',
        'created_by',
        'approved_by',
        'approved_at',
        'activated_by',
        'activated_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'billing_type_id' => 'integer',
        'amount' => 'decimal:2',
        'effective_from' => 'date:Y-m-d',
        'effective_to' => 'date:Y-m-d',
        'version' => 'integer',
        'status' => TariffStatus::class,
        'school_level' => SchoolLevel::class,
        'affiliation_status' => AffiliationStatus::class,
        'approved_at' => 'datetime',
        'activated_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function billingType(): BelongsTo
    {
        return $this->belongsTo(BillingType::class, 'billing_type_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', TariffStatus::ACTIVE->value);
    }

    public function scopeForBillingType(Builder $query, int $billingTypeId): Builder
    {
        return $query->where('billing_type_id', $billingTypeId);
    }

    public function scopeForSchoolLevel(Builder $query, string|SchoolLevel $schoolLevel): Builder
    {
        $val = $schoolLevel instanceof SchoolLevel ? $schoolLevel->value : $schoolLevel;

        return $query->whereIn('school_level', [$val, SchoolLevel::ALL->value]);
    }

    public function scopeForAffiliationStatus(Builder $query, string|AffiliationStatus $affiliationStatus): Builder
    {
        $val = $affiliationStatus instanceof AffiliationStatus ? $affiliationStatus->value : $affiliationStatus;

        return $query->whereIn('affiliation_status', [$val, AffiliationStatus::ALL->value]);
    }

    public function scopeForDate(Builder $query, string $date): Builder
    {
        return $query->where('effective_from', '<=', $date)
            ->where(function (Builder $q) use ($date) {
                $q->whereNull('effective_to')
                    ->orWhere('effective_to', '>=', $date);
            });
    }

    public function isActive(): bool
    {
        return $this->status === TariffStatus::ACTIVE;
    }

    public function isEffectiveAt(string $date): bool
    {
        $from = $this->effective_from->format('Y-m-d');
        $to = $this->effective_to?->format('Y-m-d');

        if ($date < $from) {
            return false;
        }

        if ($to !== null && $date > $to) {
            return false;
        }

        return true;
    }
}
