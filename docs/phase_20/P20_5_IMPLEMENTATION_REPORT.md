# P20.5 — CUT-OFF 1 JULI 2026 & COA 1220 REMEDIATION IMPLEMENTATION REPORT

> **Subfase:** `P20.5` (Track P1)  
> **Status:** **PASS**

---

## 1. Masalah yang Diselesaikan

Menyelaraskan posisi pembukuan Juli 2026 terhadap bukti supplemental resmi (`6. JUNI 2026.xlsx`, `SUP-02` Modul MI S2, `SUP-03` LKS II MTs, `SUP-07A/B/C` Rekening Koran BRI Juli) dan **Blok Merah Muda (`$I$1:$O$88`)** secara 100% patuh immutability PostgreSQL (`P14.4`), `DEC-002` (Maker != Checker), dan `FundGlReconciliationService` (`0,00` variance):
1. Menambah COA **`1220 Piutang Karyawan / Kasbon`**, memisahkan kasbon `Rp 14.150.000,00` dari `1110` dan mencatat penyesuaian opname kas `+Rp 6.848.083,00` -> `1110 = Rp 89.544.000,00` (`B88`), `1220 = Rp 14.150.000,00`, total `Rp 103.694.000,00` (`Pink RKR!K70`).
2. Menambah selisih Opening AR `1314` (`+Rp 14.760.500,00` -> `Rp 170.271.020,00`, Ending `Rp 119.984.320,00`).
3. Menghapus/mengganti dampak carve-out sintetis `FND-2217-LKS2-25 = 9jt` melalui top-up `+Rp 9.123.300,00` (total `18.123.300,00` basis `N97`) + pemulihan `+Rp 9.000.000,00` ke `FND-HIST-BRIVA`, menerbitkan 9 invoice `1315` (`Rp 11.108.500,00`), dan menyelesaikan 4 receipt `1315` (`Rp 2.996.500,00`) via `UnappliedPaymentResolutionService::resolve()`.
4. Split 50% `4103 SK Guru` (`Rp 22.550.000,00`) ke `FND-2221-SK-26` (`2150`), reklasifikasi `4126 DP Banner SAKOMA` (`Rp 3.000.000,00`) ke `FND-SAKOMA` (`2150` dengan saldo awal `25.502.240,00`), reklasifikasi `MANUJER 25jt` ke `5400`, `Faozan 30jt` ke `4120`, dan `Overpayment/Refund` lewat `2200` (`ending 2200 = Rp 1.000,00`).
5. Reopen -> refresh -> submit -> approve seluruh 4 sesi rekonsiliasi Juli (`ledger_opening_balance` akurat, `difference = 0.00`).

---

## 2. Perubahan Kode, Skema & Live DB

- **Migration:** [2026_12_20_100200_add_employee_advances_1220_account_for_p205.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_20_100200_add_employee_advances_1220_account_for_p205.php) — diterapkan di `maarif_keuangan` & `maarif_keuangan_test`.
- **Seeders:** [CoaSeeder.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/CoaSeeder.php), [GoldenJuli2026BaselineSeeder.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/GoldenJuli2026BaselineSeeder.php).
- **Service & CLI:** [Juli2026CutOffRemediationService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Migration/Services/Juli2026CutOffRemediationService.php) & [RemediateJuli2026Command.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Console/Commands/RemediateJuli2026Command.php) (`maarif:remediate-juli-2026`).
- **Test Baru:** [P20_5_CutOffRemediationTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P20_5_CutOffRemediationTest.php).

---

## 3. Hasil Verifikasi

- **PHPUnit `P20_5_CutOffRemediationTest`:** **1/1 PASS** (`40` assertions — termasuk `FiscalPeriodService::closePeriod()` Juli 2026 sukses tanpa blocker).
- **Live PostgreSQL `maarif_keuangan` (`php artisan maarif:remediate-juli-2026`):** Eksekusi 1st run & 2nd run (idempotency check: `0` duplikasi) kedua-duanya PASS dengan `ar_subledger_balanced = true` & `fund_subledger_balanced = true`.
- **Laravel Pint PSR-12:** **PASS**.
