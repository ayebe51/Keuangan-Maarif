# P8.5 — FINAL INDEPENDENT ACCEPTANCE REVIEW & GOVERNANCE VERIFICATION

**Project:** Sistem Keuangan LP Ma’arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Branch & Exact HEAD:** `main` @ `4de9fa6b4f279679eadb319614b04155deb1a0ac` (`docs(phase_8): document P8.4 payment receipt and allocation implementation report`)  
**Review Date:** 26 November 2026  
**Audit Posture:** Strictly READ-ONLY (zero modifications to existing source code, documentation, tests, migrations, or database records; zero commits/pushes/cleanups/rollbacks)  
**Review Scope:** Independent verification of P8.5 Selective Remediation under **Opsi A — Selective Trim, A1 — Conditional Ratification** (`CR-P8-001`)  
**Environment Observed:** Windows PowerShell / PHP 8.3.29 / Laravel 13.25.0 / PostgreSQL 16.11 (`maarif_keuangan`)  

---

## FINAL VERDICT

> **CONDITIONAL APPROVE — acceptance requires specified conditions.**

Zero **CRITICAL** defects remain in the P8.5 remediation. All four critical defects targeted under `CR-P8-001` (false-positive `isPosted()` check, P8.5 `(float)` casts, historical as-of Account `2200` reconstruction, and DEC-002 self-approval / SuperAdmin Maker-Checker bypass on P8.5 allocation/approval/credit application) have been substantively remediated, deferred P8.7 components are cleanly quarantined and verified `404`, Laravel Pint passes, and all **487/487** non-PostgreSQL regression tests (including **53/53** targeted SQLite P8.4/P8.5 tests) pass upon independent re-execution.

However, formal unconditional acceptance is **conditioned** on addressing **1 HIGH** finding (`H-01`: cross-tenant unscoped user fallback in `resolveJournalMaker()`), reconciling **6 MEDIUM** governance/integrity/documentation findings, and completing Project Owner authorization for the deterministic database cleanup of the 65 pre-existing `P85-%` test organizations and dedicated PostgreSQL test DB isolation.

---

## 1. GIT & REPOSITORY INTEGRITY VERIFICATION

### 1.1 Branch, HEAD & Working Tree Audit (Independently Verified)
Executed via `git status --short --branch`, `git rev-parse HEAD`, `git log -n 10 --oneline`, and `git diff --stat`:

- **Branch:** `main` (tracking `origin/main`)
- **Exact HEAD:** `4de9fa6b4f279679eadb319614b04155deb1a0ac`
- **Tracked Modified Files (13):** `1,083 insertions(+), 190 deletions(-)` — 100% P8.5-related; **zero** unrelated changes and **zero** P8.6 files touched (`AutoPostEligibilityPolicy.php`, `app/Domain/Bank/`, `app/Domain/Classification/` verified clean).
  1. `backend/app/Domain/Receivable/DTOs/AllocatePaymentDTO.php` (`+21/-2`)
  2. `backend/app/Domain/Receivable/Enums/PaymentReceiptStatus.php` (`+3/-1`)
  3. `backend/app/Domain/Receivable/Models/PaymentReceipt.php` (`+22/-0`)
  4. `backend/app/Domain/Receivable/Models/ReceivableAllocation.php` (`+16/-0`)
  5. `backend/app/Domain/Receivable/Models/ReceivableLedgerEntry.php` (`+12/-0`)
  6. `backend/app/Domain/Receivable/Services/InvoiceService.php` (`+1/-1` — passes `$effectiveCancelDate` into `recordCancellation()`)
  7. `backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php` (`+542/-170`)
  8. `backend/app/Domain/Receivable/Services/ReceivableSubledgerService.php` (`+31/-4`)
  9. `backend/app/Http/Controllers/Api/PaymentAllocationController.php` (`+251/-9`)
  10. `backend/routes/api.php` (`+16/-0`)
  11. `backend/tests/Unit/PaymentAllocationEngineTest.php` (`+27/-1`)
  12. `docs/phase_8/PHASE_8_DATA_MODEL.md` (`+117/-0`)
  13. `docs/phase_8/PHASE_8_IMPLEMENTATION_ROADMAP.md` (`+26/-0`)
- **Untracked P8.5 Files & Directories (28 paths prior to creating these two final review reports):**
  - `backend/_deferred_p8_7/` (6 files: `README.md`, `AgingBucket.php`, `ReceivableAgingService.php`, `SubledgerGlReconciliationService.php`, `ReceivableAgingController.php`, `ReceivableAgingAndReconciliationTest.php`)
  - DTOs (2): `ApplyCreditBalanceDTO.php`, `ResolveUnappliedPaymentDTO.php`
  - Enums (3): `CreditBalanceStatus.php`, `CreditBalanceType.php`, `CreditLedgerEventType.php`
  - Exceptions (8): `CreditBalanceNotFoundException.php`, `CreditBalanceSelfApplicationException.php`, `ImmutableLedgerException.php`, `InactiveActorException.php`, `InsufficientCreditBalanceException.php`, `InsufficientOutstandingAmountException.php`, `InsufficientReceiptBalanceException.php`, `InvalidCreditBalanceUsageException.php`
  - Models (2): `CounterpartyCreditBalance.php`, `CreditBalanceLedgerEntry.php`
  - Services (3): `CreditBalanceService.php`, `UnappliedCashGlVerifier.php`, `UnappliedPaymentResolutionService.php`
  - Controller (1): `CreditBalanceController.php`
  - Migrations (2): `2026_10_01_500000_create_credit_balances_tables.php`, `2026_10_01_510000_upgrade_payment_receipts_and_allocations_for_p85.php`
  - Tests (4): `CreditBalanceServiceTest.php`, `PartialPaymentAndOverpaymentTest.php`, `P85PartialOverpaymentCreditAgingApiTest.php`, `PostgreSqlP85ConcurrencyAndIntegrationTest.php`
  - Reports (2): `docs/phase_8/P8_5_IMPLEMENTATION_REPORT.md` *(stale pre-remediation report — see M-06)*, `docs/phase_8/P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md`

### 1.2 Historical P8.0–P8.4 Reports Integrity (Independently Verified)
`git status --porcelain` across `P8_0_BASELINE_REPORT.md`, `P8_1_IMPLEMENTATION_REPORT.md`, `P8_2_IMPLEMENTATION_REPORT.md`, `P8_3_IMPLEMENTATION_REPORT.md`, and `P8_4_IMPLEMENTATION_REPORT.md` returned **empty**. All historical reports remain completely untouched.

---

## 2. ARCHITECTURE & GOVERNANCE VERIFICATION

### 2.1 `CR-P8-001` Compliance Against Actual Code & Docs
| Governance Requirement (`CR-P8-001`, Opsi A / A1) | Status | Verification Evidence |
| :--- | :---: | :--- |
| Formal dated Change Record `CR-P8-001` in Roadmap | **PASS** | `docs/phase_8/PHASE_8_IMPLEMENTATION_ROADMAP.md:191-214` explicitly records P8.4→P8.5 transfer (partial, N:1, 1:N) without retroactively altering P8.4 history; retains AR Aging & GL Reconciliation in P8.7. |
| Data Model updated for `counterparty_credit_balances` & `credit_balance_ledger_entries` | **PASS** | `docs/phase_8/PHASE_8_DATA_MODEL.md:48-52, 354-462` adds ERD links and Sections `3.8`, `3.9`, and `3.10`. *(Minor doc-header status still reads `DRAFT / PROPOSED` — see L-04.)* |
| Single Accounting Core preserved (no second GL) | **PASS** | All GL postings flow strictly through Phase 7 `JournalPostingService::createDraft()`, `post()`, and `reverse()`. Zero direct `JournalEntry`/`JournalLine` inserts in P8.5 services. |
| Refund execution out of scope | **PASS** | No refund route/method exists; `refundable_amount` removed from `CounterpartyCreditBalance::$fillable` (`CounterpartyCreditBalance.php:25-48`); summary reports `DEFERRED_OUT_OF_SCOPE_P85`. |
| P8.6 untouched | **PASS** | `AutoPostEligibilityPolicy.php`, `Bank/`, `Classification/` have zero modifications. |

### 2.2 Credit Balance Source-of-Truth & GL Account `2200` Relationship
- **Source-of-Truth Enforcement:** `credit_balance_ledger_entries` is append-only (`CreditBalanceLedgerEntry::booted()` throws `ImmutableLedgerException` on `updating` and `deleting`, lines `65-74`). Every state-mutating method in `CreditBalanceService` (`approve:394`, `applyToInvoice:505`, `reverseApplication:695`, `reverseUnusedCredit:763`, `reverseUnappliedCredit:853`) invokes `assertLedgerSynchronized()`, rejecting any mutation if cached `counterparty_credit_balances.available_amount` diverges from `reconstructAvailableBalance()`.
- **No Competing Balances:** Semantic roles match `PHASE_8_DATA_MODEL.md` Section `3.10`:
  - `payment_receipts.unallocated_amount` = receipt cash neither allocated to invoices nor converted into credit balances (`amount = allocated_amount + overpayment_amount + unallocated_amount`).
  - `receivable_allocations.overpayment_amount` = immutable historical event snapshot.
  - `credit_balance_ledger_entries` = single source of truth for attributable counterparty credits in Account `2200`.
  - `receivable_ledger_entries` = strictly Receivable Asset Account `1210`.
- **GL Account `2200` Verification:** `UnappliedCashGlVerifier::verifyReceiptGl2200State()` (`UnappliedCashGlVerifier.php:39-158`) resolves candidate `JournalEntry` IDs across `posted_journal_entry_id`, `journal_entry_sources` (`source_type = 'business_transaction'`), and `journal_entries.business_transaction_id` strictly within `$organizationId`, filters strictly `status = 'posted'`, and verifies a `journal_lines` credit line on resolved Account `2200`. It explicitly rejects `STATE_POSTED_TO_OTHER_ACCOUNT` (e.g., Revenue `4100`) and `STATE_UNVERIFIED_POSTED_FLAG` via `InvalidCreditBalanceUsageException` (HTTP `422`). *(See M-02 regarding credit amount coverage edge case.)*

### 2.3 Deferred P8.7 Isolation Verification
- **PSR-4 Autoload & Classmap:** `backend/composer.json:24-35` maps only `App\ => app/` and `Tests\ => tests/`. `backend/_deferred_p8_7/` is outside PSR-4 and PHPUnit `<testsuites>` (`backend/phpunit.xml:7-14`). Verified zero entries for `ReceivableAging`, `SubledgerGlReconciliation`, `AgingBucket`, or `_deferred_p8_7` in `backend/vendor/composer/autoload_classmap.php` and zero references in `backend/app/`, `backend/routes/`, or `backend/config/`.
- **Active Routes:** `php artisan route:list --path=api/v1` independently verified zero routes for `/reports/receivable-aging`, `/reports/receivable-aging/detail`, `/counterparties/{id}/receivable-balance`, or `/reports/subledger-reconciliation`.
- **HTTP 404 Verification:** Independently rerun in `P85PartialOverpaymentCreditAgingApiTest::test_deferred_p87_routes_are_not_exposed_and_credit_endpoints_enforce_tenant_isolation` (lines `435-438`), confirming all 4 deferred endpoints return HTTP `404`.

### 2.4 DEC-002 Maker-Checker Enforcement Verification
- **Self-Approval & SuperAdmin Bypass Removed on P8.5 Core Paths:**
  - `PaymentAllocationEngine::allocate()` (line `115`): blocks `$receipt->created_by === $actor->id` with **no** `isSuperAdmin()` bypass.
  - `CreditBalanceService::recordFromOverpayment()` (lines `116-117`) and `recordFromUnappliedReceipt()` (lines `299-300`): create credits with `approved_by = null, approved_at = null` (no self-approval).
  - `CreditBalanceService::recordFromUnappliedReceipt()` (line `204`): blocks `$receipt->created_by === $actor->id` with **no** `isSuperAdmin()` bypass.
  - `CreditBalanceService::approve()` (line `380`) & `POST /api/v1/credit-balances/{id}/approve`: blocks `$credit->created_by === $approver->id` with **no** `isSuperAdmin()` bypass (verified in unit test `CreditBalanceServiceTest:442-465` including explicit `Role::SUPER_ADMIN` assignment).
  - `CreditBalanceService::applyToInvoice()` (line `481`): blocks `$credit->created_by === $actor->id` with **no** `isSuperAdmin()` bypass.
- **Residual Gaps Identified:** See **H-01** (`created_by === null` fallback bypassing tenant & Maker-Checker guards) and **M-05** (`applyToInvoice()` implicit approval of unapproved credits; reversal paths lack Maker-Checker self-reversal guard and Phase 7 `JournalPostingService::reverse()` line `468` retains `&& ! $user->isSuperAdmin()`).
- **Controller RBAC Note:** `CreditBalanceController::hasAnyPermission()` (line `342`) and `PaymentAllocationController::hasAnyPermission()` (line `324`) retain `if ($user->isSuperAdmin()) return true;` for RBAC capability gating—this is appropriate for permission checks because Maker-Checker SoD is enforced server-side inside the domain services without SuperAdmin bypass.

---

## 3. FINANCIAL INTEGRITY VERIFICATION

### 3.1 Money Arithmetic & Float Cast Audit
- **P8.5 Codebase:** 100% free of `(float)`, `(double)`, `floatval`, `doubleval`, and `number_format` on monetary arithmetic. All P8.5 DTOs (`AllocatePaymentDTO`, `ApplyCreditBalanceDTO`, `ResolveUnappliedPaymentDTO`), `PaymentAllocationEngine`, `CreditBalanceService`, `UnappliedPaymentResolutionService`, `UnappliedCashGlVerifier`, and `ReceivableSubledgerService` use `Money` / `bcadd` / `bcsub` / `bccomp` (scale 2). Verified exact precision up to `99999999999999.95` in `PartialPaymentAndOverpaymentTest:646-656`.
- **Upstream P8.1–P8.4 Codebase Risk (M-04):** Eight pre-existing `(float)` casts remain in upstream `Receivable` files (`RegisterPaymentReceiptDTO.php:29`, `PaymentReceiptService.php:68,164`, `CreateInvoiceDTO.php:34`, `InvoiceItemDTO.php:33`, `InvoiceService.php:195`, `TariffVersionDTO.php:34`, `TariffService.php:111`). Because `PaymentReceiptService` creates the receipts consumed by P8.5, very large `DECIMAL(18,2)` values (`> ~9×10^13`) would suffer float precision drift prior to reaching P8.5.

### 3.2 Credit Balance Synchronization, Historical As-Of & `UNAPPLIED_CREDIT` Reversal
- **Synchronization:** Runtime `assertLedgerSynchronized()` verifies `reconstructAvailableBalance($credit) === $credit->available_amount` inside `lockForUpdate()` before every credit mutation.
- **Historical As-Of Reconstruction:** Both `CreditBalanceService::reconstructAvailableBalance($credit, $asOfDate)` (lines `907-934`) and `reconstructCounterpartyCreditBalanceAsOf($orgId, $counterpartyId, $asOfDate)` (lines `950-1017`) filter `entry_date <= $asOfDate`, order deterministically by `(entry_date, id)`, exclude `JournalEntry::STATUS_DRAFT` (while properly retaining `STATUS_POSTED` and `STATUS_REVERSED` so point-in-time historical balances prior to a later reversal remain intact), and handle creation, partial application, full application, application reversal, and credit reversal. `ReceivableSubledgerService::reconstructOutstandingBalance()` (lines `315-340`) enforces `organization_id` and `(entry_date, id)` ordering.
- **`UNAPPLIED_CREDIT` Reversal:** `CreditBalanceService::reverseUnappliedCredit()` (lines `807-901`) properly locks `payment_receipts` → `counterparty_credit_balances` → `fiscal_periods`, rejects `OVERPAYMENT_CREDIT` (directing callers to reverse the source allocation instead), rejects already-applied credits, reverses the Condition A GL journal if `source_already_in_gl === false`, appends `CREDIT_REVERSED` via `reverseUnusedCredit()`, and restores `payment_receipts.overpayment_amount`, `unallocated_amount`, and `status`. However, **no API route or controller method exposes it** (see **M-05**).

### 3.3 GL Verification, Transaction Boundaries & Locking Behavior
- **Atomicity:** All financial mutations run inside `DB::transaction()`. Failed GL posting rolls back invoice, receipt, allocation, subledger, and credit balance mutations atomically.
- **Zero Second Bank Debit:** Condition B (`is_posted_in_2200 === true`) posts strictly `Dr 2200 / Cr 1210` with zero Bank `1120` line; `applyToInvoice()` posts strictly `Dr 2200 / Cr 1210` with zero Bank `1120` line; Condition A overpayment posts a balanced 3-line compound entry `Dr 1120 (allocated + excess) / Cr 1210 (allocated) / Cr 2200 (excess)`. Revenue `4100` is never touched.
- **Lock-Order Inversion Risk (M-01):** `PaymentAllocationEngine::allocate()` (line `173`) and `CreditBalanceService::applyToInvoice()` (line `539`) lock `fiscal_periods` (`L6`) *before* `receivable_allocations` (`L4` via `generateAllocationNumber()`) and `receivable_ledger_entries` (`L5`). Meanwhile `PaymentAllocationEngine::reverse()` (line `533`) locks `receivable_allocations` (`L4`) *before* `fiscal_periods` (`L6`, line `542`). This inverts the documented `L1→L6` canonical lock order and can cause PostgreSQL `40P01` deadlocks under concurrent allocation + reversal in the same period.

---

## 4. CATEGORIZED FINDINGS REGISTER

### CRITICAL Findings
*None identified.*

### HIGH Findings

#### `[H-01]` Cross-Tenant Unscoped User Fallback & Null-Creator Bypass in `resolveJournalMaker()`
- **Category:** Security / Multi-Tenant Isolation / Governance (DEC-002)
- **Locations:**
  - `backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php:115, 306-312`
  - `backend/app/Domain/Receivable/Services/CreditBalanceService.php:204, 243, 380, 481, 545, 1187-1198`
- **Observation:**
  1. All Maker-Checker guards check `if ($receipt->created_by && ...)` or `if ($credit->created_by && ...)`. Because `created_by` is nullable (`ON DELETE SET NULL`), any receipt or credit balance whose `created_by` is `NULL` skips the Maker-Checker check.
  2. Immediately downstream, `PaymentAllocationEngine::allocate()` (lines `308-311`) and `CreditBalanceService::resolveJournalMaker()` (lines `1191-1194`) execute:
     ```php
     $draftMaker = User::withoutGlobalScopes()
         ->where('id', '!=', $actor->id)
         ->where('is_active', true)
         ->first() ?? $actor;
     ```
     Notice the complete absence of `->where('organization_id', $orgId)`.
- **Impact:** If `created_by` is `NULL` or the original creator user was removed, the engine silently selects an arbitrary active user from **any tenant in the `users` table** and records them as `journal_entries.created_by` (and `JOURNAL_DRAFT_CREATED` audit actor) to satisfy `JournalPostingService::post()`. This violates multi-tenant identity boundaries, falsifies forensic audit attribution, and fails open rather than fail-closed.
- **Required Remediation (Condition for Acceptance):** Fail closed (throw a domain exception when `created_by` is missing or unresolvable within `$orgId`) or enforce strict `->where('organization_id', $orgId)` with explicit documented system-actor governance approved by Project Owner.

---

### MEDIUM Findings

#### `[M-01]` Lock-Order Inversion Between `allocate()`/`applyToInvoice()` (`L6→L4`) and `reverse()` (`L4→L6`)
- **Category:** Concurrency / Database Reliability
- **Locations:** `PaymentAllocationEngine.php:173, 533, 542, 910`; `CreditBalanceService.php:539, 1244`; `PHASE_8_DATA_MODEL.md:455-457`
- **Observation:** `PHASE_8_DATA_MODEL.md` Section 3.10 mandates canonical lock order `L1 (payment_receipts) → L2 (receivables) → L3 (counterparty_credit_balances) → L4 (receivable_allocations) → L5 (ledger_entries) → L6 (fiscal_periods)`. In code, `allocate()` and `applyToInvoice()` lock `fiscal_periods` (`L6`) before calling `generateAllocationNumber()` (`receivable_allocations` `L4`) and `subledgerService` (`L5`), whereas `reverse()` locks `L4` before `L6`.
- **Impact:** Concurrent `allocate()` and `reverse()` operations in the same fiscal period can trigger PostgreSQL deadlock (`40P01`) aborts (atomic rollback prevents corruption, but availability suffers and code diverges from documented spec).

#### `[M-02]` `UnappliedCashGlVerifier` Checks Presence of Account `2200` Credit (`> 0.00`), Not Amount Coverage
- **Category:** Financial Integrity
- **Location:** `backend/app/Domain/Receivable/Services/UnappliedCashGlVerifier.php:136-149`
- **Observation:** `verifyReceiptGl2200State()` returns `STATE_POSTED_TO_2200` if any posted journal line credits Account `2200` by `> 0.00`, without verifying that the summed Account `2200` credit on that posted journal covers `$receipt->amount`.
- **Impact:** For a hypothetical compound Phase 7 journal that split a deposit across Account `2200` (partial) and another account (e.g., `4100`), the verifier would still permit debiting up to the full `$receipt->amount` from Account `2200`, potentially over-debiting `2200`.

#### `[M-03]` Incomplete Idempotency Replay Parameter Validation
- **Category:** Financial Integrity / API Safety
- **Locations:** `PaymentAllocationEngine.php:83-101`; `CreditBalanceService.php:190-201`
- **Observation:** `PaymentAllocationEngine::allocate()` checks only `payment_receipt_id` and `receivable_id` on `Idempotency-Key` replay (omitting `allocationAmount` / `allowOverpayment` comparison). `CreditBalanceService::recordFromUnappliedReceipt()` returns the existing credit balance without verifying `payment_receipt_id`, `counterparty_id`, or `amount`. (By contrast, `CreditBalanceService::applyToInvoice():458-467` properly validates all three.)
- **Impact:** Accidental reuse of an idempotency key with a different monetary amount silently returns the earlier allocation/credit instead of rejecting with HTTP `422`.

#### `[M-04]` Residual `(float)` Casts in Upstream P8.1–P8.4 Services/DTOs Feeding P8.5
- **Category:** Financial Precision
- **Locations:** `RegisterPaymentReceiptDTO.php:29`, `PaymentReceiptService.php:68,164`, `CreateInvoiceDTO.php:34`, `InvoiceItemDTO.php:33`, `InvoiceService.php:195`, `TariffVersionDTO.php:34`, `TariffService.php:111`
- **Observation:** While P8.5 files are 100% `(float)`-free, upstream P8.4 receipt registration and P8.1–P8.3 invoice/tariff services still cast amounts via `number_format((float) ..., 2, '.', '')`.
- **Impact:** Precision loss for amounts exceeding IEEE-754 53-bit significand (`> ~9×10^13`) occurs upstream before entering P8.5 allocation.

#### `[M-05]` Service-Only `UNAPPLIED_CREDIT` Reversal (No API/RBAC Route), Implicit Approval in `applyToInvoice()`, and Reversal Maker-Checker Nuance
- **Category:** Governance / API Completeness
- **Locations:** `CreditBalanceService.php:647-650, 807-901`; `PaymentAllocationEngine.php:498-666`; `JournalPostingService.php:468`; `CreditBalanceController.php`; `routes/api.php`
- **Observation:**
  1. `CreditBalanceService::reverseUnappliedCredit()` and `reconstructCounterpartyCreditBalanceAsOf()` have no HTTP endpoint, controller action, or RBAC check—callable only programmatically.
  2. `applyToInvoice()` does not require `approved_by !== null` prior to application; if unapproved, it sets `approved_by = $actor->id` inline during application (still enforces `created_by !== $actor->id`, so Maker != Checker holds, but collapses two-step approval into one step unless Project Owner confirms this behavior is acceptable).
  3. Neither `PaymentAllocationEngine::reverse()` nor `CreditBalanceService::reverseUnappliedCredit()` blocks the creator from reversing their own allocation/credit, and Phase 7 `JournalPostingService::reverse()` (line `468`) retains `&& ! $user->isSuperAdmin()`.

#### `[M-06]` Conflicting Untracked Pre-Remediation Report (`P8_5_IMPLEMENTATION_REPORT.md`) & Uncleaned Test DB Contamination
- **Category:** Documentation Governance / Database Hygiene
- **Locations:** `docs/phase_8/P8_5_IMPLEMENTATION_REPORT.md`; live PostgreSQL `maarif_keuangan`
- **Observation:**
  1. Untracked `docs/phase_8/P8_5_IMPLEMENTATION_REPORT.md` reflects the **pre-remediation** state (claims AR Aging & Subledger-to-GL Reconciliation are delivered in P8.5, documents 4 now-deleted P8.7 routes in Section 19, claims migrations are rollback-safe in Section 20, and lists `558` tests) with no supersession notice pointing to `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md` / `CR-P8-001`.
  2. Live PostgreSQL `maarif_keuangan` still contains 65 `P85-%` test organizations (`ids 2..66`) plus 14 legacy P8.4 test `receivables` (`INV-ALLOC-TEST-*`) and 14 legacy P8.4 test `payment_receipts` (`REC-UK-1-*`) inside Org 1 (`LP-MAARIF-CLP`) from prior runs of unmodified `PostgreSqlPaymentAllocationIntegrationTest`. All 12 `PostgreSql*` test suites still connect directly to `maarif_keuangan` rather than a dedicated `maarif_keuangan_test` DB.

---

### LOW Findings

#### `[L-01]` Dormant P8.7 Aging Indexes Remain in Applied Migration `#58`
- **Locations:** `2026_10_01_510000_upgrade_payment_receipts_and_allocations_for_p85.php:29, 33` (`idx_ra_aging_lookup`, `idx_rcv_aging_issue`).
- **Assessment:** Verified present in live PostgreSQL; benign read-only B-tree indexes with zero functional exposure; properly documented in `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md` Section 6 for P8.7 review.

#### `[L-02]` Append-Only Ledger Immutability Is Application-Level Only (No PostgreSQL Trigger)
- **Locations:** `CreditBalanceLedgerEntry.php:65-74`, `ReceivableLedgerEntry.php:52-61`, migration `500000`.
- **Assessment:** Eloquent `updating`/`deleting` hooks block ORM mutations via `ImmutableLedgerException`, but direct SQL `UPDATE`/`DELETE` is not blocked by a PostgreSQL `BEFORE UPDATE OR DELETE` trigger (consistent with existing P8.3 `receivable_ledger_entries` design; recommended hardening for production).

#### `[L-03]` 1:N Allocation Mode Is Sequential Per-Request Only
- **Assessment:** Single-receipt split across multiple invoices works cleanly via sequential calls (`partially_allocated` → `allocated`), as tested in `PartialPaymentAndOverpaymentTest:236-267`. Atomic single-request multi-invoice array allocation (`allocations: [...]`) is not implemented (transparently noted in `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md` Section 11 item 3).

#### `[L-04]` Minor Documentation Header & Read-Projection Polish
- `PHASE_8_IMPLEMENTATION_ROADMAP.md:6` and `PHASE_8_DATA_MODEL.md:6` retain `DRAFT / PROPOSED` header banners despite binding `CR-P8-001` approval.
- `CreditBalanceService::getCounterpartyCreditSummary()` reads cached `available_amount` rather than calling `reconstructAvailableBalance()` (acceptable for read projection since every write verifies sync).
- `Money::formatRupiah()` (Phase 7 `Money.php:109`) uses `(float)` for display formatting only.

---

## 5. TEST EVIDENCE AUDIT & VERIFICATION MATRIX

Per strict READ-ONLY governance, **zero** tests that write to PostgreSQL (`maarif_keuangan`) were executed during this audit. All SQLite in-memory tests (`phpunit.xml`: `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`), Laravel Pint (`--test`), route listing, and PHPUnit test discovery were independently executed without touching any file or PostgreSQL row.

| Verification Target | Classification | Evidence & Exact Counts |
| :--- | :--- | :--- |
| **Targeted SQLite P8.4 + P8.5 Suites** (6 files: `PaymentAllocationEngineTest`, `PartialPaymentAndOverpaymentTest`, `CreditBalanceServiceTest`, `PaymentReceiptApiTest`, `PaymentAllocationApiTest`, `P85PartialOverpaymentCreditAgingApiTest`) | **Independently rerun & verified** | **53/53 passed, 296 assertions, 17.92s** (0 failed, 0 errors, 0 skipped). Confirmed live on `2026-11-26`. |
| **P8.7 Deferred Routes Returning HTTP `404`** (4 routes) | **Independently rerun & verified** | Verified both via `P85PartialOverpaymentCreditAgingApiTest:435-438` (passed live) and `php artisan route:list --path=api/v1` (absent). |
| **Laravel Pint Style Check** (all P8.5 modified/new PHP files) | **Independently rerun & verified** | `.\vendor\bin\pint --test ...` → `{"tool":"pint","result":"passed"}` (exit code `0`). |
| **All Non-PostgreSQL Regression Suites** (52 Unit + Feature test files, Phase 7 + P8.0–P8.5, zero `PostgreSql*` files) | **Independently rerun & verified** | **487/487 passed, 1,748 assertions, 127.06s** (0 failed, 0 errors, 0 skipped). |
| **Total PHPUnit Test Inventory** (`phpunit --list-tests`) | **Independently rerun & verified** | **560 total tests discovered** = **487** SQLite-only + **73** across 12 `PostgreSql*` test files (exact match with `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md` Section 8.3). |
| **PostgreSQL P8.5 Concurrency & Integration Suite** (`PostgreSqlP85ConcurrencyAndIntegrationTest`, 13 tests) & **P8.4 PG Suite** (`PostgreSqlPaymentAllocationIntegrationTest`, 9 tests) | **Verified through existing reports/logs & static code review** | Reported passing in `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md` Section 8.1 (`75/75`, 372 assertions, 23.20s) and Section 8.3 (`560/560`, 2,080 assertions, 121.63s). Static review of all 13 tests confirmed real dual-PDO `FOR UPDATE` / `55P03`, CHECK constraints, partial unique indexes, atomic rollback, historical as-of, non-`2200` rejection, and per-test `tearDown()` cleanup. **Not independently rerun** to preserve strict READ-ONLY DB state. |
| **Full 560-Test Combined Suite (SQLite + Live PostgreSQL)** | **Partially independently verified (487/560 live; 73/560 via report)** | 487 SQLite tests independently verified GREEN; 73 live PostgreSQL tests verified via `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md` only. |
| **Live Migration Rollback (`down()`) Execution** | **Not independently verified (by design)** | Prohibited under strict rules. Statically & empirically verified against live DB rows that `down()` WILL fail with `23514` (`chk_je_sources_type`) due to 9 existing `credit_application` rows in `P85-%` orgs. |
| **Live Execution of Section 7.2 Cleanup SQL** | **Not independently verified (by design)** | Prohibited under strict rules. Validated statically against live PostgreSQL `information_schema` FK graph and row counts (see Section 6.4). |

---

## 6. DATABASE SAFETY VERIFICATION (STRICTLY READ-ONLY POSTGRESQL 16.11 AUDIT)

All database checks were executed inside an explicit PostgreSQL engine-enforced `BEGIN TRANSACTION READ ONLY ... ROLLBACK;` session against `maarif_keuangan` (PostgreSQL `16.11`, 64-bit).

### 6.1 Migrations `#57`–`#58` Status
| Migration ID | Batch | Migration Name | Status in `maarif_keuangan` |
| :---: | :---: | :--- | :---: |
| `#57` | `12` | `2026_10_01_500000_create_credit_balances_tables` | **APPLIED** |
| `#58` | `12` | `2026_10_01_510000_upgrade_payment_receipts_and_allocations_for_p85` | **APPLIED** |

- Independently verified all PostgreSQL `CHECK` constraints (`chk_ccb_*`, `chk_cble_*`, `chk_pr_*`, `chk_alloc_*`, `chk_je_sources_type`) and all 4 unique / partial unique indexes (`uk_ccb_org_number`, `uk_ccb_org_source_alloc`, `uk_cble_org_idempotency`, `uk_alloc_org_idempotency`) exist and match `PHASE_8_DATA_MODEL.md` Sections `3.8`–`3.10`.
- Confirmed 2 dormant aging indexes (`receivable_allocations.idx_ra_aging_lookup`, `receivables.idx_rcv_aging_issue`) remain in place.
- Confirmed rollback blocker rows: **9** rows in `journal_entry_sources` with `source_type IN ('credit_balance', 'credit_application')` (all in `P85-%` orgs; **0** in Org 1), and **0** rows in `payment_receipts` with `status = 'partially_allocated'`. Forward-only migration policy documented in Section 7.1 of `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md` is sound and necessary.

### 6.2 Isolation of 65 `P85-%` Test Organizations
- **Organizations Table:** Exactly **66** total organizations:
  - `id = 1`: `LP-MAARIF-CLP` (`LP Ma'arif NU PCNU Cilacap`, `is_active = true`)
  - `ids = 2..66`: **65** organizations matching `code LIKE 'P85-%'` (including 1 empty org `id = 28`, `P85-lock-6b07bae1cf451` with `0` users).
  - Other organizations: **0**.
- **Exact Row Count Reconciliation (Live PG vs Section 7.2 Report):** Every single table count matched Section 7.2 of `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md` **exact to the digit**:
  - `organizations`: 65 | `users`: 192 | `accounts`: 256 | `bank_accounts`: 64 | `counterparties`: 64 | `billing_types`: 64 | `fiscal_periods`: 128 | `receivables`: 74 | `invoice_items`: 74 | `receivable_ledger_entries`: 136 | `payment_receipts`: 68 | `receivable_allocations`: 57 | `counterparty_credit_balances`: 24 | `credit_balance_ledger_entries`: 33 | `business_transactions`: 4 | `journal_entries`: 141 | `journal_lines`: 302 | `journal_entry_sources`: 131 | `audit_logs`: 864.
  - Non-`organization_id` pivot/auth tables referencing `P85-%` users (`model_has_roles`, `model_has_permissions`, `personal_access_tokens`): **0** rows each.
  - Cross-org references from Org 1 to `P85-%` entities (`journal_entries.created_by/posted_by`, `receivables.counterparty_id`): **0** rows.

### 6.3 Primary Organization `LP-MAARIF-CLP` (`id = 1`) Status
- **P8.5 Credit Balance Tables:** **0** rows in `counterparty_credit_balances`, **0** rows in `credit_balance_ledger_entries`, **0** rows in `receivable_allocations`, **0** rows in `receivable_ledger_entries`, **0** `credit_balance`/`credit_application` rows in `journal_entry_sources`, **0** `partially_allocated` rows in `payment_receipts`.
- **Legacy P8.4 Test Side-Effect (Observed & Confirmed Pre-Existing):** Org 1 (`LP-MAARIF-CLP`) holds **14 `receivables`** (`INV-ALLOC-TEST-*`) and **14 `payment_receipts`** (`REC-UK-1-*`) inserted by prior runs of the **unmodified P8.4** `PostgreSqlPaymentAllocationIntegrationTest` (last timestamps `2026-11-26 08:07:54–55 UTC`, prior to this review). Note that `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md` Section 7.2 mentioned only the 1 receivable per run, omitting the 1 `payment_receipt` (`REC-UK-1-*`) also inserted per run. Zero records were inserted or modified during this audit.

### 6.4 Technical Review of Proposed Section 7.2 Cleanup SQL (NOT EXECUTED)
Audited every statement of the proposed SQL in `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md:122-150` against the complete live PostgreSQL `information_schema` FK graph:
- **Deterministic Targeting:** `SELECT id FROM organizations WHERE code LIKE 'P85-%' AND code <> 'LP-MAARIF-CLP' AND id <> 1` deterministically selects the exact 65 test organizations (`ids 2..66`) and strictly excludes `LP-MAARIF-CLP` (`id = 1`).
- **Referential Integrity Order:** Verified **PASS** for all 19 tables and all `RESTRICT` / `NO ACTION` foreign keys:
  - Bidirectional RESTRICT cycle (`counterparty_credit_balances.source_allocation_id -> receivable_allocations` and `receivable_allocations.credit_balance_id -> counterparty_credit_balances`) is properly broken via `UPDATE counterparty_credit_balances SET source_allocation_id = NULL` prior to deleting `receivable_allocations`.
  - Every child table with `RESTRICT` or `NO ACTION` FKs is deleted before its parent table.
  - Tables with `NO ACTION` FKs to `users` (`attachments.uploaded_by`, `bank_imports.imported_by`) and `fiscal_periods` (`fund_allocations`, `opening_balance_sources`, `reconciliations`) have **0** rows in `P85-%` orgs.
- **Recommended Non-Breaking Hardening Before PO-Authorized Execution:**
  1. Take a verified `pg_dump` backup prior to execution.
  2. Add an explicit pre-step `UPDATE journal_entries SET reversed_entry_id = NULL WHERE organization_id IN (SELECT id FROM tmp_p85_orgs);` before `DELETE FROM journal_entries` (cleanly clears the 10 self-referencing reversal links prior to bulk delete).
  3. Add a transactional safety guard verifying `(SELECT COUNT(*) FROM tmp_p85_orgs) = 65` before executing `DELETE`s, and run a `SELECT` verification inside the same transaction before `COMMIT`.

---

## 7. EXPLICIT LIMITATIONS & UNVERIFIED ITEMS

1. **73 PostgreSQL Integration/Concurrency Tests Not Independently Rerun:** Excluded intentionally to obey strict READ-ONLY database rules (`Do not modify ... database records`), since they write to `maarif_keuangan` (and P8.4's `PostgreSqlPaymentAllocationIntegrationTest` writes into Org 1). Evidence for those 73 tests relies on `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md` plus independent static inspection of the test code and live schema constraints.
2. **Migration `down()` Not Executed:** Prohibited by strict rules; verified statically + empirically against live DB rows (`9` `credit_application` rows in `journal_entry_sources`).
3. **Section 7.2 Cleanup SQL Not Executed:** Prohibited by strict rules; verified statically against live PostgreSQL `pg_constraint` / `information_schema` and exact row counts.
4. **Runtime Load/Contention Testing of Lock-Order Inversion (`M-01`):** Identified statically via code-path lock-order tracing; not stress-tested under concurrent PostgreSQL workers during this read-only review.

---

## 8. CONDITIONS FOR FORMAL ACCEPTANCE (REQUIRED FOR SIGN-OFF)

To convert **CONDITIONAL APPROVE** into full **APPROVE** and authorize Git commit + P8.6 start:

1. **Mandatory Pre-Commit Fix (`H-01`):** Eliminate the cross-tenant unscoped `User::withoutGlobalScopes()` fallback in `PaymentAllocationEngine.php:306-312` and `CreditBalanceService.php:1187-1198` so missing/unresolvable `created_by` fails closed (or strictly scopes by `organization_id` under an explicit PO-approved policy), with a unit test verifying cross-tenant maker fabrication is impossible.
2. **Documentation Hygiene Before Commit (`M-06`):** Either add a clear **SUPERSEDED BY `CR-P8-001` & `P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md`** banner to `docs/phase_8/P8_5_IMPLEMENTATION_REPORT.md` or exclude that pre-remediation draft from the P8.5 commit so no committed document contradicts `CR-P8-001`.
3. **Project Owner Governance Decisions on Medium Items (`M-01`–`M-05`):**
   - Approve whether `M-01` (align `fiscal_periods` `L6` lock after `L4`/`L5`), `M-02` (verify Account `2200` credit amount coverage), and `M-03` (check `amount` on idempotency replay in `allocate()` & `recordFromUnappliedReceipt()`) are fixed in a micro-patch prior to P8.5 commit or tracked as P8.6-prerequisite hardening tickets.
   - Confirm business policy on `M-05` (whether `applyToInvoice()` may implicitly approve an unapproved credit balance when executed by a distinct Checker, and whether `reverseUnappliedCredit()` requires an HTTP API endpoint in P8.5 or P8.6+).
   - Confirm tracking of `M-04` (removing remaining `(float)` casts in P8.1–P8.4 upstream DTOs/services).
4. **Separate PO Authorization for Database Cleanup & Test DB Isolation:**
   - Explicitly authorize execution of the hardened Section 7.2 cleanup SQL (with `pg_dump` backup) for the 65 `P85-%` test organizations (and separately decide disposition of the 14 legacy P8.4 test rows in Org 1).
   - Authorize creation of a dedicated `maarif_keuangan_test` PostgreSQL database so all 12 `PostgreSql*` test suites stop targeting `maarif_keuangan`, followed by an independent post-patch green run of all **560/560** tests.

---

**HARD STOP:** Strictly read-only review complete. No source code, existing documentation, tests, migrations, Git commits, pushes, cleanups, rollbacks, P8.6, or P8.7 work has been performed. Awaiting explicit Project Owner authorization.
