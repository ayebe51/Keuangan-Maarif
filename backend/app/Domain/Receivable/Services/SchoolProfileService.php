<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Counterparty\Models\CounterpartyAlias;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Manages madrasah/school metadata profiles, affiliation status (murni vs afiliasi),
 * and BRI Smart Billing (BRIVA) customer bindings for Counterparty::ROLE_SCHOOL.
 */
class SchoolProfileService
{
    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = SchoolProfile::withoutGlobalScopes()
            ->with(['counterparty:id,code,name,phone,email,address,is_active'])
            ->where('organization_id', $organizationId);

        if (! empty($filters['school_level']) && strtoupper((string) $filters['school_level']) !== 'ALL') {
            $query->where('school_level', SchoolLevel::fromString((string) $filters['school_level'])->value);
        }

        if (! empty($filters['affiliation_status']) && strtoupper((string) $filters['affiliation_status']) !== 'ALL') {
            $query->where('affiliation_status', AffiliationStatus::fromString((string) $filters['affiliation_status'])->value);
        }

        if (! empty($filters['district_name'])) {
            $query->where('district_name', 'LIKE', '%'.trim((string) $filters['district_name']).'%');
        }

        if (isset($filters['has_briva']) && $filters['has_briva'] !== '') {
            if (filter_var($filters['has_briva'], FILTER_VALIDATE_BOOLEAN)) {
                $query->whereNotNull('briva_number')->where('briva_number', '!=', '');
            } else {
                $query->where(function (Builder $q) {
                    $q->whereNull('briva_number')->orWhere('briva_number', '');
                });
            }
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function (Builder $q) use ($search) {
                $q->where('briva_number', 'LIKE', $search)
                    ->orWhere('briva_customer_id', 'LIKE', $search)
                    ->orWhere('district_name', 'LIKE', $search)
                    ->orWhere('headmaster_name', 'LIKE', $search)
                    ->orWhereHas('counterparty', function (Builder $cp) use ($search) {
                        $cp->where('name', 'LIKE', $search)
                            ->orWhere('code', 'LIKE', $search);
                    });
            });
        }

        return $query->orderBy('school_level')->orderBy('district_name')->orderBy('id');
    }

    public function upsertProfile(int $organizationId, array $data, User $actor): SchoolProfile
    {
        return DB::transaction(function () use ($organizationId, $data, $actor) {
            $this->ensureTenantAccess($organizationId);

            $level = SchoolLevel::fromString((string) ($data['school_level'] ?? ''));
            if ($level === SchoolLevel::ALL) {
                throw new InvalidArgumentException('Jenjang madrasah/sekolah wajib spesifik (MI, SD, MTS, SMP, MA, SMA, SMK, atau RA).');
            }

            $affiliation = AffiliationStatus::fromString((string) ($data['affiliation_status'] ?? AffiliationStatus::MURNI->value));
            if ($affiliation === AffiliationStatus::ALL) {
                throw new InvalidArgumentException("Status afiliasi sekolah wajib 'murni' atau 'afiliasi'.");
            }

            $counterparty = $this->resolveOrCreateSchoolCounterparty($organizationId, $data);

            $brivaCustomerId = $this->nullableTrim($data['briva_customer_id'] ?? null);
            $brivaNumber = $this->nullableTrim($data['briva_number'] ?? null);
            $this->assertUniqueBrivaBindings($organizationId, $counterparty->id, $brivaCustomerId, $brivaNumber);

            $existing = SchoolProfile::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('counterparty_id', $counterparty->id)
                ->first();

            $oldValues = $existing?->toArray();
            $groupMeta = $this->resolveBrivaGroupDefaults($level, $data);

            $profile = SchoolProfile::withoutGlobalScopes()->updateOrCreate(
                [
                    'organization_id' => $organizationId,
                    'counterparty_id' => $counterparty->id,
                ],
                [
                    'school_level' => $level->value,
                    'affiliation_status' => $affiliation->value,
                    'district_name' => $this->nullableTrim($data['district_name'] ?? $existing?->district_name),
                    'region_group' => $this->nullableTrim($data['region_group'] ?? $existing?->region_group),
                    'headmaster_name' => $this->nullableTrim($data['headmaster_name'] ?? $existing?->headmaster_name),
                    'headmaster_phone' => $this->nullableTrim($data['headmaster_phone'] ?? $existing?->headmaster_phone),
                    'briva_customer_id' => $brivaCustomerId ?? $existing?->briva_customer_id,
                    'briva_group_id' => $groupMeta['group_id'],
                    'briva_group_name' => $groupMeta['group_name'],
                    'briva_number' => $brivaNumber ?? $existing?->briva_number,
                    'briva_registration_no' => $this->nullableTrim($data['briva_registration_no'] ?? $existing?->briva_registration_no ?? '1234'),
                    'briva_email_status' => $this->nullableTrim($data['briva_email_status'] ?? $existing?->briva_email_status),
                    'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : ($existing?->is_active ?? true),
                    'created_by' => $existing?->created_by ?? $actor->id,
                    'updated_by' => $actor->id,
                ]
            );

            AuditService::log(
                action: $existing ? 'SCHOOL_PROFILE_UPDATED' : 'SCHOOL_PROFILE_CREATED',
                modelType: SchoolProfile::class,
                modelId: $profile->id,
                oldValues: $oldValues,
                newValues: $profile->fresh()->toArray(),
                notes: "Profil madrasah {$counterparty->name} ({$level->value}/{$affiliation->value}) disimpan oleh User #{$actor->id}",
                userId: $actor->id,
                organizationId: $organizationId
            );

            return $profile->fresh(['counterparty']);
        });
    }

    public function resolveByBriva(int $organizationId, string $brivaOrCustomerId): ?SchoolProfile
    {
        $this->ensureTenantAccess($organizationId);
        $needle = preg_replace('/[^0-9A-Za-z]/', '', trim($brivaOrCustomerId));
        if ($needle === '' || $needle === null) {
            return null;
        }

        return SchoolProfile::withoutGlobalScopes()
            ->with(['counterparty'])
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->where(function (Builder $q) use ($needle) {
                $q->where('briva_number', $needle)
                    ->orWhere('briva_customer_id', $needle);
            })
            ->first();
    }

    private function resolveOrCreateSchoolCounterparty(int $organizationId, array $data): Counterparty
    {
        if (! empty($data['counterparty_id'])) {
            $cp = Counterparty::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', (int) $data['counterparty_id'])
                ->first();

            if (! $cp) {
                throw new CrossTenantViolationException(
                    "Counterparty #{$data['counterparty_id']} tidak ditemukan pada organisasi #{$organizationId}."
                );
            }

            if ($cp->role !== Counterparty::ROLE_SCHOOL) {
                throw new InvalidArgumentException("Counterparty '{$cp->name}' ber-role '{$cp->role}', bukan 'school'.");
            }

            $updates = array_filter([
                'name' => ! empty($data['name']) ? trim((string) $data['name']) : null,
                'phone' => $this->nullableTrim($data['phone'] ?? null),
                'email' => $this->nullableTrim($data['email'] ?? null),
                'address' => $this->nullableTrim($data['address'] ?? null),
            ], fn ($v) => $v !== null);

            if (! empty($updates)) {
                $cp->fill($updates);
                $cp->save();
            }

            return $cp;
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Nama madrasah/sekolah wajib diisi jika counterparty_id tidak disediakan.');
        }

        $code = $this->nullableTrim($data['code'] ?? null)
            ?? 'SCH-'.strtoupper(substr(md5(strtolower($name)), 0, 8));

        $cp = Counterparty::withoutGlobalScopes()->firstOrCreate(
            ['organization_id' => $organizationId, 'code' => $code],
            [
                'role' => Counterparty::ROLE_SCHOOL,
                'name' => $name,
                'phone' => $this->nullableTrim($data['phone'] ?? null),
                'email' => $this->nullableTrim($data['email'] ?? null),
                'address' => $this->nullableTrim($data['address'] ?? null),
                'is_active' => true,
            ]
        );

        CounterpartyAlias::withoutGlobalScopes()->firstOrCreate(
            [
                'organization_id' => $organizationId,
                'counterparty_id' => $cp->id,
                'alias_name' => $name,
            ],
            ['source' => CounterpartyAlias::SOURCE_MANUAL]
        );

        return $cp;
    }

    private function assertUniqueBrivaBindings(
        int $organizationId,
        int $counterpartyId,
        ?string $brivaCustomerId,
        ?string $brivaNumber
    ): void {
        if ($brivaCustomerId !== null) {
            $dupCust = SchoolProfile::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('briva_customer_id', $brivaCustomerId)
                ->where('counterparty_id', '!=', $counterpartyId)
                ->exists();
            if ($dupCust) {
                throw new InvalidArgumentException("ID Pelanggan BRIVA '{$brivaCustomerId}' sudah digunakan oleh madrasah lain.");
            }
        }

        if ($brivaNumber !== null) {
            $dupNo = SchoolProfile::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('briva_number', $brivaNumber)
                ->where('counterparty_id', '!=', $counterpartyId)
                ->exists();
            if ($dupNo) {
                throw new InvalidArgumentException("Nomor BRIVA '{$brivaNumber}' sudah digunakan oleh madrasah lain.");
            }
        }
    }

    /**
     * @return array{group_id: string, group_name: string}
     */
    private function resolveBrivaGroupDefaults(SchoolLevel $level, array $data): array
    {
        $groupId = $this->nullableTrim($data['briva_group_id'] ?? null);
        $groupName = $this->nullableTrim($data['briva_group_name'] ?? null);

        if ($groupId !== null && $groupName !== null) {
            return ['group_id' => $groupId, 'group_name' => $groupName];
        }

        return match ($level) {
            SchoolLevel::RA, SchoolLevel::MI, SchoolLevel::SD => [
                'group_id' => $groupId ?? '36684',
                'group_name' => $groupName ?? 'MI',
            ],
            SchoolLevel::MTS, SchoolLevel::SMP => [
                'group_id' => $groupId ?? '36685',
                'group_name' => $groupName ?? 'MTs / SMP',
            ],
            default => [
                'group_id' => $groupId ?? '36686',
                'group_name' => $groupName ?? 'MA / SMA / SMK',
            ],
        };
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk profil madrasah organisasi #{$organizationId}."
            );
        }
    }
}
