# USER ACCEPTANCE TESTING (UAT) REPORT — v1.0.0-rc1
## Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Dokumen Wajib Phase 16 (`IMPLEMENTATION_PLAN.md` §18)**  
**Versi Kandidat Rilis:** `v1.0.0-rc1`  
**Organisasi Target UAT:** `LP-MAARIF-CLP` (LP Ma’arif NU PCNU Cilacap)  
**Dataset Golden UAT:** Periode Juli 2026 (`2026-07` — 89 Opening Journals, 313 Mutasi Juli, 402 Total Jurnal Terposting)  
**Status Teknis UAT:** **`PASS (READY FOR STAKEHOLDER SIGN-OFF)`**  
**Tanggal Pengujian:** 2026-12-14

---

## 1. Executive Summary

Laporan ini menyajikan hasil verifikasi *User Acceptance Testing* (UAT) resmi untuk **Sistem Keuangan LP Ma’arif NU PCNU Cilacap** sebelum persetujuan operasional (*go-live*). Pengujian mencakup seluruh 10 modul aplikasi SPA Vue 3 ([navigation.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/router/navigation.ts)), 236 endpoint API `/api/v1/*`, 7 peran RBAC kanonikal ([RbacSeeder.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/RbacSeeder.php)), kontrol keamanan Phase 14 & Phase 15, serta rekonsiliasi 100% 12 laporan resmi terhadap workbook Golden Baseline Juli 2026.

Seluruh skenario UAT teknis (`UAT-P16-01` s.d. `UAT-P16-12`) berstatus **`PASS`** pada eksekusi langsung terhadap **SQLite**, **Live PostgreSQL 16.11 (`maarif_keuangan` & `maarif_keuangan_test`)**, **Vitest**, dan **Playwright E2E (`phase14.e2e.spec.ts`)**, dengan varians tidak terjelaskan sebesar **`Rp 0,00`** (`unexplained_discrepancy: "0.00"`).

---

## 2. Ruang Lingkup & Lingkungan Uji

| Komponen | Spesifikasi Lingkungan UAT Terverifikasi |
| :--- | :--- |
| **Backend API** | Laravel 13, PHP 8.3, Sanctum Bearer Auth (TTL `480` mnt), PostgreSQL 16.11 |
| **Frontend SPA** | Vue 3 + Vite 6 + TypeScript (`vue-tsc`), `BigInt` `useMoney` (tanpa float) |
| **Database Uji & Produksi** | Dual PostgreSQL 16.11 identik: `maarif_keuangan` (Golden Baseline) & `maarif_keuangan_test` (Isolated Live E2E) — masing-masing `56` tabel, `56` migrasi, `8/8` trigger immutability aktif (`O`), `114` CHECK constraints |
| **Ruang Lingkup Permanen (`L3/R14`)** | Sheet/entitas **`RINCIAN MAKMUR`** dikeluarkan permanen dari skema, seeder, mutasi bank, dan laporan |

---

## 3. Matriks Skenario UAT & Bukti Eksekusi (`UAT-P16-01` – `UAT-P16-12`)

| ID | Modul & Skenario Bisnis | Aktor / Role | Hasil Aktual & Bukti Verifikasi | Status |
| :---: | :--- | :--- | :--- | :---: |
| **`UAT-P16-01`** | Kelengkapan template konfigurasi produksi [backend/.env.example](file:///d:/apss-source/Keuangan%20maarif/backend/.env.example) | DevOps / Tech Lead | Memuat parameter `pgsql`, `SANCTUM_TOKEN_EXPIRATION=480`, `CORS_ALLOWED_ORIGINS`, `json_structured`, backup GFS, dan `TRUSTED_PROXIES` tanpa kredensial asli (`P161ReleasePreflightTest`: PASS) | **PASS** |
| **`UAT-P16-02`** | Pemeriksaan kesiapan otomatis (`php artisan maarif:release:preflight --json`) | `SUPER_ADMIN` / DevOps | Mengembalikan `status: "ready"`, `10/10` cek lulus (`db_connected`, `migrations_complete`, `schema_constraints_intact`, `trial_balance_balanced`, `r14_l3_clean`, `backup_verified`, `queue_failed_zero`) | **PASS** |
| **`UAT-P16-03`** | Autentikasi, token expiry, logout revocation & proteksi brute-force (`auth-login` 10/mnt) | Seluruh 7 Role | Login sah mendapat token Sanctum; login salah ditolak `422`/`401`; percobaan berlebih diblokir `429` + `Retry-After` + log `security` (`P141AuthAndRbacSecurityTest`, `P152RateLimitAndUploadSecurityTest`, Playwright `E2E-P14-01`) | **PASS** |
| **`UAT-P16-04`** | Otorisasi 7 role RBAC & isolasi lintas organisasi (multi-tenant) | `SUPER_ADMIN` s.d. `AUDITOR` | Menu, aksi tombol, dan akses endpoint patuh matriks 7 role; akses lintas organisasi ditolak `403`/`404` di API maupun PG (`P141`, `P142`, `PostgreSqlP142`, Playwright `E2E-P14-02`) | **PASS** |
| **`UAT-P16-05`** | Impor mutasi bank CSV/XLSX idempoten, duplikasi `409`, guard Zip-Bomb/Macro/XXE & `R14/L3` | `ACCOUNTING_OPERATOR` | File rekening koran BRI (308, 304, 538) + Kas Tunai (1101) terimpor idempoten; unggah ulang diblokir `409 DUPLICATE_IMPORT`; file berbahaya / `vbaProject.bin` / XXE / `RINCIAN MAKMUR` ditolak `422` (`P133`, `P145`, `PostgreSqlP145`, `P152`, Playwright `E2E-P14-03`) | **PASS** |
| **`UAT-P16-06`** | Klasifikasi rule-based, aturan Kredit=IN / Debet=OUT (`L2`), MI Darwata=Payer (`L1`), & transfer pairing | `ACCOUNTING_OPERATOR` | 315 mutasi Juli 2026 terklasifikasi tanpa transaksi ambiguous; transfer internal 15 Juli Rp 450.000.000,00 (Tabungan->Giro 304 Rp 400 jt & ->Kas Rp 50 jt) dipasangkan net Rp 0,00 tanpa inflasi P&L (`P134`, `D-P13-04`) | **PASS** |
| **`UAT-P16-07`** | Maker-Checker posting (`DEC-002`), blokir `AD-F05`, & immutability jurnal terposting | `OPERATOR` + `APPROVER` + `SUPER_ADMIN` | Self-approval (`created_by === approved_by`) ditolak keras (termasuk `SUPER_ADMIN`); input jurnal manual langsung ke akun `21xx` diblokir `AD-F05`; modifikasi/hapus jurnal posted ditolak trigger PG `8/8` (`P135`, `P144`, `PostgreSqlP144`, Playwright `E2E-P14-04`) | **PASS** |
| **`UAT-P16-08`** | Subledger Piutang Madrasah (`1210`) & isolasi Unapplied Cash (`2200`) | `OPERATOR` + `APPROVER` | Saldo akhir AR `1210` sebesar **`Rp 516.738.078,00`** cocok 100% dengan GL; 4 penerimaan kode `1315` tanpa Opening AR (`Rp 2.996.500,00`) terisolasi aman di akun `2200` (`P146`, `D-P13-03`, `maarif:verify-reports-juli-2026`) | **PASS** |
| **`UAT-P16-09`** | Subledger Dana Terikat / Alokasi (`21xx`) & realisasi program | `OPERATOR` + `APPROVER` | Total carrying balance dana terikat `21xx` per 31 Juli 2026 sebesar **`Rp 1.938.883.482,00`** (`2.160.741.932,00 - 221.858.450,00`) seimbang 0,00 dengan GL & subledger (`P146`, `D-P13-02`, Playwright `E2E-P14-06`) | **PASS** |
| **`UAT-P16-10`** | Rekonsiliasi Bank 4 rekening & enforcement tutup buku periode fiskal | `RECONCILER` + `APPROVER` | 4 sesi rekonsiliasi Juli 2026 (Kas 1110, Giro 308, Giro 304, Tabungan 538) selesai dengan unexplained difference **`0.00`**; kontrol selisih Kas Riil vs Buku `1101` (`D-P13-05`) tercatat; transaksi pada periode `closed` ditolak keras (`P136`, `P143`, `PostgreSqlP143`) | **PASS** |
| **`UAT-P16-11`** | Portal 12 Laporan Resmi Juli 2026, Drill-Down 4-Level & Ekspor PDF/XLSX | `REPORT_VIEWER` + `AUDITOR` | 12/12 laporan lulus tie-out (`unexplained_discrepancy: "0.00"`), drill-down 4-level berfungsi pada Akun/Piutang/Dana, ekspor PDF & XLSX merespons HTTP `200` (`P137`, `maarif:verify-reports-juli-2026`, Playwright `E2E-P14-08..10`) | **PASS** |
| **`UAT-P16-12`** | Audit Trail Immutable & Admin System Health Telemetry | `AUDITOR` + `SUPER_ADMIN` | `audit_logs` terproteksi trigger append-only PostgreSQL; `GET /api/v1/admin/system-health` merespons `200` untuk `SUPER_ADMIN`/`AUDITOR` dan `403` bagi `OPERATOR` (`P144`, `P154`, Playwright `E2E-P14-10`) | **PASS** |

---

## 4. Matriks Verifikasi 7 Role RBAC (`RbacSeeder.php` & `navigation.ts`)

| Role | Menu SPA yang Diakses | Akses Mutasi & Batasan Kunci Terverifikasi |
| :--- | :--- | :--- |
| **`SUPER_ADMIN`** | Seluruh 11 rute (termasuk Pengaturan & Manajemen Multi-Org) | Penuh lintas organisasi; **tetap diblokir self-approval (`DEC-002`)** |
| **`ACCOUNTING_ADMIN`** | Dashboard, Transaksi, Jurnal, Piutang, Dana, Rekonsiliasi, Laporan, Master Data, Periode, Pengguna & Audit (scoped 1 org), Pengaturan | Kelola user (tanpa assign `SUPER_ADMIN`), periode, COA, override klasifikasi, posting/reversal; terisolasi pada 1 organisasi |
| **`ACCOUNTING_OPERATOR`** | Dashboard, Transaksi, Jurnal (Maker), Piutang, Dana, Laporan (view), Master Data, Periode (view), Pengaturan | Impor bank, klasifikasi, buat draft jurnal/invoice/alokasi; **diblokir** approve/post/reverse jurnal, close periode, ekspor laporan, & admin health |
| **`RECONCILER`** | Dashboard, Transaksi (bank view), Jurnal (view), Dana (view), Rekonsiliasi Bank, Laporan (view), Pengaturan | Eksekusi auto-match/manual-match sesi rekonsiliasi; **diblokir** finalize sendiri bila jadi maker, impor bank, dan posting jurnal |
| **`APPROVER`** | Dashboard, Approval & Jurnal, Dana (approve), Rekonsiliasi (approve exception), Laporan (view), Pengaturan | Approve/post jurnal & mutasi dana dari creator lain, approve exception rekonsiliasi; **diblokir** self-approval & create draft |
| **`REPORT_VIEWER`** | Dashboard, Approval & Jurnal (read-only), Dana (view), Rekonsiliasi (view), Laporan Keuangan (view + export), Pengaturan | Melihat 12 laporan, drill-down 4-level, serta ekspor PDF/XLSX; **diblokir** seluruh tab/aksi create, edit, approve, atau impor |
| **`AUDITOR`** | Dashboard, Jurnal (view), Dana (view), Rekonsiliasi (view), Laporan Keuangan (view + export), Pengguna & Audit (`audit.view`), Pengaturan | Akses penuh jejak audit immutable, `/api/v1/admin/system-health`, 12 laporan & ekspor; **diblokir** seluruh aksi mutasi finansial |

---

## 5. Bukti Rekonsiliasi Angka Golden Baseline Juli 2026 (`maarif:verify-reports-juli-2026`)

Eksekusi langsung perintah `php artisan maarif:verify-reports-juli-2026 --no-ansi` pada `2026-12-14` mengonfirmasi **`all_gates_passed: true`** dan **`unexplained_discrepancy: "0.00"`**:

| Pos Laporan / Akun | Nilai Workbook / Kanonikal (Rp) | Nilai Sistem Laporan (Rp) | Varians | Status |
| :--- | ---: | ---: | ---: | :---: |
| **Kas Tunai (`1101` / COA `1110`)** | `96.845.917,00` | `96.845.917,00` | `0,00` | **EXACT MATCH** |
| **Bank BRI Giro 308 (`1105` / COA `1120`)** | `102.043.930,20` | `102.043.930,20` | `0,00` | **EXACT MATCH** |
| **Bank BRI Giro 304 (`1104` / COA `1130`)** | `672.378.216,00` | `672.378.216,00` | `0,00` | **EXACT MATCH** |
| **Bank BRI Tabungan 538 (`1103` / COA `1140`)** | `494.968.241,80` | `494.968.241,80` | `0,00` | **EXACT MATCH** |
| **Total Kas & Bank (`1110`–`1140`)** | `1.366.236.305,00` | `1.366.236.305,00` | `0,00` | **EXACT MATCH** |
| **Piutang Madrasah (`1210`)** | `516.738.078,00` | `516.738.078,00` | `0,00` | **EXACT MATCH** |
| **Total Aktiva Neraca Akhir** | `1.882.974.383,00` | `1.882.974.383,00` | `0,00` | **EXACT MATCH** |
| **Dana Terikat / Alokasi (`21xx`)** *(D-P13-02)* | `1.938.883.482,00` | `1.938.883.482,00` | `0,00` | **EXPLAINED & BALANCED** |
| **Titipan Kas / Unapplied Cash (`2200`)** *(D-P13-03)* | `2.996.500,00` | `2.996.500,00` | `0,00` | **EXPLAINED & BALANCED** |
| **Trial Balance Ending Debit = Kredit** | `2.061.968.981,00` | `2.061.968.981,00` | `0,00` | **BALANCED** |

---

## 6. Rekapitulasi Bukti Eksekusi Pengujian UAT (`P16.2`)

| Suite / Perintah Verifikasi | Hasil Terukur (`2026-12-14`) |
| :--- | :--- |
| `php artisan maarif:verify-reports-juli-2026 --no-ansi` | **PASS** — `all_gates_passed: true`, `12/12` laporan, `402` jurnal, `unexplained_discrepancy: "0.00"` |
| `P137ReportingTieOut` + `P138GoldenGateE2E` + `P141..P146` (SQLite) | **PASS** — **`21/21` tests**, `548` assertions (`56.004 ms`) |
| `PostgreSqlP142..P146` + `P152..P154` (Live PostgreSQL 16.11) | **PASS** — **`12/12` tests**, `325` assertions (`20.405 ms`) |
| `cd frontend; npm test` (Vitest) | **PASS** — **`11/11` files, `42/42` tests** (termasuk 2 regression test UAT-01..04) |
| Live Browser UAT & Playwright (`phase14.e2e.spec.ts`) | **PASS** — `6/6 PASS` (`3.4m`, `0` console/5xx error) + verifikasi ulang live Chrome pada `/funds`, `/receivables`, `/reconciliations`, & `/reports` Drill-Down 4-Level |
| Dual PostgreSQL Cleanliness (`verify_pg_clean.php`) | **PASS** — `maarif_keuangan` & `maarif_keuangan_test` identik (`56` tabel/migrasi, `8/8` trigger `O`, `114` CHECK, `2026-07` `open`) |

### 6.1 Catatan Remediasi UAT Interaktif
Selama uji coba interaktif langsung di browser Chrome terhadap `maarif_keuangan`, ditemukan dan langsung diperbaiki **4 ketidaksesuaian binding field API pada UI**:
1. [FundMasterPanel.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/funds/FundMasterPanel.vue) (`UAT-01`): diselaraskan membaca `allocated`/`committed`/`disbursed`/`returned` dan `reconciliation_status: "BALANCED"` (`Rp 2.160.741.932,00` dialokasikan / `Rp 221.858.450,00` dicairkan / `Rp 1.938.883.482,00` tersedia, pill `Tie-Out 100% Seimbang (21xx)`).
2. [CreditAndAgingPanel.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/receivables/CreditAndAgingPanel.vue) (`UAT-02`): diselaraskan membaca `reconciliation_status: "BALANCED"` (pill `Tie-Out 100% Seimbang (1210)`).
3. [ReconciliationsView.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/reconciliations/ReconciliationsView.vue) (`UAT-03`): diselaraskan membaca `bank_balance`/`book_balance`/`difference` (`Rp 672.378.216,00` Giro 304, `Rp 494.968.241,80` Tabungan 538, `Rp 102.043.930,20` Giro 308, `Rp 96.845.917,00` Kas Tunai, selisih `Rp 0,00`).
4. [ForensicDrillDownDrawer.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/reports/ForensicDrillDownDrawer.vue) (`UAT-04`): diselaraskan merender terstruktur seluruh Level 1–4 dari `ReportDrillDownService` (`account`/`fund`/`receivable`/`journal_entry`/`bank_transaction`, `movements`, dan `evidence_chain`).

---

## 7. Lembar Persetujuan UAT Stakeholder LP Ma’arif NU PCNU Cilacap

> **Status Persetujuan Lapangan:** `[MENUNGGU VERIFIKASI & TANDA TANGAN STAKEHOLDER LP MA'ARIF]`  
> Sistem berstatus teknis **`READY FOR UAT`** dan siap diuji coba langsung oleh pengguna bisnis LP Ma’arif NU PCNU Cilacap.

| Peran Stakeholder | Nama Pejabat / Verifikator | Keputusan (`APPROVED` / `REVISION`) | Tanggal & Tanda Tangan |
| :--- | :--- | :---: | :--- |
| **Ketua LP Ma’arif NU PCNU Cilacap (`ketua@maarif-cilacap.org`)** | _____________________________ | `[ ] APPROVED`  `[ ] REVISION` | _______________________ |
| **Sekretaris LP Ma’arif NU PCNU Cilacap (`sekretaris@maarif-cilacap.org`)** | _____________________________ | `[ ] APPROVED`  `[ ] REVISION` | _______________________ |
| **Staff Keuangan LP Ma’arif NU PCNU Cilacap (`keuangan@maarif-cilacap.org`)** | _____________________________ | `[ ] APPROVED`  `[ ] REVISION` | _______________________ |
