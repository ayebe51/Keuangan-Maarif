# DOKUMEN DESAIN AKUNTANSI (ACCOUNTING DESIGN & FORMULAS)
## PHASE 11 — OFFICIAL FINANCIAL REPORTING, DRILL-DOWN & EXPORT ENGINE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Date:** 4 Desember 2026  
**Document Code:** ACC-PHASE-11-DESIGN  
**Precision Standard:** `DECIMAL(18,2)` + `BCMath` / `Money` (ZERO `FLOAT` / `DOUBLE`)  

---

## 1. FORMULA KANONIKAL & TIE-OUT INVARIAN 12 LAPORAN

### 1.1 Trial Balance (Neraca Saldo)
Untuk setiap akun `A` pada rentang `[date_from, date_to]`:
- **Saldo Normal (`debit` untuk `asset`/`expense`; `credit` untuk `liability`/`equity`/`revenue`):**
  $$\text{Opening Net} = \sum_{d < \text{date\_from}} (\text{debit} - \text{credit})$$
  *(disajikan sebagai `opening_debit` jika $\ge 0$, `opening_credit` jika $< 0$)*
- **Mutasi Periode:** $\text{Period Debit} = \sum_{d \in [\text{from, to}]} \text{debit}$, $\text{Period Credit} = \sum_{d \in [\text{from, to}]} \text{credit}$
- **Ending Balance:** $\text{Ending Net} = \text{Opening Net} + \text{Period Debit} - \text{Period Credit}$
- **Invarian Wajib:**
  $$\sum \text{Opening Debit} \equiv \sum \text{Opening Credit}, \quad \sum \text{Period Debit} \equiv \sum \text{Period Credit}, \quad \sum \text{Ending Debit} \equiv \sum \text{Ending Credit}$$

### 1.2 Buku Besar (General Ledger)
Untuk setiap akun `A` pada `[date_from, date_to]`:
- Mulai dari `Opening Balance` (sesuai saldo normal akun).
- Untuk setiap baris jurnal terposting diurutkan berdasarkan `(entry_date ASC, journal_entry_id ASC, line_number ASC, id ASC)`:
  - Akun bersaldo normal Debit: $\text{Running} = \text{Running} + \text{debit} - \text{credit}$
  - Akun bersaldo normal Kredit: $\text{Running} = \text{Running} + \text{credit} - \text{debit}$
- `Closing Balance` baris terakhir **wajib sama persis** dengan `Ending Balance` akun tersebut di Trial Balance & Neraca!

### 1.3 Buku Bank (Bank Book)
Untuk setiap `BankAccount` (COA `11xx` via `AccountMappingResolver::resolveBankAccount()`):
- Menyajikan posisi sisi **Rekening Koran (`bank_transactions`)** dan **Buku Besar Bank (`journal_lines`)** dalam rentang `[date_from, date_to]`:
  - Saldo awal GL bank, mutasi masuk (`debit`), mutasi keluar (`credit`), running balance per transaksi, saldo akhir GL bank.
  - Status rekonsiliasi per mutasi bank (`unreconciled`, `suggested`, `matched`, `reconciled`, `excluded`) serta tautan ke nomor jurnal GL dan nomor rekonsiliasi.

### 1.4 Neraca (Balance Sheet — `as_of_date`)
Menghitung posisi kumulatif seluruh jurnal terposting dengan `entry_date <= as_of_date`:
- **Total Aset:** $\sum_{\text{type='asset'}} (\text{debit} - \text{credit})$
- **Total Liabilitas & Dana Terikat:** $\sum_{\text{type='liability'}} (\text{credit} - \text{debit})$ (memisahkan kelompok `21xx` Dana Terikat & `2200` Titipan).
- **Total Ekuitas Dasar:** $\sum_{\text{type='equity'}} (\text{credit} - \text{debit})$
- **Surplus / (Defisit) Berjalan:** $\sum_{\text{type='revenue'}} (\text{credit} - \text{debit}) - \sum_{\text{type='expense'}} (\text{debit} - \text{credit})$
- **Invarian Fundamental Neraca (Accounting Equation):**
  $$\text{Total Aset} \equiv \text{Total Liabilitas \& Dana Terikat} + (\text{Ekuitas Dasar} + \text{Surplus/Defisit Berjalan}) \quad (\text{variance} = \text{Rp } 0{,}00)$$

### 1.5 Laporan Arus Kas (`CashFlowReportService` — `D10`)
Menghitung seluruh mutasi kas/setara kas (`11xx`, baik Kas Tunai `1110` maupun Bank `1120..1140`):
- $\text{Saldo Awal Kas} = \sum_{\text{11xx}, d < \text{date\_from}} (\text{debit} - \text{credit})$
- $\text{Arus Kas Bersih} = \text{Arus Operasional Bersih} + \text{Arus Dana Terikat Bersih} + \text{Transfer Antar Kas/Bank (Net 0)}$
- **Invarian Arus Kas:**
  $$\text{Saldo Awal Kas} + \text{Arus Kas Bersih} \equiv \text{Saldo Akhir Kas GL (11xx)}$$

### 1.6 Laporan Rincian Kas Riil (`RealCashBreakdownReportService` — `D12`)
Menjawab kebutuhan riil bendahara LP Ma'arif: *"Dari total uang kas & bank yang benar-benar ada, berapa yang merupakan hak Dana Terikat (`21xx`), berapa Titipan/Unapplied (`2200`), dan berapa Kas Bebas/Tak Terikat (`Unrestricted Cash`)?"*
- **Sisi A — Posisi Kas & Bank Fisik/GL (`1110`, `1120`, `1130`, `1140`, `1111`, ...):**
  $$\text{Total Kas \& Bank GL} = \sum_{\text{11xx}, d \le \text{as\_of\_date}} (\text{debit} - \text{credit})$$
- **Sisi B — Peruntukan Kas Riil:**
  1. **Kas Terikat Dana Khusus (`21xx`):** Diambil dari `FundPositionService::getPosition()` per *Fund × BankAccount × Program* (wajib tie-out 100% dengan saldo GL `21xx`).
  2. **Kas Titipan / Unapplied Cash (`2200`):** Saldo GL `2200` (wajib tie-out dengan `CounterpartyCreditBalance` & `unapplied_cash`).
  3. **Kas Bebas / Tak Terikat (`Unrestricted Cash`):**
     $$\text{Kas Bebas} = \text{Total Kas \& Bank GL} - \text{Total Dana Terikat (21xx)} - \text{Total Titipan (2200)}$$
- **Invarian Tie-Out:**
  $$\text{Kas Terikat (21xx)} + \text{Titipan (2200)} + \text{Kas Bebas} \equiv \text{Total Kas \& Bank GL (11xx)}$$

---

## 2. MATRIKS 10 SKENARIO GOLDEN GATE PHASE 11

1. **Skenario 1 — Trial Balance & Balance Sheet Equation Tie-Out:** Jurnal multi-jenis (Opening Balance, Direct Income, Operating Expense, AR Payment, Fund Allocation/Realization) menghasilkan `SUM(Dr) === SUM(Cr)` dan `Assets === Liabilities + Equity + Surplus/Deficit` (`variance = 0.00`).
2. **Skenario 2 — Buku Besar Running Balance & Reversal Symmetry:** Akun `1120` dan `4100` dengan transaksi terposting + 1 jurnal di-*reverse* menampilkan running balance bertahap yang akurat dan saldo akhir sama persis dengan Trial Balance.
3. **Skenario 3 — Jurnal Umum Multi-Filter & Dr=Cr Proof:** Filter tanggal, `entry_type`, dan akun mengembalikan entri terurut lengkap dengan baris debit/kredit seimbang.
4. **Skenario 4 — Buku Bank (`1120` BRI Giro 308) & Tie-Out GL:** Mutasi kas masuk/keluar, status rekonsiliasi bank, dan saldo akhir cocok dengan saldo GL `1120`.
5. **Skenario 5 — Laporan Arus Kas (`D10`) dengan Transfer Antar Rekening Net-Zero:** Penerimaan iuran, pengeluaran operasional, penerimaan/realisasi dana terikat, plus transfer antar bank (`1120 -> 1130` net `0.00`) merekonsiliasi tepat `Opening Cash + Net Cash Flow === Ending Cash`.
6. **Skenario 6 — Laporan Rincian Kas Riil (`D12`):** Kas Bank `Rp 50.000.000,00` berisi Dana Terikat `2110` `Rp 23.000.000,00` + Unapplied `2200` `Rp 2.000.000,00` $\rightarrow$ Kas Bebas tepat `Rp 25.000.000,00`, seluruh dimensi *Bank × Fund* tie-out Rp 0,00 selisih, dan nihil `RINCIAN MAKMUR`.
7. **Skenario 7 — Laporan Piutang & Aging Piutang (`1210`) + Alokasi Dana (`21xx`) + Bank Reconciliation (`11xx`) via Unified Portal:** Seluruh subledger report konsisten 100% dengan Neraca (`1210`, `2110`, `1120`).
8. **Skenario 8 — Dashboard Eksekutif:** KPI Kas Total, Piutang Outstanding, Dana Terikat Tersedia/Terkomitmen, Pendapatan vs Beban vs Surplus/Defisit periode berjalan, dan status rekonsiliasi bank sesuai seluruh laporan detail.
9. **Skenario 9 — Full End-to-End Forensic Drill-Down:** Menelusuri angka dari `Balance Sheet / Rincian Kas Riil` $\rightarrow$ `General Ledger` $\rightarrow$ `JournalEntry/Line` $\rightarrow$ `BusinessTransaction` $\rightarrow$ `BankTransaction` $\rightarrow$ `BankRawSource` (`source_file`, `source_row`, `raw_data`).
10. **Skenario 10 — Ekspor Resmi Excel (`.xlsx`) & PDF (`.pdf`):** Menghasilkan file `.xlsx` valid (dapat dibaca ulang oleh `PhpSpreadsheet`, angka eksak, aman dari formula injection) dan file `.pdf` valid (`%PDF-1.` header, non-empty) dengan audit log `REPORT_EXPORTED` tercatat.
