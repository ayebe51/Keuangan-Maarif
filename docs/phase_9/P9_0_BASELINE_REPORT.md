# LAPORAN AUDIT & VERIFIKASI BASELINE — SUBPHASE P9.0
## (P9.0 BASELINE VERIFICATION & EXISTING ARCHITECTURE DISCOVERY REPORT)
### Phase 9: Fund / Allocation Subledger & Restricted Fund Governance

**Project:** Sistem Keuangan LP Ma’arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Branch:** `main`  
**Head Commit:** `0d867b8` (*docs(phase_8): publish P8.8 Golden Gate verification and Phase 8 final sign-off reports*)  
**Execution Date:** 2 Desember 2026  
**Auditor / Architect:** Senior Software Engineer & Accounting Systems Architect  
**Execution Mode:** READ-ONLY AUDIT (ZERO APPLICATION CODE, ZERO MIGRATION, ZERO DB MUTATION)  
**P9.0 Exit Gate Verdict:** **`PASS — BASELINE VERIFIED (10 ARCHITECTURAL GAPS IDENTIFIED FOR P9.1–P9.8)`**  

---

## 1. EXECUTIVE SUMMARY

Subphase **P9.0 — Existing Architecture Discovery & Baseline Audit** dilaksanakan sebagai gerbang wajib sebelum dimulainya desain rinci maupun implementasi kode **Phase 9 (Fund / Allocation Subledger)**.

Audit ini melakukan pemeriksaan faktual langsung terhadap repositori Git, kode sumber aktual (`app/Domain/Fund/`, `app/Domain/Accounting/`, `app/Http/Controllers/Api/FundController.php`, `database/migrations/`, `database/seeders/`), status database aktif **PostgreSQL 16.11** (`maarif_keuangan` dan `maarif_keuangan_test`), serta eksekusi *full regression test suite* Phase 1–8.

### Ringkasan Hasil Verifikasi Faktual:
- **Git Baseline:** Branch `main` bersih (*clean working tree* pada seluruh kode backend & migrasi), HEAD commit `0d867b8`.
- **Runtime Environment:** PHP `8.3.29 (cli)`, Laravel Framework `13.25.0`, PostgreSQL `16.11` (64-bit).
- **Database Baseline (`maarif_keuangan`):** 44 migrasi diterapkan (Batch `14`), 50 tabel publik, 1 organisasi aktif (`LP-MAARIF-CLP`), `381` journal entries, `445` business transactions, **`0` rows di `funds` & `fund_allocations`** (*clean slate* untuk upgrade skema).
- **Dedicated Test DB (`maarif_keuangan_test`):** 44 migrasi diterapkan (Batch `2`), 1 organisasi, 3 master fund ter-seed, bersih dari artefak uji.
- **Full Regression Suite (`php artisan test`):** **630 / 630 PASS** (**2.588 assertions**, `0 failures`, `0 errors`, `0 skipped`, durasi `349,98 detik`).
- **Temuan Kritis Baseline:** Ditemukan **10 celah arsitektural, keamanan, dan integritas data nyata** pada *scaffold* Fund Phase 4 dan integrasi `ALLOCATION_DISBURSEMENT` Phase 7 yang seluruhnya telah dipetakan ke rencana remediasi Subfase `P9.1` s.d. `P9.8`.

---

## 2. REPOSITORY & RUNTIME ENVIRONMENT BASELINE

```text
Branch          : main (tracking origin/main)
HEAD Commit     : 0d867b8 docs(phase_8): publish P8.8 Golden Gate verification and Phase 8 final sign-off reports
PHP Version     : PHP 8.3.29 (cli) (ZTS Visual C++ 2019 x64)
Laravel Version : Laravel Framework 13.25.0
PostgreSQL      : PostgreSQL 16.11, compiled by Visual C++ build 1944, 64-bit
Primary DB      : maarif_keuangan (44 migrations, Max Batch 14, 50 public tables)
Test DB (PG)    : maarif_keuangan_test (44 migrations, Max Batch 2)
```

### Status Kode Sumber Eksisting Domain Fund:
1. `backend/app/Domain/Fund/Models/Fund.php` (79 baris)
2. `backend/app/Domain/Fund/Models/FundAllocation.php` (79 baris)
3. `backend/app/Domain/Fund/Services/FundService.php` (357 baris)
4. `backend/app/Domain/Fund/Exceptions/NegativeFundBalanceException.php` (19 baris)
5. `backend/app/Http/Controllers/Api/FundController.php` (219 baris)
6. `backend/app/Domain/Program/Models/Program.php` & `ProgramService.php` (Master dimensi Program eksisting)
7. `backend/bootstrap/app.php` (Exception renderer `NegativeFundBalanceException` $\rightarrow$ HTTP 422 `NEGATIVE_FUND_BALANCE` sudah terdaftar).

### Audit Code Style (Read-Only `vendor/bin/pint --test`):
- Seluruh 5 file Fund eksisting melaporkan diskrepansi `line_ending` (CRLF), serta minor PSR-12 formatting (`braces_position`, `unary_operator_spaces`, `not_operator_with_successor_space`, `single_line_empty_body`) pada `FundService.php` dan `FundController.php`. Akan dirapikan saat implementasi `P9.1`.

---

## 3. VERIFIKASI KONTRAK INTEGRASI PHASE 7 & PHASE 8 (SINGLE ACCOUNTING CORE)

Hasil inspeksi kode aktual memastikan seluruh komponen inti Phase 7 & Phase 8 tersedia dan kompatibel untuk Phase 9:

| Komponen / Service | Lokasi Kode | Status | Kontrak Relevan untuk Phase 9 |
| :--- | :--- | :---: | :--- |
| **`JournalPostingService`** | `Domain/Accounting/Services` | `[OK]` | `createDraft()`, `post()`, `postSystemAutomated()`, `reverse()` — Single Accounting Core wajib. |
| **`PostingMatrixResolver`** | `Domain/Accounting/Services` | `[OK]` | `PostingCategory::ALLOCATION_DISBURSEMENT` sudah terdefinisi: `debitRole = FUND_ALLOCATION`, `creditRole = BANK`, `direction = OUT`, `pnlImpact = DEBIT_LIABILITY`. |
| **`AccountMappingResolver`** | `Domain/Accounting/Services` | `[OK — PERLU HARDENING]` | `resolveFundAllocationAccount()` sudah memvalidasi `TYPE_LIABILITY` & `BALANCE_CREDIT`, tetapi masih memiliki *silent fallback* ke akun `2110` saat `fund.account_id IS NULL`. |
| **`JournalDraftGenerator`** | `Domain/Accounting/Services` | `[OK]` | Sudah meneruskan `fundId` pada baris debit untuk `PostingCategory::ALLOCATION_DISBURSEMENT`. |
| **`FiscalPeriodService`** | `Domain/Accounting/Services` | `[OK — PERLU EXTEND]` | `ensureDateInOpenPeriod(..., lockForUpdate: true)` siap pakai; `closePeriod()` sudah memblokir selisih Piutang `1210` (`RSK-18`), perlu diperluas dengan gate Fund Subledger vs GL `21xx`. |
| **`AutoPostEligibilityPolicy`** | `Domain/Accounting/Services` | `[GAP KRITIS]` | Memiliki guard untuk `RECEIVABLE_PAYMENT`, `UNAPPLIED_CASH`, dan `BANK_TRANSFER`, **namun belum memiliki domain guard untuk `ALLOCATION_DISBURSEMENT`**. |
| **`AutoPostExecutionCoordinator`** | `Domain/Accounting/Services` | `[GAP KRITIS]` | Menyinkronkan subledger untuk `RECEIVABLE_PAYMENT` (P8.6), **namun belum menyinkronkan subledger untuk `ALLOCATION_DISBURSEMENT`**. |
| **`BusinessTransactionPostingCoordinator`** | `Domain/Accounting/Services` | `[GAP KRITIS]` | `approveAndPost()` dan `reverse()` belum menyinkronkan `FundRealization` saat memposting/membalik `ALLOCATION_DISBURSEMENT`. |
| **`JournalEntrySource`** | `Domain/Accounting/Models` | `[PERLU EXTEND]` | Constraint `chk_je_sources_type` saat ini baru menerima tipe Phase 7 & Phase 8; perlu diperluas untuk `fund_allocation`, `fund_realization`, `fund_return`, `fund_closure`. |
| **`Money` Value Object** | `Domain/Accounting/ValueObjects` | `[OK]` | Presisi desimal `BCMath` skala 2 desimal (`DECIMAL(18,2)`). |
| **`TenantContext` & `BelongsToTenant`** | `Domain/Organization` | `[OK]` | Isolasi multi-tenant aktif pada `Fund` dan `FundAllocation`. |
| **`AuditService`** | `Domain/Audit/Services` | `[OK]` | Pencatatan forensik *append-only* sudah terpasang di `FundService`. |

---

## 4. VERIFIKASI CHART OF ACCOUNTS (COA) & DATABASE POSTGRESQL 16.11 AKTIF

### 4.1 Akun Terkait Dana pada `maarif_keuangan` (Organisasi ID `1` — `LP-MAARIF-CLP`)
| ID | Kode | Nama Akun | Tipe | Saldo Normal | Postable | Aktif | Keterangan Audit |
| :---: | :---: | :--- | :---: | :---: | :---: | :---: | :--- |
| 3 | `1110` | Kas Tunai | `asset` | `debit` | YES | YES | Valid (Kas) |
| 24 | `1111` | Kas di Bank BSI | `asset` | `debit` | YES | YES | Akun tambahan di `maarif_keuangan` |
| 4 | `1120` | Bank BRI Giro 308 | `asset` | `debit` | YES | YES | Valid (Bank) |
| 5 | `1130` | Bank BRI Giro 304 | `asset` | `debit` | YES | YES | Valid (Bank Utama Alokasi) |
| 6 | `1140` | Bank BRI Tabungan 538 | `asset` | `debit` | YES | YES | Valid (Bank) |
| 8 | `1210` | Piutang Madrasah | `asset` | `debit` | YES | YES | **Eksklusif Phase 8 — Dilarang untuk Fund** |
| 10 | `2100` | Alokasi Dana Khusus | `liability` | `credit` | NO | YES | Header Dana Terikat |
| 11 | `2110` | Alokasi Operasional Modul | `liability` | `credit` | YES | YES | **GL Control Fund Modul** |
| 12 | `2120` | Alokasi ASAS | `liability` | `credit` | YES | YES | **GL Control Fund ASAS** |
| 13 | `2200` | Unapplied Cash / Titipan Belum Teridentifikasi | `liability` | `credit` | YES | YES | **Terisolasi Phase 7/8 — Dilarang untuk Fund** |
| 15 | `3100` | Saldo Awal / Ekuitas Pembukuan Awal | `equity` | `credit` | YES | YES | Counterpart Opening Fund Balance |
| 16 | `3200` | Surplus / Defisit Periode Berjalan | `equity` | `credit` | YES | YES | Counterpart Internal Earmark |
| 18 | `4100` | Pendapatan Iuran & Sertifikasi | `revenue` | `credit` | YES | YES | Valid |

### 4.2 Inspeksi Constraint Aktual PostgreSQL 16.11 (`pg_constraint`)
Hasil query langsung pada tabel `funds`, `fund_allocations`, `journal_entry_sources`, `journal_lines`, dan `business_transactions`:

1. **`funds`:**
   - `funds_pkey` (`PRIMARY KEY (id)`)
   - `funds_organization_id_code_unique` (`UNIQUE (organization_id, code)`)
   - `funds_organization_id_foreign` (`ON DELETE CASCADE`)
   - `funds_account_id_foreign` (**`ON DELETE SET NULL`** — *risiko: perlu diubah ke `RESTRICT`*)
2. **`fund_allocations`:**
   - `fund_allocations_pkey` (`PRIMARY KEY (id)`)
   - `fund_allocations_fund_id_foreign` (**`ON DELETE CASCADE`** — *risiko: perlu diubah ke `RESTRICT`*)
   - `fund_allocations_fiscal_period_id_foreign` (`FOREIGN KEY (fiscal_period_id)`)
   - `chk_fund_alloc_amounts_non_neg`: `CHECK (allocated_amount >= 0 AND disbursed_amount >= 0 AND returned_amount >= 0)` — ***CACAT: `committed_amount >= 0` TIDAK TERCAKUP!***
   - `chk_fund_alloc_disbursed_lte_allocated`: `CHECK (disbursed_amount <= allocated_amount)` — ***CACAT: memblokir skenario sah return-then-redisburse & tidak memeriksa `available >= 0` maupun `returned <= disbursed`!***
3. **`journal_entry_sources`:**
   - `chk_je_sources_type`: hanya menerima `'business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application', 'receivable_waiver'`.
4. **Kolom Dimensi `journal_lines` & `business_transactions`:**
   - Keduanya sudah memiliki `fund_id` (`bigint`, nullable).
   - Keduanya **belum memiliki `program_id`** (dicatat pada `TD-F02`).
5. **RBAC Permissions (`permissions` table):**
   - Tersedia: `fund.view`, `fund.allocate`, `fund.realize`, `fund.return`.
   - Role `APPROVER` belum memiliki satu pun `fund.*`; `ACCOUNTING_OPERATOR` belum memiliki `fund.return`; belum ada `fund.manage`, `fund.approve`, `fund.reverse`.

---

## 5. INVENTARIS 10 CELAH ARSITEKTUR & KEAMANAN BASELINE (LIVE FINDINGS)

| ID | Severitas | Lokasi Aktual | Deskripsi Celah Terverifikasi | Target Remediasi |
| :---: | :---: | :--- | :--- | :---: |
| **GAP-01** | **CRITICAL** | `FundController.php` (seluruh method) | **Zero RBAC Enforcement:** Tidak ada cek permission Spatie; `REPORT_VIEWER`/`AUDITOR` bisa membuat, mencairkan, atau menghapus dana. | `P9.1` |
| **GAP-02** | **CRITICAL** | `FundService.php` (`createAllocation`, `disburse`, `returnFunds`) | **Shadow Subledger:** Seluruh mutasi dana tidak memposting jurnal ke `JournalPostingService` sehingga terputus total dari GL `21xx`. | `P9.2`, `P9.4`, `P9.5` |
| **GAP-03** | **CRITICAL** | `AutoPostEligibilityPolicy.php` & `AutoPostExecutionCoordinator.php` & `BusinessTransactionPostingCoordinator.php` | **Automation Desync:** `ALLOCATION_DISBURSEMENT` dapat diposting ke GL (`Dr 2110 / Cr Bank`) tanpa mengecek saldo dana dan tanpa membuat realisasi/ledger subledger. | `P9.4`, `P9.6` |
| **GAP-04** | **CRITICAL** | `FundService.php` (`commit`, `disburse`, `returnFunds`) | **Zero Pessimistic Locking:** Tidak ada `lockForUpdate()`, rentan *race condition* pencairan ganda paralel (`RSK-F02`). | `P9.3`, `P9.4`, `P9.5` |
| **GAP-05** | **CRITICAL** | `FundService.php::returnFunds()` & `pg_constraint` | **Phantom Return Vulnerability:** `returned_amount` tidak dibatasi `<= disbursed_amount` dan tidak terikat ke `fund_realization_id`, memungkinkan penggelembungan `available_amount` tanpa batas. | `P9.5` |
| **GAP-06** | **HIGH** | `2026_08_12_101300` & `2026_09_01_100300` | **Incomplete/Faulty DB Constraints:** `committed_amount >= 0` absen; `disbursed <= allocated` salah memblokir *return-then-redisburse*; `available >= 0` & `returned <= disbursed` absen; FK `fund_id` memakai `ON DELETE CASCADE`. | `P9.1`, `P9.2` |
| **GAP-07** | **HIGH** | `FundService.php` (`commit`, `disburse`, `returnFunds`) | **No Fiscal Period Lock & No Status Check:** Mutasi komitmen/pencairan/pengembalian tidak memanggil `FiscalPeriodService::ensureDateInOpenPeriod(..., lockForUpdate: true)` dan tidak mengecek status `completed`/`cancelled`. | `P9.2`–`P9.5` |
| **GAP-08** | **HIGH** | `FundService.php` (`updateFund`, `deleteFund`) & `MasterDataSeeder.php` | **Master Immutability & Mapping Risk:** `account_id` bisa diubah pasca mutasi; `Fund` bisa dihapus meski beralokasi aktif; `MasterDataSeeder` men-seed 3 Fund dengan `account_id = NULL` yang diam-diam jatuh ke `2110`; belum ada blokir terhadap akun `2200`/`1210`. | `P9.1` |
| **GAP-09** | **HIGH** | `database/migrations/` | **Missing Event-Level Tables & Append-Only Subledger:** Belum ada tabel `fund_commitments`, `fund_realizations`, `fund_returns`, dan `fund_ledger_entries` (*append-only*), sehingga audit historis *as-of date* dan *Maker-Checker* belum mungkin dilakukan. | `P9.2`–`P9.5` |
| **GAP-10** | **HIGH** | `FiscalPeriodService.php::closePeriod()` | **No Fund Subledger-to-GL Close Gate:** Penutupan periode baru memverifikasi Piutang `1210` (`RSK-18`), belum memverifikasi Fund Subledger vs GL `21xx`. | `P9.7` |

---

## 6. FULL REGRESSION TEST BASELINE (PHASE 1 – PHASE 8)

Eksekusi penuh dijalankan terhadap seluruh unit & feature test suite (termasuk 15 suite integrasi & konkurensi PostgreSQL 16.11):

```bash
$ cd backend && php artisan test
```

### Bukti Hasil Eksekusi Aktual (2 Desember 2026):
```json
{"tool":"phpunit","result":"passed","tests":630,"passed":630,"assertions":2588,"duration_ms":349983}
```
- **Total Tests:** **630 tests**
- **Passed:** **630 passed (100%)**
- **Total Assertions:** **2.588 assertions**
- **Failed / Errors / Skipped:** **0 / 0 / 0**
- **Duration:** **349,98 detik (349.983 ms)**

---

## 7. P9.0 EXIT GATE VERDICT

Berdasarkan seluruh bukti verifikasi langsung:
1. Repositori Git sinkron di `main` (`0d867b8`) tanpa perubahan kode aplikasi liar.
2. PostgreSQL 16.11 (`maarif_keuangan` dan `maarif_keuangan_test`) aktif, konsisten (44 migrasi), dan bersih.
3. Seluruh **630/630 tests (2.588 assertions)** Phase 1–8 lulus 100% tanpa regresi.
4. Seluruh **10 celah arsitektural & keamanan baseline (`GAP-01` s.d. `GAP-10`)** telah teridentifikasi secara konkret dan terpetakan ke cetak biru Phase 9.

### **P9.0 EXIT GATE VERDICT: `PASS` (READ-ONLY BASELINE VERIFIED)**
*Catatan Tata Kelola: Implementasi Subfase `P9.1` **belum dimulai** (*Hard Stop*) menunggu pengesahan Project Owner atas Keputusan Terbuka pada `PHASE_9_OPEN_DECISIONS.md`.*
