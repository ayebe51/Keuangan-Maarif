<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\PayrollRunItem;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

class PayrollSlipPdfService
{
    public function renderSingleSlipPdf(PayrollRunItem $item): Response
    {
        $orgId = (int) $item->organization_id;
        $this->ensureTenantAccess($orgId);

        $item->loadMissing([
            'payrollRun.attendancePeriod',
            'payrollRun.journalEntry:id,entry_number',
            'payrollRun.creator:id,name',
            'payrollRun.approver:id,name',
            'staffProfile',
            'lines',
        ]);

        $org = Organization::query()->where('id', $orgId)->first();

        $pdf = Pdf::loadView('payroll.slip', [
            'organization' => $org,
            'run' => $item->payrollRun,
            'items' => collect([$item]),
            'generatedAt' => now()->format('d/m/Y H:i'),
        ])->setPaper('a4', 'portrait');

        return $pdf->download("slip-honor-{$item->slip_number}.pdf");
    }

    public function renderBatchSlipsPdf(PayrollRun $run): Response
    {
        $orgId = (int) $run->organization_id;
        $this->ensureTenantAccess($orgId);

        $run->loadMissing([
            'attendancePeriod',
            'journalEntry:id,entry_number',
            'creator:id,name',
            'approver:id,name',
            'items.staffProfile',
            'items.lines',
        ]);

        $org = Organization::query()->where('id', $orgId)->first();

        $pdf = Pdf::loadView('payroll.slip', [
            'organization' => $org,
            'run' => $run,
            'items' => $run->items,
            'generatedAt' => now()->format('d/m/Y H:i'),
        ])->setPaper('a4', 'portrait');

        return $pdf->download("slip-honor-batch-{$run->run_number}.pdf");
    }

    public static function formatDecimalId(?string $value): string
    {
        $normalized = bcadd((string) ($value ?? '0.00'), '0.00', 2);
        $isNegative = str_starts_with($normalized, '-');
        $unsigned = ltrim($normalized, '-');
        [$intPart, $decPart] = array_pad(explode('.', $unsigned, 2), 2, '00');
        $groupedInt = strrev(implode('.', str_split(strrev($intPart), 3)));

        return ($isNegative ? '-' : '').$groupedInt.','.$decPart;
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Unduh slip honor lintas organisasi ditolak.');
        }
    }
}
