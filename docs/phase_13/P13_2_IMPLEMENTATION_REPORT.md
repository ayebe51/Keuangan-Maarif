# P13.2 Implementation Report — Opening Balance (`Per 1 Juli 2026`), Opening AR & Opening Fund Migration

- **Subphase:** `P13.2` (Golden Migration — Opening Position `2026-07-01`)
- **Code & Live DB Verdict:** `PASS` *(Seluruh engine, seeder, command, SQLite/PostgreSQL regression suite `817/817 PASS`, serta eksekusi bersih & idempoten pada database utama `maarif_keuangan` terverifikasi `all_gates_passed = true`).*

---

## 1. Deliverables & Perubahan Implementasi

| No | Artefak | Lokasi | Ringkasan |
|---|---|---|---|
| 1 | ReceivableType Enum | [`ReceivableType.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/ReceivableType.php) | Menambahkan `case OPENING_BALANCE = 'opening_balance'` untuk membedakan invoice saldo awal dari tagihan pendapatan berjalan. |
| 2 | InvoiceService Opening GL Routing | [`InvoiceService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php) | Saat `receivable_type === 'opening_balance'`, penerbitan invoice mendebet `1210` (*Piutang Madrasah*) dan mengkredit `3100` (*Ekuitas Saldo Awal*, via `JournalEntry::TYPE_OPENING_BALANCE`) melalui `JournalPostingService` + `ReceivableSubledgerService`, mencegah kontaminasi akun `4xxx` maupun `21xx`. |
| 3 | Baseline Seeder Safeguards | [`GoldenJuli2026BaselineSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/GoldenJuli2026BaselineSeeder.php) | Menambahkan subjek sekolah agregat `SCH-COHORT-LPM` (`ROLE_SCHOOL`) dan memindahkan `target_account_id` pada `BillingType` `AR_1314..AR_HIST_POST_BRIVA` ke akun pendapatan `4120`/`4100` agar akun kontrol dana `21xx` tetap terisolasi (`FundGlReconciliationService`). |
| 4 | P13.2 Migration Engine | [`Juli2026OpeningMigrationService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Migration/Services/Juli2026OpeningMigrationService.php) | Layanan transaksional & idempoten memakai BCMath (`0` float cast) melalui Single Accounting Core (`OpeningBalanceService`, `InvoiceService`, `FundAllocationService`) serta gerbang verifikasi `SubledgerGlReconciliationService` & `FundGlReconciliationService`. |
| 5 | Artisan Command | [`MigrateJuli2026OpeningBalanceCommand.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Console/Commands/MigrateJuli2026OpeningBalanceCommand.php) | Command CLI `php artisan maarif:migrate-juli-2026-opening` dengan penegakan Maker != Checker (`DEC-002`) dan `TenantContext`. |
| 6 | SQLite Feature Test Suite | [`P132OpeningBalanceMigrationTest.php`](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P132OpeningBalanceMigrationTest.php) | Menguji paritas BCMath `74` invoice Opening AR (`606403478.00`), `11` Opening Fund (`2160741932.00`), `4` saldo awal Kas/Bank (`1481391404.00`), rekonsiliasi `D-P13-01` & `D-P13-03`, idempotensi replay, Maker-Checker `DEC-002`, penutupan periode `2026-07`, dan larangan float/`RINCIAN MAKMUR`. |
| 7 | Live PostgreSQL 16.11 Gate | [`PostgreSqlP132OpeningMigrationTest.php`](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/PostgreSqlP132OpeningMigrationTest.php) | Menguji migrasi & idempotensi penuh pada `maarif_keuangan_test` dalam organisasi sementara terisolasi (`tearDown()` membersihkan seluruh baris & trigger `trg_fund_ledger_entries_immutable` secara aman). |

---

## 2. Rekonsiliasi Neraca Awal & Resolusi Discrepancy (`Per 1 Juli 2026`)

1. **Kas & Bank (`1110`..`1140` via `OpeningBalanceService` -> Cr `3100`):**
   - `1110` Kas Tunai (`KAS-TUNAI-01`): `68.985.967,00`
   - `1140` BRI Tabungan 538 (`0106-01-000538-53-8`): `806.408.954,80`
   - `1130` BRI Giro 304 (`0106-01-000304-30-0`): `504.040.556,00`
   - `1120` BRI Giro 308 (`0106-01-000308-30-8`): `101.955.926,20`
   - **Total Kas & Bank:** **`1.481.391.404,00`**
2. **Opening Receivable (`1210` via `InvoiceService` -> Cr `3100`):**
   - `74` dokumen (`receivable_type = opening_balance`, status `issued`), mencakup seluruh `15` kohort Pre-BRIVA MI (`58.946.500,00`), `11` kohort Pre-BRIVA MTs (`56.519.300,00`), serta `25` kohort Post-BRIVA (`490.937.678,00`) di mana pembayar Juli `1314`, `1316`, dan `1317` dipecah per sekolah + sisa kohort agregat (`SCH-COHORT-LPM`) agar pelunasan `P13.4` mematuhi Anti-Lapping `RSK-06`.
   - **Total Opening AR (`1210`):** **`606.403.478,00`** (tie-out `BALANCED`, selisih `0,00`).
   - **Resolusi `D-P13-03`:** Kode `1315` tidak tercantum pada `NERACA AWAL BULAN`, sehingga Opening AR `1315` per `2026-07-01` = **`0,00`**.
3. **Opening Fund (`2110`–`2150` via `FundAllocationService::SOURCE_OPENING_BALANCE` <- Dr `3100`):**
   - `11` dana (`FND-2204-ASAS24` s.d. `FND-HIST-BRIVA`), seluruhnya di akun kontrol `2110`–`2150` (nol `2200`/`1210`).
   - **Total Opening Fund (`21xx`):** **`2.160.741.932,00`** (tie-out `BALANCED`, selisih `0,00`).
4. **Resolusi `D-P13-01` & Persamaan Akuntansi (`2026-07-01`):**
   - **Total Aktiva (`1110..1140 + 1210`):** **`2.087.794.882,00`**
   - **Total Kewajiban Dana (`2110..2150`):** **`2.160.741.932,00`**
   - **Ekuitas Saldo Awal (`3100` neto Kredit - Debet):** **`-72.947.050,00`** *(Debet bersih Rp72.947.050,00 — menjelaskan secara eksak pos `E9:E24` yang terlewati formula Excel `E78 = E25 + E75`)*.
   - **Persamaan Neraca (`Aktiva === Pasiva + Ekuitas`):** `2.087.794.882,00 === 2.160.741.932,00 + (-72.947.050,00) = 2.087.794.882,00` (**selisih `0,00`**).
   - **Total Journal Entries per migrasi:** `89` entri seimbang (`4` Kas/Bank + `74` Piutang + `11` Dana).

---

## 3. Eksekusi Clean Reset & Migrasi Database Utama (`maarif_keuangan`)

Setelah memperoleh otorisasi eksplisit pengguna untuk membersihkan sisa data uji dev pre-Phase 13 (`381` jurnal lama, `14` piutang `INV-ALLOC-TEST-*`, `285` mutasi bank dev, akun `p73..p78`), eksekusi bersih dijalankan pada database utama `maarif_keuangan`:

1. `php artisan migrate:fresh --force` (seluruh `51` migrasi bersih).
2. `php artisan db:seed --class=RbacSeeder`, `OrganizationSeeder`, dan `GoldenJuli2026BaselineSeeder` (periode aktif `2026-07` Juli 2026).
3. `php artisan maarif:migrate-juli-2026-opening` — hasil run #1:
   - `already_migrated = false`, `cash_and_bank.created_count = 4` (`1481391404.00`), `receivables.created_count = 74` (`606403478.00`), `funds.created_count = 11` (`2160741932.00`).
   - Saldo GL per `2026-07-01`: `1110 = 68985967.00`, `1120 = 101955926.20`, `1130 = 504040556.00`, `1140 = 806408954.80`, `1210 = 606403478.00`, `2110 = 514216252.00`, `2120 = 254339904.20`, `2130 = 295494582.00`, `2140 = 9000000.00`, `2150 = 1087691193.80`, `2200 = 0.00`, `3100_credit_net = -72947050.00`, `4xxx = 0.00`.
   - `all_gates_passed = true`, `ar_reconciliation_status = BALANCED`, `fund_reconciliation_status = BALANCED`.
4. Verifikasi idempotensi run #2 pada `maarif_keuangan`:
   - `already_migrated = true`, `created_count = 0` (`skipped_count = 4 / 74 / 11`), seluruh 11 cek `true`.

---

## 4. Bukti Verifikasi (Pasca-Edit Terakhir)

1. **Laravel Pint PSR-12 (`7` file PHP):**
   - `.\vendor\bin\pint --test ...` → **`passed`** (exit code `0`).
2. **Zero Float Casts (`app/Domain/Migration/Services/*.php`):**
   - `Select-String` untuk `(float)|(double)|floatval(` → **`0` matches**.
3. **Full Backend Regression Suite (`cd backend; php artisan test --no-ansi`):**
   - **`817 / 817 PASS`** (`5452` assertions, `0` failed, `0` errors, `0` skipped, `316391 ms`) — mencakup `P132OpeningBalanceMigrationTest` (`3` test) dan `PostgreSqlP132OpeningMigrationTest` (`1` live PG test).
4. **PostgreSQL Dual-DB Cleanliness (`verify_pg_clean.php`):**
   - `maarif_keuangan`: `org_count = 1`, `periods active = 2026-07`, `counterparties = 97`, `funds = 14`, `billing_types = 9`.
   - `maarif_keuangan_test`: `org_count = 1` (zero organisasi sementara tersisa), `periods active = 2026-07`, `counterparties = 96`, `funds = 14`, `billing_types = 9`.

---

## 5. Status & Langkah Berikutnya

- **Verdict Final `P13.2`:** **`PASS`**
- **Siap Lanjut (`P13.3`):** Full Import 3 Rekening Bank (`GIRO 308`: 3 baris, `GIRO 304`: 87 baris, `TABUNGAN 538`: 91 baris) dan Jurnal Kas Tunai Juli 2026 (`JURNAL UMUM & REKAPITULASI` `1101`).
