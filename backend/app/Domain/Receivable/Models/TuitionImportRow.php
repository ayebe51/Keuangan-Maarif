<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TuitionImportRow extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'tuition_import_rows';

    protected $fillable = [
        'organization_id',
        'import_batch_id',
        'row_number',
        'raw_payload',
        'normalized_payload',
        'matched_counterparty_id',
        'validation_status',
        'validation_messages',
        'action',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'import_batch_id' => 'integer',
        'row_number' => 'integer',
        'matched_counterparty_id' => 'integer',
        'raw_payload' => 'array',
        'normalized_payload' => 'array',
        'validation_messages' => 'array',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(TuitionImportBatch::class, 'import_batch_id');
    }

    public function matchedCounterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'matched_counterparty_id');
    }
}
