<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\TuitionImportType;
use App\Domain\Receivable\Models\TuitionImportBatch;
use App\Domain\Receivable\Services\TuitionImportService;
use App\Http\Controllers\Api\Concerns\HandlesTuitionExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class TuitionImportController extends Controller
{
    use HandlesTuitionExceptions;

    public function __construct(
        protected TuitionImportService $importService
    ) {}

    public function preview(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.manage_enrollment', 'tuition.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.manage_enrollment atau tuition.manage_master diperlukan untuk pratinjau impor.');
        }

        $validated = $request->validate([
            'import_type' => ['required', 'string', 'in:'.implode(',', TuitionImportType::values())],
            'file' => ['required', 'file', 'max:10240'],
            'academic_year_id' => ['nullable', 'integer'],
            'semester' => ['nullable', 'integer', 'in:1,2'],
            'school_level' => ['nullable', 'string', 'max:20'],
            'affiliation_status' => ['nullable', 'string', 'max:20'],
        ]);

        try {
            $uploaded = $request->file('file');
            $batch = $this->importService->preview(
                organizationId: (int) TenantContext::getTenantId(),
                importType: TuitionImportType::from($validated['import_type']),
                filePath: $uploaded->getRealPath(),
                originalFilename: $uploaded->getClientOriginalName(),
                uploader: $request->user(),
                options: array_filter([
                    'academic_year_id' => $validated['academic_year_id'] ?? null,
                    'semester' => $validated['semester'] ?? null,
                    'school_level' => $validated['school_level'] ?? null,
                    'affiliation_status' => $validated['affiliation_status'] ?? null,
                ], fn ($v) => $v !== null && $v !== '')
            );

            return response()->json([
                'message' => 'Staging pratinjau file Excel/CSV berhasil diproses.',
                'data' => $batch,
            ], 201);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function show(Request $request, int $batchId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.view', 'tuition.manage_enrollment', 'tuition.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.view diperlukan untuk melihat detail impor.');
        }

        try {
            $batch = TuitionImportBatch::withoutGlobalScopes()
                ->where('organization_id', (int) TenantContext::getTenantId())
                ->with(['rows' => fn ($q) => $q->orderBy('row_number'), 'academicYear'])
                ->findOrFail($batchId);

            return response()->json(['data' => $batch]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function commit(Request $request, int $batchId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.manage_enrollment', 'tuition.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.manage_enrollment atau tuition.manage_master diperlukan untuk menyimpan hasil impor.');
        }

        $validated = $request->validate([
            'include_warnings' => ['nullable', 'boolean'],
        ]);

        try {
            $batch = TuitionImportBatch::withoutGlobalScopes()
                ->where('organization_id', (int) TenantContext::getTenantId())
                ->findOrFail($batchId);

            $result = $this->importService->commit(
                batch: $batch,
                actor: $request->user(),
                includeWarnings: (bool) ($validated['include_warnings'] ?? true)
            );

            return response()->json([
                'message' => 'Data impor staging berhasil diterapkan.',
                'data' => $result,
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }
}
