# P21.5A — IMPLEMENTATION REPORT
## Backend Drill-Down Fix, Report Contracts & Core Financial Statement Renderers

- **Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap
- **Repository:** `ayebe51/Keuangan-Maarif`
- **Phase:** `P21.5A` (Controlled Implementation — Strict Scope)
- **Date:** 29 Desember 2026
- **Branch / HEAD:** `main` @ `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (plus preserved uncommitted `P21.1`–`P21.4R` & `P15.7-OH`)
- **Author Role:** Senior Software Architect, Financial Systems Analyst, & QA Lead
- **Gate Verdict:** **`IMPLEMENTATION COMPLETE — READY FOR INDEPENDENT VERIFICATION`**

---

## A. Executive Summary

Subfase **P21.5A** telah diselesaikan secara terkendali sesuai otorisasi Product Owner tanpa menyentuh `P21.5B`, `P21.5C`, `P21.5D`, `OBS-D04-01`, `OBS-P210-01`, Accounting Core, skema database, maupun database produksi `maarif_keuangan`.

Seluruh deliverable P21.5A telah diimplementasikan dan lulus seluruh gerbang pengujian:

1. **Perbaikan Bug Backend `BUG-RPT-01` (`ReportDrillDownService.php`):** Memperbaiki referensi atribut non-eksisten `$alloc->allocated_amount` (baris 608, temuan tambahan saat audit `P21.5A-0`) dan `$ra->allocated_amount` (baris 853) menjadi kolom database aktual `$alloc->amount` / `$ra->amount` pada model `ReceivableAllocation`, sambil mempertahankan output JSON key `allocated_amount` untuk backward compatibility 100%.
2. **Kontrak TypeScript Laporan (`frontend/src/types/reports.ts`):** Menambahkan interface TypeScript ketat yang mencerminkan 100% payload aktual backend (`BalanceSheetReportPayload`, `ActivityStatementReportPayload`, `CashFlowReportPayload`, `RealCashBreakdownReportPayload`, beserta sub-tipe nested dan `DrillDownTrigger`) tanpa `any` dan mempertahankan seluruh nominal sebagai string desimal.
3. **Empat Renderer Laporan Keuangan Utama Modular (`frontend/src/components/reports/renderers/`):**
   - `BalanceSheetReportView.vue` (Neraca — Aset, Liabilitas, Aset Neto ISAK 35, verifikasi persamaan akuntansi `Total Aset = Total Liabilitas + Total Aset Neto`).
   - `ActivityStatementReportView.vue` (Laporan Aktivitas Yayasan ISAK 35 — Pendapatan 4xxx, Beban 5xxx, Surplus/(Defisit), Rekonsiliasi Aset Neto Awal → Akhir).
   - `CashFlowReportView.vue` (Laporan Arus Kas — Operasi Masuk, Operasi Keluar, Arus Kas Bersih Operasi, Dana Terikat 21xx, Transfer Antar Rekening, dan Rekonsiliasi Saldo Kas terhadap GL `11xx`).
   - `RealCashBreakdownReportView.vue` (Rincian Kas Riil — seluruh 3 Kompartemen **Blok Merah Muda** resmi `DEC P20`, Posisi Kas per Rekening `by_cash_account`, Posisi Dana `by_fund`, Matriks Dana × Bank `fund_x_bank_matrix`, Posisi Program `by_program`, serta KPI lengkap tanpa `RINCIAN MAKMUR`).
4. **Integrasi `ReportsView.vue`:** Mengarahkan 4 report key utama (`balance-sheet`, `activity-statement`, `cash-flow`, `real-cash-breakdown`) ke komponen renderer modular dengan **0 raw `<pre>` JSON dump**, sambil mempertahankan 9 laporan lainnya, filter, RBAC, dan ekspor PDF/Excel tetap utuh.
5. **Hasil Pengujian Terverifikasi:**
   - Backend PHPUnit (8 report test suites): **`30/30` PASS (`809` assertions, `0` failed, `0` errors, `0` skipped)**.
   - Laravel Pint PSR-12: **`PASS` (`0` violations)**.
   - Frontend Vitest: **`17/17` files PASS, `70/70` tests PASS** (`64` existing + `6` baru P21.5A).
   - Vue Typecheck (`vue-tsc --noEmit`): **`0` errors (`PASS`)**.
   - Vite Production Build: **`PASS` (`1964` modules transformed, `8.85s`)**.

---

## B. Product Owner Decisions

Seluruh implementasi P21.5A mengikuti 5 keputusan final Product Owner yang disahkan sebelum coding:

| Decision ID | Keputusan Final Product Owner | Penerapan pada P21.5A |
|---|---|---|
| **`DEC-P215-01`** | Opsi A — P21.5 mencakup `P0-03` dan sisa `P0-07` (dikerjakan bertahap; otorisasi saat ini hanya `P21.5A`). | Hanya `P21.5A` dikerjakan; `P21.5B`–`P21.5D` tidak disentuh. |
| **`DEC-P215-02`** | `P21.4R` ditetapkan `FINAL ACCEPTED`. | Seluruh perubahan `P21.4R` dipertahankan utuh tanpa modifikasi. |
| **`DEC-P215-03`** | Opsi A — seluruh raw JSON debug pada `ForensicDrillDownDrawer` dihapus pada `P21.5B`. | `ForensicDrillDownDrawer.vue` sengaja **tidak diubah** pada P21.5A (menunggu otorisasi `P21.5B`). |
| **`DEC-P215-04`** | Alasan aksi destruktif minimal 10 karakter dengan `ConfirmDialog` (`P21.5C`). | Tidak disentuh pada P21.5A (menunggu otorisasi `P21.5C`). |
| **`DEC-P215-05`** | `OBS-D04-01` tetap di backlog terpisah. | `PaymentReceiptService.php` tidak disentuh. |

---

## C. Repository Baseline

Verifikasi dilakukan langsung terhadap workspace `d:\apss-source\Keuangan maarif`:

| Parameter | Nilai Aktual | Status |
|---|---|---|
| Branch | `main` | Verified |
| `HEAD` Commit | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | Verified |
| Migrations | `73` file (`0` migration baru dibuat) | Verified |
| Perubahan P21.1–P21.4R & P15.7-OH | Tetap utuh (uncommitted, zero reset/checkout/clean) | Verified |
| Production DB `maarif_keuangan` | `0` akses, `0` modifikasi | Enforced |
| Git Operations | `0` commit, `0` push, `0` branch/history mutation | Enforced |

---

## D. Files Changed

Daftar lengkap seluruh file yang dimodifikasi atau dibuat khusus untuk **P21.5A** (`9` file kode/test + `1` laporan ini):

| Status | File | Ringkasan Perubahan | Risiko Regresi |
|---|---|---|---|
| **Modified** | `backend/app/Domain/Report/Services/ReportDrillDownService.php` | Perbaiki 2 titik pembacaan kolom `ReceivableAllocation` (`$alloc->amount` pada baris 608 & `$ra->amount` pada baris 853) + normalisasi enum `status` pada baris 609. | Sangat rendah — backward-compatible JSON key `allocated_amount`, tidak mengubah query scoping/eager loading. |
| **Modified** | `backend/tests/Feature/ReportDashboardAndDrillDownTest.php` | Tambah test `test_receivable_allocation_drill_down_returns_exact_two_decimal_amount_enforces_isolation_and_is_read_only()` (`125000.50`, HTTP API, read-only DB count check, missing/orphan `source_id`, cross-tenant Org B isolation). | Nol — hanya menambah coverage test. |
| **Modified** | `frontend/src/types/reports.ts` | Tambah TypeScript interfaces lengkap sesuai kontrak aktual backend untuk Balance Sheet, Activity Statement, Cash Flow, Real Cash Breakdown, dan `DrillDownTrigger`. | Nol — additive type definitions, 0 perubahan pada tipe existing. |
| **Created** | `frontend/src/components/reports/renderers/BalanceSheetReportView.vue` | Renderer modular Neraca (Aset, Liabilitas, Aset Neto, verifikasi persamaan, drill-down akun). | Rendah — komponen terisolasi. |
| **Created** | `frontend/src/components/reports/renderers/ActivityStatementReportView.vue` | Renderer modular Laporan Aktivitas ISAK 35 (Pendapatan, Beban, Surplus/Defisit, Rekonsiliasi Aset Neto, drill-down akun). | Rendah — komponen terisolasi. |
| **Created** | `frontend/src/components/reports/renderers/CashFlowReportView.vue` | Renderer modular Laporan Arus Kas (5 seksi + Rekonsiliasi Kas vs GL + drill-down jurnal). | Rendah — komponen terisolasi. |
| **Created** | `frontend/src/components/reports/renderers/RealCashBreakdownReportView.vue` | Renderer modular Rincian Kas Riil (3 Kompartemen Blok Merah Muda, Kas per Rekening, Posisi Dana, Matriks Dana × Bank, Program, KPI lengkap). | Rendah — komponen terisolasi. |
| **Modified** | `frontend/src/views/reports/ReportsView.vue` | Integrasi 4 renderer modular untuk `balance-sheet`, `activity-statement`, `cash-flow`, `real-cash-breakdown`; reset `reportData = null` saat memuat ulang agar tidak ada stale payload; penambahan `data-testid="report-content-panel"`. | Rendah — 9 laporan lain, filter, RBAC, dan export tidak berubah. |
| **Created** | `frontend/tests/components/p21_5aCoreFinancialReportRenderers.spec.ts` | Suite Vitest 6 skenario berbasis fixture JSON backend aktual untuk 4 renderer + integrasi `ReportsView` + edge cases (empty, null, negative, >Rp 100M, bank-filtered, zero `<pre>`, zero `RINCIAN MAKMUR`). | Nol — test suite baru. |
| **Created** | `docs/phase_21/P21_5A_IMPLEMENTATION_REPORT.md` | Laporan implementasi dan verifikasi P21.5A (dokumen ini). | Nol — dokumentasi. |

---

## E. Backend Drilldown Bugfix (`BUG-RPT-01`)

### Masalah & Temuan Audit `P21.5A-0`
- **Temuan Awal:** `ReportDrillDownService::batchResolveJournalEvidence()` (baris 853) membaca `$ra->allocated_amount` pada model `ReceivableAllocation`.
- **Temuan Tambahan Saat Inspeksi Kode:** `ReportDrillDownService::drillDownReceivable()` (baris 608) ternyata juga memiliki bug yang sama persis (`Money::of($alloc->allocated_amount)->getAmount()`), serta mengembalikan enum `AllocationStatus` mentah pada field `status`.
- **Root Cause:** Kolom aktual pada tabel `receivable_allocations` (terverifikasi pada `backend/app/Domain/Receivable/Models/ReceivableAllocation.php`) adalah `amount` (cast `'decimal:2'`), bukan `allocated_amount`. Karena atribut `allocated_amount` bernilai `null`, `Money::of(null)->getAmount()` selalu menghasilkan `'0.00'`.

### Perubahan Dilakukan
- `ReportDrillDownService.php:608-609`:
  - `'allocated_amount' => Money::of($alloc->amount)->getAmount()`
  - `'status' => $alloc->status instanceof \BackedEnum ? $alloc->status->value : (string) $alloc->status`
- `ReportDrillDownService.php:853`:
  - `'allocated_amount' => Money::of($ra->amount)->getAmount()`
- **Backward Compatibility:** Key JSON output `allocated_amount` dipertahankan 100% sehingga seluruh consumer API existing (termasuk `ForensicDrillDownDrawer.vue:132`) langsung menerima nilai aktual tanpa breaking change.
- **Tenant Isolation & Read-Only:** Scoping `where('organization_id', $organizationId)` dan eager loading `with(['receivable:id,receivable_number,counterparty_id', 'receivable.counterparty:id,code,name'])` dipertahankan tanpa perubahan.

### Pembuktian Test
`ReportDashboardAndDrillDownTest::test_receivable_allocation_drill_down_returns_exact_two_decimal_amount_enforces_isolation_and_is_read_only()`:
- Menguji invoice `Rp 250.000,50` dengan alokasi parsial terverifikasi (Maker-Checker: `operatorA` mencatat penerimaan, `approverA` mengalokasikan) sebesar **`125000.50`**.
- Membuktikan `allocated_amount === '125000.50'` (bukan `'0.00'`) pada:
  1. `drillDown(TARGET_JOURNAL_ENTRY)` → Level 3 `evidence_chain[].domain_record.allocated_amount`
  2. `drillDown(TARGET_RECEIVABLE)` → `allocations[0].allocated_amount` dan `allocations[0].evidence_chain[].domain_record.allocated_amount`
  3. HTTP `GET /api/v1/reports/drill-down?target_type=journal_entry&target_id=...`
- Membuktikan **0 mutasi database** (`journal_entries`, `receivable_allocations`, `receivables`, `audit_logs` identik sebelum & sesudah GET).
- Membuktikan `source_id` yang tidak ada (`999999999`) menghasilkan `domain_record === null` secara aman.
- Membuktikan **cross-tenant isolation**: `ReceivableAllocation` milik Org B (`888888.88`, `Madrasah Rahasia Org B`) tidak pernah bocor ke hasil Org A bahkan jika `source_id` menunjuk ke ID Org B, dan direct drill-down ke `Receivable` Org B melempar `CrossTenantViolationException`.

---

## F. Report Contract / TypeScript Interfaces

Ditambahkan pada `frontend/src/types/reports.ts` berdasarkan inspeksi langsung 100% terhadap 4 PHP report service + `FundPositionService.php`:

- **Balance Sheet (`BalanceSheetReportService.php`):** `BalanceSheetAccountItem`, `BalanceSheetSectionGroup`, `BalanceSheetSummary`, `BalanceSheetReportPayload`.
- **Activity Statement (`ActivityStatementReportService.php`):** `ActivityStatementItem`, `ActivityStatementSummary`, `ActivityStatementNetAssets`, `ActivityStatementReportPayload`.
- **Cash Flow (`CashFlowReportService.php`):** `CashFlowItem`, `CashFlowSectionBucket`, `CashFlowTransferSection`, `CashFlowSummary`, `CashFlowReportPayload`.
- **Real Cash Breakdown (`RealCashBreakdownReportService.php` + `FundPositionService.php`):** `RealCashPinkBlockCompartment1`, `RealCashProgramPoolRow`, `RealCashPinkBlockCompartment3`, `RealCashPinkBlockBreakdown`, `RealCashAccountRow`, `RealCashFundRow`, `RealCashFundBankMatrixRow`, `RealCashBreakdownSummary`, `RealCashBreakdownReportPayload`.
- **Aturan Tipe:** Seluruh nominal uang bertipe `string` (atau `string | null` untuk field nullable seperti `receivables_1210_backing_21xx`, `employee_advances_1220_kasbon`, `net_economic_liquidity_with_ar_and_bon` saat `is_bank_filtered = true`), `0` penggunaan `any`, `0` perhitungan JS `Number` untuk uang.

---

## G. Balance Sheet Renderer (`BalanceSheetReportView.vue`)

- **Sumber Data:** `BalanceSheetReportService` (`assets`, `liabilities`, `equity`, `summary`, `as_of_date`).
- **Struktur Terimplementasi:**
  - Banner Verifikasi Persamaan Akuntansi (`Total Aset = Total Liabilitas + Total Aset Neto`) dengan 3 status eksplisit dari `summary.is_balanced`: **`Seimbang`**, **`Tidak Seimbang`**, atau **`Tidak Dapat Diverifikasi`**, plus tampilan `summary.variance`.
  - 4 kartu ringkasan (`Total Aset`, `Total Liabilitas & Dana Terikat`, `Total Aset Neto`, `Total Liabilitas + Aset Neto`).
  - Kolom kiri **ASET**: `Kas dan Bank`, `Piutang`, `Aset Lainnya`, dan footer `Total Aset`.
  - Kolom kanan **LIABILITAS** (`Dana Terikat (21xx)`, `Titipan / Unapplied Cash (2200)`, `Liabilitas Lainnya`, `Total Liabilitas`) dan **ASET NETO (ISAK 35)** (akun `3xxx`, rincian `AD-P01`: Aset Neto Dasar, Pendapatan Periode Berjalan `4xxx`, Beban Periode Berjalan `5xxx`, Surplus/(Defisit) Periode Berjalan, `Total Aset Neto`, dan `Total Liabilitas + Aset Neto`).
  - Tombol `Drill-Down` hanya pada baris akun dengan `account_id` valid (`emit('drillDown', 'account', item.account_id)`). `account_id` tidak ditampilkan sebagai kolom tabel.
  - Penanganan empty state dan nilai negatif (`text-[var(--bad)]`, `-Rp ...`).

---

## H. Activity Statement Renderer (`ActivityStatementReportView.vue`)

- **Sumber Data:** `ActivityStatementReportService` (`standard`, `summary`, `revenues`, `expenses`, `net_assets`).
- **Struktur Terimplementasi:**
  - Header standar pelaporan `ISAK 35 (Entitas Berorientasi Nonlaba)` dengan status pill `Surplus Periode` / `Defisit Periode` / `Impas (Rp 0,00)`.
  - 5 kartu ringkasan (`Total Pendapatan`, `Total Beban`, `Surplus / (Defisit)`, `Aset Neto Awal`, `Aset Neto Akhir`).
  - **Seksi A:** Pendapatan Yayasan (`4xxx`) dengan Kode Akun, Nama Akun (+ jumlah baris), Kelompok, Debit, Kredit, Jumlah, tombol `Drill-Down` (`account`), dan footer `Total Pendapatan`.
  - **Seksi B:** Beban Yayasan (`5xxx`) dengan struktur identik dan footer `Total Beban`.
  - **Seksi C & D:** Panel Rekonsiliasi Aset Neto (`Aset Neto Awal Tanpa Pembatasan` → `Surplus / (Defisit) Periode Berjalan` → `Aset Neto Akhir Tanpa Pembatasan`).
  - Tidak menampilkan `account_id` sebagai kolom staf.

---

## I. Cash Flow Renderer (`CashFlowReportView.vue`)

- **Sumber Data:** `CashFlowReportService` (`sections`, `summary`).
- **Struktur Terimplementasi:**
  - Banner Rekonsiliasi Saldo Kas terhadap GL `11xx` yang membaca langsung `summary.is_reconciled_to_gl` dari backend (`Terekonsiliasi dengan GL` / `Terdapat Selisih GL` / `Status Rekonsiliasi Tidak Tersedia`) — tidak pernah mengarang status sendiri.
  - 4 kartu ringkasan (`Saldo Kas Awal`, `Perubahan Kas Bersih`, `Saldo Kas Akhir (Arus Kas)`, `Saldo Kas Akhir (GL 11xx)`).
  - **Seksi A:** Arus Kas Operasional Masuk (`operating_inflows`).
  - **Seksi B & C:** Arus Kas Operasional Keluar (`operating_outflows`) + footer `C. Arus Kas Bersih dari Aktivitas Operasional` (`operating_net`).
  - **Seksi D:** Arus Kas Dana Terikat & Program `21xx` (`restricted_fund_flows`).
  - **Seksi E:** Transfer Antar Rekening Kas/Bank (`inter_account_transfers`, termasuk tampilan `gross_transfer_volume`).
  - **Seksi F:** Panel Rekonsiliasi Posisi Kas lengkap (`total_inflows`, `total_outflows`, `opening_cash_balance`, `net_cash_change`, `computed_ending_cash_balance`, `gl_ending_cash_balance`, `variance`).
  - Tombol `Drill-Down` pada setiap item jurnal dengan `journal_entry_id` valid (`emit('drillDown', 'journal_entry', item.journal_entry_id)`).

---

## J. Real Cash Breakdown Renderer (`RealCashBreakdownReportView.vue`)

- **Sumber Data:** `RealCashBreakdownReportService` (`summary`, `pink_block_breakdown`, `by_cash_account`, `by_fund`, `fund_x_bank_matrix`, `by_program`).
- **Struktur Terimplementasi:**
  - Banner Tie-Out GL (`is_tied_to_gl`, `gl_tie_out_variance`, `fund_subledger_gl_status`, `as_of_date`, referensi pedoman `RINCIAN KAS RIIL ($I$1:$O$88 Blok Merah Muda)`).
  - **KPI Utama (8 kartu):** Total Kas Riil (`11xx`), Dana Terikat (`21xx`), Titipan (`2200`), Spendable Free Cash, Piutang Madrasah (`1210` Backing `21xx`), Kasbon Karyawan (`1220`), Kas Setelah Program Aktif, dan GL Tie-Out Variance. Saat `is_bank_filtered = true`, field org-wide yang bernilai `null` (`1210`, `1220`, `net_economic_liquidity_with_ar_and_bon`) ditampilkan transparan sebagai `N/A (Filter 1 Rekening)`.
  - **Seksi A — Blok Merah Muda (3 Kompartemen Resmi `DEC P20`):**
    1. Kompartemen 1: Kewajiban Akrual Dana Terikat `21xx` (Total, Program Aktif, Historis, Komitmen, Saldo Kewajiban Tersedia, catatan resmi).
    2. Kompartemen 2: Pool Dana per Program (`compartment_2_program_pools`).
    3. Kompartemen 3: Jembatan Kas & Aset Non-Kas (`gl_cash_and_bank_11xx`, `spendable_free_cash`, `cash_after_active_programs`, `unapplied_cash_2200`, `net_unrestricted_cash_after_full_21xx`, `receivables_1210_backing_21xx`, `employee_advances_1220_kasbon`, `economic_cash_plus_receivables_less_21xx_2200`, `net_economic_liquidity_with_ar_and_bon`).
  - **Seksi B:** Posisi Kas per Rekening (`by_cash_account` + tombol `Drill-Down` target `account`).
  - **Seksi C:** Posisi Dana (`by_fund` + tombol `Drill-Down` target `fund`).
  - **Seksi D:** Matriks Dana × Rekening Bank (`fund_x_bank_matrix` + tombol `Drill-Down` target `fund`).
  - **Seksi E:** Ringkasan Posisi per Program (`by_program`).
  - **Kepatuhan `R14/L3`:** 0 referensi `RINCIAN MAKMUR` di seluruh komponen dan fixture.

---

## K. ReportsView Integration

Perubahan pada `frontend/src/views/reports/ReportsView.vue`:
- Mengimpor 4 renderer modular dan menautkannya secara eksplisit untuk `balance-sheet`, `activity-statement`, `cash-flow`, dan `real-cash-breakdown`.
- Menambahkan guard `!isStructuredCoreReport` pada blok generic fallback sehingga **keempat laporan utama tidak pernah lagi dapat jatuh ke `<pre>` raw JSON dump**.
- Menambahkan `reportData.value = null` di awal `loadReport()` untuk mencegah payload laporan sebelumnya terbaca singkat oleh renderer laporan baru saat pergantian tab.
- Mempertahankan 100%: route, endpoint, filter existing, tombol ekspor PDF/Excel (`report.export`), loading/error states, `ForensicDrillDownDrawer`, serta 9 laporan lainnya (scope `P21.5B`).

---

## L. Security & Architecture Compliance

| Kriteria Keamanan & Arsitektur | Bukti Verifikasi Aktual | Status |
|---|---|---|
| Single Accounting Core & Read-Only Reporting | 0 perubahan pada `JournalPostingService`, `GlReportQueryHelper`, dan seluruh service posting; endpoint tetap `GET` read-only. | **PASS** |
| RBAC `report.view`, `report.export`, & `throttle:report-export` | `ReportController.php` dan `routes/api.php` tidak diubah; `ReportApiAndRbacAuthorizationTest` & `AdversarialReportSecurityTest` lulus 100%. | **PASS** |
| Tenant Isolation | Terverifikasi pada `ReportDashboardAndDrillDownTest` termasuk cross-tenant `receivable_allocation` Org B -> Org A. | **PASS** |
| Zero `v-html` / XSS Safety | Grep statis pada 4 renderer, `ReportsView.vue`, dan `reports.ts`: **`0` kemunculan `v-html`**. Seluruh output memakai interpolasi Vue aman. | **PASS** |
| Zero Floating-Point Monetary Calculation | Grep statis pada `ReportDrillDownService.php` (`(float)\|(double)\|floatval`): **`0` kemunculan**. Grep statis pada 4 renderer & `reports.ts` (`parseFloat\|Number(`): **`0` kemunculan** (seluruh format & cek tanda memakai `useMoney()` BigInt cents). | **PASS** |
| Pengecualian Permanen `RINCIAN MAKMUR` (`R14/L3`) | Grep statis & assertion Vitest: **`0` kemunculan**. | **PASS** |
| Zero Migration & Zero Schema Change | `backend/database/migrations/*.php` tetap `73` file. | **PASS** |

---

## M. Backend Test Results

**Command:**
```powershell
cd backend; php artisan test tests/Feature/ReportDashboardAndDrillDownTest.php tests/Feature/GoldenGateReportTestSuiteTest.php tests/Feature/ReportFinancialStatementsTest.php tests/Feature/ReportApiAndRbacAuthorizationTest.php tests/Feature/AdversarialReportSecurityTest.php tests/Feature/ReportCashAndSubledgerTest.php tests/Feature/ReportCoreLedgerTest.php tests/Feature/ReportExportEngineTest.php
.\vendor\bin\pint --test app/Domain/Report/Services/ReportDrillDownService.php tests/Feature/ReportDashboardAndDrillDownTest.php
```

**Actual Output:**
- **PHPUnit (Isolated SQLite `:memory:`):**
  - `tests`: **`30`**
  - `passed`: **`30`**
  - `failed`: **`0`**
  - `errors`: **`0`**
  - `skipped`: **`0`**
  - `assertions`: **`809`**
  - `duration`: **`24.53s`** (`24,528 ms`)
- **Laravel Pint (`--test`):** **`{"tool":"pint","result":"passed"}`** (`0` violations)

*Catatan Lingkungan:* Eksekusi `php artisan test` dijalankan pada SQLite `:memory:` terisolasi (0 koneksi ke `maarif_keuangan` maupun `maarif_keuangan_test`). Full SQLite regression seluruh 874+ test adalah bagian dari gerbang `P21.5D`.

---

## N. Frontend Test Results

**Command:**
```powershell
cd frontend; npm run test -- --run
```

**Actual Output:**
- **Test Files:** **`17 passed (17)`**
- **Tests:** **`70 passed (70)`** (`64` existing tests + `6` new tests di `tests/components/p21_5aCoreFinancialReportRenderers.spec.ts`)
- **Failed / Skipped:** **`0`**
- **Duration:** **`14.95s`**

Rincian cakupan `p21_5aCoreFinancialReportRenderers.spec.ts`:
1. `BalanceSheetReportView`: seluruh kelompok Aset/Liabilitas/Aset Neto, nominal besar `Rp 100.298.965.020,50`, verifikasi `Seimbang`, tombol `Drill-Down` target `account`, 0 `account_id`, 0 `<pre>`.
2. `BalanceSheetReportView` edge cases: `Tidak Seimbang` (`-Rp 500,00`), `Tidak Dapat Diverifikasi`, dan empty state `{}`.
3. `ActivityStatementReportView`: ISAK 35 Pendapatan, Beban, Defisit negatif `-Rp 7.250.000,25`, Rekonsiliasi Aset Neto Awal → Akhir, `Drill-Down` target `account`, dan empty state.
4. `CashFlowReportView`: seluruh 5 seksi arus kas + Rekonsiliasi Kas, negatif `-Rp 4.250.000,00`, `Terekonsiliasi dengan GL`, `Terdapat Selisih GL`, `Status Rekonsiliasi Tidak Tersedia`, `Drill-Down` target `journal_entry`, dan empty state.
5. `RealCashBreakdownReportView`: 3 Kompartemen Blok Merah Muda, `by_cash_account`, `by_fund`, `fund_x_bank_matrix`, `by_program`, seluruh KPI utama, nilai negatif `-Rp 48.228.784,00`, `is_bank_filtered = true` (`N/A`), `Drill-Down` target `account` & `fund`, empty state, dan assertion **0 `RINCIAN MAKMUR`**.
6. `ReportsView` integrasi: pergantian keempat laporan utama dengan **0 `<pre>` di `[data-testid="report-content-panel"]`** dan eksekusi drill-down ke `/api/v1/reports/drill-down`.

---

## O. Typecheck & Build

**Commands:**
```powershell
cd frontend; npm run typecheck
cd frontend; npm run build
```

**Actual Output:**
- **`vue-tsc --noEmit`:** Exit code **`0`** (`0` TypeScript errors).
- **`vite build --configLoader native`:** Exit code **`0`** — **`✓ 1964 modules transformed`**, **`✓ built in 8.85s`**.

---

## P. Remaining Issues & Next Subphase Handoff

Item berikut **sengaja dipertahankan di luar P21.5A** sesuai batasan scope dan akan ditangani pada subfase berikutnya setelah persetujuan Product Owner:

1. **Scope `P21.5B` (Belum Dikerjakan):**
   - 9 laporan lainnya pada `ReportsView.vue` (`bank-book`, `bank-reconciliations`, `dashboard`, `general-ledger`, `general-journal`, `trial-balance`, `receivables`, `receivable-aging`, `fund-allocations`).
   - Penghapusan raw `<pre>` JSON dump pada Level 3 & Level 4 `ForensicDrillDownDrawer.vue` (`DEC-P215-03`).
   - Kontrol filter `include_zero_balance` / dimensi tambahan & deep-link `?report=real-cash-breakdown` dari `DashboardView.vue:319`.
2. **Scope `P21.5C` (Belum Dikerjakan):**
   - Penutupan sisa `P0-07` (`ConfirmDialog` ≥ 10 karakter pada 6 modul destruktif, bug casing `'OPEN'` → `'open'` di Settings, deduplikasi 3 KPI card di `FundMasterPanel.vue`).
3. **Scope `P21.5D` (Belum Dikerjakan):**
   - Pembaruan fixture mock lama di `p12_6ReconciliationsAndReports.spec.ts:199-208` ke real backend contract, full backend SQLite regression (`874+` tests), PostgreSQL report integration tests, dan Playwright Browser E2E.
4. **Out-of-Scope Backlog:** `OBS-D04-01` (`DEC-P215-05`), `OBS-P210-01`, dan `P0-08` (July 2026 period close — tetap `DEFERRED`).

---

## Q. P21.5A Gate Verdict

Verifikasi terhadap seluruh 18 kriteria acceptance gate P21.5A:

| # | Kriteria Acceptance Gate P21.5A | Status |
|---|---|---|
| 1 | Bug `allocated_amount` tertutup (2 titik di `ReportDrillDownService.php`) | **PASS** |
| 2 | Nilai drilldown menggunakan `receivable_allocations.amount` | **PASS** |
| 3 | Output JSON contract backward-compatible (`allocated_amount`) | **PASS** |
| 4 | TypeScript contract mencerminkan JSON backend aktual | **PASS** |
| 5 | Neraca tampil terstruktur (`BalanceSheetReportView.vue`) | **PASS** |
| 6 | Laporan Aktivitas tampil sesuai struktur ISAK 35 (`ActivityStatementReportView.vue`) | **PASS** |
| 7 | Arus Kas tampil terstruktur (`CashFlowReportView.vue`) | **PASS** |
| 8 | Rincian Kas Riil menampilkan seluruh 3 kompartemen Blok Merah Muda (`RealCashBreakdownReportView.vue`) | **PASS** |
| 9 | Tidak ada raw JSON fallback (`<pre>`) pada keempat laporan utama | **PASS** |
| 10 | Drilldown hanya ditampilkan jika didukung sumber valid (`account`, `journal_entry`, `fund`) | **PASS** |
| 11 | Tidak ada `v-html` | **PASS** |
| 12 | Tidak ada floating-point monetary calculation | **PASS** |
| 13 | Semua test terkait lulus (`30/30` PHPUnit + `70/70` Vitest + Pint PASS) | **PASS** |
| 14 | Vue typecheck (`0` errors) dan Vite build (`PASS`) lulus | **PASS** |
| 15 | Tidak ada migration baru (`73` tetap) | **PASS** |
| 16 | Tidak ada perubahan Accounting Core | **PASS** |
| 17 | Tidak ada akses/perubahan production database `maarif_keuangan` | **PASS** |
| 18 | Tidak ada perubahan di luar scope P21.5A | **PASS** |

### Final Gate Verdict

> **`IMPLEMENTATION COMPLETE — READY FOR INDEPENDENT VERIFICATION`**

**HARD STOP:** Eksekusi berhenti di sini. `P21.5B`, `P21.5C`, `P21.5D`, maupun Git commit/push **tidak akan dijalankan** sebelum menerima hasil independent verification dan persetujuan eksplisit Product Owner.
