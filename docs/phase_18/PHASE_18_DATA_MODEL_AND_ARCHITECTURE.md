# PHASE 18 DATA MODEL & ACCOUNTING ARCHITECTURE
## Modul Absensi Terintegrasi Honor Staff
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Acuan:** [P18_0_BASELINE_REPORT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_18/P18_0_BASELINE_REPORT.md), `AGENTS.md`, `docs/decisions/OPEN_DECISIONS.md`

---

## 1. Prinsip Arsitektur & Invarian Non-Negosiasi

1. **Single Accounting Core (Zero Second GL Engine):**
   - Seluruh mutasi jurnal akrual pengakuan beban honor dan pencairan kas/bank **100% diposting melalui `JournalPostingService::createDraft()` dan `JournalPostingService::post()`** serta ditautkan secara kanonikal di `journal_entry_sources`.
2. **Isolasi Akun Kontrol:**
   - Akun `1210` (*Piutang Madrasah*), `21xx` (*Fund Subledger*), dan `2200` (*Unapplied Cash*) mutlak terisolasi.
   - Akun **`2300` (*Utang Honor & Gaji Staff*)** berlaku sebagai akun kontrol *Payroll Subledger* (diblokir untuk jurnal manual langsung melalui endpoint jurnal umum agar saldo subledger honor selalu seimbang 0,00 terhadap GL `2300`).
   - Akun **`5110` (*Beban Gaji & Kesejahteraan Karyawan*)** menjadi akun beban default untuk komponen honorarium.
3. **Strict Maker-Checker (`DEC-002`) tanpa Bypass `SUPER_ADMIN`:**
   - Penetapan/perubahan skema honor (`honor_schemes`), pengesahan assignment honor individu (`staff_honor_assignments`), finalisasi/pengesahan rekap absensi (`attendance_periods`), pengesahan & posting batch honor (`payroll_runs`), dan pencairan honor (`payroll_disbursements`) menegakkan `created_by <> approved_by` di **service layer** maupun **PostgreSQL `CHECK` constraints**.
4. **Zero-Float Monetary Precision:**
   - Seluruh nominal dan tarif menggunakan `DECIMAL(18,2)` + `BCMath`/`Money` di backend (`0` cast `(float)`/`(double)`/`floatval()`), serta `BigInt` (`useMoney.ts`) di frontend.
5. **Server-Authoritative Calculation & Immutability:**
   - Klien dilarang mengirim total bersih/bruto untuk disimpan langsung; seluruh kalkulasi honor dihitung ulang oleh server (`PayrollCalculationService`) dari komponen honor sah dan rekap absensi terverifikasi.
   - Periode absensi berstatus `locked`, `payroll_runs` berstatus `approved`/`partially_disbursed`/`disbursed`, serta `payroll_disbursements` berstatus `posted` dilindungi oleh **trigger immutability PostgreSQL**.

---

## 2. Rancangan Skema Database Baru (`P18.1`)

Seluruh tabel baru wajib memiliki `organization_id` (`FK organizations CASCADE`), kompatibel **SQLite + PostgreSQL 16.11**, dan memiliki constraint integritas di level database.

### 2.1 Master Staff (`staff_profiles`)

| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations` | Tenant owner |
| `counterparty_id` | `foreignId -> counterparties` | Relasi wajib ke `counterparties` (`role = 'internal'`), auto-provisioned untuk keseragaman GL & mutasi bank |
| `user_id` | `foreignId -> users` nullable | Opsional tautan ke akun login internal (untuk melihat slip honor pribadi) |
| `employee_code` | `varchar(40)` | NIP / Kode Pegawai; unique `(organization_id, employee_code)` |
| `nik` | `varchar(30)` nullable | NIK KTP (opsional untuk administrasi/pajak) |
| `full_name` | `varchar(150)` | Nama lengkap beserta gelar |
| `position_title` | `varchar(100)` | Jabatan (mis. `Staff Administrasi`, `Staff Keuangan`, `Teknisi IT`, `Office Boy`) |
| `unit_name` | `varchar(100)` nullable | Unit / Bagian kerja |
| `employment_type` | `varchar(30)` | `tetap`, `kontrak`, `honorer`, `magang` (PG CHECK) |
| `join_date` | `date` | Tanggal mulai tugas |
| `end_date` | `date` nullable | Tanggal nonaktif/berakhir (`CHECK end_date IS NULL OR end_date >= join_date`) |
| `work_days_per_week` | `smallInteger default 5` | Hari kerja standar per minggu (`5` atau `6`, PG CHECK) |
| `bank_name` | `varchar(80)` nullable | Contoh: `BRI`, `BSI` |
| `bank_account_number` | `varchar(50)` nullable | Nomor rekening pencairan |
| `bank_account_holder` | `varchar(150)` nullable | Nama pemilik rekening |
| `npwp` | `varchar(30)` nullable | Opsional NPWP |
| `ptkp_status` | `varchar(20) default 'TK/0'` | Status PTKP (`TK/0`..`K/3`) |
| `is_active` | `boolean default true` | Status aktif pegawai |
| `created_by`, `updated_by` | `foreignId -> users` nullable | Jejak audit |

### 2.2 Master Komponen Honor (`honor_components`)

| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations` | Tenant owner |
| `code` | `varchar(40)` | Contoh: `HP-POKOK`, `TJ-HADIR`, `TJ-TRANSPORT`, `TJ-JABATAN`, `LB-LEMBUR`, `TL-TUGAS_LUAR`, `POT-TERLAMBAT`, `POT-ALPA`, `POT-PAJAK`, `POT-LAIN` |
| `name` | `varchar(150)` | Nama komponen pada slip honor |
| `component_type` | `varchar(20)` | `earning`, `deduction` (PG CHECK) |
| `deduction_category` | `varchar(30)` nullable | Untuk `deduction`: `attendance_penalty` (mengurangi beban `5110`), `tax_withholding` (kredit `2310`), `third_party_withholding` (kredit `2310`), `other_deduction` |
| `calculation_mode` | `varchar(30)` | `fixed_monthly`, `per_attendance_day`, `per_tugas_luar_day`, `per_overtime_hour`, `per_late_occurrence`, `per_late_minute`, `per_alpa_day`, `manual_adjustment` (PG CHECK) |
| `default_amount` | `decimal(18,2) default 0` | Tarif default komponen (`>= 0`) |
| `expense_account_id` | `foreignId -> accounts` | Default `5110` (untuk `earning`), atau `2310` (untuk `tax_withholding`/`third_party_withholding`) |
| `is_taxable` | `boolean default false` | Penanda objek pajak |
| `sort_order` | `integer default 0` | Urutan tampil pada slip honor |
| `is_active` | `boolean default true` | Status aktif komponen |

### 2.3 Skema & Penetapan Honor Berversi (`honor_schemes`, `honor_scheme_items`, `staff_honor_assignments`)

- **`honor_schemes`**:
  - `id`, `organization_id`, `code`, `name`, `description`, `effective_from`, `effective_to`, `status` (`draft`, `pending_approval`, `active`, `retired` — PG CHECK), `created_by`, `approved_by`, `approved_at`, `rejection_reason`.
  - **PG CHECK (`DEC-002`):** `(approved_by IS NULL OR approved_by <> created_by)`.
- **`honor_scheme_items`**:
  - `id`, `organization_id`, `honor_scheme_id -> honor_schemes CASCADE`, `honor_component_id -> honor_components RESTRICT`, `amount DECIMAL(18,2)` (`>= 0`), `notes`, unique `(honor_scheme_id, honor_component_id)`.
- **`staff_honor_assignments`**:
  - `id`, `organization_id`, `staff_profile_id -> staff_profiles CASCADE`, `honor_scheme_id -> honor_schemes RESTRICT`, `effective_from`, `effective_to`, `custom_overrides` (JSONB/text untuk penyesuaian nominal komponen spesifik per individu jika berbeda dari skema template), `status` (`draft`, `pending_approval`, `active`, `superseded` — PG CHECK), `created_by`, `approved_by`, `approved_at`.
  - **PG CHECK (`DEC-002`):** `(approved_by IS NULL OR approved_by <> created_by)`.

### 2.4 Periode & Catatan Absensi (`attendance_periods`, `attendance_records`)

- **`attendance_periods`**:
  - `id`, `organization_id`, `code` (`ATT-YYYYMM`), `name` (`Absensi Desember 2026`), `period_year`, `period_month`, `start_date`, `end_date`, `fiscal_period_id nullable -> fiscal_periods`, `standard_working_days` (`smallInteger`), `status` (`open`, `submitted`, `approved`, `locked` — PG CHECK), `created_by`, `submitted_by`, `submitted_at`, `approved_by`, `approved_at`, `locked_at`.
  - Unique `(organization_id, period_year, period_month)`.
  - **PG CHECK (`DEC-002`):** `(approved_by IS NULL OR (created_by <> approved_by AND COALESCE(submitted_by, created_by) <> approved_by))`.
- **`attendance_records`**:
  - `id`, `organization_id`, `attendance_period_id -> attendance_periods CASCADE`, `staff_profile_id -> staff_profiles RESTRICT`, `attendance_date`, `status` (`hadir`, `terlambat`, `izin`, `sakit`, `cuti`, `alpa`, `tugas_luar`, `libur` — PG CHECK), `check_in_at nullable`, `check_out_at nullable`, `late_minutes integer default 0`, `overtime_hours decimal(6,2) default 0`, `is_half_day boolean default false`, `notes nullable`, `evidence_path nullable`, `import_source varchar(30) default 'manual'`, `created_by`, `updated_by`.
  - Unique `(organization_id, attendance_period_id, staff_profile_id, attendance_date)`.
  - **PG CHECK:** `late_minutes >= 0`, `overtime_hours >= 0 AND overtime_hours <= 24`.
  - **PG Trigger (`trg_attendance_lock_guard`):** Menolak `INSERT/UPDATE/DELETE` pada `attendance_records` apabila `attendance_periods.status IN ('approved', 'locked')`.

### 2.5 Batch Honorarium & Item Slip (`payroll_runs`, `payroll_run_items`, `payroll_run_item_lines`)

- **`payroll_runs`**:
  - `id`, `organization_id`, `run_number` (`HNR-YYYYMM-NNN`, unique per org), `attendance_period_id -> attendance_periods RESTRICT`, `fiscal_period_id -> fiscal_periods RESTRICT`, `accrual_date`, `description`, `staff_count`, `total_gross_amount DECIMAL(18,2)`, `total_penalty_amount DECIMAL(18,2)`, `total_recognized_expense DECIMAL(18,2)`, `total_withholding_amount DECIMAL(18,2)`, `total_net_payable DECIMAL(18,2)`, `total_disbursed_amount DECIMAL(18,2) default 0`, `status` (`draft`, `pending_approval`, `approved`, `partially_disbursed`, `disbursed`, `cancelled`), `journal_entry_id nullable -> journal_entries`, `idempotency_key nullable`, `created_by`, `approved_by`, `approved_at`, `cancelled_by`, `cancelled_at`, `cancellation_reason`.
  - **PG CHECK (`DEC-002`):** `(approved_by IS NULL OR approved_by <> created_by)`, `total_disbursed_amount >= 0 AND total_disbursed_amount <= total_net_payable`.
  - **Partial Unique Guard:** Satu `attendance_period_id` hanya boleh memiliki 1 `payroll_run` aktif (`WHERE status NOT IN ('cancelled')`), mencegah *double payroll* pada bulan yang sama!
  - **PG Immutability Trigger:** Setelah `status IN ('approved', 'partially_disbursed', 'disbursed')`, nominal bruto/neto, tanggal akrual, dan `journal_entry_id` terkunci permanen; hanya `total_disbursed_amount` dan transisi ke `partially_disbursed` / `disbursed` yang diizinkan oleh `PayrollDisbursementService`.
- **`payroll_run_items`**:
  - `id`, `organization_id`, `payroll_run_id -> payroll_runs CASCADE`, `staff_profile_id -> staff_profiles RESTRICT`, `staff_honor_assignment_id nullable -> staff_honor_assignments`, `slip_number` (`SLIP-YYYYMM-NNN`), ringkasan absensi snapshot (`days_hadir`, `days_terlambat`, `total_late_minutes`, `days_izin`, `days_sakit`, `days_cuti`, `days_alpa`, `days_tugas_luar`, `total_overtime_hours`, `effective_attendance_days`), `gross_earning_amount DECIMAL(18,2)`, `attendance_penalty_amount DECIMAL(18,2)`, `recognized_expense_amount DECIMAL(18,2)`, `withholding_amount DECIMAL(18,2)`, `net_payable_amount DECIMAL(18,2)`, `disbursed_amount DECIMAL(18,2) default 0`, `payment_status` (`unpaid`, `partial`, `paid`).
  - Unique `(payroll_run_id, staff_profile_id)` & `(organization_id, slip_number)`.
- **`payroll_run_item_lines`**:
  - `id`, `organization_id`, `payroll_run_item_id -> payroll_run_items CASCADE`, `honor_component_id -> honor_components RESTRICT`, `component_code`, `component_name`, `component_type`, `deduction_category`, `calculation_mode`, `quantity DECIMAL(10,2)`, `unit_rate DECIMAL(18,2)`, `line_amount DECIMAL(18,2)`, `account_id -> accounts`.

### 2.6 Pencairan Honor & Rekonsiliasi Mutasi Bank (`payroll_disbursements`, `payroll_disbursement_items`)

- **`payroll_disbursements`**:
  - `id`, `organization_id`, `disbursement_number` (`PCN-YYYYMM-NNN`, unique per org), `payroll_run_id -> payroll_runs RESTRICT`, `bank_account_id -> bank_accounts RESTRICT` (`1110` Kas atau `1120/1130/1140` Bank BRI), `disbursement_date`, `payment_method` (`bank_transfer`, `cash`), `total_amount DECIMAL(18,2)`, `reference_no nullable`, `notes nullable`, `status` (`draft`, `pending_approval`, `posted`, `cancelled`), `journal_entry_id nullable -> journal_entries`, `matched_business_transaction_id nullable -> business_transactions`, `idempotency_key nullable`, `created_by`, `approved_by`, `approved_at`.
  - **PG CHECK (`DEC-002`):** `(approved_by IS NULL OR approved_by <> created_by)`, `total_amount > 0`.
- **`payroll_disbursement_items`**:
  - `id`, `organization_id`, `payroll_disbursement_id -> payroll_disbursements CASCADE`, `payroll_run_item_id -> payroll_run_items RESTRICT`, `amount DECIMAL(18,2)` (`> 0`), unique `(payroll_disbursement_id, payroll_run_item_id)`.

---

## 3. Aturan Kalkulasi Absensi → Honor (`PayrollCalculationService`)

Seluruh rumus dijalankan server-side memakai `Money` / `BCMath`:

1. **Komponen `earning`:**
   - `fixed_monthly`: `1.00 × tarif` (berlaku untuk staff berstatus aktif; tidak hangus oleh izin/sakit/cuti).
   - `per_attendance_day`: `(days_hadir + days_terlambat + days_tugas_luar) × tarif` *(kehadiran setengah hari dihitung `0.50` jika `is_half_day = true`)*. Catatan: `terlambat` dan `tugas_luar` tetap dihitung hadir agar hak makan/transport hari tersebut tidak hilang dua kali ketika komponen penalti terlambat juga diterapkan.
   - `per_tugas_luar_day`: `days_tugas_luar × tarif` (tambahan uang saku/transport tugas luar).
   - `per_overtime_hour`: `total_overtime_hours × tarif`.
2. **Komponen `deduction`:**
   - `per_late_occurrence`: `days_terlambat × tarif`.
   - `per_late_minute`: `total_late_minutes × tarif`.
   - `per_alpa_day`: `days_alpa × tarif`.
   - `manual_adjustment`: kuantitas `1.00 × nilai penyesuaian` (misal PPh 21, iuran internal, atau rapel koreksi).
3. **Rumus Akuntansi Berbasis Integritas:**
   - `recognized_expense_amount = max(0.00, gross_earning_amount - attendance_penalty_amount)` *(potongan absensi/alpa mengurangi beban gaji yang benar-benar menjadi hak karyawan, sehingga `5110` tidak membengkak oleh beban fiktif)*.
   - `net_payable_amount = max(0.00, recognized_expense_amount - withholding_amount)`.

---

## 4. Arsitektur Akuntansi & Pencegahan Double-Posting Bank

### 4.1 Model Akrual Dua Tahap (Rekomendasi Safe Default — `OD-P18-01`)

| Tahap | Aktor & Kontrol | Jurnal Akuntansi (`JournalPostingService`) | Efek Subledger & Laporan |
| :--- | :--- | :--- | :--- |
| **1. Pengesahan Batch Honor** (`PayrollRunService::approveAndPost`) | Maker (`STAFF_KEUANGAN`) ajukan; Checker (`SEKRETARIS`/`KETUA`, `!== Maker`) sahkan. Lock `fiscal_periods` pertama. | `Dr 5110` Beban Gaji & Kesejahteraan Karyawan = `recognized_expense`<br>`Cr 2300` Utang Honor Staff = `net_payable`<br>`Cr 2310` Utang Pajak/Potongan *(bila > 0)* = `withholding` | Beban `5110` diakui tepat pada bulan periode berjalan; `2300` bertambah sebesar hak bersih seluruh staff; periode absensi terkunci menjadi `locked`. |
| **2. Pencairan Honor** (`PayrollDisbursementService::approveAndPost`) | Maker (`STAFF_KEUANGAN`) buat draft pencairan (`1110` Kas atau `1120/1130/1140` Bank); Checker (`!== Maker`) sahkan. Lock `fiscal_periods` pertama. | `Dr 2300` Utang Honor Staff = `total_amount`<br>`Cr 11xx` Kas Tunai / Rekening Bank = `total_amount` | `2300` berkurang hingga `0.00` setelah seluruh slip lunas; Buku Kas/Bank & Arus Kas mencatat arus kas keluar riil. |

> **Alternatif Cash-Basis (`OD-P18-01` Opsi B):** Tidak membentuk `2300` di tahap 1; jurnal `Dr 5110 / Cr 11xx` baru tercipta saat pencairan. *Kelemahan:* jika rekap absensi Juli baru cair awal Agustus, beban gaji Juli baru tercatat di Agustus dan neraca Juli tidak mencerminkan kewajiban gaji yang sudah jatuh tempo.

### 4.2 Rekonsiliasi Kontrol `2300` & Anti-Double-Posting Mutasi Bank `OUT`
- **`PayrollGlReconciliationService`:** Memverifikasi `SUM(payroll_run_items.net_payable_amount - disbursed_amount)` (untuk run yang sudah `approved`) == saldo kredit bersih akun `2300` per `asOfDate`. Dijalankan sebagai gate di `FiscalPeriodService::closePeriod()` (`OD-P18-04`).
- **Anti-Double-Posting Mutasi Rekening Koran BRI:** Apabila `PayrollDisbursement` sudah diposting (`Dr 2300 / Cr 1120`) lalu bendahara mengimpor rekening koran BRI (`OUT-GAJI`), petugas dapat menautkan `BusinessTransaction` mutasi bank tersebut ke `PayrollDisbursement` (`matched_business_transaction_id`) yang status transaksinya berubah menjadi `matched_external_settlement` sehingga **diblokir untuk diposting ulang ke `5110`**, namun tetap valid untuk pencocokan pada modul **Rekonsiliasi Bank Phase 10**!
