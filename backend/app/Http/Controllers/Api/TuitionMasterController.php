<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Services\AcademicYearService;
use App\Domain\Receivable\Services\SchoolOnboardingService;
use App\Domain\Receivable\Services\SchoolProfileService;
use App\Http\Controllers\Api\Concerns\HandlesTuitionExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class TuitionMasterController extends Controller
{
    use HandlesTuitionExceptions;

    private const READ_PERMISSIONS = [
        'master_data.view',
        'master_data.manage',
        'tuition.view',
        'tuition.manage_master',
        'tuition.manage_enrollment',
        'tuition.generate_batch',
        'receivable.view',
    ];

    private const WRITE_PERMISSIONS = [
        'master_data.manage',
        'tuition.manage_master',
    ];

    public function __construct(
        protected SchoolProfileService $schoolProfileService,
        protected AcademicYearService $academicYearService,
        protected SchoolOnboardingService $schoolOnboardingService
    ) {}

    public function schoolsIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::READ_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin master_data.view atau tuition.view diperlukan untuk melihat profil madrasah.');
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

    public function schoolsCheckDuplicates(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::READ_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin master_data.view atau tuition.view diperlukan.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'exclude_counterparty_id' => ['nullable', 'integer'],
        ]);

        try {
            $matches = $this->schoolOnboardingService->findSimilarSchools(
                (int) TenantContext::getTenantId(),
                $validated['name'],
                isset($validated['exclude_counterparty_id']) ? (int) $validated['exclude_counterparty_id'] : null
            );

            return response()->json(['data' => $matches]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function schoolsStore(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::WRITE_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin master_data.manage atau tuition.manage_master diperlukan untuk menyimpan profil madrasah.');
        }

        $validated = $request->validate([
            'counterparty_id' => ['nullable', 'integer'],
            'code' => ['nullable', 'string', 'max:50'],
            'name' => ['required_without:counterparty_id', 'nullable', 'string', 'max:255'],
            'npwp' => ['nullable', 'string', 'max:30'],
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
            'confirm_similar_name' => ['nullable', 'boolean'],
            'aliases' => ['nullable', 'array'],
            'aliases.*' => ['string', 'max:200'],
        ]);

        try {
            $profile = $this->schoolOnboardingService->onboardOrUpdate(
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
        if (! $this->userHasAnyPermission($request->user(), self::WRITE_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin master_data.manage atau tuition.manage_master diperlukan untuk memperbarui profil madrasah.');
        }

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:50'],
            'name' => ['nullable', 'string', 'max:255'],
            'npwp' => ['nullable', 'string', 'max:30'],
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
            'confirm_similar_name' => ['nullable', 'boolean'],
            'aliases' => ['nullable', 'array'],
            'aliases.*' => ['string', 'max:200'],
        ]);

        $validated['counterparty_id'] = $counterpartyId;

        try {
            $profile = $this->schoolOnboardingService->onboardOrUpdate(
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

    public function schoolAliasesIndex(Request $request, int $counterpartyId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::READ_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin melihat alias madrasah diperlukan.');
        }

        try {
            $aliases = $this->schoolOnboardingService->listAliases((int) TenantContext::getTenantId(), $counterpartyId);

            return response()->json(['data' => $aliases]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function schoolAliasesStore(Request $request, int $counterpartyId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::WRITE_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin mengelola alias madrasah diperlukan.');
        }

        $validated = $request->validate([
            'alias_name' => ['required', 'string', 'max:200'],
        ]);

        try {
            $alias = $this->schoolOnboardingService->addAlias(
                (int) TenantContext::getTenantId(),
                $counterpartyId,
                $validated['alias_name'],
                $request->user()
            );

            return response()->json([
                'message' => 'Alias madrasah berhasil ditambahkan.',
                'data' => $alias,
            ], 201);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function schoolAliasesDestroy(Request $request, int $counterpartyId, int $aliasId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::WRITE_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin menghapus alias madrasah diperlukan.');
        }

        try {
            $this->schoolOnboardingService->removeAlias(
                (int) TenantContext::getTenantId(),
                $counterpartyId,
                $aliasId,
                $request->user()
            );

            return response()->json([
                'message' => 'Alias madrasah berhasil dihapus.',
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function academicYearsIndex(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::READ_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin melihat daftar tahun pelajaran diperlukan.');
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
        if (! $this->userHasAnyPermission($request->user(), self::WRITE_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin mengelola tahun pelajaran diperlukan.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:100'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after:start_date'],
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

    public function academicYearsActivate(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::WRITE_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin mengaktifkan tahun pelajaran diperlukan.');
        }

        try {
            $ay = $this->academicYearService->activate(
                (int) TenantContext::getTenantId(),
                $id,
                $request->user()
            );

            return response()->json([
                'message' => "Tahun Pelajaran {$ay->code} berhasil diaktifkan.",
                'data' => $ay,
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function academicYearsClose(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::WRITE_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin menutup tahun pelajaran diperlukan.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        try {
            $ay = $this->academicYearService->close(
                (int) TenantContext::getTenantId(),
                $id,
                $validated['reason'],
                $request->user()
            );

            return response()->json([
                'message' => "Tahun Pelajaran {$ay->code} berhasil ditutup.",
                'data' => $ay,
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }
}
