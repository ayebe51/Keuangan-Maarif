# PHASE 17 IMPLEMENTATION ROADMAP
## Modul Iuran Siswa & Integrasi BRI Smart Billing (BRIVA)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Acuan:** `AGENTS.md` §3–§4, [P17_0_BASELINE_REPORT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/P17_0_BASELINE_REPORT.md), [PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md), [PHASE_17_API_AND_RBAC_CONTRACT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_API_AND_RBAC_CONTRACT.md), [PHASE_17_VERIFICATION_MATRIX.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_VERIFICATION_MATRIX.md)

---

## Peta Subfase (`P17.0` → `P17.8`)

| Subfase | Fokus Utama | Deliverable & Exit Gate |
| :---: | :--- | :--- |
| **`P17.0`** *(Selesai — Read-Only)* | Baseline Audit, Forensik Excel & Arsitektur | `P17_0_BASELINE_REPORT.md`, `PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md`, `PHASE_17_API_AND_RBAC_CONTRACT.md`, `PHASE_17_IMPLEMENTATION_ROADMAP.md`, `PHASE_17_VERIFICATION_MATRIX.md`. Nol perubahan kode/DB/Git. |
| **`P17.1`** | Skema Database, Constraints & Seeder Tarif | Migrasi additive untuk `school_profiles`, `academic_years`, `school_student_enrollments`, perluasan `tariff_versions` (`affiliation_status`, `SD`), `tuition_billing_batches`, `tuition_billing_batch_items`, `tuition_import_batches`, `tuition_import_rows`, `briva_export_batches`, & PG immutability triggers (`school_student_enrollments` locked, `tuition_billing_batches` issued); migrasi diterapkan ke **SQLite + `maarif_keuangan` + `maarif_keuangan_test`**; `RbacSeeder` (`tuition.*`), `BillingTypeSeeder` (`IURAN_SISWA` + 14 tarif `MI/SD/MTS/SMP/MA/SMA/SMK × murni/afiliasi`). Laporan `P17_1_IMPLEMENTATION_REPORT.md`. |
| **`P17.2`** | Master Madrasah, Data Siswa & Staging Import | `SchoolProfileService`, perbaikan `InvoiceService::resolveSchoolLevel()`, perluasan `TariffService` & `TariffVersionDTO` (`affiliation_status` backward-compatible pada `createDraft`/`activate`/`resolveApplicableTariff`), `AcademicYearService`, `StudentEnrollmentService` (Maker-Checker), `TuitionImportService` (magic-byte check, deduplikasi master sekolah, sanitasi apostrof/spasi, deteksi `#REF!` & total mismatch, Zip-Bomb/Macro/XXE guard, tolak `RINCIAN MAKMUR`). Targeted tests + Pint + full regression + `P17_2_IMPLEMENTATION_REPORT.md`. |
| **`P17.3`** | Engine Batch Tagihan & Ekspor Upload BRIVA | `TuitionBillingBatchService` (idempoten, anti-double-billing, skip `ZERO_STUDENTS`, pewarisan `created_by` Maker ke `Receivable`, lock `fiscal_periods` pertama, Maker-Checker issue via `InvoiceService` & `JournalPostingService` `Dr 1210 / Cr 4100`, pembatalan draft/pending), `BrivaExportService` (`.xls` BIFF8 & `.xlsx` untuk `INVOICE` & `CUSTOMER`). Targeted tests + Pint + full regression + `P17_3_IMPLEMENTATION_REPORT.md`. |
| **`P17.4`** | Integrasi Pembayaran Multi-Bulan & Pencocokan BRIVA | Perluasan `ReceivableBankMatchingService` untuk nomor BRIVA & pencocokan FIFO N-bulan exact-sum (selisih/parsial/overpayment ke Review Queue / `2200` `UnappliedCash`), integrasi `PaymentAllocationEngine` & `ReceivableWaiverService`. Targeted tests + Pint + full regression + `P17_4_IMPLEMENTATION_REPORT.md`. |
| **`P17.5`** | API `/api/v1/tuition/*`, Rekap Matriks & Ekspor PDF/XLSX | Controller + FormRequest + `TuitionReportService` (matriks per jenjang/kecamatan, Murni vs Afiliasi, PDF per kecamatan, XLSX rekap), perluasan `ReportDrillDownService::drillReceivable()`, integrasi audit trail. Feature & RBAC tests (7+3 role) + Pint + full regression + `P17_5_IMPLEMENTATION_REPORT.md`. |
| **`P17.6`** | Frontend SPA Modul Iuran Siswa (`DESIGN.md`) | TypeScript types (`tuition.ts`), API client (`tuitionApi.ts`), `endpoints.ts`, `navigation.ts` & `router/index.ts`, halaman Vue 3 (`TuitionView.vue` + 4 panel terstruktur + Import Wizard), pembaruan `operationalRoles.spec.ts`, `useMoney()` BigInt, Maker-Checker UI guard, `vue-tsc` `0` error, Vitest unit/component tests, Vite build, dan RYUX `0 fail / 0 warn`. Laporan `P17_6_IMPLEMENTATION_REPORT.md`. |
| **`P17.7`** | Hardening Audit, Immutability & Regresi Menyeluruh | Verifikasi `maarif:verify-reports-juli-2026` (`0.00`), cek nol `(float)`/`(double)`/`floatval()`, cek 0 `R14/L3`, full backend & frontend test suite. Laporan `P17_7_IMPLEMENTATION_REPORT.md`. |
| **`P17.8`** | **Golden Gate Phase 17** | End-to-End Flow (`V-P17-01`..`16`), Adversarial Security Suite (cross-tenant IDOR, self-approve `SUPER_ADMIN`, tampered XLSX/CSV, double-billing race, overpayment tampering), Live PostgreSQL 16.11 Concurrency Tests (`maarif_keuangan_test` bersih pasca-test), Playwright E2E, `P17_8_GOLDEN_GATE_VERIFICATION_REPORT.md`, & `PHASE_17_FINAL_SIGN_OFF_REPORT.md`. |

---

## Aturan Eksekusi Wajib Setiap Subfase
1. **Dual PostgreSQL Sync:** Setiap migrasi baru di `P17.1` wajib dijalankan pada `maarif_keuangan` dan `maarif_keuangan_test`.
2. **Test Hygiene:** Setiap Feature test baru wajib memanggil `TenantContext::reset()` di `setUp()` dan `tearDown()`; setiap live PG test hanya boleh menyentuh `maarif_keuangan_test` dan wajib membersihkan seluruh data uji.
3. **Git Policy (`AGENTS.md` §4):** Commit dan push hanya dilakukan setelah instruksi eksplisit dari user dengan format granular konvensional dan jam kerja WIB.
