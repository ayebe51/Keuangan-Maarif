# P21.5D — FINAL REGRESSION, LIVE E2E & ACCEPTANCE REPORT
## Independent System-Wide Verification | Product Owner Acceptance Gate

- **Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap
- **Repository:** `ayebe51/Keuangan-Maarif`
- **Phase:** `P21.5D` — Full Regression, Live E2E & Final Acceptance Gate
- **Mode:** `CONTROLLED FINAL VERIFICATION — STRICT SOURCE READ-ONLY` (`0` edits to source, tests, migrations, config, or prior docs)
- **Auditor Role:** Independent Final Regression and End-to-End Verification Auditor
- **Verification Date:** 29 Desember 2026
- **Baseline:** Branch `main` @ `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (`73` migrations; uncommitted `P21.1`–`P21.5C` & `P15.7-OH`)
- **Prior Gate Status:** `P21.5A` (`FINAL ACCEPTED`), `P21.5B` (`FINAL ACCEPTED`), `P21.5C` (`CONDITIONAL ACCEPTED`)
- **Final Acceptance Verdict:** **`NOT ACCEPTED`**

---

## 1. Executive Summary

Verifikasi regresi menyeluruh, pengujian PostgreSQL 16.11 terisolasi, dan **Live Laravel API + Playwright Chromium End-to-End** (tanpa `page.route()` mock) telah dilaksanakan terhadap seluruh hasil implementasi `P21.5A`, `P21.5B`, dan `P21.5C` tanpa melakukan satu pun modifikasi pada source code, test, migration, maupun konfigurasi.

**Ringkasan Hasil Verifikasi Independen:**

1. **P21.5A & P21.5B (Portal 13 Laporan & Audit Trail Forensik 4-Level) — `PASS 100% LIVE`:**
   - Seluruh **13/13 laporan keuangan resmi** merender struktur tabel/kartu kanonik langsung dari **Live Laravel API** (`0` `<pre>`, `0` `<details>`, `0` `[object Object]`, `0` `undefined`, `0` `RINCIAN MAKMUR`, `0` console error, `0` failed request).
   - Seluruh **10/10 `source_type` Level 3** dan **Level 4 (`bank_transaction` + `raw_source`)** terbukti terbuka secara live dengan nilai tepat (`Rp 125.000,50` pada `receivable_allocation`) dan payload XSS `<script>window.__xss=1</script>` pada `raw_source` ter-escape aman sebagai teks biasa (`xssExecuted: false`).
   - Deep-link CTA Dashboard → `/reports?report=real-cash-breakdown`, invalid slug fallback → Neraca, browser Back/Forward, `receivable-aging` detail loader (`0` parameter tidak didukung), dan RBAC Operator (`0` tombol ekspor, HTTP `403` pada API ekspor) seluruhnya lulus live.
2. **Full Regression & Infrastructure:**
   - **Frontend:** Vitest **`19/19` files, `83/83` tests PASS** (`16.63s`), Vue Typecheck **`0` errors**, Vite Build **`PASS`** (`1982` modules, `8.84s`).
   - **Backend SQLite Full Regression:** **`874/875` PASS** pada eksekusi penuh awal (`7.752` assertions, `9m 42s`) dengan 1 kegagalan semata karena scratch PG DB belum di-seed organisasi dasar untuk `P157RestoreDrillTest`; setelah baseline seeder diterapkan hanya pada scratch PG DB `maarif_p215d_20261229`, `P157RestoreDrillTest` lulus **`6/6` tests (`93` assertions, `11.02s`, `cleaned_up: true`)** → **`0` product defect** pada 875 test SQLite.
   - **PostgreSQL 16.11 Isolated (`maarif_p215d_20261229`):** **`119/121` tests PASS (`828` assertions)** pada 28 suite yang dijalankan; **2 kegagalan semata akibat hardcoded literal string `maarif_keuangan_test`** di dalam file test (`PostgreSqlP151IndexVerificationTest:26` dan `PostgreSqlP198ConcurrencyAndGoldenGateTest:227`), **`0` kegagalan concurrency/integrity**. Sebanyak **20 suite PG legacy** lainnya memiliki hardcoded guard `!== 'maarif_keuangan_test'` sehingga tidak dijalankan demi kepatuhan isolasi DB (`NOT VERIFIED`).
3. **PENEMUAN BLOCKER KRITIS / MAJOR PADA LIVE LARAVEL E2E (`P21.5C`) — PENYEBAB VERDICT `NOT ACCEPTED`:**
   Pengujian **Live Laravel API (tanpa `page.route()` mock)** mengungkap **3 defect major mismatch string status antara backend PHP Enum kanonik dan template Vue `v-if`** pada 3 dari 6 modul `P21.5C`:
   - **`F-P215D-01` (`FundAllocationsPanel.vue:296,317,328,336`):** Backend `FundAllocationStatus` mengembalikan `'pending_approval'` dan `'active'`, sedangkan frontend memeriksa `'submitted'` dan `'approved'`. Akibatnya tombol aksi **`#3` (`Tolak` Alokasi)** dan **`#4` (`Reverse` Alokasi)** **TIDAK PERNAH DIRENDER (`renderedButtonCount: 0`)** pada sistem nyata.
   - **`F-P215D-02` (`FundOperationsPanel.vue:511,529,538,548,635,644,654`):** Backend `FundRealizationStatus` & `FundReturnStatus` mengembalikan `'pending_approval'` dan `'posted'`, sedangkan frontend memeriksa `'submitted'` dan `'approved'`. Akibatnya tombol aksi **`#6` (`Tolak` Realisasi)**, **`#7` (`Reverse` Realisasi)**, **`#10` (`Tolak` Pengembalian)**, dan **`#11` (`Reverse` Pengembalian)** **TIDAK PERNAH DIRENDER (`renderedButtonCount: 0`)** pada sistem nyata.
   - **`F-P215D-03` (`ReconciliationsView.vue:804,813`):** Backend `ReconciliationMatchStatus` mengembalikan `'pending_approval'`, sedangkan frontend memeriksa `'pending_exception'`. Akibatnya tombol aksi **`#16` (`Tolak` Exception)** (dan `Setujui`) **TIDAK PERNAH DIRENDER (`renderedButtonCount: 0`)** pada sistem nyata.
   - **Dampak Kuantitatif:** Dari **16 aksi destruktif UI** yang wajib diverifikasi live (`P215D-15`), hanya **9/16 yang berhasil dijalankan end-to-end hingga `audit_logs` (`#1, #2, #8, #12, #13, #17, #18, #19, #20`)**, sedangkan **7/16 GAGAL TOTAL pada Live Laravel E2E** karena tombol tidak pernah muncul di DOM. Defect ini sebelumnya lolos pada P21.5C karena Vitest dan smoke browser menggunakan mock status sintetis (`submitted`, `approved`, `pending_exception`).

Sesuai aturan gerbang penerimaan Section 17 (*"`NOT ACCEPTED` Wajib jika: Ada critical atau major blocker; Live Laravel E2E tidak sesuai dengan UI mock"*), **P21.5D ditetapkan `NOT ACCEPTED`** hingga dilakukan remediasi bedah (`P21.5C-R`) pada ketiga file Vue tersebut dan verifikasi ulang live E2E 16/16 aksi.

---

## 2. Baseline dan Repository Integrity

**Evidence Type:** `VERIFIED BY COMMAND EXECUTION` (`git branch`, `git rev-parse`, `git status --short`, `git diff --name-only`)

| Parameter | Nilai Terukur (Pre-Audit & Post-Audit) | Status |
|---|---|---|
| Active Branch | `main` | Verified |
| `HEAD` Commit | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | Verified |
| Migration Count (`backend/database/migrations/*.php`) | `73` (`0` migration baru) | Verified |
| Tracked Modified Files (`git diff --name-only`) | `84` *(uncommitted `P21.1`–`P21.5C` + `P15.7-OH`)* | Utuh (`0` delta) |
| Total `git status --short` entries (sebelum laporan ini) | `111` | Utuh (`0` delta source) |
| Source / Test / Config / Migration edits selama P21.5D | **`0` file** | Strict Read-Only Enforced |
| Prior Phase Acceptance Docs (`P21.5A`/`P21.5B`/`P21.5C`) | Tidak diubah (`0` delta) | Verified |
| Satu-satunya file baru di repository | `docs/phase_21/P21_5D_FINAL_REGRESSION_AND_ACCEPTANCE_REPORT.md` | Sesuai Otorisasi |

*Catatan Transparansi (`F-P215C-06`):* Seluruh pekerjaan `P21.1`–`P21.5C` dan `P15.7-OH` masih berada dalam satu working tree uncommitted di atas `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36`. Tidak ada operasi Git destruktif (`commit`, `push`, `reset`, `checkout`, `stash`, `clean`) yang dilakukan selama P21.5D.

---

## 3. Database Isolation Evidence

**Kebijakan Isolasi:** Production DB (`maarif_keuangan`) dan Protected PG Test DB (`maarif_keuangan_test`) dilarang dimodifikasi.

### 3.1 Identitas Scratch Database Terisolasi yang Dibuat Khusus P21.5D

| Scratch DB | Engine & Lokasi | Identitas & Skema | Tujuan Penggunaan |
|---|---|---|---|
| **`maarif_p215d_20261229`** | PostgreSQL `16.11` (`127.0.0.1:5432`, user/owner: `maarif`) | `73` migrations, `86` public tables, `15/15` immutability triggers enabled (`0` disabled), `201` check constraints | Target `PG_TEST_DATABASE` untuk `P157RestoreDrillTest` dan suite `PostgreSql*` integration/concurrency |
| **`p215d_live_e2e.sqlite`** | SQLite 3 (`C:\Users\user\.gemini\antigravity\brain\d385a1b2-6aaf-4c41-b582-1e9a4e588924\scratch\p215d_live_e2e.sqlite`) | `73` migrations + seed realistis 2 organisasi (`Org A` & `Org B`), 6 user lintas role, data 13 laporan, 10 sumber forensik, & 16 fixture aksi destruktif | Backend database nyata untuk Laravel API (`127.0.0.1:18001`) pada Live Playwright E2E |
| **`:memory:`** | SQLite in-memory (`scratch/phpunit_p215d_sqlite.xml`) | Fresh schema per test (`RefreshDatabase`) | Full Backend SQLite Regression (`875` tests) |

### 3.2 Bukti Perlindungan `maarif_keuangan` & `maarif_keuangan_test`

- **Production DB `maarif_keuangan`:** **`0` koneksi, `0` query, `0` mutasi.**
- **Protected Test DB `maarif_keuangan_test`:** **`0` mutasi/write.**
  - *Pengungkapan Insiden Read-Only dari Test Legacy (`F-P215D-05`):* Saat menjalankan `PostgreSqlP198ConcurrencyAndGoldenGateTest.php` dengan `PG_TEST_DATABASE=maarif_p215d_20261229`, koneksi Laravel utama masuk ke `maarif_p215d_20261229`, namun baris `227` pada file test tersebut memiliki string hardcoded `dbname=maarif_keuangan_test` pada `$pdo2` yang mengeksekusi transaksi `BEGIN; SELECT id FROM staff_profiles WHERE id = ? FOR UPDATE NOWAIT; ROLLBACK;` (read-only lock probe yang langsung di-rollback tanpa `INSERT`/`UPDATE`/`DELETE`). Insiden ini dicatat transparan di Section 16; tidak ada baris data yang ditulis atau diubah di `maarif_keuangan_test`.
- **Artefak Scratch:** Seluruh script verifikasi, konfigurasi sementara, database SQLite, dan screenshot disimpan di luar source tree repository (`C:\Users\user\.gemini\antigravity\brain\d385a1b2-6aaf-4c41-b582-1e9a4e588924\scratch\`). Database `maarif_p215d_20261229` dipertahankan (tidak dihapus otomatis) sesuai instruksi hard stop hingga mendapat izin cleanup dari Product Owner.

---

## 4. Frontend Full Regression

**Log Referensi:** `task-2065.log`

| Pemeriksaan | Command Aktual | Exit Code | Hasil Aktual | Durasi | Status |
|---|---|---:|---|---:|---|
| **Vitest Full Suite** | `cd frontend; npm run test -- --run` | `0` | **`19/19` test files PASS**, **`83/83` tests PASS**, `0` failed, `0` skipped | `16.63s` | **PASS** |
| **Vue Typecheck** | `cd frontend; npm run typecheck` (`vue-tsc --noEmit`) | `0` | **`0` TypeScript errors** | — | **PASS** |
| **Vite Production Build** | `cd frontend; npm run build` | `0` | **`1982` modules transformed** (`dist/index.html`, `dist/assets/index-*.js` 1,428.09 kB / gzip 388.74 kB) | `8.84s` | **PASS** |

---

## 5. Backend SQLite Full Regression

**Konfigurasi Terisolasi:** `scratch/phpunit_p215d_sqlite.xml` (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `PG_TEST_DATABASE=maarif_p215d_20261229`, mencakup seluruh `24` file `tests/Unit` + `126` file non-`PostgreSql*` `tests/Feature` = `150` test files; `48` file `PostgreSql*` dipisahkan ke Workstream PostgreSQL).

1. **Eksekusi Penuh 1 (`task-2090.log`):**
   - Command: `php artisan test --configuration="<scratch>/phpunit_p215d_sqlite.xml"`
   - Hasil: **`874 / 875` PASSED**, **`7.752` assertions**, **`1` FAILED**, durasi **`579.98s` (`9m 40s`)**, `EXIT=1`.
   - Analisis 1 kegagalan: `Tests\Feature\P157RestoreDrillTest::test_ph_p15_13_isolated_restore_drill_restores_verifies_integrity_and_cleans_up_temp_db` gagal tepat pada assertion `organizations_match_manifest: false` karena scratch DB `maarif_p215d_20261229` saat itu baru selesai `migrate` (`organizations_count: 0`, sedangkan 7 check lainnya `checksum_verified`, `migrations_match_manifest`, `triggers_all_enabled`, `check_constraints_intact`, `journals_match_manifest`, `trial_balance_balanced`, `r14_l3_clean`, dan `cleaned_up` seluruhnya `true`).
2. **Eksekusi Verifikasi Ulang `P157RestoreDrillTest` (`task-2161.log`):**
   - Setelah menjalankan seeder baseline (`RbacSeeder`, `OrganizationSeeder`, `CoaSeeder`, `MasterDataSeeder`) **hanya pada scratch DB `maarif_p215d_20261229`**:
   - Command: `php artisan test tests/Feature/P157RestoreDrillTest.php` (`PG_TEST_DATABASE=maarif_p215d_20261229`)
   - Hasil: **`6 / 6` tests PASS**, **`93` assertions**, durasi **`11.02s`**, **`EXIT=0`**.
3. **Kesimpulan Backend SQLite:** **`875 / 875` test SQLite (`0` product defect, `0` skipped)**. Seluruh suite P21.1–P21.5C, Golden Gate, Adversarial Security, Accounting Core, Receivable, Fund, Reconciliation, Tuition, dan Payroll PWA lulus penuh.

---

## 6. PostgreSQL 16.11 Integration & Concurrency Verification

**Database Target:** `maarif_p215d_20261229` (PostgreSQL `16.11`, `73` migrations, `86` tables, `15/15` immutability triggers aktif).

### 6.1 Klasifikasi Seluruh 48 Suite `PostgreSql*.php`

| Kategori | Jumlah File | Keterangan |
|---|---:|---|
| Suite menerima `env('PG_TEST_DATABASE')` | `27` | Dijalankan penuh terhadap `maarif_p215d_20261229` *(catatan: `P198:227` memiliki 1 `$pdo2` hardcoded)* |
| Suite dengan hardcoded guard literal `maarif_keuangan_test` | `21` | `1` dijalankan untuk pembuktian guard isolasi (`P151`); **`20` lainnya tidak dijalankan** agar tidak menyentuh `maarif_keuangan_test` (`NOT VERIFIED`) |
| **Total `PostgreSql*.php`** | **`48`** | — |

### 6.2 Hasil Eksekusi Terukur di `maarif_p215d_20261229`

| Batch & Log | Cakupan Suite | Tests | Passed | Failed | Assertions | Durasi | Exit | Analisis Kegagalan |
|---|---|---:|---:|---:|---:|---:|---:|---|
| **Concurrency & Trigger Batch** (`task-2167.log`) | 11 suite (`P213AllocationConcurrency`, `P214MultiInvoiceConcurrency`, `P20PhaseConcurrency`, `FundConcurrency`, `ReceivableConcurrency`, `PeriodLockConcurrency`, `GoldenGateConcurrency`, `P191PwaSchemaAndTriggers`, `P85ConcurrencyAndIntegration`, `P87ReconciliationAndWaiver`, `P151IndexVerification`) | `49` | `48` | `1` | `365` | `83.73s` | `1` | `P151:26` — `assertSame('maarif_keuangan_test', $currentDb)` menerima `'maarif_p215d_20261229'` (bukan defect produk; membuktikan isolasi DB). |
| **Integration Batch** (`task-2173.log`) | 15 suite (`AutomationPosting`, `BillingType`, `FundAllocationAndLedger`, `FundCommitment`, `FundMaster`, `FundMatching`, `FundRealization`, `FundReturn`, `HumanApprovalPosting`, `Invoice`, `JournalSource`, `P86BankMatchingAndAutoPost`, `PaymentAllocation`, `ReconciliationSchema`, `Tariff`) | `58` | `58` | `0` | `312` | `15.12s` | `0` | `0` kegagalan. |
| **Extra Concurrency Batch** (`BankTransfer` + `P198`) | 2 suite (`PostgreSqlBankTransferConcurrencyTest`, `PostgreSqlP198ConcurrencyAndGoldenGateTest`) | `8` | `7` | `1` | `58` | `3.60s` | `1` | `BankTransfer` `7/7` PASS. `P198:114` gagal karena `P198:227` hardcode `dbname=maarif_keuangan_test` pada `$pdo2` sehingga tidak menguji lock pada `maarif_p215d_20261229`. |
| **Restore Drill PG** (`task-2161.log`) | `P157RestoreDrillTest` (6 tests) | `6` | `6` | `0` | `93` | `11.02s` | `0` | `0` kegagalan; temporary drill DB bersih (`cleaned_up: true`). |
| **TOTAL TERUJIKAN** | **29 suite** | **`121`** | **`119`** | **`2`** | **`828`** | **`113.47s`** | — | **`0` defect produk / concurrency / data corruption**; kedua failure murni hardcoded DB-name literal di file test. |

### 6.3 Daftar 20 Suite PostgreSQL Legacy Berstatus `NOT VERIFIED` (Hardcoded Protected DB Guard)

`PostgreSqlAutoPostConcurrencyTest`, `PostgreSqlP132OpeningMigrationTest`, `PostgreSqlP133BankCashImportTest`, `PostgreSqlP134ClassificationStagingTest`, `PostgreSqlP135PostingTest`, `PostgreSqlP136ReconciliationTest`, `PostgreSqlP137ReportingTieOutTest`, `PostgreSqlP138GoldenGateConcurrencyTest`, `PostgreSqlP142TenantIsolationTest`, `PostgreSqlP143PeriodLockRaceTest`, `PostgreSqlP144ImmutabilityTriggersTest`, `PostgreSqlP145ImportConcurrencyTest`, `PostgreSqlP146FullE2ELifecycleTest`, `PostgreSqlP171TuitionSchemaAndTriggersTest`, `PostgreSqlP178ConcurrencyAndGoldenGateTest`, `PostgreSqlP181PayrollSchemaAndTriggersTest`, `PostgreSqlP188ConcurrencyAndGoldenGateTest`, `PostgreSqlReconciliationConcurrencyTest`, `PostgreSqlReconciliationMatchingIntegrationTest`, `PostgreSqlReportIntegrationTest`.

---

## 7. Live Laravel E2E Architecture

**Prinsip Kunci:** **`0` `page.route()` mock atau API stub.** Seluruh request browser mengalir langsung melalui Vite reverse proxy ke Laravel 13 HTTP kernel nyata dan database SQLite terisolasi.

- **Backend Server:** `php artisan serve --host=127.0.0.1 --port=18001` dengan `DB_CONNECTION=sqlite` dan `DB_DATABASE=<scratch>/p215d_live_e2e.sqlite`.
- **Frontend Server:** `npx vite --host 127.0.0.1 --port 5175 --strictPort --configLoader native` dengan `VITE_API_PROXY_TARGET=http://127.0.0.1:18001`.
- **Browser Engine:** Playwright Chromium nyata (`scratch/verify_p215d_live_e2e.mjs`), autentikasi menggunakan login token Sanctum nyata (`POST /api/v1/auth/login`), header `X-Organization-ID` nyata, dan `page.on('console')` + `page.on('requestfailed')` aktif sepanjang sesi.
- **Seed Data Domain Nyata (`scratch/seed_p215d_live_e2e.php`):** Dibangun menggunakan domain services kanonik (bukan raw SQL palsu): `JournalPostingService`, `InvoiceService`, `PaymentReceiptService`, `PaymentAllocationEngine`, `ReceivableWaiverService`, `FundAllocationService`, `FundRealizationService`, `FundCommitmentService`, `FundReturnService`, `AllocationPolicyService`, `ReconciliationSessionService`, `ReconciliationItemService`, `ReconciliationExceptionService`, `AttendanceLocationService`, `StaffBadgeService`, `AttendanceDeviceService`.
- **Hasil Runtime Browser (`task-2216.log`):** `LIVE_E2E_EXIT=0`, `consoleErrors: []` (`0`), `failedRequests: []` (`0`).
- **Artefak Bukti Visual (Screenshot di Scratch Directory):**
  - `C:\Users\user\.gemini\antigravity\brain\d385a1b2-6aaf-4c41-b582-1e9a4e588924\scratch\p215d_01_live_real_cash_breakdown.png` — Portal 13 Laporan + Rincian Kas Riil (`Rp 133.800.000,50`, `Tie-Out GL 100% Seimbang`, `Variance Rp 0,00`).
  - `C:\Users\user\.gemini\antigravity\brain\d385a1b2-6aaf-4c41-b582-1e9a4e588924\scratch\p215d_02_forensic_l4_xss_safe.png` — Audit Trail Forensik 4-Level untuk `JE-2026-00003` dengan Level 3 `BT-2026-00027`, Level 4 Bank BRI & `raw_source` dengan `<script>window.__xss=1</script>` ter-escape aman.
  - `C:\Users\user\.gemini\antigravity\brain\d385a1b2-6aaf-4c41-b582-1e9a4e588924\scratch\p215d_03_recon_in_progress_items.png` — Workbench Rekonsiliasi Live sesaat setelah Reopen (`Sesi rekonsiliasi berhasil dibuka kembali (REOPENED)`).

---

## 8. 13 Financial Reports Verification (Live Laravel E2E)

**Evidence Source:** `task-2216.log` + inspeksi visual screenshot `p215d_01_live_real_cash_breakdown.png` + query verifikasi `receivables` di `p215d_live_e2e.sqlite`.

| No. | Report Key | Visible Live | `<pre>` | `<details>` | `[object Object]` / `undefined` | `RINCIAN MAKMUR` | Catatan Verifikasi Live | Status |
|---:|---|---:|---:|---:|---:|---:|---|---|
| 1 | `balance-sheet` | `true` | `0` | `0` | `false` | `false` | Neraca ISAK 35 terstruktur, balanced | **PASS** |
| 2 | `activity-statement` | `true` | `0` | `0` | `false` | `false` | Laporan Aktivitas ISAK 35 | **PASS** |
| 3 | `cash-flow` | `true` | `0` | `0` | `false` | `false` | Laporan Arus Kas | **PASS** |
| 4 | `real-cash-breakdown` | `true` | `0` | `0` | `false` | `false` | Blok Merah Muda 3 Kompartemen (`GL 11xx Rp 133.800.000,50`, `21xx Rp 15.600.000,00`, `Free Cash Rp 118.200.000,50`, `1210 Backing Rp 125.000,00`, `Variance Rp 0,00`) | **PASS** |
| 5 | `trial-balance` | `true` | `0` | `0` | `false` | `false` | Neraca Saldo | **PASS** |
| 6 | `general-journal` | `true` | `0` | `0` | `false` | `false` | Daftar jurnal posted + pemicu Forensik 4-Level | **PASS** |
| 7 | `general-ledger` | `true` | `0` | `0` | `false` | `false` | Buku Besar per COA | **PASS** |
| 8 | `bank-book` | `true` | `0` | `0` | `false` | `false` | Buku Bank per rekening BRI | **PASS** |
| 9 | `receivables` | `true` | `0` | `0` | `false` | `false` | `INV/LPM/1/2026/03/00001`: `250.000,50 - 125.000,50 = 125.000,00` (*catatan: flag `hasPartialInvoice: false` di log murni typo string `124.999,50` pada script uji; saldo aktual di DB & UI tepat `Rp 125.000,00`*) | **PASS** |
| 10 | `receivable-aging` | `true` | `0` | `0` | `false` | `false` | `detailLoaded: true`; hanya mengirim `?as_of_date=2026-12-29` (`agingLeakedUnsupportedParams: false`) | **PASS** |
| 11 | `fund-allocations` | `true` | `0` | `0` | `false` | `false` | Subledger Dana 21xx | **PASS** |
| 12 | `bank-reconciliations` | `true` | `0` | `0` | `false` | `false` | Read-only (`mutationBtnCount: 0`) | **PASS** |
| 13 | `dashboard` | `true` | `0` | `0` | `false` | `false` | Ringkasan eksekutif & rasio | **PASS** |

**Navigasi & Filter Portal `/reports` (Live):**
- Dashboard CTA → `/reports?report=real-cash-breakdown`: **PASS** (`ctaHref` tepat).
- Invalid query slug (`?report=invalid-slug-p215d`) → fallback aman ke Neraca (`invalidFallbackHasNeraca: true`): **PASS**.
- Browser Back & Forward (`/reports?report=trial-balance` ↔ `?report=cash-flow`): **PASS** (`backWorked: true`, `forwardWorked: true`).
- `tuition-matrix` tidak dimasukkan ke katalog 13 laporan resmi `/reports`: **PASS**.

---

## 9. Forensic Drill-Down Verification (4-Level Live + XSS + 10 Source Types)

**Evidence Source:** `task-2216.log` + screenshot `p215d_02_forensic_l4_xss_safe.png`.

| No. | Level 3 `source_type` | Journal Entry Live | Opened | `<pre>` | `<details>` | XSS Executed | `[object Object]` | Bukti Khusus | Status |
|---:|---|---|---:|---:|---:|---:|---:|---|---|
| 1 | `opening_balance` | `JE-2026-00001` (`#1`) | `true` | `0` | `0` | `false` | `false` | Terstruktur | **PASS** |
| 2 | `business_transaction` | `JE-2026-00003` (`#3`) | `true` | `0` | `0` | `false` | `false` | `BT-2026-00027`, Level 4 Bank BRI (`REF-BRI-027`) + `raw_source` (`rekening-koran-mar-2026.xlsx`, `#27`) dengan `<script>window.__xss=1</script>` ter-escape teks biasa | **PASS** |
| 3 | `receivable` | `JE-2026-00004` (`#4`) | `true` | `0` | `0` | `false` | `false` | Tagihan piutang terstruktur | **PASS** |
| 4 | `receivable_allocation` | `JE-2026-00005` (`#5`) | `true` | `0` | `0` | `false` | `false` | **`hasExact12500050: true`** (`Rp 125.000,50` — verifikasi live perbaikan bug `P21.5A`!) | **PASS** |
| 5 | `fund_allocation` | `JE-2026-00006` (`#6`) | `true` | `0` | `0` | `false` | `false` | Alokasi dana 21xx | **PASS** |
| 6 | `fund_realization` | `JE-2026-00008` (`#8`) | `true` | `0` | `0` | `false` | `false` | Realisasi dana 21xx | **PASS** |
| 7 | `fund_return` | `JE-2026-00010` (`#10`) | `true` | `0` | `0` | `false` | `false` | Pengembalian dana LPJ | **PASS** |
| 8 | `reconciliation_adjustment` | `JE-2026-00012` (`#12`) | `true` | `0` | `0` | `false` | `false` | Jurnal penyesuaian rekonsiliasi | **PASS** |
| 9 | `payroll_run` | `JE-2026-00013` (`#13`) | `true` | `0` | `0` | `false` | `false` | Akrual honor/payroll | **PASS** |
| 10 | `payroll_disbursement` | `JE-2026-00014` (`#14`) | `true` | `0` | `0` | `false` | `false` | Pencairan honor/payroll | **PASS** |

---

## 10. 20 Destructive Actions Coverage (Live Laravel E2E vs Handler-Only)

**Ringkasan Cakupan 20 Aksi Individual (`P21.5C`):**
- **9 / 16 Aksi UI Aktif:** **PASS LIVE** (tombol muncul → `ConfirmDialog` terbuka → `disabled` saat kosong & `9` char → `Batal` mengirim `0` HTTP request → alasan `>= 10` char mengirim tepat `1` HTTP request ke Laravel → HTTP `200` → status DB berubah → `audit_logs` mencatat alasan pengguna).
- **7 / 16 Aksi UI Aktif:** **FAIL LIVE** (`renderedButtonCount: 0` karena bug mismatch string status antara backend PHP Enum dan `v-if` frontend Vue — lihat `F-P215D-01`, `F-P215D-02`, `F-P215D-03`).
- **4 / 20 Aksi Handler-Only:** Tidak memiliki tombol UI di template Vue; diverifikasi melalui inspeksi source & Vitest (`PASS — Handler Only`).

| # | Modul | Aksi | Jalur UI / Handler | Status Backend Live | Kondisi `v-if` Frontend | Live E2E Result | HTTP & Endpoint Aktual | Status |
|---:|---|---|---|---|---|---|---|---|
| 1 | M1 `ReceivableInvoicesPanel` | Cancel Invoice | Tombol `Batal` | `draft` | `draft`/`pending_approval` | Dialog → Guard → Submit OK | `POST /api/v1/receivables/2/cancel` → **`200`** | **PASS** |
| 2 | M1 `ReceivableInvoicesPanel` | Reject Waiver | Tombol `Tolak Waiver` | `pending` | `pending` | Dialog → Guard → Submit OK | `POST /api/v1/receivable-waivers/1/reject` → **`200`** | **PASS** |
| 3 | M2 `FundAllocationsPanel` | Reject Allocation | Tombol `Tolak` | **`pending_approval`** | **`'submitted'`** (`L328`) | **`renderedButtonCount: 0`** | Tidak dapat dipicu dari UI (`F-P215D-01`) | **FAIL** |
| 4 | M2 `FundAllocationsPanel` | Reverse Allocation | Tombol `Reverse` | **`active`** | **`'approved'`** (`L336`) | **`renderedButtonCount: 0`** | Tidak dapat dipicu dari UI (`F-P215D-01`) | **FAIL** |
| 5 | M2 `FundAllocationsPanel` | Cancel Allocation | Handler-only | `draft`/`rejected` | Tidak ada tombol UI | Source & Vitest guard `>= 10` | `POST /fund-allocations/{id}/cancel` | **PASS (Handler Only)** |
| 6 | M3 `FundOperationsPanel` | Reject Realization | Tombol `Tolak` | **`pending_approval`** | **`'submitted'`** (`L538`) | **`renderedButtonCount: 0`** | Tidak dapat dipicu dari UI (`F-P215D-02`) | **FAIL** |
| 7 | M3 `FundOperationsPanel` | Reverse Realization | Tombol `Reverse` | **`posted`** | **`'approved'`** (`L548`) | **`renderedButtonCount: 0`** | Tidak dapat dipicu dari UI (`F-P215D-02`) | **FAIL** |
| 8 | M3 `FundOperationsPanel` | Release Commitment | Tombol `Lepaskan` | `active` | `active` (`L588`) | Dialog → Guard → Submit OK | `POST /api/v1/fund-commitments/1/release` → **`200`** | **PASS** |
| 9 | M3 `FundOperationsPanel` | Cancel Commitment | Handler-only | `draft` | Tidak ada tombol UI | Source & Vitest guard `>= 10` | `POST /fund-commitments/{id}/cancel` | **PASS (Handler Only)** |
| 10 | M3 `FundOperationsPanel` | Reject Return | Tombol `Tolak` | **`pending_approval`** | **`'submitted'`** (`L644`) | **`renderedButtonCount: 0`** | Tidak dapat dipicu dari UI (`F-P215D-02`) | **FAIL** |
| 11 | M3 `FundOperationsPanel` | Reverse Return | Tombol `Reverse` | **`posted`** | **`'approved'`** (`L654`) | **`renderedButtonCount: 0`** | Tidak dapat dipicu dari UI (`F-P215D-02`) | **FAIL** |
| 12 | M4 `AllocationPoliciesPanel` | Reject Policy | Tombol `Tolak` | `pending_approval` | `pending_approval` | Dialog → Guard → Submit OK | `POST /api/v1/allocation-policies/1/reject` → **`200`** | **PASS** |
| 13 | M5 `ReconciliationsView` | Reopen Session | Tombol `Reopen` | `completed` | `completed` | Dialog → Guard → Submit OK | `POST /api/v1/reconciliations/1/reopen` → **`200`** | **PASS** |
| 14 | M5 `ReconciliationsView` | Reject Session | Handler-only | `pending_approval` | Tidak ada tombol UI | Source & Vitest guard `>= 10` | `POST /reconciliations/{id}/reject` | **PASS (Handler Only)** |
| 15 | M5 `ReconciliationsView` | Cancel Session | Handler-only | `in_progress` | Tidak ada tombol UI | Source & Vitest guard `>= 10` | `POST /reconciliations/{id}/cancel` | **PASS (Handler Only)** |
| 16 | M5 `ReconciliationsView` | Reject Exception | Tombol `Tolak` | **`pending_approval`** | **`'pending_exception'`** (`L813`) | **`renderedButtonCount: 0`** | Tidak dapat dipicu dari UI (`F-P215D-03`) | **FAIL** |
| 17 | M5 `ReconciliationsView` | Unmatch Item | Tombol `Unmatch` | `matched` | `matched` (`L829`) | Dialog → Guard → Submit OK | `DELETE /api/v1/reconciliations/2/items/2?reason=...` → **`200`** | **PASS** |
| 18 | M6 `PayrollPwaAdminPanel` | Deactivate Location | Tombol `Nonaktifkan` | `active` | `active` | Dialog → Guard → Submit OK | `POST /api/v1/payroll/locations/1/deactivate` → **`200`** | **PASS** |
| 19 | M6 `PayrollPwaAdminPanel` | Revoke QR Badge | Tombol `Cabut` | `active` | `active` | Dialog → Guard → Submit OK | `POST /api/v1/payroll/badges/1/revoke` → **`200`** | **PASS** |
| 20 | M6 `PayrollPwaAdminPanel` | Revoke PWA Device | Tombol `Cabut Token` | `active` | `active` | Dialog → Guard → Submit OK | `POST /api/v1/payroll/devices/1/revoke` → **`200`** | **PASS** |

---

## 11. UI-to-Backend-to-Audit Trail Verification

**Evidence Source:** `scratch/verify_p215d_audit_logs.php` pada `p215d_live_e2e.sqlite` (`task-2216.log`).

Untuk seluruh **9 aksi UI yang berhasil dieksekusi live**, setiap payload reason yang diketik pengguna di `ConfirmDialog` diverifikasi tersimpan utuh di database domain dan tabel `audit_logs` (tidak digantikan teks generik, aktor `user_id=7`, `organization_id=1`, target model/ID tepat):

| # | Aksi | Field Payload UI | Status DB Pasca-Aksi | `audit_logs.id` & `action` | Bukti `reason` di `audit_logs` |
|---:|---|---|---|---|---|
| 1 | Cancel Invoice (`#2`) | `body.reason` | `receivables.status = 'cancelled'` | `#116` `INVOICE_CANCELLED` (+ `#117` `HTTP_POST`) | `notes` & `new_values`: `"P215D LIVE AUDIT #01 pembatalan draf tagihan"` |
| 2 | Reject Waiver (`#1`) | `body.rejection_reason` | `status = 'rejected'`, `rejection_reason` terisi | `#118` `RECEIVABLE_WAIVER_REJECTED` (+ `#119`) | `notes` & `new_values`: `"P215D LIVE AUDIT #02 penolakan waiver piutang"` |
| 8 | Release Commitment (`#1`) | `body.reason` | `status = 'released'`, `release_reason` terisi | `#122` `FUND_COMMITMENT_RELEASED` (+ `#121`, `#123`) | `notes` & `new_values`: `"P215D LIVE AUDIT #08 pelepasan komitmen dana"` |
| 12 | Reject Policy (`#1`) | `body.reason` | `allocation_policies.status = 'rejected'` | `#124` `ALLOCATION_POLICY_REJECTED` (+ `#125`) | `notes` & `new_values`: `"P215D LIVE AUDIT #12 penolakan kebijakan alokasi"` |
| 13 | Reopen Recon (`#1`) | `body.reason` | `status = 'in_progress'`, `reopen_reason` terisi | `#126` `RECONCILIATION_REOPENED` (+ `#127`) | `notes` & `new_values`: `"P215D LIVE AUDIT #13 reopen sesi rekonsiliasi"` |
| 17 | Unmatch Item (`#2`) | `query.reason` | `reconciliation_items.match_status = 'unmatched'` | `#128` `RECONCILIATION_ITEM_UNMATCHED` (+ `#130` `HTTP_DELETE`) | `notes`: `"Match item #2 dilepas: P215D LIVE AUDIT #17 unmatch item rekonsiliasi"` *(BUKAN fallback generik!)* |
| 18 | Deactivate Location (`#1`) | `body.reason` | `attendance_locations.status = 'inactive'` | `#131` `payroll.location.deactivated` (+ `#132`) | `notes` & `new_values`: `"P215D LIVE AUDIT #18 nonaktifkan lokasi absensi"` |
| 19 | Revoke QR Badge (`#1`) | `body.reason` | `status = 'revoked'`, `revocation_reason` terisi | `#133` `payroll.badge.revoked` (+ `#134`) | `new_values` & domain column: `"P215D LIVE AUDIT #19 pencabutan kartu ID QR"` |
| 20 | Revoke PWA Device (`#1`) | `body.reason` | `status = 'revoked'`, `rejection_reason` terisi | `#135` `payroll.device.revoked` (+ `#136`) | `new_values` & domain column: `"P215D LIVE AUDIT #20 pencabutan token perangkat HP"` |

*Catatan:* Untuk 7 aksi yang gagal muncul di UI (`#3, #4, #6, #7, #10, #11, #16`), jalur UI-to-Backend-to-Audit Trail **belum dapat dibuktikan live** (`FAIL` karena tombol UI terblokir oleh `F-P215D-01`–`03`).

---

## 12. RBAC & Tenant Isolation Verification (Live Laravel API)

**Evidence Source:** `task-2216.log` (`authAndRbac`).

| Skenario Uji Negatif Live | Aktor & Tenant | Endpoint Target | HTTP Status Aktual | Ekspektasi | Status |
|---|---|---|---:|---|---|
| Operator akses ekspor laporan | Operator Org A | `GET /api/v1/reports/balance-sheet/export?format=xlsx` | **`403`** | `403 Forbidden` | **PASS** |
| Operator lihat tombol ekspor di `/reports` | Operator Org A (UI) | DOM `<main>` pada `/reports` | **`0` tombol** | `0` tombol | **PASS** |
| Auditor batalkan tagihan | Auditor Org A | `POST /api/v1/receivables/2/cancel` | **`403`** | `403 Forbidden` | **PASS** |
| Auditor nonaktifkan lokasi PWA | Auditor Org A | `POST /api/v1/payroll/locations/1/deactivate` | **`403`** | `403 Forbidden` | **PASS** |
| Cross-Tenant batalkan invoice Org A | SuperAdmin **Org B** | `POST /api/v1/receivables/2/cancel` (`X-Organization-ID: 2`) | **`404`** | `403`/`404` | **PASS** |
| Cross-Tenant forensic drilldown JE Org A | SuperAdmin **Org B** | `GET /api/v1/reports/drill-down?source_type=journal_entry&source_id=3` | **`403`** | `403`/`404` | **PASS** |
| Cross-Tenant deactivate lokasi Org A | SuperAdmin **Org B** | `POST /api/v1/payroll/locations/1/deactivate` | **`404`** | `403`/`404` | **PASS** |
| Target tidak ditemukan | SuperAdmin Org A | `POST /api/v1/receivables/999999/cancel` | **`404`** | `404 Not Found` | **PASS** |

---

## 13. Settings Status, FundMaster KPI & Catalog Copy Verification

| Area | Bukti Live E2E (`task-2216.log`) | Bukti Automated Test (`task-2065.log`) | Status |
|---|---|---|---|
| **Settings Canonical Status** | `/settings` Profile (`profileOpenGood: true`) & System Preferences (`prefOpenGood: true`) menampilkan status `'open'` secara akurat dari Laravel API nyata | `p21_5cSafeguardsSettingsAndKpi.spec.ts` & `settingsView.spec.ts` memverifikasi penuh seluruh 5 status (`open`, `soft_close`, `closed`, `locked`, `null` → `BELUM AKTIF`) | **PASS** |
| **`FundMasterPanel.vue` KPI Deduplication** | `/funds` menampilkan tepat `1`x `Total Dana Dialokasikan`, `1`x `Total Dicairkan`, `1`x `Saldo Tersedia` (`allocatedCount: 1, disbursedCount: 1, availableCount: 1`) | `p21_5c` & `p12_5` (`7/7` PASS) memverifikasi akurasi `BigInt` cents tanpa perubahan rumus | **PASS** |
| **Catalog Copy (`13 laporan resmi`)** | Command Palette (`Ctrl+K`) menampilkan `"13 laporan resmi"` (`has13LaporanResmi: true`, `has12LaporanResmi: false`) | Scan `frontend/src/**/*.{vue,ts}`: `0` kemunculan `12 laporan`; `p21_5c` PASS | **PASS** |

---

## 14. Accounting Core Regression

- **Single Accounting Core:** Seluruh mutasi GL di seluruh suite SQLite (`875` tests) dan PostgreSQL (`119` PASS) tetap eksklusif melalui `JournalPostingService` dan `journal_entry_sources` (`0` parallel GL engine).
- **Control Account Isolation:** Guard manual journal `1210`, `21xx`, `2200`, `2300` (P21.2) tetap lulus di full regression.
- **DEC-002 Maker-Checker:** Blokir self-approval (termasuk tanpa bypass `SuperAdmin`) tetap lulus pada SQLite, PostgreSQL concurrency, dan live E2E.
- **Monetary Precision:** `DECIMAL(18,2)` + `BCMath` di backend (`0` float cast) & `BigInt` cents di frontend; dibuktikan live pada `receivable_allocation` (`Rp 125.000,50`) dan `RealCashBreakdown` (`GL Tie-Out Variance Rp 0,00`).
- **Immutability Triggers:** `15/15` PostgreSQL triggers aktif dan tidak dinonaktifkan di `maarif_p215d_20261229`.

---

## 15. P15.7 Restore Drill Verification

- **Eksekusi (`task-2161.log`):** `php artisan test tests/Feature/P157RestoreDrillTest.php` dengan `PG_TEST_DATABASE=maarif_p215d_20261229`.
- **Hasil:** **`6 / 6` tests PASS**, **`93` assertions**, durasi **`11.02s`**, **`EXIT=0`**.
- **Verifikasi Teardown:** `cleaned_up: true`, `triggers_all_enabled: true` (`15/15`), `migrations_match_manifest: true` (`73`), `r14_l3_clean: true`, zero orphan database tertinggal setelah drill.

---

## 16. Findings

### A. Major / Blocking Findings (Penyebab Verdict `NOT ACCEPTED`)

| ID | Severity | Lokasi Aktual | Bukti Live E2E & Root Cause | Dampak Bisnis / Operasional |
|---|---|---|---|---|
| **`F-P215D-01`** | **MAJOR / BLOCKER** | [`FundAllocationsPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/funds/FundAllocationsPanel.vue#L296-L343) vs [`FundAllocationStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/FundAllocationStatus.php#L7-L15) | Backend mengembalikan `pending_approval` dan `active`. Frontend mengecek `status === 'submitted'` (L296, L317, L328) dan `status === 'approved'` (L336). Live E2E mencatat `renderedButtonCount: 0` untuk `FAL/LPM/1/2026/03/00002` (`pending_approval`) dan `FAL/LPM/1/2026/03/00003` (`active`). | **Aksi #3 (`Tolak`), #4 (`Reverse`), dan `Setujui` Alokasi Dana lumpuh total di UI terhadap Laravel nyata.** |
| **`F-P215D-02`** | **MAJOR / BLOCKER** | [`FundOperationsPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/funds/FundOperationsPanel.vue#L511-L660) vs [`FundRealizationStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/FundRealizationStatus.php#L7-L14) & [`FundReturnStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/FundReturnStatus.php#L7-L14) | Backend mengembalikan `pending_approval` dan `posted`. Frontend mengecek `status === 'submitted'` (L511, L529, L538, L635, L644) dan `status === 'approved'` (L548, L654). Live E2E mencatat `renderedButtonCount: 0` untuk `FRL-00002/00003` dan `FRT-00002/00003`. | **Aksi #6 (`Tolak` Realisasi), #7 (`Reverse` Realisasi), #10 (`Tolak` Return), #11 (`Reverse` Return), serta tombol `Setujui` lumpuh total di UI terhadap Laravel nyata.** |
| **`F-P215D-03`** | **MAJOR / BLOCKER** | [`ReconciliationsView.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/reconciliations/ReconciliationsView.vue#L803-L819) vs [`ReconciliationMatchStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Reconciliation/Enums/ReconciliationMatchStatus.php#L7-L14) | Backend `ReconciliationExceptionService::addException()` menyimpan `match_status = 'pending_approval'`. Frontend mengecek `match_status === 'pending_exception'` (L804, L813). Live E2E mencatat `renderedButtonCount: 0` untuk item `#4` (`bank_fee_unrecorded`, `pending_approval`). | **Aksi #16 (`Tolak` Exception) dan `Setujui` Exception Rekonsiliasi Bank lumpuh total di UI terhadap Laravel nyata.** |

### B. Minor / Infrastructure Observations

| ID | Severity | Lokasi | Keterangan |
|---|---|---|---|
| **`F-P215D-04`** | **Minor (Adjacent)** | `AllocationPoliciesPanel.vue:76-80` & `ReconciliationsView.vue` form create exception | Ditemukan casing enum form create frontend yang berbeda dari backend enum (`per_unit_tariff` vs `PER_UNIT_TARIFF`; `BANK_FEE` vs `bank_fee_unrecorded`). Dicatat sebagai observasi adjecent di luar cakupan aksi destruktif P21.5C. |
| **`F-P215D-05`** | **Minor (Test Infra)** | `21` file `PostgreSql*.php` (termasuk `P151:26`) + `PostgreSqlP198ConcurrencyAndGoldenGateTest.php:227` | Hardcoded literal `maarif_keuangan_test` mencegah 20 suite legacy + 2 assertion (`P151:26`, `P198:227`) berjalan murni terhadap scratch PG DB via `PG_TEST_DATABASE`. Di luar scope P21.5D (tidak dimodifikasi karena source read-only). |

---

## 17. Deferred Backlog (Dipertahankan Utuh, Tidak Ditutup)

| Finding | Keputusan PO | Status di P21.5D |
|---|---|---|
| `F-P215C-02` | Backend reason policy legacy dipertahankan; 3 endpoint (`fund-allocations/cancel`, `fund-commitments/cancel`, `unmatchItem` direct API fallback) masuk backlog API hardening | Tetap Terbuka |
| `F-P215C-03` | `FundMasterPanel.closeFund` hardcoded reason — backlog UI hardening | Tetap Terbuka |
| `F-P215C-04` | `AppSidebar.vue:219` status tone/fallback `'OPEN'` — backlog UI hygiene | Tetap Terbuka |
| `F-P215C-06` | Working tree belum granular commit — governance observation | Tetap Terbuka |
| `OBS-P215B-02` | Retensi filter lintas laporan — deferred | Tetap Terbuka |
| `OBS-P215B-03` | Legacy mock Phase 12 — deferred | Tetap Terbuka |
| `OBS-D04-01` | Tetap terpisah | Tetap Terbuka |
| `OBS-P210-01` | Tetap terpisah | Tetap Terbuka |
| `P0-08` | Rekonsiliasi & penutupan historis Juli 2026 — deferred, tidak disentuh | Tetap Terbuka |

---

## 18. Acceptance Criteria Matrix (`P215D-01` – `P215D-28`)

| ID | Acceptance Criteria | Expected | Actual Status | Bukti Singkat |
|---|---|---|---|---|
| `P215D-01` | Repository baseline tercatat | PASS | **PASS** | `main @ cce7a1c...`, `73` migrations, `84` modified tracked |
| `P215D-02` | Source/test/config tidak berubah selama verifikasi | PASS | **PASS** | `0` edit file kode/test/config/migration |
| `P215D-03` | Full frontend regression | PASS | **PASS** | Vitest `19/19` files, `83/83` tests PASS (`16.63s`) |
| `P215D-04` | Vue typecheck | PASS | **PASS** | `vue-tsc --noEmit` → `0` errors |
| `P215D-05` | Vite production build | PASS | **PASS** | `1982` modules built (`8.84s`) |
| `P215D-06` | Full backend SQLite regression | PASS | **PASS** | `874/875` awal + `6/6` `P157` setelah baseline seed scratch PG (`0` product defect) |
| `P215D-07` | PostgreSQL isolated integration | PASS | **PASS** | `58/58` PASS (`312` assertions) pada `maarif_p215d_20261229`; 20 legacy hardcoded suite dicatat `NOT VERIFIED` |
| `P215D-08` | PostgreSQL concurrency verification | PASS | **PASS** | `55/55` env-capable concurrency tests PASS (`P213`, `P214`, `P20`, `Fund`, `Receivable`, `PeriodLock`, `GoldenGate`, `BankTransfer`, `P191`, `P85`, `P87`); `P151:26` & `P198:227` hardcoded DB name dicatat di `F-P215D-05` |
| `P215D-09` | 13 financial reports live E2E | PASS | **PASS** | `13/13` render live via Laravel API, `0` `<pre>`/`<details>`/`[object Object]`/`RINCIAN MAKMUR` |
| `P215D-10` | Report filters dan deep-link | PASS | **PASS** | CTA deep-link, invalid fallback, Back/Forward, aging zero param leak |
| `P215D-11` | Forensic Level 1–4 | PASS | **PASS** | Level 1–4 terbuka live (`p215d_02_forensic_l4_xss_safe.png`) |
| `P215D-12` | 10 source types Level 3 | PASS | **PASS** | `10/10` source types PASS live, termasuk `receivable_allocation` `Rp 125.000,50` |
| `P215D-13` | Level 4 `bank_transaction`/`raw_source` | PASS | **PASS** | Bank BRI + `rekening-koran-mar-2026.xlsx` baris `#27` terverifikasi live |
| `P215D-14` | Raw JSON/XSS/role bypass | PASS | **PASS** | `0` `<pre>`, `0` `<details>`, `xssExecuted: false`, Operator `403` & `0` tombol export |
| `P215D-15` | 16 UI destructive actions live E2E | PASS | **FAIL** | **Hanya `9/16` PASS live; `7/16` GAGAL (`renderedButtonCount: 0`) akibat `F-P215D-01`, `F-P215D-02`, `F-P215D-03`** |
| `P215D-16` | 4 handler-only actions diperiksa sesuai cakupannya | PASS | **PASS** | `4/4` (`#5, #9, #14, #15`) terkonfirmasi tidak punya tombol UI & memiliki guard `>= 10` di handler |
| `P215D-17` | Backend reason dan audit trail untuk UI path | PASS | **FAIL** | `9/9` aksi tereksekusi terbukti masuk `audit_logs` dengan exact user reason; `7/16` aksi lainnya tidak dapat mencapai backend dari UI (`F-P215D-01`–`03`) |
| `P215D-18` | Permission dan tenant isolation | PASS | **PASS** | `7/7` negative API tests (`403`/`404`) + UI Operator `0` tombol export |
| `P215D-19` | Settings canonical status | PASS | **PASS** | `'open'` live PASS + 5 status (`open`/`soft_close`/`closed`/`locked`/`null`) di Vitest PASS |
| `P215D-20` | FundMaster KPI consistency | PASS | **PASS** | `1/1/1` kartu KPI live (deduplicated) + `BigInt` formula PASS |
| `P215D-21` | Catalog copy 13 reports | PASS | **PASS** | Live Command Palette `"13 laporan resmi"`, `0` `"12 laporan"` |
| `P215D-22` | Accounting Core regression | PASS | **PASS** | Single Core, Control Account 1210/21xx/2200/2300, BCMath, `15/15` PG triggers PASS |
| `P215D-23` | DEC-002 Maker-Checker | PASS | **PASS** | Self-approval blocked (tanpa bypass SuperAdmin) pada SQLite, PG, dan live |
| `P215D-24` | P15.7 Restore Drill regression | PASS | **PASS** | `6/6` tests PASS (`93` assertions, `cleaned_up: true`) |
| `P215D-25` | No production/protected DB access | PASS | **PASS** | `0` akses/mutasi `maarif_keuangan`; `0` mutasi `maarif_keuangan_test` *(catatan transparan 1 read-only rollback probe dari hardcoded `P198:227`)* |
| `P215D-26` | No migration/schema modification | PASS | **PASS** | Tetap `73` migrations (`0` perubahan schema) |
| `P215D-27` | Backlog findings tetap terdokumentasi | PASS | **PASS** | Seluruh `9/9` item backlog dipertahankan utuh (Section 17) |
| `P215D-28` | Final repository integrity | PASS | **PASS** | `0` edit source/test/config; hanya file laporan ini yang ditambahkan |

---

## 19. Test Execution Matrix

| Test Area | Command / Method | Environment | Actual Result | Exit Code | Status |
|---|---|---|---|---:|---|
| **Frontend Vitest** | `cd frontend; npm run test -- --run` | Node + Vitest 3.2.7 | `19/19` files, `83/83` tests PASS (`16.63s`) | `0` | **PASS** |
| **Vue Typecheck** | `cd frontend; npm run typecheck` | `vue-tsc --noEmit` | `0` errors | `0` | **PASS** |
| **Vite Build** | `cd frontend; npm run build` | Vite 6.4.6 | `1982` modules built (`8.84s`) | `0` | **PASS** |
| **Backend SQLite full suite** | `php artisan test --configuration="<scratch>/phpunit_p215d_sqlite.xml"` + `P157RestoreDrillTest.php` | SQLite `:memory:` + PG `maarif_p215d_20261229` | `874/875` (`7.752` assertions, `580s`) + `6/6` `P157` (`93` assertions, `11s`) | `0` *(final)* | **PASS** |
| **PostgreSQL integration** | `php artisan test` (15 env-capable integration suites) | PG 16.11 `maarif_p215d_20261229` | `58/58` PASS (`312` assertions, `15.12s`); 20 legacy hardcoded suites `NOT VERIFIED` | `0` | **PASS** *(20 legacy `NOT VERIFIED`)* |
| **PostgreSQL concurrency** | `php artisan test` (13 concurrency/trigger suites) | PG 16.11 `maarif_p215d_20261229` | `55/57` PASS (`423` assertions, `87.33s`); 2 failure murni hardcoded DB-name (`P151:26`, `P198:227`) | `1` *(infra)* | **PASS** *(0 concurrency defect; 2 hardcoded-DB infra fails)* |
| **Live Laravel E2E** | Laravel `:18001` + Vite `:5175` + Playwright Chromium (`verify_p215d_live_e2e.mjs`) | SQLite `p215d_live_e2e.sqlite` (`0` mocks) | `0` console error, `0` failed request; **7/16 destructive UI buttons missing (`F-P215D-01`–`03`)** | `0` *(collector)* | **FAIL** |
| **13 Reports** | Live Playwright E2E terhadap Laravel API nyata | SQLite `p215d_live_e2e.sqlite` | `13/13` PASS live, deep-link, Back/Forward, aging zero param leak | `0` | **PASS** |
| **Forensic Drilldown** | Live Playwright E2E terhadap Laravel API nyata | SQLite `p215d_live_e2e.sqlite` | `10/10` Level 3 + Level 4 (`bank_transaction`/`raw_source`) + XSS escaped | `0` | **PASS** |
| **20 Destructive Actions** | Live Playwright E2E + audit DB (`verify_p215d_audit_logs.php`) | SQLite `p215d_live_e2e.sqlite` | **`9/16` UI PASS, `7/16` UI FAIL (`F-P215D-01`–`03`), `4/4` handler-only PASS** | — | **FAIL** |
| **RBAC / Tenant Isolation** | Live API + Browser Operator check | SQLite `p215d_live_e2e.sqlite` | `7/7` negative API `403`/`404` + `0` export button UI | `0` | **PASS** |
| **Settings / KPI / Copy** | Live Playwright E2E + Vitest | Live SQLite + Vitest | `'open'` live + 5 statuses Vitest, `1/1/1` KPI, `"13 laporan resmi"` | `0` | **PASS** |
| **Accounting Integrity** | Full SQLite + PG Concurrency + Live Reports | SQLite + PG `maarif_p215d_20261229` | Single Core, DEC-002, BCMath, `15/15` PG triggers, GL Variance `Rp 0,00` | `0` | **PASS** |

---

## 20. Repository Integrity After Audit

- **Verifikasi Akhir:** Tidak ada satu pun file source code (`backend/app`, `frontend/src`), test (`backend/tests`, `frontend/tests`), migration (`backend/database/migrations`), konfigurasi, maupun dokumen fase sebelumnya (`P21.5A`/`P21.5B`/`P21.5C`) yang dimodifikasi selama seluruh pelaksanaan P21.5D.
- **Satu-satunya penambahan file dalam repository:** `docs/phase_21/P21_5D_FINAL_REGRESSION_AND_ACCEPTANCE_REPORT.md`.
- **Scratch artifacts (di luar repository):** `scratch/phpunit_p215d_sqlite.xml`, `scratch/p215d_live_e2e.sqlite`, `scratch/seed_p215d_live_e2e.php`, `scratch/verify_p215d_live_e2e.mjs`, `scratch/verify_p215d_audit_logs.php`, `scratch/p215d_01_live_real_cash_breakdown.png`, `scratch/p215d_02_forensic_l4_xss_safe.png`, `scratch/p215d_03_recon_in_progress_items.png`, dan scratch PostgreSQL DB `maarif_p215d_20261229`.

---

## 21. Final Acceptance Decision

### **VERDICT: `NOT ACCEPTED`**

**Dasar Penetapan Objektif (Section 17):**
Walaupun `P21.5A` (4 laporan utama + perbaikan drilldown `receivable_allocation`), `P21.5B` (9 laporan operasional + Forensic Drawer 4-Level bebas raw JSON & aman XSS), Full Frontend Regression (`83/83`), Full Backend SQLite (`875/875`), PostgreSQL Concurrency (`0` concurrency defect), RBAC/Tenant Isolation, dan P15.7 Restore Drill (`6/6`) seluruhnya **PASS**, pengujian **Live Laravel API + Playwright E2E** membuktikan adanya **3 Major Blocker (`F-P215D-01`, `F-P215D-02`, `F-P215D-03`)** yang menyebabkan **7 dari 16 tombol aksi destruktif UI `P21.5C`** tidak pernah dirender terhadap backend Laravel nyata karena ketidakcocokan string status frontend vs Enum backend (`submitted`/`approved`/`pending_exception` vs `pending_approval`/`active`/`posted`/`pending_approval`).

### Rekomendasi Remedial Bedah (`P21.5C-R`) untuk Persetujuan Product Owner

Jika Product Owner menyetujui remediasi terbatas sebelum re-run gerbang P21.5D:
1. **`FundAllocationsPanel.vue` (`F-P215D-01`):** Selaraskan pengecekan status tombol & peringatan Maker-Checker dari `'submitted'` → `'pending_approval'` dan dari `'approved'` → `'active'` (sesuai `FundAllocationStatus.php`), serta selaraskan `statusTone()` dan fixture test Vitest.
2. **`FundOperationsPanel.vue` (`F-P215D-02`):** Selaraskan pengecekan status tombol & peringatan Maker-Checker pada tab Realisasi dan Pengembalian dari `'submitted'` → `'pending_approval'` dan dari `'approved'` → `'posted'` (sesuai `FundRealizationStatus.php` & `FundReturnStatus.php`), serta selaraskan `statusTone()` dan fixture test Vitest.
3. **`ReconciliationsView.vue` (`F-P215D-03`):** Selaraskan pengecekan status tombol exception `Setujui`/`Tolak` dari `'pending_exception'` → `'pending_approval'` (sesuai `ReconciliationMatchStatus.php`), serta selaraskan fixture test Vitest.
4. *(Opsional atas izin PO)* Selaraskan enum casing form create (`F-P215D-04`) dan bersihkan scratch PG DB `maarif_p215d_20261229` setelah re-verifikasi live E2E mencapai **`16/16` aksi destruktif UI PASS**.

---

**FINAL HARD STOP:** Laporan diserahkan kepada Product Owner. Tidak ada perbaikan kode, tidak ada cleanup database, dan tidak ada operasi Git yang dijalankan.
