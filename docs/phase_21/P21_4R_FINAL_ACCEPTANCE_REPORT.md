# P21.4R — INDEPENDENT FINAL ACCEPTANCE VERIFICATION REPORT

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Phase:** `P21.4R` — Controlled Remediation Sprint (`D-01`, `D-02`, `D-03`, `D-04`, `B-01`, `C-M1`, `C-M2`, `F-M1`)  
**Mode:** STRICT READ-ONLY INDEPENDENT VERIFICATION (Zero Source/Test/Schema/Config/Git Changes)  
**Verification Date:** 29 Desember 2026  
**Audited Documents:**
1. `docs/phase_21/P21_4_IMPLEMENTATION_REPORT.md`
2. `docs/phase_21/P21_4_FINAL_ACCEPTANCE_CLOSURE_REPORT.md`
3. `docs/phase_21/P21_4R_IMPLEMENTATION_REPORT.md`

---

## A. Executive Summary

Verifikasi independen menyeluruh (strict read-only) telah dilaksanakan terhadap seluruh hasil remediasi **P21.4R** lintas seluruh 11 area wajib (**A–K**) menggunakan inspeksi kode sumber langsung, skrip audit HTTP/DB empiris independen pada direktori scratch terisolasi, live PostgreSQL 16.11 concurrency testing, frontend typecheck/build/Vitest, serta real Playwright Chromium E2E dengan pembuktian identitas DOM node (`===`).

| Area Verifikasi | Target | Metode | Hasil Independen |
|---|---|---|---|
| **A. Repository & Change Integrity** | Baseline, Git diff, 73 migrations, 13 file P21.4R | Statis + Git CLI | **PASS** (100% cocok laporan; 0 file tersembunyi; 0 perubahan selama audit) |
| **B. `D-01` Counterparty & Tenant Isolation** | `PaymentReceiptService::linkBankTransaction()` | Empiris HTTP + DB diff (`8` negative cases) | **PASS** (`8/8` ditolak; `0` mutasi receipt/bankTx/alloc/journal) |
| **C. `D-02` Payment Method & State Integrity** | Kas `1110`, status, linked/allocated, spoofed params | Empiris HTTP + DB diff (`8` negative cases) | **PASS** (`8/8` ditolak `422`; zero bypass `SuperAdmin`) |
| **D. `D-03` Exact Amount Matching (`DEC-P214R-01`)** | BCMath 2 desimal (`±0.01`, `50M`, `950k`, `1M`) | Empiris HTTP + DB diff (`5` cases) | **PASS** (`4/4` selisih `422`; `1/1` pas `200`; zero overwrite) |
| **E. `D-04` Structured 404 Error** | Missing `bank_transaction_id = 999999` | Empiris HTTP | **PASS** (`404 BANK_TRANSACTION_NOT_FOUND`; zero `ModelNotFoundException`) |
| **F. `C-M1` Frontend Idempotency Lifecycle** | `batchDraftSignature`, `randomUUID`, retry/double-click/rotation | Statis + Vitest (`64/64`) | **PASS** (selaras 1:1 dengan `payloadFingerprint` backend) |
| **G. `C-M2` Concurrent Idempotency (PG 16.11)** | `pg_advisory_xact_lock`, narrow `QueryException`, cross-process, live PG | Empiris live PG + `proc_open` + Reflection + PG suites | **PASS** (`5/5` PG int4 boundary; `4/4` filter; `3/3` cross-process; **`14/14` live PG concurrency**) |
| **H. `B-01` Payment Center State Preservation** | `ReceivablesView` + `MadrasahPaymentCenterPanel` | Statis + Vitest + Real Playwright Chromium DOM `===` | **PASS** (**`27/27` assertions `true`**, strict DOM node `===` pasca-mutasi + live server sync) |
| **I. `F-M1` Invoice Status Consistency** | `invoiceStatus.ts` di Payment Center & Daftar Tagihan | Statis + Vitest (`8` status) | **PASS** (konsisten 1:1 dengan `InvoiceStatus.php`) |
| **J. Full Regression** | Targeted, Full `--filter "^((?!PostgreSql).)*$"`, PG, Frontend, E2E | Eksekusi ulang independen | **PARTIAL (Out-of-Scope Flake):** Targeted `12/12`, PG `14/14`, Frontend `64/64` + build `0` error, E2E `27/27` **PASS**; Full suite `868/869` (`1` kegagalan pre-existing out-of-scope `P157RestoreDrillTest` autovacuum cleanup race — `all_checks_passed: true, cleaned_up: false`) |
| **K. Database Integrity** | `maarif_keuangan_test` BEFORE vs AFTER + zero prod access | Live PG read-only snapshot + `phpunit.xml` | **PASS (dengan 1 temp drill DB orphan dari `P157RestoreDrillTest`)**: `maarif_keuangan_test` **EXACT `0` DELTA**; produksi `maarif_keuangan` **0 akses** |

### Final Acceptance Verdict

**`CONDITIONAL ACCEPTED`**

Seluruh **8/8 target remediasi P21.4R (`D-01`, `D-02`, `D-03`, `D-04`, `B-01`, `C-M1`, `C-M2`, `F-M1`)** dan seluruh **868/868** test akuntansi, subledger, keamanan, serta P21.1–P21.4R terbukti **100% PASS** tanpa satu pun cacat fungsional, keamanan, integritas data, maupun arsitektur. Verdict ditetapkan **`CONDITIONAL ACCEPTED`** (bukan `FINAL ACCEPTED` tanpa syarat) semata-mata karena pada eksekusi tunggal penuh `--filter "^((?!PostgreSql).)*$"` terjadi **1 kegagalan berulang di luar scope P21.4R** pada `P157RestoreDrillTest::test_ph_p15_13_isolated_restore_drill_restores_verifies_integrity_and_cleans_up_temp_db` akibat bug pre-existing Phase 15.7 (`PostgresRestoreDrillService::dropDrillDatabase()` memanggil `pg_terminate_backend` tanpa filter `backend_type = 'client backend'`, sehingga terbentur `autovacuum worker` superuser dan meninggalkan 1 database drill sementara `maarif_drill_20261229031616_eb405a`).

**Syarat Penutupan (Non-P21.4R Ops Hygiene):**
1. Otorisasi Product Owner untuk membersihkan 1 temp drill database `maarif_drill_20261229031616_eb405a` (tanpa menyentuh `maarif_keuangan` maupun `maarif_keuangan_test`).
2. Penjadwalan perbaikan 1 baris pada `PostgresRestoreDrillService::dropDrillDatabase()` (`AND backend_type = 'client backend'`) pada backlog ops/hygiene terpisah agar full runner 100% deterministik.

---

## B. Repository & Git Integrity (Verification A)

*Metode: Inspeksi langsung Git CLI & filesystem (sebelum dan sesudah seluruh rangkaian verifikasi).*

| Item | BEFORE Verification (`02:50:49 UTC`) | AFTER Verification (`03:19:17 UTC`) | Sesuai Laporan P21.4R? |
|---|---|---|---|
| **Branch** | `main` | `main` | Ya |
| **HEAD Commit** | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | Ya |
| **Migration Files (`backend/database/migrations/*.php`)** | `73` | `73` (`0` migration baru) | Ya |
| **Tracked Modified Files** | `57` file (`56` baseline P21.1–P21.4 + `ReceivableInvoicesPanel.vue` pada P21.4R) | **Identik (`57` file, `0` byte diubah selama audit)** | Ya |
| **Untracked P21.4R Files** | `InvalidBankTransactionLinkException.php`, `BankTransactionNotFoundException.php`, `P21_4R_RemediationTest.php`, `frontend/src/utils/invoiceStatus.ts`, `docs/phase_21/P21_4R_IMPLEMENTATION_REPORT.md` | Identik + 1 deliverable wajib `docs/phase_21/P21_4R_FINAL_ACCEPTANCE_REPORT.md` | Ya |
| **Hidden Config / Migration / Schema Changes** | Tidak ditemukan (`0`) | Tidak ditemukan (`0`) | Ya |

**Catatan Ketelitian Scope (`git status --short`):**
- Seluruh 13 file P21.4R yang dilaporkan pada `P21_4R_IMPLEMENTATION_REPORT.md` Bagian D diverifikasi 1:1 terhadap `git status` dan `git diff --stat`:
  - Backend baru (3): `InvalidBankTransactionLinkException.php`, `BankTransactionNotFoundException.php`, `P21_4R_RemediationTest.php`.
  - Backend edit (5): `PaymentReceiptService.php`, `PaymentAllocationEngine.php`, `PaymentReceiptController.php`, `bootstrap/app.php`, `PostgreSqlP214MultiInvoiceConcurrencyTest.php`.
  - Frontend baru (1): `frontend/src/utils/invoiceStatus.ts`.
  - Frontend edit (4): `ReceivablesView.vue`, `MadrasahPaymentCenterPanel.vue`, `ReceivableInvoicesPanel.vue`, `PaymentReceiptsAndAllocationsPanel.vue`, `p21_4MadrasahPaymentCenter.spec.ts` *(5 file frontend termasuk spec -> total 14 file fisik; laporan implementasi menggabungkan 2 file test pada baris #13 sehingga tertulis 13 baris tabel — seluruh file aktual terverifikasi masuk scope P21.4R, zero perubahan di luar scope)*.
- **Tidak ada perubahan tambahan** terhadap source code, test, fixture, konfigurasi, maupun riwayat Git selama seluruh proses verifikasi independen.

---

## C. Scope Compliance

- `P21.1`–`P21.4` uncommitted baseline: **Utuh 100%**.
- `P21.5`: **Tidak dimulai**.
- Domain 14 (WhatsApp/Telegram/OCR/AI): **Tidak diimplementasikan**.
- Data historis & periode Juli 2026: **Tidak diubah/ditutup**.
- Temuan pre-existing `P15.7`: **Tidak diubah** (dipatuhi sesuai guardrail).
- Migration baru: **`0`**.

---

## D. D-01 Counterparty & Tenant Isolation Verification (Verification B)

*Metode: **Empiris** via `scratch/p214r_independent_audit.php` terhadap route HTTP nyata `POST /api/v1/payment-receipts/{id}/link-bank-transaction` pada SQLite terisolasi (seluruh 8 negative cases memeriksa full array diff `receipt_unchanged`, `bank_tx_unchanged`, `alloc_delta`, `journal_delta`), ditambah **inspeksi statis** `PaymentReceiptService.php:258-420`.*

Seluruh validasi terbukti dijalankan di dalam `DB::transaction()` **sebelum baris mutasi pertama (`$receipt->bank_transaction_id = ...`)**. Kesetaraan counterparty divalidasi secara relasional (`(int) $bankTx->counterparty_id !== (int) $receipt->counterparty_id` + verifikasi kepemilikan model `Counterparty` pada `$orgId`), bukan berdasarkan nama tampilan.

| # | Skenario Uji Negatif (Empiris) | HTTP | Error Code | `receipt_unchanged` | `bank_tx_unchanged` | `alloc_delta` | `journal_delta` |
|---|---|---:|---|---|---|---|---|
| 1 | Receipt Madrasah A + BankTx Madrasah B | `422` | `BANK_LINK_COUNTERPARTY_MISMATCH` | `true` | `true` | `0` | `0` |
| 2 | Nama tampilan identik (`MI Maarif 01 Kroya`), `counterparty_id` berbeda (`#1` vs `#3`) | `422` | `BANK_LINK_COUNTERPARTY_MISMATCH` | `true` | `true` | `0` | `0` |
| 3 | Receipt Org A + BankTx Org B | `403` | `CROSS_TENANT_VIOLATION` | `true` | `true` | `0` | `0` |
| 4 | BankTx `counterparty_id = null` | `422` | `BANK_LINK_MISSING_COUNTERPARTY` | `true` | `true` | `0` | `0` |
| 5 | Receipt `counterparty_id = null` | `422` | `BANK_LINK_MISSING_COUNTERPARTY` | `true` | `true` | `0` | `0` |
| 6 | BankTx `direction = OUT` | `422` | `BANK_LINK_INVALID_DIRECTION` | `true` | `true` | `0` | `0` |
| 7 | BankTx `status = EXCLUDED` | `422` | `BANK_LINK_INVALID_BANK_TRANSACTION_STATUS` | `true` | `true` | `0` | `0` |
| 8 | BankTx sudah digunakan Receipt lain | `409` | `DUPLICATE_PAYMENT_SOURCE` | `true` | `true` | `0` | `0` |

**Verdict Verification B (`D-01`):** **`PASS`**

---

## E. D-02 Payment Method & State Integrity Verification (Verification C)

*Metode: **Empiris** via `scratch/p214r_independent_audit.php` (dieksekusi sebagai `SUPER_ADMIN` untuk memastikan zero role bypass) + **inspeksi statis** `PaymentReceiptService.php` & `PaymentReceiptController.php`.*

| # | Skenario Uji Negatif (Empiris — Aktor `SUPER_ADMIN`) | HTTP | Error Code | `receipt_unchanged` | `bank_tx_unchanged` | `alloc_delta` / `journal_delta` |
|---|---|---:|---|---|---|---|
| 1 | Cash receipt Kas `1110` (`identified`) + payload manipulatif (`payment_method: 'bank_transfer'`, `bank_account_id: Giro`, `status: 'requires_review'`) | `422` | `BANK_LINK_INVALID_PAYMENT_METHOD` | `true` | `true` | `0 / 0` |
| 2 | Receipt metode `other` | `422` | `BANK_LINK_INVALID_PAYMENT_METHOD` | `true` | `true` | `0 / 0` |
| 3 | Transfer receipt unlinked dengan status dipaksa `identified` | `422` | `BANK_LINK_INVALID_RECEIPT_STATE` | `true` | `true` | `0 / 0` |
| 4 | Transfer receipt unlinked dengan status dipaksa `received` | `422` | `BANK_LINK_INVALID_RECEIPT_STATE` | `true` | `true` | `0 / 0` |
| 5 | Receipt sudah linked mencoba linking ulang ke tx sama | `422` | `BANK_LINK_RECEIPT_ALREADY_LINKED` | `true` | `true` | `0 / 0` |
| 6 | Receipt sudah linked mencoba linking ulang ke tx berbeda | `422` | `BANK_LINK_RECEIPT_ALREADY_LINKED` | `true` | `true` | `0 / 0` |
| 7 | Receipt sudah dialokasikan / settled | `422` | `BANK_LINK_RECEIPT_ALREADY_ALLOCATED` | `true` | `true` | `0 / 0` |
| 8 | Rekening bank berbeda (Claim Giro `304` vs BankTx Giro `308`) | `422` | `BANK_LINK_BANK_ACCOUNT_MISMATCH` | `true` | `true` | `0 / 0` |

**Verdict Verification C (`D-02`):** **`PASS`**

---

## F. D-03 Exact Amount Matching Verification (`DEC-P214R-01` — Verification D)

*Metode: **Empiris** via `scratch/p214r_independent_audit.php` & `P21_4R_RemediationTest::test_d03_*` + **inspeksi statis** (`bccomp($bankTxAmount, $receiptAmount, 2) !== 0` pada `PaymentReceiptService.php`).*

| Receipt (`Rp`) | BankTransaction (`Rp`) | Aktor & Manipulasi | HTTP | Error Code | `receipt.amount` & `unallocated` | `receipt_unchanged` | `alloc` / `je` delta |
|---:|---:|---|---:|---|---|---|---|
| `1.000.000,00` | `1.000.000,01` | `SuperAdmin` + `confirm_amount_override: true` | `422` | `BANK_LINK_AMOUNT_MISMATCH` | Tetap `1000000.00` | `true` | `0 / 0` |
| `1.000.000,00` | `999.999,99` | `SuperAdmin` | `422` | `BANK_LINK_AMOUNT_MISMATCH` | Tetap `1000000.00` | `true` | `0 / 0` |
| `1.000.000,00` | `50.000.000,00` | `SuperAdmin` | `422` | `BANK_LINK_AMOUNT_MISMATCH` | Tetap `1000000.00` | `true` | `0 / 0` |
| `1.000.000,00` | `950.000,00` | `SuperAdmin` | `422` | `BANK_LINK_AMOUNT_MISMATCH` | Tetap `1000000.00` | `true` | `0 / 0` |
| `1.000.000,00` | `1.000.000,00` | `ACCOUNTING_OPERATOR` | **`200`** | `null` | Tetap `1000000.00`, `status = identified` | `false` (linked sah) | `0 / 0` |

**Verdict Verification D (`D-03`):** **`PASS`**

---

## G. D-04 Error Contract Verification (Verification E)

*Metode: **Empiris** via `scratch/p214r_independent_audit.php` & `P21_4R_RemediationTest::test_d04_*`.*

- Request `POST /api/v1/payment-receipts/{id}/link-bank-transaction` dengan `bank_transaction_id: 999999`:
  - **HTTP Status:** `404`
  - **Error Code:** `"BANK_TRANSACTION_NOT_FOUND"`
  - **Message:** `"Mutasi bank #999999 tidak ditemukan."`
  - **Leakage Check:** Tidak mengandung `ModelNotFoundException`, `No query results for model`, maupun namespace internal `App\Domain\...`.
  - **Data Integrity:** `receipt_unchanged = true`, `alloc_delta = 0`, `journal_delta = 0`.
- *Observasi Minor (Statis, di luar endpoint linking):* `PaymentReceiptService::registerFromBankTransaction()` (`line 42`) masih memakai `->firstOrFail()` pada `POST /api/v1/payment-receipts` (tidak mengganggu `D-04` pada endpoint linking, dicatat di Bagian Q).

**Verdict Verification E (`D-04`):** **`PASS`**

---

## H. C-M1 Idempotency Lifecycle Verification (Verification F)

*Metode: **Inspeksi statis** `MadrasahPaymentCenterPanel.vue` + **eksekusi independen Vitest** (`p21_4MadrasahPaymentCenter.spec.ts`).*

1. **`batchDraftSignature`:** Dihitung deterministik dari `selectedSchoolId | activeReceiptId | allocationDate | effectiveRemainingAction | sorted(receivable_id:amountStr)` — selaras 1:1 dengan `payloadFingerprint` backend (`payment_receipt_id`, sorted `allocations`, `remaining_action`, `allocation_date`).
2. **Pembuatan Key:** `crypto.randomUUID()` (dengan fallback aman), disimpan lokal di ref komponen (`draftIdempotencyKey` & `draftIdempotencySignature`), tidak pernah global.
3. **Retry & Timeout:** Pada error (termasuk timeout `504` ketika backend mungkin sudah commit), `clearDraftIdempotencyKey()` **tidak dipanggil** sehingga retry atas draft yang sama mengirim **`Idempotency-Key` persis sama** → backend membalas `HTTP 200` idempotent replay (`replayed: true`) tanpa duplikasi alokasi/jurnal.
4. **Double-Click:** Guard sinkron `if (submittingBatch.value) return;` mencegah pengiriman paralel saat in-flight.
5. **Rotasi Payload & Batch Baru:** Perubahan draft mengubah `batchDraftSignature` sehingga key baru otomatis diterbitkan; penyelesaian batch (`try` sukses) dan `resetAllocationGrid()` menghapus key agar batch berikutnya memakai key baru.
6. **Bukti Test:** Vitest `C-M1` (`k0` fail `504` → retry + double-click mengirim 1 request `k1 === k0` → fail `409` → edit nominal mengirim `k2 !== k0` → sukses → batch baru mengirim `k3 !== k2 && k3 !== k0`): **PASS**.

**Verdict Verification F (`C-M1`):** **`PASS`**

---

## I. C-M2 PostgreSQL Concurrency Verification (Verification G)

*Metode: **Inspeksi statis** `PaymentAllocationEngine::allocateMulti()` + **uji empiris langsung PostgreSQL 16.11** (advisory lock boundaries, live multi-process concurrency `14/14`, cross-process `proc_open` persistence, dan Reflection filter `QueryException`).*

1. **Kompatibilitas `pg_advisory_xact_lock(int4, int4)` pada PostgreSQL 16.11 (Empiris — `ROLLBACK` on `maarif_keuangan_test`):**
   - Ekspresi `unpack('l', hex2bin(substr($batchKeyHash, 0, 8)))[1]` diuji pada 5 boundary hex: `00000000` (`0`), `7fffffff` (`-129`), `80000000` (`128`), `ffffffff` (`-1`), `de5ea010` (`278945502`) → **5/5 `pg_int4_ok: true`, `executed: true`**, nol overflow, nol type error.
2. **Analisis Collision:** Hash bucket advisory lock 32-bit memiliki probabilitas collision $1 / 2^{32}$. **Dampak collision = ZERO terhadap correctness/keamanan**, karena dua batch yang kebetulan berbagi bucket hanya terserialisasi beberapa milidetik, sementara pemeriksaan idempotency sesungguhnya menggunakan 96-bit `batchKeyHash` (`mb:{24hex}:%`) + `payment_receipt_id` + 256-bit `payloadFingerprint` + exact row amount map.
3. **Lock Order P21.3:** Advisory lock diakuisisi di **Level `-1`** (sebelum `fiscal_periods` Level `0`), sehingga urutan row-level `fiscal_periods → payment_receipts → receivables ORDER BY id ASC → credit_balances/waivers → funds → fund_allocations → fund_commitments → fund_realizations → allocation_entitlements` tetap **100% utuh dan bebas deadlock**.
4. **Narrow `QueryException` Handling (Empiris Reflection):**
   - `pg_23505_uk_alloc_org_idempotency` → `true` (ditangani setelah rollback bersih inner `DB::transaction()`).
   - `pg_23505_unrelated_constraint`, `pg_23503_fk_violation`, `pg_23514_check_violation` → **`false`** (seluruhnya di-rethrow).
5. **Cross-Process Persistence (Empiris 3 Fresh PHP Boots):**
   - `proc1_first`: `ok=true, replayed=false, alloc_ids=[2], total_alloc_rows=2`
   - `proc2_fresh_boot_replay`: `ok=true, replayed=true, alloc_ids=[2], total_alloc_rows=2`
   - `proc3_fresh_boot_conflict`: `ok=false, exception=BatchIdempotencyConflictException, total_alloc_rows=2`
6. **Live PostgreSQL 16.11 Concurrency Suites (`task-1331`):**
   - `PostgreSqlP214MultiInvoiceConcurrencyTest` (`6` tests termasuk cross-period + cross-receipt + disjoint-invoice duplicate key `C-M2`) + `PostgreSqlP213AllocationConcurrencyTest` (`8` tests): **`14/14 PASS`**, **`161 assertions`**, **`65.51s`**.

**Verdict Verification G (`C-M2`):** **`PASS`**

---

## J. B-01 Browser State Preservation Verification (Verification H)

*Metode: **Inspeksi statis** `ReceivablesView.vue`, `MadrasahPaymentCenterPanel.vue`, `PaymentReceiptsAndAllocationsPanel.vue` + **Vitest** + **Real Playwright Chromium E2E independen (`scratch/p214r_independent_e2e.mjs`) dengan pembuktian referensi DOM node langsung (`===`)**.*

- Dynamic `:key="pc-${refreshKey}"`, `:key="pay-${refreshKey}"`, `:key="ag-${refreshKey}"` terverifikasi telah dihapus dari `ReceivablesView.vue`.
- Hasil eksekusi nyata di Chromium (`1m 54s`, exit code `0`, `console_errors: []`, `failed_requests: []`):
  - **B2 (Cash Multi-Invoice `keep_unallocated`):** `dom_node_identical_zero_remount: true`, `mutation_version_incremented: true`, `selected_school_preserved: true`, `active_receipt_preserved_with_remaining_200k: true`, `server_kpi_synced_to_4_7m: true`, `confirmation_receipt_preserved: true`.
  - **B3 (Unverified Transfer Claim + Link BankTransaction):** `dom_node_identical_after_claim: true`, `dom_node_identical_after_link: true`, `claim_banner_preserved: true`, `linked_and_unlocked_5m: true`.
  - **B4 (5M Multi-Invoice `park_as_credit` 2200):** `dom_node_identical_zero_remount: true`, `selected_school_preserved: true`, `credit_2200_exclusive_300k: true`, `server_cleared_open_invoices: true`.
  - **B5 (Reversal `ConfirmDialog` ≥ 10 chars):** `dom_node_identical_zero_remount: true`, `blocks_short_reason: true`, `reverse_http_status: 200`, `reversed_badge_visible: true`, `selected_school_preserved: true`, `confirmation_receipt_preserved: true`, `reopened_invoice_synced_from_server: true`.

**Verdict Verification H (`B-01`):** **`PASS`**

---

## K. F-M1 Invoice Status Consistency Verification (Verification I)

*Metode: **Inspeksi statis** `frontend/src/utils/invoiceStatus.ts`, `MadrasahPaymentCenterPanel.vue`, `ReceivableInvoicesPanel.vue`, `InvoiceStatus.php` + **eksekusi independen Vitest**.*

- Kedua panel (`MadrasahPaymentCenterPanel` dan `ReceivableInvoicesPanel`) memanggil satu sumber kebenaran `resolveInvoiceStatusBadge()`.
- Status persisted `overdue` selalu menghasilkan `{ label: 'Jatuh Tempo', tone: 'bad', isOverdue: true }` (bahkan jika tanggal belum lewat); `paid`, `cancelled`, `reversed`, dan `draft` tidak pernah ditandai overdue; `partially_paid` overdue menghasilkan `{ label: 'Dibayar Sebagian · Jatuh Tempo', tone: 'bad', isOverdue: true }`; `issued` belum jatuh tempo menghasilkan `{ label: 'Belum Lunas', tone: 'neutral', isOverdue: false }`.
- Tidak ada enum baru yang dibuat. Seluruh 8 skenario test di Vitest **PASS**.

**Verdict Verification I (`F-M1`):** **`PASS`**

---

## L. Backend Regression (Verification J)

| Eksekusi Independen | Command | Hasil Aktual | Catatan |
|---|---|---|---|
| **Targeted `P21_4R` + `P21_4`** | `php artisan test tests/Feature/P21_4R_RemediationTest.php tests/Feature/P21_4_PaymentCenterAndMultiInvoiceTest.php` | **`12/12 PASS`**, `369 assertions`, `0 failed`, `0 skipped`, `8.48s` | **PASS** |
| **Single Full Non-PG Suite** | `php vendor\phpunit\phpunit\phpunit --configuration phpunit.xml --filter "^((?!PostgreSql).)*$"` | **`868/869 PASS`**, `7,664 assertions`, **`1 failed`**, `0 errors`, `0 skipped`, `11m 52s` | `868/868` SQLite & P21.1–P21.4R **PASS**; `1` failure di luar scope P21.4R: `P157RestoreDrillTest::test_ph_p15_13_isolated_restore_drill_restores_verifies_integrity_and_cleans_up_temp_db` (`all_checks_passed: true, cleaned_up: false` — lihat Bagian Q) |

---

## M. PostgreSQL Verification & Snapshot (Verification K)

*Bukti Isolasi Konfigurasi (`backend/phpunit.xml`):*
- `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `PG_TEST_DATABASE=maarif_keuangan_test`.
- Seluruh koneksi live PG (baik PHPUnit `PostgreSql*` maupun skrip verifikasi `pg_test_state_check.php` dan `p214r_independent_audit.php`) memiliki guard keras `current_database() === 'maarif_keuangan_test'`. **Production DB `maarif_keuangan` tidak pernah diakses (`0` koneksi).**

*Live PostgreSQL 16.11 Concurrency Run:*
- Command: `php artisan test tests/Feature/PostgreSqlP214MultiInvoiceConcurrencyTest.php tests/Feature/PostgreSqlP213AllocationConcurrencyTest.php`
- Output Aktual: `{"tool":"phpunit","result":"passed","tests":14,"passed":14,"assertions":161,"duration_ms":65511}` (**`14/14 PASS`**).

*Snapshot `maarif_keuangan_test` BEFORE vs AFTER Independent Verification:*

| Metrik `maarif_keuangan_test` | BEFORE (`02:50:49 UTC`) | AFTER (`03:19:17 UTC`) | Delta |
|---|---:|---:|---:|
| `migrations` | `73` | `73` | **`0`** |
| `organizations` | `1` (`LP-MAARIF-CLP`) | `1` (`LP-MAARIF-CLP`) | **`0`** |
| `immutability_triggers_enabled` | `15` | `15` | **`0`** |
| `immutability_triggers_disabled` | `0` | `0` | **`0`** |
| `users` | `25` | `25` | **`0`** |
| `journal_entries` | `1611` | `1611` | **`0`** |
| `funds` | `14` | `14` | **`0`** |
| `receivables` | `97` | `97` | **`0`** |
| `bank_transactions` | `1361` | `1361` | **`0`** |
| `payment_receipts` | `97` | `97` | **`0`** |
| `receivable_allocations` | `0` | `0` | **`0`** |
| `audit_logs` | `3719` | `3719` | **`0`** |
| Server-level temp `maarif_drill_*` DBs | `0` | **`1`** (`maarif_drill_20261229031616_eb405a`) | `+1` *(orphan dari flake `P157RestoreDrillTest`; sengaja tidak dihapus saat strict read-only audit)* |

---

## N. Frontend Verification (Verification J)

- **`npx vue-tsc --noEmit`:** `0` TypeScript errors.
- **`npm run build` (`vite build --configLoader native`):** `1,956 modules transformed`, built in `13.37s`, exit code `0`.
- **`npm run test -- --run` (Vitest):** **`Test Files 16 passed (16) | Tests 64 passed (64) | Duration 14.54s`**.

---

## O. Playwright E2E (Verification H & J)

- **Script Independen:** `<scratch>/p214r_independent_e2e.mjs` (SQLite terisolasi `<scratch>/e2e_p214r_indep.sqlite`, dihapus otomatis pasca-run; Laravel `127.0.0.1:8189` + Vite `127.0.0.1:5173`).
- **Hasil Aktual:** **`27/27` assertions `true`**, `console_errors = []`, `failed_requests = []`, exit code `0`, durasi `1m 54s`.
- Membuktikan B1–B5, strict DOM node identity (`===`) bebas remount pada seluruh mutasi, sinkronisasi data server real-time, serta reversal `ConfirmDialog` ≥ 10 karakter.

---

## P. Accounting Architecture Guardrails

*Terverifikasi secara statis & empiris:*
- Single Accounting Core (`JournalPostingService`, `postSystemAutomated()`, `journal_entry_sources`) utuh; nol shadow payment/accounting engine.
- Maker-Checker `DEC-002` tanpa self-approval dan tanpa bypass `SuperAdmin`.
- Isolasi COA `1210`, `21xx`, `2200`, `2300` serta pemisahan `PaymentReceipt` vs `CounterpartyCreditBalance` (`2200`) tetap utuh.
- Immutability triggers PostgreSQL `P14.4` (`15/15` enabled, `0` disabled), tenant isolation, fiscal period lock, BCMath/BigInt, canonical lock order `P21.3`, dan pengecualian permanen `RINCIAN MAKMUR (R14/L3)` terjaga 100%.

---

## Q. Findings & Residual Risks

| ID | Severitas | Scope | Bukti & Analisis |
|---|---|---|---|
| **`OBS-P157-01`** | **Medium (Ops/Test Flake — Out of Scope P21.4R)** | `P15.7` (`PostgresRestoreDrillService::dropDrillDatabase()`, tidak diubah pada P21.4R) | Saat `P157RestoreDrillTest` berjalan di dalam full regression (`task-1340`), seluruh 8/8 integrity check lulus (`all_checks_passed: true`), namun `dropDrillDatabase()` gagal (`cleaned_up: false`) dengan error PostgreSQL aktual di `jobs.log`: `ERROR: permission denied to terminate process — Only roles with the SUPERUSER attribute may terminate processes of roles with the SUPERUSER attribute`. Penyebab: query `pg_terminate_backend` tidak menyertakan `AND backend_type = 'client backend'`, sehingga gagal ketika `autovacuum worker` superuser aktif di DB drill sementara, meninggalkan `maarif_drill_20261229031616_eb405a`. |
| **`OBS-D04-01`** | **Low (Informational — Out of Scope `linkBankTransaction`)** | `PaymentReceiptService::registerFromBankTransaction():42` | Endpoint `POST /api/v1/payment-receipts/{id}/link-bank-transaction` (`D-04`) sudah 100% mengembalikan structured `404 BANK_TRANSACTION_NOT_FOUND`, namun jalur lama `registerFromBankTransaction()` masih memakai `->firstOrFail()`. Dapat diselaraskan ke `BankTransactionNotFoundException` pada fase hygiene mendatang. |
| **`OBS-P210-01`** | **Low (Pre-Existing Backlog)** | `P21.0` 5 legacy PG test suites | Residual test data lama pada `maarif_keuangan_test` tetap tidak tersentuh (`0` delta dari P21.4R). |

**Zero Critical / High / Major findings pada seluruh ruang lingkup P21.4R.**

---

## R. Final Acceptance Verdict

### **`CONDITIONAL ACCEPTED`**

**Dasar Keputusan:**
1. **Seluruh 8/8 target remediasi P21.4R (`D-01`, `D-02`, `D-03`, `D-04`, `B-01`, `C-M1`, `C-M2`, `F-M1`) terverifikasi independen `100% PASS`** tanpa satu pun cacat keamanan, integritas data, akuntansi, maupun UI.
2. **Seluruh `868/868` test fungsional/akuntansi SQLite, `14/14` live PostgreSQL 16.11 concurrency tests, `64/64` Vitest, `vue-tsc` + `vite build`, dan `27/27` real Playwright Chromium DOM-identity E2E lulus `100%`**, dengan **`0` delta** pada `maarif_keuangan_test` dan **`0` akses** ke `maarif_keuangan`.
3. Status ditetapkan **`CONDITIONAL ACCEPTED`** (bukan `FINAL ACCEPTED` tanpa syarat) secara ketat berdasarkan kriteria #9 karena full runner `--filter "^((?!PostgreSql).)*$"` mencatat `1` kegagalan intermiten di luar scope P21.4R (`P157RestoreDrillTest` autovacuum superuser cleanup race — `OBS-P157-01`) dan meninggalkan 1 database drill sementara `maarif_drill_20261229031616_eb405a`.

**Kondisi Penutupan untuk Naik ke `FINAL ACCEPTED` / Melanjutkan Wave Berikutnya:**
- Product Owner menyetujui bahwa `OBS-P157-01` ditangani sebagai perbaikan ops terpisah (drop `maarif_drill_20261229031616_eb405a` + tambah `AND backend_type = 'client backend'` di `PostgresRestoreDrillService::dropDrillDatabase()`), ATAU mengesahkan penerimaan P21.4R langsung dengan `OBS-P157-01` dicatat di backlog ops.

**HARD STOP:** Verifikasi independen selesai tanpa mengubah satu pun file implementasi/test/schema/config/Git. Menunggu keputusan eksplisit Product Owner.
