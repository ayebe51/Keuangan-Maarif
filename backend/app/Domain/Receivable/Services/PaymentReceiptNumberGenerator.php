<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Receivable\Models\PaymentReceipt;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PaymentReceiptNumberGenerator
{
    /**
     * Generates a collision-safe sequential receipt number:
     * Format: REC/LPM/{orgId}/{year}/{month}/{seq:04d}
     */
    public function generate(int $organizationId, ?Carbon $date = null): string
    {
        $date = $date ?? now();
        $year = $date->format('Y');
        $month = $date->format('m');
        $prefix = "REC/LPM/{$organizationId}/{$year}/{$month}/";

        return DB::transaction(function () use ($organizationId, $prefix) {
            $latest = PaymentReceipt::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('receipt_number', 'LIKE', "{$prefix}%")
                ->orderByDesc('id')
                ->lockForUpdate()
                ->value('receipt_number');

            $seq = 1;
            if ($latest) {
                $lastSeq = (int) substr($latest, strrpos($latest, '/') + 1);
                $seq = $lastSeq + 1;
            }

            return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        });
    }
}
