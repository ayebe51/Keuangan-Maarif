> [!WARNING]
> **SUPERSEDED HISTORICAL DRAFT (`CR-P8-001` — 26 November 2026)**  
> Dokumen ini adalah laporan draf **pra-remediasi** sebelum keputusan Project Owner (`Opsi A — Selective Trim, A1 — Conditional Ratification`, Change Record `CR-P8-001`).  
> Deliverable **AR Aging** dan **Subledger-to-GL Reconciliation** (beserta 4 endpoint laporannya) telah dipindahkan/dikarantina kembali ke **Subfase P8.7** (`backend/_deferred_p8_7/`).  
> **Sumber kebenaran resmi P8.5 adalah:**
> - [P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md](P8_5_REMEDIATION_AND_ACCEPTANCE_REPORT.md)
> - [P8_5_FINAL_ACCEPTANCE_REVIEW.md](P8_5_FINAL_ACCEPTANCE_REVIEW.md)
> - [P8_5_FINAL_ACCEPTANCE_EXECUTIVE_SUMMARY.md](P8_5_FINAL_ACCEPTANCE_EXECUTIVE_SUMMARY.md)

# PHASE 8 — SUBPHASE P8.5 IMPLEMENTATION REPORT (SUPERSEDED PRE-REMEDIATION DRAFT)
## PARTIAL PAYMENTS, OVERPAYMENTS, CREDIT BALANCES & AR AGING

**Project:** Sistem Keuangan LP Ma’arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Branch:** `main`  
**Baseline Commit:** `4de9fa6` (`docs(phase_8): document P8.4 payment receipt and allocation implementation report`)  
**Subphase:** P8.5 — Partial Payments, Overpayments, Credit Balances & AR Aging  
**Verdict:** **PASS**  
**Execution Environment:** Windows PowerShell / PHP 8.3.29 / Laravel 13.25.0 / PostgreSQL 16.11 (`maarif_keuangan`)  
**Previous Baseline (Verified Live):** 517 tests passed, 1,832 assertions (166.39s)  
**P8.5 Tests Added:** 41 tests passed, 269 assertions (0 failed, 0 errors, 0 skipped, 0 risky)  
**Full Regression (Phase 7 + P8.0–P8.5):** **558 tests passed, 2,101 assertions (138.13s, 100% PASS)**

---

## 1. EXECUTIVE SUMMARY

Subphase **P8.5 (Partial Payments, Overpayments, Credit Balances & AR Aging)** has been implemented, integrated with P8.4 and the Phase 7 Single Accounting Core, and verified against live **PostgreSQL 16.11** and the full regression suite without breaking any existing Phase 7 or P8.0–P8.4 contracts.

Key deliverables achieved:
- **Partial Payment Engine:** Multiple receipts per invoice, single receipt split across multiple invoices, deterministic invoice state transitions (`issued -> partially_paid -> paid`), accurate payment receipt available-balance tracking (`partially_allocated -> allocated`), and partial allocation reversal consistency.
- **Overpayment Handling & Protection:** Caps receivable settlement at `outstanding_amount` (never negative), isolates excess cash into Liability Account `2200` (Unapplied Cash / Titipan Kas) via balanced compound journal entries under Condition A (`Dr 1120 / Cr 1210 / Cr 2200`) and zero-Bank-debit reclassification under Condition B (`Dr 2200 / Cr 1210`).
- **Append-Only Credit Balance Ledger:** Introduces `counterparty_credit_balances` and immutable append-only `credit_balance_ledger_entries` with explicit domain separation between `unapplied_cash_amount`, `overpayment_credit_amount`, `unapplied_credit_amount`, `available_credit_balance`, and `refundable_balance` (refund execution deferred).
- **Unapplied Payment Resolution:** Extends P8.4 review queues and Phase 7 `UnappliedCashHandler` integration with explicit human-verified resolution (`UnappliedPaymentResolutionService`) — no auto-guessing by payer name, zero duplicate `BankTransaction`, zero second Bank debit, and zero premature revenue recognition.
- **AR Aging Engine & Historical As-Of Calculation:** Pure read-only analytical service (`ReceivableAgingService`) reconstructing point-in-time outstanding receivables strictly from append-only `receivable_ledger_entries` across 5 non-overlapping buckets (`Not Yet Due`, `1–30 Days`, `31–60 Days`, `61–90 Days`, `More Than 90 Days`) with dimensional breakdowns by counterparty, billing type, and billing period.
- **Subledger-to-GL Reconciliation:** Read-only reconciliation engine (`SubledgerGlReconciliationService`) verifying `GL 1210 == Subledger Outstanding` (`variance = 0.00`) and separating Account `2200` subledger attribution from non-customer Phase 7 liability components.

---

## 2. APPROVED P8.5 SCOPE

### In-Scope Delivered
1. Partial payment allocation (1:N and N:1) without breaking P8.4 exact settlement defaults.
2. Payment allocation history per invoice and per payment receipt.
3. Deterministic outstanding balance and invoice status recalculation.
4. Overpayment identification, negative-receivable protection, and atomic liability booking to Account `2200`.
5. Append-only credit balance tracking (`counterparty_credit_balances` + `credit_balance_ledger_entries`).
6. Authorized credit balance application to eligible invoices of the same counterparty (`Dr 2200 / Cr 1210`) with Maker-Checker and RBAC.
7. Unapplied payment review and explicit resolution integration with P8.4 and Phase 7.
8. Receivable aging summary, detail, counterparty balance, and historical as-of reconstruction.
9. Subledger-to-GL reconciliation (Accounts `1210` and `2200`).

### Explicit Out-of-Scope Respected (Hard Stop)
- **P8.6 (Not Implemented):** Automated bank statement matching engine (`auto-match`), `AutoPostEligibilityPolicy` unlock for `RECEIVABLE_PAYMENT`, and bank reconciliation dispute workflow.
- **P8.7+ (Not Implemented):** Debt waivers (`receivable_waivers`), Phase 11 financial statements, frontend UI.
- **Refund Execution (Deferred):** No outbound cash refund API or bank transfer refund execution was implemented; `refundable_balance` is tracked structurally as `0.00` with status `DEFERRED_OUT_OF_SCOPE_P85`.
- **No Git Commit / Push / Production Deployment:** All changes remain uncommitted in the local workspace for Project Owner review.

---

## 3. REPOSITORY BASELINE

Baseline verification executed prior to any code changes:

```powershell
git status --short          # Clean working tree (no uncommitted changes)
git branch --show-current   # main
git log -1 --oneline        # 4de9fa6 docs(phase_8): document P8.4 payment receipt and allocation implementation report
php -v                      # PHP 8.3.29 (cli) (ZTS Visual C++ 2019 x64)
php artisan --version       # Laravel Framework 13.25.0
SELECT version()            # PostgreSQL 16.11, compiled by Visual C++ build 1944, 64-bit
```

Pre-implementation baseline regression executed live (`php artisan test`):
- **Result:** `517 passed (1,832 assertions)`, `0 failed`, `0 errors`, `duration: 166.39s`.

---

## 4. P8.4 INTEGRATION VERIFICATION

All P8.4 contracts were preserved with 100% backward compatibility:
- `PaymentAllocationEngine::allocate()` retains strict P8.4 exact-settlement behavior when called without `allocationAmount`, `allowPartial`, or `allowOverpayment` — mismatches continue routing receipts to `REQUIRES_REVIEW` with `AMOUNT_MISMATCH`.
- Existing P8.3 & P8.4 test suites (`InvoiceServiceTest`, `ReceivableSubledgerServiceTest`, `PaymentReceiptServiceTest`, `PaymentAllocationEngineTest`, `PaymentReceiptApiTest`, `PaymentAllocationApiTest`, `PostgreSqlPaymentAllocationIntegrationTest`) verified passing **58/58 tests (206 assertions)** after P8.5 changes.
- Existing `POST /api/v1/receivable-allocations` remains unchanged for exact requests while optionally accepting `amount`, `allow_partial`, `allow_overpayment`, and `Idempotency-Key`.

---

## 5. PARTIAL PAYMENT ARCHITECTURE

- **Eligible Invoice States:** `issued`, `partially_paid`, `overdue`, and legacy `outstanding` with strictly positive `outstanding_amount > 0.00`. Draft, pending approval, approved, paid, cancelled, and reversed invoices are rejected (`InvoiceNotEligibleForPaymentException`).
- **Deterministic Transitions:**
  - `issued` + partial allocation (`0 < paid < original`) → `partially_paid`
  - `partially_paid` + subsequent partial allocation (`paid < original`) → `partially_paid`
  - `partially_paid` + final allocation (`paid == original`, `outstanding == 0.00`) → `paid`
  - Reversal of an allocation on a `paid` invoice with other active allocations → `partially_paid`; reversal leaving `paid == 0.00` → `issued`.
- **Receipt Conservation:** `payment_receipts` tracks `allocated_amount`, `overpayment_amount`, and `unallocated_amount` (backed by PostgreSQL `CHECK` constraints `allocated_amount >= 0.00`, `overpayment_amount >= 0.00`, `allocated_amount + overpayment_amount <= amount`). Status transitions deterministically from `received`/`identified` → `partially_allocated` → `allocated`.
- **Example Calculation Verified in `PartialPaymentAndOverpaymentTest`:**
  - Invoice: `Rp 10.000.000,00` (`issued`)
  - Payment 1: `Rp 4.000.000,00` → `paid_amount = Rp 4.000.000,00`, `outstanding_amount = Rp 6.000.000,00` (`partially_paid`)
  - Payment 2: `Rp 3.000.000,00` → `paid_amount = Rp 7.000.000,00`, `outstanding_amount = Rp 3.000.000,00` (`partially_paid`)
  - Payment 3: `Rp 3.000.000,00` → `paid_amount = Rp 10.000.000,00`, `outstanding_amount = Rp 0,00` (`paid`)

---

## 6. PAYMENT ALLOCATION LIFECYCLE

Every allocation executes atomically inside `DB::transaction()`:
1. Acquire pessimistic row locks in canonical deadlock-free order (`payment_receipts` → `receivables` → `counterparty_credit_balances` → `receivable_allocations` → `fiscal_periods`).
2. Verify active user, active organization, tenant isolation, and `Idempotency-Key` replay safety.
3. Enforce Maker-Checker (`receipt.created_by !== actor.id`).
4. Validate invoice eligibility, counterparty match, currency (`IDR`), and open fiscal period (`ensureDateInOpenPeriod(..., lockForUpdate: true)`).
5. Compute capped `allocatedAmount` and `overpaymentAmount` using `Money` (BCMath scale 2, zero floats).
6. Post balanced GL journal via Phase 7 `JournalPostingService::createDraft()` + `post()` and record `journal_entry_sources`.
7. Insert `receivable_allocations` record with collision-safe sequential `ALLOC/{org}/{YYYY}/{MM}/{seq:04d}`.
8. Append immutable credit entry to `receivable_ledger_entries`.
9. Update cached `receivables` and `payment_receipts` balances and statuses.
10. If `overpaymentAmount > 0.00`, atomically create `CounterpartyCreditBalance` and append `OVERPAYMENT_CREATED` entry to `credit_balance_ledger_entries`.
11. Record immutable forensic audit log via `AuditService::log()`.

---

## 7. OVERPAYMENT HANDLING

Example verified in unit, API, and PostgreSQL integration tests:
- Invoice outstanding: `Rp 5.000.000,00`
- Payment receipt: `Rp 6.500.000,00`
- **Outcome:**
  - `receivable_allocations.amount = 5000000.00`, `overpayment_amount = 1500000.00`
  - `receivables.outstanding_amount = 0.00`, `status = paid` (NEVER negative)
  - `counterparty_credit_balances`: `credit_type = overpayment_credit`, `original_amount = 1500000.00`, `available_amount = 1500000.00`, `status = available`
  - Excess is **never** automatically recognized as revenue and **never** automatically applied to future invoices.

### Explicit Domain Separation (`getCounterpartyCreditSummary`)
- `unapplied_cash_amount`: Sum of `unallocated_amount` on open/review `PaymentReceipt`s without confirmed allocation.
- `overpayment_credit_amount`: Available balance of `CounterpartyCreditBalance` with `credit_type = overpayment_credit`.
- `unapplied_credit_amount`: Available balance of `CounterpartyCreditBalance` with `credit_type = unapplied_credit`.
- `available_credit_balance`: Total authorized available balance across active `CounterpartyCreditBalance` records.
- `refundable_balance`: Policy-gated refundable portion (currently `0.00`; refund execution deferred).

---

## 8. CREDIT BALANCE ARCHITECTURE

Two dedicated tables implement an auditable credit balance subledger without conflicting with `receivable_ledger_entries` (which remains strictly for receivable asset `1210` movements):
- **`counterparty_credit_balances`:** Header and cached projection per credit source (`credit_number = CRD/LPM/{org}/{YYYY}/{MM}/{seq:04d}`), linking `organization_id`, `counterparty_id`, `source_payment_receipt_id`, `source_bank_transaction_id`, `source_business_transaction_id`, `source_receivable_id`, `source_allocation_id`, and `source_journal_entry_id`.
- **`credit_balance_ledger_entries`:** Strictly append-only immutable ledger (`OVERPAYMENT_CREATED`, `UNAPPLIED_CREDIT_CREATED`, `CREDIT_APPLIED`, `CREDIT_APPLICATION_REVERSED`, `CREDIT_REVERSED`). Model-level `updating`/`deleting` hooks throw `ImmutableLedgerException`, and PostgreSQL `CHECK` constraints enforce `chk_cble_exactly_one_side` and `chk_cble_running_balance_non_negative`.
- **Reversal Safety:** Reversing an originating overpayment allocation automatically reverses its credit balance ONLY if `applied_amount == 0.00`; if the credit was already applied to another invoice, the source reversal is blocked until the downstream credit application is reversed first.

---

## 9. UNAPPLIED PAYMENT INTEGRATION

`UnappliedPaymentResolutionService` bridges P8.4 `PaymentReceipt` review queues with Phase 7 `UnappliedCashHandler`:
- Preserves original `PaymentReceipt`, `BankTransaction`, and posted Phase 7 `BusinessTransaction` records without duplication.
- Requires explicit human-verified `counterparty_id` (validated as active `Counterparty::ROLE_SCHOOL`) and either explicit `invoice_id` or explicit `park_as_credit = true`.
- Never guesses invoice matches by payer name and never bypasses tenant isolation, Maker-Checker, or period lock checks.

---

## 10. ACCOUNTING TREATMENT

All postings flow exclusively through Phase 7 **Single Accounting Core** (`JournalPostingService`):

| Scenario | Condition | Debit | Credit | Bank Re-Debit? | P&L Impact |
| :--- | :--- | :--- | :--- | :---: | :---: |
| **Partial / Full Payment** | Condition A (Not yet in GL) | `1120` Bank (`allocated`) | `1210` Piutang (`allocated`) | No | `0.00` (Neutral) |
| **Partial / Full Payment** | Condition B (Already in GL 2200) | `2200` Unapplied Cash (`allocated`) | `1210` Piutang (`allocated`) | **ZERO** | `0.00` (Neutral) |
| **Overpayment Settlement** | Condition A (Not yet in GL) | `1120` Bank (`allocated + excess`) | `1210` Piutang (`allocated`)<br>`2200` Unapplied Cash (`excess`) | No (Single Bank Dr) | `0.00` (Neutral) |
| **Overpayment Settlement** | Condition B (Already in GL 2200) | `2200` Unapplied Cash (`allocated`) | `1210` Piutang (`allocated`)<br>*(excess stays in `2200`)* | **ZERO** | `0.00` (Neutral) |
| **Credit Balance Application** | From Account 2200 Credit | `2200` Unapplied Cash (`applied`) | `1210` Piutang (`applied`) | **ZERO** | `0.00` (Neutral) |
| **Allocation Reversal** | Any Posted Allocation | Mirror via `JournalPostingService::reverse()` | Mirror via `JournalPostingService::reverse()` | N/A | `0.00` (Neutral) |

**AD-01 Verification:** Revenue (`4100`) is recognized solely upon P8.3 invoice issuance; zero revenue lines are generated by any P8.5 payment, overpayment, or credit application journal.

---

## 11. RECEIVABLE LEDGER BEHAVIOR

- `receivable_ledger_entries` is strictly append-only; `ReceivableLedgerEntry::booted()` rejects `updating` and `deleting` with `ImmutableLedgerException`.
- Partial allocations append `PAYMENT_ALLOCATED` credit entries on `allocation_date`.
- Allocation reversals append `REVERSAL` debit entries on `reversal_date` (upgraded from P8.4 `now()` to preserve chronological point-in-time accuracy).
- Invoice cancellations append `CANCELLATION` credit entries on `cancellation_date`.
- `ReceivableSubledgerService::reconstructOutstandingBalance($invoice, $asOfDate)` computes `MAX(0, SUM(debit) - SUM(credit))` up to `$asOfDate`.

---

## 12. AR AGING METHODOLOGY

`ReceivableAgingService` is a pure read-only analytical engine (creates zero journal entries):
- **Formula:**
  $$\text{Outstanding}(\text{invoice}, \text{asOfDate}) = \sum_{\text{date} \le \text{asOfDate}} \text{debit\_amount} - \sum_{\text{date} \le \text{asOfDate}} \text{credit\_amount}$$
- **Inclusion Rules:** Only invoices with an `INVOICE_ISSUED` ledger entry on or before `asOfDate` and reconstructed `Outstanding > 0.00`. Drafts, unissued invoices, fully paid invoices, and cancelled invoices are excluded. Overpayments never cause negative aging.
- **Non-Overlapping Buckets (`AgingBucket`, timezone `Asia/Jakarta`):**
  - `not_yet_due`: `days_overdue <= 0` (`as_of_date <= due_date`)
  - `days_1_30`: `1 <= days_overdue <= 30`
  - `days_31_60`: `31 <= days_overdue <= 60`
  - `days_61_90`: `61 <= days_overdue <= 90`
  - `days_over_90`: `days_overdue > 90`
- **Dimensions:** `organization_id` (mandatory tenant scope), `counterparty_id`, `billing_type_id`, `billing_period`, `due_date_from`/`due_date_to`, `aging_bucket`.
- **Aggregation Integrity:** `summary.total_outstanding === sum(all 5 buckets)` (`variance = 0.00`) and equals the sum of all detail invoice rows.

---

## 13. HISTORICAL AS-OF CALCULATION

Historical aging queries reconstruct state exclusively from `receivable_ledger_entries.entry_date <= as_of_date` rather than reading current `receivables.outstanding_amount` or current `status`.

Verified chronological test scenario (`ReceivableAgingAndReconciliationTest::test_historical_as_of_aging_reconstructs_past_point_in_time_accurately`):
- Invoice `Rp 10.000.000` issued `2026-03-01` (due `2026-03-10`).
- Partial payment `Rp 4.000.000` on `2026-03-15`; final payment `Rp 6.000.000` on `2026-03-25` (current status = `paid`).
  - `as_of_date = 2026-03-05`: `Rp 10.000.000` (`not_yet_due`).
  - `as_of_date = 2026-03-20`: `Rp 6.000.000` (`days_1_30`).
  - `as_of_date = 2026-03-31`: `Rp 0,00` (excluded).
- After reversing the `Rp 4.000.000` allocation on `2026-03-28`:
  - `as_of_date = 2026-03-26`: still `Rp 0,00`.
  - `as_of_date = 2026-03-29`: `Rp 4.000.000` (`days_1_30`).

---

## 14. SUBLEDGER-TO-GL RECONCILIATION

`SubledgerGlReconciliationService::reconcile()` verifies:
1. **Account `1210` (Piutang Madrasah):**
   - `GL 1210 Balance = SUM(debit) - SUM(credit)` across `journal_entries.status IN ('posted', 'reversed')` (since reversals post separate mirrored entries).
   - `Subledger Total = SUM(debit_amount) - SUM(credit_amount)` across `receivable_ledger_entries`.
   - `Cached Invoice Total = SUM(receivables.outstanding_amount)` for active invoices.
   - `Discrepancy = GL 1210 Balance - Subledger Total` (must equal `0.00`).
2. **Account `2200` (Unapplied Cash / Titipan Kas) Attribution:**
   - `GL 2200 Balance = SUM(credit) - SUM(debit)` across `journal_entries.status IN ('posted', 'reversed')`.
   - `Attributed Credit Balance Subledger = SUM(credit_amount) - SUM(debit_amount)` across `credit_balance_ledger_entries`.
   - `Attributed Unapplied Receipts in GL = SUM(unallocated_amount)` of open `PaymentReceipt`s whose source `BusinessTransaction` is posted in GL 2200.
   - `Other GL 2200 Components = GL 2200 Balance - Attributed Credit Balances - Attributed Unapplied Receipts` (explicitly preserving non-customer Phase 7 liability items without claiming all of 2200 as customer credit!).
3. **Exception Reporting:** Discrepancies never trigger automatic balance mutation; structured exceptions (`SUBLEDGER_GL_1210_VARIANCE`, `INVOICE_CACHE_SUBLEDGER_MISMATCH`, `CREDIT_CACHE_LEDGER_MISMATCH`, `CREDIT_BALANCE_EXCEEDS_GL_2200`) are returned and logged via `SUBLEDGER_GL_DISCREPANCY_DETECTED`.

---

## 15. MAKER-CHECKER AND RBAC

- **Maker-Checker (Server-Side Enforced):**
  - Payment allocation: `receipt.created_by === actor.id` rejected with `PaymentReceiptSelfApprovalException` (403).
  - Credit balance application: `credit.created_by === actor.id` rejected with `CreditBalanceSelfApplicationException` (403).
  - Journal posting: Phase 7 `JournalPostingService::post()` enforces `draft.created_by !== poster.id`.
- **RBAC Enforcement:**
  - Partial / Overpayment allocation: requires `receivable.allocate`, `journal.approve`, or `journal.post` (blocks `REPORT_VIEWER`, `AUDITOR`, `RECONCILER`).
  - Credit balance application & unapplied resolution: requires `journal.approve` or `journal.post` (blocks `ACCOUNTING_OPERATOR`, `REPORT_VIEWER`, `AUDITOR`).
  - Allocation reversal: requires `journal.reverse` or `journal.approve` (blocks `ACCOUNTING_OPERATOR`, `REPORT_VIEWER`, `AUDITOR`).
  - Aging reports: requires `receivable.view`, `report.view`, or `audit.view`.
  - Reconciliation report: requires `audit.view`, `report.view`, or `reconciliation.view`.
- **Actor & Organization Guard:** Server-side `$request->user()` is always authoritative; inactive users and inactive organizations throw `InactiveActorException` (403).

---

## 16. TENANT ISOLATION

- Every new table (`counterparty_credit_balances`, `credit_balance_ledger_entries`), query, service, and controller enforces `organization_id` matching `TenantContext::getTenantId()`.
- Cross-tenant allocation or credit application throws `CrossTenantPaymentAllocationException` / `CrossTenantViolationException` (403).
- Cross-tenant aging/balance lookup returns empty tenant-scoped results or 404 for foreign counterparty/invoice/receipt IDs.

---

## 17. PERIOD LOCK

- All P8.5 mutations (`PaymentAllocationEngine::allocate`, `reverse`, `CreditBalanceService::recordFromUnappliedReceipt`, `applyToInvoice`) enforce `FiscalPeriodService::ensureDateInOpenPeriod($date, $orgId, lockForUpdate: true)`.
- Attempting allocation or credit application in a closed fiscal period throws `ClosedFiscalPeriodException` (HTTP `409 Conflict`).

---

## 18. IDEMPOTENCY AND CONCURRENCY

- **Idempotency:** `Idempotency-Key` header is persisted on `receivable_allocations.idempotency_key` (backed by PostgreSQL partial unique index `uk_alloc_org_idempotency`) and `credit_balance_ledger_entries.idempotency_key` (`uk_cble_org_idempotency`). Replaying an identical request returns the original record without duplicate allocations, ledger rows, or GL journals; reusing the same key with mismatched parameters is rejected with HTTP 422.
- **Deterministic Lock Ordering (Deadlock Prevention):**
  1. `payment_receipts` (`FOR UPDATE`)
  2. `receivables` (`FOR UPDATE`)
  3. `counterparty_credit_balances` (`FOR UPDATE`)
  4. `receivable_allocations` (`FOR UPDATE`)
  5. `receivable_ledger_entries` / `credit_balance_ledger_entries` (latest row `FOR UPDATE`)
  6. `fiscal_periods` (`FOR UPDATE`)
- **Collision-Safe Numbering:** Both `ALLOC/...` and `CRD/LPM/...` use `ORDER BY ... DESC FOR UPDATE` within transaction boundaries.
- **PostgreSQL 16.11 Verification:** Independently proven using separate raw PDO connections (`FOR UPDATE` vs `FOR UPDATE NOWAIT` returning PostgreSQL `55P03` lock contention).

---

## 19. API ENDPOINT INVENTORY

All endpoints live under `/api/v1` with `auth:sanctum` + `tenant.require`:

| Method | Route | Permission | Idempotency | Audit Event |
| :--- | :--- | :--- | :---: | :--- |
| `POST` | `/api/v1/receivable-allocations` | `receivable.allocate` / `journal.approve` / `journal.post` | `Idempotency-Key` | `PAYMENT_ALLOCATED_TO_INVOICE` |
| `POST` | `/api/v1/receivable-allocations/partial` | `receivable.allocate` / `journal.approve` / `journal.post` | `Idempotency-Key` | `PAYMENT_ALLOCATED_TO_INVOICE` |
| `POST` | `/api/v1/receivable-allocations/overpayment` | `receivable.allocate` / `journal.approve` / `journal.post` | `Idempotency-Key` | `PAYMENT_ALLOCATED_TO_INVOICE`, `CREDIT_BALANCE_CREATED` |
| `POST` | `/api/v1/receivable-allocations/{id}/reverse` | `journal.reverse` / `journal.approve` | Reversal guard | `PAYMENT_ALLOCATION_REVERSED` |
| `GET` | `/api/v1/receivables/{id}/allocations` | `receivable.view` / `report.view` / `audit.view` / `journal.view` | N/A (read) | N/A |
| `GET` | `/api/v1/payment-receipts/{id}/allocations` | `receivable.view` / `report.view` / `audit.view` / `journal.view` | N/A (read) | N/A |
| `GET` | `/api/v1/payment-receipts/unapplied-summary` | `receivable.view` / `report.view` / `audit.view` / `journal.view` | N/A (read) | N/A |
| `POST` | `/api/v1/payment-receipts/{id}/resolve-unapplied` | `journal.approve` / `journal.post` | `Idempotency-Key` | `UNAPPLIED_PAYMENT_REVIEW_RESOLVED` |
| `GET` | `/api/v1/credit-balances` | `receivable.view` / `report.view` / `audit.view` / `journal.view` | N/A (read) | N/A |
| `GET` | `/api/v1/credit-balances/{id}` | `receivable.view` / `report.view` / `audit.view` / `journal.view` | N/A (read) | N/A |
| `POST` | `/api/v1/credit-balances/apply` | `journal.approve` / `journal.post` | `Idempotency-Key` | `CREDIT_BALANCE_APPLIED_TO_INVOICE` |
| `POST` | `/api/v1/unapplied-cash/allocate-to-receivable` | `journal.approve` / `journal.post` | `Idempotency-Key` | `CREDIT_BALANCE_APPLIED_TO_INVOICE` / `UNAPPLIED_PAYMENT_REVIEW_RESOLVED` |
| `GET` | `/api/v1/counterparties/{counterpartyId}/credit-balances` | `receivable.view` / `report.view` / `audit.view` / `journal.view` | N/A (read) | N/A |
| `GET` | `/api/v1/counterparties/{counterpartyId}/receivable-balance` | `receivable.view` / `report.view` / `audit.view` | N/A (read) | N/A |
| `GET` | `/api/v1/reports/receivable-aging` | `receivable.view` / `report.view` / `audit.view` | N/A (read) | N/A |
| `GET` | `/api/v1/reports/receivable-aging/detail` | `receivable.view` / `report.view` / `audit.view` | N/A (read) | N/A |
| `GET` | `/api/v1/reports/subledger-reconciliation` | `audit.view` / `report.view` / `reconciliation.view` | N/A (read) | `SUBLEDGER_GL_DISCREPANCY_DETECTED` (if variance) |

---

## 20. DATABASE MIGRATIONS

Two additive, rollback-safe migrations verified on live PostgreSQL 16.11 (`up` → `rollback --step=2` → `up`):

1. **`backend/database/migrations/2026_10_01_500000_create_credit_balances_tables.php`**
   - Creates `counterparty_credit_balances` (`DECIMAL(18,2)` amounts, `chk_ccb_balance_formula`, `chk_ccb_status`, `chk_ccb_credit_type`, partial unique `uk_ccb_org_source_alloc`).
   - Creates `credit_balance_ledger_entries` (append-only, `chk_cble_exactly_one_side`, `chk_cble_running_balance_non_negative`, `chk_cble_event_type`, partial unique `uk_cble_org_idempotency`).
2. **`backend/database/migrations/2026_10_01_510000_upgrade_payment_receipts_and_allocations_for_p85.php`**
   - Adds `allocated_amount`, `overpayment_amount`, `gl_journal_entry_id` to `payment_receipts` with historical backfill `UPDATE payment_receipts SET allocated_amount = amount - unallocated_amount ...` and expands `chk_pr_status` with `'partially_allocated'`.
   - Adds `overpayment_amount`, `credit_balance_id`, `idempotency_key`, aging indexes, and partial unique `uk_alloc_org_idempotency` to `receivable_allocations`.
   - Adds aging index `idx_rcv_aging_issue` on `receivables`.
   - Expands `chk_je_sources_type` on `journal_entry_sources` to include `'credit_balance'` and `'credit_application'`.

Execution timings on PostgreSQL 16.11:
- Initial migrate: `265.99ms` + `31.59ms`
- Rollback `--step=2`: `31.31ms` + `21.92ms`
- Re-migrate: `151.76ms` + `34.34ms`

---

## 21. FILE INVENTORY

### Modified Files (10)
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

### New Files (30 including this report)
- **Migrations (2):**
  - `backend/database/migrations/2026_10_01_500000_create_credit_balances_tables.php`
  - `backend/database/migrations/2026_10_01_510000_upgrade_payment_receipts_and_allocations_for_p85.php`
- **Enums (4):**
  - `backend/app/Domain/Receivable/Enums/AgingBucket.php`
  - `backend/app/Domain/Receivable/Enums/CreditBalanceStatus.php`
  - `backend/app/Domain/Receivable/Enums/CreditBalanceType.php`
  - `backend/app/Domain/Receivable/Enums/CreditLedgerEventType.php`
- **Exceptions (8):**
  - `backend/app/Domain/Receivable/Exceptions/CreditBalanceNotFoundException.php`
  - `backend/app/Domain/Receivable/Exceptions/CreditBalanceSelfApplicationException.php`
  - `backend/app/Domain/Receivable/Exceptions/ImmutableLedgerException.php`
  - `backend/app/Domain/Receivable/Exceptions/InactiveActorException.php`
  - `backend/app/Domain/Receivable/Exceptions/InsufficientCreditBalanceException.php`
  - `backend/app/Domain/Receivable/Exceptions/InsufficientOutstandingAmountException.php`
  - `backend/app/Domain/Receivable/Exceptions/InsufficientReceiptBalanceException.php`
  - `backend/app/Domain/Receivable/Exceptions/InvalidCreditBalanceUsageException.php`
- **DTOs (2):**
  - `backend/app/Domain/Receivable/DTOs/ApplyCreditBalanceDTO.php`
  - `backend/app/Domain/Receivable/DTOs/ResolveUnappliedPaymentDTO.php`
- **Models (2):**
  - `backend/app/Domain/Receivable/Models/CounterpartyCreditBalance.php`
  - `backend/app/Domain/Receivable/Models/CreditBalanceLedgerEntry.php`
- **Services (4):**
  - `backend/app/Domain/Receivable/Services/CreditBalanceService.php`
  - `backend/app/Domain/Receivable/Services/UnappliedPaymentResolutionService.php`
  - `backend/app/Domain/Receivable/Services/ReceivableAgingService.php`
  - `backend/app/Domain/Receivable/Services/SubledgerGlReconciliationService.php`
- **Controllers (2):**
  - `backend/app/Http/Controllers/Api/CreditBalanceController.php`
  - `backend/app/Http/Controllers/Api/ReceivableAgingController.php`
- **Tests (5):**
  - `backend/tests/Unit/PartialPaymentAndOverpaymentTest.php`
  - `backend/tests/Unit/CreditBalanceServiceTest.php`
  - `backend/tests/Unit/ReceivableAgingAndReconciliationTest.php`
  - `backend/tests/Feature/P85PartialOverpaymentCreditAgingApiTest.php`
  - `backend/tests/Feature/PostgreSqlP85ConcurrencyAndIntegrationTest.php`
- **Report (1):**
  - `docs/phase_8/P8_5_IMPLEMENTATION_REPORT.md`

---

## 22. UNIT TEST RESULTS

| Suite | Passed | Failed | Assertions | Duration |
| :--- | :---: | :---: | :---: | :---: |
| `Tests\Unit\PartialPaymentAndOverpaymentTest` | 10 | 0 | 83 | 3.68s |
| `Tests\Unit\CreditBalanceServiceTest` | 9 | 0 | 41 | 3.78s |
| `Tests\Unit\ReceivableAgingAndReconciliationTest` | 5 | 0 | 45 | 2.33s |
| **Unit Total (P8.5)** | **24** | **0** | **169** | **9.79s** |

---

## 23. FEATURE TEST RESULTS

| Suite | Passed | Failed | Assertions | Duration |
| :--- | :---: | :---: | :---: | :---: |
| `Tests\Feature\P85PartialOverpaymentCreditAgingApiTest` | 5 | 0 | 61 | 2.51s |

Covers partial payment lifecycle & history, idempotent replay, overpayment compound journal & credit balance APIs, Maker-Checker 403, canonical `/api/v1/unapplied-cash/allocate-to-receivable`, unapplied receipt resolution (Condition B zero Bank debit), historical aging summary/detail, counterparty receivable balance, tenant isolation, RBAC 403 enforcement, fiscal period lock 409, and GL reconciliation.

---

## 24. POSTGRESQL INTEGRATION RESULTS

Executed against live **PostgreSQL 16.11** (`maarif_keuangan`):

| Suite | Passed | Failed | Assertions | Duration |
| :--- | :---: | :---: | :---: | :---: |
| `Tests\Feature\PostgreSqlP85ConcurrencyAndIntegrationTest` | 12 | 0 | 39 | 4.58s |

Verified scenarios:
1. Two-sided `FOR UPDATE` row locking across independent PostgreSQL PDO connections (`55P03` contention verified).
2. Concurrent allocation to one invoice preventing over-allocation.
3. Concurrent credit balance usage preventing double spend.
4. Overpayment atomic accounting & PostgreSQL `chk_ccb_balance_formula` constraint.
5. Zero second Bank debit across Condition B unapplied cash overpayment + downstream credit balance application (total Bank 1120 debits verified equal to original single deposit).
6. Append-only ledger immutability + PostgreSQL `chk_cble_exactly_one_side` constraint.
7. Allocation reversal consistency and GL balance restoration.
8. Historical as-of aging reconstruction on PostgreSQL.
9. Fiscal period lock blocking partial allocation (`ClosedFiscalPeriodException`).
10. Cross-tenant allocation isolation (`CrossTenantPaymentAllocationException`).
11. Atomic transaction rollback after GL posting failure (zero partial invoice/receipt/allocation/credit state).
12. PostgreSQL partial unique index enforcement (`uk_alloc_org_idempotency` and `uk_ccb_org_source_alloc`).

---

## 25. FULL REGRESSION RESULTS

Command: `php artisan test` (Phase 7 + P8.0 + P8.1 + P8.2 + P8.3 + P8.4 + P8.5)

```text
Result:     PASSED
Tests:      558 passed, 0 failed, 0 errors, 0 skipped, 0 risky
Assertions: 2,101
Duration:   138.13s
Database:   PostgreSQL 16.11 (live integration & concurrency) + SQLite in-memory (unit/feature)
```

---

## 26. LARAVEL PINT RESULTS

Command: `./vendor/bin/pint --test` across all P8.5 migrations, domain files, controllers, `routes/api.php`, and test suites.
- **Result:** `{"tool":"pint","result":"passed"}` (zero style violations).

---

## 27. GIT STATUS AND DIFF

- **Branch:** `main` (HEAD at `4de9fa6`, zero commits/pushes made).
- **Modified tracked files:** 10 files (`919 insertions(+), 185 deletions(-)`).
- **Untracked new files:** 30 files (2 migrations, 4 enums, 8 exceptions, 2 DTOs, 2 models, 4 services, 2 controllers, 5 test suites, 1 implementation report).

---

## 28. KNOWN LIMITATIONS & OPEN BUSINESS DECISIONS

1. **Open Business Decision — Automatic Credit Carry-Forward Policy:** Credit balances are **never** automatically applied to subsequent invoices in P8.5; application always requires explicit authorized invocation with Maker-Checker and RBAC. Whether automatic carry-forward should ever be allowed remains an Open Business Decision for the Project Owner / Accounting Committee.
2. **Deferred Dependency — Outbound Refund Execution:** `refundable_balance` is modeled structurally (`0.00` default) and isolated from `available_credit_balance`, but cash refund execution/disbursement to school bank accounts is deferred pending explicit refund policy and dual-approval authorization.
3. **P8.6 Dependency — Automated Bank Statement Matching:** Matching bank statement narratives to invoices and enabling `RECEIVABLE_PAYMENT` in `AutoPostEligibilityPolicy` are intentionally deferred to P8.6.
4. **P8.7 Dependency — Debt Waivers & Period-Close Blocker Integration:** `receivable_waivers` and blocking `FiscalPeriodService::closePeriod()` on subledger-to-GL discrepancies are scoped to P8.7.

---

## 29. P8.5 FINAL QUALITY GATE

| Gate | Requirement | Status |
| :--- | :--- | :---: |
| Architecture | Sesuai approved P8.5 scope | **PASS** |
| Partial Payment | Saldo dihitung benar | **PASS** |
| Multiple Receipts | Tidak ada duplicate allocation | **PASS** |
| Overpayment | Tidak menghasilkan negative receivable | **PASS** |
| Credit Balance | Dapat ditelusuri dan aman | **PASS** |
| Unapplied Payment | Tidak ada premature revenue | **PASS** |
| Accounting | Tidak ada duplicate Bank debit | **PASS** |
| Single Accounting Core | Tidak ada second engine | **PASS** |
| Subledger | Append-only | **PASS** |
| AR Aging | Akurat dan historical | **PASS** |
| GL Reconciliation | Saldo konsisten | **PASS** |
| Maker-Checker | Server-side enforced | **PASS** |
| Tenant Isolation | No cross-tenant access | **PASS** |
| Period Lock | Tidak dapat dilewati | **PASS** |
| Idempotency | Tidak ada duplicate payment | **PASS** |
| Concurrency | PostgreSQL verified | **PASS** |
| Audit | Seluruh operasi dapat ditelusuri | **PASS** |
| Regression | P7 dan P8.0–P8.4 tetap lulus | **PASS** |
| Code Quality | Laravel Pint lulus | **PASS** |
| Documentation | Evidence-based report lengkap | **PASS** |

**FINAL VERDICT:** **PASS**

---

## 30. P8.6 READINESS & AUTHORIZATION REQUEST

Subphase **P8.5** is complete, verified on live PostgreSQL 16.11, and backed by **558/558 passing regression tests (2,101 assertions)** and passing Laravel Pint checks. All P8.6+ capabilities remain untouched per the hard stop directive.

We respectfully submit this report and request formal Project Owner Authorization to proceed to:
**Phase 8, Subphase P8.6 — Bank Transaction Matching & Receivable Reconciliation.**
