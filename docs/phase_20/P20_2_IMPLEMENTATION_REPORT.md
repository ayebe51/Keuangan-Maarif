# P20.2 — REAL CASH PURITY & BLOK MERAH MUDA IMPLEMENTATION REPORT

> **Subfase:** `P20.2` (Track P0)  
> **Status:** **PASS**

---

## 1. Masalah yang Diselesaikan

1. `RealCashBreakdownReportService::generate()` sebelumnya memanggil `FundGlReconciliationService::reconcile()` yang melakukan `INSERT INTO audit_logs`, sehingga panggilan GET read-only memicu mutasi database (`SQLSTATE[25006]` pada transaksi PostgreSQL `READ ONLY`).
2. Output laporan `real-cash-breakdown` perlu menampilkan jembatan rekonsiliasi yang jelas terhadap pedoman resmi **Blok Merah Muda (`'RINCIAN KAS RIIL '!$I$1:$O$88`)** agar kas bebas akrual (`11xx - 21xx - 2200`) tidak disalahartikan sebagai defisit kas tunai tanpa mempertimbangkan porsi `21xx` yang masih berbentuk piutang `1210` atau `1220`.

---

## 2. Perubahan Kode

- [FundGlReconciliationService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Services/FundGlReconciliationService.php): Menambahkan parameter `bool $writeAudit = true` pada `reconcile()`. Hanya menulis `AuditService::log` jika `$writeAudit && $actor !== null`.
- [RealCashBreakdownReportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/RealCashBreakdownReportService.php): Memanggil `reconcile(..., writeAudit: false)` dan menambahkan seksi `pink_block_breakdown` (`compartment_1_restricted_funds_21xx`, `compartment_2_program_pools`, `compartment_3_cash_and_non_cash_bridge`) secara pure `BCMath` dengan tetap menjaga kompatibilitas penuh `summary`, `by_cash_account`, dan `by_fund`.
- [P20_2_RealCashPurityAndPinkBlockTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P20_2_RealCashPurityAndPinkBlockTest.php): Uji integrasi memverifikasi zero `audit_logs` insert pada laporan sekaligus tetap menulis audit saat `reconcile()` dipanggil langsung.

---

## 3. Hasil Verifikasi

- **PHPUnit (`P20_2_RealCashPurityAndPinkBlockTest`, `ReportCashAndSubledgerTest`, `FundReconciliationAndPositionTest`):** **8/8 PASS** (`95` assertions).
- **Live PostgreSQL `maarif_keuangan` (`BEGIN TRANSACTION READ ONLY`):** `RealCashBreakdownReportService::generate()` berhasil dieksekusi tanpa error write (`gl_tie_out_variance = 0.00`, `fund_subledger_gl_status = BALANCED`, `receivables_1210_backing_21xx = 516738078.00`).
- **Laravel Pint PSR-12:** **PASS**.
