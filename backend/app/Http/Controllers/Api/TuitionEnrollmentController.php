<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Models\SchoolStudentEnrollment;
use App\Domain\Receivable\Services\StudentEnrollmentService;
use App\Http\Controllers\Api\Concerns\HandlesTuitionExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class TuitionEnrollmentController extends Controller
{
    use HandlesTuitionExceptions;

    public function __construct(
        protected StudentEnrollmentService $enrollmentService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.view', 'tuition.manage_enrollment', 'tuition.approve', 'tuition.generate_batch'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.view diperlukan untuk melihat data siswa.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $query = $this->enrollmentService->list($tenantId, [
                'academic_year_id' => $request->query('academic_year_id'),
                'semester' => $request->query('semester'),
                'school_level' => $request->query('school_level'),
                'affiliation_status' => $request->query('affiliation_status'),
                'district_name' => $request->query('district_name'),
                'status' => $request->query('status'),
                'search' => $request->query('search'),
            ]);

            $perPage = (int) $request->query('per_page', 50);
            if ($perPage > 0 && $request->has('page')) {
                return response()->json($query->paginate(min($perPage, 200)));
            }

            return response()->json(['data' => $query->get()]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.manage_enrollment'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.manage_enrollment diperlukan untuk menyimpan draf jumlah siswa.');
        }

        $validated = $request->validate([
            'counterparty_id' => ['required', 'integer'],
            'academic_year_id' => ['required', 'integer'],
            'semester' => ['required', 'integer', 'in:1,2'],
            'grade_counts' => ['required', 'array', 'min:1'],
            'grade_counts.*' => ['required', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $enrollment = $this->enrollmentService->saveDraft(
                (int) TenantContext::getTenantId(),
                $validated,
                $request->user()
            );

            return response()->json([
                'message' => 'Draf jumlah siswa berhasil disimpan.',
                'data' => $enrollment,
            ], 201);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.manage_enrollment'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.manage_enrollment diperlukan untuk mengajukan data siswa.');
        }

        try {
            $enrollment = SchoolStudentEnrollment::withoutGlobalScopes()
                ->where('organization_id', (int) TenantContext::getTenantId())
                ->findOrFail($id);

            $updated = $this->enrollmentService->submitForApproval($enrollment, $request->user());

            return response()->json([
                'message' => 'Data jumlah siswa diajukan untuk persetujuan Checker.',
                'data' => $updated,
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.approve'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.approve diperlukan untuk menyetujui data siswa.');
        }

        try {
            $enrollment = SchoolStudentEnrollment::withoutGlobalScopes()
                ->where('organization_id', (int) TenantContext::getTenantId())
                ->findOrFail($id);

            $approved = $this->enrollmentService->approve($enrollment, $request->user());

            return response()->json([
                'message' => 'Data jumlah siswa berhasil disetujui.',
                'data' => $approved,
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function bulkApprove(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.approve'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.approve diperlukan untuk menyetujui data siswa secara massal.');
        }

        $validated = $request->validate([
            'academic_year_id' => ['required', 'integer'],
            'semester' => ['required', 'integer', 'in:1,2'],
            'school_level' => ['nullable', 'string', 'max:20'],
        ]);

        try {
            $summary = $this->enrollmentService->bulkApprove(
                organizationId: (int) TenantContext::getTenantId(),
                academicYearId: (int) $validated['academic_year_id'],
                semester: (int) $validated['semester'],
                checker: $request->user(),
                schoolLevel: $validated['school_level'] ?? null
            );

            return response()->json([
                'message' => "Approval massal selesai: {$summary['approved_count']} disetujui, {$summary['skipped_self_approval_count']} dilewati (SoD).",
                'data' => $summary,
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }
}
