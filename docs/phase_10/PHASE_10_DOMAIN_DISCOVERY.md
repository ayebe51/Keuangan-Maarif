# DOKUMEN PENEMUAN DOMAIN (DOMAIN DISCOVERY)
## PHASE 10 — BANK RECONCILIATION & STATEMENT-TO-LEDGER CONTROL
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / FOR PROJECT OWNER REVIEW (NO APPLICATION CODE)  
**Date:** 2 Desember 2026  
**Document Code:** DOM-PHASE-10-DISC  
**Parent Baseline:** `docs/phase_10/P10_0_BASELINE_REPORT.md`, `IMPLEMENTATION_PLAN.md` Section 13 & 16, `TRANSACTION_RULEBOOK.md` (`R01`–`R15`)

---

## 1. KONTEKS BISNIS REKONSILIASI BANK DI LP MA'ARIF NU CILACAP

Sistem Keuangan LP Ma’arif NU PCNU Cilacap dirancang dengan paradigma **Bank-Statement-Centric Accounting**: mutasi rekening koran dari 3 rekening BRI utama (ditambah rekening kas/bank aktif lainnya) adalah sumber bukti fisik arus kas, sementara **General Ledger (`journal_entries` & `journal_lines`)** adalah sumber kebenaran pembukuan resmi.

**Tujuan Bisnis Phase 10 (Bank Reconciliation):**
1. Memastikan setiap baris mutasi fisik pada rekening koran bank (*Bank Statement*) **cocok 1-ke-1 atau teragregasi secara sah** dengan baris jurnal pada buku besar kas/bank (`1120`, `1130`, `1140`, `1111`, dst.).
2. Membuktikan secara matematis bahwa **Saldo Akhir Rekening Koran (`Statement Ending`)** dan **Saldo Akhir Buku Besar (`Ledger Ending`)** memiliki selisih **Rp 0,00**, atau 100% selisih dijelaskan oleh **Reconciling Items** resmi yang telah disetujui Checker (`APPROVER`).
3. Menemukan transaksi bank yang belum dibukukan (*unrecorded bank fees/tax*, *unrecorded bank interest/jasa giro*), kesalahan pencatatan (*book/bank errors*), dan beda waktu (*deposit in transit*, *outstanding checks/transfers*).
4. Menjadi bukti audit yang tak dapat dimanipulasi (*immutable finalized reconciliation*) sebelum penutupan periode fiskal (`FiscalPeriod::closePeriod()`).

---

## 2. GOLDEN DATASET BASELINE (WORKBOOK MARET 2026)

Mengacu pada `docs/architecture/IMPLEMENTATION_PLAN.md` Section 16, ketiga rekening BRI wajib dapat direkonsiliasi hingga **unexplained difference = Rp 0,00**:

| Rekening Bank | COA GL | Saldo Awal (`Opening`) | Debet Bank (`OUT`) | Kredit Bank (`IN`) | Saldo Akhir (`Ending`) |
| :--- | :---: | ---: | ---: | ---: | ---: |
| **BRI Giro 308** (`0106-01-000308-30-8`) | `1120` | `Rp 72.125.396,20` | `Rp 5.539,00` | `Rp 9.077.695,00` | **`Rp 81.197.552,20`** |
| **BRI Giro 304** (`0106-01-000304-30-0`) | `1130` | `Rp 469.776.285,00` | `Rp 124.258.949,00` | `Rp 101.846.004,00` | **`Rp 447.363.340,00`** |
| **BRI Tabungan 538** (`0106-01-000538-53-8`) | `1140` | `Rp 571.955.656,80` | `Rp 61.193,00` | `Rp 109.362.464,00` | **`Rp 681.256.927,80`** |

**Verifikasi Matematis Rule R01/R02 pada Golden Baseline:**
- **BRI Giro 308:** `72.125.396,20 - 5.539,00 + 9.077.695,00 = 81.197.552,20` (Tepat Rp 0,00!)
- **BRI Giro 304:** `469.776.285,00 - 124.258.949,00 + 101.846.004,00 = 447.363.340,00` (Tepat Rp 0,00!)
- **BRI Tabungan 538:** `571.955.656,80 - 61.193,00 + 109.362.464,00 = 681.256.927,80` (Tepat Rp 0,00!)

> **Peringatan Invarian Kritis (`R01` & `R02`):**
> - **Bank CREDIT (`IN`)** = uang masuk di rekening koran $\leftrightarrow$ **Journal DEBIT** pada akun GL Bank (`1120`/`1130`/`1140`).
> - **Bank DEBIT (`OUT`)** = uang keluar di rekening koran $\leftrightarrow$ **Journal CREDIT** pada akun GL Bank (`1120`/`1130`/`1140`).
> - Engine pencocokan rekonsiliasi **WAJIB** mencocokkan arah yang berlawanan secara semantik: `BankTransaction(IN, amount)` $\leftrightarrow$ `JournalLine(debit = amount, credit = 0)` dan `BankTransaction(OUT, amount)` $\leftrightarrow$ `JournalLine(debit = 0, credit = amount)`!

---

## 3. TAKSONOMI 4 LEVEL PENCOCOKAN (L1 – L4 MATCHING ENGINE)

Sesuai `IMPLEMENTATION_PLAN.md` Section 13 dan komentar skema `2026_08_12_101100`:

| Level | Nama | Kriteria Deterministik | Eksekusi | Bukti Wajib (`Evidence`) |
| :---: | :--- | :--- | :--- | :--- |
| **`L1`** | **Exact Match (1:1)** | Relasi langsung `bank_transaction` $\leftrightarrow$ `business_transaction` $\leftrightarrow$ `posted_journal_entry` (atau kecocokan eksak `reference_number` + tanggal sama + arah cocok + nominal BCMath sama persis) dan **kandidat tunggal (unik)**. | **Auto-Match** (langsung `matched`, audit tercatat) | `match_method`, `reference_match`, `business_transaction_id`, `journal_entry_id`, `journal_line_id`, `confidence = 1.00`. |
| **`L2`** | **Strong / Date-Window Match (1:1)** | Tidak ada link langsung L1, tetapi `amount` BCMath tepat sama, arah cocok (`IN↔Dr` / `OUT↔Cr`), tanggal berada dalam jendela toleransi $\pm N$ hari (safe default $N = 3$ hari kalender), dan `counterparty_id` cocok (atau deskripsi mengandung kode/nama counterparty). | **Suggestion** (berstatus `suggested`, wajib konfirmasi human `RECONCILER`) | `date_delta_days`, `counterparty_match`, `confidence` (`0.80`–`0.95`), `candidate_count`. |
| **`L3`** | **Composite / Aggregate Match (N:1 atau 1:N)** | Beberapa mutasi bank ($N \ge 2$) berjumlah persis sama dengan 1 baris jurnal GL (misal setoran kolektif / batch transfer), ATAU 1 mutasi bank berjumlah persis sama dengan beberapa baris jurnal GL (misal split bank fee / multi-leg), dengan `SUM(bank_amounts) === SUM(ledger_amounts)` secara eksak (BCMath `0.00`). | **Suggestion / Assisted Group Match** (wajib konfirmasi `RECONCILER` + `match_group_id`) | `match_group_id`, `bank_transaction_ids[]`, `journal_line_ids[]`, `bank_sum`, `ledger_sum`, `variance = 0.00`. |
| **`L4`** | **Manual Match / Reconciling Exception** | Tidak ada kecocokan deterministik L1–L3: (a) **Manual Force Match** antar baris bank dan jurnal dengan alasan + bukti dokumenter wajib; atau (b) **Reconciling Item / Exception** (*Deposit in Transit*, *Outstanding Check*, *Unrecorded Bank Fee/Interest*, *Bank/Book Error*, *Excluded*). | **Manual + Maker-Checker** (`RECONCILER` mengajukan, `APPROVER` menyetujui exception / adjustment journal) | `reason`, `evidence` (wajib $\ge 10$ karakter), `document_reference`, `created_by`, `approved_by` (`!= created_by`). |

---

## 4. TAKSONOMI ITEM REKONSILIASI (RECONCILING ITEMS & TIMING DIFFERENCES)

Ketika `Statement Ending ≠ Ledger Ending`, selisih hanya sah jika 100% dijelaskan oleh item berikut:

| `item_type` | Posisi di Bank vs Buku | Arah Penyesuaian (`Adjusted Statement` vs `Adjusted Book`) | Butuh Jurnal Penyesuaian GL? |
| :--- | :--- | :--- | :---: |
| **`matched_pair`** | Tercatat di Bank & di Buku | Saldo sudah cocok (dampak selisih = `0.00`) | Tidak |
| **`deposit_in_transit`** | Tercatat di Buku (Debit Bank), belum masuk Rekening Koran | Menambah **Adjusted Bank Balance** (`+amount`) | Tidak (beda waktu, cair di periode berikutnya) |
| **`outstanding_check`** | Tercatat di Buku (Credit Bank), belum terdebet di Rekening Koran | Mengurangi **Adjusted Bank Balance** (`-amount`) | Tidak (beda waktu) |
| **`bank_fee_unrecorded`** | Terdebet di Rekening Koran (`OUT`), belum ada jurnal di Buku | Mengurangi **Adjusted Book Balance** (`-amount`) | **YA** (`Dr 5xxx Beban Admin Bank / Cr 11xx Bank`) via `JournalPostingService` |
| **`bank_interest_unrecorded`** | Terkredit di Rekening Koran (`IN`), belum ada jurnal di Buku | Menambah **Adjusted Book Balance** (`+amount`) | **YA** (`Dr 11xx Bank / Cr 4200 Jasa Giro`) via `JournalPostingService` |
| **`timing_difference`** | Beda tanggal cut-off akhir bulan yang terdokumentasi | Penyesuaian sesuai sisi (`bank_side` / `book_side`) | Tidak (wajib approval `APPROVER`) |
| **`bank_error`** | Kesalahan pencatatan pihak bank (menunggu koreksi bank) | Penyesuaian pada sisi Bank + dokumen komplain bank | Tidak (wajib approval `APPROVER`) |
| **`book_error`** | Kesalahan pencatatan buku (nominal/akun salah) | Wajib diperbaiki melalui **Reversal + Jurnal Koreksi** resmi | **YA** (via `JournalPostingService::reverse()`) |

---

## 5. BATASAN RUANG LINGKUP (OUT OF SCOPE PHASE 10)
1. **`RINCIAN MAKMUR` (`R14/L3`):** Tetap mutlak di luar ruang lingkup.
2. **Rekening Kas Fisik (`1101`/`1110`) & BMT (`1102` — `OPEN_DECISIONS.md` `D11`):** Fokus rekonsiliasi rekening koran adalah rekening bank aktif (`type IN ('giro', 'savings', 'current')`), sementara kas tunai tetap dapat dilihat melalui laporan Buku Kas / Cash Opname terpisah.
3. **Open Banking / Direct Bank API & OCR PDF:** Ditunda ke fase lanjutan sesuai `IMPLEMENTATION_PLAN.md` Section 17.
4. **Silent Balance Correction:** Dilarang mutlak mengubah angka mutasi bank atau saldo buku secara diam-diam agar selisih terlihat `0.00`.
