<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TuitionBillingBatchItem extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'tuition_billing_batch_items';

    protected $fillable = [
        'organization_id',
        'batch_id',
        'counterparty_id',
        'enrollment_id',
        'tariff_version_id',
        'receivable_id',
        'student_count',
        'unit_tariff',
        'computed_amount',
        'status',
        'skip_reason',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'batch_id' => 'integer',
        'counterparty_id' => 'integer',
        'enrollment_id' => 'integer',
        'tariff_version_id' => 'integer',
        'receivable_id' => 'integer',
        'student_count' => 'integer',
        'unit_tariff' => 'decimal:2',
        'computed_amount' => 'decimal:2',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(TuitionBillingBatch::class, 'batch_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(SchoolStudentEnrollment::class, 'enrollment_id');
    }

    public function tariffVersion(): BelongsTo
    {
        return $this->belongsTo(TariffVersion::class, 'tariff_version_id');
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(Receivable::class, 'receivable_id');
    }
}
