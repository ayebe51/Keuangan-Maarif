# DOKUMEN RENCANA ARSITEKTUR (ARCHITECTURE PLAN)
## PHASE 11 — OFFICIAL FINANCIAL REPORTING, DRILL-DOWN & EXPORT ENGINE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Date:** 4 Desember 2026  
**Document Code:** ARC-PHASE-11-PLAN  
**Parent Baseline:** Phase 10 Final Sign-Off (`docs/phase_10/PHASE_10_FINAL_SIGN_OFF_REPORT.md`, commit `3982b22`)  

---

## 1. EXECUTIVE SUMMARY

Phase 11 membangun domain **`backend/app/Domain/Report/`** sebagai lapisan pelaporan terpadu yang **100% read-only** di atas seluruh domain inti Phase 3–10 (`Accounting`, `Bank`, `Classification`, `Receivable`, `Fund`, dan `Reconciliation`), sekaligus menambahkan layanan **Unified Drill-Down** dan **Export Engine (PDF & Excel `.xlsx`)** tanpa menyentuh tabel mutasi transaksi maupun membuat mesin akuntansi paralel.

---

## 2. ARSITEKTUR MODUL `backend/app/Domain/Report/`

```text
app/Domain/Report/
├── Contracts/
│   └── TabularReportFormatterInterface.php   # Kontrak normalisasi data laporan ke tabel PDF/Excel
├── DTOs/
│   └── ReportFilterDTO.php                   # Filter terstandarisasi (tenant, period, dates, account, fund, counterparty, program)
├── Enums/
│   ├── ReportType.php                        # 12 tipe laporan kanonikal
│   ├── ExportFormat.php                      # json, pdf, xlsx
│   └── CashFlowSection.php                   # operating_in, operating_out, restricted_fund, transfer_net
├── Exceptions/
│   ├── InvalidReportFilterException.php      # HTTP 422 rentang tanggal/filter tidak valid
│   └── UnsupportedExportFormatException.php  # HTTP 422 format ekspor tidak didukung
└── Services/
    ├── GlReportQueryHelper.php               # Query helper murni BCMath atas journal_entries + journal_lines (posted/reversed)
    ├── DashboardReportService.php            # #1 Dashboard Eksekutif
    ├── BankBookReportService.php             # #2 Buku Bank
    ├── GeneralJournalReportService.php       # #3 Jurnal Umum
    ├── GeneralLedgerReportService.php        # #4 Buku Besar
    ├── TrialBalanceReportService.php         # #5 Trial Balance
    ├── ReceivableSummaryReportService.php    # #6 & #7 Wrapper Piutang & Aging (delegasi ke ReceivableAgingService & SubledgerGlReconciliationService)
    ├── FundAllocationReportService.php       # #8 Wrapper Alokasi Dana (delegasi ke FundGlReconciliationService & FundPositionService)
    ├── BankReconciliationSummaryService.php  # #9 Wrapper & ringkasan lintas rekening (delegasi ke ReconciliationReportService)
    ├── BalanceSheetReportService.php         # #10 Neraca (Balance Sheet)
    ├── CashFlowReportService.php             # #11 Laporan Arus Kas
    ├── RealCashBreakdownReportService.php    # #12 Rincian Kas Riil (11xx vs 21xx vs 2200)
    ├── ReportDrillDownService.php            # Unified Drill-Down: Report -> Journal -> BusinessTransaction -> BankTransaction -> Raw Bank Row
    └── Export/
        ├── ExcelCellSanitizer.php            # Pencegahan CSV/Excel Formula Injection (=, +, -, @, \t, \r)
        ├── ExcelReportExporter.php           # Exporter PhpSpreadsheet (.xlsx) multi-sheet / formatted header + BCMath numeric text/precision
        └── PdfReportExporter.php             # Exporter Dompdf (.pdf) template Blade LP Ma'arif (hijau-kuning-putih, bersih, audit footer)
```

---

## 3. PRINSIP INTEGRASI & BATASAN ARSITEKTUR

1. **Zero Duplication / Reuse Existing Domain Engines:**
   - Laporan #6/#7 menggunakan langsung `ReceivableAgingService` & `SubledgerGlReconciliationService`.
   - Laporan #8 menggunakan langsung `FundGlReconciliationService` & `FundPositionService`.
   - Laporan #9 menggunakan langsung `ReconciliationReportService`.
   - Laporan #12 (*Rincian Kas Riil*) mengombinasikan saldo kas/bank GL dari `GlReportQueryHelper` dengan proyeksi terikat per rekening bank dari `FundPositionService`.
2. **Pure BCMath & Zero Float:**
   - `GlReportQueryHelper` membaca nilai mentah `DECIMAL(18,2)` langsung dari query builder (`DB::table`) dan melakukan seluruh penjumlahan/pengurangan lewat `Money::of()` / `bcadd()` / `bcsub()`, sekaligus meremediasi `JournalLine.php` agar tidak memanggil `(float)` cast (`GAP-RPT01`).
3. **Tenant Isolation & Fail-Closed RBAC:**
   - Seluruh service memvalidasi `TenantContext::getTenantId()` (`CrossTenantViolationException` bila selisih) dan menolak parameter `account_id`, `bank_account_id`, `fund_id`, `counterparty_id`, atau `fiscal_period_id` milik tenant lain!
   - Endpoint JSON view & drill-down mewajibkan `report.view` (atau izin domain terkait sesuai matriks API); endpoint ekspor `.pdf` / `.xlsx` mewajibkan **`report.export`** secara ketat (sehingga `ACCOUNTING_OPERATOR`, `RECONCILER`, dan `APPROVER` mendapat HTTP 403 saat mencoba ekspor).
4. **Identitas Visual PDF & Excel LP Ma'arif (`Personal Rules §8`):**
   - Template PDF menggunakan tampilan modern, bersih, ringan, dominan putih dengan aksen identitas resmi LP Ma'arif NU (hijau `#15803d`, aksen kuning emas `#eab308`, tipografi rapi, tanda tangan/stempel metadata periode & timestamp generator).
