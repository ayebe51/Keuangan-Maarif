<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\StaffBadgeStatus;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Models\StaffBadge;
use App\Domain\Payroll\Models\StaffProfile;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StaffBadgeService
{
    public const QR_PREFIX = 'MAARIF1';

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, StaffBadge>
     */
    public function listBadges(int $organizationId, array $filters = []): Collection
    {
        $this->ensureTenantAccess($organizationId);

        return StaffBadge::withoutGlobalScopes()
            ->with(['staffProfile:id,employee_code,full_name,position_title,unit_name,is_active', 'issuer:id,name', 'revoker:id,name'])
            ->where('organization_id', $organizationId)
            ->when(isset($filters['staff_profile_id']), fn ($q) => $q->where('staff_profile_id', (int) $filters['staff_profile_id']))
            ->when(isset($filters['status']) && $filters['status'] !== '', fn ($q) => $q->where('status', (string) $filters['status']))
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Issues a new active HMAC-signed QR badge for a staff member and revokes any active predecessor.
     */
    public function issueBadge(StaffProfile $staff, User $actor, ?Carbon $expiresAt = null): StaffBadge
    {
        $orgId = (int) $staff->organization_id;
        $this->ensureTenantAccess($orgId, $actor);

        if ($expiresAt !== null && $expiresAt->isPast()) {
            throw new InvalidPayrollWorkflowException('Tanggal kedaluwarsa kartu ID QR harus di masa mendatang.');
        }

        return DB::transaction(function () use ($staff, $orgId, $actor, $expiresAt): StaffBadge {
            $lockedStaff = StaffProfile::withoutGlobalScopes()
                ->where('id', $staff->id)
                ->where('organization_id', $orgId)
                ->lockForUpdate()
                ->first();

            if (! $lockedStaff) {
                throw new InvalidPayrollWorkflowException("Profil staff #{$staff->id} tidak ditemukan.");
            }

            if (! $lockedStaff->is_active) {
                throw new InvalidPayrollWorkflowException("Kartu ID QR tidak dapat diterbitkan untuk staff nonaktif '{$lockedStaff->full_name}'.");
            }

            $now = now();

            $activeBadges = StaffBadge::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('staff_profile_id', $lockedStaff->id)
                ->where('status', StaffBadgeStatus::ACTIVE->value)
                ->lockForUpdate()
                ->get();

            foreach ($activeBadges as $oldBadge) {
                $oldBadge->update([
                    'status' => StaffBadgeStatus::REVOKED,
                    'revoked_at' => $now,
                    'revoked_by' => $actor->id,
                    'revocation_reason' => 'Digantikan oleh penerbitan kartu ID QR versi terbaru.',
                ]);
            }

            $maxVersion = (int) StaffBadge::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('staff_profile_id', $lockedStaff->id)
                ->max('badge_version');
            $nextVersion = $maxVersion + 1;

            $badgeUid = $this->generateUniqueBadgeUid($orgId);
            $hmacDigest = $this->computeHmacDigest($orgId, (int) $lockedStaff->id, $badgeUid, $nextVersion);

            $badge = StaffBadge::create([
                'organization_id' => $orgId,
                'staff_profile_id' => $lockedStaff->id,
                'badge_uid' => $badgeUid,
                'badge_version' => $nextVersion,
                'hmac_digest' => $hmacDigest,
                'status' => StaffBadgeStatus::ACTIVE,
                'issued_at' => $now,
                'expires_at' => $expiresAt,
                'issued_by' => $actor->id,
            ]);

            AuditService::log(
                action: 'payroll.badge.issued',
                modelType: StaffBadge::class,
                modelId: $badge->id,
                newValues: [
                    'staff_profile_id' => $lockedStaff->id,
                    'badge_uid' => $badgeUid,
                    'badge_version' => $nextVersion,
                    'expires_at' => $expiresAt?->toIso8601String(),
                ],
                notes: "Penerbitan kartu ID QR {$badgeUid} v{$nextVersion} untuk {$lockedStaff->full_name}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $badge->fresh(['staffProfile', 'issuer']);
        });
    }

    public function revokeBadge(StaffBadge $badge, User $actor, string $reason, bool $isLost = false): StaffBadge
    {
        $orgId = (int) $badge->organization_id;
        $this->ensureTenantAccess($orgId, $actor);

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidPayrollWorkflowException('Alasan pencabutan kartu ID QR wajib diisi.');
        }

        return DB::transaction(function () use ($badge, $orgId, $actor, $cleanReason, $isLost): StaffBadge {
            $locked = StaffBadge::withoutGlobalScopes()
                ->where('id', $badge->id)
                ->where('organization_id', $orgId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== StaffBadgeStatus::ACTIVE) {
                throw new InvalidPayrollWorkflowException("Kartu ID {$locked->badge_uid} sudah berstatus '{$locked->status->value}'.");
            }

            $newStatus = $isLost ? StaffBadgeStatus::LOST : StaffBadgeStatus::REVOKED;

            $locked->update([
                'status' => $newStatus,
                'revoked_at' => now(),
                'revoked_by' => $actor->id,
                'revocation_reason' => $cleanReason,
            ]);

            AuditService::log(
                action: 'payroll.badge.revoked',
                modelType: StaffBadge::class,
                modelId: $locked->id,
                oldValues: ['status' => StaffBadgeStatus::ACTIVE->value],
                newValues: ['status' => $newStatus->value, 'revocation_reason' => $cleanReason],
                notes: "Pencabutan kartu ID {$locked->badge_uid} ({$newStatus->value})",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $locked->fresh(['staffProfile', 'revoker']);
        });
    }

    public function buildQrPayload(StaffBadge $badge): string
    {
        $this->ensureTenantAccess((int) $badge->organization_id);

        return self::QR_PREFIX.'|'.$badge->badge_uid.'|'.$badge->hmac_digest;
    }

    /**
     * Validates an incoming scanned QR payload non-destructively and returns structured rejection reasons.
     *
     * @return array{valid: bool, badge: ?StaffBadge, reason: ?string}
     */
    public function inspectQrPayload(int $organizationId, string $qrPayload): array
    {
        $this->ensureTenantAccess($organizationId);

        $parts = explode('|', trim($qrPayload));
        if (count($parts) !== 3 || $parts[0] !== self::QR_PREFIX) {
            return ['valid' => false, 'badge' => null, 'reason' => 'INVALID_QR_FORMAT'];
        }

        [$prefix, $badgeUid, $scannedHmac] = $parts;
        if ($badgeUid === '' || ! preg_match('/^[a-f0-9]{64}$/i', $scannedHmac)) {
            return ['valid' => false, 'badge' => null, 'reason' => 'INVALID_QR_FORMAT'];
        }

        $badge = StaffBadge::withoutGlobalScopes()
            ->with('staffProfile')
            ->where('organization_id', $organizationId)
            ->where('badge_uid', $badgeUid)
            ->first();

        if (! $badge) {
            return ['valid' => false, 'badge' => null, 'reason' => 'BADGE_NOT_FOUND'];
        }

        $expectedHmac = $this->computeHmacDigest(
            (int) $badge->organization_id,
            (int) $badge->staff_profile_id,
            (string) $badge->badge_uid,
            (int) $badge->badge_version
        );

        if (! hash_equals($expectedHmac, strtolower($scannedHmac)) || ! hash_equals($expectedHmac, (string) $badge->hmac_digest)) {
            return ['valid' => false, 'badge' => $badge, 'reason' => 'BADGE_HMAC_INVALID'];
        }

        if ($badge->status !== StaffBadgeStatus::ACTIVE) {
            return ['valid' => false, 'badge' => $badge, 'reason' => 'REVOKED_BADGE'];
        }

        if ($badge->expires_at !== null && $badge->expires_at->isPast()) {
            return ['valid' => false, 'badge' => $badge, 'reason' => 'BADGE_EXPIRED'];
        }

        if (! $badge->staffProfile || ! $badge->staffProfile->is_active) {
            return ['valid' => false, 'badge' => $badge, 'reason' => 'STAFF_INACTIVE'];
        }

        return ['valid' => true, 'badge' => $badge, 'reason' => null];
    }

    public function verifyQrPayloadOrFail(int $organizationId, string $qrPayload): StaffBadge
    {
        $inspection = $this->inspectQrPayload($organizationId, $qrPayload);

        if (! $inspection['valid'] || ! $inspection['badge']) {
            throw new InvalidPayrollWorkflowException(
                "Kartu QR absensi tidak sah ({$inspection['reason']})."
            );
        }

        return $inspection['badge'];
    }

    public function renderBadgeQrPngDataUri(StaffBadge $badge): string
    {
        $payload = $this->buildQrPayload($badge);

        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'eccLevel' => EccLevel::M,
            'scale' => 8,
            'outputBase64' => true,
            'addQuietzone' => true,
            'quietzoneSize' => 2,
        ]);

        return (string) (new QRCode($options))->render($payload);
    }

    public function renderBadgeCardPdf(StaffBadge $badge): Response
    {
        $orgId = (int) $badge->organization_id;
        $this->ensureTenantAccess($orgId);

        if ($badge->status !== StaffBadgeStatus::ACTIVE) {
            throw new InvalidPayrollWorkflowException("Kartu ID {$badge->badge_uid} sudah tidak aktif sehingga PDF tidak dapat dicetak.");
        }

        $badge->loadMissing(['staffProfile']);
        $org = Organization::query()->where('id', $orgId)->first();
        $qrDataUri = $this->renderBadgeQrPngDataUri($badge);

        $pdf = Pdf::loadView('payroll.staff_badge', [
            'organization' => $org,
            'badge' => $badge,
            'qrDataUri' => $qrDataUri,
            'generatedAt' => now()->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
        ])->setPaper('a4', 'portrait');

        return $pdf->download("kartu-id-absensi-{$badge->badge_uid}.pdf");
    }

    private function computeHmacDigest(int $organizationId, int $staffProfileId, string $badgeUid, int $badgeVersion): string
    {
        return hash_hmac(
            'sha256',
            "{$organizationId}|{$staffProfileId}|{$badgeUid}|{$badgeVersion}",
            (string) config('app.key')
        );
    }

    private function generateUniqueBadgeUid(int $organizationId): string
    {
        do {
            $candidate = 'BDG-'.strtoupper(Str::random(12));
            $exists = StaffBadge::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('badge_uid', $candidate)
                ->exists();
        } while ($exists);

        return $candidate;
    }

    private function ensureTenantAccess(int $organizationId, ?User $actor = null): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses kartu ID QR lintas organisasi ditolak.');
        }

        if ($actor !== null && ! $actor->isSuperAdmin() && $actor->organization_id !== null && (int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException('Actor tidak terdaftar pada organisasi terkait.');
        }
    }
}
