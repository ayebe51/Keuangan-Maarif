# LAPORAN AUDIT BASELINE & KESIAPAN — SUBFASE P12.0
## (P12.0 BASELINE AUDIT & FRONTEND READINESS REPORT)
### Phase 12: Frontend UX (Vue 3 + Vite + TypeScript + Tailwind CSS)

**Project:** Sistem Keuangan LP Ma’arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Branch:** `main`  
**Baseline Git Commit:** `4dd1047889bad0bbf3c5c264b3b6bbae6a3cb192` (`4dd1047` — Phase 11 Final Sign-Off)  
**Audit Mode:** **STRICTLY READ-ONLY** (Zero file kode backend diubah, zero migrasi, zero mutasi DB)  
**Audit Date:** 7 Desember 2026  
**Subphase P12.0 Gate Verdict:** **`PASS — BASELINE VERIFIED (232 API ROUTES, 33 CONTROLLERS, 7 CONCRETE GAPS INVENTORIED)`**

---

## 1. Executive Summary

Audit baseline **Subfase P12.0** memverifikasi kondisi aktual repository Git, environment Node.js/npm/browser, konfigurasi autentikasi & CORS Laravel 13, seluruh kontrak endpoint REST API Phase 1–11, matriks RBAC 7 role, serta hasil inspeksi UI referensi menggunakan **REA** terhadap `https://demo.codeandchill.store/embrix/`.

### Status Baseline Terverifikasi:
- **Git Baseline:** Commit `4dd1047` pada branch `main` (`docs(phase_11): publish P11.8 Golden Gate verification and Phase 11 final sign-off reports`).
- **Backend Baseline (dari Sign-Off Phase 11):** **`802 / 802 PASS`** (4.729 assertions, `53` migrasi PostgreSQL 16.11).
- **Runtime Environment:**
  - **Backend:** PHP `8.3.29`, Laravel `13.25.0`, driver `pgsql`, `APP_URL=http://localhost:8000` (dari `.env.example`), `Laravel Sanctum ^4.3`, `spatie/laravel-permission ^8.3`.
  - **Frontend Tooling Lokal:** `Node v24.15.0`, `npm 11.12.1`, browser `Microsoft Edge` tersedia di `C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe`.
  - **Direktori `/frontend`:** **Belum ada** (`Test-Path frontend == False`).
  - **Docker Compose (`docker-compose.yml`):** Baru menyediakan service `postgres` (`5432`) dan `pgadmin` (`5050`); belum ada service Nginx/frontend.
- **Katalog API Backend Aktual (`php artisan route:list --path=api/v1 --json`):**
  - Total **`232` route aktif** di bawah prefix `/api/v1` pada **`33` controller**.
  - Auth memakai **Bearer Token Laravel Sanctum** (`POST /api/v1/auth/login`) + header konteks organisasi opsional **`X-Organization-ID`** untuk `SUPER_ADMIN` (`ResolveTenantMiddleware`, `RequireTenantMiddleware`).

---

## 2. Verifikasi Mekanisme Auth, Tenant & Exception Contract

1. **Alur Auth (`AuthController.php`):**
   - `POST /api/v1/auth/login` menerima `{ email, password, device_name? }` dan mengembalikan `{ message, token, token_type: "Bearer", user: { id, name, email, phone, organization, roles, permissions } }`.
   - `GET /api/v1/auth/me` mengembalikan `{ user: { ..., organization, active_organization, roles, permissions } }`.
   - `POST /api/v1/auth/switch-organization` khusus `SUPER_ADMIN`, memvalidasi `organization_id`. Frontend harus menyimpan `activeOrganizationId` dan mengirimkannya pada header HTTP **`X-Organization-ID`** di setiap request terautentikasi.
   - `POST /api/v1/auth/logout` mencabut access token aktif.
2. **Tenant Isolation (`ResolveTenantMiddleware` & `RequireTenantMiddleware`):**
   - User non-`SUPER_ADMIN` terikat permanen ke `user.organization_id`. Mengirim `X-Organization-ID` berbeda memicu `403 CROSS_TENANT_VIOLATION`.
   - Route di dalam group `tenant.require` mengembalikan `400` jika `SUPER_ADMIN` tidak memiliki konteks organisasi aktif saat memanggil modul tenant-scoped.
3. **Standard Error Codes (`bootstrap/app.php`):**
   - API mengembalikan JSON terstruktur `{ message, error, ...metadata }` untuk `403` (`CROSS_TENANT_VIOLATION`, `SEGREGATION_OF_DUTIES_VIOLATION`, `IMMUTABLE_JOURNAL_VIOLATION`, `FUND_SELF_APPROVAL_VIOLATION`, `RECONCILIATION_SELF_APPROVAL_VIOLATION`), `409` (`DUPLICATE_IMPORT`, `DUPLICATE_BANK_RECONCILIATION`, `SUBLEDGER_GL_DISCREPANCY`), `415` (`UNSUPPORTED_BANK_FORMAT`), dan `422` (`UNBALANCED_JOURNAL`, `CLOSED_FISCAL_PERIOD`, `NEGATIVE_FUND_BALANCE`, `RECONCILIATION_IMBALANCE`, dll). Frontend wajib menampilkan `message` dan `error` secara informatif tanpa menelan error.

---

## 3. Inventarisasi 7 Celah Baseline (`GAP-FE01` – `GAP-FE07`)

| ID Celah | Kategori | Bukti Aktual di Repository / Environment | Rencana Penanganan |
| :--- | :--- | :--- | :--- |
| **`GAP-FE01`** | Belum Ada Proyek `/frontend` | `Test-Path frontend` bernilai `False`; `backend/package.json` hanya skeleton Tailwind/Vite bawaan Laravel. | **P12.1** — Scaffolding `frontend/` (Vue 3 + Vite + TypeScript + Tailwind + Pinia + TanStack Query + Motion). |
| **`GAP-FE02`** | CORS & Sanctum SPA Origin | `backend/config/cors.php` belum ada; `config/sanctum.php` `stateful` belum mencantumkan `localhost:5173`. | **P12.1** — Gunakan proxy Vite (`/api` → `http://localhost:8000`) saat dev + tambahkan `config/cors.php` & update `SANCTUM_STATEFUL_DOMAINS` jika akses lintas origin langsung dipakai. |
| **`GAP-FE03`** | Belum Ada API List Audit Trail | Permission `audit.view` ada di `RbacSeeder.php` & `Permission.php`, namun belum ada `AuditLogController` / route `GET /api/v1/audit-logs` di `routes/api.php`. | **P12.7** (atau mini-patch backend terkontrol + test) jika layar Audit Trail Explorer ditampilkan di Admin/Auditor, atau catat keterbatasan eksplisit bila belum diekspos. |
| **`GAP-FE04`** | Inkonsistensi RBAC Guard di Controller Lama | `AccountController`, `JournalEntryController`, `FiscalPeriodController` belum seluruhnya memakai middleware/check permission eksplisit seperti `ReportController` (`report.view`/`report.export`). | **P12.1 / P12.7** — Frontend menegakkan guard menu & tombol berdasar `user.permissions`, dan backend controller lama diaudit/diperketat tanpa merusak test existing (`802/802`). |
| **`GAP-FE05`** | Dokumen Staging Lama | `docs/architecture/FRONTEND_ARCHITECTURE.md` masih menyebut "Batch 2 menunggu Phase 8–11 Backend", padahal Phase 8–11 sudah selesai penuh. | **P12.0** — Diselaraskan melalui `PHASE_12_IMPLEMENTATION_ROADMAP.md` (cakupan penuh Phase 1–11). |
| **`GAP-FE06`** | Docker Compose Frontend Belum Ada | `docker-compose.yml` hanya berisi `postgres` dan `pgadmin`. | Tetap catat untuk **Phase 15 (Production Hardening)** Nginx + static build serving; dev lokal memakai Vite dev server + `php artisan serve`. |
| **`GAP-FE07`** | Tooling Test Frontend Belum Terpasang | Belum ada `vue-tsc`, `vitest`, `@vue/test-utils`, atau `@playwright/test`. | **P12.1 & P12.8** — Pasang `vue-tsc` + `vitest` sejak `P12.1`, dan jalankan E2E browser check pada `P12.8`. |

---

## 4. Ringkasan Audit RBAC 7 Role (Untuk Guard Navigasi & Aksi UI)

Mengacu langsung pada `backend/database/seeders/RbacSeeder.php` dan `Permission.php` (**45 canonical permissions**):
1. **`SUPER_ADMIN`**: Seluruh 45 permissions + multi-organization switcher (`X-Organization-ID`). Catatan aturan `IMPLEMENTATION_PLAN.md §15`: UI harus memberi peringatan/konteks bahwa `SUPER_ADMIN` ditujukan untuk konfigurasi sistem/tenant, bukan transaksi rutin.
2. **`ACCOUNTING_ADMIN`**: Kelola user, organisasi (view), COA, periode fiskal (`close`/`reopen`), master data, import bank, klasifikasi, jurnal (`create`/`review`/`approve`/`post`/`reverse`), piutang, dana, rekonsiliasi, laporan (`report.view`, `report.export`), dan `audit.view`.
3. **`ACCOUNTING_OPERATOR`**: Maker operasional (`master_data.manage`, `bank.import`, `classification.review`, `journal.create`, `journal.review`, `receivable.create`, `receivable.allocate`, `fund.allocate/realize/return`, `report.view`). **Tidak punya** izin `approve`, `post`, `reverse`, `period.close`, maupun `report.export`.
4. **`RECONCILER`**: Fokus rekonsiliasi bank (`bank.view`, `journal.view`, `fund.view`, `reconciliation.view`, `reconciliation.execute`, `report.view`). Tidak punya `reconciliation.approve_exception` maupun `report.export`.
5. **`APPROVER`**: Checker/Approver (`journal.review/approve/post`, `fund.approve`, `reconciliation.approve_exception`, `report.view`). Tidak punya `journal.create` maupun `report.export`.
6. **`REPORT_VIEWER`**: Read-only + export laporan (`coa.view`, `journal.view`, `fund.view`, `reconciliation.view`, `report.view`, `report.export`).
7. **`AUDITOR`**: Read-only + export laporan + audit trail (`coa.view`, `journal.view`, `fund.view`, `reconciliation.view`, `report.view`, `report.export`, `audit.view`).

---

## 5. Verdict Subfase P12.0

**`PASS`** — Seluruh kondisi baseline repository, autentikasi Sanctum/Tenant, 232 endpoint API, RBAC 7 role, serta kesiapan environment lokal telah diaudit secara *read-only* dan siap dijadikan fondasi eksekusi **Phase 12 (`P12.1` – `P12.8`)**.
