# P20.3 — OFFICIAL BRI ACCOUNT NUMBERS, PARSER HARDENING & ZERO-FLOAT IMPLEMENTATION REPORT

> **Subfase:** `P20.3` (Track P0)  
> **Status:** **PASS**

---

## 1. Masalah yang Diselesaikan

1. Master data bank BRI masih memakai nomor placeholder (`0106-01-000308-30-8`, `0106-01-000304-30-0`, `0106-01-000538-53-8`) alih-alih nomor rekening resmi BRI 15-digit (`CONF-17`: `010601003863308`, `010601002332304`, `010601006013538`).
2. `XlsxBankStatementParser::resolveSheetFile()` sebelumnya mengekstrak `preg_match('/(\d{3,4})/', ...)` yang mengambil 4 digit awal (`0106`) dan tidak memvalidasi kecocokan nomor rekening di preamble file terhadap `BankAccount` tujuan.
3. Terdapat sisa cast `(float)` moneter di `BankTransactionNormalizer`, `FingerprintGenerator`, `InvoiceReferenceMatcher`, dan `ClassificationRule`, serta `balance_after` yang di-null-kan ketika saldo tepat `0.00`.

---

## 2. Perubahan Kode & Migrasi

- **Migration:** [2026_12_20_100100_standardize_official_bri_account_numbers_for_p203.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_20_100100_standardize_official_bri_account_numbers_for_p203.php) — diterapkan pada `maarif_keuangan` & `maarif_keuangan_test`.
- **Seeders, Migration Services, Frontend & Tests:** Penyelarasan nomor rekening resmi 15-digit di `48` file backend + `MasterBankPanel.vue`.
- **Parsers & Normalizer:** [XlsxBankStatementParser.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Parsers/XlsxBankStatementParser.php) (`substr($digits, -3)` & `assertSheetMatchesTargetAccount`), [CsvBankStatementParser.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Parsers/CsvBankStatementParser.php) (validasi rekening di preamble), [BankTransactionNormalizer.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Services/BankTransactionNormalizer.php) (zero `(float)`, preserve `balance_after = 0.00`, tag `UNKNOWN_SENDER`), [FingerprintGenerator.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Services/FingerprintGenerator.php), [InvoiceReferenceMatcher.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Classification/Matchers/InvoiceReferenceMatcher.php), dan [ClassificationRule.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Classification/Models/ClassificationRule.php).
- **Test Baru:** [P20_3_OfficialBriAccountsAndParserTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P20_3_OfficialBriAccountsAndParserTest.php).

---

## 3. Hasil Verifikasi

- **PHPUnit Suite (`P20_3_OfficialBriAccountsAndParserTest`, `BankImportTest`, `MasterDataTest`, `P145`, `P131`, `P136`):** **32/32 PASS** (`740` assertions); rerun `P20_3_OfficialBriAccountsAndParserTest` pasca-Pint: **4/4 PASS** (`16` assertions).
- **Dual PostgreSQL DB Migration (`maarif_keuangan` & `maarif_keuangan_test`):** Kedua DB menampilkan `010601003863308, 010601002332304, 010601006013538, KAS-TUNAI-01`.
- **Laravel Pint PSR-12:** **PASS**.
