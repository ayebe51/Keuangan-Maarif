<?php

namespace App\Domain\Reconciliation\Enums;

enum ReconciliationStatus: string
{
    case DRAFT = 'draft';
    case IN_PROGRESS = 'in_progress';
    case PENDING_APPROVAL = 'pending_approval';
    case COMPLETED = 'completed';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';

    public function isMutable(): bool
    {
        return in_array($this, [
            self::DRAFT,
            self::IN_PROGRESS,
            self::REJECTED,
        ], true);
    }

    public function isCompleted(): bool
    {
        return $this === self::COMPLETED;
    }
}
