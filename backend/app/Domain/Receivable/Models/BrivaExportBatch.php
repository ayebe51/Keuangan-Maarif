<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BrivaExportBatch extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'briva_export_batches';

    protected $fillable = [
        'organization_id',
        'export_type',
        'batch_id',
        'billing_period',
        'briva_billtype_id',
        'briva_billtype_label',
        'due_date',
        'row_count',
        'total_amount',
        'file_format',
        'file_checksum_sha256',
        'exported_by',
        'exported_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'batch_id' => 'integer',
        'due_date' => 'date:Y-m-d',
        'row_count' => 'integer',
        'total_amount' => 'decimal:2',
        'exported_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(TuitionBillingBatch::class, 'batch_id');
    }

    public function exporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'exported_by');
    }
}
