# RELEASE AUDIT & GOVERNANCE LOCK SHEET — v1.0.0-rc1
## Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Dokumen Wajib Phase 16 (`IMPLEMENTATION_PLAN.md` §18)**  
**Versi Kandidat Rilis:** `v1.0.0-rc1` (`HEAD` baseline `1ca2668` + Phase 16 `P16.0`–`P16.3`)  
**Status Audit Rilis:** **`PASS — READY FOR UAT SIGN-OFF`**  
**Tanggal Audit:** 2026-12-14  
**Acuan Kontrak & Invarian:** `AGENTS.md`, [OPEN_DECISIONS.md](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md), [IMPLEMENTATION_PLAN.md](file:///d:/apss-source/Keuangan%20maarif/docs/architecture/IMPLEMENTATION_PLAN.md#L819-L847), [PHASE_14_SECURITY_TEST_MATRIX.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_14/PHASE_14_SECURITY_TEST_MATRIX.md), [PHASE_15_HARDENING_MATRIX.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_15/PHASE_15_HARDENING_MATRIX.md)

---

## 1. Executive Summary

Dokumen ini mengonsolidasikan hasil audit menyeluruh terhadap kesiapan rilis **Sistem Keuangan LP Ma’arif NU PCNU Cilacap (`v1.0.0-rc1`)** di seluruh dimensi keamanan aplikasi, infrastruktur database PostgreSQL 16.11, integritas akuntansi, kelengkapan kontrak *Open/Locked Decisions* (`D1`–`D12`, `L1`–`L5`), serta verifikasi otomatis `php artisan maarif:release:preflight`.

Seluruh **20 kontrol keamanan Phase 14 (`SEC-P14-01`–`20`)**, **16 kontrol hardening produksi Phase 15 (`PH-P15-01`–`16`)**, dan **10 cek preflight `P16.1`** dinyatakan **PASS** dengan **`0` temuan kritis/blokir**.

---

## 2. Live Release Preflight & Software Stack Audit

**Stack Terverifikasi ([backend/composer.json](file:///d:/apss-source/Keuangan%20maarif/backend/composer.json), [frontend/package.json](file:///d:/apss-source/Keuangan%20maarif/frontend/package.json)):**
- **Backend:** PHP `^8.3`, Laravel Framework `^13.17`, Laravel Sanctum `^4.3`, Spatie Laravel Permission `^8.3`, PhpSpreadsheet `^5.12`, Barryvdh DomPDF `^3.1`, Laravel Pint `^1.27`, PHPUnit `^12.5.12`.
- **Frontend:** Vue `^3.5.13`, Vue Router `^4.5.0`, Pinia `^3.0.1`, TanStack Vue Query `^5.66.0`, Tailwind CSS `^4.0.14`, Vite `^6.2.2`, TypeScript `^5.8.2`, Vitest `^3.0.9`, Playwright `^1.65.2`.
- **Database:** PostgreSQL `16.11` (`maarif_keuangan` & `maarif_keuangan_test` — `56` tabel, `56` migrasi, `8/8` trigger `O`, `114` CHECK constraints).

**Hasil Live Preflight (`cd backend; php artisan maarif:release:preflight --json --no-ansi`, `2026-12-14T03:00:53+00:00`):**

| Cek Preflight | Hasil Aktual | Status |
| :--- | :--- | :---: |
| `app_key_configured` | `true` | **PASS** |
| `db_connected` | `true` (`pgsql` -> `maarif_keuangan`) | **PASS** |
| `migrations_complete` | `56` migrasi (`>= 56`) | **PASS** |
| `schema_constraints_intact` | `56` tabel, `8/8` trigger `O` (`0` disabled), `114` CHECK | **PASS** |
| `active_organization_exists` | `1` organisasi aktif (`LP-MAARIF-CLP`) | **PASS** |
| `open_fiscal_period_exists` | `2` periode `open` (termasuk `2026-07` aktif) | **PASS** |
| `trial_balance_balanced` | `402` jurnal posted; Debit `5239193711.00` = Kredit `5239193711.00` (`0.00`) | **PASS** |
| `r14_l3_clean` | `0` baris `RINCIAN MAKMUR` di tabel akuntansi/bank | **PASS** |
| `queue_failed_zero` | `pending_jobs: 0`, `failed_jobs: 0`, jadwal cron terdaftar (`2/2`) | **PASS** |
| `backup_verified` | `maarif_keuangan_20261212_081032_p156_primary.dump` (`593.820` B, SHA-256 valid) | **PASS** |

*(Catatan `--strict-prod`: pada `.env` dev lokal saat ini muncul 4 warning non-blocking untuk nilai yang wajib dialihkan saat cutover produksi sesuai [backend/.env.example](file:///d:/apss-source/Keuangan%20maarif/backend/.env.example), yaitu `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...`, dan `LOG_CHANNEL=json_structured`.)*

---

## 3. Audit Keamanan & Integritas Akuntansi Lintas Fase

| Pilar Audit | Mekanisme Pengaman Terverifikasi | Bukti Uji & Status |
| :--- | :--- | :--- |
| **Single Accounting Core** | Seluruh mutasi GL melalui `JournalPostingService` & `journal_entry_sources`; nol engine paralel | `PostingMatrixFinancialIntegrityTest`, `P137` (**PASS**) |
| **Strict COA Isolation (`1210`, `21xx`, `2200`)** | `1210` eksklusif AR Subledger; `21xx` eksklusif Fund Subledger (jurnal manual diblokir `AD-F05` `422`); `2200` eksklusif `UnappliedCashHandler` | `DirectFundControlAccountPostingException`, `P146` (**PASS**) |
| **Strict Maker-Checker (`DEC-002`)** | Blokir `created_by === approved_by` di layer service, UI, dan PostgreSQL CHECK constraint `chk_journal_entries_maker_checker` tanpa bypass `SUPER_ADMIN` | `P144`, `PostgreSqlP144`, `E2E-P14-04` (**PASS**) |
| **Database Immutability (`8/8` Triggers)** | Trigger `BEFORE UPDATE/DELETE` (`SQLSTATE P0001`) aktif pada `journal_entries`, `journal_lines`, `audit_logs`, `receivable_ledger_entries`, `credit_balance_ledger_entries`, `fund_ledger_entries`, `reconciliation_events`, `reconciliation_items` | `PostgreSqlP144ImmutabilityTriggersTest` (**PASS**) |
| **Multi-Tenant & IDOR Defense** | `BelongsToTenant` global scope, `ResolveTenantMiddleware` (blokir dual-vector spoofing `403`), validasi kepemilikan seluruh dimensi jurnal (`account_id`, `bank_account_id`, `counterparty_id`, `fund_id`, `receivable_id`, `program_id`) | `P142`, `PostgreSqlP142` (**PASS**) |
| **Auth, RBAC, Rate Limit & Upload Security** | Sanctum token TTL (`480` mnt), token revocation saat ubah password/nonaktif, guard privilege escalation `SUPER_ADMIN`, limiter `auth-login`/`bank-import`/`batch-mutation`/`report-export` (`429`), XLSX Zip-Bomb/Macro/XXE guard (`422`), `uk_bank_imports_org_acc_hash_active` (`409`) | `P141`, `P145`, `PostgreSqlP145`, `P152` (**PASS**) |
| **HTTP Security & Observability** | Global `SecurityHeadersMiddleware` (`nosniff`, `DENY`, CSP, `no-store`, conditional HSTS), CORS `exposed_headers`, JSON structured logs (`json_structured`, `security`, `jobs`), `/api/v1/health` & `/api/v1/admin/system-health` | `P153`, `P154` (**PASS**) |
| **Presisi Moneter (`DECIMAL(18,2)`)** | Seluruh service akuntansi/laporan memakai `BCMath` & `Money`/`BigInt` (`useMoney`); nol `(float)`/`(double)` pada kalkulasi moneter domain | Static scan `P15.8`, `useMoney.spec.ts` (**PASS**) |
| **Backup & Restore Readiness** | Backup otomatis `pg_dump` custom + SHA-256 + retensi GFS + Restore Drill terisolasi **RTO `3.894 ms`** (`402/402` jurnal seimbang `0.00`, `cleaned_up: true`) | `P156`, `P157` (**PASS**) |

---

## 4. Audit Locked Decisions (`L1` – `L5`) — FINAL & TERKUNCI

| Kode | Ketetapan Final (`IMPLEMENTATION_PLAN.md` §22) | Verifikasi Implementasi pada `v1.0.0-rc1` | Status |
| :---: | :--- | :--- | :---: |
| **`L1`** | MI Darwata Sindangbarang pada Kredit bank = **PAYER / DEPOSITOR** | Terklasifikasi sebagai pembayar tagihan madrasah, bukan penerima beban | **LOCKED & PASS** |
| **`L2`** | **Kredit bank = IN (Masuk); Debet bank = OUT (Keluar)** | Konsisten di parser BRI/Kas, normalisasi `BankTransactionDirection`, & kolom UI Mutasi Bank | **LOCKED & PASS** |
| **`L3`** | **`RINCIAN MAKMUR` adalah OUT OF SCOPE selamanya** | Ditolak eksplisit di `XlsxBankStatementParser`; `0` baris di skema, seeder, mutasi, & 12 laporan | **LOCKED & PASS** |
| **`L4`** | **Juli 2026** adalah *Golden Regression Dataset* aktif (menggantikan draft Maret 2026) | Dataset `2026-07` menjadi golden baseline resmi (`402` jurnal, varians `0.00`) | **LOCKED & PASS** |
| **`L5`** | Bank statement wajib melalui normalisasi/klasifikasi sebelum posting | Pipeline `BankImport -> BankRawSource -> BankTransaction -> BusinessTransaction -> JournalPostingService` dipatuhi | **LOCKED & PASS** |

---

## 5. Open Decisions (`D1` – `D12`) Lock Sheet — Status Safe Default & Penguncian Produksi

Sesuai [OPEN_DECISIONS.md](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md), selama UAT sistem menerapkan *Safe Default* terkonservasi di bawah ini. Accounting Owner / Pimpinan LP Ma’arif wajib mengonfirmasi penguncian keputusan final (`D1`–`D12`) sebelum cutover produksi.

| Kode | Topik Keputusan | Safe Default Aktif pada `v1.0.0-rc1` | Keputusan Stakeholder UAT |
| :---: | :--- | :--- | :--- |
| **`D1`** | Basis Pelaporan (Reporting Basis) | Cash-basis (pendapatan diakui saat bank IN), piutang ditrack via buku pembantu `1210` | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D2`** | Definisi Resmi Akun `21xx` & `22xx` | *Fund Liability Bucket* (`21xx` terikat; realisasi mengurangi kewajiban dana khusus, bukan beban P&L langsung) | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D3`** | Mapping Legacy Code `5000` & `2500` | Ditandai `LEGACY_MIXED`; wajib tinjauan manual sebelum posting (`D-P13-06`) | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D4`** | Revenue vs AR Settlement (Bank IN) | Prioritaskan potong Piutang (`1210`) jika ada invoice/counterparty match; lainnya ke antrean klasifikasi | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D5`** | Kebijakan Overpayment Piutang | **BLOCK** alokasi melebihi outstanding; selisih diisolasi ke `2200` (Unapplied Cash) | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D6`** | Materiality Threshold Adjustment | Threshold = `Rp 0` — seluruh jurnal adjustment wajib disetujui Checker (`SEKRETARIS` / `KETUA`) | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D7`** | Matriks Persetujuan Role | Pemisahan tegas 3 peran operasional: Maker (`STAFF_KEUANGAN`), Checker Utama (`SEKRETARIS`), & Checker Cadangan/Monitoring (`KETUA`) tanpa self-approval (`DEC-002`) | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D8`** | Kebijakan Retensi Backup & Target RPO/RTO | Backup harian `02:00` WIB + retensi GFS (`14d`/`8w`/`12m`, `min_keep=3`) + RTO terukur `3.894 ms` | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D9`** | Format Pelaporan Akhir | Total & drill-down 100% cocok (`0.00`), layout PDF/XLSX mengikuti template aplikasi kanonikal | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D10`** | Klasifikasi Arus Kas | Mengikuti kategori `LAP. ARUS KAS` workbook Juli 2026 | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D11`** | Status Rekening `1101` (Kas) & `1102` (BMT) | History-only untuk impor bank di MVP; kontrol Kas `1101` terdokumentasi (`D-P13-05`) | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |
| **`D12`** | Laporan `RINCIAN KAS RIIL` | Laporan manajerial perpotongan dimensi `FundAllocation` vs saldo kas/bank | `[ ] CONFIRM SAFE DEFAULT` `[ ] UBAH` |

---

## 6. Verdict Audit Rilis

**Verdict Audit Rilis (`RELEASE_AUDIT.md`):** **`PASS`** — Seluruh kontrol teknis, keamanan, dan akuntansi terverifikasi lengkap dan siap didistribusikan untuk penandatanganan UAT & penguncian kebijakan `D1`–`D12` oleh stakeholder LP Ma’arif NU PCNU Cilacap.
