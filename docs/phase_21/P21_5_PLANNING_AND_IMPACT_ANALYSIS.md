# P21.5 — PLANNING & TECHNICAL IMPACT ANALYSIS
## Post-P21.4R Roadmap, Remaining Wave 0 P0 Closure & Implementation Readiness

- **Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap
- **Repository:** `ayebe51/Keuangan-Maarif`
- **Phase:** `P21.5` (Planning & Impact Analysis — Strict Read-Only)
- **Date:** 29 Desember 2026
- **Baseline Commit:** `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (branch `main`, plus uncommitted `P21.1`–`P21.4R` & `P15.7-OH`)
- **Author Role:** Senior Software Architect, Financial Systems Analyst, Accounting Systems Analyst, & QA Lead
- **Mode:** `STRICT READ-ONLY PLANNING & TECHNICAL IMPACT ANALYSIS` (Zero code/test/schema/database/Git mutations)

---

## A. Executive Summary

Setelah penyelesaian **P21.1**, **P21.2**, **P21.3**, **P21.4**, **P21.4R**, **P15.7-OH**, dan **P15.7 Orphan Database Cleanup (`CLEANUP VERIFIED`)**, seluruh kontrol inti akuntansi dan alur penerimaan pembayaran Wave 0 telah diperkuat serta diverifikasi (`873/873` SQLite backend tests PASS, `14/14` PostgreSQL P21 concurrency PASS, `64/64` Vitest PASS, `27/27` Playwright E2E PASS, `0` delta pada `maarif_keuangan_test`, `0` akses produksi).

Audit langsung terhadap source code aktual membuktikan bahwa **tepat dua item P0 Wave 0** masih terbuka di lapisan operasional dan pelaporan:

1. **`P0-03` (OPEN — Prioritas Utama):**
   - Portal 13 Laporan Keuangan (`frontend/src/views/reports/ReportsView.vue`) ternyata **lebih parah daripada estimasi awal audit**: bukan hanya 4 laporan, melainkan **5 laporan resmi** (`balance-sheet`, `cash-flow`, `bank-book`, `bank-reconciliations`, dan `dashboard`) jatuh ke fallback `<pre>{{ JSON.stringify(reportData, null, 2) }}</pre>` (*raw JSON dump*) tanpa tombol drill-down; sementara **2 laporan lainnya** (`activity-statement` dan `real-cash-breakdown`) merender tabel datar generik yang memotong/menyembunyikan komponen krusial (struktur ISAK 35, Blok Merah Muda, matriks `fund_x_bank_matrix`, `by_cash_account`, `spendable_free_cash`, `1220` kasbon, dan GL tie-out).
   - `ForensicDrillDownDrawer.vue` masih menampilkan **3 blok `<pre>` raw JSON dump** pada Level 3 (`Sumber Domain`), Level 4 (`Mutasi Bank & Baris Impor Mentah`), serta `<details>` payload mentah.
   - **Bug backend nyata ditemukan saat inspeksi source code (`ReportDrillDownService.php:851`):** node Level 3 untuk `receivable_allocation` membaca `$ra->allocated_amount`, padahal nama kolom aktual di tabel `receivable_allocations` adalah `amount`, sehingga `Money::of(null)` selalu mengembalikan `'0.00'` (dan bug key yang sama juga ada di `ForensicDrillDownDrawer.vue:132`).
   - **Root cause mengapa bug ini lolos CI:** `frontend/tests/components/p12_6ReconciliationsAndReports.spec.ts:199-208` memalsukan mock response `balanceSheet` dengan flat `rows: [...]` (bukan shape aktual `assets`/`liabilities`/`equity`), sehingga test tidak pernah mengeksekusi jalur fallback `<pre>` JSON dump.

2. **`P0-07` (PARTIALLY OPEN — Penutupan Wave 0 UI Governance):**
   - Sebagian `P0-07` (dialog konfirmasi reversal piutang/alokasi/kredit minimal 10 karakter) telah ditutup pada `P21.4`.
   - Namun audit rekursif di seluruh `frontend/src/` membuktikan masih terdapat:
     - **Aksi destruktif 1-klik tanpa `ConfirmDialog`** (dengan alasan *hardcoded* atau `window.prompt()` native browser) di **6 komponen operasional**: `ReceivableInvoicesPanel.vue`, `FundAllocationsPanel.vue`, `FundOperationsPanel.vue`, `AllocationPoliciesPanel.vue`, `ReconciliationsView.vue`, dan `PayrollPwaAdminPanel.vue`.
     - **Bug casing status periode aktif (`'OPEN'` vs backend `'open'`)** di `ProfileSettingsPanel.vue:207` dan `SystemPreferencesPanel.vue:97`.
     - **Duplikasi 3 kartu KPI identik** pada halaman yang sama di `FundMasterPanel.vue:257-282` dan `331-356`.

**Rekomendasi Scope P21.5:**
Menjalankan **P21.5 (`P21.5A`–`P21.5D`)** selaras dengan struktur addendum `P21.0` untuk menutup **100% sisa Wave 0 P0 (`P0-03` + sisa `P0-07` + bugfix bedah `ReportDrillDownService.php:851` + optional `OBS-D04-01`)** dengan **0 migration database**, **0 perubahan skema**, dan **0 perubahan pada Accounting Core**.

**Verdict Kesiapan Perencanaan:** **`READY FOR PRODUCT OWNER APPROVAL`** (menunggu persetujuan eksplisit atas 5 keputusan Product Owner di Bagian P).

---

## B. Repository & Baseline Integrity

Verifikasi dilakukan langsung terhadap working directory `d:\apss-source\Keuangan maarif` melalui perintah read-only (`git branch --show-current`, `git rev-parse HEAD`, `git status --short`, penghitungan file migration):

| Parameter Baseline | Nilai Aktual Terverifikasi | Status |
|---|---|---|
| Branch aktif | `main` | Verified |
| `HEAD` commit | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | Verified |
| Jumlah migration (`backend/database/migrations/*.php`) | `73` file (`0` migration baru sejak baseline) | Verified |
| Modified tracked files (uncommitted `P21.1`–`P21.4R` + `P15.7-OH`) | `61` file (`49` backend, `12` frontend) | Verified |
| Untracked files/folders (artifacts & new P21 files) | `22` entri (termasuk `docs/phase_21/`, `docs/phase_15/P15_7_*`, `P21_*Test.php`, `MadrasahPaymentCenterPanel.vue`, `invoiceStatus.ts`, `Sumber/`, `feature_gap_audit/`, `financial_forensic_july*`) | Verified |
| Perubahan pada `P15.7-OH` | `2` file tracked (`PostgresRestoreDrillService.php`, `P157RestoreDrillTest.php`) + `2` laporan baru di `docs/phase_15/` | Verified |
| PostgreSQL immutability triggers (`maarif_keuangan_test`) | `15/15` aktif (terverifikasi terakhir pada `P15_7_ORPHAN_DATABASE_CLEANUP_REPORT.md`) | Verified (dari laporan P15.7) |
| Production database `maarif_keuangan` | `0` akses, `0` modifikasi | Enforced |
| Perubahan source/test/config selama perencanaan P21.5 | `0` file berubah; satu-satunya file baru adalah dokumen ini | Verified |

**Catatan Integritas Working Tree:**
Working tree **tidak bersih** secara sengaja karena seluruh perubahan `P21.1`–`P21.4R` dan `P15.7-OH` masih dalam status *uncommitted* sesuai kebijakan *no commit/push without explicit Product Owner authorization*. Tidak ditemukan perubahan liar di luar ruang lingkup fase-fase tersebut.

---

## C. Previous Phase Acceptance Status

Status seluruh fase pendahulu diverifikasi dari laporan resmi di `docs/phase_21/` dan `docs/phase_15/`:

| Fase / Workstream | Cakupan | Dokumen Bukti | Hasil Pengujian Terverifikasi | Status Acceptance |
|---|---|---|---|---|
| **P21.0** | Wave 0 Planning, Addendum & Pre-Gate | Rekap perencanaan P21.0 + Pre-Gate (`T1: 830/830`, `T2: 128/128`, `T3: 56/56`) | Pre-Gate PASS; `P0-08` di-defer oleh PO; `OBS-P210-01` dicatat read-only | **APPROVED (Planning Baseline)** |
| **P21.1** | `P0-01` Legacy Fund API Decommission (`410 Gone`) + `P0-06` Import `InvalidBankTransferContextException` | `docs/phase_21/P21_1_IMPLEMENTATION_REPORT.md` | Targeted + full regression PASS; `FundService` legacy methods hardened | **IMPLEMENTED & VERIFIED** *(menunggu Wave 0 final sign-off)* |
| **P21.2** | `P0-02` Manual Journal Control (`1210`/`2200`) + Reversal SoD (`DEC-002`) + Preservasi `program_id` | `docs/phase_21/P21_2_IMPLEMENTATION_REPORT.md` | Backend + Frontend Vitest + full regression PASS | **IMPLEMENTED & VERIFIED** *(menunggu Wave 0 final sign-off)* |
| **P21.3** | `P0-05` Allocation 4-Decimal Precision (`0.0025`) + Full-Settlement Gate + Relock & Restore on Reversal | `docs/phase_21/P21_3_IMPLEMENTATION_REPORT.md` | SQLite + PostgreSQL concurrency `PostgreSqlP213AllocationConcurrencyTest` PASS | **IMPLEMENTED & VERIFIED** *(menunggu Wave 0 final sign-off)* |
| **P21.4** | `P0-04` Open Filter (`partially_paid`), Madrasah Payment Center, `allocateMulti()`, 7 UI Contract Fixes, Partial `P0-07` | `docs/phase_21/P21_4_IMPLEMENTATION_REPORT.md` & `P21_4_FINAL_ACCEPTANCE_CLOSURE_REPORT.md` | Independent audit menemukan 4 blocker (`D-01`–`D-04`) + `C-M1` + `C-M2` | **NOT ACCEPTED → REMEDIATED IN P21.4R** |
| **P21.4R** | Remediasi `D-01` (Counterparty/Tenant), `D-02` (Payment Method Integrity), `D-03` (Exact Amount Match), `D-04` (404 Structured), `C-M1` (Idempotency Lifecycle), `C-M2` (State Preservation) | `docs/phase_21/P21_4R_IMPLEMENTATION_REPORT.md` & `P21_4R_FINAL_ACCEPTANCE_REPORT.md` | 64/64 Vitest, 27/27 Playwright E2E, 14/14 PG P21 concurrency, 0 TS errors, Vite build PASS; 1 kegagalan non-P21 (`OBS-P157-01`) | **CONDITIONAL ACCEPTED** *(kondisi `OBS-P157-01` kini telah selesai di P15.7-OH; siap dikukuhkan `FINAL ACCEPTED` oleh PO)* |
| **P15.7-OH** | Hardening `PostgresRestoreDrillService::dropDrillDatabase()` (`backend_type = 'client backend'`, bounded retry, allowlist/denylist) | `docs/phase_15/P15_7_RESTORE_DRILL_OPS_HYGIENE_REPORT.md` | **873/873 PASS** (`7,739` assertions, `0` failed, `0` skipped); 3x sequential drill PASS | **IMPLEMENTATION VERIFIED** |
| **P15.7 Orphan Cleanup** | Penghapusan terotorisasi 1 DB orphan `maarif_drill_20261229031616_eb405a` melalui hardened service | `docs/phase_15/P15_7_ORPHAN_DATABASE_CLEANUP_REPORT.md` | Target terhapus, `0` orphan tersisa, `maarif_keuangan_test` delta `0`, `15/15` trigger aktif, `0` akses prod | **CLEANUP VERIFIED** |

**Catatan Governance:** Tidak ada dokumen `P21_5` yang sebelumnya sudah disetujui di `docs/phase_21/`. Satu-satunya referensi terdahulu adalah rekomendasi pemecahan `P21.5A`–`P21.5D` pada *P21.0 Final Addendum* dan daftar awal di `feature_gap_audit/06_FEATURE_DEVELOPMENT_PRIORITY.md` & `07_RECOMMENDED_DEVELOPMENT_ROADMAP.md`.

---

## D. P0-01 to P0-08 Closure Matrix

Audit seluruh 8 temuan P0 dari baseline `P21.0` berdasarkan bukti source code aktual dan laporan acceptance:

| ID | Deskripsi Masalah (P21.0) | Fase Penanganan | Bukti Implementasi & Verifikasi Aktual | Status Aktual |
|---|---|---|---|---|
| **P0-01** | Bypass kontrol Fund Subledger `21xx` melalui 4 endpoint legacy Phase 4 (`/funds/{id}/allocate\|commit\|disburse\|return`) | `P21.1` | `backend/routes/api.php` & `FundController.php` mengembalikan HTTP `410 Gone` (`LEGACY_FUND_ENDPOINT_GONE`); `FundService.php` hardened; teruji di `P21_1_LegacyFundDecommissionAndBankTransferExceptionTest.php` + full suite `873/873 PASS`. | **IMPLEMENTED** *(terverifikasi teknis; menunggu formal acceptance bundle Wave 0)* |
| **P0-02** | Jurnal manual masih dapat membidik akun kontrol `1210`/`2200`; `SuperAdmin` bisa bypass reversal SoD; `program_id` hilang saat reversal | `P21.2` | `JournalEntryController::assertNoDirectControlAccountPosting()` memblokir `1210`, `2200`, `21xx`, `2300` (HTTP `422`); `ManualJournalModal.vue` & `journals.ts` sinkron; `JournalPostingService::reverse()` menghapus bypass `SuperAdmin` & mempertahankan `program_id`; teruji di `P21_2_ManualJournalControlAndReversalIntegrityTest.php`. | **IMPLEMENTED** *(terverifikasi teknis; menunggu formal acceptance bundle Wave 0)* |
| **P0-03** | Portal 13 Laporan Keuangan (`ReportsView.vue`) merender `<pre>` raw JSON dump untuk laporan utama & `ForensicDrillDownDrawer.vue` merender raw JSON dump di Level 3–4 | **Belum dikerjakan** | **Dikonfirmasi OPEN pada source code aktual:** **5 laporan** (`balance-sheet`, `cash-flow`, `bank-book`, `bank-reconciliations`, `dashboard`) jatuh ke `<pre>` JSON dump; **2 laporan** (`activity-statement`, `real-cash-breakdown`) terpotong/kehilangan struktur; Level 3 & 4 drilldown menggunakan `<pre>` JSON; plus **bug backend baru ditemukan** di `ReportDrillDownService.php:851` (`$ra->allocated_amount` → `'0.00'`). | **OPEN** *(Kandidat Utama P21.5)* |
| **P0-04** | Invoice berstatus `partially_paid` tidak muncul pada alokasi pembayaran; ketiadaan alur pembayaran madrasah & multi-invoice atomic | `P21.4` + `P21.4R` | `GET /api/v1/receivables?open_only=true`, `PaymentAllocationEngine::allocateMulti()`, `MadrasahPaymentCenterPanel.vue`, remediasi `D-01`–`D-04`, `C-M1`, `C-M2`; `873/873` backend, `14/14` PG concurrency, `64/64` Vitest, `27/27` Playwright E2E; kondisi `OBS-P157-01` selesai di `P15.7-OH`. | **IMPLEMENTED** *(Conditional Accepted di P21.4R; prasyarat teknis tertutup 100%, siap dikukuhkan `CLOSED` oleh PO)* |
| **P0-05** | Rate Allocation Policy 4 desimal (`0.0025`) terpotong ke `0.00`; Full-Settlement Gate tidak terbuka di seluruh jalur pelunasan; reversal tidak relock/restore entitlement | `P21.3` | `AllocationPolicyService.php`, `AllocationCalculationService.php`, `PaymentAllocationEngine.php`, `CreditBalanceService.php`, `ReceivableWaiverService.php`, `FundRealizationService.php`; teruji di `P21_3_AllocationPrecisionAndFullSettlementGateTest.php` + `PostgreSqlP213AllocationConcurrencyTest.php`. | **IMPLEMENTED** *(terverifikasi teknis; menunggu formal acceptance bundle Wave 0)* |
| **P0-06** | Missing import `InvalidBankTransferContextException` pada `BankTransferPostingCoordinator.php` memicu PHP Fatal Error | `P21.1` | Import ditambahkan pada `BankTransferPostingCoordinator.php`; diuji di `P21_1_LegacyFundDecommissionAndBankTransferExceptionTest.php` + full suite `873/873 PASS`. | **IMPLEMENTED** *(terverifikasi teknis; menunggu formal acceptance bundle Wave 0)* |
| **P0-07** | Aksi destruktif 1-klik tanpa `ConfirmDialog` & alasan *hardcoded*, bug casing `'OPEN'` vs `'open'` di Settings, dan duplikasi 3 KPI card di `FundMasterPanel.vue` | Sebagian di `P21.4`; **Sisa masih OPEN** | Reversal piutang/kredit sudah menggunakan `ConfirmDialog` (≥ 10 karakter) di `P21.4`. **Namun masih OPEN** di 6 modul destruktif (`ReceivableInvoicesPanel`, `FundAllocationsPanel`, `FundOperationsPanel`, `AllocationPoliciesPanel`, `ReconciliationsView`, `PayrollPwaAdminPanel`), bug `'OPEN'` di `ProfileSettingsPanel.vue:207` & `SystemPreferencesPanel.vue:97`, serta duplikasi 3 kartu KPI di `FundMasterPanel.vue:257-282` & `331-356`. | **OPEN (PARTIAL)** *(Kandidat Pendamping P21.5)* |
| **P0-08** | UAT dan penutupan periode historis Juli 2026 (`closePeriod('2026-07')`) | Di-defer oleh PO | Secara resmi dicabut dari Wave 0 development acceptance gate sesuai *Scope Clarification — July 2026 Data is Reference Only* & *P21.0 Final Addendum*. Data Juli 2026 hanya referensi proses bisnis. | **DEFERRED** *(Out of Development Scope)* |

---

## E. Remaining Backlog Inventory

Selain `P0-03` dan sisa `P0-07`, berikut inventarisasi seluruh temuan non-P0 dan backlog teknis yang terverifikasi pada repository saat ini:

| Backlog ID | Kategori | Sumber Temuan | Lokasi Aktual | Dampak | Rekomendasi Penempatan |
|---|---|---|---|---|---|
| **BUG-RPT-01** | Bug Integritas Data Drilldown | Inspeksi source code P21.5 | `backend/app/Domain/Report/Services/ReportDrillDownService.php:851` & `frontend/src/components/reports/ForensicDrillDownDrawer.vue:132` | Nominal `receivable_allocation` di Level 3 drilldown selalu tampil **`Rp 0,00`** karena membaca `$ra->allocated_amount` (kolom asli: `amount`). | **Masuk P21.5 (`P21.5A`)** — 1 baris perbaikan kritis langsung di domain `P0-03` |
| **BUG-RPT-02** | Test Mock Drift | Inspeksi source code P21.5 | `frontend/tests/components/p12_6ReconciliationsAndReports.spec.ts:199-208` | Mock `balanceSheet` memakai flat `rows: [...]` yang tidak sesuai kontrak aktual `BalanceSheetReportService`, menutupi kegagalan render JSON dump di CI. | **Masuk P21.5 (`P21.5D`)** — perbarui fixture ke kontrak backend asli |
| **OBS-D04-01** | Konsistensi API Error | `P21_4R_FINAL_ACCEPTANCE_REPORT.md` | `backend/app/Domain/Receivable/Services/PaymentReceiptService.php:42` | `registerFromBankTransaction()` masih memakai `->firstOrFail()` (raw `ModelNotFoundException`) alih-alih `BankTransactionNotFoundException` terstruktur (`BANK_TRANSACTION_NOT_FOUND`). | **Opsional P21.5** (jika disetujui PO pada `DEC-P215-05`) atau backlog minor terpisah |
| **OBS-P210-01** | Test Infrastructure Hygiene | Investigasi Post Pre-Gate P21.0 | 5 legacy PostgreSQL test suites (`PostgreSql*Test.php`) meninggalkan residual rows di `maarif_keuangan_test` | Tidak memblokir eksekusi test, namun meninggalkan data sisa setelah run legacy PG test. | **Out of Scope P21.5** — workstream Test Hygiene terpisah |
| **TD-UI-PRE** | Raw `<pre>` di Modul Non-Laporan | Scan rekursif `frontend/src/` | `AuditTrailPanel.vue:191,195` (`old_values`/`new_values`), `BankTransactionPanel.vue:376` (`raw_data`), `PendingPostingPanel.vue:590` (`posting_error`) | Layak untuk inspeksi forensik admin; bukan laporan keuangan end-user. | **Out of Scope P21.5** (Low priority / UX polish) |
| **WAVE 1–5** | Fitur Bisnis Baru dari Feature Gap Audit | `feature_gap_audit/07_RECOMMENDED_DEVELOPMENT_ROADMAP.md` | Master Data Madrasah/Produk/Tarif, Bulk Billing Multi-Produk, Supplier Subledger, Kasbon (`1220`) & Cash Opname, Persediaan/Distribusi, Domain 14 (WA/Telegram + AI Receipt OCR) | Pengembangan fungsional jangka menengah setelah Wave 0 stabilization tuntas 100%. | **Out of Scope P21.5** (Fase `P22+` setelah Wave 0 selesai & di-commit) |

---

## F. Source Code Evidence

Seluruh bukti berikut diverifikasi langsung dari file aktual pada working tree (tidak menyalin dari laporan lama tanpa pengecekan ulang).

### F.1 Bukti `P0-03`: Audit Kontrak 13 Laporan Keuangan (`Backend` vs `ReportsView.vue`)

Mekanisme deteksi tabel di `frontend/src/views/reports/ReportsView.vue:91-110` hanya mencari 9 properti array tingkat atas:
`rows`, `lines`, `entries`, `accounts`, `by_fund`, `by_counterparty`, `reconciliations`, `receivables`, `items`.
Jika tidak cocok, template di `ReportsView.vue:420-429` jatuh ke:
```html
<pre class="overflow-x-auto rounded-xl bg-[var(--well)] p-4 text-xs font-mono-num text-[var(--ink-2)] max-h-[540px]">{{ JSON.stringify(reportData, null, 2) }}</pre>
```
Selain itu, `summaryCards` (`ReportsView.vue:76-89`) memotong `Object.entries(summary)` dengan `.slice(0, 8)`, dan tidak me-render kunci bersarang (*nested objects*).

Hasil audit satu per satu atas **seluruh 13 laporan resmi**:

| # | Report Key | Backend Service & Struktur Payload Aktual | Perilaku Aktual di `ReportsView.vue` | Masalah Konkret Terverifikasi |
|---|---|---|---|---|
| 1 | `balance-sheet` | `BalanceSheetReportService.php:145-190`: `assets.{cash_and_bank, receivables, other_assets, total_assets}`, `liabilities.{restricted_funds, unapplied_cash, other_liabilities, total_liabilities}`, `equity.{items, base_equity_total, current_period_revenue/expense/surplus_deficit, total_equity}`, `summary` (`12` keys) | **`<pre>` RAW JSON DUMP** (`primaryRows = []`) | **CRITICAL:** Laporan Neraca utama tidak terbaca staf keuangan, `0` tombol drill-down, `summary` terpotong di 8/12 key, tidak menampilkan persamaan `Aset = Liabilitas + Aset Neto`. |
| 2 | `activity-statement` | `ActivityStatementReportService.php:158-183`: `revenues.{items, total}`, `expenses.{items, total}`, `surplus_deficit`, `net_assets.{opening_unrestricted, opening_restricted, opening_total, surplus_deficit, ending_total}`, `rows` (flat gabungan), `summary` (`10` keys) | Tabel datar 8 kolom generik | **HIGH:** Mengabaikan klasifikasi ISAK 35 (`Pendapatan`, `Beban`, `Surplus/Defisit`, `Rekonsiliasi Aset Neto Awal → Akhir`), mengekspos kolom internal `account_id`, memotong 2/10 summary keys. |
| 3 | `cash-flow` | `CashFlowReportService.php:260-285`: `sections.{operating_inflows, operating_outflows, operating_net, restricted_fund_flows, inter_account_transfers}`, `summary` (`11` keys incl. `opening_cash_balance`, `net_cash_change`, `closing_cash_balance`, `gl_closing_cash_balance`, `is_reconciled`) | **`<pre>` RAW JSON DUMP** (`primaryRows = []`) | **CRITICAL:** Laporan Arus Kas jatuh penuh ke raw JSON, `0` tombol drill-down, `summary` terpotong 8/11 keys (menyembunyikan indikator rekonsiliasi GL kas). |
| 4 | `real-cash-breakdown` | `RealCashBreakdownReportService.php:226-254`: `by_cash_account`, `pink_block_breakdown` (3 kompartemen Blok Merah Muda resmi `DEC P20`), `by_fund`, `by_program`, `fund_x_bank_matrix`, `summary` (`18` keys incl. `total_real_cash`, `restricted_funds_total`, `unapplied_cash_2200_total`, `spendable_free_cash`, `receivables_1210_backing_21xx`, `employee_advances_1220_kasbon`, `gl_tie_out_variance`) | Hanya merender `by_fund` datar + 8/18 summary keys | **CRITICAL:** Menyembunyikan 100% **Blok Merah Muda (`pink_block_breakdown`)**, posisi kas per rekening BRI (`by_cash_account`), matriks `fund_x_bank_matrix`, kas bebas (`spendable_free_cash`), kasbon `1220`, dan `by_program`. |
| 5 | `trial-balance` | `TrialBalanceReportService.php`: `rows` (`account_id`, `account_code`, `account_name`, `opening_debit/credit`, `period_debit/credit`, `ending_debit/credit`), `summary` | Tabel generik (tampil, tetapi kolom internal `account_id` ikut tampil & tidak berformat kolom berpasangan) | **MEDIUM:** Fungsional dasar berjalan, namun layout kolom debit/kredit dan label Bahasa Indonesia perlu dirapikan serta tombol drill-down lebih jelas. |
| 6 | `general-ledger` | `GeneralLedgerReportService.php:176-205`: `accounts[]` (tiap item berisi `opening_balance`, `period_debit`, `period_credit`, `closing_balance`, `movement_count`, dan nested array `movements[]`) | Tabel datar `accounts` dengan kolom `movements` merender `[object Object],...` / raw string | **HIGH:** Array bersarang `movements[]` tidak di-render sebagai sub-tabel mutasi buku besar per akun (running balance tidak terlihat di UI!). |
| 7 | `general-journal` | `GeneralJournalReportService.php:123-164`: `entries[]` (tiap item berisi metadata jurnal + nested array `lines[]`, `fiscal_period`, `posted_by`, `source_types`) | Tabel datar `entries` dengan kolom `lines` & `fiscal_period` merender object mentah | **HIGH:** Baris debit/kredit jurnal (`lines[]`) tidak tampil terstruktur di UI; staf tidak bisa membaca akun mana yang didebit/dikredit per jurnal. |
| 8 | `bank-book` | `BankBookReportService.php:237`: `bank_books[]` (tiap rekening berisi `opening_balance`, `total_inflow`, `total_outflow`, `closing_balance`, `gl_closing_balance`, `entries[]`) | **`<pre>` RAW JSON DUMP** (`bank_books` tidak ada di `primaryRows`) | **CRITICAL:** Buku Kas & Bank jatuh 100% ke raw JSON dump! |
| 9 | `receivables` | `ReceivableSummaryReportService.php`: `by_counterparty[]`, `receivables[]`, `summary` | Hanya menampilkan `by_counterparty` datar; tab/rincian `receivables[]` tidak tampil | **MEDIUM:** Ringkasan tampil, namun rincian faktur & aging tidak dapat ditelusuri langsung di halaman laporan. |
| 10 | `fund-allocations` | `FundAllocationReportService.php`: `by_fund[]`, `allocations[]`, `summary` | Hanya menampilkan `by_fund` datar; daftar `allocations[]` tidak tampil | **MEDIUM:** Ringkasan dana tampil, namun daftar alokasi detail & tombol drill-down per dana perlu dirapikan. |
| 11 | `bank-reconciliations` | `BankReconciliationSummaryService.php:105`: `sessions[]`, `summary` | **`<pre>` RAW JSON DUMP** (`sessions` tidak ada di `primaryRows`, hanya mengecek `reconciliations`) | **CRITICAL:** Ringkasan Rekonsiliasi Bank jatuh 100% ke raw JSON dump! |
| 12 | `dashboard` | `DashboardReportService.php:144`: `cash_position`, `financial_position`, `period_performance`, `receivables_kpi` | **`<pre>` RAW JSON DUMP** (tidak punya flat array) | **CRITICAL:** Ringkasan Eksekutif di `/reports` jatuh 100% ke raw JSON dump! |
| 13 | `tuition-matrix` | `TuitionMatrixReportService.php` (`GET /api/v1/tuition/reports/matrix`) | Tersedia di katalog/modul terpisah (`OFFICIAL_REPORTS_CATALOG` memuat 13 item; periksa mapping katalog `types/reports.ts`) | **LOW/VERIFY:** Verifikasi konsistensi antara 12 laporan `ReportController` + ke-13 di `OFFICIAL_REPORTS_CATALOG` (termasuk `activity-statement` sebagai #13). |

### F.2 Bukti `P0-03`: Raw JSON Dump & Bug Backend pada `ForensicDrillDownDrawer`

1. **`frontend/src/components/reports/ForensicDrillDownDrawer.vue`:**
   - **Baris 297:** Level 3 (`Sumber Domain`) merender `<pre>{{ JSON.stringify(level3Sources, null, 2) }}</pre>` (raw JSON dump).
   - **Baris 304:** Level 4 (`Mutasi Bank & Baris Impor Mentah`) merender `<pre>{{ JSON.stringify(level4BankRows, null, 2) }}</pre>` (raw JSON dump).
   - **Baris 311:** `<details>` fallback mentah `<pre>{{ JSON.stringify(data, null, 2) }}</pre>`.
   - **Baris 132:** Membaca `a.allocated_amount` yang mismatch dengan kolom `amount` pada `receivable_allocations`.
2. **`backend/app/Domain/Report/Services/ReportDrillDownService.php:844-858` (BUG BACKEND NYATA):**
   ```php
   } elseif ($src->source_type === 'receivable_allocation') {
       $ra = $recAllocMap->get((int) $src->source_id);
       if ($ra) {
           $node['domain_record'] = [
               'type' => 'receivable_allocation',
               'id' => $ra->id,
               'allocation_date' => $ra->allocation_date?->format('Y-m-d'),
               'allocated_amount' => Money::of($ra->allocated_amount)->getAmount(), // BUG: kolom asli adalah $ra->amount!
               'receivable_number' => $ra->receivable?->receivable_number,
               'counterparty_name' => $ra->receivable?->counterparty?->name,
           ];
   ```
   Karena atribut `$ra->allocated_amount` adalah `null`, `Money::of(null)` menghasilkan `'0.00'` untuk setiap jejak audit alokasi pembayaran piutang.
3. **Filter & Navigasi Laporan yang Hilang:**
   - `ReportsView.vue:58`: `filters.include_zero_balance` dideklarasikan di reactive state tetapi **tidak pernah di-render** sebagai toggle/checkbox di template.
   - Filter dimensi `fund_id`, `program_id`, dan `counterparty_id` yang didukung `ReportFilterDTO` belum tersedia di toolbar filter `ReportsView.vue`.
   - `DashboardView.vue:319`: tombol *"Buka Rincian Kas Riil"* menautkan ke `/reports` tanpa `?report=real-cash-breakdown`, dan `ReportsView.vue` belum membaca `route.query.report`.

### F.3 Bukti Sisa `P0-07`: Aksi Destruktif 1-Klik, Bug Status Casing, & Duplikasi KPI

Hasil scan rekursif seluruh `frontend/src/**/*.{vue,ts}`:

1. **Aksi Destruktif Tanpa `ConfirmDialog` (Hardcoded Reason / Native `window.prompt()`):**
   - `frontend/src/components/receivables/ReceivableInvoicesPanel.vue:201, 417` — `cancelInvoice()` tanpa `ConfirmDialog` dan alasan hardcoded `'Dibatalkan melalui modul piutang'`.
   - `frontend/src/components/receivables/ReceivableInvoicesPanel.vue:261, 579` — `rejectWaiver()` tanpa `ConfirmDialog` dan alasan hardcoded `'Tidak memenuhi syarat pembebasan'`.
   - `frontend/src/components/funds/FundAllocationsPanel.vue:137, 239, 248` — `reject` & `reverse` alokasi dana tanpa `ConfirmDialog` dengan alasan hardcoded.
   - `frontend/src/components/funds/FundOperationsPanel.vue:303, 318, 428` — `reject` & `reverse` realisasi dana dan pengembalian dana tanpa `ConfirmDialog` dengan alasan hardcoded `'Penyesuaian pencairan/pengembalian dana'`.
   - `frontend/src/components/funds/AllocationPoliciesPanel.vue:303, 494` — `reject` kebijakan alokasi tanpa `ConfirmDialog` dengan alasan hardcoded.
   - `frontend/src/views/reconciliations/ReconciliationsView.vue:358, 374, 517, 695` — `rejectException`, `reject`, `reopen`, dan `cancel` sesi rekonsiliasi bank tanpa `ConfirmDialog` dengan alasan hardcoded.
   - `frontend/src/components/payroll/PayrollPwaAdminPanel.vue:339, 409, 474, 630` — `handleDeactivateLocation` tanpa `ConfirmDialog`; `handleRevokeBadge` dan `handleRevokeDevice` menggunakan native browser `window.prompt()`.
2. **Bug Status Casing (`'OPEN'` vs Backend `'open'`):**
   - `frontend/src/components/settings/ProfileSettingsPanel.vue:207`: membandingkan `tenant.activePeriod?.status === 'OPEN'` (backend `FiscalPeriod::STATUS_OPEN` adalah `'open'`).
   - `frontend/src/components/settings/SystemPreferencesPanel.vue:97`: membandingkan `tenant.activePeriod?.status === 'OPEN'`.
3. **Duplikasi 3 Kartu KPI Identik:**
   - `frontend/src/components/funds/FundMasterPanel.vue:257-282` (di dalam `<AppCard>` pertama *Posisi Saldo Dana & Tie-Out GL*) dan `331-356` (diulang persis identik di dalam `<AppCard>` kedua *Daftar Master Dana*).

---

## G. Candidate P21.5 Problem Statement

> **Meskipun seluruh mesin pelaporan akuntansi backend (Phase 11 & Phase 20) sudah akurat berbasis BCMath dan Single Accounting Core, pengguna keuangan saat ini tidak dapat membaca 5 laporan resmi utama (Neraca, Arus Kas, Buku Bank, Ringkasan Rekonsiliasi, Dashboard Laporan) maupun menelusuri Level 3–4 Forensic Drill-Down karena UI masih menampilkan raw JSON dump dan 1 bug backend mengembalikan nominal `Rp 0,00` pada jejak alokasi piutang. Di samping itu, 6 modul operasional masih mengizinkan aksi destruktif (cancel/reject/reverse/reopen/revoke) dengan 1-klik tanpa konfirmasi maupun input alasan audit eksplisit, serta masih terdapat defect status casing periode aktif di Settings dan duplikasi KPI di modul Dana.**

---

## H. Business Impact

| Area Dampak | Kondisi Saat Ini (Sebelum P21.5) | Kondisi Target (Setelah P21.5) |
|---|---|---|
| **Keputusan Keuangan & Pengurus Yayasan** | Pengurus dan Bendahara LP Ma'arif tidak dapat membaca Neraca, Arus Kas, maupun **Blok Merah Muda Rincian Kas Riil** di layar aplikasi; masih bergantung pada ekspor file atau spreadsheet manual. | Seluruh 13 laporan keuangan tampil dalam format akuntansi operasional yang bersih (Rupiah tabular, grouping ISAK 35, keseimbangan Neraca, 3 kompartemen Blok Merah Muda, matriks Dana × Rekening BRI, serta Buku Besar/Jurnal Umum bertingkat). |
| **Auditabilitas & Investigasi Forensik** | Auditor yang menekan tombol *Drill-Down* melihat tumpukan JSON mentah di Level 3–4 dan melihat angka keliru **`Rp 0,00`** pada setiap bukti alokasi piutang. | Jejak 4-level (*Ringkasan Laporan → Jurnal & Baris GL → Sumber Domain → Mutasi Bank & Baris Impor Mentah*) tampil dalam kartu & tabel forensik yang terbaca manusia dengan nominal akurat 100%. |
| **Pengendalian Risiko Operasional (`P0-07`)** | Staf bisa tidak sengaja membatalkan faktur, membalik pencairan dana, atau membuka kembali sesi rekonsiliasi dengan 1 klik tanpa konfirmasi dan tanpa alasan audit nyata (mengisi audit log dengan teks generik *hardcoded*). | Seluruh aksi destruktif wajib melewati `ConfirmDialog` terstandar dengan alasan audit eksplisit (minimal 10 karakter pada aksi reversal/reject/cancel/reopen) sehingga `audit_logs` mencerminkan jejak pertanggungjawaban nyata. |
| **Kesiapan Penutupan Wave 0** | Wave 0 belum dapat dinyatakan 100% tuntas karena `P0-03` dan sebagian `P0-07` masih terbuka. | 100% item P0 pengembangan Wave 0 (`P0-01` s/d `P0-07`, dengan `P0-08` tetap `DEFERRED`) tuntas, membuka jalan aman menuju Wave 1 (`P22+`). |

---

## I. Technical Architecture Impact

P21.5 dirancang **100% patuh terhadap arsitektur akuntansi kanonik** tanpa kompromi:

| Invarian Arsitektur | Dampak P21.5 | Jaminan Kepatuhan |
|---|---|---|
| **Single Accounting Core (`JournalPostingService`)** | **Zero change.** P21.5 tidak menyentuh mekanisme posting maupun pembuatan jurnal. | Seluruh laporan tetap membaca read-only dari `GlReportQueryHelper` (hanya `POSTED`/`REVERSED` journal entries). |
| **Zero Shadow Engine / Client-Side Re-Calculation** | Renderer frontend menampilkan angka langsung dari payload backend (pure BCMath string `'123456.78'`). Jika ada subtotal visual tambahan di UI, wajib menggunakan `useMoney()` (`BigInt` cents), **bukan** JavaScript floating-point `Number` arithmetic. | Tidak ada logika bisnis akuntansi baru di frontend; tidak ada `(float)`/`(double)`/`floatval()` di backend. |
| **Kontrol Akun `1210`, `21xx`, `2200` & `2300`** | **Zero change.** | Tidak ada perubahan pada kontrol akun atau subledger. |
| **Maker-Checker (`DEC-002`) & Audit Trail** | **Diperkuat (`P0-07`).** Penggantian *hardcoded reason* dengan input alasan eksplisit pada `ConfirmDialog` memperkaya kualitas `audit_logs` tanpa melonggarkan validasi backend. | Validasi Maker-Checker dan larangan self-approval backend tetap tak tersentuh. |
| **Immutability Triggers (`P14.4`, 15/15 aktif)** | **Zero change.** | Seluruh endpoint laporan bersifat strict `GET` read-only. |
| **Tenant Isolation** | **Zero change / dipertahankan.** | Seluruh service laporan tetap memanggil `GlReportQueryHelper::assertTenantAndActor($organizationId, $actor)`. |
| **Pengecualian Permanen `RINCIAN MAKMUR` (`R14/L3`)** | **Dipertahankan mutlak.** | Tidak ada referensi atau rendering `RINCIAN MAKMUR` di mana pun. |
| **Modularitas Komponen Frontend** | `ReportsView.vue` saat ini `444` baris. Alih-alih menjadikannya komponen monolitik 2.000+ baris, setiap kelompok laporan dipisah ke sub-komponen khusus di `frontend/src/components/reports/renderers/` (e.g., `BalanceSheetReportView.vue`, `ActivityStatementReportView.vue`, `CashFlowReportView.vue`, `RealCashBreakdownReportView.vue`, `LedgerAndJournalReportView.vue`, `BankAndReconReportView.vue`, `DashboardExecutiveReportView.vue`) dengan TypeScript interfaces ketat di `frontend/src/types/reports.ts`. | Menjaga maintainability, keterbacaan, dan testabilitas per komponen. |

---

## J. Database & Migration Impact

- **Jumlah Migration Baru:** **`0` (NOL)**.
- **Perubahan Schema / Tabel / Kolom / Trigger:** **TIDAK ADA**.
- **Alasan Teknis:**
  - Seluruh 13 backend report service dan `ReportDrillDownService` sudah membaca tabel dan kolom aktual yang ada di 73 migration baseline.
  - Perbaikan `ReportDrillDownService.php:851` hanya memperbaiki referensi atribut Eloquent dari `$ra->allocated_amount` (non-existent property) ke `$ra->amount` (kolom aktual pada tabel `receivable_allocations`).
  - Seluruh pengamanan `P0-07` di frontend mengirim field `reason` / `rejection_reason` yang sudah diterima dan divalidasi oleh controller backend existing.
- **Database Production (`maarif_keuangan`):** Zero access, zero schema change, zero data mutation.
- **Database Test (`maarif_keuangan_test`):** Tidak memerlukan migration maupun cleanup; pengujian PostgreSQL tetap menggunakan transaksi/isolasi tanpa meninggalkan residual baru.

---

## K. Security Impact

1. **Otorisasi RBAC Laporan (`ReportController.php`):**
   - Seluruh 12 endpoint laporan JSON dan `/reports/drill-down` tetap dijaga izin `report.view`.
   - Ekspor PDF & Excel (`/reports/{reportType}/export` dan `?format=pdf|xlsx`) tetap dijaga izin `report.export` + `throttle:report-export` + `ExcelCellSanitizer` (anti CSV/Excel Formula Injection).
   - UI wajib tetap menyembunyikan tombol ekspor jika pengguna tidak memiliki `report.export`, dan backend tetap menolak `403` jika dipanggil langsung.
2. **Tenant Isolation:**
   - Tidak ada celah kebocoran lintas organisasi pada Level 3–4 drill-down karena `ReportDrillDownService` men-scope seluruh lookup dengan `organization_id` dan `GlReportQueryHelper::assertTenantAndActor()`. Perbaikan `ReportDrillDownService.php:851` tidak mengubah query scoping.
3. **XSS & Output Encoding:**
   - Mengganti `<pre>{{ JSON.stringify(...) }}</pre>` menjadi komponen Vue terstruktur tetap menggunakan interpolasi teks Vue (`{{ ... }}`) — **dilarang keras menggunakan `v-html`** pada teks deskripsi jurnal, nama madrasah, nama file impor, atau catatan mutasi bank (mencegah Stored XSS dari file mutasi CSV/XLSX).
4. **Pengamanan Aksi Destruktif (`P0-07`):**
   - Menghapus `window.prompt()` dan 1-klik tanpa konfirmasi mencegah *accidental mutation* dan *clickjacking* operasional.
   - Mengharuskan input alasan eksplisit (trimmed minimal 10 karakter pada aksi reject/reverse/cancel/reopen sesuai pola `P21.4`) menutup celah pemalsuan jejak audit melalui teks generik *hardcoded*.
   - **Tidak ada bypass berdasarkan role**, termasuk `SuperAdmin`.

---

## L. Performance Impact

Analisis performa berdasarkan inspeksi aktual `GlReportQueryHelper.php`, `GeneralJournalReportService.php`, `GeneralLedgerReportService.php`, dan `ReportDrillDownService.php`:

| Komponen | Pola Query Aktual | Evaluasi Risiko Performa | Mitigasi pada P21.5 |
|---|---|---|---|
| `GlReportQueryHelper::aggregateAccountActivity()` & `aggregateBalancesAtBoundary()` | Mengambil baris `journal_lines` (`account_id`, `debit`, `credit`) lalu menjumlahkan via PHP `bcadd()` (mencegah float drift SQLite/PG). | **Low–Medium** pada skala yayasan saat ini (ribuan baris), namun tumbuh linier terhadap rentang tanggal. | **Jangan ubah mesin agregasi di P21.5** (menjaga zero float drift). Di frontend, pastikan default filter selalu terikat pada rentang periode aktif (`date_from`..`date_to`) agar query tidak menarik seluruh sejarah multi-tahun tanpa batas. |
| `GeneralJournalReportService::generate()` & `GeneralLedgerReportService::generate()` | Menggunakan eager-loading (`with(...)`) dan single query `groupBy('account_id')` — **0 N+1 query**. Namun belum ada server-side pagination (`->get()`). | **Medium** saat merender ribuan baris di DOM browser sekaligus (lag UI jika seluruh `movements[]` atau `lines[]` di-expand bersamaan). | Gunakan **collapsible accordion per akun** (Buku Besar) & **client-side pagination / virtual slice** (mis. 25–50 jurnal per halaman di Jurnal Umum, default collapsed/expandable untuk baris detail) agar DOM tetap ringan (`< 200` node aktif). |
| `ReportDrillDownService` | Menggunakan batch map (`$btMap`, `$allocMap`, `$recAllocMap`, dll.) — **0 N+1 query**. | **Low** (sudah di-limit dan di-batch). | Frontend merender tab/section Level 1–4 secara terstruktur tanpa mem-parse ulang seluruh JSON setiap render. |
| `FundMasterPanel.vue` | Menghapus blok duplikat 3 kartu KPI (`AnimatedMoney`) mengurangi animasi dan DOM redundant. | **Positif** (lebih ringan). | Hapus duplikasi di `FundMasterPanel.vue:331-356`. |

---

## M. Recommended P21.5 Scope

Selaras dengan pemecahan **P21.5A–P21.5D** yang telah disetujui secara struktural pada *P21.0 Final Addendum*, cakupan yang direkomendasikan adalah **Penutupan Total Sisa Wave 0 P0 (`P0-03` + Sisa `P0-07`)**:

1. **Bugfix Backend Bedah (`BUG-RPT-01`):**
   - Memperbaiki `ReportDrillDownService.php:851`: `$ra->allocated_amount` → `$ra->amount` (dengan fallback kompatibilitas key output yang aman dan teruji PHPUnit untuk `receivable_allocation` drill-down).
   - *(Opsional sesuai `DEC-P215-05`)* Menyelaraskan `PaymentReceiptService::registerFromBankTransaction():42` agar melempar `BankTransactionNotFoundException` (`OBS-D04-01`).
2. **Renderer Operasional Seluruh 13 Laporan Keuangan (`P0-03`):**
   - Mengganti **100% `<pre>` raw JSON dump** pada `ReportsView.vue` dengan renderer terstruktur per jenis laporan:
     - **Neraca (`balance-sheet`):** Layout 2 sisi / bertingkat (`Aset: Kas & Bank, Piutang, Aset Lainnya` vs `Liabilitas: Dana Terikat 21xx, Titipan 2200, Liabilitas Lain` + `Aset Neto` + badge verifikasi keseimbangan `Aset = Liabilitas + Aset Neto`) + tombol drill-down per baris akun.
     - **Laporan Aktivitas ISAK 35 (`activity-statement`):** Seksi `Pendapatan`, `Beban`, `Surplus/(Defisit)`, dan tabel rekonsiliasi `Aset Neto Awal → Surplus/Defisit → Aset Neto Akhir` + drill-down per akun (tanpa kolom internal `account_id`).
     - **Laporan Arus Kas (`cash-flow`):** Seksi `Arus Kas Masuk Operasi`, `Arus Kas Keluar Operasi`, `Arus Kas Bersih Operasi`, `Arus Dana Terikat`, `Transfer Antar Rekening`, serta panel rekonsiliasi `Saldo Kas Awal + Perubahan Bersih = Saldo Kas Akhir vs GL` + drill-down.
     - **Rincian Kas Riil (`real-cash-breakdown`):** Menampilkan penuh **Blok Merah Muda (`pink_block_breakdown` 3 kompartemen resmi)**, **Posisi Kas per Rekening BRI (`by_cash_account`)**, **Posisi Dana Terikat (`by_fund`)**, **Matriks Dana × Rekening Bank (`fund_x_bank_matrix`)**, **Ringkasan Program (`by_program`)**, serta seluruh KPI inti (`Total Kas Riil`, `Dana Terikat 21xx`, `Titipan 2200`, `Kas Bebas / Spendable Free Cash`, `Piutang 1210 Backing 21xx`, `Kasbon 1220`, `GL Tie-Out Variance`).
     - **Buku Kas & Bank (`bank-book`):** Accordion / selector per rekening BRI (`opening_balance`, `total_inflow`, `total_outflow`, `closing_balance`, `gl_closing_balance`) + tabel mutasi kronologis & drill-down.
     - **Buku Besar (`general-ledger`) & Jurnal Umum (`general-journal`):** Tampilan bertingkat (*expandable accounts* dengan tabel `movements[]` + running balance; *expandable journal entries* dengan tabel `lines[]` debit/kredit seimbang + pagination klien).
     - **Ringkasan Rekonsiliasi Bank (`bank-reconciliations`) & Ringkasan Eksekutif (`dashboard`):** Tabel `sessions[]` rekonsiliasi dengan status & selisih; kartu KPI eksekutif 4 kuadran (`cash_position`, `financial_position`, `period_performance`, `receivables_kpi`) — **zero `<pre>` JSON dump**.
     - **Neraca Saldo (`trial-balance`), Ringkasan Piutang (`receivables`), & Ringkasan Alokasi Dana (`fund-allocations`):** Perapihan kolom, penghapusan eksposur `account_id`, tab rincian (`by_counterparty` + `receivables`, `by_fund` + `allocations`), dan tombol drill-down konsisten.
   - **Filter & Deep-Link Navigasi:** Menambahkan kontrol `include_zero_balance`, filter dimensi (`fund_id`, `program_id`, `counterparty_id` sesuai kebutuhan laporan), dan dukungan query URL `/reports?report=real-cash-breakdown` dari `DashboardView.vue:319`.
3. **Forensic Drill-Down Drawer 4-Level Terstruktur (`P0-03`):**
   - Menghapus **100% `<pre>` raw JSON dump** pada tampilan utama Level 3 (`Sumber Domain`) dan Level 4 (`Mutasi Bank & Baris Impor Mentah`) di `ForensicDrillDownDrawer.vue`.
   - Merender kartu/tabel terstruktur untuk seluruh `source_type` yang dihasilkan `ReportDrillDownService` (`business_transaction`, `fund_allocation`, `fund_realization`, `fund_return`, `receivable`, `receivable_allocation`, `reconciliation_adjustment`, `payroll_run`, `payroll_disbursement`, `opening_balance`), lengkap dengan tautan mutasi bank (`bank_transaction`) dan asal file/baris Excel (`raw_source`).
   - Memperbaiki mismatch key `allocated_amount` vs `amount` di baris 132.
   - *(Opsional sesuai `DEC-P215-03`)* Menyediakan tombol salin/inspeksi JSON forensik tersembunyi khusus role `AUDITOR`/`SUPER_ADMIN` atau menghapus total raw `<pre>` dari drawer.
4. **Penutupan Sisa `P0-07` (UI Governance & Destructive Safeguards):**
   - Mengganti seluruh aksi destruktif 1-klik (`cancel`, `reject`, `reverse`, `reopen`, `deactivate`, `revoke`) di 6 komponen (`ReceivableInvoicesPanel`, `FundAllocationsPanel`, `FundOperationsPanel`, `AllocationPoliciesPanel`, `ReconciliationsView`, `PayrollPwaAdminPanel`) agar menggunakan `ConfirmDialog` dengan alasan eksplisit (menghapus *hardcoded reasons* dan native `window.prompt()`).
   - Memperbaiki bug casing status `'OPEN'` → `'open'` (case-insensitive / canonical lowercase) di `ProfileSettingsPanel.vue:207` dan `SystemPreferencesPanel.vue:97`.
   - Menghapus duplikasi 3 kartu KPI identik di `FundMasterPanel.vue:331-356`.

---

## N. Explicit Out of Scope

Item berikut **secara tegas DIKECUALIKAN** dari P21.5:

1. **Penutupan Periode & UAT Historis Juli 2026 (`P0-08`):** Dilarang menjalankan `closePeriod('2026-07')`, mengubah jurnal/saldo Juli 2026, atau menjadikan approval laporan Juli 2026 sebagai gate.
2. **Migration Database & Perubahan Schema:** 0 migration baru, 0 perubahan tabel/kolom/constraint/trigger.
3. **Perubahan Accounting Core & Kebijakan Akuntansi:** Tidak ada perubahan pada `JournalPostingService`, `PaymentAllocationEngine`, `AllocationPolicyService`, maupun kebijakan di `OPEN_DECISIONS.md`.
4. **Refactoring Legacy PostgreSQL Test Hygiene (`OBS-P210-01`):** Tidak menghapus atau membersihkan data residual lama pada `maarif_keuangan_test`.
5. **Pengembangan Fitur Wave 1–5:** Tidak mengerjakan Master Data Madrasah/Produk/Tarif baru, Bulk Billing Multi-Produk, Supplier Subledger, modul Kasbon/Cash Opname baru, Persediaan/Distribusi, maupun Domain 14 (WhatsApp/Telegram Bot + AI OCR Bukti Transfer).
6. **Pengecualian Permanen `RINCIAN MAKMUR` (`R14/L3`).**
7. **Git Commit / Push / Branch Cleanup:** Tetap menunggu otorisasi terpisah dari Product Owner.

---

## O. Alternative Scope

Untuk membantu keputusan Product Owner, berikut perbandingan 2 alternatif terhadap scope rekomendasi:

| Dimensi | **Rekomendasi Utama:** `P0-03` + Sisa `P0-07` (`P21.5A`–`P21.5D`) | **Alternatif 1:** `P0-03` Reports & Drill-Down Saja (Tunda `P0-07`) | **Alternatif 2:** Langsung Lompat ke Wave 1 (Bulk Billing / Master Data) |
|---|---|---|---|
| **Status Wave 0 P0 setelah selesai** | **100% P0 pengembangan tertutup (`P0-01`–`P0-07` selesai)** | Masih menyisakan 6 modul destruktif 1-klik & bug Settings (`P0-07` terbuka) | `P0-03` (raw JSON di 5 laporan) & `P0-07` masih rusak di sistem |
| **Risiko Operasional** | **Rendah** — Zero migration, UI & 1-line backend bugfix terisolasi | **Sedang** — Staf tetap berisiko salah klik cancel/reverse tanpa konfirmasi di modul Dana/Rekonsiliasi/Piutang | **Tinggi** — Menumpuk fitur baru di atas laporan yang rusak (JSON dump) dan tanpa safeguard destruktif |
| **Keselarasan dengan P21.0 Addendum** | **100% Selaras** (`P21.5A`–`P21.5D`) | Parsial (memerlukan sub-fase tambahan `P21.6` untuk `P0-07`) | **Bertentangan** dengan urutan Wave 0 sebelum Wave 1 |
| **Estimasi Usaha & Risiko Regresi** | Terkendali, modular dalam 4 sub-tahap bertahap | Sedikit lebih cepat (~20%), tapi menunda penutupan Wave 0 | Besar, memerlukan migration & keputusan bisnis baru |

**Rekomendasi Arsitek:** Pilih **Rekomendasi Utama (`P0-03` + Sisa `P0-07`)** agar seluruh Wave 0 dapat ditutup tuntas, diverifikasi dalam satu acceptance gate, lalu siap masuk fase commit & Wave 1 dengan fondasi bersih.

---

## P. Product Owner Decisions

Implementasi P21.5 **tidak dapat dimulai** sebelum Product Owner memberikan keputusan eksplisit atas 5 poin berikut:

| Decision ID | Topik Keputusan | Opsi yang Diajukan | Rekomendasi |
|---|---|---|---|
| **`DEC-P215-01`** | **Cakupan Final P21.5** | **Opsi A:** `P0-03` (13 Laporan + Drill-Down + Bugfix `ReportDrillDownService.php:851`) + Sisa `P0-07` (Destructive ConfirmDialog + Settings Casing + Fund KPI Dedup).<br>**Opsi B:** `P0-03` saja, tunda sisa `P0-07` ke fase terpisah. | **Opsi A** *(Menutup 100% Wave 0 P0 dalam 1 rilis)* |
| **`DEC-P215-02`** | **Pengukuhan Status `P21.4R`** | Mengingat kondisi tunggal `OBS-P157-01` telah diselesaikan via `P15.7-OH` (`873/873 PASS`) dan `P15.7 Orphan Cleanup` (`CLEANUP VERIFIED`), apakah `P21.4R` secara resmi dikukuhkan dari `CONDITIONAL ACCEPTED` menjadi **`FINAL ACCEPTED`**? | **Konfirmasi `FINAL ACCEPTED`** |
| **`DEC-P215-03`** | **Raw JSON Debug Drawer di `ForensicDrillDownDrawer`** | **Opsi A:** Hapus total blok `<pre>{{ JSON.stringify(...) }}</pre>` dari `ForensicDrillDownDrawer` (100% UI terstruktur).<br>**Opsi B:** Hapus dari tampilan utama Level 3–4, tetapi pertahankan tombol *"Salin / Lihat JSON Teknis"* tersembunyi khusus role `SUPER_ADMIN` / `AUDITOR` untuk kebutuhan forensik tingkat lanjut. | **Opsi A** *(lebih bersih & memenuhi audit zero JSON dump; data teknis sudah tersedia di tombol Ekspor & tabel terstruktur)* |
| **`DEC-P215-04`** | **Standar Panjang Alasan Audit pada `P0-07`** | Apakah seluruh aksi destruktif (`cancel`, `reject`, `reverse`, `reopen`) di 6 modul menggunakan standar yang sama dengan `P21.4` (**wajib input alasan minimal 10 karakter di dalam `ConfirmDialog`**, menggantikan seluruh alasan *hardcoded*), sementara `deactivate/revoke` pada PWA menggunakan `ConfirmDialog` dengan alasan wajib? | **Ya — Standar seragam ≥ 10 karakter** |
| **`DEC-P215-05`** | **Penyertaan Minor Backlog `OBS-D04-01`** | Apakah perbaikan 1-baris `PaymentReceiptService::registerFromBankTransaction():42` (`firstOrFail()` → `BankTransactionNotFoundException`) disertakan di `P21.5A`, atau dibiarkan di backlog terpisah agar P21.5 murni 100% menyentuh `Report` & `P0-07`? | **Tunda ke backlog terpisah** *(menjaga blast radius P21.5 tetap ketat di luar domain Receivable)* |

---

## Q. Proposed Implementation Breakdown (`P21.5A` – `P21.5D`)

Mengikuti struktur `P21.5A`–`P21.5D` dari *P21.0 Final Addendum*, implementasi dipecah menjadi 4 sub-fase berurutan dengan hard gate di setiap batas:

### `P21.5A` — Backend Drill-Down Fix, Report Contracts & Core Financial Statement Renderers
- **Objective:** Memperbaiki bug backend `ReportDrillDownService.php:851` dan mengganti raw JSON dump pada 4 laporan keuangan utama (`balance-sheet`, `activity-statement`, `cash-flow`, `real-cash-breakdown`).
- **Scope:**
  - Backend: Perbaiki `ReportDrillDownService.php:851` (`$ra->amount`), tambahkan test PHPUnit khusus `receivable_allocation` drill-down (membuktikan nominal ≠ `'0.00'`).
  - Frontend Types: Lengkapi TypeScript interface untuk seluruh payload laporan di `frontend/src/types/reports.ts`.
  - Frontend Renderers: Buat komponen modular `BalanceSheetReportView.vue`, `ActivityStatementReportView.vue`, `CashFlowReportView.vue`, dan `RealCashBreakdownReportView.vue` (termasuk Blok Merah Muda 3 kompartemen, kas per rekening BRI, matriks Dana × Bank, Kas Bebas, Kasbon `1220`).
- **Dependencies:** Persetujuan PO atas `DEC-P215-01` s/d `DEC-P215-05`.
- **Tests:** PHPUnit `ReportDashboardAndDrillDownTest` + `GoldenGateReportTestSuiteTest`; Vitest untuk 4 renderer menggunakan **real backend JSON fixtures**; `vue-tsc` 0 error.
- **Gate:** Ke-4 laporan utama merender tanpa `<pre>` JSON dump, nominal cocok 100% via `useMoney()`, dan drill-down `receivable_allocation` mengembalikan nilai aktual.
- **Stop Condition:** Jika ditemukan inkonsistensi payload backend yang memaksa perubahan schema atau kebijakan akuntansi, STOP dan laporkan.

### `P21.5B` — Operational Ledger, Bank, Recon, Dashboard Renderers & Forensic Drill-Down Drawer
- **Objective:** Menghapus sisa raw JSON dump pada 9 laporan lainnya (`bank-book`, `bank-reconciliations`, `dashboard`, `general-ledger`, `general-journal`, `trial-balance`, `receivables`, `fund-allocations`, `tuition-matrix`), merapikan filter/deep-link, dan menghilangkan raw JSON dump pada Level 3–4 `ForensicDrillDownDrawer.vue`.
- **Scope:**
  - Frontend Renderers: `BankBookReportView.vue`, `GeneralLedgerReportView.vue` (collapsible accounts + `movements[]`), `GeneralJournalReportView.vue` (paginated entries + `lines[]`), `BankReconciliationReportView.vue` (`sessions[]`), `DashboardReportView.vue`, serta penyempurnaan `trial-balance`, `receivables`, `fund-allocations`.
  - Filter & Navigasi: Render kontrol `include_zero_balance` & filter dimensi (`fund_id`, `program_id`, `counterparty_id`) di `ReportsView.vue`; wire `?report=` query param dari `DashboardView.vue:319`.
  - `ForensicDrillDownDrawer.vue`: Ganti `<pre>` Level 3 & Level 4 dengan kartu/tabel terstruktur untuk seluruh `source_type` + perbaiki key `amount` (line 132).
- **Dependencies:** `P21.5A` lulus gate.
- **Tests:** Vitest covering 13/13 laporan + Level 1–4 drill-down (`expect(wrapper.find('pre').exists()).toBe(false)`); verifikasi XSS escaping (0 `v-html`).
- **Gate:** **ZERO `<pre>` raw JSON dump** di seluruh `ReportsView.vue` dan `ForensicDrillDownDrawer.vue`; seluruh 13 laporan memiliki render operasional & tombol drill-down/export sesuai RBAC.
- **Stop Condition:** Jika ada laporan yang membutuhkan endpoint API baru di luar 13 endpoint existing, STOP dan ajukan desain ke PO.

### `P21.5C` — Remaining `P0-07` Destructive Safeguards, Settings Casing & Fund KPI Dedup
- **Objective:** Menutup 100% sisa temuan `P0-07` pada UI operasional.
- **Scope:**
  - Ganti aksi destruktif 1-klik & alasan *hardcoded* dengan `ConfirmDialog` (+ input alasan minimal 10 karakter) pada:
    1. `ReceivableInvoicesPanel.vue` (`cancelInvoice`, `rejectWaiver`)
    2. `FundAllocationsPanel.vue` (`reject`, `reverse`)
    3. `FundOperationsPanel.vue` (`reject`, `reverse` realization & return)
    4. `AllocationPoliciesPanel.vue` (`reject`)
    5. `ReconciliationsView.vue` (`rejectException`, `reject`, `reopen`, `cancel`)
    6. `PayrollPwaAdminPanel.vue` (`handleDeactivateLocation`, `handleRevokeBadge`, `handleRevokeDevice` — hapus `window.prompt()`)
  - Perbaiki status casing `'OPEN'` → `'open'` (normalized lowercase) di `ProfileSettingsPanel.vue:207` dan `SystemPreferencesPanel.vue:97`.
  - Hapus blok duplikat 3 kartu KPI di `FundMasterPanel.vue:331-356`.
- **Dependencies:** `P21.5B` lulus gate (atau dapat diverifikasi terpisah setelah `P21.5B`).
- **Tests:** Vitest component tests membuktikan setiap tombol destruktif membuka `ConfirmDialog`, menolak submit jika alasan < 10 karakter, tidak mengirim hardcoded reason, dan `window.prompt` tidak lagi dipakai; verifikasi status badge `'open'` pada Settings; verifikasi hanya 1 set KPI pada `FundMasterPanel`.
- **Gate:** 0 `window.confirm`/`window.prompt` tersisa di seluruh `frontend/src/`; 0 1-klik destructive action tanpa `ConfirmDialog`.
- **Stop Condition:** Jika ada endpoint backend yang tidak menerima parameter alasan dari frontend dan butuh perubahan kontrak API, STOP dan verifikasi kontrak controller terlebih dahulu.

### `P21.5D` — Full Regression, Playwright E2E, & Independent Verification Readiness
- **Objective:** Memastikan zero regression di seluruh stack (SQLite, PostgreSQL terisolasi, Vitest, Playwright E2E, Pint, Vue Typecheck, Vite Build) serta menyiapkan `P21_5_IMPLEMENTATION_REPORT.md`.
- **Scope:**
  - Ganti mock palsu `balanceSheet` di `frontend/tests/components/p12_6ReconciliationsAndReports.spec.ts` dengan real backend response shape.
  - Tambah suite Playwright E2E untuk 13 laporan keuangan, 4-level Forensic Drill-Down, deep-link `/reports?report=real-cash-breakdown`, RBAC export gating, serta `ConfirmDialog` pada aksi destruktif `P0-07`.
  - Jalankan full verification suite & dokumentasikan seluruh bukti konkret.
- **Dependencies:** `P21.5A`, `P21.5B`, `P21.5C` selesai.
- **Gate:** Lihat Bagian R.

---

## R. Test & Acceptance Strategy

Seluruh acceptance criteria bersifat terukur dan wajib dibuktikan dengan output aktual test runner (bukan asumsi):

| Layer Verifikasi | Target / Command | Kriteria Lulus (Acceptance Criteria) |
|---|---|---|
| **1. Backend Full SQLite Regression** | `cd backend && php artisan test` (1 eksekusi utuh) | **100% PASS** (`≥ 874` tests, `0` failed, `0` errors, `0` skipped), termasuk test baru untuk bugfix `ReportDrillDownService.php:851`. |
| **2. Backend PostgreSQL Isolated** | `PostgreSqlReportIntegrationTest`, `PostgreSqlP137ReportingTieOutTest`, `PostgreSqlP213*`, `PostgreSqlP214*` pada `maarif_keuangan_test` saja | **100% PASS**, `0` delta permanen baru, `15/15` immutability triggers aktif, `0` akses `maarif_keuangan`. |
| **3. Backend Code Style & Precision** | `./vendor/bin/pint --test` + grep `(float)\|(double)\|floatval` | `0` PSR-12 violations; `0` floating-point casts pada domain services. |
| **4. Frontend Typecheck & Build** | `npm run typecheck` (`vue-tsc`) & `npm run build` (`vite`) | `0` TypeScript errors; production bundle build sukses. |
| **5. Frontend Unit & Component Tests** | `npm run test` (Vitest) | **100% PASS** (existing `64` tests + suite baru P21.5), seluruh mock laporan memakai real backend JSON contract, asserting **0 `<pre>` JSON dump** pada seluruh 13 laporan & drill-down, serta `ConfirmDialog` guard pada 6 modul `P0-07`. |
| **6. Browser E2E Verification** | Playwright E2E pada server lokal terisolasi (non-production) | **100% PASS** (`27` existing + skenario baru): verifikasi visual & DOM 13 laporan (khususnya Neraca, ISAK 35, Arus Kas, Blok Merah Muda Rincian Kas Riil, Buku Bank, Buku Besar, Jurnal Umum, Rekonsiliasi, Dashboard), 4-level Drill-Down menampilkan nominal `receivable_allocation` akurat, RBAC `report.export` menyembunyikan tombol ekspor bagi operator, serta `ConfirmDialog` memblokir 1-klik destruktif. |
| **7. Security & Integrity Check** | Audit statis `v-html`, `window.confirm`, `window.prompt`, dan `JSON.stringify` | `0` penggunaan `v-html` pada renderer laporan/drilldown; `0` `window.prompt`/`window.confirm` di `frontend/src/`; `0` raw JSON dump di `/reports` dan `ForensicDrillDownDrawer`. |

---

## S. Risks & Dependencies

| # | Risiko / Dependensi | Tingkat | Dampak | Mitigasi |
|---|---|---|---|---|
| 1 | **Drift Kontrak Payload pada 13 Report Services** | Tinggi | Jika frontend mengasumsikan nama properti yang berbeda dari serializer PHP (seperti yang sebelumnya terjadi di `p12_6ReconciliationsAndReports.spec.ts`), kolom bisa tampil kosong atau `Rp 0,00`. | Gunakan output aktual dari 12 service PHP sebagai single source of truth saat menyusun `types/reports.ts` dan fixture Vitest; verifikasi langsung lewat Playwright terhadap API backend nyata. |
| 2 | **Regresi Existing Test `ReconciliationsView` & `Receivables/Funds`** | Sedang | Mengubah tombol 1-klik menjadi `ConfirmDialog` di `ReconciliationsView.vue`, `ReceivableInvoicesPanel.vue`, dan `Fund*Panel.vue` dapat memengaruhi test lama yang sebelumnya langsung klik tombol tanpa modal konfirmasi. | Perbarui interaksi UI pada test komponen terkait untuk melewati alur `ConfirmDialog` secara sah (**dilarang** melemahkan assertion bisnis/RBAC). |
| 3 | **Unbounded Payload pada Buku Besar / Jurnal Umum** | Sedang | Rentang tanggal panjang dapat menghasilkan ratusan/ribuan baris jurnal dan memperlambat render DOM. | Default filter mengikuti periode aktif; gunakan accordion collapsed per akun pada Buku Besar & client-side pagination pada Jurnal Umum. |
| 4 | **Working Tree Uncommitted (`P21.1`–`P21.4R` + `P15.7-OH`)** | Sedang | Risiko konflik atau tidak sengaja menimpa pekerjaan fase sebelumnya bila operasi Git salah dilakukan. | Pertahankan larangan mutlak `git reset/checkout/clean/stash`; semua file P21.5 menyentuh area `Report` dan 8 komponen UI yang nyaris tidak beririsan dengan P21.1–P21.4R (kecuali `ReceivableInvoicesPanel.vue` yang perlu diedit hati-hati secara bedah). |
| 5 | **Kompatibilitas Key Output `ReportDrillDownService.php:851`** | Rendah | Konsumen lama mungkin membaca key JSON `allocated_amount` pada node `receivable_allocation`. | Pertahankan key response `'allocated_amount' => Money::of($ra->amount)->getAmount()` (dan tambahkan `'amount'` jika diperlukan) agar backward-compatible 100% sekaligus mengembalikan nilai sebenarnya. |

---

## T. Final Recommendation, Verdict & Hard Stop

### Rekomendasi Akhir
1. **Kukuhkan `P21.4R` sebagai `FINAL ACCEPTED`** karena seluruh kondisi teknis (`OBS-P157-01`) telah tertutup penuh melalui `P15.7-OH` (`873/873 PASS`) dan `P15.7 Orphan Cleanup` (`CLEANUP VERIFIED`).
2. **Setujui Scope Utama `P21.5` (`P21.5A`–`P21.5D`)** untuk menuntaskan **`P0-03`** (seluruh 13 renderer laporan keuangan + 4-level Forensic Drill-Down + bugfix `ReportDrillDownService.php:851`) dan **sisa `P0-07`** (6 modul destructive `ConfirmDialog` + bug casing Settings + deduplikasi KPI `FundMasterPanel`) dengan **0 migration database** dan **0 perubahan Accounting Core**.
3. Setelah `P21.5` lulus Independent Acceptance Gate, seluruh Wave 0 (`P0-01`–`P0-07`, dengan `P0-08` tetap `DEFERRED`) siap masuk **Wave 0 Final Sign-Off** dan granular Git commit terotorisasi sebelum melangkah ke Wave 1 (`P22+`).

### Final Verdict

> **`READY FOR PRODUCT OWNER APPROVAL`**
>
> Perencanaan, audit source code aktual, analisis dampak arsitektur/database/keamanan/performa, pemecahan sub-fase `P21.5A`–`P21.5D`, serta kriteria pengujian telah lengkap dan 100% terverifikasi terhadap repository saat ini tanpa satu pun mutasi sistem.

### HARD STOP
Sesuai aturan *Strict Read-Only Planning*, **eksekusi dihentikan di sini**. Implementasi `P21.5A` **tidak akan dimulai** sebelum Product Owner memberikan persetujuan eksplisit atas:
- Otorisasi implementasi `P21.5` (atau sub-fase spesifik `P21.5A`), dan
- Ketetapan atas `DEC-P215-01` sampai `DEC-P215-05` pada Bagian P.
