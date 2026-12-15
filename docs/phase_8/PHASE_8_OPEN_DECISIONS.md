# DAFTAR KEPUTUSAN TERBUKA (OPEN DECISIONS LOG)
## PHASE 8 — RECEIVABLES SUBLEDGER & SCHOOL TUITION MANAGEMENT
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / FOR PROJECT OWNER & ACCOUNTING COMMITTEE REVIEW  
**Date:** 25 November 2026  
**Document Code:** DEC-PHASE-8-LOG  

---

## 1. PANDUAN PENETAPAN KEPUTUSAN

Dokumen ini memuat seluruh keputusan bisnis, kebijakan akuntansi, desain domain, teknis arsitektur, keamanan, dan operasional yang **belum memiliki dasar formal tertulis yang mengikat** dalam repositori maupun workbook historis (*Workbook Maret 2026*).

Sesuai instruksi Project Owner:
> **"Jangan mengisi kekosongan dengan asumsi sebagai fakta. Untuk pertanyaan yang belum dapat dijawab, buat OPEN BUSINESS DECISION."**

Setiap keputusan memiliki:
- **Konteks & Latar Belakang:** Alasan mengapa keputusan ini krusial.
- **Opsi yang Tersedia:** Alternatif solusi yang memungkinkan.
- **Dampak Finansial & Risiko:** Dampak jika salah memilih.
- **Safe Default:** Perilaku aman sementara yang digunakan selama fase perancangan agar tidak terjadi salah pencatatan atau pelanggaran prinsip syariah.
- **Rekomendasi Arsitek:** Usulan berbasis praktik rekayasa perangkat lunak akuntansi terbaik.
- **Status Otorisasi:** Status evaluasi saat ini.

---

## 2. BUSINESS DECISIONS (KEPUTUSAN BISNIS)

### BD-01: Kewenangan Sentralisasi Penerbitan Tagihan (Centralized vs Decentralized Invoicing)
- **Kategori:** Business Governance
- **Status:** `APPROVED BY PROJECT OWNER (25 November 2026)`
- **Ketetapan Resmi:** **SENTRALISASI PENUH PADA PENGURUS CABANG LP MA’ARIF NU PCNU CILACAP.**
  Pengurus Cabang memegang otoritas tunggal untuk:
  - Penetapan billing policy.
  - Pengesahan tarif dan SK penetapan.
  - Penerbitan tagihan resmi kepada madrasah binaan.
  - Approval, cancellation, adjustment, dan waiver.
  - Pengelolaan aturan penagihan dan penutupan buku.
  Madrasah binaan memiliki hak akses terbatas untuk memperbarui data pendukung, memverifikasi tagihan miliknya, dan mengajukan keberatan/koreksi, namun TIDAK memiliki wewenang menerbitkan, mengubah nominal, atau menghapus tagihan resmi.
- **Dampak Finansial:** Menjaga integritas data piutang secara terpusat, mematuhi Maker-Checker, dan mengamankan tenant boundary.
- **Rujukan:** Project Owner Official Directive P8.0-P8.1.

---

### BD-02: Kebijakan Tagihan Siswa Individual vs Agregat Madrasah (Individual Student Billing Scope)
- **Kategori:** Business Scope Boundary
- **Status:** `PROPOSED (RECOMMENDED: MADRASAH AGGREGATE ONLY)`
- **Pertanyaan:** Apakah Sistem Keuangan Cabang perlu mencatat piutang hingga ke level nama siswa/santri individu di tiap madrasah, ataukah subjek piutang mutlak hanya berada di level Lembaga/Madrasah binaan?
- **Opsi:**
  - *Opsi 1 (Agregat Lembaga):* Tagihan diterbitkan kepada Kepala Madrasah/Lembaga (`Counterparty::ROLE_SCHOOL`) sebagai entitas hukum penanggung jawab. Rincian siswa dikelola internal oleh masing-masing madrasah.
  - *Opsi 2 (Mikro Siswa):* LP Ma'arif mengelola master data seluruh siswa se-Kabupaten Cilacap (puluhan ribu data siswa) dan menagih SPP individual.
- **Dampak Finansial:** Opsi 2 membutuhkan infrastruktur server yang masif, beban privasi data pribadi anak didik (PDP), dan merusak batas tanggung jawab yuridis LP Ma'arif Cabang.
- **Safe Default:** **Opsi 1 (Agregat Lembaga).**
- **Rekomendasi Arsitek:** Pilih Opsi 1. Cabang hanya menagih lembaga madrasah. Jika tagihan berbasis jumlah siswa, nominal dihitung dari perkalian tarif per siswa dikali kuota siswa resmi yang disahkan dalam SK penetapan.

---

### BD-03: Kebijakan Denda Keterlambatan dan Bunga Tagihan (Late Fees & Penalties)
- **Kategori:** Sharia Compliance & Business Policy
- **Status:** `PROPOSED (RECOMMENDED: ZERO LATE FEE / NO RIBA)`
- **Pertanyaan:** Apakah tagihan yang berstatus menunggak (`OVERDUE`) dikenakan denda keterlambatan uang, bunga penalti, atau murni sanksi administratif non-keuangan?
- **Opsi:**
  - *Opsi 1 (Bebas Denda / Riba):* Tanpa bunga atau denda uang. Keterlambatan hanya memicu status `OVERDUE`, pembekuan fasilitas pelayanan administratif cabang (misal penundaan distribusi sertifikasi/modul), atau teguran surat resmi.
  - *Opsi 2 (Denda Ganti Rugi Ta'zir):* Dikenakan sanksi ta'zir yang dialokasikan khusus untuk dana kebajikan/sosial (infaq).
- **Dampak Finansial:** Pengenaan bunga/denda komersial bertentangan langsung dengan prinsip dasar Lembaga Pendidikan Nahdlatul Ulama.
- **Safe Default:** **Opsi 1 (Tanpa Denda Finansial).**
- **Rekomendasi Arsitek:** Pilih Opsi 1. Sistem tidak boleh mengenakan persentase denda atau bunga harian.

---

## 3. ACCOUNTING POLICY DECISIONS (KEPUTUSAN KEBIJAKAN AKUNTANSI)

### AD-01: Metode Pengakuan Piutang: Akrual Penuh vs Hybrid Subledger (Accrual vs Cash-Basis Subledger)
- **Kategori:** Accounting Recognition Timing
- **Status:** `APPROVED BY PROJECT OWNER (25 November 2026)`
- **Ketetapan Resmi:** **OPTION A — FULL ACCRUAL BASIS, WITH RECOGNITION CONDITIONS.**
  Ketentuan Otoritas:
  1. Tagihan diakui sebagai piutang dan pendapatan ketika dasar kewajibannya sah, tarif disahkan, nominal dapat ditentukan, periode tagihan jelas, serta invoice telah disetujui dan diterbitkan secara resmi (`status = 'issued'`).
  2. Draft atau invoice yang belum disahkan TIDAK BOLEH menghasilkan pengakuan pendapatan.
  3. Pembayaran atas piutang yang sudah diakui HARUS mengurangi piutang (`Cr 1210`), BUKAN mengakui pendapatan kembali.
  4. Pembayaran yang belum teridentifikasi atau belum memiliki dasar alokasi sah tetap mengikuti perlakuan Unapplied Cash Phase 7 (Akun 2200).
  5. Dana sukarela, bersyarat, titipan, atau penerimaan lain dievaluasi menurut sifat dan dasar transaksinya, tidak otomatis diakui sebagai pendapatan saat invoice terbit.
  6. Pengakuan pendapatan harus dapat ditelusuri ke billing type, dasar tarif, approval, invoice, dan journal source (`journal_entry_sources`).
  Pola Jurnal Kanonikal:
  - Saat Invoice Disetujui/Terbit:
    `Debit: 1210 (Piutang Madrasah)`  
    `Kredit: 4100 (Pendapatan Terkait Sesuai Billing Type)`
  - Saat Pembayaran Dialokasikan:
    `Debit: 1120 (Kas/Bank BRI Giro)`  
    `Kredit: 1210 (Piutang Madrasah)`
  *(Catatan: Penentuan akun wajib diverifikasi melalui AccountMappingResolver).*
- **Rujukan:** Project Owner Official Directive P8.0-P8.1.

---

### AD-02: Kebijakan Penghapusan Piutang Macet / Pemutihan (Bad Debt Write-Off / Waiver Policy)
- **Kategori:** Accounting Write-Off Governance
- **Status:** `NEEDS ACCOUNTING APPROVAL`
- **Pertanyaan:** Bagaimana perlakuan akuntansi dan prosedur otorisasi jika suatu madrasah binaan (misal madrasah terpencil atau terkena bencana) dibebaskan dari kewajiban iurannya (*waiver/write-off*)?
- **Opsi:**
  - *Opsi 1 (Reversal / Pembatalan Tagihan):* Jika belum diakui beban, jurnal invoice dibatalkan/direverse (`Debit: 4100 Pendapatan`, `Kredit: 1210 Piutang`).
  - *Opsi 2 (Beban Penyisihan / Penghapusan Piutang):* Menerbitkan jurnal beban sosial LP Ma'arif (`Debit: 5xxx Beban Pembebasan Iuran Madrasah`, `Kredit: 1210 Piutang`).
- **Tingkat Otorisasi:** Apakah penghapusan dapat disetujui Bendahara Cabang (`APPROVER`), ataukah memerlukan SK Ketua Cabang LP Ma'arif (`SUPER_ADMIN`)?
- **Safe Default:** Memerlukan SK Ketua Cabang + persetujuan `SUPER_ADMIN`, dengan catatan audit wajib dan dokumen berita acara keputusan pleno.
- **Rekomendasi Arsitek:** Terapkan pemisahan wewenang ketat (SoD): Staf pembuat usulan waiver tidak boleh menyetujui pemutihan tersebut.

---

### AD-03: Perlakuan Kelebihan Pembayaran (Overpayment Treatment)
- **Kategori:** Liability & Balance Treatment
- **Status:** `PROPOSED (RECOMMENDED: AUTO-STAGE TO UNAPPLIED CASH)`
- **Pertanyaan:** Jika madrasah mentransfer dana lebih besar dari total tagihan (misal tagihan Rp 1.000.000, transfer masuk Rp 1.300.000), bagaimana mencatat kelebihan Rp 300.000 tersebut?
- **Opsi:**
  - *Opsi 1 (Otomatis Masuk Akun 2200 Unapplied Cash):* Tagihan dilunasi Rp 1.000.000 (Cr Piutang 1210), sisa Rp 300.000 dikreditkan ke Akun Titipan `2200`. Tidak boleh ada saldo piutang negatif.
  - *Opsi 2 (Langsung Diakui Infaq/Sumbangan Bebas):* Sisa Rp 300.000 langsung diakui sebagai pendapatan infaq (`Cr 4100`).
  - *Opsi 3 (Sistem Refund Otomatis):* Dana lebih ditahan dan otomatis diterbitkan draft pengembalian kas ke madrasah.
- **Dampak Finansial:** Opsi 2 berisiko menyalahi amanah madrasah (madrasah mungkin bermaksud mencicil iuran bulan depan).
- **Safe Default:** **Opsi 1 (Isolasi ke Akun 2200 Unapplied Cash).**
- **Rekomendasi Arsitek:** Wajib gunakan Opsi 1. Kelebihan dana dicatat sebagai kewajiban titipan atas nama madrasah tersebut (`counterparty_id`), yang di kemudian hari dapat dialokasikan ke invoice bulan berikutnya atas persetujuan madrasah atau dikembalikan.

---

## 4. DOMAIN DESIGN DECISIONS (DESAIN DOMAIN & ATRIBUT)

### DD-01: Struktur Mutasi Buku Pembantu: Append-Only Ledger vs Mutable Balances
- **Kategori:** Subledger Data Integrity
- **Status:** `PROPOSED (RECOMMENDED: APPEND-ONLY AUDIT SUBLEDGER + COMPUTED CACHE)`
- **Pertanyaan:** Apakah mutasi piutang disimpan dalam bentuk buku besar pembantu append-only (`receivable_ledger_entries`), ataukah cukup memperbarui kolom `outstanding_amount` pada tabel `receivables`?
- **Opsi:**
  - *Opsi A (Hanya Kolom Update):* Update langsung `receivables.outstanding_amount = outstanding_amount - payment_amount`.
    - *Kelemahan:* Sulit merekonstruksi saldo piutang pada tanggal lampau (*historical point-in-time aging*).
  - *Opsi B (Append-Only Event Ledger + Cached Balance):* Setiap peristiwa (Invoice Issued, Payment Allocated, Adjustment, Waiver) mencatat 1 baris immutable di `receivable_ledger_entries` dengan nominal debit/kredit dan referensi dokumen. Kolom `outstanding_amount` pada `receivables` hanya berfungsi sebagai cache baca cepat.
- **Safe Default:** **Opsi B (Append-Only Event Ledger).**
- **Rekomendasi Arsitek:** Gunakan Opsi B. Menjamin audit trail 100% dan memungkinkan penyusunan laporan aging historis per tanggal penutupan periode fiskal manapun di masa lalu.

---

### DD-02: Format Penomoran Tagihan Kanonikal (Invoice Numbering Scheme)
- **Kategori:** Document Standardization
- **Status:** `PROPOSED`
- **Pertanyaan:** Apa format penomoran resmi invoice penagihan madrasah?
- **Usulan Format:** `INV/LPM/{ORG_ID}/{YYYY}/{MM}/{SEQUENCE:5}`  
  Contoh: `INV/LPM/1/2026/03/00042`
- **Aturan Unik:** Wajib unique constraint di tingkat database: `UNIQUE (organization_id, invoice_number)`.
- **Rekomendasi Arsitek:** Format di atas memenuhi standar audit dan menyertakan tahun-bulan fiskal penerbitan.

---

## 5. TECHNICAL & CONCURRENCY DECISIONS (KEPUTUSAN TEKNIS)

### TD-01: Mekanisme Penguncian Baris Alokasi Bersamaan (Concurrency Control)
- **Kategori:** Concurrency & Race Condition Prevention
- **Status:** `PROPOSED (RECOMMENDED: SELECT FOR UPDATE ON BOTH SIDES)`
- **Pertanyaan:** Bagaimana mencegah kondisi balapan (*race condition*) ketika dua operator atau satu operator dan satu proses background mengalokasikan pembayaran ke invoice yang sama secara bersamaan?
- **Strategi:**
  1. Mulai DB Transaction.
  2. Kunci baris invoice sumber: `SELECT * FROM receivables WHERE id = ? FOR UPDATE`.
  3. Kunci baris transaksi pembayaran: `SELECT * FROM business_transactions WHERE id = ? FOR UPDATE`.
  4. Validasi ulang saldo tersisa: `outstanding_amount >= requested_allocation_amount`.
  5. Masukkan record `receivable_allocations` dan `receivable_ledger_entries`.
  6. Perbarui `outstanding_amount` dan status invoice.
  7. Komit transaksi.
- **Rekomendasi Arsitek:** Pendekatan penguncian dua sisi (*two-sided pessimistic row locking*) ini terbukti sukses pada pengujian konkurensi P7.8 di PostgreSQL 16.11.

---

### TD-02: Algoritma Pencocokan Transaksi Bank ke Tagihan (Bank Matching Algorithm)
- **Kategori:** Automation vs Human Review
- **Status:** `PROPOSED`
- **Pertanyaan:** Kapan sistem diizinkan mencocokkan pembayaran bank secara otomatis ke invoice tanpa campur tangan manusia?
- **Tingkat Pencocokan:**
  - *Tingkat 1 (Exact Match):* Berita transfer mengandung nomor invoice persis (misal `"INV/LPM/1/2026/03/00012"`) DAN nominal transfer sama persis dengan `outstanding_amount` invoice tersebut DAN rekening pengirim terdaftar sebagai alias sah madrasah. → **ELIGIBLE AUTO-ALLOCATION.**
  - *Tingkat 2 (Ambiguous Match):* Nominal sama, namun nomor invoice tidak dicantumkan, padahal madrasah memiliki 2 invoice yang nilainya sama. → **BLOCKED FROM AUTO-ALLOCATION (Masuk Antrean Human Review).**
  - *Tingkat 3 (Unmatched):* Tidak ditemukan invoice atau nama madrasah tidak dikenal. → **ROUTED TO UNAPPLIED CASH QUEUE.**
- **Safe Default:** Anti-Guessing Guarantee (Prinsip Anti-Menebak). Jika ada keraguan, wajib diarahkan ke antrean peninjauan manusia (*Human Allocation Queue*).

---

## 6. SECURITY & GOVERNANCE DECISIONS (KEAMANAN & TATA KELOLA)

### SD-01: Matriks Pemisahan Tugas Pembuatan & Persetujuan Tagihan (Segregation of Duties)
- **Kategori:** Internal Fraud Prevention
- **Status:** `PROPOSED`
- **Pertanyaan:** Apakah staf yang membuat invoice draf (*Maker*) boleh menyetujui (*Checker/Approver*) invoice tersebut?
- **Keputusan:** **TIDAK BOLEH.** Mengikuti Invarian DEC-002 Phase 7:
  - Pembuat invoice (`created_by`) dilarang keras menyetujui dan mem-posting tagihannya sendiri.
  - Percobaan approval mandiri wajib memicu `SegregationOfDutiesException`.

---

### SD-02: Pembatasan Tenant (Strict Multi-Tenant Enforcement)
- **Kategori:** Tenant Isolation
- **Status:** `PROPOSED`
- **Pertanyaan:** Bagaimana memastikan tidak ada kebocoran alokasi pembayaran madrasah di Organisasi A ke invoice di Organisasi B?
- **Keputusan:** Setiap query dan relasi (`Invoice`, `Receivable`, `Allocation`, `Ledger`, `Journal`) wajib memvalidasi `organization_id`. Setiap ketidakcocokan tenant wajib memicu `CrossTenantViolationException` seketika.

---

## 7. OPERATIONAL DECISIONS (KEPUTUSAN OPERASIONAL)

### OD-01: Masa Tenggang (Grace Period) Sebelum Berstatus Tunggakan
- **Kategori:** Operational Policy
- **Status:** `NEEDS BUSINESS DECISION`
- **Pertanyaan:** Apakah status `OVERDUE` aktif tepat pada H+1 setelah tanggal jatuh tempo (`due_date`), ataukah diberikan masa tenggang toleransi (misal 3 hari kerja)?
- **Safe Default:** H+1 setelah jatuh tempo pukul 00:00:00 WIB, status otomatis ditandai `OVERDUE` oleh cron scheduler harian, namun tanpa sanksi denda.

---

## 8. SUMMARY MATRIX OF OPEN DECISIONS

| ID | Judul Keputusan | Area | Tingkat Kepentingan | Rekomendasi Pilihan | Status / Otoritas Pemutus |
| :--- | :--- | :--- | :---: | :--- | :--- |
| **BD-01** | Sentralisasi vs Desentralisasi Billing | Bisnis | TINGGI | Sentralisasi Penuh oleh Cabang | **DISETUJUI PO (25 Nov 2026)** |
| **BD-02** | Lingkup Siswa vs Agregat Madrasah | Bisnis | KRITIS | Agregat Lembaga/Madrasah Saja | Project Owner |
| **BD-03** | Kebijakan Denda/Bunga Keterlambatan | Bisnis | TINGGI | Nol Denda / Bebas Riba | Dewan Syariah / PO |
| **AD-01** | Full Accrual vs Cash-Basis Subledger | Akuntansi | KRITIS | Model A (Full Accrual Terkondisi) | **DISETUJUI PO (25 Nov 2026)** |
| **AD-02** | Kebijakan Pemutihan Piutang (Write-off) | Akuntansi | TINGGI | Otorisasi Pleno Cabang + Reversal/Beban | Ketua Cabang / PO |
| **AD-03** | Perlakuan Kelebihan Pembayaran | Akuntansi | TINGGI | Masuk Akun 2200 Unapplied Cash | Komite Akuntansi |
| **DD-01** | Append-Only Subledger vs Column Update | Domain | SEDANG | Append-Only Event Subledger | Principal Architect |
| **DD-02** | Format Nomor Tagihan Kanonikal | Domain | SEDANG | Standardized Prefix Format | Tim Pengembang |
| **TD-01** | Penguncian Konkurensi Alokasi | Teknis | TINGGI | Two-Sided Row Locking PostgreSQL | Principal Architect |
| **TD-02** | Algoritma Matching Otomatis Bank | Teknis | KRITIS | Anti-Guessing Guarantee | Tim Pengembang |
| **SD-01** | Segregation of Duties pada Tagihan | Keamanan | TINGGI | Maker != Checker (Wajib) | Auditor Keuangan |
| **SD-02** | Isolasi Multi-Tenant Total | Keamanan | KRITIS | Fail-Closed Cross Tenant Check | Principal Architect |
| **OD-01** | Masa Tenggang Overdue | Operasional| RENDAH | H+1 Jam 00:00 Tanpa Denda | Pengurus Cabang |

---
*Dokumen Keputusan Terbuka ini mengikat perencanaan arsitektur Phase 8 dan akan diperbarui setiap kali Project Owner atau Komite Akuntansi menerbitkan ketetapan resmi.*
