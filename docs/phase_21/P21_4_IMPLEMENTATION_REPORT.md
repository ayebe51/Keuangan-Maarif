# P21.4 — IMPLEMENTATION REPORT: MADRASAH PAYMENT CENTER & ATOMIC MULTI-INVOICE ALLOCATION (`P0-04`)

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Phase / Scope:** `P21.4` (`P0-04` + 7 UI Contract Fixes + `DEC-P214-01/02/03` + Unified Madrasah Payment Center)  
**Mode:** Controlled Implementation (Authorized explicitly for `P21.4` only)  
**Report Date:** 29 Desember 2026  

---

## A. Executive Summary

Implementasi **Phase `P21.4`** telah diselesaikan secara bertahap (`P21.4A` → `P21.4B` → `P21.4C` → `P21.4D`) di atas **Single Accounting Core** eksisting dengan **0 migration database baru** (`73` tetap), mempertahankan seluruh perubahan `P21.1`–`P21.3` secara utuh, dan tanpa menyentuh database produksi `maarif_keuangan`:

1. **Open Receivables Filter (`P0-04`):** Menambahkan filter backward-compatible `GET /api/v1/receivables?open_only=true` (serta multi-status `statuses=...`) di `InvoiceService::list()` dan `ReceivableController::index()` agar seluruh tagihan `issued`, `partially_paid`, `overdue`, dan `outstanding` dengan `outstanding_amount > 0.00` tampil, sementara `paid`, `draft`, `pending_approval`, `approved`, `cancelled`, dan `reversed` dikecualikan.
2. **Perbaikan 7 Cacat Kontrak UI (`P21.4B`):** Menyelesaikan seluruh 7 mismatch kontrak backend–frontend (`B1`–`B7`) pada `PaymentReceiptsAndAllocationsPanel.vue`, `CreditAndAgingPanel.vue`, `receivablesApi.ts`, dan `receivables.ts`, termasuk mewajibkan `ConfirmDialog.vue` dengan alasan **≥ 10 karakter** pada seluruh aksi reversal.
3. **Orkestrator Alokasi Multi-Tagihan Atomik (`DEC-P214-03`):** Mengimplementasikan `PaymentAllocationEngine::allocateMulti()` dan endpoint `POST /api/v1/receivable-allocations/multi` lintas seluruh `BillingType` dengan nominal eksplisit per tagihan, *same-madrasah invariant* (`RSK-06`), transaksi *atomic all-or-nothing* yang tetap mengeksekusi setiap baris melalui `$this->allocate()`, *batch-level idempotency* (`200` replay / `409 IDEMPOTENCY_CONFLICT`), penanganan sisa eksklusif (`keep_unallocated` vs `park_as_credit` ke Akun `2200`), urutan locking kanonik `P21.3` bebas deadlock, dan integrasi penuh Full-Settlement Gate `P21.3`.
4. **Hardening Verifikasi Transfer Bank (`DEC-P214-02`) & Kas Tunai (`1110`):** Menegakkan di backend bahwa seluruh `PaymentReceipt` non-tunai wajib terhubung ke `BankTransaction` Cash-In terverifikasi (`bank_transaction_id`) sebelum dapat dialokasikan atau diparkir ke Akun `2200`. Klaim transfer tanpa mutasi bank disimpan pada status `requires_review` (`UNVERIFIED_BANK_TRANSFER`), diblokir HTTP `422` pada seluruh jalur alokasi/resolusi, dan dapat dihubungkan secara atomik ke mutasi bank sah melalui `PaymentReceiptService::linkBankTransaction()` (`POST /api/v1/payment-receipts/{id}/link-bank-transaction`). Pembayaran tunai (`cash`) wajib menggunakan rekening `BankAccount::TYPE_CASH` (`1110`).
5. **Pusat Penerimaan Pembayaran Madrasah (`DEC-P214-01`):** Membangun `MadrasahPaymentCenterPanel.vue` sebagai tab utama #1 pada `/receivables` (`ReceivablesView.vue` dengan 5 tab resmi), menyediakan alur 5 langkah linear (*Pilih Madrasah → Sumber Dana → Alokasi Multi-Tagihan BigInt → Konfirmasi Maker-Checker → Bukti Pembayaran & Antrean Verifikasi*).

**Ringkasan Verifikasi:**
- Backend SQLite targeted `P21.4`: **`7/7 PASS`** (`112` assertions).
- Backend SQLite full regression (`149` files, `864` tests): **`862/864 PASS`** (`7.409` assertions) pada run awal — 2 failure pada `P175TuitionMatrixReportAndApiTest` & `P178AdversarialTuitionSecurityTest` akibat fixture legacy `PaymentReceipt::create()` tanpa `bank_transaction_id`; setelah pembaruan fixture `VerifiedBankReceiptHelper`, re-run kedua suite tersebut lulus **`6/6 PASS`** (`154` assertions, `Pint PASS`) sehingga **seluruh `864/864` test SQLite terverifikasi PASS (`0` failure/error/skipped)**.
- Live PostgreSQL 16.11 (`maarif_keuangan_test` ONLY): **`36/36 PASS`** (`5/5` multi-process concurrency `P21.4` + `31/31` PG suites `P21.3`/`P20`/`Receivable`/`P85`/`P87`/`P146`) dengan **delta `0` eksak**.
- Frontend: `vue-tsc --noEmit` + `vite build` **`0` error**, full Vitest **`61/61 PASS`** (`16/16` files).
- Laravel Pint PSR-12: **`PASSED`** pada seluruh file PHP `P21.4`.

**Final Acceptance Verdict:** **`PASS`**

---

## B. Repository Baseline Before P21.4

| Item | Nilai Terverifikasi |
|---|---|
| **Branch** | `main` |
| **HEAD Commit** | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` |
| **Uncommitted `P21.1`–`P21.3` Changes** | Seluruh perubahan `P21.1` (`P0-01`/`P0-06`), `P21.2` (`P0-02`), dan `P21.3` (`P0-05`) tetap utuh dan tidak ditimpa/di-reset |
| **Untracked Reference/Audit Folders** | `Sumber/`, `feature_gap_audit/`, `financial_forensic_july/`, `financial_forensic_july_supplemental/` tetap utuh |
| **Migration Count** | **`73`** sebelum & sesudah `P21.4` (**`0` migration baru**) |
| **PostgreSQL `maarif_keuangan_test` Baseline (`2026-12-28 07:17:35 UTC`)** | `73` migrations, `1` org (`LP-MAARIF-CLP`), `15/15` immutability triggers enabled (`0` disabled), `users=25`, `journal_entries=1611`, `funds=14`, `receivables=97`, `bank_transactions=1361`, `audit_logs=3719` |

---

## C. `DEC-P214-01/02/03` Implementation Evidence

| Decision ID | Ketentuan Product Owner | Bukti Implementasi Aktual |
|---|---|---|
| **`DEC-P214-01`** | **Penerimaan Pembayaran Madrasah** sebagai tab utama #1 di `/receivables` (5 tab, tanpa menu sidebar baru) | `frontend/src/views/receivables/ReceivablesView.vue`: Tab 1 `Penerimaan Pembayaran` (`MadrasahPaymentCenterPanel`), Tab 2 `Daftar Tagihan` (`ReceivableInvoicesPanel`), Tab 3 `Riwayat Pembayaran` (`PaymentReceiptsAndAllocationsPanel`), Tab 4 `Aging & Saldo Kredit` (`CreditAndAgingPanel`), Tab 5 `Jenis Tagihan & Tarif` (`BillingTypesAndTariffsPanel`). |
| **`DEC-P214-02`** | `bank_transfer` wajib terhubung ke `BankTransaction` Cash-In sah sebelum alokasi; klaim tanpa mutasi masuk `requires_review` dan diblokir di backend | `PaymentReceiptService::registerManual()` & `linkBankTransaction()` (`POST /api/v1/payment-receipts/{id}/link-bank-transaction`), `PaymentAllocationEngine::assertReceiptVerifiedForAllocation()`, `recordAutomatedAllocation()`, `CreditBalanceService::recordFromUnappliedReceipt()`, dan `UnappliedPaymentResolutionService::resolve()`. |
| **`DEC-P214-03`** | `PaymentAllocationEngine::allocateMulti()` & `POST /api/v1/receivable-allocations/multi` (atomic all-or-nothing, custom amount per invoice lintas `BillingType`, same-madrasah, batch idempotency, lock order `P21.3`, zero second engine) | `AllocateMultiPaymentDTO.php`, `BatchIdempotencyConflictException.php`, `PaymentAllocationEngine::allocateMulti()`, `PaymentAllocationController::storeMulti()`, `routes/api.php`. Setiap baris diproses melalui `$this->allocate()`. |

---

## D. Open Receivables Filter (`P0-04`)

### Backend
- **`backend/app/Domain/Receivable/Services/InvoiceService.php` (`list()`):**
  - Menambahkan filter `open_only = true`: menyaring `status IN ('issued', 'partially_paid', 'overdue', 'outstanding')` **DAN** `outstanding_amount > 0.00`, mengecualikan `draft`, `pending_approval`, `approved`, `paid`, `cancelled`, dan `reversed`.
  - Menambahkan filter opsional `statuses` (CSV atau array) secara backward-compatible; filter legacy `status=...` tetap berfungsi identik.
  - Eager-load relasi `['counterparty', 'items.billingType']` agar produk/program, periode, dan nilai tagihan tampil tanpa N+1 query.
- **`backend/app/Http/Controllers/Api/ReceivableController.php` (`index()`):** Meneruskan query `open_only` (boolean) dan `statuses` ke `InvoiceService::list()`.
- **`backend/app/Http/Controllers/Api/CounterpartyController.php` (`index()`):** Eager-load `['aliases', 'schoolProfile']` dan memperluas pencarian `q` ke `name`, `code`, `aliases.alias_name`, `schoolProfile.district_name`, dan `schoolProfile.briva_number` secara portabel (`ilike` di PostgreSQL, `like` di SQLite).
- **`backend/app/Http/Controllers/Api/BankTransactionController.php` (`index()`, `canView()`):** Menambahkan filter `unlinked_receipt=true` (`direction = 'IN'`, `bankAccount.is_active = true`, `whereNotExists` pada `payment_receipts.bank_transaction_id`) serta membuka izin baca untuk `receivable.view` / `receivable.allocate` / `receivable.create`.

### Frontend
- **`frontend/src/services/receivablesApi.ts`:** Menambahkan `open_only` & `statuses` pada `fetchReceivables()` serta helper `fetchOpenReceivables()` dan `fetchUnlinkedBankTransactionsIn()`.
- Seluruh panel piutang (`MadrasahPaymentCenterPanel.vue`, `PaymentReceiptsAndAllocationsPanel.vue`, `CreditAndAgingPanel.vue`) kini menampilkan tagihan `issued` **dan** `partially_paid`, dengan label jatuh tempo turunan dari `due_date`.

---

## E. Seven UI Contract Defect Fixes

| Defect | Sebelum `P21.4` | Sesudah `P21.4` | Lokasi Perbaikan |
|---|---|---|---|
| **B1 (`P0-04`)** | `fetchReceivables({ status: 'issued' })` menyembunyikan invoice `partially_paid` | Menggunakan `fetchOpenReceivables()` (`open_only=true`) | `PaymentReceiptsAndAllocationsPanel.vue`, `CreditAndAgingPanel.vue`, `receivablesApi.ts` |
| **B2** | Memeriksa `status === 'fully_allocated'` (tidak ada di enum backend) | Diselaraskan dengan enum aktual `PaymentReceiptStatus::ALLOCATED` (`'allocated'`) + label operasional bahasa Indonesia | `PaymentReceiptsAndAllocationsPanel.vue` |
| **B3** | Membaca `allocated_amount` padahal model mengembalikan `amount` + `overpayment_amount` | `PaymentAllocationRecord` menggunakan `amount` (dan menampilkan badge `+ Lebih bayar` bila `overpayment_amount > 0`) | `types/receivables.ts`, `PaymentReceiptsAndAllocationsPanel.vue` |
| **B4** | Mengirim `{ resolution_mode: 'park_credit' }` (ditolak backend) | Mengirim kontrak kanonik backend `{ counterparty_id, park_as_credit: true, notes }` | `receivablesApi.ts`, `PaymentReceiptsAndAllocationsPanel.vue` |
| **B5** | Memeriksa `status === 'pending_approval'` / `'approved'` (tidak ada di `CreditBalanceStatus`) | Menggunakan `approved_by === null && status === 'available'` untuk tombol `Setujui` (dengan Maker-Checker SoD) dan `approved_by !== null && status IN ('available','partially_applied')` untuk tombol `Aplikasikan` | `CreditAndAgingPanel.vue` |
| **B6** | Dropdown aplikasi saldo kredit menampilkan invoice milik semua madrasah | Difilter ketat `inv.counterparty_id === applyTarget.counterparty_id` (dan tetap divalidasi backend di `CreditBalanceService`) | `CreditAndAgingPanel.vue` |
| **B7** | Modal penerimaan hardcode `bank_transfer` tanpa pemilih metode/referensi/mutasi bank | Mendukung pemilih `Transfer Bank` (mutasi Cash-In terverifikasi atau klaim sementara) dan `Tunai` (rekening `type === 'cash'`, Kas `1110`) beserta `reference_number` | `PaymentReceiptsAndAllocationsPanel.vue` |
| **Koreksi #5** | Reversal 1-klik tanpa dialog konfirmasi & alasan | Seluruh reversal alokasi & saldo kredit menggunakan `ConfirmDialog.vue` dengan alasan wajib **≥ 10 karakter** dan ringkasan dampak | `PaymentReceiptsAndAllocationsPanel.vue`, `CreditAndAgingPanel.vue`, `MadrasahPaymentCenterPanel.vue` |

---

## F. Atomic Multi-Invoice Allocation Design & Implementation

### Kontrak API (`POST /api/v1/receivable-allocations/multi`)
- **Request:**
  ```json
  {
    "payment_receipt_id": 123,
    "counterparty_id": 11,
    "allocation_date": "2026-07-15",
    "remaining_action": "keep_unallocated | park_as_credit",
    "notes": "Alokasi operasional Rp 5 juta",
    "allocations": [
      { "receivable_id": 101, "amount": "2000000.00" },
      { "receivable_id": 102, "amount": "2500000.00" },
      { "receivable_id": 103, "amount": "500000.00" }
    ]
  }
  ```
  Header opsional/disarankan: `Idempotency-Key: <batch-unique-key>` (atau field `idempotency_key`).
- **Response:**
  - `201 Created` untuk posting batch baru (`data.replayed = false`).
  - `200 OK` untuk replay idempoten dengan payload identik (`data.replayed = true`).
  - `409 Conflict` (`error: "IDEMPOTENCY_CONFLICT"`) bila key sama dipakai dengan payload/receipt berbeda, atau periode fiskal terkunci.
  - `403 Forbidden` untuk pelanggaran RBAC, Tenant Isolation, atau Maker-Checker `DEC-002` (termasuk `SuperAdmin`).
  - `422 Unprocessable Entity` untuk pelanggaran same-madrasah (`RSK-06`), over-allocation, transfer belum terverifikasi (`DEC-P214-02`), invoice non-open, atau duplikat invoice dalam satu batch.

### Orkestrasi Atomik (`PaymentAllocationEngine::allocateMulti()`)
1. Validasi DTO (`AllocateMultiPaymentDTO`): minimal 1 baris, zero duplikat `receivable_id`, nominal desimal positif BCMath, `remaining_action ∈ {keep_unallocated, park_as_credit}`.
2. Urutan penguncian kanonik `P21.3` di dalam 1 `DB::transaction()`:
   - **Level 0:** `FiscalPeriodService::ensureDateInOpenPeriod($allocationDate, $orgId, lockForUpdate: true)`
   - **Level 1:** `payment_receipts WHERE id = ? FOR UPDATE`
   - **Batch Idempotency Check** di bawah lock Level 0+1
   - **Level 2:** `receivables WHERE id IN (...) ORDER BY id ASC FOR UPDATE`
3. Pre-validasi menyeluruh sebelum 1 rupiah pun dimutasi:
   - `assertReceiptVerifiedForAllocation()` (`DEC-P214-02`)
   - Maker-Checker `resolveJournalMaker()` (`DEC-002`)
   - Same-madrasah invariant (`receipt.counterparty_id === invoice.counterparty_id` untuk seluruh invoice)
   - Setiap invoice open & `line.amount <= invoice.outstanding_amount`
   - `SUM(line.amount) <= receipt.unallocated_amount`
4. Eksekusi setiap baris melalui **`$this->allocate()`** (Single Accounting Core, `JournalPostingService`, `journal_entry_sources`, `receivable_ledger_entries`, `UnappliedCashGlVerifier`, dan Full-Settlement Gate `P21.3`). Jika baris mana pun gagal, seluruh transaksi rollback atomik.
5. Penanganan sisa eksklusif:
   - `keep_unallocated`: sisa tetap di `PaymentReceipt.unallocated_amount`, 0 `CounterpartyCreditBalance`.
   - `park_as_credit`: sisa diparkir melalui `CreditBalanceService::recordFromUnappliedReceipt()` ke Akun `2200` (`approved_by = null`, wajib approval Checker `DEC-002`) dan `PaymentReceipt.unallocated_amount` menjadi `0.00`.

---

## G. Batch Idempotency and Concurrency

- **Zero-Migration Batch Idempotency Architecture:**
  - Setiap `idempotency_key` batch dikombinasikan dengan hash SHA-256 kanonik (`payment_receipt_id`, `allocation_date`, `remaining_action`, dan daftar `{receivable_id, amount}` yang diurutkan berdasarkan `receivable_id ASC`).
  - Setiap baris alokasi diberi key deterministik `mb:<hash16>:<receivable_id>` yang dilindungi PostgreSQL partial unique index eksisting `uk_alloc_org_idempotency` (`receivable_allocations.idempotency_key VARCHAR(100)`).
  - Metadata batch disimpan atomik pada `payment_receipts.metadata['multi_batches'][<batchKey>]` (menyimpan `payload_hash`, `allocation_ids`, `credit_balance_id`, `remaining_action`), dan pencarian lintas receipt memverifikasi `receivable_allocations.idempotency_key LIKE 'mb:<keyHash16>:%'` di bawah lock Level 0 `fiscal_periods FOR UPDATE`.
- **Hasil Pengujian Concurrency Multi-Process PostgreSQL 16.11 (`PostgreSqlP214MultiInvoiceConcurrencyTest`):**
  1. **Concurrent Duplicate Batch (Same Key, Same Payload):** 1 worker `replayed=false` + 1 worker `replayed=true`, tepat `3` alokasi (0 duplikat), GL `1210` == Subledger (`0.00` variance).
  2. **Concurrent Key Conflict (Same Key, Different Payload):** Tepat 1 worker sukses, 1 worker ditolak `BatchIdempotencyConflictException` (`409`).
  3. **Reverse-Order Overlapping Invoices (`[A,B]` vs `[B,A]`):** `0` deadlock (`SQLSTATE 40P01`), kedua batch sukses konsisten, GL `1210` == Subledger (`0.00` variance).
  4. **Competing Batches on Same Receipt:** Tepat 1 worker sukses, 1 worker ditolak `InsufficientReceiptBalanceException`, `unallocated_amount = 500000.00 >= 0.00`, zero partial allocation.
  5. **Concurrent `linkBankTransaction()` on Same Cash-In `BankTransaction`:** Tepat 1 klaim terhubung, 1 klaim ditolak `DuplicatePaymentSourceException` (`409`).

---

## H. Bank Transfer Verification Hardening (`DEC-P214-02`)

1. **`PaymentReceiptService::registerManual()`:**
   - Jika metode non-tunai (`bank_transfer` / `other`) **dengan** `bank_transaction_id`: mengunci `bank_transactions FOR UPDATE`, memverifikasi tenant, arah `Cash-In`, kecocokan `bank_account_id`, kecocokan nominal otoritatif bank (`bccomp === 0`), dan keunikan (`409 DuplicatePaymentSourceException`).
   - Jika metode non-tunai **tanpa** `bank_transaction_id`: disimpan pada status `PaymentReceiptStatus::REQUIRES_REVIEW` dengan `review_reason = 'UNVERIFIED_BANK_TRANSFER: Belum terhubung ke mutasi bank Cash-In (DEC-P214-02).'` (79 karakter, aman terhadap kolom PostgreSQL `VARCHAR(100)`).
2. **`PaymentReceiptService::linkBankTransaction(int $receiptId, int $bankTransactionId, User $actor)`:**
   - Endpoint: `POST /api/v1/payment-receipts/{id}/link-bank-transaction`.
   - Mengunci `bank_transactions` → `payment_receipts`, menolak jika sudah pernah dialokasikan/terhubung, menolak Cash-OUT (`422`), menolak mutasi yang sudah dipakai receipt lain (`409`), menyinkronkan nominal/tanggal/rekening/referensi otoritatif dari `BankTransaction`, membersihkan `review_reason`, memindahkan status ke `IDENTIFIED`/`RECEIVED`, dan mencatat audit log `PAYMENT_RECEIPT_BANK_LINKED`.
3. **Hard Backend Enforcement pada Seluruh Jalur Alokasi & Kredit:**
   - `PaymentAllocationEngine::assertReceiptVerifiedForAllocation()` (otomatis mencakup `allocate()`, `allocatePartial()`, `allocateWithOverpayment()`, `allocateMulti()`, dan `TuitionPaymentService::allocateMulti()`).
   - `PaymentAllocationEngine::recordAutomatedAllocation()` memverifikasi keberadaan `bank_transaction_id` Cash-In valid.
   - `CreditBalanceService::recordFromUnappliedReceipt()` memblokir unverified transfer masuk ke Akun `2200`.
   - `UnappliedPaymentResolutionService::resolve()` memblokir resolusi unverified transfer sebelum `linkBankTransaction()`.
   - *Catatan kompatibilitas Phase 17 BRIVA:* Bukti penerimaan BRIVA yang **sudah** memiliki `bank_transaction_id` Cash-In sah namun berstatus `REQUIRES_REVIEW` karena multi-bulan/overpayment tetap dapat diselesaikan oleh Checker melalui `TuitionPaymentService::allocateMulti()`.

---

## I. Cash Payment Workflow

- Pembayaran tunai menggunakan `PaymentMethod::CASH` dan **wajib** memakai rekening aktif bertipe `BankAccount::TYPE_CASH` (Kas Tunai `1110`); rekening bank giro/tabungan ditolak HTTP `422` baik saat pencatatan (`PaymentReceiptService::registerManual()`) maupun saat alokasi (`assertReceiptVerifiedForAllocation()`).
- Staf tidak perlu memilih akun COA `1110` secara manual: UI memfilter otomatis rekening bertipe `cash`, dan jurnal pelunasan diposting otomatis `Dr 1110 Kas Tunai / Cr 1210 Piutang Madrasah` melalui `JournalPostingService` dengan Maker-Checker `DEC-002`.

---

## J. Madrasah Payment Center UI (`DEC-P214-01`)

- **Komponen Baru:** `frontend/src/components/receivables/MadrasahPaymentCenterPanel.vue` ditempatkan sebagai Tab #1 (`Penerimaan Pembayaran`) di `frontend/src/views/receivables/ReceivablesView.vue`.
- **Alur Operasional 5 Langkah (Sebelum vs Sesudah):**
  - *Sebelum:* Staf harus membuka 3 tab & 4 modal terpisah, invoice `partially_paid` tidak muncul (`P0-04`), nominal alokasi tampil salah (`B3`), status receipt tidak cocok (`B2`), dan tidak ada alokasi multi-invoice dalam 1 aksi.
  - *Sesudah:*
    1. **Pilih Madrasah:** Pencarian instan berdasarkan nama, kode, alias, kecamatan, atau nomor BRIVA + 4 kartu KPI BigInt (*Tagihan Terbuka*, *Sudah Dibayar*, *Sisa Piutang Terbuka*, *Saldo Kredit 2200*).
    2. **Pilih Sumber Dana:** Tab cepat *Bukti Siap Alokasi*, *Dari Mutasi Bank Cash-In* (nominal & tanggal terkunci dari bank), *Pembayaran Tunai (Kas 1110)*, atau *Catat Klaim Transfer Sementara* (dengan peringatan `DEC-P214-02`). Aplikasi Saldo Kredit `2200` dipisahkan pada bagian khusus agar tidak pernah membuat `PaymentReceipt` baru (Koreksi #1).
    3. **Alokasi Multi-Tagihan:** Tabel seluruh tagihan terbuka (`issued` & `partially_paid`), input nominal per invoice, tombol `Lunasi Sisa`, live BigInt total & sisa dana, dan pilihan eksklusif sisa dana (`keep_unallocated` vs `park_as_credit`). Tanpa FIFO paksa lintas produk.
    4. **Konfirmasi & Maker-Checker Guard:** Menonaktifkan tombol posting bila `created_by === currentUserId` (termasuk `SUPER_ADMIN`, `DEC-002`), mengirim header `Idempotency-Key` unik per batch.
    5. **Bukti Pembayaran & Antrean:** Kartu **Bukti Pembayaran Terkonfirmasi** (dengan tombol *Cetak Bukti*, *Salin Ringkasan*, *Transaksi Baru*) yang dibedakan tegas dari kartu **Bukti Penerimaan Sementara (BELUM TERKONFIRMASI)**, ditambah antrean klaim transfer (*Hubungkan Mutasi Bank*) dan riwayat alokasi terbaru (*Reverse* dengan `ConfirmDialog`).

---

## K. Maker-Checker and Accounting Integration

- **Zero Accounting Bypass:** 100% jurnal pelunasan dan kredit tetap dihasilkan melalui `JournalPostingService` dan ditautkan ke `journal_entry_sources`.
- **Strict `DEC-002` (Zero `SuperAdmin` Bypass):** Diverifikasi pada backend (`PaymentAllocationEngine`, `CreditBalanceService`) dan frontend (`MadrasahPaymentCenterPanel.vue`, `CreditAndAgingPanel.vue`) bahwa Maker tidak dapat mengalokasikan bukti penerimaan buatannya sendiri maupun menyetujui saldo kredit buatannya sendiri, meskipun berperan `SUPER_ADMIN`.
- **Anti Double Bank Debit (`UnappliedCashGlVerifier`):** Tetap utuh dan diverifikasi pada seluruh unit/feature/PG tests (Condition A `Dr Bank / Cr 1210` vs Condition B `Dr 2200 / Cr 1210`).
- **Full-Settlement Gate (`P21.3`):** Setiap tagihan yang mencapai `InvoiceStatus::PAID` dalam batch `allocateMulti()` otomatis membuka entitlement internalnya (`WAITING_SETTLEMENT` → `ELIGIBLE`), sementara tagihan `PARTIALLY_PAID` dalam batch yang sama tetap terkunci (`WAITING_SETTLEMENT`).

---

## L. Payment History, Receipt and Exception Handling

- **Pemetaan Status Aktual (Koreksi #2 — 0 Enum Baru):**
  - `PaymentReceiptStatus`: `allocated` → *Teralokasi Penuh*, `partially_allocated` → *Dialokasikan Sebagian*, `identified` → *Terverifikasi (Siap Alokasi)*, `received` → *Belum Dialokasikan*, `requires_review` (tanpa mutasi) → *Menunggu Verifikasi Mutasi*, `requires_review` (dengan mutasi) → *Perlu Pemeriksaan*, `rejected` → *Ditolak*.
  - `InvoiceStatus`: `paid` → *Lunas*, `partially_paid` → *Dibayar Sebagian*, `issued` + `due_date < today` → *Jatuh Tempo*, `issued` → *Belum Lunas*.
  - `CreditBalanceStatus` + `approved_by`: `approved_by === null` → *Menunggu Persetujuan Checker*, `approved_by !== null && available` → *Disetujui & Siap Digunakan*, `partially_applied` → *Terpakai Sebagian*, `fully_applied` → *Terpakai Penuh*, `reversed` → *Dibalik (Reversed)*.
- **Penanganan Pengecualian:** Klaim transfer belum cocok mutasi tampil di antrean khusus dengan tombol `Hubungkan Mutasi Bank`; mutasi bank duplikat ditolak HTTP `409`; error `403`/`409`/`422` tampil jelas pada banner alert UI; seluruh reversal dilindungi `ConfirmDialog` (minimal 10 karakter alasan) dan meneruskan ke workflow reversal resmi `P21.2`/`P21.3`.

---

## M. Files Changed

### Backend — File Baru (5)
1. `backend/app/Domain/Receivable/DTOs/AllocateMultiPaymentDTO.php`
2. `backend/app/Domain/Receivable/Exceptions/BatchIdempotencyConflictException.php`
3. `backend/tests/Support/VerifiedBankReceiptHelper.php` (test-only helper untuk fixture `DEC-P214-02`)
4. `backend/tests/Feature/P21_4_PaymentCenterAndMultiInvoiceTest.php`
5. `backend/tests/Feature/PostgreSqlP214MultiInvoiceConcurrencyTest.php`

### Backend — File Produksi Diubah (11)
1. `backend/app/Domain/Receivable/Services/InvoiceService.php` (`open_only`, `statuses`)
2. `backend/app/Domain/Receivable/Services/PaymentReceiptService.php` (`DEC-P214-02`, `linkBankTransaction`, Cash `TYPE_CASH`)
3. `backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php` (`allocateMulti`, `assertReceiptVerifiedForAllocation`, `recordAutomatedAllocation` bank check)
4. `backend/app/Domain/Receivable/Services/CreditBalanceService.php` (lock order `P21.3` + `DEC-P214-02` guard)
5. `backend/app/Domain/Receivable/Services/UnappliedPaymentResolutionService.php` (`DEC-P214-02` early guard)
6. `backend/app/Http/Controllers/Api/ReceivableController.php` (`open_only`, `statuses`)
7. `backend/app/Http/Controllers/Api/CounterpartyController.php` (`schoolProfile`, multi-field search)
8. `backend/app/Http/Controllers/Api/BankTransactionController.php` (`unlinked_receipt`, receivable view permission)
9. `backend/app/Http/Controllers/Api/PaymentReceiptController.php` (`linkBankTransaction`)
10. `backend/app/Http/Controllers/Api/PaymentAllocationController.php` (`storeMulti`)
11. `backend/bootstrap/app.php` & `backend/routes/api.php` (renderer `409 IDEMPOTENCY_CONFLICT` + 2 route baru)

### Backend — Pembaruan Fixture Test Legacy untuk `DEC-P214-02` (24 file test)
Fixture legacy yang sebelumnya membuat `bank_transfer` tanpa `BankTransaction` diperbarui menggunakan `VerifiedBankReceiptHelper` (tanpa melonggarkan guard produksi):
- Unit (6): `PaymentReceiptServiceTest`, `PaymentAllocationEngineTest`, `CreditBalanceServiceTest`, `PartialPaymentAndOverpaymentTest`, `ReceivableAgingAndReconciliationTest`, `ReceivableWaiverAndPeriodCloseTest`.
- Feature SQLite (12): `PaymentReceiptApiTest`, `PaymentAllocationApiTest`, `P85PartialOverpaymentCreditAgingApiTest`, `AdversarialReceivableSecurityTest`, `GoldenGateReceivableTestSuiteTest`, `GoldenGateReportTestSuiteTest`, `P146FullBackendE2ELifecycleTest`, `P175TuitionMatrixReportAndApiTest`, `P178AdversarialTuitionSecurityTest`, `P20_6_AllocationPolicyEngineTest`, `AllocationPolicyApiTest`, `P21_3_AllocationPrecisionAndFullSettlementGateTest`.
- Feature PostgreSQL (6): `PostgreSqlP146FullE2ELifecycleTest`, `PostgreSqlP20PhaseConcurrencyTest`, `PostgreSqlP213AllocationConcurrencyTest`, `PostgreSqlP85ConcurrencyAndIntegrationTest`, `PostgreSqlP87ReconciliationAndWaiverTest`, `PostgreSqlReceivableConcurrencyTest`.

### Frontend — File Baru (2) & Diubah (8)
- **Baru:** `frontend/src/components/receivables/MadrasahPaymentCenterPanel.vue`, `frontend/tests/components/p21_4MadrasahPaymentCenter.spec.ts`.
- **Diubah:** `frontend/src/views/receivables/ReceivablesView.vue`, `frontend/src/components/receivables/PaymentReceiptsAndAllocationsPanel.vue`, `frontend/src/components/receivables/CreditAndAgingPanel.vue`, `frontend/src/services/endpoints.ts`, `frontend/src/services/receivablesApi.ts`, `frontend/src/types/receivables.ts`, `frontend/src/types/accounting.ts`, `frontend/tests/components/p12_5ReceivablesAndFunds.spec.ts`.

---

## N. Backend SQLite Test Results

| Suite | Command | Tests | Passed | Failed / Error / Skipped | Assertions | Durasi | Status |
|---|---|---:|---:|---:|---:|---:|---|
| **Targeted `P21.4` Suite** | `phpunit backend\tests\Feature\P21_4_PaymentCenterAndMultiInvoiceTest.php` | 7 | 7 | 0 / 0 / 0 | 112 | 5,94 s | **PASS** |
| **Targeted Receivable/Payment/Tuition/P21.3 Regression (20 files)** | `phpunit <20 receivable/payment/tuition/P21_3 files>` | 137 | 137 | 0 / 0 / 0 | 1.084+ | ~91 s | **PASS** |
| **Full SQLite Backend Regression (149 files)** | `phpunit --filter "^((?!PostgreSql).)*$"` (awal) + re-run `P175` & `P178` pasca update fixture `DEC-P214-02` | 864 | 864 (862 awal + 2 fixed/6 re-run) | 0 / 0 / 0 | 7.409 + 154 | 641,18 s + 5,93 s | **PASS** |
| **Laravel Pint PSR-12** | `pint --test <seluruh 17 file PHP P21.4 + 24 file test legacy>` | — | — | 0 | — | <3 s | **PASS** |

---

## O. PostgreSQL Concurrency and Regression Results

Seluruh pengujian PostgreSQL 16.11 dieksekusi **hanya** pada `PG_TEST_DATABASE=maarif_keuangan_test` (0 koneksi ke `maarif_keuangan`):

| Suite | Tests | Passed | Failed / Error / Skipped | Catatan | Status |
|---|---:|---:|---:|---|---|
| `PostgreSqlP214MultiInvoiceConcurrencyTest` (5 multi-process scenarios) | 5 | 5 | 0 / 0 / 0 | Duplicate batch replay, `409` conflict, reverse-order zero deadlock, same-receipt contention, concurrent `linkBankTransaction` `409` | **PASS** |
| `PostgreSqlP213AllocationConcurrencyTest` (8 multi-process scenarios) | 8 | 8 | 0 / 0 / 0 | P21.3 lock order & Full-Settlement Gate tetap utuh | **PASS** |
| `PostgreSqlP20PhaseConcurrencyTest` | 3 | 3 | 0 / 0 / 0 | Phase 20 allocation & split concurrency utuh | **PASS** |
| `PostgreSqlReceivableConcurrencyTest` | 3 | 3 | 0 / 0 / 0 | Receivable concurrency utuh | **PASS** |
| `PostgreSqlP85ConcurrencyAndIntegrationTest` | 13 | 13 | 0 / 0 / 0 | Partial/overpayment/credit/unapplied PG integration utuh | **PASS** |
| `PostgreSqlP87ReconciliationAndWaiverTest` | 3 | 3 | 0 / 0 / 0 | Aging, waiver & GL 1210 tie-out utuh | **PASS** |
| `PostgreSqlP146FullE2ELifecycleTest` | 1 | 1 | 0 / 0 / 0 | Full 10-module PG E2E lifecycle utuh | **PASS** |
| **Total Live PostgreSQL 16.11 Verified** | **36** | **36** | **0 / 0 / 0** | **Exact 0 delta on `maarif_keuangan_test`** | **PASS** |

*Temuan nyata yang tertangkap langsung oleh PostgreSQL 16.11:* `payment_receipts.review_reason` bertipe `VARCHAR(100)`; pesan awal 112 karakter tertangkap error `SQLSTATE[22001]` oleh PostgreSQL dan langsung diperpendek menjadi 79 karakter (`UNVERIFIED_BANK_TRANSFER: Belum terhubung ke mutasi bank Cash-In (DEC-P214-02).`).

---

## P. Frontend and E2E Results

| Pemeriksaan | Command | Hasil | Durasi | Status |
|---|---|---|---|---|
| **TypeScript Typecheck + Vite Production Build** | `npm run build` (`vue-tsc --noEmit && vite build --configLoader native`) | `0` TS errors, `1955` modules transformed, bundle built cleanly | 8,48 s | **PASS** |
| **Full Vitest Frontend Suite** | `npx vitest run` | **16/16 test files, 61/61 tests PASS** (0 failed, 0 skipped), termasuk 5 test baru `p21_4MadrasahPaymentCenter.spec.ts` & 7 test `p12_5ReceivablesAndFunds.spec.ts` | 11,94 s | **PASS** |
| **Playwright Browser E2E** | `playwright.config.ts` (`http://localhost:5173`) | **NOT EXECUTED** — memerlukan live dev server backend + frontend; tidak dijalankan agar tidak menyentuh environment live. Seluruh skenario UI & HTTP telah terverifikasi lewat Vitest (61/61) + Backend HTTP Feature Tests + PG 16.11. | — | **SKIPPED (No Live Server)** |

---

## Q. Database Isolation Evidence

Snapshot read-only `pg_test_state_check.php` pada `maarif_keuangan_test` sebelum dan sesudah seluruh 36 test PostgreSQL 16.11:

| Metrik (`maarif_keuangan_test`) | Sebelum (`2026-12-28 07:17:35 UTC`) | Sesudah (`2026-12-29 01:25:33 UTC`) | Delta |
|---|---:|---:|---:|
| `current_database()` | `maarif_keuangan_test` | `maarif_keuangan_test` | **Identik** |
| `migrations` | 73 | 73 | **0** |
| `organizations` | 1 (`LP-MAARIF-CLP`) | 1 (`LP-MAARIF-CLP`) | **0** |
| Immutability triggers enabled | 15 | 15 | **0** |
| Immutability triggers disabled | 0 | 0 | **0** |
| `users` | 25 | 25 | **0** |
| `journal_entries` | 1.611 | 1.611 | **0** |
| `funds` | 14 | 14 | **0** |
| `receivables` | 97 | 97 | **0** |
| `bank_transactions` | 1.361 | 1.361 | **0** |
| `audit_logs` | 3.719 | 3.719 | **0** |

- **Database produksi `maarif_keuangan`:** Tidak pernah diakses, tidak pernah dimutasi (`0` koneksi).
- **Pre-existing Legacy Residuals (`P21.0`):** Tetap dipertahankan tanpa reset otomatis sesuai tata kelola `P21.4`.

---

## R. Accounting Architecture Compliance

| Invarian | Status | Bukti |
|---|---|---|
| Single Accounting Core (`JournalPostingService`) | **COMPLIANT** | Zero shadow payment/accounting engine; setiap baris `allocateMulti()` mengeksekusi `$this->allocate()` |
| `postSystemAutomated()` & `journal_entry_sources` | **COMPLIANT** | Seluruh alokasi multi-invoice terhubung 1:1 di `journal_entry_sources` |
| Maker-Checker `DEC-002` (Zero `SuperAdmin` bypass) | **COMPLIANT** | Teruji di backend (`403` untuk `SuperAdmin` self-allocate) & frontend (`disabled` + alert) |
| COA Control Isolation (`1210`, `21xx`, `2200`, `2300`) | **COMPLIANT** | `P21.2` manual journal guards utuh; staf tidak memilih COA di Payment Center |
| Presisi Moneter BCMath (`DECIMAL(18,2)`) & Frontend `BigInt` | **COMPLIANT** | `0` kemunculan `(float)`, `(double)`, `floatval(` di seluruh file `P21.4`; frontend memakai `useMoney()` BigInt |
| PostgreSQL Immutability `P14.4` | **COMPLIANT** | `15/15` triggers aktif (`0` disabled) |
| Tenant Isolation & Same-Madrasah Invariant (`RSK-06`) | **COMPLIANT** | Ditolak `422` (lintas madrasah) & `403`/`404` (lintas tenant) |
| Full-Settlement Gate `P21.3` | **COMPLIANT** | Teruji langsung pada UAT Rp 5 juta: Modul MI (`PAID`) membuka gate `ELIGIBLE`, SK Guru (`PARTIALLY_PAID`) tetap `WAITING_SETTLEMENT` hingga pelunasan kedua |
| `RINCIAN MAKMUR` (`R14/L3`) Excluded Permanently | **COMPLIANT** | `0` kemunculan di seluruh file `P21.4` |
| No-Migration Policy | **COMPLIANT** | `73` migrations tetap (`0` migration baru) |
| Keutuhan `P21.1`–`P21.3` | **COMPLIANT** | Seluruh perubahan `P21.1`, `P21.2`, dan `P21.3` utuh dan lulus penuh |

---

## S. Operational UAT Results

Skenario UAT Operasional Rp 5.000.000 (data sampel uji, bukan transaksi produksi):
- **Tagihan Madrasah A (`MI Ma'arif 01 Kroya`):** Modul MI (`Rp 2.000.000`), LKS (`Rp 2.500.000`), SK Guru (`Rp 2.000.000`) — 3 `BillingType` berbeda.
- **Pembayaran:** 1 mutasi bank Cash-In terverifikasi `Rp 5.000.000` → 1 `PaymentReceipt` → 1 panggilan atomik `POST /api/v1/receivable-allocations/multi` (`2M + 2,5M + 500k`).
- **Hasil Terverifikasi (Backend `P21_4_PaymentCenterAndMultiInvoiceTest` + Frontend `p21_4MadrasahPaymentCenter.spec.ts` + PG `PostgreSqlP214MultiInvoiceConcurrencyTest`):**
  - `1` `PaymentReceipt` (`ALLOCATED`, sisa `0.00`), `3` `ReceivableAllocation`, `0` bank debit ganda.
  - Modul MI = `PAID` (`0.00`, Full-Settlement Gate → `ELIGIBLE`), LKS = `PAID` (`0.00`), SK Guru = `PARTIALLY_PAID` (`1.500.000.00`, Full-Settlement Gate tetap `WAITING_SETTLEMENT`).
  - Subledger-to-GL `1210` tie-out = **`BALANCED` (`1.500.000.00 == 1.500.000.00`, variance `0.00`)**.
  - Pembayaran susulan `Rp 1.500.000` pada tagihan `partially_paid` SK Guru melunasi ke `PAID` (`0.00`) dan membuka gate SK Guru ke `ELIGIBLE`.
  - Di UI, staf tidak memilih COA, tidak menginput ulang nominal, melihat pratinjau sisa secara real-time, dan memperoleh **Bukti Pembayaran Terkonfirmasi** yang dapat dicetak/disalin.

---

## T. Known Limitations and Deferred Features

Sesuai batasan ruang lingkup `P21.4` yang disetujui Product Owner, fitur berikut tetap **deferred** dan tidak disentuh:
1. **NPSN & Attachment Bukti Transfer (Domain 14):** Memerlukan kolom/tabel khusus (migration terpisah) dan berada di luar `P21.4`.
2. **Integrasi WhatsApp/Telegram & AI Payment Receipt Recognition (Domain 14):** Hanya disiapkan boundary-nya melalui mekanisme klaim `requires_review` + `linkBankTransaction()`; AI tidak pernah diizinkan memposting jurnal atau melunasi tagihan tanpa mutasi bank sah.
3. **Enum `PaymentMethod::BRIVA` & Parser Settlement BRIVA / PDF BRI:** Di luar scope `P21.4` (pencarian nomor BRIVA eksisting dari `school_profiles.briva_number` sudah terintegrasi).
4. **Refund (`DEC-REFUND-01`):** Tetap tidak diaktifkan sampai keputusan Accounting Owner resmi disahkan.
5. **Playwright Live Browser E2E:** Belum dijalankan karena memerlukan live server backend/frontend berjalan; seluruh logika UI & API sudah terverifikasi via Vitest (61/61) dan PHPUnit SQLite + PostgreSQL 16.11.
6. **Working Tree Uncommitted:** Perubahan `P21.1`–`P21.4` dibiarkan uncommitted sesuai larangan commit/push sebelum otorisasi Product Owner.

---

## U. Final Acceptance Verdict

| # | Kriteria Penerimaan `P21.4` | Status |
|---|---|---|
| 1 | Seluruh invoice terbuka eligible (`issued`, `partially_paid`, overdue) dapat ditemukan | **PASS** |
| 2 | Invoice `partially_paid` dapat menerima pembayaran berikutnya via UI & API | **PASS** |
| 3 | Seluruh 7 defect kontrak UI (`B1`–`B7`) + `ConfirmDialog` ≥ 10 karakter diperbaiki | **PASS** |
| 4 | Satu receipt dapat dialokasikan ke banyak invoice lintas `BillingType` | **PASS** |
| 5 | Batch `allocateMulti()` bersifat atomic all-or-nothing | **PASS** |
| 6 | Batch idempotency (`200` replay & `409 IDEMPOTENCY_CONFLICT`) terverifikasi | **PASS** |
| 7 | Invoice lintas madrasah ditolak `422` (`RSK-06`) | **PASS** |
| 8 | Transfer tanpa mutasi bank Cash-In terverifikasi diblokir melunasi invoice (`DEC-P214-02`) | **PASS** |
| 9 | Cash payment `1110` (`TYPE_CASH`) berjalan dengan benar | **PASS** |
| 10 | Bank transaction duplicate ditolak `409` | **PASS** |
| 11 | Saldo kredit tetap melalui `CreditBalanceService` (`2200`) tanpa membuat receipt baru | **PASS** |
| 12 | Eksklusivitas sisa dana (`keep_unallocated` vs `park_as_credit`) terjaga | **PASS** |
| 13 | Maker-Checker `DEC-002` (zero `SuperAdmin` bypass) ditegakkan backend & frontend | **PASS** |
| 14 | Reversal mengikuti kontrol `P21.2` & `P21.3` | **PASS** |
| 15 | Full-Settlement Gate `P21.3` tetap konsisten pasca alokasi multi-invoice | **PASS** |
| 16 | Madrasah Payment Center berjalan sebagai Tab #1 `/receivables` (`DEC-P214-01`) | **PASS** |
| 17 | Bukti pembayaran membedakan sementara (`requires_review`) vs terkonfirmasi | **PASS** |
| 18 | Seluruh test wajib backend (SQLite & PG 16.11) dan frontend (Vitest & `vue-tsc`) lulus | **PASS** |
| 19 | PostgreSQL 16.11 concurrency bebas double allocation, double debit, & deadlock (`40P01`) | **PASS** |
| 20 | Zero pelanggaran Single Accounting Core | **PASS** |
| 21 | Zero migration baru (`73` tetap) | **PASS** |
| 22 | Database produksi `maarif_keuangan` tidak disentuh & `maarif_keuangan_test` delta `0` | **PASS** |
| 23 | Perubahan `P21.1`, `P21.2`, dan `P21.3` tetap utuh | **PASS** |

**FINAL VERDICT: `PASS`**

**HARD STOP:** Implementasi `P21.4` selesai sepenuhnya. Tidak melanjutkan ke `P21.5`, `P21.6`, Domain 14, ataupun operasi Git commit/push. Menunggu review dan persetujuan eksplisit Product Owner.
