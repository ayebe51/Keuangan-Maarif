<?php

namespace App\Domain\Fund\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class FundNumberAllocator
{
    /**
     * Atomically allocates the next sequential document number for Fund domain entities.
     * Format: {PREFIX}/LPM/{organizationId}/{YYYY}/{MM}/{00001}
     *
     * Uses PostgreSQL transaction-scoped advisory lock (pg_advisory_xact_lock)
     * plus row-level lock to guarantee zero duplicate numbers under high concurrency.
     */
    public function allocate(
        int $organizationId,
        string $prefix,
        string $date,
        string $table,
        string $column
    ): string {
        $carbon = Carbon::parse($date);
        $year = $carbon->format('Y');
        $month = $carbon->format('m');
        $normalizedPrefix = strtoupper(trim($prefix));

        if (DB::getDriverName() === 'pgsql') {
            $lockKey = "fund_num_{$organizationId}_{$normalizedPrefix}_{$year}_{$month}";
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$lockKey]);
        }

        $patternPrefix = sprintf('%s/LPM/%d/%s/%s/', $normalizedPrefix, $organizationId, $year, $month);

        $lastRow = DB::table($table)
            ->where('organization_id', $organizationId)
            ->where($column, 'LIKE', "{$patternPrefix}%")
            ->orderByDesc($column)
            ->lockForUpdate()
            ->first([$column]);

        $nextSeq = 1;
        if ($lastRow && ! empty($lastRow->{$column})) {
            $lastSeqStr = substr((string) $lastRow->{$column}, strlen($patternPrefix));
            if (is_numeric($lastSeqStr)) {
                $nextSeq = ((int) $lastSeqStr) + 1;
            }
        }

        return sprintf('%s%05d', $patternPrefix, $nextSeq);
    }
}
