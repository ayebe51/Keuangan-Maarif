# DAFTAR KEPUTUSAN TERBUKA (OPEN DECISIONS LOG)
## PHASE 11 — OFFICIAL FINANCIAL REPORTING, DRILL-DOWN & EXPORT ENGINE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Date:** 4 Desember 2026  
**Document Code:** DEC-PHASE-11-LOG  

---

## 1. BUSINESS & ACCOUNTING DECISIONS (`AD-P01` – `AD-P04`, `BD-P01` – `BD-P03`)

### AD-P01: Penyajian Laba/Rugi Berjalan pada Neraca Sebelum Tutup Tahun (`3200`)
- **Konteks (`D1`):** Sistem belum memposting jurnal penutup akhir tahun ke akun `3200` (*Surplus / Defisit Periode Berjalan*) pada setiap tanggal laporan interim (misal 31 Maret 2026).
- **Safe Default:** `BalanceSheetReportService` menampilkan baris khusus **`Surplus / (Defisit) Periode Berjalan (Unclosed P&L: Pendapatan 4xxx - Beban 5xxx)`** di bagian Ekuitas (digabungkan dengan saldo akun `3200` bila ada) agar Persamaan Akuntansi `Aset === Liabilitas + Dana Terikat + Ekuitas` selalu berimbang **Rp 0,00** pada setiap tanggal *as-of*!

### AD-P02: Pengakuan Pendapatan & Piutang pada Neraca vs Arus Kas (`D1` & `D4`)
- **Konteks:** Ketika tagihan piutang (`Dr 1210 / Cr 4100`) diterbitkan secara akrual subledger atau pendapatan langsung kas masuk (`Dr 11xx / Cr 4100`).
- **Safe Default:** Neraca & Trial Balance mencerminkan seluruh jurnal GL terposting (termasuk `1210`), sedangkan **Laporan Arus Kas (`CashFlowReportService`)** secara ketat hanya menyertakan transaksi yang menggerakkan akun kas/bank **`11xx`** (`Dr/Cr 11xx`), sehingga `Saldo Awal Kas + Arus Kas Bersih === Saldo Akhir Kas GL (11xx)` selalu konsisten 100%.

### AD-P03: Klasifikasi Arus Kas LP Ma'arif (`D10`)
- **Konteks:** `OPEN_DECISIONS.md` (`D10`) memilih format custom klasifikasi LP Ma'arif berbasis kategori transaksi (`LAP. ARUS KAS`).
- **Safe Default:** Mengelompokkan arus kas berdasarkan aturan prioritas:
  1. Kolom eksplisit `transaction_categories.cash_flow_section` / `accounts.cash_flow_section` jika terisi;
  2. Transfer kas/bank internal (`11xx <-> 11xx`) $\rightarrow$ bagian **`Pemindahan Antar Rekening`** (Net `0.00`);
  3. Lawan akun Dana Terikat (`21xx`) $\rightarrow$ bagian **`Arus Kas Dana Terikat / Program`**;
  4. Lawan akun `4xxx`, `1210`, `2200`, atau `5xxx` $\rightarrow$ **`Arus Kas Operasional (Penerimaan / Pengeluaran)`**.

### AD-P04: Definisi Resmi `RINCIAN KAS RIIL` (`D12`)
- **Safe Default:** Menampilkan rekonsiliasi dua sisi:
  - **Posisi Kas & Bank GL (`1110..11xx`)** per rekening (`Kas Tunai`, `BRI Giro 308`, `BRI Giro 304`, `BRI Tabungan 538`, `BSI`, dll.);
  - **Alokasi Kewajiban Kas:** Total Dana Terikat (`21xx` dari `FundPositionService`) + Titipan/Unapplied (`2200`) + sisa **`Kas Bebas / Tak Terikat (Unrestricted Cash)`** = Total Kas & Bank GL, dengan **`RINCIAN MAKMUR` mutlak dikecualikan (`R14/L3`)**.

### BD-P01: Format Standar Laporan PDF & Excel (`D9`)
- **Safe Default:** Menggunakan layout tabel standar aplikasi yang bersih, modern, ringan (dominan putih + header hijau-kuning LP Ma'arif), dengan **angka total, sub-total, dan drill-down 100% cocok terhadap buku besar**, tanpa berusaha meniru posisi piksel sel Excel lama.

### BD-P02: Kebijakan Akun Nol Saldo (`include_zero_balance`)
- **Safe Default:** `Trial Balance` dan `Neraca` default menyembunyikan akun bernilai `0.00` (`include_zero_balance = false`) kecuali diminta eksplisit `?include_zero_balance=true` untuk keperluan audit COA lengkap.

### BD-P03: Audit Trail untuk Unduhan Ekspor (`report.export`)
- **Safe Default:** Setiap permintaan ekspor PDF/XLSX yang berhasil wajib dicatat ke `audit_logs` dengan `action = 'REPORT_EXPORTED'` dan ditolak HTTP 403 bagi role yang tidak memiliki izin `report.export`.

---

## 2. TECHNICAL DESIGN DECISIONS (`TD-P01` – `TD-P04`)

### TD-P01: Paket Ekspor Resmi PHP (`GAP-RPT02`)
- **Rekomendasi:** Menginstal **`phpoffice/phpspreadsheet`** (untuk `.xlsx` asli multi-kolom berpresisi tinggi) dan **`barryvdh/laravel-dompdf`** (untuk `.pdf` dari Blade view) pada Subfase `P11.1` (ekstensi `gd`, `zip`, `xml`, `mbstring` sudah aktif di PHP 8.3).

### TD-P02: Remediasi Accessor `(float)` pada `JournalLine` & `BusinessTransaction` (`GAP-RPT01`)
- **Rekomendasi:** Mengganti `number_format((float) ($val ?? 0), 2, '.', '')` pada `JournalLine.php` & `BusinessTransaction.php` menjadi `Money::of($val ?? '0.00')->getAmount()` (pure BCMath) pada Subfase `P11.1` serta memverifikasi 0 regresi pada seluruh 770 test eksisting.

### TD-P03: Unified Endpoints vs Backward Compatibility Endpoint P8/P9/P10
- **Rekomendasi:** Pertahankan penuh seluruh endpoint P8/P9/P10 (`/api/v1/reports/receivable-aging`, `/api/v1/reports/fund-position`, `/api/v1/reconciliations/{id}/report`, dst.) tanpa memecah kontrak responsnya, dan tambahkan endpoint baru Phase 11 serta endpoint terpusat `/api/v1/reports/{reportType}/export` + `/api/v1/reports/drill-down`.

### TD-P04: Proteksi Excel Formula Injection & PDF Escaping (`RSK-P10` & `RSK-P19`)
- **Rekomendasi:** Seluruh sel teks di `ExcelReportExporter` melewati `ExcelCellSanitizer` (menetralkan awalan `=`, `+`, `-`, `@`, `\t`, `\r`), dan seluruh Blade template PDF menggunakan escaping standar `{{ ... }}` dengan `isRemoteEnabled => false`.
