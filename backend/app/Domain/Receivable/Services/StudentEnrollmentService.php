<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\EnrollmentStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Exceptions\EnrollmentSelfApprovalException;
use App\Domain\Receivable\Exceptions\ImmutableEnrollmentException;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Models\SchoolStudentEnrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Manages semester-level student enrollment counts per madrasah with deterministic
 * server-side total calculation (mitigating Excel A3 hardcode bugs) and strict Maker-Checker.
 */
class StudentEnrollmentService
{
    public function __construct(
        protected ReceivableSubjectValidator $subjectValidator
    ) {}

    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = SchoolStudentEnrollment::withoutGlobalScopes()
            ->with([
                'counterparty:id,code,name',
                'schoolProfile:id,counterparty_id,school_level,affiliation_status,district_name',
                'academicYear:id,code,name',
                'creator:id,name',
                'approver:id,name',
            ])
            ->where('organization_id', $organizationId);

        if (! empty($filters['academic_year_id'])) {
            $query->where('academic_year_id', (int) $filters['academic_year_id']);
        }

        if (! empty($filters['semester'])) {
            $query->where('semester', (int) $filters['semester']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        if (! empty($filters['school_level']) && strtoupper((string) $filters['school_level']) !== 'ALL') {
            $level = SchoolLevel::fromString((string) $filters['school_level'])->value;
            $query->whereHas('schoolProfile', fn (Builder $q) => $q->where('school_level', $level));
        }

        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->whereHas('counterparty', fn (Builder $q) => $q->where('name', 'LIKE', $search)->orWhere('code', 'LIKE', $search));
        }

        return $query->orderByDesc('academic_year_id')->orderBy('semester')->orderBy('counterparty_id');
    }

    public function saveDraft(int $organizationId, array $data, User $maker): SchoolStudentEnrollment
    {
        return DB::transaction(function () use ($organizationId, $data, $maker) {
            $this->ensureTenantAccess($organizationId);

            $counterpartyId = (int) ($data['counterparty_id'] ?? 0);
            $academicYearId = (int) ($data['academic_year_id'] ?? 0);
            $semester = (int) ($data['semester'] ?? 0);

            if (! in_array($semester, [1, 2], true)) {
                throw new InvalidArgumentException("Semester harus bernilai 1 atau 2, diberikan: {$semester}.");
            }

            $school = $this->subjectValidator->validate($counterpartyId, $organizationId);
            $profile = SchoolProfile::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('counterparty_id', $school->id)
                ->first();

            if (! $profile) {
                throw new InvalidArgumentException("Madrasah '{$school->name}' belum memiliki profil jenjang/afiliasi (school_profiles).");
            }

            $academicYear = app(AcademicYearService::class)->ensureOpenForBilling($organizationId, $academicYearId, lockForUpdate: true);

            $gradeCounts = $this->normalizeAndValidateGradeCounts($data['grade_counts'] ?? [], $profile->school_level);
            $totalStudents = array_sum($gradeCounts);

            $existing = SchoolStudentEnrollment::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('counterparty_id', $school->id)
                ->where('academic_year_id', $academicYear->id)
                ->where('semester', $semester)
                ->lockForUpdate()
                ->first();

            if ($existing && $existing->status === EnrollmentStatus::LOCKED) {
                throw new ImmutableEnrollmentException(
                    "Data siswa {$school->name} TP {$academicYear->code} Semester {$semester} sudah berstatus LOCKED karena telah ditagihkan."
                );
            }

            $oldValues = $existing?->toArray();

            $enrollment = SchoolStudentEnrollment::withoutGlobalScopes()->updateOrCreate(
                [
                    'organization_id' => $organizationId,
                    'counterparty_id' => $school->id,
                    'academic_year_id' => $academicYear->id,
                    'semester' => $semester,
                ],
                [
                    'grade_counts' => $gradeCounts,
                    'total_students' => $totalStudents,
                    'status' => EnrollmentStatus::DRAFT->value,
                    'source_reference' => isset($data['source_reference']) ? trim((string) $data['source_reference']) : $existing?->source_reference,
                    'notes' => isset($data['notes']) ? trim((string) $data['notes']) : $existing?->notes,
                    'created_by' => $maker->id,
                    'approved_by' => null,
                    'approved_at' => null,
                ]
            );

            AuditService::log(
                action: 'ENROLLMENT_SAVED',
                modelType: SchoolStudentEnrollment::class,
                modelId: $enrollment->id,
                oldValues: $oldValues,
                newValues: $enrollment->fresh()->toArray(),
                notes: "Data siswa {$school->name} ({$academicYear->code} S{$semester}): {$totalStudents} siswa disimpan oleh User #{$maker->id}",
                userId: $maker->id,
                organizationId: $organizationId
            );

            return $enrollment->fresh(['counterparty', 'schoolProfile', 'academicYear', 'creator']);
        });
    }

    public function submitForApproval(SchoolStudentEnrollment $enrollment, User $maker): SchoolStudentEnrollment
    {
        return DB::transaction(function () use ($enrollment, $maker) {
            $this->ensureTenantAccess($enrollment->organization_id);

            $locked = SchoolStudentEnrollment::withoutGlobalScopes()
                ->where('id', $enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === EnrollmentStatus::LOCKED) {
                throw new ImmutableEnrollmentException('Data siswa sudah terkunci (LOCKED).');
            }

            if ($locked->status !== EnrollmentStatus::DRAFT) {
                throw new InvalidArgumentException("Hanya data siswa berstatus DRAFT yang dapat diajukan. Status saat ini: {$locked->status->value}.");
            }

            app(AcademicYearService::class)->ensureOpenForBilling((int) $locked->organization_id, (int) $locked->academic_year_id, lockForUpdate: true);

            $oldValues = $locked->toArray();
            $locked->status = EnrollmentStatus::PENDING_APPROVAL;
            $locked->save();

            AuditService::log(
                action: 'ENROLLMENT_SUBMITTED',
                modelType: SchoolStudentEnrollment::class,
                modelId: $locked->id,
                oldValues: $oldValues,
                newValues: $locked->fresh()->toArray(),
                notes: "Data siswa #{$locked->id} diajukan untuk persetujuan oleh User #{$maker->id}",
                userId: $maker->id,
                organizationId: $locked->organization_id
            );

            return $locked->fresh(['counterparty', 'schoolProfile', 'academicYear', 'creator']);
        });
    }

    public function approve(SchoolStudentEnrollment $enrollment, User $checker): SchoolStudentEnrollment
    {
        return DB::transaction(function () use ($enrollment, $checker) {
            $this->ensureTenantAccess($enrollment->organization_id);

            $locked = SchoolStudentEnrollment::withoutGlobalScopes()
                ->where('id', $enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === EnrollmentStatus::LOCKED) {
                throw new ImmutableEnrollmentException('Data siswa sudah berstatus LOCKED.');
            }

            if (! in_array($locked->status, [EnrollmentStatus::DRAFT, EnrollmentStatus::PENDING_APPROVAL], true)) {
                throw new InvalidArgumentException("Data siswa #{$locked->id} tidak dapat disetujui pada status {$locked->status->value}.");
            }

            app(AcademicYearService::class)->ensureOpenForBilling((int) $locked->organization_id, (int) $locked->academic_year_id, lockForUpdate: true);

            if ($locked->created_by !== null && (int) $locked->created_by === (int) $checker->id) {
                throw new EnrollmentSelfApprovalException(
                    "Prinsip Maker-Checker (DEC-002): Pembuat data siswa (User #{$locked->created_by}) tidak boleh menyetujui datanya sendiri."
                );
            }

            $oldValues = $locked->toArray();
            $locked->status = EnrollmentStatus::APPROVED;
            $locked->approved_by = $checker->id;
            $locked->approved_at = now();
            $locked->save();

            AuditService::log(
                action: 'ENROLLMENT_APPROVED',
                modelType: SchoolStudentEnrollment::class,
                modelId: $locked->id,
                oldValues: $oldValues,
                newValues: $locked->fresh()->toArray(),
                notes: "Data siswa #{$locked->id} disetujui oleh Checker User #{$checker->id}",
                userId: $checker->id,
                organizationId: $locked->organization_id
            );

            return $locked->fresh(['counterparty', 'schoolProfile', 'academicYear', 'creator', 'approver']);
        });
    }

    /**
     * Bulk-approves pending_approval enrollments created by other users (DEC-002 safe).
     *
     * @return array{approved_count: int, skipped_self_approval_count: int}
     */
    public function bulkApprove(
        int $organizationId,
        int $academicYearId,
        int $semester,
        User $checker,
        ?string $schoolLevel = null
    ): array {
        $this->ensureTenantAccess($organizationId);
        app(AcademicYearService::class)->ensureOpenForBilling($organizationId, $academicYearId);

        $query = SchoolStudentEnrollment::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('academic_year_id', $academicYearId)
            ->where('semester', $semester)
            ->where('status', EnrollmentStatus::PENDING_APPROVAL->value);

        if ($schoolLevel !== null && $schoolLevel !== '' && strtoupper($schoolLevel) !== 'ALL') {
            $levelVal = SchoolLevel::fromString($schoolLevel)->value;
            $query->whereHas('schoolProfile', fn (Builder $q) => $q->where('school_level', $levelVal));
        }

        $candidates = $query->orderBy('id')->get();
        $approved = 0;
        $skippedSelf = 0;

        foreach ($candidates as $enrollment) {
            if ($enrollment->created_by !== null && (int) $enrollment->created_by === (int) $checker->id) {
                $skippedSelf++;

                continue;
            }
            $this->approve($enrollment, $checker);
            $approved++;
        }

        return [
            'approved_count' => $approved,
            'skipped_self_approval_count' => $skippedSelf,
        ];
    }

    /**
     * @param  array<string, mixed>  $rawCounts
     * @return array<string, int>
     */
    private function normalizeAndValidateGradeCounts(array $rawCounts, SchoolLevel $level): array
    {
        if (empty($rawCounts)) {
            throw new InvalidArgumentException('Rincian jumlah siswa per kelas (grade_counts) tidak boleh kosong.');
        }

        $expectedKeys = match ($level) {
            SchoolLevel::MI, SchoolLevel::SD => ['1', '2', '3', '4', '5', '6'],
            SchoolLevel::MTS, SchoolLevel::SMP => ['VII', 'VIII', 'IX'],
            SchoolLevel::MA, SchoolLevel::SMA, SchoolLevel::SMK => ['X', 'XI', 'XII'],
            default => [],
        };

        $normalized = [];
        foreach ($rawCounts as $grade => $count) {
            $key = strtoupper(trim((string) $grade));
            if ($key === '') {
                continue;
            }
            if (! is_numeric($count) || (int) $count < 0 || (string) (int) $count !== trim((string) $count)) {
                throw new InvalidArgumentException("Jumlah siswa pada tingkat '{$key}' harus berupa bilangan bulat >= 0.");
            }
            $normalized[$key] = (int) $count;
        }

        foreach ($expectedKeys as $reqKey) {
            if (! array_key_exists($reqKey, $normalized)) {
                $normalized[$reqKey] = 0;
            }
        }

        if (empty($normalized)) {
            throw new InvalidArgumentException('Minimal satu tingkat kelas valid harus disertakan.');
        }

        return $normalized;
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk data siswa organisasi #{$organizationId}."
            );
        }
    }
}
