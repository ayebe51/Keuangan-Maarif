# DOKUMEN PANDUAN IMPLEMENTASI (IMPLEMENTATION ROADMAP)
## PHASE 11 — OFFICIAL FINANCIAL REPORTING, DRILL-DOWN & EXPORT ENGINE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Date:** 4 Desember 2026  
**Document Code:** RDM-PHASE-11-EXEC  

---

## 1. GRAFIK KETERGANTUNGAN SUBFASE (`P11.0` – `P11.8`)

```mermaid
flowchart TD
    P11_0["P11.0: Baseline Audit & Planning Docs (READ-ONLY)"] --> P11_1["P11.1: Schema/Index Upgrade, BCMath Accessor Fix, Dompdf/PhpSpreadsheet & Core Helpers"]
    P11_1 --> P11_2["P11.2: General Journal, General Ledger & Trial Balance Engines"]
    P11_2 --> P11_3["P11.3: Balance Sheet (Neraca) & Cash Flow Statement (Arus Kas)"]
    P11_3 --> P11_4["P11.4: Bank Book, Rincian Kas Riil & Subledger Report Unification"]
    P11_4 --> P11_5["P11.5: Executive Dashboard & Unified Forensic Drill-Down Engine"]
    P11_5 --> P11_6["P11.6: Official PDF & Excel (.xlsx) Export Engine + Sanitization"]
    P11_6 --> P11_7["P11.7: Complete REST API (/api/v1/reports/...) & RBAC Fail-Closed"]
    P11_7 --> P11_8["P11.8: Golden Gate (10 Scenarios), 20-Risk Adversarial, Live PG 16.11 Verification & Sign-Off"]
```

---

## 2. RINCIAN SUBFASE IMPLEMENTASI (`P11.0` – `P11.8`)

### Subphase P11.0: Baseline Audit & Planning Package *(COMPLETED — READ-ONLY)*
- **Deliverables:** 10 dokumen perencanaan di `docs/phase_11/`.
- **Exit Gate:** Baseline `770/770 PASS`, 52 migrasi PG 16.11 terverifikasi, 8 celah (`GAP-RPT01`–`GAP-RPT08`) terinventarisasi.

### Subphase P11.1: Schema/Index Upgrade, BCMath Remediation, Export Packages & Core Query Helper
- **Scope:**
  - Instal `phpoffice/phpspreadsheet` & `barryvdh/laravel-dompdf` via Composer.
  - Migrasi non-destruktif (`cash_flow_section`, `report_group` + indeks performa PG 16.11 pada `journal_entries`, `journal_lines`, `bank_transactions`) diterapkan ke `maarif_keuangan` & `maarif_keuangan_test`.
  - Remediasi accessor `(float)` di `JournalLine.php` & `BusinessTransaction.php` ke pure `Money`/`BCMath` (`GAP-RPT01`).
  - Domain core `app/Domain/Report/`: Enums (`ReportType`, `ExportFormat`, `CashFlowSection`), Exceptions, `ReportFilterDTO`, dan `GlReportQueryHelper`.
- **Exit Gate:** 0 regresi pada 770 test eksisting; indeks & constraint PG terverifikasi.

### Subphase P11.2: General Journal (#3), General Ledger (#4) & Trial Balance (#5) Engines
- **Scope:** `GeneralJournalReportService`, `GeneralLedgerReportService` (running balance per akun), `TrialBalanceReportService` (`Opening`, `Mutation`, `Ending`, `SUM(Dr) === SUM(Cr)`).
- **Tests:** `ReportCoreLedgerTest` (termasuk reversal symmetry & validasi filter lintas tenant).

### Subphase P11.3: Balance Sheet (#10) & Cash Flow Statement (#11) Engines
- **Scope:** `BalanceSheetReportService` (`Assets === Liabilities + Funds + Equity + Unclosed Surplus/Deficit`) & `CashFlowReportService` (klasifikasi `D10` + transfer antar bank net `0.00` + rekonsiliasi saldo kas `11xx`).
- **Tests:** `ReportFinancialStatementsTest`.

### Subphase P11.4: Bank Book (#2), Rincian Kas Riil (#12) & Subledger Reports (#6, #7, #8, #9)
- **Scope:** `BankBookReportService`, `RealCashBreakdownReportService` (`11xx` vs `21xx` `FundPositionService` vs `2200` vs Kas Bebas, 0 `RINCIAN MAKMUR`), `ReceivableSummaryReportService`, `FundAllocationReportService`, & `BankReconciliationSummaryService`.
- **Tests:** `ReportCashAndSubledgerTest`.

### Subphase P11.5: Executive Dashboard (#1) & Unified Forensic Drill-Down Engine
- **Scope:** `DashboardReportService` (KPI menyeluruh) & `ReportDrillDownService` (`Report -> Journal Entry/Line -> BusinessTransaction -> BankTransaction -> Raw Bank Row`) dengan validasi tenant di tiap simpul.
- **Tests:** `ReportDashboardAndDrillDownTest`.

### Subphase P11.6: Official PDF & Excel (`.xlsx`) Export Engine + Formula Injection Guard
- **Scope:** `TabularReportFormatterInterface` adaptor untuk seluruh 12 laporan, `ExcelCellSanitizer`, `ExcelReportExporter` (`PhpSpreadsheet`), `PdfReportExporter` (`Dompdf` + Blade template LP Ma'arif hijau-kuning-putih, `isRemoteEnabled = false`), serta audit log `REPORT_EXPORTED`.
- **Tests:** `ReportExportEngineTest` (membaca ulang file `.xlsx` via PhpSpreadsheet IOFactory & memverifikasi header `%PDF-1.` + sanitasi formula injection).

### Subphase P11.7: Complete REST API (`/api/v1/reports/...`) & Fail-Closed RBAC
- **Scope:** `ReportController` untuk seluruh 12 laporan, `/drill-down`, dan `/{reportType}/export` dengan `TenantContext` + RBAC fail-closed (`report.view` vs `report.export` ketat pada `OPERATOR`/`RECONCILER`/`APPROVER`).
- **Tests:** `ReportApiAndRbacAuthorizationTest` (seluruh 7 role RBAC + 401 + cross-tenant 403).

### Subphase P11.8: Golden Gate (10 Scenarios), 20-Risk Adversarial, Live PG 16.11 Verification & Sign-Off
- **Scope:**
  - `GoldenGateReportTestSuiteTest` (10 skenario lengkap + keselarasan silang antar ke-12 laporan).
  - `AdversarialReportSecurityTest` (seluruh 20 ancaman `RSK-P01`–`RSK-P20`).
  - `PostgreSqlReportIntegrationTest` (`maarif_keuangan_test`: query plan/indeks & verifikasi angka besar beyond float64 `> Rp 90 Triliun`).
  - Audit statis (Pint PSR-12 100%, **0 `(float)` cast** di `app/Domain/Report/`, 0 `RINCIAN MAKMUR`), laporan `P11_8_GOLDEN_GATE_VERIFICATION_REPORT.md` & `PHASE_11_FINAL_SIGN_OFF_REPORT.md`.
- **Exit Gate:** 100% seluruh suite Phase 1–11 PASS, 0 failures, 0 skipped, 0 variance.
