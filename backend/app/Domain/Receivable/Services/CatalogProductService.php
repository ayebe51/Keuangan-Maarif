<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\UnitMeasure;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\CatalogProduct;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CatalogProductService
{
    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $likeOp = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

        $query = CatalogProduct::withoutGlobalScopes()
            ->with(['billingType:id,code,name,target_account_id,receivable_account_id', 'defaultProgram:id,code,name', 'creator:id,name'])
            ->where('organization_id', $organizationId);

        if (! empty($filters['billing_type_id'])) {
            $query->where('billing_type_id', (int) $filters['billing_type_id']);
        }

        if (! empty($filters['unit_measure'])) {
            $query->where('unit_measure', UnitMeasure::fromString((string) $filters['unit_measure'])->value);
        }

        if (! empty($filters['school_level_scope']) && strtoupper((string) $filters['school_level_scope']) !== 'ALL') {
            $query->where('school_level_scope', SchoolLevel::fromString((string) $filters['school_level_scope'])->value);
        }

        if (! empty($filters['product_group'])) {
            $query->where('product_group', trim((string) $filters['product_group']));
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function (Builder $q) use ($search, $likeOp): void {
                $q->where('code', $likeOp, $search)->orWhere('name', $likeOp, $search);
            });
        }

        return $query->orderBy('product_group')->orderBy('code')->orderBy('id');
    }

    public function create(int $organizationId, array $data, User $actor): CatalogProduct
    {
        return DB::transaction(function () use ($organizationId, $data, $actor): CatalogProduct {
            $this->ensureTenantAccess($organizationId);
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["catalog_product:{$organizationId}"]);
            }

            $code = strtoupper(trim((string) ($data['code'] ?? '')));
            $name = trim((string) ($data['name'] ?? ''));

            if ($code === '' || $name === '') {
                throw new InvalidArgumentException('Kode dan nama produk katalog wajib diisi.');
            }

            $dup = CatalogProduct::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', $code)
                ->exists();

            if ($dup) {
                throw new InvalidArgumentException("Kode produk katalog '{$code}' sudah terdaftar pada organisasi ini.");
            }

            $billingType = $this->resolveOwnedBillingType((int) ($data['billing_type_id'] ?? 0), $organizationId);
            $defaultProgramId = ! empty($data['default_program_id'])
                ? $this->resolveOwnedProgram((int) $data['default_program_id'], $organizationId)->id
                : null;

            $unitMeasure = UnitMeasure::fromString((string) ($data['unit_measure'] ?? UnitMeasure::PER_EKSEMPLAR->value))->value;
            $levelScope = SchoolLevel::fromString((string) ($data['school_level_scope'] ?? SchoolLevel::ALL->value))->value;
            $group = $this->normalizeProductGroup((string) ($data['product_group'] ?? CatalogProduct::GROUP_1));

            $product = CatalogProduct::create([
                'organization_id' => $organizationId,
                'billing_type_id' => $billingType->id,
                'default_program_id' => $defaultProgramId,
                'code' => $code,
                'name' => $name,
                'unit_measure' => $unitMeasure,
                'school_level_scope' => $levelScope,
                'product_group' => $group,
                'description' => isset($data['description']) ? (trim((string) $data['description']) ?: null) : null,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            AuditService::log(
                action: 'CATALOG_PRODUCT_CREATED',
                modelType: CatalogProduct::class,
                modelId: $product->id,
                newValues: $product->toArray(),
                notes: "Produk katalog {$product->code} ({$product->name}) dibuat oleh User #{$actor->id}",
                userId: $actor->id,
                organizationId: $organizationId
            );

            return $product->fresh(['billingType', 'defaultProgram', 'creator']);
        });
    }

    public function update(CatalogProduct $product, array $data, User $actor): CatalogProduct
    {
        return DB::transaction(function () use ($product, $data, $actor): CatalogProduct {
            $orgId = (int) $product->organization_id;
            $this->ensureTenantAccess($orgId);

            $locked = CatalogProduct::withoutGlobalScopes()
                ->where('id', $product->id)
                ->lockForUpdate()
                ->firstOrFail();

            $before = $locked->toArray();

            if (! empty($data['code'])) {
                $newCode = strtoupper(trim((string) $data['code']));
                if ($newCode !== $locked->code) {
                    $dup = CatalogProduct::withoutGlobalScopes()
                        ->where('organization_id', $orgId)
                        ->where('code', $newCode)
                        ->where('id', '!=', $locked->id)
                        ->exists();

                    if ($dup) {
                        throw new InvalidArgumentException("Kode produk katalog '{$newCode}' sudah digunakan.");
                    }
                    $locked->code = $newCode;
                }
            }

            if (array_key_exists('name', $data)) {
                $trimmed = trim((string) $data['name']);
                if ($trimmed === '') {
                    throw new InvalidArgumentException('Nama produk katalog tidak boleh kosong.');
                }
                $locked->name = $trimmed;
            }

            if (! empty($data['billing_type_id'])) {
                $locked->billing_type_id = $this->resolveOwnedBillingType((int) $data['billing_type_id'], $orgId)->id;
            }

            if (array_key_exists('default_program_id', $data)) {
                $locked->default_program_id = ! empty($data['default_program_id'])
                    ? $this->resolveOwnedProgram((int) $data['default_program_id'], $orgId)->id
                    : null;
            }

            if (! empty($data['unit_measure'])) {
                $locked->unit_measure = UnitMeasure::fromString((string) $data['unit_measure'])->value;
            }

            if (array_key_exists('school_level_scope', $data)) {
                $locked->school_level_scope = SchoolLevel::fromString((string) $data['school_level_scope'])->value;
            }

            if (! empty($data['product_group'])) {
                $locked->product_group = $this->normalizeProductGroup((string) $data['product_group']);
            }

            if (array_key_exists('description', $data)) {
                $locked->description = $data['description'] !== null ? (trim((string) $data['description']) ?: null) : null;
            }

            if (array_key_exists('is_active', $data)) {
                $locked->is_active = (bool) $data['is_active'];
            }

            $locked->updated_by = $actor->id;
            $locked->save();

            AuditService::log(
                action: 'CATALOG_PRODUCT_UPDATED',
                modelType: CatalogProduct::class,
                modelId: $locked->id,
                oldValues: $before,
                newValues: $locked->fresh()->toArray(),
                notes: "Produk katalog {$locked->code} diperbarui oleh User #{$actor->id}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $locked->fresh(['billingType', 'defaultProgram', 'creator', 'updater']);
        });
    }

    public function toggleActive(CatalogProduct $product, User $actor): CatalogProduct
    {
        return DB::transaction(function () use ($product, $actor): CatalogProduct {
            $orgId = (int) $product->organization_id;
            $this->ensureTenantAccess($orgId);

            $locked = CatalogProduct::withoutGlobalScopes()->where('id', $product->id)->lockForUpdate()->firstOrFail();
            $before = $locked->toArray();
            $locked->is_active = ! $locked->is_active;
            $locked->updated_by = $actor->id;
            $locked->save();

            AuditService::log(
                action: $locked->is_active ? 'CATALOG_PRODUCT_ACTIVATED' : 'CATALOG_PRODUCT_DEACTIVATED',
                modelType: CatalogProduct::class,
                modelId: $locked->id,
                oldValues: $before,
                newValues: $locked->fresh()->toArray(),
                notes: "Status produk {$locked->code} diubah menjadi ".($locked->is_active ? 'AKTIF' : 'NONAKTIF'),
                userId: $actor->id,
                organizationId: $orgId
            );

            return $locked->fresh(['billingType', 'defaultProgram']);
        });
    }

    private function resolveOwnedBillingType(int $billingTypeId, int $organizationId): BillingType
    {
        $bt = BillingType::withoutGlobalScopes()->find($billingTypeId);
        if (! $bt) {
            throw new InvalidArgumentException("Jenis tagihan #{$billingTypeId} tidak ditemukan.");
        }
        if ((int) $bt->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Jenis tagihan #{$billingTypeId} milik organisasi berbeda.");
        }

        return $bt;
    }

    private function resolveOwnedProgram(int $programId, int $organizationId): Program
    {
        $program = Program::withoutGlobalScopes()->find($programId);
        if (! $program) {
            throw new InvalidArgumentException("Program #{$programId} tidak ditemukan.");
        }
        if ((int) $program->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Program #{$programId} milik organisasi berbeda.");
        }

        return $program;
    }

    private function normalizeProductGroup(string $group): string
    {
        $clean = strtolower(trim($group));
        if (! in_array($clean, [CatalogProduct::GROUP_1, CatalogProduct::GROUP_2], true)) {
            throw new InvalidArgumentException("Kelompok produk harus 'group_1' atau 'group_2', diberikan: {$group}.");
        }

        return $clean;
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk katalog produk organisasi #{$organizationId}."
            );
        }
    }
}
