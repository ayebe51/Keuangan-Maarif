# PHASE 13 GOLDEN BASELINE — WORKBOOK JULI 2026
## Sumber Kebenaran Kanonikal & Audit Selisih Workbook (`1 Juli – 31 Juli 2026`)

**Status:** Baseline Resmi Phase 13 (menggantikan draft Maret 2026 per keputusan Accounting Owner/User `2026-12-09`)  
**Periode Fiskal Target:** `2026-07` (**Juli 2026**, `2026-07-01` s.d. `2026-07-31`)  
**Cakupan Sheet:** 8 dari 9 sheet (`NERACA AWAL BULAN`, `REKAP REK GIRO 308`, `REKAP REK GIRO 304`, `REKAP REK TABUNGAN 538`, `JURNAL UMUM & REKAPITULASI`, `NERACA AKHIR BULAN `, `LAP. ARUS KAS`, `RINCIAN KAS RIIL `).  
**Pengecualian Permanen (`R14/L3`):** Sheet #9 (**`RINCIAN MAKMUR`**) tetap **OUT OF SCOPE PERMANEN** — dilarang dimuat ke schema, seeder, import, service, laporan, maupun test.

---

## 1. Neraca Awal Bulan (`NERACA AWAL BULAN` — Per 1 Juli 2026)

### 1.1 Aktiva (Per 1 Juli 2026)

| Kelompok / Akun | Referensi Sel | Nilai Workbook (`Rp`) | Catatan / Verifikasi Sum |
| :--- | :--- | ---: | :--- |
| **Kas Tunai (`1101`)** | `C7` | **68.985.967,00** | Carry-over dari `LAP. ARUS KAS!G51` Juni 2026 |
| Piutang Sebelum Briva — MI (`15` baris) | `B10:B25` | 58.946.500,00 | Terverifikasi (`SUM(B10:B24)`) |
| Piutang Sebelum Briva — MTs (`11` baris) | `B28:B39` | 56.519.300,00 | Terverifikasi (`SUM(B28:B38)`) |
| **Jumlah Piutang Sebelum Briva** | `B40` | **115.465.800,00** | `58.946.500 + 56.519.300` |
| **Piutang Setelah Briva — MI (`25` baris)** | `B44:B69` / `B74` | **490.937.678,00** | Terverifikasi (`SUM(B44:B68)`) |
| **Jumlah Piutang (`12xx` / `13xx`)** | `C75` | **606.403.478,00** | `115.465.800 + 490.937.678` |
| **BRI Tabungan 538 (`1103`)** | `C79` | **806.408.954,80** | Sama dengan `REKAP REK TABUNGAN 538!G7` |
| **BRI Giro 304 (`1104`)** | `C80` | **504.040.556,00** | Sama dengan `REKAP REK GIRO 304!G7` |
| **BRI Giro 308 (`1105`)** | `C81` | **101.955.926,20** | Sama dengan `REKAP REK GIRO 308!G9` |
| **TOTAL AKTIVA** | `C83` | **2.087.794.882,00** | `68.985.967 + 606.403.478 + 806.408.954,80 + 504.040.556 + 101.955.926,20` |

### 1.2 Pasiva (`NERACA AWAL BULAN` — Per 1 Juli 2026)

| Kelompok / Akun | Referensi Sel | Nilai Workbook (`Rp`) | Catatan Penting |
| :--- | :--- | ---: | :--- |
| Alokasi Ops Sebelum Briva (`17` baris) | `E9:E26` | 83.443.550,00 | Baris terakhir `E25` (*Modul I 2020/2021*) = `10.496.500,00` |
| Alokasi Ops Setelah Briva (`38` baris) | `E29:E66` / `E75` | 2.077.298.382,00 | Baris 65 berlabel `Piutang PAT kls 1-5 2025/2026` (`233.793.700,00`, maksudnya Alokasi Ops) |
| **Jumlah Pasiva Terhitung di Excel** | `E78` | **2.087.794.882,00** | Formula Excel `=E25+E75` (`10.496.500 + 2.077.298.382`) — **Lihat `D-P13-01`** |
| Modal | `E80` | **0,00** | Di Excel bernilai `Rp-` karena `E9:E24` terlewati pada penjumlahan `E78` |
| **TOTAL PASIVA (Tercetak Excel)** | `E83` | **2.087.794.882,00** | `F83 = E83 - C83 = 0,00` |

> **Perhatian (`D-P13-01`):** Penjumlahan penuh seluruh pos Pasiva yang tercetak (`E9:E25 = 83.443.550,00` + `E29:E66 = 2.077.298.382,00`) adalah **`Rp2.160.741.932,00`**, lebih besar **`Rp72.947.050,00`** dari Total Aktiva (`Rp2.087.794.882,00`). Selisih ini muncul karena formula Excel `E78` menulis `=E25+E75` alih-alih `=E26+E75`. Untuk pembukuan double-entry kanonikal (`Debit === Kredit`), status `E9:E24` (`Rp72.947.050,00`) wajib ditetapkan eksplisit sebelum posting Opening Balance (`3100`).

---

## 2. Rekap Mutasi 3 Rekening Bank & Kas Tunai (Juli 2026)

| Rekening / Kas | Saldo Awal (1 Jul) | Mutasi Masuk (`Bank Kredit` / `Dr Kas`) | Mutasi Keluar (`Bank Debet` / `Cr Kas`) | Saldo Akhir (31 Jul) | Jumlah Transaksi |
| :--- | ---: | ---: | ---: | ---: | :---: |
| **BRI Giro 308 (`1105`)** | 101.955.926,20 | 96.255,00 | 8.251,00 | **102.043.930,20** | 3 baris (`row 10–12`) |
| **BRI Giro 304 (`1104`)** | 504.040.556,00 | 418.728.460,00 | 250.390.800,00 | **672.378.216,00** | 87 baris (`row 8–94`) |
| **BRI Tabungan 538 (`1103`)** | 806.408.954,80 | 138.639.984,00 | 450.080.697,00 | **494.968.241,80** | 91 baris (`row 8–98`) |
| **Kas Tunai (`1101`)** | 68.985.967,00 | 105.286.200,00 | 77.426.250,00 | **96.845.917,00** | Jurnal Kas + Tarik Tunai `Rp50jt` |

### 2.1 Ringkasan Pergerakan Bank & Arus Kas (`LAP. ARUS KAS` — Per Juli 2026)
- **Arus Kas Masuk (Bruto Jurnal Rekap):** `Rp612.750.899,00` (`LAP. ARUS KAS!F19`)
  - Rincian: Pelunasan Piutang `Rp92.661.900,00` (`1314`: `50.286.700`, `1315`: `2.996.500`, `1316`: `4.253.500`, `1317`: `35.125.200`) + Pendapatan Langsung & Lain-lain `Rp520.088.999,00` (termasuk `4116` `Rp432.133.499,00` yang di dalamnya memuat transfer internal `Rp400.000.000,00` pada Giro 304!).
- **Arus Kas Keluar (Bruto Jurnal Rekap):** `Rp727.905.998,00` (`LAP. ARUS KAS!F50`)
  - Rincian: Realisasi Alokasi Ops `22xx` (`Rp221.858.450,00`) + `3110` Pembelian Batik Siswa (`Rp20.000.000,00`) + `4126` SAKOMA (`Rp3.000.000,00`) + `5001` Mutasi Rekening (`Rp400.000.000,00`) + Beban Operasional `51xx` (`Rp83.047.548,00`).
- **Selisih Arus Kas Bersih (`F19 - F50`):** `-Rp115.155.099,00` (`G51`)
- **Rekonsiliasi ke Kas Akhir Bulan (`LAP. ARUS KAS!G52:G55`):**
  - `G52` Kas masuk di bank (transfer neto bank in negatif): `-Rp557.464.699,00` (`-(96.255 + 418.728.460 + 138.639.984)`)
  - `G53` Kas keluar dari bank (transfer bank out): `+Rp700.479.748,00` (`8.251 + 250.390.800 + 450.080.697`)
  - `G54` Kas Awal Bulan Juli: `+Rp68.985.967,00`
  - `G55` **Kas Akhir Bulan Juli:** **`Rp96.845.917,00`**
- **Jurnal Umum & Rekapitulasi (`JURNAL UMUM & REKAPITULASI`):** Total `D === K = Rp1.390.656.897,00` (`AO247` / `AP247` / `F473`).

---

## 3. Neraca Akhir Bulan (`NERACA AKHIR BULAN ` — Per 31 Juli 2026)

- **Aktiva:**
  - Kas (`C7`): `Rp96.845.917,00`
  - Piutang Sebelum Briva (`B40`): `Rp115.465.800,00`
  - Piutang Setelah Briva (`B74`): `Rp401.272.278,00` (`490.937.678 - 89.665.400`)
  - Jumlah Piutang (`C75`): `Rp516.738.078,00`
  - BRI Tabungan (`C79`): `Rp494.968.241,80`
  - BRI Giro 304 (`C80`): `Rp672.378.216,00`
  - BRI Giro 308 (`C81`): `Rp102.043.930,20`
  - **TOTAL AKTIVA (`C83`):** **`Rp1.882.974.383,00`**
- **Pasiva (Tercetak Excel):**
  - Alokasi Ops Sebelum Briva (`E26` tidak ikut terjumlah di `E78`; hanya `E25 = 10.496.500,00`)
  - Alokasi Ops Setelah Briva (`E75`): `Rp1.872.477.883,00`
  - **TOTAL PASIVA (`E83`):** **`Rp1.882.974.383,00`** (`F83 = Rp0,00`)

---

## 4. Rincian Kas Riil (`RINCIAN KAS RIIL ` — Per Juli 2026)

| Komponen Kas / Bank | Saldo per `RINCIAN KAS RIIL` (`Row 73`) | Saldo per Rekap Bank / Arus Kas (`Row 74/75`) | Selisih |
| :--- | ---: | ---: | ---: |
| **Cash (`1101`)** | 103.694.000 | 96.845.917 | **`+6.848.083`** (`C76`) |
| **BRI Giro 308 (`1105`)** | 102.043.930 | 102.043.930,20 | ~0 (pembulatan tampil) |
| **BRI Tabungan (`1103`)** | 494.968.242 | 494.968.241,80 | ~0 (pembulatan tampil) |
| **BRI Giro 304 (`1104`)** | 672.378.216 | 672.378.216,00 | 0 |
| **Total Posisi Dana** | **1.373.084.388** | — | — |

---

## 5. Daftar Anomali & Keputusan Terbuka Khusus Juli 2026 (`D-P13-01` – `D-P13-06`)

Untuk memenuhi Gate Phase 13 (**`unexplained discrepancy = 0`**), enam temuan konkret pada workbook Juli 2026 ini **wajib** memiliki resolusi atau persetujuan eksplisit sebelum posting penuh ke production:

| ID | Lokasi Workbook | Deskripsi Discrepancy / Legacy Quirk | Dampak Akuntansi & Rencana Resolusi |
| :--- | :--- | :--- | :--- |
| **`D-P13-01`** | `NERACA AWAL BULAN!E78` & `NERACA AKHIR!E78` | Formula menjumlahkan `=E25+E75`, melewatkan `E9:E24` (**`Rp72.947.050,00`**) agar `Modal = 0` dan `Neraca = 0`. | Jika seluruh `E9:E25` diakui ke `Fund` (`21xx`), Opening Equity (`3100`) bernilai `-Rp72.947.050,00`; atau jika `E9:E24` masuk pos historis non-aktif, catat penyesuaian eksplisit pada `P13.2`. |
| **`D-P13-02`** | `NERACA AKHIR BULAN !E56:E65` | Referensi baris ke `JURNAL UMUM & REKAPITULASI` bergeser 17 baris (`AO169..AO185` padahal tabel di `AO152..AO168`), ditambah patch hardcoded `-1799549` (`E63`) dan `+9842000` (`E64`). | Sistem menghitung saldo akhir dana murni dari mutasi `Fund` + `JournalPostingService` tanpa meniru bug pergeseran baris Excel; selisih terhadap cetak Excel didokumentasikan sebagai *explained Excel bug*. |
| **`D-P13-03`** | `REKAP REK GIRO 304` & `TABUNGAN 538` kode `1315` | Pembayaran `Piutang LKS ke NU an II MTs 2025/2026` (`1315`) masuk sebesar **`Rp2.996.500,00`** (`442.000 + 2.554.500`), namun `1315` belum tercantum pada rincian Piutang di `NERACA AWAL/AKHIR`. | Cek saldo awal `1315` per 1 Juli 2026 atau tentukan apakah `Rp2.996.500,00` diperlakukan sebagai `Opening AR` baru (`1315`), `Direct Income`, atau `Unapplied Cash (2200)` pada `P13.4`. |
| **`D-P13-04`** | `REKAP REK TABUNGAN 538` row 29–30 & `GIRO 304` row 70 | Pemindahan dana internal `15/07/2026`: `Tabungan 538 -> Giro 304` **`Rp400.000.000,00`** (`5001` vs `4116`), dan `Tabungan 538 -> Kas 1101` **`Rp50.000.000,00`** (`1101`). | Wajib dipasangkan sebagai `BANK_TRANSFER` (`R07`, P&L-neutral) sehingga tidak menggelembungkan pendapatan `4116` sebesar `Rp400jt` maupun double-count penarikan tunai `Rp50jt`. |
| **`D-P13-05`** | `RINCIAN KAS RIIL !C74:C76` | Selisih saldo Kas fisik **`Rp6.848.083,00`** antara Rincian Kas Riil (`Rp103.694.000`) dan `LAP. ARUS KAS!G55` (`Rp96.845.917`), terkait piutang karyawan `Rp14.150.000` & penyesuaian kas historis. | Pisahkan piutang karyawan & catat pos penjelas eksplisit pada rekonsiliasi Kas Tunai (`1101`) agar tidak muncul selisih tak bertuan. |
| **`D-P13-06`** | Legacy Code Naming (`4126`, `3110`, `5000`, `4129..4134`) | `4126` (SAKOMA) dipakai di sisi Debet Bank (`Rp3.000.000`), `3110` (Pembelian Batik Siswa `Rp20.000.000`) berawalan `3xxx`, dan `5000` berstatus `LEGACY_MIXED`. | Tetapkan mapping kanonikal di `AccountMapping` (Asset Persediaan/Beban vs Revenue vs Equity/Legacy Mixed) dengan approval Accounting Admin sebelum auto-post (`R08`). |
