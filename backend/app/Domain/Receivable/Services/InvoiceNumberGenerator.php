<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Receivable\Models\Receivable;
use Carbon\Carbon;

class InvoiceNumberGenerator
{
    /**
     * Generates an atomic, collision-safe invoice number.
     * Format: INV/LPM/{organization_id}/{year}/{month}/{sequence}
     * Example: INV/LPM/1/2026/03/00001
     */
    public function generate(int $organizationId, ?string $issueDate = null): string
    {
        $date = $issueDate ? Carbon::parse($issueDate) : now();
        $year = $date->format('Y');
        $month = $date->format('m');

        $prefix = "INV/LPM/{$organizationId}/{$year}/{$month}/";

        $latestNumber = Receivable::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('receivable_number', 'LIKE', "{$prefix}%")
            ->lockForUpdate()
            ->orderByDesc('receivable_number')
            ->value('receivable_number');

        if ($latestNumber) {
            $parts = explode('/', $latestNumber);
            $lastSeq = (int) end($parts);
            $nextSeq = $lastSeq + 1;
        } else {
            $nextSeq = 1;
        }

        return $prefix.str_pad((string) $nextSeq, 5, '0', STR_PAD_LEFT);
    }
}
