# P17.5 IMPLEMENTATION REPORT — MATRIKS LAPORAN IURAN SISWA, EKSPOR PDF/XLSX & API `/api/v1/tuition/*`
## Phase 17 — Modul Iuran Siswa & Integrasi BRI Smart Billing (BRIVA)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Subfase:** `P17.5` (`V-P17-10`, `V-P17-11`)  
**Status:** **`PASS`**  
**Tanggal:** 2026-12-16  
**Acuan:** [PHASE_17_API_AND_RBAC_CONTRACT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_API_AND_RBAC_CONTRACT.md), [PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md), [PHASE_17_VERIFICATION_MATRIX.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_VERIFICATION_MATRIX.md)

---

## 1. Ringkasan Eksekusi `P17.5`

Subfase **`P17.5`** melengkapi layer pelaporan matriks Iuran Siswa berbasis subledger kanonikal (`receivable_ledger_entries`) beserta ekspor resmi PDF/XLSX per Kecamatan maupun per Jenjang, dan mengekspos seluruh **26 endpoint REST `/api/v1/tuition/*`** dengan otorisasi fail-closed (`tuition.*`, `receivable.allocate`, `report.view`, `report.export`) serta isolasi tenant ketat (`ResolveTenantMiddleware`).

---

## 2. Daftar Perubahan File

| Kategori | File | Ringkasan Perubahan |
| :--- | :--- | :--- |
| **Report Service** | [TuitionMatrixReportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/TuitionMatrixReportService.php) | Rekonstruksi matriks bulanan/tahunan (`billed`, `paid`, `waived`, `outstanding`, `collection_rate_pct`) langsung dari `receivables` & `receivable_ledger_entries` (BCMath murni, 0 formula bergeser/`#REF!`), agregasi per Jenjang, per Kecamatan, dan komparasi **Murni vs Afiliasi**, *tie-out* `discrepancy = "0.00"`, serta ekspor XLSX & PDF menggunakan `ExcelReportExporter` dan `PdfReportExporter` dengan audit log `REPORT_EXPORTED` |
| **API Exception Trait** | [HandlesTuitionExceptions.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/Concerns/HandlesTuitionExceptions.php) | Pemetaan tunggal terpusat exception domain Phase 17 ke HTTP status kanonikal (`403`, `404`, `409`, `422`) |
| **API Controllers (5)** | [TuitionMasterController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionMasterController.php), [TuitionEnrollmentController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionEnrollmentController.php), [TuitionImportController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionImportController.php), [TuitionBillingController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionBillingController.php), [TuitionPaymentAndReportController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionPaymentAndReportController.php) | Handler REST untuk Master Madrasah & Tahun Pelajaran, Data Siswa (draft/submit/approve/bulk-approve), Staging Import Excel/CSV, Batch Tagihan & Unduh BRIVA `.xls`/`.xlsx`, Pelunasan Multi-Bulan, dan Laporan Matriks + Ekspor PDF/XLSX |
| **API Routing** | [api.php](file:///d:/apss-source/Keuangan%20maarif/backend/routes/api.php) | Registrasi **26 route** di bawah `/api/v1/tuition/*` lengkap dengan `auth:sanctum`, `tenant.require`, serta rate limiter `throttle:bank-import`, `throttle:batch-mutation`, dan `throttle:report-export` |
| **Feature & RBAC Tests** | [P175TuitionMatrixReportAndApiTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P175TuitionMatrixReportAndApiTest.php) | Pengujian end-to-end `V-P17-10` dan `V-P17-11`: matriks Murni vs Afiliasi & per Kecamatan, unduh BRIVA `.xls`/`.xlsx`, ekspor matriks PDF/XLSX, staging import & blokir `RINCIAN MAKMUR`, serta uji RBAC seluruh role kanonis + operasional dan isolasi lintas tenant |

---

## 3. Bukti Verifikasi & Kualitas

| Gate / Verifikasi | Hasil Terukur |
| :--- | :--- |
| **Laravel Pint PSR-12** | **PASS** (`{"tool":"pint","result":"passed"}`) |
| **Route Verification (`php artisan route:list --path=api/v1/tuition`)** | **26 routes** terdaftar valid (`200`/aktif) |
| **Targeted P17.5 Suite (`P175TuitionMatrixReportAndApiTest`)** | **PASS** — **`3/3` tests (`104` assertions)** (`6.041 ms`) |
| **Full Backend PHPUnit Regression (`php artisan test`)** | **PASS** — **`902/902` tests (`7.215` assertions)**, `0` failed, `0` errors, `0` skipped (`961.068 ms`) |
| **RBAC & SoD Matrix (`V-P17-11`)** | `REPORT_VIEWER` & `AUDITOR` -> `GET 200`, seluruh mutasi `403`; `STAFF_KEUANGAN` -> `approve 403`; `RECONCILER` -> `/tuition/schools 403`; `SUPER_ADMIN` self-approve -> `422 MAKER_CHECKER_SELF_APPROVAL`; cross-tenant non-superadmin -> `403` |
| **Zero Float Cast & R14/L3 Scan** | `0` kemunculan `(float)`, `(double)`, `floatval(`, maupun `RINCIAN MAKMUR` pada service/controller baru |
| **Golden Baseline Juli 2026 & Dual-PG** | `all_gates_passed: true`, `unexplained_discrepancy: "0.00"`; `maarif_keuangan` & `maarif_keuangan_test` sinkron (`PostgreSQL 16.11`, `64` tabel) |

---

## 4. Verdict `P17.5`

**`PASS`** — Seluruh gerbang **`P17.5` (`V-P17-10`–`V-P17-11`)** lulus penuh dan siap berlanjut ke **`P17.6`** (Frontend SPA Vue 3 + TypeScript + `useMoney` BigInt + Tailwind CSS + RYUX Scan).
