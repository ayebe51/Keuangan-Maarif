<?php

namespace App\Domain\Reconciliation\Models;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Reconciliation\Enums\ReconciliationEventType;
use App\Domain\Reconciliation\Exceptions\ImmutableReconciliationException;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only immutable event stream for Bank Reconciliation lifecycle audit trail.
 */
class ReconciliationEvent extends Model
{
    use BelongsToTenant, HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'reconciliation_events';

    protected $fillable = [
        'organization_id',
        'reconciliation_id',
        'event_type',
        'actor_id',
        'payload',
        'reason',
        'created_at',
    ];

    protected $casts = [
        'event_type' => ReconciliationEventType::class,
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (ReconciliationEvent $event) {
            throw new ImmutableReconciliationException(
                "ReconciliationEvent #{$event->id}",
                'reconciliation_events bersifat append-only dan tidak dapat diubah.'
            );
        });

        static::deleting(function (ReconciliationEvent $event) {
            throw new ImmutableReconciliationException(
                "ReconciliationEvent #{$event->id}",
                'reconciliation_events bersifat append-only dan tidak dapat dihapus.'
            );
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(Reconciliation::class, 'reconciliation_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
