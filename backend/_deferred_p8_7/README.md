# Deferred P8.7 Deliverables Quarantine

**Date Isolated:** 26 November 2026  
**Authority:** Project Owner Decision (`Opsi A — Selective Trim, A1 — Conditional Ratification`, Change Record `CR-P8-001`)

These 5 files were originally created during P8.5 implementation and have been isolated outside PSR-4 autoloaded `backend/app/` and `backend/tests/` so that P8.5 exposes **zero** P8.7 functionality and has **zero** dependency on P8.7 code:

1. `app/Domain/Receivable/Enums/AgingBucket.php`
2. `app/Domain/Receivable/Services/ReceivableAgingService.php`
3. `app/Domain/Receivable/Services/SubledgerGlReconciliationService.php`
4. `app/Http/Controllers/Api/ReceivableAgingController.php`
5. `tests/Unit/ReceivableAgingAndReconciliationTest.php`

## Known Defects to Remediate When P8.7 Is Formally Authorized
Before restoring `SubledgerGlReconciliationService` into active `app/` in P8.7, remediate:
1. Replace `$r->businessTransaction->isPosted()` check (line 212) with `UnappliedCashGlVerifier::verifyReceiptGl2200State()`.
2. Replace `(float)` casts in `computeGlAccountBalance()` (lines 301–302) with exact decimal/`Money` handling.
3. Reconstruct historical `unappliedReceiptsInGl2200` point-in-time as of `$asOfDate` instead of reading current cached `payment_receipts.unallocated_amount`.
