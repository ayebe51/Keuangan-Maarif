# P20.1 — OPENING BALANCE BOUNDARY FIX IMPLEMENTATION REPORT

> **Subfase:** `P20.1` (Track P0)  
> **Status:** **PASS**

---

## 1. Masalah yang Diselesaikan

Ketika periode fiskal dimulai tanggal `2026-07-01` dan jurnal saldo awal (`entry_type = 'opening_balance'`) bertanggal `2026-07-01`, query sebelumnya memfilter saldo awal dengan `entry_date < $dateFrom` dan mutasi periode dengan `entry_date >= $dateFrom`. Akibatnya:
- `CashFlowReportService` melaporkan `opening_cash_balance = 0.00` dan menggelembungkan `operating_inflows` sebesar `+Rp 1.481.391.404,00`.
- `ReconciliationLedgerResolver` melaporkan `ledger_opening_balance = 0.00` dan menggabungkan saldo awal ke `ledger_total_debits`.
- `GlReportQueryHelper`, `BankBookReportService`, dan `GeneralLedgerReportService` mengalami gejala serupa saat `date_from = 2026-07-01`.

---

## 2. Perubahan Kode

- [GlReportQueryHelper.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/GlReportQueryHelper.php): Menambahkan `scopeOpeningBoundary()` (`entry_date < $boundaryDate OR (entry_date = $boundaryDate AND entry_type = 'opening_balance')`) dan `scopePeriodActivity()` (`[dateFrom, dateTo]` mengecualikan `opening_balance` pada `$dateFrom`, kecuali caller memfilter `entry_type = 'opening_balance'`). Memperbaiki `TrialBalanceReportService`, `GeneralLedgerReportService`, dan `DashboardReportService`.
- [CashFlowReportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/CashFlowReportService.php): Menggunakan `scopeOpeningBoundary()` & `scopePeriodActivity()`.
- [BankBookReportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/BankBookReportService.php): Menggunakan `scopeOpeningBoundary()` & `scopePeriodActivity()`.
- [GeneralLedgerReportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/GeneralLedgerReportService.php): Menggunakan `scopePeriodActivity()`.
- [ReconciliationLedgerResolver.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Reconciliation/Services/ReconciliationLedgerResolver.php): Menggunakan `scopeOpeningBoundary()` & `scopePeriodActivity()`.
- [P20_1_OpeningBalanceBoundaryTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P20_1_OpeningBalanceBoundaryTest.php): Suite uji baru memverifikasi ke-5 modul dengan `opening_balance` tertanggal tepat pada hari pertama periode (`2026-07-01`).

---

## 3. Hasil Verifikasi

- **Targeted Regression (`Report|Reconciliation|P136|P137`):** **119/119 PASS** (`1753` assertions).
- **Test Baru (`P20_1_OpeningBalanceBoundaryTest`):** **1/1 PASS** (`27` assertions).
- **Live PostgreSQL `maarif_keuangan` (Read-Only Probe):**
  - `CashFlowReportService`: `opening_cash_balance = 1481391404.00`, `total_inflows = 212750899.00`, `total_outflows = 327905998.00`, `net_cash_change = -115155099.00`, `computed_ending_cash_balance = 1366236305.00`, `variance = 0.00`, `is_reconciled_to_gl = true`.
  - `ReconciliationLedgerResolver` (Giro 308): `ledgerOpeningBalance = 101955926.20`, `ledgerTotalDebits = 96255.00`, `ledgerEndingBalance = 102043930.20`.
- **Laravel Pint PSR-12:** **PASS**.
