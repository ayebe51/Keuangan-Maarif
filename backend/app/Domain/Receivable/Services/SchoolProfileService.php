<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Counterparty\Models\CounterpartyAlias;
use App\Domain\Counterparty\Services\CounterpartyService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Exceptions\DuplicateSchoolIdentityException;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Support\SchoolNameNormalizer;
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

        $likeOp = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

        $query = SchoolProfile::withoutGlobalScopes()
            ->with([
                'counterparty:id,code,name,npwp,phone,email,address,is_active',
                'counterparty.aliases' => fn ($q) => $q->orderBy('alias_name'),
            ])
            ->where('organization_id', $organizationId);

        if (! empty($filters['school_level']) && strtoupper((string) $filters['school_level']) !== 'ALL') {
            $query->where('school_level', SchoolLevel::fromString((string) $filters['school_level'])->value);
        }

        if (! empty($filters['affiliation_status']) && strtoupper((string) $filters['affiliation_status']) !== 'ALL') {
            $query->where('affiliation_status', AffiliationStatus::fromString((string) $filters['affiliation_status'])->value);
        }

        if (! empty($filters['district_name'])) {
            $query->where('district_name', $likeOp, '%'.trim((string) $filters['district_name']).'%');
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
            $query->where(function (Builder $q) use ($search, $likeOp) {
                $q->where('briva_number', $likeOp, $search)
                    ->orWhere('briva_customer_id', $likeOp, $search)
                    ->orWhere('district_name', $likeOp, $search)
                    ->orWhere('headmaster_name', $likeOp, $search)
                    ->orWhereHas('counterparty', function (Builder $cp) use ($search, $likeOp) {
                        $cp->where('name', $likeOp, $search)
                            ->orWhere('code', $likeOp, $search)
                            ->orWhereHas('aliases', fn (Builder $aq) => $aq->where('alias_name', $likeOp, $search));
                    });
            });
        }

        return $query->orderBy('school_level')->orderBy('district_name')->orderBy('id');
    }

    public function upsertProfile(int $organizationId, array $data, User $actor): SchoolProfile
    {
        return DB::transaction(function () use ($organizationId, $data, $actor) {
            $this->ensureTenantAccess($organizationId);
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["school_onboarding:{$organizationId}"]);
            }

            $level = SchoolLevel::fromString((string) ($data['school_level'] ?? ''));
            if ($level === SchoolLevel::ALL) {
                throw new InvalidArgumentException('Jenjang madrasah/sekolah wajib spesifik (MI, SD, MTS, SMP, MA, SMA, SMK, atau RA).');
            }

            $affiliation = AffiliationStatus::fromString((string) ($data['affiliation_status'] ?? AffiliationStatus::MURNI->value));
            if ($affiliation === AffiliationStatus::ALL) {
                throw new InvalidArgumentException("Status afiliasi sekolah wajib 'murni' atau 'afiliasi'.");
            }

            $counterparty = $this->resolveOrCreateSchoolCounterparty($organizationId, $data, $actor);

            $existing = SchoolProfile::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('counterparty_id', $counterparty->id)
                ->lockForUpdate()
                ->first();

            $brivaCustomerId = array_key_exists('briva_customer_id', $data)
                ? SchoolNameNormalizer::cleanBrivaToken($data['briva_customer_id'])
                : $existing?->briva_customer_id;

            $brivaNumber = array_key_exists('briva_number', $data)
                ? SchoolNameNormalizer::cleanBrivaToken($data['briva_number'])
                : $existing?->briva_number;

            $this->assertUniqueBrivaBindings($organizationId, $counterparty->id, $brivaCustomerId, $brivaNumber);

            $oldValues = $existing?->toArray();
            $groupMeta = $this->resolveBrivaGroupDefaults($level, $data, $existing);

            $profile = SchoolProfile::withoutGlobalScopes()->updateOrCreate(
                [
                    'organization_id' => $organizationId,
                    'counterparty_id' => $counterparty->id,
                ],
                [
                    'school_level' => $level->value,
                    'affiliation_status' => $affiliation->value,
                    'district_name' => array_key_exists('district_name', $data) ? $this->nullableTrim($data['district_name']) : $existing?->district_name,
                    'region_group' => array_key_exists('region_group', $data) ? $this->nullableTrim($data['region_group']) : $existing?->region_group,
                    'headmaster_name' => array_key_exists('headmaster_name', $data) ? $this->nullableTrim($data['headmaster_name']) : $existing?->headmaster_name,
                    'headmaster_phone' => array_key_exists('headmaster_phone', $data) ? $this->nullableTrim($data['headmaster_phone']) : $existing?->headmaster_phone,
                    'briva_customer_id' => $brivaCustomerId,
                    'briva_group_id' => $groupMeta['group_id'],
                    'briva_group_name' => $groupMeta['group_name'],
                    'briva_number' => $brivaNumber,
                    'briva_registration_no' => array_key_exists('briva_registration_no', $data)
                        ? ($this->nullableTrim($data['briva_registration_no']) ?? '1234')
                        : ($existing?->briva_registration_no ?? '1234'),
                    'briva_email_status' => array_key_exists('briva_email_status', $data) ? $this->nullableTrim($data['briva_email_status']) : $existing?->briva_email_status,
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

            return $profile->fresh(['counterparty.aliases']);
        });
    }

    public function resolveByBriva(int $organizationId, string $brivaOrCustomerId): ?SchoolProfile
    {
        $this->ensureTenantAccess($organizationId);
        $needle = SchoolNameNormalizer::cleanBrivaToken($brivaOrCustomerId);
        if ($needle === null) {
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

    private function resolveOrCreateSchoolCounterparty(int $organizationId, array $data, User $actor): Counterparty
    {
        if (! empty($data['counterparty_id'])) {
            $cp = Counterparty::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', (int) $data['counterparty_id'])
                ->lockForUpdate()
                ->first();

            if (! $cp) {
                throw new CrossTenantViolationException(
                    "Counterparty #{$data['counterparty_id']} tidak ditemukan pada organisasi #{$organizationId}."
                );
            }

            if ($cp->role !== Counterparty::ROLE_SCHOOL) {
                throw new InvalidArgumentException("Counterparty '{$cp->name}' ber-role '{$cp->role}', bukan 'school'.");
            }

            if (array_key_exists('code', $data)) {
                $newCode = $this->nullableTrim($data['code']);
                if ($newCode !== null && $newCode !== $cp->code) {
                    $codeInUse = Counterparty::withTrashed()
                        ->withoutGlobalScopes()
                        ->where('organization_id', $organizationId)
                        ->where('code', $newCode)
                        ->where('id', '!=', $cp->id)
                        ->exists();
                    if ($codeInUse) {
                        throw new DuplicateSchoolIdentityException("Kode madrasah/counterparty '{$newCode}' sudah digunakan entitas lain.");
                    }
                    $cp->code = $newCode;
                } elseif ($newCode === null) {
                    $cp->code = null;
                }
            }

            if (array_key_exists('name', $data)) {
                $cleanName = SchoolNameNormalizer::cleanSpaces((string) $data['name']);
                if ($cleanName === '') {
                    throw new InvalidArgumentException('Nama madrasah/sekolah tidak boleh kosong.');
                }
                $cp->name = $cleanName;
            }

            if (array_key_exists('npwp', $data)) {
                $cp->npwp = $this->nullableTrim($data['npwp']);
            }
            if (array_key_exists('phone', $data)) {
                $cp->phone = $this->nullableTrim($data['phone']);
            }
            if (array_key_exists('email', $data)) {
                $cp->email = $this->nullableTrim($data['email']);
            }
            if (array_key_exists('address', $data)) {
                $cp->address = $this->nullableTrim($data['address']);
            }
            if (array_key_exists('is_active', $data)) {
                $cp->is_active = (bool) $data['is_active'];
            }

            if ($cp->isDirty()) {
                $cp->save();
            }

            return $cp;
        }

        $name = SchoolNameNormalizer::cleanSpaces((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Nama madrasah/sekolah wajib diisi jika counterparty_id tidak disediakan.');
        }

        $explicitCode = $this->nullableTrim($data['code'] ?? null);
        if ($explicitCode !== null) {
            $codeExists = Counterparty::withTrashed()
                ->withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', $explicitCode)
                ->exists();

            if ($codeExists) {
                throw new DuplicateSchoolIdentityException("Kode madrasah/counterparty '{$explicitCode}' sudah terdaftar.");
            }
            $code = $explicitCode;
        } else {
            $code = $this->generateUniqueSchoolCode($organizationId, $name);
        }

        $cp = Counterparty::create([
            'organization_id' => $organizationId,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => $code,
            'name' => $name,
            'npwp' => $this->nullableTrim($data['npwp'] ?? null),
            'phone' => $this->nullableTrim($data['phone'] ?? null),
            'email' => $this->nullableTrim($data['email'] ?? null),
            'address' => $this->nullableTrim($data['address'] ?? null),
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ]);

        // Ensure default alias matches counterparty name safely without triggering cross-school 23505
        try {
            app(CounterpartyService::class)->addAlias($cp, $name, CounterpartyAlias::SOURCE_MANUAL, $actor);
        } catch (InvalidArgumentException $e) {
            throw new DuplicateSchoolIdentityException(
                "Nama madrasah '{$name}' bertabrakan dengan alias madrasah lain: {$e->getMessage()}"
            );
        }

        return $cp;
    }

    private function generateUniqueSchoolCode(int $organizationId, string $name): string
    {
        $base = 'SCH-'.strtoupper(substr(md5(strtolower($name)), 0, 8));
        $candidate = $base;
        $seq = 2;

        while (Counterparty::withTrashed()
            ->withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', $candidate)
            ->exists()) {
            $candidate = $base.'-'.$seq;
            $seq++;
        }

        return $candidate;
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
                throw new DuplicateSchoolIdentityException("ID Pelanggan BRIVA '{$brivaCustomerId}' sudah digunakan oleh madrasah lain.");
            }
        }

        if ($brivaNumber !== null) {
            $dupNo = SchoolProfile::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('briva_number', $brivaNumber)
                ->where('counterparty_id', '!=', $counterpartyId)
                ->exists();
            if ($dupNo) {
                throw new DuplicateSchoolIdentityException("Nomor BRIVA '{$brivaNumber}' sudah digunakan oleh madrasah lain.");
            }
        }
    }

    /**
     * @return array{group_id: string, group_name: string}
     */
    private function resolveBrivaGroupDefaults(SchoolLevel $level, array $data, ?SchoolProfile $existing): array
    {
        $groupId = $this->nullableTrim($data['briva_group_id'] ?? null);
        $groupName = $this->nullableTrim($data['briva_group_name'] ?? null);

        if ($groupId !== null && $groupName !== null) {
            return ['group_id' => $groupId, 'group_name' => $groupName];
        }

        $levelChanged = $existing !== null && $existing->school_level !== $level;
        if (! $levelChanged && $existing !== null && $groupId === null && $groupName === null) {
            return [
                'group_id' => $existing->briva_group_id ?? $this->defaultGroupIdForLevel($level),
                'group_name' => $existing->briva_group_name ?? $this->defaultGroupNameForLevel($level),
            ];
        }

        return [
            'group_id' => $groupId ?? $this->defaultGroupIdForLevel($level),
            'group_name' => $groupName ?? $this->defaultGroupNameForLevel($level),
        ];
    }

    private function defaultGroupIdForLevel(SchoolLevel $level): string
    {
        return match ($level) {
            SchoolLevel::RA, SchoolLevel::MI, SchoolLevel::SD => '36684',
            SchoolLevel::MTS, SchoolLevel::SMP => '36685',
            default => '36686',
        };
    }

    private function defaultGroupNameForLevel(SchoolLevel $level): string
    {
        return match ($level) {
            SchoolLevel::RA, SchoolLevel::MI, SchoolLevel::SD => 'MI',
            SchoolLevel::MTS, SchoolLevel::SMP => 'MTs / SMP',
            default => 'MA / SMA / SMK',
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
