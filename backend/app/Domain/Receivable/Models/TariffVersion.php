<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\GradeBand;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TariffStatus;
use App\Domain\Receivable\Enums\UnitMeasure;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TariffVersion extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'tariff_versions';

    protected $fillable = [
        'organization_id',
        'billing_type_id',
        'catalog_product_id',
        'unit_measure',
        'school_level',
        'affiliation_status',
        'grade_band',
        'counterparty_id',
        'program_id',
        'scope_signature',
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
        'catalog_product_id' => 'integer',
        'counterparty_id' => 'integer',
        'program_id' => 'integer',
        'unit_measure' => UnitMeasure::class,
        'grade_band' => GradeBand::class,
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

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            $um = $model->unit_measure instanceof UnitMeasure
                ? $model->unit_measure->value
                : UnitMeasure::fromString((string) ($model->unit_measure ?? UnitMeasure::PER_SISWA->value))->value;

            $sl = $model->school_level instanceof SchoolLevel
                ? $model->school_level->value
                : SchoolLevel::fromString((string) ($model->school_level ?? SchoolLevel::ALL->value))->value;

            $aff = $model->affiliation_status instanceof AffiliationStatus
                ? $model->affiliation_status->value
                : AffiliationStatus::fromString((string) ($model->affiliation_status ?? AffiliationStatus::ALL->value))->value;

            $gb = $model->grade_band instanceof GradeBand
                ? $model->grade_band->value
                : GradeBand::fromString((string) ($model->grade_band ?? GradeBand::ALL->value))->value;

            $model->unit_measure = $um;
            $model->school_level = $sl;
            $model->affiliation_status = $aff;
            $model->grade_band = $gb;
            $model->scope_signature = self::buildScopeSignature(
                billingTypeId: (int) $model->billing_type_id,
                catalogProductId: $model->catalog_product_id ? (int) $model->catalog_product_id : null,
                unitMeasure: $um,
                schoolLevel: $sl,
                affiliationStatus: $aff,
                gradeBand: $gb,
                counterpartyId: $model->counterparty_id ? (int) $model->counterparty_id : null
            );
        });
    }

    public static function buildScopeSignature(
        int $billingTypeId,
        ?int $catalogProductId = null,
        string|UnitMeasure $unitMeasure = UnitMeasure::PER_SISWA,
        string|SchoolLevel $schoolLevel = SchoolLevel::ALL,
        string|AffiliationStatus $affiliationStatus = AffiliationStatus::ALL,
        string|GradeBand $gradeBand = GradeBand::ALL,
        ?int $counterpartyId = null
    ): string {
        $um = $unitMeasure instanceof UnitMeasure ? $unitMeasure->value : UnitMeasure::fromString($unitMeasure)->value;
        $sl = $schoolLevel instanceof SchoolLevel ? $schoolLevel->value : SchoolLevel::fromString($schoolLevel)->value;
        $aff = $affiliationStatus instanceof AffiliationStatus ? $affiliationStatus->value : AffiliationStatus::fromString($affiliationStatus)->value;
        $gb = $gradeBand instanceof GradeBand ? $gradeBand->value : GradeBand::fromString($gradeBand)->value;

        return sprintf(
            'bt:%d|cp:%d|um:%s|sl:%s|aff:%s|gb:%s|ov:%d',
            $billingTypeId,
            $catalogProductId ?? 0,
            $um,
            $sl,
            $aff,
            $gb,
            $counterpartyId ?? 0
        );
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function billingType(): BelongsTo
    {
        return $this->belongsTo(BillingType::class, 'billing_type_id');
    }

    public function catalogProduct(): BelongsTo
    {
        return $this->belongsTo(CatalogProduct::class, 'catalog_product_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function components(): HasMany
    {
        return $this->hasMany(TariffComponent::class, 'tariff_version_id')->orderBy('sort_order')->orderBy('id');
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

        return $from <= $date && ($to === null || $to >= $date);
    }
}
