<?php

namespace App\Domain\Receivable\Enums;

enum TuitionImportStatus: string
{
    case PREVIEW = 'preview';
    case COMMITTED = 'committed';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
