# OPEN DECISIONS (KEPUTUSAN YANG BELUM FINAL)

Berdasarkan analisis spesifikasi Rev.3, dokumen ini mendaftar keputusan strategis, asumsi, dan ambiguitas yang TIDAK BOLEH ditebak oleh developer (agentic AI maupun manusia). Harus ada ketetapan resmi dari *Accounting Owner* sebelum fitur terkait dirilis ke production.

Selama masa pengembangan, sistem menggunakan *Safe Default* yang tertera.

---

### D1. Basis Pelaporan (Reporting Basis)
- **Konteks:** Sistem dibangun dengan pola *Bank-Statement-Centric*, namun laporan yang dihasilkan (Neraca, Jurnal, dsb) perlu didefinisikan secara resmi apakah ini basis murni kas (Cash Basis), basis akrual penuh, atau hybrid.
- **Dampak:** Mempengaruhi kapan Pendapatan diakui, terutama jika ada pendapatan non-tunai.
- **Safe Default:** Cash-basis (pendapatan diakui saat bank IN), namun piutang tetap ditrack via buku pembantu.

### D2. Definisi Resmi Akun 21xx dan 22xx
- **Konteks:** Workbook menggunakan akun 21xx/22xx dengan label "Alokasi" (misal: "Alokasi Ops Modul").
- **Ambiguitas:** Apakah ini liabilitas murni, deferred revenue, atau sekadar *restricted fund bucket* untuk manajemen?
- **Dampak:** Jika dipetakan salah, Neraca (Balance Sheet) tidak akan seimbang atau ekuitas akan under/over-stated.
- **Safe Default:** Dianggap sebagai *Fund Liability Bucket* yang mengurangi P&L secara khusus saat Realization, bukan Expense langsung.

### D3. Mapping Kanonikal untuk Legacy Code (Khusus 5000 & 2500)
- **Konteks:** Akun `5000` (Buku Ramadhan 1447 H) memiliki sejarah transaksi yang *mixed* (campur aduk antara pendapatan dan beban operasional). Akun `2500` juga ambigu penggunaannya.
- **Ambiguitas:** Tidak mungkin di-post secara otomatis sebelum jelas ini akun Pendapatan atau Beban.
- **Safe Default:** Ditandai dengan *flag* `LEGACY_MIXED`. Transaksi yang memetakan ke akun ini harus ditinjau manual (Manual Review) sebelum diposting.

### D4. Pengakuan Revenue vs Penyelesaian Piutang (AR Settlement)
- **Konteks:** Ketika ada uang masuk (Bank IN).
- **Ambiguitas:** Kapan kita otomatis membuat jurnal Dr Bank / Cr Revenue vs Dr Bank / Cr Piutang?
- **Safe Default:** Jika ada kecocokan referensi invoice atau counterparty memiliki piutang *outstanding*, dahulukan potong piutang (AR). Jika tidak ada, masuk ke Antrean Klasifikasi (UNCLASSIFIED) agar manusia memilih, kecuali ada rule spesifik Direct Income.

### D5. Kebijakan Overpayment (Pembayaran Piutang Berlebih)
- **Konteks:** Seseorang membayar Rp 1.000.000 untuk tagihan Rp 800.000.
- **Ambiguitas:** Apakah sisa Rp 200.000 diubah menjadi saldo kredit pelanggan, diubah menjadi sumbangan (revenue), atau ditolak (block)?
- **Safe Default:** **BLOCK** alokasi melebihi jumlah outstanding. Sisa dana harus menjadi status UNAPPLIED dan butuh jurnal manual.

### D6. Ambang Batas Materialitas (Materiality Threshold) untuk Adjustment
- **Konteks:** Perubahan atau koreksi jurnal (Reversal/Adjustment).
- **Ambiguitas:** Apakah koreksi kecil (misal di bawah Rp 10.000 karena selisih pembulatan admin) membutuhkan *Approval* dari tingkat atas?
- **Safe Default:** Seluruh jurnal adjustment membutuhkan role `APPROVER` tanpa mengenal batas nilai (Threshold = Rp 0).

### D7. Matrix Persetujuan Role (Role Approval Matrix)
- **Konteks:** `APPROVER` bertugas menyetujui jurnal, rekonsiliasi, dan penutupan periode.
- **Ambiguitas:** Apakah `ACCOUNTING_ADMIN` juga boleh melakukan *posting* jurnal sehari-hari, atau mutlak harus `APPROVER`?
- **Safe Default:** Pisahkan tugas (Segregation of Duties). `ACCOUNTING_OPERATOR` membuat draft, `APPROVER` mem-posting.

### D8. Kebijakan Retensi Backup & Target Pemulihan (RPO/RTO)
- **Konteks:** Sistem keuangan rentan terhadap kegagalan infrastruktur.
- **Ambiguitas:** Berapa lama data harus bisa dikembalikan maksimal mundur ke belakang (RPO) dan seberapa cepat sistem harus nyala (RTO)?
- **Safe Default:** Backup DB dijalankan harian, dengan retensi 30 hari lokal + remote S3.

### D9. Format Pelaporan Akhir (Final Golden Output)
- **Konteks:** Output akhir dari sistem ini harus bisa menggantikan Excel Juli 2026 *(menggantikan draft Maret 2026 yang belum fix)*.
- **Ambiguitas:** Apakah tata letak (layout) dan warna kolom PDF/Excel-export harus 100% sama (pixel-perfect) dengan workbook lama untuk diakui sah?
- **Safe Default:** Memastikan angka total (Totals) 100% sama dengan logika drill-down, namun desain visual tabel disesuaikan dengan template standar laporan aplikasi.

### D10. Klasifikasi Arus Kas (Cash-Flow Classification)
- **Konteks:** Laporan Arus Kas.
- **Ambiguitas:** Apakah formatnya memisahkan Operasi, Investasi, Pendanaan (Standar Akuntansi), atau persis seperti pengelompokkan manual di sheet `LAP. ARUS KAS` lama?
- **Safe Default:** Ikuti format Excel `LAP. ARUS KAS` (Custom Classification) menggunakan kategori transaksi yang telah ditetapkan.

### D11. Status Rekening 1101 (Kas Fisik) dan 1102 (BMT)
- **Konteks:** Di Neraca Awal ada saldo Kas (`1101`) `Rp68.985.967,00`, sedangkan mutasi bank bulan Juli 2026 berada di 3 rekening BRI dan transaksi kas harian dicatat pada sheet `JURNAL UMUM & REKAPITULASI`. (Rekening `1102` BMT bersaldo `0` pada Juli 2026.)
- **Ambiguitas:** Apakah 1101 dan 1102 akan di-import transaksinya setiap hari / bisa di-input manual di MVP?
- **Safe Default:** Anggap sebagai rekening saldo historis (*history-only*) di MVP. Pembuatan `BankAccount` baru untuk ini dinonaktifkan import-nya sampai ada instruksi.

### D12. Laporan "RINCIAN KAS RIIL"
- **Konteks:** Laporan ini di Excel memecah uang tunai di bank ke pos-pos peruntukan spesifik (misal Batik, Buku).
- **Ambiguitas:** Apakah ini akun akuntansi sejati (Restricted Cash) yang dijurnal secara terpisah, atau sekadar laporan manajerial dari perpotongan Fund Dimension vs Bank Dimension?
- **Safe Default:** Potongan Laporan Manajerial (Fund vs Bank). Uang tetap berada di 1 Ledger Account Bank, namun sistem query akan memilah berdasar dimensi `FundAllocation`.

---

## KEPUTUSAN TERKUNCI PHASE 20 (SIGN-OFF DEFAULT — 2026-12-26)

Berdasarkan persetujuan pemilik sistem terhadap *Supplemental Forensic Audit Juli 2026* dan *Implementation Plan Phase 20*, ketetapan berikut menjadi pedoman kanonik aplikasi:

1. **Basis Entitas Non-Profit ISAK 35:** LP Ma'arif NU PCNU Cilacap adalah entitas yayasan nonlaba (bukan perusahaan komersial). Laporan Aktivitas Yayasan menyajikan **Pendapatan**, **Beban**, **Surplus/(Defisit)**, dan **Aset Neto (`3100`/`3200`)** sebagai laporan resmi #13 (`activity-statement`).
2. **Standar Cut-Off 1 Juli 2026 (`CONF-01`, `CONF-02`, `CONF-13`, `D-P13-01`):** Seluruh saldo awal aset & liabilitas berbukti per `2026-07-01` dikunci sesuai bukti primer, dan selisih historis pra-Juli maupun plug Juni bermuara bersih ke `3100 Aset Neto Awal Tanpa Pembatasan`.
3. **Pedoman Resmi `RINCIAN KAS RIIL` (`Blok Merah Muda $I$1:$O$88`):** Hanya Blok Merah Muda (`Print_Area = 'RINCIAN KAS RIIL '!$I$1:$O$88`) yang menjadi laporan resmi; blok kiri & kanan adalah kertas kerja staf. `Save Kelud (Rp 10.068.500,00)` dikonsolidasikan di dalam `Percetakan Kelud Jaya (Rp 72.697.170,00)`.
4. **Pemisahan Aset Kas vs Kasbon (`CONF-03`, `D-P13-05`):** Dibuka COA **`1220 Piutang Karyawan / Kasbon`** (`Rp 14.150.000,00` direklasifikasi dari `1110` pada `2026-07-31`) dan diakui penyesuaian opname kas fisik historis (`+Rp 6.848.083,00` pada `1110` <-> `3100`) sehingga `1110 = Rp 89.544.000,00` dan `1220 = Rp 14.150.000,00` (`total = Rp 103.694.000,00`).
5. **Pengesahan Subledger `1314` & `1315/2217` (`CONF-04`, `CONF-14`, `CONF-16`, `D-P13-03`):** Opening AR `1314` disesuaikan ke **`Rp 170.271.020,00`** (`+Rp 14.760.500,00`). Carve-out sintetis `FND-2217-LKS2-25 = Rp 9.000.000,00` dihapus/diganti dengan Opening AR `1315 = Rp 11.108.500,00`, resolusi `4` penerimaan Juli `Rp 2.996.500,00` dari `2200` ke `1210`, top-up `2217` ke **`Rp 18.123.300,00`** (basis `N97`), dan pemulihan `FND-HIST-BRIVA` `+Rp 9.000.000,00`.
6. **Reklasifikasi SAKOMA, SK Guru 50/50, Masjid MANUJER, `4116` Buku, & `2200` (`CONF-05`, `CONF-06`, `CONF-10`, `CONF-11`):**
   - `4126 DP Banner SAKOMA (Rp 3.000.000,00)` dikeluarkan dari `5120` dan direalisasikan via `FND-SAKOMA` (`2150`).
   - `4103 SK Guru (Rp 45.100.000,00)` dibagi 50/50: `Rp 22.550.000,00` Pendapatan `4110` dan `Rp 22.550.000,00` Dana Program `FND-2221-SK-26` (`2150`).
   - `ABAS ROSADI` Masjid MANUJER (`Rp 25.000.000,00`) dikeluarkan dari `5100` Beban Operasional Kantor.
   - `Faozan Pelunasan Buku (Rp 30.000.000,00)` dipindahkan dari `4300` ke `4120`; `3110` Batik (`Rp 20.000.000,00`) menggunakan metode periodik di `5400`.
   - Overpayment (`Rp 51.000,00`) & Refund (`Rp 100.000,00`) dialirkan ke `2200 Unapplied Cash / Titipan`.
7. **Standar Nomor Rekening Resmi BRI 15-Digit (`CONF-17`):** Giro 308 = `010601003863308`, Giro 304 = `010601002332304`, Tabungan 538 = `010601006013538`.
8. **Kebijakan Alokasi (`OBR-ALOK-01..09`):** Diimplementasikan melalui `AllocationPolicyEngine` berversi per tahun ajaran (`Model A–E`, *Dual-Layer*, *Supplier Advance Allowed* untuk Percetakan vs *Full-Settlement Gate* untuk penerima internal).
9. **Pengecualian Permanen (`R14/L3`):** **`RINCIAN MAKMUR`** tetap dikecualikan secara mutlak di seluruh skema, parser, seeder, API, dan laporan.
