# PHASE 14 IMPLEMENTATION ROADMAP — E2E & SECURITY TESTING
## Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Tujuan Utama:** Memastikan seluruh sistem keuangan LP Ma’arif NU PCNU Cilacap tahan terhadap ancaman keamanan kritis (privilege escalation, cross-tenant leakage, bypass period lock, mutasi jurnal/audit log, dan duplikasi impor), serta terverifikasi secara **End-to-End (E2E)** baik di level HTTP API (`/api/v1/*`) maupun browser Chromium nyata (Playwright) terhadap database **PostgreSQL 16.11 (`maarif_keuangan_test`)**.

**Acuan Utama:**
- `docs/architecture/IMPLEMENTATION_PLAN.md` (§18 Phase 14)
- `docs/phase_14/P14_0_BASELINE_REPORT.md` (`GAP-P14-01` – `GAP-P14-08`)
- `docs/phase_14/PHASE_14_SECURITY_TEST_MATRIX.md` (`SEC-P14-01` – `SEC-P14-20`, `E2E-P14-01` – `E2E-P14-10`)
- `AGENTS.md` (Single Accounting Core, COA Control Isolation `1210`/`21xx`/`2200`, Strict Maker-Checker `DEC-002`, Zero-Float `BCMath`/`Money`, Permanent Out-of-Scope `RINCIAN MAKMUR`)

---

## Peta Subfase (`P14.0` → `P14.8`)

| Subfase | Fokus Utama | Deliverable & Exit Gate |
| :--- | :--- | :--- |
| **`P14.0`** *(Selesai — Read-Only)* | Baseline Audit, Live PG Inspection & Security/E2E Gap Analysis | `P14_0_BASELINE_REPORT.md`, `PHASE_14_SECURITY_TEST_MATRIX.md`, `PHASE_14_IMPLEMENTATION_ROADMAP.md`. Zero perubahan kode/DB. |
| **`P14.1`** | Auth, Token Revocation & 7-Role RBAC Hardening + Security Suite | Tutup **`GAP-P14-01`** (`UserController` blokir non-`SUPER_ADMIN` mengubah/menghapus `SUPER_ADMIN`, revoke Sanctum tokens saat password berubah/deaktivasi) & **`GAP-P14-03`** (`OrganizationController::destroy()` -> `405`). Implementasi `P141AuthAndRbacSecurityTest.php` (`SEC-P14-01`–`05`). Pint + full regression + `P14_1_IMPLEMENTATION_REPORT.md`. |
| **`P14.2`** | Multi-Tenant Isolation Hardening & Cross-Tenant Penetration Suite | Tutup **`GAP-P14-02`** (validasi independen `X-Organization-ID` dan input `organization_id` pada `ResolveTenantMiddleware`) & **`GAP-P14-05a`** (`receivable_id` & `program_id` pada `JournalPostingService::validateDimensionTenancy()`). Implementasi `P142TenantIsolationMatrixTest.php` + `PostgreSqlP142TenantIsolationTest.php` (`SEC-P14-06`–`09`). Pint + full regression + `P14_2_IMPLEMENTATION_REPORT.md`. |
| **`P14.3`** | Fiscal Period Lock Enforcement Matrix & Live PG Race Tests | Verifikasi menyeluruh status `OPEN` / `SOFT_CLOSE` / `CLOSED` / `REOPEN` terhadap seluruh jalur posting & mutasi (GL, BT, AutoPost, Transfer, Unapplied, Opening, AR, Fund, Recon Adjustment), validasi period-close gates (`1210`, `21xx`, Bank Recon), serta uji balap *Close vs Post* pada Live PostgreSQL 16.11 (`P143PeriodLockEnforcementTest.php` + `PostgreSqlP143PeriodLockRaceTest.php`, `SEC-P14-10`–`12`). Pint + full regression + `P14_3_IMPLEMENTATION_REPORT.md`. |
| **`P14.4`** | Database-Level Immutability Triggers & Audit Log Integrity Hardening | Tutup **`GAP-P14-04`**: migrasi baru (diterapkan ke `maarif_keuangan` & `maarif_keuangan_test`) menambahkan PostgreSQL trigger immutability `journal_entries`, `journal_lines`, `audit_logs`, `receivable_ledger_entries`, `credit_balance_ledger_entries` + CHECK `chk_journal_entries_maker_checker` & `chk_journal_entries_zero_spoofing` + Eloquent guard pada `AuditLog`. Implementasi `P144ImmutableJournalAndAuditTest.php` + `PostgreSqlP144ImmutabilityTriggersTest.php` (`SEC-P14-13`–`15`). Pint + full regression + `P14_4_IMPLEMENTATION_REPORT.md`. |
| **`P14.5`** | Idempotent Bank Import Security, File Guards & Concurrency Hardening | Tutup **`GAP-P14-05b`** (`TenantContext` pada `BankImportService`) & **`GAP-P14-06`** (partial unique index / lock anti-race `bank_imports` untuk `file_hash`, guard eksplisit `RINCIAN MAKMUR` `R14/L3`, validasi file korup/ekstensi). Implementasi `P145IdempotentBankImportTest.php` + `PostgreSqlP145ImportConcurrencyTest.php` (`SEC-P14-16`–`18`). Pint + full regression + `P14_5_IMPLEMENTATION_REPORT.md`. |
| **`P14.6`** | Full 10-Module Backend HTTP End-to-End Business Lifecycle Suite | Suite E2E penuh melalui HTTP `/api/v1/*` tanpa bypass (`Auth -> RBAC -> Bank Import -> Classification -> Journal & Reversal -> AR -> Fund -> Bank Reconciliation -> 12 Reports + 4-Level Drill-Down + Export XLSX/PDF -> Audit Trail -> Period Close`) di SQLite & Live PostgreSQL (`P146FullBackendE2ELifecycleTest.php` + `PostgreSqlP146FullE2ELifecycleTest.php`, `E2E-P14-01`–`10`, `SEC-P14-19`). Pint + full regression + `P14_6_IMPLEMENTATION_REPORT.md`. |
| **`P14.7`** | Frontend Playwright Live Browser E2E Suite & Portability Remediation | Tutup **`GAP-P14-08`**: konfigurasi Playwright portabel (env-driven outputDir tanpa hardcoded brain path), perbaikan `assertNoStuckOpacity` untuk tabel besar, fixture E2E 7-role terisolasi (termasuk `REPORT_VIEWER`), dan suite Playwright E2E interaktif penuh (`frontend/tests/e2e/phase14.e2e.spec.ts`, `SEC-P14-20`) dijalankan terhadap live Laravel API + `maarif_keuangan_test`. Typecheck + Vitest + Build + RYUX + Playwright PASS + `P14_7_IMPLEMENTATION_REPORT.md`. |
| **`P14.8`** | Phase 14 Golden Gate Verification & Final Sign-Off | Full regression Backend PHPUnit (`0` fail/skip) + seluruh suite Live PostgreSQL 16.11 + Frontend (`typecheck`, `Vitest`, `build`, `RYUX`, `Playwright E2E`), Pint PSR-12, zero-float audit, audit kebersihan `maarif_keuangan` & `maarif_keuangan_test`, `P14_8_GOLDEN_GATE_VERIFICATION_REPORT.md`, dan `PHASE_14_FINAL_SIGN_OFF_REPORT.md`. |

---

## Kebijakan Kualitas & Governance per Subfase

1. **Dual-DB Migration Discipline:** Setiap migrasi baru di `P14.4` / `P14.5` wajib diterapkan dan diverifikasi pada **kedua** database PostgreSQL (`maarif_keuangan` dan `maarif_keuangan_test`), tanpa mengubah atau merusak data Juli 2026 di `maarif_keuangan`.
2. **Test Cleanup Discipline:** Seluruh uji Live PostgreSQL (`PostgreSqlP14*Test.php`) dan Playwright E2E hanya boleh menargetkan `maarif_keuangan_test`, menggunakan organisasi uji sementara atau cleanup penuh di `tearDown()`, dan wajib mengembalikan trigger ke status aktif sebelum selesai.
3. **Hard Stop Gate:** Subfase berikutnya tidak boleh dimulai apabila masih terdapat kegagalan pada targeted suite, full regression suite, Pint PSR-12, atau audit kebersihan PostgreSQL.
4. **Git Discipline:** Commit & push hanya dilakukan setelah instruksi eksplisit dari pengguna sesuai `AGENTS.md` §4.
