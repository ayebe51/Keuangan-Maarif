<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Services;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Counterparty\Models\CounterpartyAlias;
use App\Domain\Counterparty\Services\CounterpartyService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Exceptions\SimilarSchoolExistsException;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Support\SchoolNameNormalizer;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Atomic Madrasah / School Master Onboarding coordinator (P22.1 / DEC-P22-002 Option A).
 *
 * Orchestrates Counterparty + SchoolProfile + CounterpartyAlias in a single transaction,
 * enforcing hard identity uniqueness (code, BRIVA) and soft confirmation for similar school names.
 */
class SchoolOnboardingService
{
    public function __construct(
        protected SchoolProfileService $schoolProfileService,
        protected CounterpartyService $counterpartyService
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function findSimilarSchools(int $organizationId, string $name, ?int $excludeCounterpartyId = null): array
    {
        $this->ensureTenantAccess($organizationId);
        $targetKey = SchoolNameNormalizer::similarityKey($name);
        if ($targetKey === '') {
            return [];
        }

        $schools = Counterparty::withoutGlobalScopes()
            ->with(['aliases' => fn ($q) => $q->where('is_active', true), 'schoolProfile'])
            ->where('organization_id', $organizationId)
            ->where('role', Counterparty::ROLE_SCHOOL)
            ->when($excludeCounterpartyId !== null, fn ($q) => $q->where('id', '!=', $excludeCounterpartyId))
            ->get();

        $matches = [];
        foreach ($schools as $cp) {
            $matched = SchoolNameNormalizer::similarityKey($cp->name) === $targetKey;

            if (! $matched) {
                foreach ($cp->aliases as $alias) {
                    if (SchoolNameNormalizer::similarityKey($alias->alias_name) === $targetKey) {
                        $matched = true;
                        break;
                    }
                }
            }

            if ($matched) {
                $matches[] = [
                    'counterparty_id' => $cp->id,
                    'code' => $cp->code,
                    'name' => $cp->name,
                    'school_level' => $cp->schoolProfile?->school_level?->value ?? null,
                    'affiliation_status' => $cp->schoolProfile?->affiliation_status?->value ?? null,
                    'district_name' => $cp->schoolProfile?->district_name,
                    'briva_number' => $cp->schoolProfile?->briva_number,
                    'is_active' => $cp->is_active,
                ];
            }
        }

        return $matches;
    }

    public function onboardOrUpdate(int $organizationId, array $data, User $actor): SchoolProfile
    {
        return DB::transaction(function () use ($organizationId, $data, $actor) {
            $this->ensureTenantAccess($organizationId);

            $counterpartyId = ! empty($data['counterparty_id']) ? (int) $data['counterparty_id'] : null;
            $confirmSimilar = filter_var($data['confirm_similar_name'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $name = SchoolNameNormalizer::cleanSpaces((string) ($data['name'] ?? ''));

            // Soft duplicate warning only when creating or when renaming triggers similarity match
            if ($name !== '' && ! $confirmSimilar) {
                $similar = $this->findSimilarSchools($organizationId, $name, $counterpartyId);
                if (! empty($similar)) {
                    throw new SimilarSchoolExistsException(
                        "Ditemukan madrasah dengan nama mirip ('{$similar[0]['name']}'). Konfirmasi diperlukan sebelum menyimpan sebagai entri terpisah.",
                        $similar
                    );
                }
            }

            $profile = $this->schoolProfileService->upsertProfile($organizationId, $data, $actor);

            if (! empty($data['aliases']) && is_array($data['aliases'])) {
                $cp = $profile->counterparty;
                foreach ($data['aliases'] as $aliasName) {
                    if (! is_string($aliasName)) {
                        continue;
                    }
                    $trimmed = SchoolNameNormalizer::cleanSpaces($aliasName);
                    if ($trimmed !== '') {
                        $this->counterpartyService->addAlias($cp, $trimmed, CounterpartyAlias::SOURCE_MANUAL, $actor);
                    }
                }
            }

            return $profile->fresh(['counterparty.aliases']);
        });
    }

    /**
     * @return Collection<int, CounterpartyAlias>
     */
    public function listAliases(int $organizationId, int $counterpartyId)
    {
        $this->ensureTenantAccess($organizationId);
        $cp = $this->findSchoolCounterpartyOrFail($organizationId, $counterpartyId);

        return CounterpartyAlias::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('counterparty_id', $cp->id)
            ->orderBy('alias_name')
            ->get();
    }

    public function addAlias(int $organizationId, int $counterpartyId, string $aliasName, User $actor): CounterpartyAlias
    {
        return DB::transaction(function () use ($organizationId, $counterpartyId, $aliasName, $actor) {
            $this->ensureTenantAccess($organizationId);
            $cp = $this->findSchoolCounterpartyOrFail($organizationId, $counterpartyId);

            return $this->counterpartyService->addAlias(
                $cp,
                SchoolNameNormalizer::cleanSpaces($aliasName),
                CounterpartyAlias::SOURCE_MANUAL,
                $actor
            );
        });
    }

    public function removeAlias(int $organizationId, int $counterpartyId, int $aliasId, User $actor): void
    {
        DB::transaction(function () use ($organizationId, $counterpartyId, $aliasId, $actor) {
            $this->ensureTenantAccess($organizationId);
            $cp = $this->findSchoolCounterpartyOrFail($organizationId, $counterpartyId);

            $alias = CounterpartyAlias::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('counterparty_id', $cp->id)
                ->findOrFail($aliasId);

            $this->counterpartyService->removeAlias($alias, $actor);
        });
    }

    private function findSchoolCounterpartyOrFail(int $organizationId, int $counterpartyId): Counterparty
    {
        $cp = Counterparty::withoutGlobalScopes()
            ->where('id', $counterpartyId)
            ->first();

        if (! $cp) {
            throw new InvalidArgumentException("Madrasah #{$counterpartyId} tidak ditemukan.");
        }

        if ((int) $cp->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("Madrasah #{$counterpartyId} bukan milik organisasi #{$organizationId}.");
        }

        if ($cp->role !== Counterparty::ROLE_SCHOOL) {
            throw new InvalidArgumentException("Counterparty '{$cp->name}' ber-role '{$cp->role}', bukan madrasah/sekolah.");
        }

        return $cp;
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk organisasi #{$organizationId}."
            );
        }
    }
}
