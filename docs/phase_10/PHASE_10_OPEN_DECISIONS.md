# DAFTAR KEPUTUSAN TERBUKA (OPEN DECISIONS LOG)
## PHASE 10 — BANK RECONCILIATION & STATEMENT-TO-LEDGER CONTROL
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / FOR PROJECT OWNER & ACCOUNTING COMMITTEE REVIEW  
**Date:** 2 Desember 2026  
**Document Code:** DEC-PHASE-10-LOG

---

## 1. BUSINESS DECISIONS (`BD-R01` – `BD-R04`)

### BD-R01: Jendela Toleransi Tanggal L2 Strong Match (*Date-Window Days*)
- **Status:** `PROPOSED (SAFE DEFAULT: ±3 HARI KALENDER)`
- **Pertanyaan:** Berapa rentang hari maksimum perbedaan antara tanggal mutasi bank dan tanggal jurnal buku agar kandidat disarankan sebagai **L2 Strong Match**?
- **Rekomendasi Arsitek:** **$\pm 3$ hari kalender** (dapat dikonfigurasi per pemanggilan `auto-match` dengan batas aman `1..7` hari), dan **selalu berstatus `suggested`** (tidak pernah auto-match diam-diam tanpa konfirmasi `RECONCILER`).

### BD-R02: Kewajiban Approval Checker pada L4 Manual Match & Reconciling Items
- **Status:** `PROPOSED (SAFE DEFAULT: WAJIB APPROVAL CHECKER)`
- **Pertanyaan:** Apakah L4 Manual Force Match dan seluruh *Reconciling Items* (*deposit in transit*, *outstanding check*, *timing difference*, *bank/book error*) wajib disetujui oleh `APPROVER` ($\ne$ Maker) sebelum sesi dapat disubmit/difinalisasi?
- **Rekomendasi Arsitek:** **YA (Strict Maker-Checker `DEC-002`)** — `RECONCILER` membuat/mengusulkan, `APPROVER` atau `ACCOUNTING_ADMIN` ($\ne$ Maker) menyetujui exception & memfinalisasi sesi rekonsiliasi.

### BD-R03: Pembukaan Kembali Rekonsiliasi `COMPLETED` (*Reopen Policy*)
- **Status:** `PROPOSED (SAFE DEFAULT: AUTHORIZED REOPEN ONLY WHILE FISCAL PERIOD IS OPEN)`
- **Pertanyaan:** Jika setelah rekonsiliasi `COMPLETED` ditemukan koreksi sebelum tutup buku, siapa yang berhak melakukan `reopen()`?
- **Rekomendasi Arsitek:** Hanya `APPROVER` / `ACCOUNTING_ADMIN` / `SUPER_ADMIN` dengan alasan audit wajib ($\ge 10$ karakter), tercatat permanen di `reconciliation_events` & `audit_logs`, dan **diblokir keras** bila periode fiskal sudah `CLOSED`.

### BD-R04: Akses Read-Only `REPORT_VIEWER` pada Rekonsiliasi Bank
- **Status:** `PROPOSED (RECOMMENDED: TAMBAHKAN reconciliation.view KE REPORT_VIEWER)`
- **Temuan Baseline (`P10.0`):** `REPORT_VIEWER` saat ini memiliki `report.view` & `report.export`, tetapi belum memiliki `reconciliation.view` di `RbacSeeder.php`.
- **Rekomendasi Arsitek:** Tambahkan `reconciliation.view` ke `REPORT_VIEWER` pada `P10.1` agar dapat melihat & mengunduh laporan rekonsiliasi bank (mutlak read-only).

---

## 2. ACCOUNTING POLICY DECISIONS (`AD-R01` – `AD-R04`)

### AD-R01: Kebijakan Period Close Gate untuk Bank Reconciliation (`FiscalPeriodService::closePeriod()`)
- **Status:** `PROPOSED (SAFE DEFAULT: STRICT ON ACTIVE RECONCILIATIONS + OPTIONAL MANDATORY MODE)`
- **Konteks:** `IMPLEMENTATION_PLAN.md` Section 13 menetapkan: *"Close period membutuhkan: difference = 0 ATAU approved reconciling items."* Namun di test suite Phase 1–9 (`714` test), banyak test menutup periode fiskal tanpa membuka sesi rekonsiliasi bank.
- **Opsi:**
  - *Opsi 1 (Smart Strict Gate — Safe Default Backward-Compatible):* `FiscalPeriodService::closePeriod()` **SELALU MEMBLOKIR** apabila pada periode tersebut terdapat:
    1. Sesi `Reconciliation` berstatus selain `completed` / `cancelled` (`draft`, `in_progress`, `pending_approval`, `rejected`), ATAU
    2. Sesi `Reconciliation` dengan `unexplained_difference != 0.00`, ATAU
    3. `ReconciliationItem` exception berstatus `pending_approval` / belum disetujui, ATAU
    4. *(Jika periode memiliki `bank_transactions` terimpor pada rekening bank aktif dan flag ketat aktif)* rekening bank aktif belum memiliki sesi `Reconciliation` berstatus `completed`.
  - *Opsi 2 (Hard Mandatory untuk Semua Bank Account meski 0 Mutasi):* Setiap rekening bank wajib punya dokumen rekonsiliasi `completed` sebelum tutup periode meski 0 transaksi.
- **Rekomendasi Arsitek:** Pilih **Opsi 1** agar 100% rekonsiliasi yang dibuka maupun rekening bermutasi terjaga ketat tanpa memutus kompatibilitas test Phase 1–9!

### AD-R02: Akun COA Default untuk Adjustment Bank Fee & Bank Interest
- **Status:** `PROPOSED (SAFE DEFAULT: RESOLVE VIA AccountMappingResolver)`
- **Pertanyaan:** Akun apa yang dipakai saat `postAdjustmentJournal()` memposting `bank_fee_unrecorded` dan `bank_interest_unrecorded`?
- **Rekomendasi Arsitek:**
  - `bank_interest_unrecorded`: `Dr COA(BankAccount)` / `Cr 4200` (*Pendapatan Jasa Giro & Bunga Bank*) via `AccountMappingResolver::resolve(BANK_INTEREST)`.
  - `bank_fee_unrecorded`: `Dr 5200` / akun beban bank via `AccountMappingResolver::resolve(BANK_FEE_TAX)` / `Cr COA(BankAccount)`.
  - Tetap mengizinkan `counterpart_account_id` eksplisit yang valid (`is_postable = true`, **bukan** `1210`, `21xx`, atau `2200`).

### AD-R03: Perlakuan Transaksi Bank `EXCLUDED` (Baris Non-Finansial / Duplikat Bank)
- **Status:** `PROPOSED (SAFE DEFAULT: APPROVAL WAJIB + ZERO GL IMPACT)`
- **Rekomendasi Arsitek:** Baris yang ditandai `excluded` (misal baris koreksi balik intra-hari bank yang saling meniadakan) wajib menyertakan bukti penjelasan dan disetujui `APPROVER` (`Maker != Checker`), tanpa memposting jurnal GL.

### AD-R04: Sumber Saldo Awal Rekening Koran (`statement_opening_balance`)
- **Status:** `PROPOSED (SAFE DEFAULT: CONTINUITY FROM PREVIOUS COMPLETED RECONCILIATION OR EXPLICIT INPUT)`
- **Rekomendasi Arsitek:** Jika periode sebelumnya untuk `bank_account_id` yang sama sudah memiliki rekonsiliasi `completed`, `statement_opening_balance` default otomatis melanjutkan `bank_balance` periode sebelumnya (dan memunculkan peringatan/validasi bila input manual berbeda). Untuk periode pertama (Maret 2026), menerima input eksplisit sesuai rekening koran (misal `Rp 72.125.396,20` untuk BRI Giro 308).

---

## 3. TECHNICAL DESIGN DECISIONS (`TD-R01` – `TD-R03`)

### TD-R01: Kolom Terpisah `bank_transactions.reconciliation_status` vs Reuse `bank_transactions.status` (`GAP-R02`)
- **Rekomendasi:** Tambahkan kolom dedicated **`reconciliation_status`** (`unreconciled`, `suggested`, `matched`, `reconciled`, `excluded`) pada `bank_transactions` agar terpisah bersih dari siklus klasifikasi Phase 6 (`classified`/`unmatched`), sekaligus tambahkan case `CLASSIFIED = 'classified'` pada `BankTransactionStatus.php`.

### TD-R02: Remediasi `RunningBalanceValidator.php` dari `(float)` ke `BCMath` (`GAP-R04`)
- **Rekomendasi:** Upgrade `RunningBalanceValidator.php` pada Subfase `P10.1` agar 100% menggunakan `BCMath`/`Money` dengan toleransi eksak `0.00` (atau `<= 0.01` via `bccomp` sesuai kontrak test eksisting Phase 5).

### TD-R03: Upgrade RBAC & `TenantContext` pada Existing Bank Controllers (`GAP-R05`)
- **Rekomendasi:** Memperbaiki `BankTransactionController` dan `BankImportController` secara backward-compatible pada `P10.1` agar menggunakan `TenantContext::getTenantId() ?? $request->user()->organization_id` (mendukung `SUPER_ADMIN` tenant switching tanpa memutus test Phase 5).
