# P22.0 — PRODUCT OWNER DECISION REGISTER & WAVE 1 SCOPE FREEZE

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif` (`main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309`)  
**Phase / Stage:** `P22.0` — Wave 1 Pre-Implementation Governance (Decision Resolution & Scope Freeze)  
**Mode:** `STRICT READ-ONLY — NO IMPLEMENTATION AUTHORIZED`  
**Audit Date:** 2026-12-30  
**Target Document:** [`docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md)  
**Prerequisite Baseline:**  
- Phase 21 / Wave 0: `FINAL ACCEPTED` ([`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md))  
- Wave 1 Planning Audit: `READY WITH PRODUCT OWNER DECISIONS` ([`WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md))

---

## 1. Executive Summary

Dokumen `P22.0` ini menyusun paket keputusan resmi Product Owner (PO), bukti keselarasan teknis aktual pada repository, analisis ambiguitas implementasi (`H-01`–`H-05`), matriks pemblokiran antar-subfase (`P22.1`–`P22.5`), serta usulan *Candidate Scope Freeze* untuk **`P22.1` (Master Terpadu Madrasah & Tahun Ajaran — P1-01)**.

Temuan kunci governance `P22.0`:

1. **Repository & Guardrails Bersih:** Branch `main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309` memiliki `73` file migrasi, `0` perubahan file terlacak (*tracked*), dan `0` file *staged*. Seluruh baseline `PHASE_21_FINAL_SIGN_OFF_REPORT.md` (`FINAL ACCEPTED`) tetap utuh.
2. **Isolasi Risiko `P22.1`:** Dari `10` item keputusan pada register (`DEC-W1-01` s.d. `DEC-W1-09`, dengan `DEC-W1-05` dipecah menjadi `DEC-W1-05A` dan `DEC-W1-05B`), **hanya 4 keputusan (`DEC-W1-01`, `DEC-W1-02`, `DEC-W1-03`, `DEC-W1-04`) yang memblokir `P22.1`**. Keenam keputusan lainnya (`DEC-W1-05A`, `DEC-W1-05B`, `DEC-W1-06`, `DEC-W1-07`, `DEC-W1-08`, `DEC-W1-09`) dan lima temuan teknis (`H-01`–`H-05`) **tidak memblokir `P22.1`**, dengan syarat tegas `P22.1` tidak menyentuh `tariff_versions`, `tuition_billing_batches`, `InvoiceService`, atau `Invoice PDF`.
3. **Zero Fabricated Approvals:** Seluruh keputusan `DEC-W1-01`–`DEC-W1-09` saat ini berstatus **`PENDING PO APPROVAL`**. Belum ada otorisasi coding untuk `P22.1`–`P22.5`.

**Rekomendasi Status `P22.0`:** **`B. READY WITH OPEN PO DECISIONS`**  
*(Pekerjaan `P22.1` siap diberi otorisasi implementasi segera setelah PO mengisi Worksheet §14 untuk `DEC-W1-01`–`DEC-W1-04`, menetapkan keputusan resmi, dan menerbitkan prompt/otorisasi terpisah untuk `P22.1`.)*

---

## 2. Hard Guardrails & Strict Read-Only Compliance

Audit dan penyusunan `P22.0` dijalankan dengan kepatuhan mutlak terhadap batasan berikut:

| Aturan | Status Kepatuhan | Bukti |
|---|---|---|
| Tidak mengubah source code backend/frontend, test, fixture, config, atau composer/npm | **PATUH** | `git diff --stat` & `git diff --cached` kosong |
| Tidak membuat/menjalankan migration atau mengubah database/schema | **PATUH** | Jumlah file migrasi tetap `73`; `0` DB execution |
| Tidak mengakses/mengubah DB produksi (`maarif_keuangan`), test PG (`5432`), UAT DB, atau scratch DB Wave 0 | **PATUH** | Tidak ada perintah DB atau `php artisan test` yang dijalankan |
| Tidak mengubah [`OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md), laporan Phase 21, atau dokumen Wave 1 sebelumnya | **PATUH** | Hanya 1 file baru dibuat: dokumen `P22.0` ini |
| Tidak melakukan `git commit`, `push`, `merge`, `reset`, `checkout`, atau `stash` | **PATUH** | `HEAD` tetap `3c97ef93e3ae8e254a9dfa88ff95a1527b353309` |
| Tidak memalsukan persetujuan PO | **PATUH** | Seluruh PO Decision tertulis `PENDING PO APPROVAL` |

---

## 3. Pre-Audit Repository Baseline Verification

Verifikasi baseline Git dan struktur repository dilakukan secara read-only:

- **Branch Aktif:** `main`
- **HEAD Commit:** `3c97ef93e3ae8e254a9dfa88ff95a1527b353309`
- **Tracked Modified Files (`git diff --stat`):** `0` (kosong)
- **Staged Files (`git diff --cached --name-status`):** `0` (kosong)
- **Total Migration Files (`backend/database/migrations`):** `73` file migrasi
- **Untracked Directories (Dipertahankan Utuh):**
  - `Sumber/`
  - `docs/roadmaps/` (berisi [`WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md))
  - `feature_gap_audit/`
  - `financial_forensic_july/`
  - `financial_forensic_july_supplemental/`

---

## 4. Source of Truth & Document Alignment Check

Seluruh dokumen acuan telah diperiksa dan direkonsiliasi terhadap source code aktual:

| Dokumen Acuan | Status Pembacaan | Keselarasan Terhadap Kode Aktual |
|---|---|---|
| [`docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md) | Diverifikasi | `DEC-W1-01`..`09`, analisis 23 bagian, temuan celah `TariffVersion`, `TuitionBillingBatchService`, `InvoiceService`, dan `AcademicYear` konsisten dengan inspeksi kode. |
| [`docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md) | Diverifikasi | Menetapkan `P21.1`–`P21.5D` + `P15.7-OH` `FINAL ACCEPTED`, `P0-08` `DEFERRED`, dan 6 backlog non-blocking (`F-P215C-03`, `F-P215C-04`, `F-P215D-CL-01`, `F-P215D-CL-02`, `OBS-D04-01`, `BL-P215C-API`). |
| [`docs/decisions/OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md) | Diverifikasi | Keputusan locked `D1`–`D12` dan `CONF-17` / `OBR-ALOK-01..09` / `R14/L3 RINCIAN MAKMUR` tetap berlaku sebagai pagar hukum & akuntansi. |
| [`feature_gap_audit/01_EXISTING_FEATURE_INVENTORY.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/01_EXISTING_FEATURE_INVENTORY.md) | Diverifikasi | Mengonfirmasi basis fitur existing Phase 1–20 sebelum Wave 0. |
| [`feature_gap_audit/02_EXCEL_DERIVED_REQUIREMENTS.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/02_EXCEL_DERIVED_REQUIREMENTS.md) | Diverifikasi | Mengonfirmasi kebutuhan program/produk, tarif multi-jenjang & variasi per-unit (`eksemplar`, `kegiatan`, `siswa`), dan cetak tagihan. |
| [`feature_gap_audit/05_END_TO_END_WORKFLOW_GAP.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/05_END_TO_END_WORKFLOW_GAP.md) | Diverifikasi | Mengonfirmasi terpecahnya UI master madrasah (`/master-data` vs `/tuition`) dan kebutuhan billing umum di luar `IURAN_SISWA`. |
| [`feature_gap_audit/06_FEATURE_DEVELOPMENT_PRIORITY.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/06_FEATURE_DEVELOPMENT_PRIORITY.md) | Diverifikasi | Menempatkan Wave 1 (`P1-01`, `P1-02`, `P1-03`) setelah Wave 0 selesai. |
| [`feature_gap_audit/07_RECOMMENDED_DEVELOPMENT_ROADMAP.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/07_RECOMMENDED_DEVELOPMENT_ROADMAP.md) | Diverifikasi | Catatan penting: peta `P1-01`–`P1-03` pada dokumen roadmap awal harus disesuaikan dengan kenyataan kode bahwa sebagian tabel (`counterparties`, `school_profiles`, `academic_years`, `billing_types`, `tariff_versions`, `receivables`, `tuition_billing_batches`) **sudah ada**, sehingga fokus Wave 1 adalah konsolidasi, penyempurnaan, dan perluasan arsitektur existing — bukan membangun ulang dari nol. |

---

## 5. Accounting & Technical Decision Context (`OPEN_DECISIONS.md` & Phase 21)

Keputusan berikut **sudah terkunci** dan **wajib dipatuhi** sepanjang Wave 1 tanpa membuka ulang diskusi:

1. **Single Accounting Core (`AGENTS.md` §1):** Seluruh mutasi Buku Besar wajib melalui `JournalPostingService` dan tercatat di `journal_entry_sources`. Dilarang membangun mesin akuntansi kedua.
2. **COA Control Isolation (`OPEN_DECISIONS.md` & `AGENTS.md`):**
   - `1210` (*Piutang Madrasah*): eksklusif Receivable Subledger (`SubledgerGlReconciliationService`).
   - `21xx` (`2110`–`2150`): eksklusif Fund Subledger (`FundGlReconciliationService`).
   - `2200` (*Unapplied Cash / Titipan*): eksklusif `UnappliedCashHandler` dan `CounterpartyCreditBalance`.
   - `2300` (*Utang Honor & Gaji Staff*): eksklusif Payroll.
3. **Permanent Out-of-Scope (`R14/L3`):** Entitas/item `RINCIAN MAKMUR` dilarang masuk ke schema, seeder, endpoint, maupun laporan.
4. **Maker-Checker Ketat (`DEC-002`):** Pembuat transaksi (`created_by`) dilarang menyetujui/menerbitkan (`approved_by`) di service dan constraint PostgreSQL; tidak ada bypass `SuperAdmin`.
5. **Presisi Moneter (`DECIMAL(18,2)` + `BCMath`/`Money`):** Dilarang menggunakan cast `(float)`, `(double)`, atau `floatval()`. Rate alokasi tetap mendukung presisi 4 desimal (`DEC-005` / Phase 21.3).
6. **Juli 2026 Bersifat Reference Only (`P0-08 DEFERRED`):** Penutupan buku historis Juli 2026 (`closePeriod('2026-07')`) tetap berada di luar cakupan development aplikasi Wave 1.
7. **Master Identitas BRIVA (`CONF-17`):** Kode BRIVA BRI 15 digit adalah format kanonik (`briva_customer_id` + `briva_number`).

---

## 6. Complete Wave 1 Decision Register (`DEC-W1-01`–`DEC-W1-09`)

Ringkasan seluruh keputusan Wave 1 (termasuk pemecahan `DEC-W1-05` menjadi `DEC-W1-05A` dan `DEC-W1-05B` agar keputusan akuntansi terpisah bersih dari struktur katalog):

| Decision ID | Topik | Kategori | Subfase Terdampak | Memblokir P22.1? | Status PO |
|---|---|---|---|---|---|
| `DEC-W1-01` | Penutupan Tahun Ajaran (`AcademicYear::close`) & Pembayaran Piutang Lintas Tahun Ajaran | Governance / Lifecycle & Receivable Rule | `P22.1`, `P22.3` | **YA** | `PENDING PO APPROVAL` |
| `DEC-W1-02` | Normalisasi, Konsolidasi & Proteksi Duplikasi Master Madrasah (`counterparties` + `school_profiles` + `aliases`) | Master Data Architecture & UX | `P22.1` | **YA** | `PENDING PO APPROVAL` |
| `DEC-W1-03` | Ownership & Pemakaian Field Identitas Resmi (`NPSN` vs `NSM` vs Internal Code) | Master Data Identity & Schema | `P22.1`, `P22.4` | **YA** | `PENDING PO APPROVAL` |
| `DEC-W1-04` | Konsolidasi Menu & Navigasi Master Madrasah vs Operasional Iuran Siswa | UX / Navigation Governance | `P22.1` | **YA** | `PENDING PO APPROVAL` |
| `DEC-W1-05A` | Klasifikasi & Struktur Katalog Produk/Tarif (`BillingType` vs Tabel Produk Terpisah, Unit Tagihan, Grade-Band & Override per Madrasah) | Product Catalog & Pricing Architecture | `P22.2`, `P22.3` | **TIDAK** | `PENDING PO APPROVAL` |
| `DEC-W1-05B` | Kebijakan Pemetaan Akun COA (`target_account_id`: `4100/4110/4120/4130/4300` vs `21xx`) & Keterkaitan ke `AllocationPolicyEngine` | **Accounting Policy Decision** | `P22.2`, `P22.3` | **TIDAK** | `PENDING PO APPROVAL` |
| `DEC-W1-06` | Keterkaitan `Program` dengan `BillingType` dan `Receivable` saat Pembentukan & Pelunasan Tagihan | Domain Model & Reporting Traceability | `P22.2`, `P22.3` | **TIDAK** | `PENDING PO APPROVAL` |
| `DEC-W1-07` | Pola Penagihan Massal Umum (`GeneralProgramBillingBatch` vs Perluasan Skema `TuitionBillingBatch`) | Billing Engine & DB Immutability | `P22.3` | **TIDAK** | `PENDING PO APPROVAL` |
| `DEC-W1-08` | Konten, Template, QR/Verifikasi, dan Status Faktur Cetak PDF (`Draft` vs `Issued/Settled`) | Document Output & Audit Control | `P22.4` | **TIDAK** | `PENDING PO APPROVAL` |
| `DEC-W1-09` | Mekanisme Pembatalan/Reversal `Program Billing Batch` & Efek ke `Receivable` & `Program` | Accounting Control & Reversal Governance | `P22.3` | **TIDAK** | `PENDING PO APPROVAL` |

---

## 7. Detailed Analysis — Workstream A: `DEC-W1-01` & `DEC-W1-02` (Madrasah & Academic Year)

### 7.1 Audit `DEC-W1-01` — Academic Year Lifecycle & Lintas Tahun Ajaran

**Fakta Kode Aktual:**
- Tabel `academic_years` (`2026_12_15_100000_create_tuition_master_and_enrollment_tables_for_p171.php:11-29`) menyimpan `organization_id`, `code`, `name`, `start_date`, `end_date`, `is_active`, `is_closed`.
- Model [`AcademicYear.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/AcademicYear.php) dan [`AcademicYearService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/AcademicYearService.php) saat ini baru menyediakan `list()`, `create()`, dan `activate()` (yang menonaktifkan tahun ajaran aktif lain dalam `organization_id`). Belum ada `close()`, `reopen()`, ataupun guard penutupan tahun ajaran.
- Tabel `receivables` (`2026_08_12_101000_create_receivables_table.php` + `2026_10_01_300000_upgrade_receivables_table_for_phase8.php`) **tidak memiliki kolom `academic_year_id`**. Pelunasan di [`PaymentAllocationEngine.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php) maupun Payment Center ([`MadrasahPaymentCenterPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/receivables/MadrasahPaymentCenterPanel.vue)) tidak memblokir tagihan berdasarkan tahun ajaran — **hanya memeriksa status `fiscal_periods`** (`FiscalPeriodService::ensureDateInOpenPeriod`).

**Keputusan yang Dibutuhkan (`DEC-W1-01`):**
- Apakah menutup `AcademicYear` (`is_closed = true`) memblokir pembuatan *enrollment baru* dan *billing batch baru* untuk tahun ajaran tertutup tersebut, **sambil tetap mengizinkan pelunasan/alokasi piutang lama (`receivables`) pada periode fiskal berjalan**?
- Apakah dibutuhkan status/guard terhadap tagihan draft atau batch draft yang masih menggantung sebelum `AcademicYear` boleh ditutup?

### 7.2 Audit `DEC-W1-02` — Normalisasi, Konsolidasi & Anti-Duplikasi Master Madrasah

**Fakta Kode Aktual:**
- Master madrasah tersebar pada 3 tabel:
  1. `counterparties` (`2026_08_12_100400_create_counterparties_table.php`) — menyimpan `code`, `name`, `type`, `is_active`, kontak. Unik hanya `(organization_id, code)`.
  2. `school_profiles` (`2026_12_15_100000_create_tuition_master_and_enrollment_tables_for_p171.php:31-62`) — menyimpan `counterparty_id` (unique), `school_level`, `affiliation_status`, `district_name`, `briva_customer_id`, `briva_number`, `principal_name`, `operator_phone`, `student_capacity_note`, `metadata`.
  3. `counterparty_aliases` (`2026_12_15_100000:64-78`) — menyimpan `alias_name`, `normalized_alias` untuk pencocokan nama mutasi bank/Excel.
- [`CounterpartyService::create()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Counterparty/Services/CounterpartyService.php) hanya menolak duplikasi `code`; **dua madrasah dengan nama sama persis (misal beda spasi/tanda baca/huruf kapital) masih bisa dibuat** sebagai dua `counterparty_id` terpisah! Sementara [`TuitionImportService::normalizeSchoolKey()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionImportService.php#L714-L725) sudah memiliki normalisasi kunci nama dan matcher BRIVA/alias saat impor Excel, tetapi belum diterapkan sebagai pencegahan duplikasi saat pembuatan/pengeditan manual di master counterparty.
- Di sisi backend/frontend saat ini, membuat madrasah butuh 2 langkah terpisah: buat `Counterparty` (di `/master-data` via [`MasterCounterpartyPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/master-data/MasterCounterpartyPanel.vue)), lalu lengkapi `SchoolProfile` (di `/tuition` via [`TuitionMasterAndImportPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/tuition/TuitionMasterAndImportPanel.vue) -> [`SchoolProfileService::upsertForCounterparty()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/SchoolProfileService.php)).

**Keputusan yang Dibutuhkan (`DEC-W1-02`):**
- Bagaimana aturan anti-duplikasi saat create/update madrasah: menolak keras (*hard reject*) bila `normalized_name` / `briva_customer_id` / `briva_number` / `NPSN` / `NSM` bentrok, atau peringatan lunak (*warning*) + dukungan fitur *merge/alias*?
- Apakah input madrasah baru di UI terpadu wajib menyertakan `SchoolProfile` dasar (`school_level`, `affiliation_status`, `district_name`, `briva_number`) dalam satu form atomik tanpa memutus kompatibilitas API existing `CounterpartyController` & `TuitionMasterController`?

---

## 8. Detailed Analysis — Workstream B: `DEC-W1-03` & `DEC-W1-04` (Identity & Navigation)

### 8.1 Audit `DEC-W1-03` — Pembedaan Teknis `NPSN` vs `NSM` vs Internal Code

**Fakta Kode Aktual:**
- Pencarian menyeluruh di seluruh `backend/` dan `feature_gap_audit/` (`0` kecocokan untuk `npsn` maupun `nsm`) mengonfirmasi bahwa **belum ada kolom `npsn` maupun `nsm`** pada `counterparties` maupun `school_profiles`.
- Saat ini identitas unik madrasah hanya bergantung pada `counterparties.code` (wajib per organisasi), `briva_customer_id`, dan `briva_number` (`school_profiles`).

**Klarifikasi Domain Pendidikan Indonesia (Penting untuk PO):**
- **NPSN** (*Nomor Pokok Sekolah Nasional*, Kemendikdasmen/Pusdatin, umumnya 8 digit): dimiliki oleh **seluruh jenjang formal** baik sekolah umum (`SD`, `SMP`, `SMA`, `SMK`) maupun madrasah di bawah Kemenag (`RA`, `MI`, `MTs`, `MA`).
- **NSM** (*Nomor Statistik Madrasah*, Kemenag EMIS, umumnya 12 digit): dimiliki **khusus madrasah Kemenag** (`RA`, `MI`, `MTs`, `MA`). Sekolah umum LP Ma'arif (`SD`, `SMP`, `SMA`, `SMK`) **tidak memiliki NSM** (hanya NPSN).
- **Implikasi Teknis:** Karena [`SchoolLevel.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/SchoolLevel.php) mencakup `MI`, `SD`, `MTS`, `SMP`, `MA`, `SMA`, `SMK` (dan berpotensi `RA`), mewajibkan `NSM` secara global akan menolak sekolah `SD`/`SMP`/`SMA`/`SMK`. Kolom `npsn` dan `nsm` bila disetujui harus bertipe `nullable` pada level database, dengan aturan wajib/opsional yang ditentukan eksplisit oleh PO.

### 8.2 Audit `DEC-W1-04` — Konsolidasi Navigasi Master Madrasah vs `/tuition`

**Fakta Kode Aktual:**
- [`MasterDataView.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/master-data/MasterDataView.vue) menyediakan tab `counterparties` (`MasterCounterpartyPanel.vue`: CRUD counterparty umum untuk madrasah, supplier, karyawan, donor, dll).
- [`TuitionView.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/tuition/TuitionView.vue) memiliki tab `master` (`TuitionMasterAndImportPanel.vue`), yang mencampurkan 3 fungsi berbeda dalam satu panel: (1) Manajemen Tahun Ajaran, (2) Profil Madrasah + BRIVA + Alias, dan (3) Impor Excel Siswa & Rekap Kelas.

**Keputusan yang Dibutuhkan (`DEC-W1-04`):**
- Memutuskan penempatan UX kanonik agar **satu pusat Master Madrasah & Tahun Ajaran** terbentuk tanpa mematahkan alur Impor Siswa di `/tuition` maupun CRUD non-madrasah (Supplier/Vendor/Karyawan/Donor) di `/master-data`.

---

## 9. Detailed Analysis — Workstream C: `DEC-W1-05A`, `DEC-W1-05B`, `DEC-W1-06` (Catalog, COA & Program)

### 9.1 `DEC-W1-05A` — Struktur Katalog Produk, Tarif & Grade-Band

**Fakta Kode Aktual:**
- [`BillingType.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/BillingType.php) & migrasi `2026_10_01_100000_create_billing_types_table.php` menyediakan `code`, `name`, `category` (`BillingCategory`: `ROUTINE_DUES`, `EXAM_FEE`, `ACTIVITY_FEE`, `PROCUREMENT`, `CERTIFICATION`, `OTHER`), `billing_cycle` (`BillingCycle`: `MONTHLY`, `SEMESTER`, `ANNUAL`, `PER_EVENT`, `ONE_TIME`), `target_account_id`, `receivable_account_id`, `is_active`.
- [`TariffVersion.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/TariffVersion.php) & `2026_12_15_100100_extend_tariff_versions_for_affiliation_p171.php` menyimpan `billing_type_id`, `school_level` (`MI`, `SD`, `MTS`, `SMP`, `MA`, `SMA`, `SMK`, `ALL`), `affiliation_status` (`murni`, `afiliasi`, `ALL`), `amount`, `effective_from`, `effective_to`, `version_number`, `status`.
- [`BillingTypeSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/BillingTypeSeeder.php) baru men-seed 4 jenis tagihan (`IURAN_RUTIN`, `SYAHRIYAH`, `SWL_ASAS`, `IURAN_SISWA`) dan 14 baris tarif khusus `IURAN_SISWA` (belum ada `RA`, belum ada konsep satuan `unit_of_measure` seperti *eksemplar*, *paket*, *peserta*, belum ada *grade band* seperti `Kelas I–III` vs `Kelas IV–VI` untuk ASAS/LKS/PAT/UM, dan belum ada mekanisme pengecualian/diskon per madrasah).
- Keterbatasan [`TariffService::resolveApplicableTariff()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TariffService.php): hanya memfilter `billing_type_id`, `school_level`, `affiliation_status`, dan tanggal; tidak mengenal `grade_band`, `unit_of_measure`, atau `counterparty_id` override.

### 9.2 `DEC-W1-05B` — Kebijakan Pemetaan Akun COA & Interaksi `AllocationPolicyEngine` (Keputusan Akuntansi)

**Fakta Kode Aktual ([`CoaSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/CoaSeeder.php#L163-L360) & [`BillingTypeSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/BillingTypeSeeder.php)):**
- Pada `BillingTypeSeeder.php`, terjadi pola campuran yang perlu pengesahan eksplisit Accounting Owner/PO:
  - `IURAN_RUTIN`, `SYAHRIYAH`, `IURAN_SISWA` -> `target_account_id = 4100` (Akun Pendapatan).
  - `SWL_ASAS` -> `target_account_id = 2120` (Akun Kewajiban/Dana Alokasi ASAS), sementara [`CoaSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/CoaSeeder.php#L163-L360) sudah menyediakan baik kelompok Liabilitas Alokasi (`2110`, `2120`, `2130`, `2140`, `2150`) maupun kelompok Pendapatan Spesifik (`4100`, `4110`, `4120`, `4130`, `4300`).
- **Dampak Akuntansi Kritis:** Jika `BillingType` memposting langsung ke `21xx` (*Liability*) saat faktur diterbitkan (`Dr 1210 / Cr 21xx`), namun pada saat pelunasan [`PaymentAllocationEngine.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php) / [`AllocationCalculationService`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Services/AllocationCalculationService.php) memicu `AllocationPolicyEngine` yang menjurnal pengakuan kewajiban `21xx` lagi, dapat terjadi inkonsistensi laporan Aktivitas (ISAK 35), kontrol `21xx` (`FundGlReconciliationService`), dan hak alokasi.

### 9.3 `DEC-W1-06` — Relasi `Program` dengan `BillingType` dan `Receivable`

**Fakta Kode Aktual:**
- [`Program.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Program/Models/Program.php) & [`MasterDataSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/MasterDataSeeder.php) ada (`PROG-BOS`, `PROG-KURIKULUM`, `PROG-HARLAH`).
- [`Receivable.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/Receivable.php) dan [`InvoiceItem.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/InvoiceItem.php) memiliki `program_id` nullable, namun `billing_types` **belum memiliki `default_program_id`**, `TuitionBillingBatchService` tidak mengisi `program_id` pada faktur batch iuran, dan `JournalEntryLine` mewarisi dimensi `program_id` dari invoice jika diisi.

---

## 10. Detailed Analysis — Workstream D: `DEC-W1-07`, `DEC-W1-08`, `DEC-W1-09` (Billing, PDF & Reversal)

### 10.1 `DEC-W1-07` — Arsitektur General Program Billing (`P1-03`)

**Fakta Kode Aktual:**
- [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php) saat ini dikhususkan hanya untuk `IURAN_SISWA` (hardcoded di `L548`), membaca jumlah siswa dari `school_student_enrollments`, dan tabel `tuition_billing_batch_items` memiliki constraint database ketat (`enrollment_id NOT NULL`, `computed_amount = student_count * unit_tariff`, dan trigger PG immutability).
- Sebaliknya, [`InvoiceService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php) sudah mendukung multi-item (`invoice_items` dengan `billing_type_id`, `tariff_version_id`, `quantity`, `unit_price`, `amount`, `program_id`) tetapi hanya bekerja per-1 faktur (belum ada batch draft/approval/issue untuk banyak madrasah lintas program seperti ASAS, LKS, Batik, MOPDIK, SK).

### 10.2 `DEC-W1-08` — Spesifikasi Cetak Faktur PDF

**Fakta Kode Aktual:**
- Dependensi PDF (`barryvdh/laravel-dompdf` / DomPDF) dan pattern layanan PDF **sudah ada** di [`PdfReportExporter.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/PdfReportExporter.php) dan [`PayrollSlipPdfService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Payroll/Services/PayrollSlipPdfService.php), tetapi **belum ada endpoint maupun service PDF untuk `Receivable` (Faktur Tagihan Madrasah)**.
- Perlu keputusan PO: bolehkah faktur berstatus `draft` dicetak (atau hanya dengan watermark `DRAFT`), apakah instruksi pembayaran BRIVA 15 digit & QR/checksum verifikasi wajib tampil, serta apakah pencetakan PDF massal (*zip/merged batch PDF*) masuk `P22.4` atau per-invoice terlebih dahulu.

### 10.3 `DEC-W1-09` — Pembatalan / Reversal Program Billing Batch

**Fakta Kode Aktual:**
- `TuitionBillingBatchService::cancel()` saat ini hanya membatalkan batch yang masih `DRAFT` atau `PENDING_APPROVAL`. Untuk faktur `ISSUED` yang belum memiliki alokasi pembayaran, `InvoiceService::cancel()` melakukan *reverse journal* (`Dr Revenue / Cr 1210`) dengan audit log. Belum ada aturan PO apakah *batch billing program* yang sudah `ISSUED` boleh dibatalkan secara massal (misal salah periode/salah tarif sebelum ada pembayaran) dengan Maker-Checker dan batas tidak ada alokasi aktif.

---

## 11. Verification of Technical Ambiguities (`H-01` to `H-05`)

Seluruh lima ambiguitas teknis diverifikasi langsung terhadap source code aktual:

| ID | Lokasi Kode / Migrasi Terverifikasi | Fakta Kondisi Aktual | Risiko Jika Dibiarkan | Subfase Penutup & Dampak ke `P22.1` |
|---|---|---|---|---|
| **H-01** | [`TariffVersion.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/TariffVersion.php#L8-L16); migrasi [`2026_10_01_200000`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_10_01_200000_create_tariff_versions_table.php#L14) & [`2026_12_15_100100`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_15_100100_extend_tariff_versions_for_affiliation_p171.php#L18-L25) | `TariffVersion` mengimpor `App\Models\Organization` (class **tidak ada** — hanya `User.php` di `backend/app/Models/`; model aktual adalah `App\Domain\Organization\Models\Organization`), dan **tidak memakai trait `BelongsToTenant`**. Schema DB sendiri memiliki `organization_id NOT NULL` dan seluruh pemanggil di `TariffService` / `TariffController` menggunakan `withoutGlobalScopes()->where('organization_id', ...)`. (Pola serupa juga terlihat di [`Receivable.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/Receivable.php#L9-L19) dan [`InvoiceItem.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/InvoiceItem.php#L5-L12)). | Jika relasi `->organization()` dipanggil atau query `TariffVersion::query()` ditulis tanpa filter `organization_id` eksplisit, terjadi fatal class error atau kebocoran lintas-tenant. | Ditutup di **pre-entry / awal `P22.2`**. **Tidak memblokir `P22.1`** selama `P22.1` tidak menyentuh `TariffVersion`. |
| **H-02** | [`InvoiceService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L176-L248) vs [`L90-L130`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L90-L130); [`ReceivableController.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/ReceivableController.php#L156-L162) | `createDraft()` memvalidasi kepemilikan `organization_id` atas `BillingType` dan `TariffVersion`, sedangkan `updateDraft()` menerima `$itemDto->billingTypeId` dan `$itemDto->tariffVersionId` **tanpa query `where('organization_id', $invoice->organization_id)`** dan controller memakai rule `exists:billing_types,id` / `exists:tariff_versions,id` tanpa scope tenant. | ID `billing_type_id` / `tariff_version_id` milik organisasi lain dapat tersimpan pada draft faktur saat `PUT /receivables/{id}` (meski gagal belakangan saat `issue()` atau cross-tenant COA check). | Ditutup di **awal `P22.2` / `P22.3`**. **Tidak memblokir `P22.1`** karena `P22.1` tidak mengubah `InvoiceService` atau `ReceivableController::update`. |
| **H-03** | [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php#L70-L79); [`TuitionBillingController.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionBillingController.php#L108-L134); [`TuitionBillingPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/tuition/TuitionBillingPanel.vue#L179-L205); [`tuitionApi.ts`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/tuitionApi.ts#L192-L205) | Service membaca kunci array `$data['school_level_filter']`, sementara Controller memvalidasi `'school_level'` dan UI mengirim `'school_level'`. | Filter jenjang di halaman `/tuition` saat preview/buat batch diam-diam jatuh ke default `ALL` karena perbedaan nama parameter. | Ditutup di **awal `P22.3`**. **Tidak memblokir `P22.1`** karena `P22.1` tidak memodifikasi batch billing. |
| **H-04** | Migrasi [`2026_12_15_100200`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_15_100200_create_tuition_batch_import_export_tables_for_p171.php#L11-L40); [`TuitionBillingController.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionBillingController.php#L141-L147); [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php#L224-L301); bandingkan [`PaymentAllocationEngine.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php#L598-L655) | Tabel `tuition_billing_batches` **tidak memiliki kolom atau unique index `idempotency_key`** (`uk_tbb_org_batch_number` saja). Controller dan `tuitionApi.ts` meneruskan `idempotency_key`, tetapi `createDraft()` mengabaikannya dan hanya mengandalkan `findAlreadyBilledCounterpartyIds()` (yang cek faktur ISSUED saja, tidak menahan double-submit pembuatan draft batch bersamaan). | Dua klik cepat `Buat Draft Batch` untuk periode yang sama dapat membentuk 2 batch `DRAFT` ganda karena penahan anti-double-billing baru memeriksa faktur `ISSUED`. | Ditutup di **`P22.3`**. **Tidak memblokir `P22.1`**. |
| **H-05** | Migrasi [`2026_12_15_100200`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_15_100200_create_tuition_batch_import_export_tables_for_p171.php#L54-L125); [`2026_12_15_100300`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_15_100300_add_tuition_immutability_triggers_for_p171.php#L32-L80); [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php#L548) | `tuition_billing_batch_items` mewajibkan `enrollment_id NOT NULL` FK ke `school_student_enrollments`, `CHECK (computed_amount = student_count * unit_tariff)`, dilindungi trigger immutabilitas PG saat `ISSUED`, dan service me-hardcode `code = 'IURAN_SISWA'`. | Batch penagihan program umum (ASAS, LKS, Batik, MOPDIK, SK) tidak dapat dimasukkan ke tabel/constraint `tuition_billing_batch_items` tanpa melanggar `enrollment_id NOT NULL` dan formula jumlah siswa. | Ditutup melalui keputusan desain **`DEC-W1-07`** dan implementasi **`P22.3`**. **Tidak memblokir `P22.1`**. |

---

## 12. Formal Blocker Matrix (`P22.1` to `P22.5`)

| Subfase | Nama Subfase | Blocking PO Decisions | Blocking Technical Prerequisites | Dapat Dimulai Sebelum Keputusan Lain Selesai? |
|---|---|---|---|---|
| **`P22.1`** | Master Terpadu Madrasah & Tahun Ajaran (`P1-01`) | `DEC-W1-01`, `DEC-W1-02`, `DEC-W1-03`, `DEC-W1-04` | Tidak ada (selama tetap dalam Out-of-Scope Freeze §22) | **YA**, jika 4 keputusan di atas disahkan PO dan prompt `P22.1` disetujui |
| **`P22.2`** | Katalog Produk, Tarif Multi-Unit/Grade-Band & Program Mapping (`P1-02`) | `DEC-W1-05A`, `DEC-W1-05B`, `DEC-W1-06` | Penutupan `H-01` & `H-02`, serta `P22.1` selesai | Tidak — bergantung pada `P22.1` & `DEC-W1-05A/05B/06` |
| **`P22.3`** | General Program Billing Batch Engine & Reversal (`P1-03 Core`) | `DEC-W1-07`, `DEC-W1-09` (+ konsistensi `DEC-W1-01`, `05B`, `06`) | Penutupan `H-03`, `H-04`, `H-05`, serta `P22.2` selesai | Tidak — bergantung pada `P22.2` & `DEC-W1-07/09` |
| **`P22.4`** | Cetak Faktur Tagihan Madrasah PDF & Verifikasi (`P1-03 PDF`) | `DEC-W1-08` (+ `DEC-W1-03` identitas tercetak) | Kontrak data `Receivable` + `InvoiceItem` + `SchoolProfile` final dari `P22.1`–`P22.3` | Sebagian paralel desain template, tetapi finalisasi membutuhkan kontrak `P22.1`–`P22.3` |
| **`P22.5`** | Wave 1 Golden Gate, Live PostgreSQL Concurrency & Final UAT | Seluruh keputusan Wave 1 (`DEC-W1-01`–`09`) | Seluruh `P22.1`–`P22.4` selesai | Tidak — gerbang integrasi akhir Wave 1 |

---

## 13. `P22.1` Candidate Scope Freeze Proposal

> **Status Proposal:** **CANDIDATE ONLY — BELUM DIOTORISASI.** Tidak ada perubahan kode yang boleh dilakukan sebelum Product Owner menyetujui `DEC-W1-01`–`DEC-W1-04` dan menerbitkan persetujuan resmi `P22.1`.

### 13.1 In-Scope `P22.1` (Setelah Persetujuan `DEC-W1-01`–`DEC-W1-04`)

1. **Master Madrasah Terpadu (`Counterparty` + `SchoolProfile` + `CounterpartyAlias`):**
   - Penambahan `npsn` / `nsm` sesuai opsi `DEC-W1-03` yang dipilih PO (jika PO memilih perluasan kolom, dibuat via migrasi terukur pada `school_profiles` pada fase `P22.1` untuk PG & SQLite tanpa mengganggu data lama).
   - Validasi anti-duplikasi saat create/update madrasah (berdasarkan `normalized_name`, `code`, `briva_customer_id`/`briva_number`, dan `npsn`/`nsm` jika diaktifkan) sesuai pilihan `DEC-W1-02`.
   - Endpoint terpadu (atau orkestrasi service atomik) untuk mengelola `Counterparty` bertipe madrasah + `SchoolProfile` + `CounterpartyAlias` dalam satu transaksi DB, tanpa memutus kompatibilitas endpoint existing `/counterparties` dan `/tuition/schools`.
2. **Academic Year Lifecycle (`AcademicYearService`):**
   - Penambahan fitur penutupan tahun ajaran (`AcademicYear::close`) sesuai aturan `DEC-W1-01` yang disetujui PO, dengan proteksi tenant isolation, audit trail, dan kepastian tidak mengganggu pelunasan piutang berjalan (`receivables` tetap mengacu pada periode fiskal terbuka).
3. **Konsolidasi UI Master Madrasah & Tahun Ajaran:**
   - Penataan navigasi/tab UI sesuai `DEC-W1-04` yang dipilih PO sehingga operator tidak lagi berpindah-pindah antar dua modul hanya untuk mendaftarkan atau memperbarui profil madrasah beserta BRIVA dan aliasnya.
4. **Pengujian Terisolasi:**
   - PHPUnit SQLite & Live PostgreSQL (`maarif_keuangan_test`) untuk CRUD atomik madrasah, proteksi duplikasi, `AcademicYear::close` vs lintas-TA payment, RBAC, tenant isolation, serta Vitest frontend untuk form/validasi master madrasah.

### 13.2 Explicit Out-of-Scope `P22.1` (Beku Total di `P22.1`)

`P22.1` **DILARANG** mengubah:
- `BillingType`, `TariffVersion` (`H-01`), `InvoiceService::updateDraft()` (`H-02`), atau tabel/controller tarif.
- `TuitionBillingBatchService`, `tuition_billing_batches`, `tuition_billing_batch_items` (`H-03`, `H-04`, `H-05`).
- `JournalPostingService`, `AllocationPolicyEngine`, `PaymentAllocationEngine`, `FiscalPeriodService`, maupun akun kontrol `1210` / `21xx` / `2200` / `2300`.
- Pembuatan PDF Invoice (`P22.4`) maupun penutupan buku Juli 2026 (`P0-08`).

### 13.3 Entry Gate `P22.1`

Pekerjaan `P22.1` hanya boleh dimulai apabila **seluruh 4 syarat berikut terpenuhi**:
1. Product Owner menandatangani/mengisi keputusan final pada `DEC-W1-01`, `DEC-W1-02`, `DEC-W1-03`, dan `DEC-W1-04`.
2. Seluruh keputusan tetap mematuhi pagar terkunci di `OPEN_DECISIONS.md` (termasuk `R14/L3` exclusion, `DEC-002` Maker-Checker, dan `CONF-17` BRIVA 15-digit).
3. Jika `DEC-W1-02` atau `DEC-W1-03` memerlukan perubahan skema database (`npsn`, `nsm`, atau normalized unique index), rancangan migrasi aman (*backward-compatible* terhadap 73 migrasi existing dan dual-DB `maarif_keuangan` + `maarif_keuangan_test`) disetujui dalam lingkup otorisasi `P22.1`.
4. Product Owner memberikan otorisasi tertulis terpisah untuk memulai implementasi `P22.1`.

---

## 14. Product Owner Formal Decision Worksheet

> **INSTRUKSI UNTUK PRODUCT OWNER:** Pilih satu opsi pada baris `PO Decision` untuk setiap item di bawah ini, tambahkan catatan bila ada syarat khusus, dan isi tanggal pengesahan. Sebelum diisi oleh PO, seluruh status di bawah ini tetap **`PENDING PO APPROVAL`**.

### DEC-W1-01
- **Decision ID:** `DEC-W1-01`
- **Kategori:** Lifecycle Tahun Ajaran & Batas Pelunasan Piutang
- **Konteks Singkat:** Saat ini [`AcademicYearService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/AcademicYearService.php) hanya memiliki `activate()` tanpa `close()`. Sementara [`PaymentAllocationEngine.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php) mengizinkan pelunasan tagihan selama periode fiskal akuntansi terbuka.
- **Subfase Terdampak:** `P22.1` (blocking), `P22.3`
- **Opsi A:** Menutup `AcademicYear` (`is_closed = true`) memblokir pembuatan enrollment baru & tagihan/batch baru untuk TA tersebut, tetapi **tetap mengizinkan pelunasan/alokasi piutang lama (`receivables`)** yang masih outstanding di periode fiskal akuntansi berjalan; wajib ada warning/blokir jika masih ada batch/enrollment `draft` pada TA tsb (atau butuh aksi eksplisit).
- **Opsi B:** Menutup `AcademicYear` juga melarang pelunasan piutang dari TA tersebut secara otomatis (risiko tinggi: madrasah menunggak tidak bisa membayar tagihan tahun lalu lewat Payment Center).
- **Opsi C:** Penutupan `AcademicYear` hanya bersifat flag administratif opsional (tidak memblokir batch/enrollment).
- **Rekomendasi Teknis:** **Opsi A** — selaras dengan standar akuntansi akrual/ISAK 35 bahwa hak penagihan piutang yang telah timbul tetap dapat dilunasi lintas tahun ajaran selama periode fiskal akuntansi penerimaannya terbuka.
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:** ______________________________
- **Effective From:** ______________________________
- **Signature / Date:** ______________________________

---

### DEC-W1-02
- **Decision ID:** `DEC-W1-02`
- **Kategori:** Normalisasi, Form Atomik & Anti-Duplikasi Master Madrasah
- **Konteks Singkat:** Data madrasah terbagi di `counterparties` (code unik per org) dan `school_profiles` (BRIVA & profil jenjang). Saat ini dua counterparty dengan nama identik (beda spasi/titik/kapital) masih lolos dibuat di [`CounterpartyService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Counterparty/Services/CounterpartyService.php), sementara [`TuitionImportService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionImportService.php#L714-L725) menormalisasi nama untuk pencocokan Excel.
- **Subfase Terdampak:** `P22.1` (blocking)
- **Opsi A:** Wajib form/API atomik untuk Counterparty + SchoolProfile + Alias, **hard reject** jika `code`, `briva_customer_id`, `briva_number`, atau identitas resmi (NPSN/NSM sesuai `DEC-W1-03`) bentrok, dan **hard reject** (atau *confirm-with-warning* terukur) untuk `normalized_name` bentrok dalam 1 kecamatan/org + dukungan fitur `counterparty_aliases`.
- **Opsi B:** Hanya *soft warning* di UI saat nama mirip terdeteksi; backend tetap hanya memvalidasi unik pada `code` dan BRIVA.
- **Opsi C:** Pertahankan pembuatan terpisah 2 langkah (`Counterparty` dulu, baru `SchoolProfile`), tambah validasi nama minimal saja.
- **Rekomendasi Teknis:** **Opsi A** — menghilangkan dua langkah manual yang membingungkan staf serta mencegah tagihan/BRIVA terpecah ke dua entitas counterparty ganda.
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:** ______________________________
- **Effective From:** ______________________________
- **Signature / Date:** ______________________________

---

### DEC-W1-03
- **Decision ID:** `DEC-W1-03`
- **Kategori:** Identitas Resmi Madrasah (`NPSN` vs `NSM` vs Internal Code)
- **Konteks Singkat:** Kode saat ini tidak memiliki kolom `npsn` maupun `nsm` (`0` referensi di backend & `feature_gap_audit`). Di Indonesia, `NPSN` dimiliki seluruh sekolah/madrasah (`MI`, `SD`, `MTs`, `SMP`, `MA`, `SMA`, `SMK`, `RA`), sedangkan `NSM` hanya dimiliki madrasah Kemenag (`RA`, `MI`, `MTs`, `MA`).
- **Subfase Terdampak:** `P22.1` (blocking), `P22.4`
- **Opsi A:** Tambahkan kolom `npsn` (8 digit, nullable di DB, wajib di UI untuk jenjang formal aktif) **dan** kolom `nsm` (12 digit, nullable di DB, wajib/dianjurkan untuk `RA/MI/MTs/MA` dan `N/A` untuk `SD/SMP/SMA/SMK`), dengan *partial unique index* per `(organization_id, npsn)` dan `(organization_id, nsm)` saat tidak NULL; pertahankan `counterparties.code` & `briva_number` sebagai kunci internal & perbankan.
- **Opsi B:** Cukup tambahkan satu field opsional (`npsn` dan `nsm` nullable tanpa validasi wajib per jenjang dan tanpa unique index keras di awal — migrasi bertahap sambil data historis dibersihkan).
- **Opsi C:** Jangan tambah kolom `npsn`/`nsm` di Wave 1; simpan di JSON `school_profiles.metadata` jika sesekali diperlukan, tetap gunakan `code` & `briva_number` saja.
- **Rekomendasi Teknis:** **Opsi A (dengan validasi bertahap atau Opsi B untuk masa transisi data)** — jika data lapangan Juli 2026 belum lengkap memuat semua NPSN/NSM, **Opsi B** di database (kolom terindeks `npsn` + `nsm` nullable + unique partial index ketika terisi) menghindari kebuntuan input staf sambil tetap siap mendukung cetakan faktur/audit ke depan. PO diminta menentukan apakah NPSN/NSM wajib langsung (`Opsi A`) atau nullable unik bertahap (`Opsi B`).
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:** ______________________________
- **Effective From:** ______________________________
- **Signature / Date:** ______________________________

---

### DEC-W1-04
- **Decision ID:** `DEC-W1-04`
- **Kategori:** Penempatan UX & Navigasi Master Terpadu Madrasah
- **Konteks Singkat:** Saat ini CRUD madrasah terpecah antara `/master-data` ([`MasterCounterpartyPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/master-data/MasterCounterpartyPanel.vue)) dan `/tuition` ([`TuitionMasterAndImportPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/tuition/TuitionMasterAndImportPanel.vue)).
- **Subfase Terdampak:** `P22.1` (blocking)
- **Opsi A:** Pindahkan **Master Madrasah Terpadu** (Counterparty Madrasah + SchoolProfile + BRIVA + Alias + Tahun Ajaran) menjadi tab khusus utama di `/master-data` (mis. tab *Madrasah & Tahun Ajaran*), jaga `/master-data` tab Counterparty lain untuk Supplier/Karyawan/Donor, dan sisakan `/tuition` khusus operasional **Impor Data Siswa, Enrollments, & Tagihan Iuran Siswa** (dengan tautan cepat ke `/master-data`).
- **Opsi B:** Pertahankan Master Profil Madrasah & Tahun Ajaran di tab pertama `/tuition`, tetapi upgrade formulirnya agar sekaligus membuat/mengedit `Counterparty` sehingga staf tidak perlu membuka `/master-data` untuk urusan madrasah.
- **Opsi C:** Duplikasi tampilan penuh Master Madrasah di kedua menu sekaligus.
- **Rekomendasi Teknis:** **Opsi A** — memisahkan dengan bersih *Master Data Yayasan* (`/master-data`) dari *Operasional Iuran Bulanan* (`/tuition`) sehingga satu sumber kebenaran UI tercapai saat billing program umum (`ASAS`, `LKS`, `Batik`, `MOPDIK`) berkembang di luar modul `/tuition`.
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:** ______________________________
- **Effective From:** ______________________________
- **Signature / Date:** ______________________________

---

### DEC-W1-05A
- **Decision ID:** `DEC-W1-05A`
- **Kategori:** Struktur Katalog Produk, Satuan Tarif, Grade-Band & Override per Madrasah
- **Konteks Singkat:** `billing_types` dan `tariff_versions` sudah ada untuk jenjang (`MI`–`SMK`) dan afiliasi (`murni`/`afiliasi`), namun belum mendukung satuan ukur (`per_siswa`, `per_eksemplar`, `per_lembaga`, `per_kegiatan`, `flat`), *grade band* (misal kelas `1-3` vs `4-6`), jenjang `RA`, ataupun tarif khusus per-madrasah (*contract override*).
- **Subfase Terdampak:** `P22.2` (blocking), `P22.3`
- **Opsi A:** Perluas `billing_types` dan `tariff_versions` yang sudah ada (tambah `unit_of_measure`, dukungan `RA` di `SchoolLevel`, atribut opsional `grade_band` / `counterparty_id` override & skala presisi tarif bila perlu), dengan fallback resolver berurutan (`Override Madrasah > Spesifik Jenjang+Afiliasi+GradeBand > ALL`) dan migrasi/backfill aman tanpa merusak 14 tarif `IURAN_SISWA` eksisting.
- **Opsi B:** Buat modul tabel baru `catalog_products` + `product_price_rules` terpisah dari `billing_types` / `tariff_versions` (risiko tinggi: duplikasi entitas penagihan dan pemecahan FK pada `invoice_items`).
- **Opsi C:** Pertahankan `tariff_versions` apa adanya tanpa `grade_band` atau `counterparty_id` override; nominal berbeda diinput manual per invoice.
- **Rekomendasi Teknis:** **Opsi A** — memperluas struktur `BillingType` & `TariffVersion` yang sudah mapan dan menjaga kompatibilitas mundur penuh dengan [`TariffService`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TariffService.php) & `invoice_items`.
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:** ______________________________
- **Effective From:** ______________________________
- **Signature / Date:** ______________________________

---

### DEC-W1-05B
- **Decision ID:** `DEC-W1-05B`
- **Kategori:** **Accounting Policy Decision** — Pemetaan Akun COA (`target_account_id`: `4xxx` vs `21xx`) & `AllocationPolicyEngine`
- **Konteks Singkat:** Pada [`BillingTypeSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/BillingTypeSeeder.php), `IURAN_RUTIN`/`SYAHRIYAH`/`IURAN_SISWA` menunjuk akun Pendapatan `4100`, sedangkan `SWL_ASAS` menunjuk akun Liabilitas Alokasi `2120`. Sementara [`CoaSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/CoaSeeder.php#L163-L360) memiliki akun Pendapatan (`4100`, `4110`, `4120`, `4130`, `4300`) sekaligus akun Kewajiban Alokasi (`2110`–`2150`). Penentuan ini memengaruhi ISAK 35 (Laporan Aktivitas vs Neraca) dan sinkronisasi `FundGlReconciliationService` serta `AllocationPolicyEngine` saat pelunasan + Full-Settlement Gate.
- **Subfase Terdampak:** `P22.2` (blocking), `P22.3`
- **Opsi A:** Seluruh penagihan piutang produk/program mengkreditkan akun **Pendapatan (`4100` / `4110` / `4120` / `4130` / `4300`)** saat faktur diterbitkan (`Dr 1210 / Cr 4xxx`), dan hak bagian/penerima alokasi (`2110`–`2150`) dibentuk terpusat oleh `AllocationPolicyEngine` pada saat Full Settlement sesuai kaidah akrual & ISAK 35 *(termasuk meninjau `SWL_ASAS` agar tidak membukukan `2120` ganda)*.
- **Opsi B:** Pertahankan model hibrida di mana produk tertentu (seperti ASAS/titipan ujian) langsung mengkreditkan akun `21xx` saat faktur diterbitkan (`Dr 1210 / Cr 21xx`) dengan penjagaan eksplisit agar produk tsb tidak memicu aturan ganda di `AllocationPolicyEngine` dan tetap masuk kendali `FundGlReconciliationService`.
- **Opsi C:** Bekukan seluruh perubahan pemetaan COA produk baru hingga rapat khusus Accounting Owner di luar Wave 1 (produk baru sementara hanya memakai `4100`/`4110`/`4120`/`4130` non-alokasi).
- **Rekomendasi Teknis:** **Opsi A** (atau konsultasi eksplisit Accounting Owner antara A vs B sebelum `P22.2` dijalankan) — **Opsi A** paling konsisten dengan Single Accounting Core & `FundGlReconciliationService`, sehingga `21xx` tidak tercemar oleh piutang yang belum tertagih atau berisiko double-posting dengan `AllocationPolicyEngine`.
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:** ______________________________
- **Effective From:** ______________________________
- **Signature / Date:** ______________________________

---

### DEC-W1-06
- **Decision ID:** `DEC-W1-06`
- **Kategori:** Keterkaitan `Program` dengan `BillingType`, `Receivable`, dan Laporan
- **Konteks Singkat:** [`Receivable.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/Receivable.php) dan [`InvoiceItem.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/InvoiceItem.php) sudah mempunyai `program_id` nullable, namun `billing_types` belum mempunyai `default_program_id`, dan batch tagihan iuran saat ini tidak menyuntikkan `program_id` otomatis ke faktur & jurnal.
- **Subfase Terdampak:** `P22.2` (blocking), `P22.3`
- **Opsi A:** Tambahkan `default_program_id` (nullable FK ke `programs` dalam `organization_id` yang sama) pada `billing_types`, dan teruskan `program_id` secara otomatis ke `receivables` / `invoice_items` / `journal_entry_lines` (dengan opsi pilih/override saat buat batch program) agar laporan per program langsung akurat tanpa input berulang.
- **Opsi B:** Wajibkan staf memilih `program_id` manual setiap membuat batch atau invoice tanpa `default_program_id` di `billing_types`.
- **Opsi C:** Biarkan `program_id` tetap opsional sepenuhnya tanpa penambahan FK di `billing_types`.
- **Rekomendasi Teknis:** **Opsi A** — mencegah kelalaian dimensi `program_id` pada ribuan baris tagihan massal dan menjamin dimensi `program_id` terbawa hingga *journal reversal* (konsisten dengan hardening `P21.2`).
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:** ______________________________
- **Effective From:** ______________________________
- **Signature / Date:** ______________________________

---

### DEC-W1-07
- **Decision ID:** `DEC-W1-07`
- **Kategori:** Arsitektur Batch Penagihan Program Umum (`P1-03 Core`)
- **Konteks Singkat:** Temuan `H-05` membuktikan `tuition_billing_batch_items` terikat erat ke `enrollment_id NOT NULL`, formula `student_count * unit_tariff`, serta trigger PostgreSQL immutable, sementara [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php#L548) dikunci ke kode `IURAN_SISWA`.
- **Subfase Terdampak:** `P22.3` (blocking)
- **Opsi A:** Pertahankan `TuitionBillingBatchService` & tabel `tuition_billing_batches` khusus untuk `IURAN_SISWA` berbasis `school_student_enrollments`, dan bangun **`ProgramBillingBatchService` + tabel `program_billing_batches` & `program_billing_batch_items`** yang mendukung banyak `BillingType`, multi-unit (`qty * unit_price`), custom qty/eksemplar per madrasah, `program_id`, `Idempotency-Key` sejati (`H-04`), alur `Maker-Checker` (`DEC-002`), dan penerbitan faktur tetap 100% memanggil `InvoiceService` (`Dr 1210 / Cr Target COA`).
- **Opsi B:** Modifikasi skema `tuition_billing_batches` & `tuition_billing_batch_items` (melonggarkan `enrollment_id NOT NULL` dan trigger `CHECK student_count * unit_tariff` via migrasi baru) agar satu struktur tabel menangani Iuran Siswa maupun Program Umum.
- **Opsi C:** Jangan buat fitur batch program; gunakan UI faktur satuan `ReceivableInvoicesPanel` satu per satu per madrasah.
- **Rekomendasi Teknis:** **Opsi A** — menjaga stabilitas & trigger audit `P17.1–P17.8` yang sudah teruji penuh tanpa risiko regresi trigger immutabilitas siswa, sekaligus menyediakan batch program fleksibel di atas Single Accounting Core (`InvoiceService` + `JournalPostingService`).
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:** ______________________________
- **Effective From:** ______________________________
- **Signature / Date:** ______________________________

---

### DEC-W1-08
- **Decision ID:** `DEC-W1-08`
- **Kategori:** Spesifikasi Cetak Faktur Tagihan Madrasah PDF
- **Konteks Singkat:** DomPDF sudah terpasang (`PdfReportExporter`, `PayrollSlipPdfService`), tetapi belum ada layanan PDF untuk `Receivable`.
- **Subfase Terdampak:** `P22.4` (blocking)
- **Opsi A:** Sediakan endpoint cetak PDF per-invoice (`GET /api/v1/receivables/{id}/pdf`) + opsi unduh faktur PDF gabungan per batch; menampilkan Kop LP Ma'arif NU PCNU Cilacap, identitas madrasah (nama, jenjang, kecamatan, NPSN/NSM bila ada, BRIVA 15 digit), rincian item (`qty`, satuan, tarif, subtotal), status pembayaran (`BELUM LUNAS` / `LUNAS SEBAGIAN` / `LUNAS`), histori pembayaran ringkas, instruksi transfer BRI, penanda `DRAFT — BUKAN TAGIHAN RESMI` jika status `draft`, serta penolakan (`422`/`404`) untuk `cancelled`/`reversed` (atau watermark jelas).
- **Opsi B:** Izinkan cetak PDF hanya untuk faktur berstatus resmi (`issued`, `partially_paid`, `paid`, `overdue`); tolak HTTP `422` jika faktur masih `draft` atau `cancelled`.
- **Opsi C:** Cukup ekspor HTML print browser tanpa generator PDF DomPDF server-side.
- **Rekomendasi Teknis:** **Opsi B (atau Opsi A khusus watermark DRAFT hanya jika operator butuh pra-tinjau sebelum approve)** — secara kontrol keuangan resmi, melarang pencetakan faktur `draft` sebagai dokumen resmi (**Opsi B**) mencegah tagihan tidak sah beredar ke madrasah sebelum otorisasi Checker (`DEC-002`). PO diminta menetapkan apakah `draft` diblokir (`Opsi B`) atau diizinkan dengan watermark (`Opsi A`).
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:** ______________________________
- **Effective From:** ______________________________
- **Signature / Date:** ______________________________

---

### DEC-W1-09
- **Decision ID:** `DEC-W1-09`
- **Kategori:** Pembatalan / Reversal Program Billing Batch yang Sudah Diterbitkan
- **Konteks Singkat:** Batch `DRAFT`/`PENDING_APPROVAL` dapat dibatalkan tanpa jurnal. Jika batch `ISSUED` ternyata keliru (misal periode/tarif salah) dan belum ada pembayaran masuk, perlu aturan apakah pembatalan dilakukan level batch atau per-faktur.
- **Subfase Terdampak:** `P22.3` (blocking)
- **Opsi A:** Batch yang sudah `ISSUED` **dapat dibatalkan/di-reverse secara massal** hanya melalui mekanisme Maker-Checker (atau oleh pejabat berizin `receivable.reverse` dengan alasan minimal 10 karakter) dan **hanya jika 0 faktur di dalam batch memiliki pembayaran/alokasi/credit aktif**; prosesnya memanggil `InvoiceService::cancel()` per faktur secara atomik dalam 1 transaksi DB (`Dr Revenue / Cr 1210`) dan menandai batch `REVERSED`.
- **Opsi B:** Batch yang sudah `ISSUED` bersifat permanen (*immutable*); koreksi dilakukan satu per satu pada faktur terkait via UI/API pembatalan faktur yang sudah ada.
- **Opsi C:** Izinkan pembatalan parsial batch (hanya faktur yang belum dibayar yang dibatalkan saat batch dibatalkan).
- **Rekomendasi Teknis:** **Opsi B** untuk kesederhanaan awal, atau **Opsi A** apabila kesalahan penerbitan massal puluhan madrasah dianggap berisiko operasional tinggi (Opsi C **tidak disarankan** karena membuat status batch ambigu).
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:** ______________________________
- **Effective From:** ______________________________
- **Signature / Date:** ______________________________

---

## 15. Accounting Core & Single Engine Protection Checklist

Setiap desain dan implementasi Wave 1 (`P22.1`–`P22.5`) wajib lolos cek berikut:

- [ ] **Single Accounting Core:** Semua tagihan (`Receivable`) dan pelunasan tetap bermuara ke `InvoiceService` dan `PaymentAllocationEngine` -> `JournalPostingService`. Tidak ada *direct write* ke `journal_entries` / `journal_entry_lines`.
- [ ] **Subledger Reconciliation Tie-Out:** Setiap piutang baru di `1210` tercatat di `receivable_ledger_entries` agar `SubledgerGlReconciliationService` & `FiscalPeriodService::closePeriod()` tetap bersih `0.00` selisih.
- [ ] **21xx / 2200 / 2300 Guard:** Tidak ada aturan `BillingType` atau `ProgramBillingBatch` yang mengizinkan mutasi `2200` (eksklusif Unapplied Cash) atau menulis langsung ke `21xx` tanpa sinkronisasi `FundGlReconciliationService` (menunggu `DEC-W1-05B`).
- [ ] **Maker-Checker (`DEC-002`):** Pembuatan batch program, persetujuan/penerbitan batch, dan pembatalan batch (jika `DEC-W1-09 = A`) wajib menolak `created_by === approved_by` dan mencatat `audit_logs` + alasan minimal 10 karakter (konsisten `DEC-P215-04`).
- [ ] **Zero Float Casting:** Seluruh kalkulasi `qty * unit_price`, subtotal, pembulatan, dan tarif memakai `BCMath` / `Money` (`DECIMAL(18,2)` atau 4 desimal untuk rate bila relevan).

---

## 16. Tenant Isolation & Security Governance Check

1. **Penutupan Wajib `H-01` & `H-02` Sebelum `P22.2`:** Memperbaiki import `App\Domain\Organization\Models\Organization`, menerapkan tenant scoping yang aman di `TariffVersion` (sambil meninjau seluruh pemanggil `withoutGlobalScopes()` serta model terkait `Receivable` & `InvoiceItem`), dan menutup celah `organization_id` pada `InvoiceService::updateDraft()` serta `ReceivableController::update()`.
2. **RBAC Granular:** Memastikan permission baru (jika ada, mis. untuk `program-billing-batches` atau `receivables.pdf`) dipetakan secara eksplisit di `RbacSeeder` / role matrix tanpa memperlonggar kontrol `STAFF_KEUANGAN` vs `BENDAHARA` / `KETUA` / `SEKRETARIS`.
3. **Tenant Context Isolation pada Test:** Setiap test baru wajib memanggil `TenantContext::reset()` pada `setUp()` dan `tearDown()` serta menyertakan skenario negatif lintas-organisasi (*CrossTenantViolationException* / HTTP 403/404).

---

## 17. Database & Schema Impact Governance

Prinsip tata kelola database Wave 1:
- **Baseline Migrasi:** Saat ini tepat `73` file migrasi dan `15` PostgreSQL immutability triggers.
- **Dual-DB Discipline (`AGENTS.md` §2):** Setiap migrasi yang disetujui pada fase implementasi wajib teruji di SQLite in-memory **dan** diterapkan serta diuji di `maarif_keuangan_test` (tidak ada migrasi yang boleh dijalankan selama fase `P22.0`).
- **Perkiraan Dampak Schema per Subfase (Menunggu PO Decisions):**
  - `P22.1`: Minimal/terfokus — hanya kolom `npsn`, `nsm` (tergantung `DEC-W1-03`), indeks normalisasi nama jika disepakati (`DEC-W1-02`), dan atribut penutupan jika diperlukan di `academic_years` (`DEC-W1-01`).
  - `P22.2`: Perluasan `billing_types` (`default_program_id` tergantung `DEC-W1-06`, `unit_of_measure` tergantung `DEC-W1-05A`) dan `tariff_versions` (`grade_band` / `counterparty_id` override tergantung `DEC-W1-05A`).
  - `P22.3`: Penambahan kolom `idempotency_key` pada `tuition_billing_batches` (`H-04`), serta tabel `program_billing_batches` & `program_billing_batch_items` jika `DEC-W1-07 = Opsi A`.
  - `P22.4`: Diperkirakan `0` migrasi schema (kecuali jika dibutuhkan audit counter cetakan atau verification token tersimpan sesuai `DEC-W1-08`).

---

## 18. Subphase Dependency Graph & Entry Gates (`P22.1`–`P22.5`)

```mermaid
flowchart LR
    P22_0["P22.0: Decision Register & Scope Freeze (Current - Read Only)"]
    PO_GATE_1{"PO Approves DEC-W1-01..04 + Authorizes P22.1"}
    P22_1["P22.1: Master Madrasah & Tahun Ajaran (P1-01)"]
    PO_GATE_2{"PO Approves DEC-W1-05A/05B/06 + Close H-01 & H-02"}
    P22_2["P22.2: Katalog Produk, Tarif & Program (P1-02)"]
    PO_GATE_3{"PO Approves DEC-W1-07 & 09 + Close H-03..H-05"}
    P22_3["P22.3: General Program Billing & Reversal (P1-03 Core)"]
    PO_GATE_4{"PO Approves DEC-W1-08"}
    P22_4["P22.4: Faktur PDF Madrasah (P1-03 PDF)"]
    P22_5["P22.5: Wave 1 Golden Gate, Live PG & Final Sign-Off"]

    P22_0 --> PO_GATE_1 --> P22_1 --> PO_GATE_2 --> P22_2 --> PO_GATE_3 --> P22_3 --> PO_GATE_4 --> P22_4 --> P22_5
```

---

## 19. Risk & Mitigation Register

| Risk ID | Deskripsi Risiko | Dampak | Probabilitas | Mitigasi Wajib |
|---|---|---|---|---|
| **R-W1-01** | Double-crediting `21xx` apabila produk di-map ke `2120` sementara `AllocationPolicyEngine` juga menjurnal `21xx` saat pelunasan (`DEC-W1-05B`). | Tinggi | Sedang | Bekukan perubahan COA produk baru sampai `DEC-W1-05B` disahkan; uji `FundGlReconciliationService` & `SubledgerGlReconciliationService` bersama-sama. |
| **R-W1-02** | Penambahan wajib `NPSN`/`NSM` terlalu ketat memblokir impor/input sekolah umum `SD/SMP/SMA/SMK` atau data historis tanpa kode. | Sedang | Tinggi | Pisahkan validasi `NSM` (khusus Kemenag) dari `NPSN` (`DEC-W1-03`); rekomendasikan nullable unik pada DB untuk fase transisi. |
| **R-W1-03** | Mengubah trigger/constraint `tuition_billing_batch_items` secara sembarangan untuk memaksa General Billing (`H-05`). | Tinggi | Sedang | Rekomendasikan tabel terpisah `program_billing_batches` (`DEC-W1-07 = A`) sehingga jalur P17 siswa tetap utuh dan terproteksi trigger. |
| **R-W1-04** | Kebocoran data lintas-organisasi pada `TariffVersion` (`H-01`) atau `InvoiceService::updateDraft` (`H-02`). | Kritis | Sedang | Wajibkan penutupan `H-01` & `H-02` sebagai *Hard Entry Gate* sebelum coding `P22.2`, lengkap dengan test negatif cross-tenant. |
| **R-W1-05** | Ketidakkonsistenan parameter UI vs backend (`H-03`) atau duplicate draft submission (`H-04`). | Sedang | Tinggi | Tutup `H-03` dan terapkan `Idempotency-Key` + `pg_advisory_xact_lock` pada `P22.3`. |

---

## 20. Open Questions / Non-Blocking Backlog Items

Item berikut dicatat terpisah dan **tidak menghalangi** alur keputusan `P22.0` ataupun kesiapan `P22.1`:

1. **Wave 0 Carryover Non-Blocking Backlog (dari [`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md)):**
   - `F-P215C-03`: Evaluasi UX tombol `closeFund` pada `FundMasterPanel.vue:466`.
   - `F-P215C-04`: Normalisasi fallback `'OPEN'` pada `AppSidebar.vue:219`.
   - `F-P215D-CL-01`: Index P151 planner exception di environment scratch kosong.
   - `F-P215D-CL-02`: Runner exit code anomaly SQLite (`exit code 1` meski 875/875 PASS).
   - `OBS-D04-01`: Backlog terpisah sesuai `DEC-P215-05`.
   - `BL-P215C-API`: Hardening validasi API `reason` minimal 10 karakter pada `fund-allocations/{id}/cancel`, `fund-commitments/{id}/cancel`, dan `receivable-allocations/{id}/reverse`.
2. **Temuan Tambahan Sejawat `H-01`:**
   - [`Receivable.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/Receivable.php#L9-L19) dan [`InvoiceItem.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/InvoiceItem.php#L5-L12) juga mereferensikan `App\Models\Organization` yang non-eksisten (sama seperti `TariffVersion.php:8`); direkomendasikan ikut dibersihkan ketika `H-01` ditutup di `P22.2`.
3. **P0-08 Historical July 2026 Book Closing:** Tetap **`DEFERRED`** (bukan syarat Wave 0 maupun Wave 1).
4. **Clean Git Commit Wave 0 / Baseline:** Pencatatan dokumen `docs/roadmaps/` menunggu kebijakan PO terkait waktu commit terstruktur.

---

## 21. Independent Verification / Acceptance Criteria Matrix (`PO-01`–`PO-28`)

| ID | Kriteria Verifikasi P22.0 | Bukti & Referensi | Status |
|---|---|---|---|
| **PO-01** | Mode strict read-only 100% dipatuhi (hanya 1 file baru ini dibuat) | `git diff --stat` & `git status --short` terverifikasi | **PASS** |
| **PO-02** | Git branch, HEAD, dan 73 migrasi diverifikasi aktual | `main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309`, 73 file | **PASS** |
| **PO-03** | `PHASE_21_FINAL_SIGN_OFF_REPORT.md` diverifikasi sebagai baseline Wave 0 | §4 & §5 dokumen ini | **PASS** |
| **PO-04** | `OPEN_DECISIONS.md` dipelihara utuh dan dipakai sebagai pagar hukum | §5 dokumen ini (`D1`–`D12`, `CONF-17`, `R14/L3`) | **PASS** |
| **PO-05** | Seluruh dokumen `feature_gap_audit/` & roadmap Wave 1 direkonsiliasi dengan kode aktual | §4 dokumen ini | **PASS** |
| **PO-06** | Seluruh keputusan `DEC-W1-01`–`DEC-W1-09` dipetakan lengkap | §6–§10 & §14 dokumen ini | **PASS** |
| **PO-07** | `DEC-W1-05` dipecah tegas menjadi `DEC-W1-05A` (Katalog) dan `DEC-W1-05B` (Akuntansi/COA) | §6, §9.1, §9.2, §14 | **PASS** |
| **PO-08** | Zero fabricated PO approval (`PENDING PO APPROVAL` di semua worksheet) | §1, §6, §14 | **PASS** |
| **PO-09** | Pemisahan blocker `P22.1` (`01`–`04`) vs non-blocker `P22.1` (`05A`–`09`) jelas | §1, §6, §12 | **PASS** |
| **PO-10** | Bukti kode `AcademicYearService` & pelunasan lintas TA diverifikasi (`DEC-W1-01`) | §7.1 (tanpa `academic_year_id` di `receivables`, cek `fiscal_periods` saja) | **PASS** |
| **PO-11** | Bukti split `Counterparty` + `SchoolProfile` + `Alias` & gap duplikasi nama diverifikasi (`DEC-W1-02`) | §7.2 (`CounterpartyService` vs `TuitionImportService`) | **PASS** |
| **PO-12** | Penelusuran `NPSN` vs `NSM` vs internal code berbasis pencarian kode aktual (`DEC-W1-03`) | §8.1 (`0` match di backend & audit docs; aturan jenjang Kemenag vs sekolah umum) | **PASS** |
| **PO-13** | Audit lokasi UI `/master-data` vs `/tuition` terverifikasi (`DEC-W1-04`) | §8.2 (`MasterCounterpartyPanel.vue` vs `TuitionMasterAndImportPanel.vue`) | **PASS** |
| **PO-14** | Audit `BillingType`, `TariffVersion`, `BillingTypeSeeder` (14 tarif `IURAN_SISWA`) terverifikasi (`DEC-W1-05A`) | §9.1 | **PASS** |
| **PO-15** | Audit akun `4xxx` & `21xx` di `CoaSeeder` & `BillingTypeSeeder` (`SWL_ASAS -> 2120`) (`DEC-W1-05B`) | §9.2 | **PASS** |
| **PO-16** | Audit relasi `Program` pada `Receivable`, `InvoiceItem`, `BillingType` terverifikasi (`DEC-W1-06`) | §9.3 | **PASS** |
| **PO-17** | Audit kelayakan ekstensi batch umum vs `InvoiceService` (`DEC-W1-07`) | §10.1 & §11 (`H-05`) | **PASS** |
| **PO-18** | Audit kesiapan DomPDF (`PdfReportExporter`, `PayrollSlipPdfService`) untuk Faktur PDF (`DEC-W1-08`) | §10.2 | **PASS** |
| **PO-19** | Audit mekanisme reversal batch & `InvoiceService::cancel` (`DEC-W1-09`) | §10.3 | **PASS** |
| **PO-20** | Verifikasi bukti kode **`H-01`** (`TariffVersion.php:8` -> `App\Models\Organization`, no `BelongsToTenant`) | §11 tabel `H-01` | **PASS** |
| **PO-21** | Verifikasi bukti kode **`H-02`** (`InvoiceService::updateDraft` `L203-233` vs `createDraft` `L90-130`) | §11 tabel `H-02` | **PASS** |
| **PO-22** | Verifikasi bukti kode **`H-03`** (`school_level_filter` vs `school_level`) | §11 tabel `H-03` | **PASS** |
| **PO-23** | Verifikasi bukti kode **`H-04`** (tidak adanya `idempotency_key` di `tuition_billing_batches` vs `allocateMulti`) | §11 tabel `H-04` | **PASS** |
| **PO-24** | Verifikasi bukti kode **`H-05`** (`enrollment_id NOT NULL`, `CHECK`, PG triggers, `IURAN_SISWA` hardcode) | §11 tabel `H-05` | **PASS** |
| **PO-25** | Formal Blocker Matrix (`P22.1`–`P22.5`) lengkap | §12 | **PASS** |
| **PO-26** | Candidate Scope Freeze `P22.1`, Explicit Out-of-Scope Freeze, dan Entry Gate tersedia | §13 & §22 | **PASS** |
| **PO-27** | Risk Matrix, Accounting Checklist, Tenant Check, dan PO Worksheet terformat seragam | §14, §15, §16, §19 | **PASS** |
| **PO-28** | Mengakhiri sesi dengan `FINAL HARD STOP` dan tanpa memulai implementasi | §23 & §24 | **PASS** |

---

## 22. Explicit Out-of-Scope Freeze

Selama `P22.0` dan hingga ada otorisasi eksplisit Product Owner berikutnya, hal-hal berikut **BEKU TOTAL** (*Out-of-Scope Freeze*):
1. Implementasi `P22.1`, `P22.2`, `P22.3`, `P22.4`, maupun `P22.5`.
2. Perubahan pada `JournalPostingService`, `AllocationPolicyEngine`, `PaymentAllocationEngine`, `FiscalPeriodService`, `BrivaExportService`, `BankTransferPostingCoordinator`, dan modul Payroll/Attendance/Fund.
3. Penutupan buku Juli 2026 (`closePeriod('2026-07')` / `P0-08`) atau koreksi saldo historis Juli 2026.
4. Perubahan terhadap `OPEN_DECISIONS.md` dan seluruh laporan Phase 21.
5. Penambahan item `RINCIAN MAKMUR` (`R14/L3`) ke komponen mana pun.

---

## 23. Next Step & Prompt Readiness

**Kondisi Transisi ke `P22.1`:**
- `P22.1` **siap disusun prompt implementasinya dan dijalankan** segera setelah Product Owner mengembalikan Worksheet §14 dengan keputusan final untuk **`DEC-W1-01`**, **`DEC-W1-02`**, **`DEC-W1-03`**, dan **`DEC-W1-04`**.
- **P22.1 Authorization Status:** **`PENDING PO APPROVAL`** (otorisasi coding `P22.1` **belum diberikan**).
- **P22.2–P22.5 Authorization Status:** **`NOT AUTHORIZED`**.

Langkah berurutan setelah `P22.0`:
1. Product Owner mengisi dan menandatangani Worksheet §14 (minimal `DEC-W1-01`–`DEC-W1-04` untuk membuka `P22.1`; idealnya sekaligus mengonfirmasi `DEC-W1-05A`–`DEC-W1-09` atau menjadwalkan persetujuan sebelum `P22.2`/`P22.3`/`P22.4`).
2. Product Owner menerbitkan **Prompt Implementasi Resmi `P22.1`** berbasis keputusan terpilih.

---

## 24. Final Hard Stop

**STATUS P22.0:** **`B. READY WITH OPEN PO DECISIONS`**  
**MODE:** `STRICT READ-ONLY — COMPLETED`  

**HARD STOP.** Tidak ada kode aplikasi, test, migrasi, konfigurasi, atau database yang diubah. Implementasi `P22.1` dan subfase Wave 1 berikutnya **DITAHAN TOTAL** sampai Product Owner memberikan keputusan resmi atas Worksheet §14 dan menerbitkan persetujuan eksplisit implementasi `P22.1`.
