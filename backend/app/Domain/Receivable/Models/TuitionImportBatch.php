<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Receivable\Enums\TuitionImportStatus;
use App\Domain\Receivable\Enums\TuitionImportType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TuitionImportBatch extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'tuition_import_batches';

    protected $fillable = [
        'organization_id',
        'import_type',
        'filename',
        'file_hash_sha256',
        'academic_year_id',
        'semester',
        'total_rows',
        'valid_rows',
        'warning_rows',
        'error_rows',
        'status',
        'summary',
        'uploaded_by',
        'committed_by',
        'committed_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'academic_year_id' => 'integer',
        'semester' => 'integer',
        'total_rows' => 'integer',
        'valid_rows' => 'integer',
        'warning_rows' => 'integer',
        'error_rows' => 'integer',
        'import_type' => TuitionImportType::class,
        'status' => TuitionImportStatus::class,
        'summary' => 'array',
        'committed_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'academic_year_id');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(TuitionImportRow::class, 'import_batch_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function committer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'committed_by');
    }
}
