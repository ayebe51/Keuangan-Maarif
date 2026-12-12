# DOKUMEN DESAIN AKUNTANSI (ACCOUNTING DESIGN & POLICIES)
## PHASE 8 — RECEIVABLES SUBLEDGER & SCHOOL TUITION MANAGEMENT
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED ACCOUNTING STANDARDS (NO APPLICATION CODE)  
**Date:** 25 November 2026  
**Document Code:** ACC-PHASE-8-DESIGN  
**Parent Framework:** Accounting Invariants Rev.3 & Phase 7 Single Accounting Core  

---

## 1. KERANGKA DASAR & KEBIJAKAN AKUNTANSI (ACCOUNTING POLICIES)

Sistem Keuangan LP Ma’arif NU PCNU Cilacap dirancang dengan kepatuhan terhadap prinsip keterbukaan, akuntabilitas organisasi nirlaba Islam, dan kaidah pembukuan berpasangan (*double-entry balancing*).

### 1.1 Verifikasi Struktur Akun (COA Verification)
Berdasarkan pemeriksaan langsung terhadap `backend/database/seeders/CoaSeeder.php` dan migrasi database PostgreSQL aktif:

| Kode Akun | Nama Akun Kanonikal | Tipe Akun | Saldo Normal | Is Postable | Peran dalam Phase 8 |
| :---: | :--- | :--- | :---: | :---: | :--- |
| **`1110`** | Kas Tunai | `TYPE_ASSET` | DEBIT | `true` | Pelunasan tagihan melalui kas bendahara kantor cabang. |
| **`1120`** | Bank BRI Giro 308 | `TYPE_ASSET` | DEBIT | `true` | Rekening utama penampung iuran & operasional madrasah. |
| **`1130`** | Bank BRI Giro 304 | `TYPE_ASSET` | DEBIT | `true` | Rekening penampung program khusus LP Ma'arif. |
| **`1140`** | Bank BRI Tabungan 538 | `TYPE_ASSET` | DEBIT | `true` | Rekening tabungan cadangan. |
| **`1200`** | Piutang | `TYPE_ASSET` | DEBIT | `false` | Header akun induk piutang (Non-postable). |
| **`1210`** | Piutang Madrasah | `TYPE_ASSET` | DEBIT | `true` | **Akun Pengendali Piutang Utama (GL Control Account)**. |
| **`2100`** | Alokasi Dana Khusus | `TYPE_LIABILITY` | KREDIT | `false` | Header kewajiban dana terikat program. |
| **`2110`** | Alokasi Operasional Modul | `TYPE_LIABILITY` | KREDIT | `true` | Pendapatan ditangguhkan/dana terikat modul ajar madrasah. |
| **`2120`** | Alokasi ASAS | `TYPE_LIABILITY` | KREDIT | `true` | Dana titipan penyelenggaraan asesmen semester (ASAS). |
| **`2200`** | Unapplied Cash / Titipan Belum Teridentifikasi | `TYPE_LIABILITY` | KREDIT | `true` | **Penampung kelebihan bayar (*overpayment*) & dana belum teridentifikasi**. |
| **`4100`** | Pendapatan Iuran & Sertifikasi | `TYPE_REVENUE` | KREDIT | `true` | **Akun Pengakuan Pendapatan Iuran Lembaga**. |
| **`5100`** | Beban Operasional Kantor | `TYPE_EXPENSE` | DEBIT | `true` | Beban penyesuaian / pembatalan operasional. |
| **`5xxx`** | Beban Pembebasan/Penyisihan Piutang | `TYPE_EXPENSE` | DEBIT | `true` | Akun beban pemutihan piutang madrasah (*Waiver/Write-Off*). |

---

## 2. ATURAN INTEGRITAS AKUNTANSI PHASE 8

1. **Rule R01 (Revisited):** Bank CREDIT = Cash-In. Sisi mutasi kredit di rekening koran bank LP Ma'arif bermakna penambahan saldo kas (`Debit Bank`), bukan kredit pada jurnal.
2. **Rule R06 (Revisited):** Pelunasan piutang madrasah (`RECEIVABLE_PAYMENT`) **DILARANG** menambah akun pendapatan (`Cr 4100`). Pelunasan piutang **MUTLAK MENGURANGI SALDO PIUTANG** (`Cr 1210`) dan menambah aset kas (`Dr 1120/1130`).
3. **P&L Neutrality pada Pelunasan:** Transaksi pelunasan piutang tidak boleh mengubah laba/rugi periode berjalan (dampak laba/rugi = 0), karena pendapatan telah diakui saat tagihan diterbitkan (pada model akrual) atau diakui melalui jurnal pengakuan pendapatan terpisah.
4. **Anti Saldo Negatif Piutang:** Tagihan tidak boleh memiliki saldo terbayar melebihi nominal pokok tagihan. Kelebihan dana tidak boleh menyebabkan saldo `1210` menjadi kredit di buku pembantu per madrasah; kelebihan bayar wajib dialokasikan ke Liabilitas Titipan (`2200`).
5. **Kewajiban Penguncian Periode Fiskal (Fiscal Period Lock):** Jurnal tagihan dan pelunasan hanya dapat diterbitkan pada periode yang berstatus `OPEN`. Jika periode telah `CLOSED`, mutasi ditolak seketika oleh `FiscalPeriodService::ensureDateInOpenPeriod()`.

---

## 3. SKENARIO TRANSAKSI & MATRIKS JURNAL BERPASANGAN

Berikut adalah 10 skenario akuntansi terperinci lengkap dengan simulasi data numerik representatif:

### Skenario 1: Penerbitan Tagihan Iuran Bulanan Madrasah (Accrual Basis)
- **Konteks:** LP Ma'arif menerbitkan tagihan iuran rutin bulan Maret 2026 untuk *MI Darwata Sindangbarang* (Counterparty Code: `MI-DARWATA-01`).
- **Nominal:** Rp 852.000,00.
- **Nomor Invoice:** `INV/LPM/1/2026/03/00012`
- **Jurnal yang Diterbitkan:**
  ```text
  Tanggal   : 2026-03-01
  No Jurnal : JRN-2026-00101
  Deskripsi : Penerbitan Tagihan Iuran Rutin Maret 2026 — MI Darwata Sindangbarang
  
  Baris 1 (Debit)  : Akun 1210 (Piutang Madrasah)                  Rp 852.000,00
  Baris 2 (Kredit) : Akun 4100 (Pendapatan Iuran & Sertifikasi)     Rp 852.000,00
  ```
- **Dampak Finansial:**
  - Aset (Piutang) bertambah Rp 852.000,00.
  - Pendapatan bertambah Rp 852.000,00.
  - Subledger Piutang: Baris mutasi `INVOICE_ISSUED` diterbitkan di `receivable_ledger_entries` dengan debit Rp 852.000,00, saldo berjalan Rp 852.000,00.

---

### Skenario 2: Pelunasan Pas 100% via Transfer Bank BRI Giro (Exact Match 1:1)
- **Konteks:** *MI Darwata Sindangbarang* mentransfer pembayaran penuh senilai Rp 852.000,00 ke rekening Bank BRI Giro 308 (kode akun `1120`). Berita transfer mencantumkan nomor invoice `INV/LPM/1/2026/03/00012`.
- **Nominal:** Rp 852.000,00.
- **Jurnal yang Diterbitkan:**
  ```text
  Tanggal   : 2026-03-10
  No Jurnal : JRN-2026-00145
  Deskripsi : Pelunasan Tagihan INV/LPM/1/2026/03/00012 — MI Darwata Sindangbarang
  
  Baris 1 (Debit)  : Akun 1120 (Bank BRI Giro 308)                Rp 852.000,00
  Baris 2 (Kredit) : Akun 1210 (Piutang Madrasah)                  Rp 852.000,00
  ```
- **Dampak Finansial:**
  - Kas di Bank bertambah Rp 852.000,00.
  - Piutang Madrasah berkurang Rp 852.000,00 (Lunas / Outstanding = Rp 0,00).
  - Laba Rugi: **Netral (Rp 0,00)**.
  - Subledger Piutang: Mutasi `PAYMENT_ALLOCATED` kredit Rp 852.000,00, saldo berjalan Rp 0,00. Status invoice menjadi `PAID`.

---

### Skenario 3: Pembayaran Parsial / Cicilan (Partial Payment 1:1)
- **Konteks:** *MTs Ma'arif 01 Cilacap* memiliki tagihan modul semesteran senilai Rp 2.000.000,00 (Invoice: `INV/LPM/1/2026/03/00045`). Madrasah melakukan pembayaran cicilan tahap 1 sebesar Rp 750.000,00 via transfer bank.
- **Jurnal yang Diterbitkan:**
  ```text
  Tanggal   : 2026-03-15
  No Jurnal : JRN-2026-00160
  Deskripsi : Pembayaran Cicilan Tahap 1 INV/LPM/1/2026/03/00045 — MTs Ma'arif 01 Cilacap
  
  Baris 1 (Debit)  : Akun 1120 (Bank BRI Giro 308)                Rp 750.000,00
  Baris 2 (Kredit) : Akun 1210 (Piutang Madrasah)                  Rp 750.000,00
  ```
- **Dampak Finansial:**
  - Kas bertambah Rp 750.000,00.
  - Piutang berkurang Rp 750.000,00.
  - Sisa Piutang pada Invoice: Rp 2.000.000,00 - Rp 750.000,00 = **Rp 1.250.000,00**.
  - Status Invoice: Berubah menjadi `PARTIALLY_PAID`.

---

### Skenario 4: Pembayaran Berlebih (Overpayment Handling Compound Entry)
- **Konteks:** *SMK Ma'arif 1 Kroya* memiliki sisa tagihan iuran sebesar Rp 1.000.000,00. Madrasah mentransfer uang senilai Rp 1.300.000,00 (kelebihan transfer sebesar Rp 300.000,00).
- **Aturan:** Saldo piutang tidak boleh negatif. Kelebihan Rp 300.000,00 dialokasikan ke Akun Liabilitas Titipan (`2200`).
- **Jurnal yang Diterbitkan (Compound Entry 3 Baris):**
  ```text
  Tanggal   : 2026-03-20
  No Jurnal : JRN-2026-00185
  Deskripsi : Pelunasan & Kelebihan Pembayaran — SMK Ma'arif 1 Kroya
  
  Baris 1 (Debit)  : Akun 1120 (Bank BRI Giro 308)                Rp 1.300.000,00
  Baris 2 (Kredit) : Akun 1210 (Piutang Madrasah - Pokok)         Rp 1.000.000,00
  Baris 3 (Kredit) : Akun 2200 (Unapplied Cash Titipan Kas)       Rp   300.000,00
  ```
- **Dampak Finansial:**
  - Total Debit (Rp 1.300.000) = Total Kredit (Rp 1.000.000 + Rp 300.000). Seimbang (*Balanced*).
  - Piutang invoice lunas (Outstanding = Rp 0,00, status `PAID`).
  - Terbentuk saldo titipan kewajiban di Akun `2200` atas nama SMK Ma'arif 1 Kroya senilai Rp 300.000,00.
  - Laba Rugi: **Netral (Rp 0,00)**.

---

### Skenario 5: Reklasifikasi Saldo Titipan Kas (Akun 2200) ke Piutang Baru
- **Konteks:** Pada bulan berikutnya (April 2026), terbit invoice baru untuk *SMK Ma'arif 1 Kroya* senilai Rp 500.000,00. Madrasah meminta agar kelebihan bayar bulan lalu (Rp 300.000,00 di Akun 2200) dipotongkan ke tagihan baru ini.
- **Jurnal yang Diterbitkan (Tanpa Melibatkan Rekening Bank):**
  ```text
  Tanggal   : 2026-04-05
  No Jurnal : JRN-2026-00210
  Deskripsi : Alokasi Titipan Kas Saldo Lebih ke Tagihan April — SMK Ma'arif 1 Kroya
  
  Baris 1 (Debit)  : Akun 2200 (Unapplied Cash Titipan Kas)         Rp 300.000,00
  Baris 2 (Kredit) : Akun 1210 (Piutang Madrasah)                  Rp 300.000,00
  ```
- **Dampak Finansial:**
  - Kewajiban Titipan Kas (2200) berkurang Rp 300.000,00 (Lunas/Nol).
  - Piutang bulan April berkurang dari Rp 500.000,00 menjadi Rp 200.000,00.
  - Rekening bank tidak terpengaruh karena mutasi kas riil telah terjadi di bulan sebelumnya.

---

### Skenario 6: Penerimaan Belum Teridentifikasi Masuk Titipan, Disusul Resolusi Tagihan
- **Tahap 6A (Penerimaan Uang Masuk Tanpa Keterangan Jelas):**
  - Transfer masuk ke Giro 308 sebesar Rp 1.500.000,00 dari `"HAMBA ALLAH / NN"`.
  - Sistem via `UnappliedCashHandler::createDraft()` memetakan ke titipan kas:
    ```text
    Debit  : Akun 1120 (Bank BRI Giro 308)                Rp 1.500.000,00
    Kredit : Akun 2200 (Unapplied Cash Titipan Kas)       Rp 1.500.000,00
    ```
- **Tahap 6B (Identifikasi & Resolusi ke Invoice):**
  - Tiga hari kemudian, *MI Ma'arif 01 Kesugihan* mengirimkan bukti transfer fisik dan mengonfirmasi bahwa transfer tersebut adalah pembayaran tagihan iuran mereka (Invoice `INV/LPM/1/2026/03/00030`).
  - Operator mengeksekusi resolusi alokasi piutang dari titipan kas:
    ```text
    Debit  : Akun 2200 (Unapplied Cash Titipan Kas)       Rp 1.500.000,00
    Kredit : Akun 1210 (Piutang Madrasah)                  Rp 1.500.000,00
    ```
  - Hasil Akhir: Titipan kas kembali nol, saldo piutang terpotong Rp 1.500.000,00.

---

### Skenario 7: Satu Pembayaran untuk Banyak Tagihan (1:N Allocation)
- **Konteks:** *MI Darwata Sindangbarang* mentransfer Rp 3.000.000,00 sekaligus untuk melunasi 3 tagihan yang tertunggak:
  1. `INV-01` (Iuran Januari): Sisa Rp 1.000.000,00
  2. `INV-02` (Iuran Februari): Sisa Rp 1.000.000,00
  3. `INV-03` (Iuran Maret): Sisa Rp 1.000.000,00
- **Jurnal yang Diterbitkan:**
  ```text
  Debit  : Akun 1120 (Bank BRI Giro 308)                Rp 3.000.000,00
  Kredit : Akun 1210 (Piutang Madrasah - INV-01)        Rp 1.000.000,00
  Kredit : Akun 1210 (Piutang Madrasah - INV-02)        Rp 1.000.000,00
  Kredit : Akun 1210 (Piutang Madrasah - INV-03)        Rp 1.000.000,00
  ```
- **Subledger Lineage:** Tabel `receivable_allocations` mencatat 3 baris alokasi yang merujuk pada `business_transaction_id` yang sama. Ketiga invoice berubah status menjadi `PAID`.

---

### Skenario 8: Banyak Pembayaran untuk Satu Tagihan (N:1 Allocation)
- **Konteks:** Tagihan pengadaan seragam bersama senilai Rp 6.000.000,00 dibayar bertahap:
  - Pembayaran 1 (10 Maret): Transfer Rp 2.000.000 $\rightarrow$ `Dr 1120`, `Cr 1210` (Sisa Rp 4.000.000)
  - Pembayaran 2 (18 Maret): Transfer Rp 2.000.000 $\rightarrow$ `Dr 1120`, `Cr 1210` (Sisa Rp 2.000.000)
  - Pembayaran 3 (25 Maret): Transfer Rp 2.000.000 $\rightarrow$ `Dr 1120`, `Cr 1210` (Sisa Rp 0,00 - LUNAS)
- **Hasil:** 3 jurnal terpisah, 3 mutasi kredit di `receivable_ledger_entries`, 1 invoice selesai.

---

### Skenario 9: Pembebasan / Penghapusan Piutang Resmi (Authorized Debt Waiver)
- **Konteks:** Berdasarkan SK Pimpinan Cabang LP Ma'arif No. 042/SK/LPM/III/2026, sisa piutang *MI Prasejahtera* senilai Rp 500.000,00 dibebaskan karena terdampak bencana banjir bandang.
- **Jurnal yang Diterbitkan:**
  ```text
  Tanggal   : 2026-03-28
  No Jurnal : JRN-2026-00235
  Deskripsi : Pemutihan Piutang SK No. 042/SK/LPM/III/2026 — MI Prasejahtera
  
  Baris 1 (Debit)  : Akun 5100 (Beban Operasional / Bantuan Sosial) Rp 500.000,00
  Baris 2 (Kredit) : Akun 1210 (Piutang Madrasah)                  Rp 500.000,00
  ```
- **Dampak Finansial:**
  - Mengakui beban bantuan sosial di Laba Rugi Rp 500.000,00.
  - Menghapuskan piutang madrasah di neraca.
  - Subledger mencatat entri `WAIVER` dengan referensi nomor SK.

---

### Skenario 10: Pembatalan Tagihan yang Salah Diterbitkan (Invoice Cancellation & Reversal)
- **Konteks:** Invoice tagihan iuran Rp 600.000,00 diterbitkan salah karena kesalahan input data rombel. Invoice dibatalkan sebelum ada pembayaran yang masuk.
- **Jurnal yang Diterbitkan (Reversal Entry):**
  ```text
  Tanggal   : 2026-03-29
  No Jurnal : JRN-2026-00240
  Deskripsi : Pembatalan & Pembalik Invoice INV/LPM/1/2026/03/00099
  
  Baris 1 (Debit)  : Akun 4100 (Pendapatan Iuran - Pembalik)        Rp 600.000,00
  Baris 2 (Kredit) : Akun 1210 (Piutang Madrasah - Pembalik)        Rp 600.000,00
  ```
- **Dampak Finansial:**
  - Membatalkan pengakuan pendapatan dan membatalkan saldo piutang.
  - Status invoice berubah menjadi `REVERSED`.

---

## 4. FORMULA & PROSEDUR REKONSILIASI SUBLEDGER KE GENERAL LEDGER

Untuk menjamin tidak ada manipulasi atau inkonsistensi saldo antara buku besar umum (*General Ledger*) dan buku pembantu (*Subledger*), sistem menerapkan formula rekonsiliasi matematis:

$$\text{GL Balance}(1210) = \sum \text{Debit}(1210) - \sum \text{Credit}(1210)$$
$$\text{Subledger Total} = \sum_{i=1}^{N} \text{receivables}[i].\text{outstanding\_amount}$$
$$\text{Variance (Selisih Rekonsiliasi)} = \text{GL Balance}(1210) - \text{Subledger Total}$$

### Syarat Rekonsiliasi Sempurna:
$$\text{Variance} == 0.00$$

Jika terjadi diskrepansi ($\text{Variance} \ne 0.00$), sistem secara otomatis:
1. Menandai audit event `SUBLEDGER_GL_DISCREPANCY_DETECTED`.
2. Menerbitkan daftar invoice yang memiliki selisih antara `original_amount - paid_amount` dengan baris mutasi `receivable_ledger_entries`.
3. Memblokir penutupan periode fiskal (`FiscalPeriod close`) hingga selisih diselesaikan melalui investigasi audit.
