<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\UnitMeasure;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CatalogProduct extends Model
{
    use BelongsToTenant, HasFactory;

    public const GROUP_1 = 'group_1';

    public const GROUP_2 = 'group_2';

    protected $table = 'catalog_products';

    protected $fillable = [
        'organization_id',
        'billing_type_id',
        'default_program_id',
        'code',
        'name',
        'unit_measure',
        'school_level_scope',
        'product_group',
        'description',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'billing_type_id' => 'integer',
        'default_program_id' => 'integer',
        'unit_measure' => UnitMeasure::class,
        'school_level_scope' => SchoolLevel::class,
        'is_active' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function billingType(): BelongsTo
    {
        return $this->belongsTo(BillingType::class, 'billing_type_id');
    }

    public function defaultProgram(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'default_program_id');
    }

    public function tariffs(): HasMany
    {
        return $this->hasMany(TariffVersion::class, 'catalog_product_id');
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
