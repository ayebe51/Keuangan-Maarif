# RELEASE NOTES — v1.0.0-rc1
## Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Versi Rilis:** `v1.0.0-rc1`  
**Status Rilis:** **`READY FOR UAT`**  
**Tanggal Rilis Kandidat:** 2026-12-14  
**Target Organisasi:** LP Ma’arif NU PCNU Cilacap (`LP-MAARIF-CLP`)

---

## 1. Ringkasan Rilis

`v1.0.0-rc1` adalah kandidat rilis produksi pertama **Sistem Keuangan LP Ma’arif NU PCNU Cilacap** yang dibangun untuk menggantikan pencatatan berbasis spreadsheet Excel manual dengan platform akuntansi multi-tenant *bank-statement-centric*, terproteksi *Maker-Checker* (`DEC-002`), *subledger* Piutang Madrasah (`1210`) & Dana Terikat (`21xx`), rekonsiliasi bank 4 rekening, serta 12 laporan resmi dengan *forensic drill-down* 4 level dan ekspor PDF/XLSX.

Seluruh angka pada periode Golden Baseline **Juli 2026 (`2026-07`)** telah diverifikasi dengan hasil **100% cocok (`unexplained_discrepancy: "0.00"`)**.

---

## 2. Kapabilitas Utama Platform (`Phase 1` – `Phase 16`)

### 2.1 Inti Akuntansi, Kontrol COA & Keamanan Database
- **Single Accounting Core:** Seluruh mutasi buku besar mengalir eksklusif melalui `JournalPostingService` dan `journal_entry_sources` dengan presisi kanonikal `DECIMAL(18,2)` (`BCMath` / `Money` + `BigInt` `useMoney` di frontend).
- **Strict COA Control Isolation:**
  - `1210` (*Piutang Madrasah*) dikelola eksklusif oleh Subledger Piutang.
  - `21xx` (*Dana Terikat / Alokasi*) dikelola eksklusif oleh Subledger Dana; input jurnal manual ke `21xx` ditolak otomatis (`AD-F05` HTTP `422`).
  - `2200` (*Titipan Kas / Unapplied Cash*) diisolasi khusus untuk penerimaan tak teralokasi/tanpa tagihan (`UnappliedCashHandler`).
- **Immutability & Maker-Checker (`DEC-002`):** Blokir self-approval (`created_by === approved_by`) pada layanan, UI, serta **PostgreSQL CHECK constraints** tanpa bypass `SUPER_ADMIN`, disertai **`8/8` trigger database append-only** (`SQLSTATE P0001`) untuk jurnal, audit log, dan buku pembantu.

### 2.2 Operasional Keuangan, Subledger & Pelaporan
- **11 Rute SPA Vue 3 (4 Grup Navigasi):** Dashboard, Transaksi & Klasifikasi, Approval & Jurnal, Piutang Madrasah, Dana & Alokasi, Rekonsiliasi Bank, Laporan Keuangan, Master Data, Periode & Saldo Awal, Pengguna & Audit, dan Pengaturan (Tampilan, Profil & Preferensi).
- **Impor Bank Idempoten & Guard Keamanan Upload:** Mendukung CSV & XLSX (rekening BRI Giro `308`, Giro `304`, Tabungan `538`, dan Kas Tunai `1101`) dengan validasi duplikasi file SHA-256 (`409`) serta penolakan `.xlsx` Zip-Bomb, macro `vbaProject.bin`, dan XXE (`422`).
- **12 Laporan Resmi & Forensic Drill-Down 4 Level:** Dashboard, Buku Bank, Jurnal Umum, Buku Besar, Neraca Saldo, Ringkasan Piutang, Aging Piutang, Alokasi & Realisasi Dana, Ringkasan Rekonsiliasi Bank, Neraca, Arus Kas, dan Rincian Kas Riil, lengkap dengan ekspor **PDF & XLSX** dan penelusuran dari laporan -> jurnal -> transaksi bisnis -> baris sumber bank mentah.
- **3 Peran Operasional Resmi & Pemisahan Maker-Checker (`DEC-002`):** `KETUA` (monitoring eksekutif + approval cadangan), `SEKRETARIS` (checker utama, tutup buku, manajemen pengguna & audit), dan `STAFF_KEUANGAN` (operasional maker penuh tanpa approval/posting/close/user admin) — dilengkapi fitur ubah kata sandi mandiri (`POST /api/v1/auth/change-password`) dan proteksi anti-lockout/anti-hard-delete pengguna bersejarah. *(7 peran teknis lama tetap dipertahankan di kode untuk backward-compatibility test suite, sementara 5 akun demo lama dinonaktifkan secara aman pada database utama).*

### 2.3 Hardening Produksi & Utilitas Operasional (`Phase 15` & `Phase 16`)
- **Performa & Keamanan API:** `8` indeks komposit tenant PostgreSQL (Migrasi #56), named rate limiters (`auth-login`, `bank-import`, `batch-mutation`, `report-export`), token Sanctum TTL `480` menit, HTTP security headers global (`nosniff`, `DENY`, CSP, `no-store`, conditional HSTS, `TRUSTED_PROXIES`), dan structured JSON logs (`json_structured`, `security`, `jobs`).
- **Endpoint & Command Operasional (`12` Perintah `maarif:*`):** Termasuk `GET /api/v1/health`, `GET /api/v1/admin/system-health`, `POST /api/v1/auth/change-password`, `maarif:users:provision-operational`, `maarif:queue:health`, `maarif:queue:prune-failed`, `maarif:db:backup` (GFS harian `02:00 WIB`), `maarif:db:restore-drill` (RTO terukur `3.894 ms`), dan `maarif:release:preflight` (termasuk deteksi kata sandi default lemah).

---

## 3. Batasan Permanen & Ruang Lingkup (`R14/L3`)

1. **Pengecualian Permanen `RINCIAN MAKMUR` (`R14/L3`):** Entitas dan sheet `RINCIAN MAKMUR` dikeluarkan selamanya dari skema, migrasi, seeder, parser bank, maupun laporan. Workbook yang hanya atau ikut menyertakan sheet tersebut ditolak atau dibersihkan sesuai kebijakan.
2. **Dataset Baseline Resmi (`L4`):** Periode **Juli 2026 (`2026-07`)** merupakan satu-satunya dataset golden resmi (`402` jurnal terposting, Aktiva `Rp 1.882.974.383,00`, Kas & Bank `Rp 1.366.236.305,00`). Draft Maret 2026 tidak digunakan sebagai baseline rilis.
3. **Penguncian Open Decisions (`D1`–`D12`):** Selama UAT, sistem beroperasi dengan *Safe Default* konservatif ([RELEASE_AUDIT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_16/RELEASE_AUDIT.md) §5) hingga ditandatangani resmi oleh Accounting Owner / Bendahara LP Ma’arif.

---

## 4. Metrik Kualitas Terverifikasi (`v1.0.0-rc1`)

| Metrik | Hasil |
| :--- | :--- |
| **API Surface & Database Migrations** | `236` endpoint `/api/v1/*`, `56` tabel & `56` migrasi PostgreSQL 16.11 |
| **Database Hardening Controls** | `8/8` trigger immutability aktif (`O`), `114` CHECK constraints |
| **Backend PHPUnit Full Suite** | `883/883 PASS` (`6.825` assertions, `0` failed, `0` skipped) |
| **Frontend Vitest & TypeScript** | `vue-tsc` `0` error, Vitest `46/46 PASS` (`12` files), `vite build` PASS |
| **RYUX UI Design Compliance** | `98 files scanned: 0 fail, 0 warn` |
| **12 Official Reports Tie-Out (Juli 2026)** | `all_gates_passed: true`, `unexplained_discrepancy: "0.00"` |
| **PostgreSQL Restore Drill RTO** | `3.894 ms` (`maarif_keuangan` dump, `cleaned_up: true`) |

---

## 5. Checklist Ringkas Cutover ke Produksi

1. Siapkan `backend/.env` dari [backend/.env.example](file:///d:/apss-source/Keuangan%20maarif/backend/.env.example) (`APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...`, `LOG_CHANNEL=json_structured`, `TRUSTED_PROXIES`).
2. Pastikan tanda tangan stakeholder pada [UAT_REPORT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_16/UAT_REPORT.md) & konfirmasi `D1`–`D12` pada [RELEASE_AUDIT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_16/RELEASE_AUDIT.md) sudah lengkap.
3. Jalankan SOP deployment, Supervisor worker, cron scheduler, dan `php artisan maarif:release:preflight --strict-prod --json` sesuai [RUNBOOK.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_16/RUNBOOK.md).
