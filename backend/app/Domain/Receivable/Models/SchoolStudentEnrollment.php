<?php

namespace App\Domain\Receivable\Models;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Receivable\Enums\EnrollmentStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SchoolStudentEnrollment extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'school_student_enrollments';

    protected $fillable = [
        'organization_id',
        'counterparty_id',
        'academic_year_id',
        'semester',
        'grade_counts',
        'total_students',
        'status',
        'source_reference',
        'notes',
        'created_by',
        'approved_by',
        'approved_at',
        'locked_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'counterparty_id' => 'integer',
        'academic_year_id' => 'integer',
        'semester' => 'integer',
        'grade_counts' => 'array',
        'total_students' => 'integer',
        'status' => EnrollmentStatus::class,
        'approved_at' => 'datetime',
        'locked_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'counterparty_id');
    }

    public function schoolProfile(): BelongsTo
    {
        return $this->belongsTo(SchoolProfile::class, 'counterparty_id', 'counterparty_id');
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'academic_year_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
