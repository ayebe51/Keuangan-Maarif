<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\EnrollmentStatus;
use App\Domain\Receivable\Enums\TuitionBillingBatchStatus;
use App\Domain\Receivable\Exceptions\AcademicYearClosedException;
use App\Domain\Receivable\Models\AcademicYear;
use App\Domain\Receivable\Models\SchoolStudentEnrollment;
use App\Domain\Receivable\Models\TuitionBillingBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Manages Tahun Pelajaran (academic years) for student tuition billing & enrollments.
 */
class AcademicYearService
{
    public function list(int $organizationId): Collection
    {
        $this->ensureTenantAccess($organizationId);

        return AcademicYear::withoutGlobalScopes()
            ->with(['creator:id,name', 'closer:id,name'])
            ->where('organization_id', $organizationId)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get();
    }

    public function create(int $organizationId, array $data, User $actor): AcademicYear
    {
        return DB::transaction(function () use ($organizationId, $data, $actor) {
            $this->ensureTenantAccess($organizationId);
            $this->acquireAdvisoryLock($organizationId);

            $code = trim((string) ($data['code'] ?? ''));
            $name = trim((string) ($data['name'] ?? ''));
            $startDate = (string) ($data['start_date'] ?? '');
            $endDate = (string) ($data['end_date'] ?? '');

            if ($code === '' || $name === '' || $startDate === '' || $endDate === '') {
                throw new InvalidArgumentException('Kode, nama, tanggal mulai, dan tanggal selesai Tahun Pelajaran wajib diisi.');
            }

            if ($endDate <= $startDate) {
                throw new InvalidArgumentException("Tanggal selesai ({$endDate}) harus lebih akhir dari tanggal mulai ({$startDate}).");
            }

            $exists = AcademicYear::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', $code)
                ->exists();

            if ($exists) {
                throw new InvalidArgumentException("Tahun Pelajaran '{$code}' sudah terdaftar.");
            }

            $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
            if ($isActive) {
                AcademicYear::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('is_active', true)
                    ->update(['is_active' => false]);
            }

            $year = AcademicYear::create([
                'organization_id' => $organizationId,
                'code' => $code,
                'name' => $name,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'is_active' => $isActive,
                'is_closed' => false,
                'created_by' => $actor->id,
            ]);

            AuditService::log(
                action: 'ACADEMIC_YEAR_CREATED',
                modelType: AcademicYear::class,
                modelId: $year->id,
                newValues: $year->toArray(),
                notes: "Tahun Pelajaran {$code} dibuat oleh User #{$actor->id}",
                userId: $actor->id,
                organizationId: $organizationId
            );

            return $year->fresh(['creator:id,name', 'closer:id,name']);
        });
    }

    public function activate(int $organizationId, int $academicYearId, User $actor): AcademicYear
    {
        return DB::transaction(function () use ($organizationId, $academicYearId, $actor) {
            $this->ensureTenantAccess($organizationId);
            $this->acquireAdvisoryLock($organizationId);

            $year = AcademicYear::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $academicYearId)
                ->lockForUpdate()
                ->first();

            if (! $year) {
                throw new CrossTenantViolationException("Tahun Pelajaran #{$academicYearId} tidak ditemukan pada organisasi #{$organizationId}.");
            }

            if ($year->is_closed) {
                throw new AcademicYearClosedException(
                    "Tahun Pelajaran '{$year->code}' sudah ditutup dan tidak dapat diaktifkan kembali."
                );
            }

            $oldValues = $year->toArray();

            AcademicYear::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', '!=', $year->id)
                ->where('is_active', true)
                ->update(['is_active' => false]);

            $year->is_active = true;
            $year->save();

            AuditService::log(
                action: 'ACADEMIC_YEAR_ACTIVATED',
                modelType: AcademicYear::class,
                modelId: $year->id,
                oldValues: $oldValues,
                newValues: $year->fresh()->toArray(),
                notes: "Tahun Pelajaran {$year->code} diaktifkan sebagai tahun aktif oleh User #{$actor->id}",
                userId: $actor->id,
                organizationId: $organizationId
            );

            return $year->fresh(['creator:id,name', 'closer:id,name']);
        });
    }

    public function close(int $organizationId, int $academicYearId, string $reason, User $actor): AcademicYear
    {
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 10) {
            throw new InvalidArgumentException('Alasan penutupan Tahun Pelajaran minimal 10 karakter.');
        }

        return DB::transaction(function () use ($organizationId, $academicYearId, $cleanReason, $actor) {
            $this->ensureTenantAccess($organizationId);
            $this->acquireAdvisoryLock($organizationId);

            $year = AcademicYear::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $academicYearId)
                ->lockForUpdate()
                ->first();

            if (! $year) {
                throw new CrossTenantViolationException("Tahun Pelajaran #{$academicYearId} tidak ditemukan pada organisasi #{$organizationId}.");
            }

            if ($year->is_closed) {
                throw new AcademicYearClosedException("Tahun Pelajaran '{$year->code}' sudah berstatus ditutup.");
            }

            $openEnrollments = SchoolStudentEnrollment::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('academic_year_id', $year->id)
                ->whereIn('status', [EnrollmentStatus::DRAFT->value, EnrollmentStatus::PENDING_APPROVAL->value])
                ->count();

            if ($openEnrollments > 0) {
                throw new InvalidArgumentException(
                    "Tahun Pelajaran '{$year->code}' belum dapat ditutup karena masih terdapat {$openEnrollments} data siswa berstatus draft/menunggu persetujuan."
                );
            }

            $openBatches = TuitionBillingBatch::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('academic_year_id', $year->id)
                ->whereIn('status', [TuitionBillingBatchStatus::DRAFT->value, TuitionBillingBatchStatus::PENDING_APPROVAL->value])
                ->count();

            if ($openBatches > 0) {
                throw new InvalidArgumentException(
                    "Tahun Pelajaran '{$year->code}' belum dapat ditutup karena masih terdapat {$openBatches} batch iuran siswa berstatus draft/menunggu persetujuan."
                );
            }

            if (Schema::hasTable('program_billing_batches')) {
                $openProgramBatches = DB::table('program_billing_batches')
                    ->where('organization_id', $organizationId)
                    ->where('academic_year_id', $year->id)
                    ->whereIn('status', ['draft', 'pending_approval'])
                    ->count();

                if ($openProgramBatches > 0) {
                    throw new InvalidArgumentException(
                        "Tahun Pelajaran '{$year->code}' belum dapat ditutup karena masih terdapat {$openProgramBatches} batch program berstatus draft/menunggu persetujuan."
                    );
                }
            }

            $oldValues = $year->toArray();
            $year->is_active = false;
            $year->is_closed = true;
            $year->closed_at = now();
            $year->closed_by = $actor->id;
            $year->save();

            AuditService::log(
                action: 'ACADEMIC_YEAR_CLOSED',
                modelType: AcademicYear::class,
                modelId: $year->id,
                oldValues: $oldValues,
                newValues: $year->fresh()->toArray(),
                notes: "Tahun Pelajaran {$year->code} ditutup oleh User #{$actor->id}. Alasan: {$cleanReason}",
                userId: $actor->id,
                organizationId: $organizationId
            );

            return $year->fresh(['creator:id,name', 'closer:id,name']);
        });
    }

    public function ensureOpenForBilling(int $organizationId, int $academicYearId, bool $lockForUpdate = false): AcademicYear
    {
        $this->ensureTenantAccess($organizationId);

        $query = AcademicYear::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('id', $academicYearId);

        if ($lockForUpdate && DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        $year = $query->first();

        if (! $year) {
            throw new CrossTenantViolationException("Tahun Pelajaran #{$academicYearId} tidak ditemukan pada organisasi #{$organizationId}.");
        }

        if ($year->is_closed) {
            throw new AcademicYearClosedException(
                "Tahun Pelajaran '{$year->code}' sudah ditutup dan tidak menerima enrollment atau batch tagihan baru."
            );
        }

        return $year;
    }

    private function acquireAdvisoryLock(int $organizationId): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["academic_year:{$organizationId}"]);
        }
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk Tahun Pelajaran organisasi #{$organizationId}."
            );
        }
    }
}
