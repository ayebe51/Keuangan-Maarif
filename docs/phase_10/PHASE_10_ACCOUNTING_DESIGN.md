# DOKUMEN DESAIN AKUNTANSI (ACCOUNTING DESIGN & POLICIES)
## PHASE 10 — BANK RECONCILIATION & STATEMENT-TO-LEDGER CONTROL
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED ACCOUNTING STANDARDS (NO APPLICATION CODE)  
**Date:** 2 Desember 2026  
**Document Code:** ACC-PHASE-10-DESIGN  
**Parent Framework:** Accounting Invariants Rev.3, Transaction Rulebook (`R01`–`R15`), Phase 7 Single Accounting Core

---

## 1. FORMULA KANONIKAL REKONSILIASI BANK (RULE R01/R02 COMPLIANT)

Seluruh kalkulasi wajib dieksekusi dalam **BCMath skala 2 desimal (`DECIMAL(18,2)`)** tanpa satu pun `(float)` cast:

### 1.1 Sisi Rekening Koran Bank (*Bank Statement Side*)
Mengikuti **Rule R01 (Bank CREDIT = Cash-In)** dan **Rule R02 (Bank DEBIT = Cash-Out)**:
$$\text{Statement Ending} = \text{Statement Opening} - \text{Bank Debits (OUT)} + \text{Bank Credits (IN)}$$

### 1.2 Sisi Buku Besar Kas/Bank (*General Ledger Side*)
Akun GL Bank (`1120`, `1130`, `1140`, `1111`, dst.) adalah akun **Aset bersaldo normal DEBIT**:
$$\text{Ledger Opening} = \sum_{\text{entry\_date} < \text{period\_start}} (\text{debit} - \text{credit}) \quad \text{pada } \text{journal\_lines.account\_id} = \text{COA}(\text{BankAccount})$$
$$\text{Ledger Period Debits (Cash In)} = \sum_{\text{period\_start} \le \text{entry\_date} \le \text{period\_end}} \text{debit}$$
$$\text{Ledger Period Credits (Cash Out)} = \sum_{\text{period\_start} \le \text{entry\_date} \le \text{period\_end}} \text{credit}$$
$$\text{Ledger Ending} = \text{Ledger Opening} + \text{Ledger Period Debits} - \text{Ledger Period Credits}$$

*(Catatan penting: Jurnal `posted` maupun `reversed` keduanya diikutsertakan dalam agregasi GL karena reversal dicatat sebagai entri pembalik terpisah yang berstatus `posted`, sehingga efek bersihnya selalu eksak!)*

### 1.3 Rekonsiliasi Dua Sisi (*Two-Way Adjusted Balance Proof*)
$$\text{Raw Difference} = \text{Statement Ending} - \text{Ledger Ending}$$

**Adjusted Bank Balance (Saldo Bank Disesuaikan):**
$$\text{Adjusted Bank} = \text{Statement Ending} + \sum \text{Deposit in Transit} - \sum \text{Outstanding Checks} \pm \sum \text{Bank Errors}$$

**Adjusted Book Balance (Saldo Buku Disesuaikan):**
$$\text{Adjusted Book} = \text{Ledger Ending} + \sum \text{Unrecorded Bank Interest} - \sum \text{Unrecorded Bank Fees/Tax} \pm \sum \text{Book Timing/Errors}$$

**Unexplained Difference (Selisih Tak Terjelaskan — Syarat Wajib Finalisasi):**
$$\text{Unexplained Difference} = \text{Adjusted Bank} - \text{Adjusted Book} \quad \Longrightarrow \quad \textbf{WAJIB = Rp 0,00 untuk Finalisasi (`COMPLETED`)!}$$

---

## 2. ATURAN INTEGRITAS AKUNTANSI PHASE 10

1. **Pencocokan Arah Berlawanan (`R01`/`R02`):**
   - `BankTransaction(direction = IN, amount = X)` **HANYA BOLEH** dicocokkan dengan `JournalLine(debit = X, credit = 0.00)` pada COA Bank yang sesuai.
   - `BankTransaction(direction = OUT, amount = X)` **HANYA BOLEH** dicocokkan dengan `JournalLine(debit = 0.00, credit = X)` pada COA Bank yang sesuai.
   - Upaya mencocokkan `IN` dengan `Credit` atau `OUT` dengan `Debit` **WAJIB DITOLAK** (`InvalidReconciliationWorkflowException`, HTTP 422).
2. **Hanya Jurnal `POSTED`:** Baris jurnal berstatus `draft` atau `rejected` **dilarang** masuk kandidat rekonsiliasi bank.
3. **Jurnal Penyesuaian Eksklusif via Single Accounting Core (`JournalPostingService`):**
   - **Unrecorded Bank Admin Fee / Tax (`bank_fee_unrecorded`):**
     ```text
     Dr 5200 / 51xx Beban Administrasi & Pajak Bank                 Rp X
         Cr 11xx Rekening Bank Terkait (bank_account_id)                 Rp X
     ```
   - **Unrecorded Bank Interest / Jasa Giro (`bank_interest_unrecorded`):**
     ```text
     Dr 11xx Rekening Bank Terkait (bank_account_id)                Rp X
         Cr 4200 Pendapatan Jasa Giro & Bunga Bank                       Rp X
     ```
   - Setelah jurnal penyesuaian diposting oleh Checker ($\ne$ Maker) melalui `JournalPostingService`, `ReconciliationItem` secara atomik berubah dari `unrecorded` menjadi **`matched_pair`** (karena baris jurnal GL kas/bank kini sudah eksis dan cocok 100% dengan `bank_transaction_id`!), dan `Ledger Ending` otomatis ter-refresh!
4. **Larangan Mutasi Akun Pengendali Terlarang:** Jurnal penyesuaian rekonsiliasi bank **TIDAK BOLEH** menunjuk ke akun `1210` (Piutang Madrasah) maupun `21xx` (Fund Control Account — `AD-F05`) tanpa melalui subledger masing-masing.

---

## 3. MATRIKS 10 SKENARIO GOLDEN GATE REKONSILIASI BANK

1. **Skenario 1 — Golden Baseline BRI Giro 308 (`1120`):** Opening `Rp 72.125.396,20`, Bank Debet `Rp 5.539,00`, Bank Kredit `Rp 9.077.695,00` $\rightarrow$ Statement Ending = Ledger Ending = **`Rp 81.197.552,20`**, L1 Exact Auto-Match 100%, `unexplained_difference = Rp 0,00`, finalisasi Maker-Checker `COMPLETED`.
2. **Skenario 2 — Golden Baseline BRI Giro 304 (`1130`) & Tabungan 538 (`1140`):** Rekonsiliasi serentak Giro 304 (`Ending Rp 447.363.340,00`) dan Tabungan 538 (`Ending Rp 681.256.927,80`) termasuk skenario mutasi *MI Darwata Sindangbarang* Kredit `Rp 852.000,00` dan *FK2MI Bantarsari* Debet `Rp 6.069.000,00`.
3. **Skenario 3 — L1 Exact Auto-Match (Reference + Linked BT + Unique Amount):** Mutasi bank terhubung ke `BusinessTransaction` terposting otomatis ter-match `L1` (`confidence = 1.0000`) tanpa review manual.
4. **Skenario 4 — L2 Strong Date-Window Suggestion ($\pm 3$ Hari + Counterparty):** Mutasi bank 12 Maret cocok dengan jurnal 10 Maret (selisih 2 hari, nominal sama, counterparty sama) $\rightarrow$ masuk status `suggested` (`L2`), **bukan** auto-match, lalu dikonfirmasi `RECONCILER` menjadi `matched`.
5. **Skenario 5 — L3 Aggregate Match N:1 (Multiple Bank Rows = 1 Journal Line):** 2 setoran bank (`Rp 1.500.000,00` + `Rp 2.500.000,00`) cocok tepat dengan 1 jurnal kolektif `Rp 4.000.000,00` melalui `ReconciliationMatchGroup` (`bank_total = ledger_total = 4.000.000,00`).
6. **Skenario 6 — L3 Split Match 1:N (1 Bank Row = Multiple Journal Lines):** 1 mutasi bank OUT `Rp 10.000.000,00` cocok tepat dengan 2 baris jurnal kas bank (`Rp 6.000.000,00` + `Rp 4.000.000,00`) melalui `ReconciliationMatchGroup`.
7. **Skenario 7 — L4 Manual Force Match + Bukti Dokumenter:** Pencocokan manual oleh `RECONCILER` dengan bukti wajib (`evidence`) + persetujuan `APPROVER` (`Maker != Checker`).
8. **Skenario 8 — Timing Differences (*Deposit in Transit* & *Outstanding Check*):** Jurnal kas masuk akhir bulan belum cair di bank (`+Rp 3.000.000,00` sisi bank) dan pencairan belum terdebet di bank (`-Rp 1.250.000,00` sisi bank) $\rightarrow$ disetujui `APPROVER` $\rightarrow$ `Adjusted Bank === Adjusted Book`, `unexplained_difference = Rp 0,00`.
9. **Skenario 9 — Unrecorded Bank Fee (`Rp 5.539,00`) & Bank Interest (`Rp 125.000,00`) $\rightarrow$ Adjustment Journal via `JournalPostingService`:** Exception bank fee & bunga bank diposting menjadi jurnal GL resmi via `JournalPostingService` (`source_type = 'reconciliation_adjustment'`), secara atomik berubah menjadi `matched_pair`, dan menyamakan `Statement Ending === Ledger Ending`.
10. **Skenario 10 — Reopen Ter-Audit & Period Close Blocker (`FiscalPeriodService::closePeriod()`):** Rekonsiliasi yang masih berselisih atau memiliki exception belum disetujui **memblokir** `closePeriod()` (`BankReconciliationPeriodCloseException`); setelah seluruh selisih/exception disetujui dan rekonsiliasi `COMPLETED`, `closePeriod()` berhasil penuh; serta percobaan `reopen()` pada periode `CLOSED` ditolak (`ClosedFiscalPeriodException`).
