# DOKUMEN PANDUAN IMPLEMENTASI (IMPLEMENTATION ROADMAP)
## PHASE 9 — FUND / ALLOCATION SUBLEDGER & RESTRICTED FUND GOVERNANCE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED ROADMAP FOR PROJECT OWNER APPROVAL  
**Date:** 2 Desember 2026  
**Document Code:** RDM-PHASE-9-EXEC  

---

## 1. STRATEGI IMPLEMENTASI BERTAHAP (INCREMENTAL EXECUTION)

Untuk mempertahankan stabilitas **630/630 automated tests** (Phase 1–8) pada lingkungan PostgreSQL 16.11, implementasi Phase 9 dibagi menjadi **9 subfase berurutan (`P9.0` s.d. `P9.8`)**.

Setiap subfase memiliki *scope* eksplisit, dependensi ketat, daftar migrasi, unit/feature tests, dan *Exit Gate* yang wajib terpenuhi sebelum melangkah ke subfase berikutnya. Implementasi kode aplikasi (`P9.1` dst.) **hanya dimulai setelah Project Owner mengesahkan keputusan terbuka (`PHASE_9_OPEN_DECISIONS.md`) dan menerbitkan otorisasi implementasi**.

---

## 2. GRAFIK KETERGANTUNGAN SUBFASE (DEPENDENCY GRAPH)

```mermaid
flowchart TD
    P9_0["P9.0: Baseline Audit & Readiness Verification"] --> P9_1["P9.1: Fund Master Hardening, RBAC & Schema Constraints"]
    P9_1 --> P9_2["P9.2: Append-Only Fund Subledger & Fund Allocation Engine (GL)"]
    P9_2 --> P9_3["P9.3: Fund Commitment Engine (Non-GL Encumbrance)"]
    P9_3 --> P9_4["P9.4: Fund Realization / Disbursement Engine (Direct & Committed + GL)"]
    P9_4 --> P9_5["P9.5: Fund Return Engine (LPJ Sisa Dana) & Safe Reversals"]
    P9_5 --> P9_6["P9.6: Bank OUT Matching & ALLOCATION_DISBURSEMENT Auto-Post Gate"]
    P9_6 --> P9_7["P9.7: Fund Subledger-to-GL Reconciliation, Period Close Gate & Fund Position"]
    P9_7 --> P9_8["P9.8: Golden Gate Suite, 20-Risk Adversarial & Live PG Concurrency Sign-Off"]

    style P9_0 fill:#e1f5fe,stroke:#0288d1,stroke-width:2px
    style P9_2 fill:#fff3e0,stroke:#f57c00,stroke-width:2px
    style P9_4 fill:#fff3e0,stroke:#f57c00,stroke-width:2px
    style P9_7 fill:#f3e5f5,stroke:#7b1fa2,stroke-width:2px
    style P9_8 fill:#e8f5e9,stroke:#388e3c,stroke-width:3px
```

---

## 3. RINCIAN SUBFASE IMPLEMENTASI (`P9.0` – `P9.8`)

### Subphase P9.0: Baseline Audit & Existing Architecture Verification *(COMPLETED — READ-ONLY)*
- **Objective:** Memverifikasi git baseline, PostgreSQL 16.11 (`maarif_keuangan` & `maarif_keuangan_test`), kontrak integrasi Phase 4/7/8, celah keamanan/constraint aktual, dan full regression test suite.
- **Deliverable:** `docs/phase_9/P9_0_BASELINE_REPORT.md` + paket 10 dokumen perencanaan Phase 9.
- **Exit Gate:** 630/630 tests Phase 1–8 PASS (2.588 assertions, 0 failure); seluruh celah baseline terinventarisasi.

---

### Subphase P9.1: Fund Master Hardening, RBAC Remediation & Schema Upgrade
- **Objective:** Menutup celah keamanan RBAC pada `FundController`, mengamankan master `Fund` (`account_id` immutability, larangan binding ke `2200`/`1210`, proteksi `deleteFund`), dan memperbarui permission di `RbacSeeder`.
- **Scope:**
  - Migrasi 1: Upgrade tabel `funds` (`program_id`, `academic_year`, `legacy_code`, `allow_deficit`, `closed_at`, `closed_by`, FK `RESTRICT`, CHECK constraints).
  - Update `Permission.php` & `RbacSeeder.php` (menambahkan `fund.manage`, `fund.approve`, `fund.reverse`, memberi `APPROVER` akses `fund.view` & `fund.approve`, memberi `ACCOUNTING_OPERATOR` akses `fund.return`).
  - Enum & Exceptions dasar (`FundType`, `FundStatus`, `FundAccountImmutableException`, `FundHasActiveBalanceException`, dll.).
  - Hardening `FundService` & `FundController` (RBAC fail-closed di seluruh endpoint, blokir `2200`/`1210`, `account_id` wajib eksplisit & immutable pasca mutasi).
- **Explicit Out of Scope:** Belum memposting jurnal alokasi/realisasi baru.
- **Tests:** `FundMasterHardeningTest`, `FundRbacAuthorizationTest` (`RSK-F07`, `RSK-F10`, `RSK-F11`, `RSK-F12`, `RSK-F13`).
- **Exit Gate:** Zero RBAC bypass di `FundController`; seluruh test eksisting + test P9.1 PASS 100%.

---

### Subphase P9.2: Append-Only Fund Subledger & Fund Allocation Engine (GL-Integrated)
- **Objective:** Membangun buku pembantu dana *append-only* (`fund_ledger_entries`) dan alur `FundAllocation` berbasis *Maker-Checker* yang terhubung penuh ke `JournalPostingService`.
- **Scope:**
  - Migrasi 2: Upgrade `fund_allocations` (kolom workflow, `allocation_number`, `source_type`, `source_account_id`, `bank_account_id`, `idempotency_key`, remediasi CHECK constraints termasuk `committed_amount >= 0`, `returned <= disbursed`, `available >= 0`, `net_disbursed <= allocated`, FK `RESTRICT`) + perluasan `journal_entry_sources.chk_je_sources_type`.
  - Migrasi 3: Buat tabel `fund_ledger_entries` + PostgreSQL immutability trigger (`BEFORE UPDATE OR DELETE`).
  - Services: `FundNumberAllocator`, `FundSubledgerService`, `FundAllocationService` (`createDraft`, `submit`, `approveAndPost`, `reject`, `reverse`).
  - Controller & Routes: `/api/v1/fund-allocations` + `GET /api/v1/funds/{id}/ledger`.
- **Tests:** `FundAllocationLifecycleTest`, `FundSubledgerImmutabilityTest`, `FundAllocationGlPostingTest` (`RSK-F05`, `RSK-F08`, `RSK-F17`).
- **Exit Gate:** Alokasi ter-approve menghasilkan jurnal seimbang di GL (`Cr 21xx`) dan 1 baris `fund_ledger_entries` yang cocok 100%; draf menghasilkan 0 jurnal GL; `UPDATE/DELETE` pada `fund_ledger_entries` ditolak DB & model.

---

### Subphase P9.3: Fund Commitment Engine (Non-GL Encumbrance)
- **Objective:** Membangun manajemen komitmen dana (`fund_commitments`) yang mengunci `available_amount` secara atomik dengan pessimistic row locking tanpa menerbitkan jurnal GL.
- **Scope:**
  - Migrasi 4: Buat tabel `fund_commitments` dengan CHECK constraints (`realized + released <= committed`, Maker-Checker).
  - Service: `FundCommitmentService` (`createDraft`, `approve`, `release`, `cancel`) dengan `lockForUpdate()` pada `fund_allocations`.
  - Controller & Routes: `/api/v1/fund-commitments`.
- **Tests:** `FundCommitmentLifecycleTest` (verifikasi 0 jurnal GL, pengurangan & pengembalian `available_amount`, blokir over-commitment).
- **Exit Gate:** Komitmen mengunci dan melepas `available_amount` secara presisi tanpa memengaruhi saldo GL `21xx`.

---

### Subphase P9.4: Fund Realization / Disbursement Engine (Direct & From-Committed + GL)
- **Objective:** Membangun mesin pencairan dana (`fund_realizations`) dengan dukungan pencairan langsung maupun dari komitmen, *Maker-Checker*, *pessimistic locking*, dan posting jurnal GL (`Dr 21xx / Cr Bank`).
- **Scope:**
  - Migrasi 5: Buat tabel `fund_realizations` (termasuk partial unique index `business_transaction_id` & CHECK `chk_frl_zero_spoofing`, `chk_frl_from_committed_link`).
  - Service: `FundRealizationService` (`createDraft`, `submit`, `approveAndPost`, `reject`, `reverse`) dengan canonical lock ordering (`fiscal_periods` $\rightarrow$ `funds` $\rightarrow$ `fund_allocations` $\rightarrow$ `fund_commitments`).
  - Integrasi `BusinessTransactionPostingCoordinator` agar posting/reversal manual `ALLOCATION_DISBURSEMENT` selalu sinkron dengan `FundRealization`.
  - Controller & Routes: `/api/v1/fund-realizations`.
- **Tests:** `FundRealizationDirectTest`, `FundRealizationFromCommitmentTest`, `FundRealizationReversalTest`, skenario *FK2MI Bantarsari Rp 6.069.000,00* (`RSK-F01`, `RSK-F08`, `RSK-F14`, `RSK-F15`).
- **Exit Gate:** Seluruh pencairan memposting `Dr 21xx / Cr Bank` atomik, memperbarui `disbursed_amount` & `committed_amount`, dan menolak over-disbursement (HTTP 422 `NEGATIVE_FUND_BALANCE`).

---

### Subphase P9.5: Fund Return Engine (LPJ Sisa Dana) & Dependent Reversal Guards
- **Objective:** Membangun mesin pengembalian sisa dana (`fund_returns`) terikat ke `fund_realization_id` untuk mencegah *phantom return* dan mendukung skenario *return-then-redisburse*.
- **Scope:**
  - Migrasi 6: Buat tabel `fund_returns` + CHECK constraints.
  - Service: `FundReturnService` (`createDraft`, `submit`, `approveAndPost`, `reject`, `reverse`) memposting `Dr Bank / Cr 21xx` dan memvalidasi `realization.returned_amount + amount <= realization.amount`.
  - Memasang proteksi dependent reversal (`RSK-F18`): larangan reverse realisasi jika masih ada return posted; larangan reverse alokasi jika ada komitmen/realisasi aktif.
  - Controller & Routes: `/api/v1/fund-returns`.
- **Tests:** `FundReturnLifecycleTest`, `FundReturnAndRedisburseTest`, `FundDependentReversalGuardTest` (`RSK-F03`, `RSK-F04`, `RSK-F18`).
- **Exit Gate:** Pengembalian melebihi pencairan ditolak di aplikasi & PostgreSQL; *return-then-redisburse* lulus penuh dan rekonsiliasi GL = Rp 0,00.

---

### Subphase P9.6: Deterministic Bank OUT Matching & `ALLOCATION_DISBURSEMENT` Auto-Post Gate
- **Objective:** Menutup celah baseline pada `AutoPostEligibilityPolicy` dan mengintegrasikan pencocokan deterministik transaksi bank OUT (`ALLOCATION_DISBURSEMENT`) dengan `FundAllocation`.
- **Scope:**
  - Migrasi 7: Tambah kolom matching (`matched_fund_allocation_id`, `fund_match_status`, `fund_match_metadata`) pada `business_transactions` (+ opsi `program_id` pada `journal_lines` jika `TD-F02` disetujui).
  - Service: `FundBankMatchingService` (deterministic matching `EXACT_MATCH` / `INSUFFICIENT_BALANCE` / `AMBIGUOUS` / `UNMATCHED`).
  - Update `AutoPostEligibilityPolicy::evaluate()` (`evaluateAllocationDisbursementGate`) dan `AutoPostExecutionCoordinator::execute()` (`recordAutomatedRealization` dengan `approved_by = NULL`, `posted_by_rule_id = rule_id`).
- **Tests:** `FundBankMatchingTest`, `FundAutoPostEligibilityTest`, `FundAutoPostZeroSpoofingTest` (`RSK-F06`, `RSK-F15`).
- **Exit Gate:** Auto-post `ALLOCATION_DISBURSEMENT` mustahil memposting tanpa `EXACT_MATCH` & saldo cukup; Zero Identity Spoofing terverifikasi.

---

### Subphase P9.7: Fund Subledger-to-GL Reconciliation, Period Close Gate & Fund Position
- **Objective:** Membangun rekonsiliasi *read-only* Subledger Fund vs GL `21xx`, mengintegrasikannya sebagai pemblokir tutup buku periode fiskal, dan menyediakan API posisi dana dimensional (*Rincian Kas Riil readiness*).
- **Scope:**
  - Service: `FundGlReconciliationService` (per control account `21xx`, historical `as_of_date`, deteksi cache-vs-ledger mismatch & unattributed GL postings).
  - Service: `FundPositionService` (proyeksi `Fund × BankAccount × Program`, total rekonsiliasi 100% ke GL).
  - Integrasi `FiscalPeriodService::closePeriod()`: memblokir tutup buku dengan `FundGlDiscrepancyException` jika ada selisih Fund Subledger vs GL `21xx`.
  - Guard opsional pada direct manual journal posting ke akun pengendali Fund (`AD-F05`).
  - Endpoint: `GET /api/v1/reports/fund-gl-reconciliation`, `GET /api/v1/reports/fund-position`, `POST /api/v1/funds/{id}/close`.
- **Tests:** `FundGlReconciliationTest`, `FundPeriodCloseBlockerTest`, `FundPositionDimensionalTest`, `FundClosureTest` (`RSK-F09`, `RSK-F16`, `RSK-F20`).
- **Exit Gate:** Selisih Rp 0,01 antara GL `2110`/`2120` dan Fund Subledger memblokir `closePeriod()`; posisi dimensional cocok 100% dengan ledger.

---

### Subphase P9.8: Golden Gate Suite, 20-Risk Adversarial Security & Live PostgreSQL 16.11 Concurrency Sign-Off
- **Objective:** Verifikasi menyeluruh sebelum Phase 9 dinyatakan `PASS` dan siap menuju Phase 10 (Bank Reconciliation).
- **Scope:**
  - `GoldenGateFundTestSuiteTest`: 10 skenario end-to-end (Skenario 1–10 dari `PHASE_9_ACCOUNTING_DESIGN.md`, termasuk kasus *FK2MI Bantarsari Rp 6.069.000,00*, *return-then-redisburse*, *auto-post*, dan *period close*).
  - `AdversarialFundSecurityTest`: Menguji seluruh 20 ancaman (`RSK-F01` s.d. `RSK-F20`).
  - **Live PostgreSQL 16.11 Concurrency Suite (`maarif_keuangan_test`):**
    - 5-process OS PHP parallel disbursement race test (`RSK-F02`).
    - 5-process OS PHP parallel commitment realization race test (`RSK-F14`).
    - Dual-connection PostgreSQL `FOR UPDATE` contention test: `closePeriod()` vs `approveRealization()` (`RSK-F09`).
    - PostgreSQL constraint & immutability trigger verification (`fund_ledger_entries`, `chk_fund_alloc_available_non_neg`, `chk_fund_alloc_returned_lte_disbursed`).
  - Audit statis: Laravel Pint PSR-12 100% PASS, **0 `(float)` cast** di `app/Domain/Fund/`, kebersihan `maarif_keuangan` & `maarif_keuangan_test`.
  - Laporan penutupan: `P9_8_GOLDEN_GATE_VERIFICATION_REPORT.md` & `PHASE_9_FINAL_SIGN_OFF_REPORT.md`.
- **Exit Gate:** 100% seluruh suite (Phase 1–9) PASS, 0 failures, 0 skipped, 0 unexplained GL discrepancy.
