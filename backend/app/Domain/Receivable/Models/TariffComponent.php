<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TariffComponent extends Model
{
    use BelongsToTenant, HasFactory;

    public const LAYER_PUBLIC = 'public_layer1';

    public const LAYER_INTERNAL = 'internal_layer2';

    protected $table = 'tariff_components';

    protected $fillable = [
        'organization_id',
        'tariff_version_id',
        'component_code',
        'component_name',
        'recipient_label',
        'layer_visibility',
        'amount',
        'sort_order',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'tariff_version_id' => 'integer',
        'amount' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function tariffVersion(): BelongsTo
    {
        return $this->belongsTo(TariffVersion::class, 'tariff_version_id');
    }
}
