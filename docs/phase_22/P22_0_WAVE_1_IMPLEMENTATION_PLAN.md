# P22.0 — WAVE 1 (`PHASE 22`) IMPLEMENTATION PLAN
## Master Terpadu Madrasah & TA (`P22.1`), Katalog & Tarif (`P22.2`), General Program Billing (`P22.3`), Faktur PDF (`P22.4`) & Verification Gate (`P22.5`/`P22.8`)

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap (`ayebe51/Keuangan-Maarif`)  
**Phase:** `Phase 22` / **Wave 1** (`P1-01`, `P1-02`, `P1-03`)  
**Baseline:** `main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309` | `73` Migrations | Laravel 13 / PHP 8.3 / PostgreSQL 16.11  
**Stage Status:** **`P22.0` IMPLEMENTATION PLAN READY — AWAITING EXPLICIT PO CODING AUTHORIZATION FOR `P22.1`**  
**Decision Input:** Persetujuan eksplisit User/Owner di chat tanggal `2026-12-31` atas seluruh `18` rekomendasi [`P22_0S1_EXCEL_DRIVEN_OWNER_DECISION_RECOMMENDATIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S1_EXCEL_DRIVEN_OWNER_DECISION_RECOMMENDATIONS.md) (`17` PO + `1` AO `DEC-P22-006`).  
**Plan File:** [`docs/phase_22/P22_0_WAVE_1_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_22/P22_0_WAVE_1_IMPLEMENTATION_PLAN.md)

---

## 1. Tujuan & Prinsip Arsitektur Wave 1

Plan ini menerjemahkan seluruh keputusan yang telah disepakati pada `P22.0-S1` menjadi cetak biru implementasi bertahap (`P22.1` -> `P22.8`) di atas fondasi `Phase 21` (`FINAL ACCEPTED`) dengan memegang teguh seluruh invarian [`AGENTS.md`](file:///d:/apss-source/Keuangan%20maarif/AGENTS.md):

1. **Single Accounting Core:** Seluruh mutasi GL tetap 100% melewati [`InvoiceService`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php), `PaymentAllocationEngine`, dan `JournalPostingService` (`journal_entry_sources`). Nol mesin akuntansi kedua dan nol perubahan bypass `21xx`/`1210`/`2200`.
2. **Strict Tenant Isolation & Maker-Checker (`DEC-002`):** Seluruh tabel baru berkolom `organization_id NOT NULL` dengan `BelongsToTenant`, `pg_advisory_xact_lock`, dan PostgreSQL CHECK constraints (`created_by <> approved_by`).
3. **Permanent Exclusions & Carryovers Preserved:** **`RINCIAN MAKMUR` (`R14/L3`)** tetap dikecualikan mutlak; **`P0-08` (closing Juli 2026)** tetap `DEFERRED` (data Juli 2026 hanya dipakai sebagai *Reference Sample Dataset* pada pengujian); `6` backlog minor Wave 0 tidak diubah kecuali yang diizinkan eksplisit.
4. **Sequential Subphase Discipline (`AGENTS.md` §3):** Setiap subfase berakhir dengan test suite relevan, Pint PSR-12 (`./vendor/bin/pint --test`), `php artisan test` full regression, dan laporan `P22_{sub}_IMPLEMENTATION_REPORT.md` sebelum melangkah ke subfase berikutnya.

---

## 2. Penguncian 18 Keputusan & Catatan Tata Kelola (`Sign-Off Hygiene`)

Persetujuan User pada `2026-12-31` mengunci opsi terpilih untuk seluruh `18` keputusan:

| Subfase Target | Decision ID & Pilihan Disepakati | Dampak Skema / Kode Wajib |
|---|---|---|
| **`P22.1`** | `DEC-W1-01 = Opt A` (Maks 1 TA aktif default); `DEC-W1-02 = DEFER` (zero `npsn`/`nsm` di `P22.1`); `DEC-W1-03 = Opt A` (Single Org Ownership); `DEC-W1-04 = Opt A` (Beneficiary tetap Wave 2); `DEC-P22-001 = Opt A` (Close TA blokir batch/enrollment baru, pelunasan piutang bebas); `DEC-P22-002 = Opt A` (Onboarding atomik + Alias + Hard unique ID + Soft warning nama); `DEC-P22-003 = Opt A` (`/master-data` kanonik). | Tambah `is_closed`/`closed_at`/`closed_by` pada `academic_years`; `0` kolom `npsn`/`nsm`; `SchoolOnboardingService` + tab Madrasah & TA di `MasterDataView.vue`. |
| **`P22.2`** | `DEC-P22-004 = Opt B` (`catalog_products` + unit/grade-band/override/`tariff_components`); `DEC-P22-005 = Opt A` (Rilis bertahap aman sesuai AO); `DEC-P22-007 = Opt A` (`program_id` nullable di receivable & salin ke `journal_lines`); `DEC-W1-09 = Opt A` (`receivables.discount_amount` nominal); `DEC-P22-006 = Opt A` *(Non-GL Build-Up, `Dr 1210 / Cr 4xxx` saat issue, alokasi via `AllocationPolicyEngine` post-PAID)*. | Tutup **`H-01` & `H-02`** dahulu; migrasi `catalog_products`, `tariff_components`, extend `tariff_versions`, `receivables.program_id`, `invoice_items.program_id`, `billing_types.default_program_id`. |
| **`P22.3`** | `DEC-P22-008 = Opt B` (Staging batch program terpisah + 100% `InvoiceService`/GL); `DEC-W1-06 = Opt A` (1 produk per batch massal); `DEC-W1-07 = Opt A` (Preview skip `0`/duplikat, `approveAndIssue` atomic); `DEC-P22-009 = Opt B` (Batch `ISSUED` immutable; batal per faktur via `InvoiceService::cancel`). | Tutup **`H-03` & `H-04`** pada legacy `TuitionBillingBatchService`; migrasi `program_billing_batches` & `program_billing_batch_items` (`H-05` tetap aman). |
| **`P22.4`** | `DEC-W1-08 = Opt A` (Akses internal, BRIVA `CONF-17`, disclaimer bukan bukti bayar, tanpa QR); `DEC-P22-010 = Opt A` (Blokir `draft`/`cancelled` `HTTP 422`, single + merged batch PDF, `audit_logs`). | Tambah `InvoicePdfService` + `InvoicePdfController` berbasis DomPDF hardened (`isRemoteEnabled=false, isPhpEnabled=false`). |

> **Catatan Administratif Awal `P22.1` & `P22.2`:**  
> 1. Pada pembukaan `P22.1`, dokumen [`P22_0S_...md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S_PRODUCT_OWNER_ACCOUNTING_OWNER_DECISION_SIGN_OFF.md) dan [`OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md) akan diperbarui secara administratif (jika diizinkan bersama implementasi `P22.1`) untuk mencatat opsi terpilih PO/AO dan tanggal `2026-12-31`.  
> 2. **Konfirmasi Detail AO Sebelum `P22.2`:** Implementasi `DEC-P22-006 = Option A` pada `P22.2` tidak akan mengubah `SWL_ASAS -> 2120` atau memasuk-katalog-kan produk Kelompok 2 (`Modul MI`, `Naskah PAS/PAT`, `Seni PJOK`, `SK Guru`) sebelum dikonfirmasi rincian perlakuan `SWL_ASAS -> 2120` vs `4xxx` serta `Save`/diskon `30%` pada gerbang masuk `P22.2`. Sementara produk Kelompok 1 (`MOPDIK`, `Buku Ke-NU-an`, `SAKOMA`/single-COA, `Buku Ramadhan`, `LKS`) langsung siap dimodelkan dengan `Option A`.

---

## 3. Rencana Detail Per Subfase (`P22.1` – `P22.8`)

### SUBFASE `P22.1` — Master Terpadu Madrasah, Anti-Duplikasi & Tahun Ajaran (`P1-01`)

> **Hasil Re-Audit Mendalam `P22.1`:** Ditemukan **`15` celah nyata pada kode eksisting (`GAP-P221-01` s.d. `GAP-P221-15`)** di `SchoolProfileService`, `CounterpartyService`, `TuitionMasterController`, `TuitionImportService`, `StudentEnrollmentService`, `TuitionBillingBatchService`, `AcademicYearService`, `RbacSeeder`/`navigation.ts`, serta `MasterCounterpartyPanel.vue`/`tuition` panels. Seluruhnya wajib ditutup dalam `P22.1`.

- **Entry Gate:** Persetujuan implementasi tertulis PO untuk `P22.1`. (Tidak memblokir maupun bergantung pada `DEC-P22-006`.)
- **Database Migration (1 file):**
  - `2026_12_21_100000_extend_academic_years_and_school_phones_for_p221.php`
  - Pada `academic_years`: tambah `is_closed BOOLEAN NOT NULL DEFAULT false`, `closed_at TIMESTAMP NULL`, `closed_by BIGINT NULL` (FK `users.id` `nullOnDelete`), index `idx_academic_years_org_closed`, **PG partial unique index `uk_academic_years_org_single_active` (`WHERE is_active = true`)**, serta PG CHECK:
    - `chk_academic_years_close_audit CHECK (is_closed = false OR closed_at IS NOT NULL)`
    - `chk_academic_years_not_active_when_closed CHECK (NOT (is_active = true AND is_closed = true))` *(mencegah TA aktif sekaligus tertutup)* (`GAP-P221-09`).
  - Pada `counterparties` & `school_profiles` (`GAP-P221-04`): lebarkan `counterparties.phone` (`VARCHAR(20)` -> `VARCHAR(50)`) dan `school_profiles.headmaster_phone` (`VARCHAR(30)` -> `VARCHAR(50)`) agar selaras dengan validasi controller `max:50` dan format multi-nomor Excel tanpa error PG `22001` truncation.
  - **`school_profiles` tidak menambah `npsn`/`nsm`** (`DEC-W1-02 = DEFER`; `RA..SMK` dan partial unique BRIVA `uk_sp_org_briva_cust_active` / `uk_sp_org_briva_no_active` tetap utuh).
- **Backend Changes:**
  - **Shared Helper Baru `SchoolNameNormalizer`** (`backend/app/Domain/Receivable/Support/SchoolNameNormalizer.php`) (`GAP-P221-06`):
    - Menggantikan `TuitionImportService::normalizeSchoolKey()` (yang saat ini memiliki dead-code `str_replace('maarif', 'maarif', ...)` di `L718`).
    - Normalisasi kanonik dua tingkat: `strictKey()` (lowercase, hapus `'`, `’`, `` ` ``, `.`, `,`, `-`, spasi ganda) dan `similarityKey()` (ditambah konversi awalan `MIS`->`MI`, `MAS`->`MA`, `SDI`->`SD`, leading zero `01`->`1`, serta token opsional `nu`) untuk mendeteksi varian ejaan Excel (`506` varian -> klaster akurat) tanpa duplikasi logika.
  - **`AcademicYear` & [`AcademicYearService`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/AcademicYearService.php)** (`GAP-P221-09`, `GAP-P221-10`, `GAP-P221-11`):
    - Model `AcademicYear`: tambah `is_closed`, `closed_at`, `closed_by` ke `$fillable`/`$casts` + relasi `closer()`.
    - Konkurensi: `create()`, `activate()`, dan `close()` wajib mengambil **`pg_advisory_xact_lock`** (scoped `academic_year:{$orgId}`) + `lockForUpdate()`.
    - `activate(int $orgId, int $academicYearId, User $actor)`: tolak jika `is_closed = true` (`HTTP 422`), nonaktifkan tahun aktif lain pada org sama, aktifkan target (`DEC-W1-01 Opt A`), audit log `ACADEMIC_YEAR_ACTIVATED`.
    - `close(int $orgId, int $academicYearId, string $reason, User $actor)`: wajib `mb_strlen(trim($reason)) >= 10` (`422`); blokir jika masih ada `tuition_billing_batches` (`draft`/`pending_approval`) atau `school_student_enrollments` (`draft`/`pending_approval`), serta guard `Schema::hasTable('program_billing_batches')` (untuk kelanjutan `P22.3`); set `is_active = false, is_closed = true, closed_at = now(), closed_by = $actor->id`, audit `ACADEMIC_YEAR_CLOSED` (`DEC-P22-001 Opt A`).
    - `ensureOpenForBilling(int $orgId, int $academicYearId, bool $lockForUpdate = false)`: dipanggil pada seluruh titik mutasi TA baru:
      1. [`StudentEnrollmentService`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/StudentEnrollmentService.php): **`saveDraft()`, `submitForApproval()`, `approve()`, `bulkApprove()`**.
      2. [`TuitionImportService`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionImportService.php): **`preview()` dan `commit()`** untuk `SCHOOL_ENROLLMENTS`.
      3. [`TuitionBillingBatchService`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php): **`preview()`, `createDraft()`, `submit()`, dan `approveAndIssue()`** *(selalu kunci `FiscalPeriod` terlebih dahulu sebelum `AcademicYear` agar bebas deadlock)*.
      - Pertahankan **`PaymentAllocationEngine` & `CreditBalanceService` tidak terblokir** oleh `academic_years.is_closed`.
  - **Hardening `SchoolProfileService` + `SchoolOnboardingService` + `CounterpartyService`** (`GAP-P221-01`–`GAP-P221-08`):
    - **Fix Code Hijack (`GAP-P221-01`):** Hapus perilaku silent `firstOrCreate` saat `counterparty_id` tidak dikirim pada onboarding manual di `SchoolOnboardingService`/`SchoolProfileService`: cek `Counterparty::withTrashed()->where('organization_id', $orgId)->where('code', $code)->exists()` dengan `pg_advisory_xact_lock("school_onboarding:{$orgId}")` -> lempar `HTTP 422` jika bentrok (atau hasilkan kode otomatis anti-bentrok bila `code` dikosongkan).
    - **Fix Clear Nullable (`GAP-P221-02`):** Gunakan `array_key_exists('field', $data)` di `upsertProfile()` untuk `code`, `npwp`, `phone`, `email`, `address`, `headmaster_name`, `headmaster_phone`, `district_name`, `briva_customer_id`, `briva_number` sehingga nilai `""`/`null` dari form Edit benar-benar mengosongkan kolom DB (tidak tertutup `?? $existing`).
    - **Fix Stale BRIVA Group (`GAP-P221-03` & `GAP-P221-08`):** Normalisasi token `briva_number` & `briva_customer_id` (hapus spasi/tanda kutip) sebelum cek keunikan & simpan; hitung ulang default `briva_group_id`/`briva_group_name` secara otomatis bila `school_level` berubah (kecuali user mengisi eksplisit).
    - **Soft Duplicate Warning (`DEC-P22-002 Opt A`):** Sebelum membuat madrasah baru, scan `ROLE_SCHOOL` + `CounterpartyAlias` dengan `SchoolNameNormalizer::similarityKey()`. Jika ditemukan kandidat mirip dan `confirm_similar_name !== true`, kembalikan `HTTP 422` terstruktur (`error_code: 'SIMILAR_SCHOOL_EXISTS'`, `similar_schools: [...]` berisi `id`, `code`, `name`, `school_level`, `district_name`, `briva_number`). Jika `confirm_similar_name === true`, lanjutkan dalam 1 `DB::transaction()`.
    - **Alias & Safe Delete Guard (`GAP-P221-07`):** Tambah endpoint/service CRUD alias langsung di konteks madrasah (`/schools/{counterpartyId}/aliases`), tolak `alias_name` duplikat lintas counterparty (`HTTP 422`, case/space normalized — bukan unhandled SQL `23505`), dan blokir penghapusan `Counterparty ROLE_SCHOOL` yang sudah memiliki `schoolProfile` / transaksi (`422` arahkan ke nonaktif `is_active = false`).
    - **Controller & RBAC Unification (`GAP-P221-05`, `GAP-P221-12`):** Tambah validasi `code`, `npwp`, `is_active`, `aliases`, `confirm_similar_name` di `TuitionMasterController` + route kanonik `/api/v1/master-data/schools*` dan `/api/v1/master-data/academic-years*` (backward-compatible penuh dengan `/api/v1/tuition/schools*` dan `/api/v1/tuition/academic-years*`). Terima izin baca **`['master_data.view', 'master_data.manage', 'tuition.view', 'tuition.manage_master', 'receivable.view']`** dan izin tulis **`['master_data.manage', 'tuition.manage_master']`**.
- **Frontend Changes (`DEC-P22-003 Opt A`, `GAP-P221-12`, `GAP-P221-13`, `GAP-P221-14`):**
  - Update [`navigation.ts`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/router/navigation.ts#L127) untuk menu `master-data` agar menyertakan `'tuition.view'` & `'tuition.manage_master'` sehingga pengguna `/tuition` tidak terblokir `/unauthorized` saat memakai tautan cepat ke `/master-data`.
  - Perbarui [`MasterDataView.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/master-data/MasterDataView.vue):
    - Pisahkan menjadi tab kanonik **`Madrasah & Sekolah`** (`MasterSchoolsPanel.vue`: CRUD atomik Counterparty + SchoolProfile + BRIVA + Alias Drawer + modal konfirmasi *soft duplicate warning*), tab **`Tahun Ajaran`** (`MasterAcademicYearsPanel.vue`: buat, aktifkan single-active, dan `ConfirmDialog` tutup TA dengan reason `>= 10` char), dan tab **`Counterparty Umum & Alias`** (`MasterCounterpartyPanel.vue` dengan `roleLabels` lengkap `ALL_ROLES`: `school, payer, payee, bank, vendor, donor, government, internal` tanpa `'other'`).
    - Dukung query parameter URL `/master-data?tab=schools` dan `/master-data?tab=academic-years`.
  - Perbarui [`types/tuition.ts`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/types/tuition.ts) (`AcademicYearRecord` tambah `is_closed`, `closed_at`, `closed_by`), [`TuitionMasterAndImportPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/tuition/TuitionMasterAndImportPanel.vue), [`TuitionEnrollmentPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/tuition/TuitionEnrollmentPanel.vue), dan [`TuitionBillingPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/tuition/TuitionBillingPanel.vue): tambahkan tautan cepat ke `/master-data?tab=schools` & `?tab=academic-years`, tampilkan badge `Ditutup`, dan nonaktifkan TA tertutup dari pilihan input baru (while histori & pelunasan piutang tetap berjalan).
- **Acceptance Criteria `P22.1` (`GAP-P221-15` diperkuat):**
  - Feature tests PHPUnit (`P221MasterMadrasahAndAcademicYearTest.php`): seluruh 15 skenario (`code` hijack blocked `422`, clear BRIVA/phone to `null`, recalculated BRIVA group on level change, 50-char dual WA phone, alias conflict `422`, soft duplicate confirmation, `StudentEnrollmentService` & `TuitionImportService::commit()` & `TuitionBillingBatchService` semua menolak TA tertutup, **pelunasan faktur TA tertutup PASS**, RBAC `tuition.manage_master` & cross-tenant isolation `403/404`).
  - **PostgreSQL 16.11 Concurrency Tests di `P22.1`:** uji konkurensi langsung atas `AcademicYearService::activate()`/`close()` (jaminan 1 aktif & 0 aktif+tertutup) dan `SchoolOnboardingService::upsert()` (`code`/BRIVA race -> `422`, nol `500`/`23505`).
  - Vitest tests untuk `MasterSchoolsPanel`, `MasterAcademicYearsPanel`, `MasterCounterpartyPanel` (`ALL_ROLES`), dan closed TA guard di panel tuition.
  - Pint `--test`, full `php artisan test`, migrasi ke `maarif_keuangan` & test DB, serta laporan `docs/phase_22/P22_1_IMPLEMENTATION_REPORT.md`.

---

### SUBFASE `P22.2` — Katalog Produk, Tarif Multi-Unit/Grade-Band/Override & Fix `H-01`/`H-02` (`P1-02`)

- **Entry Gate:** `P22.1` lulus penuh + konfirmasi AO final atas perlakuan `SWL_ASAS -> 2120` & diskon cetak `30%` bila ingin langsung membuka produk Kelompok 2.
- **Perbaikan Keamanan Wajib Prasyarat (`H-01` & `H-02`):**
  1. **`H-01` Fix (`TariffVersion.php:8`):** Ganti `use App\Models\Organization;` yang tidak ada menjadi `use App\Domain\Organization\Models\Organization;` dan pasang `BelongsToTenant`.
  2. **`H-02` Fix (`InvoiceService::updateDraft()` & `ReceivableController::update()`):** Validasi kepemilikan `organization_id` untuk setiap `billing_type_id`, `tariff_version_id`, `catalog_product_id`, dan `program_id` pada `updateDraft()` agar tidak ada injeksi ID lintas tenant (`CrossTenantViolationException`).
- **Database Migrations (2 files):**
  - `2026_12_21_200000_create_catalog_products_and_program_links_for_p222.php`:
    - Buat `catalog_products`: `id`, `organization_id` FK, `billing_type_id` FK (`billing_types`), `default_program_id` nullable FK (`programs`), `code` (unique per org), `name`, `unit_measure` (`'per_siswa'|'per_eksemplar'|'per_dokumen'|'flat_per_madrasah'`), `school_level_scope` (default `'ALL'`), `description`, `is_active`, audit timestamps + PG CHECK constraints.
    - Tambah `default_program_id` nullable FK ke `billing_types`; tambah `program_id` nullable FK + index ke `receivables` dan `invoice_items` (`DEC-P22-007`).
  - `2026_12_21_200100_extend_tariff_versions_and_components_for_p222.php`:
    - Extend `tariff_versions`: `catalog_product_id` nullable FK (`catalog_products`), `unit_measure` (`DEFAULT 'per_siswa'`), `grade_band` (`DEFAULT 'ALL'`), `counterparty_id` nullable FK (`counterparties`), `program_id` nullable FK (`programs`).
    - Backfill baris existing menjadi `unit_measure = 'per_siswa', grade_band = 'ALL'`.
    - Ganti unique index lama `uk_tariff_org_bt_sl_aff_version` dengan kombinasi unique index yang aman di SQLite & PG (menggunakan `scope_signature` string kanonik dihitung deterministik pada layer tabel/unique index `uk_tariff_org_scope_version` atau PG partial unique indexes agar nol ambigu bahkan saat nullable `catalog_product_id` / `counterparty_id`), plus PG CHECK `chk_tariff_unit_measure` dan `chk_tariff_grade_band`.
    - Buat `tariff_components` (non-GL Price Build-Up `DEC-P22-006 Opt A`): `id`, `organization_id`, `tariff_version_id` FK cascade, `component_code`, `component_name`, `recipient_label`, `layer_visibility` (`'public_layer1'|'internal_layer2'`), `amount DECIMAL(18,2)`, `sort_order`, timestamps + PG CHECK `amount >= 0.00`.
- **Backend Changes:**
  - Models & Enums baru: `CatalogProduct`, `TariffComponent`, enum `UnitMeasure` & `GradeBand` (`ALL`, `I_III`, `IV_VI`, `IV_V`, `VI`, `IV`..`XII`).
  - `CatalogProductService` & `CatalogProductController` (`/api/v1/catalog-products` CRUD, toggle-active, Maker-Checker opsional/audit).
  - Perbarui `TariffVersionDTO` & [`TariffService`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TariffService.php):
    - Jika `components` diisi saat buat/update draft tarif: validasi `BCMath` ketat `bccomp(SUM(component.amount), tariff.amount, 2) === 0` (`HTTP 422` jika selisih). Nol posting GL dari `tariff_components`.
    - Pemecahan resolusi tarif (`resolveApplicableTariff`) mendukung pencocokan bertingkat deterministik: `(catalog_product_id?, counterparty_id override > null, school_level > ALL, affiliation_status > ALL, grade_band > ALL)` — menolak ambiguitas (`TariffAmbiguityException`).
    - Tetap 100% mempertahankan Maker != Checker (`TariffSelfApprovalException`) sebelum aktivasi.
  - Perbarui [`InvoiceService`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php): simpan snapshot `program_id` di `invoice_items` & `receivables`, lalu teruskan ke `JournalPostingService::createDraft()` (`JournalLine.program_id`) saat `issue()` (`DEC-P22-007 Opt A`). Pastikan `discount_amount` nominal tingkat faktur tetap utuh (`DEC-W1-09 Opt A`).
  - Tambah `CatalogProductSeeder` idempotent untuk Kelompok 1 Wave 1 (`MOPDIK`, `BUKU_KENUAN`, `LKS_KENUAN`, `BUKU_RAMADHAN`, `SAKOMA`).
- **Frontend Changes:**
  - Perbarui [`BillingTypesAndTariffsPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/receivables/BillingTypesAndTariffsPanel.vue) (Tab 5 `/receivables`): manajemen **Katalog Produk**, pemilihan `unit_measure`, `grade_band`, jenjang `RA..SMK`, optional **Override Madrasah**, pemetaan `default_program_id`, serta editor opsional **Rincian Harga (Layer 1 Publik vs Layer 2 Internal)** dengan indikator total real-time.
- **Acceptance Criteria `P22.2`:**
  - Test isolasi tenant `H-01` & `H-02` (SQLite & PG), CRUD `CatalogProduct`, validasi BCMath `tariff_components` (`SUM = amount`), resolusi prioritas override madrasah & grade-band (`I_III` vs `IV_VI`), verifikasi `JournalLine.program_id` terisi saat `InvoiceService::issue()` dan terjaga saat `reverse()`, zero regresi `IURAN_SISWA`.
  - Laporan `docs/phase_22/P22_2_IMPLEMENTATION_REPORT.md`.

---

### SUBFASE `P22.3` — General Program Billing Engine & Legacy `H-03`/`H-04` Remediation (`P1-03 Core`)

- **Entry Gate:** `P22.2` lulus penuh.
- **Perbaikan Legacy Wajib (`H-03` & `H-04`):**
  1. **`H-03` Fix (`TuitionBillingBatchService.php:70`):** Terima kunci API kanonik `$data['school_level']` dengan fallback `$data['school_level_filter']` agar filter jenjang dari API `/tuition` berfungsi benar.
  2. **`H-04` Fix (`TuitionBillingBatchService::createDraft()`):** Tambah kolom `idempotency_key VARCHAR(100) NULL` + unique index `uk_tbb_org_idempotency` pada `tuition_billing_batches` (lewat migrasi P22.3) dan kunci dengan `pg_advisory_xact_lock` agar klik ganda konkuren tidak menciptakan 2 draft batch identik.
- **Database Migration (1 file):**
  - `2026_12_21_300000_create_program_billing_and_h04_guard_for_p223.php`:
    - Tambah `idempotency_key` pada `tuition_billing_batches`.
    - Buat `program_billing_batches`: `id`, `organization_id` FK, `batch_number` (unique per org), `idempotency_key` nullable (unique per org saat not null), `academic_year_id` FK restrict, `semester` nullable smallInt, `billing_period` (`YYYY-MM`), `catalog_product_id` FK restrict (`DEC-W1-06 Opt A`: 1 produk per batch), `billing_type_id` FK restrict, `program_id` nullable FK, `school_level_filter`, `issue_date`, `due_date`, `fiscal_period_id` FK restrict, `total_schools`, `total_quantity`, `total_amount DECIMAL(18,2)`, `status` (`'draft'|'pending_approval'|'issued'|'cancelled'`), Maker-Checker (`created_by`, `approved_by`, `approved_at`, `issued_at`, `cancelled_by`, `cancelled_at`, `cancellation_reason`), timestamps + PG CHECKs (`created_by <> approved_by`, counts >= 0, dates).
    - Buat `program_billing_batch_items`: `id`, `organization_id` FK, `batch_id` FK cascade, `counterparty_id` FK restrict, `tariff_version_id` nullable FK restrict, `receivable_id` nullable FK nullOnDelete, `grade_band` (`DEFAULT 'ALL'`), `unit_measure`, `quantity INTEGER >= 0`, `unit_tariff DECIMAL(18,2)`, `discount_amount DECIMAL(18,2) DEFAULT 0.00`, `computed_amount DECIMAL(18,2)` (`CHECK computed_amount = (quantity * unit_tariff) - discount_amount`), `status` (`'pending'|'issued'|'skipped'`), `skip_reason` nullable, `notes`, timestamps.
    - Tambah `program_billing_batch_id` nullable FK pada `briva_export_batches` agar ekspor BRIVA mendukung batch program maupun batch tuition.
    - PG Immutability triggers pada `program_billing_batches` & `program_billing_batch_items` bila status sudah `issued` / `cancelled` (mengikuti pola `2026_12_15_100300`).
- **Backend Changes (`DEC-P22-008 Opt B`):**
  - `ProgramBillingBatchService` (`preview`, `createDraft`, `submit`, `approveAndIssue`, `cancel`):
    - **Idempotency (`pg_advisory_xact_lock`):** Mencegah pembuatan batch duplikat pada klik serentak (`createDraft`).
    - **Preview & Draft (`DEC-W1-07 Opt A`):** Menghitung tarif tiap madrasah per pesanan (`quantity` per grade-band/unit atau `1` untuk `flat_per_madrasah`). Baris `quantity = 0`, tidak ada tarif aktif, jenjang tidak cocok, atau sudah tertagih `(counterparty_id, catalog_product_id, billing_period, grade_band)` ditandai `SKIPPED` eksplisit (`skip_reason`) dan **tidak menerbitkan faktur Rp 0**. Validasi `academic_year.is_closed === false` (`DEC-P22-001`).
    - **`approveAndIssue` Atomic All-or-Nothing (`DEC-002` + `AGENTS.md` §2):** Cek `created_by !== $approver->id` (zero SuperAdmin bypass), kunci `FiscalPeriod` terlebih dahulu (`lockForUpdate: true`), tolak jika 0 item valid, lalu terbitkan seluruh item valid di dalam `DB::transaction()` memanggil **`InvoiceService::createDraft()` + `InvoiceService::issue()`** (1 Single Accounting Core `Dr 1210 / Cr 4xxx`).
    - **`cancel()` (`DEC-P22-009 Opt B`):** Hanya mengizinkan pembatalan batch `draft`/`pending_approval` (dengan alasan `>= 10` char). Batch `issued` **immutable**; pembatalan faktur tertentu setelah terbit tetap dilakukan melalui `InvoiceService::cancel()` per faktur (hanya bila belum ada alokasi/pembayaran).
    - Dukungan ekspor BRIVA Smart Billing (`.xls` / `.csv`) lewat perluasan `BrivaExportService`.
  - Controller & Routes: `ProgramBillingController` (`/api/v1/program-billing-batches/*` + `export-briva`).
- **Frontend Changes:**
  - Tambah panel operasional **"Penagihan Program Massal"** pada `/receivables` (Tab 2 `Daftar Tagihan` atau sub-tab terintegrasi di `/receivables`, menjaga struktur navigasi 5 tab utama P21.4) + worksheet input cepat pesanan per madrasah (qty/grade-band, preview skipped rows, approve-issue Maker-Checker, cancel reason `>= 10` char via `ConfirmDialog`, ekspor BRIVA).
- **Acceptance Criteria `P22.3`:**
  - `P223ProgramBillingBatchTest.php`: preview & skip baris `0`/duplikat, atomic rollback `approveAndIssue` bila 1 baris gagal `FiscalPeriod`/invalid, self-approval blocked (`403`/`422`), `1210` & `4xxx` + `program_id` terposting persis via `InvoiceService`, pelunasan multi-invoice di Payment Center (`P21.4R`), `closePeriod()` tie-out `0.00` selisih, serta test fix `H-03` & `H-04` pada legacy `TuitionBillingBatchService`.
  - Laporan `docs/phase_22/P22_3_IMPLEMENTATION_REPORT.md`.

---

### SUBFASE `P22.4` — Faktur Tagihan Resmi PDF Single & Batch (`P1-03 PDF`)

- **Entry Gate:** `P22.3` lulus penuh.
- **Database Migration:** Tidak ada (zero schema change; menggunakan `receivables`, `invoice_items`, `school_profiles`, `bank_accounts`, dan `audit_logs` yang ada).
- **Backend Changes (`DEC-W1-08 Opt A` & `DEC-P22-010 Opt A`):**
  - Baru `InvoicePdfService` (`backend/app/Domain/Receivable/Services/InvoicePdfService.php`) + Blade template hardened (`backend/resources/views/pdf/invoice.blade.php` & `invoice-batch.blade.php`), mengikuti standar `PayrollSlipPdfService.php` & `PdfReportExporter.php`:
    - Opsi DomPDF aman: `isRemoteEnabled => false`, `isPhpEnabled => false`, seluruh nilai teks di-escape `{{ }}`, scoping `organization_id`.
    - **Blokir status `draft` & `cancelled` (`HTTP 422`):** hanya `issued`, `partially_paid`, `paid`, `overdue` yang boleh dicetak.
    - **Konten Wajib Faktur:** Kop organisasi PC LP Ma'arif, judul **FAKTUR TAGIHAN**, Nomor Faktur, Tanggal Terbit & Jatuh Tempo, Nama & Kecamatan Madrasah, **BRIVA 15-digit (`CONF-17`)** + rekening bank tujuan (`bank_account_id` organisasi), tabel item tagihan (*hanya Layer 1 publik — komponen biaya internal `internal_layer2` tidak dicetak*), subtotal, `discount_amount`, nominal sudah terbayar, **Sisa Tagihan**, `Terbilang` Rupiah, dan disclaimer **"DOKUMEN TAGIHAN RESMI — BUKAN BUKTI PEMBAYARAN LUNAS"** *(tanpa QR code publik)*.
    - **Batch Merged PDF:** Cetak gabungan seluruh faktur terbit dalam 1 `program_billing_batch` atau `tuition_billing_batch` (maks batas aman per request + filter kecamatan opsional, mendukung SOP *Surat Edaran Tagihan per Kecamatan*).
    - **Audit Trail:** Setiap cetak/reprint single maupun batch dicatat ke `audit_logs` (`INVOICE_PDF_EXPORTED`, `BATCH_INVOICE_PDF_EXPORTED`).
  - Controller & Routes (`/api/v1/receivables/{id}/pdf`, `/api/v1/program-billing-batches/{id}/pdf`, `/api/v1/tuition/billing-batches/{id}/pdf`, dilindungi `throttle:report-export` & `receivable.view` / `tuition.view`).
- **Frontend Changes:**
  - Tombol **"Cetak Faktur PDF"** pada [`ReceivableInvoicesPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/receivables/ReceivableInvoicesPanel.vue) (disabled + tooltip bila status `draft`/`cancelled`) dan **"Cetak Semua Faktur (PDF)"** pada panel Batch Tagihan Program & Tuition.
- **Acceptance Criteria `P22.4`:**
  - `P224InvoicePdfExportTest.php`: HTTP `422` untuk `draft` & `cancelled`, HTTP `200` `application/pdf` untuk `issued`/`partially_paid`/`paid`, verifikasi lintas tenant `403/404`, audit log tercatat setiap print/reprint, Layer 2 internal `tariff_components` tidak bocor ke konten PDF, batch PDF menggabungkan multi-faktur valid.
  - Laporan `docs/phase_22/P22_4_IMPLEMENTATION_REPORT.md`.

---

### SUBFASE `P22.5` & `P22.8` — Reference E2E Flows, Golden Gate, Security & PostgreSQL Concurrency

- **`P22.5` — End-to-End Skenario Referensi Excel & Frontend Verification:**
  - Skenario uji otomatis berdasarkan dataset sampel Excel (`MOPDIK 798 eks`, `SAKOMA Rp 175rb`, `SK Guru RA 25rb vs MI 50rb`, `LKS MTs` baris `"tidak pesan"` diskip tanpa Rp 0, cicilan parsial + pelunasan multi-invoice di Payment Center -> buka gate alokasi + PDF Faktur Tagihan), diberi label jelas **`REFERENCE SAMPLE DATA ONLY — NOT JULY 2026 PERIOD CLOSING`**.
  - Menjalankan penuh: `npm run typecheck` (`0` errors), `npx vitest run`, `npm run build`, dan Playwright Live Laravel E2E (`0` API mocking).
  - Laporan `docs/phase_22/P22_5_E2E_VERIFICATION_REPORT.md`.
- **`P22.8` — Golden Gate, 20-Risk Adversarial Security & Isolated PostgreSQL 16.11 Concurrency (`AGENTS.md` §3):**
  - Verifikasi penuh SQLite full regression (`php artisan test`, `0` failed/skipped).
  - Verifikasi PostgreSQL 16.11 pada **instance scratch/test terisolasi non-produksi** (nol akses ke `maarif_keuangan`; menjaga port `5432` bersih atau menggunakan isolated PG instance sesuai aturan Wave 0 & `AGENTS.md` §2):
    - Concurrency stress tests untuk `H-04` (`tuition_billing_batches`), `ProgramBillingBatchService::createDraft()` (`idempotency_key` + `pg_advisory_xact_lock`), `approveAndIssue()`, dan `FiscalPeriodService::closePeriod()` tie-out (`1210` & `21xx` selisih `0.00`).
    - 20-Risk Adversarial Security audit (tenant isolation `H-01`/`H-02`, self-approval bypass, DomPDF SSRF/PHP execution, SQL injection, RBAC permission check).
    - Laravel Pint PSR-12 clean (`./vendor/bin/pint --test`).
    - Hasilkan `docs/phase_22/P22_8_GOLDEN_GATE_VERIFICATION_REPORT.md` & `docs/phase_22/PHASE_22_FINAL_SIGN_OFF_REPORT.md`.

---

## 4. Ringkasan Dampak Database & Estimasi Migrasi Baru

| Migrasi Rencana | Subfase | Tabel Terdampak | Risiko ke Data Historis |
|---|---|---|---|
| `2026_12_21_100000_extend_academic_years_and_school_phones_for_p221.php` | `P22.1` | `academic_years` (+`is_closed`, `closed_at`, `closed_by`, partial unique single active), `counterparties.phone` & `school_profiles.headmaster_phone` (`VARCHAR(50)`) | **Rendah** (additive & widening, default `false`) |
| `2026_12_21_200000_create_catalog_products_and_program_links_for_p222.php` | `P22.2` | `+catalog_products`; `billing_types`, `receivables`, `invoice_items` (+nullable `program_id`) | **Rendah** (additive nullable FK) |
| `2026_12_21_200100_extend_tariff_versions_and_components_for_p222.php` | `P22.2` | `tariff_versions` (+unit, grade_band, product_id, counterparty_id, program_id, unique index); `+tariff_components` | **Sedang** (drop & replace unique index — wajib uji backfill pada PG 16.11 & SQLite) |
| `2026_12_21_300000_create_program_billing_and_h04_guard_for_p223.php` | `P22.3` | `tuition_billing_batches` (+`idempotency_key`), `briva_export_batches` (+nullable FK); `+program_billing_batches`, `+program_billing_batch_items`, PG triggers | **Rendah–Sedang** (additive; trigger baru mengikuti pola P17.1) |

Seluruh migrasi baru wajib diterapkan ke **kedua database (`maarif_keuangan` & test/scratch DB yang terotorisasi) saat tahap implementasi** sesuai `AGENTS.md` §2. Saat tahap planning ini **0 migrasi dibuat maupun dijalankan**.

---

## 5. Urutan Langkah Saat Memulai (`Pre-Implementation Gate`)

1. **Product Owner mengotorisasi pelaksanaan `P22.1`** secara eksplisit berdasarkan plan ini.
2. Pada awal sesi `P22.1`: perbarui status tertulis pada [`P22_0S_...md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S_PRODUCT_OWNER_ACCOUNTING_OWNER_DECISION_SIGN_OFF.md) untuk mengarsipkan persetujuan Owner tanggal `2026-12-31`, lalu eksekusi **`P22.1`** secara penuh hingga regression PASS.
3. Sebelum **`P22.2`** menyentuh COA/`BillingType`, pastikan konfirmasi AO atas rincian teknis `SWL_ASAS -> 2120` dan `Save`/diskon `30%` sudah dikunci bersih.

---

**STATUS SAAT INI:** Implementation Plan `Phase 22 / Wave 1` selesai disusun di [`docs/phase_22/P22_0_WAVE_1_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_22/P22_0_WAVE_1_IMPLEMENTATION_PLAN.md). **Menunggu konfirmasi / otorisasi Product Owner untuk memulai implementasi `P22.1`.**
