<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HonorSchemeItem extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'honor_scheme_items';

    protected $fillable = [
        'organization_id',
        'honor_scheme_id',
        'honor_component_id',
        'amount',
        'notes',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'honor_scheme_id' => 'integer',
        'honor_component_id' => 'integer',
        'amount' => 'decimal:2',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(HonorScheme::class, 'honor_scheme_id');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(HonorComponent::class, 'honor_component_id');
    }
}
