# DOKUMEN PANDUAN IMPLEMENTASI (IMPLEMENTATION ROADMAP)
## PHASE 10 — BANK RECONCILIATION & STATEMENT-TO-LEDGER CONTROL
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED ROADMAP FOR PROJECT OWNER APPROVAL  
**Date:** 2 Desember 2026  
**Document Code:** RDM-PHASE-10-EXEC

---

## 1. GRAFIK KETERGANTUNGAN SUBFASE (`P10.0` – `P10.8`)

```mermaid
flowchart TD
    P10_0["P10.0: Baseline Audit & Planning Docs (READ-ONLY)"] --> P10_1["P10.1: Schema Upgrade, Enum/BCMath Remediation & RBAC"]
    P10_1 --> P10_2["P10.2: Session Lifecycle, Statement & GL Ledger Balance Engine"]
    P10_2 --> P10_3["P10.3: L1 Exact Auto-Match & L2 Strong Suggestion Engine"]
    P10_3 --> P10_4["P10.4: L3 Aggregate (N:1 / 1:N) & L4 Manual Match Engine"]
    P10_4 --> P10_5["P10.5: Reconciling Items, Exception Approval & GL Adjustment Engine"]
    P10_5 --> P10_6["P10.6: Maker-Checker Finalization, Immutability, Reopen & REST API"]
    P10_6 --> P10_7["P10.7: Official Bank Reconciliation Report, Drill-Down & Period Close Gate"]
    P10_7 --> P10_8["P10.8: Golden Gate (10 Scenarios), 20-Risk Adversarial, Live PG Concurrency & Sign-Off"]

    style P10_0 fill:#e1f5fe,stroke:#0288d1,stroke-width:2px
    style P10_3 fill:#fff3e0,stroke:#f57c00,stroke-width:2px
    style P10_5 fill:#fff3e0,stroke:#f57c00,stroke-width:2px
    style P10_7 fill:#f3e5f5,stroke:#7b1fa2,stroke-width:2px
    style P10_8 fill:#e8f5e9,stroke:#388e3c,stroke-width:3px
```

---

## 2. RINCIAN SUBFASE IMPLEMENTASI (`P10.0` – `P10.8`)

### Subphase P10.0: Baseline Audit & Planning Package *(COMPLETED — READ-ONLY)*
- **Deliverables:** 10 dokumen perencanaan di `docs/phase_10/` (`P10_0_BASELINE_REPORT.md` s.d. `PHASE_10_PLANNING_COMPLETION_REPORT.md`).
- **Exit Gate:** Baseline `714/714 PASS`, 51 migrasi PG 16.11 terverifikasi, 8 celah (`GAP-R01`–`GAP-R08`) terinventarisasi.

### Subphase P10.1: Schema Hardening, Enum/BCMath Remediation & RBAC Readiness
- **Scope:**
  - Migrasi 1: Upgrade `reconciliations`, buat `reconciliation_match_groups`, upgrade `reconciliation_items`, buat `reconciliation_events` (+ PostgreSQL immutability & completion-lock triggers `P0001`), tambahkan `bank_transactions.reconciliation_status` & `reconciliation_id`, perluas `journal_entry_sources.chk_je_sources_type` (`reconciliation_adjustment`), dan perkeras FK ke `ON DELETE RESTRICT`.
  - Terapkan migrasi pada `maarif_keuangan` **dan** `maarif_keuangan_test`.
  - Remediasi `BankTransactionStatus.php` (`CLASSIFIED`), `RunningBalanceValidator.php` (pure BCMath), `RbacSeeder.php` (`REPORT_VIEWER` dapat `reconciliation.view`), & domain Enums/Exceptions/Models (`Reconciliation`, `ReconciliationMatchGroup`, `ReconciliationItem`, `ReconciliationEvent`) dengan cast `'decimal:2'`.
- **Tests:** `ReconciliationSchemaAndRemediationTest`, `PostgreSqlReconciliationSchemaIntegrationTest`.
- **Exit Gate:** 0 regresi pada 714 test eksisting; seluruh PostgreSQL CHECK, partial unique, & triggers aktif dan terverifikasi.

### Subphase P10.2: Session Lifecycle, Statement & GL Ledger Balance Engine
- **Scope:**
  - `ReconciliationNumberAllocator` (`pg_advisory_xact_lock`, format `REC/LPM/{orgId}/{YYYY}/{MM}/{seq}`).
  - `ReconciliationLedgerResolver` (pure BCMath: menghitung `statement_opening/debits/credits/ending` & `ledger_opening/debits/credits/ending` via `AccountMappingResolver::resolveBankAccount()`, memvalidasi Rule R01/R02).
  - `ReconciliationSessionService::create()`, `refreshBalances()`, `cancel()` dengan proteksi duplikat sesi (`DuplicateBankReconciliationException` HTTP 409), continuity check, dan `Idempotency-Key`.
- **Tests:** `ReconciliationSessionAndBalanceTest` (termasuk verifikasi matematis BRI Giro 308, Giro 304, & Tabungan 538).

### Subphase P10.3: L1 Exact Auto-Match & L2 Strong Suggestion Engine
- **Scope:**
  - `ReconciliationMatchingEngine::runAutoMatch()` (L1 Exact 1:1 via linked BT/JE atau reference+date+amount unik $\rightarrow$ auto `matched`; L2 Strong date-window $\pm 3$ hari + counterparty + amount $\rightarrow$ `suggested` saja, zero-guessing bila kandidat $> 1$).
  - `ReconciliationItemService::confirmSuggestion()` & `unmatch()`.
- **Tests:** `ReconciliationL1L2MatchingTest` (menguji R01/R02 direction check, anti-double-matching, & ambiguous fallback ke review).

### Subphase P10.4: L3 Aggregate (N:1 & 1:N) & L4 Manual Match Engine
- **Scope:**
  - `ReconciliationItemService::createAggregateMatch()` (`ReconciliationMatchGroup` N:1 & 1:N dengan exact BCMath equality `bank_total === ledger_total`, `FOR UPDATE` locking seluruh baris bank & jurnal).
  - `ReconciliationItemService::createManualMatch()` (L4 manual force match wajib `evidence` $\ge 10$ karakter).
  - L3 candidate detector pada `ReconciliationMatchingEngine`.
- **Tests:** `ReconciliationL3L4MatchingTest`, `PostgreSqlReconciliationMatchingIntegrationTest`.

### Subphase P10.5: Reconciling Items, Exception Approval & GL Adjustment Engine
- **Scope:**
  - `ReconciliationExceptionService`: `addException()` (*deposit in transit*, *outstanding check*, *bank fee*, *bank interest*, *timing difference*, *bank/book error*, *excluded*), `approveException()` & `rejectException()` (Maker-Checker `DEC-002` tanpa bypass SuperAdmin).
  - `postAdjustmentJournal()`: menerbitkan jurnal resmi via **`JournalPostingService`** (`source_type = 'reconciliation_adjustment'`), memblokir akun terlarang `1210`/`21xx`/`2200`, otomatis mengonversi item `unrecorded` menjadi `matched_pair`, dan menyegarkan `Ledger Ending`.
- **Tests:** `ReconciliationExceptionAndAdjustmentTest`.

### Subphase P10.6: Maker-Checker Finalization, Immutability, Reopen & Complete REST API
- **Scope:**
  - `ReconciliationSessionService::submit()`, `approveAndFinalize()` (wajib `unexplained_difference = 0.00`, `0` pending exception, `Maker != Checker`, mengunci `bank_transactions.reconciliation_status = 'reconciled'`), `reject()`, `reopen()` (wajib periode `OPEN` & alasan audit).
  - `ReconciliationController` + seluruh rute `/api/v1/reconciliations/...` dengan RBAC fail-closed (`reconciliation.view`, `reconciliation.execute`, `reconciliation.approve_exception`) & `TenantContext`.
- **Tests:** `ReconciliationWorkflowAndApiTest`, `ReconciliationRbacAuthorizationTest`.

### Subphase P10.7: Official Bank Reconciliation Report, Drill-Down & Period Close Gate
- **Scope:**
  - `ReconciliationReportService::generate()` (laporan resmi Statement vs Ledger + two-way adjusted proof + full drill-down `Report -> Journal Line -> BusinessTransaction -> Raw Bank Row`).
  - `ReconciliationPeriodCloseGuard` terintegrasi pada `FiscalPeriodService::closePeriod()` (`BankReconciliationPeriodCloseException` HTTP 422 + audit `PERIOD_CLOSE_BLOCKED_BANK_RECONCILIATION`).
- **Tests:** `ReconciliationReportAndPeriodCloseTest`.

### Subphase P10.8: Golden Gate (10 Scenarios), 20-Risk Adversarial, Live PG 16.11 Concurrency & Final Sign-Off
- **Scope:**
  - `GoldenGateReconciliationTestSuiteTest`: 10 skenario end-to-end (BRI Giro 308/304/538 Golden Baseline, L1–L4, Timing Differences, Unrecorded Bank Fee/Interest GL Adjustment, Reopen & Period Close).
  - `AdversarialReconciliationSecurityTest`: Seluruh 20 ancaman (`RSK-R01` s.d. `RSK-R20`).
  - `PostgreSqlReconciliationConcurrencyTest` (`maarif_keuangan_test`):
    - **5 proses OS PHP paralel** berebut mencocokkan `bank_transaction_id` / `journal_line_id` yang sama (`RSK-R02`/`RSK-R03`).
    - **5 proses OS PHP paralel** berebut memfinalisasi (`approveAndFinalize`) sesi rekonsiliasi yang sama (`RSK-R10`).
    - **Dual-connection PostgreSQL `FOR UPDATE`** antara `FiscalPeriodService::closePeriod()` vs `ReconciliationSessionService::approveAndFinalize()` (`RSK-R12`).
  - Audit statis: Laravel Pint PSR-12 100%, **0 `(float)` cast** di `app/Domain/Reconciliation/`, kebersihan DB, serta laporan `P10_8_GOLDEN_GATE_VERIFICATION_REPORT.md` & `PHASE_10_FINAL_SIGN_OFF_REPORT.md`.
- **Exit Gate:** 100% seluruh suite Phase 1–10 PASS, 0 failures, 0 skipped, 0 unexplained difference.
