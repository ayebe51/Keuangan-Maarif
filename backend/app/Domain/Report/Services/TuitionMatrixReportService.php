<?php

namespace App\Domain\Report\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableLedgerEntryType;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Models\AcademicYear;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Models\SchoolStudentEnrollment;
use App\Domain\Receivable\Services\TariffService;
use App\Domain\Report\Enums\ExportFormat;
use App\Domain\Report\Exceptions\UnsupportedExportFormatException;
use App\Domain\Report\Services\Export\ExcelReportExporter;
use App\Domain\Report\Services\Export\PdfReportExporter;
use App\Models\User;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Student Tuition Matrix Reporting & Official Export Service (Phase 17 P17.5).
 *
 * Reconstructs billed, paid, waived, and outstanding balances directly from
 * canonical receivables and append-only receivable_ledger_entries with pure BCMath math,
 * eliminating all Excel formula bugs (A1/A4/A6: row shifts, #REF!, mixed text/numbers).
 */
class TuitionMatrixReportService
{
    private const MONTH_LABELS_ID = [
        '01' => 'Jan',
        '02' => 'Feb',
        '03' => 'Mar',
        '04' => 'Apr',
        '05' => 'Mei',
        '06' => 'Jun',
        '07' => 'Jul',
        '08' => 'Agu',
        '09' => 'Sep',
        '10' => 'Okt',
        '11' => 'Nov',
        '12' => 'Des',
    ];

    public function __construct(
        protected GlReportQueryHelper $queryHelper,
        protected TariffService $tariffService,
        protected ExcelReportExporter $excelExporter,
        protected PdfReportExporter $pdfExporter
    ) {}

    /**
     * Generates the structured tuition collection & arrears matrix grouped by school,
     * school_level, district_name (kecamatan), and affiliation_status (Murni vs Afiliasi).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function generate(int $organizationId, array $filters = [], ?User $actor = null): array
    {
        $this->queryHelper->assertTenantAndActor($organizationId, $actor);

        $academicYear = $this->resolveAcademicYear($organizationId, $filters['academic_year_id'] ?? null);
        $semester = $this->normalizeSemester($filters['semester'] ?? '1');
        $periods = $this->buildPeriodsForAcademicYear($academicYear, $semester, $filters['billing_periods'] ?? null);
        $periodCodes = array_column($periods, 'code');

        $asOfDate = ! empty($filters['as_of_date'])
            ? Carbon::parse((string) $filters['as_of_date'])->format('Y-m-d')
            : now('Asia/Jakarta')->format('Y-m-d');

        $profilesQuery = SchoolProfile::withoutGlobalScopes()
            ->with(['counterparty:id,code,name,is_active'])
            ->where('organization_id', $organizationId)
            ->where('is_active', true);

        if (! empty($filters['school_level']) && strtoupper((string) $filters['school_level']) !== 'ALL') {
            $level = SchoolLevel::fromString((string) $filters['school_level']);
            $profilesQuery->where('school_level', $level->value);
        }

        if (! empty($filters['affiliation_status']) && strtoupper((string) $filters['affiliation_status']) !== 'ALL') {
            $aff = AffiliationStatus::fromString((string) $filters['affiliation_status']);
            $profilesQuery->where('affiliation_status', $aff->value);
        }

        if (! empty($filters['district_name'])) {
            $profilesQuery->where('district_name', 'LIKE', '%'.trim((string) $filters['district_name']).'%');
        }

        if (! empty($filters['counterparty_id'])) {
            $profilesQuery->where('counterparty_id', (int) $filters['counterparty_id']);
        }

        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $profilesQuery->where(function ($q) use ($search) {
                $q->where('briva_number', 'LIKE', $search)
                    ->orWhere('district_name', 'LIKE', $search)
                    ->orWhereHas('counterparty', fn ($cp) => $cp->where('name', 'LIKE', $search)->orWhere('code', 'LIKE', $search));
            });
        }

        $profiles = $profilesQuery
            ->orderBy('school_level')
            ->orderBy('district_name')
            ->orderBy('id')
            ->get();

        $counterpartyIds = $profiles->pluck('counterparty_id')->map(fn ($id) => (int) $id)->values()->all();

        // Map latest enrollment student counts for the resolved academic year & semester
        $enrollmentSemester = $semester === 2 ? 2 : 1;
        $enrollmentsByCp = [];
        if ($academicYear && ! empty($counterpartyIds)) {
            $enrollmentRows = SchoolStudentEnrollment::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('academic_year_id', $academicYear->id)
                ->where('semester', $enrollmentSemester)
                ->whereIn('counterparty_id', $counterpartyIds)
                ->get();

            foreach ($enrollmentRows as $enr) {
                $enrollmentsByCp[(int) $enr->counterparty_id] = $enr;
            }
        }

        // Load canonical IURAN_SISWA invoices in target billing periods + as_of_date cutoff
        $receivables = collect();
        if (! empty($counterpartyIds) && ! empty($periodCodes)) {
            $receivables = Receivable::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereIn('counterparty_id', $counterpartyIds)
                ->whereIn('billing_period', $periodCodes)
                ->where('status', '!=', InvoiceStatus::CANCELLED->value)
                ->where('issue_date', '<=', $asOfDate)
                ->whereHas('items.billingType', fn ($q) => $q->where('code', 'IURAN_SISWA'))
                ->orderBy('billing_period')
                ->orderBy('id')
                ->get();
        }

        $receivableIds = $receivables->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $ledgerAgg = $this->aggregateLedgerByReceivable($organizationId, $receivableIds, $asOfDate);

        // Index receivables per (counterparty_id, billing_period)
        $cellAgg = [];
        $ledgerOutstandingGrandCheck = '0.00';

        foreach ($receivables as $rcv) {
            $agg = $ledgerAgg[$rcv->id] ?? null;
            if (! $agg || ! $agg['has_issued_entry']) {
                continue;
            }

            $billed = $agg['billed'];
            $paid = bccomp($agg['paid'], '0.00', 2) < 0 ? '0.00' : $agg['paid'];
            $waived = $agg['waived'];
            $outstanding = bcsub($agg['total_debits'], $agg['total_credits'], 2);
            if (bccomp($outstanding, '0.00', 2) < 0) {
                $outstanding = '0.00';
            }

            $ledgerOutstandingGrandCheck = bcadd($ledgerOutstandingGrandCheck, $outstanding, 2);

            $cpId = (int) $rcv->counterparty_id;
            $period = (string) $rcv->billing_period;

            if (! isset($cellAgg[$cpId][$period])) {
                $cellAgg[$cpId][$period] = [
                    'billed' => '0.00',
                    'paid' => '0.00',
                    'waived' => '0.00',
                    'outstanding' => '0.00',
                    'receivable_ids' => [],
                    'is_overdue' => false,
                ];
            }

            $cellAgg[$cpId][$period]['billed'] = bcadd($cellAgg[$cpId][$period]['billed'], $billed, 2);
            $cellAgg[$cpId][$period]['paid'] = bcadd($cellAgg[$cpId][$period]['paid'], $paid, 2);
            $cellAgg[$cpId][$period]['waived'] = bcadd($cellAgg[$cpId][$period]['waived'], $waived, 2);
            $cellAgg[$cpId][$period]['outstanding'] = bcadd($cellAgg[$cpId][$period]['outstanding'], $outstanding, 2);
            $cellAgg[$cpId][$period]['receivable_ids'][] = (int) $rcv->id;

            if (bccomp($outstanding, '0.00', 2) > 0 && $rcv->due_date && $rcv->due_date->format('Y-m-d') < $asOfDate) {
                $cellAgg[$cpId][$period]['is_overdue'] = true;
            }
        }

        // Accumulate grand & grouped totals
        $periodTotals = [];
        foreach ($periodCodes as $code) {
            $periodTotals[$code] = [
                'billed' => '0.00',
                'paid' => '0.00',
                'waived' => '0.00',
                'outstanding' => '0.00',
            ];
        }

        $grand = [
            'school_count' => 0,
            'total_students' => 0,
            'total_billed' => '0.00',
            'total_paid' => '0.00',
            'total_waived' => '0.00',
            'total_outstanding' => '0.00',
            'collection_rate_pct' => '0.00',
        ];

        $byLevel = [];
        $byDistrict = [];
        $byAffiliation = [];
        $rows = [];

        foreach ($profiles as $profile) {
            $cpId = (int) $profile->counterparty_id;
            $levelVal = $profile->school_level instanceof SchoolLevel ? $profile->school_level->value : (string) $profile->school_level;
            $affVal = $profile->affiliation_status instanceof AffiliationStatus ? $profile->affiliation_status->value : (string) $profile->affiliation_status;
            $district = trim((string) ($profile->district_name ?: 'Tanpa Kecamatan'));
            $enrollment = $enrollmentsByCp[$cpId] ?? null;
            $studentCount = $enrollment ? (int) $enrollment->total_students : 0;

            $tariffRate = $this->resolveIndicativeTariff($organizationId, $profile, $asOfDate);
            $expectedMonthly = $studentCount > 0 && $tariffRate !== null
                ? bcmul((string) $studentCount, $tariffRate, 2)
                : '0.00';

            $months = [];
            $rowBilled = '0.00';
            $rowPaid = '0.00';
            $rowWaived = '0.00';
            $rowOutstanding = '0.00';

            foreach ($periodCodes as $code) {
                $cell = $cellAgg[$cpId][$code] ?? null;
                $cBilled = $cell['billed'] ?? '0.00';
                $cPaid = $cell['paid'] ?? '0.00';
                $cWaived = $cell['waived'] ?? '0.00';
                $cOut = $cell['outstanding'] ?? '0.00';

                $cellStatus = 'NO_BILL';
                if ($cell !== null) {
                    if (bccomp($cOut, '0.00', 2) === 0) {
                        $cellStatus = 'PAID';
                    } elseif (bccomp($cPaid, '0.00', 2) > 0) {
                        $cellStatus = 'PARTIALLY_PAID';
                    } elseif ($cell['is_overdue']) {
                        $cellStatus = 'OVERDUE';
                    } else {
                        $cellStatus = 'UNPAID';
                    }
                }

                $months[$code] = [
                    'billed' => $cBilled,
                    'paid' => $cPaid,
                    'waived' => $cWaived,
                    'outstanding' => $cOut,
                    'status' => $cellStatus,
                    'receivable_ids' => $cell['receivable_ids'] ?? [],
                ];

                $rowBilled = bcadd($rowBilled, $cBilled, 2);
                $rowPaid = bcadd($rowPaid, $cPaid, 2);
                $rowWaived = bcadd($rowWaived, $cWaived, 2);
                $rowOutstanding = bcadd($rowOutstanding, $cOut, 2);

                $periodTotals[$code]['billed'] = bcadd($periodTotals[$code]['billed'], $cBilled, 2);
                $periodTotals[$code]['paid'] = bcadd($periodTotals[$code]['paid'], $cPaid, 2);
                $periodTotals[$code]['waived'] = bcadd($periodTotals[$code]['waived'], $cWaived, 2);
                $periodTotals[$code]['outstanding'] = bcadd($periodTotals[$code]['outstanding'], $cOut, 2);
            }

            $rows[] = [
                'counterparty_id' => $cpId,
                'school_profile_id' => (int) $profile->id,
                'school_code' => $profile->counterparty?->code,
                'school_name' => $profile->counterparty?->name ?? "Madrasah #{$cpId}",
                'school_level' => $levelVal,
                'affiliation_status' => $affVal,
                'district_name' => $district,
                'briva_number' => $profile->briva_number,
                'briva_customer_id' => $profile->briva_customer_id,
                'student_count' => $studentCount,
                'tariff_rate' => $tariffRate ?? '0.00',
                'expected_monthly_bill' => $expectedMonthly,
                'months' => $months,
                'total_billed' => $rowBilled,
                'total_paid' => $rowPaid,
                'total_waived' => $rowWaived,
                'total_outstanding' => $rowOutstanding,
                'collection_rate_pct' => $this->computeCollectionRate($rowPaid, $rowBilled),
            ];

            $grand['school_count']++;
            $grand['total_students'] += $studentCount;
            $grand['total_billed'] = bcadd($grand['total_billed'], $rowBilled, 2);
            $grand['total_paid'] = bcadd($grand['total_paid'], $rowPaid, 2);
            $grand['total_waived'] = bcadd($grand['total_waived'], $rowWaived, 2);
            $grand['total_outstanding'] = bcadd($grand['total_outstanding'], $rowOutstanding, 2);

            $this->accumulateGroup($byLevel, $levelVal, ['school_level' => $levelVal], $studentCount, $rowBilled, $rowPaid, $rowWaived, $rowOutstanding);
            $this->accumulateGroup($byDistrict, $district, ['district_name' => $district], $studentCount, $rowBilled, $rowPaid, $rowWaived, $rowOutstanding);
            $this->accumulateGroup($byAffiliation, $affVal, ['affiliation_status' => $affVal], $studentCount, $rowBilled, $rowPaid, $rowWaived, $rowOutstanding);
        }

        $grand['collection_rate_pct'] = $this->computeCollectionRate($grand['total_paid'], $grand['total_billed']);
        $grand['by_period'] = $periodTotals;

        $summaryByLevel = $this->finalizeGroupRates($byLevel);
        $summaryByDistrict = $this->finalizeGroupRates($byDistrict);
        $summaryByAffiliation = $this->finalizeGroupRates($byAffiliation);

        $tieOutVariance = bcsub($grand['total_outstanding'], $ledgerOutstandingGrandCheck, 2);

        return [
            'report_type' => 'tuition_matrix',
            'organization_id' => $organizationId,
            'as_of_date' => $asOfDate,
            'academic_year' => $academicYear ? [
                'id' => $academicYear->id,
                'code' => $academicYear->code,
                'name' => $academicYear->name,
            ] : null,
            'semester' => $semester,
            'filters' => array_filter([
                'academic_year_id' => $academicYear?->id,
                'semester' => $semester,
                'school_level' => $filters['school_level'] ?? null,
                'affiliation_status' => $filters['affiliation_status'] ?? null,
                'district_name' => $filters['district_name'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''),
            'periods' => $periods,
            'rows' => $rows,
            'totals' => $grand,
            'summary_by_level' => array_values($summaryByLevel),
            'summary_by_district' => array_values($summaryByDistrict),
            'summary_by_affiliation' => array_values($summaryByAffiliation),
            'reconciliation_tie_out' => [
                'matrix_outstanding_total' => $grand['total_outstanding'],
                'subledger_entries_outstanding_total' => $ledgerOutstandingGrandCheck,
                'discrepancy' => $tieOutVariance,
                'is_balanced' => bccomp($tieOutVariance, '0.00', 2) === 0,
            ],
        ];
    }

    /**
     * Exports the student tuition matrix report cleanly to official XLSX or PDF
     * reusing PdfReportExporter and ExcelReportExporter (zero duplicate exporters).
     *
     * @param  array<string, mixed>  $filters
     * @return array{filename: string, mime_type: string, content: string, format: string, report_type: string}
     */
    public function export(int $organizationId, array $filters, string $rawFormat, User $actor): array
    {
        $format = ExportFormat::fromExportInput($rawFormat);
        if ($format === null || $format === ExportFormat::JSON) {
            throw new UnsupportedExportFormatException($rawFormat);
        }

        $matrix = $this->generate($organizationId, $filters, $actor);
        $groupBy = strtolower(trim((string) ($filters['group_by'] ?? 'district')));
        $formatted = $this->formatForOfficialExport($organizationId, $matrix, $groupBy);

        $binary = match ($format) {
            ExportFormat::XLSX => $this->excelExporter->export($formatted),
            ExportFormat::PDF => $this->pdfExporter->export($formatted, $actor),
        };

        $timestamp = now('Asia/Jakarta')->format('Ymd-His');
        $extension = $format->value;
        $filename = "maarif-iuran-siswa-{$groupBy}-{$timestamp}.{$extension}";
        $mimeType = $format === ExportFormat::XLSX
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'application/pdf';

        AuditService::log(
            action: 'REPORT_EXPORTED',
            modelType: 'tuition_matrix_report',
            modelId: null,
            oldValues: null,
            newValues: [
                'report_type' => 'tuition_matrix',
                'format' => $extension,
                'group_by' => $groupBy,
                'academic_year_id' => $matrix['academic_year']['id'] ?? null,
                'semester' => $matrix['semester'],
                'school_count' => $matrix['totals']['school_count'],
                'total_outstanding' => $matrix['totals']['total_outstanding'],
                'filename' => $filename,
            ],
            notes: "Ekspor laporan matriks Iuran Siswa ({$groupBy}) format ".strtoupper($extension),
            userId: $actor->id,
            organizationId: $organizationId
        );

        return [
            'filename' => $filename,
            'mime_type' => $mimeType,
            'content' => $binary,
            'format' => $extension,
            'report_type' => 'tuition_matrix',
        ];
    }

    /**
     * @param  array<string, mixed>  $matrix
     * @return array<string, mixed>
     */
    public function formatForOfficialExport(int $organizationId, array $matrix, string $groupBy = 'district'): array
    {
        $org = Organization::find($organizationId);
        $periods = $matrix['periods'];
        $totals = $matrix['totals'];
        $ayLabel = $matrix['academic_year']['name'] ?? 'Semua Periode';
        $semLabel = $matrix['semester'] === 'all' ? 'Tahunan (12 Bulan)' : "Semester {$matrix['semester']}";

        $sections = [];

        // Section 1: Ringkasan Jenjang & Murni vs Afiliasi
        $affRows = array_map(fn (array $g) => [
            'kategori' => 'Afiliasi: '.strtoupper((string) $g['affiliation_status']),
            'jumlah_madrasah' => $g['school_count'],
            'total_siswa' => $g['total_students'],
            'total_tagihan' => $g['total_billed'],
            'total_terbayar' => $g['total_paid'],
            'total_keringanan' => $g['total_waived'],
            'total_tunggakan' => $g['total_outstanding'],
            'kolektibilitas' => $g['collection_rate_pct'].'%',
        ], $matrix['summary_by_affiliation']);

        foreach ($matrix['summary_by_level'] as $lvl) {
            $affRows[] = [
                'kategori' => 'Jenjang: '.$lvl['school_level'],
                'jumlah_madrasah' => $lvl['school_count'],
                'total_siswa' => $lvl['total_students'],
                'total_tagihan' => $lvl['total_billed'],
                'total_terbayar' => $lvl['total_paid'],
                'total_keringanan' => $lvl['total_waived'],
                'total_tunggakan' => $lvl['total_outstanding'],
                'kolektibilitas' => $lvl['collection_rate_pct'].'%',
            ];
        }

        $sections[] = [
            'heading' => 'Ringkasan Eksekutif (Murni vs Afiliasi & Per Jenjang)',
            'columns' => [
                ['key' => 'kategori', 'label' => 'Kategori', 'type' => 'text'],
                ['key' => 'jumlah_madrasah', 'label' => 'Madrasah', 'type' => 'integer'],
                ['key' => 'total_siswa', 'label' => 'Siswa', 'type' => 'integer'],
                ['key' => 'total_tagihan', 'label' => 'Total Tagihan', 'type' => 'money'],
                ['key' => 'total_terbayar', 'label' => 'Total Terbayar', 'type' => 'money'],
                ['key' => 'total_keringanan', 'label' => 'Keringanan', 'type' => 'money'],
                ['key' => 'total_tunggakan', 'label' => 'Tunggakan', 'type' => 'money'],
                ['key' => 'kolektibilitas', 'label' => 'Kolektibilitas', 'type' => 'text'],
            ],
            'rows' => $affRows,
            'totals' => [
                'kategori' => 'GRAND TOTAL',
                'jumlah_madrasah' => $totals['school_count'],
                'total_siswa' => $totals['total_students'],
                'total_tagihan' => $totals['total_billed'],
                'total_terbayar' => $totals['total_paid'],
                'total_keringanan' => $totals['total_waived'],
                'total_tunggakan' => $totals['total_outstanding'],
                'kolektibilitas' => $totals['collection_rate_pct'].'%',
            ],
        ];

        // Detail Sections: Group per district / level / single table
        $detailColumns = [
            ['key' => 'school_name', 'label' => 'Nama Madrasah', 'type' => 'text'],
            ['key' => 'school_level', 'label' => 'Jenjang', 'type' => 'text'],
            ['key' => 'affiliation_status', 'label' => 'Status', 'type' => 'text'],
            ['key' => 'student_count', 'label' => 'Siswa', 'type' => 'integer'],
        ];
        foreach ($periods as $p) {
            $detailColumns[] = ['key' => 'm_'.$p['code'], 'label' => $p['label'].' (Sisa)', 'type' => 'money'];
        }
        $detailColumns[] = ['key' => 'total_billed', 'label' => 'Tagihan', 'type' => 'money'];
        $detailColumns[] = ['key' => 'total_paid', 'label' => 'Terbayar', 'type' => 'money'];
        $detailColumns[] = ['key' => 'total_outstanding', 'label' => 'Tunggakan', 'type' => 'money'];

        $groupedRows = [];
        foreach ($matrix['rows'] as $r) {
            $key = match ($groupBy) {
                'level' => 'Jenjang '.$r['school_level'],
                'none' => 'Daftar Madrasah & Matriks Iuran Siswa',
                default => 'Kecamatan: '.$r['district_name'],
            };
            $flatRow = [
                'school_name' => $r['school_name'],
                'school_level' => $r['school_level'],
                'affiliation_status' => strtoupper($r['affiliation_status']),
                'student_count' => $r['student_count'],
                'total_billed' => $r['total_billed'],
                'total_paid' => $r['total_paid'],
                'total_outstanding' => $r['total_outstanding'],
            ];
            foreach ($periods as $p) {
                $flatRow['m_'.$p['code']] = $r['months'][$p['code']]['outstanding'] ?? '0.00';
            }
            $groupedRows[$key][] = $flatRow;
        }

        if (empty($groupedRows)) {
            $sections[] = [
                'heading' => 'Matriks Tunggakan Per Madrasah',
                'columns' => $detailColumns,
                'rows' => [],
            ];
        } else {
            foreach ($groupedRows as $heading => $grpRows) {
                $secTotals = [
                    'school_name' => 'Subtotal '.$heading,
                    'school_level' => '-',
                    'affiliation_status' => count($grpRows).' lembaga',
                    'student_count' => array_sum(array_column($grpRows, 'student_count')),
                    'total_billed' => '0.00',
                    'total_paid' => '0.00',
                    'total_outstanding' => '0.00',
                ];
                foreach ($periods as $p) {
                    $secTotals['m_'.$p['code']] = '0.00';
                }
                foreach ($grpRows as $gr) {
                    $secTotals['total_billed'] = bcadd($secTotals['total_billed'], $gr['total_billed'], 2);
                    $secTotals['total_paid'] = bcadd($secTotals['total_paid'], $gr['total_paid'], 2);
                    $secTotals['total_outstanding'] = bcadd($secTotals['total_outstanding'], $gr['total_outstanding'], 2);
                    foreach ($periods as $p) {
                        $k = 'm_'.$p['code'];
                        $secTotals[$k] = bcadd($secTotals[$k], $gr[$k], 2);
                    }
                }

                $sections[] = [
                    'heading' => $heading,
                    'columns' => $detailColumns,
                    'rows' => $grpRows,
                    'totals' => $secTotals,
                ];
            }
        }

        return [
            'organization' => [
                'id' => $organizationId,
                'name' => $org?->name ?? 'LP Ma\'arif NU PCNU Cilacap',
                'code' => $org?->code ?? 'PCNU-CLP',
            ],
            'title' => 'Laporan Matriks Iuran Siswa & Tunggakan Madrasah',
            'subtitle' => "{$ayLabel} — {$semLabel} (Per tanggal {$matrix['as_of_date']})",
            'meta' => [
                'Tahun Pelajaran' => $ayLabel,
                'Semester' => $semLabel,
                'Tanggal Posisi (As-Of)' => $matrix['as_of_date'],
                'Tie-Out Subledger' => $matrix['reconciliation_tie_out']['is_balanced'] ? 'BALANCED (0.00)' : 'TIDAK SEIMBANG',
            ],
            'summary_cards' => [
                ['label' => 'Jumlah Madrasah', 'value' => (string) $totals['school_count']],
                ['label' => 'Total Siswa Aktif', 'value' => number_format($totals['total_students'], 0, ',', '.')],
                ['label' => 'Total Tagihan', 'value' => 'Rp '.number_format((int) explode('.', $totals['total_billed'])[0], 0, ',', '.')],
                ['label' => 'Total Tunggakan', 'value' => 'Rp '.number_format((int) explode('.', $totals['total_outstanding'])[0], 0, ',', '.')],
            ],
            'sections' => $sections,
        ];
    }

    /**
     * @param  list<int>  $receivableIds
     * @return array<int, array<string, mixed>>
     */
    private function aggregateLedgerByReceivable(int $organizationId, array $receivableIds, string $asOfDate): array
    {
        if (empty($receivableIds)) {
            return [];
        }

        $entries = ReceivableLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('receivable_id', $receivableIds)
            ->where('entry_date', '<=', $asOfDate)
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        $agg = [];
        foreach ($entries as $entry) {
            $rcvId = (int) $entry->receivable_id;
            if (! isset($agg[$rcvId])) {
                $agg[$rcvId] = [
                    'has_issued_entry' => false,
                    'total_debits' => '0.00',
                    'total_credits' => '0.00',
                    'billed' => '0.00',
                    'paid' => '0.00',
                    'waived' => '0.00',
                ];
            }

            $debit = (string) $entry->debit_amount;
            $credit = (string) $entry->credit_amount;
            $agg[$rcvId]['total_debits'] = bcadd($agg[$rcvId]['total_debits'], $debit, 2);
            $agg[$rcvId]['total_credits'] = bcadd($agg[$rcvId]['total_credits'], $credit, 2);

            if ($entry->entry_type === ReceivableLedgerEntryType::INVOICE_ISSUED) {
                $agg[$rcvId]['has_issued_entry'] = true;
                $agg[$rcvId]['billed'] = bcadd($agg[$rcvId]['billed'], $debit, 2);
            } elseif ($entry->entry_type === ReceivableLedgerEntryType::PAYMENT_ALLOCATED) {
                $agg[$rcvId]['paid'] = bcadd($agg[$rcvId]['paid'], $credit, 2);
            } elseif ($entry->entry_type === ReceivableLedgerEntryType::REVERSAL) {
                $agg[$rcvId]['paid'] = bcsub($agg[$rcvId]['paid'], $debit, 2);
            } elseif (in_array($entry->entry_type, [
                ReceivableLedgerEntryType::WAIVER,
                ReceivableLedgerEntryType::CANCELLATION,
                ReceivableLedgerEntryType::ADJUSTMENT,
            ], true)) {
                $agg[$rcvId]['waived'] = bcadd($agg[$rcvId]['waived'], $credit, 2);
            }
        }

        return $agg;
    }

    private function resolveAcademicYear(int $organizationId, mixed $academicYearId): ?AcademicYear
    {
        if (! empty($academicYearId)) {
            $ay = AcademicYear::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->find((int) $academicYearId);
            if (! $ay) {
                throw new InvalidArgumentException("Tahun Pelajaran #{$academicYearId} tidak ditemukan.");
            }

            return $ay;
        }

        return AcademicYear::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->orderByDesc('is_active')
            ->orderByDesc('start_date')
            ->first();
    }

    private function normalizeSemester(mixed $raw): int|string
    {
        $val = strtolower(trim((string) $raw));
        if ($val === 'all' || $val === 'tahunan') {
            return 'all';
        }
        if ($val === '2') {
            return 2;
        }

        return 1;
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    private function buildPeriodsForAcademicYear(?AcademicYear $ay, int|string $semester, mixed $explicitPeriods): array
    {
        if (is_array($explicitPeriods) && ! empty($explicitPeriods)) {
            $out = [];
            foreach ($explicitPeriods as $code) {
                $clean = trim((string) $code);
                if (preg_match('/^(\d{4})-(\d{2})$/', $clean, $m)) {
                    $mon = self::MONTH_LABELS_ID[$m[2]] ?? $m[2];
                    $out[] = ['code' => $clean, 'label' => "{$mon} {$m[1]}"];
                }
            }
            if (! empty($out)) {
                return $out;
            }
        }

        $startYear = $ay && $ay->start_date ? (int) $ay->start_date->format('Y') : 2026;
        $endYear = $ay && $ay->end_date ? (int) $ay->end_date->format('Y') : ($startYear + 1);

        $sem1 = [];
        foreach (['07', '08', '09', '10', '11', '12'] as $mm) {
            $sem1[] = ['code' => "{$startYear}-{$mm}", 'label' => self::MONTH_LABELS_ID[$mm]." {$startYear}"];
        }

        $sem2 = [];
        foreach (['01', '02', '03', '04', '05', '06'] as $mm) {
            $sem2[] = ['code' => "{$endYear}-{$mm}", 'label' => self::MONTH_LABELS_ID[$mm]." {$endYear}"];
        }

        return match ($semester) {
            2 => $sem2,
            'all' => array_merge($sem1, $sem2),
            default => $sem1,
        };
    }

    private function resolveIndicativeTariff(int $organizationId, SchoolProfile $profile, string $asOfDate): ?string
    {
        try {
            $billingTypeId = BillingType::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', 'IURAN_SISWA')
                ->value('id');

            if (! $billingTypeId) {
                return null;
            }

            $level = $profile->school_level instanceof SchoolLevel ? $profile->school_level->value : (string) $profile->school_level;
            $aff = $profile->affiliation_status instanceof AffiliationStatus ? $profile->affiliation_status->value : (string) $profile->affiliation_status;

            $tariff = $this->tariffService->resolveActiveTariff($organizationId, (int) $billingTypeId, $level, $asOfDate, $aff);

            return (string) $tariff->amount;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $bucket
     * @param  array<string, mixed>  $keyAttrs
     */
    private function accumulateGroup(
        array &$bucket,
        string $key,
        array $keyAttrs,
        int $students,
        string $billed,
        string $paid,
        string $waived,
        string $outstanding
    ): void {
        if (! isset($bucket[$key])) {
            $bucket[$key] = array_merge($keyAttrs, [
                'school_count' => 0,
                'total_students' => 0,
                'total_billed' => '0.00',
                'total_paid' => '0.00',
                'total_waived' => '0.00',
                'total_outstanding' => '0.00',
                'collection_rate_pct' => '0.00',
            ]);
        }

        $bucket[$key]['school_count']++;
        $bucket[$key]['total_students'] += $students;
        $bucket[$key]['total_billed'] = bcadd($bucket[$key]['total_billed'], $billed, 2);
        $bucket[$key]['total_paid'] = bcadd($bucket[$key]['total_paid'], $paid, 2);
        $bucket[$key]['total_waived'] = bcadd($bucket[$key]['total_waived'], $waived, 2);
        $bucket[$key]['total_outstanding'] = bcadd($bucket[$key]['total_outstanding'], $outstanding, 2);
    }

    /**
     * @param  array<string, array<string, mixed>>  $bucket
     * @return array<string, array<string, mixed>>
     */
    private function finalizeGroupRates(array $bucket): array
    {
        foreach ($bucket as &$item) {
            $item['collection_rate_pct'] = $this->computeCollectionRate($item['total_paid'], $item['total_billed']);
        }

        return $bucket;
    }

    private function computeCollectionRate(string $paid, string $billed): string
    {
        if (bccomp($billed, '0.00', 2) <= 0) {
            return '0.00';
        }

        $ratio = bcdiv(bcmul($paid, '100', 6), $billed, 4);

        return bcadd($ratio, '0.00', 2);
    }
}
