<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\TariffVersionDTO;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\GradeBand;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\UnitMeasure;
use App\Domain\Receivable\Exceptions\InvalidTariffAmountException;
use App\Domain\Receivable\Exceptions\InvalidTariffEffectiveRangeException;
use App\Domain\Receivable\Exceptions\InvalidTariffStatusTransitionException;
use App\Domain\Receivable\Exceptions\NoApplicableTariffException;
use App\Domain\Receivable\Exceptions\OverlappingActiveTariffException;
use App\Domain\Receivable\Exceptions\TariffAmbiguityException;
use App\Domain\Receivable\Exceptions\TariffComponentMismatchException;
use App\Domain\Receivable\Exceptions\TariffNotApprovedException;
use App\Domain\Receivable\Exceptions\TariffSelfApprovalException;
use App\Domain\Receivable\Models\TariffVersion;
use App\Domain\Receivable\Services\TariffService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TariffController extends Controller
{
    public function __construct(
        protected TariffService $tariffService
    ) {}

    /**
     * Lists tariffs with filtering.
     */
    public function index(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.create', 'receivable.allocate', 'report.view', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat daftar tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $query = $this->tariffService->list($tenantId, [
            'billing_type_id' => $request->query('billing_type_id'),
            'catalog_product_id' => $request->query('catalog_product_id'),
            'unit_measure' => $request->query('unit_measure'),
            'school_level' => $request->query('school_level'),
            'affiliation_status' => $request->query('affiliation_status'),
            'grade_band' => $request->query('grade_band'),
            'counterparty_id' => $request->query('counterparty_id'),
            'status' => $request->query('status'),
            'date' => $request->query('date'),
        ]);

        $perPage = (int) $request->query('per_page', 25);
        if ($perPage > 0 && $request->has('page')) {
            $tariffs = $query->paginate($perPage);
        } else {
            $tariffs = $query->get();
        }

        return response()->json(['data' => $tariffs]);
    }

    /**
     * Shows a specific tariff version.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.create', 'receivable.allocate', 'report.view', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat detail tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $tariff = TariffVersion::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->with(['billingType', 'catalogProduct', 'counterparty', 'program', 'components', 'creator', 'approver', 'activator'])
            ->findOrFail($id);

        return response()->json(['data' => $tariff]);
    }

    /**
     * Creates a new draft tariff version.
     */
    public function store(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.create'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.create diperlukan untuk membuat draf tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'billing_type_id' => ['required', 'integer', 'exists:billing_types,id'],
            'catalog_product_id' => ['nullable', 'integer'],
            'unit_measure' => ['nullable', 'string', 'in:'.implode(',', UnitMeasure::values())],
            'school_level' => ['nullable', 'string', 'in:'.implode(',', SchoolLevel::values())],
            'affiliation_status' => ['nullable', 'string', 'in:'.implode(',', AffiliationStatus::values())],
            'grade_band' => ['nullable', 'string', 'in:'.implode(',', GradeBand::values())],
            'counterparty_id' => ['nullable', 'integer'],
            'program_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'min:0'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'sk_reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'components' => ['nullable', 'array'],
            'components.*.component_code' => ['required_with:components', 'string', 'max:50'],
            'components.*.component_name' => ['required_with:components', 'string', 'max:150'],
            'components.*.recipient_label' => ['nullable', 'string', 'max:120'],
            'components.*.layer_visibility' => ['nullable', 'string', 'in:public_layer1,internal_layer2'],
            'components.*.amount' => ['required_with:components', 'numeric', 'min:0'],
            'components.*.sort_order' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $dto = TariffVersionDTO::fromArray($validated, $tenantId);
            $tariff = $this->tariffService->createDraft($dto, $request->user());

            return response()->json([
                'message' => 'Draf tarif berhasil dibuat.',
                'data' => $tariff,
            ], 201);
        } catch (TariffComponentMismatchException|InvalidTariffAmountException|InvalidTariffEffectiveRangeException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Updates an existing draft tariff version.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.create'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.create diperlukan untuk memperbarui draf tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $tariff = TariffVersion::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        $validated = $request->validate([
            'amount' => ['nullable', 'numeric', 'min:0'],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'sk_reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'program_id' => ['nullable', 'integer'],
            'components' => ['nullable', 'array'],
            'components.*.component_code' => ['required_with:components', 'string', 'max:50'],
            'components.*.component_name' => ['required_with:components', 'string', 'max:150'],
            'components.*.recipient_label' => ['nullable', 'string', 'max:120'],
            'components.*.layer_visibility' => ['nullable', 'string', 'in:public_layer1,internal_layer2'],
            'components.*.amount' => ['required_with:components', 'numeric', 'min:0'],
            'components.*.sort_order' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $updated = $this->tariffService->updateDraft($tariff, $validated, $request->user());

            return response()->json([
                'message' => 'Draf tarif berhasil diperbarui.',
                'data' => $updated,
            ]);
        } catch (TariffComponentMismatchException|InvalidTariffStatusTransitionException|InvalidTariffAmountException|InvalidTariffEffectiveRangeException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Submits a draft tariff for approval.
     */
    public function submit(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.create'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.create diperlukan untuk mengajukan tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $tariff = TariffVersion::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        try {
            $submitted = $this->tariffService->submitForApproval($tariff, $request->user());

            return response()->json([
                'message' => 'Tarif berhasil diajukan untuk persetujuan.',
                'data' => $submitted,
            ]);
        } catch (InvalidTariffStatusTransitionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Approves a tariff version (Maker-Checker enforced).
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.approve', 'journal.post', 'receivable.approve'])) {
            return $this->denyPermission('Akses ditolak: izin persetujuan diperlukan untuk menyetujui tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $tariff = TariffVersion::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        $validated = $request->validate([
            'sk_reference' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $approved = $this->tariffService->approve(
                $tariff,
                $request->user(),
                $validated['sk_reference'] ?? null
            );

            return response()->json([
                'message' => 'Tarif berhasil disetujui.',
                'data' => $approved,
            ]);
        } catch (TariffSelfApprovalException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidTariffStatusTransitionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Activates an approved tariff version.
     */
    public function activate(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.approve', 'journal.post', 'receivable.approve', 'receivable.create'])) {
            return $this->denyPermission('Akses ditolak: izin pengelolaan atau persetujuan diperlukan untuk mengaktifkan tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $tariff = TariffVersion::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        try {
            $activated = $this->tariffService->activate($tariff, $request->user());

            return response()->json([
                'message' => 'Tarif berhasil diaktifkan.',
                'data' => $activated,
            ]);
        } catch (TariffNotApprovedException|OverlappingActiveTariffException|InvalidTariffStatusTransitionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Expires an active tariff version.
     */
    public function expire(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.approve', 'journal.post', 'receivable.approve', 'receivable.create'])) {
            return $this->denyPermission('Akses ditolak: izin pengelolaan atau persetujuan diperlukan untuk mengakhiri tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $tariff = TariffVersion::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        $validated = $request->validate([
            'expire_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        try {
            $expired = $this->tariffService->expire(
                $tariff,
                $request->user(),
                $validated['expire_date'] ?? null
            );

            return response()->json([
                'message' => 'Masa berlaku tarif berhasil diakhiri.',
                'data' => $expired,
            ]);
        } catch (InvalidTariffStatusTransitionException|InvalidTariffEffectiveRangeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Cancels a tariff version.
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.create', 'journal.approve'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.create diperlukan untuk membatalkan tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $tariff = TariffVersion::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        try {
            $cancelled = $this->tariffService->cancel(
                $tariff,
                $request->user(),
                $validated['reason']
            );

            return response()->json([
                'message' => 'Tarif berhasil dibatalkan.',
                'data' => $cancelled,
            ]);
        } catch (InvalidTariffStatusTransitionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Resolves the applicable tariff for a specific billing type, school level, and date.
     */
    public function resolve(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.create', 'receivable.allocate', 'report.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk membaca tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'billing_type_id' => ['required', 'integer', 'exists:billing_types,id'],
            'catalog_product_id' => ['nullable', 'integer'],
            'unit_measure' => ['nullable', 'string', 'in:'.implode(',', UnitMeasure::values())],
            'school_level' => ['required', 'string'],
            'affiliation_status' => ['nullable', 'string', 'in:'.implode(',', AffiliationStatus::values())],
            'grade_band' => ['nullable', 'string', 'in:'.implode(',', GradeBand::values())],
            'counterparty_id' => ['nullable', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        try {
            $tariff = $this->tariffService->resolveApplicableTariffOrFail(
                $tenantId,
                (int) $validated['billing_type_id'],
                $validated['school_level'],
                $validated['date'],
                $validated['affiliation_status'] ?? AffiliationStatus::ALL,
                isset($validated['catalog_product_id']) ? (int) $validated['catalog_product_id'] : null,
                $validated['grade_band'] ?? GradeBand::ALL,
                isset($validated['counterparty_id']) ? (int) $validated['counterparty_id'] : null,
                $validated['unit_measure'] ?? null
            );

            return response()->json([
                'data' => $tariff->load(['billingType', 'catalogProduct', 'counterparty', 'program', 'components', 'creator', 'approver', 'activator']),
            ]);
        } catch (NoApplicableTariffException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (TariffAmbiguityException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Retrieves the complete version history for a billing type.
     */
    public function history(Request $request, int $billingTypeId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.create', 'receivable.allocate', 'report.view', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat riwayat tarif.');
        }

        $tenantId = TenantContext::getTenantId();

        $schoolLevel = $request->query('school_level');
        $affiliationStatus = $request->query('affiliation_status');
        $history = $this->tariffService->getTariffHistory($tenantId, $billingTypeId, $schoolLevel, $affiliationStatus);

        return response()->json(['data' => $history]);
    }

    /**
     * Prevents hard-delete of tariff versions.
     */
    public function destroy(int $id): JsonResponse
    {
        return response()->json([
            'message' => 'Penghapusan fisik (hard delete) versi tarif tidak diizinkan untuk menjaga integritas jejak audit. Gunakan endpoint pembatalan (POST /tariffs/{id}/cancel).',
        ], 405);
    }
}
