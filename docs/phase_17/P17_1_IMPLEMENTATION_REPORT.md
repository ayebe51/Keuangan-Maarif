# P17.1 IMPLEMENTATION REPORT — SKEMA DATABASE, CONSTRAINTS & SEEDER TARIF
## Phase 17 — Modul Iuran Siswa & Integrasi BRI Smart Billing (BRIVA)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Subfase:** `P17.1` (`V-P17-01`)  
**Status:** **`PASS`**  
**Tanggal:** 2026-12-15  
**Acuan:** [PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md), [PHASE_17_IMPLEMENTATION_ROADMAP.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_IMPLEMENTATION_ROADMAP.md), [PHASE_17_VERIFICATION_MATRIX.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_VERIFICATION_MATRIX.md)

---

## 1. Ringkasan Eksekusi `P17.1`

Subfase **`P17.1`** telah mengimplementasikan fondasi skema database, PostgreSQL CHECK constraints, trigger immutability, enum & model domain, pembaruan RBAC `tuition.*`, serta seeder `BillingType = IURAN_SISWA` beserta 14 tarif aktif (`MI/SD/MTS/SMP/MA/SMA/SMK × murni/afiliasi`) di SQLite dan kedua database PostgreSQL 16.11 (`maarif_keuangan` & `maarif_keuangan_test`).

---

## 2. Daftar Perubahan File

| Kategori | File | Ringkasan Perubahan |
| :--- | :--- | :--- |
| **Migrations (4)** | [2026_12_15_100000_create_tuition_master_and_enrollment_tables_for_p171.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_15_100000_create_tuition_master_and_enrollment_tables_for_p171.php) | Tabel `school_profiles` (+ partial unique index `briva_customer_id`, `briva_number`), `academic_years`, `school_student_enrollments` + PG CHECK constraints |
| | [2026_12_15_100100_extend_tariff_versions_for_affiliation_p171.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_15_100100_extend_tariff_versions_for_affiliation_p171.php) | Kolom `affiliation_status` (`ALL`/`murni`/`afiliasi`), perluasan `uk_tariff_org_bt_sl_aff_version`, `chk_tariff_school_level` (+ `SD`), & `chk_tariff_affiliation_status` |
| | [2026_12_15_100200_create_tuition_batch_import_export_tables_for_p171.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_15_100200_create_tuition_batch_import_export_tables_for_p171.php) | Tabel `tuition_billing_batches`, `tuition_billing_batch_items` (`CHECK computed_amount = student_count * unit_tariff`), `tuition_import_batches`, `tuition_import_rows`, `briva_export_batches` |
| | [2026_12_15_100300_add_tuition_immutability_triggers_for_p171.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_15_100300_add_tuition_immutability_triggers_for_p171.php) | 3 trigger PostgreSQL (`SQLSTATE P0001`) pada `school_student_enrollments` (`locked`), `tuition_billing_batches` (`issued`), & `tuition_billing_batch_items` |
| **Enums (6)** | [SchoolLevel.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/SchoolLevel.php), [AffiliationStatus.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/AffiliationStatus.php), [EnrollmentStatus.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/EnrollmentStatus.php), [TuitionBillingBatchStatus.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/TuitionBillingBatchStatus.php), [TuitionImportType.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/TuitionImportType.php), [TuitionImportStatus.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/TuitionImportStatus.php) | Penambahan `SD` & 5 enum domain Iuran Siswa |
| **Models (10)** | [TariffVersion.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/TariffVersion.php), [Counterparty.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Counterparty/Models/Counterparty.php), [SchoolProfile.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/SchoolProfile.php), [AcademicYear.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/AcademicYear.php), [SchoolStudentEnrollment.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/SchoolStudentEnrollment.php), [TuitionBillingBatch.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/TuitionBillingBatch.php), [TuitionBillingBatchItem.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/TuitionBillingBatchItem.php), [TuitionImportBatch.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/TuitionImportBatch.php), [TuitionImportRow.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/TuitionImportRow.php), [BrivaExportBatch.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/BrivaExportBatch.php) | Cast moneter `'decimal:2'`, relasi tenant & domain |
| **RBAC & Seeders** | [Permission.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Organization/Models/Permission.php), [RbacSeeder.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/RbacSeeder.php), [BillingTypeSeeder.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/BillingTypeSeeder.php) | 5 permission `tuition.*` (`49` total permission); `IURAN_SISWA` (`1210`/`4100`) + 14 `TariffVersion` aktif |
| **Tests & Support** | [PostgresTestCleanup.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Support/PostgresTestCleanup.php), [P171TuitionSchemaAndSeederTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P171TuitionSchemaAndSeederTest.php), [PostgreSqlP171TuitionSchemaAndTriggersTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/PostgreSqlP171TuitionSchemaAndTriggersTest.php), [P156DatabaseBackupTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P156DatabaseBackupTest.php), [P157RestoreDrillTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P157RestoreDrillTest.php) | Test skema/seeder/trigger `P17.1` & pembaruan paritas dinamis `P156`/`P157` (`>= 56/8/114` + exact match terhadap live DB) |

---

## 3. Bukti Verifikasi & Kualitas

| Gate / Verifikasi | Hasil Terukur |
| :--- | :--- |
| **Dual PostgreSQL 16.11 Parity** | `maarif_keuangan` & `maarif_keuangan_test` 100% identik: `64` tabel, `60` migrasi (`Ran`), `1` organisasi (`LP-MAARIF-CLP`), `11` trigger aktif (`O`), `142` total CHECK constraint (`140` di `public`), `0` database `maarif_drill_*` tertinggal |
| **Laravel Pint PSR-12** | **PASS** (`{"tool":"pint","result":"passed"}`) pada seluruh file PHP baru/diubah |
| **Full Backend PHPUnit Regression (`php artisan test`)** | **PASS** — **`888/888` tests (`6.922` assertions)**, `0` failed, `0` errors, `0` skipped (`764.450 ms`) |
| **Golden Baseline Juli 2026 (`maarif:verify-reports-juli-2026`)** | **PASS** — `all_gates_passed: true`, `unexplained_discrepancy: "0.00"`, `r14_l3_rincian_makmur_excluded: true` |
| **Zero Float & R14/L3 Scan** | `0` kemunculan `(float)` / `(double)` / `floatval()` dan `0` kemunculan `RINCIAN MAKMUR` pada file `P17.1` |

---

## 4. Verdict `P17.1`

**`PASS`** — Seluruh gerbang **`P17.1` (`V-P17-01`)** terpenuhi dan siap berlanjut ke **`P17.2`** (Master Madrasah, Data Siswa & Staging Import Excel/CSV).
