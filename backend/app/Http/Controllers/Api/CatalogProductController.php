<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\UnitMeasure;
use App\Domain\Receivable\Models\CatalogProduct;
use App\Domain\Receivable\Services\CatalogProductService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CatalogProductController extends Controller
{
    private const READ_PERMISSIONS = [
        'receivable.view',
        'receivable.create',
        'receivable.allocate',
        'master_data.view',
        'master_data.manage',
        'tuition.view',
        'report.view',
        'audit.view',
    ];

    private const WRITE_PERMISSIONS = [
        'receivable.create',
        'master_data.manage',
    ];

    public function __construct(
        protected CatalogProductService $catalogProductService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::READ_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin receivable.view atau master_data.view diperlukan untuk melihat katalog produk.');
        }

        $tenantId = (int) TenantContext::getTenantId();
        $query = $this->catalogProductService->list($tenantId, [
            'billing_type_id' => $request->query('billing_type_id'),
            'unit_measure' => $request->query('unit_measure'),
            'school_level_scope' => $request->query('school_level_scope'),
            'product_group' => $request->query('product_group'),
            'is_active' => $request->query('is_active'),
            'search' => $request->query('search'),
        ]);

        return response()->json(['data' => $query->get()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::READ_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat detail produk.');
        }

        $tenantId = (int) TenantContext::getTenantId();
        $product = CatalogProduct::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->with(['billingType', 'defaultProgram', 'creator', 'updater'])
            ->findOrFail($id);

        return response()->json(['data' => $product]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::WRITE_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin receivable.create atau master_data.manage diperlukan untuk membuat produk katalog.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:150'],
            'billing_type_id' => ['required', 'integer'],
            'default_program_id' => ['nullable', 'integer'],
            'unit_measure' => ['required', 'string', 'in:'.implode(',', UnitMeasure::values())],
            'school_level_scope' => ['nullable', 'string', 'in:'.implode(',', SchoolLevel::values())],
            'product_group' => ['nullable', 'string', 'in:group_1,group_2'],
            'description' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $product = $this->catalogProductService->create(
                (int) TenantContext::getTenantId(),
                $validated,
                $request->user()
            );

            return response()->json([
                'message' => 'Produk katalog berhasil dibuat.',
                'data' => $product,
            ], 201);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::WRITE_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin receivable.create atau master_data.manage diperlukan untuk mengubah produk katalog.');
        }

        $tenantId = (int) TenantContext::getTenantId();
        $product = CatalogProduct::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:50'],
            'name' => ['nullable', 'string', 'max:150'],
            'billing_type_id' => ['nullable', 'integer'],
            'default_program_id' => ['nullable', 'integer'],
            'unit_measure' => ['nullable', 'string', 'in:'.implode(',', UnitMeasure::values())],
            'school_level_scope' => ['nullable', 'string', 'in:'.implode(',', SchoolLevel::values())],
            'product_group' => ['nullable', 'string', 'in:group_1,group_2'],
            'description' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $updated = $this->catalogProductService->update($product, $validated, $request->user());

            return response()->json([
                'message' => 'Produk katalog berhasil diperbarui.',
                'data' => $updated,
            ]);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function toggleActive(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), self::WRITE_PERMISSIONS)) {
            return $this->denyPermission('Akses ditolak: izin receivable.create atau master_data.manage diperlukan untuk mengubah status produk.');
        }

        $tenantId = (int) TenantContext::getTenantId();
        $product = CatalogProduct::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        try {
            $updated = $this->catalogProductService->toggleActive($product, $request->user());

            return response()->json([
                'message' => 'Status produk katalog berhasil diperbarui.',
                'data' => $updated,
            ]);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }
}
