<?php

namespace App\Domain\Report\Contracts;

use App\Domain\Report\Enums\ReportType;

interface TabularReportFormatterInterface
{
    public function supports(ReportType $reportType): bool;

    /**
     * Converts a structured report payload into normalized tabular sections for PDF & Excel export.
     *
     * @param  array<string, mixed>  $reportPayload
     * @return array{
     *     title: string,
     *     subtitle: string,
     *     organization: array<string, mixed>,
     *     meta: array<string, string>,
     *     summary_cards: array<int, array{label: string, value: string}>,
     *     sections: array<int, array{
     *         heading: string,
     *         columns: array<int, array{key: string, label: string, type: 'text'|'money'|'integer'|'date'}>,
     *         rows: array<int, array<string, mixed>>,
     *         totals?: array<string, mixed>
     *     }>
     * }
     */
    public function format(ReportType $reportType, array $reportPayload): array;
}
