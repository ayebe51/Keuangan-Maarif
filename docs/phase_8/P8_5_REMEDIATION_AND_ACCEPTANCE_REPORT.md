# PHASE 8 — SUBPHASE P8.5
## FORMAL SCOPE RATIFICATION, SELECTIVE REMEDIATION & ACCEPTANCE REPORT

**Project:** Sistem Keuangan LP Ma’arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Branch & HEAD:** `main` @ `4de9fa6b4f279679eadb319614b04155deb1a0ac` (`docs(phase_8): document P8.4 payment receipt and allocation implementation report`)  
**Project Owner Decision Implemented:** **Opsi A — Selective Trim, A1 — Conditional Ratification** (`CR-P8-001`, 26 November 2026)  
**Mode:** Controlled Remediation (zero commits, zero pushes, zero rollbacks, zero destructive DB cleanup)  
**Environment:** Windows PowerShell / PHP 8.3.29 / Laravel 13.25.0 / PostgreSQL 16.11 (`maarif_keuangan`)

---

## 1. INITIAL BASELINE & RECONCILIATION

Verified prior to modifying any file (strictly read-only):

| Check | Audit Baseline | Pre-Remediation Actual | Match? |
| :--- | :--- | :--- | :---: |
| Branch | `main` | `main` | Exact |
| HEAD Commit | `4de9fa6` | `4de9fa6b4f279679eadb319614b04155deb1a0ac` | Exact |
| Modified Tracked Files | 10 | 10 | Exact |
| Untracked Files | 30 | 30 | Exact |
| Applied P8.5 Migrations (`maarif_keuangan`) | Batch 12 (`#57`, `#58`) | Batch 12 (`#57`, `#58`) | Exact |
| Pre-Existing `P85-%` Test Organizations | 65 | 65 (with 0 non-test org rows in P8.5 tables) | Exact |
| Historical `P8_4_IMPLEMENTATION_REPORT.md` | Untouched | Untouched (preserved throughout remediation) | Exact |

---

## 2. FILES CHANGED & RATIONALE

### 2.1 Governance & Documentation Updated (2 tracked files)
- `docs/phase_8/PHASE_8_IMPLEMENTATION_ROADMAP.md`: Added dated formal Change Record **`CR-P8-001` (26 November 2026)** recording the P8.4→P8.5 scope transfer of partial payment, N:1, and 1:N, conditional ratification of credit balance subledger tables, and strict retention of AR Aging and Subledger-to-GL Reconciliation in P8.7. Historical `P8_4_IMPLEMENTATION_REPORT.md` was **not** altered.
- `docs/phase_8/PHASE_8_DATA_MODEL.md`: Added ERD relationships and Sections `3.8` (`counterparty_credit_balances`), `3.9` (`credit_balance_ledger_entries`), and `3.10` (Source-of-Truth matrix, GL Account `2200` linkage, canonical lock ordering, idempotency, and Maker-Checker invariants).

### 2.2 P8.5 Domain & API Remediation Files
- **New:** `backend/app/Domain/Receivable/Services/UnappliedCashGlVerifier.php` — Dedicated verifier proving whether a `PaymentReceipt`'s backing `BusinessTransaction` has an actual tenant-scoped `JournalEntry` (`status = 'posted'`) whose `journal_lines` credit Account `2200`. Rejects transactions posted to non-`2200` accounts and unverified `status = 'posted'` flags.
- **Updated:** `backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php` — Replaced false-positive `isPosted()` check with `UnappliedCashGlVerifier::assertValidGlSourceForAllocation()`, passed verified `journal_entry_id` to credit balance provenance, and removed implicit `isSuperAdmin()` Maker-Checker bypass (DEC-002).
- **Updated:** `backend/app/Domain/Receivable/Services/CreditBalanceService.php` — Integrated `UnappliedCashGlVerifier`; removed self-approval (`approved_by = null, approved_at = null` on creation); added explicit Maker-Checker `approve()` method (no `isSuperAdmin()` bypass); enforced runtime `assertLedgerSynchronized()` making `credit_balance_ledger_entries` the single source of truth; added symmetric `reverseUnappliedCredit()`; tightened `reconstructAvailableBalance()` and added `reconstructCounterpartyCreditBalanceAsOf()` for historical Account `2200` as-of correctness.
- **Updated:** `backend/app/Domain/Receivable/Services/UnappliedPaymentResolutionService.php` — Replaced `isPosted()` summary check with `UnappliedCashGlVerifier::verifyReceiptGl2200State()`.
- **Updated:** `backend/app/Domain/Receivable/Models/CounterpartyCreditBalance.php` — Removed `refundable_amount` from `$fillable` (refund execution out of scope).
- **Updated:** `backend/app/Domain/Receivable/DTOs/AllocatePaymentDTO.php` & `backend/app/Domain/Receivable/Services/ReceivableSubledgerService.php` — Removed unsafe `(float)` casts in favor of `Money::of(...)->getAmount()` and added tenant/chronological scoping on `reconstructOutstandingBalance()`.
- **Updated:** `backend/app/Http/Controllers/Api/CreditBalanceController.php`, `backend/app/Http/Controllers/Api/PaymentAllocationController.php`, `backend/routes/api.php` — Added `POST /api/v1/credit-balances/{id}/approve`, mapped `InvalidCreditBalanceUsageException` cleanly to HTTP `422`, and removed all 4 deferred P8.7 routes.

### 2.3 P8.7 Deferment & Test Corrections
- **Moved to Non-Autoloaded Quarantine (`backend/_deferred_p8_7/`):** 5 P8.7-only files (`AgingBucket.php`, `ReceivableAgingService.php`, `SubledgerGlReconciliationService.php`, `ReceivableAgingController.php`, `ReceivableAgingAndReconciliationTest.php`) + `backend/_deferred_p8_7/README.md`.
- **Updated Tests:** `PaymentAllocationEngineTest.php`, `PartialPaymentAndOverpaymentTest.php`, `CreditBalanceServiceTest.php`, `P85PartialOverpaymentCreditAgingApiTest.php`, and `PostgreSqlP85ConcurrencyAndIntegrationTest.php` (added real Phase 7 `Dr 1120 / Cr 2200` journal fixtures, negative tests for non-`2200`/unverified `posted` flags, Maker-Checker approval tests including SuperAdmin, historical as-of Account `2200` tests, deferred P8.7 `404` route assertions, and per-test ephemeral org cleanup in `PostgreSqlP85ConcurrencyAndIntegrationTest::tearDown()`).

---

## 3. ROADMAP CHANGE RECORD & DATA MODEL CHANGES

- **Roadmap (`CR-P8-001`, 26 Nov 2026):** Explicitly documents that Partial Payment, N:1, and 1:N were originally P8.4 deliverables, that actual P8.4 delivered exact 1:1 settlement only, and that Project Owner formally transferred them to P8.5 (not retroactively claiming P8.4 implemented them). AR Aging and Subledger-to-GL Reconciliation remain formally assigned to **P8.7**.
- **Data Model (`PHASE_8_DATA_MODEL.md` Sections 3.8–3.10):** Documents every column, FK, PostgreSQL CHECK constraint, partial unique index, canonical lock order (`L1→L6`), and source-of-truth boundary for `counterparty_credit_balances` and `credit_balance_ledger_entries`.

---

## 4. CREDIT BALANCE ARCHITECTURE & SOURCE-OF-TRUTH INVARIANTS

One unambiguous semantic model is now documented and enforced in code without adding any new table or second accounting core:

| Structure | Unambiguous Semantic Role | Authority |
| :--- | :--- | :--- |
| `payment_receipts.unallocated_amount` | Incoming receipt cash **neither** allocated to an invoice **nor** converted into an attributable counterparty credit balance. Conservation: `amount = allocated_amount + overpayment_amount (transferred to credit balances) + unallocated_amount`. | Receipt unallocated cash pool |
| `receivable_allocations.overpayment_amount` | Immutable historical snapshot of excess generated by one allocation event. Never used as a spendable balance. | Historical event snapshot |
| `credit_balance_ledger_entries` | **SINGLE SOURCE OF TRUTH (Append-Only, Immutable)** for all attributable counterparty credit balance movements backing GL Account `2200`. | Authoritative Credit Subledger |
| `counterparty_credit_balances` | Header & cached projection (`original_amount = available_amount + applied_amount + reversed_amount`), verified against `credit_balance_ledger_entries` via `assertLedgerSynchronized()` before every mutation. | Verified lock/read projection |
| `receivable_ledger_entries` | **SINGLE SOURCE OF TRUTH (Append-Only, Immutable)** strictly for Receivable Asset Account `1210`. | Authoritative Receivable Subledger |

- All GL postings continue exclusively via Phase 7 `JournalPostingService`.
- Every credit balance movement preserves full traceability (`organization_id`, `counterparty_id`, `payment_receipt_id`, `bank_transaction_id`, `receivable_id`, `receivable_allocation_id`, `journal_entry_id`, `created_by`, `entry_date`).
- `UNAPPLIED_CREDIT` now has a symmetric reversal path (`CreditBalanceService::reverseUnappliedCredit()`) reversing its Condition A GL journal and restoring `payment_receipts`.

---

## 5. CRITICAL DEFECT REMEDIATION DETAILS

1. **Defect 5.1 — False Positive `isPosted()` Eliminated:**
   - `UnappliedCashGlVerifier::verifyReceiptGl2200State()` resolves candidate `JournalEntry` IDs via `posted_journal_entry_id`, `journal_entry_sources` (`source_type = 'business_transaction'`), and `journal_entries.business_transaction_id` within the **same `organization_id`**, requires `journal_entries.status === 'posted'`, and verifies a positive `credit > 0.00` line on Account `2200`.
   - A `BusinessTransaction` already posted to a non-`2200` account (e.g., Revenue `4100`) throws `InvalidCreditBalanceUsageException` — guaranteeing **zero wrong `2200` debit AND zero duplicate Bank debit**.
   - A `BusinessTransaction` with `status = 'posted'` lacking a verified posted `JournalEntry` in GL is likewise rejected.
   - Deferred `SubledgerGlReconciliationService.php` defect is documented in `backend/_deferred_p8_7/README.md` without expanding P8.7 scope.
2. **Defect 5.2 — Unsafe `(float)` Casts Removed:**
   - Replaced `(float)` casts in `AllocatePaymentDTO::fromArray()` and `ReceivableSubledgerService::recordPaymentAllocation()` / `recordAllocationReversal()` with `Money::of(...)->getAmount()` (BCMath scale 2, exact decimal strings verified up to `99999999999999.95`).
3. **Defect 5.3 — Historical As-Of Correctness (Account `2200` & Subledger):**
   - `CreditBalanceService::reconstructAvailableBalance($credit, $asOfDate)` and `reconstructCounterpartyCreditBalanceAsOf($orgId, $counterpartyId, $asOfDate)` reconstruct point-in-time balances strictly from `credit_balance_ledger_entries` with `entry_date <= $asOfDate`, respecting chronological ordering, posted/non-draft journal status, partial applications, and reversals (`CREDIT_APPLICATION_REVERSED`, `CREDIT_REVERSED`).
   - `ReceivableSubledgerService::reconstructOutstandingBalance($invoice, $asOfDate)` enforces tenant scoping and chronological ordering.
4. **Defect 5.4 — Maker-Checker Enforced (DEC-002):**
   - `recordFromOverpayment()` and `recordFromUnappliedReceipt()` no longer self-approve (`approved_by = null`, `approved_at = null`).
   - Added explicit `CreditBalanceService::approve()` + `POST /api/v1/credit-balances/{id}/approve` blocking `created_by === approver->id`.
   - Removed implicit `isSuperAdmin()` Maker-Checker bypass from `PaymentAllocationEngine::allocate()`, `CreditBalanceService::recordFromUnappliedReceipt()`, `CreditBalanceService::approve()`, and `CreditBalanceService::applyToInvoice()`.

---

## 6. P8.7 DEFERMENT & DEPENDENCY ANALYSIS

| P8.7 Object | P8.5 Dependency? | Treatment Applied |
| :--- | :---: | :--- |
| `ReceivableAgingService.php` | None | Moved to `backend/_deferred_p8_7/app/Domain/Receivable/Services/` |
| `ReceivableAgingController.php` | None | Moved to `backend/_deferred_p8_7/app/Http/Controllers/Api/` |
| `AgingBucket.php` | None | Moved to `backend/_deferred_p8_7/app/Domain/Receivable/Enums/` |
| `SubledgerGlReconciliationService.php` | None | Moved to `backend/_deferred_p8_7/app/Domain/Receivable/Services/` |
| `ReceivableAgingAndReconciliationTest.php` | None | Moved to `backend/_deferred_p8_7/tests/Unit/` |
| 4 Routes (`/reports/receivable-aging`, `/reports/receivable-aging/detail`, `/counterparties/{id}/receivable-balance`, `/reports/subledger-reconciliation`) | None | Removed from `backend/routes/api.php` (verified `404` via API tests and absent in `php artisan route:list`) |
| 2 DB Indexes (`idx_ra_aging_lookup`, `idx_rcv_aging_issue`) in applied migration `#58` | None (read-only B-tree) | **Left dormant in live PostgreSQL** (no rollback executed per Section 7); zero functional exposure; to be reviewed/activated in P8.7 |

---

## 7. MIGRATION & DATABASE SAFETY FINDINGS (NO ROLLBACK / NO CLEANUP EXECUTED)

### 7.1 Rollback-Safety Analysis (`2026_10_01_510000_upgrade_payment_receipts_and_allocations_for_p85.php`)
- **Current Applied State (`maarif_keuangan`, PostgreSQL 16.11):** Batch 12 (`#57 create_credit_balances_tables`, `#58 upgrade_payment_receipts_and_allocations_for_p85`).
- **Why `down()` Currently Fails:** Lines 57–58 of migration `510000` drop and re-add `chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt'))`. Because `maarif_keuangan` currently holds **9 rows** with `source_type = 'credit_application'` (belonging to pre-existing `P85-%` test orgs), PostgreSQL rejects `ADD CONSTRAINT` with SQLSTATE `23514` (*check_violation*). Similarly, line 67 (`chk_pr_status`) fails on any DB containing `payment_receipts.status = 'partially_allocated'`.
- **Data Destruction Impact:** Executing `down()` on any database with live P8.5 data would **permanently destroy** `counterparty_credit_balances`, `credit_balance_ledger_entries`, and columns `overpayment_amount`, `credit_balance_id`, `idempotency_key`, `allocated_amount`, and `gl_journal_entry_id`.
- **Safe Constraint & Rollback Policy:** Once any P8.5 financial data exists in a staging/production database, migrations `#57` and `#58` **MUST be treated as forward-only** (compensating/additive migrations only; never `migrate:rollback`). Narrowing `CHECK` constraints in `down()` is unsafe unless preceded by verified absence of rows using the expanded enum/source values.

### 7.2 Deterministic Test Data Contamination Cleanup Plan (NOT EXECUTED — Awaiting Separate PO Approval)
Read-only inventory of `maarif_keuangan` confirmed **65 pre-existing `P85-%` test organizations** (and **0** rows in any other non-primary org; primary organization **`id = 1`, `LP-MAARIF-CLP`** has **0** rows in P8.5 credit balance tables and MUST remain untouched):

- **Exact Scope:** `SELECT id FROM organizations WHERE code LIKE 'P85-%' AND id <> 1` (65 organizations; 192 users; 256 accounts; 64 bank_accounts; 64 counterparties; 64 billing_types; 128 fiscal_periods; 74 receivables; 74 invoice_items; 136 receivable_ledger_entries; 68 payment_receipts; 57 receivable_allocations; 24 counterparty_credit_balances; 33 credit_balance_ledger_entries; 4 business_transactions; 141 journal_entries; 302 journal_lines; 131 journal_entry_sources; 864 audit_logs).
- **Bidirectional FK Note:** `counterparty_credit_balances.source_allocation_id -> receivable_allocations (RESTRICT)` and `receivable_allocations.credit_balance_id -> counterparty_credit_balances (RESTRICT)` form a FK cycle that MUST be broken by nulling `source_allocation_id` first.
- **Deterministic Cleanup Procedure (To Run Only After Explicit PO Approval & Pre-Backup):**
  ```sql
  BEGIN;
  -- Safety guard: verify exact target set excludes LP-MAARIF-CLP (id = 1)
  CREATE TEMP TABLE tmp_p85_orgs AS
  SELECT id FROM organizations WHERE code LIKE 'P85-%' AND code <> 'LP-MAARIF-CLP' AND id <> 1;

  -- Step 1: Break bidirectional RESTRICT FK & remove child ledgers/allocations
  DELETE FROM credit_balance_ledger_entries WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  UPDATE counterparty_credit_balances SET source_allocation_id = NULL WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM receivable_allocations WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM counterparty_credit_balances WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM receivable_ledger_entries WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM payment_receipts WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM journal_entry_sources WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM business_transactions WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM invoice_items WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM receivables WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM journal_lines WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM journal_entries WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM billing_types WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM bank_accounts WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM counterparties WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM fiscal_periods WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM accounts WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM audit_logs WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM users WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);
  DELETE FROM organizations WHERE id IN (SELECT id FROM tmp_p85_orgs);
  COMMIT;
  ```
- **Prevention Applied:** `PostgreSqlP85ConcurrencyAndIntegrationTest::tearDown()` now cleans up ONLY its own newly created ephemeral `$orgId` per test method (verified: `P85-%` count remained strictly `65` before and after running the full regression suite).
- **Minor Note on Legacy P8.4 Test:** Existing P8.4 `PostgreSqlPaymentAllocationIntegrationTest` (not modified under P8.5) inserts 1 constraint-test receivable into Org 1 (`LP-MAARIF-CLP`) when run against `maarif_keuangan`; migrating all PostgreSQL integration tests to a dedicated test database (`maarif_keuangan_test`) is recommended as a separate infrastructure task.

---

## 8. TEST COMMANDS & ACTUAL VERIFIED OUTPUT

### 8.1 Targeted P8.4 + P8.5 + Live PostgreSQL 16.11 Suite
```powershell
php artisan test tests/Unit/PaymentAllocationEngineTest.php tests/Unit/PartialPaymentAndOverpaymentTest.php tests/Unit/CreditBalanceServiceTest.php tests/Feature/PaymentReceiptApiTest.php tests/Feature/PaymentAllocationApiTest.php tests/Feature/P85PartialOverpaymentCreditAgingApiTest.php tests/Feature/PostgreSqlPaymentAllocationIntegrationTest.php tests/Feature/PostgreSqlP85ConcurrencyAndIntegrationTest.php
```
**Actual Output:**
```json
{"tool":"phpunit","result":"passed","tests":75,"passed":75,"assertions":372,"duration_ms":23197}
```

### 8.2 Laravel Pint Style Verification
```powershell
.\vendor\bin\pint --test app/Domain/Receivable app/Http/Controllers/Api/CreditBalanceController.php app/Http/Controllers/Api/PaymentAllocationController.php routes/api.php tests/Unit/PaymentAllocationEngineTest.php tests/Unit/PartialPaymentAndOverpaymentTest.php tests/Unit/CreditBalanceServiceTest.php tests/Feature/P85PartialOverpaymentCreditAgingApiTest.php tests/Feature/PostgreSqlP85ConcurrencyAndIntegrationTest.php
```
**Actual Output:**
```json
{"tool":"pint","result":"passed"}
```

### 8.3 Full Regression Suite (Phase 7 + P8.0–P8.5)
```powershell
php artisan test
```
**Actual Output:**
```json
{"tool":"phpunit","result":"passed","tests":560,"passed":560,"assertions":2080,"duration_ms":121633}
```
*(0 failed, 0 errors, 0 skipped, 0 risky. Includes 13 live PostgreSQL 16.11 concurrency, row-locking `55P03`, constraint, rollback, historical as-of, and non-`2200` rejection tests in `PostgreSqlP85ConcurrencyAndIntegrationTest`.)*

---

## 9. FINAL GIT STATUS & HEAD

- **Branch:** `main`
- **HEAD:** `4de9fa6b4f279679eadb319614b04155deb1a0ac` (zero commits/pushes performed)
- **Tracked Modified Files (13):** `1,083 insertions(+), 190 deletions(-)`
  - `backend/app/Domain/Receivable/DTOs/AllocatePaymentDTO.php`
  - `backend/app/Domain/Receivable/Enums/PaymentReceiptStatus.php`
  - `backend/app/Domain/Receivable/Models/PaymentReceipt.php`
  - `backend/app/Domain/Receivable/Models/ReceivableAllocation.php`
  - `backend/app/Domain/Receivable/Models/ReceivableLedgerEntry.php`
  - `backend/app/Domain/Receivable/Services/InvoiceService.php`
  - `backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php`
  - `backend/app/Domain/Receivable/Services/ReceivableSubledgerService.php`
  - `backend/app/Http/Controllers/Api/PaymentAllocationController.php`
  - `backend/routes/api.php`
  - `backend/tests/Unit/PaymentAllocationEngineTest.php`
  - `docs/phase_8/PHASE_8_DATA_MODEL.md`
  - `docs/phase_8/PHASE_8_IMPLEMENTATION_ROADMAP.md`
- **Untracked P8.5 & Quarantine Paths:** `backend/_deferred_p8_7/`, `UnappliedCashGlVerifier.php`, Credit Balance models/DTOs/enums/exceptions/services/controller, 2 P8.5 migrations, 4 P8.5 test suites, `P8_5_IMPLEMENTATION_REPORT.md`, and this report `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md`.

---

## 10. ACCEPTANCE GATE EVALUATION (SECTION 10)

| # | Acceptance Criterion | Status | Evidence |
| :-: | :--- | :---: | :--- |
| **1** | Roadmap change record completed | **PASS** | `CR-P8-001` added to `docs/phase_8/PHASE_8_IMPLEMENTATION_ROADMAP.md`; `P8_4_IMPLEMENTATION_REPORT.md` preserved untouched |
| **2** | Data model updated | **PASS** | Sections `3.8–3.10` + ERD added to `docs/phase_8/PHASE_8_DATA_MODEL.md` |
| **3** | Credit Balance source-of-truth documented & enforced | **PASS** | `credit_balance_ledger_entries` enforced at runtime via `assertLedgerSynchronized()`; `refundable_amount` removed from `$fillable`; symmetric `reverseUnappliedCredit()` added |
| **4** | Critical defects corrected | **PASS** | `UnappliedCashGlVerifier` eliminates `isPosted()` false positive; `(float)` casts removed; historical as-of `2200` reconstruction implemented & tested; strict DEC-002 Maker-Checker (no self-approval, no SuperAdmin bypass) |
| **5** | P8.7-only functionality deferred without breaking P8.5 | **PASS** | 5 P8.7 files isolated in `backend/_deferred_p8_7/`; all 4 P8.7 routes removed & verified `404`; 0 P8.5 regressions |
| **6** | PostgreSQL concurrency and accounting tests pass | **PASS** | `PostgreSqlP85ConcurrencyAndIntegrationTest` (13 live PG 16.11 tests including dual-PDO `FOR UPDATE` / `55P03` locking) passed; targeted 75/75 & full 560/560 passed |
| **7** | No duplicate Bank debit or incorrect account 2200 posting | **PASS** | Proven in unit, API, and live PG tests (Condition B total Bank `1120` debits == original deposit; non-`2200` posted transaction & unverified `posted` flag rejected) |
| **8** | DB contamination & migration rollback risks documented & isolated | **PASS** | Full 18-table FK inventory, rollback-failure analysis (`chk_je_sources_type` / `23514`), and deterministic cleanup SQL documented; new PG runs add 0 `P85-%` orgs (count stayed 65) |
| **9** | Actual test output, migration status, and Git diff provided | **PASS** | Captured live in Sections 1, 7, 8, and 9 above |

---

## 11. REMAINING RISKS & NOT VERIFIED ITEMS

1. **Pre-Existing 65 `P85-%` Test Organizations Remain in `maarif_keuangan` (Intentionally Untouched):** Cleanup was NOT executed per Section 7 prohibition; requires separate Project Owner approval before running the SQL plan in Section 7.2.
2. **Dormant Aging Indexes (`idx_ra_aging_lookup`, `idx_rcv_aging_issue`) Remain in Applied Batch 12:** Left untouched (no rollback executed); zero functional impact on P8.5; to be reviewed in P8.7.
3. **1:N Allocation Mode:** Implemented as sequential per-invoice allocations from a single `PaymentReceipt` (using `partially_allocated` status). Single-request atomic multi-invoice batch array (`allocations: [...]`) is **NOT VERIFIED / NOT IMPLEMENTED** and can be added if explicitly required.
4. **Live Rollback Execution (`NOT VERIFIED` by design):** Deliberately NOT executed per Section 7 prohibition; analyzed statically + against live DB rows in Section 7.1.
5. **Dedicated PostgreSQL Test Database:** Legacy P8.4 PostgreSQL tests still target `maarif_keuangan` directly; isolating all PG tests into a dedicated `maarif_keuangan_test` DB is recommended before P8.6.

---

## 12. EXPLICIT P8.5 ACCEPTANCE RECOMMENDATION & HARD STOP

**Recommendation:** **APPROVE P8.5 FINAL ACCEPTANCE (CONDITIONAL ON PROJECT OWNER SIGN-OFF OF SECTION 7.2 CLEANUP PLAN & COMMIT AUTHORIZATION).**

All 9 P8.5 Acceptance Gate items are **PASS**, full regression stands at **560/560 passed (2,080 assertions)** with **Laravel Pint PASS**, P8.7 scope is cleanly isolated, and every critical defect identified in the scope compliance audit has been remediated and verified on live PostgreSQL 16.11.

**HARD STOP:** Work halted per Section 11. No P8.6 or P8.7 implementation, no Git commit/push, no rollback, and no destructive DB cleanup has been performed. Awaiting explicit Project Owner authorization for:
1. Final P8.5 acceptance & Git commit authorization.
2. Optional approval to execute the deterministic cleanup SQL (Section 7.2) for the 65 pre-existing `P85-%` test organizations on `maarif_keuangan`.
3. Formal authorization to begin **P8.6**.

---

## 13. POST-REVIEW PRE-COMMIT CLOSURE ADDENDUM (1 DESEMBER 2026)

**Authorization:** Project Owner approval of recommended options **1A + 2A + 3A** (`H-01`, `M-01`–`M-06`, DB cleanup of 65 `P85-%` test orgs, dedicated `maarif_keuangan_test` DB, full regression verification; **stop before Git commit**).

### 13.1 Conditions Closed

| Finding | Resolution Applied | Verification Evidence |
| :---: | :--- | :--- |
| **`H-01`** | Eliminated unscoped `User::withoutGlobalScopes()` cross-tenant fallback & null-creator bypass in `PaymentAllocationEngine::resolveJournalMaker()` and `CreditBalanceService::resolveJournalMaker()` / `approve()` / `reverseUnappliedCredit()`. All Maker lookups are strictly tenant-scoped (`organization_id`) and fail closed (`InactiveActorException`, HTTP `403`). | `CreditBalanceServiceTest::test_h01_fail_closed_blocks_null_and_cross_tenant_creator_without_fallback` PASS |
| **`M-01`** | Enforced strict deadlock-free canonical lock order **`L1 (payment_receipts) → L2 (receivables) → L3 (counterparty_credit_balances) → L4 (receivable_allocations) → L5 (receivable_ledger_entries) → L6 (fiscal_periods)`** across `allocate()`, `applyToInvoice()`, `recordFromUnappliedReceipt()`, `reverse()`, and `reverseUnappliedCredit()` via `CreditBalanceService::reserveCreditNumber()` and `ReceivableSubledgerService::lockLatestEntry()`. | Static lock-order verification + `PostgreSqlP85ConcurrencyAndIntegrationTest` PASS |
| **`M-02`** | Updated `UnappliedCashGlVerifier::verifyReceiptGl2200State()` to sum tenant-scoped Account `2200` credit lines and verify coverage `>= $receipt->amount`, rejecting partial `2200` coverage (`STATE_INSUFFICIENT_2200_COVERAGE`) with HTTP `422`. | `CreditBalanceServiceTest::test_m02_rejects_partial_account_2200_gl_credit_coverage` PASS |
| **`M-03`** | Added amount & overpayment-mode mismatch validation on `Idempotency-Key` replay in `PaymentAllocationEngine::allocate()` and `payment_receipt_id`/`counterparty_id`/`amount` validation in `CreditBalanceService::recordFromUnappliedReceipt()`. | `CreditBalanceServiceTest::test_m03_idempotency_replay_rejects_mismatched_amount_on_allocate_and_unapplied_park` PASS |
| **`M-04`** | Replaced all 8 remaining `(float)` casts in upstream P8.1–P8.4 DTOs/services (`RegisterPaymentReceiptDTO`, `PaymentReceiptService`, `CreateInvoiceDTO`, `InvoiceItemDTO`, `InvoiceService`, `TariffVersionDTO`, `TariffService`) with exact BCMath `Money::of(...)`. Zero `(float)` casts remain in `app/Domain/Receivable/`. | `Select-String` zero matches + `TariffServiceTest` / `InvoiceServiceTest` / `PaymentReceiptApiTest` PASS |
| **`M-05`** | Enforced mandatory explicit prior Checker approval (`approved_by !== null`) before `CreditBalanceService::applyToInvoice()` (removed implicit approval); exposed RBAC & Maker-Checker gated `POST /api/v1/credit-balances/{id}/reverse` (`CreditBalanceController::reverse`). | `P85PartialOverpaymentCreditAgingApiTest::test_overpayment_and_credit_balance_application_via_api` & `test_unapplied_credit_reverse_endpoint_enforces_rbac_and_maker_checker` PASS |
| **`M-06`** | Added explicit `SUPERSEDED HISTORICAL DRAFT` banner to `docs/phase_8/P8_5_IMPLEMENTATION_REPORT.md`; backed up `maarif_keuangan` (`pg_dump`, 2,720,151 bytes); executed hardened Section 7.2 cleanup removing exact 65 `P85-%` test orgs (`LP-MAARIF-CLP` / Org 1 untouched); provisioned `maarif_keuangan_test` (41 migrations + baseline seeders) and repointed all 12 `PostgreSql*` test suites via `PG_TEST_DATABASE`. | Live PG verification: `maarif_keuangan` has `organizations = 1` (`LP-MAARIF-CLP`), `p85_orgs = 0`, `credit_balances = 0`; `maarif_keuangan_test` has `p85_orgs_remaining = 0` |

### 13.2 Final Verification Evidence (1 Desember 2026)

- **Full Regression & Live PostgreSQL 16.11 Suite (`php artisan test`):** **564 / 564 passed**, **2,097 assertions**, 0 failed, 0 errors, 0 skipped (`292.04s`), running all 12 `PostgreSql*` suites strictly against `maarif_keuangan_test`.
- **Laravel Pint (`--test` on all P8.5 domain/controller/routes/test files):** **PASS**.
- **Active Credit Balance Routes (`php artisan route:list --path=api/v1/credit-balances`):** 5 routes (`index`, `show`, `apply`, `approve`, `reverse`); all 4 deferred P8.7 routes remain `404`.
- **Git Baseline:** Branch `main` @ `4de9fa6` (zero commits, zero pushes, zero P8.6/P8.7 edits).

### 13.3 Updated Final Verdict

> **PASS — READY FOR P8.5 GIT COMMIT & P8.6 AUTHORIZATION.**

**HARD STOP:** Stopped prior to `git commit` per Project Owner instruction (**1A**). Awaiting explicit instruction to commit P8.5 and begin **Subfase P8.6**.
