# P8.5 — FINAL ACCEPTANCE REVIEW: EXECUTIVE SUMMARY

**Project:** Sistem Keuangan LP Ma’arif NU PCNU Cilacap  
**Repository / Branch / HEAD:** `ayebe51/Keuangan-Maarif` | `main` @ `4de9fa6b4f279679eadb319614b04155deb1a0ac`  
**Review Date:** 26 November 2026  
**Governance Basis:** `CR-P8-001` (Opsi A — Selective Trim, A1 — Conditional Ratification)  
**Detailed Technical Report:** [P8_5_FINAL_ACCEPTANCE_REVIEW.md](P8_5_FINAL_ACCEPTANCE_REVIEW.md)

---

## 1. FINAL VERDICT

> ### **CONDITIONAL APPROVE — acceptance requires specified conditions.**

P8.5 remediation under **Opsi A / A1** has successfully resolved all **CRITICAL** defects from the prior compliance audit, cleanly isolated all P8.7 deliverables, preserved historical P8.0–P8.4 reports untouched, and passed all independently executable read-only verification checks (**487/487** non-PostgreSQL regression tests, **53/53** targeted SQLite P8.4/P8.5 tests, **4/4** deferred P8.7 routes returning `404`, and **Laravel Pint PASS**).

However, **1 HIGH** security/multi-tenant finding (`H-01`), **6 MEDIUM** integrity/concurrency/governance findings (`M-01`–`M-06`), and unexecuted database cleanup / dedicated test-DB isolation prevent unconditional `APPROVE` until the specified conditions below are satisfied or formally dispositioned by the Project Owner.

---

## 2. VERIFICATION SCORECARD

| Audit Dimension | Result | Summary of Independent Evidence |
| :--- | :---: | :--- |
| **1. Git & Repository Integrity** | **PASS (with 1 doc hygiene note)** | Exact HEAD `4de9fa6`; 13 tracked modified files (`+1,083/-190`), 0 unrelated/P8.6 edits; all P8.0–P8.4 historical reports untouched. Pre-remediation `P8_5_IMPLEMENTATION_REPORT.md` remains untracked without a supersession banner (`M-06`). |
| **2. Architecture & Governance (`CR-P8-001`, DEC-002)** | **CONDITIONAL PASS** | `CR-P8-001` and `PHASE_8_DATA_MODEL.md` Sections `3.8–3.10` accurately align with code; P8.7 quarantined in `backend/_deferred_p8_7/` (zero autoload, zero routes, `404` verified); `credit_balance_ledger_entries` enforced as single source of truth; self-approval & SuperAdmin bypass removed on P8.5 paths. **1 HIGH** finding: unscoped cross-tenant `User::withoutGlobalScopes()` fallback in `resolveJournalMaker()` if `created_by` is null/deleted (`H-01`). |
| **3. Financial Integrity** | **CONDITIONAL PASS** | Zero `(float)` casts in P8.5 code; `UnappliedCashGlVerifier` blocks non-`2200` and unverified `posted` flags; zero duplicate Bank debit; accurate historical as-of `2200` reconstruction; symmetric `reverseUnappliedCredit()` implemented. Residual **MEDIUM** items: `L6`/`L4` lock-order inversion (`M-01`), Account `2200` credit-amount coverage check (`M-02`), idempotency amount-mismatch checks (`M-03`), upstream P8.1–P8.4 `(float)` casts (`M-04`), and service-only `reverseUnappliedCredit()` / implicit approval nuance (`M-05`). |
| **4. Test Evidence** | **VERIFIED (WITH READ-ONLY SCOPE SPLIT)** | **Independently rerun:** 487/487 SQLite regression tests (1,748 assertions), 53/53 targeted P8.4/P8.5 SQLite tests, 4/4 P8.7 `404` routes, Pint PASS, 560 total tests discovered. **Verified via report/code only (not rerun in READ-ONLY mode):** 73 live PostgreSQL tests (incl. 13 P8.5 PG concurrency tests). |
| **5. Database Safety (`maarif_keuangan`)** | **PASS (CLEANUP PENDING PO)** | Read-only PostgreSQL 16.11 audit verified Batch 12 (`#57`, `#58`), all CHECK/partial unique constraints, exactly **65 `P85-%` test orgs** isolated (`OTHER = 0`, exact row counts match Section 7.2), and **0** P8.5 credit rows in `LP-MAARIF-CLP` (`id = 1`). Proposed Section 7.2 cleanup SQL verified deterministic and referentially sound (3 minor hardening recommendations noted). Org 1 holds 14 legacy P8.4 test receivables & 14 receipts from unmodified P8.4 PG tests. |

---

## 3. FINDINGS SUMMARY BY SEVERITY

| Severity | Count | Key Items |
| :--- | :---: | :--- |
| **CRITICAL** | **0** | None. |
| **HIGH** | **1** | **`H-01`:** Cross-tenant unscoped `User::withoutGlobalScopes()` fallback in `PaymentAllocationEngine.php:306-312` & `CreditBalanceService.php:1187-1198` when `created_by` is `NULL`/deleted (risk of fabricating cross-tenant `journal_entries.created_by` and bypassing Maker-Checker). |
| **MEDIUM** | **6** | **`M-01`:** `L6` (`fiscal_periods`) vs `L4` (`receivable_allocations`) lock-order inversion between `allocate()`/`applyToInvoice()` and `reverse()`.<br>**`M-02`:** `UnappliedCashGlVerifier` checks `credit > 0.00` on `2200`, not amount coverage vs `receipt.amount`.<br>**`M-03`:** `Idempotency-Key` replay in `allocate()` and `recordFromUnappliedReceipt()` omits amount-mismatch validation.<br>**`M-04`:** Pre-existing `(float)` casts remain in upstream P8.1–P8.4 DTOs/services (`RegisterPaymentReceiptDTO`, `PaymentReceiptService`, `InvoiceService`, `TariffService`).<br>**`M-05`:** `reverseUnappliedCredit()` has no HTTP API/RBAC route; `applyToInvoice()` implicitly approves unapproved credits when run by a distinct Checker; reversal paths lack self-reversal check.<br>**`M-06`:** Untracked pre-remediation `P8_5_IMPLEMENTATION_REPORT.md` conflicts with `CR-P8-001`; 65 `P85-%` test orgs remain in `maarif_keuangan` and PG tests share the primary DB. |
| **LOW** | **4** | **`L-01`:** 2 dormant P8.7 aging indexes in applied migration `#58`.<br>**`L-02`:** Append-only ledger immutability enforced at Eloquent hook only (no PG trigger).<br>**`L-03`:** 1:N allocation is sequential per-request only (no batch array endpoint).<br>**`L-04`:** Minor `DRAFT` header labels in roadmap/data-model docs & cached read projection in summary. |

---

## 4. OUTSTANDING DECISIONS FOR PROJECT OWNER

1. **Pre-Commit Micro-Remediation Scope:**
   - **Required (`H-01` & `M-06`):** Authorize a focused micro-patch to fail-close `resolveJournalMaker()` (removing cross-tenant fallback) and either supersede/archive or omit `P8_5_IMPLEMENTATION_REPORT.md` from the commit.
   - **Decide Timing for `M-01`, `M-02`, `M-03`:** Fix alongside `H-01` before P8.5 commit *(Recommended — low effort, eliminates lock inversion, partial-2200 edge case, and idempotency drift)*, OR log as P8.6-entry hardening tickets.
2. **Credit Approval & Reversal Governance (`M-05`):**
   - Confirm whether `applyToInvoice()` may continue implicitly populating `approved_by` when called by a distinct Checker (`created_by !== actor->id`), or whether explicit prior `POST /api/v1/credit-balances/{id}/approve` must be mandatory before `applyToInvoice()`.
   - Confirm whether `reverseUnappliedCredit()` should remain service-only in P8.5 or receive a dedicated RBAC-gated API endpoint (`POST /api/v1/credit-balances/{id}/reverse`).
3. **Database Cleanup Authorization (`maarif_keuangan`):**
   - Authorize execution of the hardened Section 7.2 cleanup SQL (with pre-backup `pg_dump`, self-FK `reversed_entry_id = NULL` pre-step, and `COUNT = 65` guard) to remove the 65 `P85-%` test organizations.
   - Decide whether to separately clean the 14 legacy P8.4 test rows (`INV-ALLOC-TEST-*` / `REC-UK-1-*`) inside `LP-MAARIF-CLP` (`id = 1`).
4. **Dedicated PostgreSQL Test Database:**
   - Authorize provisioning `maarif_keuangan_test` and repointing all 12 `PostgreSql*` test suites away from `maarif_keuangan` before starting P8.6.

---

## 5. RECOMMENDED NEXT STEPS (IN ORDER)

1. **Project Owner Approval of Conditions:** Confirm disposition of `H-01`, `M-01`–`M-06`, and DB cleanup scope.
2. **Targeted Pre-Commit Micro-Patch:** Apply `H-01` fix (and approved `M-01`–`M-03` / doc banner fixes), add regression tests for cross-tenant maker rejection, and keep `backend/_deferred_p8_7/` excluded from active namespaces.
3. **Database Hygiene & Isolated PG Verification:** Provision `maarif_keuangan_test` (or take `pg_dump` backup + execute approved Section 7.2 cleanup on `maarif_keuangan`), then independently run the full **560+ test suite** (including all live PostgreSQL concurrency tests) and Laravel Pint to confirm 100% green with zero residual test orgs.
4. **Formal P8.5 Commit & P8.6 Authorization:** Only after Steps 1–3 pass, authorize the P8.5 Git commit and issue formal authorization to begin **P8.6 (Bank Transaction Matching & AutoPost Eligibility Policy)**.

---

**HARD STOP:** Both final acceptance reports have been published. All work is halted pending explicit Project Owner authorization. No commit, push, database cleanup, migration rollback, P8.6, or P8.7 action has been executed.
