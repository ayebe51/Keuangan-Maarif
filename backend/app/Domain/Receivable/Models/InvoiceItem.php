<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Program\Models\Program;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    use HasFactory;

    protected $table = 'invoice_items';

    protected $fillable = [
        'organization_id',
        'receivable_id',
        'billing_type_id',
        'tariff_version_id',
        'catalog_product_id',
        'program_id',
        'item_name',
        'quantity',
        'unit_price',
        'amount',
        'notes',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'receivable_id' => 'integer',
        'billing_type_id' => 'integer',
        'tariff_version_id' => 'integer',
        'catalog_product_id' => 'integer',
        'program_id' => 'integer',
        'quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'amount' => 'decimal:2',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(Receivable::class, 'receivable_id');
    }

    public function billingType(): BelongsTo
    {
        return $this->belongsTo(BillingType::class, 'billing_type_id');
    }

    public function tariffVersion(): BelongsTo
    {
        return $this->belongsTo(TariffVersion::class, 'tariff_version_id');
    }

    public function catalogProduct(): BelongsTo
    {
        return $this->belongsTo(CatalogProduct::class, 'catalog_product_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }
}
