<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Slip Honorarium Staff - {{ $run->run_number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #1f2937; margin: 20px; }
        .slip-page { page-break-after: always; border: 1px solid #d1d5db; padding: 18px 22px; border-radius: 6px; }
        .slip-page:last-child { page-break-after: auto; }
        .header { border-bottom: 2px solid #065f46; padding-bottom: 10px; margin-bottom: 14px; }
        .org-name { font-size: 13pt; font-weight: bold; color: #065f46; }
        .doc-title { font-size: 11pt; font-weight: bold; color: #92400e; margin-top: 2px; }
        .meta-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; font-size: 9pt; }
        .meta-table td { padding: 3px 6px; vertical-align: top; }
        .lines-table { width: 100%; border-collapse: collapse; margin-top: 8px; margin-bottom: 12px; font-size: 9pt; }
        .lines-table th, .lines-table td { border: 1px solid #e5e7eb; padding: 5px 8px; }
        .lines-table th { background-color: #ecfdf5; color: #065f46; text-align: left; }
        .text-right { text-align: right; }
        .summary-box { background-color: #f9fafb; border: 1px solid #d1d5db; padding: 10px; margin-top: 8px; }
        .net-row { font-size: 11pt; font-weight: bold; color: #065f46; }
        .sig-table { width: 100%; margin-top: 22px; font-size: 9pt; text-align: center; }
        .footer-note { font-size: 8pt; color: #6b7280; margin-top: 12px; }
    </style>
</head>
<body>
@foreach ($items as $item)
    <div class="slip-page">
        <div class="header">
            <div class="org-name">{{ $organization->name ?? 'LP Ma\'arif NU PCNU Cilacap' }}</div>
            <div class="doc-title">SLIP HONORARIUM &amp; REKAP KEHADIRAN STAFF ({{ $item->slip_number }})</div>
        </div>

        <table class="meta-table">
            <tr>
                <td style="width: 18%;"><strong>Nama Staff</strong></td>
                <td style="width: 32%;">: {{ $item->staffProfile->full_name ?? '-' }}</td>
                <td style="width: 20%;"><strong>No. Batch Honor</strong></td>
                <td style="width: 30%;">: {{ $run->run_number }}</td>
            </tr>
            <tr>
                <td><strong>NIP / Kode</strong></td>
                <td>: {{ $item->staffProfile->employee_code ?? '-' }}</td>
                <td><strong>Periode Absensi</strong></td>
                <td>: {{ $run->attendancePeriod->name ?? '-' }}</td>
            </tr>
            <tr>
                <td><strong>Jabatan / Unit</strong></td>
                <td>: {{ $item->staffProfile->position_title ?? '-' }}</td>
                <td><strong>Tanggal Akrual</strong></td>
                <td>: {{ $run->accrual_date?->format('d/m/Y') ?? '-' }}</td>
            </tr>
            <tr>
                <td><strong>Rekap Kehadiran</strong></td>
                <td colspan="3">
                    : Hadir {{ $item->days_hadir }} hr, Terlambat {{ $item->days_terlambat }}x ({{ $item->total_late_minutes }} mnt),
                    Tugas Luar {{ $item->days_tugas_luar }} hr, Izin/Sakit/Cuti {{ $item->days_izin + $item->days_sakit + $item->days_cuti }} hr,
                    Alpa {{ $item->days_alpa }} hr, Lembur {{ $item->total_overtime_hours }} jam
                </td>
            </tr>
        </table>

        <table class="lines-table">
            <thead>
                <tr>
                    <th>Komponen Honorarium</th>
                    <th>Jenis</th>
                    <th class="text-right">Kuantitas</th>
                    <th class="text-right">Tarif Satuan (Rp)</th>
                    <th class="text-right">Jumlah (Rp)</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($item->lines as $line)
                    <tr>
                        <td>{{ $line->component_name }} ({{ $line->component_code }})</td>
                        <td>{{ $line->component_type->value === 'earning' ? 'Pendapatan' : 'Potongan' }}</td>
                        <td class="text-right">{{ \App\Domain\Payroll\Services\PayrollSlipPdfService::formatDecimalId((string) $line->quantity) }}</td>
                        <td class="text-right">{{ \App\Domain\Payroll\Services\PayrollSlipPdfService::formatDecimalId((string) $line->unit_rate) }}</td>
                        <td class="text-right">{{ \App\Domain\Payroll\Services\PayrollSlipPdfService::formatDecimalId((string) $line->line_amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="summary-box">
            <table class="meta-table" style="margin-bottom: 0;">
                <tr>
                    <td>Total Pendapatan Bruto</td>
                    <td class="text-right">Rp {{ \App\Domain\Payroll\Services\PayrollSlipPdfService::formatDecimalId((string) $item->gross_earning_amount) }}</td>
                </tr>
                <tr>
                    <td>Potongan Kehadiran / Keterlambatan</td>
                    <td class="text-right">- Rp {{ \App\Domain\Payroll\Services\PayrollSlipPdfService::formatDecimalId((string) $item->attendance_penalty_amount) }}</td>
                </tr>
                <tr>
                    <td>Beban Honor Diakui</td>
                    <td class="text-right">Rp {{ \App\Domain\Payroll\Services\PayrollSlipPdfService::formatDecimalId((string) $item->recognized_expense_amount) }}</td>
                </tr>
                <tr>
                    <td>Potongan Pajak / Titipan Lainnya</td>
                    <td class="text-right">- Rp {{ \App\Domain\Payroll\Services\PayrollSlipPdfService::formatDecimalId((string) $item->withholding_amount) }}</td>
                </tr>
                <tr class="net-row">
                    <td>HONOR BERSIH DITERIMA (NET PAYABLE)</td>
                    <td class="text-right">Rp {{ \App\Domain\Payroll\Services\PayrollSlipPdfService::formatDecimalId((string) $item->net_payable_amount) }}</td>
                </tr>
            </table>
        </div>

        <table class="sig-table">
            <tr>
                <td style="width: 50%;">
                    Disusun Oleh (Maker)<br><br><br>
                    <strong>{{ $run->creator->name ?? 'Staff Keuangan' }}</strong>
                </td>
                <td style="width: 50%;">
                    Disahkan Oleh (Checker)<br><br><br>
                    <strong>{{ $run->approver->name ?? 'Belum Disahkan' }}</strong>
                </td>
            </tr>
        </table>

        <div class="footer-note">
            Referensi Jurnal GL: {{ $run->journalEntry->entry_number ?? 'Belum Terposting' }} |
            Dicetak pada {{ $generatedAt }}
        </div>
    </div>
@endforeach
</body>
</html>
