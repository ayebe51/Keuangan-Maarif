# PHASE 16 UAT & RELEASE VERIFICATION MATRIX
## Sistem Keuangan LP Ma’arif NU PCNU Cilacap

Dokumen ini menetapkan matriks verifikasi formal **Phase 16 — UAT & Release** (`UAT-P16-01` s.d. `UAT-P16-16`) yang mencakup kesiapan konfigurasi rilis, skenario *User Acceptance Testing* (UAT) seluruh 7 role RBAC & 12 laporan resmi Juli 2026, audit kebijakan akuntansi (`D1`–`D12`, `L1`–`L5`), serta kelengkapan seluruh artefak rilis (`UAT_REPORT.md`, `RELEASE_AUDIT.md`, `RUNBOOK.md`, `RELEASE_NOTES.md`) menuju status **`READY FOR UAT`**.

---

| ID | Domain / Skenario UAT & Rilis | Aktor / Subjek | Kriteria Lulus (Acceptance Criteria) | Subfase |
| :---: | :--- | :--- | :--- | :---: |
| **`UAT-P16-01`** | Production Environment Template Completeness (`GAP-P16-01`) | DevOps / Tech Lead | `backend/.env.example` memuat seluruh variabel PostgreSQL, Sanctum TTL, CORS, structured logging, backup GFS, queue, dan proxy tanpa kredensial asli | `P16.1` |
| **`UAT-P16-02`** | Automated Release Preflight Audit (`GAP-P16-02`) | DevOps / `SUPER_ADMIN` | `php artisan maarif:release:preflight --json` memverifikasi PostgreSQL, `56` migrasi, `8/8` trigger `O`, `114+` CHECK, queue healthy, backup terbaru SHA-256 valid, `R14/L3` clean, dan `--strict-prod` mendeteksi `APP_DEBUG=true`/`APP_ENV=local` | `P16.1` |
| **`UAT-P16-03`** | Autentikasi, Session Expiry & Rate Limit Guard | Seluruh 7 Role | Login valid sukses, kredensial salah menampilkan feedback jelas (`401`), brute-force terblokir `429` + `Retry-After`, logout mencabut token | `P16.2` |
| **`UAT-P16-04`** | Matriks Otorisasi 7 Role RBAC & Isolasi Tenant | `SUPER_ADMIN` s.d. `AUDITOR` | Menu, aksi mutasi, dan akses API sesuai matriks 7 role; akses lintas organisasi ditolak keras (`403`/`404`) | `P16.2` |
| **`UAT-P16-05`** | Impor Mutasi Bank Idempoten & Guard Upload | `ACCOUNTING_OPERATOR` | Upload CSV/XLSX sah terproses, duplikasi file ditolak `409`, file korup/Zip-Bomb/Macro/XXE dan sheet `RINCIAN MAKMUR` ditolak `422` | `P16.2` |
| **`UAT-P16-06`** | Klasifikasi Transaksi & Transfer Pairing (`D-P13-04`) | `ACCOUNTING_OPERATOR` | Aturan Kredit=IN / Debet=OUT (`L2`), MI Darwata=Payer (`L1`), pairing transfer internal Rp 450 jt net Rp 0,00 tanpa inflasi P&L | `P16.2` |
| **`UAT-P16-07`** | Maker-Checker Posting (`DEC-002`) & Blokir `AD-F05` | `OPERATOR` + `APPROVER` + `SUPER_ADMIN` | Self-approval ditolak keras (termasuk `SUPER_ADMIN`); pembuatan jurnal manual langsung ke akun `21xx` ditolak `AD-F05`; jurnal posted immutable (koreksi hanya via reversal) | `P16.2` |
| **`UAT-P16-08`** | Siklus Piutang Madrasah (`1210`) & Unapplied Cash (`2200`) | `OPERATOR` + `APPROVER` | Saldo AR `1210` = `Rp 516.738.078,00` tie-out 100% ke GL; overpayment/pembayaran tanpa invoice (kode `1315`, `Rp 2.996.500,00`) terisolasi di `2200` | `P16.2` |
| **`UAT-P16-09`** | Siklus Dana Terikat / Alokasi (`21xx`) | `OPERATOR` + `APPROVER` | Saldo carrying `21xx` = `Rp 1.938.883.482,00` tie-out 100% ke GL & subledger tanpa override manual | `P16.2` |
| **`UAT-P16-10`** | Rekonsiliasi Bank 4 Rekening & Period Lock Gate | `RECONCILER` + `APPROVER` | 4 rekonsiliasi Juli 2026 selesai dengan selisih `0.00`; kontrol Kas Tunai `1101` terdokumentasi (`D-P13-05`); period close mensyaratkan tie-out `1210` & `21xx` | `P16.2` |
| **`UAT-P16-11`** | 12 Laporan Resmi Juli 2026, Drill-Down 4-Level & Ekspor | `REPORT_VIEWER` + `AUDITOR` | 12/12 laporan resmi lulus (`unexplained_discrepancy: "0.00"`), Aktiva `Rp 1.882.974.383,00`, Kas & Bank `Rp 1.366.236.305,00`, drill-down 4-level & ekspor PDF/XLSX HTTP `200` | `P16.2` |
| **`UAT-P16-12`** | Audit Trail Immutable & System Health Telemetry | `AUDITOR` + `SUPER_ADMIN` | Jejak audit tidak dapat diubah/dihapus (trigger PG aktif), endpoint `/api/v1/admin/system-health` tampil akurat untuk admin/auditor dan `403` bagi operator | `P16.2` |
| **`UAT-P16-13`** | Konsolidasi Audit Rilis & Lock Sheet `D1`–`D12` (`GAP-P16-04`) | Accounting Owner & Tech Lead | `docs/phase_16/RELEASE_AUDIT.md` mendokumentasikan status seluruh 12 *Open Decisions* (`D1`–`D12`), 5 *Locked Decisions* (`L1`–`L5`), audit 20-Risk P14 & 16-Control P15 | `P16.3` |
| **`UAT-P16-14`** | Operational & Disaster Recovery Runbook (`GAP-P16-05`) | SysAdmin / Operator | `docs/phase_16/RUNBOOK.md` memuat SOP Nginx/TLS/HSTS, PHP-FPM, queue worker, scheduler cron, backup/restore drill (RTO `3.894 ms`), tutup buku, dan incident response | `P16.4` |
| **`UAT-P16-15`** | Official Release Notes `v1.0.0-rc1` (`GAP-P16-06`) | Release Manager / Stakeholder | `docs/phase_16/RELEASE_NOTES.md` lengkap mencakup fitur 16 fase, statistik kualitas, batasan permanen (`R14/L3`), dan panduan cutover | `P16.5` |
| **`UAT-P16-16`** | Final Release Golden Gate & Dual PG Cleanliness | QA / Tech Lead | Full PHPUnit `0` fail/skip, `maarif:release:preflight` PASS, `maarif:verify-reports-juli-2026` PASS, Pint PASS, Frontend `typecheck`/Vitest/`build`/RYUX PASS, dual PG bersih, status akhir **`READY FOR UAT`** | `P16.6` |
