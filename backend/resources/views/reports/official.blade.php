<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $report['title'] ?? 'Laporan Keuangan LP Ma\'arif NU' }}</title>
    <style>
        @page { margin: 16mm 14mm 16mm 14mm; }
        body {
            font-family: "DejaVu Sans", sans-serif;
            font-size: 9px;
            color: #1f2937;
            background-color: #ffffff;
            margin: 0;
            padding: 0;
        }
        .header-banner {
            background-color: #15803d;
            color: #ffffff;
            padding: 12px 16px;
            border-bottom: 4px solid #eab308;
            border-radius: 4px 4px 0 0;
        }
        .org-name {
            font-size: 11px;
            font-weight: bold;
            letter-spacing: 0.3px;
            text-transform: uppercase;
        }
        .report-title {
            font-size: 15px;
            font-weight: bold;
            margin-top: 3px;
        }
        .report-subtitle {
            font-size: 9px;
            color: #dcfce7;
            margin-top: 2px;
        }
        .meta-bar {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-top: none;
            padding: 7px 14px;
            margin-bottom: 12px;
        }
        .meta-item {
            display: inline-block;
            margin-right: 18px;
            font-size: 8.5px;
            color: #334155;
        }
        .meta-label {
            font-weight: bold;
            color: #166534;
        }
        .cards-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 6px 0;
            margin: 0 -6px 12px -6px;
        }
        .card-cell {
            background-color: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-top: 3px solid #15803d;
            padding: 7px 9px;
            vertical-align: top;
        }
        .card-label {
            font-size: 7.5px;
            text-transform: uppercase;
            color: #166534;
            font-weight: bold;
        }
        .card-value {
            font-size: 10.5px;
            font-weight: bold;
            color: #111827;
            margin-top: 3px;
        }
        .section-title {
            background-color: #dcfce7;
            color: #14532d;
            font-weight: bold;
            font-size: 10px;
            padding: 5px 9px;
            border-left: 4px solid #eab308;
            margin-top: 10px;
            margin-bottom: 4px;
        }
        table.data-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        table.data-table th {
            background-color: #166534;
            color: #ffffff;
            font-weight: bold;
            font-size: 8.5px;
            padding: 5px 6px;
            border: 1px solid #15803d;
            text-align: left;
        }
        table.data-table th.num,
        table.data-table td.num {
            text-align: right;
        }
        table.data-table td {
            padding: 4px 6px;
            border: 1px solid #e5e7eb;
            font-size: 8.5px;
            vertical-align: top;
        }
        table.data-table tr:nth-child(even) td {
            background-color: #f9fafb;
        }
        table.data-table tr.totals-row td {
            background-color: #fef9c3;
            font-weight: bold;
            border-top: 1.5px solid #15803d;
            border-bottom: 2px solid #15803d;
            color: #14532d;
        }
        .empty-row {
            text-align: center;
            font-style: italic;
            color: #6b7280;
            padding: 10px;
        }
        .footer {
            margin-top: 14px;
            padding-top: 6px;
            border-top: 1px solid #cbd5e1;
            font-size: 7.5px;
            color: #64748b;
        }
    </style>
</head>
<body>
    <div class="header-banner">
        <div class="org-name">{{ $report['organization']['name'] ?? 'LP Ma\'arif NU PCNU Cilacap' }}</div>
        <div class="report-title">{{ $report['title'] ?? 'Laporan Keuangan Resmi' }}</div>
        @if (! empty($report['subtitle']))
            <div class="report-subtitle">{{ $report['subtitle'] }}</div>
        @endif
    </div>

    <div class="meta-bar">
        @foreach ($report['meta'] ?? [] as $label => $value)
            <span class="meta-item"><span class="meta-label">{{ $label }}:</span> {{ $value }}</span>
        @endforeach
        @if (! empty($actorName))
            <span class="meta-item"><span class="meta-label">Diunduh Oleh:</span> {{ $actorName }}</span>
        @endif
    </div>

    @if (! empty($report['summary_cards']))
        <table class="cards-table">
            <tr>
                @foreach ($report['summary_cards'] as $card)
                    <td class="card-cell">
                        <div class="card-label">{{ $card['label'] ?? '' }}</div>
                        <div class="card-value">{{ $card['value'] ?? '' }}</div>
                    </td>
                @endforeach
            </tr>
        </table>
    @endif

    @foreach ($report['sections'] ?? [] as $section)
        <div class="section-title">{{ $section['heading'] ?? 'Rincian' }}</div>
        @php($columns = $section['columns'] ?? [])
        <table class="data-table">
            <thead>
                <tr>
                    @foreach ($columns as $col)
                        <th class="{{ in_array($col['type'] ?? 'text', ['money', 'integer'], true) ? 'num' : '' }}">
                            {{ $col['label'] ?? '' }}
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($section['rows'] ?? [] as $row)
                    <tr>
                        @foreach ($columns as $col)
                            @php($colType = $col['type'] ?? 'text')
                            @php($cellVal = $row[$col['key']] ?? '')
                            <td class="{{ in_array($colType, ['money', 'integer'], true) ? 'num' : '' }}">
                                @if ($colType === 'money')
                                    {{ \App\Domain\Report\Services\Export\ExcelCellSanitizer::formatMoneyDisplay($cellVal !== '' ? $cellVal : '0.00') }}
                                @else
                                    {{ $cellVal }}
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ max(1, count($columns)) }}" class="empty-row">
                            Tidak ada data pada periode/filter ini.
                        </td>
                    </tr>
                @endforelse

                @if (! empty($section['totals']))
                    <tr class="totals-row">
                        @foreach ($columns as $col)
                            @php($colType = $col['type'] ?? 'text')
                            @php($totVal = $section['totals'][$col['key']] ?? '')
                            <td class="{{ in_array($colType, ['money', 'integer'], true) ? 'num' : '' }}">
                                @if ($colType === 'money' && $totVal !== '')
                                    {{ \App\Domain\Report\Services\Export\ExcelCellSanitizer::formatMoneyDisplay($totVal) }}
                                @else
                                    {{ $totVal }}
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endif
            </tbody>
        </table>
    @endforeach

    <div class="footer">
        Dokumen resmi dihasilkan oleh Sistem Keuangan {{ $report['organization']['name'] ?? 'LP Ma\'arif NU' }}
        ({{ $report['organization']['code'] ?? 'LP-MAARIF' }}) — Angka bersumber 100% dari Buku Besar & Subledger terverifikasi.
    </div>
</body>
</html>
