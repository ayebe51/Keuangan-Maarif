# Implementation Report — Phase 20.7: 1-to-N Bank Transaction Split & Live PostgreSQL Concurrency

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Subphase:** `P20.7` — 1-to-N Bank Transaction Split & Live PG Concurrency Hardening  
**Status:** `DONE` (Verified)  
**Date:** 2026-12-26

---

## 1. Executive Summary

Subphase `P20.7` menambahkan mekanisme pemecahan **1 mutasi bank menjadi N pos klasifikasi/jurnal (`BankTransactionSplit`)** yang:
- Mempertahankan keutuhan mutasi induk (`BankTransaction->amount` dan `BankRawSource` tidak pernah dimutasi),
- Menegakkan penjumlahan `BCMath` tepat (`bccomp(SUM(splits.amount), parent.amount, 2) === 0`),
- Menjaga isolasi akun kontrol COA (`1210` & `21xx` diblokir dari split langsung; `2200` dilarang terikat ke `Fund`),
- Menegakkan `DEC-002` (Maker ≠ Checker) baik pada service maupun database PostgreSQL constraint `chk_bt_splits_sod`,
- Menghasilkan satu `JournalEntry` komposit seimbang via `JournalPostingService` + `journal_entry_sources` (`source_type = 'bank_transaction_split'`) yang kompatibel penuh dengan pencocokan **L3 Aggregate (`ONE_BANK_TO_MANY_LEDGER`)** di `ReconciliationItemService::createAggregateMatch()`,
- Diverifikasi secara multi-proses paralel di atas **PostgreSQL 16.11 live** (`maarif_keuangan_test`).

---

## 2. Deliverables & Perubahan Kode

- **Migration (Applied to Both PostgreSQL DBs):**
  - [`2026_12_20_100400_create_bank_transaction_splits_table_for_p207.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_20_100400_create_bank_transaction_splits_table_for_p207.php) — Tabel `bank_transaction_splits` + constraint PostgreSQL (`chk_bt_splits_amount_pos`, `chk_bt_splits_sod`, `chk_bt_splits_status`) serta pembaruan `chk_je_sources_type` pada `journal_entry_sources` untuk menyertakan `'bank_transaction_split'`.
- **Models & Services:**
  - [`BankTransactionSplit.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Models/BankTransactionSplit.php) (casts `amount => 'decimal:2'`).
  - [`BankTransaction.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Models/BankTransaction.php) (relasi `splits()`).
  - [`JournalEntrySource.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Accounting/Models/JournalEntrySource.php) (`TYPE_BANK_TRANSACTION_SPLIT`).
  - [`BankTransactionSplitService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Bank/Services/BankTransactionSplitService.php) (`split()` + `approveAndPostComposite()`).
- **Controller & Routes:**
  - [`BankTransactionController.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/BankTransactionController.php) (`splits`, `createSplits`, `approveSplits`) dengan RBAC gate `bank.view`/`classification.review`/`journal.approve`+`journal.post`.
  - [`api.php`](file:///d:/apss-source/Keuangan%20maarif/backend/routes/api.php) (`GET/POST /bank-transactions/{id}/splits` & `POST /bank-transactions/{id}/splits/approve-post`).
- **Tests:**
  - [`P20_7_BankTransactionSplitTest.php`](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P20_7_BankTransactionSplitTest.php)
  - [`PostgreSqlP20PhaseConcurrencyTest.php`](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/PostgreSqlP20PhaseConcurrencyTest.php)

---

## 3. Verifikasi & Bukti Uji

1. **Dual PostgreSQL Migrations (`maarif_keuangan` & `maarif_keuangan_test`):**
   - `2026_12_20_100400_create_bank_transaction_splits_table_for_p207`: **DONE** (`228.21ms` primary / `401.81ms` test).
2. **Feature & Live PostgreSQL 16.11 Concurrency Suite:**
   - Command: `cd backend; php artisan test tests/Feature/P20_7_BankTransactionSplitTest.php tests/Feature/PostgreSqlP20PhaseConcurrencyTest.php`
   - Result: **5/5 PASS (44 assertions, 0 failures, 0 skipped, 17.59s)**:
     - Penolakan `< 2` baris, mismatch jumlah BCMath, penolakan akun kontrol `1210` & `2110`, dan larangan `Fund` terikat ke `2200`.
     - Penegakan Maker ≠ Checker (`SegregationOfDutiesException`), pelestarian nominal mutasi induk, integrasi `L3_AGGREGATE` `ONE_BANK_TO_MANY_LEDGER`.
     - RBAC endpoint API (`401`, `201`, `403`, `200`).
     - Live PostgreSQL `FOR UPDATE` race test untuk concurrent `approveAndPostComposite()` (`1` menang, `1` ditolak bersih, tepat `1` `JournalEntry`).
     - Live PostgreSQL `FOR UPDATE` race test untuk concurrent `FundRealizationService::approveAndPost()` pada `AllocationEntitlement` Rp 3.000.000 (`1` menang Rp 2.000.000, `1` ditolak bersih).
3. **Laravel Pint PSR-12:**
   - `./vendor/bin/pint --test` pada seluruh file `P20.7`: **PASS**.
