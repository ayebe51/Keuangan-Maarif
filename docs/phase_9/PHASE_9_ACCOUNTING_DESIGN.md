# DOKUMEN DESAIN AKUNTANSI (ACCOUNTING DESIGN & POLICIES)
## PHASE 9 — FUND / ALLOCATION SUBLEDGER & RESTRICTED FUND GOVERNANCE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED ACCOUNTING STANDARDS (NO APPLICATION CODE)  
**Date:** 2 Desember 2026  
**Document Code:** ACC-PHASE-9-DESIGN  
**Parent Framework:** Accounting Invariants Rev.3, Transaction Rulebook (`R01`–`R15`), & Phase 7 Single Accounting Core  

---

## 1. KERANGKA DASAR & VERIFIKASI CHART OF ACCOUNTS (COA)

Berdasarkan inspeksi langsung terhadap tabel `accounts` pada PostgreSQL 16.11 (`maarif_keuangan`, Organisasi ID `1` — `LP-MAARIF-CLP`) dan `CoaSeeder.php`:

| Kode Akun | Nama Akun Kanonikal | Tipe Akun | Saldo Normal | Postable | Peran dalam Phase 9 |
| :---: | :--- | :---: | :---: | :---: | :--- |
| **`1110`** | Kas Tunai | `asset` | DEBIT | **YES** | Sumber/tujuan kas tunai untuk alokasi, pencairan, atau pengembalian dana. |
| **`1120`** | Bank BRI Giro 308 | `asset` | DEBIT | **YES** | Rekening bank operasional & penerimaan/penyaluran dana. |
| **`1130`** | Bank BRI Giro 304 | `asset` | DEBIT | **YES** | Rekening bank utama penyaluran alokasi operasional modul/ASAS (Workbook Maret 2026). |
| **`1140`** | Bank BRI Tabungan 538 | `asset` | DEBIT | **YES** | Rekening tabungan cadangan dana strategis. |
| **`1210`** | Piutang Madrasah | `asset` | DEBIT | **YES** | **DILARANG sebagai akun Fund** (eksklusif kontrol Phase 8 Receivable). |
| **`2100`** | Alokasi Dana Khusus | `liability` | KREDIT | **NO** | Header induk pengendali dana terikat/alokasi (Non-postable). |
| **`2110`** | Alokasi Operasional Modul | `liability` | KREDIT | **YES** | **Akun Pengendali GL Dana Modul** (legacy `2211`, `2216`, dst.). |
| **`2120`** | Alokasi ASAS | `liability` | KREDIT | **YES** | **Akun Pengendali GL Dana ASAS** (legacy `2204`, `2212`, `2214`, dst.). |
| **`21xx`** | *(Sub-akun Alokasi Khusus Tambahan)* | `liability` | KREDIT | **YES** | Dapat ditambahkan tenant di bawah header `2100` (misal `2130` Dana Beasiswa, `2140` Dana Ramadhan, `2150` Dana Abadi) dengan persetujuan `ACCOUNTING_ADMIN`. |
| **`2200`** | Unapplied Cash / Titipan Belum Teridentifikasi | `liability` | KREDIT | **YES** | **TERISOLASI — DILARANG sebagai akun Fund!** Eksklusif Phase 7/8 `UnappliedCashHandler` & `CounterpartyCreditBalance`. |
| **`3100`** | Saldo Awal / Ekuitas Pembukuan Awal | `equity` | KREDIT | **YES** | Akun lawan untuk saldo awal dana (*opening fund balance* dari Neraca Awal). |
| **`3200`** | Surplus / Defisit Periode Berjalan | `equity` | KREDIT | **YES** | Akun lawan opsional untuk penyisihan dana internal (*internal earmark*) dari surplus tidak terikat. |
| **`4100`** | Pendapatan Iuran & Sertifikasi | `revenue` | KREDIT | **YES** | Sumber alokasi hanya jika ditetapkan oleh kebijakan akuntansi resmi (`AD-F01`/`AD-F02`). |

### 1.1 Perlakuan Policy-Neutral terhadap Keputusan Terbuka `D2` (REV.3)
Sesuai `docs/decisions/OPEN_DECISIONS.md` item **D2** dan `docs/phase_0_5/DATA_DICTIONARY_REVISED.md` Section 5:
- **Safe Default REV.3 yang Diadopsi di Phase 7–9:** Akun `2110` / `2120` / `21xx` bertipe **`liability` (Fund Liability / Deferred-Use Allocation Bucket)** dengan saldo normal **KREDIT**.
- **Kenapa Tidak Memaksa Langsung Menjadi Expense?** Rule **R08** menegaskan: *jangan mengasumsikan seluruh akun 21xx/22xx sebagai beban/expense tanpa mapping yang disetujui*. Penyaluran dana alokasi (`ALLOCATION_DISBURSEMENT`) adalah **pelunasan/realisasi kewajiban dana terikat (`Dr 21xx / Cr Bank`)** yang bersifat **P&L Neutral** (`pnlImpact = DEBIT_LIABILITY`), bukan beban operasional kantor (`5100`).
- **Fleksibilitas Masa Depan (`Policy-Neutral Schema`):** Kolom pada tabel `funds` dinamai `account_id` (bukan `liability_account_id`) sehingga jika Komite Akuntansi di masa depan memindahkan pos dana tertentu (misal *Dana Abadi*) ke *Restricted Equity* (`3xxx`, saldo normal KREDIT), struktur skema tidak berubah — hanya validasi tipe akun di `AccountMappingResolver` yang diperluas sesuai ketetapan `AD-F01`.

---

## 2. ATURAN INTEGRITAS AKUNTANSI PHASE 9

1. **Rule R02 (Bank DEBIT = Cash-Out):** Debet pada rekening koran bank (contoh: *FK2MI Bantarsari — Debet Rp 6.069.000,00*) berarti kas keluar (`direction = OUT`, `Cr Bank 1130`), dan sisi lawannya adalah debit akun alokasi dana (`Dr 2110`).
2. **Rule R08 (Approved Account Mapping Only):** Setiap `Fund` wajib terhubung secara eksplisit ke akun pengendali yang sah dan aktif (`is_postable = true`, leaf account, bukan `2200` dan bukan `1210`). Fallback diam-diam ke `2110` untuk fund tanpa `account_id` (temuan di `MasterDataSeeder` & `AccountMappingResolver`) harus ditutup melalui kewajiban penetapan `account_id` eksplisit pada Phase 9.
3. **Rule R09 (Immutability & Reversal):** Jurnal alokasi, realisasi, dan pengembalian yang sudah `POSTED` bersifat *immutable*. Koreksi wajib menggunakan jurnal pembalik (*reversal*) melalui `JournalPostingService::reverse()`.
4. **Non-GL Commitment Invariant:** `FundCommitment` (komitmen/reservasi dana) **TIDAK MENERBITKAN JURNAL GL** karena tidak ada arus kas maupun kewajiban hukum finansial yang berpindah. Komitmen hanya memengaruhi `committed_amount` dan `available_amount` pada Buku Pembantu Dana.
5. **Single Accounting Core Compliance:** Seluruh jurnal Phase 9 diterbitkan eksklusif melalui `JournalPostingService` (`createDraft` $\rightarrow$ `post` / `postSystemAutomated` / `reverse`) dan dicatat sumber kanonikalnya pada `journal_entry_sources`.
6. **Zero Float Arithmetic:** Seluruh kalkulasi saldo alokasi, komitmen, realisasi, pengembalian, dan rekonsiliasi GL wajib menggunakan `Money` / `BCMath` skala 2 desimal (`DECIMAL(18,2)`).

---

## 3. MATRIKS 10 SKENARIO TRANSAKSI & JURNAL BERPASANGAN

### Skenario 1: Alokasi Dana dari Penerimaan Kas Terikat (`source_type = cash_receipt`)
- **Konteks:** LP Ma'arif menerima setoran kas terikat untuk program *Alokasi Ops Modul II 2025/2026* (Fund `MODUL-II-2526`, control account `2110`) ke Bank BRI Giro 304 (`1130`) sebesar **Rp 25.000.000,00**.
- **Tahap Draft:** `status = draft` $\rightarrow$ **0 jurnal GL**, saldo subledger belum berubah.
- **Tahap Approve & Post (Checker $\ne$ Maker):**
  ```text
  Dr 1130 Bank BRI Giro 304 (bank_account_id = Giro 304)         Rp 25.000.000,00
      Cr 2110 Alokasi Operasional Modul (fund_id = MODUL-II-2526)     Rp 25.000.000,00
  ```
- **Dampak Subledger:** `allocated = 25.000.000,00`, `available = 25.000.000,00`, `FundLedgerEntry(ALLOCATION_POSTED, credit=25.000.000,00, running_gl=25.000.000,00)`.
- **Dampak Laba/Rugi (P&L):** Rp 0,00 (Aset Kas naik = Liabilitas Dana Terikat naik).

---

### Skenario 2: Alokasi Dana via Penyisihan Internal (`source_type = internal_earmark`)
- **Konteks:** Pengurus Cabang menyisihkan **Rp 10.000.000,00** dari Surplus Berjalan (`3200`) untuk *Dana Kegiatan Ramadhan 1447H* (Fund `DANA-RAMADHAN`, control account `2140` / `2110`) berdasarkan SK Pengurus No. `SK-012/LPM/2026`.
- **Jurnal saat Approve & Post:**
  ```text
  Dr 3200 Surplus / Defisit Periode Berjalan                     Rp 10.000.000,00
      Cr 21xx Alokasi Dana Ramadhan (fund_id = DANA-RAMADHAN)         Rp 10.000.000,00
  ```
- **Dampak:** Ekuitas bebas turun Rp 10.000.000,00; Liabilitas/Dana Terikat naik Rp 10.000.000,00. Total kas di bank tidak berubah.

---

### Skenario 3: Saldo Awal Dana dari Neraca Awal (`source_type = opening_balance`)
- **Konteks:** Saldo awal per 1 Maret 2026 dari sheet *NERACA AWAL BULAN* untuk *Alokasi ASAS* (`2120`) sebesar **Rp 15.000.000,00**.
- **Jurnal saat Approve & Post:**
  ```text
  Dr 3100 Saldo Awal / Ekuitas Pembukuan Awal                    Rp 15.000.000,00
      Cr 2120 Alokasi ASAS (fund_id = ALOKASI-ASAS)                   Rp 15.000.000,00
  ```
- **Dampak:** Menjamin saldo pembuka subledger Fund = saldo pembuka GL `2120` sejak hari pertama (selisih = Rp 0,00).

---

### Skenario 4: Penguncian Komitmen Dana (`FundCommitment` — Memo Non-GL)
- **Konteks:** Panitia *FK2MI Bantarsari* mengajukan proposal operasional Modul II senilai **Rp 6.069.000,00** terhadap Alokasi Rp 25.000.000,00 (Skenario 1).
- **Jurnal GL:** **TIDAK ADA (0 baris jurnal GL)**.
- **Dampak Subledger:**
  - `FundCommitment` berstatus `active`, `committed_amount = 6.069.000,00`.
  - `FundAllocation`: `allocated = 25.000.000,00`, `committed = 6.069.000,00`, `disbursed = 0,00`, `available = 18.931.000,00`.
  - `FundLedgerEntry(COMMITMENT_ACTIVATED, debit=0, credit=0, commitment_delta=+6.069.000,00, running_gl=25.000.000,00, running_available=18.931.000,00, journal_entry_id=NULL)`.
- **Dampak Rekonsiliasi GL:** GL `2110` tetap Rp 25.000.000,00 = `running_gl_balance` Subledger Rp 25.000.000,00 (**BALANCED**).

---

### Skenario 5: Realisasi Pencairan Dana dari Komitmen — Kasus Nyata Workbook Maret 2026 (*FK2MI Bantarsari*)
- **Konteks:** Pencairan penuh atas komitmen Skenario 4 kepada **`FK2MI Bantarsari`** via Bank BRI Giro 304 (`1130`) sebesar **Rp 6.069.000,00** (`from_committed = true`, `fund_commitment_id = #1`).
- **Jurnal saat Approve & Post:**
  ```text
  Dr 2110 Alokasi Operasional Modul (fund_id = MODUL-II-2526, counterparty_id = FK2MI)  Rp 6.069.000,00
      Cr 1130 Bank BRI Giro 304 (bank_account_id = Giro 304)                                Rp 6.069.000,00
  ```
- **Dampak Subledger:**
  - `FundCommitment #1`: `realized_amount = 6.069.000,00`, `status = realized`.
  - `FundAllocation`: `allocated = 25.000.000,00`, `committed = 0,00`, `disbursed = 6.069.000,00`, `available = 18.931.000,00`.
  - `FundLedgerEntry(REALIZATION_POSTED, debit=6.069.000,00, commitment_delta=-6.069.000,00, running_gl=18.931.000,00, running_available=18.931.000,00)`.
- **Dampak Rekonsiliasi GL:** GL `2110` = `25.000.000 - 6.069.000 = Rp 18.931.000,00` = Subledger `running_gl_balance` (**BALANCED**).

---

### Skenario 6: Realisasi Pencairan Langsung Tanpa Komitmen (`from_committed = false`)
- **Konteks:** Pencairan langsung Rp 3.000.000,00 dari sisa tersedia Rp 18.931.000,00 kepada *FK2MI Kroya* via Bank BRI Giro 304 (`1130`).
- **Jurnal saat Approve & Post:**
  ```text
  Dr 2110 Alokasi Operasional Modul (fund_id = MODUL-II-2526)     Rp 3.000.000,00
      Cr 1130 Bank BRI Giro 304 (bank_account_id = Giro 304)          Rp 3.000.000,00
  ```
- **Dampak Subledger:** `disbursed = 9.069.000,00`, `available = 15.931.000,00`, `running_gl = 15.931.000,00`.

---

### Skenario 7: Pengembalian Sisa Dana (*FundReturn* — LPJ Sisa Kegiatan)
- **Konteks:** Pasca kegiatan, *FK2MI Bantarsari* mengembalikan sisa dana yang tidak terpakai sebesar **Rp 569.000,00** (merujuk pada `FundRealization #1` senilai Rp 6.069.000,00) ke rekening BRI Giro 304 (`1130`).
- **Validasi Guard:** `569.000,00 <= (realization.amount - realization.returned_amount = 6.069.000,00)` $\rightarrow$ **VALID**.
- **Jurnal saat Approve & Post:**
  ```text
  Dr 1130 Bank BRI Giro 304 (bank_account_id = Giro 304)          Rp 569.000,00
      Cr 2110 Alokasi Operasional Modul (fund_id = MODUL-II-2526)     Rp 569.000,00
  ```
- **Dampak Subledger:**
  - `FundRealization #1`: `returned_amount = 569.000,00`.
  - `FundAllocation`: `allocated = 25.000.000,00`, `disbursed = 9.069.000,00`, `returned = 569.000,00`, `net_realized = 8.500.000,00`, `available = 16.500.000,00`.
  - `FundLedgerEntry(RETURN_POSTED, credit=569.000,00, running_gl=16.500.000,00, running_available=16.500.000,00)`.
- **Verifikasi Return-then-Redisburse:** Apabila seluruh Rp 16.500.000,00 kemudian dicairkan ulang, `disbursed` menjadi `25.569.000,00`, `returned = 569.000,00`, `net_realized = 25.000.000,00 <= allocated (25.000.000,00)` dan `available = 0,00` $\rightarrow$ **SAH secara akuntansi dan lolos constraint baru** (`chk_fund_alloc_net_disbursed_lte_allocated`).

---

### Skenario 8: Pelepasan Komitmen yang Tidak Jadi Dicairkan (`FundCommitment::release`)
- **Konteks:** Komitmen sebesar Rp 4.000.000,00 hanya terealisasi Rp 2.500.000,00; sisa Rp 1.500.000,00 dibatalkan/dilepas.
- **Jurnal GL:** **TIDAK ADA (0 baris jurnal GL)**.
- **Dampak Subledger:** `FundCommitment.released_amount = 1.500.000,00`, `status = released`; `FundAllocation.committed_amount` berkurang Rp 1.500.000,00 dan `available_amount` bertambah Rp 1.500.000,00.

---

### Skenario 9: Pembatalan / Reversal Realisasi Pencairan yang Sudah Posted (`FundRealization::reverse`)
- **Konteks:** Realisasi Rp 3.000.000,00 (Skenario 6) ternyata salah pilih Fund/rekening (belum ada `FundReturn` aktif atas realisasi ini) dan harus dibalik dalam periode fiskal yang masih `OPEN`.
- **Guard:** Ditolak jika realisasi sudah memiliki `FundReturn` aktif (harus reverse return terlebih dahulu) atau periode sudah `CLOSED`.
- **Jurnal Reversal via `JournalPostingService::reverse()`:**
  ```text
  Dr 1130 Bank BRI Giro 304 (bank_account_id = Giro 304)          Rp 3.000.000,00
      Cr 2110 Alokasi Operasional Modul (fund_id = MODUL-II-2526)     Rp 3.000.000,00
  ```
- **Dampak Subledger:** `FundRealization.status = reversed`; `FundAllocation.disbursed_amount` berkurang Rp 3.000.000,00; `FundLedgerEntry(REALIZATION_REVERSED, credit=3.000.000,00)` ditambahkan (*append-only*, entri lama tidak pernah dihapus).

---

### Skenario 10: Pencairan Otomatis dari Mutasi Bank (`ALLOCATION_DISBURSEMENT` via P9.6 Auto-Post)
- **Konteks:** Mutasi bank BRI Giro 304 OUT Rp 2.000.000,00 diklasifikasikan oleh rule ter-approve (`auto_post = true`, `max_auto_post_amount >= 2.000.000,00`) sebagai `ALLOCATION_DISBURSEMENT`, dan `FundBankMatchingService` mengonfirmasi `EXACT_MATCH` ke `FundAllocation #1` (saldo cukup).
- **Eksekusi Atomik (`AutoPostExecutionCoordinator`):**
  1. `JournalPostingService::postSystemAutomated()` memposting `Dr 2110 / Cr 1130` Rp 2.000.000,00 dengan `posted_by = NULL` dan `posted_by_rule_id = rule_id` (*Zero Identity Spoofing*).
  2. Dalam DB transaction yang sama, `FundRealizationService::recordAutomatedRealization()` mengunci baris `FundAllocation #1` (`FOR UPDATE`), memverifikasi ulang `available >= 2.000.000,00`, membuat `FundRealization(status='posted', approved_by=NULL, posted_by_rule_id=rule_id)`, memperbarui `disbursed_amount`, dan menulis `FundLedgerEntry`.
  3. Jika salah satu langkah gagal $\rightarrow$ **ROLLBACK TOTAL**.

---

## 4. FORMULA REKONSILIASI FUND SUBLEDGER-TO-GL

Pada setiap tanggal `as_of_date`, `FundGlReconciliationService` melakukan 3 verifikasi *read-only* berbasis `BCMath`:

1. **Per-Control-Account GL vs Fund Subledger Tie-Out:**
   Untuk setiap akun pengendali `A` (seluruh akun unik yang dipakai `funds.account_id` + akun leaf di bawah `2100`):
   $$\text{GL Balance}(A) = \sum_{\text{posted/reversed } \le \text{as\_of}} (\text{credit} - \text{debit}) \text{ pada } \text{journal\_lines.account\_id} = A$$
   $$\text{Subledger Balance}(A) = \sum_{\text{fund.account\_id}=A, \, \text{entry\_date} \le \text{as\_of}} (\text{credit\_amount} - \text{debit\_amount}) \text{ pada } \text{fund\_ledger\_entries}$$
   $$\text{Variance}(A) = \text{GL Balance}(A) - \text{Subledger Balance}(A) \quad \Longrightarrow \quad \text{WAJIB} = \text{Rp } 0,00$$

2. **Cache-to-Ledger Consistency Check (Current State):**
   Untuk setiap `FundAllocation` aktif:
   - `allocated - disbursed + returned` (kolom cache) **WAJIB SAMA** dengan `SUM(credit_amount - debit_amount)` pada `fund_ledger_entries`.
   - `committed_amount` (kolom cache) **WAJIB SAMA** dengan `SUM(commitment_delta)` pada `fund_ledger_entries` dan `SUM(committed - realized - released)` dari `fund_commitments` aktif.

3. **Unattributed GL Posting Detection:**
   Mendeteksi setiap `journal_line` pada akun pengendali `21xx` yang memiliki `fund_id IS NULL` atau tidak terhubung ke `fund_ledger_entries` (menangkap upaya *bypass* jurnal manual langsung ke akun `2110`/`2120`).

---

## 5. PROYEKSI DIMENSIONAL "RINCIAN KAS RIIL" (PHASE 11 READINESS)

Sesuai `doc/spec_full.txt` Section 9.1 dan `OPEN_DECISIONS.md` (`D12`), `FundPositionService` menyediakan query agregasi *read-only*:
- **Dimensi:** `fund_id` (dan `program_id`) $\times$ `bank_account_id` (Giro 308, Giro 304, Tabungan 538, Kas Tunai)
- **Ukuran (*Measures*):**
  - `allocated_total`, `committed_total`, `gross_disbursed_total`, `returned_total`, `net_realized_total`, `gl_carrying_balance`, `available_balance`
  - `cash_movement_by_bank_account`: net arus masuk (`ALLOCATION_POSTED [cash_receipt] + RETURN_POSTED`) dikurangi arus keluar (`REALIZATION_POSTED`) per `bank_account_id`.
- **Invariansi:** `SUM(gl_carrying_balance)` seluruh fund per akun pengendali `21xx` **wajib 100% rekonsiliasi dengan Neraca (`journal_lines`)**.
