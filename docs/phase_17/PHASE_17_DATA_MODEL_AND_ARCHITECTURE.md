# PHASE 17 DATA MODEL & ACCOUNTING ARCHITECTURE
## Modul Iuran Siswa & Integrasi BRI Smart Billing (BRIVA)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Acuan:** [P17_0_BASELINE_REPORT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/P17_0_BASELINE_REPORT.md), `AGENTS.md`, `docs/decisions/OPEN_DECISIONS.md`

---

## 1. Prinsip Arsitektur & Invarian Non-Negosiasi

1. **Perluasan Phase 8 Receivables (Zero Parallel Subledger):**
   - Seluruh tagihan Iuran Siswa disimpan sebagai entitas kanonikal `receivables` + `invoice_items` + `receivable_ledger_entries` pada akun kontrol **`1210` (*Piutang Madrasah*)**, dan seluruh kelebihan bayar (*overpayment*) masuk ke `counterparty_credit_balances` pada akun kontrol **`2200` (*Unapplied Cash*)**.
   - `SubledgerGlReconciliationService` dan `FiscalPeriodService::closePeriod()` otomatis menjaga keseimbangan `1210` dan `2200` tanpa perubahan rumus inti tutup buku.
2. **Single Accounting Core:**
   - Penerbitan tagihan massal (*issue batch*), pelunasan multi-bulan, pencocokan BRIVA, dan waiver **100% memanggil `InvoiceService`, `PaymentReceiptService`, `PaymentAllocationEngine`, `ReceivableWaiverService`, dan `JournalPostingService`**.
3. **Presisi Moneter & Zero Float:**
   - Tarif (`Rp 250`, `350`, `500`, `700`, `1.000`) dan seluruh kalkulasi menggunakan `DECIMAL(18,2)` + `BCMath` / `Money` di backend, serta `BigInt` (`useMoney.ts`) di frontend.
4. **Strict Maker-Checker (`DEC-002`) tanpa Bypass `SUPER_ADMIN`:**
   - Penetapan tarif (`tariff_versions`), pengesahan jumlah siswa per semester (`school_student_enrollments`), dan pengesahan/penerbitan batch tagihan (`tuition_billing_batches`) menerapkan `created_by <> approved_by` baik di layer service maupun **PostgreSQL CHECK constraints**.

---

## 2. Rancangan Skema Database Baru & Ekstensi (`P17.1`)

Seluruh tabel baru wajib memiliki `organization_id` (`FK organizations CASCADE`), kompatibel **SQLite + PostgreSQL 16.11**, dan diberi indeks tenant-aware.

### 2.1 `school_profiles` (Ekstensi Master Madrasah `counterparties` `role = 'school'`)

| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations` | Tenant owner |
| `counterparty_id` | `foreignId -> counterparties` | Unique `(organization_id, counterparty_id)` |
| `school_level` | `varchar(20)` | `RA`, `MI`, `SD`, `MTS`, `SMP`, `MA`, `SMA`, `SMK` (PG CHECK) |
| `affiliation_status` | `varchar(20)` | `murni`, `afiliasi` (PG CHECK) |
| `district_name` | `varchar(100)` nullable | Nama Kecamatan (mis. `Nusawungu`, `Cipari`, `Majenang`) |
| `region_group` | `varchar(50)` nullable | Kelompok wilayah (mis. `Wilayah Timur`, `Wilayah Barat`) |
| `headmaster_name` | `varchar(150)` nullable | Nama Kepala Madrasah/Sekolah |
| `headmaster_phone` | `varchar(30)` nullable | Nomor HP Kepala / Bendahara Madrasah |
| `briva_customer_id` | `varchar(50)` nullable | ID Pelanggan BRI Smart Billing; unique partial `(organization_id, briva_customer_id)` saat `NOT NULL` |
| `briva_group_id` | `varchar(20)` nullable | `36684` (`MI`), `36685` (`MTs / SMP`), `36686` (`MA / SMA / SMK`) |
| `briva_group_name` | `varchar(50)` nullable | Label grup BRIVA |
| `briva_number` | `varchar(30)` nullable | Nomor VA BRIVA (mis. `168100469100079`); unique partial `(organization_id, briva_number)` saat `NOT NULL` |
| `briva_registration_no` | `varchar(30)` nullable | Nomor Registrasi BRIVA (default `1234`) |
| `briva_email_status` | `varchar(50)` nullable | Status validasi email portal BRIVA |
| `is_active` | `boolean default true` | Status aktif madrasah peserta iuran |
| `created_by`, `updated_by` | `foreignId -> users` nullable | Jejak audit pembuat/pengubah |

### 2.2 `academic_years` (Master Tahun Pelajaran)

| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations` | Tenant owner |
| `code` | `varchar(20)` | Contoh: `2024/2025`, `2025/2026`; unique `(organization_id, code)` |
| `name` | `varchar(100)` | Contoh: `Tahun Pelajaran 2025/2026` |
| `start_date` | `date` | Contoh: `2025-07-01` |
| `end_date` | `date` | Contoh: `2026-06-30` (`CHECK end_date > start_date`) |
| `is_active` | `boolean default true` | Penanda TP aktif |
| `created_by` | `foreignId -> users` nullable | Pembuat |

### 2.3 `school_student_enrollments` (Data Siswa per Madrasah per Semester — Maker-Checker)

| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations` | Tenant owner |
| `counterparty_id` | `foreignId -> counterparties` | Madrasah terkait |
| `academic_year_id` | `foreignId -> academic_years` | Tahun pelajaran |
| `semester` | `smallInteger` | `1` (Jul–Des) atau `2` (Jan–Jun); `CHECK semester IN (1, 2)` |
| `grade_counts` | `json` / `jsonb` | Rincian jumlah siswa per tingkat kelas (mis. `{"1":20,"2":17,...}` atau `{"VII":33,"VIII":45,"IX":49}` atau `{"X":13,"XI":19,"XII":10}`); setiap nilai integer `>= 0` |
| `total_students` | `integer` | Dihitung deterministik oleh server dari `SUM(grade_counts)` (`CHECK total_students >= 0`) |
| `status` | `varchar(30)` | `draft`, `pending_approval`, `approved`, `locked` (`CHECK status IN (...)`) |
| `source_reference` | `varchar(150)` nullable | Referensi sumber data (mis. `EMIS S1 2025/2026`) |
| `notes` | `text` nullable | Catatan verifikasi |
| `created_by`, `approved_by` | `foreignId -> users` nullable | `CHECK (created_by IS NULL OR approved_by IS NULL OR created_by <> approved_by)` |
| `approved_at`, `locked_at` | `timestamp` nullable | Waktu pengesahan & penguncian otomatis saat dipakai batch tagihan terbit |

*Unique Key:* `(organization_id, counterparty_id, academic_year_id, semester)`.  
*Immutability Guard (PostgreSQL Trigger + Service):* Begitu `school_student_enrollments.status = 'locked'` (dikunci otomatis saat `tuition_billing_batch` pertama yang memakainya diterbitkan), baris tersebut tidak boleh diubah `grade_counts`/`total_students`-nya maupun dihapus (`SQLSTATE P0001`), menjamin kesesuaian forensik dengan `invoice_items.quantity`.

### 2.4 Ekstensi `tariff_versions`, `TariffService` & `SchoolLevel` (Additive, Backward-Compatible)

- Tambah kolom `affiliation_status` (`varchar(20) default 'ALL'`) pada `tariff_versions` dengan PostgreSQL CHECK `affiliation_status IN ('ALL', 'murni', 'afiliasi')` dan enum baru `AffiliationStatus` (`ALL`, `MURNI`, `AFILIASI`).
- Perluas `SchoolLevel` enum & `chk_tariff_school_level` untuk menyertakan `'SD'` (`'ALL', 'RA', 'MI', 'SD', 'MTS', 'SMP', 'MA', 'SMA', 'SMK'`).
- Perbarui unique key menjadi `uk_tariff_org_bt_sl_aff_version` (`organization_id, billing_type_id, school_level, affiliation_status, version`).
- Perbarui `TariffVersionDTO`, `TariffService::createDraft()`, `TariffService::activate()`, `TariffService::resolveApplicableTariff()`, & `TariffController`:
  - `createDraft()` dan `activate()` overlap-check wajib memfilter berdasarkan `(organization_id, billing_type_id, school_level, affiliation_status)`.
  - `resolveApplicableTariff(..., AffiliationStatus|string $affiliationStatus = AffiliationStatus::ALL)` tetap **100% backward-compatible** untuk seluruh pemanggil Phase 8 dan menerapkan hierarki resolusi deterministik 4 tingkat:
    1. `(school_level, affiliation_status)` (mis. `MI` + `afiliasi`)
    2. `(school_level, 'ALL')`
    3. `('ALL', affiliation_status)`
    4. `('ALL', 'ALL')`
- Seed `BillingType` kanonis baru: **`IURAN_SISWA`** (`category = tuition`, `billing_cycle = monthly`, `receivable_account_id = 1210`, `target_account_id = 4100`, `revenue_recognition_mode = full_accrual`) beserta **14 tarif aktif awal** agar setiap `SchoolLevel` konkret memiliki tarif eksplisit tanpa ambiguitas antar jenjang se-grup BRIVA:
  - `MI` (`murni=500.00`, `afiliasi=250.00`) & `SD` (`murni=500.00`, `afiliasi=250.00`)
  - `MTS` (`murni=700.00`, `afiliasi=350.00`) & `SMP` (`murni=700.00`, `afiliasi=350.00`)
  - `MA` (`murni=1000.00`, `afiliasi=500.00`), `SMA` (`murni=1000.00`, `afiliasi=500.00`), & `SMK` (`murni=1000.00`, `afiliasi=500.00`)

### 2.5 `tuition_billing_batches` & `tuition_billing_batch_items` (Generate Tagihan Massal Idempoten)

- **`tuition_billing_batches`:**
  - `organization_id`, `batch_number` (unik per org), `academic_year_id`, `semester` (`1|2`), `billing_period` (`YYYY-MM`, mis. `2026-07`), `school_level_filter` (`ALL` atau jenjang spesifik), `issue_date`, `due_date`, `fiscal_period_id`, `total_schools`, `total_students`, `total_amount DECIMAL(18,2)`, `status` (`draft`, `pending_approval`, `issued`, `cancelled` — PG CHECK), `cancellation_reason` (nullable), `created_by`, `approved_by` (**CHECK `created_by <> approved_by`**), `approved_at`, `issued_at`, `cancelled_by`, `cancelled_at`.
- **`tuition_billing_batch_items`:**
  - `organization_id`, `batch_id`, `counterparty_id`, `enrollment_id`, `tariff_version_id` (nullable bila skipped), `receivable_id` (FK ke `receivables`, nullable sebelum terbit atau saat skipped), `student_count`, `unit_tariff DECIMAL(18,2)`, `computed_amount DECIMAL(18,2)` (**CHECK `computed_amount = student_count * unit_tariff`**), `status` (`pending`, `drafted`, `issued`, `skipped`), `skip_reason` (`ZERO_STUDENTS`, `ALREADY_BILLED`, `INACTIVE_SCHOOL`, nullable).
- **Guard Edge Case & Anti-Double-Billing:**
  - **Siswa = 0 (`student_count === 0`):** Item ditandai `status = 'skipped'`, `skip_reason = 'ZERO_STUDENTS'` dan **tidak** membuat baris `Receivable`, karena `InvoiceService::issue()` menolak invoice bernilai `0.00` (`InvalidTariffAmountException`).
  - **Anti-Double-Billing:** Sebelum membuat draft `Receivable`, sistem memeriksa tabel `receivables` di-join ke `invoice_items` untuk `(organization_id, counterparty_id, billing_type_id = IURAN_SISWA, billing_period)` dengan `receivables.status NOT IN ('cancelled', 'reversed')`. Jika sudah ada, item ditolak/ditandai `ALREADY_BILLED` dan diblokir oleh validasi batch.
  - **Maker-Checker Batch-to-Invoice:** Setiap `Receivable` draft yang dibuat dalam batch wajib mewarisi `created_by = $batch->created_by` sehingga saat Checker (`$checker->id !== $batch->created_by`) memanggil `approveAndIssueBatch()`, `InvoiceService::approve()`, `InvoiceService::issue()`, `JournalPostingService::post()`, dan PostgreSQL CHECK constraints pada `receivables` & `journal_entries` semuanya terpenuhi secara konsisten.
  - **Immutability Trigger Batch Terbit:** Begitu `tuition_billing_batches.status = 'issued'`, PostgreSQL trigger menolak `UPDATE`/`DELETE` yang mengubah nominal/status atau baris `tuition_billing_batch_items`.

### 2.6 `tuition_import_batches` & `tuition_import_rows` (Staging Import Excel/CSV + Upload Security)

- **`tuition_import_batches`:** `organization_id`, `import_type` (`briva_customers` | `school_enrollments`), `filename`, `file_hash_sha256`, `academic_year_id` (nullable), `semester` (nullable), `total_rows`, `valid_rows`, `warning_rows`, `error_rows`, `status` (`preview`, `committed`, `failed`, `cancelled`), `uploaded_by`, `committed_by`, `committed_at`.
- **`tuition_import_rows`:** `organization_id`, `import_batch_id`, `row_number`, `raw_payload` (JSON), `normalized_payload` (JSON), `matched_counterparty_id` (nullable), `validation_status` (`valid`, `warning`, `error`), `validation_messages` (JSON), `action` (`create`, `update`, `skip`, `reject`).
- **Keamanan & Sanitasi Parser (`TuitionImportService`):**
  1. Inspeksi **magic bytes** (bukan hanya ekstensi file, karena ditemukan `.xlsx` berekstensi `.xls` seperti `MTS/CUSTOMER.xls`): `PK\x03\x04` → cek Zip-Bomb, `vbaProject.bin` (macro), & XXE; `\xD0\xCF\x11\xE0` → BIFF8 read-only (`setReadDataOnly(true)`); `.csv` → validasi UTF-8/delimiter `;`/`,`.
  2. Tolak file dengan sheet bernama **`RINCIAN MAKMUR`** (`R14/L3`) dan abaikan file lock `~$*`.
  3. **Deduplikasi Master Sekolah:** Pencocokan prioritas ke `counterparties` (`role = 'school'`) berdasarkan `briva_customer_id` → `briva_number` → nama ternormalisasi → `counterparty_aliases` (mencegah duplikasi atas 4 sekolah baseline `MasterDataSeeder`, seperti `SMK Ma'arif 1 Kroya`).
  4. **Sanitasi Data:** Pembersihan apostrof pembuka (`'081...` / `'1681...`), pemangkasan spasi ganda, normalisasi nomor HP, deteksi email tidak valid (`warning`), penolakan sel `#REF!`/`#VALUE!`, serta verifikasi `SUM(grade_counts) === total_students_kolom` jika kolom total ada (`A3`).

### 2.7 `briva_export_batches` (Jejak Ekspor BRI Smart Billing)

- `organization_id`, `export_type` (`invoice_upload` | `customer_upload`), `batch_id` (nullable FK `tuition_billing_batches`), `billing_period`, `briva_billtype_id`, `briva_billtype_label`, `due_date`, `row_count`, `total_amount DECIMAL(18,2)`, `file_format` (`xls` | `xlsx` | `csv`), `file_checksum_sha256`, `exported_by`, `exported_at`.
- **Format Default Portal BRI:** `.xls` (BIFF8 via `PhpSpreadsheet\Writer\Xls`) persis struktur 11-kolom `UPLOAD BRIVA/INVOICE IURAN SISWA *.xls` (`NO`, `CUSTOMER ID`, `CUSTOMER NAME`, `CUSTOMER GROUP ID`, `CUSTOMER GROUP NAME`, `BILLTYPE ID`, `BILLTYPE`, `AMOUNT`, `DISCOUNT`, `DATE`, `REMARKS`) dan sheet kedua kosong `Worksheet 1`, dengan validasi keras `0` baris `AMOUNT <= 0` serta opsional ekspor `.xlsx`.

---

## 3. Alur Bisnis, Integrasi BRIVA, Lock Ordering & Jurnal Akuntansi

### 3.1 Siklus Tagihan Bulanan / Semesteran & Lock Ordering
1. **Master & Siswa:** Operator (`STAFF_KEUANGAN`) mengelola profil madrasah + ID BRIVA dan menginput/mengimpor jumlah siswa per kelas (`draft` → `submit`). Checker (`SEKRETARIS`/`KETUA`) menyetujui (`approved`).
2. **Generate & Approve Batch Tagihan:**
   - Operator membuat *Billing Batch* untuk `billing_period` (atau generate hingga 6 bulan sekaligus untuk 1 semester, masing-masing 1 batch per `YYYY-MM`).
   - Saat Checker mengeksekusi `approveAndIssueBatch()`, urutan penguncian baris kanonikal wajib dipatuhi untuk mencegah deadlock dengan `FiscalPeriodService::closePeriod()` dan `PaymentAllocationEngine`:
     `fiscal_periods (lockForUpdate)` → `tuition_billing_batches (lockForUpdate)` → `school_student_enrollments (lockForUpdate -> 'locked')` → `receivables` / `journal_entries`.
3. **Approval & Issue (`DEC-002`):** Untuk tiap item non-skipped dalam batch, `InvoiceService` menerbitkan invoice & memposting jurnal via `JournalPostingService` + `journal_entry_sources` (`source_type = 'receivable'`):
   - **Debit:** `1210` (*Piutang Madrasah*)
   - **Kredit:** `4100` (*Pendapatan Iuran & Sertifikasi*)
4. **Ekspor BRI Smart Billing:** Operator mengekspor file `.xls` / `.xlsx` untuk diunggah ke portal BRI Smart Billing (`briva_export_batches` mencatat jejak audit & checksum).

### 3.2 Pencatatan Pembayaran Multi-Bulan & Tier-2 BRIVA Matcher
1. **Perluasan `ReceivableBankMatchingService` (Tier 2 BRIVA + FIFO Multi-Bulan):**
   Saat mutasi Kredit (`direction = IN`) bank BRI dievaluasi dan Tier 1 (token `INV/LPM/...`) tidak menemukan nomor invoice:
   - Ekstrak nomor VA BRIVA (`\b1681004691\d{5}\b` atau pola `school_profiles.briva_number`) maupun `briva_customer_id` dari narasi/referensi mutasi BRI.
   - Jika merujuk tepat 1 `school_profiles` aktif pada `organization_id` yang sama, ambil seluruh tagihan `IURAN_SISWA` terbuka (`ISSUED`, `PARTIALLY_PAID`, `OVERDUE`, `OUTSTANDING`) urut deterministik **`billing_period ASC, issue_date ASC, id ASC`** (FIFO bulan tertua).
   - Hitung prefix sum `BCMath` dari `k = 1..N`:
     - Jika `txAmount` persis sama (`bccomp == 0`) dengan prefix sum `k = 1`: **Single Exact Match** (`EXACT_MATCH`).
     - Jika `txAmount` persis sama dengan prefix sum `k >= 2` (mis. rapel 6 bulan sekaligus tanpa sisa): **Multi-Invoice Exact Match** (`MULTI_INVOICE_EXACT_MATCH`), mendaftarkan `candidate_receivable_ids = [id_1..id_k]`, siap dialokasikan berurutan melalui `PaymentAllocationEngine`.
     - Jika tidak cocok dengan prefix sum manapun (pembayaran parsial, kelebihan bayar seperti kasus `Rp 23.400`, atau ada bulan melompat): arahkan ke **Human Review Queue** (`PARTIAL_REQUIRES_REVIEW` / `OVERPAYMENT_REQUIRES_REVIEW` / `AMBIGUOUS`) tanpa menebak (`TD-02`).
2. **Pembayaran Rapel / Parsial / Kelebihan Bayar (`PaymentAllocationEngine`):**
   - Satu `PaymentReceipt` dapat dialokasikan ke `k` invoice bulanan secara atomik dalam 1 transaksi DB dengan mengulang `PaymentAllocationEngine::allocate()` (tiap alokasi memakai `idempotency_key` unik `{batchKey}:rcv:{receivableId}` dan mengikuti lock order `PaymentReceipt -> FiscalPeriod -> Receivable` + SoD `receipt.created_by !== actor.id`):
     - **Debit:** `1120`/`1130`/`1140`/`1110` (*Bank BRI / Kas*)
     - **Kredit:** `1210` (*Piutang Madrasah*) per tagihan bulan spesifik (`receivable_allocations`).
   - Selisih lebih bayar (bila opsi `allow_overpayment` dipilih checker di Review Queue) otomatis masuk ke `CounterpartyCreditBalance` (`Cr 2200 Unapplied Cash`) untuk dialokasikan ke bulan berikutnya.

### 3.3 Laporan, Audit Trail & 4-Level Drill-Down
1. **Laporan Khusus Iuran Siswa (`TuitionReportService`):**
   - Matriks Rekap Tagihan vs Terbayar vs Tunggakan per Jenjang & Kecamatan (Jan–Jun / Jul–Des + Total + % Kolektibilitas), bersumber 100% dari `receivable_ledger_entries` & `receivables`.
   - Ringkasan **Murni vs Afiliasi** per Jenjang (`MI/SD`, `MTs/SMP`, `MA/SMA/SMK`).
   - Ekspor **PDF per Kecamatan** (selaras cetak `MI Cipari`) & **XLSX Rekap Resmi**.
2. **Keterhubungan 12 Laporan Resmi & Drill-Down Phase 11:**
   - Otomatis masuk ke Laporan #6 (*Piutang Madrasah*), #7 (*Aging Piutang*), #10 (*Neraca* `1210`/`2200`), & #11 (*Arus Kas*).
   - Perkaya node `domain_record` pada `ReportDrillDownService::drillReceivable()` dengan metadata `school_profile` (`school_level`, `affiliation_status`, `district_name`, `briva_number`) dan `tuition_billing_batch` (`batch_number`, `semester`).
