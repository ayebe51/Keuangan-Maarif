# P18.0 BASELINE AUDIT REPORT
## Audit Kesiapan Sistem Pasca Phase 17 (`v1.0.0-rc1` + Iuran Siswa) — Menuju Phase 18 (Modul Absensi Terintegrasi Honor Staff)

**Tanggal Audit:** 2026-12-16  
**Status Fase:** `P18.0` — **STRICTLY READ-ONLY Planning & Architecture Gate**  
**Prinsip:** Nol modifikasi kode backend/frontend, nol migrasi, nol perubahan database/dependency, nol perubahan Git state.

---

## 1. Executive Summary

Audit baseline mengonfirmasi bahwa repositori `ayebe51/Keuangan-Maarif` berada dalam kondisi bersih dan sinkron pasca penyelesaian Phase 17 (*Modul Iuran Siswa & BRIVA*). Seluruh kontrol akuntansi inti (`JournalPostingService`, `journal_entry_sources`, COA kontrol `1210` / `21xx` / `2200`, Golden Baseline Juli 2026) serta paritas dua database PostgreSQL 16.11 berada pada kondisi sehat dan siap menjadi fondasi penambahan **Phase 18 — Modul Absensi Terintegrasi Honor Staff**.

---

## 2. Baseline Repositori, Rute API & Database Live

| Komponen | Hasil Observasi Aktual (`P18.0`) | Bukti / Sumber |
| :--- | :--- | :--- |
| **Git Branch & HEAD** | `main` @ `8446a44` (`docs(phase_17): add P17_8_GOLDEN_GATE_VERIFICATION_REPORT.md and PHASE_17_FINAL_SIGN_OFF_REPORT.md`), working tree bersih | `git log -n 2 --oneline` |
| **PostgreSQL Primary (`maarif_keuangan`)** | `tables=64`, `migrations=60`, `enabled_triggers=11`, `checks=140`, `orgs=1`, `drill_dbs=0` | `check_pg_parity.php` & `maarif:release:preflight --json` |
| **PostgreSQL Test (`maarif_keuangan_test`)** | `tables=64`, `migrations=60`, `enabled_triggers=11`, `checks=140`, `orgs=1`, `drill_dbs=0` | `check_pg_parity.php` |
| **API v1 Endpoints** | `263` route aktif di bawah prefix `/api/v1` | `php artisan route:list --path=api/v1 --json` |
| **Permission & Role RBAC** | `49` permission kanonis (`Permission::ALL_PERMISSIONS`); 7 role kanonis + 3 role operasional (`KETUA`, `SEKRETARIS`, `STAFF_KEUANGAN`) | [Permission.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Organization/Models/Permission.php), [RbacSeeder.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/RbacSeeder.php) |
| **Frontend Navigation (`NAV_ITEMS`)** | `12` item pada 4 grup (`Utama`, `Subledger & Kontrol`, `Pelaporan`, `Administrasi`) dengan arah visual `embrix-obsidian-ember-dark` (`DESIGN.md`) | [navigation.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/router/navigation.ts), [DESIGN.md](file:///d:/apss-source/Keuangan%20maarif/DESIGN.md) |
| **Golden Baseline Juli 2026** | `all_gates_passed: true`, `unexplained_discrepancy: "0.00"`, `402` posted journals, Trial Balance `2,061,968,981.00`, Assets `1,882,974,383.00`, Receivables `516,738,078.00`, Funds `1,938,883,482.00`, `r14_l3_clean: true` | `php artisan maarif:verify-reports-juli-2026 --actor=ketua@maarif-cilacap.org` |
| **Environment Preflight** | `app_env: local`, `trial_balance_balanced: true`, `queue_failed_zero: true`, `r14_l3_clean: true` (status `blocked` semata karena dump backup lokal belum dijalankan ulang di sesi ini + password dev default) | `php artisan maarif:release:preflight --json` |

---

## 3. Audit Titik Integrasi Domain untuk Modul Absensi & Honor Staff

### 3.1 Chart of Accounts (`CoaSeeder.php`)
- **Akun Beban yang Sudah Ada:** `5110` — *Beban Gaji & Kesejahteraan Karyawan* (`account_type: expense`, `normal_balance: debit`, `is_postable: true`, parent `5000 BEBAN`, `sort_order: 94`) telah aktif dan dipakai oleh kategori `OUT-GAJI` pada baseline Juli 2026.
- **Akun Kas & Bank Pencairan:** `1110` (Kas Tunai), `1120` (Bank BRI Giro 308), `1130` (Bank BRI Giro 304), `1140` (Bank BRI Tabungan 538).
- **Celah Kewajiban Penggajian (*Payroll Liability*):** Pada `CoaSeeder.php` belum tersedia akun kewajiban gaji/honor (`2300`) maupun utang potongan pajak/pihak ketiga (`2310`). Penambahan `2300` (*Utang Honor & Gaji Staff*) dan `2310` (*Utang Pajak & Potongan Honor*) di bawah `2000 KEWAJIBAN` diperlukan jika menggunakan arsitektur akrual dua tahap (rekomendasi kanonis).
- **Isolasi Kontrol Akun Eksisting:** `1210` (*Piutang Madrasah*), `2110`–`2150` (*Alokasi Dana*), dan `2200` (*Unapplied Cash*) wajib tetap terisolasi dan tidak boleh disentuh oleh transaksi honor staff.

### 3.2 `Counterparty` & Provenance `JournalEntrySource`
- **`counterparties` (`Counterparty.php`):** Role `Counterparty::ROLE_INTERNAL = 'internal'` sudah ada dalam `Counterparty::ALL_ROLES` dan kolom `counterparties.role` bertipe `varchar(50)` tanpa CHECK constraint sempit, sehingga setiap staff dapat ditautkan ke baris `counterparties` ber-role `'internal'` untuk keseragaman drill-down buku besar dan mutasi bank tanpa mencampur dengan `ROLE_SCHOOL`.
- **`journal_entry_sources` (`chk_je_sources_type`):** Saat ini CHECK constraint `chk_je_sources_type` di PostgreSQL mengizinkan 13 nilai (`business_transaction`, `reversal`, `receivable`, `receivable_allocation`, `payment_receipt`, `credit_balance`, `credit_application`, `receivable_waiver`, `fund_allocation`, `fund_realization`, `fund_return`, `fund_closure`, `reconciliation_adjustment`). Migrasi `P18.1` perlu memperluas constraint ini untuk `'payroll_run'` dan `'payroll_disbursement'`.

### 3.3 Core Journal Engine, Period Lock & Anti-Double-Posting
- **`JournalPostingService::createDraft()` + `post()`:** Sudah menegakkan `created_by !== $user->id` (`SegregationOfDutiesException`), locking `fiscal_periods` terlebih dahulu (`ensureDateInOpenPeriod(..., lockForUpdate: true)`), verifikasi keseimbangan double-entry `BCMath`, serta diperkuat di DB oleh constraint PostgreSQL `chk_journal_entries_maker_checker`, `chk_journal_entries_zero_spoofing`, dan trigger immutability `trg_journal_entries_immutable` / `trg_journal_lines_immutable`.
- **Risiko Double Posting Rekening Koran (`BankTransaction` `OUT` vs `PayrollDisbursement`):** Jika pencairan honor via Bank BRI diposting melalui `PayrollDisbursementService` (`Dr 2300 / Cr 1120`) lalu file rekening koran BRI diimpor di menu *Transaksi & Klasifikasi* (menghasilkan `BusinessTransaction` `OUT-GAJI`), dibutuhkan mekanisme penautan/matching `PayrollDisbursement <-> BusinessTransaction` agar mutasi bank yang sama tidak terposting dua kali (`Dr 5110 / Cr 1120` lagi).

### 3.4 Batasan Permanen (`R14/L3`)
- Entitas `RINCIAN MAKMUR` tetap dikecualikan secara permanen dari seluruh skema, seeder, layanan, laporan, dan pengujian Phase 18.
