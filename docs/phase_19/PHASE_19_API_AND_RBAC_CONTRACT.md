# PHASE 19 API & RBAC CONTRACT
## Endpoint Lokasi Koordinat, Kartu QR, Perangkat PWA & Scan Absensi (`DEC-002`)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Acuan:** [PHASE_19_DATA_MODEL_AND_ARCHITECTURE.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/PHASE_19_DATA_MODEL_AND_ARCHITECTURE.md), `RbacSeeder.php`, `routes/api.php`

---

## 1. Permission & Role (`55 → 57` Permissions + `STAFF_ABSENSI`)

| Permission / Role | Cakupan Aksi |
| :--- | :--- |
| **`payroll.pwa_scan`** | Meminta challenge nonce, mengirim event scan QR + selfie + GPS dari PWA Scanner, melihat status lokasi/shift aktif & riwayat absensi pribadi |
| **`payroll.manage_devices`** | Mengelola draft lokasi koordinat (`attendance_locations`), shift jam kerja WIB, penerbitan/pencabutan Kartu ID QR (`staff_badges`), & registrasi perangkat HP PWA (`attendance_devices`) |
| **`STAFF_ABSENSI`** *(Role Minimal Baru)* | Khusus staff lapangan/kantor pemegang HP PWA: **hanya** memiliki `payroll.pwa_scan` (+ akses `my-slips` pribadinya bila `user_id` terhubung). Diblokir mutlak (`403`) dari keuangan, jurnal, bank, piutang, dana, laporan, & manajemen master. |

Distribusi pada role eksisting:
- **`STAFF_KEUANGAN` (Maker):** mendapat tambahan `payroll.manage_devices` + `payroll.pwa_scan` (tidak bisa mengesahkan lokasi/perangkatnya sendiri per `DEC-002`).
- **`SEKRETARIS` (Primary Checker):** mendapat `payroll.manage_devices` + `payroll.pwa_scan` serta wewenang `payroll.approve` untuk mengesahkan lokasi koordinat & perangkat HP.
- **`KETUA` (Backup Checker):** menyetujui lokasi/perangkat via `payroll.approve` dan memantau log scan/foto via `payroll.view`.
- **`REPORT_VIEWER` & `AUDITOR`:** tetap **mutlak read-only** (`payroll.view`, `payroll.export`).

---

## 2. Daftar Endpoint Phase 19

### 2.1 Master Lokasi Koordinat, Shift, Kartu ID QR, Perangkat & Audit Log (`16` Endpoints)
| Method & Path | Permission | Fungsi |
| :--- | :--- | :--- |
| `GET /api/v1/payroll/locations` | `payroll.view` | Daftar lokasi kantor beserta koordinat, radius meter, & status approval |
| `POST /api/v1/payroll/locations` | `payroll.manage_devices` | Tambah / perbarui draft koordinat lokasi absensi (`latitude`, `longitude`, `radius_meters`, `submit`) |
| `POST /api/v1/payroll/locations/{locationId}/approve` | `payroll.approve` | Sahkan lokasi koordinat aktif (`DEC-002`: `approved_by !== created_by`) |
| `POST /api/v1/payroll/locations/{locationId}/deactivate` | `payroll.manage_devices` | Nonaktifkan lokasi lama |
| `GET /api/v1/payroll/shifts` | `payroll.view` | Daftar shift jam kerja WIB |
| `POST /api/v1/payroll/shifts` | `payroll.manage_devices` | Tambah / perbarui aturan shift WIB |
| `GET /api/v1/payroll/badges` | `payroll.view` | Daftar Kartu QR aktif/dicabut per staff |
| `POST /api/v1/payroll/badges/issue` | `payroll.manage_devices` | Terbitkan Kartu QR bertanda tangan HMAC (otomatis mencabut kartu lama) |
| `POST /api/v1/payroll/badges/{badgeId}/revoke` | `payroll.manage_devices` | Cabut kartu ID hilang/rusak |
| `GET /api/v1/payroll/badges/{badgeId}/card-pdf` | `payroll.export` | Unduh PDF Kartu ID QR siap cetak |
| `GET /api/v1/payroll/devices` | `payroll.view` | Daftar perangkat HP PWA / Kiosk terdaftar |
| `POST /api/v1/payroll/devices` | `payroll.manage_devices` | Daftarkan HP staff (`personal_pwa`) atau tablet (`office_kiosk`) |
| `POST /api/v1/payroll/devices/{deviceId}/approve` | `payroll.approve` | Sahkan perangkat (`DEC-002`) & tampilkan `device_token` satu kali |
| `POST /api/v1/payroll/devices/{deviceId}/revoke` | `payroll.manage_devices` | Cabut token perangkat hilang |
| `GET /api/v1/payroll/scan-events` | `payroll.view` | Daftar audit log scan beserta jarak meter, lokasi, status check-in/out, & alasan penolakan |
| `GET /api/v1/payroll/scan-events/{eventId}/snapshot` | `payroll.view` | Streaming aman foto selfie dari disk private (tenant-isolated) |

### 2.2 Operasional PWA Scanner HP Staff (`4` Endpoints)
| Method & Path | Auth & Keamanan | Fungsi |
| :--- | :--- | :--- |
| `GET /api/v1/pwa-attendance/context` | `payroll.pwa_scan` (+ `X-Device-Token` opsional untuk cek pairing) | Info shift WIB, titik lokasi & radius sah yang harus dicapai, status pairing HP, dan status kehadiran hari ini |
| `POST /api/v1/pwa-attendance/challenge` | `payroll.pwa_scan` + `X-Device-Token` | Terbitkan challenge nonce 1x pakai (berlaku 90 detik) sebelum mengirim scan + foto |
| `POST /api/v1/pwa-attendance/scan` | `payroll.pwa_scan` + `X-Device-Token` (`throttle:batch-mutation`) | Verifikasi `challenge_nonce`, validasi lokasi GPS (`latitude`, `longitude`, `gps_accuracy_meters`) terhadap `attendance_locations`, validasi HMAC QR, validasi selfie live, lalu catat Check-In (`hadir`/`terlambat`) atau Check-Out |
| `GET /api/v1/pwa-attendance/my-history` | `payroll.pwa_scan` | Riwayat absensi & status verifikasi milik staff login saja |

---

## 3. Rancangan Antarmuka Frontend & PWA (`DESIGN.md`)

1. **PWA Installable (`manifest.webmanifest` + Service Worker Minimal):**
   - Mendukung **"Tambahkan ke Layar Utama"** di HP Android/iOS (`display: standalone`), hanya men-*cache* aset UI shell (0 caching `/api/v1/*`, token Sanctum, `X-Device-Token`, maupun foto snapshot).
2. **Halaman Mobile-First `/pwa-absensi` (`PwaAttendanceScannerView.vue`):**
   - Menampilkan jam WIB *real-time*, status lokasi GPS saat ini vs titik lokasi & radius sah kantor (*mis. "Di dalam radius Kantor PCNU (24 m dari maks 100 m)"* / peringatan merah jika masih di luar radius), tombol **Mulai Scan QR Kartu ID**, kamera belakang (`jsqr`) → *stop track* → **auto-foto kamera depan** (`MediaStream` live, **tanpa picker galeri**), lalu kartu konfirmasi Check-In / Check-Out instan.
   - Menyediakan halaman/drawer pairing satu kali untuk memasukkan `device_token` ke penyimpanan aman lokal HP (`localStorage` terikat ke akun/perangkat).
3. **Sub-tab Manajemen di `/payroll` (`PayrollPwaAdminPanel.vue`):**
   - **Lokasi & Koordinat Absensi:** Form tambah/edit koordinat lokasi dengan **tombol *"Ambil Koordinat Saya Sekarang"*** (`navigator.geolocation`) + input manual `latitude`/`longitude`/`radius_meters`/`max_gps_accuracy_meters` + tombol Approval `DEC-002`.
   - **Shift WIB, Kartu ID QR & Cetak PDF Kartu.**
   - **Perangkat HP PWA (`DEC-002`)** beserta modal *pairing token* sekali tampil.
   - **Log Audit Scan & Preview Foto Selfie** (menampilkan waktu WIB, jarak meter GPS, flag lokasi, status `accepted`/`rejected`, & foto bukti).
