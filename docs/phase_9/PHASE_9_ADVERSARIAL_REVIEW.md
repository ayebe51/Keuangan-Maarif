# DOKUMEN TINJAUAN ADVERSARIAL & RISIKO ARSITEKTUR
## PHASE 9 — FUND / ALLOCATION SUBLEDGER & RESTRICTED FUND GOVERNANCE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / ADVERSARIAL THREAT MODEL (NO APPLICATION CODE)  
**Date:** 2 Desember 2026  
**Document Code:** ADV-PHASE-9-REVIEW  
**Threat Modeling Methodology:** STRIDE + Accounting Fraud Vector Analysis + Live Baseline Audit (`P9.0`)  

---

## 1. PENDAHULUAN & SURFACE ANCAMAN PHASE 9

Domain **Fund / Allocation** adalah titik paling sensitif terhadap penyalahgunaan dana terikat (*restricted fund misappropriation*), *double disbursement*, dan ketidaksinkronan antara saldo kas riil dengan catatan buku besar (`21xx`).

Berbeda dari analisis hipotetis semata, ancaman di bawah ini menggabungkan **temuan celah NYATA** hasil inspeksi kode aktual dan PostgreSQL 16.11 pada audit baseline `P9.0` (ditandai **`[LIVE BASELINE FINDING]`**) dengan vektor serangan finansial standar enterprise. Seluruh 20 risiko (`RSK-F01` s.d. `RSK-F20`) wajib memiliki mitigasi berlapis dan pengujian otomatis (termasuk uji konkurensi live PostgreSQL 16.11) pada Subfase `P9.8`.

---

## 2. MATRIKS ANALISIS 20 ANCAMAN & VEKTOR RISIKO (`RSK-F01` – `RSK-F20`)

### RSK-F01: Pencairan Melebihi Saldo Tersedia / Saldo Dana Negatif (Over-Disbursement)
- **Severity:** Likelihood: High | Impact: Critical
- **Skenario:** Operator mencairkan Rp 7.000.000,00 dari alokasi yang hanya memiliki `available_amount` Rp 5.000.000,00 (atau saldo sedang dikunci komitmen).
- **Dampak:** Dana terikat defisit diam-diam; secara tidak sah memakan kas dari dana terikat lain (*inter-fund borrowing ilegal*).
- **Mitigasi:**
  1. PostgreSQL CHECK `chk_fund_alloc_available_non_neg`: `(allocated_amount - committed_amount - disbursed_amount + returned_amount) >= 0.00`.
  2. Domain guard `NegativeFundBalanceException` (HTTP 422) menggunakan `Money`/`BCMath`.
- **Test Wajib:** `test_rsk_f01_over_disbursement_and_negative_available_blocked`.

---

### RSK-F02: Race Condition Pencairan / Komitmen Ganda Paralel `[LIVE BASELINE FINDING]`
- **Severity:** Likelihood: High | Impact: Critical
- **Bukti Baseline:** `FundService::commit()` dan `FundService::disburse()` saat ini **tidak menggunakan `lockForUpdate()`**. Dua request paralel masing-masing mencairkan Rp 6.000.000,00 dari saldo Rp 10.000.000,00 akan sama-sama membaca `available = 10.000.000` dan lolos validasi aplikasi.
- **Mitigasi:**
  1. Canonical pessimistic row locking (`SELECT ... FOR UPDATE` pada `fiscal_periods` $\rightarrow$ `funds` $\rightarrow$ `fund_allocations` $\rightarrow$ `fund_commitments`).
  2. PostgreSQL CHECK constraint `chk_fund_alloc_available_non_neg` sebagai pengaman terakhir (*hard DB rejection*).
- **Test Wajib:** Live PostgreSQL 16.11 **5-process parallel OS PHP stress test** (`test_rsk_f02_concurrent_fund_disbursement_5_processes_serialized`).

---

### RSK-F03: Pengembalian Dana Fiktif / Phantom Return (`returned > disbursed`) `[LIVE BASELINE FINDING]`
- **Severity:** Likelihood: High | Impact: Critical
- **Bukti Baseline:** `FundService::returnFunds()` saat ini **tidak memeriksa batas atas** terhadap `disbursed_amount`, dan PostgreSQL tidak memiliki constraint `returned_amount <= disbursed_amount`. Staf dapat memanggil `returnFunds(100.000.000)` pada alokasi yang belum pernah dicairkan untuk menggandakan `available_amount` secara palsu!
- **Mitigasi:**
  1. Setiap `FundReturn` **WAJIB** merujuk `fund_realization_id` spesifik yang berstatus `posted`.
  2. Lock `fund_realizations` `FOR UPDATE` dan cek `realization.returned_amount + amount <= realization.amount`.
  3. PostgreSQL CHECK `chk_frl_returned_bounds` (`returned_amount <= amount`) dan `chk_fund_alloc_returned_lte_disbursed` (`returned_amount <= disbursed_amount`).
- **Test Wajib:** `test_rsk_f03_phantom_return_exceeding_disbursed_blocked`.

---

### RSK-F04: Jebakan Constraint Return-and-Redisburse (`disbursed <= allocated`) `[LIVE BASELINE FINDING]`
- **Severity:** Likelihood: Medium | Impact: High
- **Bukti Baseline:** Migrasi `2026_08_12_101300` memasang `chk_fund_alloc_disbursed_lte_allocated (disbursed_amount <= allocated_amount)`. Jika alokasi Rp 10 jt dicairkan Rp 8 jt, dikembalikan Rp 3 jt (`available = 5 jt`), lalu dicairkan ulang Rp 4 jt (`gross disbursed = 12 jt`, `net realized = 9 jt`, `available = 1 jt`), **PostgreSQL saat ini menolak transaksi sah tersebut!**
- **Mitigasi:**
  1. Mengganti constraint lama dengan `chk_fund_alloc_net_disbursed_lte_allocated ((disbursed_amount - returned_amount) <= allocated_amount)` + `chk_fund_alloc_available_non_neg` + `chk_fund_alloc_returned_lte_disbursed`.
- **Test Wajib:** `test_rsk_f04_return_and_redisburse_within_net_allocation_succeeds_and_reconciles`.

---

### RSK-F05: Shadow Fund Subledger Terputus dari General Ledger `[LIVE BASELINE FINDING]`
- **Severity:** Likelihood: Critical (Active Today!) | Impact: Critical
- **Bukti Baseline:** `FundService::createAllocation()`, `disburse()`, dan `returnFunds()` saat ini mengubah angka `fund_allocations` **tanpa memposting satu pun jurnal ke `JournalPostingService`**.
- **Mitigasi:**
  1. Seluruh mutasi finansial (`FundAllocation` approve, `FundRealization` approve, `FundReturn` approve, dan semua `reverse`) **WAJIB** memposting jurnal melalui `JournalPostingService` dalam transaksi DB atomik yang sama.
  2. Tabel `fund_ledger_entries` mewajibkan `journal_entry_id IS NOT NULL` untuk seluruh event finansial (`chk_fle_gl_events_require_je`).
- **Test Wajib:** `test_rsk_f05_all_financial_fund_mutations_post_balanced_gl_journal_atomically`.

---

### RSK-F06: Auto-Post Bypass pada `ALLOCATION_DISBURSEMENT` `[LIVE BASELINE FINDING]`
- **Severity:** Likelihood: High | Impact: Critical
- **Bukti Baseline:** `AutoPostEligibilityPolicy.php` saat ini tidak memiliki domain boundary guard untuk `ALLOCATION_DISBURSEMENT`, dan `AutoPostExecutionCoordinator.php` tidak meng-update subledger Fund. Auto-post dapat memposting `Dr 2110 / Cr Bank` tanpa mengecek saldo dana dan tanpa membuat `FundRealization`!
- **Mitigasi:**
  1. Menambahkan `evaluateAllocationDisbursementGate()` pada `AutoPostEligibilityPolicy` (analog dengan P8.6 `evaluateReceivablePaymentGate()`).
  2. Eksekusi atomik `FundRealizationService::recordAutomatedRealization()` di dalam `AutoPostExecutionCoordinator::execute()`.
  3. Zero Identity Spoofing: `approved_by = NULL`, `posted_by_rule_id = rule_id` (`chk_frl_zero_spoofing`).
- **Test Wajib:** `test_rsk_f06_auto_post_allocation_disbursement_enforces_fund_balance_and_syncs_subledger`.

---

### RSK-F07: Bypass RBAC pada `FundController` `[LIVE BASELINE FINDING]`
- **Severity:** Likelihood: Critical (Active Today!) | Impact: Critical
- **Bukti Baseline:** `FundController.php` tidak memiliki satu pun pengecekan permission (`fund.view`, `fund.allocate`, `fund.realize`, `fund.return`). User ber-role `REPORT_VIEWER` atau `AUDITOR` saat ini bisa membuat, mencairkan, atau menghapus dana!
- **Mitigasi:**
  1. Enforcing explicit RBAC guard (fail-closed HTTP 403) pada setiap aksi controller & domain service.
  2. Audit role `REPORT_VIEWER` dan `AUDITOR` mutlak read-only.
- **Test Wajib:** `test_rsk_f07_unauthorized_roles_blocked_from_fund_mutations`.

---

### RSK-F08: Pelanggaran Maker-Checker / Self-Approval (DEC-002)
- **Severity:** Likelihood: High | Impact: Critical
- **Skenario:** Operator yang membuat draf alokasi, komitmen, realisasi, atau pengembalian mencoba menyetujui dokumennya sendiri (termasuk akun `SUPER_ADMIN`).
- **Mitigasi:**
  1. Service guard melempar `FundSelfApprovalException` (HTTP 403) tanpa bypass `SuperAdmin`.
  2. PostgreSQL CHECK `chk_fund_alloc_maker_checker`, `chk_fcm_maker_checker`, `chk_frl_maker_checker`, `chk_frt_maker_checker`.
- **Test Wajib:** `test_rsk_f08_self_approval_blocked_including_super_admin`.

---

### RSK-F09: Mutasi Dana Menembus Periode Fiskal `CLOSED` / TOCTOU `[LIVE BASELINE FINDING]`
- **Severity:** Likelihood: High | Impact: High
- **Bukti Baseline:** `FundService::commit()`, `disburse()`, dan `returnFunds()` saat ini tidak memanggil `FiscalPeriodService::ensureDateInOpenPeriod()`.
- **Mitigasi:**
  1. Memanggil `ensureDateInOpenPeriod($date, $orgId, lockForUpdate: true)` pada seluruh operasi mutasi finansial & reversal sebelum posting GL.
  2. Dual-connection PostgreSQL lock test terhadap `closePeriod()` bersamaan dengan `approveRealization()`.
- **Test Wajib:** `test_rsk_f09_closed_period_blocks_fund_mutations_and_toctou_serialized`.

---

### RSK-F10: Cross-Tenant Data & Foreign Key Leakage
- **Severity:** Likelihood: Medium | Impact: Critical
- **Skenario:** Tenant A mencoba membuat alokasi/realisasi menggunakan `fund_id`, `bank_account_id`, `account_id`, `program_id`, `counterparty_id`, atau `business_transaction_id` milik Tenant B.
- **Mitigasi:**
  1. Explicit `organization_id` verification pada seluruh FK di Domain Services (`CrossTenantViolationException` HTTP 403).
  2. Trait `BelongsToTenant` aktif di seluruh model Phase 9.
- **Test Wajib:** `test_rsk_f10_cross_tenant_fund_references_rejected`.

---

### RSK-F11: Perubahan `account_id` Master Fund Setelah Ada Jurnal Terposting `[LIVE BASELINE FINDING]`
- **Severity:** Likelihood: Medium | Impact: Critical
- **Bukti Baseline:** `FundService::updateFund()` mengizinkan perubahan `account_id` kapan saja. Jika Fund yang sudah memiliki saldo Rp 15 jt di akun `2110` diganti `account_id`-nya ke `2120`, rekonsiliasi GL `2110` dan `2120` langsung pecah!
- **Mitigasi:**
  1. `FundService::updateFund()` memblokir perubahan `account_id` (`FundAccountImmutableException` HTTP 422) apabila Fund sudah memiliki `fund_ledger_entries` atau `fund_allocations` aktif/posted.
- **Test Wajib:** `test_rsk_f11_fund_account_id_immutable_after_first_posting`.

---

### RSK-F12: Penghapusan / Penutupan Fund dengan Saldo atau Komitmen Aktif `[LIVE BASELINE FINDING]`
- **Severity:** Likelihood: Medium | Impact: High
- **Bukti Baseline:** `FundService::deleteFund()` mengizinkan soft-delete Fund meskipun masih memiliki alokasi aktif, dan `fund_allocations` memiliki `ON DELETE CASCADE`.
- **Mitigasi:**
  1. Ubah FK `fund_allocations.fund_id` menjadi `ON DELETE RESTRICT`.
  2. Blokir `deleteFund()` jika Fund memiliki alokasi/riwayat ledger apa pun; blokir `closeFund()` jika `committed > 0` atau `available > 0` (`FundHasActiveBalanceException`).
- **Test Wajib:** `test_rsk_f12_fund_with_active_balance_or_history_cannot_be_deleted_or_closed`.

---

### RSK-F13: Pencampuran Akun Fund (`21xx`) dengan Akun `2200` (Unapplied Cash) / `1210` (Piutang)
- **Severity:** Likelihood: Medium | Impact: Critical
- **Skenario:** Admin salah mengaitkan `Fund.account_id` ke `2200` (Unapplied Cash) atau `1210` (Piutang Madrasah), merusak isolasi rekonsiliasi Phase 8.
- **Mitigasi:**
  1. `FundService` & `AccountMappingResolver` menolak `account.code IN ('2200', '1210')` dan mensyaratkan akun pengendali dana yang sah (`is_postable = true`, leaf account, berada di bawah klasifikasi Dana/Alokasi).
  2. Menghapus fallback diam-diam ke `2110` apabila `Fund.account_id` bernilai `NULL` pada mutasi Phase 9.
- **Test Wajib:** `test_rsk_f13_fund_cannot_bind_to_unapplied_cash_2200_or_receivable_1210`.

---

### RSK-F14: Pencairan Ganda atas Komitmen yang Sama (`Commitment Double-Spend`)
- **Severity:** Likelihood: Medium | Impact: High
- **Skenario:** Dua realisasi `from_committed = true` sama-sama mengklaim `fund_commitment_id = #1` senilai penuh Rp 6.069.000,00 secara paralel.
- **Mitigasi:**
  1. Lock baris `fund_commitments` (`FOR UPDATE`) dan cek `realized_amount + released_amount + amount <= committed_amount`.
  2. PostgreSQL CHECK `chk_fcm_amounts_valid`.
- **Test Wajib:** `test_rsk_f14_commitment_double_realization_blocked`.

---

### RSK-F15: Pencairan Ganda atas Mutasi Bank OUT yang Sama (`Duplicate Bank Realization`)
- **Severity:** Likelihood: High | Impact: Critical
- **Skenario:** Satu transaksi bank OUT `BT-001` (Rp 6.069.000,00) dipakai untuk memposting dua `FundRealization` terpisah (manual + auto-post, atau dua draf manual).
- **Mitigasi:**
  1. PostgreSQL partial unique index: `UNIQUE (organization_id, business_transaction_id) WHERE business_transaction_id IS NOT NULL AND status = 'posted'`.
  2. Lock `business_transactions` `FOR UPDATE` sebelum posting.
- **Test Wajib:** `test_rsk_f15_single_bank_transaction_cannot_fund_duplicate_realizations`.

---

### RSK-F16: Direct Manual Journal Bypass ke Akun Pengendali Dana (`2110`/`2120`) Merusak Period Close
- **Severity:** Likelihood: High | Impact: Critical
- **Skenario:** Pengguna membuat jurnal manual di `POST /api/v1/journal-entries` langsung mendebit/mengkredit `2110` tanpa melalui modul Fund, sehingga GL `2110` $\ne$ Fund Subledger.
- **Mitigasi:**
  1. Guard pada jalur jurnal manual menolak akun pengendali Fund tanpa subledger authorization (atau terdeteksi sebagai unattributed GL posting).
  2. `FiscalPeriodService::closePeriod()` menjalankan `FundGlReconciliationService::reconcile()` dan **MEMBLOKIR tutup periode** dengan `FundGlDiscrepancyException` apabila varians $\ne$ Rp 0,00.
- **Test Wajib:** `test_rsk_f16_period_close_blocked_when_fund_subledger_gl_discrepancy_exists`.

---

### RSK-F17: Mutasi atau Penghapusan Ilegal pada Append-Only `fund_ledger_entries`
- **Severity:** Likelihood: Low | Impact: Critical
- **Skenario:** Upaya mengubah (`UPDATE`) atau menghapus (`DELETE`) baris historis `fund_ledger_entries` untuk menyembunyikan jejak pencairan dana.
- **Mitigasi:**
  1. Eloquent model boot hooks (`updating`/`deleting`) melempar `ImmutableSubledgerException`.
  2. PostgreSQL trigger `BEFORE UPDATE OR DELETE ON fund_ledger_entries` menolak mutasi bahkan dari raw SQL.
- **Test Wajib:** `test_rsk_f17_fund_ledger_entries_strictly_append_only_and_immutable`.

---

### RSK-F18: Reversal Realisasi yang Sudah Memiliki Pengembalian Aktif (Orphan Return Corruption)
- **Severity:** Likelihood: Medium | Impact: High
- **Skenario:** Realisasi Rp 6.069.000,00 sudah memiliki `FundReturn` Rp 569.000,00; lalu seseorang me-reverse realisasi tersebut tanpa me-reverse `FundReturn` terlebih dahulu, sehingga saldo `returned_amount > disbursed_amount`!
- **Mitigasi:**
  1. `FundRealizationService::reverse()` memblokir reversal apabila masih ada `FundReturn` berstatus `posted` terkait realisasi tersebut (`InvalidFundWorkflowStateException`).
  2. `FundAllocationService::reverse()` memblokir reversal apabila `committed_amount > 0` atau ada `FundRealization` berstatus `posted`.
- **Test Wajib:** `test_rsk_f18_reversal_blocked_when_dependent_returns_or_realizations_exist`.

---

### RSK-F19: Duplikasi Transaksi via Retry Jaringan & Precision Drift (`float` cast)
- **Severity:** Likelihood: Medium | Impact: High
- **Skenario:** Jaringan lambat menyebabkan client mengirim `POST /api/v1/fund-realizations` dua kali, atau kalkulasi memakai `(float)` menyebabkan selisih Rp 0,01 pada total `Rincian Kas Riil`.
- **Mitigasi:**
  1. Unique `idempotency_key` per organisasi di PostgreSQL mengembalikan payload asli tanpa membuat transaksi ganda.
  2. Audit statis: **0 `(float)` / `(double)` cast** di seluruh `app/Domain/Fund/`.
- **Test Wajib:** `test_rsk_f19_idempotency_key_and_zero_float_monetary_precision`.

---

### RSK-F20: Kontaminasi Ruang Lingkup `RINCIAN MAKMUR` & Kebocoran Data Non-Ledger
- **Severity:** Likelihood: Low | Impact: High
- **Skenario:** Dimasukkannya entitas/kode/kategori terkait *RINCIAN MAKMUR* ke master Fund/seeder/report atau pembacaan saldo dari field statis tanpa tie-out ke GL.
- **Mitigasi:**
  1. Hard rule R14/L3: *RINCIAN MAKMUR* tetap terlarang di seluruh skema, seeder, dan endpoint.
  2. `FundPositionService` memverifikasi bahwa total posisi dana = total `fund_ledger_entries` = saldo GL `21xx`.
- **Test Wajib:** `test_rsk_f20_fund_position_reconciles_100_percent_with_gl_and_excludes_out_of_scope_entities`.
