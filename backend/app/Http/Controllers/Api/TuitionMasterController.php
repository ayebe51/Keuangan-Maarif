<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Services\AcademicYearService;
use App\Domain\Receivable\Services\SchoolProfileService;
use App\Http\Controllers\Api\Concerns\HandlesTuitionExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class TuitionMasterController extends Controller
{
    use HandlesTuitionExceptions;

    public function __construct(
        protected SchoolProfileService $schoolProfileService,
        protected AcademicYearService $academicYearService
    ) {}

    public function schoolsIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.view', 'tuition.manage_master', 'tuition.manage_enrollment', 'tuition.generate_batch'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.view diperlukan untuk melihat profil madrasah.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $query = $this->schoolProfileService->list($tenantId, [
                'school_level' => $request->query('school_level'),
                'affiliation_status' => $request->query('affiliation_status'),
                'district_name' => $request->query('district_name'),
                'has_briva' => $request->query('has_briva'),
                'is_active' => $request->query('is_active'),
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

    public function schoolsStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.manage_master diperlukan untuk menyimpan profil madrasah.');
        }

        $validated = $request->validate([
            'counterparty_id' => ['nullable', 'integer'],
            'code' => ['nullable', 'string', 'max:50'],
            'name' => ['required_without:counterparty_id', 'nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'school_level' => ['required', 'string', 'in:'.implode(',', array_diff(SchoolLevel::values(), ['ALL']))],
            'affiliation_status' => ['required', 'string', 'in:'.implode(',', array_diff(AffiliationStatus::values(), ['ALL']))],
            'district_name' => ['nullable', 'string', 'max:120'],
            'region_group' => ['nullable', 'string', 'max:120'],
            'headmaster_name' => ['nullable', 'string', 'max:150'],
            'headmaster_phone' => ['nullable', 'string', 'max:50'],
            'briva_customer_id' => ['nullable', 'string', 'max:60'],
            'briva_group_id' => ['nullable', 'string', 'max:30'],
            'briva_group_name' => ['nullable', 'string', 'max:60'],
            'briva_number' => ['nullable', 'string', 'max:60'],
            'briva_registration_no' => ['nullable', 'string', 'max:60'],
            'briva_email_status' => ['nullable', 'string', 'max:150'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $profile = $this->schoolProfileService->upsertProfile(
                (int) TenantContext::getTenantId(),
                $validated,
                $request->user()
            );

            return response()->json([
                'message' => 'Profil madrasah & BRIVA berhasil disimpan.',
                'data' => $profile,
            ], 201);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function schoolsUpdate(Request $request, int $counterpartyId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.manage_master diperlukan untuk memperbarui profil madrasah.');
        }

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'school_level' => ['required', 'string', 'in:'.implode(',', array_diff(SchoolLevel::values(), ['ALL']))],
            'affiliation_status' => ['required', 'string', 'in:'.implode(',', array_diff(AffiliationStatus::values(), ['ALL']))],
            'district_name' => ['nullable', 'string', 'max:120'],
            'region_group' => ['nullable', 'string', 'max:120'],
            'headmaster_name' => ['nullable', 'string', 'max:150'],
            'headmaster_phone' => ['nullable', 'string', 'max:50'],
            'briva_customer_id' => ['nullable', 'string', 'max:60'],
            'briva_group_id' => ['nullable', 'string', 'max:30'],
            'briva_group_name' => ['nullable', 'string', 'max:60'],
            'briva_number' => ['nullable', 'string', 'max:60'],
            'briva_registration_no' => ['nullable', 'string', 'max:60'],
            'briva_email_status' => ['nullable', 'string', 'max:150'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['counterparty_id'] = $counterpartyId;

        try {
            $profile = $this->schoolProfileService->upsertProfile(
                (int) TenantContext::getTenantId(),
                $validated,
                $request->user()
            );

            return response()->json([
                'message' => 'Profil madrasah & BRIVA berhasil diperbarui.',
                'data' => $profile,
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function academicYearsIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.view', 'tuition.manage_master', 'tuition.manage_enrollment', 'tuition.generate_batch'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.view diperlukan untuk melihat daftar tahun pelajaran.');
        }

        try {
            $items = $this->academicYearService->list((int) TenantContext::getTenantId());

            return response()->json(['data' => $items]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function academicYearsStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.manage_master'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.manage_master diperlukan untuk membuat tahun pelajaran.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:100'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $ay = $this->academicYearService->create(
                (int) TenantContext::getTenantId(),
                $validated,
                $request->user()
            );

            return response()->json([
                'message' => 'Tahun Pelajaran berhasil dibuat.',
                'data' => $ay,
            ], 201);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }
}
