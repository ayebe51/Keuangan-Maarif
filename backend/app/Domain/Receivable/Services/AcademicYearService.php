<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Models\AcademicYear;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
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
            ->where('organization_id', $organizationId)
            ->orderByDesc('start_date')
            ->get();
    }

    public function create(int $organizationId, array $data, User $actor): AcademicYear
    {
        return DB::transaction(function () use ($organizationId, $data, $actor) {
            $this->ensureTenantAccess($organizationId);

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

            return $year;
        });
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
