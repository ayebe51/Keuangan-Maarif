# PHASE 15 IMPLEMENTATION ROADMAP — PRODUCTION HARDENING
## Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Tujuan Utama:** Mempersiapkan sistem Keuangan LP Ma'arif NU PCNU Cilacap untuk kesiapan operasional produksi yang aman, terpantau (*observable*), berkinerja stabil di PostgreSQL 16.11, terlindungi dari penyalahgunaan rate/upload/header HTTP, memiliki tata kelola kegagalan background job, serta tervalidasi mekanisme backup otomatis dan **Restore Drill wajib** sebelum memasuki Phase 16 (UAT & Release).

**Acuan Utama:**
- [IMPLEMENTATION_PLAN.md](file:///d:/apss-source/Keuangan%20maarif/docs/architecture/IMPLEMENTATION_PLAN.md#L730-L738) (§18 Phase 15 — Production Hardening)
- [P15_0_BASELINE_REPORT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_15/P15_0_BASELINE_REPORT.md) (`GAP-P15-01` – `GAP-P15-08`)
- [PHASE_15_HARDENING_MATRIX.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_15/PHASE_15_HARDENING_MATRIX.md) (`PH-P15-01` – `PH-P15-16`)
- `AGENTS.md` (Single Accounting Core, COA Control Isolation `1210`/`21xx`/`2200`, Strict Maker-Checker `DEC-002`, Zero-Float `BCMath`/`Money`, Permanent Out-of-Scope `RINCIAN MAKMUR`, Dual-DB PostgreSQL Discipline)

---

## Peta Subfase (`P15.0` → `P15.8`)

| Subfase | Fokus Utama | Deliverable & Exit Gate |
| :--- | :--- | :--- |
| **`P15.0`** *(Selesai — Read-Only)* | Baseline Audit, Live PG Index Inventory & Hardening Gap Analysis | `P15_0_BASELINE_REPORT.md`, `PHASE_15_HARDENING_MATRIX.md`, `PHASE_15_IMPLEMENTATION_ROADMAP.md`. Zero perubahan kode/DB/Git. |
| **`P15.1`** | Database Performance Indexes & Query Plan Verification (`GAP-P15-01`) | Migrasi #56 menambahkan indeks komposit terukur pada `audit_logs`, `business_transactions`, `bank_transactions`, `bank_imports`, dan `payment_receipts` (diterapkan ke SQLite, `maarif_keuangan`, & `maarif_keuangan_test`). Suite `P151PerformanceIndexesTest` & `PostgreSqlP151IndexVerificationTest` + Pint + full regression + `P15_1_IMPLEMENTATION_REPORT.md`. |
| **`P15.2`** | API Rate Limiting, Token TTL & Upload Security (`GAP-P15-02`, `GAP-P15-03`) | Named `RateLimiter` (`auth-login`, `bank-import`, `report-export`, `batch-mutation`), `SANCTUM_TOKEN_EXPIRATION` di `config/sanctum.php`, hardening `XlsxBankStatementParser` & `BankImportController` (Zip-Bomb size/entry limits, blokir `vbaProject.bin`, XXE `<!DOCTYPE`/`<!ENTITY` guard, MIME/magic check). Suite `P152RateLimitAndUploadSecurityTest` + Pint + full regression + `P15_2_IMPLEMENTATION_REPORT.md`. |
| **`P15.3`** | HTTP Security Headers & CORS Hardening (`GAP-P15-04`) | `SecurityHeadersMiddleware` (`nosniff`, `DENY`, `Referrer-Policy`, `Permissions-Policy`, `Cache-Control: no-store` API sensitif, CSP & conditional HSTS), update `exposed_headers` CORS (`X-Correlation-ID`), dan dokumentasi/config reverse-proxy headers SPA. Suite `P153SecurityHeadersAndCorsTest` + Pint + full regression + `P15_3_IMPLEMENTATION_REPORT.md`. |
| **`P15.4`** | Structured JSON Logging, Telemetry & Health Endpoints (`GAP-P15-05`) | Channel `json_structured`, `security`, dan `jobs` dengan `CorrelationId` + context tenant/user di `config/logging.php`, listener slow-query telemetry, `GET /api/v1/health` (public minimal liveness) & `GET /api/v1/admin/system-health` (`audit.view` / `SUPER_ADMIN`). Suite `P154LoggingAndHealthTest` + Pint + full regression + `P15_4_IMPLEMENTATION_REPORT.md`. |
| **`P15.5`** | Background Job Error Handling & Queue Governance (`GAP-P15-06`) | Tenant-safe job contract / base support (`TenantAwareJob` / propagation & reset), global `Queue::failing()` handler (structured log + `AuditService` audit trail), konfigurasi retry/backoff standar, serta Artisan `maarif:queue:health` & `maarif:queue:prune-failed`. Suite `P155QueueGovernanceTest` + Pint + full regression + `P15_5_IMPLEMENTATION_REPORT.md`. |
| **`P15.6`** | Automated PostgreSQL Backup & Retention Policy (`GAP-P15-07`) | Service & Artisan `maarif:db:backup` via `pg_dump` (custom `.dump`, `.sha256`, manifest JSON metadata, pruning retensi `--prune`, jadwal harian di `routes/console.php`). Proteksi `.gitignore` folder backup. Suite `P156DatabaseBackupTest` + verifikasi nyata dump `maarif_keuangan` & `maarif_keuangan_test` + Pint + full regression + `P15_6_IMPLEMENTATION_REPORT.md`. |
| **`P15.7`** | Mandatory PostgreSQL Restore Drill & Integrity Audit (`GAP-P15-08`) | Service & Artisan `maarif:db:restore-drill` (verifikasi SHA-256 -> `pg_restore` ke DB sementara terisolasi -> verifikasi skema, `8/8` triggers, `114+` CHECK constraints, `402` jurnal Juli 2026 & tie-out `0.00` -> cleanup DB sementara tuntas -> catat RTO/RPO). Suite `P157RestoreDrillTest` + **eksekusi nyata Restore Drill pada PostgreSQL 16.11** + bukti laporan drill + Pint + full regression + `P15_7_IMPLEMENTATION_REPORT.md`. |
| **`P15.8`** | Phase 15 Golden Gate Verification & Final Sign-Off | Full regression Backend PHPUnit (`0` fail/skip) + Live PostgreSQL 16.11 verification + Frontend (`typecheck`, `Vitest`, `build`, `RYUX`, Playwright `phase14.e2e.spec.ts`), Pint PSR-12, zero-float audit, audit kebersihan `maarif_keuangan` & `maarif_keuangan_test`, `P15_8_GOLDEN_GATE_VERIFICATION_REPORT.md`, dan `PHASE_15_FINAL_SIGN_OFF_REPORT.md`. |

---

## Kebijakan Kualitas & Keamanan Phase 15

1. **Non-Intrusive Accounting Invariants:** Middleware rate-limiter, security headers, logging, maupun job/backup utility **dilarang** melemahkan `JournalPostingService`, `DEC-002` Maker-Checker, isolasi akun `1210`/`21xx`/`2200`, maupun exclusion `RINCIAN MAKMUR`.
2. **Test Safety Against Live PostgreSQL:** Perintah backup boleh membaca `maarif_keuangan` secara *read-only* (`pg_dump`), sedangkan **Restore Drill (`maarif:db:restore-drill`) wajib menargetkan database uji/sementara baru** (menolak keras menimpa `maarif_keuangan` atau `maarif_keuangan_test`) dan harus menghapus database sementara setelah verifikasi selesai.
3. **Hard Stop Gate:** Subfase berikutnya tidak dimulai apabila terdapat kegagalan pada targeted test, full PHPUnit regression, Pint PSR-12, atau audit kebersihan PostgreSQL.
4. **Git Discipline:** Commit dan push hanya dijalankan atas instruksi eksplisit pengguna sesuai `AGENTS.md` §4.
