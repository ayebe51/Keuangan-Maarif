<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Kartu ID Absensi QR - {{ $badge->staffProfile->employee_code ?? $badge->badge_uid }}</title>
    <style>
        @page { margin: 18px; }
        body { font-family: DejaVu Sans, sans-serif; color: #1f2937; margin: 0; padding: 0; }
        .sheet { width: 320px; border: 2px solid #065f46; border-radius: 10px; overflow: hidden; margin: 16px auto; background: #ffffff; }
        .card-header { background-color: #065f46; color: #ffffff; padding: 12px 14px; border-bottom: 4px solid #eab308; }
        .org-name { font-size: 10pt; font-weight: bold; letter-spacing: 0.3px; }
        .card-subtitle { font-size: 8pt; color: #fef08a; margin-top: 2px; }
        .card-body { padding: 14px; text-align: center; }
        .staff-name { font-size: 12pt; font-weight: bold; color: #065f46; margin-bottom: 2px; }
        .staff-meta { font-size: 8.5pt; color: #4b5563; margin-bottom: 10px; }
        .qr-frame { display: inline-block; padding: 8px; border: 1.5px solid #d1d5db; border-radius: 8px; background: #ffffff; margin-bottom: 10px; }
        .qr-img { width: 170px; height: 170px; }
        .badge-uid { font-family: DejaVu Sans Mono, monospace; font-size: 9pt; font-weight: bold; color: #111827; background: #ecfdf5; padding: 4px 10px; border-radius: 4px; display: inline-block; border: 1px solid #a7f3d0; }
        .card-footer { background: #f9fafb; border-top: 1px solid #e5e7eb; padding: 8px 12px; font-size: 7.5pt; color: #6b7280; text-align: center; }
    </style>
</head>
<body>
    <div class="sheet">
        <div class="card-header">
            <div class="org-name">{{ $organization->name ?? "LP Ma'arif NU PCNU Cilacap" }}</div>
            <div class="card-subtitle">KARTU IDENTITAS ABSENSI QR STAFF (v{{ $badge->badge_version }})</div>
        </div>
        <div class="card-body">
            <div class="staff-name">{{ $badge->staffProfile->full_name ?? '-' }}</div>
            <div class="staff-meta">
                NIP/Kode: <strong>{{ $badge->staffProfile->employee_code ?? '-' }}</strong><br>
                {{ $badge->staffProfile->position_title ?? '-' }}
                @if (! empty($badge->staffProfile->unit_name))
                    &bull; {{ $badge->staffProfile->unit_name }}
                @endif
            </div>
            <div class="qr-frame">
                <img class="qr-img" src="{{ $qrDataUri }}" alt="QR Kartu ID Staff">
            </div>
            <div>
                <span class="badge-uid">{{ $badge->badge_uid }}</span>
            </div>
        </div>
        <div class="card-footer">
            Pindai QR melalui PWA Absensi di lokasi kantor terdaftar.<br>
            Terbit: {{ $badge->issued_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') ?? $generatedAt }} WIB
        </div>
    </div>
</body>
</html>
