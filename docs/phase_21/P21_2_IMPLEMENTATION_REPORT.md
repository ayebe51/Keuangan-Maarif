# P21.2 — IMPLEMENTATION REPORT: MANUAL JOURNAL CONTROL & REVERSAL INTEGRITY HARDENING (`P0-02`)

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Phase / Scope:** `P21.2` (`P0-02` — Manual Journal Control `1210` & `2200`, Reversal Segregation of Duties, `program_id` Preservation)  
**Mode:** Controlled Implementation (Authorized explicitly for `P21.2` only)  
**Report Date:** 28 Desember 2026  

---

## A. Executive Summary

Seluruh ruang lingkup `P21.2` (`P0-02`) telah diimplementasikan dan diverifikasi pada lapisan backend, accounting core, frontend, dan pengujian terisolasi:

1. **Backend Manual Journal Control (`1210`, `2200`, `21xx`, `2300`):** `JournalEntryController::store()` kini menegakkan guard terpusat `assertNoDirectControlAccountPosting()` pada seluruh baris jurnal untuk memblokir direct manual journal ke akun kontrol **`1210`** (*Piutang Madrasah*) dan **`2200`** (*Titipan / Unapplied Cash*) dengan HTTP `422` (`DIRECT_CONTROL_ACCOUNT_POSTING_BLOCKED`), sembari mempertahankan blokir eksisting pada **`21xx`/fund-bound** (`DIRECT_FUND_CONTROL_ACCOUNT_POSTING_BLOCKED`) dan **`2300`** (`INVALID_PAYROLL_WORKFLOW`). Jalur automated posting (`JournalPostingService::postSystemAutomated()`) dan posting subledger kanonik tetap bekerja penuh tanpa hambatan.
2. **Frontend Manual Journal Control:** `frontend/src/types/journals.ts` menyediakan satu sumber aturan kanonik (`getProtectedControlAccountInfo()`, `isProtectedManualJournalAccount()`, `PROTECTED_CONTROL_ACCOUNT_CODES`) yang digunakan oleh `ManualJournalModal.vue` untuk menonaktifkan pilihan akun `1210`, `21xx`/fund-bound, `2200`, dan `2300`, memberi label/penjelasan modul pengganti yang jelas, serta memblokir submit jika dimanipulasi di sisi klien.
3. **Reversal Segregation of Duties (`DEC-002` Zero Bypass):** Pengecualian `! $user->isSuperAdmin()` pada `JournalPostingService::reverse()` (Guard 3) telah dihapus. Kini tidak ada peran—termasuk `SUPER_ADMIN`—yang dapat melakukan *self-reversal* atas jurnal yang dibuatnya sendiri.
4. **Program Dimension Preservation (`program_id`):** `JournalPostingService::reverse()` kini menyalin `program_id` dari setiap baris `JournalLine` sumber ke baris jurnal reversal cerminan bersama seluruh dimensi akuntansi lainnya (`bank_account_id`, `counterparty_id`, `fund_id`, `receivable_id`).
5. **Verifikasi & Regresi:**
   - **Targeted P21.2 Backend Tests (SQLite):** `9/9 PASS` (`101` assertions).
   - **Full SQLite Backend Regression Suite:** `853/853 PASS` (`7.230` assertions, `0` failure/error/skipped), mencakup seluruh 80 referensi `journal-entries`, seluruh pengujian reversal/SoD/subledger, serta seluruh perubahan `P21.1`.
   - **Targeted PostgreSQL 16.11 Integration Tests (`maarif_keuangan_test`):** `11/11 PASS` (`118` assertions, **`0` delta** pada seluruh tabel sebelum vs sesudah pengujian).
   - **Laravel Pint PSR-12:** `PASSED` pada seluruh 5 file PHP `P21.2`.
   - **Frontend Verification:** `vue-tsc --noEmit` (`0` errors) dan Vitest `15/15` test files (`56/56 PASS`).

**Final Acceptance Verdict:** **`PASS`**

---

## B. Repository Baseline Before P21.2

Pemeriksaan baseline dilakukan sebelum perubahan file apa pun:

| Item | Nilai Terverifikasi |
|---|---|
| **Branch** | `main` |
| **HEAD Commit** | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (`test(allocation): cover policy API, split cancellation, and frontend panels`) |
| **HEAD Commit Timestamp** | `2027-05-27 16:20:00 +0700` (future-date anomaly telah dicatat pada `P21.0`; tidak dilakukan rewrite history) |
| **Uncommitted `P21.1` Tracked Files (Preserved Intact)** | 9 file modified (`BankTransferPostingCoordinator.php`, `FundService.php`, `FundController.php`, `bootstrap/app.php`, `routes/api.php`, `FundAllocationLifecycleTest.php`, `FundMasterHardeningTest.php`, `FundRbacAuthorizationTest.php`, `MasterDataTest.php`) |
| **Untracked Files/Dirs Before `P21.2` (Preserved Intact)** | `Sumber/`, `feature_gap_audit/`, `financial_forensic_july/`, `financial_forensic_july_supplemental/`, `backend/tests/Feature/P21_1_LegacyFundDecommissionAndBankTransferExceptionTest.php`, `docs/phase_21/P21_1_IMPLEMENTATION_REPORT.md` |
| **Migration Count** | `73` (tidak berubah selama `P21.2`) |
| **PostgreSQL Test DB (`maarif_keuangan_test`) Pre-Run Baseline** | `73` migrations, `1` org (`LP-MAARIF-CLP`), `15/15` immutability triggers enabled (`0` disabled), counts: `users=25`, `journal_entries=1611`, `funds=14`, `receivables=97`, `bank_transactions=1361`, `audit_logs=3719` |

Seluruh perubahan `P21.1` tetap utuh dan tidak tertimpa. Tidak ada `git reset`, `git checkout`, `git clean`, `git stash`, commit, atau push yang dijalankan.

---

## C. Existing Journal Control Architecture

Audit atas `backend/routes/api.php`, `JournalEntryController.php`, dan seluruh pemanggil `JournalPostingService::createDraft()` serta `JournalPostingService::reverse()` mengonfirmasi:

1. **Single Manual Journal Endpoint:** `POST /api/v1/journal-entries` (`JournalEntryController::store`) adalah **satu-satunya** endpoint API untuk membuat draft jurnal manual. Tidak ditemukan endpoint manual jurnal alternatif yang melewati controller ini.
2. **Pemisahan Jalur Manual vs Otomatis/Subledger:**
   - Guard kontrol akun ditempatkan pada batas API manual (`JournalEntryController::store()`), bukan di dalam `JournalPostingService::createDraft()`, karena seluruh service subledger resmi (`InvoiceService`, `PaymentAllocationEngine`, `CreditBalanceService`, `UnappliedCashHandler`, `OpeningBalanceService`, `FundAllocationService`, `FundRealizationService`, `FundReturnService`, `PayrollRunService`, `PayrollDisbursementService`, `BankTransactionSplitService`, `JournalDraftGenerator`) secara sah memposting ke `1210`, `21xx`, `2200`, dan `2300` melalui Single Accounting Core (`JournalPostingService`).
   - Jalur sistem otomatis tetap berjalan eksklusif melalui `JournalPostingService::postSystemAutomated()` dengan `posted_by = NULL` dan `posted_by_rule_id = <rule_id>`.
3. **Celah Sebelum `P21.2`:**
   - `JournalEntryController::assertNoDirectFundControlAccountPosting()` hanya memblokir `21xx`/fund-bound dan `2300`, tetapi belum memblokir `1210` dan `2200`.
   - `frontend/src/types/journals.ts` (`isProtectedFundControlAccount()`) dan `ManualJournalModal.vue` hanya menonaktifkan `21xx`/fund-bound (bahkan mengecualikan `2200` dan belum menutup `1210` dan `2300`).
   - `JournalPostingService::reverse()` baris 554 memuat bypass `&& ! $user->isSuperAdmin()` pada pemeriksaan self-reversal.
   - `JournalPostingService::reverse()` baris 612–624 menyalin `bank_account_id`, `counterparty_id`, `fund_id`, dan `receivable_id`, tetapi **tidak menyalin `program_id`** (kolom yang ditambahkan pada migrasi `2026_11_01_600000_add_fund_matching_columns_to_business_transactions.php`).

---

## D. Manual Journal Control Changes

### 1. Exception Domain Kanonik Baru
- **File:** `backend/app/Domain/Accounting/Exceptions/DirectControlAccountPostingException.php`
- **Properties:** `int $accountId`, `string $accountCode`, `string $requiredModule`, `string $message`
- **HTTP Renderer (`backend/bootstrap/app.php`):**
  - Status: HTTP `422 Unprocessable Entity`
  - Error code: `DIRECT_CONTROL_ACCOUNT_POSTING_BLOCKED`
  - Payload: `message`, `error`, `account_id`, `account_code`, `required_module`

### 2. Perluasan Guard pada `JournalEntryController`
- **File:** `backend/app/Http/Controllers/Api/JournalEntryController.php`
- **Method:** `store()` memanggil `assertNoDirectControlAccountPosting(int $organizationId, array $lines)` sebelum `postingService->createDraft()`.
- **Cakupan Pemeriksaan:** Mengumpulkan seluruh `account_id` unik dari **semua baris** (`$validated['lines']`), memuat akun milik tenant aktif, lalu memeriksa setiap akun terhadap aturan berikut:

| Akun Kontrol | Exception | HTTP Status | Error Code | Modul Resmi Pengganti |
|---|---|---|---|---|
| `21xx` (postable, `!== 2200`) atau terikat di `funds.account_id` | `DirectFundControlAccountPostingException` | `422` | `DIRECT_FUND_CONTROL_ACCOUNT_POSTING_BLOCKED` | Modul Dana & Alokasi (`Fund Subledger`, AD-F05) |
| `1210` (*Piutang Madrasah*) | `DirectControlAccountPostingException` | `422` | `DIRECT_CONTROL_ACCOUNT_POSTING_BLOCKED` | Modul Tagihan & Piutang (`receivable_subledger`) |
| `2200` (*Titipan / Unapplied Cash*) | `DirectControlAccountPostingException` | `422` | `DIRECT_CONTROL_ACCOUNT_POSTING_BLOCKED` | Modul Penerimaan & Saldo Kredit (`unapplied_cash_credit_balance`) |
| `2300` (*Utang Honor & Gaji Staff*) | `InvalidPayrollWorkflowException` | `422` | `INVALID_PAYROLL_WORKFLOW` | Modul Absensi & Honor Staff |

- **Kompatibilitas Cross-Tenant:** Jika request mengirim `account_id` milik organisasi lain, query ber-scope `organization_id` tidak mengembalikannya, sehingga langsung diteruskan ke `JournalPostingService::createDraft()` -> `AccountService::ensurePostable()` yang melempar `CrossTenantViolationException` (HTTP `403`).
- **Kompatibilitas Automated Posting:** Tidak menyentuh `JournalPostingService::createDraft()`, `post()`, maupun `postSystemAutomated()`.

---

## E. Frontend Control Changes

### 1. Sumber Aturan Tunggal pada Frontend
- **File:** `frontend/src/types/journals.ts`
- **Tambahan:**
  - Konstanta `PROTECTED_CONTROL_ACCOUNT_CODES` (`RECEIVABLE: '1210'`, `UNAPPLIED_CASH: '2200'`, `PAYROLL: '2300'`).
  - `getProtectedControlAccountInfo(account, fundBoundAccountIds)` yang mengembalikan metadata kategori (`fund` | `receivable` | `unapplied_cash` | `payroll`), `badge`, `moduleLabel`, dan `reason` berbahasa Indonesia yang konsisten 1:1 dengan `JournalEntryController::assertNoDirectControlAccountPosting()`.
  - `isProtectedManualJournalAccount(account, fundBoundAccountIds)` sebagai guard utama untuk form jurnal manual.
  - `isProtectedFundControlAccount()` dipertahankan untuk backward compatibility dan mendelegasikan ke `getProtectedControlAccountInfo()`.
- **Catatan Desain:** Tabel `accounts` belum memiliki kolom boolean/enum `is_control_account` dari backend (penambahan kolom memerlukan migrasi yang dilarang pada `P21.2`). Oleh karena itu, aturan frontend dipusatkan pada satu fungsi deterministik di `frontend/src/types/journals.ts` yang mereplikasi aturan backend secara eksak dan tetap dilindungi oleh validasi authoritative di backend (`422`).

### 2. Pembaruan `ManualJournalModal.vue`
- **File:** `frontend/src/components/journals/ManualJournalModal.vue`
- **Perubahan:**
  - `isAccountBlocked()` kini memanggil `isProtectedManualJournalAccount()` (memblokir `1210`, `21xx`/fund-bound, `2200`, dan `2300`).
  - `getAccountBlockBadge()` menampilkan badge informatif spesifik per subledger di dropdown COA (`[Diblokir Subledger Piutang]`, `[Diblokir AD-F05]`, `[Diblokir Subledger Titipan]`, `[Diblokir Subledger Honor]`) dengan atribut `:disabled="isAccountBlocked(acc)"`.
  - Banner informasi diperbarui menjadi **Proteksi Akun Kontrol Subledger** yang menjelaskan seluruh empat kelompok akun kontrol secara jelas.
  - `handleSubmit()` memblokir submit jika terdapat akun kontrol terpilih dan menampilkan pesan alasan spesifik modul pengganti.
  - Akun operasional sah (mis. `1110`, `4100`, `5100`) tetap dapat dipilih dan disubmit secara normal.

---

## F. Reversal SoD Changes

- **File:** `backend/app/Domain/Accounting/Services/JournalPostingService.php`
- **Method:** `reverse(JournalEntry $originalEntry, User $user, ?string $reversalDate = null, string $reason = ''): JournalEntry`
- **Perubahan pada Guard 3 (baris 553–556):**
  - **Sebelum:** `if ((int) $originalEntry->created_by === (int) $user->id && ! $user->isSuperAdmin())`
  - **Sesudah:** `if ($originalEntry->created_by !== null && (int) $originalEntry->created_by === (int) $user->id)`
- **Efek Kontrol:**
  - Maker (peran apa pun) yang mencoba melakukan reversal atas jurnal buatannya sendiri → melempar `SegregationOfDutiesException` (HTTP `403`, `SEGREGATION_OF_DUTIES_VIOLATION`).
  - `SUPER_ADMIN` yang membuat jurnal lalu mencoba membalik jurnalnya sendiri → ditolak dengan `SegregationOfDutiesException` (HTTP `403`, zero bypass, sesuai `DEC-002`).
  - Approver/Checker berizin `journal.reverse` yang berbeda dari Maker (termasuk membalik jurnal buatan `SUPER_ADMIN` atau `SUPER_ADMIN` membalik jurnal buatan Operator) → berhasil.
  - Seluruh guard lain (`AlreadyReversedException`, status `POSTED`, `ClosedFiscalPeriodException` dengan `lockForUpdate()`, permission `journal.reverse` pada controller, validasi `reason` minimal 5 karakter, dan `AuditService::log('JOURNAL_REVERSED')`) tetap utuh.

---

## G. Program Dimension Preservation

- **File:** `backend/app/Domain/Accounting/Services/JournalPostingService.php`
- **Method:** `reverse()` (baris 610–626)
- **Perubahan:** Menambahkan `'program_id' => $origLine->program_id` saat membuat baris `JournalLine` cerminan dari setiap `$origLine` (diambil berurutan melalui `$originalEntry->lines()->orderBy('line_number')->get()`).
- **Kelengkapan Dimensi yang Dipertahankan pada Setiap Baris Reversal:**
  - `line_number` (sama dengan baris sumber)
  - `account_id` (sama dengan baris sumber)
  - `debit` ← `$origLine->credit`, `credit` ← `$origLine->debit` (nilai `DECIMAL(18,2)` melalui `Money` accessor)
  - `bank_account_id` ← `$origLine->bank_account_id`
  - `counterparty_id` ← `$origLine->counterparty_id`
  - `fund_id` ← `$origLine->fund_id`
  - `program_id` ← `$origLine->program_id` *(ditambahkan pada P21.2)*
  - `receivable_id` ← `$origLine->receivable_id`
- **Immutability & Traceability:** Jurnal sumber tidak diubah barisnya (immutability `JournalEntry`/`JournalLine` & trigger PostgreSQL `P14.4` terjaga), hanya status transisi sah `POSTED -> REVERSED` dengan tautan dua arah `reversed_entry_id` dan pencatatan `audit_logs` (`JOURNAL_REVERSED`).

---

## H. Legacy Test Reference Audit (80+ References)

Seluruh **80 referensi `journal-entries`** pada 14 file test backend, **65 referensi `reverse`** pada 36 file test backend, dan **1 test frontend (`p12_4Journals.spec.ts`)** telah diaudit satu per satu sebelum dan sesudah implementasi:

### 1. Audit 80 Referensi `journal-entries` di Backend Tests

| File Test | Jumlah Ref | Jenis Operasi & Akun yang Digunakan | Klasifikasi Audit | Tindakan |
|---|---:|---|---|---|
| `AccountingApiTest.php` | 4 | `POST` manual (`5100`/`1110`), `post` SoD, `reverse` (Admin != Maker) | Akun operasional sah + reversal lintas user | Tidak diubah (PASS) |
| `AdversarialFundSecurityTest.php` | 1 | `POST` manual ke `2110` menguji penolakan `422 DIRECT_FUND_CONTROL_ACCOUNT_POSTING_BLOCKED` | Menguji penolakan control account | Tidak diubah (PASS) |
| `FundReconciliationAndPositionTest.php` | 2 | 1x `POST` ke `2110` (assert `422`), 1x `POST` ke `1110`/`4100` (assert `201`) | Menguji penolakan `2110` + jalur operasional sah | Tidak diubah (PASS) |
| `JournalAndPostingRbacTest.php` | 10 | `GET`, `POST` (`5100`/`1110`), `/post`, `/reverse` untuk RBAC matrix | Akun operasional sah + RBAC | Tidak diubah (PASS) |
| `OperationalThreeUserRbacTest.php` | 11 | `GET`, `POST` (`1110`/`4100`), `/post`, `/reverse` untuk 3 role operasional | Akun operasional sah + RBAC/SoD | Tidak diubah (PASS) |
| `P141AuthAndRbacSecurityTest.php` | 17 | `GET`, `POST` (`1110`/`4100`), `/post`, `/reverse` untuk 8 role | Akun operasional sah + RBAC | Tidak diubah (PASS) |
| `P142TenantIsolationMatrixTest.php` | 14 | `GET`, `POST` (`cashA`/`revA` + cross-tenant dimensions), `/post` | Akun operasional sah + cross-tenant `403` | Tidak diubah (PASS) |
| `P143PeriodLockEnforcementTest.php` | 4 | `POST` (`cashAccount`/`revenueAccount`), `/post` pada period lock/reopen | Akun operasional sah + period lock | Tidak diubah (PASS) |
| `P144ImmutableJournalAndAuditTest.php` | 1 | `/post` pada draft `SUPER_ADMIN` (`cashAccount`/`expenseAccount`) | Akun operasional sah + SoD self-post | Tidak diubah (PASS) |
| `P146FullBackendE2ELifecycleTest.php` | 7 | 1x `POST` ke `2110` (assert `422`), 2x `POST` (`1110`/`4100`), `/post`, `/reverse` | Penolakan `2110` + operasional sah + reversal | Tidak diubah (PASS) |
| `P185DisbursementAndReconciliationTest.php` | 1 | `POST` ke `2300` menguji penolakan `422 INVALID_PAYROLL_WORKFLOW` | Menguji penolakan control account `2300` | Tidak diubah (PASS) |
| `P195PwaAttendanceApiAndPayrollIntegrationTest.php` | 1 | `GET /api/v1/journal-entries` oleh `STAFF_ABSENSI` (assert `403`) | RBAC isolation | Tidak diubah (PASS) |
| `PostgreSqlP142TenantIsolationTest.php` | 5 | `GET`, `POST` (`cashA`/`revA` + cross-tenant `receivable_id`/`program_id`) | Akun operasional sah + cross-tenant PG | Tidak diubah (PASS) |
| `PostgreSqlP146FullE2ELifecycleTest.php` | 2 | 1x `POST` ke `2110` (assert `422`), 1x `POST` post-close (`1110`/`4100`, assert `422`) | Penolakan `2110` + period lock PG | Tidak diubah (PASS) |
| **Total Backend** | **80** | **0 test backend lama yang memposting manual ke `1210`/`2200` dengan ekspektasi `201`** | **Seluruh 80 referensi bersih & lulus tanpa modifikasi** | **0 fixture backend diubah** |

### 2. Audit 65 Referensi `reverse` di Backend Tests
- Seluruh 65 pemanggilan reversal pada 36 file test backend (unit, feature, dan PostgreSQL) telah diperiksa: seluruh test reversal yang mengharapkan sukses menggunakan Checker/Admin berbeda dari Maker. Tidak ditemukan satu pun test backend yang bergantung pada bypass `SUPER_ADMIN` self-reversal.

### 3. Audit Referensi Frontend Tests
- **`frontend/tests/components/p12_4Journals.spec.ts` (baris 168):** Sebelum `P21.2`, test ini secara eksplisit mengasertasi `expect(opt2200?.attributes('disabled')).toBeUndefined();` karena perilaku lama hanya memblokir `21xx`. Sesuai spesifikasi `P21.2`, test ini diperbarui untuk memverifikasi bahwa `1210`, `2110` (`21xx`), `2200`, dan `2300` seluruhnya **disabled** dengan badge modul masing-masing, sementara akun operasional `1110` dan `5100` tetap aktif.

---

## I. Files Changed

### File yang Ditambahkan / Dimodifikasi Khusus untuk `P21.2`

| File | Jenis Perubahan | Ringkasan |
|---|---|---|
| `backend/app/Domain/Accounting/Exceptions/DirectControlAccountPostingException.php` | **NEW** | Domain exception kanonik untuk blokir manual posting ke akun kontrol subledger (`1210`, `2200`) |
| `backend/bootstrap/app.php` | **MODIFIED** | Menambahkan HTTP `422` JSON renderer `DIRECT_CONTROL_ACCOUNT_POSTING_BLOCKED` (menjaga renderer `P21.1` tetap utuh) |
| `backend/app/Http/Controllers/Api/JournalEntryController.php` | **MODIFIED** | Memperluas `assertNoDirectControlAccountPosting()` untuk memblokir `1210` & `2200` selain `21xx`/fund-bound & `2300` pada seluruh baris |
| `backend/app/Domain/Accounting/Services/JournalPostingService.php` | **MODIFIED** | Menghapus bypass `! $user->isSuperAdmin()` pada `reverse()` Guard 3 dan menyalin `'program_id' => $origLine->program_id` pada baris reversal |
| `frontend/src/types/journals.ts` | **MODIFIED** | Menambahkan `PROTECTED_CONTROL_ACCOUNT_CODES`, `getProtectedControlAccountInfo()`, dan `isProtectedManualJournalAccount()` untuk `1210`, `21xx`/fund-bound, `2200`, dan `2300` |
| `frontend/src/components/journals/ManualJournalModal.vue` | **MODIFIED** | Memblokir pilihan & submit akun `1210`, `21xx`/fund-bound, `2200`, `2300` dengan banner dan pesan panduan modul resmi |
| `backend/tests/Feature/P21_2_ManualJournalControlAndReversalIntegrityTest.php` | **NEW** | 9 test feature mencakup seluruh skenario wajib `P21.2` (Manual Control, Automated Posting, Reversal SoD + zero SuperAdmin bypass, Permission/Period/Double-Reversal, `program_id` preservation) |
| `frontend/tests/components/p12_4Journals.spec.ts` | **MODIFIED** | Memperbarui test `ManualJournalModal` untuk memverifikasi blokir `1210`, `2110`, `2200`, `2300` dan kebebasan akun operasional `1110`/`5100` |
| `docs/phase_21/P21_2_IMPLEMENTATION_REPORT.md` | **NEW** | Laporan implementasi resmi `P21.2` |

### File `P21.1` Uncommitted (Dipertahankan Utuh, Tidak Dimodifikasi di `P21.2`)
- `backend/app/Domain/Accounting/Services/BankTransferPostingCoordinator.php`
- `backend/app/Domain/Fund/Services/FundService.php`
- `backend/app/Http/Controllers/Api/FundController.php`
- `backend/routes/api.php`
- `backend/tests/Feature/FundAllocationLifecycleTest.php`
- `backend/tests/Feature/FundMasterHardeningTest.php`
- `backend/tests/Feature/FundRbacAuthorizationTest.php`
- `backend/tests/Feature/MasterDataTest.php`
- `backend/tests/Feature/P21_1_LegacyFundDecommissionAndBankTransferExceptionTest.php`
- `docs/phase_21/P21_1_IMPLEMENTATION_REPORT.md`

---

## J. Unit/Feature/PostgreSQL/Frontend Test Results

Seluruh pengujian di bawah ini **benar-benar dijalankan** pada environment terisolasi:

| Suite / Command | Environment | Executed | Passed | Failed | Errors | Skipped | Assertions | Durasi | Status |
|---|---|---:|---:|---:|---:|---:|---:|---:|---|
| `P21_2_ManualJournalControlAndReversalIntegrityTest.php` | SQLite `:memory:` | 9 | 9 | 0 | 0 | 0 | 101 | 5,46s | **PASS** |
| **Full Backend Regression (`--filter "^((?!PostgreSql).)*$"`)** | SQLite `:memory:` | **853** | **853** | **0** | **0** | **0** | **7.230** | **606,53s** | **PASS** |
| **PostgreSQL 16.11 Targeted Integration** (`PostgreSqlP144ImmutabilityTriggersTest`, `PostgreSqlP142TenantIsolationTest`, `PostgreSqlP146FullE2ELifecycleTest`, `PostgreSqlJournalSourceIntegrationTest`, `PostgreSqlAutomationPostingIntegrationTest`) | PostgreSQL 16.11 (`maarif_keuangan_test`) | **11** | **11** | **0** | **0** | **0** | **118** | **16,80s** | **PASS** |
| Laravel Pint `--test` (5 file PHP `P21.2`) | CLI | 5 files | 5 | 0 | 0 | 0 | — | <2s | **PASS** |
| Frontend TypeScript (`npx vue-tsc --noEmit`) | Node/TS 5.8.2 | — | 0 errors | 0 | 0 | 0 | — | ~18s | **PASS** |
| Frontend Vitest (`npx vitest run`) | jsdom / Vitest 3.2.7 | 56 (15 files) | 56 | 0 | 0 | 0 | — | 10,20s | **PASS** |

### Daftar Test Spesifik `P21_2_ManualJournalControlAndReversalIntegrityTest` (9/9 PASS)
1. `test_manual_journal_to_1210_is_blocked_with_422`
2. `test_manual_journal_to_2200_is_blocked_with_422`
3. `test_manual_journal_to_21xx_and_2300_remain_blocked`
4. `test_mixed_multi_line_manual_journal_inspects_all_lines_and_blocks_control_accounts`
5. `test_manual_journal_with_valid_operational_accounts_succeeds`
6. `test_automated_posting_and_canonical_core_service_remain_unaffected`
7. `test_maker_and_super_admin_cannot_self_reverse_own_journal`
8. `test_reversal_enforces_permission_period_lock_and_double_reversal_guards`
9. `test_reversal_preserves_program_id_across_single_null_and_multi_line_journals`

*Catatan transparansi cakupan PG:* 5 suite PostgreSQL legacy (`PostgreSqlBankTransferConcurrencyTest`, `PostgreSqlGoldenGateConcurrencyTest`, `PostgreSqlHumanApprovalPostingTest`, `PostgreSqlPaymentAllocationIntegrationTest`, `PostgreSqlPeriodLockConcurrencyTest`) yang telah teridentifikasi pada `P21.0` meninggalkan residual pada `org_id = 1` tidak dijalankan ulang di `P21.2` untuk mencegah penambahan residual baru pada `maarif_keuangan_test` sebelum refactoring PG Test Hygiene disetujui secara terpisah. Seluruh 5 suite PG yang berkaitan langsung dengan manual journal, immutability, reversal, tenant isolation, provenance, dan automated posting telah dijalankan dan lulus 11/11 dengan `0` delta.

---

## K. Database Isolation Evidence

Pemeriksaan read-only langsung ke `maarif_keuangan_test` (dengan guard `current_database() === 'maarif_keuangan_test'`, **zero connection** ke produksi `maarif_keuangan`):

| Metrik (`maarif_keuangan_test`) | Sebelum PG Tests (`04:05:40 UTC`) | Sesudah PG Tests (`04:19:10 UTC`) | Delta |
|---|---:|---:|---:|
| `current_database()` | `maarif_keuangan_test` | `maarif_keuangan_test` | Exact match |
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

- Database produksi `maarif_keuangan`: **tidak pernah dihubungi atau dimodifikasi.**
- Tidak ada migration baru (`73` tetap), tidak ada `migrate:fresh`, tidak ada penghapusan residual data manual, dan tidak ada trigger yang dinonaktifkan.

---

## L. Regression and Architecture Compliance

| Invarian Arsitektur | Status | Bukti |
|---|---|---|
| Single Accounting Core (`JournalPostingService`) | **COMPLIANT** | Tidak ada accounting engine kedua; seluruh posting tetap melalui `JournalPostingService` |
| `postSystemAutomated()` & `journal_entry_sources` | **COMPLIANT** | Diverifikasi oleh `P21_2_ManualJournalControlAndReversalIntegrityTest` + `PostgreSqlAutomationPostingIntegrationTest` + `PostgreSqlJournalSourceIntegrationTest` |
| Maker-Checker `DEC-002` (Zero `SuperAdmin` bypass) | **COMPLIANT** | Bypass `! $user->isSuperAdmin()` di `reverse()` dihapus dan diuji pada level service & API |
| COA Isolation (`1210`, `21xx`, `2200`, `2300`) | **COMPLIANT** | Keempat kelompok akun kontrol terblokir di API `POST /api/v1/journal-entries` dan di `ManualJournalModal.vue` |
| PostgreSQL Immutability `P14.4` | **COMPLIANT** | `15/15` trigger aktif; `PostgreSqlP144ImmutabilityTriggersTest` PASS |
| Presisi Moneter `BCMath` / `DECIMAL(18,2)` | **COMPLIANT** | `0` kemunculan `(float)`, `(double)`, atau `floatval(` pada seluruh file PHP `P21.2` |
| Tenant Isolation | **COMPLIANT** | `P142TenantIsolationMatrixTest` & `PostgreSqlP142TenantIsolationTest` PASS |
| Fiscal Period Lock & Reversal Idempotency | **COMPLIANT** | `P143PeriodLockEnforcementTest` & `P21_2` test PASS |
| `RINCIAN MAKMUR` (`R14/L3`) Excluded Permanently | **COMPLIANT** | `0` kemunculan pada seluruh perubahan `P21.2` |
| Keutuhan Perubahan `P21.1` | **COMPLIANT** | Seluruh 9 file + test `P21.1` utuh dan lulus dalam full SQLite regression `853/853` |

---

## M. Known Limitations and Remaining Risks

1. **Sinkronisasi Metadata Control Account Backend–Frontend:** Saat ini identifikasi akun kontrol (`1210`, `21xx`, `2200`, `2300`) di frontend bersumber pada satu helper kanonik di `frontend/src/types/journals.ts` karena schema `accounts` belum memiliki flag metadata kontrol tersendiri (tanpa migrasi di `P21.2`). Risiko drift rendah karena backend tetap menjadi enforcement gate authoritative (HTTP `422`), namun di wave mendatang atribut `is_manual_posting_blocked` / `control_module` dapat diekspos langsung pada payload `GET /api/v1/accounts` (tanpa migrasi jika dihitung di serializer/resource).
2. **UI Hint Self-Reversal di `JournalLedgerPanel.vue`:** Panel detail jurnal (`JournalLedgerPanel.vue`) saat ini belum menonaktifkan tombol *"Proses Reversal Jurnal"* secara proaktif di UI ketika user yang login adalah Maker (tetap ditolak oleh backend dengan HTTP `403 SEGREGATION_OF_DUTIES_VIOLATION` dan pesan error ditampilkan di modal). Sesuai pengendalian ruang lingkup `P21.2`, file `JournalLedgerPanel.vue` tidak diubah dan penambahan guard UI proaktif (`canApproveRecord('journal.reverse', creatorId)`) dapat dimasukkan pada penyempurnaan UI wave berikutnya.
3. **Pre-existing PG Test Residuals (`P21.0`):** Residual lama dari 5 suite PG legacy (`+14 JE / +14 bank_tx / +1 receivable / +34 audit_logs` pada `org_id = 1` di `maarif_keuangan_test`) tetap ada dan belum direset sesuai larangan `P21.2`. Pengujian PG yang dijalankan pada `P21.2` tidak menambah residual apa pun (`0` delta).
4. **Git Working Tree Uncommitted:** Perubahan `P21.1` dan `P21.2` belum di-commit sesuai aturan larangan commit/push sebelum otorisasi eksplisit Product Owner.

---

## N. Final Acceptance Verdict

| Kriteria Penerimaan `P21.2` | Status |
|---|---|
| 1. Direct manual journal ke `1210` ditolak (`422`) | **PASS** |
| 2. Direct manual journal ke `2200` ditolak (`422`) | **PASS** |
| 3. Larangan `21xx` dan `2300` tetap terjaga (`422`) | **PASS** |
| 4. Automated posting & subledger posting yang sah tetap berfungsi | **PASS** |
| 5. `SUPER_ADMIN` tidak dapat melakukan self-reversal (`403`) | **PASS** |
| 6. Maker tidak dapat melakukan self-reversal (`403`) | **PASS** |
| 7. Approver berbeda dapat melakukan reversal yang sah (`200`) | **PASS** |
| 8. `program_id` dipertahankan pada setiap baris reversal journal | **PASS** |
| 9. Reversal tetap balance (BCMath) dan memiliki audit trail & immutability | **PASS** |
| 10. Seluruh regression test yang diwajibkan lulus (`853/853` SQLite, `11/11` PG, `56/56` Vitest, `0` TS errors, Pint PASS) | **PASS** |
| 11. Tidak ada pelanggaran Single Accounting Core | **PASS** |
| 12. Tidak ada migration baru | **PASS** |
| 13. Database produksi (`maarif_keuangan`) tidak disentuh | **PASS** |
| 14. Perubahan `P21.1` tetap utuh | **PASS** |

**FINAL VERDICT: `PASS`**

**HARD STOP:** Implementasi `P21.2` selesai. Menunggu review dan persetujuan eksplisit Product Owner sebelum melanjutkan ke `P21.3` atau melakukan operasi Git commit/push.
