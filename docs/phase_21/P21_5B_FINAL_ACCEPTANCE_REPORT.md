# P21.5B — INDEPENDENT FINAL ACCEPTANCE REPORT
## Nine Remaining Financial Reports, Structured Forensic Drill-Down Drawer, Filters & Navigation

- **Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap
- **Repository:** `ayebe51/Keuangan-Maarif`
- **Phase:** `P21.5B` (Remaining 9 Financial Reports & Forensic Drill-Down)
- **Mode:** `STRICT READ-ONLY INDEPENDENT VERIFICATION`
- **Auditor Role:** Independent Software Verification Auditor (Product Owner Acceptance Gate)
- **Verification Date:** 29 Desember 2026
- **Baseline:** Branch `main` @ `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (`73` migrations; uncommitted `P21.1`–`P21.5B` & `P15.7-OH` intact)
- **Final Acceptance Verdict:** **`FINAL ACCEPTED`**

---

## A. Executive Summary

Verifikasi independen menyeluruh (strict read-only) telah dilaksanakan terhadap implementasi **P21.5B** pada `ayebe51/Keuangan-Maarif`. Audit mencakup: (1) validasi integritas repository & ruang lingkup perubahan, (2) audit kontrak API backend PHP vs TypeScript & renderer Vue untuk seluruh **9 laporan baru P21.5B**, (3) audit refaktor 4-level `ForensicDrillDownDrawer.vue` (`DEC-P215-03` Opsi A — nol raw JSON), (4) reproduksi independen seluruh suite Vitest, Vue Typecheck, dan Vite Production Build, serta (5) verifikasi live browser Playwright Chromium terhadap API Laravel nyata di atas database SQLite scratch terisolasi (`scratch/p215b_e2e.sqlite`, 0 akses ke `maarif_keuangan` maupun `maarif_keuangan_test`) dengan inspeksi visual terhadap 8 screenshot.

**Ringkasan Hasil Verifikasi Independen:**
1. **Seluruh 13 Laporan Resmi Portal `/reports` Terverifikasi Live:** `4` renderer `P21.5A` (utuh tanpa regresi) + `9` renderer baru `P21.5B` tampil terstruktur langsung dari respons API Laravel nyata dengan **`0` `<pre>`**, **`0` `<details>`**, **`0` `[object Object]`**, **`0` `undefined`**, **`0` `RINCIAN MAKMUR`**, **`0` console errors**, dan **`0` failed HTTP requests**. Katalog tepat **13 laporan** (`tuition-matrix` tidak dimasukkan ke `/reports` dan tetap di modul `/tuition`).
2. **Kontrak API 9/9 Laporan Akurat 100%:** Seluruh 9 renderer memetakan field aktual dari service backend PHP (termasuk `invoices[]` + `by_counterparty[]` + GL `1210` tie-out pada `receivables`, unwrapping envelope `{ data }` + on-demand `/detail` pada `receivable-aging`, `bank_books[]` terpisah per rekening pada `bank-book`, dan read-only `sessions[]` tanpa aksi mutasi pada `bank-reconciliations`).
3. **`ForensicDrillDownDrawer.vue` (`DEC-P215-03` Opsi A) Lulus Penuh:** `0` `<pre>`, `0` `<details>`, `0` `JSON.stringify`, `0` `v-html`, dan `0` bypass role untuk `SUPER_ADMIN` maupun `AUDITOR`. Seluruh 10 `source_type` Level 3 + Level 4 (`bank_transaction` & `raw_source`) terverifikasi melalui inspeksi kode & Vitest, dengan 2 jalur representatif utama (`business_transaction` + Level 4 lengkap, serta `receivable_allocation` presisi `Rp 125.000,50` dari perbaikan `P21.5A`) terverifikasi visual di live Chromium.
4. **Filter, Deep-Link & Polish `P21.5A` Lulus Live:** `include_zero_balance`, filter dimensi (`fund_id`, `program_id`, `counterparty_id`), `Reset Filter`, isolasi parameter `receivable-aging` (terbukti hanya mengirim `as_of_date`, 0 kebocoran `fiscal_period_id`/`include_zero_balance`/`fund_id`), deep-link `/reports?report=real-cash-breakdown`, fallback query invalid ke `balance-sheet`, navigasi Back/Forward, CTA Dashboard Card 2, `OBS-P215A-01` (`dimmedCatalogButtonsAt250ms: 0`), dan `OBS-P215A-02` (grid 3/9, `0` horizontal overflow desktop `1440px` & mobile `390px`).
5. **Keamanan & RBAC Terverifikasi Live:** `ACCOUNTING_OPERATOR` (`report.view` tanpa `report.export`) terbukti tidak melihat tombol ekspor pada `/reports` dan ditolak dengan HTTP `403` oleh backend `GET /api/v1/reports/balance-sheet/export?format=pdf`.
6. **Temuan:** **`0` Critical**, **`0` Major**, **`0` Minor defect dalam scope P21.5B**. Ditemukan **`3` Observasi non-blocking** (`OBS-P215B-01` copy lama `"12 laporan resmi"` pada file luar scope `navigation.ts`/`admin.ts`, `OBS-P215B-02` perilaku retensi filter kompatibel lintas laporan, `OBS-P215B-03` mock lama `p12_6` yang dijadwalkan di `P21.5D`) serta batas cakupan verifikasi transparan (`NV-P215B-01`).

---

## B. Repository Integrity

**Evidence Type:** `VERIFIED BY COMMAND EXECUTION` + `VERIFIED BY SOURCE INSPECTION`

| Parameter | Sebelum Verifikasi | Sesudah Verifikasi | Status |
|---|---|---|---|
| Branch aktif | `main` | `main` | Identik |
| `HEAD` commit | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | Identik |
| Jumlah migration (`backend/database/migrations/*.php`) | `73` | `73` | Identik (`0` baru) |
| Perubahan backend PHP pada P21.5B | `0` file | `0` file (`ReportDrillDownService.php` hanya berisi 3 baris fix `P21.5A`) | Terverifikasi |
| 4 Renderer `P21.5A` (`BalanceSheet`, `ActivityStatement`, `CashFlow`, `RealCashBreakdown`) | Utuh (`timestamp 11.11.00–11.11.01`) | Utuh (tidak berubah) | Terverifikasi |
| Perubahan uncommitted `P21.1`–`P21.5A` & `P15.7-OH` | Utuh | Utuh (tidak tersentuh) | Terverifikasi |
| Production DB `maarif_keuangan` | `0` akses | `0` akses, `0` modifikasi | Patuh Guardrail |
| Test PostgreSQL DB `maarif_keuangan_test` | `0` akses | `0` akses, `0` modifikasi | Patuh Guardrail |
| Database isolasi verifikasi live browser | — | SQLite scratch luar repo (`.../scratch/p215b_e2e.sqlite`) | Patuh Guardrail |
| File baru yang ditulis di repository selama audit | — | Hanya `docs/phase_21/P21_5B_FINAL_ACCEPTANCE_REPORT.md` | Patuh Guardrail |
| Operasi Git destruktif (`commit`/`push`/`reset`/`clean`/`stash`) | `0` | `0` | Patuh Guardrail |

### Verifikasi Daftar File Ruang Lingkup P21.5B (15 File Implementasi/Test + 1 Dokumen)

Seluruh file yang dilaporkan pada Section D `docs/phase_21/P21_5B_IMPLEMENTATION_REPORT.md` cocok 1:1 dengan kondisi aktual working tree:

- **Modified (5 file):**
  1. `frontend/src/types/reports.ts`
  2. `frontend/src/services/reportsApi.ts`
  3. `frontend/src/components/reports/ForensicDrillDownDrawer.vue`
  4. `frontend/src/views/reports/ReportsView.vue`
  5. `frontend/src/views/dashboard/DashboardView.vue`
- **Created (11 file):**
  6. `frontend/src/components/reports/renderers/TrialBalanceReportView.vue`
  7. `frontend/src/components/reports/renderers/GeneralJournalReportView.vue`
  8. `frontend/src/components/reports/renderers/GeneralLedgerReportView.vue`
  9. `frontend/src/components/reports/renderers/BankBookReportView.vue`
  10. `frontend/src/components/reports/renderers/ReceivablesReportView.vue`
  11. `frontend/src/components/reports/renderers/ReceivableAgingReportView.vue`
  12. `frontend/src/components/reports/renderers/FundAllocationsReportView.vue`
  13. `frontend/src/components/reports/renderers/BankReconciliationReportView.vue`
  14. `frontend/src/components/reports/renderers/DashboardReportView.vue`
  15. `frontend/tests/components/p21_5bOperationalReportsAndForensicDrawer.spec.ts`
  16. `docs/phase_21/P21_5B_IMPLEMENTATION_REPORT.md`

Total renderer pada `frontend/src/components/reports/renderers/*.vue`: **13 file** (`4` P21.5A + `9` P21.5B). Tidak ditemukan perubahan tersembunyi di luar scope P21.5B.

---

## C. Acceptance Criteria Matrix

Status menggunakan standar baku: `PASS`, `FAIL`, `NOT VERIFIED`, `NOT APPLICABLE`.

| ID | Acceptance Criteria | Evidence | Test Result | Status | Finding |
|---|---|---|---|---|---|
| **AC-01** | Katalog `/reports` memuat tepat 13 laporan resmi (`4` P21.5A + `9` P21.5B) tanpa memasukkan `tuition-matrix`. | `OFFICIAL_REPORTS_CATALOG` (`reports.ts`), 13 file di `renderers/`, live Playwright 13/13 tab. | `13/13` laporan tampil; `tuition-matrix` absen dari `/reports`. | **PASS** | `OBS-P215B-01` (copy luar scope) |
| **AC-02** | `trial-balance` merender `opening/period/ending` Dr/Cr terpisah, balance check, dan drill-down `account`. | `TrialBalanceReportView.vue` vs `TrialBalanceReportService.php`, Vitest + live Playwright (`p215b_01`). | Balance check `SEIMBANG`, 8 kolom nominal, `0` `<pre>`. | **PASS** | — |
| **AC-03** | `general-journal` merender daftar jurnal collapsible, detail `lines[]` (0 `[object Object]`), pagination 25/hal, drill-down `journal_entry`. | `GeneralJournalReportView.vue` vs `GeneralJournalReportService.php`, Vitest + live Playwright (`p215b_02`). | `expandedLinesVisible: true`, `hasObjectObject: false`, `0` `<pre>`. | **PASS** | — |
| **AC-04** | `general-ledger` merender accordion per akun, `movements[]` dengan `running_balance` backend, drill-down `account`/`journal_entry`. | `GeneralLedgerReportView.vue` vs `GeneralLedgerReportService.php`, Vitest + live Playwright (`p215b_03`). | `expandedMovementsVisible: true` (akun `1120` + `Saldo Berjalan`). | **PASS** | — |
| **AC-05** | `bank-book` memisahkan `bank_books[]` per rekening BRI dengan `gl_summary`, `statement_summary`, dan `movements[]`. | `BankBookReportView.vue` vs `BankBookReportService.php`, Vitest + live Playwright (`p215b_04`). | Rekening terpisah per bank, `0` pencampuran mutasi. | **PASS** | — |
| **AC-06** | `receivables` membaca field aktual `invoices[]`, `by_counterparty[]`, & tie-out GL `1210`; faktur `partially_paid` tampil utuh. | `ReceivablesReportView.vue` vs `ReceivableSummaryReportService.php`, Vitest + live Playwright (`p215b_05`). | Faktur `INV/LPM/1/2026/03/00001` (`partially_paid`, sisa `Rp 124.999,50`) tampil akurat. | **PASS** | — |
| **AC-07** | `receivable-aging` unwrap envelope `{ data }` Phase 8 tanpa ubah backend, tampilkan 5 `AgingBucket`, `aggregation_integrity`, dan `/detail` on-demand. | `unwrapReceivableAgingEnvelope()` & `fetchReceivableAgingDetail()` (`reportsApi.ts`), `ReceivableAgingReportView.vue`, live Playwright (`p215b_06`). | Envelope unwrapped, 5 bucket tampil, `/detail` memuat `INV/LPM/1/2026/03/00001` (`detailLoaded: true`). | **PASS** | — |
| **AC-08** | `receivable-aging` tidak mengirim parameter tidak didukung (`fiscal_period_id`, `include_zero_balance`, `fund_id`, `program_id`). | `ReportsView.vue` (`usesPeriodRangeFilters: false`), Vitest + capture network live Playwright. | `capturedAgingUrls`: hanya `?as_of_date=2026-03-31`. | **PASS** | — |
| **AC-09** | `fund-allocations` merender `by_fund[]`, `allocations[]`, status GL `21xx`, dan drill-down `fund`/`journal_entry`. | `FundAllocationsReportView.vue` vs `FundAllocationReportService.php`, Vitest + live Playwright. | Render bersih, `0` `<pre>`, `0` error. | **PASS** | — |
| **AC-10** | `bank-reconciliations` merender ringkasan `sessions[]` secara read-only tanpa tombol mutasi/approve/reject/reopen. | `BankReconciliationReportView.vue` vs `BankReconciliationSummaryService.php`, Vitest + live Playwright. | Sesi tampil read-only, 0 tombol aksi mutasi, tautan `/reconciliations` aktif. | **PASS** | — |
| **AC-11** | `dashboard` merender 4 kuadran KPI, `integrity_status`, `recent_posted_journals[]`, dan report switcher valid. | `DashboardReportView.vue` vs `DashboardReportService.php`, Vitest + live Playwright. | 4 kuadran + jurnal terbaru tampil, `0` error. | **PASS** | — |
| **AC-12** | **`DEC-P215-03` Opsi A:** 100% penghapusan raw JSON (`0` `<pre>`, `0` `<details>`, `0` `JSON.stringify`) pada `ForensicDrillDownDrawer.vue` & seluruh portal `/reports` tanpa bypass role. | Static grep seluruh `components/reports/**`, `ReportsView.vue`, Vitest Group 2–4, live Playwright 13/13 + drawer Level 1–4. | `0` `<pre>`, `0` `<details>`, `0` `JSON.stringify` untuk semua role (termasuk `SUPER_ADMIN`). | **PASS** | — |
| **AC-13** | Forensic Drawer Level 3 mendukung seluruh 10 `source_type` terstruktur termasuk `receivable_allocation` presisi `Rp 125.000,50`. | `ForensicDrillDownDrawer.vue`, Vitest Group 2 (10/10 source types), live Playwright (`p215b_07` & `p215b_08`). | 10/10 via code+Vitest; 2/10 (`business_transaction` & `receivable_allocation` `Rp 125.000,50`) live browser. | **PASS** | `NV-P215B-01` (boundary note) |
| **AC-14** | Forensic Drawer Level 4 merender `bank_transaction` & `raw_source` (`raw_data` tabel key-value aman) tanpa `v-html` / XSS. | `ForensicDrillDownDrawer.vue`, Vitest XSS `<script>`/`<img>`, live Playwright (`p215b_07`). | `Bank BRI 010601003863308`, `REF-BRI-027`, `rekening-koran-mar-2026.xlsx`, `#27`, tabel `raw_data` aman. | **PASS** | — |
| **AC-15** | Filter baru (`include_zero_balance`, `fund_id`, `program_id`, `counterparty_id`, `Reset Filter`) berfungsi dan hanya tampil/terkirim pada laporan yang mendukung. | `ReportsView.vue` (`buildParams()`, `resetFilters()`), `OFFICIAL_REPORTS_CATALOG`, Vitest + live Playwright. | Parameter dikirim tepat sesuai kapabilitas tiap endpoint. | **PASS** | `OBS-P215B-02` |
| **AC-16** | Deep-link `/reports?report=real-cash-breakdown`, fallback query invalid ke `balance-sheet`, Back/Forward, dan CTA Dashboard Card 2. | `ReportsView.vue` (`parseReportQuery`, `watch route.query.report`), `DashboardView.vue`, Vitest + live Playwright. | `ctaHref: "/reports?report=real-cash-breakdown"`, `invalidFallbackOk: true`, `backWorked: true`, `forwardWorked: true`. | **PASS** | — |
| **AC-17** | `OBS-P215A-01` & `OBS-P215A-02` selesai tanpa regresi 4 renderer `P21.5A`. | `ReportsView.vue` (`usePageMotion(sectionRef, [])`, `lg:col-span-3/9`), live Playwright desktop `1440px` & mobile `390px`. | `dimmedCatalogButtonsAt250ms: 0`, `desktopOverflowX: false`, `mobileOverflowX: false`, 4 renderer `P21.5A` utuh. | **PASS** | — |
| **AC-18** | Keamanan: `0` `v-html`, `0` `parseFloat`, `0` `RINCIAN MAKMUR`, RBAC `report.view`/`report.export` ditegakkan UI & API. | Static grep, Vitest, live Playwright (`SUPER_ADMIN` vs `ACCOUNTING_OPERATOR` + `task-1775`). | `0` XSS/float/`RINCIAN MAKMUR`; `ACCOUNTING_OPERATOR` 0 tombol ekspor di `/reports` & HTTP `403` di API. | **PASS** | — |
| **AC-19** | Frontend Vitest, `vue-tsc --noEmit`, dan `npm run build` lulus tanpa error. | Eksekusi independen (`task-1721`). | Vitest `18/18` files (`74/74` tests PASS), `vue-tsc` `0` errors, Vite build `PASS` (`1982` modules). | **PASS** | — |
| **AC-20** | Isolasi tenant lintas organisasi pada endpoint report dan tidak ada perubahan backend/Accounting Core/migrations. | Inspeksi `GlReportQueryHelper`, `ReceivableAgingService`, `ReportController`, `git status` (`0` PHP diubah pada P21.5B, `73` migrations). | `0` perubahan backend; seluruh scoping tenant `organization_id` utuh. | **PASS** | `NV-P215B-01` (full backend regression di `P21.5D`) |

---

## D. API Contract Verification

**Evidence Type:** `VERIFIED BY SOURCE INSPECTION` + `VERIFIED BY AUTOMATED TEST` + `VERIFIED BY LIVE BROWSER`

Verifikasi silang langsung antara backend PHP controller/service, kontrak TypeScript di `frontend/src/types/reports.ts`, `frontend/src/services/reportsApi.ts`, dan 9 komponen renderer baru:

| # | Slug | Renderer Component | Backend Endpoint & Service | Envelope | Key Fields Verified | Live Browser Status | Findings |
|---:|---|---|---|---|---|---|---|
| 1 | `trial-balance` | `TrialBalanceReportView.vue` | `GET /api/v1/reports/trial-balance` (`TrialBalanceReportService`) | Flat | `summary.{is_balanced, total_opening_debit/credit, total_period_debit/credit, total_ending_debit/credit}`, `rows[]` | **PASS** (`p215b_01`) | None |
| 2 | `general-journal` | `GeneralJournalReportView.vue` | `GET /api/v1/reports/general-journal` (`GeneralJournalReportService`) | Flat | `summary`, `entries[].{id, entry_number, entry_date, description, lines[].{account_code, account_name, debit, credit, program_name}}` | **PASS** (`p215b_02`) | None |
| 3 | `general-ledger` | `GeneralLedgerReportView.vue` | `GET /api/v1/reports/general-ledger` (`GeneralLedgerReportService`) | Flat | `summary`, `accounts[].{account_id, code, name, opening_balance, closing_balance, movements[].{running_balance, journal_entry_id}}` | **PASS** (`p215b_03`) | None |
| 4 | `bank-book` | `BankBookReportView.vue` | `GET /api/v1/reports/bank-book` (`BankBookReportService`) | Flat | `summary`, `bank_books[].{bank_account, gl_summary, statement_summary, movements[]}` | **PASS** (`p215b_04`) | None |
| 5 | `receivables` | `ReceivablesReportView.vue` | `GET /api/v1/reports/receivables` (`ReceivableSummaryReportService`) | Flat | `summary`, `by_counterparty[]`, `by_billing_type[]`, `subledger_gl_reconciliation`, `reconciliation_status`, `invoices[]` | **PASS** (`p215b_05`) | None |
| 6 | `receivable-aging` | `ReceivableAgingReportView.vue` | `GET /api/v1/reports/receivable-aging` & `/detail` (`ReceivableAgingController` / `ReceivableAgingService`) | **`{ data: {...} }`** | `data.{as_of_date, summary.{not_yet_due, days_1_30, days_31_60, days_61_90, days_over_90, total_outstanding}, aggregation_integrity, by_counterparty[], by_billing_type[], by_billing_period[]}` + `/detail` `data[]` | **PASS** (`p215b_06`) | None |
| 7 | `fund-allocations` | `FundAllocationsReportView.vue` | `GET /api/v1/reports/fund-allocations` (`FundAllocationReportService`) | Flat | `summary.{allocated, committed, net_realized, gl_carrying_balance, available_balance}`, `reconciliation_status`, `gl_reconciliation`, `by_fund[]`, `allocations[]` | **PASS** | None |
| 8 | `bank-reconciliations` | `BankReconciliationReportView.vue` | `GET /api/v1/reports/bank-reconciliations` (`BankReconciliationSummaryService`) | Flat | `summary.{session_count, completed_count, balanced_count}`, `sessions[].{bank_account, statement_closing_balance, book_closing_balance, difference, status}` | **PASS** | None |
| 9 | `dashboard` | `DashboardReportView.vue` | `GET /api/v1/reports/dashboard` (`DashboardReportService`) | Flat | `cash_position`, `financial_position`, `period_performance`, `receivables_kpi`, `reconciliation_kpi`, `operational_queues`, `integrity_status`, `recent_posted_journals[]` | **PASS** | None |

**Catatan Khusus Verifikasi Kontrak:**
- **A. Receivables:** Backend `ReceivableSummaryReportService` mengembalikan `invoices[]` (bukan `receivables[]`), `by_counterparty[]`, dan `subledger_gl_reconciliation`. `ReceivablesReportView.vue` membaca `invoices[]` secara akurat; faktur berstatus `partially_paid` dengan sisa saldo (`INV/LPM/1/2026/03/00001`, tagihan `Rp 250.000,00`, dibayar `Rp 125.000,50`, sisa `Rp 124.999,50`) terbukti tampil lengkap dan tidak hilang.
- **B. Receivable Aging:** `unwrapReceivableAgingEnvelope()` di `frontend/src/services/reportsApi.ts` secara bersih mengekstrak `response.data` ketika bentuk respons adalah `{ data: { ... } }` dari `ReceivableAgingController::summary`, sekaligus tetap aman bila payload sudah flat. `fetchReceivableAgingDetail()` memanggil `/reports/receivable-aging/detail` secara on-demand dan menampilkan rincian faktur tanpa mengubah endpoint backend Phase 8.

---

## E. Forensic Drill-Down Verification (`DEC-P215-03` Opsi A)

**Evidence Type:** `VERIFIED BY SOURCE INSPECTION` + `VERIFIED BY AUTOMATED TEST` + `VERIFIED BY LIVE BROWSER` (parsial pada 2/10 source type)

### 1. Audit Penghapusan Raw JSON (`DEC-P215-03` Opsi A)
Pemindaian statis seluruh `frontend/src/components/reports/**`, `frontend/src/views/reports/ReportsView.vue`, `frontend/src/types/reports.ts`, dan `frontend/src/services/reportsApi.ts`:
- `<pre` elemen aktif: **`0`** (hanya 1 komentar HTML `<!-- ... ZERO raw <pre> JSON fallback -->` di `ReportsView.vue:522`).
- `<details` elemen aktif: **`0`**.
- `JSON.stringify`: **`0`**.
- Role-based debug bypass (`SUPER_ADMIN` / `AUDITOR` toggle): **`0`** — kepatuhan mutlak terhadap `DEC-P215-03` Opsi A.

### 2. Verifikasi 4 Level & Matriks 10 `source_type` Level 3

| Level / `source_type` | Status Inspeksi Kode (`ForensicDrillDownDrawer.vue`) | Status Vitest (`p21_5b` Group 2) | Status Live Browser (SQLite Scratch) | Bukti Aktual |
|---|---|---|---|---|
| **Level 1 & 2** (Account/Fund/Receivable → Journal Lines) | **PASS** | **PASS** | **PASS** | Navigasi `Trace ->` ke `journal_entry` teruji pada `JE-2026-00002` & `JE-2026-00006` (`p215b_07`, `p215b_08`). |
| **L3 #1:** `business_transaction` | **PASS** | **PASS** | **PASS** | Live browser (`p215b_07`): `BT-2026-00027`, `Transaksi Bisnis`, `Rp 18.500.000,00`. |
| **L3 #2:** `receivable_allocation` | **PASS** | **PASS** | **PASS** | Live browser (`p215b_08`): `Alokasi Pembayaran Piutang`, `Rp 125.000,50` (presisi `P21.5A`), `Faktur INV/LPM/1/2026/03/00001`, `MI Darwata Sindangbarang`. |
| **L3 #3:** `fund_allocation` | **PASS** | **PASS** | *Source + Vitest Only* | Terverifikasi struktur kartu & label di kode + Vitest (`NV-P215B-01`). |
| **L3 #4:** `fund_realization` | **PASS** | **PASS** | *Source + Vitest Only* | Terverifikasi struktur kartu & label di kode + Vitest (`NV-P215B-01`). |
| **L3 #5:** `fund_return` | **PASS** | **PASS** | *Source + Vitest Only* | Terverifikasi struktur kartu & label di kode + Vitest (`NV-P215B-01`). |
| **L3 #6:** `receivable` | **PASS** | **PASS** | *Source + Vitest Only* | Terverifikasi struktur kartu & label di kode + Vitest (`NV-P215B-01`). |
| **L3 #7:** `reconciliation_adjustment` | **PASS** | **PASS** | *Source + Vitest Only* | Terverifikasi struktur kartu & label di kode + Vitest (`NV-P215B-01`). |
| **L3 #8:** `payroll_run` | **PASS** | **PASS** | *Source + Vitest Only* | Terverifikasi struktur kartu & label di kode + Vitest (`NV-P215B-01`). |
| **L3 #9:** `payroll_disbursement` | **PASS** | **PASS** | *Source + Vitest Only* | Terverifikasi struktur kartu & label di kode + Vitest (`NV-P215B-01`). |
| **L3 #10:** `opening_balance` | **PASS** | **PASS** | *Source + Vitest Only* | Terverifikasi struktur kartu & label di kode + Vitest (`NV-P215B-01`). |
| **Level 4:** `bank_transaction` + `raw_source` (`raw_data`) | **PASS** | **PASS** | **PASS** | Live browser (`p215b_07`): `Bank BRI 010601003863308`, `REF-BRI-027`, `rekening-koran-mar-2026.xlsx`, sheet `BRI_308`, baris `#27`, tabel key-value `raw_data` aman (0 `<pre>`, 0 `v-html`). |

---

## F. Filters & Deep-Link

**Evidence Type:** `VERIFIED BY SOURCE INSPECTION` + `VERIFIED BY AUTOMATED TEST` + `VERIFIED BY LIVE BROWSER`

1. **Filter Dimensi & `include_zero_balance`:**
   - `ReportsView.vue` memuat opsi `bankAccounts`, `accounts`, `funds`, `programs`, dan `counterparties` melalui endpoint master data existing dengan fallback aman (`.catch(() => [])`) agar pengguna berizin `report.view` saja tidak mengalami crash.
   - `buildParams()` menyaring ketat setiap query parameter berdasarkan metadata `OFFICIAL_REPORTS_CATALOG` (`usesPeriodRangeFilters`, `usesAsOfDate`, `usesBankFilter`, `usesAccountFilter`, `usesFundFilter`, `usesProgramFilter`, `usesCounterpartyFilter`, `usesIncludeZeroBalance`).
   - Bukti network live Playwright pada `receivable-aging`: URL permintaan yang tertangkap hanya `GET /api/v1/reports/receivable-aging?as_of_date=2026-03-31` — **0 kebocoran** `fiscal_period_id`, `include_zero_balance`, `fund_id`, atau `program_id`.
2. **`Reset Filter`:** Tombol muncul saat `hasActiveFilterValue` bernilai `true`, mereset seluruh filter ke nilai default (`defaultAsOfDate`, string kosong, `include_zero_balance: false`), dan langsung memuat ulang laporan.
3. **Deep-Link & History Synchronization:**
   - `DashboardView.vue` Card 2 (*Buka Rincian Kas Riil*) terverifikasi live memiliki `href="/reports?report=real-cash-breakdown"` dan mendarat langsung di tab `Rincian Kas Riil (Blok Merah Muda)` dengan URL tepat `/reports?report=real-cash-breakdown`.
   - Query invalid (`/reports?report=nonexistent-report-xyz`) terverifikasi live fallback aman ke `balance-sheet` tanpa error konsol (`invalidFallbackOk: true`).
   - Navigasi browser `Back` dan `Forward` menyinkronkan `selectedReport` melalui watcher `route.query.report` tanpa double-fetch (`backWorked: true`, `forwardWorked: true`).
   - Proteksi race condition menggunakan `activeRequestToken` (`ReportsView.vue:218-237`) mencegah respons lambat menimpa laporan yang baru dipilih.

---

## G. Security & Data Integrity

**Evidence Type:** `VERIFIED BY SOURCE INSPECTION` + `VERIFIED BY AUTOMATED TEST` + `VERIFIED BY LIVE BROWSER`

| Kontrol Keamanan / Integritas | Hasil Verifikasi | Bukti Konkret |
|---|---|---|
| **XSS Prevention (`v-html`)** | **PASS** | `0` kemunculan `v-html` pada seluruh `components/reports/**`, `ReportsView.vue`, `reports.ts`, `reportsApi.ts`; payload `<script>alert(1)</script>` & `<img onerror=...>` di `raw_data` & deskripsi teruji ter-escape di Vitest Group 2. |
| **RBAC `report.view` vs `report.export` (UI & Backend)** | **PASS** | Diuji live (`task-1775`) menggunakan akun `op-p215b@maarif.test` (`ACCOUNTING_OPERATOR`, 32 permissions, memiliki `report.view`, **tidak** memiliki `report.export`): (1) Pada halaman `/reports`, blok `v-if="canExport"` menyembunyikan **seluruh (`0`)** tombol `Ekspor PDF` & `Ekspor Excel (.xlsx)`; (2) Request langsung `GET /api/v1/reports/balance-sheet/export?format=pdf` ditolak backend dengan **HTTP `403 Forbidden`**. *(Catatan investigasi: regex broad `/Ekspor PDF/i` pada run awal sempat menangkap 1 tombol Command Palette `navigation.ts:115` berlabel subtitle `"12 laporan resmi, drill-down 4 level & ekspor PDF/XLSX"`; verifikasi `outerHTML` pada `task-1775.log` membuktikan 0 tombol ekspor di `/reports`.)* |
| **Read-Only Financial Portal** | **PASS** | Seluruh 15 endpoint laporan di `backend/routes/api.php:194-207, 266-267` adalah `Route::get(...)`; `BankReconciliationReportView.vue` memiliki `0` aksi mutasi; `0` mutasi jurnal/database dari portal `/reports`. |
| **Monetary Precision (Zero Float)** | **PASS** | `0` kemunculan `parseFloat`, `(float)`, atau arithmetic floating-point pada seluruh file P21.5B; 100% menggunakan `useMoney()` (`BigInt` cents) & string nominal dari backend. |
| **`R14/L3` (`RINCIAN MAKMUR` Ban)** | **PASS** | `0` kemunculan di source code maupun DOM live 13/13 laporan (`hasRincianMakmur: false`). |
| **Tenant Isolation** | **PASS** | `0` file backend diubah oleh P21.5B; seluruh query laporan tetap melalui `GlReportQueryHelper`, `ReceivableAgingService`, dan middleware `TenantContext` (`organization_id`). |

---

## H. P21.5A Regression

**Evidence Type:** `VERIFIED BY SOURCE INSPECTION` + `VERIFIED BY AUTOMATED TEST` + `VERIFIED BY LIVE BROWSER`

1. **4 Renderer `P21.5A` Utuh:** `BalanceSheetReportView.vue`, `ActivityStatementReportView.vue`, `CashFlowReportView.vue`, dan `RealCashBreakdownReportView.vue` tidak mengalami modifikasi apa pun (timestamp identik dengan penutupan `P21.5A`).
2. **Vitest Suite `P21.5A`:** `tests/components/p21_5aCoreFinancialReportRenderers.spec.ts` lulus **`6/6` tests PASS** tanpa modifikasi assertion.
3. **Live Browser `P21.5A`:** Seluruh 4 laporan utama tampil normal dari API Laravel nyata (termasuk `real-cash-breakdown` via deep-link dari Dashboard Card 2) dengan `0` `<pre>`, `0` error.
4. **Penutupan `OBS-P215A-01` (Stagger Replay):** `ReportsView.vue:96` menggunakan `usePageMotion(sectionRef, [])` (mount-only) dan atribut `data-animate="row"` pada 13 tombol katalog telah dihapus. Pengukuran live Playwright mencatat **`dimmedCatalogButtonsAt250ms: 0`** setelah pergantian laporan.
5. **Penutupan `OBS-P215A-02` (Desktop Grid Width):** `ReportsView.vue:334-365` menggunakan split **`lg:col-span-3` / `lg:col-span-9`** (`min-w-0`). Pengukuran live Playwright mencatat **`desktopOverflowX: false`** (`1440×960`) dan **`mobileOverflowX: false`** (`390×844`).

---

## I. Test Evidence

### 1. Reproduksi Independen Frontend Automated Suite & Build (`task-1721`)

| Command | Environment | Result | Details |
|---|---|---|---|
| `cd frontend; npm run test -- --run` | Vitest (jsdom) | **PASS** | **`18/18` test files PASS**, **`74/74` tests PASS**, `0` failed, `0` skipped (`15.77s`), termasuk `p21_5b` (`4/4`), `p21_5a` (`6/6`), `p12_6` (`3/3`), `p12_2` (`7/7`). |
| `cd frontend; npm run typecheck` | `vue-tsc --noEmit` | **PASS** | Exit code `0`, **`0` TypeScript errors**. |
| `cd frontend; npm run build` | Vite Production Build | **PASS** | Exit code `0`, **`1982` modules transformed**, built in `9.26s`. |

### 2. Verifikasi Live Browser Playwright Chromium (`task-1748` & `task-1775`)

- **Environment:** Isolated Laravel dev server (`127.0.0.1:18000`) + Vite dev server (`127.0.0.1:5173`) terhubung ke database SQLite scratch sementara luar repo (`scratch/p215b_e2e.sqlite`, seeded via domain services untuk COA, BRI Giro 308, `BT-2026-00027` + `BankTransaction` + `raw_source` row `#27`, Faktur `INV/LPM/1/2026/03/00001` `partially_paid` dengan alokasi `125000.50`, dan sesi rekonsiliasi `in_progress`).
- **Hasil Pengujian Live:**
  - **13/13 laporan resmi** di `/reports`: `visible: true`, `preCount: 0`, `detailsCount: 0`, `hasObjectObject: false`, `hasUndefined: false`, `hasRincianMakmur: false`.
  - **Interactive expanders:** `general-journal` `expandedLinesVisible: true`; `general-ledger` `expandedMovementsVisible: true`; `receivable-aging` `detailLoaded: true`.
  - **Forensic Drawer Live:** `JE-2026-00002` (Level 1–4 lengkap) `opened: true`, `preCount: 0`, `detailsCount: 0`; `JE-2026-00006` (`receivable_allocation` `Rp 125.000,50`) `opened: true`, `preCount: 0`, `detailsCount: 0`.
  - **Deep-link & History:** `ctaHref: "/reports?report=real-cash-breakdown"`, `invalidFallbackOk: true`, `backWorked: true`, `forwardWorked: true`.
  - **RBAC (`task-1775`):** `ACCOUNTING_OPERATOR` (`report.view` tanpa `report.export`) → `0` tombol ekspor di `/reports`, API export → HTTP `403`.
  - **Runtime Cleanliness:** `consoleErrors: []`, `failedRequests: []`, `desktopOverflowX: false`, `mobileOverflowX: false`, `dimmedCatalogButtonsAt250ms: 0`.
- **8 Bukti Visual Screenshot (diperiksa langsung oleh auditor di direktori scratch luar repo):**
  - `p215b_01_trial_balance.png`, `p215b_02_general_journal_expanded.png`, `p215b_03_general_ledger_expanded.png`, `p215b_04_bank_book.png`, `p215b_05_receivables.png`, `p215b_06_receivable_aging_detail.png`, `p215b_07_forensic_drawer_level4.png`, `p215b_08_forensic_drawer_rec_alloc.png`.

---

## J. Findings

### Critical Findings
*Tidak ada (`0`).*

### Major Findings
*Tidak ada (`0`).*

### Minor Findings (Dalam Scope P21.5B)
*Tidak ada (`0`).*

### Observations (Non-Blocking)

| ID | Lokasi (File & Baris) | Kondisi Aktual | Dampak | Bukti | Rekomendasi |
|---|---|---|---|---|---|
| **`OBS-P215B-01`** | `frontend/src/router/navigation.ts:115` & `frontend/src/types/admin.ts:114` | Teks subtitle Command Palette (`"12 laporan resmi, drill-down 4 level & ekspor PDF/XLSX"`) dan deskripsi peran lama masih menyebut **"12 laporan resmi"**, padahal katalog resmi kini berjumlah **13 laporan** (termasuk `real-cash-breakdown`). | Kosmetik minor saja; tidak memengaruhi fungsi maupun katalog `/reports` (keduanya file di luar ruang lingkup perubahan `P21.5B`). | `task-1775.log` & `Select-String` pada `navigation.ts:115`, `admin.ts:114`. | Perbarui copy `"12 laporan resmi"` menjadi `"13 laporan resmi"` pada `P21.5C` atau `P21.5D`. |
| **`OBS-P215B-02`** | `frontend/src/views/reports/ReportsView.vue:115-190` | State reaktif `filters` dipertahankan saat pengguna berpindah tab laporan, sementara `buildParams()` menyaring parameter yang tidak didukung laporan tujuan. | Positif untuk kontinuitas periode/tanggal, namun filter dimensi seperti `fund_id` akan tetap terbawa jika berpindah antara dua laporan yang sama-sama mendukung `fund_id` hingga pengguna menekan `Reset Filter`. | Inspeksi kode `ReportsView.vue:158-203` & live Playwright. | Dapat diterima sesuai desain; tidak perlu diubah kecuali PO menghendaki reset otomatis filter dimensi saat pindah tab. |
| **`OBS-P215B-03`** | `frontend/tests/components/p12_6ReconciliationsAndReports.spec.ts:199-208` | Suite test lama Phase 12 masih menggunakan payload mock minimal untuk `balance-sheet` (`{ report_type: 'balance-sheet', summary: { total_assets: '25000000.00' } }`). | Tidak memengaruhi produksi karena kontrak penuh sudah diuji pada `p21_5a`, `p21_5b`, dan live browser. | Inspeksi file test & Section W `P21_5B_IMPLEMENTATION_REPORT.md`. | Segarkan mock payload saat `P21.5D` sesuai roadmap. |

### Verification Scope Boundaries (`Not Verified` / Non-Live Scope)

| ID | Area | Status Verifikasi Aktual | Alasan & Rujukan |
|---|---|---|---|
| **`NV-P215B-01`** | (1) Live browser klik individual untuk 8/10 `source_type` Level 3 (`fund_allocation`, `fund_realization`, `fund_return`, `receivable`, `reconciliation_adjustment`, `payroll_run`, `payroll_disbursement`, `opening_balance`); (2) Full backend PHPUnit regression & live PDF/XLSX binary export download. | 8/10 `source_type` Level 3 terverifikasi melalui **Source Inspection + Vitest Group 2** (2/10 utama terverifikasi **Live Browser**); backend PHP tidak berubah (`0` file diubah pada P21.5B, `0` migration). | Full backend SQLite (`874+` tests), PostgreSQL integration suite, dan Playwright E2E penuh dijadwalkan secara resmi sebagai gate penutup di **`P21.5D`**. |

---

## K. Final Acceptance Decision

Berdasarkan seluruh bukti verifikasi independen (inspeksi kode 1:1 terhadap 9 backend service, reproduksi Vitest `18/18` / `74/74` PASS, `vue-tsc` `0` errors, Vite build PASS, verifikasi live browser Playwright Chromium pada 13/13 laporan + Forensic Drill-Down Level 1–4 + RBAC + Deep-Link + 8 screenshot visual, serta `0` Critical/Major/Minor defect dalam scope P21.5B):

> ### Final Acceptance Verdict: **`FINAL ACCEPTED`**

**Keputusan Gate:**
1. Implementasi **P21.5B** dinyatakan **LULUS PENUH (`FINAL ACCEPTED`)** dan layak dikunci sebagai baseline lanjutan setelah `P21.5A`.
2. Seluruh guardrail strict read-only terpenuhi 100%: `0` file kode/test/migration diubah selama verifikasi, `0` akses ke `maarif_keuangan` maupun `maarif_keuangan_test`, dan `0` operasi Git destruktif.
3. **HARD STOP:** Auditor menghentikan pekerjaan di sini. Implementasi **`P21.5C`** (penutupan sisa `P0-07`: `ConfirmDialog` ≥ 10 karakter pada 6 modul destruktif, perbaikan casing `'OPEN'` → `'open'` Settings, deduplikasi KPI `FundMasterPanel.vue`, serta opsional pembaruan copy `OBS-P215B-01`), **`P21.5D`**, maupun Git commit/push **tidak dimulai** sebelum adanya otorisasi eksplisit dari Product Owner.
