# P19.4 IMPLEMENTATION REPORT — ENGINE SCAN QR, GEOFENCING KETAT & PENYIMPANAN SELFIE PRIVATE
## Phase 19 — Aplikasi Absensi Staff PWA (QR Code Kartu ID + Auto-Foto Kamera + Strict Geofencing)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Subfase:** `P19.4` (`V-P19-04`, `V-P19-05`, `V-P19-06`, `V-P19-07`, `V-P19-08`, `V-P19-09`)  
**Status:** **`PASS`**  
**Tanggal:** 2026-12-17  
**Acuan:** [PHASE_19_DATA_MODEL_AND_ARCHITECTURE.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/PHASE_19_DATA_MODEL_AND_ARCHITECTURE.md), [PHASE_19_IMPLEMENTATION_ROADMAP.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/PHASE_19_IMPLEMENTATION_ROADMAP.md)

---

## 1. Ringkasan Eksekusi `P19.4`

Subfase **`P19.4`** mengimplementasikan engine pemindaian QR absensi **`BarcodeAttendanceProcessorService`** beserta isolasi error keamanan `UnauthorizedAttendanceScanException` dan perluasan sumber `barcode_pwa` pada `AttendanceRecordService`:
- **Challenge Nonce 1x Pakai (`90` detik):** `issueChallenge()` + konsumsi atomik dengan `lockForUpdate()` di `attendance_scan_challenges` menolak replay serangan.
- **Strict Geofencing (`OD-P19-05`):** Scan tanpa koordinat GPS, GPS akurasi rendah / nol (`> max_gps_accuracy_meters`), atau di luar `radius_meters` lokasi aktif ditolak sebelum menulis `attendance_records`, namun tetap dicatat permanen ke `attendance_scan_events (rejected)` di luar transaksi rollback.
- **Evaluasi WIB (`Asia/Jakarta`) & Jam Lembur Manual:** Meski `config/app.php` bertipe `UTC`, evaluasi Check-In mengonversi waktu ke zona shift (`Asia/Jakarta`) untuk status `hadir` vs `terlambat` dan `late_minutes`, sedangkan Check-Out mengisi `check_out_at` sambil mempertahankan `overtime_hours = '0.00'` untuk input manual di `/payroll`.
- **Selfie Live MFA Private & Anti-Buddy-Punch:** Verifikasi tipe gambar nyata (`getimagesize()` menolak skrip terselubung), anti-duplikat `snapshot_sha256` per pegawai, penyimpanan pada disk private `storage/app/private/attendance-snapshots/...`, serta blokir scan kartu pegawai lain pada perangkat `personal_pwa` (`BUDDY_PUNCH_BLOCKED`).

---

## 2. Daftar Perubahan File

| Kategori | File | Ringkasan Perubahan |
| :--- | :--- | :--- |
| **Exception** | [UnauthorizedAttendanceScanException.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Payroll/Exceptions/UnauthorizedAttendanceScanException.php) | Exception khusus penolakan keamanan scan perangkat/buddy-punch (`403`) |
| **Services** | [BarcodeAttendanceProcessorService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Payroll/Services/BarcodeAttendanceProcessorService.php), [AttendanceRecordService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Payroll/Services/AttendanceRecordService.php) | Engine challenge, geofence, anti-replay, selfie private, lock periode `open`, check-in/out WIB, & izin sumber `barcode_pwa` |
| **Feature Test** | [P194BarcodeScanEngineTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P194BarcodeScanEngineTest.php) | 4 skenario uji (`31` assertions): check-in/out WIB + idempotensi, hitung `terlambat` WIB (`25` menit), geofence ketat + audit log rejected, buddy-punch, nonce replay, shell-disguised-JPEG, duplikat selfie, & lock periode `locked` |

---

## 3. Bukti Verifikasi & Kualitas

| Gate / Verifikasi | Hasil Terukur |
| :--- | :--- |
| **Targeted Test (`P194BarcodeScanEngineTest`)** | **`PASS` — `4/4` tests (`31` assertions, `3.39s`)** |
| **Full Backend PHPUnit Suite (`php -d memory_limit=1024M artisan test`)** | **`PASS` — `935/935` tests (`7.586` assertions, `819.29s`)**, `0` failed, `0` errors, `0` skipped |
| **Laravel Pint PSR-12** | **`PASS`** (`{"tool":"pint","result":"passed"}`) |
| **Zero-Float Scan (`app/Domain/Payroll/**/*.php`)** | `0` kemunculan `(float)` / `(double)` / `floatval()` |

---

## 4. Verdict `P19.4`

**`PASS`** — Seluruh gerbang **`P19.4`** terpenuhi dan siap berlanjut ke **`P19.5`** (Middleware perangkat `EnsurePwaDevice`, Controller & Route `/api/v1/pwa-attendance/*` dan `/api/v1/payroll/locations|shifts|badges|devices|scan-events`).
