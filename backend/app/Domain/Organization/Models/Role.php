<?php

namespace App\Domain\Organization\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Permission\Models\Role as SpatieRole;

class Role extends SpatieRole
{
    // List of canonical system roles (technical/legacy roles preserved for backward compatibility)
    public const SUPER_ADMIN = 'SUPER_ADMIN';

    public const ACCOUNTING_ADMIN = 'ACCOUNTING_ADMIN';

    public const ACCOUNTING_OPERATOR = 'ACCOUNTING_OPERATOR';

    public const RECONCILER = 'RECONCILER';

    public const APPROVER = 'APPROVER';

    public const REPORT_VIEWER = 'REPORT_VIEWER';

    public const AUDITOR = 'AUDITOR';

    // Canonical operational roles (3-user structure: Ketua, Sekretaris, Staff Keuangan)
    public const KETUA = 'KETUA';

    public const SEKRETARIS = 'SEKRETARIS';

    public const STAFF_KEUANGAN = 'STAFF_KEUANGAN';

    // Minimal field/office staff role for PWA QR attendance & personal payslips (Phase 19)
    public const STAFF_ABSENSI = 'STAFF_ABSENSI';

    /**
     * @var list<string>
     */
    public const OPERATIONAL_ROLES = [
        self::KETUA,
        self::SEKRETARIS,
        self::STAFF_KEUANGAN,
    ];

    protected $fillable = [
        'name',
        'guard_name',
        'organization_id',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function isGlobal(): bool
    {
        return $this->organization_id === null;
    }
}
