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
