# DOKUMEN PENEMUAN DOMAIN (DOMAIN DISCOVERY)
## PHASE 11 — OFFICIAL FINANCIAL REPORTING, DRILL-DOWN & EXPORT ENGINE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Date:** 4 Desember 2026  
**Document Code:** DOM-PHASE-11-DISC  
**Scope:** Seluruh 12 Laporan Keuangan Resmi (`IMPLEMENTATION_PLAN.md` §14), Unified Drill-Down, & Ekspor PDF/Excel  

---

## 1. PRINSIP DOMAIN PELAPORAN LP MA'ARIF NU PCNU CILACAP

1. **Ledger & Subledger sebagai Satu-Satunya Sumber Kebenaran:**
   - Seluruh angka pada 12 laporan **wajib** berasal dari query agregasi deterministik terhadap `journal_entries` (`status IN ('posted', 'reversed')`) + `journal_lines` + subledger resmi (`receivables`, `fund_ledger_entries`, `reconciliations`, `bank_transactions`).
   - Dilarang keras menyimpan saldo terhardcode, membaca sel Excel, atau memanipulasi hasil penjumlahan menggunakan tipe floating-point (`(float)`/`(double)`).
2. **Penanganan Reversal yang Eksak:**
   - Pada arsitektur Phase 3–10, ketika jurnal dibalik (`status = 'reversed'`), jurnal pembalik baru berstatus `'posted'` dengan nominal berlawanan diterbitkan. Oleh karena itu, seluruh laporan GL wajib mengagregasi jurnal berstatus `posted` **dan** `reversed` agar efek neto keduanya saling meniadakan secara eksak; jurnal `draft` tidak pernah masuk laporan keuangan resmi.
3. **Kesesuaian dengan Keputusan Terbuka (`docs/decisions/OPEN_DECISIONS.md`):**
   - **`D1` (Basis Pelaporan):** Cash-basis untuk pengakuan pendapatan operasional saat kas masuk, sementara piutang (`1210`) dan dana terikat (`21xx`) dilacak secara subledger di Neraca.
   - **`D2` (Definisi Akun `21xx`):** Diperlakukan sebagai **Kewajiban Dana Terikat / *Restricted Fund Liability Bucket*** di bagian Liabilitas pada Neraca; realisasi dana mengurangi liabilitas `21xx` secara langsung sesuai subledger.
   - **`D9` (Format Pelaporan Akhir):** Angka total dan logika drill-down wajib 100% akurat terhadap buku besar, dengan layout tabel standar aplikasi yang bersih, modern, dan mendukung ekspor PDF & Excel.
   - **`D10` (Klasifikasi Arus Kas):** Mengikuti pengelompokan resmi LP Ma'arif (`Operasional Penerimaan`, `Operasional Pengeluaran`, `Dana Terikat / Program`, `Pemindahan Antar Rekening / Transfer`) berbasis mapping akun/kategori.
   - **`D12` (Laporan `RINCIAN KAS RIIL`):** Merupakan **proyeksi manajerial lintas dimensi** (*Cash & Bank GL Accounts `11xx` vs Restricted Fund Liabilities `21xx` vs Unapplied Cash `2200` vs Unrestricted Cash*), bukan rekening bank terpisah.
4. **Invarian Permanen `R14/L3`:**
   - **`RINCIAN MAKMUR` tetap mutlak OUT OF SCOPE** pada seluruh 12 laporan, template PDF/Excel, filter, maupun pengujian.

---

## 2. TAKSONOMI 12 LAPORAN RESMI & KONTRAK SUMBER DATA

| # | Kode Laporan | Judul Resmi | Sumber Data Utama | Parameter Filter Kunci |
| :-: | :--- | :--- | :--- | :--- |
| **1** | `dashboard` | **Dashboard Eksekutif** | GL (`11xx`, `4xxx`, `5xxx`), AR (`1210`), Fund (`21xx`), Reconciliation | `as_of_date`, `fiscal_period_id` |
| **2** | `bank_book` | **Buku Bank** | `bank_transactions` + `journal_lines` (`11xx`) | `bank_account_id`, `date_from`, `date_to`, `direction` |
| **3** | `general_journal` | **Jurnal Umum** | `journal_entries` + `journal_lines` + `journal_entry_sources` | `date_from`, `date_to`, `fiscal_period_id`, `entry_type`, `account_id` |
| **4** | `general_ledger` | **Buku Besar** | `accounts` + `journal_lines` + `journal_entries` | `account_id` (wajib/opsional semua), `date_from`, `date_to`, `counterparty_id`, `fund_id`, `program_id` |
| **5** | `trial_balance` | **Neraca Saldo (Trial Balance)** | `accounts` + `journal_lines` + `journal_entries` | `date_from`, `date_to`, `fiscal_period_id`, `include_zero_balance` |
| **6** | `receivables` | **Laporan Piutang Madrasah** | `receivables` + `receivable_ledger_entries` + `SubledgerGlReconciliationService` | `as_of_date`, `counterparty_id`, `billing_type_id`, `status` |
| **7** | `receivable_aging` | **Laporan Aging Piutang** | `ReceivableAgingService` (Phase 8) | `as_of_date`, `counterparty_id`, `billing_type_id`, `aging_bucket` |
| **8** | `fund_allocations` | **Laporan Alokasi & Posisi Dana** | `FundGlReconciliationService` + `FundPositionService` (Phase 9) | `as_of_date`, `fund_id`, `bank_account_id`, `program_id`, `fund_type` |
| **9** | `bank_reconciliation` | **Laporan Rekonsiliasi Bank** | `ReconciliationReportService` (Phase 10) + ringkasan lintas rekening | `reconciliation_id` / `bank_account_id`, `fiscal_period_id` |
| **10** | `balance_sheet` | **Neraca (Laporan Posisi Keuangan)** | `accounts` (`asset`, `liability`, `equity`, `revenue`, `expense`) + `journal_lines` | `as_of_date`, `fiscal_period_id`, `include_zero_balance` |
| **11** | `cash_flow` | **Laporan Arus Kas** | `journal_lines` akun kas/bank (`11xx`) + kontra-akun / `transaction_categories` | `date_from`, `date_to`, `fiscal_period_id`, `bank_account_id` |
| **12** | `real_cash_breakdown` | **Laporan Rincian Kas Riil** | GL Kas/Bank (`1110..11xx`) + `FundPositionService` (`21xx`) + `2200` | `as_of_date`, `bank_account_id`, `fund_id`, `program_id` |

---

## 3. ARSITEKTUR UNIFIED DRILL-DOWN (`Report -> Journal -> Transaction -> Raw`)

Setiap angka atau baris pada ke-12 laporan wajib dapat ditelusuri hingga dokumen sumber aslinya:
1. **Level 1 — Report Line:** Baris ringkasan laporan (misal akun `1120` di Neraca/Trial Balance, baris item di Arus Kas/Rincian Kas Riil, atau baris Buku Besar).
2. **Level 2 — Journal Entries & Lines (`journal_entries` / `journal_lines`):** Daftar entri jurnal terposting yang membentuk nominal tersebut (termasuk `entry_number`, `entry_date`, `debit`, `credit`, `counterparty`, `fund`, `program`, `bank_account`).
3. **Level 3 — Domain Source / BusinessTransaction (`journal_entry_sources` & `business_transactions`):** Asal transaksi bisnis (`business_transaction`, `receivable`, `receivable_allocation`, `fund_allocation`, `fund_realization`, `fund_return`, `reconciliation_adjustment`, `opening_balance`).
4. **Level 4 — Bank Statement & Raw Source (`bank_transactions` -> `bank_raw_sources`):** Mutasi bank terimpor (`bank_import`, `row_sequence`) hingga baris mentah CSV/XLSX asli (`source_file`, `source_sheet`, `source_row`, `raw_data`).
