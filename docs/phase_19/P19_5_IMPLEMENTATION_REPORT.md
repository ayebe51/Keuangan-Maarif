# P19.5 IMPLEMENTATION REPORT — API `/api/v1/pwa-attendance/*`, CONTROLLER & INTEGRASI HONOR PHASE 18
## Phase 19 — Aplikasi Absensi Staff PWA (QR Code Kartu ID + Auto-Foto Kamera + Strict Geofencing)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Subfase:** `P19.5` (`V-P19-10`, `V-P19-11`)  
**Status:** **`PASS`**  
**Tanggal:** 2026-12-17  
**Acuan:** [PHASE_19_API_AND_RBAC_CONTRACT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/PHASE_19_API_AND_RBAC_CONTRACT.md), [PHASE_19_IMPLEMENTATION_ROADMAP.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/PHASE_19_IMPLEMENTATION_ROADMAP.md)

---

## 1. Ringkasan Eksekusi `P19.5`

Subfase **`P19.5`** mengimplementasikan seluruh lapisan HTTP API & otorisasi Phase 19:
- **Middleware `EnsurePwaDevice` (`pwa.device`):** Memverifikasi header `X-Device-Token`, mencocokkan hash SHA-256 pada perangkat `active` per tenant (`401` jika token kosong, `403` jika token tidak valid/dicabut).
- **2 Controller API (`22` endpoint):**
  - [PayrollDeviceAndLocationController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/PayrollDeviceAndLocationController.php): Lokasi koordinat (`locations` + submit/approve `DEC-002`/reject/deactivate), shift WIB (`shifts`), kartu QR & PDF cetak (`badges` + `issue`/`revoke`/`card-pdf`), perangkat PWA (`devices` + approve `DEC-002` token satu kali/reject/revoke), serta audit feed scan & streaming aman foto selfie private (`scan-events/{id}/snapshot`).
  - [PwaAttendanceController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/PwaAttendanceController.php): `/api/v1/pwa-attendance/context`, `/challenge`, `/scan` (`throttle:batch-mutation`), dan `/my-history`.
- **Exception HTTP Mapping:** `UnauthorizedAttendanceScanException` (`403`) terdaftar pada [HandlesPayrollExceptions.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/Concerns/HandlesPayrollExceptions.php) & [bootstrap/app.php](file:///d:/apss-source/Keuangan%20maarif/backend/bootstrap/app.php).

---

## 2. Daftar Perubahan File

| Kategori | File | Ringkasan Perubahan |
| :--- | :--- | :--- |
| **Middleware** | [EnsurePwaDevice.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Middleware/EnsurePwaDevice.php) | Autentikasi `X-Device-Token` berbasis SHA-256 & tenant-isolated |
| **Controllers (2)** | [PayrollDeviceAndLocationController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/PayrollDeviceAndLocationController.php), [PwaAttendanceController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/PwaAttendanceController.php) | 18 endpoint manajemen + 4 endpoint PWA scanner |
| **Exceptions & Routes** | [HandlesPayrollExceptions.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/Concerns/HandlesPayrollExceptions.php), [bootstrap/app.php](file:///d:/apss-source/Keuangan%20maarif/backend/bootstrap/app.php), [routes/api.php](file:///d:/apss-source/Keuangan%20maarif/backend/routes/api.php) | Registrasi alias `pwa.device`, HTTP 403 `UnauthorizedAttendanceScanException`, & route `/payroll/*` + `/pwa-attendance/*` |
| **Feature Test** | [P195PwaAttendanceApiAndPayrollIntegrationTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P195PwaAttendanceApiAndPayrollIntegrationTest.php) | Uji end-to-end (`58` assertions): isolasi `STAFF_ABSENSI`, read-only `AUDITOR`, penolakan luar radius (`422`), scan `hadir` & `terlambat 20m` (`201`), streaming snapshot, kalkulasi honor `1.090.000,00`, jurnal `Dr 5110 / Cr 2300`, hingga self-service slip PDF |

---

## 3. Bukti Verifikasi & Kualitas

| Gate / Verifikasi | Hasil Terukur |
| :--- | :--- |
| **Targeted Test (`P195PwaAttendanceApiAndPayrollIntegrationTest`)** | **`PASS` — `1/1` test (`58` assertions, `2.79s`)** |
| **Full Backend Suite Run (`task-2059`) & Cleanup Re-Verify (`task-2075`)** | `935/936` PASS pada run pertama (`P157RestoreDrillTest` sempat menemui backend superuser PG saat cleanup meski `all_checks_passed: true`); `maarif_drill_*` dibersihkan (`drill_dbs=0`) dan `P157RestoreDrillTest` **`PASS` `2/2` (`45` assertions, `9.84s`)** saat diuji ulang |
| **Laravel Pint PSR-12** | **`PASS`** (`{"tool":"pint","result":"passed"}`) |
| **Zero-Float Scan** | `0` kemunculan `(float)` / `(double)` / `floatval()` |

---

## 4. Verdict `P19.5`

**`PASS`** — Seluruh gerbang **`P19.5` (`V-P19-10`, `V-P19-11`)** terpenuhi dan siap berlanjut ke **`P19.6`** (PWA Shell, `jsqr` & layar mobile `/pwa-absensi`).
