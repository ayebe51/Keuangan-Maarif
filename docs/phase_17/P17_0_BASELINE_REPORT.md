# P17.0 BASELINE AUDIT & FORENSIC DISCOVERY REPORT
## Phase 17 — Modul Iuran Siswa & Integrasi BRI Smart Billing (BRIVA)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Subfase:** `P17.0` (*Strictly Read-Only Baseline Audit & Planning*)  
**Status:** **`PASS`** (Nol perubahan kode backend/frontend, migration, database, dependency, maupun Git)  
**Tanggal Audit:** 2026-12-15  
**Baseline Git:** Branch `main`, HEAD `24de09c` (*docs(phase_16): update UAT_REPORT, RELEASE_AUDIT, RUNBOOK, and RELEASE_NOTES for UAT remediation and 3 operational users*)  
**Acuan Kontrak:** `AGENTS.md`, [DESIGN.md](file:///d:/apss-source/Keuangan%20maarif/DESIGN.md), [OPEN_DECISIONS.md](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md), [PHASE_16_FINAL_SIGN_OFF_REPORT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_16/PHASE_16_FINAL_SIGN_OFF_REPORT.md)

---

## 1. Executive Summary

Subfase **`P17.0`** menetapkan baseline teknis aktual pasca-Phase 16 (`v1.0.0-rc1`) serta mengunci hasil bedah forensik terhadap 20 file referensi operasional (`IURAN_SISWA.zip`) sebagai dasar perancangan **Phase 17 — Modul Iuran Siswa & Integrasi BRI Smart Billing**.

Fakta domain utama yang terverifikasi langsung dari formula Excel asli:
1. **Iuran Siswa di PC LP Ma’arif NU Kab. Cilacap adalah iuran kelembagaan per madrasah/sekolah** (`Counterparty::ROLE_SCHOOL`), dihitung dari `Total Siswa × Tarif per Siswa per Bulan` menurut **Jenjang** (`MI/SD`, `MTs/SMP`, `MA/SMA/SMK`) dan **Status Afiliasi** (`Murni` vs `Afiliasi` = 50%), bukan tagihan SPP individu per anak.
2. **Keputusan Arsitektur Inti:** Phase 17 **memperluas Phase 8 Receivables Subledger (`1210` Piutang Madrasah & `2200` Unapplied Cash)** dan tetap menggunakan **Single Accounting Core** (`JournalPostingService` + `journal_entry_sources`), sehingga seluruh rekonsiliasi tutup buku (`FiscalPeriodService::closePeriod()`) dan 12 Laporan Resmi + 4-Level Forensic Drill-Down otomatis terjaga dengan varians `0.00`.

---

## 2. Verifikasi Baseline Sistem Live (`2026-12-15`)

| Dimensi | Hasil Terukur Saat Audit `P17.0` | Sumber / Perintah Verifikasi |
| :--- | :--- | :--- |
| **Git Working Tree** | Bersih pada branch `main` (`24de09c`) | `git status --short`, `git log -n 5 --oneline` |
| **API Surface (`/api/v1/*`)** | **`237` routes** terdaftar | `php artisan route:list --path=api/v1 --json` |
| **PostgreSQL 16.11 Primary (`maarif_keuangan`)** | `56` tabel, `56` migrasi (`Ran`), `1` organisasi aktif (`LP-MAARIF-CLP`), `8` trigger aktif (`O`), `116` CHECK constraints, `402` jurnal posted/reversed | `php artisan migrate:status` & query katalog PG |
| **PostgreSQL 16.11 Test (`maarif_keuangan_test`)** | `56` tabel, `56` migrasi, `1` organisasi (`LP-MAARIF-CLP`), `8` trigger aktif (`O`), `116` CHECK constraints | Query katalog PG langsung (read-only) |
| **Golden Baseline Juli 2026** | **`all_gates_passed: true`**, `unexplained_discrepancy: "0.00"`, `r14_l3_rincian_makmur_excluded: true` | `php artisan maarif:verify-reports-juli-2026 --actor=ketua@maarif-cilacap.org` |
| **Release Preflight** | `app_key`, `db_connected`, `migrations_complete`, `schema_constraints_intact`, `trial_balance_balanced` (`5239193711.00 = 5239193711.00`), `r14_l3_clean`, `queue_failed_zero` = `true` | `php artisan maarif:release:preflight --json` |
| **Frontend TypeScript & Vitest** | `vue-tsc --noEmit` **`0` errors**; Vitest **`12/12` files, `46/46` tests PASS** | `cd frontend; npm run typecheck; npm test -- --run` |
| **Backend PHPUnit (Catatan Sandbox)** | Terverifikasi `877/877 PASS` pada HEAD `P16.6` & `943a156`; di dalam Windows sandbox `is_readable()` pada `vendor/autoload.php` memerlukan eksekusi terverifikasi di luar pembatasan ACL pada subfase pengujian (`P17.1`–`P17.8`). | [P16_6_GOLDEN_GATE_VERIFICATION_REPORT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_16/P16_6_GOLDEN_GATE_VERIFICATION_REPORT.md) |

### Catatan Temuan Penting pada Kode Eksisting
1. **Bug Laten `InvoiceService::resolveSchoolLevel()` ([InvoiceService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L640-L667)):** Pencocokan substring `str_contains($name, 'MA')` diproses sebelum `'SMP'`, sehingga nama seperti `"SMP MAARIF NU CIMANGGU"` salah terklasifikasi sebagai `SchoolLevel::MA` karena kata `"MAARIF"`. **Mitigasi `P17.2`:** Perluas resolusi agar membaca `school_profiles.school_level` eksplisit terlebih dahulu dan perbaiki urutan token batas kata pada fallback heuristic.
2. **Cakupan `TariffService` & `SchoolLevel` ([TariffService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TariffService.php#L56-L60), [SchoolLevel.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/SchoolLevel.php)):** `TariffService::createDraft()` (penghitung `max('version')`) dan `TariffService::activate()` (pengecekan *overlapping period*) saat ini hanya mengelompokkan per `(organization_id, billing_type_id, school_level)`. Keduanya wajib diperluas untuk menyertakan `affiliation_status` agar tarif `MURNI` dan `AFILIASI` pada jenjang yang sama tidak saling memicu `OverlappingActiveTariffException`. Selain itu, `SchoolLevel` & `chk_tariff_school_level` perlu menambahkan `'SD'` (mengakomodasi `SD ISLAM PLUS MASYITHOH` di data MI).
3. **Deduplikasi Sekolah Eksisting `MasterDataSeeder` ([MasterDataSeeder.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/MasterDataSeeder.php#L157-L178)):** `MasterDataSeeder` telah menanam 4 madrasah baseline (`MI-DARWATA-01`, `MI-KESUGIHAN-01`, `MTS-CILACAP-01`, `SMK-KROYA-01` = `SMK Ma'arif 1 Kroya`), yang juga muncul di `CUST BRIVA IURAN SISWA.csv` dan workbook MA/SMK. `TuitionImportService` wajib mencocokkan ke `counterparties` & `counterparty_aliases` yang sudah ada sebelum membuat baris baru agar tidak terjadi duplikasi master madrasah.
4. **Aktor Default `VerifyReportsJuli2026Command` ([VerifyReportsJuli2026Command.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Console/Commands/VerifyReportsJuli2026Command.php#L17)):** Opsi default `--actor=approver@maarif-cilacap.org` gagal jika akun demo lama dinonaktifkan pada DB operasional 3-user; gunakan `--actor=ketua@maarif-cilacap.org` saat verifikasi operasional.
5. **Identitas Visual Aktif (`DESIGN.md`):** UI aktif pasca-Phase 12/14/16 memakai sistem **`embrix-obsidian-ember-dark`** (Dark Obsidian default + Light Stone companion, font `Urbanist` `tabular-nums`, aksen `#ff5b1f`).
6. **Dampak Unit Test Navigasi Frontend ([operationalRoles.spec.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/tests/unit/operationalRoles.spec.ts#L45-L115)):** `operationalRoles.spec.ts` menguji daftar menu tepat milik `KETUA` dan `NAV_ITEMS.length` milik `SEKRETARIS`; penambahan item navigasi `tuition` wajib menyelaraskan ekspektasi test tersebut di `P17.6`.

---

## 3. Ringkasan Forensik Arsip Excel (`IURAN_SISWA.zip`) & Anomali

| Aspek | Fakta Aktual dari Pembacaan Programatik (`PhpSpreadsheet`) |
| :--- | :--- |
| **Total File** | `20` file: `5` XLSX operasional & rekap, `5` XLS (termasuk `MTS/CUSTOMER.xls` yang aslinya berformat XLSX/ZIP), `2` CSV pelanggan BRIVA, `5` PDF arsip cetak, `3` lock file `~$*.xlsx`. |
| **Populasi Madrasah** | Master BRIVA (`CUST BRIVA IURAN SISWA.csv`): `167` aktif (`36684` MI: `138`, `36685` MTs/SMP: `11`, `36686` MA/SMA/SMK: `18`). Master Excel operasional: `139` MI (17 kecamatan), `34–35` MTs/SMP (Wilayah Timur & Barat), `17–18` MA/SMA/SMK. |
| **Matriks Tarif Resmi** | • **MI/SD** (Kelas 1–6): Murni **`Rp 500`**, Afiliasi **`Rp 250`**<br>• **MTs/SMP** (Kelas VII–IX): Murni **`Rp 700`**, Afiliasi **`Rp 350`**<br>• **MA/SMA/SMK** (Kelas X–XII): Murni **`Rp 1.000`**, Afiliasi **`Rp 500`** |
| **7 Anomali Kritis (`A1`–`A7`)** | **A1:** Formula bergeser & 6 sel `#REF!` pada sheet `IURAN SISWA MTS 25-26 (2)`, serta `W15` mengalikan *serial date* `45955 × 6 = 275.730` alih-alih `56.700 × 6 = 340.200`.<br>**A2:** 32–33 MI Afiliasi memiliki kolom `J` di-hardcode sehingga tidak ikut berubah saat jumlah siswa berubah.<br>**A3:** `MI` R13 (`I13=148` vs `SUM(C13:H13)=159`) kurang tagih `11` siswa (`Rp 5.500/bln`).<br>**A4:** Baris rekap `J183` menghitung semua siswa MI dikali `500` (overstate) & penjumlahan manual ~95 sel terpisah.<br>**A5:** Double-counting pembayaran (`7–12` bulan dalam 1 semester 6 bulan pada 4–5 MI).<br>**A6:** File `TAGIHAN BRI SMART BILLING` rusak di sheet `MTs` (`SUM(D:E)` mengabaikan `C`), `SMK 25-26` copy-paste dari `24-25`, `REKAP!D8` hardcoded, dan kolom angka dicampur teks `"Lunas"`/`"lunas"`.<br>**A7:** `INVOICE APRIL 2025.xls` bernilai `0`/kosong semua dan salah `BILLTYPE`; `MTS/CUSTOMER.xls` memakai ekstensi keliru & berisi placeholder `dummymail@gmail.com`. |

---

## 4. Ketetapan Kebijakan & Safe Defaults yang Dikunci untuk Phase 17 (`OD-01`–`OD-08`)

Atas persetujuan eksplisit untuk memulai **`P17.0`**, seluruh ketetapan berikut dikunci sebagai acuan desain Phase 17:

| ID | Ketetapan untuk Phase 17 | Status |
| :---: | :--- | :---: |
| **`OD-01`** | Urutan eksekusi: **Phase 17 = Modul Iuran Siswa & BRI Smart Billing**, diikuti **Phase 18 = Modul Absensi & Honor Staff**. | **LOCKED** |
| **`OD-04`** | Akun COA pendapatan Iuran Siswa menggunakan akun eksisting **`4100`** (*Pendapatan Iuran & Sertifikasi*), dipisahkan secara analitik melalui `BillingType::code = 'IURAN_SISWA'`. | **LOCKED** |
| **`OD-05`** | Pengakuan piutang & pendapatan menggunakan **`FULL_ACCRUAL`** selaras Phase 8 (`AD-01`): saat batch tagihan diterbitkan (`Dr 1210 / Cr 4100`), saat pelunasan (`Dr Bank BRI / Cr 1210`), overpayment (`Cr 2200`). | **LOCKED** |
| **`OD-06`** | Fitur **Staging Import Excel/CSV** (`tuition_import_batches`) hanya memigrasikan **Master Madrasah, Profil BRIVA, & Jumlah Siswa TP aktif** dengan validasi ketat; histori pembayaran Excel rusak tidak diimpor mentah (saldo awal piutang lama jika ada memakai mekanisme *Opening Receivable Balance*). | **LOCKED** |
| **`OD-07`** | Pemetaan 3-User Model: **`STAFF_KEUANGAN`** sebagai Maker (master madrasah, data siswa, draft batch tagihan, staging import, ekspor BRIVA); **`SEKRETARIS`** sebagai Primary Checker & **`KETUA`** sebagai Backup Checker (approve data siswa, tarif, batch tagihan, waiver); `REPORT_VIEWER` & `AUDITOR` tetap mutlak read-only. | **LOCKED** |
| **`OD-08`** | UI SPA menggunakan sistem desain aktif aktual di [DESIGN.md](file:///d:/apss-source/Keuangan%20maarif/DESIGN.md) (`embrix-obsidian-ember-dark`) agar 100% konsisten dengan seluruh halaman Phase 12/14/16. | **LOCKED** |

---

## 5. Verdict `P17.0`

**Verdict:** **`PASS — READY FOR P17.1`** (Seluruh baseline sistem, temuan forensik Excel, arsitektur data, kontrak API/RBAC, roadmap, dan matriks verifikasi telah terdokumentasi di `docs/phase_17/`).
