# P21.4 — FINAL ACCEPTANCE CLOSURE & INDEPENDENT VERIFICATION REPORT

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Phase:** `P21.4` — Madrasah Payment Center & Atomic Multi-Invoice Allocation (`P0-04`)  
**Mode:** Independent Verification, Evidence-Based, Strict Read-Only Audit (Zero Source/Test/Schema/Git Changes)  
**Audit Target:** `docs/phase_21/P21_4_IMPLEMENTATION_REPORT.md` + Source Code, Tests, SQLite, PostgreSQL 16.11, & Real Chromium Browser E2E  
**Verification Date:** 29 Desember 2026  

---

## A. Executive Summary

Verifikasi independen menyeluruh terhadap implementasi `P21.4A`–`P21.4D` telah dieksekusi lintas seluruh 6 area wajib (**A–F**) tanpa mengubah satu pun file source code, test, konfigurasi, schema/migration, maupun status Git, dan tanpa menyentuh database produksi `maarif_keuangan`.

| Area Verifikasi | Hasil Independen | Ringkasan Bukti |
|---|---|---|
| **A. Full SQLite Backend Regression** | **PASS** | **1 eksekusi penuh bersih:** `864/864 PASS`, `7.434` assertions, `0` failure, `0` error, `0` skipped, `0` incomplete (`12m 52s`) |
| **B. Playwright Browser E2E (Chromium)** | **MAJOR DEFECT (`B-01`)** | B1–B5 dieksekusi nyata di Chromium pada SQLite terisolasi (`0` JS console errors, `0` HTTP 5xx), namun membuktikan bug remount `ReceivablesView.vue:79` yang menghapus kartu *Bukti Pembayaran Terkonfirmasi* & mereset madrasah segera setelah mutasi berhasil |
| **C. Batch Idempotency & Persistence** | **PASS** *(2 minor obs)* | Same-key replay (`200`), payload conflict (`409 IDEMPOTENCY_CONFLICT`), PG concurrent duplicate (`5/5 PASS`), & **cross-process persistence** terbukti melintasi 3 boot proses PHP independen |
| **D. Bank Transaction Linking Security** | **BLOCKED (`D-01`, `D-02`, `D-03`)** | Empiris membuktikan **2 Critical Blockers** (`D-01` cross-counterparty lapping `RSK-06` HTTP `200`; `D-02` mutasi receipt `cash` 1110 → `bank_transfer` HTTP `200`) + **1 Major Finding / Open Decision** (`D-03` silent overwrite nominal Rp 1 jt → Rp 50 jt HTTP `200`) + **1 Minor Finding** (`D-04`) |
| **E. Audit 24 Legacy Test Files** | **PASS** | `23` `SAFE FIXTURE UPDATE` + `1` `VALID EXPECTATION UPDATE` (`PaymentReceiptApiTest.php`); `0` `SUSPICIOUS`, `0` `BLOCKER`; **0 assertion dilemahkan/dihapus** |
| **F. `open_only` Status Contract** | **PASS** *(1 minor obs)* | Keempat status (`issued`, `partially_paid`, `overdue`, `outstanding`) terbukti enum persisted sah & sesuai PostgreSQL CHECK `chk_receivables_status`; seluruh 10 enum + edge case `outstanding=0.00` lulus uji HTTP |

### Kesimpulan Akhir

**FINAL ACCEPTANCE VERDICT: `NOT ACCEPTED / BLOCKED`**

Walaupun **Full SQLite Regression (`864/864 PASS`)**, **Batch Idempotency Cross-Process**, **Audit 24 Legacy Test Files**, dan **`open_only` Status Contract** seluruhnya terbukti **PASS**, dua celah kritis verifikasi pembayaran & integritas data pada endpoint `POST /api/v1/payment-receipts/{id}/link-bank-transaction` (**`D-01`** dan **`D-02`**) serta satu cacat mayor UI pada `ReceivablesView.vue` (**`B-01`**) dan satu open decision mismatch nominal (**`D-03`**) memblokir status `FINAL ACCEPTED`. Seluruh temuan bersifat terlokalisasi dan dapat diremediasi secara bedah tanpa migration baru setelah mendapat otorisasi eksplisit Product Owner.

---

## B. Repository Integrity

| Item | Sebelum Verifikasi | Sesudah Verifikasi |
|---|---|---|
| **Branch** | `main` | `main` |
| **HEAD Commit** | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` |
| **Migration Count** | `73` | `73` (`0` migration baru) |
| **Tracked Modified Files (`P21.1`–`P21.4`)** | 56 file modified (utuh, uncommitted) | 56 file modified (**identik, 0 byte berubah**) |
| **Untracked Files / Folders** | `Sumber/`, `feature_gap_audit/`, `financial_forensic_july/`, `financial_forensic_july_supplemental/`, `docs/phase_21/`, + file baru `P21.1`–`P21.4` | Identik, hanya ditambah 1 deliverable wajib: `docs/phase_21/P21_4_FINAL_ACCEPTANCE_CLOSURE_REPORT.md` |
| **PostgreSQL `maarif_keuangan_test` Snapshot** | `2026-12-29 01:42:02 UTC`: `73` migrations, `1` org (`LP-MAARIF-CLP`), `15/15` triggers enabled (`0` disabled), `users=25, journal_entries=1611, funds=14, receivables=97, bank_transactions=1361, audit_logs=3719` | `2026-12-29 01:54:52 UTC`: **Identik (`delta = 0` di seluruh tabel & trigger)** |
| **Production DB `maarif_keuangan`** | Tidak pernah diakses | Tidak pernah diakses (`0` koneksi) |

**Konfirmasi:** Tidak ada file source code, test, konfigurasi, schema, maupun riwayat Git yang diubah selama proses verifikasi independen ini. Skrip uji sementara hanya dieksekusi pada direktori scratch terisolasi di luar repository (`<appDataDir>/brain/<conversation-id>/scratch/`) dan file SQLite sementara dibersihkan kembali.

---

## C. SQLite Regression Evidence (Verification A)

Satu eksekusi penuh tunggal dijalankan langsung terhadap seluruh test tree SQLite pada kondisi repository aktual (tanpa menjumlahkan run parsial):

- **Command:**
  ```powershell
  php "backend\vendor\phpunit\phpunit\phpunit" --configuration "backend\phpunit.xml" --filter "^((?!PostgreSql).)*$"
  ```
- **Output Aktual Test Runner:**
  ```json
  {"tool":"phpunit","result":"passed","tests":864,"passed":864,"assertions":7434,"duration_ms":768862}
  ```
- **Ringkasan Numerik:**
  - **Total Tests Executed:** `864` (seluruh 149 file SQLite: 125 Feature + 24 Unit)
  - **Passed:** **`864`**
  - **Failed:** **`0`**
  - **Errors:** **`0`**
  - **Skipped / Incomplete:** **`0`**
  - **Total Assertions:** **`7.434`**
  - **Duration:** **`768.862 ms` (`12m 52s`)**
- **Audit Perubahan Fixture `P175` & `P178`:**
  - `P175TuitionMatrixReportAndApiTest.php` (+3 baris): hanya menambahkan `VerifiedBankReceiptHelper::createVerifiedBankTx(...)` dan `'bank_transaction_id' => $btP175->id` pada setup `PaymentReceipt::create()`. Seluruh assertion matrix report, tie-out subledger, dan export PDF/XLSX tidak berubah.
  - `P178AdversarialTuitionSecurityTest.php` (+5 baris): hanya menambahkan `bank_transaction_id` Cash-In terverifikasi pada setup `REC-SEC-001` dan `REC-SEC-002`. Seluruh assertion keamanan (magic-byte spoof, macro `.xlsm`, self-allocation `422`, negative amount, inflated amount, replay idempotency conflict) tetap utuh 100%.

**Verdict Verification A:** **`PASS`**

---

## D. Playwright Browser E2E Evidence (Verification B)

### Environment Non-Production Terisolasi
- **Browser:** Headless Chromium (`C:\Users\user\AppData\Local\ms-playwright\chromium-1234\chrome-win64\chrome.exe`) via `playwright` dari `frontend/node_modules`.
- **Backend Lokal:** `php artisan serve --host=127.0.0.1 --port=8189` dengan `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=<scratch>/e2e_p214.sqlite` (100% terisolasi; 0 akses ke `maarif_keuangan` maupun `maarif_keuangan_test`).
- **Frontend Lokal:** `npx vite --host 127.0.0.1 --port 5173 --configLoader native` dengan `VITE_API_PROXY_TARGET=http://127.0.0.1:8189`.
- **Akun Uji Terisolasi:** `op.e2e@test.local` (`ACCOUNTING_OPERATOR`) dan `app.e2e@test.local` (`APPROVER` + `journal.reverse`).
- **Artifak Screenshot Terverifikasi (di direktori scratch):** `e2e_b1_payment_center.png`, `e2e_b2_cash_multi_alloc.png`, `e2e_b4_park_credit_confirmed.png`, `e2e_b5_reversal_confirm_dialog.png`, `e2e_b5_after_reversal.png`.

### Hasil Skenario E2E B1–B5

| Skenario | Hasil Aktual di Chromium | Bukti & Observasi |
|---|---|---|
| **B1. Payment Center** | **PASS** | Tab #1 adalah `Penerimaan Pembayaran` (aktif otomatis); 0 menu sidebar baru; tabel *Alokasi Multi-Tagihan Terbuka* menampilkan tepat `Tagihan Terbuka (3)` (`INV-00001` Modul MI `issued`, `INV-00002` LKS `partially_paid` badge `Dibayar Sebagian`, `INV-00003` SK Guru `issued`); `INV-00004` (`paid`) dan `INV-00005` (`draft`) **tidak muncul** di daftar tagihan terbuka (`INV-00004` hanya muncul di panel *Riwayat Alokasi Terbaru* di bagian bawah, sesuai ekspektasi). |
| **B2. Pembayaran Cash & `keep_unallocated`** | **PASS** | Tab `Pembayaran Tunai (Kas 1110)` hanya menampilkan rekening kas `Kas Tunai Kantor 1110` (`cash_uses_1110_only=true`). Operator mencatat penerimaan tunai `Rp 1.500.000`, langsung terblokir oleh banner `Maker-Checker (DEC-002)` (`Konfirmasi & Posting Alokasi` disabled). Approver mengalokasikan `Rp 1.000.000` (Modul) + `Rp 300.000` (LKS) dengan opsi `keep_unallocated` → tampil kartu `Bukti Pembayaran Terkonfirmasi · TERKONFIRMASI`, `Rp 1.300.000,00` dialokasikan dan `Rp 200.000,00` sisa belum dialokasikan. |
| **B3. Transfer Unverified & Linking** | **PASS (dengan catatan `B-01`)** | Operator mencatat klaim transfer `Rp 5.000.000` tanpa mutasi → tampil kartu `Bukti Penerimaan Sementara (BELUM TERKONFIRMASI)`, tidak bisa dipakai alokasi; klik `Hubungkan Mutasi Bank` → pilih `BRI-E2E-5M` → berhasil membuka bukti `Rp 5.000.000,00` untuk Approver. |
| **B4. Multi-Invoice & `park_as_credit` (`2200`)** | **PASS (dengan cacat UX `B-01`)** | Approver mengalokasikan `Rp 5.000.000` ke 3 tagihan (`1.000.000 + 1.700.000 + 2.000.000 = Rp 4.700.000,00`) + radio `Parkir ke Saldo Kredit (Akun 2200)` → tampil `Bukti Pembayaran Terkonfirmasi`, `Total dialokasikan: Rp 4.700.000,00`, `Saldo Kredit 2200: Rp 300.000,00`, dan `Sisa Belum Dialokasi` tidak mencantumkan Rp 300.000 (eksklusivitas terjaga). **Namun** setelah `loadSchoolContext()` selesai dan `emit('changed')` terpicu, `:key="pc-${refreshKey}"` di `ReceivablesView.vue:79` menghancurkan & me-remount komponen sehingga kartu bukti cetak tersebut langsung hilang dari layar! |
| **B5. Reversal `ConfirmDialog` & Stabilitas UI** | **PARTIAL / DEFECT `B-01`** | Klik `Reverse` membuka `ConfirmDialog` dengan ringkasan dampak; input `"pendek"` (<10 karakter) diblokir alert `Alasan pembalikan (reversal) wajib diisi minimal 10 karakter.`; input valid menghasilkan `POST /api/v1/receivable-allocations/{id}/reverse` → **`HTTP 200`** (`"Alokasi pembayaran berhasil dibalikkan dan jurnal pembalik telah diposting."`), `console_errors = []`, `failed_requests = []`. **Namun** seperti B4, `emit('changed')` me-remount seluruh `MadrasahPaymentCenterPanel` sehingga dropdown `Madrasah Aktif *` ter-reset ke `-- Pilih Madrasah --` (`e2e_b5_after_reversal.png`). |

### Cacat Nyata Ditemukan di Browser E2E — **`B-01` (MAJOR UI/UX DEFECT)**
- **Lokasi:** `frontend/src/views/receivables/ReceivablesView.vue:79,81`:
  ```vue
  <MadrasahPaymentCenterPanel v-if="activeTab === 'payment-center'" :key="`pc-${refreshKey}`" @changed="handleChanged" />
  <PaymentReceiptsAndAllocationsPanel v-else-if="activeTab === 'payments'" :key="`pay-${refreshKey}`" @changed="handleChanged" />
  ```
- **Dampak Operasional:** Setiap mutasi sukses di Payment Center (catat kas/mutasi, link bank, posting multi-alokasi, reversal) memanggil `emit('changed')` → `refreshKey++` → Vue menghancurkan instance komponen sehingga **kartu Bukti Pembayaran Terkonfirmasi (`lastBatchResult`, tombol *Cetak Bukti* / *Salin Ringkasan*) dan kartu Klaim Sementara (`lastUnverifiedClaim`) ikut terhapus** dan pilihan madrasah ter-reset sementara.
- **Rekomendasi Perbaikan (menunggu izin PO):** Hapus `:key="pc-${refreshKey}"` dan `:key="pay-${refreshKey}"` dari panel yang memancarkan `@changed` (cukup pertahankan `:key="ag-${refreshKey}"` pada `CreditAndAgingPanel` atau refresh internal `loadSchoolContext()` yang sudah ada).

---

## E. Batch Idempotency Evidence (Verification C)

### Arsitektur Penyimpanan Persisten
Audit langsung atas `AllocateMultiPaymentDTO.php`, `BatchIdempotencyConflictException.php`, `PaymentAllocationEngine::allocateMulti()` (`lines 562–839`), dan `PaymentAllocationController::storeMulti()` (`lines 139–196`) mengonfirmasi bahwa **zero penyimpanan in-memory/cache digunakan**. Seluruh state idempotency disimpan secara persisten dan atomik di dalam satu transaksi database:
1. **`receivable_allocations.idempotency_key` (`VARCHAR(100)`):** Setiap baris alokasi menyimpan `"mb:" . substr(hash('sha256', $idempotencyKey), 0, 24) . ":" . $receivableId`, dilindungi PostgreSQL partial unique index eksisting `uk_alloc_org_idempotency` (`organization_id, idempotency_key`).
2. **`payment_receipts.metadata` (JSON):** Menyimpan `metadata['multi_batches'][$batchKeyHash]` berisi `idempotency_key`, `payload_hash` (SHA-256 kanonik atas `payment_receipt_id`, `allocations` terurut `receivable_id ASC`, `remaining_action`, dan `allocation_date`), `remaining_action`, `allocation_ids`, `credit_balance_id`, dan `executed_at`.
3. **Serialisasi Transaksi:** Level 0 `fiscal_periods FOR UPDATE` + Level 1 `payment_receipts FOR UPDATE` menserialisasi eksekusi konkuren sebelum pengecekan idempotency Step 5 dijalankan.

### Bukti Pengujian C1–C4

| Uji | Bukti Eksekusi Aktual | Status |
|---|---|---|
| **C1. Same Key + Same Payload** | `P21_4_PaymentCenterAndMultiInvoiceTest::test_batch_idempotency_replays_200_on_identical_payload_and_returns_409_on_conflict`: request ulang (bahkan dengan urutan array `allocations` dibalik) mengembalikan **`HTTP 200`**, `data.replayed = true`, `allocation_ids` identik, dan **`0` jurnal baru**. | **PASS** |
| **C2. Same Key + Different Payload** | Request ulang dengan nominal berbeda (`750000.00` vs `500000.00`) atau `payment_receipt_id` berbeda mengembalikan **`HTTP 409`** + `error = "IDEMPOTENCY_CONFLICT"` + `0` mutasi allocation/journal. | **PASS** |
| **C3. Concurrent Duplicate (PostgreSQL 16.11)** | `PostgreSqlP214MultiInvoiceConcurrencyTest`: 2 worker PHP paralel simultan dengan key & payload identik → tepat 1 `replayed=false` & 1 `replayed=true`, tepat `3` baris `receivable_allocations`, `0` deadlock, GL `1210` tie-out `0.00`; 2 worker paralel dengan payload berbeda → 1 sukses, 1 `BatchIdempotencyConflictException` (`409`). | **PASS** |
| **C4. Persistence Across Process Restart** | Harness independen (`p214_independent_verify.php`) menjalankan 3 proses PHP terpisah (`proc_open` dengan fresh Laravel boot & koneksi SQLite file terpisah):<br>• `proc1_first`: `ok=true, replayed=false, alloc_ids=[1,2], total_alloc_rows=2`<br>• `proc2_fresh_boot_replay`: `ok=true, replayed=true, alloc_ids=[1,2], total_alloc_rows=2`<br>• `proc3_fresh_boot_conflict`: `ok=false, exception=BatchIdempotencyConflictException` | **PASS** |

### Minor Observations pada Idempotency (Non-Blocking)
- **`C-M1` (Client Retry Key):** `MadrasahPaymentCenterPanel.vue:474` membuat `p214-mc-${activeReceipt.value.id}-${Date.now()}` pada setiap klik *submit*. Jika terjadi *network timeout* lalu staf menekan submit ulang, timestamp baru menghasilkan key baru (walaupun backend tetap aman dari over-allocation berkat validasi sisa receipt & outstanding, praktik terbaik adalah mempertahankan satu draft key hingga form berubah/sukses).
- **`C-M2` (Cross-Period + Cross-Receipt + Disjoint-Invoice Race):** Jika dua request konkuren secara bersamaan menggunakan satu `Idempotency-Key` yang sama untuk **2 receipt berbeda**, **2 periode fiskal berbeda**, dan **invoice yang saling lepas**, keduanya mengunci baris L0/L1 yang berbeda sehingga tidak bertabrakan pada unique index `mb:<hash>:<invId>`. Setelah salah satu commit, request berikutnya tetap tertangkap `409` oleh query `LIKE 'mb:<hash>:%'`.

---

## F. Bank Transaction Linking Security (Verification D)

Audit kode `PaymentReceiptService::linkBankTransaction()` (`lines 258–357`) dan `PaymentReceiptController::linkBankTransaction()` (`lines 129–156`), dibuktikan secara empiris melalui harness HTTP independen (`p214_independent_verify.php`) terhadap seluruh **10 skenario negatif wajib**:

| # | Skenario Negatif | Ekspektasi Keamanan | Hasil Aktual (`HTTP` + State DB) | Verdict |
|---|---|---|---|---|
| **1** | `BankTransaction` bukan Cash-In (`direction = OUT`) | Ditolak `422`, rollback, receipt tetap `null` | **`HTTP 422`** (`Hanya transaksi mutasi bank masuk (Cash-In)...`), `receipt_linked = null` | **PASS** |
| **2** | `BankTransaction` sudah dipakai `PaymentReceipt` lain | Ditolak `409`, rollback, receipt #2 tetap `null` | **`HTTP 409`** (`Sumber pembayaran BankTransaction #2 telah digunakan...`), `receipt2_linked = null` | **PASS** |
| **3** | `BankTransaction` dari tenant/organisasi berbeda | Ditolak `403`, rollback, receipt tetap `null` | **`HTTP 403`** (`BankTransaction #3 belongs to organization 2...`), `receipt_linked = null` | **PASS** |
| **4** | **`BankTransaction` tidak sesuai madrasah/counterparty penerima** (`bankTx.counterparty_id = School B`, `receipt.counterparty_id = School A`) | Ditolak `422` (mencegah cross-madrasah lapping `RSK-06`) | **`HTTP 200` — TERHUBUNG!** `receipt_counterparty = 1`, `bank_tx_counterparty = 2`, `receipt_linked_to = 4`! | **BLOCKER (`D-01`)** |
| **5** | **Nominal `BankTransaction` tidak sesuai nominal klaim receipt** (`50.000.000` vs `1.000.000`) | Ditolak `422` atau wajib konfirmasi eksplisit (konsisten dgn `registerManual()`) | **`HTTP 200` — SILENT OVERWRITE!** `before_amount = 1000000.00` ditimpa diam-diam menjadi `after_amount = 50000000.00`! | **MAJOR / OPEN DECISION (`D-03`)** |
| **6** | `BankTransaction` tidak valid / tidak ditemukan (`999999`) | Ditolak `404` dengan pesan domain terstruktur | **`HTTP 404`** (via Laravel `ModelNotFoundException` default, pesan mentah bahasa Inggris `No query results for model [App\Domain\Bank\Models\BankTransaction].`) | **MINOR (`D-04`)** |
| **7** | `PaymentReceipt` sudah linked (`bank_transaction_id !== null`) | Ditolak `422` untuk tx berbeda; aman untuk tx sama | **`HTTP 422`** untuk tx berbeda (`sudah terhubung ke mutasi bank #2`); **`HTTP 200`** idempoten untuk tx sama | **PASS** |
| **8a** | **`PaymentReceipt` bukan transfer (`payment_method = cash`, Kas `1110`, `status = identified`)** | Ditolak `422` — receipt tunai tidak boleh diubah menjadi transfer bank! | **`HTTP 200` — RECEIPT TUNAI DIMUTASI!** `method_after = "bank_transfer"`, `bank_account_after = 2` (Giro), `linked_to = 7`! | **BLOCKER (`D-02`)** |
| **8b** | `PaymentReceipt` berstatus `rejected` (atau sudah ada `allocated_amount > 0`) | Ditolak `422` | **`HTTP 422`** (`berstatus REJECTED` / `sudah memiliki alokasi`) | **PASS** |
| **9** | Dua request linking bersamaan ke 1 `BankTransaction` | Tepat 1 sukses, 1 ditolak `409`, 0 duplikasi | Terbukti di live PG 16.11 (`PostgreSqlP214MultiInvoiceConcurrencyTest::test_pg_concurrent_link_bank_transaction_enforces_single_winner_409`): 1 sukses, 1 `DuplicatePaymentSourceException` (`409`), DB count = `1` | **PASS** |
| **10** | Linking gagal di tengah transaksi | Atomic rollback penuh via `DB::transaction()` | Seluruh operasi dalam 1 `DB::transaction()`, exception membatalkan mutasi & audit log | **PASS** |

### Analisis Root Cause Blocker `D-01` & `D-02`
- **`D-01` (`PaymentReceiptService.php:258–345`):** Tidak terdapat validasi `if ($bankTx->counterparty_id !== null && $receipt->counterparty_id !== null && (int) $bankTx->counterparty_id !== (int) $receipt->counterparty_id)` sebelum menghubungkan. Akibatnya, dana mutasi milik Madrasah B dapat dihubungkan ke klaim milik Madrasah A lalu melunasi tagihan Madrasah A (pelanggaran `RSK-06`).
- **`D-02` (`PaymentReceiptService.php:296–340`):** Tidak terdapat guard `if ($receipt->payment_method === PaymentMethod::CASH)` maupun pembatasan bahwa hanya receipt transfer yang belum terverifikasi (`status === REQUIRES_REVIEW` dan `bank_transaction_id === null`) yang boleh di-link. Akibatnya, receipt Kas Tunai (`1110`) yang belum dialokasikan dapat dibajak menjadi `bank_transfer` via endpoint API.
- **`D-03` (`PaymentReceiptService.php:326–331`):** `linkBankTransaction()` secara diam-diam menimpa `$receipt->amount` dan `$receipt->unallocated_amount` dengan `$bankTx->amount` walaupun selisihnya ekstrem (Rp 1 juta → Rp 50 juta). Memerlukan keputusan Product Owner apakah mismatch nominal harus ditolak keras `422` (seperti `registerManual()`) atau membutuhkan flag eksplisit `allow_amount_sync: true`.

---

## G. Legacy Test Audit — Seluruh 24 File Test (Verification E)

Audit `git diff` menyeluruh terhadap seluruh **24 file test** (22 tracked legacy + 2 file test `P21.3`) dan `backend/tests/Support/VerifiedBankReceiptHelper.php` (plus 1 file test frontend `p12_5ReceivablesAndFunds.spec.ts`):

- **Audit `VerifiedBankReceiptHelper.php`:** Murni test-only helper (di namespace `Tests\Support`) yang membuat baris `BankTransaction` Cash-In (`direction = IN`) lalu memanggil `PaymentReceiptService::registerManual()` dengan `bank_transaction_id` valid. **Tidak melemahkan atau melewati satu pun production guard.**
- **Audit Perubahan Assertion:** Dari 24 file, **0 assertion bisnis/keamanan dihapus atau dilemahkan**, **0 test di-skip**, dan **0 test negatif diubah menjadi positif**. Satu-satunya file dengan perubahan ekspektasi adalah `PaymentReceiptApiTest.php`, yang justru **memperketat** test agar secara eksplisit memverifikasi aturan baru `DEC-P214-02` (`bank_transfer` tanpa mutasi → `requires_review`; `cash` pada `TYPE_CASH` → `identified`).

| # | File Test | Perubahan Aktual | Perubahan Assertion | Dampak Security / Accounting | Verdict |
|---|---|---|---|---|---|
| 1 | `tests/Unit/PaymentReceiptServiceTest.php` | Tambah rekening `TYPE_CASH` pada test manual cash; pakai `VerifiedBankReceiptHelper` pada setup `markRequiresReview` | Tidak ada assertion dihapus/dilemahkan | Memperkuat validasi Cash `TYPE_CASH` & `DEC-P214-02` | **SAFE FIXTURE UPDATE** |
| 2 | `tests/Unit/PaymentAllocationEngineTest.php` | Ganti 6 setup `registerManual` + 2 `PaymentReceipt::create` agar menyertakan `BankTransaction` Cash-In | 0 perubahan assertion | Utuh (SoD, mismatch, cross-tenant, reversal, anti-double-bank-debit tetap teruji penuh) | **SAFE FIXTURE UPDATE** |
| 3 | `tests/Unit/CreditBalanceServiceTest.php` | Ganti 5 setup `registerManual` + 3 `PaymentReceipt::create` (H01/M02) dengan Cash-In `BankTransaction` | 0 perubahan assertion | Utuh (fail-closed H01, partial 2200 M02, SoD SuperAdmin, idempotency M03 utuh) | **SAFE FIXTURE UPDATE** |
| 4 | `tests/Unit/PartialPaymentAndOverpaymentTest.php` | Update helper `createReceipt()` + 3 `PaymentReceipt::create` Condition B dengan Cash-In `BankTransaction` | 0 perubahan assertion | Utuh (anti-double-debit 2200, negative/inactive actor, overpayment utuh) | **SAFE FIXTURE UPDATE** |
| 5 | `tests/Unit/ReceivableAgingAndReconciliationTest.php` | Ganti 5 `registerManual` + 1 `PaymentReceipt::create` (`RCP-HIST-2200-001`) dengan Cash-In `BankTransaction` | 0 perubahan assertion | Utuh (historical as-of aging & 1210/2200 tie-out utuh) | **SAFE FIXTURE UPDATE** |
| 6 | `tests/Unit/ReceivableWaiverAndPeriodCloseTest.php` | Ganti 2 `registerManual` dengan `VerifiedBankReceiptHelper` | 0 perubahan assertion | Utuh (waiver Dr 5100/Cr 1210 & period close gate utuh) | **SAFE FIXTURE UPDATE** |
| 7 | `tests/Feature/PaymentReceiptApiTest.php` | `test_can_create_manual_payment_receipt_via_api` dipecah memverifikasi (a) `bank_transfer` tanpa mutasi → `requires_review` (`DEC-P214-02`) dan (b) `cash` pada `TYPE_CASH` → `identified` | Ekspektasi status `bank_transfer` tanpa mutasi diperketat dari `identified` → `requires_review`, plus tambahan 4 assertion untuk `cash` | Memverifikasi langsung kebijakan baru `DEC-P214-02` pada endpoint API | **VALID EXPECTATION UPDATE** |
| 8 | `tests/Feature/PaymentAllocationApiTest.php` | Ganti 6 setup `registerManual` dengan helper `createVerifiedReceipt()` | 0 perubahan assertion | Utuh (mismatch 422, SoD 403, reversal 200 utuh) | **SAFE FIXTURE UPDATE** |
| 9 | `tests/Feature/P85PartialOverpaymentCreditAgingApiTest.php` | Update helper `createReceipt()` + 1 `PaymentReceipt::create` (`9001`) dengan Cash-In `BankTransaction` | 0 perubahan assertion | Utuh (RBAC, SoD, period lock 409, tenant isolation, GL 1210/2200 utuh) | **SAFE FIXTURE UPDATE** |
| 10 | `tests/Feature/AdversarialReceivableSecurityTest.php` | Update helper `createReceiptA()`, `receiptB` (RSK-08), & `RCP-RSK17-FAKE` dengan Cash-In `BankTransaction` | 0 perubahan assertion | Utuh (seluruh 20 risiko RSK-01..RSK-20 tetap diuji tanpa pengurangan) | **SAFE FIXTURE UPDATE** |
| 11 | `tests/Feature/GoldenGateReceivableTestSuiteTest.php` | Ganti 5 `registerManual` + 1 `PaymentReceipt::create` (`RCP-GG8-S6-001`) dengan Cash-In `BankTransaction` | 0 perubahan assertion | Utuh (seluruh 10 skenario akuntansi Phase 8 + tie-out 0.00 utuh) | **SAFE FIXTURE UPDATE** |
| 12 | `tests/Feature/GoldenGateReportTestSuiteTest.php` | Ganti 1 `registerManual` (Scenario 4) dengan `VerifiedBankReceiptHelper` | 0 perubahan assertion | Utuh (free cash & 2200 deduction utuh) | **SAFE FIXTURE UPDATE** |
| 13 | `tests/Feature/P146FullBackendE2ELifecycleTest.php` | Kirim `bank_transaction_id` Cash-In valid ke `POST /api/v1/payment-receipts` | 0 perubahan assertion | Memperkuat E2E agar melalui jalur `DEC-P214-02` resmi | **SAFE FIXTURE UPDATE** |
| 14 | `tests/Feature/P175TuitionMatrixReportAndApiTest.php` | Tambah `bank_transaction_id` Cash-In pada fixture `REC-P175-001` | 0 perubahan assertion | Utuh (matrix tie-out & export PDF/XLSX utuh) | **SAFE FIXTURE UPDATE** |
| 15 | `tests/Feature/P178AdversarialTuitionSecurityTest.php` | Tambah `bank_transaction_id` Cash-In pada fixture `REC-SEC-001` & `REC-SEC-002` | 0 perubahan assertion | Utuh (seluruh tes adversarial tuition utuh) | **SAFE FIXTURE UPDATE** |
| 16 | `tests/Feature/P20_6_AllocationPolicyEngineTest.php` | Ganti 1 `registerManual` dengan `VerifiedBankReceiptHelper` | 0 perubahan assertion | Utuh (Full-Settlement Gate & supplier advance utuh) | **SAFE FIXTURE UPDATE** |
| 17 | `tests/Feature/AllocationPolicyApiTest.php` | Ganti 1 `registerManual` dengan `VerifiedBankReceiptHelper` | 0 perubahan assertion | Utuh (RBAC, SoD, gate 422 utuh) | **SAFE FIXTURE UPDATE** |
| 18 | `tests/Feature/P21_3_AllocationPrecisionAndFullSettlementGateTest.php` | Ganti 9 `registerManual` dengan `VerifiedBankReceiptHelper` | 0 perubahan assertion | Utuh (presisi 4 desimal, 4 jalur gate, relock, restore utuh) | **SAFE FIXTURE UPDATE** |
| 19 | `tests/Feature/PostgreSqlP146FullE2ELifecycleTest.php` | Kirim `bank_transaction_id` Cash-In valid ke `POST /api/v1/payment-receipts` | 0 perubahan assertion | Utuh (10-modul PG E2E utuh) | **SAFE FIXTURE UPDATE** |
| 20 | `tests/Feature/PostgreSqlP20PhaseConcurrencyTest.php` | Ganti 1 `registerManual` dengan `VerifiedBankReceiptHelper` | 0 perubahan assertion | Utuh (PG concurrency Phase 20 utuh) | **SAFE FIXTURE UPDATE** |
| 21 | `tests/Feature/PostgreSqlP213AllocationConcurrencyTest.php` | Ganti 9 `registerManual` dengan `VerifiedBankReceiptHelper` | 0 perubahan assertion | Utuh (8 skenario PG concurrency P21.3 utuh) | **SAFE FIXTURE UPDATE** |
| 22 | `tests/Feature/PostgreSqlP85ConcurrencyAndIntegrationTest.php` | Update helper `createReceipt()` + 2 `PaymentReceipt::create` (`UNAPP`, `NON2200`) dengan Cash-In `BankTransaction` | 0 perubahan assertion | Utuh (13 skenario PG P8.5 utuh) | **SAFE FIXTURE UPDATE** |
| 23 | `tests/Feature/PostgreSqlP87ReconciliationAndWaiverTest.php` | Ganti 1 `registerManual` dengan `VerifiedBankReceiptHelper` | 0 perubahan assertion | Utuh (PG aging/waiver/reconciliation utuh) | **SAFE FIXTURE UPDATE** |
| 24 | `tests/Feature/PostgreSqlReceivableConcurrencyTest.php` | Ganti 2 `registerManual` dengan `VerifiedBankReceiptHelper` | 0 perubahan assertion | Utuh (PG locking & concurrency utuh) | **SAFE FIXTURE UPDATE** |

*Catatan tambahan:* File frontend `frontend/tests/components/p12_5ReceivablesAndFunds.spec.ts` juga diaudit dan diverifikasi **`SAFE FIXTURE UPDATE`** (hanya menambahkan `payment_method`, `bank_transaction_id: 901`, `counterparty_id: 1`, dan `status: 'partially_paid'` pada mock receipt/invoice tanpa mengubah assertion).

---

## H. `open_only` Status Contract (Verification F)

### Persisted Enum vs Derived Label
Audit `backend/app/Domain/Receivable/Enums/InvoiceStatus.php` dan migration PostgreSQL `2026_10_01_300000_upgrade_receivables_table_for_phase8.php:32` membuktikan:
- **Seluruh 10 kasus enum `InvoiceStatus` bersifat persisted di DB** (`chk_receivables_status CHECK (status IN ('draft', 'pending_approval', 'approved', 'issued', 'partially_paid', 'paid', 'overdue', 'cancelled', 'reversed', 'outstanding'))`).
- Keempat status dalam query `InvoiceService::list()` (`open_only=true`) — yaitu `issued`, `partially_paid`, `overdue`, dan `outstanding` — **bukan status karangan**; semuanya merupakan enum persisted sah dan identik 1:1 dengan `$eligibleStatuses` di `PaymentAllocationEngine::allocate()` dan `allocateMulti()`.
- Pada workflow operasional saat ini, status `overdue` tidak diubah otomatis oleh cron job (tagihan tetap `issued`/`partially_paid` di DB) sehingga UI **juga** menghitung label `Jatuh Tempo` secara turunan dari `due_date < today && outstanding_amount > 0`.

### Bukti Empiris HTTP `GET /api/v1/receivables?open_only=true` (11 Kasus Uji)

| Status Persisted / Kondisi Uji | `outstanding_amount` | Tampil di `open_only=true`? | Sesuai Kontrak? |
|---|---:|:---:|:---:|
| `draft` | `500000.00` | `false` | **PASS** |
| `pending_approval` | `500000.00` | `false` | **PASS** |
| `approved` | `500000.00` | `false` | **PASS** |
| `issued` | `500000.00` | **`true`** | **PASS** |
| `partially_paid` | `500000.00` | **`true`** | **PASS** |
| `overdue` (persisted) | `500000.00` | **`true`** | **PASS** |
| `outstanding` (legacy Phase 0–3) | `500000.00` | **`true`** | **PASS** |
| `paid` | `0.00` | `false` | **PASS** |
| `cancelled` | `500000.00` | `false` | **PASS** |
| `reversed` | `500000.00` | `false` | **PASS** |
| `issued` dengan `outstanding_amount = 0.00` | `0.00` | `false` | **PASS** |

- **Backward Compatibility:** Ketika `open_only` tidak dikirim, filter `status=...` dan `statuses=...` tetap berjalan persis seperti sebelumnya (`InvoiceService.php:622–636`, teruji di `P21_4_PaymentCenterAndMultiInvoiceTest`).
- **Minor Observation (`F-M1`):** Pada `MadrasahPaymentCenterPanel.vue:284–289`, `invoiceStatusBadge()` memeriksa `isInvoiceOverdue(inv)` (`due_date < today`) tetapi belum memeriksa `inv.status === 'overdue'` secara eksplisit. Jika suatu invoice memiliki status persisted `'overdue'` dengan `due_date` kosong/masa depan, label jatuh ke `'Belum Lunas'`.

---

## I. Architecture Guardrails Verification

| Guardrail Arsitektur | Status | Bukti Terverifikasi |
|---|---|---|
| Single Accounting Core (`JournalPostingService`) | **VERIFIED** | Zero shadow engine; seluruh posting lewat `JournalPostingService` & `journal_entry_sources` |
| `allocateMulti()` menggunakan `PaymentAllocationEngine::allocate()` | **VERIFIED** | `PaymentAllocationEngine.php:767–781` mengeksekusi tiap baris melalui `$this->allocate()` |
| Pemisahan `PaymentReceipt` vs `CounterpartyCreditBalance` (`2200`) | **VERIFIED** | Credit balance diaplikasikan via `CreditBalanceService::applyToInvoice()`, tidak pernah membuat `PaymentReceipt` baru |
| `postSystemAutomated()` tetap utuh | **VERIFIED** | `GoldenGateReceivableTestSuiteTest`, `P86BankMatchingAndAutoPostApiTest`, & `P21_3` lulus dalam `864/864` |
| Maker-Checker `DEC-002` (Zero `SuperAdmin` bypass) | **VERIFIED** | Terbukti di backend (`403` SuperAdmin self-allocate) & real Chromium E2E (`B2` tombol disabled) |
| Tenant Isolation | **VERIFIED** | Cross-tenant `allocateMulti` & `linkBankTransaction` (`D3`) ditolak `403`/`404` |
| Presisi BCMath (backend) & `BigInt`/`useMoney` (frontend) | **VERIFIED** | `0` `(float)`/`(double)`/`floatval(` pada file `P21.4`; seluruh kalkulasi UI memakai `useMoney()` BigInt |
| Lock Order `P21.3` (`fiscal_periods` → `payment_receipts` → `receivables ORDER BY id ASC`) | **VERIFIED** | Terbukti bebas deadlock pada `PostgreSqlP214MultiInvoiceConcurrencyTest` & `PostgreSqlP213AllocationConcurrencyTest` |
| Manual Journal Control Accounts (`1210`, `21xx`, `2200`, `2300`) | **VERIFIED** | `P21_2_ManualJournalControlAndReversalIntegrityTest` lulus dalam `864/864` |
| PostgreSQL Immutability (`15/15` triggers aktif) | **VERIFIED** | `pg_test_state_check.php`: `TRIGGERS_ENABLED=15`, `TRIGGERS_DISABLED=0` |
| Zero Migration Baru (`73` tetap) | **VERIFIED** | `(Get-ChildItem backend\database\migrations -Filter "*.php").Count === 73` |
| Zero Akses Database Produksi & Zero Perubahan Kode saat Audit | **VERIFIED** | `git status --short` & `maarif_keuangan_test` snapshot identik sebelum/sesudah |

---

## J. Findings & Open Decisions

### 1. Critical Blockers (Wajib Ditutup Sebelum `FINAL ACCEPTED`)
1. **`D-01` — Cross-Counterparty Lapping pada `linkBankTransaction()` (`RSK-06`):**
   - **Lokasi:** `backend/app/Domain/Receivable/Services/PaymentReceiptService.php:258–357`.
   - **Bukti:** `POST /api/v1/payment-receipts/{schoolAClaimId}/link-bank-transaction` dengan `bank_transaction_id` milik `School B` (`counterparty_id = 2`) mengembalikan **`HTTP 200`** dan menghubungkan mutasi Madrasah B ke klaim Madrasah A.
   - **Rekomendasi:** Tolak `HTTP 422` bila `$bankTx->counterparty_id !== null && $receipt->counterparty_id !== null && (int) $bankTx->counterparty_id !== (int) $receipt->counterparty_id` (dan jika `$receipt->counterparty_id === null` sedangkan `$bankTx->counterparty_id !== null`, validasi subjek & salin secara eksplisit atau tolak sesuai kontrak).
2. **`D-02` — Receipt Kas Tunai (`1110`) Dapat Dimutasi Menjadi `bank_transfer` via `linkBankTransaction()`:**
   - **Lokasi:** `backend/app/Domain/Receivable/Services/PaymentReceiptService.php:296–340`.
   - **Bukti:** `POST /api/v1/payment-receipts/{cashReceiptId}/link-bank-transaction` pada receipt `payment_method = 'cash'` (`Kas Tunai 1110`, `status = identified`) mengembalikan **`HTTP 200`** dan mengubahnya menjadi `payment_method = 'bank_transfer'` pada rekening Bank Giro.
   - **Rekomendasi:** Tolak `HTTP 422` bila `$receipt->payment_method === PaymentMethod::CASH` atau `$receipt->status !== PaymentReceiptStatus::REQUIRES_REVIEW` (hanya klaim transfer non-tunai yang belum terverifikasi dan belum dialokasikan yang boleh di-link).

### 2. Major Findings
3. **`B-01` — Self-Remount `ReceivablesView.vue` Menghapus Kartu Bukti Pembayaran & Mereset Madrasah:**
   - **Lokasi:** `frontend/src/views/receivables/ReceivablesView.vue:79,81`.
   - **Bukti:** Playwright Chromium E2E (`e2e_b4_park_credit_confirmed.png` & `e2e_b5_after_reversal.png`): `:key="pc-${refreshKey}"` dan `:key="pay-${refreshKey}"` menghancurkan & me-remount panel setiap kali `@changed` dipancarkan setelah mutasi sukses, sehingga kartu *Bukti Pembayaran Terkonfirmasi* (`lastBatchResult`), tombol *Cetak Bukti*, dan pilihan *Madrasah Aktif* terhapus.
   - **Rekomendasi:** Hapus `:key="pc-${refreshKey}"` dan `:key="pay-${refreshKey}"` (komponen sudah melakukan `await loadSchoolContext()` / `await loadData()` internal; cukup pertahankan `:key="ag-${refreshKey}"` pada `CreditAndAgingPanel`).

### 3. Open Product Owner Decision
4. **`D-03` — Kebijakan Mismatch Nominal pada `linkBankTransaction()` (Scenario 5):**
   - **Bukti:** Menghubungkan `BankTransaction` `Rp 50.000.000` ke klaim `Rp 1.000.000` saat ini mengembalikan **`HTTP 200`** dan menimpa `receipt.amount` secara diam-diam (berbeda dari `registerManual()` yang menolak `422` saat nominal tidak persis sama).
   - **Opsi Keputusan PO:**
     - **Opsi A (Direkomendasikan — Strict Match):** Tolak `HTTP 422` apabila `bccomp($receipt->amount, $bankTx->amount, 2) !== 0` (staf harus mencatat klaim/koreksi atau mencocokkan mutasi dengan nominal tepat).
     - **Opsi B (Explicit Override):** Tolak `HTTP 422` secara default, dan hanya izinkan sinkronisasi ke nominal bank bila flag eksplisit `confirm_amount_override: true` dikirim beserta audit note nominal lama vs baru.

### 4. Minor Findings & Non-Blocking Observations
5. **`D-04` (Minor):** `PaymentReceiptService::linkBankTransaction()` memakai `BankTransaction::firstOrFail()` sehingga `bank_transaction_id` tidak ditemukan mengembalikan `404` pesan mentah `No query results for model [...]`; sebaiknya menggunakan pesan domain lokal bahasa Indonesia.
6. **`C-M1` (Minor):** `MadrasahPaymentCenterPanel.vue:474` menghasilkan `Idempotency-Key` berbasis `Date.now()` setiap kali klik submit (bukan draft key persisten per formulir saat retry *network timeout*).
7. **`C-M2` (Non-Blocking Observation):** Duplicate key konkuren melintasi 2 receipt berbeda + 2 periode fiskal berbeda + invoice saling lepas tidak dikunci di satu baris L0/L1 (risiko operasional sangat rendah; replay berurutan tetap terblokir `409`).
8. **`F-M1` (Minor):** `MadrasahPaymentCenterPanel.vue:284–289` (`invoiceStatusBadge`) sebaiknya juga memeriksa `inv.status === 'overdue'` di samping `isInvoiceOverdue(inv)`.

---

## K. Final Acceptance Verdict

### Verdict: **`NOT ACCEPTED / BLOCKED`**

**Alasan Penolakan (Berbasis Bukti Aktual):**
1. **Critical Blocker `D-01`:** Endpoint `POST /api/v1/payment-receipts/{id}/link-bank-transaction` mengizinkan linking lintas madrasah (`HTTP 200` saat `bankTx.counterparty_id !== receipt.counterparty_id` — risiko *lapping* `RSK-06`).
2. **Critical Blocker `D-02`:** Endpoint `link-bank-transaction` mengizinkan mutasi receipt `cash` (`Kas Tunai 1110`) menjadi `bank_transfer` (`HTTP 200`).
3. **Major Finding / Open Decision `D-03`:** `link-bank-transaction` secara diam-diam menimpa nominal klaim saat nominal mutasi bank berbeda ekstrem (`Rp 1 jt` → `Rp 50 jt`, `HTTP 200`).
4. **Major UI Defect `B-01`:** `ReceivablesView.vue` (`:key="pc-${refreshKey}"`) me-remount `MadrasahPaymentCenterPanel` setiap mutasi, menghapus kartu *Bukti Pembayaran Terkonfirmasi* & mereset madrasah aktif di real browser.

**Kriteria Pembukaan Blokir menuju `FINAL ACCEPTED` (setelah otorisasi PO):**
1. Putuskan **Open Decision `D-03`** (Opsi A strict `422` vs Opsi B `confirm_amount_override: true`).
2. Tutup `D-01`, `D-02`, `D-03`, `D-04` pada `PaymentReceiptService::linkBankTransaction()` + tambah negative test suite untuk seluruh 10 skenario D1–D10.
3. Tutup `B-01` (hapus `:key` self-remount pada `ReceivablesView.vue`) + `F-M1` + `C-M1` + verifikasi ulang Playwright E2E B1–B5.
4. Jalankan ulang 1 run bersih Full SQLite Regression (`864+` PASS), Live PG 16.11 Concurrency (`0` delta), `vue-tsc`, dan Vitest.

---

**HARD STOP:** Verifikasi independen `P21.4` selesai. Zero perubahan source code, test, migration, database, maupun Git telah dilakukan. Menunggu keputusan Product Owner atas `D-03` dan otorisasi eksplisit untuk remediation terfokus `P21.4` (sebelum melanjutkan ke `P21.5` atau commit/push).
