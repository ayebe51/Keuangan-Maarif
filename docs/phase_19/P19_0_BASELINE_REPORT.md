# P19.0 BASELINE AUDIT REPORT
## Audit Kesiapan Sistem Pasca Phase 18 (`939ef2d`) — Menuju Phase 19 (PWA QR Attendance + Selfie MFA + Strict Geofencing)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Tanggal Audit:** 2026-12-17  
**Status Fase:** `P19.0` — **STRICTLY READ-ONLY Planning & Architecture Gate (Updated)**  
**Keputusan Pengguna Terkunci:**
- **Metode MFA (`OD-P19-01`):** Scan **QR Code Kartu ID** **tanpa PIN** + **Auto-Foto Kamera** (*liveness selfie* otomatis dari kamera depan HP).
- **Perangkat Scanner (`OD-P19-02`):** **PWA Scanner di HP masing-masing staff** (`/pwa-absensi`, mendukung instalasi ke Home Screen; tetap kompatibel dengan mode opsional tablet lobi `office_kiosk`).
- **Format Kartu ID (`OD-P19-03`):** **QR Code** bertanda tangan HMAC-SHA256 (PDF Kartu ID siap cetak).
- **Aturan Jam Kerja (`OD-P19-04`):** Scan hanya mencatat **Check-In & Check-Out** dan **menghitung otomatis status `terlambat` + `late_minutes`** dalam zona waktu **`Asia/Jakarta` (WIB)**; **jam lembur (`overtime_hours`) tetap diinput manual** di Phase 18.
- **Lokasi & Geofencing (`OD-P19-05` — Wajib Ketat):** Scan QR **wajib berada di dalam radius koordinat lokasi kantor yang telah disetel & disahkan** (`attendance_locations` dengan UI pengaturan koordinat latitude/longitude/radius + *"Ambil Koordinat Saya"*). Scan tanpa GPS, akurasi terlalu rendah, atau di luar radius **ditolak server**.

---

## 1. Kondisi Baseline Aktual Pasca Phase 18

| Komponen | Kondisi Terobservasi | Sumber |
| :--- | :--- | :--- |
| **Git HEAD** | `main` @ `939ef2d`, bersih & tersinkronisasi penuh ke `origin/main` | `git log -n 1` |
| **Dual PostgreSQL 16.11 Parity** | `maarif_keuangan` & `maarif_keuangan_test` identik: `76` tabel, `64` migrations, `14` enabled triggers, `176` CHECK constraints, `1` org | `check_pg_parity.php` |
| **Backend & Frontend Suites** | Backend `920/920` PASS (`7,453` assertions); Frontend Vitest `14/14` files (`49/49` tests PASS); Playwright E2E PASS | Verifikasi P18.8 |
| **Timezone Aplikasi (`config/app.php`)** | Masih diset `'timezone' => 'UTC'` | [app.php](file:///d:/apss-source/Keuangan%20maarif/backend/config/app.php#L68) |
| **Tabel Absensi Phase 18** | `attendance_records` sudah memiliki `check_in_at`, `check_out_at`, `late_minutes`, `overtime_hours`, `evidence_path`, & `import_source` (`chk_att_records_source` saat ini: `manual`, `import_csv`, `import_xlsx`, `machine_sync`) | [2026_12_16_100100_create_attendance_tables_for_p181.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_16_100100_create_attendance_tables_for_p181.php) |
| **Permission & Navigasi Saat Ini** | `55` permission kanonis (`Permission::ALL_PERMISSIONS`) dengan asersi exact `assertCount(55)` di `P181PayrollSchemaAndSeederTest`; `13` menu di `NAV_ITEMS` (`operationalRoles.spec.ts`) | [Permission.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Organization/Models/Permission.php), [navigation.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/router/navigation.ts) |
| **Dependensi QR Code** | Belum ada encoder/decoder QR di [composer.json](file:///d:/apss-source/Keuangan%20maarif/backend/composer.json) / [package.json](file:///d:/apss-source/Keuangan%20maarif/frontend/package.json); direncanakan `chillerlan/php-qrcode` (backend) & `jsqr` (frontend) agar 100% offline | `composer.json`, `package.json` |
| **Golden Baseline Juli 2026** | `all_gates_passed: true`, `unexplained_discrepancy: "0.00"`, `r14_l3_clean: true` | `maarif:verify-reports-juli-2026` |

---

## 2. Hasil Analisa Forensik Celah & Risiko Keamanan yang Ditemukan di `P19.0`

| No | Temuan Celah / Risiko | Mitigasi Wajib dalam Desain Phase 19 |
| :---: | :--- | :--- |
| **1** | **Risiko Pemalsuan Lokasi oleh Maker (`Geo-Tampering`)** | Jika titik koordinat kantor bisa langsung diaktifkan sepihak, admin/maker bisa memindahkan titik koordinat sementara ke lokasi lain. **Mitigasi:** Tabel khusus **`attendance_locations`** memakai **Maker-Checker `DEC-002`** (`created_by <> approved_by` via service + PostgreSQL CHECK) untuk mengesahkan koordinat & radius baru. |
| **2** | **Risiko Replay Scan / Upload Foto Galeri / Spoof GPS Kasar** | Tanpa challenge sekali pakai dan pemeriksaan hash foto, request HTTP scan lama bisa diulang (*replay*) atau user mengunggah foto selfie lama dari galeri. **Mitigasi:** (a) Endpoint **`POST /api/v1/pwa-attendance/challenge`** menerbitkan `nonce` berumur `90` detik (1x pakai); (b) PWA mengambil frame langsung dari `MediaStream` kamera live (tanpa `<input type="file">`); (c) backend menolak `snapshot_sha256` yang pernah dipakai sebelumnya oleh staff sama; (d) backend menolak GPS berakurasi kasar (`gps_accuracy_meters > max_gps_accuracy_meters`, mis. > `150` m) atau bernilai `0` konstan. |
| **3** | **Evaluasi Keterlambatan vs Timezone `UTC`** | Karena `config/app.php` bertipe `UTC`, `07:30 WIB` bila dibandingkan mentah terhadap jam UTC akan meleset 7 jam. **Mitigasi:** Seluruh komparasi shift mengonversi waktu server ke `attendance_shifts.timezone` (`Asia/Jakarta`) sebelum membandingkan jam masuk & menghitung `late_minutes`. |
| **4** | **Periode Absensi Belum Dibuka pada Tanggal Scan** | Karena `attendance_periods` mendukung tanggal cut-off fleksibel (`OD-P18-03`), sistem tidak boleh diam-diam membuat periode acak bila periode bulan berjalan belum dibuka atau sudah dikunci. **Mitigasi:** Server memeriksa `attendance_periods` dengan `start_date <= tanggal_WIB <= end_date` dan `status = 'open'`; bila tidak ditemukan / sudah `approved`/`locked`, scan ditolak jelas (`422`) dan dicatat ke log `attendance_scan_events`. |
| **5** | **Konflik Kamera Belakang ↔ Kamera Depan di HP PWA** | Pada Android Chrome & iOS Safari, membuka kamera depan saat kamera belakang masih aktif gagal di OS tertentu. **Mitigasi:** Controller UI wajib memanggil `stream.getTracks().forEach(t => t.stop())` setelah QR terdekode, jeda singkat, lalu membuka `{ facingMode: 'user' }` (dengan fallback tombol konfirmasi 1-ketuk bila browser mobile meminta *user gesture*). |
| **6** | **Asersi Eksak Baseline `P18.1` & Frontend Nav Test** | Penambahan permission `55 → 57` dan menu `13 → 14` akan menyentuh asersi eksak pada [P181PayrollSchemaAndSeederTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P181PayrollSchemaAndSeederTest.php) (`assertCount(55)`) dan [operationalRoles.spec.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/tests/unit/operationalRoles.spec.ts). **Mitigasi:** Perbarui batas minimal `>= 55` di `P181` saat `P19.1` dan uji tepat `57` di `P19.1` serta `14` menu di `P19.7`. |
| **7** | **Kebijakan Zero-Float vs Perhitungan Jarak Haversine** | Aturan proyek melarang `(float)` di layanan domain moneter. **Mitigasi:** Pisahkan kalkulasi jarak koordinat GPS non-moneter dalam utilitas khusus `GeofenceCalculator` yang sepenuhnya terpisah dari `Money`, `BCMath`, dan seluruh layanan akuntansi/payroll (`0` float tetap berlaku mutlak pada nominal rupiah, tarif, lembur, & laporan). |
