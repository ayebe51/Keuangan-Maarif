# LAPORAN AUDIT BASELINE & KESIAPAN — SUBFASE P14.0
## (P14.0 Read-Only Baseline Audit & Security/E2E Gap Analysis)
### Phase 14: E2E & Security Testing — Sistem Keuangan LP Ma’arif NU PCNU Cilacap

- **Project:** Sistem Keuangan LP Ma’arif NU PCNU Cilacap (`ayebe51/Keuangan-Maarif`)
- **Phase / Subphase:** Phase 14 / `P14.0` (Read-Only Baseline Audit & Planning)
- **Tanggal Audit:** `2026-12-11`
- **Repository Baseline:** Branch `main` @ `d87d162` (`docs(phase_13): publish P13.8 Golden Gate verification and Phase 13 final sign-off reports`, synced dengan `origin/main`, working tree bersih)
- **Audit Mode:** **STRICTLY READ-ONLY** terhadap source code, database, dependency, dan Git state
- **Verdict `P14.0`:** **`PASS — BASELINE TERVERIFIKASI & 8 GAP KEAMANAN/E2E TERINVENTARISASI`**

---

## 1. Executive Summary

Subfase **`P14.0`** melakukan audit read-only menyeluruh terhadap arsitektur keamanan, kontrol akses RBAC 7 role, isolasi multi-tenant, integritas database PostgreSQL 16.11 (tabel, trigger, CHECK constraints), serta cakupan pengujian otomatis backend (PHPUnit) dan frontend (Vitest + Playwright E2E) pasca-penutupan Phase 13 (`d87d162`).

Fondasi sistem telah kuat (`833/833` PHPUnit PASS, `40/40` Vitest PASS, `112` PostgreSQL CHECK constraints, `7` trigger PostgreSQL, `0` unexplained discrepancy pada Golden Migration Juli 2026). Namun, audit keamanan mendalam menemukan **8 celah nyata (`GAP-P14-01` s.d. `GAP-P14-08`)** — termasuk 4 temuan prioritas **HIGH** (eskalasi privilese `UserController`, dual-vector tenant spoofing pada `ResolveTenantMiddleware`, belum adanya trigger immutability PostgreSQL pada `journal_entries`, `journal_lines`, `audit_logs`, dan subledger AR, serta validasi dimensi `receivable_id`/`program_id` di `JournalPostingService`) — yang akan ditutup dan diverifikasi secara bertahap pada `P14.1`–`P14.8`.

---

## 2. Baseline Repository, Pengujian & Database Aktual

### 2.1 Git & Automated Test Baseline (Terverifikasi)
- **Branch & HEAD:** `main` @ `d87d162` (`main...origin/main`, clean working tree).
- **Backend PHPUnit Suite:** `833 / 833 PASS` (`5.736` assertions, `0` failures, `0` errors, `0` skipped — terverifikasi langsung pada sesi pre-commit Phase 13).
- **Backend Static Compliance:** Laravel Pint PSR-12 `passed`, zero-float audit `0` temuan pada monetary domain services, `R14/L3` (`RINCIAN MAKMUR`) `0` referensi.
- **Frontend Baseline:** `11` Vitest files (`40/40 PASS`), `vue-tsc` `0` error, Vite production build `PASS`, `RYUX scan` `0 fail / 0 warn`.
- **Playwright E2E Baseline:** `1` file (`frontend/tests/e2e/phase12.e2e.spec.ts`, 8 skenario smoke/visual/RBAC Phase 12).
- **API Surface:** `34` API controllers (`231` public action methods), `3` custom HTTP middleware (`AuditMiddleware`, `ResolveTenantMiddleware`, `RequireTenantMiddleware`).

### 2.2 Live PostgreSQL 16.11 Inspection (`maarif_keuangan` & `maarif_keuangan_test`)
- **Total Tabel (`public`):** `56` tabel (`42` tabel tenant-scoped memiliki `organization_id`; `14` tabel framework/global: `cache`, `cache_locks`, `failed_jobs`, `job_batches`, `jobs`, `migrations`, `model_has_permissions`, `model_has_roles`, `organizations`, `password_reset_tokens`, `permissions`, `personal_access_tokens`, `role_has_permissions`, `sessions`).
- **Total PostgreSQL CHECK Constraints:** `112` constraints (mencakup Maker-Checker pada `fund_*`, `receivables`, `receivable_waivers`, `reconciliations`, `reconciliation_items`, `tariff_versions`).
- **PostgreSQL Triggers Aktif Saat Ini (`7` trigger pada `3` tabel):**
  - `fund_ledger_entries`: `trg_fund_ledger_entries_immutable` (`BEFORE UPDATE`, `BEFORE DELETE`)
  - `reconciliation_events`: `trg_reconciliation_events_immutable` (`BEFORE UPDATE`, `BEFORE DELETE`)
  - `reconciliation_items`: `trg_reconciliation_items_lock_on_completed` (`BEFORE INSERT`, `BEFORE UPDATE`, `BEFORE DELETE`)
- **Kebersihan Dual Database:** `maarif_keuangan` (`org_count = 1`, `LP-MAARIF-CLP`, periode aktif `2026-07` `open`) & `maarif_keuangan_test` (`org_count = 1`, bersih dari artefak uji).

---

## 3. Inventarisasi Celah Keamanan & Cakupan E2E (`GAP-P14-01` – `GAP-P14-08`)

| ID Gap | Tingkat Risiko | Kategori | Bukti Aktual pada Source Code / Live DB | Target Subfase |
| :--- | :---: | :--- | :--- | :---: |
| **`GAP-P14-01`** | **HIGH** | Privilege Escalation & Token Lifecycle (`UserController`) | `UserController::update()` dan `destroy()` (`backend/app/Http/Controllers/Api/UserController.php:121-231`) hanya memeriksa kecocokan `organization_id` dan mencegah penetapan role `SUPER_ADMIN`, tetapi **tidak memblokir** non-`SUPER_ADMIN` (`ACCOUNTING_ADMIN`) untuk mengubah password, menonaktifkan, mengubah role, atau menghapus akun target yang memiliki role `SUPER_ADMIN` pada organisasi yang sama. Selain itu, perubahan password atau deaktivasi akun (`is_active = false`) tidak mencabut Sanctum personal access tokens aktif (`$user->tokens()->delete()`). | **`P14.1`** |
| **`GAP-P14-02`** | **HIGH** | Dual-Vector Cross-Tenant Spoofing (`ResolveTenantMiddleware`) | `ResolveTenantMiddleware.php:37` menggunakan `$headerOrgId = $request->header('X-Organization-ID') ?? $request->input('organization_id')`. Jika user non-`SUPER_ADMIN` (Org A) mengirim header valid `X-Organization-ID: OrgA` **bersamaan** dengan payload/query `organization_id: OrgB`, operator `??` short-circuit pada header sehingga input body/query lintas-tenant tidak pernah memicu `CrossTenantViolationException`. | **`P14.2`** |
| **`GAP-P14-03`** | **MEDIUM** | Missing `destroy()` Handler (`OrganizationController`) | `routes/api.php:51` mendaftarkan `Route::apiResource('organizations', OrganizationController::class)` (membuka `DELETE /api/v1/organizations/{id}`), namun `OrganizationController.php` tidak mendefinisikan `destroy()`. Permintaan `DELETE` menghasilkan HTTP 500 `BadMethodCallException` alih-alih HTTP `405` (penghapusan fisik organisasi dilarang demi jejak audit). | **`P14.1`** |
| **`GAP-P14-04`** | **HIGH** | Missing DB-Level Immutability Triggers & Journal Maker-Checker Constraints (PostgreSQL 16.11) | Audit live `information_schema.triggers` dan `pg_constraint` menunjukkan: (1) `journal_entries` dan `journal_lines` hanya dilindungi Eloquent `booted()` events, **belum** memiliki PostgreSQL trigger `BEFORE UPDATE/DELETE` untuk mencegah mutasi raw SQL terhadap jurnal `posted`/`reversed`; (2) `audit_logs` **belum** memiliki Eloquent immutability guard maupun PostgreSQL trigger append-only (`AuditLogTest` saat ini hanya menguji `create`, belum menguji blokir `update`/`delete`); (3) `receivable_ledger_entries` & `credit_balance_ledger_entries` belum memiliki PostgreSQL trigger append-only; (4) `journal_entries` belum memiliki PostgreSQL CHECK constraint `chk_journal_entries_maker_checker` (`posted_by <> created_by`) & `chk_journal_entries_zero_spoofing` (`NOT (posted_by IS NOT NULL AND posted_by_rule_id IS NOT NULL)`). | **`P14.4`** |
| **`GAP-P14-05`** | **HIGH** | Cross-Tenant Dimension Validation (`JournalPostingService`) & `SUPER_ADMIN` Context (`BankImportService`) | (a) `JournalPostingService::validateDimensionTenancy()` (`backend/app/Domain/Accounting/Services/JournalPostingService.php:738-760`) memvalidasi `bank_account_id`, `fund_id`, dan `counterparty_id`, namun **belum** memvalidasi kepemilikan tenant untuk `receivable_id` maupun `program_id` yang disimpan pada `journal_lines`. (b) `BankImportService::importFile()` (`backend/app/Domain/Bank/Services/BankImportService.php:43`) membaca `(int) $user->organization_id` secara langsung alih-alih `TenantContext`, sehingga `SUPER_ADMIN` (`organization_id = null`) gagal melakukan impor meskipun mengirim header `X-Organization-ID` yang valid. | **`P14.2` & `P14.5`** |
| **`GAP-P14-06`** | **MEDIUM** | Idempotent Bank Import Race Condition & Negative File Security | `BankImportService.php:70-81` melakukan pemeriksaan `file_hash` dengan pola check-then-insert tanpa lock/partial unique index PostgreSQL pada `bank_imports`, sehingga upload paralel berpotensi membuat dua header batch untuk file identik. Perlu perlindungan atomik serta suite uji idempotensi menyeluruh: identical file `409`, renamed copy `409`, overlapping rows lintas batch, concurrent parallel upload pada PostgreSQL 16.11, file korup/format terlarang, serta penolakan mutlak sheet `RINCIAN MAKMUR` (`R14/L3`). | **`P14.5`** |
| **`GAP-P14-07`** | **MEDIUM** | Unified Period Lock & 10-Module Backend HTTP E2E Coverage | Pengujian saat ini tersegmentasi per fase. Belum tersedia: (a) matriks uji terpadu **Period Lock Enforcement** (`OPEN` → `SOFT_CLOSE` → `CLOSED` → `REOPEN`) terhadap seluruh jalur posting/mutasi plus uji balap *Close vs Post* pada Live PostgreSQL 16.11; dan (b) suite **Full 10-Module HTTP E2E Lifecycle** dari `Auth` hingga `Period Close` dan `Audit Trail` murni lewat API `/api/v1/*`. | **`P14.3` & `P14.6`** |
| **`GAP-P14-08`** | **MEDIUM** | Playwright Browser E2E Coverage & Config Portability | `frontend/playwright.config.ts` dan `frontend/tests/e2e/phase12.e2e.spec.ts` mengandung path absolut artifact sesi terdahulu (`3400d302-...`), kegagalan akun `viewer-e2e@maarif-cilacap.org` pada DB standar, timeout `assertNoStuckOpacity` 1.35s pada tabel 402+ baris di `/journals#ledger`, dan baru menguji navigasi/visual smoke (belum memverifikasi alur bisnis interaktif end-to-end di browser Chromium). | **`P14.7`** |

---

## 4. Batasan Scope Phase 14 vs Phase 15 (Production Hardening)

Agar ruang lingkup tetap disiplin sesuai `IMPLEMENTATION_PLAN.md`:
- **Di dalam Scope Phase 14:** E2E lintas 10 modul (HTTP API + Browser Playwright), hardening & verifikasi RBAC 7 role, isolasi multi-tenant, penegakan kunci periode fiskal, immutability jurnal & audit log (aplikasi + trigger PostgreSQL 16.11), serta idempotensi & keamanan impor bank.
- **Di luar Scope Phase 14 (Dijadwalkan ke Phase 15 — Production Hardening):** Automated backup & restore drill, optimasi indeks performa beban tinggi, rate-limiting login/API (`throttle`), HTTP security headers (`CSP`/`HSTS`/`X-Frame-Options`), monitoring & structured log aggregation, dan background queue error handling.
- **Permanent Out-of-Scope (`R14/L3`):** **`RINCIAN MAKMUR`** tetap dilarang dan secara eksplisit diuji penolakannya di seluruh pipeline.

---

## 5. Kesimpulan & Exit Gate `P14.0`

Seluruh audit baseline telah diselesaikan dalam mode **read-only** tanpa memodifikasi kode, skema database, maupun Git state. Paket perencanaan Phase 14 (`P14_0_BASELINE_REPORT.md`, `PHASE_14_SECURITY_TEST_MATRIX.md`, `PHASE_14_IMPLEMENTATION_ROADMAP.md`) lengkap dan siap menjadi acuan resmi eksekusi **`P14.1` s.d. `P14.8`**.
