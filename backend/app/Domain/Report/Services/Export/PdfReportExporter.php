<?php

namespace App\Domain\Report\Services\Export;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Official PDF Exporter (Phase 11 P11.6 — RSK-P19 hardened).
 *
 * Renders reports.official Blade template (LP Ma'arif NU green-gold-white theme) via Dompdf
 * with remote resource fetching and embedded PHP execution strictly disabled.
 */
class PdfReportExporter
{
    /**
     * @param  array<string, mixed>  $formattedReport
     */
    public function export(array $formattedReport, ?User $actor = null): string
    {
        $fontDir = storage_path('fonts');
        if (! is_dir($fontDir)) {
            @mkdir($fontDir, 0755, true);
        }

        $maxCols = 0;
        foreach ($formattedReport['sections'] ?? [] as $section) {
            $maxCols = max($maxCols, count($section['columns'] ?? []));
        }
        $orientation = $maxCols >= 7 ? 'landscape' : 'portrait';

        $pdf = Pdf::loadView('reports.official', [
            'report' => $formattedReport,
            'actorName' => $actor?->name,
        ])
            ->setOption([
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'isHtml5ParserEnabled' => true,
                'font_dir' => $fontDir,
                'font_cache' => $fontDir,
            ])
            ->setPaper('a4', $orientation);

        $output = $pdf->output();
        unset($pdf);
        gc_collect_cycles();

        return $output;
    }
}
