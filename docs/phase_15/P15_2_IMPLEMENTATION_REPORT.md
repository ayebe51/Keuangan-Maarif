# Laporan Implementasi Subfase P15.2 — API Rate Limiting, Token TTL & Upload Security Hardening

- **Phase / Subphase:** Phase 15 / `P15.2`
- **Tanggal:** `2026-12-12`
- **Cakupan:** Penutupan `GAP-P15-02` & `GAP-P15-03` dan verifikasi matriks `PH-P15-02`, `PH-P15-03`, `PH-P15-04` (API named `RateLimiter`, masa berlaku token Sanctum `SANCTUM_TOKEN_EXPIRATION`, hardening batas 10 MB + `PK\x03\x04` + Zip-Bomb + Macro + XXE pada pipeline impor `.xlsx`).
- **Verdict:** **`PASS`**

---

## 1. Executive Summary

Subfase **`P15.2`** menutup dua celah kritis produksi sekaligus:
1. **`GAP-P15-02` (Rate Limiting & Token Expiration):** Menetapkan 4 named `RateLimiter` di [AppServiceProvider.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Providers/AppServiceProvider.php) (`auth-login` 10/mnt per `email|ip`, `bank-import` 15/mnt, `batch-mutation` 20/mnt, `report-export` 30/mnt per `user|ip`) dengan respons terstruktur `429 TOO_MANY_REQUESTS`, header `Retry-After`, pencatatan log keamanan, serta masa berlaku token Sanctum env-driven (`SANCTUM_TOKEN_EXPIRATION`, default `480` menit) pada [sanctum.php](file:///d:/apss-source/Keuangan%20maarif/backend/config/sanctum.php#L53).
2. **`GAP-P15-03` (XLSX Container & XML Upload Hardening):** Memperketat [BankImportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Services/BankImportService.php#L317-L360) (`<= 10 MB`, blokir path traversal / null byte pada nama berkas, validasi header ZIP `PK\x03\x04`) serta [XlsxBankStatementParser.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Parsers/XlsxBankStatementParser.php) melalui helper `validateOpenXmlSafety()` dan `loadSafeSimpleXml()` (batas <= 500 entri ZIP, <= 25 MB/entri, <= 50 MB total dekompresi untuk menolak Zip Bomb, blokir `vbaProject.bin` & ekstensi eksekusi, serta blokir `<!DOCTYPE`/`<!ENTITY`/`<!ELEMENT` dengan `LIBXML_NONET`).

Seluruh targeted suites (`27/27 PASS`, `350` assertions), Laravel Pint PSR-12 (`passed`), full regression backend (**`863 / 863 PASS`**, `6.510` assertions), dan audit kebersihan dual PostgreSQL 16.11 lulus 100%.

---

## 2. Perubahan & Deliverables yang Dibuat

| File | Jenis | Ringkasan Perubahan |
| :--- | :--- | :--- |
| [sanctum.php](file:///d:/apss-source/Keuangan%20maarif/backend/config/sanctum.php#L53) | Konfigurasi | Menyetel `'expiration'` ke env `SANCTUM_TOKEN_EXPIRATION` dengan default aman `480` menit (8 jam). |
| [AppServiceProvider.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Providers/AppServiceProvider.php) | Hardening | Menambahkan `configureRateLimiting()` (`auth-login`, `bank-import`, `report-export`, `batch-mutation`) yang mengeluarkan `429 TOO_MANY_REQUESTS` terstruktur beserta warning log. |
| [api.php](file:///d:/apss-source/Keuangan%20maarif/backend/routes/api.php) | Routing Middleware | Memasang `throttle:auth-login`, `throttle:bank-import`, `throttle:report-export`, dan `throttle:batch-mutation` pada endpoint auth, import, ekspor, serta batch posting/klasifikasi/opening balance. |
| [BankImportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Services/BankImportService.php#L317-L355) | Hardening Domain | Menambahkan validasi path traversal/null byte nama berkas, batas domain `10 MB`, dan header ZIP eksak `"PK\x03\x04"`. |
| [XlsxBankStatementParser.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Parsers/XlsxBankStatementParser.php) | Hardening Parser | Menambahkan `validateOpenXmlSafety()` (Zip Bomb <= 500 entri / 25 MB per entri / 50 MB total, blokir `vbaProject.bin` & file eksekusi, blokir `..` traversal) dan `loadSafeSimpleXml()` (`<!DOCTYPE`/`<!ENTITY`/`<!ELEMENT` check + `LIBXML_NONET`). |
| [P152RateLimitAndUploadSecurityTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P152RateLimitAndUploadSecurityTest.php) | Baru (`PH-P15-02`–`04`) | `3` skenario: blokir brute-force `auth-login` (`429`) tanpa menstarve email lain; expiry token Sanctum di menit ke-481 (`401`) + throttle `/bank-imports` (`16`->`429`), batch (`21`->`429`), `/reports/*/export` (`31`->`429`); penolakan `.xlsx` berisi `xl/vbaProject.bin`, XXE `<!DOCTYPE`, Zip Bomb `26 MB`, >500 entri ZIP, dan kelulusan `.xlsx` valid (`201`). |

---

## 3. Bukti Pengujian & Quality Gates

1. **Laravel Pint PSR-12 (`6` file PHP `P15.2`):**
   - Output: `{"tool":"pint","result":"passed"}` (`exit code 0`).
2. **Targeted Security Suites (`5` file test: `P152`, `P141`, `P145`, `BankImportTest`, `AuthApiTest`):**
   - Output: **`27 / 27 PASS`** (`350` assertions, `12.077s`).
3. **Full Backend Regression Suite (`cd backend; php artisan test`):**
   - Output: **`863 / 863 PASS`** (`6.510` assertions, `0` failed, `0` errors, `0` skipped, `975.437s`; **+3 tests**, **+98 assertions** dari `P15.1` `860/860`).
4. **Audit Kebersihan Dual Database PostgreSQL 16.11 (`verify_pg_clean.php` pasca full PHPUnit):**
   - `maarif_keuangan`: `migrations = 56`, `org_count = 1` (`["LP-MAARIF-CLP"]`), `8/8` triggers `"O"`, `disabled_triggers = []`, `114` CHECK constraints, `2026-07` `open`.
   - `maarif_keuangan_test`: `migrations = 56`, `org_count = 1` (`["LP-MAARIF-CLP"]`), `8/8` triggers `"O"`, `disabled_triggers = []`, `114` CHECK constraints, `2026-07` `open`.

---

## 4. Verdict & Langkah Berikutnya

- **Verdict `P15.2`:** **`PASS`**
- **Next Subphase (`P15.3`):** HTTP Security Headers & CORS Hardening (`GAP-P15-04`, `PH-P15-05`, `PH-P15-06` — `SecurityHeadersMiddleware`, `X-Correlation-ID` pada `config/cors.php`, serta CSP/HSTS/Cache-Control no-store).
