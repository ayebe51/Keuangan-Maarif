<?php

namespace App\Domain\Audit\Models;

use App\Domain\Audit\Exceptions\ImmutableAuditLogException;
use App\Domain\Organization\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    public $timestamps = false;

    protected $table = 'audit_logs';

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new ImmutableAuditLogException('update');
        });

        static::deleting(function (): void {
            throw new ImmutableAuditLogException('delete');
        });
    }

    protected $fillable = [
        'organization_id',
        'user_id',
        'action',
        'model_type',
        'model_id',
        'old_values',
        'new_values',
        'ip_address',
        'user_agent',
        'session_id',
        'notes',
        'occurred_at',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
        'occurred_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
