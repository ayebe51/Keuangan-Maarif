# P21.4R — CONTROLLED REMEDIATION SPRINT IMPLEMENTATION REPORT
## Payment Integrity, Bank Linking Security & Payment Center State Preservation

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Phase:** `P21.4R` (Controlled Remediation Sprint for `P21.4`)  
**Authorization:** Product Owner Explicitly Approved (`DEC-P214R-01` s.d. `DEC-P214R-04`)  
**Execution Date:** 29 Desember 2026  
**Baseline Reference:** Uncommitted `P21.1`–`P21.4` on `main` @ `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36`  
**Recommended Verdict:** **`READY FOR INDEPENDENT FINAL ACCEPTANCE VERIFICATION (ALL 16/16 P21.4R CRITERIA MET)`**

---

## A. Executive Summary

Remediasi terkendali **P21.4R** telah menutup seluruh temuan **Critical Blockers (`D-01`, `D-02`, `D-03`)**, **Major UI Defect (`B-01`)**, serta seluruh **P1 Hardening (`D-04`, `C-M1`, `C-M2`, `F-M1`)** yang diidentifikasi pada `docs/phase_21/P21_4_FINAL_ACCEPTANCE_CLOSURE_REPORT.md`, tanpa mengubah arsitektur Single Accounting Core, tanpa membuat migration baru, dan tanpa menyentuh database produksi `maarif_keuangan`.

| Track Verifikasi | Scope / Target | Hasil Aktual | Status |
|---|---|---|---|
| **Backend Targeted (`P21.4R` + `P21.4`)** | `P21_4R_RemediationTest` + `P21_4_PaymentCenterAndMultiInvoiceTest` | `12/12 PASS`, `369 assertions`, `21.62s` | **PASS** |
| **Full SQLite Backend Regression (1x Eksekusi Penuh)** | Seluruh non-PostgreSQL suite (`--filter "^((?!PostgreSql).)*$"`) | **`869/869 PASS`**, **`7,691 assertions`**, `0 failed`, `0 errors`, `0 skipped`, `12m 40s` | **PASS** |
| **Live PostgreSQL 16.11 Concurrency** | `PostgreSqlP214MultiInvoiceConcurrencyTest` (termasuk race `C-M2`) | **`6/6 PASS`**, **`56 assertions`**, `26.40s`, **EXACT `0` DELTA** pada `maarif_keuangan_test` | **PASS** |
| **Laravel Pint PSR-12** | Seluruh 8 file PHP terdampak P21.4R | `{"tool":"pint","result":"passed"}` | **PASS** |
| **Frontend Typecheck & Build** | `vue-tsc --noEmit` + `vite build --configLoader native` | `0` TS errors, `1,956 modules`, built in `8.87s` | **PASS** |
| **Frontend Vitest Suite** | Seluruh 16 test files (termasuk `B-01`, `C-M1`, `F-M1`) | **`16/16 files`**, **`64/64 PASS`**, `19.32s` | **PASS** |
| **Playwright Chromium Browser E2E** | Live isolated SQLite + Laravel `8189` + Vite `5173` (B1–B5 + B-01) | **`25/25 assertions true`**, `console_errors = 0`, `failed_requests = 0`, `1m 32s` | **PASS** |

---

## B. Product Owner Decisions

Seluruh keputusan Product Owner yang disahkan telah diterapkan 100% di backend dan frontend:

| Decision ID | Keputusan Resmi | Implementasi Aktual |
|---|---|---|
| **`DEC-P214R-01`** | **Opsi A (Exact Amount Matching):** `BankTransaction.amount` wajib sama persis dengan `PaymentReceipt.amount` (BCMath 2 desimal); HTTP `422` pada selisih sekecil apa pun (`±0.01`); zero automatic overwrite; zero override flag; zero role bypass. | Ditegakkan di `PaymentReceiptService::linkBankTransaction()` (`bccomp($bankTxAmount, $receiptAmount, 2) !== 0` → `422 BANK_LINK_AMOUNT_MISMATCH`); kolom `amount` & `unallocated_amount` tidak disentuh sama sekali. |
| **`DEC-P214R-02`** | **Cross-Madrasah Protection:** `BankTransaction` milik Madrasah B (atau tanpa relasi counterparty terverifikasi) dilarang ditautkan ke `PaymentReceipt` Madrasah A. | Ditegakkan secara relasional (`counterparty_id` non-null pada keduanya, identik, dan milik organisasi aktif) di `PaymentReceiptService::linkBankTransaction()`. |
| **`DEC-P214R-03`** | **Receipt Payment Method Integrity:** Receipt kas tunai `1110` (dan status selain `requires_review`, atau receipt sudah linked/allocated) tidak boleh diubah menjadi `bank_transfer` melalui endpoint linking. | Guard ketat `payment_method === PaymentMethod::BANK_TRANSFER`, `status === PaymentReceiptStatus::REQUIRES_REVIEW`, `bank_transaction_id === null`, `allocated_amount === 0.00`, `overpayment_amount === 0.00`, dan exact `bank_account_id` match. |
| **`DEC-P214R-04`** | **Payment Center State Preservation:** Refresh data pasca-mutasi tidak boleh meremount komponen atau menghapus state sementara (`selectedSchoolId`, `lastBatchResult`, bukti konfirmasi cetak, `lastUnverifiedClaim`, `activeReceiptId`). | Dynamic `:key` self-remount dihapus dari `ReceivablesView.vue`; `MadrasahPaymentCenterPanel.vue` me-refresh server state secara in-place sambil mempertahankan seluruh state sementara. |

---

## C. Repository Baseline

- **Branch:** `main`
- **HEAD Commit:** `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (Git history tidak diubah; tidak ada commit/push/reset/stash/checkout).
- **Pre-existing Uncommitted Scope Retained Intact:** Seluruh pekerjaan `P21.1`–`P21.4` (`56` modified tracked files + untracked `P21.1`–`P21.4` files & `docs/phase_21/` + `feature_gap_audit/` + `Sumber/`) tetap utuh.
- **Database Migrations:** `73` (`0` migration baru dibuat pada `P21.4R`).
- **Pre-P21.4R Test Baseline:** SQLite `864/864 PASS`, PostgreSQL P21.4 concurrency `5/5 PASS`, Frontend Vitest `61/61 PASS`.
- **Post-P21.4R Test State:** SQLite `869/869 PASS` (`+5` test `P21_4R_RemediationTest`), PostgreSQL P21.4 concurrency `6/6 PASS` (`+1` test `C-M2`), Frontend Vitest `64/64 PASS` (`+3` test `B-01`, `C-M1`, `F-M1`).

---

## D. Files Changed

Seluruh perubahan P21.4R terlokalisasi ketat pada 13 file berikut (3 file baru + 10 file modifikasi):

| # | File | Tipe | Alasan Perubahan | Masalah Ditutup | Risiko Regresi | Test Pembuktian |
|---|---|---|---|---|---|---|
| 1 | `backend/app/Domain/Receivable/Exceptions/InvalidBankTransactionLinkException.php` | Baru | Menyediakan domain exception terstruktur (turunan `InvalidArgumentException`) dengan error code spesifik untuk setiap penolakan linking `422`. | `D-01`, `D-02`, `D-03` | Sangat rendah (turunan `InvalidArgumentException`, 100% backward-compatible). | `P21_4R_RemediationTest` (`test_d01`, `test_d02`, `test_d03`) |
| 2 | `backend/app/Domain/Bank/Exceptions/BankTransactionNotFoundException.php` | Baru | Menyediakan domain exception 404 terstruktur saat `bank_transaction_id` tidak ditemukan (mengganti raw `ModelNotFoundException`). | `D-04` | Sangat rendah (exception baru khusus 404). | `P21_4R_RemediationTest::test_d04_*` |
| 3 | `backend/app/Domain/Receivable/Services/PaymentReceiptService.php` | Edit | Memperketat seluruh guard `linkBankTransaction()` sebelum mutasi dalam satu `DB::transaction()`: `BankTransactionNotFoundException`, direction `IN` & non-`EXCLUDED`, `payment_method === bank_transfer`, `status === requires_review`, unlinked & unallocated, duplicate `409`, relational `counterparty_id` match, `bank_account_id` match, dan exact BCMath 2-desimal amount match tanpa overwrite. | `D-01`, `D-02`, `D-03`, `D-04` | Rendah; valid link flow tetap 100% kompatibel dengan `P21_4` & PG concurrency test. | `P21_4R_RemediationTest`, `P21_4_PaymentCenterAndMultiInvoiceTest`, `PostgreSqlP214MultiInvoiceConcurrencyTest` |
| 4 | `backend/app/Http/Controllers/Api/PaymentReceiptController.php` | Edit | Memetakan `BankTransactionNotFoundException` (`404 BANK_TRANSACTION_NOT_FOUND`), `PaymentReceiptNotFoundException` (`404`), `DuplicatePaymentSourceException` (`409`), `CrossTenantViolationException` (`403`), dan `InvalidBankTransactionLinkException` (`422` + `errorCode`) pada `linkBankTransaction()`. | `D-01`, `D-02`, `D-03`, `D-04` | Sangat rendah (tetap mempertahankan field `message` + menambah `error`). | `P21_4R_RemediationTest`, `P21_4_PaymentCenterAndMultiInvoiceTest` |
| 5 | `backend/bootstrap/app.php` | Edit | Mendaftarkan JSON renderer global untuk `BankTransactionNotFoundException` (`404 BANK_TRANSACTION_NOT_FOUND`). | `D-04` | Sangat rendah. | `P21_4R_RemediationTest::test_d04_*` |
| 6 | `backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php` | Edit | Menambahkan serialisasi PostgreSQL transaction-scoped advisory lock (`pg_advisory_xact_lock`) berdasarkan `(orgId, batchKeyHash)` sebelum Level 0 `fiscal_periods` serta defense-in-depth `catch (QueryException)` sempit khusus `uk_alloc_org_idempotency` di luar `DB::transaction()` pada `allocateMulti()`. | `C-M2` | Rendah; advisory lock berada di Level -1 sebelum seluruh table locks (deadlock-free), hanya aktif bila `idempotencyKey !== null` pada driver `pgsql`, dan `QueryException` non-idempotency tetap di-rethrow. | `PostgreSqlP214MultiInvoiceConcurrencyTest` (`6/6`), `P21_4R_RemediationTest::test_cm2_*`, full SQLite `869/869` |
| 7 | `frontend/src/views/receivables/ReceivablesView.vue` | Edit | Menghapus `:key="pc-${refreshKey}"`, `:key="pay-${refreshKey}"`, dan `:key="ag-${refreshKey}"` agar event `@changed` tidak menghancurkan/remount panel aktif. | `B-01` | Sangat rendah; perpindahan tab via `v-if`/`v-else-if` tetap me-mount data terbaru saat berpindah tab. | `p21_4MadrasahPaymentCenter.spec.ts` (`B-01`), Playwright Chromium E2E (`25/25`) |
| 8 | `frontend/src/utils/invoiceStatus.ts` | Baru | Helper tunggal `isInvoicePastDue()` & `resolveInvoiceStatusBadge()` yang selaras 1:1 dengan enum backend `InvoiceStatus` termasuk persisted `overdue` dan `partially_paid` jatuh tempo. | `F-M1` | Sangat rendah (pure helper + unit tested). | `p21_4MadrasahPaymentCenter.spec.ts` (`F-M1`) |
| 9 | `frontend/src/components/receivables/MadrasahPaymentCenterPanel.vue` | Edit | (1) Mempertahankan `activeReceiptId` yang masih valid saat `loadSchoolContext()` tanpa reset state sementara; (2) Implementasi lifecycle `Idempotency-Key` lokal berbasis `batchDraftSignature` + guard double-click; (3) Menggunakan `resolveInvoiceStatusBadge()`; (4) Menyegarkan copy modal linking sesuai `DEC-P214R-01/02`. | `B-01`, `C-M1`, `F-M1` | Rendah; kontrak payload API identik. | `p21_4MadrasahPaymentCenter.spec.ts` (`8/8`), Playwright Chromium E2E (`25/25`) |
| 10 | `frontend/src/components/receivables/ReceivableInvoicesPanel.vue` | Edit | Menggunakan shared `resolveInvoiceStatusBadge()` agar status badge di Daftar Tagihan konsisten 1:1 dengan Payment Center (termasuk `overdue`). | `F-M1` | Sangat rendah; seluruh test `p12_5ReceivablesAndFunds.spec.ts` lulus. | `p12_5ReceivablesAndFunds.spec.ts` (`7/7`), `vue-tsc` + `vite build` |
| 11 | `frontend/src/components/receivables/PaymentReceiptsAndAllocationsPanel.vue` | Edit | Memperbarui keterangan modal Hubungkan Mutasi Bank agar akurat sesuai `DEC-P214R-01` (nominal & madrasah wajib cocok persis, tanpa overwrite otomatis). | `D-03` UX consistency | Nol (copy teks saja). | `p21_4MadrasahPaymentCenter.spec.ts`, `p12_5ReceivablesAndFunds.spec.ts` |
| 12 | `backend/tests/Feature/P21_4R_RemediationTest.php` | Baru | Suite komprehensif 5 test untuk `D-01`, `D-02`, `D-03`, `D-04`, dan `C-M2` (negative cases, exact amount matrix, zero mutation assertions). | Bukti verifikasi `D-01..D-04`, `C-M2` | Nol (file test baru). | `P21_4R_RemediationTest` (`5/5 PASS`) |
| 13 | `backend/tests/Feature/PostgreSqlP214MultiInvoiceConcurrencyTest.php` & `frontend/tests/components/p21_4MadrasahPaymentCenter.spec.ts` | Edit | Menambah test #6 PG live concurrency untuk `C-M2` (cross-period + cross-receipt + disjoint-invoice duplicate key) dan 3 test Vitest (`B-01`, `C-M1`, `F-M1`). | Bukti verifikasi `C-M2`, `B-01`, `C-M1`, `F-M1` | Nol (penambahan test baru; tidak ada assertion lama yang dihapus/dilemahkan). | `PostgreSqlP214MultiInvoiceConcurrencyTest` (`6/6`), Vitest (`64/64`) |

---

## E. D-01 Remediation & Evidence (Counterparty & Tenant Mismatch — `DEC-P214R-02`)

**Implementasi (`PaymentReceiptService::linkBankTransaction`):**
1. Memverifikasi `$bankTx->organization_id` terhadap `TenantContext` dan `$receipt->organization_id` (`403 CROSS_TENANT_VIOLATION`).
2. Memverifikasi `$bankTx->isCashIn()` (`422 BANK_LINK_INVALID_DIRECTION`) dan `$bankTx->status !== BankTransactionStatus::EXCLUDED` (`422 BANK_LINK_INVALID_BANK_TRANSACTION_STATUS`).
3. Memverifikasi `$receipt->counterparty_id !== null` dan `$bankTx->counterparty_id !== null` (`422 BANK_LINK_MISSING_COUNTERPARTY`).
4. Memverifikasi kesamaan identitas relasional `(int) $bankTx->counterparty_id === (int) $receipt->counterparty_id` — bukan perbandingan nama tampilan (`422 BANK_LINK_COUNTERPARTY_MISMATCH`).
5. Memverifikasi relasi `Counterparty` benar-benar ada dan milik organisasi aktif (`403 CROSS_TENANT_VIOLATION`).

**Bukti Pengujian (`P21_4R_RemediationTest::test_d01_*` — PASS):**
- Receipt Madrasah A + BankTx Madrasah B → `422 BANK_LINK_COUNTERPARTY_MISMATCH` (receipt & bankTx utuh, `0` allocation, `0` journal baru).
- Receipt Madrasah A + BankTx Madrasah berbeda ID namun nama tampilan identik (`MI Ma'arif 01 Kroya`) → `422 BANK_LINK_COUNTERPARTY_MISMATCH`.
- Receipt Org A + BankTx Org B → `403 CROSS_TENANT_VIOLATION`.
- BankTx dengan `counterparty_id = null` → `422 BANK_LINK_MISSING_COUNTERPARTY`.
- Receipt dengan `counterparty_id = null` → `422 BANK_LINK_MISSING_COUNTERPARTY`.
- BankTx direction `OUT` → `422 BANK_LINK_INVALID_DIRECTION`.
- BankTx status `EXCLUDED` → `422 BANK_LINK_INVALID_BANK_TRANSACTION_STATUS`.
- BankTx sudah digunakan receipt lain → `409 DUPLICATE_PAYMENT_SOURCE`.

---

## F. D-02 Remediation & Evidence (Payment Method & State Integrity — `DEC-P214R-03`)

**Implementasi (`PaymentReceiptService::linkBankTransaction`):**
1. Memaksa `$receipt->payment_method === PaymentMethod::BANK_TRANSFER` (`422 BANK_LINK_INVALID_PAYMENT_METHOD`) sehingga receipt `cash` (`1110`) dan `other` mustahil dimutasi menjadi `bank_transfer`.
2. Menolak receipt dengan `allocated_amount > 0.00` atau `overpayment_amount > 0.00` (`422 BANK_LINK_RECEIPT_ALREADY_ALLOCATED`).
3. Menolak receipt yang sudah memiliki `bank_transaction_id !== null`, baik ke transaksi sama maupun berbeda (`422 BANK_LINK_RECEIPT_ALREADY_LINKED`).
4. Memaksa `$receipt->status === PaymentReceiptStatus::REQUIRES_REVIEW` (`422 BANK_LINK_INVALID_RECEIPT_STATE`).
5. Memverifikasi kepemilikan `BankAccount` pada organisasi aktif dan kecocokan `(int) $bankTx->bank_account_id === (int) $receipt->bank_account_id` (`422 BANK_LINK_BANK_ACCOUNT_MISMATCH`), sehingga `bank_account_id` tidak pernah diubah sewenang-wenang.
6. Controller hanya memvalidasi `bank_transaction_id` dan mengabaikan seluruh parameter manipulatif (`payment_method`, `status`, `bank_account_id`, `amount`).

**Bukti Pengujian (`P21_4R_RemediationTest::test_d02_*` — PASS):**
- Cash receipt Kas `1110` (`identified`) + SuperAdmin + payload manipulatif (`payment_method: 'bank_transfer'`, `status: 'requires_review'`) → `422 BANK_LINK_INVALID_PAYMENT_METHOD`; seluruh kolom receipt identik sebelum & sesudah.
- Cash receipt yang berstatus `requires_review` → tetap `422 BANK_LINK_INVALID_PAYMENT_METHOD`.
- Transfer receipt `REJECTED` → `422 BANK_LINK_INVALID_RECEIPT_STATE`.
- Transfer receipt yang sudah linked (coba link ulang ke tx sama & tx lain) → `422 BANK_LINK_RECEIPT_ALREADY_LINKED`.
- Transfer receipt yang sudah dialokasikan → `422 BANK_LINK_RECEIPT_ALREADY_ALLOCATED`.
- Claim Giro 304 + BankTx Giro 308 → `422 BANK_LINK_BANK_ACCOUNT_MISMATCH`.

---

## G. D-03 Remediation & Evidence (Exact Amount Matching — `DEC-P214R-01` Opsi A)

**Implementasi (`PaymentReceiptService::linkBankTransaction`):**
- Menggunakan `Money::of()` + `bccomp($bankTxAmount, $receiptAmount, 2) !== 0` (dan kedua nilai wajib `> 0.00`) sebelum mutasi apa pun.
- Tidak menyediakan parameter override dan tidak ada bypass role (termasuk `SuperAdmin`).
- Pada linking yang sah, kolom `receipt.amount` dan `receipt.unallocated_amount` tidak dimutasi ulang.

**Bukti Matriks Pengujian (`P21_4R_RemediationTest::test_d03_*` — PASS):**

| Receipt Amount | BankTransaction Amount | Request Override / Role | Hasil Aktual | Kondisi Receipt Pasca-Request |
|---:|---:|---|---|---|
| `1000000.00` | `1000000.01` | `confirm_amount_override: true`, `SuperAdmin` | `422 BANK_LINK_AMOUNT_MISMATCH` | Identik (`1000000.00`, `requires_review`, `bank_tx = null`) |
| `1000000.00` | `999999.99` | `confirm_amount_override: true`, `SuperAdmin` | `422 BANK_LINK_AMOUNT_MISMATCH` | Identik |
| `1000000.00` | `1000001.00` | `confirm_amount_override: true`, `SuperAdmin` | `422 BANK_LINK_AMOUNT_MISMATCH` | Identik |
| `1000000.00` | `950000.00` | `confirm_amount_override: true`, `SuperAdmin` | `422 BANK_LINK_AMOUNT_MISMATCH` | Identik |
| `1000000.00` | `50000000.00` | `confirm_amount_override: true`, `SuperAdmin` | `422 BANK_LINK_AMOUNT_MISMATCH` | Identik (`amount` & `unallocated_amount` tetap `1000000.00`) |
| `1000000.00` | `0.00` | `SuperAdmin` | `422 BANK_LINK_INVALID_AMOUNT` | Identik |
| `1000000.00` | `1000000.00` | `ACCOUNTING_OPERATOR` | **`200 OK`** | `identified`, `bank_transaction_id` tertaut, `amount = 1000000.00`, `unallocated = 1000000.00` |

---

## H. B-01 Remediation & Browser Evidence (Payment Center State Preservation — `DEC-P214R-04`)

**Root Cause:** `ReceivablesView.vue` sebelumnya mengikat `:key="pc-${refreshKey}"` dan `:key="pay-${refreshKey}"` pada panel yang meng-emit `@changed`, memaksa Vue menghancurkan dan me-mount ulang komponen penuh setiap selesai mutasi.

**Perbaikan:**
1. Menghapus dynamic `:key` dari `MadrasahPaymentCenterPanel`, `PaymentReceiptsAndAllocationsPanel`, dan `CreditAndAgingPanel` di `ReceivablesView.vue` (perpindahan tab `v-if`/`v-else-if` sudah memicu fresh mount untuk tab lain).
2. Di `MadrasahPaymentCenterPanel.vue`, `loadSchoolContext()` mempertahankan `selectedSchoolId`, `lastBatchResult`, `lastUnverifiedClaim`, serta mempertahankan `activeReceiptId` selama receipt masih memiliki saldo tersedia.

**Bukti Terverifikasi (Vitest + Live Playwright Chromium E2E):**
- Vitest `B-01` (parent `ReceivablesView` + child `MadrasahPaymentCenterPanel` dengan madrasah non-default `#22`): `PASS`.
- Live Playwright Chromium (`e2e_p214r_b2_receipt_preserved.png` & `e2e_p214r_b5_after_reversal_preserved.png`):
  - Pasca-submit Cash multi-invoice (`keep_unallocated`) dan refresh selesai: `confirmed_receipt_persisted_after_refresh: true`, `selected_school_preserved: true`.
  - Pasca-catat klaim transfer sementara: `unverified_claim_banner_persisted_after_refresh: true`, `selected_school_preserved_after_claim: true`.
  - Pasca-submit 5M multi-invoice (`park_as_credit`): `confirmed_receipt_persisted_after_refresh: true`, `selected_school_preserved: true`.
  - Pasca-reversal alokasi (`HTTP 200`): `reversed_badge_immediately_visible: true`, `selected_school_preserved_after_reversal: true`, `confirmation_receipt_preserved_after_reversal: true`, `reopened_invoice_visible_immediately: true`.

---

## I. D-04 Remediation (Structured 404 Not Found)

- `BankTransactionNotFoundException` menggantikan `firstOrFail()` pada `PaymentReceiptService::linkBankTransaction()`.
- Ditangani di `PaymentReceiptController::linkBankTransaction()` dan `bootstrap/app.php` dengan respons JSON HTTP `404`:
  ```json
  {
    "message": "Mutasi bank #999999 tidak ditemukan.",
    "error": "BANK_TRANSACTION_NOT_FOUND"
  }
  ```
- Terbukti melalui `P21_4R_RemediationTest::test_d04_*`: tidak membocorkan `No query results for model` maupun namespace internal `App\Domain\...`, dan kondisi receipt tetap utuh.

---

## J. C-M1 Idempotency Key Lifecycle (Frontend)

- Di `MadrasahPaymentCenterPanel.vue`, `Date.now()` per klik diganti dengan lifecycle berbasis komponen lokal:
  - `batchDraftSignature` computed dari `selectedSchoolId | activeReceiptId | allocationDate | effectiveRemainingAction | sorted(receivable_id:amountStr)`.
  - `getOrCreateBatchIdempotencyKey()` menggunakan `crypto.randomUUID()` dan mengembalikan key yang **persis sama** selama `batchDraftSignature` tidak berubah (retry setelah timeout/5xx & double-click in-flight).
  - Guard `if (submittingBatch.value) return;` mencegah pengiriman ganda saat in-flight.
  - Perubahan draft/payload (mis. edit nominal setelah 409/422) otomatis mengubah `batchDraftSignature` dan menerbitkan key baru.
  - Sukses batch atau `resetAllocationGrid()` memanggil `clearDraftIdempotencyKey()` agar batch berikutnya mendapat key baru.
- Terbukti melalui Vitest `C-M1` (`4` request berurutan: `k0` fail `504` → retry + double-click mengirim tepat 1 request dengan `k1 === k0` → fail `409` → edit nominal mengirim `k2 !== k0` → sukses → batch baru mengirim `k3 !== k2 && k3 !== k0`).

---

## K. C-M2 Concurrency Hardening (Backend & PostgreSQL 16.11)

- **Lapisan 1 (Proactive PostgreSQL Serialization — Zero DDL):** Pada awal `DB::transaction()` di `PaymentAllocationEngine::allocateMulti()`, bila `$batchKeyHash !== null` dan driver `pgsql`, engine mengakuisisi `SELECT pg_advisory_xact_lock(?, ?)` (Level `-1` sebelum `fiscal_periods` Level `0`) berdasarkan `($orgId, int32($batchKeyHash))`. Ini menserialisasi seluruh worker yang berbagi `Idempotency-Key` sama — bahkan lintas periode fiskal, lintas receipt, dan tagihan disjoint — tanpa deadlock dan otomatis dilepas saat commit/rollback.
- **Lapisan 2 (Defense-in-Depth Narrow Catch):** Di luar `DB::transaction()`, `catch (QueryException $e)` hanya menangkap violation sempit `uk_alloc_org_idempotency` (SQLSTATE `23505` / SQLite `19`/`23000` dengan kecocokan nama constraint/kolom), melakukan verifikasi ulang `payment_receipt_id`, `payload_hash`, dan `actualRowsMap` terhadap baris persisten, lalu mengembalikan replay `200` (jika 100% cocok) atau melempar `BatchIdempotencyConflictException` (`409 IDEMPOTENCY_CONFLICT`). Seluruh `QueryException` lain tetap di-rethrow tanpa disembunyikan.
- Terbukti pada **live PostgreSQL 16.11** (`PostgreSqlP214MultiInvoiceConcurrencyTest::test_pg_cm2_concurrent_cross_period_cross_receipt_disjoint_invoice_same_key_returns_409_not_500`): 2 proses PHP paralel (`2026-07` Receipt 1 Inv A vs `2026-08` Receipt 2 Inv B) dengan `Idempotency-Key` identik menghasilkan tepat `1` sukses + `1` `BatchIdempotencyConflictException` (`409`), `0` HTTP `500`, `1` total baris alokasi, dan GL `1210` `BALANCED` (`discrepancy = 0.00`).

---

## L. F-M1 Status Consistency (Overdue Badge)

- `frontend/src/utils/invoiceStatus.ts` mengekspor `isInvoicePastDue()` dan `resolveInvoiceStatusBadge()` yang menjadikan status persisted `InvoiceStatus::OVERDUE` (`'overdue'`) sebagai sumber kebenaran utama sekaligus mempertahankan evaluasi jatuh tempo `due_date < today && outstanding_amount > 0` untuk `issued`, `outstanding`, dan `partially_paid`.
- Digunakan secara identik oleh `MadrasahPaymentCenterPanel.vue` dan `ReceivableInvoicesPanel.vue`.
- Terbukti melalui Vitest `F-M1` untuk seluruh 8 skenario: persisted `overdue`, `issued` belum jatuh tempo, `issued` lewat jatuh tempo, `partially_paid` overdue (`Dibayar Sebagian · Jatuh Tempo`, tone `bad`), `partially_paid` belum jatuh tempo, `paid`, `cancelled`, dan `reversed`.

---

## M. Database Integrity

- **Production Database `maarif_keuangan`:** Tidak pernah diakses atau dimodifikasi sepanjang P21.4R.
- **Schema / Migrations:** `0` migration baru (`73` tetap).
- **Snapshot `maarif_keuangan_test` (PostgreSQL 16.11) — BEFORE vs AFTER seluruh eksekusi P21.4R:**

| Metrik `maarif_keuangan_test` | BEFORE P21.4R (`02:08:03 UTC`) | AFTER PG Concurrency (`02:18:11 UTC`) | AFTER Full Regression (`02:47:35 UTC`) | Delta |
|---|---:|---:|---:|---:|
| `migrations` | `73` | `73` | `73` | **`0`** |
| `organizations` | `1` (`LP-MAARIF-CLP`) | `1` (`LP-MAARIF-CLP`) | `1` (`LP-MAARIF-CLP`) | **`0`** |
| `immutability_triggers_enabled` | `15` | `15` | `15` | **`0`** |
| `immutability_triggers_disabled` | `0` | `0` | `0` | **`0`** |
| `users` | `25` | `25` | `25` | **`0`** |
| `journal_entries` | `1611` | `1611` | `1611` | **`0`** |
| `funds` | `14` | `14` | `14` | **`0`** |
| `receivables` | `97` | `97` | `97` | **`0`** |
| `bank_transactions` | `1361` | `1361` | `1361` | **`0`** |
| `payment_receipts` | `97` | `97` | `97` | **`0`** |
| `receivable_allocations` | `0` | `0` | `0` | **`0`** |
| `audit_logs` | `3719` | `3719` | `3719` | **`0`** |
| Orphan `maarif_drill_*` DBs | `0` | `0` | `0` | **`0`** |

*(Catatan: Tidak dilakukan pembersihan terhadap residual data lama milik 5 suite legacy `P21.0` sesuai guardrail.)*

---

## N. Backend Regression

1. **Targeted P21.4R + P21.4 Suite:**
   - Command: `php artisan test tests/Feature/P21_4R_RemediationTest.php tests/Feature/P21_4_PaymentCenterAndMultiInvoiceTest.php`
   - Output aktual: `{"tool":"phpunit","result":"passed","tests":12,"passed":12,"assertions":369,"duration_ms":21624}`
2. **Single Clean Full SQLite Backend Regression:**
   - Command: `php vendor\phpunit\phpunit\phpunit --configuration phpunit.xml --filter "^((?!PostgreSql).)*$"`
   - Output aktual: `{"tool":"phpunit","result":"passed","tests":869,"passed":869,"assertions":7691,"duration_ms":759969}` (`869/869 PASS`, `7,691 assertions`, `0 failed`, `0 errors`, `0 skipped`, `12m 40s`).
3. **Laravel Pint PSR-12:**
   - Output aktual: `{"tool":"pint","result":"passed"}` pada seluruh 8 file PHP yang ditambah/diubah.
4. **Static Float-Cast Scan:**
   - Zero `(float)`, `(double)`, atau `floatval(` pada `PaymentReceiptService.php` dan `PaymentAllocationEngine.php`.

---

## O. PostgreSQL Concurrency Tests

- Command: `php artisan test tests/Feature/PostgreSqlP214MultiInvoiceConcurrencyTest.php` (hanya menargetkan `maarif_keuangan_test` dengan DB-name guard aktif).
- Output aktual: `{"tool":"phpunit","result":"passed","tests":6,"passed":6,"assertions":56,"duration_ms":26402}`:
  1. `test_pg_concurrent_duplicate_multi_allocation_replays_cleanly_without_duplicates` — **PASS**
  2. `test_pg_concurrent_same_key_different_payload_rejects_with_409_conflict` — **PASS**
  3. `test_pg_concurrent_reverse_order_multi_allocation_has_zero_deadlock` — **PASS**
  4. `test_pg_concurrent_competing_batches_on_same_receipt_prevent_over_allocation` — **PASS**
  5. `test_pg_concurrent_link_bank_transaction_enforces_single_winner_409` — **PASS**
  6. `test_pg_cm2_concurrent_cross_period_cross_receipt_disjoint_invoice_same_key_returns_409_not_500` — **PASS**

---

## P. Frontend Tests

1. **TypeScript (`vue-tsc --noEmit`) & Production Build (`vite build`):**
   - `0` TypeScript errors, `1,956 modules transformed`, `dist/assets/index-CipW62uL.js` built in `8.87s`.
2. **Vitest Full Suite (`npm run test -- --run`):**
   - Output aktual: `Test Files 16 passed (16) | Tests 64 passed (64) | Duration 19.32s`.
   - Termasuk `tests/components/p21_4MadrasahPaymentCenter.spec.ts` (`8/8 PASS`: `DEC-P214-01`, 5M multi-invoice, Maker-Checker `DEC-002`, B2–B6 & ConfirmDialog, 403/409/422 & claim, **`B-01`**, **`C-M1`**, **`F-M1`**) dan `tests/components/p12_5ReceivablesAndFunds.spec.ts` (`7/7 PASS`).

---

## Q. Playwright E2E

- Lingkungan: Headless Chromium (`chromium-1234`) terhadap server lokal terisolasi `php artisan serve --port=8189` (temp SQLite terisolasi, dihapus otomatis pasca-run) + `npx vite --port=5173`.
- Durasi: `1m 32s`, exit code `0`.
- Hasil aktual (`25/25` assertions `true`):
  - **B1 Payment Center (`6/6`):** `first_tab_is_payment_center: true`, `no_new_sidebar_menu: true`, `issued_visible: true`, `partially_paid_visible: true`, `paid_excluded: true`, `draft_excluded: true`.
  - **B2 Cash `1110` & `keep_unallocated` (`5/5`):** `cash_uses_1110_only: true`, `maker_checker_blocked_operator_self_alloc: true`, `confirmed_receipt_persisted_after_refresh: true`, `selected_school_preserved: true`, `allocated_1_3m_and_200k_unallocated: true`.
  - **B3 Unverified Transfer Claim & Link (`4/4`):** `unverified_claim_banner_persisted_after_refresh: true`, `unverified_claim_in_exception_queue: true`, `selected_school_preserved_after_claim: true`, `linked_and_unlocked_5m_source: true`.
  - **B4 Multi-Invoice & `park_as_credit` 2200 (`4/4`):** `confirmed_receipt_persisted_after_refresh: true`, `selected_school_preserved: true`, `allocated_4_7m_and_parked_300k_credit_2200: true`, `all_open_invoices_now_settled: true`.
  - **B5 Reversal & `B-01` State Preservation (`6/6`):** `confirm_dialog_shown: true`, `blocks_reason_under_10_chars: true`, `reverse_http_status: 200`, `reversed_badge_immediately_visible: true`, `selected_school_preserved_after_reversal: true`, `confirmation_receipt_preserved_after_reversal: true`, `reopened_invoice_visible_immediately: true`.
  - **Runtime Cleanliness:** `console_errors: []`, `failed_requests: []`.

---

## R. Architecture Guardrails

Seluruh 18 invariant arsitektur & akuntansi diverifikasi tetap utuh:
- Single Accounting Core (`JournalPostingService` & `postSystemAutomated()` & `journal_entry_sources`) — tidak ada shadow engine.
- Maker-Checker `DEC-002` tanpa self-approval dan tanpa bypass `SuperAdmin`.
- Pemisahan ketat `1210` (Receivable), `21xx` (Fund), `2200` (Unapplied Cash / `CounterpartyCreditBalance`), dan `2300` (Payroll).
- `PaymentReceipt` dan `CounterpartyCreditBalance` tetap dua entitas terpisah.
- PostgreSQL immutability triggers `P14.4` (`15/15` aktif, `0` disabled).
- Tenant isolation, fiscal period lock, BCMath backend / BigInt frontend, canonical lock order `P21.3` (+ advisory lock Level `-1`), dan pengecualian permanen `RINCIAN MAKMUR (R14/L3)`.

---

## S. Remaining Findings (Out-of-Scope Observations)

1. **Out-of-Scope Pre-Existing Observation (`P15.7` — `PostgresRestoreDrillService::dropDrillDatabase()`):**
   Pada eksekusi penuh pertama, `P157RestoreDrillTest` sempat mengalami transient failure `cleaned_up: false` karena query `SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ...` mencoba menghentikan `autovacuum worker` PostgreSQL (yang berjalan sebagai `SUPERUSER`) saat role `maarif` non-superuser. Setelah pembersihan 2 temp `maarif_drill_*` DB, baik `P157RestoreDrillTest` (`2/2 PASS`) maupun satu eksekusi penuh full SQLite regression (`869/869 PASS`) lulus bersih 100%. File `PostgresRestoreDrillService.php` **tidak diubah** karena berada di luar scope `P21.4R`; direkomendasikan menambah filter `AND backend_type = 'client backend'` pada backlog terpisah (mis. Wave hygiene/ops) atas otorisasi Product Owner.
2. **Pre-existing PostgreSQL Test Hygiene (`P21.0`):** 5 suite legacy masih tercatat sebagai backlog terpisah; tidak tersentuh pada P21.4R.

---

## T. Final Verdict

Seluruh **16/16 Acceptance Criteria P21.4R** terpenuhi dengan bukti pengujian aktual (negative tests, live PostgreSQL 16.11 concurrency tests, single clean `869/869` full SQLite regression, `64/64` Vitest, `vue-tsc` + Vite build, dan `25/25` real Playwright Chromium E2E).

**Implementation Status:** **`P21.4R IMPLEMENTATION COMPLETE — RECOMMENDED FOR INDEPENDENT FINAL ACCEPTANCE VERIFICATION`**

**HARD STOP:** Tidak melanjutkan ke `P21.5`, tidak melakukan `git commit`/`push`/`merge`/`cleanup`, tidak mengubah database produksi, dan menunggu keputusan Product Owner untuk independent final acceptance verification P21.4R.
