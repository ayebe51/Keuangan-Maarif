# DOKUMEN PENELUSURAN DOMAIN (DOMAIN DISCOVERY)
## PHASE 8 — RECEIVABLES SUBLEDGER & SCHOOL TUITION MANAGEMENT
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / FOR PROJECT OWNER REVIEW ONLY (NO APPLICATION CODE)  
**Date:** 25 November 2026  
**Security Classification:** INTERNAL ACCOUNTING GOVERNANCE  

---

## 1. EXECUTIVE SUMMARY & BUSINESS CONTEXT

Lembaga Pendidikan Ma'arif Nahdlatul Ulama Pengurus Cabang Nahdlatul Ulama (LP Ma’arif NU PCNU) Cilacap merupakan organisasi pengelola dan pembina ratusan lembaga pendidikan formal Islam di Kabupaten Cilacap, mulai dari tingkat Raudhatul Athfal (RA), Madrasah Ibtidaiyah (MI), Madrasah Tsanawiyah (MTs), Sekolah Menengah Pertama (SMP), Madrasah Aliyah (MA), Sekolah Menengah Atas (SMA), hingga Sekolah Menengah Kejuruan (SMK).

Dalam model operasional keuangannya, LP Ma'arif NU PCNU Cilacap bertindak sebagai **badan pengelola pusat (Central Educational Board / Tenant)** yang menetapkan kewajiban iuran, kontribusi program, serta memfasilitasi penerimaan dana dari madrasah-madrasah binaan melalui rekening bank resmi (terutama Bank BRI Giro 308, Giro 304, dan Tabungan 538).

### 1.1 Masalah Utama Domain Piutang yang Dihadapi
1. **Penerimaan Bank yang Belum Terhubung dengan Tagihan:** Pada Phase 5 dan Phase 6, mutasi bank yang masuk (Credit Bank = Cash-In) diidentifikasi berasal dari madrasah (misal: *MI Darwata Sindangbarang* menyetor Rp 852.000,00), tetapi sistem belum mencatat berapa sebenarnya total kewajiban iuran madrasah tersebut, apakah pembayaran tersebut mencicil iuran bulan berjalan, melunasi tunggakan tahun lalu, atau merupakan kelebihan bayar.
2. **Ketiadaan Buku Pembantu Piutang (Receivables Subledger):** Buku Besar (General Ledger) Akun `1210` (Piutang Madrasah) membutuhkan rekonsiliasi detail hingga ke level invoice, histori cicilan, dan aging per madrasah tanpa merusak buku besar utama.
3. **Pemisahan Pengakuan Pendapatan dan Pelunasan Piutang:** Sesuai *Accounting Invariant* Rev.3 (Rule R06), pelunasan piutang **tidak boleh diakui sebagai penambahan pendapatan (Revenue)** melainkan pengurangan piutang (`Dr Kas/Bank` dan `Cr Piutang`). Oleh karena itu, pengakuan tagihan dan penerimaan uang harus memiliki siklus akuntansi yang terpisah dan terverifikasi.

---

## 2. ACTORS & STAKEHOLDER MAPPING

Berdasarkan struktur organisasi LP Ma'arif NU PCNU Cilacap dan sistem RBAC yang telah terbangun di Phase 2:

| Aktor / Peran Sistem | Peran Organisasi | Tanggung Jawab & Hak Akses pada Phase 8 |
| :--- | :--- | :--- |
| **Pengurus Cabang / Pimpinan LP Ma'arif** (`SUPER_ADMIN`, Pengurus Harian) | Penanggung Jawab Tertinggi Organisasi | Menetapkan kebijakan tarif iuran resmi (*Tariff Policy*), menandatangani SK tarif, menyetujui penghapusan piutang (*debt write-off*). |
| **Bendahara Cabang / Senior Approver** (`APPROVER`) | Otoritas Finansial & Checker Utama | Menyetujui draft tagihan massal (*batch invoice approval*), menyetujui jurnal penerbitan piutang, menyetujui *waiver/adjustment*, memverifikasi alokasi penerimaan berlebih (*overpayment resolution*). |
| **Operator Keuangan / Staf Pembukuan** (`ACCOUNTING_OPERATOR` / Maker) | Pelaksana Administrasi & Penagihan | Menyusun draf tagihan bulanan berdasarkan tarif aktif, mencocokkan transfer bank dengan invoice madrasah, mengajukan draf alokasi pembayaran, memproses *unapplied cash*. |
| **Auditor / Pengawas Internal** (`AUDITOR`) | Pengawas Tata Kelola & Kepatuhan | Memeriksa kepatuhan pemisahan tugas (*Maker-Checker*), memverifikasi keabsahan dokumen dasar penetapan piutang, memeriksa daftar penuaan piutang (*aging report*), memastikan saldo subledger cocok dengan GL 1210. |
| **Madrasah / Lembaga Binaan** (`Counterparty::ROLE_SCHOOL`) | Debitur / Pihak yang Memiliki Kewajiban | Menjadi subjek kewajiban penagihan (*obligor*). Memperoleh rincian tagihan (*invoice billing statement*), melakukan pembayaran via transfer bank/tunai, menerima bukti alokasi pelunasan (*official receipt*). |
| **Sistem Otomasi / Daemon** (`SYSTEM_DAEMON`) | Mesin Pemroses Latar Belakang | Mengevaluasi status keterlambatan tagihan (`OVERDUE`), memperbarui kalkulasi aging harian, memproses pencocokan nomor virtual account/referensi unik jika terbukti deterministik. |

---

## 3. DOMAIN STRUCTURE & OBLIGOR HIERARCHY

### 3.1 Analisis Tingkat Subjek Piutang (*Obligor Level*)
Salah satu keputusan arsitektural krusial adalah menentukan tingkat subjek hukum yang menjadi pemilik piutang:

1. **Level Lembaga / Madrasah Binaan (Kanonikal & Terbukti - IN-SCOPE):**
   - Subjek: Madrasah/Sekolah (`Counterparty::ROLE_SCHOOL`), misal: *MI Darwata Sindangbarang*, *MTs Ma'arif 01 Cilacap*, *SMK Ma'arif 1 Kroya*.
   - Fakta Kode: Seluruh master data Phase 4 mencatat sekolah sebagai `Counterparty` berelasi dengan `bank_accounts` penampung.
   - Hubungan Hukum: LP Ma'arif PCNU Cilacap memiliki hubungan struktural langsung dengan Lembaga/Madrasah, bukan dengan individu wali murid. Tagihan diterbitkan kepada Kepala Madrasah / Komite Madrasah.
2. **Level Unit / Program Khusus (Tervalidasi Parsial - CONDITIONAL IN-SCOPE):**
   - Subjek: Program tertentu di bawah madrasah atau kepanitiaan bersama (misal: Unit Ujian Madrasah / ASAS, Kelompok Kerja Madrasah / KKM).
   - Penanganan: Dicatat sebagai dimensi analitis `program_id` pada baris tagihan, sementara penanggung jawab yuridis tetaplah madrasah terkait.
3. **Level Siswa / Santri Individual (OUT OF SCOPE untuk Tingkat Cabang):**
   - **Analisis:** LP Ma'arif Cabang Cilacap **TIDAK MENGELOLA** ratusan ribu data siswa individu secara terpusat pada General Ledger Cabang di Phase 8. Pengelolaan tagihan santri per siswa (SPP mikro) merupakan tanggung jawab internal masing-masing madrasah. Cabang hanya menagih iuran agregat atau syahriyah per madrasah binaan berdasarkan kuota/data murid yang dilaporkan.
   - **Keputusan:** Menolak pemodelan tabel `students` di database akuntansi cabang pada Phase 8 untuk mencegah *database bloat* dan kebocoran boundary operasional.

---

## 4. INVENTORY & DEFINISI JENIS TAGIHAN (BILLING TYPES)

Berdasarkan *Workbook Maret 2026* dan *Dokumen Spesifikasi Teknis Rev.3*, jenis tagihan minimal yang menjadi mandat Phase 8 adalah:

### 4.1 Iuran Rutin Madrasah / Lembaga (`IN-IURAN` / Routine Institution Dues)
- **Definisi Bisnis:** Kewajiban iuran berkala (bulanan/tahunan) yang dibebankan kepada setiap madrasah binaan untuk membiayai fungsi pembinaan, supervisi pendidikan, dan operasional kantor PC LP Ma'arif NU Cilacap.
- **Pihak yang Wajib Membayar (Obligor):** Madrasah/Sekolah binaan (`Counterparty::ROLE_SCHOOL`).
- **Periode Penagihan:** Bulanan (diterbitkan setiap awal bulan fiskal, misal tanggal 1 setiap bulan).
- **Struktur Tarif:** 
  - Model A: Flat per jenjang (contoh: MI Rp 100.000/bln, MTs Rp 150.000/bln, MA/SMK Rp 200.000/bln).
  - Model B: Berdasarkan jumlah rombel / siswa terdaftar (variabel terikat SK penetapan).
- **Jatuh Tempo (Due Date):** Tanggal 20 pada bulan tagihan diterbitkan.
- **Akun Akuntansi Terkait:**
  - Piutang: `1210` (Piutang Madrasah)
  - Pendapatan: `4100` (Pendapatan Iuran & Sertifikasi)
- **Sifat Keterlambatan:** Jika lewat tanggal 20 belum lunas, status berubah menjadi `OVERDUE`. Tanpa denda uang (bebas riba), melainkan peringatan administratif.

### 4.2 Syahriyah / Kontribusi Pendidikan Bulanan (`SYAHRIYAH`)
- **Definisi Bisnis:** Kontribusi pendidikan bulanan kelembagaan untuk pembinaan ke-Ma'arif-an, penguatan kurikulum Aswaja An-Nahdliyah, dan subsidi silang madrasah prasejahtera.
- **Pihak yang Wajib Membayar:** Lembaga pendidikan binaan.
- **Periode Penagihan:** Bulanan (sinkron dengan tahun ajaran atau kalender fiskal).
- **Nominal:** Ditetapkan dalam SK Pengurus Cabang per tahun ajaran.
- **Akun Akuntansi Terkait:**
  - Piutang: `1210` (Piutang Madrasah)
  - Pendapatan: `4100` (Pendapatan Iuran & Sertifikasi) atau Akun Dana Terikat `2100` jika berkarakter *Restricted Education Fund*.

### 4.3 Sumbangan Wajib Lembaga / SWL (`SWL` / Mandatory Institutional Contribution)
- **Definisi Bisnis:** Tagihan bersifat periodik atau insidental untuk pendanaan program strategis bersama (misal: pengadaan gedung madrasah centre, peringatan Hari Santri / Harlah Ma'arif, program modul semesteran ASAS).
- **Pihak yang Wajib Membayar:** Madrasah yang terdaftar dalam program/kepanitiaan terkait.
- **Periode Penagihan:** Tahunan, semesteran, atau per event kegiatan.
- **Nominal:** Nominal tetap berdasarkan SK kepanitiaan atau SK Pengurus Cabang.
- **Akun Akuntansi Terkait:**
  - Piutang: `1210` (Piutang Madrasah)
  - Pendapatan / Liabilitas Dana: `4100` (jika pendapatan program umum) atau `2120` (Alokasi ASAS) / `2110` (Alokasi Operasional Modul).

---

## 5. BILLING POLICY & TARIFF VERSIONING

Untuk menjamin integritas historis keuangan (*Historical Immutability*), sistem billing harus memenuhi aturan:

1. **Non-Retroactive Tariff (Anti-Berlaku Surut):**
   - Perubahan tarif iuran yang ditetapkan per tanggal tertentu (misal SK per 1 Juli 2026) **DILARANG MENGUBAH** nominal invoice yang sudah diterbitkan pada bulan-bulan sebelumnya (misal invoice Maret 2026).
   - Setiap tagihan harus menyimpan snapshot tarif pada saat tagihan dibuat (`tariff_snapshot`).
2. **Deterministic Tariff Resolution:**
   - Komponen tarif ditentukan berdasarkan kombinasi dimensi: `organization_id` + `billing_type` + `school_level` (MI/MTs/MA/SMK) + `effective_period`.
3. **Multi-Component Invoice Items:**
   - Satu invoice dapat memuat lebih dari satu komponen tagihan (contoh: Tagihan Bulan Maret 2026 memuat baris: (1) Iuran Bulanan Rp 150.000, (2) Sumbangan ASAS Semester Genap Rp 350.000; Total Invoice Rp 500.000).

---

## 6. SIKLUS HIDUP PIUTANG & PERILAKU BISNIS (RECEIVABLE LIFECYCLE)

Siklus status tagihan dirancang sebagai State Machine yang ketat:

```text
[ DRAFT ] 
    │  (Maker membuat draf invoice)
    ▼
[ PENDING_APPROVAL ] 
    │  (Diajukan ke Checker)
    ▼
[ ISSUED ] ──────────────────────┐ (Jatuh tempo terlewati & saldo > 0)
    │                            ▼
    │ (Pembayaran Parsial)   [ OVERDUE ]
    ▼                            │
[ PARTIALLY_PAID ] ──────────────┤
    │                            │
    │ (Pelunasan 100%)           │ (Pelunasan 100%)
    ▼                            ▼
[ PAID ] <───────────────────────┘
    │
    ▼ (Jika terjadi pembatalan administratif yang sah)
[ CANCELLED / REVERSED ]
```

### Aturan Transisi Status:
1. **DRAFT:** Invoice disusun oleh staf keuangan (`ACCOUNTING_OPERATOR`). Belum memiliki dampak pada buku pembantu aktif dan belum dijurnal ke GL.
2. **PENDING_APPROVAL:** Menunggu verifikasi Bendahara / Checker.
3. **ISSUED:** Disetujui oleh Approver. **Pada tahap ini nomor invoice kanonikal diterbitkan.** Bergantung pada kebijakan akrual (lihat Open Decisions), jurnal pengakuan piutang dapat diterbitkan di tahap ini.
4. **PARTIALLY_PAID:** Pembayaran telah dialokasikan sebagian (`0 < allocated_amount < total_amount`). Saldo sisa (`outstanding_amount`) berkurang secara presisi.
5. **PAID:** Total pembayaran yang dialokasikan sama persis dengan total tagihan (`outstanding_amount = 0.00`).
6. **OVERDUE:** Kondisi temporal otomatis ketika `current_date > due_date` dan `outstanding_amount > 0`. Status ini tidak menghapus status parsial, melainkan menandakan tagihan menunggak.
7. **CANCELLED:** Pembatalan sebelum jatuh tempo/sebelum ada pembayaran dengan otorisasi khusus dan catatan audit wajib.
8. **REVERSED:** Pembatalan terhadap invoice yang telah diposting dan memerlukan jurnal pembalik akuntansi resmi.

---

## 7. SKENARIO PEMBAYARAN & ATURAN ALOKASI (PAYMENT ALLOCATION RULES)

### Skenario 1: Pembayaran Pas (Exact Match 1:1)
- Madrasah mentransfer Rp 852.000,00 dengan berita transfer `"IURAN MARET MI DARWATA"`.
- Invoice nomor `INV-2026-03-0012` berhutang tepat Rp 852.000,00.
- Hasil: Alokasi 100%, invoice berubah menjadi `PAID`, sisa utang Rp 0,00.

### Skenario 2: Pembayaran Parsial / Dicicil (Partial Payment 1:1)
- Tagihan madrasah senilai Rp 1.500.000,00.
- Madrasah mentransfer Rp 500.000,00 (tahap 1).
- Hasil: Terbit `ReceivableAllocation` senilai Rp 500.000,00. Invoice berstatus `PARTIALLY_PAID`, `outstanding_amount` menjadi Rp 1.000.000,00.

### Skenario 3: Satu Pembayaran untuk Banyak Tagihan (1:N Allocation / Multi-Invoice)
- Madrasah mentransfer Rp 3.000.000,00 sekaligus untuk melunasi tunggakan bulan Januari (Rp 1.000.000), Februari (Rp 1.000.000), dan Maret (Rp 1.000.000).
- Sistem memproses alokasi deterministik berbasis tanggal tertua (*FIFO: First-In First-Out by Due Date*) atau alokasi manual oleh operator keuangan:
  - Alokasi 1: Rp 1.000.000 ke Inv Jan (status: PAID)
  - Alokasi 2: Rp 1.000.000 ke Inv Feb (status: PAID)
  - Alokasi 3: Rp 1.000.000 ke Inv Mar (status: PAID)
- Total alokasi = Rp 3.000.000,00. Sisa dana pembayaran = Rp 0,00.

### Skenario 4: Banyak Pembayaran untuk Satu Tagihan (N:1 Allocation)
- Tagihan pembangunan/modul semesteran Rp 5.000.000,00.
- Dibayar 3 kali transfer dari rekening madrasah: transfer 1 (Rp 2.000.000), transfer 2 (Rp 2.000.000), transfer 3 (Rp 1.000.000).
- Hasil: 3 record alokasi terhubung ke 1 invoice yang sama. Invoice berpindah dari `PARTIALLY_PAID` ke `PAID`.

### Skenario 5: Kelebihan Pembayaran (Overpayment Handling)
- Tagihan madrasah Rp 1.000.000,00. Madrasah mentransfer Rp 1.250.000,00.
- **Aturan Ketat:** Saldo tagihan **TIDAK BOLEH MENJADI NEGATIF** (`outstanding_amount < 0` ditolak oleh database constraint).
- **Mekanisme:**
  - Alokasi ke invoice dipatok maksimal Rp 1.000.000,00 (Invoice lunas / PAID).
  - Kelebihan dana Rp 250.000,00 diisolasi sebagai **Unapplied Cash (Titipan Kas / Akun 2200)**.
  - Dana Rp 250.000,00 tersebut dapat: (a) digunakan untuk deposit tagihan bulan berikutnya, atau (b) dikembalikan via prosedur refund resmi.

---

## 8. INTEGRASI DENGAN SINGLE ACCOUNTING CORE PHASE 7

Berdasarkan fondasi akuntansi Phase 7:
1. **Single Accounting Core Invariant:**
   - Semua mutasi GL wajib menggunakan `JournalPostingService::createDraft()`, `JournalPostingService::post()`, atau `JournalPostingService::postSystemAutomated()`.
   - Modul Receivable dilarang memiliki tabel jurnal tersembunyi (*shadow ledger*).
2. **Membuka Blokir `RECEIVABLE_PAYMENT` pada Otomasi:**
   - Pada Phase 7 (P7.5), `AutoPostEligibilityPolicy` memblokir `RECEIVABLE_PAYMENT` karena subledger belum tersedia:
     ```php
     if ($transaction->transaction_type === 'RECEIVABLE_PAYMENT') {
         return AutoPostEvaluationResult::blocked(..., 'RECEIVABLE_PAYMENT_BLOCKED', ...);
     }
     ```
   - Di Phase 8, integrasi yang sah dirancang dengan mengevaluasi kondisi:
     * Transaksi bank memiliki nomor invoice referensi yang valid dan terverifikasi.
     * Alokasi deterministik berhasil dibentuk tanpa konflik saldo.
     * Tidak terjadi overpayment yang tidak terakomodasi.
     * Jika syarat terpenuhi, auto-post dapat memanggil `JournalPostingService::postSystemAutomated()` dengan akun kredit `1210` (Piutang Madrasah).

---

## 9. INVENTORY PERTANYAAN BISNIS & VERIFIKASI FAKTA

### 9.1 Fakta Terverifikasi (*Verified Ground Truth*)
1. Akun `1210` (Piutang Madrasah) berstatus `is_postable = true` dan `normal_balance = 'debit'`.
2. Akun `2200` (Unapplied Cash) berfungsi sebagai penampung liabilitas titipan dan netral terhadap laba rugi.
3. Transaksi bank Kredit di buku kas merupakan `Cash-In (Direction IN)`.
4. Tabel `receivables` dan `receivable_allocations` telah dibuat kerangka dasarnya pada migrasi Agustus 2026 dengan check constraint `outstanding_amount >= 0` dan `outstanding_amount <= original_amount`.
5. Hubungan multi-tenant diisolasi oleh `organization_id` pada setiap level tabel.

### 9.2 Keputusan Terbuka yang Memerlukan Otorisasi (*Open Decisions*)
1. **Basis Pengakuan Akuntansi:** Apakah tagihan diakui sebagai piutang dan pendapatan pada saat diterbitkan (*Accrual Basis*), ataukah menggunakan *Cash-Basis Subledger Hybrid* (piutang dicatat di subledger manajerial, baru diakui sebagai pendapatan saat kas diterima di bank)?
2. **Kewenangan Penerbitan Tagihan:** Apakah tagihan diterbitkan terpusat oleh Pengurus Cabang LP Ma'arif, ataukah madrasah memiliki akun untuk menerbitkan tagihan mandiri?
3. **Kebijakan Pemutihan Piutang (Write-Off / Waiver):** Apa dasar hukum dan tingkat otorisasi (apakah harus Rapat Pleno PCNU) untuk menghapuskan piutang madrasah yang tidak mampu bayar?

Seluruh keputusan terbuka ini didokumentasikan secara rinci pada `PHASE_8_OPEN_DECISIONS.md`.
