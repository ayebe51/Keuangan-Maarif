# P15.7-OH — RESTORE DRILL CLEANUP HARDENING REPORT
## PostgreSQL Temporary Database Lifecycle & Regression Stabilization (`OBS-P157-01`)

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Workstream:** `P15.7-OH` (Ops Hygiene — Terpisah dari `P21.4R`)  
**Mode:** Controlled Remediation & Evidence-Based Verification  
**Execution Date:** 29 Desember 2026  
**Related Acceptance:** `P21.4R` (`CONDITIONAL ACCEPTED` → penutupan syarat `OBS-P157-01`)  
**Final Verdict:** **`IMPLEMENTATION VERIFIED`**

---

## A. Executive Summary

Hardening teardown database drill sementara pada **`PostgresRestoreDrillService::dropDrillDatabase()`** telah selesai diimplementasikan dan diverifikasi pada **PostgreSQL 16.11** dengan cakupan perubahan ketat hanya pada **2 file** (`PostgresRestoreDrillService.php` & `P157RestoreDrillTest.php`), **0 perubahan** pada accounting core / `P21.4R` / `OBS-D04-01` / `OBS-P210-01` / migration, **0 akses** ke database produksi `maarif_keuangan`, dan **tanpa menghapus** database orphan existing `maarif_drill_20261229031616_eb405a`.

| Gate Verifikasi | Hasil Aktual | Status |
|---|---|---|
| **Laravel Pint PSR-12** | `{"tool":"pint","result":"passed"}` (2/2 file PHP) | **PASS** |
| **Targeted `P157RestoreDrillTest` (3x Beruntun Live PG 16.11)** | Run 1: `6/6 PASS` (`93` assertions, `12.71s`) · Run 2: `6/6 PASS` (`93` assertions, `15.83s`) · Run 3: `6/6 PASS` (`93` assertions, `12.21s`) | **PASS** |
| **Single Clean Full Backend Regression** | **`873/873 PASS`**, **`7,739 assertions`**, `0 failed`, `0 errors`, `0 skipped`, `9m 11s` (`551,707 ms`), exit code `0` | **PASS** |
| **New Temporary Drill DB Cleanup** | `0` database drill baru tertinggal (hanya orphan lama `maarif_drill_20261229031616_eb405a` yang sengaja dipertahankan sesuai guardrail) | **PASS** |
| **`maarif_keuangan_test` Snapshot Delta** | **EXACT `0` DELTA** (`73` migrations, `15/15` triggers enabled, seluruh tabel identik) | **PASS** |
| **Production DB `maarif_keuangan`** | Tidak diakses sama sekali (`0` koneksi) | **PASS** |

---

## B. Repository Baseline

*Metode: Inspeksi langsung Git CLI sebelum & sesudah pengerjaan.*

- **Branch:** `main`
- **HEAD Commit:** `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (Git history tidak diubah; tidak ada commit/push/reset/stash/clean).
- **Migrations:** `73` (`0` migration baru).
- **Baseline Uncommitted Preserved Intact:** Seluruh perubahan `P21.1`–`P21.4` dan `P21.4R` tetap utuh 100%; `OBS-D04-01` dan `OBS-P210-01` tidak disentuh.
- **PostgreSQL Engine:** `PostgreSQL 16.11, compiled by Visual C++ build 1944, 64-bit`, role aktif `maarif` (`rolsuper = false`).

---

## C. Root Cause Analysis

*Metode: Inspeksi statis `PostgresRestoreDrillService.php`, `DatabaseRestoreDrillCommand.php`, `P157RestoreDrillTest.php`, log kegagalan `backend/storage/logs/jobs*.log`, dan query read-only `pg_stat_activity`.*

1. **Query Terminasi Terlalu Luas (`dropDrillDatabase()` lama):**
   Query lama menjalankan:
   ```sql
   SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '%s' AND pid <> pg_backend_pid();
   ```
   tanpa filter `backend_type = 'client backend'`.
2. **Interaksi dengan PostgreSQL 16.11 `autovacuum worker` & Non-Superuser Role (`maarif`):**
   - Setelah `pg_restore` memuat 86 tabel ke database `maarif_drill_*`, `autovacuum launcher` PostgreSQL sering memicu `autovacuum worker` (yang berjalan sebagai `SUPERUSER`) pada database drill tersebut.
   - Karena role aplikasi `maarif` memiliki `rolsuper = false`, `pg_stat_activity` menampilkan proses internal tersebut dengan `datname = 'maarif_drill_*'` dan `backend_type = NULL`, sehingga query lama ikut memanggil `pg_terminate_backend(pid)` terhadap proses superuser tersebut.
   - PostgreSQL menolak dengan error aktual di `jobs.log`:
     `ERROR: permission denied to terminate process — DETAIL: Only roles with the SUPERUSER attribute may terminate processes of roles with the SUPERUSER attribute.`
   - Kegagalan tersebut langsung memicu `catch (Throwable)` sehingga `DROP DATABASE` tidak dijalankan, `cleaned_up = false`, dan database sementara tertinggal sebagai orphan (`maarif_drill_20261229031616_eb405a`).
3. **Celah Validasi Nama & Teardown Lifecycle:**
   - `assertSafeDrillDatabaseName()` sebelumnya hanya menerapkan deny-list (`maarif_keuangan`, `maarif_keuangan_test`, `postgres`, `template0/1`) tanpa allowlist prefix `maarif_drill_`, sehingga nama database arbitrer seperti `enterprise_db` atau `sim_maarif` tidak ditolak di lapisan validasi nama.
   - Teardown belum memverifikasi `current_database() === 'postgres'`, belum memakai parameter binding PDO, belum memverifikasi jumlah `client backend` = `0` sebelum `DROP DATABASE`, dan belum memiliki retry/backoff terbatas untuk transient `SQLSTATE 55006` (`object_in_use`).

---

## D. Files Changed

Hanya **2 file source/test** diubah (seluruh file lain, termasuk `P21.4R`, tidak disentuh):

| File | Method / Bagian | Alasan Perubahan | Risiko Ditangani | Test Pembuktian | Hasil Aktual |
|---|---|---|---|---|---|
| `backend/app/Domain/Operations/Services/PostgresRestoreDrillService.php` | `assertSafeDrillDatabaseName()`, `clientBackendTerminationQuery()`, `activeClientBackendCountQuery()`, `dropDrillDatabase()`, `terminateClientBackends()`, `openAdminPdoConnection()`, `databaseExists()`, `runRestoreDrill()` | Menutup `OBS-P157-01`: membatasi terminasi hanya ke `backend_type = 'client backend'`, menegakkan allowlist prefix `maarif_drill_`, memakai PDO administratif `postgres` berparameter, memverifikasi `0` active client backends sebelum `DROP`, menambah retry/backoff terbatas untuk `55006`, serta kegagalan eksplisit bila client backend tidak dapat dihentikan. | `permission denied` pada autovacuum worker, penghapusan DB non-drill, unsafe DROP saat client aktif, race `object_in_use`. | `P157RestoreDrillTest` (6 tests, 3x run) + full regression | **PASS** (`6/6` × 3 + `873/873`) |
| `backend/tests/Feature/P157RestoreDrillTest.php` | Menambah 4 test baru (total 6 tests) tanpa melemahkan 2 test eksisting | Membuktikan seluruh skenario A–G: normal cleanup, active client backend termination, background worker safety, cross-database isolation (`maarif_keuangan_test`), missing DB, repeated cleanup, name safety allowlist, dan explicit failure handling. | Regresi teardown dan celah isolasi lintas database. | `php artisan test tests/Feature/P157RestoreDrillTest.php` + full regression | **PASS** (`6/6`, `93 assertions`) |

---

## E. Cleanup Query Before/After

*Metode: Inspeksi statis source code aktual (`PostgresRestoreDrillService.php`).*

**BEFORE (Rentan terhadap autovacuum/background worker & interpolasi string):**
```sql
SELECT pg_terminate_backend(pid)
FROM pg_stat_activity
WHERE datname = '%s'
  AND pid <> pg_backend_pid();
```

**AFTER (Parameterized PDO, `client backend`-only, explicit `terminated` inspection, + pre-DROP verification):**
```sql
-- Step 1: Terminasi HANYA client backend pada database drill terverifikasi
SELECT pid, pg_terminate_backend(pid) AS terminated
FROM pg_stat_activity
WHERE datname = :dbname
  AND pid <> pg_backend_pid()
  AND backend_type = 'client backend'

-- Step 2: Verifikasi eksplisit 0 active client backends SEBELUM DROP DATABASE
SELECT COUNT(*)
FROM pg_stat_activity
WHERE datname = :dbname
  AND pid <> pg_backend_pid()
  AND backend_type = 'client backend'

-- Step 3: Hanya dieksekusi bila Step 2 === 0 (identifier telah divalidasi & quoted aman)
DROP DATABASE IF EXISTS "maarif_drill_<validated>";

-- Step 4: Verifikasi pasca-drop pada katalog pg_database
SELECT COUNT(*) FROM pg_database WHERE datname = :dbname
```

---

## F. Database Name Safety (`P15.7-OH-2`)

*Metode: Inspeksi statis `assertSafeDrillDatabaseName()` + pengujian unit/feature `test_p157_oh_database_name_safety_and_explicit_failure_handling_preserve_db_when_unsafe_to_drop`.*

1. **Identifier Validation:** Regex ketat `^[a-z][a-z0-9_]{2,62}$` + safe quoting `quoteIdentifier()`.
2. **Protected Database Deny-List:** Menolak eksplisit `maarif_keuangan`, `maarif_keuangan_test`, `postgres`, `template0`, `template1`, serta DB konfigurasi aktif (`dilindungi`).
3. **Strict Temporary Namespace Allowlist:** Wajib berawalan `maarif_drill_` dan cocok dengan `^maarif_drill_[a-z0-9_]{3,49}$`.
4. **Administrative Connection Guard:** `openAdminPdoConnection()` memverifikasi `SELECT current_database() === 'postgres'` sebelum mengeksekusi query cleanup.
5. **Terbukti Ditolak (`RuntimeException`):** `maarif_keuangan`, `maarif_keuangan_test`, `postgres`, `template0`, `template1`, `enterprise_db`, `sim_maarif`, `koperasi_db`, `maarif_drill_`, `MAARIF_DRILL_UPPER`, dan payload injeksi `maarif_drill_a"; DROP DATABASE maarif_keuangan;--`.

---

## G. Test Coverage (`P15.7-OH-3`)

| Kategori Wajib | Test Method di `P157RestoreDrillTest.php` | Status |
|---|---|---|
| **A. Normal Cleanup** | `test_ph_p15_13_isolated_restore_drill_restores_verifies_integrity_and_cleans_up_temp_db` | **PASS** |
| **Pre-Restore Tamper & Protected DB Guard** | `test_ph_p15_14_corrupted_dump_and_protected_target_databases_are_rejected_before_restore` | **PASS** |
| **B. Active Client Backend** | `test_p157_oh_active_client_backend_terminated_while_cross_database_control_connection_stays_alive` | **PASS** |
| **C. Background Worker Safety** | `test_p157_oh_cleanup_query_targets_only_client_backends_and_never_background_workers` | **PASS** |
| **D. Cross-Database Isolation** | `test_p157_oh_active_client_backend_terminated_while_cross_database_control_connection_stays_alive` | **PASS** |
| **E. Missing Database** | `test_p157_oh_missing_database_and_repeated_cleanup_are_safe_and_idempotent` | **PASS** |
| **F. Repeated Cleanup** | `test_p157_oh_missing_database_and_repeated_cleanup_are_safe_and_idempotent` | **PASS** |
| **G. Failure Handling & Name Safety** | `test_p157_oh_database_name_safety_and_explicit_failure_handling_preserve_db_when_unsafe_to_drop` | **PASS** |

---

## H. Active Client Backend Test

*Metode: **Live PostgreSQL 16.11 execution** (`test_p157_oh_active_client_backend_terminated_while_cross_database_control_connection_stays_alive`).*

- Membuat database sementara `maarif_drill_oh_client_<hex>`, membuka koneksi PDO client aktif ke dalamnya, dan memverifikasi di `pg_stat_activity` bahwa koneksi tersebut berstatus `backend_type = 'client backend'`.
- Membuka koneksi kontrol aktif secara simultan ke `maarif_keuangan_test` (`SELECT current_database() === 'maarif_keuangan_test'`) dan mencatat `pg_backend_pid()`-nya.
- Menjalankan `$drillService->dropDrillDatabase($tempDrillDb)`:
  - `cleaned_up === true`, `existed === true`, `remaining_client_backends === 0`.
  - PID koneksi client drill tercatat di `terminated_pids`.
  - `databaseExists($tempDrillDb) === false`.
  - Koneksi kontrol di `maarif_keuangan_test` tetap hidup dengan `pg_backend_pid()` yang **persis sama** sebelum & sesudah cleanup.

---

## I. Background Worker Safety

*Metode: **Static inspection** + **Live PostgreSQL 16.11 catalog query** (`test_p157_oh_cleanup_query_targets_only_client_backends_and_never_background_workers`).*

- `pg_stat_activity` pada server lokal PostgreSQL 16.11 (dilihat oleh role non-superuser `maarif`) menampilkan `5` proses background/internal (`backend_type IS NULL`, terekam sebagai non-`client backend`) dan `1` `client backend`.
- Query `PostgresRestoreDrillService::clientBackendTerminationQuery()` secara eksplisit mensyaratkan `backend_type = 'client backend'`, sehingga irisan antara target terminasi dengan proses background/autovacuum worker terbukti **`0`** (baik secara SQL statis maupun terhadap katalog PostgreSQL live).

---

## J. PostgreSQL 16.11 Evidence (`P15.7-OH-4`)

*Metode: **Live PostgreSQL 16.11** (via `scratch/p157_oh_inspect.php` BEFORE/AFTER + 3x eksekusi beruntun `P157RestoreDrillTest`).*

- **Server:** `PostgreSQL 16.11, compiled by Visual C++ build 1944, 64-bit`.
- **Active Role:** `maarif` (`rolsuper = false`).
- **Control DB:** `maarif_keuangan_test` (`SELECT current_database() === 'maarif_keuangan_test'`).
- **Background/Worker Backends Terdeteksi:** `5` (non-client backend); `client backend`: `1`.
- **Hasil 3x Eksekusi Beruntun:** Seluruh 3 restore drill penuh membuat `maarif_drill_*` unik, lulus 8/8 integrity checks (`migrations_count=73`, `enabled_triggers_count=15`, `disabled_triggers_count=0`, `check_constraints_count=201`, `trial_balance_variance=0.00`, `r14_l3_matches=0`), menyelesaikan cleanup (`cleaned_up=true`), dan meninggalkan **`0` database drill baru**.

---

## K. P157 Targeted Test Results

- **Pint PSR-12:** `php vendor\bin\pint --test app/Domain/Operations/Services/PostgresRestoreDrillService.php tests/Feature/P157RestoreDrillTest.php` → `{"tool":"pint","result":"passed"}`.
- **3x Consecutive Live PG 16.11 Targeted Runs (`php artisan test tests/Feature/P157RestoreDrillTest.php`):**
  - Run 1: `{"tool":"phpunit","result":"passed","tests":6,"passed":6,"assertions":93,"duration_ms":12707}`
  - Run 2: `{"tool":"phpunit","result":"passed","tests":6,"passed":6,"assertions":93,"duration_ms":15826}`
  - Run 3: `{"tool":"phpunit","result":"passed","tests":6,"passed":6,"assertions":93,"duration_ms":12214}`

---

## L. Full Regression Results (`P15.7-OH-5`)

Satu eksekusi penuh tunggal dijalankan setelah seluruh perubahan selesai:

- **Command:**
  ```powershell
  php vendor\phpunit\phpunit\phpunit --configuration phpunit.xml --filter "^((?!PostgreSql).)*$"
  ```
- **Output Aktual:**
  ```json
  {"tool":"phpunit","result":"passed","tests":873,"passed":873,"assertions":7739,"duration_ms":551707}
  ```
- **Ringkasan Numerik:**
  - **Total Tests:** `873` (`869` baseline + `4` test baru `P157RestoreDrillTest`)
  - **Passed:** **`873`**
  - **Failed:** **`0`**
  - **Errors:** **`0`**
  - **Skipped:** **`0`**
  - **Assertions:** **`7,739`**
  - **Duration:** **`551,707 ms` (`9m 11s`)**
  - **Exit Code:** **`0`**

---

## M. Database Snapshot Before/After

*Metode: Live PostgreSQL 16.11 read-only snapshot (`scratch/p157_oh_inspect.php`) sebelum implementasi (`03:26:15 UTC`) dan sesudah full regression (`03:39:48 UTC`).*

| Object / Metrik | BEFORE (`03:26:15 UTC`) | AFTER (`03:39:48 UTC`) | Delta |
|---|---:|---:|---:|
| **`maarif_keuangan` (Production)** | Tidak diakses | Tidak diakses | **`0` akses** |
| **`maarif_keuangan_test` — `migrations`** | `73` | `73` | **`0`** |
| **`maarif_keuangan_test` — `organizations`** | `1` (`LP-MAARIF-CLP`) | `1` (`LP-MAARIF-CLP`) | **`0`** |
| **`maarif_keuangan_test` — `immutability_triggers_enabled`** | `15` | `15` | **`0`** |
| **`maarif_keuangan_test` — `immutability_triggers_disabled`** | `0` | `0` | **`0`** |
| **`maarif_keuangan_test` — `users`** | `25` | `25` | **`0`** |
| **`maarif_keuangan_test` — `journal_entries`** | `1611` | `1611` | **`0`** |
| **`maarif_keuangan_test` — `funds`** | `14` | `14` | **`0`** |
| **`maarif_keuangan_test` — `receivables`** | `97` | `97` | **`0`** |
| **`maarif_keuangan_test` — `bank_transactions`** | `1361` | `1361` | **`0`** |
| **`maarif_keuangan_test` — `payment_receipts`** | `97` | `97` | **`0`** |
| **`maarif_keuangan_test` — `receivable_allocations`** | `0` | `0` | **`0`** |
| **`maarif_keuangan_test` — `audit_logs`** | `3719` | `3719` | **`0`** |
| **Temporary Drill DB Baru Tertinggal** | `0` | `0` | **`0`** |
| **Orphan Lama `maarif_drill_20261229031616_eb405a`** | Ada (`25,039,331 bytes`, `0` koneksi) | Ada (`25,039,331 bytes`, `0` koneksi — sengaja tidak disentuh) | **`0`** |

---

## N. Existing Orphan Database Status & Cleanup Proposal (`P15.7-OH-6`)

*Status Aktual (Read-Only Inspection `03:39:48 UTC` — TIDAK DIHAPUS):*

- **Database Name:** `maarif_drill_20261229031616_eb405a`
- **Exists:** **Ya** (masih ada di server PostgreSQL lokal; sengaja tidak dihapus sesuai guardrail Section 3.3).
- **Owner:** `maarif`
- **Encoding:** `UTF8`
- **Disk Size:** `25,039,331 bytes` (~23.9 MB)
- **Active Connections (`pg_stat_activity`):** **`0`** (`[]`)
- **Identifikasi:** Terkonfirmasi 100% merupakan database drill sementara hasil kegagalan cleanup `P157RestoreDrillTest` sebelum hardening pada `2026-12-29 03:16:16 UTC` (bukan database produksi `maarif_keuangan` maupun database test utama `maarif_keuangan_test`).

### Prosedur Cleanup Terarah (MENUNGGU OTORISASI EKSPLISIT PRODUCT OWNER)

Setelah Product Owner memberikan izin eksplisit, cleanup dapat dieksekusi hanya terhadap `maarif_drill_20261229031616_eb405a` melalui method yang sudah di-harden (terhubung ke `postgres`, memverifikasi prefix `maarif_drill_`, `0` active client backends, lalu `DROP DATABASE IF EXISTS`):

```powershell
# Opsi 1 (Direkomendasikan — menggunakan hardened service dengan guard prefix & verifikasi):
Set-Location backend
php -r "require 'vendor/autoload.php'; \$app = require 'bootstrap/app.php'; \$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); var_export(app(App\Domain\Operations\Services\PostgresRestoreDrillService::class)->dropDrillDatabase('maarif_drill_20261229031616_eb405a'));"

# Opsi 2 (Langsung via psql pada maintenance DB 'postgres'):
psql --host=127.0.0.1 --port=5432 --username=maarif --dbname=postgres --set=ON_ERROR_STOP=1 --command="DROP DATABASE IF EXISTS \"maarif_drill_20261229031616_eb405a\";"
```

- **Dampak Operasi:** Membebaskan ~23.9 MB ruang disk lokal dari database sementara non-aktif. **Nol dampak** terhadap `maarif_keuangan`, `maarif_keuangan_test`, atau database lain mana pun.

---

## O. Remaining Risks (Backlog Terpisah — Tidak Disentuh)

1. **`maarif_drill_20261229031616_eb405a`:** Masih ada sampai Product Owner mengotorisasi cleanup terarah di Bagian N.
2. **`OBS-D04-01`:** `PaymentReceiptService::registerFromBankTransaction()` masih memakai `firstOrFail()` (tetap di backlog terpisah sesuai Section 12).
3. **`OBS-P210-01`:** Residual test data lama pada 5 suite legacy `P21.0` di `maarif_keuangan_test` tetap tidak disentuh.

---

## P. Final Verdict

Seluruh **10/10 Acceptance Criteria `P15.7-OH`** terpenuhi dengan bukti pengujian nyata (`6/6` × 3 live PG 16.11, `873/873 PASS` single clean full regression, `0` new drill DBs, `0` delta pada `maarif_keuangan_test`, `0` akses `maarif_keuangan`, `0` perubahan di luar scope).

**Verdict:** **`IMPLEMENTATION VERIFIED`**

**HARD STOP:** Tidak menghapus `maarif_drill_20261229031616_eb405a`, tidak mengubah `OBS-D04-01`/`OBS-P210-01`, tidak memulai `P21.5`, dan tidak melakukan `git commit`/`push`/`cleanup`. Menunggu keputusan eksplisit Product Owner untuk otorisasi penghapusan `maarif_drill_20261229031616_eb405a` dan penutupan final `P21.4R`.
