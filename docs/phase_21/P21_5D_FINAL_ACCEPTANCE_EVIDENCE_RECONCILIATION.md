# P21.5D-CL — FINAL ACCEPTANCE EVIDENCE RECONCILIATION
## SQLite Exit-Code Investigation | PostgreSQL P151 Query Planner Verification | Final Product Owner Decision Packet

- **Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap
- **Repository:** `ayebe51/Keuangan-Maarif`
- **Phase:** `P21.5D-CL — Final Acceptance Evidence Reconciliation`
- **Mode:** `STRICT SOURCE READ-ONLY — CONTROLLED SCRATCH DATABASE VERIFICATION` (`0` edits to source, tests, fixtures, migrations, configs, or prior phase docs)
- **Auditor Role:** Independent Final Acceptance Evidence Auditor
- **Verification Date:** 30 Desember 2026
- **Baseline HEAD:** `main @ cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (`73` migrations; `84` tracked modified files from uncommitted `P21.1`–`P21.5C-R` & `P15.7-OH`)
- **Runtime Versions Verified:** `PHP 8.3.29 (cli)`, `Laravel Framework 13.25.0`, `PHPUnit 12.5.33`, `PostgreSQL 16.11 (Visual C++ build 1944, 64-bit)`
- **Audit Status / Recommendation:** **`CONDITIONAL ACCEPTED` → `FINAL ACCEPTED RECOMMENDATION` (bergantung keputusan eksplisit Product Owner atas `F-P215D-CL-01` & `F-P215D-CL-02`)**

---

## 1. Executive Summary

Rekonsiliasi bukti penerimaan akhir (**P21.5D-CL**) telah diselesaikan dalam mode **STRICT SOURCE READ-ONLY** tanpa mengubah satu baris pun source code, test, fixture, migration, konfigurasi PHPUnit/PostgreSQL, maupun dokumen fase sebelumnya, dan tanpa menyentuh database produksi (`maarif_keuangan`), database test terlindungi (`maarif_keuangan_test` port `5432`), maupun seluruh database scratch fase sebelumnya (port `15432`, `p215d_final_sqlite_regression.sqlite`, `p215cr_live_e2e_20261230.sqlite`).

Keempat workstream rekonsiliasi menghasilkan **pembuktian teknis 100% konklusif dan dapat direproduksi**:

1. **Workstream A — `F-P215D-CL-02` (SQLite Exit Code `1`) → Terklasifikasi Pasti: `RUNNER EXIT ANOMALY` (Bukan Test/Product Failure & Bukan Deprecation Aplikasi):**
   - **Akar Masalah Terbukti:** `NunoMaduro\Collision\Adapters\Laravel\Commands\TestCommand::phpunitArguments()` (`vendor/nunomaduro/collision/src/Adapters/Laravel/Commands/TestCommand.php:213`) secara otomatis menyisipkan `--configuration=backend/phpunit.xml` sebelum meneruskan argumen caller. Saat `php artisan test --configuration="<scratch>.xml"` dijalankan, PHPUnit 12.5.33 menerima opsi `--configuration` **dua kali**, sehingga `PHPUnit\TextUI\Configuration\Cli\Builder::markProcessed()` (`Cli/Builder.php:1409`) memancarkan runner warning **`WARN  Option --configuration cannot be used more than once`**. Karena default XML PHPUnit 12.5.33 menetapkan `failOnPhpunitWarning = true` (`Xml/Loader.php:957`), `ShellExitCodeCalculator::calculate()` (`ShellExitCodeCalculator.php:154-156`) mengembalikan exit code `1` meskipun `$result->wasSuccessful() === true` (`875/875` PASS). Paket `laravel/pao` (`^1.0.6`) yang aktif otomatis pada lingkungan agent menyembunyikan baris `WARN` tersebut dari output JSON.
   - **Bukti Reproduksi Penuh pada Scratch SQLite Baru (`p215d_cl_sqlite_exit_repro.sqlite` + PG `15433`):**
     - **Direct PHPUnit (`PAO_DISABLE=1`, `--display-all-issues`, single `--configuration`):** **`OK (875 tests, 7779 assertions)`**, **`exit = 0`**, **`0` bytes stderr**, **`0` warning, `0` deprecation, `0` notice, `0` risky, `0` skipped, `0` failed, `0` errors** (`13:45.351`, `164.00 MB`).
     - **Artisan (`php artisan test --configuration=...`, duplicate `--configuration`):** **`875/875` passed (`7.779` assertions)**, **`exit = 1`** (terbukti juga pada isolasi `P157RestoreDrillTest`: Artisan + `--configuration` dengan `PAO_DISABLE=1` mencetak `WARN Option --configuration cannot be used more than once` dan `exit = 1`, sedangkan Direct PHPUnit dengan `--configuration` tunggal menghasilkan `exit = 0`).

2. **Workstream B — `F-P215D-CL-01` (`PostgreSqlP151IndexVerificationTest`) → Terklasifikasi Pasti: `TEST ASSERTION BRITTLENESS` (faktor pendukung `ENVIRONMENT / TEST INFRASTRUCTURE` tabel 0 baris; `0` Index/Query/Product Defect):**
   - **Catalog Audit (`pg_index`, `pg_class`, `pg_get_indexdef`):** Seluruh **8/8 index P15.1** terbukti eksis, `indisvalid = t`, `indisready = t`, dan memiliki definisi kolom komposit yang tepat guna.
   - **Representative Data `EXPLAIN (ANALYZE, BUFFERS, VERBOSE)` pada PostgreSQL 16.11 Scratch Baru (`p215d_p151_planner_check`, port `15433`, DEFAULT PLANNER `enable_seqscan = on`, TANPA planner forcing/hint):**
     - `0` baris: planner melakukan zero-row tie-break ke `idx_biz_tx_org_date_id` (`cost=0.14..8.16`, `0.030 ms`).
     - `90` baris (`30`/tenant, 3 halaman heap): planner memilih `Seq Scan` (`cost=0.00..4.35`, `3` buffer hits, `0.033–0.070 ms`).
     - **`1.500` baris (`500`/tenant × 3 tenant × 6 status × 12 bulan)** dan **`6.000` baris (`2.000`/tenant × 3 tenant × 6 status × 12 bulan):** planner secara **otomatis dan konsisten memilih `Index Only Scan Backward using idx_biz_tx_org_status_date_id`** pada seluruh variasi status (`posted`, `rejected`, `pending_approval`) dan tenant (`org=1`, `org=2`) dengan **0 sort**, **`3` shared buffer hits**, **`0` heap fetches** (pada `6.000` baris), dan **`0.038–0.245 ms`** execution time — serta **`Index Only Scan Backward using idx_biz_tx_org_date_id`** (`0.034–0.052 ms`) untuk query tanggal.

3. **Workstream C — Concurrency Suite Count Reconciliation (`CLOSED`):**
   - Inkonsistensi penulisan pada laporan P21.5D sebelumnya (`"15 suite"` vs daftar 18 nama vs `66/66` tests / `548` assertions) telah direkonsiliasi secara programatik terhadap seluruh 48 file `PostgreSql*.php` dan JSON eksekusi aktual (`p215d_closure_pg48_results.json`):
     - **Angka Aktual Terverifikasi (0 duplikasi):** **`18/18` concurrency/race/locking suites = `69/69` tests PASSED (`591` assertions)** + **`30` suite integrasi PostgreSQL lainnya = `68` tests (`67` passed, `1` failed `P151`, `482` assertions)** = **`48` suites, `137` tests (`136` passed, `1` failed), `1.073` assertions**.

4. **Workstream D — Protected Evidence & Repository Integrity (`100% UTUH`):**
   - Seluruh bukti `P21.5A` (`4` laporan utama), `P21.5B` (`9` laporan operasional + forensic drawer bebas raw JSON), `P21.5C-R` (`16/16` live UI actions, `87/87` Vitest), `P198` (`1/1`), `P157` (`6/6`), `20/20` legacy suites (`33/33`), dan `15/15` immutability triggers (`0` disabled) tetap 100% utuh dengan SHA-256 hash identik dan **`0` perubahan source/test/config/migration**.

---

## 2. Repository Integrity

### 2.1 Baseline Sebelum & Sesudah Audit P21.5D-CL

| Parameter | Pre-Audit P21.5D-CL | Post-Audit P21.5D-CL | Delta |
|---|---:|---:|---:|
| Active Branch | `main` | `main` | `0` |
| `HEAD` Commit | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | `0` |
| Migration Count (`backend/database/migrations/*.php`) | `73` | `73` | `0` |
| Tracked Modified Files (`git diff --name-only`) | `84` | `84` | **`0`** |
| Staged Files (`git diff --cached --name-only`) | `0` | `0` | **`0`** |
| `git status --short` entries (sebelum pembuatan dokumen ini) | `112` | `112` | **`0`** |
| Untracked files (sebelum pembuatan dokumen ini) | `138` | `138` | **`0`** |
| Source / Test / Config / Migration / Prior Docs Modified | — | **`0` file** | Strict Read-Only |
| Satu-satunya file baru di repository | — | `docs/phase_21/P21_5D_FINAL_ACCEPTANCE_EVIDENCE_RECONCILIATION.md` | Sesuai Section 2.5 |

### 2.2 Scratch Databases Baru & Retention Status (Tidak Ada Cleanup Otomatis)

Seluruh database scratch baru dibuat **di luar repository** pada direktori scratch terisolasi dan dipertahankan seluruhnya sebagai bukti audit:

| Scratch Artifact | Path / Endpoint | Server Identity / Engine | Size / Fixture Count | Retention Status |
|---|---|---|---|---|
| **Scratch PG 16.11 Cluster Baru (P21.5D-CL)** | `C:\Users\user\.gemini\antigravity\brain\d385a1b2-6aaf-4c41-b582-1e9a4e588924\scratch\pg16_p215d_cl_planner_cluster` (`127.0.0.1:15433`, user `maarif`, pw terisolasi `p215d_cl_planner_pw_2026`) | PostgreSQL 16.11 (`inet_server_port = 15433`, `rolsuper = f`, `rolcreatedb = t`) | `p215d_p151_planner_check`: `19.345.891` bytes (`18 MB`, `6.000` rows `business_transactions` across 3 orgs, 12 months, 6 statuses); `maarif_keuangan_test`: `16.167.395` bytes (`15 MB`, `0` orphan DB); `postgres`: `8.040.931` bytes (`7.852 kB`) | **RETAINED** |
| **Scratch SQLite Baru (P21.5D-CL)** | `C:\Users\user\.gemini\antigravity\brain\d385a1b2-6aaf-4c41-b582-1e9a4e588924\scratch\p215d_cl_sqlite_exit_repro.sqlite` | SQLite (via `scratch\phpunit_p215d_cl_sqlite_repro.xml`) | `1.671.168` bytes | **RETAINED** |
| **Scratch Lama (TIDAK DISENTUH)** | `pg16_p215d_closure_cluster` (port `15432`), `p215d_final_sqlite_regression.sqlite` (`1.671.168` bytes), `p215cr_live_e2e_20261230.sqlite` (`1.900.544` bytes), `maarif_p215d_20261229` (port `5432`) | — | Tidak ada koneksi maupun mutasi | **UNTOUCHED & RETAINED** |
| **Protected DBs (TIDAK DISENTUH)** | `maarif_keuangan` (port `5432`), `maarif_keuangan_test` (port `5432`) | — | **`0` koneksi, `0` mutasi** | **PROTECTED & UNTOUCHED** |

---

## 3. SQLite Test Results

Hasil eksekusi penuh seluruh `150` suite non-`PostgreSql*` (`24` Unit + `126` Feature non-PostgreSQL = **`875` tests**, **`7.779` assertions**) tercatat terpisah secara jujur antara bukti awal P21.5D (`task-2507.log`) dan bukti reproduksi terkontrol P21.5D-CL (`task-2616.log`):

| Eksekusi | Database Scratch Target | Runner / Mode | Tests Passed | Assertions | Failed / Errors / Skipped | Stderr | Durasi | Exit Code | Log Path |
|---|---|---|---:|---:|---:|---:|---:|---:|---|
| P21.5D Closure (Baseline Referensi) | `p215d_final_sqlite_regression.sqlite` + PG `15432` | `php artisan test --configuration=...` (PAO aktif) | **`875/875`** | **`7.779`** | `0 / 0 / 0` | — | `664,77s` | **`1`** | `tasks/task-2507.log` |
| **P21.5D-CL Repro #1 (Direct PHPUnit)** | `p215d_cl_sqlite_exit_repro.sqlite` + PG `15433` | `PAO_DISABLE=1 php vendor/phpunit/phpunit/phpunit --configuration=... --display-all-issues` | **`875/875`** | **`7.779`** | `0 / 0 / 0` | **`0` bytes** | `825,35s` (`13:45.351`, `164 MB`) | **`0`** | `tasks/task-2616.log`, `scratch/p215d_cl_direct_phpunit_stdout.log` |
| **P21.5D-CL Repro #2 (Laravel Artisan)** | `p215d_cl_sqlite_exit_repro.sqlite` + PG `15433` | `php artisan test --configuration=...` (PAO aktif) | **`875/875`** | **`7.779`** | `0 / 0 / 0` | **`0` bytes** | `851,77s` | **`1`** | `tasks/task-2616.log`, `scratch/p215d_cl_artisan_stdout.log` |

**Verifikasi Penuh Output Direct PHPUnit (`--display-all-issues`):**
```text
PHPUnit 12.5.33 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.3.29
Configuration: C:\Users\user\.gemini\antigravity\brain\d385a1b2-6aaf-4c41-b582-1e9a4e588924\scratch\phpunit_p215d_cl_sqlite_repro.xml

...............................................................  63 / 875 (  7%)
...
........................................................        875 / 875 (100%)

Time: 13:45.351, Memory: 164.00 MB

OK (875 tests, 7779 assertions)
```
Tidak terdapat **satu pun** test failure, error, skipped test, incomplete test, risky test, PHP warning, PHP notice, PHP deprecation, maupun PHPUnit deprecation di seluruh `875` tests (`7.779` assertions).

---

## 4. Exact SQLite Exit Code Investigation (`F-P215D-CL-02`)

### 4.1 Pemeriksaan Log, Versi Runtime, dan Konfigurasi PHPUnit

- **Versi Aktual:** `PHP 8.3.29 (cli)`, `Laravel 13.25.0`, `PHPUnit 12.5.33`, `nunomaduro/collision ^8.6`, `laravel/pao ^1.0.6`.
- **Inspeksi `backend/phpunit.xml` & `scratch/phpunit_p215d_cl_sqlite_repro.xml`:** Tidak ada satupun atribut `failOn*` yang diaktifkan secara eksplisit.
- **Inspeksi Default PHPUnit 12.5.33 (`backend/vendor/phpunit/phpunit/src/TextUI/Configuration/Xml/Loader.php:956-960`):**
  - `failOnDeprecation`: `false`
  - `failOnPhpunitDeprecation`: `false`
  - `failOnPhpunitNotice`: `false`
  - **`failOnPhpunitWarning`: `true`** *(line 957: `$this->parseBooleanAttribute($document->documentElement, 'failOnPhpunitWarning', true)`)*
  - `failOnWarning` / `failOnNotice` / `failOnRisky` / `failOnSkipped` / `failOnIncomplete`: `false`

### 4.2 Rantai Kausalitas Exact Penyebab Exit Code `1`

1. **Duplicate `--configuration` oleh Wrapper Artisan/Collision:**
   Pada `backend/vendor/nunomaduro/collision/src/Adapters/Laravel/Commands/TestCommand.php:213`:
   ```php
   return array_merge($this->commonArguments(), ['--configuration='.$this->getConfigurationFile()], $options);
   ```
   Ketika pemanggil menjalankan `php artisan test --configuration="<scratch>\phpunit_p215d_closure_sqlite.xml"`, `TestCommand::phpunitArguments()` **selalu** menyisipkan `--configuration=D:\apss-source\Keuangan maarif\backend\phpunit.xml` terlebih dahulu lalu menggabungkan `$options` yang juga berisi `--configuration="<scratch>\..."`. Akibatnya, proses anak `vendor/phpunit/phpunit/phpunit` menerima flag `--configuration` **sebanyak 2 kali**.
2. **PHPUnit 12.5.33 Memancarkan `testRunnerTriggeredPhpunitWarning`:**
   Pada `backend/vendor/phpunit/phpunit/src/TextUI/Configuration/Cli/Builder.php:1405-1413`:
   ```php
   if ($this->processed[$option] === 2) {
       EventFacade::emitter()->testRunnerTriggeredPhpunitWarning(
           sprintf('Option %s cannot be used more than once', $option),
       );
   }
   ```
   PHPUnit tetap menjalankan seluruh `875` test (dengan hasil `$result->wasSuccessful() === true` pada `Runner/TestResult/TestResult.php:450-455`), namun mencatat `hasPhpunitWarnings() === true`.
3. **Exit Code `1` oleh `ShellExitCodeCalculator`:**
   Pada `backend/vendor/phpunit/phpunit/src/TextUI/ShellExitCodeCalculator.php:154-156`:
   ```php
   if ($failOnPhpunitWarning && $result->hasPhpunitWarnings()) {
       $returnCode = self::FAILURE_EXIT; // 1
   }
   ```
   `TestCommand::handle()` (`TestCommand.php:108-112`) menangkap `$exitCode = 1` dari child process Symfony `Process` dan mengembalikannya ke PowerShell (`$LASTEXITCODE = 1`).
4. **Mengapa Warning Tersebut Tidak Terlihat di `task-2507.log`:**
   Paket `laravel/pao` (`backend/vendor/laravel/pao/src/Autoload.php` & `Drivers/Phpunit/Starter.php`) mendeteksi agent secara otomatis (`AgentDetector::detect()->isAgent === true`), menambahkan `--no-output`, dan memformat output menjadi satu baris JSON melalui `TestResultParsable::parseTestResult()` (`Drivers/Concerns/TestResultParsable.php:158-275`). Method tersebut melaporkan `result: 'passed'` (dari `$testResult->wasSuccessful()`) serta hanya memeriksa `numberOfWarnings()` (test warnings), **tidak** mencetak `testRunnerTriggeredPhpunitWarning`, sehingga pesan `WARN Option --configuration cannot be used more than once` tersembunyi sementara exit code `1` tetap diteruskan.

### 4.3 Klasifikasi Final Workstream A (Section 4.5)

- **Klasifikasi:** **`RUNNER EXIT ANOMALY`** *(interaksi wrapper `php artisan test` yang menggandakan flag `--configuration` dengan default PHPUnit 12 `failOnPhpunitWarning = true`, disembunyikan secara visual oleh `laravel/pao`)*.
- **Status Validitas Pengujian:** **875/875 test benar-benar selesai dan LULUS 100% (`0` failed, `0` errors, `0` skipped, `0` warnings, `0` deprecations, `0` notices, `0` risky)**. Tidak ada product defect maupun test failure.

---

## 5. PHPUnit and Artisan Exit Comparison

### 5.1 Tabel Perbandingan Empiris Terpisah (Assertion vs PHPUnit vs Artisan vs PowerShell)

| Skenario Uji | Command | Assertion Result | PHPUnit Process Exit | Artisan Process Exit | PowerShell `$LASTEXITCODE` | Output Warning Terlihat | Log Referensi |
|---|---|---|---:|---:|---:|---|---|
| **Full Suite (`875` tests) — Direct PHPUnit (`PAO_DISABLE=1`)** | `php vendor/phpunit/phpunit/phpunit --configuration="<cfg>" --display-all-issues` | **`875/875` PASS (`7.779` assert)** | **`0`** | N/A | **`0`** | Tidak ada (`0` issue) | `task-2616.log` |
| **Full Suite (`875` tests) — Artisan (PAO aktif)** | `php artisan test --configuration="<cfg>"` | **`875/875` PASS (`7.779` assert)** | **`1`** *(child)* | **`1`** | **`1`** | Disembunyikan oleh `laravel/pao` | `task-2616.log`, `task-2507.log` |
| **All Unit (`235` tests) — Artisan tanpa `--configuration` ganda** | `php artisan test --testsuite=Unit` | **`235/235` PASS (`993` assert)** | **`0`** *(child)* | **`0`** | **`0`** | Tidak ada | `task-2561.log` |
| **All Unit (`235` tests) — Direct PHPUnit** | `php vendor/phpunit/phpunit/phpunit --testsuite=Unit` | **`235/235` PASS (`993` assert)** | **`0`** | N/A | **`0`** | Tidak ada | `task-2561.log` |
| **`P157RestoreDrillTest` (`6` tests) — Artisan + `--configuration` (`PAO_DISABLE=1`)** | `php artisan test --configuration="<cfg>" tests/Feature/P157RestoreDrillTest.php` | **`6/6` PASS (`93` assert)** | **`1`** *(child)* | **`1`** | **`1`** | **`WARN  Option --configuration cannot be used more than once`** | `task-2635.log` |
| **`P157RestoreDrillTest` (`6` tests) — Artisan + `--configuration` (PAO aktif)** | `php artisan test --configuration="<cfg>" tests/Feature/P157RestoreDrillTest.php` | **`6/6` PASS (`93` assert)** | **`1`** *(child)* | **`1`** | **`1`** | Disembunyikan oleh `laravel/pao` | `task-2635.log` |
| **`P157RestoreDrillTest` (`6` tests) — Direct PHPUnit + `--configuration` (PAO aktif)** | `php vendor/phpunit/phpunit/phpunit --configuration="<cfg>" tests/Feature/P157RestoreDrillTest.php` | **`6/6` PASS (`93` assert)** | **`0`** | N/A | **`0`** | Tidak ada | `task-2635.log` |

Bukti 7-baris di atas menutup keraguan secara absolut: **hipotesis awal pada laporan P21.5D bahwa exit code `1` berasal dari deprecation/notice PHPUnit 12 pada test legacy adalah SALAH** — penyebab sebenarnya adalah **duplikasi flag `--configuration` oleh `TestCommand::phpunitArguments()`** saat menjalankan scratch XML via `php artisan test`.

---

## 6. P151 Index Definition Audit (`F-P215D-CL-01`)

### 6.1 Verifikasi Catalog PostgreSQL 16.11 (`pg_index`, `pg_class`, `pg_get_indexdef`)

Diverifikasi langsung pada database scratch baru `p215d_p151_planner_check` (port `15433`, `task-2567.log`, setelah 73 migrations + baseline seeders):

| # | Table | Index Name | `indisvalid` | `indisready` | Exact DDL (`pg_get_indexdef`) | INCLUDE / Partial |
|---:|---|---|:---:|:---:|---|---|
| 1 | `audit_logs` | `idx_audit_logs_org_occurred_id` | `t` | `t` | `CREATE INDEX idx_audit_logs_org_occurred_id ON public.audit_logs USING btree (organization_id, occurred_at, id)` | None / Full |
| 2 | `business_transactions` | **`idx_biz_tx_org_status_date_id`** | `t` | `t` | `CREATE INDEX idx_biz_tx_org_status_date_id ON public.business_transactions USING btree (organization_id, status, transaction_date, id)` | None / Full |
| 3 | `business_transactions` | **`idx_biz_tx_org_date_id`** | `t` | `t` | `CREATE INDEX idx_biz_tx_org_date_id ON public.business_transactions USING btree (organization_id, transaction_date, id)` | None / Full |
| 4 | `bank_transactions` | `idx_btx_org_date_id` | `t` | `t` | `CREATE INDEX idx_btx_org_date_id ON public.bank_transactions USING btree (organization_id, transaction_date, id)` | None / Full |
| 5 | `bank_transactions` | `idx_btx_org_dir_date` | `t` | `t` | `CREATE INDEX idx_btx_org_dir_date ON public.bank_transactions USING btree (organization_id, direction, transaction_date)` | None / Full |
| 6 | `bank_imports` | `idx_bank_imports_org_id` | `t` | `t` | `CREATE INDEX idx_bank_imports_org_id ON public.bank_imports USING btree (organization_id, id)` | None / Full |
| 7 | `bank_imports` | `idx_bank_imports_org_created_id` | `t` | `t` | `CREATE INDEX idx_bank_imports_org_created_id ON public.bank_imports USING btree (organization_id, created_at, id)` | None / Full |
| 8 | `payment_receipts` | `idx_pr_org_status_date` | `t` | `t` | `CREATE INDEX idx_pr_org_status_date ON public.payment_receipts USING btree (organization_id, status, receipt_date)` | None / Full |

**Hasil Audit Catalog:** **8/8 index P15.1 eksis, `indisvalid = t`, `indisready = t`**, tanpa defect DDL, urutan kolom, maupun tipe btree.

### 6.2 Perbandingan Mendalam Index Target vs Competing Indexes pada `business_transactions`

Query persis pada `backend/tests/Feature/PostgreSqlP151IndexVerificationTest.php:71-74` (assertion #11 yang gagal di P21.5D):
```sql
SELECT id, transaction_date
FROM business_transactions
WHERE organization_id = ? AND status = ?
ORDER BY transaction_date DESC, id DESC
LIMIT 25
-- Bindings: [$orgId, 'posted']
```

| Dimensi Evaluasi | Target: `idx_biz_tx_org_status_date_id` | Competitor 1: `idx_biz_tx_org_date_id` | Competitor 2: `biz_tx_org_status_idx` |
|---|---|---|---|
| **Key Columns** | `(organization_id, status, transaction_date, id)` | `(organization_id, transaction_date, id)` | `(organization_id, status)` |
| **Tenant Scoping (`organization_id = ?`)** | Leading column #1 (Index Cond) | Leading column #1 (Index Cond) | Leading column #1 (Index Cond) |
| **Status Filter (`status = ?`)** | Key column #2 (**Index Cond**) | **Tidak di key** (heap/index Filter setelah scan) | Key column #2 (**Index Cond**) |
| **Ordering (`transaction_date DESC, id DESC`)** | **Native Backward Index Order** (`0` Sort) | **Native Backward Index Order** (`0` Sort) | **Tidak tercakup** (membutuhkan Sort node + heap fetch) |
| **Covering untuk `SELECT id, transaction_date`** | **YA** → mendukung **Index Only Scan Backward** | **YA** untuk output, namun butuh heap fetch untuk `Filter: status` | **TIDAK** → selalu butuh Heap Fetch |
| **Kesetaraan dengan Target** | **Optimal penuh** untuk `WHERE org & status ORDER BY date DESC, id DESC LIMIT 25` | **Hanya parsial** (hilang `status` di key; mahal jika selektivitas status rendah di tabel besar) | **Hanya parsial** (hilang order `(transaction_date, id)`; butuh Sort di tabel besar) |

**Kesimpulan Struktural:** Index kompetitor **TIDAK setara** dengan `idx_biz_tx_org_status_date_id` pada skala produksi; keduanya hanya tampak setara secara biaya (cost `0.14..8.16` vs `0.14..8.17`) ketika tabel kosong `0` baris karena tidak ada data yang perlu difilter atau diurutkan.

---

## 7. P151 Query and Planner Analysis

- **Perilaku Test Aktual (`backend/tests/Feature/PostgreSqlP151IndexVerificationTest.php:96-108`):**
  1. Test menjalankan `SET LOCAL enable_seqscan = off` di dalam transaksi, lalu menjalankan `EXPLAIN (FORMAT JSON)` pada 7 query dan meng-assert `$this->assertStringContainsString($expectedIndex, $planJson)`.
  2. Test **tidak** memasukkan data representatif pada `business_transactions` (di scratch DB bersih `business_transactions` berisi **`0` baris**).
  3. Pada tabel `0` baris (`relpages = 0`, `reltuples = 0`), cost-based optimizer PostgreSQL 16.11 menghitung biaya hampir identik untuk index-index tenant-scoped (`0.14..8.16`) dan memecahkan tie-break berdasarkan ukuran key/OID index, sehingga memilih `idx_biz_tx_org_date_id` (3 kolom) atau `biz_tx_org_status_idx` (2 kolom) daripada `idx_biz_tx_org_status_date_id` (4 kolom).
- **Lingkungan Pengujian Planner P21.5D-CL (`p215d_p151_planner_check`, port `15433`):**
  - Default planner PostgreSQL 16.11 **TIDAK DIUBAH SAMA SEKALI** (`enable_seqscan = on`, `enable_indexscan = on`, `enable_bitmapscan = on`, `random_page_cost = 4`, `seq_page_cost = 1`).
  - **0 planner hint, 0 `SET enable_seqscan = off`, 0 modifikasi index/query/test.**

---

## 8. Representative Data `EXPLAIN (ANALYZE, BUFFERS, VERBOSE)` Results

**Sumber Output Aktual:** `task-2567.log` (0 baris) & `task-2615.log` (`90`, `1.500`, `6.000` baris, script scratch `scratch/run_p215d_cl_p151_planner.php` menggunakan Eloquent models `Organization`, `FiscalPeriod`, `BusinessTransaction` lintas 3 tenant, 12 bulan `2026-01`..`2026-12`, 6 status: `posted` ~41.7%, `draft` ~16.7%, `pending_approval` ~16.7%, `approved` ~8.3%, `rejected` ~8.3%, `reversed` ~8.3%, dilanjutkan `ANALYZE business_transactions`).

### 8.1 Ringkasan Evolusi Keputusan Cost-Based Planner (Default Planner, `enable_seqscan = on`)

| Dataset Stage | Query P15.1 | Chosen Plan & Index | Startup..Total Cost | Est Rows / Actual Rows | Heap Fetches | Buffers (`shared hit`) | Planning / Exec Time |
|---|---|---|---:|---:|---:|---:|---:|
| **0 baris** (Empty) | Q1 (`org=1, status='posted'`) | `Index Scan Backward using idx_biz_tx_org_date_id` + `Filter: status` | `0.14..8.16` | `1 / 0` | — | `5` | `0.225 / 0.030 ms` |
| **90 baris** (`30`/org, 3 pages) | Q1 (`org=1, status='posted'`) | `Sort` → `Seq Scan on business_transactions` | `4.62..4.65` | `14 / 14` | — | `3` | `0.151 / 0.041 ms` |
| **90 baris** (`30`/org, 3 pages) | Q2 (`org=1, date>='2026-07-01'`) | `Sort` → `Seq Scan on business_transactions` | `4.59..4.62` | `13 / 13` | — | `3` | `0.217 / 0.055 ms` |
| **1.500 baris** (`500`/org) | **Q1 (`org=1, status='posted'`)** | **`Index Only Scan Backward using idx_biz_tx_org_status_date_id`** | **`0.28..13.15`** | **`25 / 25`** | `25` | `27` | `0.233 / 0.245 ms` |
| **1.500 baris** (`500`/org) | **Q1 (`org=1, status='rejected'`)** | **`Index Only Scan Backward using idx_biz_tx_org_status_date_id`** | **`0.28..39.27`** | **`25 / 25`** | `25` | `27` | `0.135 / 0.042 ms` |
| **1.500 baris** (`500`/org) | **Q1 (`org=1, status='pending_approval'`)** | **`Index Only Scan Backward using idx_biz_tx_org_status_date_id`** | **`0.28..28.74`** | **`25 / 25`** | `25` | `27` | `0.110 / 0.038 ms` |
| **1.500 baris** (`500`/org) | **Q2 (`org=1, date>='2026-07-01'`)** | **`Index Only Scan Backward using idx_biz_tx_org_date_id`** | **`0.28..10.86`** | **`25 / 25`** | `25` | `27` | `0.100 / 0.034 ms` |
| **1.500 baris** (`500`/org) | **Q1 (`org=2, status='posted'`)** | **`Index Only Scan Backward using idx_biz_tx_org_status_date_id`** | **`0.28..13.15`** | **`25 / 25`** | `25` | `27` | `0.209 / 0.069 ms` |
| **6.000 baris** (`2.000`/org) | **Q1 (`org=1, status='posted'`)** | **`Index Only Scan Backward using idx_biz_tx_org_status_date_id`** | **`0.28..7.83`** | **`25 / 25`** | **`0`** | **`3`** | **`0.184 / 0.197 ms`** |
| **6.000 baris** (`2.000`/org) | **Q1 (`org=1, status='rejected'`)** | **`Index Only Scan Backward using idx_biz_tx_org_status_date_id`** | **`0.28..21.95`** | **`25 / 25`** | **`0`** | **`3`** | **`0.252 / 0.076 ms`** |
| **6.000 baris** (`2.000`/org) | **Q1 (`org=1, status='pending_approval'`)** | **`Index Only Scan Backward using idx_biz_tx_org_status_date_id`** | **`0.28..16.74`** | **`25 / 25`** | **`0`** | **`3`** | **`0.187 / 0.043 ms`** |
| **6.000 baris** (`2.000`/org) | **Q2 (`org=1, date>='2026-07-01'`)** | **`Index Only Scan Backward using idx_biz_tx_org_date_id`** | **`0.28..6.59`** | **`25 / 25`** | **`0`** | **`3`** | **`0.224 / 0.052 ms`** |
| **6.000 baris** (`2.000`/org) | **Q1 (`org=2, status='posted'`)** | **`Index Only Scan Backward using idx_biz_tx_org_status_date_id`** | **`0.28..7.83`** | **`25 / 25`** | `15` | `18` | `0.230 / 0.098 ms` |

### 8.2 Cuplikan Output Aktual `EXPLAIN (ANALYZE, BUFFERS, VERBOSE)` (6.000 Baris, Default Planner)

```text
SQL: SELECT id, transaction_date FROM business_transactions
     WHERE organization_id = ? AND status = ?
     ORDER BY transaction_date DESC, id DESC LIMIT 25 | Bindings: [1,"posted"]

Limit  (cost=0.28..7.83 rows=25 width=12) (actual time=0.178..0.183 rows=25 loops=1)
  Output: id, transaction_date
  Buffers: shared hit=3
  ->  Index Only Scan Backward using idx_biz_tx_org_status_date_id on public.business_transactions
      (cost=0.28..252.19 rows=834 width=12) (actual time=0.177..0.180 rows=25 loops=1)
        Output: id, transaction_date
        Index Cond: ((business_transactions.organization_id = '1'::bigint)
                     AND (business_transactions.status = 'posted'::text))
        Heap Fetches: 0
        Buffers: shared hit=3
Planning:
  Buffers: shared hit=5
Planning Time: 0.184 ms
Execution Time: 0.197 ms
```

### 8.3 Klasifikasi Final Workstream B (Section 5.6)

- **Klasifikasi Utama:** **`A. TEST ASSERTION BRITTLENESS`** *(didukung faktor `D. ENVIRONMENT / TEST INFRASTRUCTURE` berupa tabel scratch kosong 0 baris saat test P151 dieksekusi)*.
- **Bukti Non-Defect:** Seluruh `8/8` index valid di catalog; pada data representatif multi-tenant (`1.500` & `6.000` baris) dengan default cost-based planner (`enable_seqscan = on`), PostgreSQL 16.11 **secara alami memilih `Index Only Scan Backward using idx_biz_tx_org_status_date_id`** (`0` sort, hingga `0` heap fetches, `3` shared buffer hits, `<0.25 ms`). **0 Index Definition Issue, 0 Query/Plan Performance Issue, 0 Product Defect.**

---

## 9. Concurrency Suite Count Reconciliation

Audit programatik terhadap seluruh `48` file `backend/tests/Feature/PostgreSql*.php` dan log JSON eksekusi aktual (`scratch/p215d_closure_pg48_results.json`, terpisah dari `P157RestoreDrillTest.php` yang berjumlah `6` tests / `93` assertions) menemukan **dua typo pencatatan** pada `P21_5D_FINAL_REGRESSION_CLOSURE_REPORT.md` (laporan lama tidak diubah sesuai aturan read-only):
- Bagian 14 laporan sebelumnya menulis `"15 suite concurrency"` padahal mencantumkan **18 nama suite**.
- Bagian 19 laporan sebelumnya menulis `18/18 suites` dengan `66/66 tests` (`548 assertions`), padahal penjumlahan aktual dari 18 suite unik tersebut adalah **`69/69 tests` (`591 assertions`)** (`0` duplikasi).

### 9.1 Tabel Rekonsiliasi Klasifikasi Eksklusif (`48` Suites = `137` Tests = `1.073` Assertions)

| Category | Suite Count | Test Count | Passed | Assertions | Evidence (Exact Unique Test Classes) |
|---|---:|---:|---:|---:|---|
| **Concurrency** | `11` | `45` | `45` | `377` | `BankTransferConcurrency` (7/55), `FundConcurrency` (3/41), `HumanApprovalPosting` (4/29), `P145ImportConcurrency` (1/13), `P178ConcurrencyAndGoldenGate` (1/15), `P188ConcurrencyAndGoldenGate` (1/8), `P198ConcurrencyAndGoldenGate` (1/8), `P20PhaseConcurrency` (2/16), `P213AllocationConcurrency` (8/105), `P85ConcurrencyAndIntegration` (13/43), `ReceivableConcurrency` (4/44) |
| **Period Lock/Race** | `2` | `4` | `4` | `54` | `P143PeriodLockRace` (1/39), `PeriodLockConcurrency` (3/15) |
| **AutoPost** | `1` | `4` | `4` | `32` | `AutoPostConcurrency` (4/32) |
| **Golden Gate** | `2` | `6` | `6` | `27` | `GoldenGateConcurrency` (5/19), `P138GoldenGateConcurrency` (1/8) |
| **Multi-invoice** | `1` | `6` | `6` | `56` | `P214MultiInvoiceConcurrency` (6/56) |
| **Reconciliation Concurrency** | `1` | `4` | `4` | `45` | `ReconciliationConcurrency` (4/45) |
| **Subtotal 18 Concurrency/Race Suites** | **`18`** | **`69`** | **`69`** | **`591`** | **`18/18` suites, `69/69` tests PASS, `0` failed, `0` duplicate (`exit = 0` semua)** |
| **Other PostgreSQL integration** | `30` | `68` | `67` | `482` | `29/30` PASS (`67/67`, `471` assert, `exit = 0`) + `1` FAIL `PostgreSqlP151IndexVerificationTest` (`0/1`, `11` assert, `exit = 1`, `F-P215D-CL-01`) |
| **TOTAL (`PostgreSql*.php`)** | **`48`** | **`137`** | **`136`** | **`1.073`** | **`47/48` suites (`136/137` tests) PASS, `1` FAIL (`P151`), `0` skipped** |

*(Catatan: `P157RestoreDrillTest.php` — `6/6` tests, `93` assertions — dicatat terpisah pada bagian SQLite/Restore Drill dan tidak digabungkan ke 48 suite `PostgreSql*.php`.)*

---

## 10. PostgreSQL Evidence Cross-Check

Rekonsiliasi silang bukti PostgreSQL 16.11 (`task-2520.log` & `scratch/p215d_closure_pg48_results.json` pada isolated cluster port `15432` + verifikasi planner P151 pada cluster port `15433`):
- **Total Suites:** **`48/48` dieksekusi** (`47/48` PASS, `1/48` FAIL yaitu `PostgreSqlP151IndexVerificationTest`).
- **Total Tests:** **`137` individual tests** (`136` passed, `1` failed, `0` skipped, **`1.073` assertions**).
- **Tidak diklaim 100% PASS** karena `P151` secara faktual masih `FAIL` di runner hingga PO menetapkan Opsi A atau Opsi B.
- **Angka SQLite (`875` tests / `7.779` assertions) dan PostgreSQL (`137` tests / `1.073` assertions) dijaga terpisah** dan tidak pernah digabung sebagai satu suite.

---

## 11. P198 / P157 / Legacy Suite Preservation

| Area Bukti | Hasil Terverifikasi | Exit Code | Status |
|---|---|---:|---|
| **`PostgreSqlP198ConcurrencyAndGoldenGateTest`** | **`1/1` PASS (`8` assertions, `2.944ms`)** — `SQLSTATE 55P03` `FOR UPDATE NOWAIT` pada `staff_profiles` & anti double check-in PWA | `0` | **PRESERVED / VALID** |
| **`P157RestoreDrillTest`** | **`6/6` PASS (`93` assertions, `10.994ms` di `15432`; juga `6/6` `exit=0` via Direct PHPUnit di `15433`, `task-2635.log`)**, `cleaned_up = true`, `0` orphan DB | `0` | **PRESERVED / VALID** |
| **`20/20` Legacy PostgreSQL Suites** (`AutoPostConcurrency`, `P132`–`P138`, `P142`–`P146`, `P171`, `P178`, `P181`, `P188`, `ReconciliationConcurrency`, `ReconciliationMatching`, `ReportIntegration`) | **`20/20` suites (`33/33` tests, `376` assertions) PASS** | `0` (20/20) | **PRESERVED / VALID** |

---

## 12. Immutability and Accounting Integrity

- **Immutability Triggers:** **`15/15` enabled, `0` disabled** (terbukti oleh `pg_trigger` pasca seluruh eksekusi PG + 4 trigger test suites: `P144` `1/1`, `P171` `2/2`, `P181` `1/1`, `P191` `1/1` seluruhnya PASS).
- **Single Accounting Core (`JournalPostingService` + `journal_entry_sources`), Control Account Isolation (`1210`, `21xx`, `2200`, `2300`), DEC-002 Maker-Checker, Tenant Isolation (`P142`), BCMath Precision:** **`0` regresi, `0` duplicate posting, `0` unbalanced journal, `0` accounting corruption** di seluruh `875` SQLite tests dan `136` passing PostgreSQL tests.

---

## 13. `P21.5A` / `P21.5B` / `P21.5C-R` Evidence Preservation

Verifikasi SHA-256 hash langsung terhadap working tree (pre-audit & post-audit P21.5D-CL) membuktikan **0 perubahan** pada seluruh artefak fase yang telah berstatus `FINAL ACCEPTED`:

| Protected Artifact | Scope Dilindungi | Verified SHA-256 (Identik Sebelum & Sesudah) | Status |
|---|---|---|---|
| `frontend/src/views/reports/ReportsView.vue` | P21.5A (`4` core reports) + P21.5B (`9` operational reports = `13` total) | `4911BE7793EB8D69C2FDAE5E60D49E34D69CF1D1B1DAE626FF0FBA91E2B304E6` | **INTACT** |
| `frontend/src/components/reports/ForensicDrillDownDrawer.vue` | P21.5B (4-level forensic drilldown, 0 raw JSON, XSS-safe) | `C1EB8F6D9FB291EDE43B96682D8587B53927345E3BD7C24EA9AC1818CC822608` | **INTACT** |
| `frontend/src/components/funds/FundAllocationsPanel.vue` | P21.5C-R (`16/16` live UI actions, canonical status) | `D44CDEBDB4054726D4670C9FC25C8853C145E95271CD699FEC4DE092A6C7330C` | **INTACT** |
| `frontend/src/components/funds/FundOperationsPanel.vue` | P21.5C-R (`16/16` live UI actions, canonical status) | `129FC8E7D29ECA556C26FCB01B8F824B873616C43CB8ED34740AADDDFA08FBA1` | **INTACT** |
| `frontend/src/views/reconciliations/ReconciliationsView.vue` | P21.5C-R (`16/16` live UI actions, canonical `match_status`) | `2997205FF129EEB66D055B7CC4047D6746E9740C85CBDB895075034C81385E31` | **INTACT** |

---

## 14. Findings

| Finding ID | Klasifikasi Objektif | Severity | Root Cause Terbukti | Dampak Produk / Akuntansi |
|---|---|---|---|---|
| **`F-P215D-CL-01`** | **`TEST ASSERTION BRITTLENESS`** *(+ faktor lingkungan tabel 0 baris)* | Non-Product / Test Infrastructure (Minor) | `PostgreSqlP151IndexVerificationTest` meng-assert nama index spesifik pada `EXPLAIN` tabel `business_transactions` kosong (`0` baris). Di catalog, `8/8` index valid; pada data representatif (`1.500` & `6.000` baris, default planner `enable_seqscan = on`), PostgreSQL 16.11 secara otomatis memilih `Index Only Scan Backward using idx_biz_tx_org_status_date_id` (`<0.25 ms`, `0` sort). | **Nol (`0`)** — tidak ada defect skema, index, query, maupun performa produksi. |
| **`F-P215D-CL-02`** | **`RUNNER EXIT ANOMALY`** | Non-Product / Runner Wrapper (Minor) | `php artisan test --configuration=<scratch>.xml` menggandakan flag `--configuration` (`TestCommand.php:213`), memicu `WARN Option --configuration cannot be used more than once` (`Cli/Builder.php:1409`) yang menghasilkan exit code `1` karena default PHPUnit 12 `failOnPhpunitWarning = true` (`Xml/Loader.php:957`), sementara `laravel/pao` menyembunyikan baris `WARN`. Direct PHPUnit (`--display-all-issues`) pada `875` test yang identik selesai **`OK (875 tests, 7779 assertions)` dengan `exit = 0`** dan `0` issue. | **Nol (`0`)** — seluruh `875/875` test lulus bersih tanpa warning/deprecation aplikasi. |
| **`DOC-P215D-CL-03`** | **Documentation Count Typo (Reconciled)** | Administrative / Non-Functional | Laporan `P21_5D_FINAL_REGRESSION_CLOSURE_REPORT.md` memiliki salah ketik `"15 suite"` (seharusnya `18`) dan `"66/66 tests / 548 assertions"` (seharusnya `69/69 tests / 591 assertions`). Direkonsiliasi penuh pada Section 9 laporan ini tanpa mengubah laporan lama. | **Nol (`0`)** — seluruh `18/18` concurrency suites (`69/69` tests) lulus `exit = 0`. |

---

## 15. Acceptance Matrix (`CL-01` – `CL-23`)

| ID | Acceptance Criteria | Expected | Actual | Bukti Terverifikasi |
|---|---|---|---|---|
| `CL-01` | Repository baseline terverifikasi | PASS | **PASS** | Section 2.1 (`main @ cce7a1c7...`, `73` migrations, `84` tracked modified) |
| `CL-02` | Tidak ada source/test/config edits | PASS | **PASS** | `0` mutasi source/test/config/migration/prior docs |
| `CL-03` | SQLite 875/875 output diverifikasi | PASS | **PASS** | `task-2507.log` & `task-2616.log` (`OK (875 tests, 7779 assertions)`, `0` failed/skipped/errors) |
| `CL-04` | SQLite exit code 1 ditelusuri | PASS | **PASS** | Section 4.2 (`TestCommand.php:213` + `Cli/Builder.php:1409` + `Xml/Loader.php:957` + `laravel/pao`) |
| `CL-05` | Penyebab exit code diklasifikasikan dengan bukti | PASS | **PASS** | **`RUNNER EXIT ANOMALY`** (terbukti langsung lewat `task-2616.log` & `task-2635.log`) |
| `CL-06` | PHPUnit/Artisan/PowerShell exit dibedakan | PASS | **PASS** | Section 5.1 (Direct PHPUnit `exit = 0` vs Artisan+`--configuration` `exit = 1` vs PowerShell `$LASTEXITCODE`) |
| `CL-07` | P151 query dan assertion diperiksa langsung | PASS | **PASS** | `PostgreSqlP151IndexVerificationTest.php:26-109` & Section 6.2 |
| `CL-08` | 8/8 index P151 diverifikasi melalui catalog | PASS | **PASS** | `task-2567.log` (`pg_index`/`pg_get_indexdef`: `8/8` `indisvalid=t`, `indisready=t`) |
| `CL-09` | Definisi competing index dibandingkan | PASS | **PASS** | Section 6.2 (`idx_biz_tx_org_status_date_id` vs `idx_biz_tx_org_date_id` vs `biz_tx_org_status_idx`) |
| `CL-10` | Query planner scratch dengan representative data diuji | PASS | **PASS** | `task-2615.log` (`p215d_p151_planner_check` port `15433`: `0`, `90`, `1.500`, `6.000` baris, 3 tenant × 6 status × 12 bulan) |
| `CL-11` | Tidak ada planner force/hint digunakan | PASS | **PASS** | `enable_seqscan = on`, `random_page_cost = 4`, `seq_page_cost = 1` (unmodified default) |
| `CL-12` | P151 finding diklasifikasikan secara objektif | PASS | **PASS** | **`TEST ASSERTION BRITTLENESS`** (Section 8.3) |
| `CL-13` | Concurrency suite count direkonsiliasi | PASS | **PASS** | Section 9 (`18/18` suites, `69/69` tests, `591` assertions; `0` duplikasi) |
| `CL-14` | 18 suite list diverifikasi terhadap test inventory | PASS | **PASS** | Section 9.1 (seluruh 18 class dipetakan eksklusif ke JSON hasil aktual) |
| `CL-15` | 48/48 PostgreSQL suite inventory tetap konsisten | PASS | **PASS** | `18 + 30 = 48` suites, `69 + 68 = 137` tests (`136` passed, `1` failed), `591 + 482 = 1.073` assertions |
| `CL-16` | P198 1/1 evidence tetap valid | PASS | **PASS** | Section 11 (`1/1` PASS, `8` assertions, `exit = 0`) |
| `CL-17` | 20/20 legacy suite evidence tetap valid | PASS | **PASS** | Section 11 (`20/20` suites, `33/33` tests, `376` assertions, `exit = 0`) |
| `CL-18` | 15/15 immutability triggers tetap enabled | PASS | **PASS** | Section 12 (`15/15` enabled, `0` disabled + 4 trigger suites PASS) |
| `CL-19` | P157 Restore Drill evidence tetap valid | PASS | **PASS** | Section 11 (`6/6` PASS, `93` assertions, `0` orphan DB, `exit = 0`) |
| `CL-20` | P21.5A/B/C-R protected evidence utuh | PASS | **PASS** | Section 13 (5/5 SHA-256 hash identik) |
| `CL-21` | Database scratch dipertahankan | PASS | **PASS** | Section 2.2 (seluruh scratch lama & baru dipertahankan, `0` cleanup) |
| `CL-22` | Final Git integrity terjaga | PASS | **PASS** | `0` git ops, `0` perubahan source/test/config/migration |
| `CL-23` | PO decision packet lengkap | PASS | **PASS** | Section 16 (Opsi A & Opsi B lengkap dengan bukti untuk kedua temuan) |

---

## 16. Product Owner Decision Packet

Auditor **tidak berwenang** menyetujui pengecualian atau menandatangani Final Acceptance atas nama Product Owner. Berikut paket keputusan objektif berdasarkan bukti aktual P21.5D-CL:

### Keputusan 1 — `F-P215D-CL-01` (`PostgreSqlP151IndexVerificationTest`)

- **Ringkasan Bukti:** `8/8` index P15.1 valid di catalog (`indisvalid = t`, `indisready = t`). Kegagalan assertion #11 hanya terjadi pada tabel scratch kosong (`0` baris). Pada database scratch representatif (`1.500` & `6.000` baris, 3 tenant, 6 status, 12 bulan) dengan default planner (`enable_seqscan = on`, tanpa forcing/hint), PostgreSQL 16.11 **otomatis memilih `Index Only Scan Backward using idx_biz_tx_org_status_date_id`** (`<0.25 ms`, `0` sort, hingga `0` heap fetches).
- **Opsi A — `ACCEPT AS NON-PRODUCT TEST INFRASTRUCTURE EXCEPTION` *(Direkomendasikan Auditor)*:**
  - *Syarat Terpenuhi:* `8/8` index valid, query tenant-scoped, representative data membuktikan target index dipilih otomatis tanpa defect performa/integritas.
  - *Konsekuensi:* `PostgreSqlP151IndexVerificationTest` tetap dicatat secara transparan sebagai `1` test assertion failure (`47/48` suites / `136/137` tests PASS, tidak diklaim 48/48 PASS); PO menerima pengecualian dan mengizinkan **Final Sign-Off P21.5**.
- **Opsi B — `REQUIRE SEPARATE TEST-HARNESS REMEDIATION`:**
  - *Syarat:* PO mengotorisasi subfase remediasi test-harness terpisah (mis. seeding data representatif pada `PostgreSqlP151IndexVerificationTest` sebelum `EXPLAIN`) disertai independent verification ulang.
  - *Konsekuensi:* `P151` tetap menjadi gate terbuka dan Final Sign-Off ditahan sampai remediasi test-harness selesai.

### Keputusan 2 — `F-P215D-CL-02` (SQLite `php artisan test --configuration=...` Exit Code `1`)

- **Ringkasan Bukti:** Direct PHPUnit (`PAO_DISABLE=1`, `--display-all-issues`, single `--configuration`) atas keseluruhan `875` test pada scratch SQLite baru menghasilkan **`OK (875 tests, 7779 assertions)` dengan `exit = 0`** dan **`0` bytes stderr / `0` issue**. Exit code `1` pada `php artisan test --configuration=...` terbukti 100% disebabkan oleh duplikasi flag `--configuration` oleh `TestCommand.php:213` yang memicu `WARN Option --configuration cannot be used more than once` (PHPUnit 12 `failOnPhpunitWarning = true`), bukan kegagalan test maupun produk.
- **Opsi A — `ACCEPT AS NON-TEST-FAILURE RUNNER ANOMALY` *(Direkomendasikan Auditor)*:**
  - *Syarat Terpenuhi:* Seluruh `875/875` test lulus (`0` failed/errors/skipped/warnings/deprecations) dan Direct PHPUnit mengonfirmasi `exit = 0`.
  - *Konsekuensi:* Pengecualian runner wrapper diterima; standar eksekusi custom XML di masa mendatang cukup menggunakan `php vendor/phpunit/phpunit/phpunit --configuration=<file>` agar tidak memicu duplikasi `--configuration` dari `artisan test`.
- **Opsi B — `KEEP CONDITIONAL UNTIL RUNNER ISSUE RESOLVED`:**
  - *Konsekuensi:* Status tetap `CONDITIONAL ACCEPTED` sampai prosedur pemanggilan runner / wrapper diperbarui dan diverifikasi ulang.

---

## 17. Final Recommendation

### **VERDICT AUDIT: `CONDITIONAL ACCEPTED` → `FINAL ACCEPTED RECOMMENDATION` (Menunggu Keputusan Eksplisit Product Owner)**

Berdasarkan seluruh bukti objektif P21.5D-CL:
- **`0` Product Defect, `0` Accounting Defect, `0` Security/Tenant-Isolation Defect, `0` Concurrency Defect, `0` Index/Performance Defect.**
- **SQLite Full Regression:** **`875/875` PASS (`7.779` assertions, `0` failed, `0` skipped, `0` issues)** — terbukti **`exit = 0`** pada Direct PHPUnit (`task-2616.log`), dan penyebab `exit = 1` pada `artisan test --configuration=...` telah dibuktikan secara tuntas sebagai **`RUNNER EXIT ANOMALY`**.
- **PostgreSQL 16.11 (`48/48` suites):** **`47/48` suites (`136/137` tests, `1.073` assertions) PASS**, termasuk **`18/18` concurrency suites (`69/69` tests, `591` assertions)**, **`20/20` legacy suites (`33/33` tests)**, **`P198` (`1/1`)**, **`15/15` immutability triggers enabled**, serta **`P157RestoreDrillTest` (`6/6`)**. Satu-satunya kegagalan (`P151`) telah dibuktikan secara tuntas sebagai **`TEST ASSERTION BRITTLENESS`** pada tabel 0 baris, sedangkan pada data representatif (`1.500`–`6.000` baris, default planner) target index `idx_biz_tx_org_status_date_id` dipilih secara otomatis (`Index Only Scan Backward`, `<0.25 ms`).
- **Protected Evidence `P21.5A`, `P21.5B` (`13/13` reports), dan `P21.5C-R` (`16/16` live UI actions):** **100% utuh** (SHA-256 identik).

**Rekomendasi Objektif kepada Product Owner:**
Menyetujui **Opsi A** untuk `F-P215D-CL-01` dan **Opsi A** untuk `F-P215D-CL-02`, sehingga keseluruhan **Phase P21.5 (`P21.5A`, `P21.5B`, `P21.5C`, `P21.5C-R`, `P21.5D`)** layak ditingkatkan oleh Product Owner menjadi **`FINAL ACCEPTED`** untuk dilanjutkan ke tahap berikutnya.

---

**FINAL HARD STOP:** Tidak ada perubahan source code, test, konfigurasi, maupun database protected; tidak ada cleanup scratch database; tidak ada commit/push/operasi Git; dan auditor tidak menandatangani Final Acceptance atas nama Product Owner. Menunggu keputusan eksplisit Product Owner.
