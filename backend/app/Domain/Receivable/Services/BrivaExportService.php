<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\TuitionBillingBatchStatus;
use App\Domain\Receivable\Models\BrivaExportBatch;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Models\TuitionBillingBatch;
use App\Domain\Receivable\Models\TuitionBillingBatchItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Generates official BRI Smart Billing (BRIVA) upload spreadsheets (.xls BIFF8 & .xlsx)
 * matching portal upload schemas (INVOICE & CUSTOMER) with zero empty/zero amounts.
 */
class BrivaExportService
{
    private const MONTH_NAMES_ID = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    /**
     * Exports an issued TuitionBillingBatch into BRI Smart Billing INVOICE upload template.
     *
     * @return array{filename: string, mime: string, content: string, export_batch: BrivaExportBatch}
     */
    public function exportInvoiceUpload(
        TuitionBillingBatch $batch,
        User $actor,
        array $options = []
    ): array {
        return DB::transaction(function () use ($batch, $actor, $options) {
            $orgId = (int) $batch->organization_id;
            $this->ensureTenantAccess($orgId);

            if ($batch->status !== TuitionBillingBatchStatus::ISSUED) {
                throw new InvalidArgumentException(
                    "Ekspor upload BRI Smart Billing hanya diizinkan untuk batch berstatus ISSUED (status saat ini: {$batch->status->value})."
                );
            }

            $format = strtolower(trim((string) ($options['format'] ?? 'xls')));
            if (! in_array($format, ['xls', 'xlsx'], true)) {
                throw new InvalidArgumentException("Format ekspor BRIVA harus 'xls' atau 'xlsx'.");
            }

            $billtypeId = trim((string) ($options['billtype_id'] ?? '113191'));
            $billtypeLabel = trim((string) ($options['billtype_label'] ?? $this->defaultBilltypeLabel($batch->billing_period)));
            $dueDateStr = $batch->due_date->format('Ymd');

            $items = TuitionBillingBatchItem::withoutGlobalScopes()
                ->with(['counterparty.schoolProfile', 'receivable'])
                ->where('organization_id', $orgId)
                ->where('batch_id', $batch->id)
                ->where('status', 'issued')
                ->orderBy('id')
                ->get();

            $rows = [];
            $totalAmount = '0.00';

            foreach ($items as $item) {
                $profile = $item->counterparty?->schoolProfile;
                $receivable = $item->receivable;
                if (! $receivable) {
                    continue;
                }

                $outstanding = (string) $receivable->outstanding_amount;
                if (bccomp($outstanding, '0.00', 2) <= 0) {
                    continue;
                }

                $customerId = $profile?->briva_customer_id ?? '';
                $groupId = $profile?->briva_group_id ?? '36684';
                $groupName = $profile?->briva_group_name ?? 'MI';

                if ($customerId === '' && empty($options['allow_missing_briva_customer_id'])) {
                    throw new InvalidArgumentException(
                        "Madrasah '{$item->counterparty?->name}' belum memiliki ID Pelanggan BRIVA (briva_customer_id)."
                    );
                }

                $discount = (string) ($receivable->discount_amount ?? '0.00');
                $amountIntStr = bcadd($outstanding, '0', 0);
                $discountIntStr = bcadd($discount, '0', 0);
                $totalAmount = bcadd($totalAmount, $outstanding, 2);

                $rows[] = [
                    'customer_id' => $customerId,
                    'customer_name' => (string) $item->counterparty?->name,
                    'group_id' => $groupId,
                    'group_name' => $groupName,
                    'billtype_id' => $billtypeId,
                    'billtype_label' => $billtypeLabel,
                    'amount' => $amountIntStr,
                    'discount' => $discountIntStr,
                    'date' => $dueDateStr,
                    'remarks' => $receivable->receivable_number,
                ];
            }

            if (empty($rows)) {
                throw new InvalidArgumentException("Tidak ada tagihan aktif (outstanding > 0) pada batch {$batch->batch_number} untuk diekspor ke BRIVA.");
            }

            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('INVOICE');

            $headers = [
                'NO',
                'CUSTOMER ID',
                'CUSTOMER NAME',
                'CUSTOMER GROUP ID',
                'CUSTOMER GROUP NAME',
                'BILLTYPE ID',
                'BILLTYPE',
                'AMOUNT',
                'DISCOUNT',
                'DATE',
                'REMARKS',
            ];
            $sheet->fromArray($headers, null, 'A1');

            $rowNum = 2;
            $no = 1;
            foreach ($rows as $r) {
                $sheet->setCellValue("A{$rowNum}", $no++);
                $sheet->setCellValueExplicit("B{$rowNum}", $r['customer_id'], DataType::TYPE_STRING);
                $sheet->setCellValue("C{$rowNum}", $r['customer_name']);
                $sheet->setCellValueExplicit("D{$rowNum}", $r['group_id'], DataType::TYPE_STRING);
                $sheet->setCellValue("E{$rowNum}", $r['group_name']);
                $sheet->setCellValueExplicit("F{$rowNum}", $r['billtype_id'], DataType::TYPE_STRING);
                $sheet->setCellValue("G{$rowNum}", $r['billtype_label']);
                $sheet->setCellValueExplicit("H{$rowNum}", $r['amount'], DataType::TYPE_NUMERIC);
                $sheet->setCellValueExplicit("I{$rowNum}", $r['discount'], DataType::TYPE_NUMERIC);
                $sheet->setCellValueExplicit("J{$rowNum}", $r['date'], DataType::TYPE_STRING);
                $sheet->setCellValue("K{$rowNum}", $r['remarks']);
                $rowNum++;
            }

            $ws2 = $spreadsheet->createSheet();
            $ws2->setTitle('Worksheet 1');
            $spreadsheet->setActiveSheetIndex(0);

            $binary = $this->renderSpreadsheetBinary($spreadsheet, $format);
            $spreadsheet->disconnectWorksheets();

            $checksum = hash('sha256', $binary);
            $safePeriod = str_replace('-', '_', $batch->billing_period);
            $filename = "INVOICE_IURAN_SISWA_{$safePeriod}_{$batch->id}.{$format}";

            $exportBatch = BrivaExportBatch::create([
                'organization_id' => $orgId,
                'export_type' => 'invoice_upload',
                'batch_id' => $batch->id,
                'billing_period' => $batch->billing_period,
                'briva_billtype_id' => $billtypeId,
                'briva_billtype_label' => $billtypeLabel,
                'due_date' => $batch->due_date->format('Y-m-d'),
                'row_count' => count($rows),
                'total_amount' => $totalAmount,
                'file_format' => $format,
                'file_checksum_sha256' => $checksum,
                'exported_by' => $actor->id,
                'exported_at' => now(),
            ]);

            AuditService::log(
                action: 'BRIVA_EXPORTED',
                modelType: BrivaExportBatch::class,
                modelId: $exportBatch->id,
                newValues: $exportBatch->toArray(),
                notes: "Ekspor upload BRIVA {$filename}: ".count($rows)." baris, total Rp {$totalAmount}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return [
                'filename' => $filename,
                'mime' => $format === 'xls'
                    ? 'application/vnd.ms-excel'
                    : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'content' => $binary,
                'export_batch' => $exportBatch,
            ];
        });
    }

    /**
     * Exports active SchoolProfiles into BRI Smart Billing CUSTOMER registration format.
     *
     * @return array{filename: string, mime: string, content: string, export_batch: BrivaExportBatch}
     */
    public function exportCustomerUpload(int $organizationId, User $actor, array $options = []): array
    {
        return DB::transaction(function () use ($organizationId, $actor, $options) {
            $this->ensureTenantAccess($organizationId);

            $format = strtolower(trim((string) ($options['format'] ?? 'xlsx')));
            if (! in_array($format, ['xls', 'xlsx'], true)) {
                throw new InvalidArgumentException("Format ekspor pelanggan BRIVA harus 'xls' atau 'xlsx'.");
            }

            $profiles = SchoolProfile::withoutGlobalScopes()
                ->with(['counterparty'])
                ->where('organization_id', $organizationId)
                ->where('is_active', true)
                ->orderBy('school_level')
                ->orderBy('id')
                ->get();

            if ($profiles->isEmpty()) {
                throw new InvalidArgumentException('Belum ada profil madrasah aktif untuk diekspor ke format pelanggan BRIVA.');
            }

            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('CUSTOMER');

            $headers = [
                'NO',
                'NAMA(*)',
                'JENIS PELANGGAN(*)',
                'PIC(*)',
                'JENIS KELAMIN(*)',
                'EMAIL(*)',
                'NO HP(*)',
                'ALAMAT(*)',
                'ID GRUP(*)',
                'GRUP PELANGGAN(*)',
                'ID PELANGGAN',
                'BRIVA',
            ];
            $sheet->fromArray($headers, null, 'A1');

            $rowNum = 2;
            $no = 1;
            foreach ($profiles as $sp) {
                $cp = $sp->counterparty;
                if (! $cp) {
                    continue;
                }
                $sheet->setCellValue("A{$rowNum}", $no++);
                $sheet->setCellValue("B{$rowNum}", $cp->name);
                $sheet->setCellValue("C{$rowNum}", 'CORPORATE');
                $sheet->setCellValue("D{$rowNum}", $sp->headmaster_name ?: 'Kamad');
                $sheet->setCellValue("E{$rowNum}", 'MALE');
                $sheet->setCellValue("F{$rowNum}", $cp->email ?: '');
                $sheet->setCellValueExplicit("G{$rowNum}", (string) ($sp->headmaster_phone ?: $cp->phone ?: ''), DataType::TYPE_STRING);
                $sheet->setCellValue("H{$rowNum}", $cp->address ?: ($sp->district_name ?: 'Cilacap'));
                $sheet->setCellValueExplicit("I{$rowNum}", (string) ($sp->briva_group_id ?: ''), DataType::TYPE_STRING);
                $sheet->setCellValue("J{$rowNum}", (string) ($sp->briva_group_name ?: $sp->school_level->value));
                $sheet->setCellValueExplicit("K{$rowNum}", (string) ($sp->briva_customer_id ?: ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("L{$rowNum}", (string) ($sp->briva_number ?: ''), DataType::TYPE_STRING);
                $rowNum++;
            }

            $ws2 = $spreadsheet->createSheet();
            $ws2->setTitle('Worksheet 1');
            $spreadsheet->setActiveSheetIndex(0);

            $binary = $this->renderSpreadsheetBinary($spreadsheet, $format);
            $spreadsheet->disconnectWorksheets();

            $checksum = hash('sha256', $binary);
            $filename = "CUSTOMER_BRIVA_IURAN_SISWA_{$organizationId}.{$format}";

            $exportBatch = BrivaExportBatch::create([
                'organization_id' => $organizationId,
                'export_type' => 'customer_upload',
                'batch_id' => null,
                'billing_period' => null,
                'briva_billtype_id' => null,
                'briva_billtype_label' => null,
                'due_date' => null,
                'row_count' => $no - 1,
                'total_amount' => '0.00',
                'file_format' => $format,
                'file_checksum_sha256' => $checksum,
                'exported_by' => $actor->id,
                'exported_at' => now(),
            ]);

            AuditService::log(
                action: 'BRIVA_EXPORTED',
                modelType: BrivaExportBatch::class,
                modelId: $exportBatch->id,
                newValues: $exportBatch->toArray(),
                notes: "Ekspor master pelanggan BRIVA {$filename}: ".($no - 1).' madrasah',
                userId: $actor->id,
                organizationId: $organizationId
            );

            return [
                'filename' => $filename,
                'mime' => $format === 'xls'
                    ? 'application/vnd.ms-excel'
                    : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'content' => $binary,
                'export_batch' => $exportBatch,
            ];
        });
    }

    private function defaultBilltypeLabel(string $billingPeriod): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $billingPeriod, $m) === 1) {
            $monthName = self::MONTH_NAMES_ID[(int) $m[2]] ?? $m[2];

            return "Iuran Siswa Bulan {$monthName} {$m[1]}";
        }

        return "Iuran Siswa {$billingPeriod}";
    }

    private function renderSpreadsheetBinary(Spreadsheet $spreadsheet, string $format): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'briva_exp_');
        if ($tmp === false) {
            throw new InvalidArgumentException('Gagal membuat file sementara untuk ekspor BRIVA.');
        }

        try {
            $writer = $format === 'xls' ? new Xls($spreadsheet) : new Xlsx($spreadsheet);
            $writer->save($tmp);
            $content = (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }

        return $content;
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk ekspor BRIVA organisasi #{$organizationId}."
            );
        }
    }
}
