# WAVE 1 — READ-ONLY ROADMAP VALIDATION & IMPLEMENTATION PLAN
## Repository Assessment | P21 Dependency Validation | Master Data & Catalog Readiness | Accounting Core Impact | Sequencing

- **Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap (`ayebe51/Keuangan-Maarif`)
- **Stage:** Post-Wave 0 / Wave 1 Architecture Validation & Implementation Planning (`P1-01`, `P1-02`, `P1-03`)
- **Audit Mode:** **`STRICT READ-ONLY — NO IMPLEMENTATION AUTHORIZED`** (`0` edits to source, tests, migrations, schema, configs, or DB)
- **Auditor Role:** Independent Technical Architect & Product Planning Analyst
- **Audit Date:** 30 Desember 2026
- **Actual Repository HEAD:** `main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309` (`22` granular Wave 0 commits pushed after reference `cce7a1c`; `73` migrations)
- **Recommendation:** **`READY WITH PRODUCT OWNER DECISIONS`** *(Arsitektur & sequencing Wave 1 terbukti valid di atas fondasi Wave 0, dengan `5` keputusan Product Owner pemblokir desain yang harus ditetapkan sebelum otorisasi coding `P1-01`/`P1-02`/`P1-03`)*

---

## 1. Executive Summary

Validasi teknis menyeluruh dalam mode **STRICT READ-ONLY** terhadap codebase aktual (`main @ 3c97ef9`), dokumentasi [`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md), dan roadmap [`07_RECOMMENDED_DEVELOPMENT_ROADMAP.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/07_RECOMMENDED_DEVELOPMENT_ROADMAP.md) membuktikan bahwa arah **Wave 1 (`P1-01`, `P1-02`, `P1-03`) valid secara strategis dan arsitektural**, namun **tidak dapat langsung dieksekusi mentah-mentah tanpa perbaikan celah prasyarat pada skema & kontrak yang ditemukan langsung di source code aktual**:

1. **`P1-01` (Master Terpadu Madrasah & Tahun Ajaran) — `PARTIALLY AVAILABLE`:**
   - **Yang Sudah Ada & Kuat:** Di level database, **tidak ada tabel ganda Madrasah** — `counterparties` (`role = 'school'`) dan `school_profiles` (`uk_school_profiles_org_cp` 1-to-1) sudah tersambung rapi bersama `counterparty_aliases` dan `academic_years` (`P17.1`).
   - **Gap Aktual:** Duplikasi berada pada **lapisan API & UI** (pengguna harus membuka `/master-data` Tab 3 untuk `Counterparty`/Alias/NPWP dan `/tuition` Tab 4 untuk `SchoolProfile`/BRIVA/`AcademicYear`). Belum ada tabel Master Penerima Alokasi (*Beneficiary*, saat ini masih teks bebas pada `allocation_policy_rules`), belum ada kolom NPSN/identifier nasional resmi bila dibutuhkan, `academic_years` belum bertaut ke `allocation_policies.academic_year` (masih string), dan modul UI Madrasah tidak menampilkan/mengelola `npwp` maupun `aliases` secara terpadu.
   - **Kesiapan DB Live:** Isi baris `school_profiles` / `academic_years` pada `maarif_keuangan` berstatus `NOT VERIFIED` pada audit read-only ini (karena larangan akses DB pada Section 2.3; inventaris sebelumnya mencatat `0` baris).

2. **`P1-02` (Katalog Produk & Tarif Multi-Unit / Grade-Band) — `PARTIALLY AVAILABLE` / `MISSING` (Catalog & Grade-Band):**
   - **Yang Sudah Ada:** `programs`, `billing_types`, `tariff_versions` (+ `affiliation_status` dari `P17.1`), `TariffService` (4-tier deterministic resolver + Maker-Checker + anti-overlap), dan snapshot harga immutable di `invoice_items`.
   - **Gap Kritis:** Tidak ada entitas **Produk/Item Katalog**, **Satuan (Unit: `siswa`, `eksemplar`, `meter`, `gulung`, `lembar`, `dokumen`, `madrasah`)**, **Grade-Band** (`I–III` vs `IV–VI`), **Varian Paket**, maupun **Price Build-Up** (`SUM(komponen) = Harga Paket`). Di UI, `BillingTypesAndTariffsPanel.vue` bahkan belum mengirim `affiliation_status`, belum mendukung Edit/History tarif, dan `ReceivableInvoicesPanel.vue` masih men-hardcode `Rp 250.000` tanpa memanggil `GET /tariffs/resolve`.
   - **Temuan Keamanan Source Code (`InvoiceService::updateDraft`):** `updateDraft()` (`InvoiceService.php:203-233`) belum memvalidasi kepemilikan `organization_id` untuk `billing_type_id` dan explicit `tariff_version_id` pada baris item (berbeda dari `createDraft()` yang sudah memverifikasinya), dan `TariffVersion.php` belum menggunakan trait `BelongsToTenant`. Wajib ditutup dalam `P1-02`.

3. **`P1-03` (General Program Billing & Cetak Faktur PDF) — `PARTIALLY AVAILABLE` (Batch) & `MISSING` (PDF Invoice):**
   - **Yang Sudah Ada & Harus Di-Reuse:** `TuitionBillingBatchService` + `InvoiceService` sudah terbukti aman terhadap **Single Accounting Core** — **`TuitionBillingBatchService::approveAndIssue()` tidak menulis jurnal langsung**, melainkan mengunci `FiscalPeriod` → `Batch` → `Enrollment` lalu menjalankan `InvoiceService::createDraft -> submit -> approve -> issue` melalui `JournalPostingService` (`Dr 1210 / Cr target_account_id`) dengan Maker-Checker (`DEC-002`) dan `journal_entry_sources`. Stack PDF **`barryvdh/laravel-dompdf ^3.1`** + QR **`chillerlan/php-qrcode ^6.0`** sudah tersedia dan terpasang pada `PdfReportExporter` & `PayrollSlipPdfService`.
   - **Blocker Teknis Utama dalam Codebase Aktual:**
     - `TuitionBillingBatchService` meng-hardcode `code = 'IURAN_SISWA'` (`line 548`).
     - Tabel `tuition_billing_batch_items` memaksa **`enrollment_id` NOT NULL FK** ke `school_student_enrollments` dan CHECK `computed_amount = student_count * unit_tariff`, sehingga program berbasis pesanan eksemplar/dokumen/madrasah belum bisa masuk.
     - **Bug Terverifikasi (`CONFLICT`):** `TuitionBillingController` (`L108, L134`) & `TuitionBillingPanel.vue` (`L179, L205`) mengirim key `school_level`, sedangkan `TuitionBillingBatchService::preview()` (`L70`) membaca key **`school_level_filter`** — filter jenjang saat ini diam-diam terabaikan (`ALL`).
     - **Gap Idempotency:** `TuitionBillingController::store()` membaca `Idempotency-Key`, namun `tuition_billing_batches` tidak memiliki kolom `idempotency_key` dan `createDraft()` mengabaikannya.
     - **PDF Invoice (`MISSING`):** Belum ada template maupun endpoint cetak faktur PDF satuan/massal (saat ini hanya ada ekspor Excel BRIVA via `BrivaExportService`).

4. **Urutan Implementasi Terbukti (`Strict Sequential Stages` dengan Persiapan Paralel Terbatas):**
   - Urutan **`P1-01` → `P1-02` → `P1-03`** tervalidasi secara teknis sebagai urutan wajib untuk migrasi & implementasi inti, disertai subfase pembuka/persiapan terpadu agar seluruh **5 keputusan PO** pemblokir disahkan sebelum masing-masing migration dikunci.
   - Seluruh **6 backlog non-blocking Wave 0** (`F-P215C-03`, `F-P215C-04`, `F-P215D-CL-01`, `F-P215D-CL-02`, `OBS-D04-01`, `BL-P215C-API`) tetap dipisahkan dan **tidak** dicampurkan secara diam-diam ke dalam scope `P1-01`–`P1-03`.

---

## 2. Audit Scope & Hard Guardrails

- **Ruang Lingkup:** Validasi teknis `P1-01` (*Master Terpadu Madrasah & Tahun Ajaran*), `P1-02` (*Katalog Produk & Tarif Multi-Unit / Grade-Band*), dan `P1-03` (*Perluasan `TuitionBillingBatchService` ke General Program Billing & Cetak Faktur PDF*), termasuk keterkaitannya terhadap komponen `P21` (`Wave 0`) dan *Single Accounting Core*.
- **Strict Read-Only Compliance:** **`0` file kode, test, migration, fixture, konfigurasi, maupun roadmap lama diubah.** **`0` koneksi atau mutasi** terhadap `maarif_keuangan` (prod), `maarif_keuangan_test` (`5432`), maupun scratch DB Wave 0 (`15432`, `15433`, SQLite scratch). **`0` Git commit/push/reset/checkout.**
- **Satu-Satunya Dokumen Baru:** [`docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md) (folder `docs/roadmaps/` belum ada sebelumnya dan dokumen perencanaan sebelumnya di `docs/architecture/IMPLEMENTATION_PLAN.md` mencakup fase awal proyek sehingga `docs/roadmaps/...` sesuai Section 14).
- **Batasan Historis (`P0-08`):** Aktivitas penutupan periode Juli 2026 (`closePeriod('2026-07')`) tetap **`DEFERRED`** di luar ruang lingkup pengembangan Wave 1.

---

## 3. Repository Baseline (Aktual Sebelum & Sesudah Audit)

*Diverifikasi langsung melalui Git CLI dan filesystem:*

| Parameter | Nilai Baseline Referensi (P21.0–P21.5D) | Kondisi Aktual Sebelum Audit | Kondisi Aktual Sesudah Audit | Delta Audit |
|---|---|---|---|---|
| **Active Branch** | `main` | `main` | `main` | `0` |
| **`HEAD` Commit** | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` *(superseded)* | **`3c97ef93e3ae8e254a9dfa88ff95a1527b353309`** | **`3c97ef93e3ae8e254a9dfa88ff95a1527b353309`** | `0` |
| **Migrations (`backend/database/migrations/*.php`)** | `73` | `73` | `73` | `0` |
| **Tracked Modified Files (`git diff --name-status`)** | Uncommitted P21 | **`0`** *(sudah ter-commit dalam 22 commit Wave 0)* | **`0`** | `0` |
| **Staged Files (`git diff --cached --name-status`)** | `0` | `0` | `0` | `0` |
| **Untracked Directories** | 4 folder sumber/audit | `Sumber/`, `feature_gap_audit/`, `financial_forensic_july/`, `financial_forensic_july_supplemental/` | Identik + **hanya 1 file baru** (`docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`) | Sesuai Section 14 |

**Catatan Penting Perbedaan Baseline:** Commit referensi lama `cce7a1c` telah dilanjutkan secara resmi oleh **`22` granular commit Wave 0** (`56c9e92` s.d. `3c97ef9`, di-push ke `origin/main` setelah pengesahan `PHASE_21_FINAL_SIGN_OFF_REPORT.md`). Working tree saat ini bersih dari sisa perubahan kode Wave 0.

---

## 4. Source of Truth & Technology Baseline Inventory

### 4.1 Stack & Runtime Terverifikasi Aktual
- **Backend Runtime & Framework:** `PHP 8.3.29 (cli)`, Laravel Framework `^13.17` (`13.25.0`), Auth `laravel/sanctum ^4.3`, RBAC `spatie/laravel-permission ^8.3` (`backend/composer.json`).
- **Database Engine:** PostgreSQL `16.11` (`15` immutability triggers + multi-process concurrency) & SQLite (unit/isolated feature suites).
- **PDF, QR & Spreadsheet:** `barryvdh/laravel-dompdf ^3.1`, `chillerlan/php-qrcode ^6.0`, `phpoffice/phpspreadsheet ^5.12`.
- **Frontend Stack:** `vue ^3.5.13`, `typescript ^5.8.2`, `vite ^6.2.2`, `pinia ^3.0.1`, `@tanstack/vue-query ^5.66.0`, `vee-validate ^4.15.0`, `zod ^3.24.2`, `tailwindcss ^4.0.14`, `lucide-vue-next ^0.479.0`.
- **Testing & QA Tools:** `phpunit/phpunit ^12.5.12` (`12.5.33`), `laravel/pint ^1.27`, `vitest ^3.0.9`, `@playwright/test ^1.65.2`, `vue-tsc ^2.2.8`.
- **API & Tenant Architecture:** REST `/api/v1` under `auth:sanctum` + `tenant.require` (`ResolveTenantMiddleware`, `TenantContext`, global `TenantScope` via `BelongsToTenant`).

### 4.2 Dokumen Acuan Utama yang Diaudit
1. [`feature_gap_audit/07_RECOMMENDED_DEVELOPMENT_ROADMAP.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/07_RECOMMENDED_DEVELOPMENT_ROADMAP.md) & [`06_FEATURE_DEVELOPMENT_PRIORITY.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/06_FEATURE_DEVELOPMENT_PRIORITY.md)
2. [`feature_gap_audit/01_EXISTING_FEATURE_INVENTORY.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/01_EXISTING_FEATURE_INVENTORY.md), [`02_EXCEL_DERIVED_REQUIREMENTS.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/02_EXCEL_DERIVED_REQUIREMENTS.md), [`05_END_TO_END_WORKFLOW_GAP.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/05_END_TO_END_WORKFLOW_GAP.md)
3. [`docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md) + laporan `P21.1`–`P21.5D-CL` & [`OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md)

---

## 5. Current Domain Architecture Inventory (`14` Domain Terkait Wave 1)

| # | Domain | Model / Enum Utama | Tabel / Migrasi Kunci | Service / Controller / Route | Frontend UI | Klasifikasi Status |
|---|---|---|---|---|---|---|
| **1** | **Organization / Tenant** | `Organization`, `Role`, `Permission`, `TenantContext`, `BelongsToTenant` | `organizations`, `users`, `roles`, `permissions` (`2026_08_12_100000..100100`) | `OrganizationController` (`/organizations`, `/auth/switch-organization`) | `OrganizationAdminPanel.vue`, `tenantStore.ts` | **`VERIFIED EXISTING`** |
| **2** | **Madrasah / School** | `Counterparty` (`role='school'`), `CounterpartyAlias`, `SchoolProfile`, `SchoolLevel`, `AffiliationStatus` | `counterparties`, `counterparty_aliases` (`2026_08_12_100400`), `school_profiles` (`2026_12_15_100000`) | `CounterpartyService`/`Controller` (`/counterparties*`), `SchoolProfileService`, `TuitionMasterController` (`/tuition/schools*`) | `MasterCounterpartyPanel.vue` + `TuitionMasterAndImportPanel.vue` | **`DUPLICATED / OVERLAPPING`** *(UI/API terpisah; model DB sudah 1:1)* |
| **3** | **Academic Year** | `AcademicYear`, `SchoolStudentEnrollment`, `EnrollmentStatus` | `academic_years`, `school_student_enrollments` (`2026_12_15_100000`) | `AcademicYearService`, `StudentEnrollmentService`, `TuitionMasterController` (`/tuition/academic-years`), `TuitionEnrollmentController` | `TuitionMasterAndImportPanel.vue` (create modal), `TuitionEnrollmentPanel.vue` | **`PARTIALLY AVAILABLE`** *(create-only, tanpa edit/nonaktif & tautan ke `allocation_policies`/tarif)* |
| **4** | **Fiscal Period** | `FiscalPeriod` (`open`, `soft_close`, `closed`, `locked`) | `fiscal_periods` (`2026_08_12_100200`) | `FiscalPeriodService` (`ensureDateInOpenPeriod`, `closePeriod`, `reopen`), `FiscalPeriodController` | `FiscalPeriodView.vue`, `ProfileSettingsPanel.vue` | **`VERIFIED EXISTING`** |
| **5** | **Products & Programs** | `Program`, `TransactionCategory`; **TIDAK ADA** `Product`/`ProductVariant`/`Unit` | `programs` (`2026_09_01_100200`), `transaction_categories` (`100100`); tidak ada tabel produk | `ProgramService`/`Controller` (`/programs`); tidak ada layanan katalog produk | `MasterProgramPanel.vue`, `MasterCategoryPanel.vue` | **`MISSING`** *(katalog produk/unit/grade-band)* |
| **6** | **Pricing / Tariff** | `BillingType`, `TariffVersion` *(tanpa `BelongsToTenant`!)*, `BillingCategory`, `BillingCycle`, `TariffStatus` | `billing_types` (`2026_10_01_100000`), `tariff_versions` (`2026_10_01_200000`, `2026_12_15_100100`) | `BillingTypeService`, `TariffService` (`resolveApplicableTariff`), `TariffController` (`/tariffs*`) | `BillingTypesAndTariffsPanel.vue` *(belum lengkap)* | **`PARTIALLY AVAILABLE`** *(belum ada grade-band, unit, price build-up, academic year)* |
| **7** | **Tuition (`IURAN_SISWA`)** | `SchoolStudentEnrollment`, `TuitionImportBatch`, `TuitionImportRow`, `BrivaExportBatch` | `tuition_import_batches`, `tuition_import_rows`, `briva_export_batches` (`2026_12_15_100200`) + 3 triggers (`100300`) | `TuitionImportService`, `BrivaExportService`, `TuitionPaymentService`, `TuitionMatrixReportService` | `TuitionView.vue` (4 tab) | **`VERIFIED EXISTING`** *(khusus `IURAN_SISWA`)* |
| **8** | **Billing (Batch)** | `TuitionBillingBatch`, `TuitionBillingBatchItem`, `TuitionBillingBatchStatus` | `tuition_billing_batches`, `tuition_billing_batch_items` (`2026_12_15_100200`) | `TuitionBillingBatchService`, `TuitionBillingController` (`/tuition/billing-batches*`) | `TuitionBillingPanel.vue` *(ada bug `school_level` vs `school_level_filter`)* | **`PARTIALLY AVAILABLE`** *(terkunci ke `IURAN_SISWA` & `enrollment_id` NOT NULL)* |
| **9** | **Invoice & PDF** | `Receivable`, `InvoiceItem`, `ReceivableType`, `InvoiceStatus` | `receivables`, `invoice_items` (`2026_10_01_300000..310000`) | `InvoiceService`, `InvoiceNumberGenerator`, `ReceivableController` (`/receivables*`); **`0` Invoice PDF service** | `ReceivableInvoicesPanel.vue` *(hardcode `Rp 250k`, tanpa edit/tariff resolve)* | **`PARTIALLY AVAILABLE`** *(Invoice Core lengkap; **PDF Invoice `MISSING`**)* |
| **10** | **Receivable Subledger** | `ReceivableLedgerEntry`, `ReceivableWaiver` | `receivable_ledger_entries`, `receivable_waivers` (`2026_10_01_320000`, `700000`) | `ReceivableSubledgerService`, `ReceivableWaiverService`, `ReceivableAgingService`, `SubledgerGlReconciliationService` | `CreditAndAgingPanel.vue`, `ReceivableInvoicesPanel.vue` | **`VERIFIED EXISTING`** |
| **11** | **Payment Receipt** | `PaymentReceipt`, `PaymentMethod`, `PaymentReceiptStatus` | `payment_receipts` (`2026_10_01_400000`, `510000`) | `PaymentReceiptService` (`linkBankTransaction` hardened P21.4R), `PaymentReceiptController` | `MadrasahPaymentCenterPanel.vue`, `PaymentReceiptsAndAllocationsPanel.vue` | **`VERIFIED EXISTING`** *(P21.4R)* |
| **12** | **Payment Allocation** | `ReceivableAllocation`, `AllocateMultiPaymentDTO` | `receivable_allocations` (`2026_10_01_410000`, `510000`) | `PaymentAllocationEngine` (`allocate`, `allocateMulti`, `reverse`), `PaymentAllocationController` (`/receivable-allocations/multi`) | `MadrasahPaymentCenterPanel.vue` (`Tab #1`), `PaymentReceiptsAndAllocationsPanel.vue` | **`VERIFIED EXISTING`** *(P21.3 & P21.4R)* |
| **13** | **Credit / Unapplied Cash (`2200`)** | `CounterpartyCreditBalance`, `CreditBalanceLedgerEntry` | `counterparty_credit_balances`, `credit_balance_ledger_entries` (`2026_10_01_500000`) | `CreditBalanceService` (`P21.3` release gate), `UnappliedCashHandler`, `UnappliedCashGlVerifier` | `CreditAndAgingPanel.vue`, `UnappliedCashPanel.vue` | **`VERIFIED EXISTING`** *(Cash Refund `2200->11xx` tetap deferred)* |
| **14** | **Financial Reporting & PDF Export** | `ReportType` (13), `PdfReportExporter`, `PayrollSlipPdfService` | Read-only views/queries; `reports/official.blade.php`, `payroll/slip.blade.php`, `payroll/staff_badge.blade.php` | `ReportController`, `ReceivableSummaryReportService`, `ReportDrillDownService` (`P21.5A`), `ReportExportService` | `ReportsView.vue` (13 renderer `P21.5A/B`), `ForensicDrillDownDrawer.vue` | **`VERIFIED EXISTING`** *(pola DomPDF + QR siap dicontoh untuk P1-03)* |

---

## 6. P21 Dependency Validation

### 6.1 Peta Ketergantungan Wave 1 terhadap Komponen `P21` / `Wave 0`

| Wave 1 Feature | Existing P21 / Core Component | Required Integration | Risk | Validation Needed |
|---|---|---|---|---|
| **P1-01** *(Master Terpadu Madrasah & TA)* | `Counterparty` + `SchoolProfile` + `AcademicYear` (`P17.1`), `ResolveTenantMiddleware`, `AuditService` | Satukan UI/API entrypoints di atas model 1:1 existing (`Counterparty` ↔ `SchoolProfile`), tambah manajemen `aliases` & `npwp` terpadu, perkuat unik/duplikat check saat impor/upsert, serta tambahkan opsional FK `academic_year_id` di tabel referensi yang membutuhkan. | Medium (risiko bentrok duplikat data import / orphan `school_profiles`) | Tenant isolation, deduplikasi kode/BRIVA/alias, audit log `SCHOOL_PROFILE_*`/`ACADEMIC_YEAR_*`. |
| **P1-02** *(Katalog Produk & Tarif Multi-Unit / Grade-Band)* | `BillingType`, `TariffVersion`, `TariffService`, `JournalEntryController` manual guard (`P21.2`), `ConfirmDialog` (`P21.5C`), `AllocationPolicy` (`P21.3` 4-dec) | Tambah katalog Produk & konfigurasi Unit/Grade-Band/Varian/Price-Build-Up di atas `BillingType` & `TariffVersion` (tetap ikat `target_account_id` + `receivable_account_id` `1210`). Tambah `BelongsToTenant` ke `TariffVersion` dan perbaiki tenant check di `InvoiceService::updateDraft()`. Hubungkan `GET /tariffs/resolve` ke `ReceivableInvoicesPanel.vue`. | High jika merusak resolver 4-tier existing atau mengizinkan perubahan tarif mengubah faktur lama | Regression `P8.2`/`P17.2`, snapshot invariance pada `invoice_items`, 4-dec/2-dec `BCMath`/`BigInt`, Maker-Checker tarif. |
| **P1-03** *(General Program Billing & PDF Invoice)* | `TuitionBillingBatchService`, `InvoiceService`, `JournalPostingService` (`P21.2`), `PaymentAllocationEngine::allocateMulti()` (`P21.4/R`), `AllocationCalculationService` (`P21.3`), `PdfReportExporter` (`P11.6`) | Generalisasi `TuitionBillingBatchService` (jangan buat batch engine kedua!) agar menerima parameter `billing_type_id`/`product_id`, sumber kuantitas fleksibel (siswa `SchoolStudentEnrollment` ATAU pesanan unit/eksemplar), idempotency key batch sejati, & perbaikan bug `school_level`. Tambahkan `InvoicePdfService` menggunakan `barryvdh/laravel-dompdf` + hardening `isRemoteEnabled=false, isPhpEnabled=false`. | High pada deadlock lock order, double billing, & regresi `IURAN_SISWA`/BRIVA | Regression `P17.1–P17.8`, `P21.3`, `P21.4R`, PG concurrency lock order, PDF access control & XSS escaping. |

**Komponen yang DILARANG Dibuat Ulang (*Zero Redundancy*):**
- Dilarang membuat tabel piutang/pembayaran kedua di luar `receivables`, `invoice_items`, `receivable_ledger_entries`, `payment_receipts`, `receivable_allocations`.
- Dilarang membuat posting engine GL kedua di luar `JournalPostingService` & `journal_entry_sources`.
- Dilarang memisahkan mesin bulk billing baru untuk Modul/LKS/Soal — wajib memperluas `TuitionBillingBatchService` & `InvoiceService`.

---

## 7. Accounting Core Impact Assessment

Penelusuran langsung terhadap [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php#L457-L460), [`InvoiceService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L440-L530), [`PaymentAllocationEngine.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php), dan `ReceivableSubledgerService` menjawab 9 pertanyaan kontrol akuntansi untuk seluruh fitur Wave 1:

| Pertanyaan Dampak Akuntansi | `P1-01` (Madrasah & TA) | `P1-02` (Produk & Tarif) | `P1-03` (General Batch Billing & PDF) |
|---|---|---|---|
| **1. Mengubah data keuangan / GL langsung?** | **Tidak.** Murni master data non-moneter. | **Tidak.** Tarif/harga di katalog tidak menjurnal GL sampai invoice diterbitkan. | **Ya, HANYA saat Approve & Issue** (melalui `InvoiceService::issue()` → `JournalPostingService`). |
| **2. Menimbulkan piutang (`1210`)?** | Tidak. | Tidak. | **Ya**, saat batch disetujui Checker (`ISSUED`), terbentuk `Receivable` + `receivable_ledger_entries` + `Dr 1210 / Cr target_account_id`. *(Draft batch / preview = 0 piutang & 0 GL).* |
| **3. Membuat invoice?** | Tidak. | Tidak (hanya menyuplai snapshot harga ke `InvoiceItem`). | **Ya**, menerbitkan `Receivable` + `InvoiceItem` per madrasah melalui `InvoiceService`. |
| **4. Kapan jurnal GL terbentuk & sumbernya?** | N/A | N/A | Di dalam `InvoiceService::issue()` melalui **`JournalPostingService::createDraft()` + `post()`** dengan `journal_entry_sources.source_type = 'receivable'`. **`BillingBatchService` TIDAK PERNAH memposting jurnal secara langsung.** |
| **5. Bagaimana pembayaran & alokasi terhubung?** | N/A | N/A | Langsung masuk ke **Madrasah Payment Center (`P21.4/R`)**: `PaymentReceiptService` (Cash `1110` / Verified Bank IN) → `PaymentAllocationEngine::allocate()`/`allocateMulti()` → `Dr 11xx / Cr 1210` atau `2200`. |
| **6. Pembayaran parsial & overpayment (`2200`)?** | N/A | N/A | Otomatis ditangani `PaymentAllocationEngine` & `CreditBalanceService` (`PARTIALLY_PAID` hingga `PAID`, sisa overpayment masuk `CounterpartyCreditBalance` `2200`), sekaligus memicu `releaseGatesForPaidReceivable()` (`P21.3`). |
| **7. Siapa berwenang Approval (Maker-Checker `DEC-002`)?** | Master profil: `tuition.manage_master` / `master_data.manage`; Enrollment: Checker `tuition.approve` ≠ Maker. | Draft tarif: `receivable.create`; Approve tarif: `receivable.approve` / `journal.approve` ≠ Maker (`TariffSelfApprovalException`). | Draft batch: `tuition.generate_batch` / `receivable.create`; Approve & Issue: `tuition.approve` / `receivable.approve` ≠ Maker (`TuitionBatchSelfApprovalException`, zero bypass `SuperAdmin`). |
| **8. Pembatalan, Reversal, & Fiscal Period Lock?** | Data master yang sudah dipakai faktur/enrollment hanya bisa dinonaktifkan (`is_active = false`), tidak hard-delete (`RESTRICT`). | Tarif aktif/historis hanya bisa `expire`/`cancel` (immutable bagi invoice yang sudah memakai snapshot-nya). | Batch `draft`/`pending_approval` bisa `cancel` (`ConfirmDialog >= 10 char`); batch `issued` dilindungi PG trigger immutable (`P17.1`) — pembatalan per faktur `issued` lewat `InvoiceService::cancel()` me-reverse jurnal GL & `receivable_ledger_entries` (ditolak jika sudah ada pembayaran, dan terkunci jika `FiscalPeriod` tidak `open`). |
| **9. Tenant Isolation & Traceability?** | Strict `organization_id` (`BelongsToTenant` + `TenantContext`). | Wajib perbaiki `TariffVersion` (`BelongsToTenant`) & validasi `organization_id` pada `InvoiceService::updateDraft()`. | Lock order wajib `FiscalPeriod (lockForUpdate)` → `Batch` → `Enrollment/Order` → `Receivable` → `JournalEntry` + `AuditService::log()`. |

**Catatan Penting Integrasi Akuntansi `P1-02`/`P1-03`:** Sesuai [`billing_types`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_10_01_100000_create_billing_types_table.php) dan `InvoiceService::issue()`, satu baris `InvoiceItem` memposting kredit penuh ke satu `BillingType.target_account_id`. Untuk program dengan pemisahan otomatis `4xxx` vs `21xx` + *AllocationEntitlement* (`Model A/B` Modul/LKS/SK pada Wave 2 `P1-04`), pastikan `P1-02` hanya menyimpan metadata rincian komponen harga (*Price Build-Up*) tanpa menduplikasi atau mendahului engine akuntansi `P1-04`.

---

## 8. `P1-01` — Master Terpadu Madrasah & Tahun Ajaran Readiness & Proposal

### 8.1 Analisis Kepemilikan Data & Perbandingan `Academic Year` vs `Fiscal Period`

1. **Hubungan Entitas Madrasah Aktual:**
   - `Organization` adalah batas *tenant* akuntansi (contoh: `LP-MAARIF-CLP`, organisasi induk). **Madrasah bukan tenant terpisah**, melainkan entitas mitra tagihan milik suatu `Organization` (`Counterparty` dengan `role = 'school'`) yang memiliki profil ekstensi 1-to-1 di `school_profiles`.
   - `Counterparty` menyimpan identitas transaksi umum (`organization_id`, `role`, `code`, `name`, `npwp`, `phone`, `email`, `address`, `is_active`, `softDeletes`) + `counterparty_aliases` (`alias_name` unik per `organization_id` untuk rekonsiliasi/auto-match bank).
   - `SchoolProfile` menyimpan metadata pendidikan & BRIVA (`school_level`, `affiliation_status`, `district_name`, `region_group`, `headmaster_name`, `headmaster_phone`, `briva_customer_id`, `briva_group_id/name`, `briva_number`, partial unique `uk_sp_org_briva_cust_active` & `uk_sp_org_briva_no_active`).
   - **Celah Skema yang Ditemukan:** `school_profiles` memiliki `counterparties.softDeletes()`, tetapi `SchoolProfile` tidak memakai `SoftDeletes` dan belum menyimpan `npsn` (Nomor Pokok Sekolah Nasional); selain itu belum ada mekanisme pencegahan duplikasi nama/NPSN saat import dari workbook berbeda selain pencocokan `briva_customer_id` / `code` / alias (`TuitionImportService`).

2. **Perbandingan Struktural: `Academic Year` vs `Fiscal Period`:**

| Dimensi | `Academic Year` (`academic_years`) | `Fiscal Period` (`fiscal_periods`) |
|---|---|---|
| **Tujuan** | Mengelompokkan siklus pendidikan, data siswa per semester, tarif ajaran, & batch program sekolah | Menentukan periode pelaporan & kontrol tutup buku akuntansi bulanan/tahunan |
| **Siklus** | Tahun Pelajaran lintas 2 tahun kalender (**Juli s.d. Juni**, mis. `2026/2027`: `2026-07-01..2027-06-30`, Semester `1` & `2`) | Periode akuntansi bulanan (`2026-07`: `2026-07-01..2026-07-31`) |
| **Pemilik Data** | Akademik / Program Penagihan Madrasah (`tuition.manage_master`) | Akuntansi Inti (`fiscal_period.manage` / `journal.approve`) |
| **Status Lifecycle** | `is_active` (`boolean`: aktif/nonaktif untuk pilihan default) | `open` → `soft_close` → `closed` → `locked` (+ 4 close gates GL `1210`, `21xx`, `2300`, Bank) |
| **Pengaruh ke Billing** | Menentukan sumber data siswa (`school_student_enrollments`) & konteks semester/produk | Memvalidasi apakah `issue_date` faktur diizinkan terbuka (`ensureDateInOpenPeriod`) |
| **Pengaruh ke Accounting** | Dimensi analitik non-GL; **tidak** mengunci jurnal GL maupun laporan bulanan | **Mengunci seluruh mutasi GL, piutang, dana, & pencairan** |
| **Locking** | Penguncian per baris enrollment (`LOCKED` saat ditagihkan di `P17.1`), **bukan** lock tutup buku | Pessimistic `lockForUpdate()` wajib Level 0 sebelum mutasi GL apa pun |

*Bukti Lintas Kalender:* `TuitionMasterAndImportPanel.vue:59-64` mencontohkan `2026/2027` (`2026-07-01` s.d. `2027-06-30`) yang secara nyata melintasi **12 `FiscalPeriod` bulanan** (`2026-07` s.d. `2027-06`) di 2 tahun kalender. **Keduanya mutlak tidak boleh disatukan.**

### 8.2 `P1-01` Readiness Matrix

| Capability | Current State | Evidence | Gap | Recommendation |
|---|---|---|---|---|
| **Madrasah Master** | `DUPLICATED / OVERLAPPING` (UI) | `MasterCounterpartyPanel.vue` vs `TuitionMasterAndImportPanel.vue`; DB sudah 1:1 (`Counterparty` + `SchoolProfile`) | 2 layar edit terpisah; `npwp` & `aliases` absen di layar Tuition; tidak ada tampilan jenjang/BRIVA terpadu di Master Data | Konsolidasikan UI Master Madrasah terpadu (*Reuse* `Counterparty` + `SchoolProfile`, tanpa ubah relasi dasar). |
| **Organization Mapping & Tenant** | `VERIFIED EXISTING` | `Counterparty` & `SchoolProfile` memakai `BelongsToTenant` + `organization_id` | Tidak ada blocker struktural | Pertahankan strict `organization_id` scoping (`CrossTenantViolationException`). |
| **Identifier Uniqueness** | `PARTIALLY AVAILABLE` | `counterparties_org_code_unique`, `uk_sp_org_briva_cust_active`, `uk_sp_org_briva_no_active` | Belum ada kolom `npsn` / unique scope bila disepakati; duplikasi nama madrasah antar import bergantung pada alias | Minta keputusan PO (`DEC-W1-02`); tambah fuzzy-duplicate warning pada staging import. |
| **Academic Year Lifecycle** | `PARTIALLY AVAILABLE` | `academic_years` (`AcademicYearService::create()`) + `AcademicYear.php` | Bisa create, **belum ada Edit, Deactivate/Archive, atau set-active switch**; belum ada constraint 1 active year per org | Lengkapi `PUT /tuition/academic-years/{id}` & endpoint aktifkan tahun ajaran; simpan data historis read-only. |
| **Billing & Policy Relation** | `PARTIALLY AVAILABLE` | `tuition_billing_batches.academic_year_id`, `allocation_policies.academic_year` (string) | `tariff_versions` & `allocation_policies` belum memiliki FK nullable `academic_year_id` | Tambahkan `academic_year_id` nullable (backward-compatible dengan `effective_from/to` & string lama). |
| **Beneficiary Master** | `MISSING` | `allocation_policy_rules.recipient_code/name` masih string bebas | Belum ada master penerima alokasi (Kamad, FK2MI/MTs, Pengawas, KKM, Kecamatan) | Evaluasi penempatan di `P1-01` (Master) atau awal Wave 2 (`P1-05`) sesuai keputusan PO (`DEC-W1-04`). |
| **Audit Trail & RBAC** | `VERIFIED EXISTING` | `AuditService::log` di `CounterpartyService`, `SchoolProfileService`, `AcademicYearService`, `RbacSeeder.php` | Izin `master_data.*` dan `tuition.manage_master` terpisah antar peran | Sinkronkan guard permission controller & UI tab Madrasah Terpadu. |

---

## 9. `P1-02` — Katalog Produk & Tarif Multi-Unit / Grade-Band Readiness & Proposal

### 9.1 Temuan Kritis dari Inspeksi Kode Aktual

1. **Struktur Harga Saat Ini (`billing_types` + `tariff_versions`):**
   - Mendukung: `school_level` (`ALL, RA, MI, SD, MTS, SMP, MA, SMA, SMK`), `affiliation_status` (`ALL, murni, afiliasi`), `amount DECIMAL(18,2)`, `effective_from`..`effective_to`, versioning monotonik + Maker-Checker + anti-overlap aktif (`TariffService::activate()`).
   - **Belum Mendukung (`MISSING`):**
     - Entitas **Produk / Item Katalog** (mis. membedakan *Modul MI Kls I–III*, *Modul MI Tanpa B.Jawa-Inggris*, *LKS Ke-NU-an MTs Umum*, *LKS IPAS*, *Naskah Tes PAS*, *SK Guru*, *Buku Ramadhan*, *MOPDIK*).
     - **Unit / Satuan** (`siswa`, `eksemplar`, `meter`, `gulung`, `lembar`, `dokumen`, `madrasah`) & **Grade-Band** (`I-III`, `IV-VI`, `VII-IX`, `X-XII`, `ALL`).
     - **Price Build-Up** (`SUM(komponen harga) === amount`), yang di Excel `SUP-02!HARGA MODUL` / `DOC-10` menjadi kontrol utama kesesuaian tarif paket dengan rincian cetak + alokasi.
     - **Madrasah / Kelompok Spesifik:** Tarif khusus per `counterparty_id` atau `region_group` jika ada dispensasi.
2. **Integritas Snapshot Historis (Terbukti Baik, Perlu Pengawalan):**
   - [`invoice_items`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_10_01_310000_create_invoice_items_table.php) sudah menyimpan snapshot `tariff_version_id`, `quantity`, `unit_price`, dan `amount` (`CHECK (amount = quantity * unit_price)`), sehingga perubahan tarif baru tidak pernah mengubah tagihan lama.
   - **Namun** pada `ReceivableInvoicesPanel.vue:60-72`, form buat tagihan masih men-hardcode `Rp 250.000,00`, belum memanggil `GET /tariffs/resolve`, belum memiliki live total/diskon preview, dan belum membuka UI `PUT /receivables/{id}` (Edit Draft).
   - **Celah Tenant Isolation di `InvoiceService::updateDraft()` (`L203-233`):** Jika draft invoice diperbarui dengan `items[]`, loop tidak memeriksa `organization_id` milik `billing_type_id` dan explicit `tariff_version_id`. Wajib ditutup bersamaan dengan `TariffVersion` `BelongsToTenant`.

### 9.2 `P1-02` Readiness Matrix & Target Model

| Capability | Current State | Evidence | Gap | Recommendation |
|---|---|---|---|---|
| **Product Catalog & Category** | `MISSING` | Hanya `programs` & `billing_types` | Tidak ada katalog produk/varian item | Tambah model `CatalogProduct` / `ProductVariant` (atau ekstensi `BillingType` terstruktur ke `products` — lihat Opsi Desain `DEC-W1-05`) tetap terikat ke `billing_type_id` / COA kontrol. |
| **Unit & Grade-Band** | `MISSING` | `tariff_versions` tidak punya `unit` atau `grade_band` | Semua tarif diasumsikan per siswa/flat | Tambah enum/kolom `unit_measure` & `grade_band` (default `'ALL'`) dengan backward compatibility 100% ke `IURAN_SISWA`. |
| **Price Build-Up Validation** | `MISSING` | `tariff_versions` hanya 1 kolom `amount` | Tidak bisa validasi `SUM(komponen) = harga` | Tambah tabel opsional `tariff_components` (immutable saat `APPROVED`/`ACTIVE`, `BCMath` sum verification). |
| **Effective Date, Versioning & Maker-Checker** | `VERIFIED EXISTING` | `TariffService` (`createDraft` → `submit` → `approve` → `activate`/`expire`) | UI `BillingTypesAndTariffsPanel` kurang `affiliation_status`, edit draft, & drawer history | Reuse penuh `TariffService` (+ perbaiki `BelongsToTenant` & resolver filter unit/grade-band/product). |
| **Historical Price Snapshot** | `VERIFIED EXISTING` | `invoice_items` (`unit_price`, `amount`, `tariff_version_id`) | Perlu tambah kolom snapshot `product_id`/`unit_measure`/`grade_band` di `invoice_items` bila katalog dipisah | Tetap simpan snapshot eksplisit di `invoice_items` + fix `InvoiceService::updateDraft()` tenant check. |
| **UI Auto-Fill & Edit Draft** | `MISSING` | `GET /tariffs/resolve` tidak dipakai di `ReceivableInvoicesPanel.vue` | Form manual hardcode `'2026-03'` & `'250000.00'` | Hubungkan `resolveApplicableTariff()`, live preview subtotal − diskon, serta modal Edit Draft. |

---

## 10. `P1-03` — General Program Billing & PDF Invoice Readiness

### 10.1 Audit Mendalam `TuitionBillingBatchService`

Inspeksi terhadap [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php) (603 baris) dan migrasinya membuktikan bahwa service ini **sudah matang untuk *flow* batch (`preview → createDraft → submitForApproval → approveAndIssue → cancel`), lock ordering, anti-double-billing, Maker-Checker `DEC-002`, dan integrasi `InvoiceService` (`1210`)**, namun memiliki **5 hambatan spesifik** untuk menjadi **General Program Billing**:

1. **Hardcode `IURAN_SISWA`:** `resolveTuitionBillingType()` (`line 548`) mutlak mencari `code = 'IURAN_SISWA'`.
2. **Ketergantungan Mutlak pada `SchoolStudentEnrollment`:** `tuition_billing_batch_items.enrollment_id` ber-FK `NOT NULL` ke `school_student_enrollments` (`2026_12_15_100200:54`), dan PG CHECK `chk_tbbi_amount_formula` memaksa `computed_amount = student_count * unit_tariff`. Program non-iuran (mis. pesanan LKS per eksemplar, MOPDIK, SAKOMA flat per madrasah, atau Naskah Tes per kelas/grade-band) membutuhkan **sumber kuantitas yang bisa berasal dari Enrollment siswa ATAU input pesanan/import CSV-Grid (`quantity` + `unit_tariff`)** dengan nullable `enrollment_id`.
3. **Bug Parameter Filter `school_level` (`CONFLICT`):** `TuitionBillingPanel.vue` & `TuitionBillingController` mengirim/memvalidasi `school_level`, tetapi `TuitionBillingBatchService::preview()` membaca `school_level_filter` (`line 70`).
4. **Celah `Idempotency-Key` Batch:** `TuitionBillingController::store()` meneruskan `idempotency_key`, tetapi tabel `tuition_billing_batches` belum memiliki kolom/unique index `idempotency_key` dan `createDraft()` belum melakukan deduplikasi/conflict check seperti `allocateMulti()` pada `P21.4/R`.
5. **Konsep Multi-Produk vs Single-Produk per Batch & Transaksi Parsial:** Di `approveAndIssue()`, saat ini seluruh iterasi item berada dalam **satu `DB::transaction()` atomik** (aman untuk all-or-nothing, konsisten dengan akuntansi, dan mencegah batch setengah terbit); namun kegagalan satu item validasi tarif sebelum `createDraft` atau di `preview` perlu ditampilkan per baris dengan jelas.

**Validasi Hubungan Domain Target:**
`Madrasah (Counterparty + SchoolProfile)` + `Academic Year` → `Program` → `BillingType / Product / TariffVersion (Snapshot)` → `BillingBatch (General: Siswa / Pesanan Unit)` → `InvoiceService (Receivable + InvoiceItem)` → `Receivable Subledger (1210)` + `JournalPostingService` → `PaymentReceipt` + `PaymentAllocationEngine (allocate / allocateMulti)` → *(di Wave 2: AllocationPolicyEngine & Beneficiary Entitlements)*.

### 10.2 Penilaian PDF Invoice (`MISSING`)

- **Library Sudah Tersedia (`VERIFIED EXISTING`):** `barryvdh/laravel-dompdf ^3.1` + `chillerlan/php-qrcode ^6.0` (tanpa perlu package eksternal baru).
- **Template & Security Baseline Existing:**
  - [`PdfReportExporter.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/Export/PdfReportExporter.php) menegakkan `isRemoteEnabled => false`, `isPhpEnabled => false`, `isHtml5ParserEnabled => true` dengan header LP Ma'arif NU hijau-emas-putih di `reports/official.blade.php`.
  - [`PayrollSlipPdfService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Payroll/Services/PayrollSlipPdfService.php) sudah menyediakan pola **single PDF (`slip-pdf`) & multi-page batch PDF (`slips-pdf` dengan `page-break-after: always`)** — *catatan hardening*: `InvoicePdfService` wajib meniru opsi keamanan `PdfReportExporter` (`isRemoteEnabled = false`, `isPhpEnabled = false`).
- **Distingsi Hukum & Akuntansi Wajib pada PDF Invoice:**
  - PDF Faktur Tagihan (`GET /receivables/{id}/pdf` & `GET /tuition/billing-batches/{id}/invoices-pdf`) **BUKAN Bukti Pembayaran**.
  - Wajib menampilkan eksplisit: Nomor Invoice (`INV/LPM/...`), Identitas Madrasah, Program/Produk, Qty + Unit, Tarif Satuan, Diskon, Total Tagihan, Jatuh Tempo, Instruksi Pembayaran Resmi (BRIVA / Rekening Resmi BRI 15-digit `CONF-17`), dan **Status Tagihan Aktual** (`BELUM TERBIT [WATERMARK]`, `TERBIT / BELUM LUNAS`, `CICILAN / SISA Rp ...`, `LUNAS`, `DIBATALKAN`) — bukan dicap lunas kecuali status backend benar-benar `paid`.
  - Tidak ada penyimpanan PDF publik tanpa autentikasi: streaming dinamis terotorisasi (`receivable.view` / `report.export` + `CrossTenantViolationException` check) + `AuditService::log('INVOICE_PDF_EXPORTED', ...)` tanpa menulis mutasi saldo akuntansi.

---

## 11. Data Model & Migration Impact Assessment *(Analisis Read-Only — Zero Migration Dibuat)*

| Target Area | Klasifikasi Dampak Schema | Tabel Terdampak & Perubahan yang Diperlukan | Kompatibilitas Data Historis |
|---|---|---|---|
| **`P1-01` Master Madrasah & TA** | **No migration expected / Minimal extension** *(tergantung `DEC-W1-02` & `DEC-W1-04`)* | `school_profiles` (opsional `npsn` nullable + `softDeletes` bila dibutuhkan); `academic_years` (tidak butuh ubah kolom inti); opsional tabel `beneficiaries` atau ditunda ke Wave 2; opsional `academic_year_id` nullable di `allocation_policies`. | 100% backward compatible (kolom tambahan nullable; 0 dampak ke 73 migrasi & data Juli 2026). |
| **`P1-02` Katalog Produk & Tarif** | **New tables + Existing schema extension likely** | Baru: `catalog_products` (terhubung ke `billing_types`, `programs`, `unit_measure`) & `tariff_components` (opsional build-up). Ekstensi `tariff_versions`: `product_id` (nullable), `grade_band` (`default 'ALL'`), `unit_measure`, `academic_year_id` (nullable) + pembaruan unique/lookup index & PG CHECK constraint. Ekstensi `invoice_items`: snapshot `product_id`, `unit_measure`, `grade_band` (nullable). | Tarif & faktur lama (`tariff_versions`, `invoice_items`) tetap valid dengan default `grade_band = 'ALL'`, `product_id = NULL`. Rollback aman via kolom nullable. |
| **`P1-03` General Batch Billing & PDF** | **Existing schema extension likely** | Ekstensi `tuition_billing_batches`: `billing_type_id` (nullable default `IURAN_SISWA`), `program_id` (nullable), `billing_source_mode` (`'enrollment'` / `'manual_order'`), `idempotency_key` (`unique(organization_id, idempotency_key)` where not null). Ekstensi `tuition_billing_batch_items`: ubah `enrollment_id` menjadi **nullable**, tambah `product_id` (nullable), `grade_band`, `unit_measure`, `quantity` (atau generalisasi constraint `chk_tbbi_amount_formula` agar menggunakan `quantity` sambil mempertahankan `student_count`). Tidak butuh tabel baru untuk PDF dinamis (kecuali PO wajib log reprint terpisah selain `audit_logs`). | Seluruh batch/item `IURAN_SISWA` lama tetap utuh; constraint PG & 3 triggers batch `issued` harus direvalidasi pada fresh + upgrade PG migration path. |

---

## 12. Tenant Isolation, Security & Auditability Assessment

### 12.1 Titik Risiko Tenant & Security yang Harus Diuji Negatif pada Implementasi
1. **Cross-Tenant ID Injection pada Relasi Tarif & Batch (`InvoiceService::updateDraft`, `TariffController::resolve`, `GeneralBilling`):** Menolak ID `counterparty`, `billing_type`, `tariff_version`, `academic_year`, `product`, `enrollment`, maupun `receivable` milik organisasi lain (`403 CrossTenantViolationException` / `404`), termasuk di dalam method `updateDraft()` & array item JSON.
2. **Unscoped `TariffVersion` Model:** Menambahkan `BelongsToTenant` + `App\Domain\Organization\Models\Organization` pada `TariffVersion`, `Receivable`, & `InvoiceItem` (atau verifikasi kompatibilitas `withoutGlobalScopes()` pada resolver & admin queries) sehingga pemanggilan Eloquent langsung tidak pernah membocorkan baris lintas organisasi.
3. **PDF Invoice Data Leakage & SSRF/RCE (`DomPDF`):** Wajib mengunci `isRemoteEnabled = false`, `isPhpEnabled = false`, serta memastikan Blade escaping (`{{ ... }}`, zero `{!! !!}` pada nama madrasah/notes dari Excel import) untuk mencegah HTML/XSS-to-PDF injection dan membaca file lokal. Endpoint `/pdf` wajib memeriksa permission (`receivable.view` / `tuition.view`) dan tenant sebelum merender.
4. **Duplicate Invoice & Double Issuance Race:** Mencegah 2 request paralel `approveAndIssue` atau `store` dengan `Idempotency-Key` yang sama menerbitkan faktur ganda (melalui `pg_advisory_xact_lock` / `uk_tbb_org_idempotency` + lock `FiscalPeriod` → `Batch`).
5. **Spreadsheet Formula Injection (`=`, `+`, `-`, `@`):** Setiap fitur impor pesanan eksemplar baru wajib melewati [`SpreadsheetSecurityInspector`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/SpreadsheetSecurityInspector.php) dan ekspor melalui [`ExcelCellSanitizer`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/Export/ExcelCellSanitizer.php).

### 12.2 Auditability Coverage
Seluruh mutasi Wave 1 wajib mencatat `AuditService::log` dengan `organization_id`, `user_id`, `oldValues`, `newValues`, dan alasan pengguna (wajib `>= 10` char di UI `ConfirmDialog` sesuai `DEC-P215-04` untuk aksi batal/nonaktif/expire): pembuatan/pembaruan profil madrasah & TA, lifecycle produk & tarif (`CREATED/UPDATED/SUBMITTED/APPROVED/ACTIVATED/EXPIRED/CANCELLED`), lifecycle batch & invoice, serta ekspor PDF faktur (`INVOICE_PDF_EXPORTED`).

---

## 13. Performance & Scale Assessment

- **Kapasitas Operasional yang Terbukti dari Forensik:** ±`217–255` madrasah (`132` MI, `26` MTs, dst.), `10–25` program/produk aktif per semester, sehingga 1 batch umumnya menghasilkan **`25–150` invoice** (`1` s.d. beberapa baris item per invoice). *(Batas target kuantitatif maksimum batch massal & kebijakan sync vs queued PDF perlu dikonfirmasi operasional oleh PO.)*
- **Risiko Bottleneck pada Implementasi Eksisting:**
  1. Di `TuitionBillingBatchService::approveAndIssue()`, 1 batch saat ini menjalankan 4 panggilan `InvoiceService` (`createDraft` → `submit` → `approve` → `issue`) secara sekuensial per madrasah di dalam **1 transaksi DB**. Untuk `141` madrasah (`564` transisi status + `141` `journal_entries` + `141` `receivable_ledger_entries` + `705` `audit_logs`), eksekusi sinkron masih realistis dalam hitungan detik di PostgreSQL **asal** relasi lookup (`BillingType`, `FiscalPeriod`, `SchoolProfile`, `TariffVersion`) di-cache dalam memori transaksi dan dihindari N+1 query.
  2. **Rendering Massal DomPDF (`141` halaman PDF sekaligus):** DomPDF memakan memori signifikan per halaman. Wajib menerapkan pola `unset($pdf); gc_collect_cycles();` seperti pada `PdfReportExporter`, membatasi jumlah halaman per unduhan sinkron (mis. chunk atau pagination / queue opsional bila batch besar), serta membebani `throttle:report-export`.
  3. **Index Tambahan yang Diperlukan saat Skala Bertumbuh:** Index komposit pada `(organization_id, product_id, academic_year_id, school_level, grade_band, status)` untuk resolusi tarif cepat saat preview batch tanpa N+1 query.

---

## 14. Integrated Dependency Graph (Mermaid)

```mermaid
flowchart TD
    PO["Product Owner Decisions<br/>(DEC-W1-01..DEC-W1-05)"] --> P101

    subgraph W0["Wave 0 — Foundation Verified (FINAL ACCEPTED)"]
        W0_CORE["Accounting Core (JournalPostingService + DEC-002 + Period Lock)"]
        W0_RCV["Receivables Subledger (1210) & InvoiceService"]
        W0_PAY["Payment Center (P21.4/R: PaymentReceipt + allocateMulti)"]
        W0_PDF["PdfReportExporter (DomPDF Hardened) & QR (chillerlan)"]
    end

    subgraph P101["Stage 1: P1-01 — Master Terpadu Madrasah & Tahun Ajaran"]
        M_CP["Counterparty + SchoolProfile Unified UI/API"]
        M_AY["AcademicYear Lifecycle & Active Rules"]
    end

    subgraph P102["Stage 2: P1-02 — Katalog Produk & Tarif Multi-Unit / Grade-Band"]
        CAT["Catalog Products, Units & Grade-Bands"]
        TAR["TariffVersion Extended + Price Build-Up + BelongsToTenant"]
        INV_UI["ReceivableInvoicesPanel (Resolve Tariff + Edit Draft)"]
    end

    subgraph P103["Stage 3: P1-03 — General Program Billing & PDF Invoice"]
        BATCH["General Billing Batch (Extend TuitionBillingBatchService)"]
        PDF["Invoice PDF Service (Single & Batch, Non-Receipt Watermark)"]
    end

    M_CP --> CAT
    M_AY --> CAT
    M_AY --> TAR
    W0_RCV --> TAR
    CAT --> TAR
    TAR --> INV_UI

    M_CP --> BATCH
    M_AY --> BATCH
    TAR --> BATCH
    W0_RCV --> BATCH
    BATCH --> W0_CORE
    W0_PDF --> PDF
    W0_RCV --> PDF
    BATCH --> PDF
    BATCH -. "Invoices settle via" .-> W0_PAY

    W2["Wave 2 (Out of Scope Now): P1-04 Allocation Integration, P1-05 Kecamatan, P1-06 Supplier AP"]
    BATCH -. "Ready for Wave 2 hook" .-> W2
```

---

## 15. Recommended Implementation Sequence (`P22.1` – `P22.5`)

**Validasi Urutan Hipotesis (`P1-01` → `P1-02` → `P1-03`):** **TERBUKTI TEPAT** karena:
- `P1-01` menetapkan identitas tunggal Madrasah & Tahun Ajaran yang menjadi foreign key / referensi filter pada `TariffVersion` (`P1-02`) dan target peserta pada `General Billing Batch` (`P1-03`).
- `P1-02` menetapkan kontrak `Product`, `Unit`, `GradeBand`, & `TariffResolver` yang menjadi sumber harga wajib bagi `InvoiceItem` & `General Billing Batch` (`P1-03`) — sekaligus memperbaiki bug tenant di `TariffVersion` & `InvoiceService::updateDraft()` sebelum volume billing massal meningkat.
- `P1-03` memperluas `TuitionBillingBatchService` di atas pondasi `P1-01` dan `P1-02` tanpa membangun engine paralel, sekaligus merilis `InvoicePdfService` di atas `Receivable` & `BillingBatch`.

| Subfase | Cakupan Prioritas | Prasyarat Masuk | Deliverable Utama | Exit Gate Wajib |
|---|---|---|---|---|
| **`P22.0`** *(Gate Pra-Coding)* | Pengesahan PO atas `DEC-W1-01..05` | Dokumen perencanaan ini disetujui | Keputusan tertulis PO tercatat | 5 keputusan pemblokir berstatus `APPROVED` |
| **`P22.1`** *(`P1-01`)* | Master Terpadu Madrasah (konsolidasi UI/API `Counterparty` + `SchoolProfile` + Alias/NPWP) & Lifecycle `AcademicYear` (Edit/Active toggle) | `P22.0` (`DEC-W1-01..04`) | Migration (bila ada), API & UI Madrasah Terpadu, Tahun Ajaran lifecycle, Feature & Vitest tests | Pint PASS, SQLite & isolated PG tests PASS, tenant isolation PASS, Independent Acceptance `P22.1` |
| **`P22.2`** *(`P1-02`)* | Katalog Produk, Unit, Grade-Band, ekstensi `TariffService` (+ Price Build-Up), perbaikan tenant `TariffVersion`/`InvoiceService::updateDraft`, & UI Auto-Fill/Edit Tarif & Invoice | `P22.1` selesai & verified | Skema & model Katalog/Tarif, API resolver multi-unit/grade-band, UI `BillingTypesAndTariffs` & `ReceivableInvoicesPanel` | Snapshot invariance PASS, cross-tenant negative test PASS, 0 float casts, `P22.2` Independent Acceptance |
| **`P22.3`** *(`P1-03A` — Batch)* | Generalisasi `TuitionBillingBatchService` (multi-program/produk, sumber siswa vs pesanan unit, idempotency key batch, perbaikan bug `school_level_filter`) + UI/import pesanan | `P22.2` selesai & verified | Migration ekstensi batch, General Program Billing API & Wizard UI, backward-compat `IURAN_SISWA` & BRIVA | Zero regression `P17.1–P17.8`, `InvoiceService -> JournalPostingService` tie-out 1210, PG concurrency lock order PASS |
| **`P22.4`** *(`P1-03B` — PDF Invoice)* | `InvoicePdfService` (DomPDF hardened) untuk PDF faktur satuan & massal per batch + watermark status & QR verifikasi opsional | `P22.2` / dapat desain paralel dgn `P22.3` | Blade template LP Ma'arif hijau-emas-putih, endpoint stream PDF ber-RBAC & audit trail, tombol UI di Tagihan & Batch | Uji PDF XSS-safe, RBAC 403, tenant 404/403, status lunas vs belum lunas akurat |
| **`P22.5`** *(Golden Gate Wave 1)* | Full Regression SQLite + Isolated PG 16.11 Concurrency + Live Laravel Playwright E2E + Final Sign-Off Wave 1 | `P22.1`–`P22.4` selesai | Golden Gate Report + `PHASE_22_FINAL_SIGN_OFF_REPORT.md` | Full SQLite PASS, isolated PG concurrency/immutability PASS, live E2E PASS, PO Final Sign-Off |

---

## 16. Parallelization Assessment

- **Dapat Berjalan Paralel Sebelum/Selama Stage Awal (Tanpa Konflik Kode):**
  - Desain visual/HTML/CSS template faktur PDF LP Ma'arif (mengikuti `reports/official.blade.php`).
  - Persiapan data bersih 217–255 madrasah & daftar tarif produk oleh staf keuangan.
  - Spesifikasi matriks skenario uji QA & kontrak TypeScript awal.
- **WAJIB Serial (Dilarang Parallel Coding pada Repo yang Sama):**
  - File bersama seperti `backend/routes/api.php`, `backend/app/Domain/Receivable/Services/InvoiceService.php`, `TariffService.php`, `frontend/src/services/receivablesApi.ts`, dan skema migrasi saling bersinggungan antara `P1-01`, `P1-02`, dan `P1-03`. Eksekusi paralel akan menimbulkan konflik migrasi dan kontrak API.

---

## 17. Product Owner Decision Register (`Wave 1`)

Berikut daftar keputusan bisnis & teknis yang **belum memiliki bukti pengesahan tertulis** dan tidak boleh ditebak selama perencanaan/coding:

### A. Keputusan Pemblokir Pra-Implementasi (*Harus Diputuskan Sebelum Coding Subfase Terkait*)

| Decision ID | Subfase | Pertanyaan kepada Product Owner | Alternatif yang Memungkinkan | Dampak Teknis & Akuntansi | Rekomendasi Teknis Auditor | Blocking? |
|---|---|---|---|---|---|---|
| **`DEC-W1-01`** | `P1-01` | Apakah `AcademicYear` bersifat **global per organisasi** (1 tahun pelajaran aktif bersama untuk semua madrasah) dan apakah boleh menonaktifkan tahun ajaran lama tanpa mengubah histori? | **A:** 1 `is_active` per organisasi (sudah diterapkan di `AcademicYearService`), tahun lama tetap tersimpan *read-only*.<br>**B:** Multi-tahun aktif paralel (mis. masa transisi Mei–Juli penagihan tahun baru & pelunasan tahun lama). | Menentukan validasi UI dropdown & filter batch saat transisi semester. | **Opsi A dengan dukungan memilih tahun ajaran non-aktif secara eksplisit di filter histori/pelaporan** (tanpa memutus penagihan tunggakan tahun lalu di Payment Center). | **Ya (untuk `P1-01`)** |
| **`DEC-W1-02`** | `P1-01` | Apa identifier unik sekunder resmi Madrasah selain `code` internal dan `briva_customer_id`/`briva_number` — apakah **NPSN / NSM** wajib ditambahkan dan bersifat unik per organisasi? | **A:** Tambahkan `npsn` nullable unique per `organization_id`.<br>**B:** Tetap gunakan `code` + `briva_customer_id` + `counterparty_aliases` tanpa mewajibkan NPSN. | Menentukan kebutuhan kolom/index baru pada `school_profiles` dan validasi impor Excel. | **Opsi A (nullable, unik bila diisi)** agar impor dari Kemenag/Dapodik di masa depan bebas duplikasi tanpa memblokir madrasah yang belum melengkapi NPSN. | **Ya (untuk migrasi `P1-01`)** |
| **`DEC-W1-03`** | `P1-01` / `P1-02` | Apakah satu madrasah selalu berada dalam **tepat 1 `Organization`**, atau ada rencana multi-PCNU/multi-unit dimana madrasah dibagi lintas tenant? | **A:** Strictly 1 madrasah milik 1 `Organization` (`BelongsToTenant`).<br>**B:** Shared master lintas organisasi. | Menentukan model isolasi tenant total. | **Opsi A** sesuai `AGENTS.md` (*strict tenant isolation*, menghindari kebocoran piutang/alias antar tenant). | **Ya (untuk `P1-01`)** |
| **`DEC-W1-04`** | `P1-01` | Apakah **Master Penerima Alokasi (`Beneficiary`)** (daftar Kecamatan/MWC/FK2MI/Kamad) masuk ke `P1-01` sekarang atau tetap dijadwalkan pada **Wave 2 (`P1-05`)**? | **A:** Tetap di **Wave 2 (`P1-05`)** agar Wave 1 fokus penuh pada Madrasah, Produk/Tarif, & General Billing.<br>**B:** Tarik master `beneficiaries` ke `P1-01`. | Mempengaruhi cakupan tabel & UI `P1-01` serta koordinasi dengan `AllocationPolicyEngine`. | **Opsi A (tetap di Wave 2)** — kecuali PO membutuhkan data master kecamatan segera untuk uji coba `P1-04`. | **Ya (scope `P1-01`)** |
| **`DEC-W1-05`** | `P1-02` | Untuk **Katalog Produk & Price Build-Up**, apakah satu produk dengan komponen harga (*Price Build-Up*) hanya dipakai sebagai referensi penyusunan tarif di `P1-02` (dan baru dibagi otomatis ke jurnal `4xxx`/`21xx` di Wave 2 `P1-04`), serta apakah program awal Wave 1 mencakup Modul MI/MTs, LKS, Naskah Tes, Buku Ramadhan, MOPDIK, & Seni PJOK? | **A:** `P1-02` menyimpan Katalog Produk, Unit, Grade-Band, & Price Build-Up non-GL (referensi/validasi `SUM(komponen) = tarif`), while posting GL pada `P1-03` tetap melalui `BillingType.target_account_id` yang sah.<br>**B:** Menunggu `P1-04` (split `4xxx`/`21xx` di tagihan) baru merilis `P1-03`. | Jika menunggu `P1-04` (`DECISION-DEPENDENT` pada beberapa model), Wave 1 tertahan lama; jika memakai Opsi A, tagihan massal sudah jalan aman di atas `InvoiceService` dan siap dikaitkan ke `P1-04`. | **Opsi A** — menjaga prinsip `0` second accounting engine dan mencegah perubahan kebijakan akuntansi tanpa SK. | **Ya (untuk `P1-02` & `P1-03`)** |

### B. Keputusan Operasional Non-Pemblokir (*Dapat Diputuskan Sebelum UAT `P1-03` / `P22.4`*)

| Decision ID | Subfase | Pertanyaan kepada Product Owner | Alternatif & Rekomendasi Teknis |
|---|---|---|---|
| **`DEC-W1-06`** | `P1-03` | Apakah 1 batch tagihan wajib berisi **1 program/produk saja** (mis. 1 batch khusus Modul MI S1 26/27) atau boleh multi-produk dalam 1 batch? | **Rekomendasi:** **1 program/produk per batch** untuk batch massal (jauh lebih sederhana pada penomoran batch, filter `ALREADY_BILLED`, & ekspor BRIVA), sementara faktur multi-produk tetap bisa dibuat via faktur satuan. |
| **`DEC-W1-07`** | `P1-03` | Bagaimana aturan kegagalan parsial saat `approveAndIssue` batch (mis. 1 madrasah belum punya profil/tarif valid)? | **Rekomendasi:** Tahan/tolak pada tahap **`preview` & `createDraft`** (tandai baris invalid/skip seperti pola `ALREADY_BILLED`/`ZERO_STUDENTS` pada `IURAN_SISWA`), sementara `approveAndIssue` bersifat **atomic all-or-nothing** untuk item yang dinyatakan valid. |
| **`DEC-W1-08`** | `P1-03` | Apakah PDF Faktur memerlukan QR Code verifikasi, apakah rekening bank tujuan tampil dinamis dari `receivables.bank_account_id` + BRIVA madrasah, dan apakah madrasah dapat mengunduh langsung lewat portal? | **Rekomendasi:** Saat ini portal madrasah eksternal belum ada — download PDF dibatasi untuk staf internal (`receivable.view` / `tuition.view`); tampilkan rekening `bank_account_id`/BRIVA bila terisi dan nomor invoice sebagai referensi tanpa QR sampai portal publik dibangun. |
| **`DEC-W1-09`** | `P1-02` | Apakah fitur **diskon faktur (`discount_amount`)** dan pembatalan/nonaktif produk mengikuti kontrak `ReceivableController::store()` yang sudah ada (input nominal per faktur, `>= 0`) tanpa skema persentase diskon baru? | **Rekomendasi:** Pertahankan mekanisme `discount_amount` `DECIMAL(18,2)` per faktur yang sudah tersedia di `InvoiceService` (`0` kebutuhan skema diskon bertingkat baru kecuali diminta tertulis). |

---

## 18. Wave 1 Risk Register

| ID | Risk | Affected Priority | Likelihood | Impact | Mitigation | Blocking? |
|---|---|---|---|---|---|---|
| **R-W1-01** | Duplikasi data madrasah saat menggabungkan import BRIVA, data siswa, & master counterparty | `P1-01`, `P1-03` | High | High | Jadikan `Counterparty` (`role='school'`) + `SchoolProfile` satu sumber kebenaran; tampilkan staging warning pada kecocokan nama/NPSN/BRIVA yang mirip. | Tidak (termitigasi desain) |
| **R-W1-02** | Kebingungan `AcademicYear` vs `FiscalPeriod` yang menyebabkan penagihan tertolak atau salah periode tutup buku | `P1-01`, `P1-03` | Medium | High | Pisahkan label UI secara eksplisit (*Tahun Pelajaran* untuk sumber siswa/tarif vs *Tanggal Terbit / Periode Fiskal* untuk pembukuan GL); kunci `FiscalPeriod` tetap otoritatif. | Tidak |
| **R-W1-03** | Celah tenant isolation di `TariffVersion` (tanpa `BelongsToTenant`) & `InvoiceService::updateDraft()` (tanpa cek `organization_id` item) | `P1-02`, `P1-03` | Medium | High | Wajib perbaiki kedua temuan tersebut pada tahap `P22.2` beserta negative cross-tenant HTTP/service test. | **Ya (gate `P22.2`)** |
| **R-W1-04** | Perubahan tarif baru menimpa nominal faktur atau tagihan historis | `P1-02` | Low | High | Kunci imutabilitas harga melalui `invoice_items.unit_price`/`amount` snapshot & larang edit tarif berstatus `ACTIVE` (wajib versi baru via Maker-Checker). | Tidak (terkontrol) |
| **R-W1-05** | Regresi pada alur eksisting `IURAN_SISWA` & ekspor BRIVA (`P17.1–P17.8`) saat memperluas `TuitionBillingBatchService` | `P1-03` | Medium | High | Pertahankan `billing_type_code = 'IURAN_SISWA'` sebagai mode default, pertahankan `school_student_enrollments` lock trigger, dan wajib luluskan seluruh suite `P171–P178` tanpa modifikasi ekspektasi. | Tidak (teruji regresi) |
| **R-W1-06** | Filter `school_level` di `TuitionBillingPanel` terus tidak berfungsi jika kontrak `school_level` vs `school_level_filter` tidak diselaraskan | `P1-03` | High *(eksisting)* | Medium | Seragamkan payload controller & service (`school_level_filter` / alias kompatibel) dan uji unit + E2E. | Tidak |
| **R-W1-07** | Batch double-issuance atau double-draft akibat klik ganda / retry jaringan | `P1-03` | Medium | High | Tambahkan `idempotency_key` pada `tuition_billing_batches` + `pg_advisory_xact_lock` + cek `ALREADY_BILLED` di bawah lock transaksi. | Tidak |
| **R-W1-08** | Kebocoran data lintas tenant atau XSS-to-PDF melalui DomPDF saat render invoice dari data impor | `P1-03` | Medium | High | Wajib set `isRemoteEnabled=false, isPhpEnabled=false`, escape Blade murni (`{{ }}`), dan validasi `organization_id` sebelum query item. | **Ya (gate `P22.4`)** |
| **R-W1-09** | Pembatalan faktur `issued` setelah dibayar sebagian atau di periode fiskal yang sudah ditutup | `P1-03` | Low | High | Pertahankan guard `InvoiceService::cancel()` (menolak faktur `PAID`/`PARTIALLY_PAID` & periode tertutup; reversal wajib via `JournalPostingService`). | Tidak |
| **R-W1-10** | Timeout / lonjakan memori saat mengunduh PDF massal (`141` madrasah dalam 1 batch) | `P1-03` | Medium | Medium | Gunakan chunking / pembersihan memori `gc_collect_cycles()` & tentukan batas wajar halaman unduhan sinkron vs asinkron. | Tidak |
| **R-W1-11** | Kontaminasi data historis Juli 2026 (`P0-08` `DEFERRED`) atau perubahan aturan akuntansi tanpa SK | Seluruh Wave 1 | Low | High | Larangan mutlak menyentuh saldo `2026-07` & larangan memposting GL di luar `JournalPostingService`; item `DECISION-DEPENDENT` diisolasi via `P22.0`. | **Ya (guardrail mutlak)** |

---

## 19. Proposed Test Strategy & Acceptance Criteria (`P1-01` – `P1-03`)

*Seluruh pengujian pada saat implementasi nanti WAJIB memisahkan SQLite (`Unit` + `Feature` non-PG) dari PostgreSQL 16.11 scratch cluster terisolasi (dilarang menyentuh `maarif_keuangan` & `maarif_keuangan_test` port `5432`).*

| Subfase | Cakupan Pengujian Wajib (Positif, Negatif, Security, Concurrency) | Test Layer | Kriteria Bukti Lulus |
|---|---|---|---|
| **`P1-01`** *(Madrasah & TA)* | • Create/Update terpadu `Counterparty` + `SchoolProfile` + `aliases` + `npwp`<br>• Validasi uniqueness (`code`, `briva_customer_id`, `briva_number`, `npsn` bila diaktifkan)<br>• Cross-tenant `403/404` pada upsert & lookup<br>• `AcademicYear` create, update, toggle active, & penolakan edit/hapus tahun yang telah direferensikan batch/enrollment<br>• Kompatibilitas `TuitionImportService` (BRIVA CSV & Enrollment XLSX)<br>• RBAC (`master_data.view/manage`, `tuition.view/manage_master`) & `audit_logs` | PHPUnit Feature (SQLite) + Vitest Component (`MasterCounterparty` / `TuitionMaster`) + Live E2E | 100% negative & positive pass; `audit_logs` lengkap; 0 data lintas tenant. |
| **`P1-02`** *(Produk & Tarif)* | • CRUD Produk/Unit/Grade-Band + toggle nonaktif produk (tetap terbaca di histori)<br>• Price Build-Up mismatch (`SUM(komponen) != harga` → HTTP `422`) & presisi BCMath/BigInt<br>• Resolver multi-tier (`product`, `school_level`, `grade_band`, `affiliation_status`, `effective_from/to`) + anti-overlap + `TariffSelfApprovalException` (termasuk `SUPER_ADMIN`)<br>• **Snapshot invariance:** Ubah/aktifkan tarif v2 → invoice lama tetap menyimpan `unit_price` & `amount` v1<br>• **Fix tenant `InvoiceService::updateDraft()`** & `TariffVersion` `BelongsToTenant`<br>• UI `ReceivableInvoicesPanel`: auto-fill `GET /tariffs/resolve`, live preview, Edit Draft | Unit + PHPUnit Feature + PG 16.11 Concurrent Tariff Activation + Vitest | 0 `(float)` cast; 0 cross-tenant leak; snapshot v1 100% utuh; Pint PASS. |
| **`P1-03`** *(General Billing & PDF)* | • `preview` → `createDraft` → `submit` → `approveAndIssue` untuk `IURAN_SISWA` (regresi `P171–P178`) DAN General Program (`eksemplar`, `dokumen`, `madrasah`, `grade_band`)<br>• Verifikasi perbaikan bug `school_level` filter<br>• Idempotency `Idempotency-Key` batch (`409` vs idempotent replay) & double-billing guard<br>• Penolakan batch gagal parsial pada `createDraft` + rollback penuh bila terjadi kegagalan di tengah `approveAndIssue`<br>• **Accounting Core:** 0 direct GL writes dari BatchService; 100% `InvoiceService::issue()` → `JournalPostingService` (`1210` tie-out `SubledgerGlReconciliationService`); Maker-Checker `DEC-002`; Period Lock (`FiscalPeriodService`)<br>• Settlement lanjutan di Payment Center (`P21.4/R`): partial payment, `allocateMulti`, overpayment `2200`, cancel invoice + journal reversal<br>• **PDF Invoice:** Generate single & batch PDF valid (`%PDF`), status `UNPAID`/`PARTIAL`/`PAID` akurat, escaping nama madrasah berbahaya (`<script>`/`<?php`), HTTP `403` tanpa izin, HTTP `404/403` lintas tenant, & audit log `INVOICE_PDF_EXPORTED` | Unit + Feature (SQLite) + **PG 16.11 Concurrency** (`approveAndIssue` race + `Idempotency-Key` race + period close lock order) + Vitest + Playwright Live E2E | Regresi penuh SQLite PASS (`exit=0` via Direct PHPUnit), PG concurrency `0` deadlock, tie-out `1210 = BALANCED`, Pint PASS. |

---

## 20. Subphase Acceptance Criteria & Final Acceptance Gates

Setiap subfase terotorisasi (`P22.1` s.d. `P22.4`) wajib memenuhi 10 gerbang penerimaan independen:
1. Ruang lingkup disetujui eksplisit oleh Product Owner (`P22.0` + otorisasi per subfase).
2. `Implementation Report` terdokumentasi dengan daftar file dan diff terukur.
3. *Independent Source Review* (verifikasi `0` shadow engine, `0` `(float)` moneter, `0` direct GL bypass).
4. Targeted Unit & Feature tests PASS.
5. Full Backend Regression (SQLite Direct PHPUnit `exit=0`).
6. Isolated PostgreSQL 16.11 integration & concurrency tests PASS (khususnya jika menyentuh locking, migrasi, atau trigger).
7. Tenant isolation & adversarial security checks PASS.
8. Frontend `vue-tsc --noEmit`, Vitest, & Vite build + Playwright Live E2E (untuk perubahan UI) PASS.
9. `0` Critical/Major defect terbuka.
10. Keputusan penerimaan eksplisit dari Product Owner sebelum subfase berikutnya dimulai.

---

## 21. Backlog Disposition (Non-Blocking Wave 0)

Berdasarkan ketetapan [`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md), enam item berikut berstatus **NON-BLOCKING** dan **TIDAK dicampurkan** ke dalam `P1-01`–`P1-03` tanpa instruksi terpisah:

| Backlog ID | Kategori Disposisi | Hubungan terhadap Wave 1 | Penjelasan |
|---|---|---|---|
| **`F-P215C-03`** (`FundMasterPanel.closeFund`) | **Tetap Non-Blocking (Terpisah)** | Tidak relevan langsung | Berada di modul Fund (`21xx`), tidak menghalangi Madrasah/Produk/Tarif/General Billing. |
| **`F-P215C-04`** (`AppSidebar.vue:219` status badge) | **Tetap Non-Blocking (Terpisah)** | Tidak menghalangi | Kosmetik status periode aktif di sidebar global; bisa dikerjakan pada sprint UI hygiene terpisah. |
| **`F-P215D-CL-01`** (`P151` empty-table EXPLAIN) | **Tetap Non-Blocking (Test Hygiene)** | Tidak relevan langsung | Terkait index planner test pada tabel `business_transactions`, tidak berdampak ke skema Wave 1. |
| **`F-P215D-CL-02`** (`artisan test --configuration` flag ganda) | **Runbook / Tetap Non-Blocking** | Relevan sebagai SOP Verifikasi | Gunakan `php vendor/phpunit/phpunit/phpunit --configuration=<custom.xml>` saat verifikasi Wave 1 agar `exit = 0`. |
| **`OBS-D04-01`** (Standardisasi `404` `PaymentReceipt` / `Invoice`) | **Tetap Non-Blocking (API Hygiene)** | Terpisah di jalur Payment Receipt | Tidak menghalangi pembuatan/penerbitan faktur Wave 1 (`P1-03` mengandalkan jalur Payment Center yang sudah `FINAL ACCEPTED`). |
| **`BL-P215C-API`** (Hardening reason nullable API legacy) | **Tetap Non-Blocking (API Hygiene)** | Tidak menghalangi | Untuk endpoint baru Wave 1 yang bersifat destruktif (seperti `cancel` batch/product), langsung terapkan validasi `reason` ketat sejak awal tanpa mengubah kontrak legacy. |

*(Catatan: perbaikan bug `TariffVersion` `BelongsToTenant`, `InvoiceService::updateDraft()` tenant check, dan `TuitionBillingPanel`/`Controller` `school_level_filter` merupakan temuan langsung di codebase area Wave 1 sehingga wajib menjadi bagian sah dari `P22.2` & `P22.3`.)*

---

## 22. Implementation Authorization Boundaries

- Dokumen ini merupakan **perencanaan teknis & hasil validasi read-only (`P22.0 Planning`)**, **BUKAN otorisasi implementasi**.
- Selama Product Owner belum menyetujui keputusan **`DEC-W1-01` s.d. `DEC-W1-05`** dan menerbitkan prompt otorisasi terpisah per subfase (dimulai dari **`P22.1` — `P1-01`**), developer/agent **DILARANG** menulis kode, test, seeder, maupun migration.
- Pekerjaan Wave 1 wajib menjaga agar Wave 2 (`P1-04` Allocation Automation, `P1-05` Kecamatan/Beneficiary Disbursement, `P1-06` Supplier AP) tetap *plug-compatible* namun belum diimplementasikan.

---

## 23. Final Acceptance Matrix (`W1-01` – `W1-25`) & Technical Recommendation

### 23.1 Verification Matrix

| ID | Acceptance Criteria | Expected | Actual Status | Bukti |
|---|---|---|---|---|
| `W1-01` | Git/repository baseline diperiksa | PASS | **PASS** | Section 3 (`main @ 3c97ef9`, `73` migrations, `0` diff awal & akhir) |
| `W1-02` | Seluruh dokumen roadmap relevan diperiksa | PASS | **PASS** | Section 4.2 (`01`, `02`, `05`, `06`, `07` + `OPEN_DECISIONS.md`) |
| `W1-03` | Phase 21 Final Sign-Off divalidasi | PASS | **PASS** | `PHASE_21_FINAL_SIGN_OFF_REPORT.md` (`FINAL ACCEPTED`) |
| `W1-04` | Existing domain architecture dipetakan | PASS | **PASS** | Section 5 (`14` domain lengkap model/tabel/service/UI) |
| `W1-05` | Tidak ada fitur existing yang diabaikan | PASS | **PASS** | Seluruh `backend/app/Domain`, controllers, `routes/api.php`, & `frontend/src` diinventarisasi |
| `W1-06` | P21 dependency matrix lengkap | PASS | **PASS** | Section 6.1 (P1-01..P1-03 vs P21 + daftar larangan redundansi) |
| `W1-07` | Accounting Core impacts dianalisis | PASS | **PASS** | Section 7 (verifikasi langsung alur `InvoiceService::issue() -> JournalPostingService`) |
| `W1-08` | P1-01 master data readiness dinilai | PASS | **PASS** | Section 8.2 (isi DB live tetap `NOT VERIFIED` sesuai larangan akses DB; skema & UI lengkap dinilai) |
| `W1-09` | Academic Year vs Fiscal Period dianalisis | PASS | **PASS** | Section 8.1 (tabel perbandingan 7 dimensi + bukti lintas tahun kalender) |
| `W1-10` | P1-02 product/pricing readiness dinilai | PASS | **PASS** | Section 9 (katalog, unit, grade-band, build-up, celah UI & tenant `updateDraft`) |
| `W1-11` | Historical price integrity dianalisis | PASS | **PASS** | Section 9.1 (`invoice_items` snapshot, `chk_invoice_items_amount_formula`, versioned tariff) |
| `W1-12` | P1-03 `TuitionBillingBatchService` diperiksa | PASS | **PASS** | Section 10.1 (`line 70` bug `school_level_filter`, `line 548` hardcode, `enrollment_id` NOT NULL) |
| `W1-13` | Receivable/payment integration dianalisis | PASS | **PASS** | Section 7 & 10.1 (`PaymentAllocationEngine::allocateMulti`, `CreditBalanceService`, `2200`) |
| `W1-14` | PDF generation/storage/security dianalisis | PASS | **PASS** | Section 10.2 (`dompdf ^3.1`, `php-qrcode ^6.0`, `PdfReportExporter` flags, watermark non-receipt) |
| `W1-15` | Migration/data impact dianalisis | PASS | **PASS** | Section 11 (klasifikasi dampak per subfase, kompatibilitas mundur, rollback) |
| `W1-16` | Tenant isolation dianalisis | PASS | **PASS** | Section 12.1 (`TariffVersion`, `InvoiceService::updateDraft`, PDF/import/batch security) |
| `W1-17` | Dependencies & sequence ditetapkan | PASS | **PASS** | Section 14 & 15 (`P22.0 -> P22.1 -> P22.2 -> P22.3 -> P22.4 -> P22.5`) |
| `W1-18` | Parallelization constraints dianalisis | PASS | **PASS** | Section 16 (template PDF/data vs larangan coding paralel di file bersama) |
| `W1-19` | PO decisions & open questions dicatat | PASS | **PASS** | Section 17 (`DEC-W1-01..05` pemblokir, `DEC-W1-06..09` non-pemblokir) |
| `W1-20` | Risk register dibuat | PASS | **PASS** | Section 18 (`R-W1-01` s.d. `R-W1-11`) |
| `W1-21` | Test strategy & acceptance criteria dibuat | PASS | **PASS** | Section 19 & 20 (`SQLite` vs isolated `PG 16.11` + 10 Final Acceptance Gates) |
| `W1-22` | Non-blocking backlog dipetakan | PASS | **PASS** | Section 21 (6 item backlog `PHASE_21_FINAL_SIGN_OFF_REPORT.md` tetap terisolasi) |
| `W1-23` | Tidak ada source/test/config/schema mutation | PASS | **PASS** | `0` mutasi kode, test, migrasi, konfigurasi, maupun database |
| `W1-24` | Git integrity awal & akhir konsisten | PASS | **PASS** | `HEAD` identik `3c97ef9`, `0` commit/push, hanya 1 file perencanaan baru |
| `W1-25` | Planning document lengkap & evidence-based | PASS | **PASS** | Seluruh 23 seksi wajib terisi dengan rujukan file, class, method, & line aktual |

### 23.2 Final Technical Recommendation

> ### **STATUS KESELURUHAN: `B. READY WITH PRODUCT OWNER DECISIONS`**

- **Boleh dimulai setelah otorisasi (`P22.0 -> P22.1`):** Penyusunan/implementasi **`P22.1` (`P1-01` — Master Terpadu Madrasah & Tahun Ajaran)** dapat segera diotorisasi begitu Product Owner memutuskan **`DEC-W1-01` s.d. `DEC-W1-04`**.
- **Belum boleh dimulai sekarang:** **`P1-02` (`P22.2`)**, **`P1-03` (`P22.3`–`P22.4`)**, maupun migrasi database apa pun — menunggu `P22.1` selesai & terverifikasi (untuk `P1-02`) serta pengesahan **`DEC-W1-05`** (dan **`DEC-W1-06..09`** sebelum UAT `P1-03`).
- **Backlog yang tidak boleh tercampur:** Seluruh 6 item non-blocking Wave 0 (`F-P215C-03`, `F-P215C-04`, `F-P215D-CL-01`, `F-P215D-CL-02`, `OBS-D04-01`, `BL-P215C-API`) serta penutupan buku Juli 2026 (`P0-08` `DEFERRED`).
- **Syarat Memulai Coding (`P22.1` Entry Gate):** Approval tertulis PO atas `DEC-W1-01..04`, otorisasi eksplisit scope `P22.1` saja, dan penyiapan database scratch SQLite/PostgreSQL terisolasi (terpisah dari port `5432`).

---

**FINAL HARD STOP:** Perencanaan Wave 1 selesai dalam mode strict read-only. Tidak ada kode, test, migration, konfigurasi, maupun operasi Git yang dijalankan. Menunggu keputusan Product Owner atas `DEC-W1-01..05` dan otorisasi subfase pertama (`P22.1`).
