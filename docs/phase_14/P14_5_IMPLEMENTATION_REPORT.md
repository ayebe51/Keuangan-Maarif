# Laporan Implementasi Subfase P14.5 — Idempotent Bank Import Security, File Guards & Concurrency Hardening

- **Phase / Subphase:** Phase 14 / `P14.5`
- **Tanggal:** `2026-12-11`
- **Cakupan:** Penutupan `GAP-P14-05b` (`TenantContext` `SUPER_ADMIN` pada `BankImportService`) dan `GAP-P14-06` (partial unique index & lock anti-race `bank_imports`, perbaikan bug `.tmp` PHP upload & bug rollback status `FAILED`, validasi file korup/ekstensi, guard mutlak sheet `RINCIAN MAKMUR` `R14/L3`), serta verifikasi matriks keamanan `SEC-P14-16` s.d. `SEC-P14-18`
- **Verdict:** **`PASS`**

---

## 1. Executive Summary

Subfase **`P14.5`** memperkeras pipeline impor rekening koran bank dan kas dari hulu hingga database PostgreSQL 16.11:
1. **`GAP-P14-05b` (`SUPER_ADMIN` Tenant Resolution):** `BankImportService::importFile()` kini membaca organisasi aktif via `TenantContext` sebelum fallback ke `$user->organization_id`, sehingga `SUPER_ADMIN` (`organization_id = null`) dapat melakukan impor lintas konteks via header `X-Organization-ID`.
2. **`GAP-P14-06` & Bug Real Upload Fixes:**
   - Menambahkan kolom `allow_duplicate_override` dan partial unique index `uk_bank_imports_org_acc_hash_active` pada `(organization_id, bank_account_id, file_hash) WHERE file_hash IS NOT NULL AND status <> 'failed' AND allow_duplicate_override = false` (scoped per `bank_account_id` agar multi-sheet workbook seperti `7._JULI_2026.xlsx` tetap dapat diimpor untuk 4 buku kas/bank yang berbeda).
   - Membungkus reservasi batch `bank_imports` dalam transaksi `lockForUpdate()` pada `bank_accounts` dan konversi `QueryException` (`23505`) ke `DuplicateImportException` (`409 DUPLICATE_IMPORT`).
   - Memindahkan blok `try/catch` status `BankImportStatus::FAILED` ke **luar** `DB::transaction()` agar kegagalan parsing benar-benar menyimpan status `failed` (tidak ikut ter-rollback menjadi `processing`).
   - Memperbaiki resolusi parser melalui `BankStatementParserFactory::createForExtension($extension)` agar real HTTP upload dengan path `.tmp` PHP tidak tertolak `415`.
3. **File Safety & `R14/L3` Exclusion:** Memvalidasi ekstensi (`415`), ukuran non-kosong, magic bytes `PK` pada `.xlsx`, penolakan null-byte/HTML/script pada `.csv`/`.txt` (`422`), serta penolakan dan penyaringan mutlak sheet `RINCIAN MAKMUR` (`R14/L3`) pada `XlsxBankStatementParser`.

Seluruh targeted suite (`16/16 PASS`, `126` assertions), Laravel Pint PSR-12 (`passed`), full backend regression suite (**`855/855 PASS`**, `6.202` assertions), serta audit kebersihan dan indeks pada kedua database PostgreSQL lulus 100%.

---

## 2. Perubahan yang Dilakukan

| File | Jenis | Ringkasan Perubahan |
| :--- | :--- | :--- |
| [2026_12_11_200000_add_bank_import_idempotency_guards_for_p145.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_11_200000_add_bank_import_idempotency_guards_for_p145.php) | Baru (Migrasi #55) | Menambahkan kolom `allow_duplicate_override` (`boolean`, default `false`) dan partial unique index `uk_bank_imports_org_acc_hash_active` pada PostgreSQL (`allow_duplicate_override = false`) dan SQLite (`allow_duplicate_override = 0`). |
| [BankImport.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Models/BankImport.php) | Update Model | Menambahkan `allow_duplicate_override` pada `$fillable` dan cast `boolean`. |
| [BankStatementParserFactory.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Parsers/BankStatementParserFactory.php) | Perbaikan Upload `.tmp` | Menambahkan `createForExtension(string $extension)` yang dipanggil oleh `BankImportService` berdasarkan ekstensi asli file upload. |
| [XlsxBankStatementParser.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Parsers/XlsxBankStatementParser.php) | Hardening (`R14/L3` & XML) | Menolak explicit `sheet_name` `RINCIAN MAKMUR` dan workbook yang hanya berisi sheet `RINCIAN MAKMUR` (`InvalidBankStatementFormatException`), memfilter keluar `RINCIAN MAKMUR` sebelum fallback sheet pada multi-sheet workbook, serta mengaktifkan `libxml_use_internal_errors` saat parsing XML. |
| [BankImportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Services/BankImportService.php) | Hardening (`GAP-P14-05b`, `06`) | Mengadopsi `TenantContext`, validasi file signature (`validateStatementFile`), reservasi batch atomik (`lockForUpdate` + handling `23505` -> `DuplicateImportException`), `createForExtension`, serta pemindahan `catch (Throwable)` update `BankImportStatus::FAILED` keluar `DB::transaction()`. |
| [P145IdempotentBankImportTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P145IdempotentBankImportTest.php) | Baru (`SEC-P14-16`, `17a`, `18`, SQLite) | `3` skenario komprehensif: upload oleh `SUPER_ADMIN` + path `.tmp`, duplikat file sama & salinan renamed (`409`), override `allow_duplicate_file: true`, multi-sheet beda rekening, overlap baris lintas batch (`0` duplikat `bank_transactions`), ekstensi terlarang (`.php`/`.exe`/`.html` `415`), file kosong/HTML/XLSX korup (`422`), dan penolakan mutlak sheet `RINCIAN MAKMUR` (`R14/L3`). |
| [PostgreSqlP145ImportConcurrencyTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/PostgreSqlP145ImportConcurrencyTest.php) | Baru (`SEC-P14-17b`, Live PG 16.11) | `1` skenario uji balap nyata **3 proses OS PHP paralel (`proc_open`)** pada `maarif_keuangan_test`: membuktikan tepat `1` proses `imported`, `2` proses `duplicate`, nol transaksi ganda, eksistensi `uk_bank_imports_org_acc_hash_active`, serta penolakan raw SQL duplicate insert (`SQLSTATE 23505`). |

---

## 3. Bukti Pengujian & Quality Gates

1. **Dual-DB Migration (`maarif_keuangan` & `maarif_keuangan_test`):**
   - Output: `2026_12_11_200000_add_bank_import_idempotency_guards_for_p145 .. DONE` (`71.81ms` & `104.22ms`), total migrasi **`55`** di kedua database.
2. **Laravel Pint PSR-12:**
   - Output: `{"tool":"pint","result":"passed"}` (`exit code 0`) pada seluruh 7 file `P14.5`.
3. **Targeted Bank Import & Live PG Concurrency Suites (`4` file test):**
   - Command: `cd backend; php artisan test tests/Feature/P145IdempotentBankImportTest.php tests/Feature/PostgreSqlP145ImportConcurrencyTest.php tests/Feature/BankImportTest.php tests/Feature/PostgreSqlP133BankCashImportTest.php --no-ansi`
   - Output: **`16 / 16 PASS`** (`126` assertions, `12.37s`).
4. **Full Backend Regression Suite:**
   - Command: `cd backend; php artisan test --no-ansi`
   - Output: **`855 / 855 PASS`** (`6.202` assertions, `0` failed, `0` errors, `0` skipped, `573.42s`; **+4 tests**, **+59 assertions** dari `P14.4` `851/851`).
5. **PostgreSQL Dual-DB Cleanliness & Index Audit (pasca full PHPUnit):**
   - `maarif_keuangan`: `org_count=1` (`LP-MAARIF-CLP`), `migrations=55`, index `uk_bank_imports_org_acc_hash_active` aktif, `disabled_triggers: []`.
   - `maarif_keuangan_test`: `org_count=1` (`LP-MAARIF-CLP`), `migrations=55`, index `uk_bank_imports_org_acc_hash_active` aktif, `disabled_triggers: []`, nol sisa org uji sementara.

---

## 4. Verdict & Langkah Berikutnya
- **Verdict `P14.5`:** **`PASS`**
- **Next Subphase (`P14.6`):** Full 10-Module Backend HTTP End-to-End Business Lifecycle Suite (`Auth -> RBAC -> Bank Import -> Classification -> Journal & Reversal -> AR -> Fund -> Bank Reconciliation -> 12 Reports + 4-Level Drill-Down + Export XLSX/PDF -> Audit Trail -> Period Close`) di SQLite & Live PostgreSQL 16.11 (`P146FullBackendE2ELifecycleTest.php` + `PostgreSqlP146FullE2ELifecycleTest.php`, `E2E-P14-01`–`10`, `SEC-P14-19`).
