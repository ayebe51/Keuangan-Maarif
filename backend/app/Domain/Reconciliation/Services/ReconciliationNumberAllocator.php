<?php

namespace App\Domain\Reconciliation\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ReconciliationNumberAllocator
{
    /**
     * Atomically allocates the next sequential document number for Reconciliation sessions.
     * Format: REC/LPM/{organizationId}/{YYYY}/{MM}/{00001}
     */
    public function allocate(int $organizationId, string $date): string
    {
        $carbon = Carbon::parse($date);
        $year = $carbon->format('Y');
        $month = $carbon->format('m');

        if (DB::getDriverName() === 'pgsql') {
            $lockKey = "recon_num_{$organizationId}_{$year}_{$month}";
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$lockKey]);
        }

        $patternPrefix = sprintf('REC/LPM/%d/%s/%s/', $organizationId, $year, $month);

        $lastRow = DB::table('reconciliations')
            ->where('organization_id', $organizationId)
            ->where('reconciliation_number', 'LIKE', "{$patternPrefix}%")
            ->orderByDesc('reconciliation_number')
            ->lockForUpdate()
            ->first(['reconciliation_number']);

        $nextSeq = 1;
        if ($lastRow && ! empty($lastRow->reconciliation_number)) {
            $lastSeqStr = substr((string) $lastRow->reconciliation_number, strlen($patternPrefix));
            if (is_numeric($lastSeqStr)) {
                $nextSeq = ((int) $lastSeqStr) + 1;
            }
        }

        return sprintf('%s%05d', $patternPrefix, $nextSeq);
    }
}
