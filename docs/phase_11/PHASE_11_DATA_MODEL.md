# DOKUMEN DESAIN MODEL DATA (DATA MODEL & SCHEMA SPECIFICATION)
## PHASE 11 — OFFICIAL FINANCIAL REPORTING, DRILL-DOWN & EXPORT ENGINE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Date:** 4 Desember 2026  
**Document Code:** DAT-PHASE-11-SCHEMA  
**Target RDBMS:** PostgreSQL 16.11 (`maarif_keuangan` & `maarif_keuangan_test`) + SQLite compatibility  

---

## 1. STRATEGI SCHEMA NON-DESTRUKTIF PHASE 11

Phase 11 bersifat **read-only terhadap data akuntansi**. Perubahan skema berfokus hanya pada:
1. **Metadata Klasifikasi Laporan & Arus Kas (`GAP-RPT03`):**
   - Menambahkan kolom opsional pada `accounts`: `cash_flow_section` (`VARCHAR(40)` nullable, CHECK `IN ('operating_in', 'operating_out', 'restricted_fund', 'transfer', 'non_cash')`) dan `report_group` (`VARCHAR(60)` nullable) untuk override/mapping laporan Neraca & Arus Kas per akun COA tanpa memutus skema eksisting.
   - Menambahkan kolom opsional pada `transaction_categories`: `cash_flow_section` (`VARCHAR(40)` nullable, CHECK sama) agar aturan Arus Kas `D10` dapat mengikuti kategori transaksi maupun fallback deterministik berdasarkan tipe akun kontra-jurnal.
2. **Indeks Performa Query Pelaporan (`GAP-RPT08`):**
   - Pada `journal_entries`: indeks komposit `idx_je_org_status_date (organization_id, status, entry_date, id)`.
   - Pada `journal_lines`: indeks komposit `idx_jl_org_account_entry (organization_id, account_id, journal_entry_id)` dan `idx_jl_org_bank_entry (organization_id, bank_account_id, journal_entry_id)`.
   - Pada `bank_transactions`: indeks komposit `idx_btx_org_bank_date (organization_id, bank_account_id, transaction_date, id)` (melengkapi indeks yang sudah ada jika belum tercakup).
3. **Seeded `AccountMapping(TYPE_REPORT_CATEGORY)` (Opsional/Terstandarisasi):**
   - Memanfaatkan `account_mappings` (`mapping_type = 'report_category'`) yang **sudah ada** pada `AccountMapping.php` untuk pemetaan kelompok Neraca/Arus Kas apabila organisasi menambahkan akun COA baru di masa depan.

---

## 2. ATURAN DETERMINISTIK PEMETAAN LAPORAN (FALLBACK AMAN)

Apabila `accounts.cash_flow_section` atau `account_mappings(report_category)` bernilai `NULL` (misal pada COA standar hasil `CoaSeeder`), engine pelaporan menggunakan aturan deterministik berikut:
1. **Neraca (`BalanceSheetReportService`):**
   - `account_type = 'asset'` $\rightarrow$ **ASET** (dibagi menjadi `Kas & Setara Kas` [`11xx`], `Piutang` [`12xx`], `Aset Lainnya`).
   - `account_type = 'liability'` $\rightarrow$ **LIABILITAS & DANA TERIKAT** (dibagi menjadi `Kewajiban Dana Terikat` [`21xx`], `Titipan / Unapplied Cash` [`2200`], `Liabilitas Lainnya`).
   - `account_type = 'equity'` $\rightarrow$ **EKUITAS**, ditambah komponen terhitung **`Surplus / Defisit Periode Berjalan`** = `SUM(Pendapatan 4xxx) - SUM(Beban 5xxx)` hingga `as_of_date` (dikurangi atau ditambah ke ekuitas agar Neraca selalu seimbang eksak apabila jurnal penutup akhir tahun belum diposting!).
2. **Arus Kas (`CashFlowReportService` — `D10`):**
   - Menganalisis setiap entri jurnal terposting yang menyentuh **minimal satu akun Kas/Bank (`11xx`)**.
   - Jika seluruh baris kas/bank pada entri jurnal tersebut berpasangan dengan akun kas/bank lain (`11xx` $\leftrightarrow$ `11xx`) $\rightarrow$ diklasifikasikan sebagai **`Pemindahan Antar Rekening (Transfer)`** (arus masuk & keluar saling meniadakan secara neto = `0.00`).
   - Jika kontra-baris menyentuh `21xx` (*Fund Liability*) $\rightarrow$ **`Arus Kas Dana Terikat / Program`**.
   - Jika kontra-baris menyentuh `4xxx`, `1210`, atau `2200` pada arus kas masuk $\rightarrow$ **`Arus Kas Masuk Operasional`** (dipecah per akun/kategori kontra).
   - Jika kontra-baris menyentuh `5xxx` atau beban operasional pada arus kas keluar $\rightarrow$ **`Arus Kas Keluar Operasional`** (dipecah per akun/kategori kontra).
   - Entri `opening_balance` sebelum `date_from` masuk ke **`Saldo Awal Kas & Setara Kas`**, sehingga:
     $$\text{Saldo Awal Kas} + \text{Kenaikan/(Penurunan) Kas Bersih} \equiv \text{Saldo Akhir Kas GL (11xx)}$$
     selalu berimbang **Rp 0,00 selisih**!

---

## 3. REMEDIASI PRESISI MODEL (`GAP-RPT01`)

Pada Subfase `P11.1`, accessor `JournalLine::debit()` dan `JournalLine::credit()` serta `BusinessTransaction::amount()` direkomendasikan untuk beralih dari `number_format((float) ...)` ke cast `'decimal:2'` atau `Money::of($val ?? '0.00')->getAmount()` agar 100% bebas cast `(float)` dan identik antara SQLite & PostgreSQL 16.11.
