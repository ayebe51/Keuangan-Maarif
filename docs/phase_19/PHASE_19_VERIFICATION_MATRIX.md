# PHASE 19 VERIFICATION MATRIX
## Aplikasi Absensi Staff PWA — QR Code Kartu ID + Auto-Foto Kamera + Strict Geofencing
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Acuan:** [PHASE_19_DATA_MODEL_AND_ARCHITECTURE.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/PHASE_19_DATA_MODEL_AND_ARCHITECTURE.md), [PHASE_19_API_AND_RBAC_CONTRACT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/PHASE_19_API_AND_RBAC_CONTRACT.md), [PHASE_19_IMPLEMENTATION_ROADMAP.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/PHASE_19_IMPLEMENTATION_ROADMAP.md)

---

## Matriks Kriteria Penerimaan (`V-P19-01` s/d `V-P19-16`)

| ID Gate | Skenario & Invarian yang Diverifikasi | Metode Bukti | Subfase Target |
| :--- | :--- | :--- | :---: |
| **`V-P19-01`** | **Dual PostgreSQL 16.11 + SQLite Parity:** 6 tabel baru (`attendance_locations`, `attendance_shifts`, `staff_badges`, `attendance_devices`, `attendance_scan_challenges`, `attendance_scan_events`), ekstensi `chk_att_records_source` (`barcode_pwa`), partial unique badge, `DEC-002` checks, & trigger immutability `attendance_scan_events` identik di SQLite & kedua PG DB. | Migration & `check_pg_parity.php` | `P19.1` |
| **`V-P19-02`** | **Kartu ID QR HMAC & PDF Cetak Offline:** Penerbitan kartu QR mencabut kartu aktif lama, memverifikasi HMAC anti-tamper, dan menghasilkan PDF kartu ID valid (`%PDF-`) secara offline tanpa call eksternal. | Feature Test (`P192BadgeAndPdfTest`) | `P19.2` |
| **`V-P19-03`** | **Lokasi Koordinat & Perangkat `DEC-002`:** Pembuat setting lokasi `attendance_locations` maupun registrasi HP `attendance_devices` (`STAFF_KEUANGAN`/`SUPER_ADMIN`) ditolak saat approve sendiri (`403` + PG CHECK). Token perangkat hanya disimpan sebagai hash SHA-256. | Feature & Adversarial Test | `P19.3`, `P19.8` |
| **`V-P19-04`** | **Strict Geofencing Enforcement:** Scan tanpa GPS, scan dengan akurasi > `max_gps_accuracy_meters`, atau scan dengan koordinat di luar `radius_meters` lokasi aktif mutlak ditolak (`422`) dan dicatat ke `attendance_scan_events (rejected)`; scan di dalam radius diterima beserta pencatatan `distance_meters`. | Feature & Security Test | `P19.4`, `P19.8` |
| **`V-P19-05`** | **Evaluasi Waktu WIB (`Asia/Jakarta`) & Jam Lembur Manual:** Meski `APP_TIMEZONE = UTC`, scan pukul `07:25` WIB tercatat `hadir` (`0` menit telat), scan `07:55` WIB (shift `07:30 + 10m`) tercatat `terlambat` (`25` menit telat), dan scan pulang mengisi `check_out_at` tanpa mengubah `overtime_hours` (`0.00`). | Feature Test (`Carbon::setTestNow`) | `P19.4` |
| **`V-P19-06`** | **Anti-Buddy-Punch (`personal_pwa`) & Cooldown:** HP milik Staff A ditolak (`403`) memindai kartu QR milik Staff B; scan berulang dalam jeda cooldown ditolak aman dan tercatat di log. | Feature & Security Test | `P19.4`, `P19.8` |
| **`V-P19-07`** | **Anti-Replay Challenge Nonce & Snapshot Hash:** Pemakaian ulang `challenge_nonce` atau pengiriman `snapshot_sha256` yang sama persis dengan scan sebelumnya ditolak (`422`/`409`). | Security & Adversarial Test | `P19.4`, `P19.8` |
| **`V-P19-08`** | **Validasi Foto Selfie Aman (`MFA Evidence`):** Upload berkas non-gambar/ekstensi palsu/di atas batas ukuran ditolak (`422`); file foto tersimpan di disk private (bukan `public/`) & hanya dapat diakses tenant berwenang. | Security Upload Test | `P19.4`, `P19.8` |
| **`V-P19-09`** | **Immutability Periode & Log Scan:** Scan saat periode absensi belum terbuka / sudah `approved` / `locked` mutlak ditolak; `UPDATE`/`DELETE` langsung pada `attendance_scan_events` ditolak trigger PG `SQLSTATE P0001`. | PG Trigger & Feature Test | `P19.1`, `P19.4` |
| **`V-P19-10`** | **Isolasi Role `STAFF_ABSENSI`:** Role `STAFF_ABSENSI` dapat scan & melihat riwayat pribadinya, namun mendapat `403` pada seluruh endpoint keuangan, jurnal, bank, laporan, & data pegawai lain. | RBAC Adversarial Test | `P19.5`, `P19.8` |
| **`V-P19-11`** | **Integrasi End-to-End ke Honor Phase 18:** Rekap `hadir` & `terlambat` hasil scan PWA otomatis dihitung oleh `PayrollCalculationService` (`BCMath`) & diposting ke `JournalPostingService` (`Dr 5110 / Cr 2300`) tanpa cast `(float)` di layanan moneter. | Integration Test (`P19.5`) & Static Scan | `P19.5`, `P19.7` |
| **`V-P19-12`** | **Konkurensi PostgreSQL 16.11:** Dua request scan paralel simultan untuk staff & tanggal yang sama diserialisasi `FOR UPDATE` (0 duplikasi baris `attendance_records` maupun 2 check-in valid). | Live PG Concurrency Test | `P19.8` |
| **`V-P19-13`** | **PWA Shell & Caching Hygiene + SPA Quality:** Manifest valid, Service Worker *static-shell only* (0 cache `/api/v1/*` & foto), UI setting koordinat (*Ambil Koordinat Saya*) bekerja, lulus `vue-tsc`, Vitest (`operationalRoles.spec.ts` `NAV_ITEMS=14`), Vite build, dan RYUX `0 fail / 0 warn`. | Frontend CI & RYUX Audit | `P19.6`, `P19.7` |
| **`V-P19-14`** | **Playwright Live E2E (`/pwa-absensi` & `/payroll`):** Simulasi geolokasi luar radius (ditolak UI/API) → dalam radius + mock camera QR & selfie (diterima) → tampil di tabel absensi & foto log `/payroll`, `0` console/page/5xx error. | Playwright E2E Spec | `P19.8` |
| **`V-P19-15`** | **Golden Baseline Juli 2026 & Dual PG Hygiene:** `maarif:verify-reports-juli-2026` tetap `all_gates_passed: true` (`0.00`), `r14_l3_clean: true`, dan `maarif_keuangan_test` bersih (`orgs=1`). | Golden Gate CLI & `check_pg_parity.php` | `P19.7`, `P19.8` |
| **`V-P19-16`** | **Full Test Suite Zero Regression:** Seluruh suite backend (Phase 1–18 + Phase 19) & frontend lulus 100% serta Pint PSR-12 `passed` pada seluruh file terdampak. | Full Suite + Pint | `P19.8` |
