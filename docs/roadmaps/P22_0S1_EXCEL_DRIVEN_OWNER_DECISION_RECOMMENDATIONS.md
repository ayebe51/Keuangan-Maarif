# P22.0-S1 — EXCEL-DRIVEN OWNER DECISION ANALYSIS & RECOMMENDATIONS

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif` (`main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309`)  
**Stage:** `P22.0-S1` — Excel-Driven Owner Decision Analysis  
**Mode:** `STRICT READ-ONLY — SOURCE EVIDENCE ANALYSIS ONLY`  
**Primary Evidence:** `17` Workbook `.xlsx` Asli di `Sumber/` + `JULI_2026_GOLDEN.xlsx` (`18` Workbooks, `149` Sheets, `31.392` Formula, `192` Error Cells)  
**Decision Status Notice:** **Seluruh isi dokumen ini adalah `RECOMMENDATION ONLY — NOT AN OWNER APPROVAL`**. `0/18` keputusan disahkan; hak persetujuan mutlak berada pada **Product Owner (17 item)** dan **Accounting Owner (1 item: `DEC-P22-006`)**.  
**Target File:** [`docs/roadmaps/P22_0S1_EXCEL_DRIVEN_OWNER_DECISION_RECOMMENDATIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S1_EXCEL_DRIVEN_OWNER_DECISION_RECOMMENDATIONS.md)

---

## 1. Executive Summary

Analisis `P22.0-S1` ini membedah langsung seluruh workbook Excel operasional asli LP Ma'arif NU PCNU Cilacap (`17` file `.xlsx` di [`Sumber/`](file:///d:/apss-source/Keuangan%20maarif/Sumber/) serta fixture turunan [`JULI_2026_GOLDEN.xlsx`](file:///d:/apss-source/Keuangan%20maarif/backend/database/fixtures/JULI_2026_GOLDEN.xlsx)) melalui inspeksi struktur OOXML (`sharedStrings`, formula `<f>`, cached values `<v>`, visibilitas sheet/kolom, dan sel error) untuk memberi dasar rasional bagi **Product Owner (`17` keputusan)** dan **Accounting Owner (`1` keputusan `DEC-P22-006`)** sebelum `P22.1`–`P22.4` disahkan.

Tujuh temuan utama berbasis bukti Excel yang mengubah arah rekomendasi:

1. **Identitas Madrasah Tanpa NPSN/NSM (`0` Kemunculan) namun Variasi Penulisan Ekstrem (`506` Varian String):** Penelusuran penuh pada `17` workbook sumber membuktikan **`npsn = 0` hits dan `nsm = 0` hits** di seluruh sheet, sedangkan kata **`BRIVA` (`369` hits)** hanya muncul sebagai teks metode bayar atau catatan SOP ([`10. PIUTANG 2025-2026.xlsx > PAS ASAS MI 2025-2026 > K8`](file:///d:/apss-source/Keuangan%20maarif/Sumber/10.%20PIUTANG%202025-2026.xlsx)) — bukan kolom profil master. Di sisi lain, inkonsistensi ketikan antar-file menciptakan **`506` varian nama sekolah** (`486` klaster setelah normalisasi tanda kutip/`nu`/angka nol), antara lain `126` pasangan dengan variasi apostrof/spasi/kapitalisasi (`MTs Al Ikhsan Wanareja` 4 ejaan, `MI Ma'arif NU 02 Widarapayung Kulon` 4 ejaan). Ini memvalidasi urgensi **`DEC-P22-002 = Option A` (workflow atomik + alias + duplicate warning)** dan **`DEC-W1-02 = DEFERRED BY OWNER`** (menunda kolom wajib `NPSN/NSM` keluar dari `P22.1`).
2. **Kehadiran Resmi Jenjang `RA` & Sekolah Umum (`SD/SMP/SMA/SMK`):** [`Pemb. SK 2026.xlsx > RA`](file:///d:/apss-source/Keuangan%20maarif/Sumber/Pemb.%20SK%202026.xlsx) memuat `122` baris madrasah RA (`90` unik) dengan tarif SK Guru `Rp 25.000` (separuh tarif MI/MTs/MA `Rp 50.000`), sementara `SMP`/`SMK`/`SMA` tampil rutin di `LKS Ke-NU-an`, `MOPDIK`, dan `SAKOMA`. Beruntung [`SchoolLevel.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/SchoolLevel.php) sudah menyediakan enum `RA..SMK`.
3. **Empat Model Pembentukan Harga & Tiga Pola Pembagian Hasil Berbeda:** Excel menggunakan sedikitnya 4 pola harga: (a) *per siswa + grade band I–III vs IV–VI + pengecualian mapel* (`Modul MI S1/S2`, `Naskah PAS/PAT MI`), (b) *per eksemplar* (`LKS MTs`, `Buku Ramadhan`, `Buku Ke-NU-an`), (c) *per dokumen SK* (`Pemb. SK`), dan (d) *flat per madrasah* (`Seni & PJOK Rp 1.610.000`, `SAKOMA Rp 175.000`) plus *margin dagang* (`MOPDIK` beli PW `Rp 7.990.000` vs jual `Rp 9.576.000` + ongkir `Rp 1.000.000`). Selain itu ditemukan **Struktur Dua Lapis (Layer 1 vs Layer 2)** eksplisit di `HARGA MODUL` (`A30:A31`: *"HANYA BERI TAHU YG HIJAU SAJA"*), di mana komponen `"Cetak Modul"` (`Rp 40.000/46.000`) ternyata berisi 9 sub-alokasi internal dan `Save` tersembunyi.
4. **Diskon Cetak Percetakan 30% vs Harga Riil Lapangan (Temuan Kritis `DEC-P22-006`):** Pada `10. PIUTANG 2025-2026.xlsx` (`PAS ASAS`, `PAT&UM kls 6`, `PAT kls 1-5`), komponen Cetak dibudgetkan `100%` dalam tarif tagihan ke madrasah, namun tagihan percetakan mendapat potongan `30%` sehingga hanya `70%` yang dibayarkan ke rekening percetakan (`Z282:Z283`, `J257:J258`, `X244:X245`). Pola serupa muncul di `Modul S1`: BUMNU ditagihkan `Rp 19.000`/siswa di build-up (`HARGA MODUL S1!B18`) + `Save Rp 1.500`, sementara riil kontrak lapangan `Rp 17.000`/siswa (`Modul S1!AI191`). Pemisahan margin tersembunyi & liabilitas vendor ini sangat sensitif terhadap COA `4xxx` vs `21xx`.
5. **Keterkaitan Multi-Tahun & Gate `TITIP`:** Tahun Pelajaran (`Modul S1 2026/2027`) tetap menerima pelunasan hingga Desember 2026 (`ALOKASI!A8=46722` [typo serial] & transaksi `2026-12`), sementara pencairan alokasi dalam [`2026.xlsx`](file:///d:/apss-source/Keuangan%20maarif/Sumber/2026.xlsx) (`82` sheet) dan [`ALOKASI`](file:///d:/apss-source/Keuangan%20maarif/Sumber/1.%20PIUTANG%20MODUL%20MTs%20Semester%201%202026-2027.xlsx) hanya melepaskan hak penerima (`Kamad`, `FK2MI`, `Pengawas`) setelah piutang berstatus `LUNAS`/`sudah` dan menahan cicilan berjalan pada kolom **`TITIP`**. Ini menguatkan `DEC-P22-001 = Option A` (menutup TA tidak memblokir pelunasan) dan `DEC-P22-006 = Option A` (revenue `4xxx` saat terbit, pelepasan entitlement lewat `AllocationPolicyEngine` setelah Full Settlement).
6. **Inkonsistensi Antar-Sheet & Error Formula Masif (`192` `#REF!`/`#VALUE!`):** LKS Ke-NU-an S2 menyimpan 3 angka berbeda antar-sheet dalam 1 file (`5.436 eks / Rp 24.462.000` vs `5.250 eks / Rp 23.625.000` vs `5.038 eks / Rp 32.747.000`), sementara LKS S1 masih menagih 2 madrasah yang berstatus `"tidak pesan"` (`621 eks`). Sheet `JURNAL UMUM & REKAPITULASI` pada `6. JUNI` & `7. JULI 2026` memuat masing-masing `92` error `#REF!` akibat tautan eksternal terputus. Hal ini membuktikan risiko tinggi penagihan Excel manual dan urgensi **`DEC-P22-008 = Option B`** serta **`DEC-W1-07 = Option A`**.
7. **Status Kesiapan Keputusan (`18` Item):** Rekomendasi dirumuskan pada **Section 10** (`17` PO + `1` AO). Untuk **`P22.1`**, ke-`7` keputusan PO memiliki bukti Excel `HIGH`/`MEDIUM` dan dapat segera diputuskan PO; untuk **`P22.2`–`P22.4`**, `DEC-P22-006` (**Accounting Owner**) memerlukan konfirmasi kebijakan resmi atas **`SWL_ASAS -> 2120`**, komponen `Save`/`30% diskon`, dan `ALOKASI SK 2026` sebelum produk non-komersial dibuka di katalog.

---

## 2. Scope, Guardrails & Strict Read-Only Compliance

Verifikasi kepatuhan penuh terhadap guardrail `P22.0-S1`:
- **Ruang Lingkup:** Analisis forensik seluruh Excel di `Sumber/` dan `JULI_2026_GOLDEN.xlsx` serta pembandingan dengan dokumen [`P22_0S`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S_PRODUCT_OWNER_ACCOUNTING_OWNER_DECISION_SIGN_OFF.md), [`P22_0R1`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R1_FINAL_GOVERNANCE_CONSISTENCY_CORRECTION.md), [`P22_0R`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md), [`OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md), serta kode sumber terkait (`BillingType`, `SchoolLevel`, `SchoolProfile`, `TariffVersion`, `AcademicYearService`, `TuitionBillingBatchService`, `AllocationPolicyService`, `InvoiceService`, `PaymentAllocationEngine`, `CreditBalanceService`).
- **Strict Read-Only:** Tidak ada pengubahan file `.xlsx`, tidak ada pengubahan source code PHP/Vue/TS, test, seeder, atau migration (`73` migrasi tetap), tidak ada koneksi/mutasi ke database (`maarif_keuangan`, `maarif_keuangan_test`, atau scratch PG), dan tidak ada pengubahan pada `P22.0` s.d. `P22.0-S`, `OPEN_DECISIONS.md`, ataupun `PHASE_21_FINAL_SIGN_OFF_REPORT.md`.
- **Single New Deliverable:** Hanya satu file repository baru yang dibuat yaitu dokumen ini (`docs/roadmaps/P22_0S1_EXCEL_DRIVEN_OWNER_DECISION_RECOMMENDATIONS.md`). Skrip inspeksi OOXML hanya disimpan di folder scratch conversation di luar source tree repository.

---

## 3. Inventaris Lengkap File Excel Sumber & Klasifikasi

Seluruh **`17` file `.xlsx` asli** di `Sumber/` + **`1` file fixture turunan** (`JULI_2026_GOLDEN.xlsx`) telah dipindai langsung (`18` workbooks, `149` sheets, `31.392` formula, `0` formula dengan cached value kosong, `192` error cells `#REF!`/`#VALUE!`, `0` hidden sheets, `46` hidden columns). Tercatat pula `6` file PDF turunan Juni/Juli 2026 di `Sumber/` sebagai pelengkap non-xlsx.

| No. | Workbook | Klasifikasi | Sheets | Formulas | Error Cells | Catatan Forensik OOXML Utama |
|---:|---|---|---:|---:|---:|---|
| 1 | `1. PIUTANG MODUL MTs Semester 1 2026-2027.xlsx` | Subledger Piutang & Alokasi LKS MTs *(misnamed Modul)* | 3 | 267 | 0 | `MA'ARIF!A1`: *"Rekap LKS MTs Semester 1..."*; 11 MTs; `TITIP` di `ALOKASI!J2`; price build-up `Sheet2` (`6.900`/`7.400`). |
| 2 | `10. PIUTANG 2025-2026.xlsx` | Subledger Naskah Tes & Master Siswa MI | 6 | 8.929 | 4 | `PAS ASAS MI!X56,Y56,AI56,AJ56 = #VALUE!`; 141 MI di `Maarif` (`23.699` siswa); multi-year policy matrix; diskon cetak `30%`. |
| 3 | `12. PIUTANG MODUL SEMESTER 2 2025-2026.xlsx` | Subledger Modul MI S2 25/26 | 4 | 5.121 | 0 | `138` MI; Layer 1 vs Layer 2 `HARGA MODUL!A30:A31`; pengurang `-8k/-10k/-14k`; BUMNU/Duta Aksara/Manajemen carryovers. |
| 4 | `13. PIUTANG MODUL SEMESTER 1 2026-2027.xlsx` | Subledger Modul MI S1 26/27 | 3 | 4.757 | 0 | `140` MI; tambah `Buku Jurnal` (`Rp 4.000` di modul / `Rp 7.000` terpisah); custom order *ke-NU-an saja* `R21`; serial typo `A8=46722`; `3` named ranges. |
| 5 | `2. PIUTANG BUKU RAMADHAN 2026 ( 1447 H ).xlsx` | Subledger & Alokasi Lintas Jenjang | 1 | 1.099 | 0 | `97` MI+MTs/SMP (`13.850 eks`, `Rp 55.400.000`); tarif `Rp 4.000`/eks; saldo pool alokasi negatif (`N182=-420.000`, `O182=-230.000`). |
| 6 | `2. PIUTANG LKS KE NUAN SEMESTER 2 2025-2026.xlsx` | Subledger LKS Ke-NU-an MTs S2 | 4 | 510 | 0 | `84` merged cells pada `page 1`; **3 angka total divergen** antar sheet (`page 1` vs `DUTA AKSARA` vs `TAGIHAN`); `H24="tidak ambil' tidak dikirim"`. |
| 7 | `2. REKAP SETORAN KONTRIBUSI KE PCNU.xlsx` | Rekap Kontribusi Kelembagaan ke PCNU | 1 | 7 | 0 | `2025`: `Rp 75.000.000` (`11` setor ke rekening pribadi/cash/Bank Jateng); `2026`: `Rp 78.000.000` (`6,5jt x 12` + `PD PKPNU` `40jt`). |
| 8 | `2026.xlsx` | Register Pencairan Harian per Kecamatan/Penerima | 82 | 1.417 | 1 | `01,07,2026 GLEMPANG!F18 = #REF!`; `104` penanda `"sudah"` & `5` `"lunas"` lintas Jan–Des 2026; menggabung multi-produk dalam 1 slip. |
| 9 | `3. PIUTANG BUKU Ke Nuan 2026.xlsx` | Subledger Buku Cetak Ke-NU-an MI/MTs/MA | 4 | 497 | 1 | `MI!A102 = #REF!` (10 `#REF!` dalam rumus jumlah sekolah); header `MA!G7:I7` salah tulis `VII/VIII/IX` padahal kelas `X/XI/XII`. |
| 10 | `3. PIUTANG LKS KE NUAN SEMESTER 1 2026-2027.xlsx` | Subledger LKS Ke-NU-an MTs S1 | 2 | 401 | 2 | `MA'ARIF!B50` & `TAGIHAN!B50 = #REF!`; 2 MTs bertanda `"tidak pesan"` (`621 eks`) masih terhitung di `TAGIHAN!K49` (`Rp 33.267.000`). |
| 11 | `6. JUNI 2026.xlsx` | Buku Besar & Laporan Bulanan Juni 2026 | 9 | 2.875 | 92 | `46` hidden cols pada `JU & REKAPITULASI`; `92` `#REF!` di `JU!U6:V51` (`8` externalLinks); sheet `RINCIAN MAKMUR` *(permanently out-of-scope R14/L3)*. |
| 12 | `7. JULI 2026.xlsx` | Buku Besar & Laporan Bulanan Juli 2026 | 9 | 2.793 | 92 | Struktur identik `6. JUNI`; `46` hidden cols; `92` `#REF!` di `JU!U6:V51` (`6` externalLinks); plug Neraca `E63` `-1.799.549` & `E64` `+9.842.000`. |
| 13 | `PIUTANG SENI DAN PJOK 2026.xlsx` | Subledger Modul Seni & PJOK (Tiga Serangkai) | 1 | 590 | 0 | `136` MI; tarif **flat per madrasah `Rp 1.610.000`**; alokasi gross `%` (`15%/15%/10%/60%`). |
| 14 | `Pemb. SK 2026.xlsx` | Subledger Penerbitan SK Guru 4 Jenjang | 5 | 1.719 | 0 | Mencakup **`RA` (`122` baris, `Rp 25.000`)**, `MI/MTs/MA` (`Rp 50.000`); header `MI!H2/J2` tertukar vs `MTs/MA/RA`; `REKAP!B4:B7` serial 2024. |
| 15 | `REKAP PEKERJAAN.xlsx` | Dokumen SOP Staf & Katalog Operasional | 2 | 0 | 0 | Sumber utama inventaris SOP harian, jumlah sekolah binaan, Batik (`Rp 1jt/gulung`), Legalisir (`1rb`), Revisi SK (`10rb`), SK Kepala (`50k/100k`), Surat Edaran WA bulanan. |
| 16 | `SAKOMA 2026.xlsx` | Buku Kas Kegiatan & Tagihan Bendera/Banner | 3 | 80 | 0 | `186` lembaga MI/MTs/MA/SMK/panitia; flat `Rp 175.000` (`Percetakan 105k + Kas PC 70k`); kas SAKOMA + cicilan banner `Rp 19.845.000` (+susulan `480k`). |
| 17 | `Tagihan Mopdik 2026.xlsx` | Subledger Majalah MOPDIK & Template Faktur | 2 | 30 | 0 | `18` MTs/SMP/SMK (`798 eks @ Rp 12.000 = Rp 9.576.000`); margin dagang (`beli PW 7,99jt + ongkir 1jt = laba bersih 586rb`); ada sheet `FAKTUR PENGIRIMAN`. |
| 18 | `backend/database/fixtures/JULI_2026_GOLDEN.xlsx` *(Derived)* | Fixture Pengujian Aplikasi Juli 2026 | 8 | 300 | 0 | Fixture referensi untuk test akuntansi Juli 2026; mengecualikan sheet `RINCIAN MAKMUR` (`8` sheets vs `9` di `7. JULI 2026.xlsx`). |

---

## 4. Ringkasan Temuan Operasional Excel

### 4.1 Audit Kualitas Formula & Nilai (OOXML Forensic Audit)

| Temuan Kualitas | Bukti `[Workbook] > [Sheet] > [Cell/Range]` | Dampak terhadap Keputusan Wave 1 |
|---|---|---|
| **Formula rusak `#REF!` & `#VALUE!`** (`192` sel) | [`6. JUNI 2026.xlsx > JURNAL UMUM & REKAPITULASI > U6:V51`](file:///d:/apss-source/Keuangan%20maarif/Sumber/6.%20JUNI%202026.xlsx) (`92` `#REF!` dari `SUMIF(#REF!,T6,#REF!)`); `7. JULI 2026.xlsx > JU > U6:V51` (`92` `#REF!`); `10. PIUTANG > PAS ASAS MI > X56,Y56,AI56,AJ56` (`4` `#VALUE!`); `3. BUKU Ke Nuan > MI > A102` (`#REF!`); `3. LKS S1 > MA'ARIF & TAGIHAN > B50` (`2` `#REF!`); `2026.xlsx > 01,07,2026 GLEMPANG > F18` (`#REF!`). | Rekapitulasi manual Excel tidak andal menjaga integritas referensi antar-file (`DEC-P22-008`). |
| **Divergensi angka antar-sheet dalam 1 workbook** | `2. PIUTANG LKS KE NUAN S2 25-26.xlsx`: `page 1!G47,I47` = `5.436 eks / Rp 24.462.000` (@`4.500`), `DUTA AKSARA!G46,H46` = `5.250 eks / Rp 23.625.000`, `MA'ARIF!H24` mencoret `211 eks` (*"tidak ambil"*), `TAGIHAN!G45,H45` = `5.038 eks / Rp 32.747.000` (@`6.500`). Pada `3. PIUTANG LKS S1 26-27.xlsx`, `MA'ARIF!H15:H16` menolak `170 + 451 = 621 eks` (*"tidak pesan"*), namun `TAGIHAN!K49` tetap menagih `5.118 eks / Rp 33.267.000`. | Satu sumber kebenaran order & invoice harus menggantikan copy-paste antar-sheet (`DEC-W1-07`, `DEC-P22-008`). |
| **Typo tanggal serial & label header** | `13. PIUTANG MODUL S1!ALOKASI!A8 = 46722` (`2027-12-01` alih-alih `46357`/`2026-12-01`); `Pemb. SK!REKAP!B4:B7 = 45474..45566` (`2024-07-01..2024-10-01` tertinggal dari template 2024 untuk data Juli 2026); `3. BUKU Ke Nuan!MA!G7:I7` menulis `kelas VII/VIII/IX` untuk kolom kelas `X/XI/XII`; `Pemb. SK!MI!H2,J2` tertukar label `OPS. PENGURUS ADMINISTRASI` vs `OPS. CETAK SEKRETARIAT`. | Aplikasi harus mengunci tahun ajaran (`DEC-W1-01`), master produk/tarif (`DEC-P22-004`), & metadata header secara terstruktur. |
| **Plug/koreksi manual pada Neraca** | `7. JULI 2026.xlsx > NERACA AKHIR BULAN!E63` (`...-1799549`), `E64` (`...+9842000`), `NERACA AWAL!B64` (`...+33724428+6063500-1201800` penyesuaian lebih bayar Banjareja). | Mengonfirmasi pentingnya jalur adjustment/overpayment formal di `InvoiceService` & `CreditBalanceService`. |

### 4.2 Product Inventory & Klasifikasi Operasional

Tercatat **12 produk/layanan berpenghasilan aktual** di Excel sumber (plus `Batik Siswa`, `Batik Guru`, `Legalisir`, `Revisi SK`, `SK Kepala` pada SOP `REKAP PEKERJAAN.xlsx` dan `Buku P5` sebagai piutang historis):

| No. | Keluarga Produk / Layanan | Jenjang Sasaran | Satuan Tarif | Tarif Aktual Terverifikasi | Sumber Utama Excel |
|---:|---|---|---|---|---|
| 1 | **Modul MI S2 25/26** (`Lengkap`, `Umum`, `Agama`, *eksklusi*) | MI (`138`) | Per Siswa (`Grade-Band I–III / IV–VI`) | `Rp 56.500 / 62.500` (`Umum 46.000`, `Agama 48.000/54.000`, `-8rb / -10rb / -14rb`) | `12. MODUL S2!HARGA MODUL!B1:Q27` |
| 2 | **Modul MI S1 26/27** (`Lengkap`, `Umum`, `Agama`, `Hanya Ke-NU-an`, `Custom`) | MI (`140`) | Per Siswa (`Grade-Band I–III / IV–VI`) | `Rp 63.500 / 69.500` (`Umum 42.500`, `Agama 33.000/39.000`, `Ke-NU-an 13.000`, `Sultan Agung 43.000`) | `13. MODUL S1!HARGA MODUL S1!B1:C39`, `Modul S1!R21,R50` |
| 3 | **Buku Jurnal 7 Kebiasaan** | MI (`bagian dari Modul` atau *standalone*) | Per Siswa / Eksemplar | `Rp 4.000` (inside Modul S1) atau `Rp 7.000` (*standalone*) | `13. MODUL S1!HARGA MODUL S1!B23,B42:B47` |
| 4 | **Naskah Tes MI (`PAS/ASAS`, `PAT 1-5`, `PAT&UM Kls 6`)** | MI (`141`) | Per Siswa (`I–III`, `IV–V/VI`, `VI`) | `PAS 21.100/21.800`; `PAT 1-5 22.100/22.800`; `PAT&UM 6 23.500` (+ seri 22/23–24/25) | `10. PIUTANG 25-26!HARGA NASKAH TES` |
| 5 | **Naskah Tes MTs (`PTS`, `PAS`, `PAT`, `UM Ke-NU-an`)** | MTs / SMP | Per Siswa | `Rp 25.000 / 26.000 / 27.000`; `UM Ke-NU-an Rp 5.000` | `10. PIUTANG 25-26!HARGA NASKAH TES!A2:F30, S2:T8` |
| 6 | **LKS MTs (`Umum` vs `IPAS`)** | MTs (`11` di file S1) | Per Eksemplar / Mapel | `Umum Rp 6.900/eks`, `IPAS Rp 7.400/eks` | `1. MODUL MTs!Sheet2!B6:E12`, `MA'ARIF!O6:P6` |
| 7 | **LKS Ke-NU-an MTs** | MTs & SMP (`29`) | Per Eksemplar | `Rp 6.500/eks` (harga cetak dasar Duta Aksara `Rp 4.500/eks`) | `2. LKS S2` & `3. LKS S1!MA'ARIF!K5:O5` |
| 8 | **Buku Ramadhan 1447 H** | MI + MTs + SMP (`97`) | Per Eksemplar | `Rp 4.000/eks` (opsi bayar netto Kas+Perc `Rp 2.300`) | `2. BUKU RAMADHAN!MI!M7:S7, R127` |
| 9 | **Buku Cetak Ke-NU-an** | MI, MTs/SMP, MA/SMA/SMK | Per Eksemplar per Kelas | MI `IV:17k, V-VI:16k`; MTs `VII:17k, VIII:15,5k, IX:18,5k`; MA `X:20k, XI:22k, XII:20k` | `3. BUKU Ke Nuan!MI/MTs/MA` |
| 10 | **Modul Seni & PJOK (Tiga Serangkai)** | MI (`136`) | **Flat per Madrasah** | `Rp 1.610.000` / madrasah | `PIUTANG SENI DAN PJOK!C6, F7:I7` |
| 11 | **Bendera & Banner SAKOMA** | MI/MTs/MA/SMK (`186+`) | **Flat per Madrasah** | `Rp 175.000` / madrasah (`105rb Percetakan + 70rb Kas PC`) | `SAKOMA 2026!C10, F10:G10` |
| 12 | **Pembuatan SK Guru (+ SOP SK Kepala/Revisi/Legalisir)** | **RA**, MI, MTs, MA/SMK | Per Dokumen / Lembar | SK Guru `RA Rp 25.000`, `MI/MTs/MA Rp 50.000` *(SOP: SK Kepala `50k/100k`, Revisi `10k`, Legalisir `1k`)* | `Pemb. SK 2026`; `REKAP PEKERJAAN!B23:E28` |
| 13 | **Majalah MOPDIK (+ Buku Saku Free)** | MTs / SMP / SMK (`18`) | Per Eksemplar (Margin Dagang) | Jual `Rp 12.000/eks` (tagihan PW `Rp 7.990.000` + ongkir `Rp 1jt`) | `Tagihan Mopdik 2026!PESANAN & FAKTUR` |
| 14 | **Batik Siswa & Batik Guru** *(SOP `REKAP PEKERJAAN`)* | Semua Jenjang | Gulung / Meter | Batik Siswa `Rp 1.000.000/gulung` atau `Rp 40.000/m`; Batik Guru `Rp 50.000/m` *(beli PW)* | `REKAP PEKERJAAN!B11:F12, C31:C32` |

### 4.3 Price Build-Up & Strukturalisasi Harga (Layer 1 vs Layer 2)

Penemuan paling strategis dari `HARGA MODUL` (`12. MODUL S2` dan `13. MODUL S1`) adalah **arsitektur transparansi dua lapis**:
- **Layer 1 (Transparan ke Madrasah — *Hijau*):** Untuk Modul S1 `Rp 63.500` (I–III), madrasah hanya diberi tahu komponen Madrasah (`3.000`), Kamad (`6.000`), FK2MI (`3.500`), Pengawas (`1.500`), Ma'arif (`7.000`), Kegiatan Bidang (`500`), PORSEMA (`500`), KKM Kab (`1.500`) = `Rp 23.500`, ditambah satu baris agregat **`Cetak Modul = Rp 40.000`** (`HARGA MODUL S1!A30:A31`: *"JIKA ADA MADRASAH YANG TANYA RINCIAN BUAT APA SAJA, HANYA BERI TAHU YG HIJAU SAJA"*).
- **Layer 2 (Internal PC dalam `"Cetak Modul"`):** Nilai `Rp 40.000` (`46.000` untuk IV–VI) dipecah lagi menjadi Percetakan I Kelud (`19.000`, di mana harga kontrak riil ternyata `17.000`), `Save Percetakan I` (`1.500`), Percetakan Duta Aksara (`10.000`/`14.500`), `Fee Kas Ma'arif` (`1.500`/`3.000`), `Save Percetakan II` (`500`), `Percetakan Buku Jurnal` (`4.000`), `Ketua FK2MI` (`1.000`), `Manajemen` (`1.500`), dan `Bid. MI` (`1.000`).
- **Tarif Override & Pengecualian Mapel:** Pada Modul S2/S1 terdapat pengurang harga jika madrasah memesan tanpa B. Inggris & B. Jawa (`-8.000`: *"maarife aja dikurangi"* di `Q13`/`L13`), tanpa B. Inggris & Ke-NU-an (`-14.000` di `Q21`), atau pesanan khusus per madrasah seperti `MI Al-Kholidiyah Widarapayung Wetan` (*"Hanya ke NU-an"* `Rp 13.000` di `Modul S1!R21`) dan `MI Sultan Agung` (`Rp 43.000` di `Modul S1!R50`).

### 4.4 Grade Band, Unit Matrix & Madrasah Master / Duplicate Analysis

- **Kombinasi Satuan & Grade Band:** Satu engine tarif tunggal wajib memadukan `unit_measure` (`per_siswa`, `per_eksemplar`, `per_dokumen`, `flat_per_madrasah`) dan `grade_band` (`ALL`, `I_III`, `IV_VI`, `IV_V`, `VI`, `IV`, `V`, `VII`, `VIII`, `IX`, `X`, `XI`, `XII`) plus *override* per madrasah.
- **Kualitas Master Data Madrasah (`506` Varian vs `~255` Lembaga Aktif):**
  - `REKAP PEKERJAAN!A5:D8` mencatat populasi kerja: **85 RA/TK, 104–138 MI/SD, 22–26 MTs/SMP, 6 MA/SMA/SMK** (`217–255` lembaga binaan).
  - Namun audit terhadap seluruh `17` file Excel menemukan **`506` kunci lowercase unik** (`305 MI`, `90 RA`, `65 MTs`, `17 SMP`, `16 MA`, `10 SMK`, `3 SMA`) — setelah normalisasi spasi, apostrof `’`/`'`, angka nol `01`/`1`, dan kata `nu`, masih tersisa `486` klaster dan **`126` kata kunci dengan banyak variasi penulisan**, akibat pengetikan manual tiap koordinator (misal: `MTS AL IKHSAN WANAREJA` / `MTs AL Ikhsan  Wanareja` / `Mts Al Ikhsan Wanareja`; `MI Ma'arif NU 01 Panisihan` vs `MI Ma’arif Nu 01 Panisihan`).
  - **Identitas Resmi (`NPSN`/`NSM`/`BRIVA`):** Pencarian menyeluruh memastikan **`npsn = 0`, `nsm = 0`**; bahkan pada daftar induk siswa [`10. PIUTANG 2025-2026.xlsx > Maarif > A1:M144`](file:///d:/apss-source/Keuangan%20maarif/Sumber/10.%20PIUTANG%202025-2026.xlsx) hanya terdapat kolom Kecamatan, Nama MI, jumlah siswa kelas 1–6, Nama Kepala Sekolah, dan No. WA. `BRIVA` (`369` hits) tercantum sebagai metode pembayaran atau disebut SOP `TAGIHAN BRI SMART BILLING`.

### 4.5 Allocation Models, Settlement Timing (`TITIP`), Pemasok & Cicilan

| Aspek Bisnis | Bukti Terverifikasi dalam Excel | Implikasi ke Desain Aplikasi |
|---|---|---|
| **3 Model Pembagian Hasil** | (1) *Fixed per unit* (`Modul`, `Naskah`, `LKS MTs`, `LKS Ke-NU-an`, `Buku Ramadhan`); (2) *Persentase dari bruto* (`SK 50/10/10/15/15%`, `Seni PJOK 15/15/10/60%`, `SAKOMA 60/40%`, sub-alokasi `Bidmi 75%/25%`); (3) *Margin dagang bersih* (`MOPDIK` jual `12.000` - beli PW - ongkir). | `DEC-P22-004` & `AllocationPolicyService` sudah mencakup konsep fixed & %; *margin dagang* & *Layer 2* harus jelas batas akuntansinya (`DEC-P22-006`). |
| **Full-Settlement Gate & `TITIP`** | [`1. MODUL MTs > ALOKASI!J2:J5`](file:///d:/apss-source/Keuangan%20maarif/Sumber/1.%20PIUTANG%20MODUL%20MTs%20Semester%201%202026-2027.xlsx) memarkir `Rp 7.937.000` di `TITIP` hingga cicilan `Rp 3.000.300` lunas; [`10. PIUTANG > PAT 1-5!O191`](file:///d:/apss-source/Keuangan%20maarif/Sumber/10.%20PIUTANG%202025-2026.xlsx) (`TITIP`); `12. MODUL S2 > ALOKASI!U2,W2` (`Titip`). Pencairan Kecamatan [`2026.xlsx`](file:///d:/apss-source/Keuangan%20maarif/Sumber/2026.xlsx) (`82` sheet) memuat `104` tanda `"sudah"`/`"LUNAS"` sebelum dana ditransfer ke `Kamad`/`FK2MI`/`Pengawas`. | Selaras 100% dengan `AllocationCalculationService::releaseGatesForPaidReceivable()` & P21.3 relock/restore gates. |
| **Uang Muka / Cicilan Pemasok Sebelum Piutang Lunas** | `SAKOMA`: DP Percetakan `3jt` (`2026-07-30`), cicilan `5jt` (`2026-08-18`), pelunasan `11,845jt` (`2026-09-08`) padahal piutang bendera masih berlangsung hingga Des 2026 (`C251`). `Modul S2`: bayar BUMNU `85jt` sejak Apr (`46122`) & Duta Aksara `25jt` sejak Mar (`46088`). `PAS ASAS`, `PAT&UM`, `PAT 1-5`: dibayar `70%` ke Kelud (`30%` diskon). | Pembayaran vendor dapat menggunakan kas internal/talangan terlebih dahulu (`allow_supplier_advance` di `AllocationPolicy` / Fund Phase 9), **tidak identik** dengan pelepasan honorarium penerima internal yang menunggu `LUNAS`. |
| **Cicilan & Kelebihan Bayar Madrasah** | `MTs Ma'arif NU 01 Jeruklegi` bayar 3x angsuran + 1 sisa (`1. MODUL MTs!G8:N8`); `MI Banjareja` kelebihan bayar `Rp 1.201.800` (`10. PIUTANG!PAT 1-5!Q4:R5`) dicatat ulang sebagai `"pend lain lain"` / penyesuaian Neraca Awal Juli `B64`. | Mendukung pembayaran parsial & overpayment ke saldo kredit `2200` yang sudah berjalan di Payment Center (`P21.4R`). |
| **1 Pembayaran / Pencairan Lintas Produk & Lintas Tahun** | [`2026.xlsx > 05,01,2026 SIDAREJA`](file:///d:/apss-source/Keuangan%20maarif/Sumber/2026.xlsx) mencairkan `Modul S1 25/26` + `PAS ASAS 25/26` dalam 1 rekap; [`12. MODUL S2 > ALOKASI!AF5:AH28`](file:///d:/apss-source/Keuangan%20maarif/Sumber/12.%20PIUTANG%20MODUL%20SEMESTER%202%202025-2026.xlsx) menggabung sisa honor manajemen `2022/2023`–`2025/2026`; tagihan TA `2025/2026` dilunasi di Juli 2026 (`TA 2026/2027` sudah jalan). | **Bukti absolut `DEC-P22-001 = Option A`:** Penutupan Tahun Pelajaran dilarang memutus pelunasan piutang maupun histori alokasi antar-tahun. |
| **Kebutuhan Faktur Resmi, Surat Edaran & Operasional PDF** | [`Tagihan Mopdik > FAKTUR PENGIRIMAN`](file:///d:/apss-source/Keuangan%20maarif/Sumber/Tagihan%20Mopdik%202026.xlsx) berisi Kepada Yth., Volume, Satuan `pcs`, Item bonus `Free`, Jumlah, Terbilang, Tanggal, Penanda tangan; `REKAP PEKERJAAN!K22:K27` rutin mencetak **Surat Edaran Tagihan per Kecamatan** tiap bulan dan membagikannya ke WA `FK2MI`/`Kamad`. | Mendukung `DEC-W1-08` & `DEC-P22-010`: faktur PDF resmi (tanpa QR verifikasi publik dulu) plus dukungan cetak massal per batch/kecamatan. |

---

## 5. Analisis Mendalam 17 Keputusan Product Owner

> **Metodologi Penilaian Berbobot (`1` = Sangat Buruk s.d. `5` = Sangat Optimal):**  
> `Skor = 0.30*(Kesesuaian Operasional Excel) + 0.20*(Mitigasi Error/Duplikasi Excel) + 0.15*(Integritas Akuntansi & Subledger) + 0.15*(Kemudahan Staf/UX) + 0.15*(Risiko Regresi/Migrasi Rendah) + 0.05*(Kesiapan Wave 1)`  
> **Peringatan Status:** Seluruh item di bawah berstatus **`RECOMMENDATION ONLY — NOT AN OWNER APPROVAL`**.

### #1 — `DEC-W1-01`: Academic Year Active Policy *(Gate: P22.1)*

- **1. Bukti Excel:** Penagihan lintas waktu terbukti nyata: `10. PIUTANG 2025-2026.xlsx` masih menerima pelunasan s.d. Agustus 2026 (`46255`), sementara `13. MODUL S1 2026-2027` sudah mulai ditagihkan/diterima sejak Agustus s.d. Desember 2026 (`46235`–`46357`), dan [`7. JULI 2026.xlsx > NERACA AKHIR`](file:///d:/apss-source/Keuangan%20maarif/Sumber/7.%20JULI%202026.xlsx) menampilkan piutang `2023/2024`, `2024/2025`, dan `2025/2026` berdampingan.
- **2. Kebutuhan Bisnis:** Staf hanya memakai **1 Tahun Ajaran berjalan** untuk pesanan/tagihan baru per semester/tahun, sambil tetap melunasi piutang TA sebelumnya.
- **3. Masalah Bila Tidak Didukung:** Dua TA aktif serentak di dropdown berisiko membuat operator salah memposting batch baru ke TA tahun lalu (seperti bug template `Pemb. SK!REKAP!B4:B7` yang tertinggal tahun `2024`).
- **4–5. Evaluasi Opsi & Dampak:** `Option A` (`1` aktif default; histori tetap terbuka untuk pelunasan/laporan) menghilangkan risiko salah pilih tahun pada input rutin tanpa menghalangi penagihan susulan TA lama bila tahun lama masih bisa difilter atau diaktifkan sementara. `Option B` (multiple active paralel) memperbesar risiko human error.
- **6. Risiko Opsi Lain:** Pada `Option B`, kesalahan memilih TA dalam batch `140` madrasah memicu pembatalan massal.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`** — perilaku `AcademicYearService::create()` (`L61-67`) sudah selaras.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.70` vs Opsi B = `2.95`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Maks 1 TA aktif, pelunasan lama bebas) | 5 | 5 | 5 | 4 | 5 | 4 | **4.70** |
| **Option B** (Multi-TA aktif paralel) | 3 | 2 | 4 | 3 | 3 | 3 | **2.95** |

---

### #2 — `DEC-W1-02`: NPSN/NSM Identifier Policy *(Gate: P22.1)*

- **1. Bukti Excel:** Hasil scan lengkap atas 17 workbook menunjukkan **`npsn = 0` hits, `nsm = 0` hits**. Daftar master utama MI ([`10. PIUTANG > Maarif > A1:M144`](file:///d:/apss-source/Keuangan%20maarif/Sumber/10.%20PIUTANG%202025-2026.xlsx)) pun hanya memuat Kecamatan, Nama MI, Jumlah Siswa, Nama Kamad, dan WA. Sekolah di `Pemb. SK` (`RA`), `MOPDIK` (`SMP/SMK`), dan `Buku Ke-NU-an` (`SMA/SMK`) adalah campuran Kemenag (memiliki NSM + NPSN) dan Kemendikdasmen (hanya NPSN, tanpa NSM).
- **2. Kebutuhan Bisnis:** Kebutuhan mendesak saat ini adalah kode internal + nomor BRIVA (`CONF-17`) + perlindungan duplikasi nama, **bukan** pemblokiran pendaftaran madrasah karena `NPSN`/`NSM` belum tersedia di arsip keuangan.
- **3. Masalah Bila Dipaksakan Wajib (`Option A`):** Operator tidak dapat mendaftarkan RA/MI/SMP/SMK pada `P22.1` tanpa menginventarisasi ulang ratusan nomor NPSN/NSM dari luar bagian keuangan.
- **4–6. Evaluasi Opsi:** `Option A` memicu kebuntuan data; `Option B` menambah kolom nullable yang seluruh sel awalnya kosong; **`DEFER (`DEFERRED BY OWNER`)`** menjaga `P22.1` bersih tanpa migrasi spekulatif sambil memberi waktu verifikasi master Kemendikdasmen/Kemenag menjelang `P22.4`.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`** (`0` bukti penggunaan di seluruh `17` workbook).
- **8. Penilaian Berbobot & Rekomendasi:** **`DEFER` = `4.55` vs Option B = `4.10` vs Option A = `2.20`** -> **`RECOMMEND DEFER`** *(dengan `Option B` sebagai alternatif terbaik apabila PO tetap ingin menyiapkan kolom opsional nullable di skema `P22.1`)*.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **DEFERRED BY OWNER** (Tunda dr `P22.1`, pakai `code`+BRIVA+alias) | 5 | 4 | 5 | 5 | 4 | 4 | **4.55** |
| **Option B** (Nullable + partial unique) | 4 | 4 | 5 | 4 | 4 | 3 | **4.10** |
| **Option A** (Wajib `NPSN`/`NSM` di `P22.1`) | 1 | 3 | 4 | 1 | 3 | 1 | **2.20** |

---

### #3 — `DEC-W1-03`: Madrasah Organization Ownership *(Gate: P22.1)*

- **1. Bukti Excel:** Seluruh `17` file dikelola oleh satu entitas **PC LP Ma'arif NU Kab. Cilacap** (`REKAP PEKERJAAN!B2`, `10. PIUTANG!PAS ASAS!A3`, `6. JUNI`/`7. JULI > NERACA!A1:A3`), dengan penagihan per kecamatan sebagai wilayah distribusi (`KECAMATAN NUSAWUNGU` dst.), bukan tenant akuntansi independen.
- **2–6. Evaluasi:** `Option A` (*Single Organization Ownership* via `BelongsToTenant`) cocok `100%` dengan praktik PCNU Cilacap dan menjaga isolasi subledger `1210` serta saldo kredit `2200`. `Option B` (shared master lintas tenant) menyalahi kebutuhan dan memicu kompleksitas multitenant tanpa alasan bisnis.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.95` vs Opsi B = `1.85`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Strict Single Org Ownership) | 5 | 5 | 5 | 5 | 5 | 4 | **4.95** |
| **Option B** (Shared Multi-Org Master) | 1 | 2 | 2 | 2 | 2 | 3 | **1.85** |

---

### #4 — `DEC-W1-04`: Beneficiary Master Scope *(Gate: P22.1)*

- **1. Bukti Excel:** Excel menyimpan daftar penerima alokasi yang sangat beragam & masih cair secara personal: [`13. MODUL S1 > ALOKASI!H50:K56`](file:///d:/apss-source/Keuangan%20maarif/Sumber/13.%20PIUTANG%20MODUL%20SEMESTER%201%202026-2027.xlsx) (6 nama editor + `STAFF 4` + rekening BRI/Mandiri/Bank Jateng), `ALOKASI!AB12` (*"Pak Lihin"*), `12. MODUL S2!ALOKASI!Y18:Y22` (5 penerima manajemen), `2026.xlsx!06,01,2026!B2` (`SODRI JUNAIDI`), serta rekening percetakan pribadi (`rekening yani`, `rekening ardiyan`). Data bank penerima masih perlu pembersihan (`OBR-ALOK-02/03/07`).
- **2–6. Evaluasi:** Menarik `Beneficiary Master` ke `P22.1` (`Option B`) akan memperbesar scope migrasi, RBAC, dan pemblokiran data rekening penerima yang belum beres. Menahannya tetap di **Wave 2 (`P1-05`)** sesuai `Option A` menjaga `P22.1` cepat selesai bersama `P22.2`–`P22.4`, sementara `allocation_policy_rules` memakai `recipient_code`/`recipient_name`.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.55` vs Opsi B = `2.60`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Tetap di Wave 2 `P1-05`) | 4 | 4 | 5 | 5 | 5 | 5 | **4.55** |
| **Option B** (Tarik ke `P22.1`) | 3 | 3 | 3 | 2 | 2 | 2 | **2.60** |

---

### #5 — `DEC-W1-06`: One Product per Batch vs Multi-Product Batch *(Gate: P22.3)*

- **1. Bukti Excel:** Seluruh workbook tagihan madrasah disusun **per program/produk** (satu workbook/sheet untuk `Modul S1`, satu untuk `PAS ASAS`, satu untuk `PAT 1-5`, satu untuk `PAT&UM 6`, satu untuk `LKS MTs`, satu untuk `Seni PJOK`, satu untuk `SAKOMA`). Hanya sheet pencairan ke penerima ([`2026.xlsx`](file:///d:/apss-source/Keuangan%20maarif/Sumber/2026.xlsx)) yang menggabungkan multi-produk. Untuk order satuan bervariasi, faktur per madrasah (`MOPDIK + Buku Saku Free` di `FAKTUR PENGIRIMAN`, atau `Modul Umum + Agama` pada `MI Ya Bakii Kesugihan 01` di `12. MODUL S2!R176:R177`) terjadi secara insidental.
- **2–6. Evaluasi:** **`Option A` (`1` produk/keluarga produk per batch massal)** sesuai 100% dengan cara kerja pemesanan dan penagihan massal madrasah, menghindari kerumitan grid N×M massal dan menjaga deteksi `ALREADY_BILLED` akurat. Kasus pesanan majemuk 1 madrasah tetap ditangani `InvoiceService` satuan atau multi-line `Paket/Varian`.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.80` vs Opsi B = `2.80`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (`1` Produk per Batch Massal) | 5 | 5 | 5 | 5 | 4 | 4 | **4.80** |
| **Option B** (Multi-Produk dalam 1 Batch) | 2 | 3 | 4 | 3 | 2 | 3 | **2.80** |

---

### #6 — `DEC-W1-07`: Partial Failure Semantics *(Gate: P22.3)*

- **1. Bukti Excel:** Pada hampir semua sheet piutang massal terdapat madrasah aktif yang memesan `0` / `"tidak pesan"` pada periode tertentu: `13. MODUL S1!R181:R182` (`MI Ya Bakii Kuripan Kidul` & `Karangkandri` = `0`, *"tidak pesan"*), `2. LKS S2!MA'ARIF!H24` (`MTs Jeruklegi` = *"tidak ambil"*), `3. LKS S1!MA'ARIF!H15:H16` (`621 eks` *"tidak pesan"*), `3. BUKU Ke Nuan!MI!C9:J9` (`0`). Di sisi lain, sheet yang gagal mengecualikan baris invalid memicu inkonsistensi tagihan (`3. LKS S1` tetap menjumlahkannya ke `TAGIHAN!K49`).
- **2–6. Evaluasi:** **`Option A`** (`preview`/`createDraft` menandai baris `0`/duplikat/invalid sebagai `SKIPPED` tanpa menerbitkan faktur Rp 0, sedangkan `approveAndIssue` tetap `DB::transaction()` atomic all-or-nothing bagi baris valid) mencegah blokir seluruh batch `140` madrasah hanya karena 2–3 sekolah belum pesan sekaligus melindungi atomicity jurnal `1210`. `Option B` terlalu kaku untuk operasi harian, `Option C` berbahaya bagi GL.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.85` vs Opsi B = `2.90` vs Opsi C = `1.40`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Preview skip baris `0`/invalid; Issue atomic) | 5 | 5 | 5 | 5 | 4 | 5 | **4.85** |
| **Option B** (Strict fail-all sejak draft) | 2 | 4 | 5 | 2 | 3 | 2 | **2.90** |
| **Option C** (Partial commit saat `approveAndIssue`) | 2 | 1 | 1 | 2 | 1 | 1 | **1.40** |

---

### #7 — `DEC-W1-08`: PDF Delivery Scope *(Gate: P22.4)*

- **1. Bukti Excel:** [`Tagihan Mopdik 2026.xlsx > FAKTUR PENGIRIMAN > B3:F31`](file:///d:/apss-source/Keuangan%20maarif/Sumber/Tagihan%20Mopdik%202026.xlsx) menampilkan elemen dokumen tagihan/pengiriman aktual: Kop organisasi, `Kepada Yth. Kepala ...`, `No / Jenis Barang / Volume / Satuan / Harga satuan / Jumlah`, baris item gratis/bonus, `Terbilang`, tanggal terbit, dan `Pengirim/Penerima`. Tidak ada QR verifikasi publik, sementara [`REKAP PEKERJAAN!K22:K27`](file:///d:/apss-source/Keuangan%20maarif/Sumber/REKAP%20PEKERJAAN.xlsx) menegaskan penyebaran surat tagihan dilakukan oleh staf via WhatsApp grup `FK2MI`/`Kamad`.
- **2–6. Evaluasi:** **`Option A`** (akses internal berizin, menampilkan kop PC LP Ma'arif, identitas+BRIVA `CONF-17`, rincian item+diskon+sisa tagihan, rekening `bank_account_id`, disclaimer *"BUKAN BUKTI PEMBAYARAN"*, **tanpa QR portal publik** sebelum portal eksternal ada) memenuhi 100% kebutuhan operasional tanpa membangun endpoint publik yang tidak diminta. `Option B` menambah beban verifikasi QR yang belum memiliki landing page penerima.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.65` vs Opsi B = `3.50`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Akses internal, BRIVA `CONF-17`, tanpa QR) | 5 | 4 | 5 | 5 | 5 | 4 | **4.65** |
| **Option B** (+ QR Checksum) | 3 | 4 | 4 | 4 | 3 | 3 | **3.50** |

---

### #8 — `DEC-W1-09`: Discount Policy *(Gate: P22.2)*

- **1. Bukti Excel:** Pada tagihan ke madrasah, bentuk pengurangan yang benar-benar terjadi di `12. MODUL S2!HARGA MODUL!Q13,Q21,R9` dan `13. MODUL S1!HARGA MODUL S1!L13` bukanlah diskon persentase faktur acak, melainkan **varian harga tanpa mapel tertentu** (`-8.000` tanpa B.Ing/B.Jawa, `-14.000` tanpa B.Ing & Ke-NU-an) dan **bonus free** (`Buku Saku (Free)` di `Tagihan Mopdik!B13`). Adapun kata `diskon 30%` pada `Naskah Tes` merupakan **potongan harga beli dari percetakan**, bukan diskon tagihan madrasah.
- **2–6. Evaluasi:** **`Option A`** (mempertahankan `receivables.discount_amount DECIMAL(18,2)` tingkat faktur yang sudah teruji di `InvoiceService::issue()`, dikombinasikan dengan varian produk/tarif untuk pengurangan `-8rb`/`-14rb`) menghindari perubahan constraint `invoice_items` (`amount = quantity * unit_price`) dengan dampak akuntansi paling aman. `Option B` cukup membantu bila staf sesekali memberi diskon nominal berbasis `%` di UI, namun tidak mendesak.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.65` vs Opsi B = `4.25` vs Opsi C = `2.35`** -> **`RECOMMEND OPTION A`** *(pengurangan paket mapel diselesaikan lewat varian tarif di `DEC-P22-004`, bukan diskon faktur)*.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Pertahankan `receivables.discount_amount` nominal) | 5 | 4 | 5 | 4 | 5 | 5 | **4.65** |
| **Option B** (+ Kalkulator `%` UI ke nominal) | 4 | 4 | 5 | 5 | 4 | 4 | **4.25** |
| **Option C** (Diskon per baris `invoice_items`) | 2 | 3 | 3 | 3 | 1 | 2 | **2.35** |

---

### #9 — `DEC-P22-001`: Academic Year Closing Policy *(Gate: P22.1)*

- **1. Bukti Excel:** Pada [`7. JULI 2026.xlsx > NERACA AKHIR BULAN!A55:B68`](file:///d:/apss-source/Keuangan%20maarif/Sumber/7.%20JULI%202026.xlsx), terdapat `14` baris piutang historis lintas Tahun Ajaran (`2023/2024`, `2024/2025`, `2025/2026`) yang tetap aktif dilunasi di bulan Juli 2026 bersamaan dengan dimulainya Tahun Pelajaran `2026/2027` (`13. MODUL S1` & `Tagihan Mopdik`). Pada `10. PIUTANG 2025-2026!PAT 1-5!I186`, pelunasan TA `2025/2026` tercatat s.d. `21 Agustus 2026` (`46255`).
- **2. Kebutuhan Bisnis:** Penutupan Tahun Ajaran harus menghentikan pembuatan enrollment/tagihan baru pada TA lama, namun **wajib membiarkan pelunasan tunggakan TA lama terus berjalan**.
- **3–6. Evaluasi:** **`Option A`** (`is_closed = true` menutup enrollment baru & batch billing baru + tolak bila masih ada draft batch menggantung, sambil membiarkan seluruh pelunasan `receivables` dan pelepasan hak alokasi tetap berjalan selama `FiscalPeriod` terbuka) adalah satu-satunya opsi yang akurat secara bisnis dan akuntansi. `Option C` akan melumpuhkan penagihan tunggakan tahun lalu (`> Rp 401 juta` per Juli 2026!).
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.95` vs Opsi B = `2.90` vs Opsi C = `1.20`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Blokir tagihan baru; pelunasan piutang tetap bebas) | 5 | 5 | 5 | 5 | 5 | 4 | **4.95** |
| **Option B** (Sekadar label arsip UI) | 3 | 2 | 4 | 3 | 3 | 3 | **2.90** |
| **Option C** (Blokir pelunasan piutang lama juga) | 1 | 1 | 1 | 1 | 2 | 1 | **1.20** |

---

### #10 — `DEC-P22-002`: Atomic Madrasah Master Workflow & Duplicate Protection *(Gate: P22.1)*

- **1. Bukti Excel:** Penelusuran pada `17` workbook menghasilkan **`506` varian ejaan nama sekolah** dan **`126` kunci nama dengan duplikasi format/apostrof/spasi**, ditambah `182` nama unik di `10. PIUTANG` untuk hanya `141` sekolah (mis. `MI Ma'arif NU 01 Sikanco` vs `MI MA'ARIF NU 01 SIKANCO`, `MTs Al Ikhsan Wanareja` 4 ejaan). Selain itu beberapa madrasah memiliki kemiripan nama antar kecamatan (`MI Ma'arif 01` di beberapa kecamatan).
- **2–6. Evaluasi:** **`Option A`** (form/endpoint atomik `1 transaksi` menggabungkan `Counterparty + SchoolProfile + Alias + BRIVA`, **hard reject** duplikasi eksak `code`/`briva_customer_id`/`briva_number`, dan **warning konfirmasi** untuk kemiripan `normalized_name` — tidak auto-reject nama mirip karena bisa beda kecamatan!) paling tepat memotong duplikasi sekaligus kompatibel dengan `CounterpartyAlias`. `Option B` membiarkan profil terputus-putus saat input manual.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.85` vs Opsi B = `3.15` vs Opsi C = `2.25`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Orkestrasi atomik + Alias + Hard unique ID + Soft warning nama) | 5 | 5 | 5 | 5 | 4 | 5 | **4.85** |
| **Option B** (2 langkah dengan status incomplete) | 3 | 3 | 4 | 2 | 4 | 3 | **3.15** |
| **Option C** (UI lama + warning minimal) | 2 | 2 | 3 | 2 | 3 | 2 | **2.25** |

---

### #11 — `DEC-P22-003`: Master Navigation *(Gate: P22.1)*

- **1. Bukti Excel:** Pada SOP staf [`REKAP PEKERJAAN.xlsx`](file:///d:/apss-source/Keuangan%20maarif/Sumber/REKAP%20PEKERJAAN.xlsx), daftar lembaga (`85 RA, 104-138 MI, 22-26 MTs, 6 MA`) merupakan fondasi bersama untuk **seluruh transaksi** (Modul, Naskah Tes, LKS, Buku Ke-NU-an, SAKOMA, MOPDIK, SK Guru), bukan hanya iuran siswa per semester.
- **2–6. Evaluasi:** **`Option A`** memusatkan **Master Madrasah & Tahun Ajaran** di **`/master-data`** dan menjaga **`/tuition`** berfokus pada *Import Siswa, Enrollment, & Batch Iuran Siswa*, sehingga saat General Program Billing (`P22.3`) hadir, operator tidak bingung mencari master madrasah di dalam menu Iuran Siswa. `Option B` memperpanjang duplikasi konseptual antara `/master-data` dan `/tuition`.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.65` vs Opsi B = `3.15`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Kanonik di `/master-data` + quick-link dr `/tuition`) | 5 | 4 | 5 | 5 | 4 | 5 | **4.65** |
| **Option B** (Kanonik tetap di `/tuition`) | 3 | 3 | 4 | 3 | 3 | 3 | **3.15** |

---

### #12 — `DEC-P22-004`: Product Catalog / Unit / Grade Band / Override Architecture *(Gate: P22.2)*

- **1. Bukti Excel:** Kebutuhan produk di Excel jelas melampaui `BillingType` datar saat ini: (a) 1 `BillingType` pengadaan buku/modul menaungi puluhan produk berbeda (`Modul S1`, `Buku Jurnal`, `LKS MTs Umum/IPAS`, `LKS Ke-NU-an`, `Buku Ramadhan`, `Buku Ke-NU-an`, `MOPDIK`, `Seni PJOK`); (b) satuan ukur beragam (`per_siswa`, `per_eksemplar`, `per_dokumen`, `flat_per_madrasah`); (c) tarif berbeda per `grade_band` (`I–III` vs `IV–VI` di Modul & PAS; `I–III` vs `IV–V` vs `VI` di PAT; kelas tunggal `IV/V/VI/VII/VIII/IX/X/XI/XII` di Buku Ke-NU-an); (d) jenjang **`RA`** di `Pemb. SK`; (e) tarif khusus per madrasah (`Sultan Agung 43rb`, `Widarapayung Wetan 13rb`); dan (f) komponen *Price Build-Up* (`HARGA MODUL` 16–18 baris).
- **2–6. Evaluasi:** **`Option B`** (tabel `catalog_products` N:1 ke `BillingType` + perluasan `tariff_versions` dengan `unit_measure`, `grade_band`, `RA`, optional `counterparty_id` override + optional `tariff_components` non-GL, tetap memelihara Maker-Checker `TariffService` & snapshot `invoice_items`) merupakan satu-satunya arsitektur yang menampung seluruh 14 keluarga produk Excel secara bersih tanpa merusak klasifikasi COA `BillingType`.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi B = `4.65` vs Opsi C = `3.20` vs Opsi A = `2.25`** -> **`RECOMMEND OPTION B`** *(didahului wajib penutupan `H-01` & `H-02`)*.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option B** (`catalog_products` N:1 `BillingType` + unit/grade-band/override/`tariff_components`) | 5 | 5 | 5 | 4 | 4 | 4 | **4.65** |
| **Option C** (Hibrida tanpa `catalog_products`) | 3 | 3 | 4 | 3 | 3 | 4 | **3.20** |
| **Option A** (Memperluas `billing_types` langsung tanpa entitas produk) | 2 | 2 | 2 | 2 | 3 | 3 | **2.25** |

---

### #13 — `DEC-P22-005`: Initial Product Scope *(Gate: P22.2)*

- **1. Bukti Excel:** Ke-14 produk Excel terbagi dua kelompok sangat jelas:
  - **Kelompok 1 — Komersial / Single-COA Sederhana:** `Majalah MOPDIK` (jual `12.000/eks`, zero alokasi penerima pihak ke-3), `Buku Cetak Ke-NU-an` (`16k–22k` tanpa tabel alokasi pihak ke-3 di workbook), `LKS Ke-NU-an MTs` (`6.500` dengan rincian sederhana), `Buku Ramadhan` (`4.000`).
  - **Kelompok 2 — Alokasi Kompleks / Multi-Layer / Diskon Cetak 30%:** `Modul MI S1/S2` (18 sub-komponen + Layer 1/2 + `Save` + pengecualian mapel), `Naskah PAS/PAT MI` (`9` penerima + diskon cetak `30%`), `Seni & PJOK` (`%` ke 4 penerima termasuk vendor TS `60%`), `SK Guru` (`50/10/10/15/15%` gross + header anomaly).
- **2–6. Evaluasi:** **`Option A`** (memprioritaskan Kelompok 1 di rilis awal Wave 1 sementara Kelompok 2 ikut masuk **hanya setelah `DEC-P22-006` menetapkan perlakuan COA `4xxx`/`21xx` dan diskon `30%`**) mencegah produk berisiko salah catat jurnal GL masuk ke produksi sebelum kebijakan akuntansi disahkan.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.65` vs Opsi B = `2.65`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Rilis bertahap aman sesuai ketetapan `DEC-P22-006`) | 4 | 5 | 5 | 4 | 5 | 5 | **4.65** |
| **Option B** (Masuk semua sekaligus tanpa tunggu AO) | 4 | 2 | 1 | 3 | 2 | 2 | **2.65** |

---

### #14 — `DEC-P22-007`: Program Mapping to BillingType / Receivable / GL *(Gate: P22.2)*

- **1. Bukti Excel:** Pada Excel alokasi (`10. PIUTANG`, `12. MODUL S2`, `13. MODUL S1`, `SAKOMA`), hampir setiap produk mengandung pos dana kegiatan program spesifik di dalam tarifnya: **`PORSEMA` (`500–3.000/siswa`)**, **`SAKOMA` (`500/siswa` atau `Rp 175rb/lembaga`)**, **`Kegiatan Bidang` (`500/siswa`)**, dan **`UM Ke-NU-an` (`2.500/siswa`)**, yang kemudian dilacak pencairannya per kegiatan.
- **2–6. Evaluasi:** **`Option A`** (menambah `program_id` nullable pada `invoice_items`/`receivables` + `default_program_id` pada `billing_types`/`catalog_products`, lalu menyalinnya ke `journal_lines` saat `InvoiceService::issue()`) memungkinkan pelaporan pendapatan/alokasi per program sejak penerbitan tagihan dan selaras dengan `JournalPostingService::reverse()` (yang pada `P21.2` sudah menjaga `program_id`), sambil menjaga data historis (`program_id = NULL`).
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.65` vs Opsi B = `3.50` vs Opsi C = `2.65`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (FK nullable + `default_program_id` + salin ke `journal_lines`) | 5 | 4 | 5 | 5 | 4 | 4 | **4.65** |
| **Option B** (Tanpa default, isi manual tiap transaksi) | 4 | 3 | 4 | 2 | 4 | 4 | **3.50** |
| **Option C** (Tidak ada `program_id` di Receivable Wave 1) | 2 | 3 | 3 | 2 | 5 | 3 | **2.65** |

---

### #15 — `DEC-P22-008`: General Billing Architecture *(Gate: P22.3)*

- **1. Bukti Excel:** Kebutuhan operasional Excel menunjukkan dua alur kerja yang berbeda jauh:
  - *Tuition Iuran Siswa:* berbasis data siswa aktif (`SchoolStudentEnrollment`) yang diimpor per TA/semester.
  - *General Program Billing (Modul/Naskah/LKS/Ramadhan/MOPDIK/SAKOMA/SK):* berbasis **jumlah pesanan atau paket per madrasah** (`eks`, `siswa pesan`, `SK`, `flat`) per kelas atau varian paket, dengan pengecualian manual (*"tidak pesan"* / *"hanya ke-NU-an"*) serta harga override.
- **2–6. Evaluasi:** Sebagaimana terverifikasi di `2026_12_15_100200` (`H-05`), `tuition_billing_batch_items` mengunci `enrollment_id NOT NULL` dan formula `student_count * unit_tariff` dengan trigger PG. **`Option B`** (membangun staging batch program tersendiri `program_billing_batches` + `program_billing_batch_items` yang memanggil **`100%` `InvoiceService`, Subledger `1210`, `PaymentAllocationEngine`, dan `JournalPostingService` yang sama**) menurunkan risiko regresi atas jalur P17 `IURAN_SISWA`, namun tetap membutuhkan full shared-service regression serta penentuan terpisah atas bug legacy `H-03`/`H-04`.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi B = `4.55` vs Opsi C = `3.95` vs Opsi A = `2.35`** -> **`RECOMMEND OPTION B`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option B** (Separate batch staging + 100% shared Core `InvoiceService`/GL) | 5 | 4 | 5 | 4 | 4 | 5 | **4.55** |
| **Option C** (Unified coordinator + adapters) | 4 | 4 | 5 | 4 | 3 | 3 | **3.95** |
| **Option A** (Mengubah constraint/trigger tabel `tuition_*` P17) | 3 | 2 | 3 | 3 | 1 | 2 | **2.35** |

---

### #16 — `DEC-P22-009`: Batch Cancellation and Reversal *(Gate: P22.3)*

- **1. Bukti Excel:** Pada `3. LKS S1` (`621 eks` tetap tertagih walau `tidak pesan`), `2. LKS S2` (divergensi 3 angka), dan `13. MODUL S1` (`5` sekolah `"tidak pesan"`), kesalahan input pesanan massal sebelum atau sesudah terbit terjadi per madrasah individual (`1`–`2` sekolah), bukan pembatalan seluruh `140` sekolah serentak — sedangkan sekolah lain dalam batch yang sama cepat mulai mencicil (`TRANSFER`/`BRIVA`).
- **2–6. Evaluasi:** Apabila beberapa sekolah sudah membayar, batch `ISSUED` **tidak mungkin** dibatalkan total (`0` pembayaran syarat `Option A` cepat gugur). **`Option B`** (batch `ISSUED` bersifat immutable; koreksi dilakukan pada level faktur individual lewat `InvoiceService::cancel()` selama belum ada pembayaran/alokasi, tetap dalam kendali `FiscalPeriod` terbuka) paling sesuai dengan realitas cicilan Excel, sederhana, dan jauh lebih aman secara locking deadlock daripada batch reversal massal.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi B = `4.55` vs Opsi A = `3.50`** -> **`RECOMMEND OPTION B`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option B** (`ISSUED` immutable di level batch; batal per faktur via `InvoiceService::cancel`) | 5 | 4 | 5 | 4 | 5 | 4 | **4.55** |
| **Option A** (Atomic batch reversal bila 0 bayar) | 3 | 4 | 4 | 4 | 3 | 3 | **3.50** |

---

### #17 — `DEC-P22-010`: PDF Draft / Batch / Reprint Scope *(Gate: P22.4)*

- **1. Bukti Excel:** Faktur pengiriman ([`Tagihan Mopdik > FAKTUR PENGIRIMAN`](file:///d:/apss-source/Keuangan%20maarif/Sumber/Tagihan%20Mopdik%202026.xlsx)) dan edaran tagihan bulanan per kecamatan (`REKAP PEKERJAAN!K22:K27`) adalah dokumen resmi untuk penagihan ke kepala madrasah. Sebelum faktur disetujui Checker (`DEC-002`) dan masuk piutang `1210`, dokumen tagihan tidak boleh beredar ke grup WA untuk menghindari klaim atau transfer terhadap draft yang belum disahkan.
- **2–6. Evaluasi:** **`Option A`** (blokir PDF untuk `draft` & `cancelled` dengan `HTTP 422`; hanya cetak `issued`/`partially_paid`/`paid`/`overdue` + single invoice PDF + batch merged PDF ter-chunk + audit trail setiap cetak/reprint) menegakkan pengendalian Maker-Checker secara mutlak.
- **7. Kecukupan Bukti & Keyakinan:** **`HIGH`**.
- **8. Penilaian Berbobot & Rekomendasi:** **Opsi A = `4.80` vs Opsi B = `3.30`** -> **`RECOMMEND OPTION A`**.

| Opsi | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** (Blokir `draft`/`cancelled`, single+batch PDF, audit trail) | 5 | 5 | 5 | 4 | 5 | 5 | **4.80** |
| **Option B** (Izinkan cetak `draft` ber-watermark) | 3 | 2 | 4 | 4 | 4 | 3 | **3.30** |

---

## 6. Analisis Mendalam Keputusan Accounting Owner (`DEC-P22-006`)

> **Kewenangan Eksklusif:** **`ACCOUNTING OWNER ONLY`**. Bagian ini adalah **bahan analisis dan `RECOMMENDATION ONLY`** untuk Accounting Owner; Product Owner dan Agent **tidak berwenang** memilih opsi kebijakan akuntansi ini.

### 6.1 Pemetaan Lima Unsur Ekonomi dalam Harga Jual Excel

Penelusuran forensik atas `HARGA MODUL`, `HARGA NASKAH TES`, `PIUTANG LKS`, `BUKU RAMADHAN`, `SENI PJOK`, `SAKOMA`, `Pemb. SK`, dan `MOPDIK` membuktikan bahwa angka tagihan kepada madrasah (misalnya `Rp 63.500` atau `Rp 21.100`) bukanlah satu jenis pendapatan murni, melainkan **campuran dari 5 unsur ekonomi yang berbeda**:

1. **Pendapatan Operasional Resmi PC LP Ma'arif (`Revenue 4xxx`):** Pos eksplisit `Kas Ma'arif` / `OPS PC LP Ma'arif` / `Fee Kas Ma'arif` / `Margin Dagang MOPDIK`.
2. **Hak Alokasi Pihak Ketiga / Dana Mitra & Kegiatan (`Allocation Entitlement` / Kewajiban Terpisah):** `Madrasah` (cashback lembaga), `Kamad`, `FK2MI`/`FK2MTs`, `MWC`, `Pengawas`, `KKM Kab`, `Ketua FK2MI`, `Manajemen`, `Bid. MI`, `PORSEMA`, `SAKOMA`, `Kegiatan Bidang`, `UM Ke-NU-an`, `PGM`, `Penyusunan Naskah`, `Sekretariat`/`Pengurus`.
3. **Kewajiban Pemasok / Percetakan Terkontrak (`Supplier Obligation`):** `Percetakan I Kelud/BUMNU`, `Percetakan II Duta Aksara`, `Percetakan Buku Jurnal`, `Tiga Serangkai (60%)`, `Tagihan MOPDIK PW Ma'arif`.
4. **Cadangan Internal / Hidden Margin / `Save`:** `Save Percetakan I` (`1.500`), `Save Percetakan II` (`500`), serta selisih tarif cetak Modul S1 (`budget 19.000` vs `riil BUMNU 17.000` = `Rp 2.000/siswa`).
5. **Diskon Percetakan 30% (`Naskah PAS/PAT/PAT&UM`):** Madrasah ditagih penuh `100%` pos cetak (`10.000`–`13.000`/siswa), tetapi percetakan Kelud hanya menerima `70%` (`J282:J283`, `J257:J258`, `X244:X245`), menyisakan `30%` potongan bersih pada pool Soal MI / PC Ma'arif.

### 6.2 Simulasi Akuntansi Nyata atas Produk Aktual Excel (`1` Unit / Paket)

| Produk & Sumber Excel | Harga Jual Bruto (Tagih ke Madrasah) | Porsi Pemasok / Cetak Bruto *(Net Bayar Vendor)* | Diskon Cetak / Hidden `Save` | Hak Pihak Ke-3 (Kamad/FK2MI/Pengawas/dll.) | Porsi Eksplisit Kas PC Ma'arif *(Incl. Keg/Bid)* | Risiko Ganda Bila Langsung `Cr 21xx` saat `ISSUED` |
|---|---:|---:|---:|---:|---:|---|
| **Modul MI S1 Lengkap I–III** (`13. MODUL S1!HARGA!B5:B27`, riil `AI191`) | **63.500** | 33.000 *(17.000 BUMNU + 10.000 DA + 4.000 Jurnal)* | **4.000** *(2.000 selisih BUMNU + 1.500 Save I + 500 Save II)* | **18.000** *(Madrasah 3k, Kamad 6k, FK2MI 3,5k, Pengawas 1,5k, KKM 1,5k, Ketua FK2MI 1k, Manajemen 1,5k)* *(+1k Bid.MI)* | **10.500** *(Ma'arif 7k + Fee 1,5k + Bidang/PORSEMA 1k + Bid.MI 1k)* | **Tinggi:** Tagihan menyembunyikan Layer 2; bila dipecah ke `2110` saat terbit dan `AllocationPolicyEngine` juga hitung entitlement saat lunas -> potensi *double-credit* `2110`. |
| **Modul MI S1 Lengkap IV–VI** (`13. MODUL S1!HARGA!C5:C27`) | **69.500** | **35.500** *(17.000 BUMNU + 14.500 DA + 4.000 Jurnal)* | **4.000** *(idem)* | **18.000** | **12.000** *(Ma'arif 7k + Fee 3k + Keg/Bid/Bid.MI 2k)* | **Tinggi** (idem di atas). |
| **Modul MI S2 Lengkap I–III** (`12. MODUL S2!HARGA!B5:B27`) | **56.500** | **29.000** *(19.000 Kelud + 10.000 DA)* | **2.000** *(1.500 Save I + 500 Save II)* | **17.000** *(Madrasah 3k, Kamad 5k, FK2MI 2,5k, Pengawas 1,5k, KKM 1,5k, Ketua FK2MI 1k, Manajemen 1,5k, Bid.MI 1k)* | **8.500** *(Ma'arif 6k + Fee 1,5k + Bid 500 + PORSEMA 500)* | **Tinggi** (subledger S2 punya carryovers manajemen lintas tahun `ALOKASI!AF5:AH28`). |
| **PAS ASAS MI I–III** (`10. PIUTANG!PAS ASAS!Q6:AB6, Y282:Z283`) | **21.100** | **7.000** *(70% dari 10.000 cetak)* | **3.000** *(30% diskon cetak)* | **6.300** *(Kamad 3k, FK2MI 250, MWC 250, Pengawas 200, Susun 1.600, KKM 1k)* | **4.800** *(Kas PC 1.800 + PORSEMA 3.000)* | **KRITIS (`SWL_ASAS -> 2120`):** Saat ini `SWL_ASAS` diset ke `2120`! Padahal `4.800` + `3.000` diskon cetak berisi hak PC/PORSEMA yang tercampur di `2120` sebelum lunas. |
| **PAT Kls 1–5 MI (IV–V)** (`10. PIUTANG!PAT 1-5!Q7:AD7, W244:X245`) | **22.800** | **9.100** *(70% dari 13.000 cetak)* | **3.900** *(30% diskon cetak)* | **6.450** *(Kamad 3k, FK2MI 250, MWC 250, Pengawas 200, Susun 1.750, KKM 1k)* | **3.350** *(Kas PC 1.850 + PORSEMA 1.500)* | **Tinggi** bila langsung ke `2130` tanpa melewati `FundGlReconciliationService`. |
| **PAT & UM Kls 6 MI** (`10. PIUTANG!PAT&UM!G6:N6, I257:J258`) | **23.500** | **8.750** *(70% dari 12.500 cetak)* | **3.750** *(30% diskon cetak)* | **7.000** *(Kamad 2k, FK2MI 250, Susun 1.750, KKM 500, UM Ke-NU-an 2.500)* | **4.000** *(Kas PC 4.000)* | **Tinggi** (idem `2130`). |
| **LKS MTs UMUM** (`1. MODUL MTs!Sheet2!C6:C12`) | **6.900** | **3.500** *(Percetakan)* | `0` | **1.700** *(Kamad 700, PGM 500, FK2MTs 500)* | **1.700** *(Kas PC 700 + PORSEMA 1.000)* | **Sedang** (ditahan di `TITIP` `ALOKASI!J4` bila belum lunas). |
| **LKS Ke-NU-an MTs** (`3. LKS S1!MA'ARIF!K5:O5`) | **6.500** | **4.500** *(Duta Aksara)* | `0` | **1.300** *(Kamad 1.000, FK2MTs 300)* | **700** *(Kas Ma'arif)* | **Sedang** (struktur sederhana `4120` atau split di Wave 2). |
| **Buku Ramadhan 1447 H** (`2. BUKU RAMADHAN!MI!M7:Q7`) | **4.000** | **1.800** *(Percetakan)* | `0` | **1.700** *(Kamad 1.000, FK2MI/Ts 700)* | **500** *(Kas PC)* | **Sedang** (ada opsi setor neto `2.300`, catatan saldo pool negatif di `N182,O182`). |
| **Modul Seni & PJOK** (`PIUTANG SENI DAN PJOK!C6,F7:I7`) | **1.610.000** | **966.000** *(60% Tiga Serangkai)* | `0` | **644.000** *(Kamad 15%=241,5k, FK2MI 15%=241,5k, Manajemen 10%=161k)* | **`0` eksplisit** *(kecuali via Manajemen)* | **Tinggi:** `100%` hasil penjualan habis dibagi ke vendor & 3 penerima, sehingga pengakuan penuh `4xxx` tanpa kewajiban cadangan akan menyamarkan laba bersih `0`. |
| **Bendera & Banner SAKOMA** (`SAKOMA 2026!C10,F10:G10`) | **175.000** | **105.000** *(60% Percetakan)* | `0` | `0` | **70.000** *(40% Kas PC/SAKOMA)* | **Rendah-Sedang** (tagihan percetakan dikelola langsung sebagai pengeluaran buku kas SAKOMA). |
| **SK Guru MI/MTs/MA** (`Pemb. SK!MI!E3:J3`) | **50.000** *(RA 25.000)* | `0` *(internal)* | `0` | **25.000** *(50%: MWC 10%, Sekr 10%, Kamad 15%, Pengurus 15%)* | **25.000** *(50% OPS PC)* | **Tinggi di `7. JULI 2026`:** Audit Juli menemukan pendapatan SK dicatat di `4103` **tanpa liabilitas di Jurnal Umum**, padahal `50%` dibagikan keluar! |
| **Majalah MOPDIK** (`Tagihan Mopdik!D6,D36:D39`) | **12.000** *(total 9.576.000)* | **~10.013** *(PW 7.990.000 / 798)* | `0` | `0` *(Buku Saku Free)* | **~1.987 bruto** *(laba bersih `586.000` pasca ongkir `1jt`)* | **Rendah** (murni beli putus + jual kembali; cocok 100% `4120` di Wave 1). |

### 6.3 Evaluasi `SWL_ASAS -> 2120` (`BillingTypeSeeder.php:L58-68`)

- **Bukti Kode Aktual:** Di antara 4 `BillingType` bawaan (`IURAN_RUTIN`, `SYAHRIYAH`, `SWL_ASAS`, `IURAN_SISWA`), hanya `SWL_ASAS` yang memetakan `target_account_id` ke `2120` (*Alokasi ASAS — Fund Liability*) alih-alih `4100`.
- **Konsekuensi Teknis & Akuntansi:** Berdasarkan `AGENTS.md` §1, seluruh akun `21xx` adalah akun kontrol eksklusif **Fund Subledger (`FundGlReconciliationService`)** dan diblokir untuk jurnal manual (`AD-F05`). Jika `InvoiceService::issue()` mengkredit `2120` langsung untuk piutang yang **belum lunas** dan **belum mempunyai `Fund` / `FundAllocation` row**, maka:
  1. `FundGlReconciliationService` berpotensi mendeteksi selisih antara saldo GL `2120` dan total `fund_allocations` di `FiscalPeriodService::closePeriod()` apabila mekanisme pembentukannya tidak disinkronkan.
  2. Terjadi *recognition anomaly*: liabilitas dana mitra (`Kamad`/`FK2MI`/`MWC`/`Pengawas`) diakui sebagai kewajiban `2120` penuh meskipun faktur belum dibayar (melanggar prinsip `TITIP` / Full-Settlement Gate) dan mencampur porsi `Kas PC` + `PORSEMA` + `diskon 30%` ke dalam akun liabilitas `2120`.
- **Keputusan Wajib Accounting Owner:** Mengonfirmasi apakah `SWL_ASAS -> 2120` (1) dialihkan ke `4xxx` saat penagihan + beban/alokasi dibentuk via `AllocationPolicyEngine` setelah Full Settlement (direkomendasikan pada `Option A`), atau (2) dipertahankan sebagai pengecualian terkelola dengan penyelarasan `FundGlReconciliationService` (`Option B`).

### 6.4 Perbandingan Berbobot 3 Opsi `DEC-P22-006` & Keabsahan Siklus Pembayaran

Seluruh opsi tetap mempertahankan batas suci `JournalPostingService` yang telah terverifikasi:
1. **Direct Identified Payment:** `Dr Bank (11xx) / Cr Piutang (1210)` (`+ Cr 2200` bila overpayment).
2. **Unapplied Cash Receipt:** `Dr Bank (11xx) / Cr Unapplied Cash (2200)`.
3. **Later Credit Allocation:** `Dr Unapplied Cash (2200) / Cr Piutang (1210)` (`ZERO` debit Bank ganda, dikawal `UnappliedCashGlVerifier`).
4. **Full Settlement (`PAID`):** Membuka `settlement_gate_status` dari `waiting_settlement` ke `eligible` via `AllocationCalculationService::releaseGatesForPaidReceivable()` (`0` jurnal GL otomatis langsung; pembebanan/pencairan mengikuti modul Fund/pencairan terotorisasi).

| Opsi `DEC-P22-006` | Excel Fit (30%) | Anti-Error (20%) | Akuntansi (15%) | UX Staf (15%) | Low Regresi (15%) | Wave 1 Ready (5%) | Total Skor |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Option A** — *Price Build-Up* Non-GL di Katalog; Faktur `Dr 1210 / Cr 4xxx`; Hak alokasi via `AllocationPolicyEngine` pasca `PAID` *(disertai review `SWL_ASAS -> 2120`)* | 4 | 5 | 5 | 5 | 4 | 4 | **4.50** |
| **Option C** — Tunda seluruh produk ber-alokasi/diskon `30%` ke Wave 2 (`P1-04`); Wave 1 hanya jual putus `4xxx` (`MOPDIK`, `Buku Ke-NU-an`, `SAKOMA`/single-COA) | 3 | 5 | 5 | 3 | 5 | 5 | **4.10** |
| **Option B** — Split GL `4xxx` & `21xx` langsung pada `InvoiceService::issue()` di Wave 1 | 5 | 2 | 2 | 3 | 1 | 1 | **2.85** |

**Rekomendasi untuk Accounting Owner:** **`RECOMMEND OPTION A`** *(dengan catatan apabila Accounting Owner belum ingin mengkaji ulang `SWL_ASAS -> 2120` dan perlakuan `30% diskon` / `Seni PJOK` sebelum `P22.2` dimulai, pilih **`OPTION C`** sebagai pagar pengaman Wave 1 sehingga tidak ada penundaan pada `P22.1`–`P22.4` untuk produk single-COA)*.

---

## 7. Analisis Cross-Product Dependencies & Sequence Implementation

1. **`P22.1` (`P1-01`: Master Terpadu Madrasah & Tahun Ajaran):** Tidak bergantung pada `DEC-P22-006`. Wajib menyelesaikan 7 keputusan PO (`DEC-W1-01..04`, `DEC-P22-001..003`). Menjadi fondasi `counterparties` (bersih dari duplikat `506` varian), jenjang `RA..SMK`, dan `academic_years` untuk seluruh subfase berikut.
2. **`P22.2` (`P1-02`: Katalog Produk & Tarif Multi-Unit / Grade-Band):** Bergantung pada `P22.1` (profil jenjang termasuk `RA`), penutupan bug **`H-01`** (`TariffVersion.php:8`) & **`H-02`** (`InvoiceService::updateDraft()`), serta keputusan **`DEC-P22-004`**, **`DEC-P22-005`**, **`DEC-P22-007`**, **`DEC-W1-09`**, dan **HARD GATE Accounting Owner `DEC-P22-006`**.
3. **`P22.3` (`P1-03 Core`: General Program Billing):** Bergantung pada `P22.1` + `P22.2` (katalog & tarif aktif siap ditagih) serta keputusan **`DEC-P22-008`**, **`DEC-W1-06`**, **`DEC-W1-07`**, **`DEC-P22-009`**, dan disposisi `H-03`/`H-04`/`H-05`.
4. **`P22.4` (`P1-03 PDF`: Faktur Tagihan PDF):** Bergantung pada `P22.3` (struktur item & program tagihan), `P22.1` (identitas & BRIVA `CONF-17`), dan keputusan **`DEC-W1-08`**, **`DEC-P22-010`**.

---

## 8. Validasi Kembali Prioritas Pengembangan (Berdasarkan Bukti Excel)

1. **Prioritas #1 (`P22.1` — Master Madrasah & TA):** Urutan tertinggi secara mutlak karena tanpa master madrasah + alias yang terpadu, impor/penagihan dari 17 sheet akan langsung mengulang kekacauan `506` varian nama (`126` salah ketik) ke dalam subledger `1210`.
2. **Prioritas #2 (`P22.2` & `P22.3` dengan Gerbang Aman `DEC-P22-005 = Option A`):** Mendahulukan produk komersial / single-COA (`MOPDIK`, `Buku Ke-NU-an`, `SAKOMA`/single-COA, plus `Buku Ramadhan`/`LKS` bila kebijakan harga bersihnya disepakati) jauh lebih cepat menurunkan ketergantungan Excel dibandingkan menahan seluruh Wave 1 demi menuntaskan kompleksitas `Layer 2` & `diskon cetak 30%` pada `Modul MI` dan `Naskah Tes`.
3. **Prioritas #3 (Wave 2 `P1-04` & `P1-05`):** Penyelarasan penuh `Beneficiary Master` (`DEC-W1-04`) dan otomatisasi pencairan `Kamad/FK2MI/Pengawas/MWC` (`2026.xlsx`) diletakkan tepat sesudah katalog dan penagihan massal berjalan stabil di `P22.3`.

---

## 9. Cross-Check terhadap Kapabilitas Aplikasi Eksisting

| Kebutuhan Terbukti Excel | Status Aplikasi Aktual (Terverifikasi Source Code) | Celah / Temuan Teknis | Keputusan Penentu |
|---|---|---|---|
| **Jenjang `RA` + Sekolah Umum (`SD/SMP/SMA/SMK`)** | [`SchoolLevel.php:L7-29`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/SchoolLevel.php#L7-L29) **SUDAH MENDUKUNG** `ALL`, `RA`, `MI`, `SD`, `MTS`, `SMP`, `MA`, `SMA`, `SMK`. | Belum dipakai di seeder/UI SK & Master Terpadu; `BillingTypeSeeder` baru untuk `IURAN_SISWA` MI/MTs/MA. | `DEC-P22-002`, `DEC-P22-004` |
| **Normalisasi Nama & Alias Madrasah (`506` Varian)** | `CounterpartyAlias` & `TuitionImportService::normalizeSchoolKey()` (`L714-725`) **SUDAH ADA**. | `CounterpartyService::create()` belum mewajibkan cek kemiripan nama & onboarding satu transaksi (`Counterparty + SchoolProfile + BRIVA`). | `DEC-P22-002` |
| **Penutupan Tahun Pelajaran** | [`AcademicYearService.php:L61-67`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/AcademicYearService.php#L61-L67) mengelola `is_active`; `2026_12_15_100000:L43-56`. | Kolom **`is_closed` belum ada** di `academic_years` (`H-06`). | `DEC-W1-01`, `DEC-P22-001` |
| **Tarif Multi-Unit, Grade-Band & Override** | [`TariffVersion.php:L8-50`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/TariffVersion.php#L8-L50) ada namun **`H-01` OPEN**: mengimpor `App\Models\Organization` yang salah & tanpa `BelongsToTenant`. | Tidak memiliki entitas `catalog_products`, `unit_measure`, `grade_band`, `counterparty_id` override, dan rincian non-GL `tariff_components`. | `DEC-P22-004`, `H-01` |
| **Pemetaan `Program` (`PORSEMA`, `SAKOMA`, dll.)** | `programs` ada di `MasterDataSeeder`, dan `journal_lines.program_id` dijaga oleh `JournalPostingService::reverse()`. | `receivables`, `invoice_items`, dan `billing_types` **belum memiliki `program_id`** (`H-06`). | `DEC-P22-007` |
| **General Program Billing Massal** | [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php) & `InvoiceService.php` (`updateDraft()` **`H-02` OPEN**). | **`H-03`** (`school_level` vs `school_level_filter`), **`H-04`** (tanpa `idempotency_key`), **`H-05`** (`enrollment_id NOT NULL` + `IURAN_SISWA` hardcode `L548`). | `DEC-P22-008`, `DEC-W1-06`, `DEC-W1-07` |
| **Full-Settlement Gate (`TITIP` vs `LUNAS`) & Alokasi** | `AllocationPolicyService`, `AllocationCalculationService`, `PaymentAllocationEngine`, `CreditBalanceService` (`714+` -> `875` tests PASS). | `BillingTypeSeeder::SWL_ASAS -> 2120` (**anomali COA control `21xx`**); skema split `4xxx/21xx` vs `30%` diskon belum diputuskan AO. | `DEC-P22-006` (`AO`) |
| **Faktur PDF & BRIVA `CONF-17`** | `barryvdh/laravel-dompdf`, `chillerlan/php-qrcode`, `PdfReportExporter.php`, `PayrollSlipPdfService.php` tersedia; `SchoolProfile` punya `briva_number` (`L30-35`). | Belum ada template `InvoicePdfService` + endpoint cetak single/batch invoice (`P22.4`). | `DEC-W1-08`, `DEC-P22-010` |

---

## 10. Matriks Rekomendasi Final (`18` Actionable Items)

> **Catatan Status Tegas:** Kolom Status Agen hanya memakai **`RECOMMEND OPTION A` / `RECOMMEND OPTION B` / `RECOMMEND OPTION C` / `RECOMMEND DEFER` / `NEEDS OWNER CLARIFICATION` / `INSUFFICIENT EXCEL EVIDENCE`**. Kolom Status Owner tetap **`PENDING`**.

| No. | Decision ID | Authority | Topik | Rekomendasi Agen | Opsi Utama | Skor | Confidence | Status Owner |
|---:|---|---|---|---|---|---:|---|---|
| 1 | `DEC-W1-01` | PO | Academic Year Active Policy | `RECOMMEND OPTION A` | `Option A` | 4.70 | `HIGH` | `PENDING` |
| 2 | `DEC-W1-02` | PO | NPSN/NSM Identifier Policy | `RECOMMEND DEFER` | `DEFER` *(alt: Opt B)* | 4.55 | `HIGH` | `PENDING` |
| 3 | `DEC-W1-03` | PO | Madrasah Organization Ownership | `RECOMMEND OPTION A` | `Option A` | 4.95 | `HIGH` | `PENDING` |
| 4 | `DEC-W1-04` | PO | Beneficiary Master Scope | `RECOMMEND OPTION A` | `Option A` | 4.55 | `HIGH` | `PENDING` |
| 5 | `DEC-W1-06` | PO | One Product vs Multi-Product Batch | `RECOMMEND OPTION A` | `Option A` | 4.80 | `HIGH` | `PENDING` |
| 6 | `DEC-W1-07` | PO | Partial Failure Semantics | `RECOMMEND OPTION A` | `Option A` | 4.85 | `HIGH` | `PENDING` |
| 7 | `DEC-W1-08` | PO | PDF Delivery Scope | `RECOMMEND OPTION A` | `Option A` | 4.65 | `HIGH` | `PENDING` |
| 8 | `DEC-W1-09` | PO | Discount Policy | `RECOMMEND OPTION A` | `Option A` | 4.65 | `HIGH` | `PENDING` |
| 9 | `DEC-P22-001` | PO | Academic Year Closing Policy | `RECOMMEND OPTION A` | `Option A` | 4.95 | `HIGH` | `PENDING` |
| 10 | `DEC-P22-002` | PO | Atomic Madrasah Workflow & Dup Guard | `RECOMMEND OPTION A` | `Option A` | 4.85 | `HIGH` | `PENDING` |
| 11 | `DEC-P22-003` | PO | Master Navigation (`/master-data`) | `RECOMMEND OPTION A` | `Option A` | 4.65 | `HIGH` | `PENDING` |
| 12 | `DEC-P22-004` | PO | Catalog / Unit / Grade Band / Override | `RECOMMEND OPTION B` | `Option B` | 4.65 | `HIGH` | `PENDING` |
| 13 | `DEC-P22-005` | PO | Initial Product Release Scope | `RECOMMEND OPTION A` | `Option A` | 4.65 | `HIGH` | `PENDING` |
| 14 | `DEC-P22-007` | PO | `program_id` Mapping on Receivable/GL | `RECOMMEND OPTION A` | `Option A` | 4.65 | `HIGH` | `PENDING` |
| 15 | `DEC-P22-008` | PO | General Billing Architecture | `RECOMMEND OPTION B` | `Option B` | 4.55 | `HIGH` | `PENDING` |
| 16 | `DEC-P22-009` | PO | Batch Cancellation & Reversal | `RECOMMEND OPTION B` | `Option B` | 4.55 | `HIGH` | `PENDING` |
| 17 | `DEC-P22-010` | PO | PDF Draft / Batch / Reprint Scope | `RECOMMEND OPTION A` | `Option A` | 4.80 | `HIGH` | `PENDING` |
| 18 | `DEC-P22-006` | **AO Only** | Price Build-Up COA `4xxx` vs `21xx` & `SWL_ASAS` | `RECOMMEND OPTION A` *(alt aman: Opt C)* | `Option A` *(alt: Opt C)* | 4.50 | `MEDIUM` *(butuh konfirmasi AO atas `30%`/`2120`)* | `PENDING` |

*(Catatan: `DEC-W1-05` tetap berstatus `HISTORICAL PARENT — DECOMPOSED` dan tidak dihitung ganda, sejalan dengan `P22.0-S` §10.)*

---

## 11. Usulan Prioritas & Urutan Keputusan

- **Kelompok A — Memblokir `P22.1` (Putuskan Sekarang, Seluruhnya Kewenangan PO):** `DEC-W1-01`, `DEC-W1-02`, `DEC-W1-03`, `DEC-W1-04`, `DEC-P22-001`, `DEC-P22-002`, `DEC-P22-003` (**7 keputusan**). Bukti Excel seluruhnya sudah **`HIGH`** sehingga `P22.1` tidak terblokir oleh `DEC-P22-006`.
- **Kelompok B — Memblokir `P22.2` (`DEC-P22-006` oleh AO + `4` Keputusan PO):** `DEC-P22-006` (**AO Only** — gerbang utama akuntansi), `DEC-P22-004`, `DEC-P22-005`, `DEC-P22-007`, `DEC-W1-09` (plus penutupan bug teknis `H-01` & `H-02`).
- **Kelompok C — Memblokir `P22.3` (`4` Keputusan PO + Disposisi `H-03`–`H-05`):** `DEC-P22-008`, `DEC-W1-06`, `DEC-W1-07`, `DEC-P22-009` + ketetapan PO mengenai perbaikan `H-03`/`H-04` pada legacy Tuition Batch.
- **Kelompok D — Memblokir `P22.4` (`2` Keputusan PO):** `DEC-W1-08`, `DEC-P22-010`.

---

## 12. Daftar Pertanyaan Klarifikasi Lanjutan (Terpisah Per Peran)

### A. Kepada Product Owner (`PO`)
1. Pada **`DEC-W1-02`**, apakah PO menyetujui penundaan (`DEFERRED BY OWNER`) kolom `NPSN`/`NSM` keluar dari `P22.1`, ataukah memilih `Option B` (kolom opsional nullable langsung di `P22.1`)?
2. Untuk produk dengan varian pengecualian mapel (`Modul S1/S2` tanpa B.Inggris & B.Jawa `-8.000`, atau *Hanya Ke-NU-an* `13.000`) dan harga per madrasah (`MI Sultan Agung 43.000`), apakah operator diizinkan membuat **produk varian** di `P22.2` dan **tarif override** di tingkat madrasah?
3. Pada **`P22.3` (`H-03` & `H-04`)**, selain membangun Program Billing (`Option B`), apakah bug legacy `TuitionBillingBatchService` (`school_level` filter & `idempotency_key`) ikut diperbaiki dalam sprint `P22.3`?
4. Terkait **`REKAP PEKERJAAN!B11:F28`**, apakah `Batik Siswa/Guru`, `Legalisir SK`, `Revisi SK`, dan `SK Kepala` direncanakan masuk katalog Wave 1 atau Wave 2?

### B. Kepada Accounting Owner (`AO`)
1. Pada **`DEC-P22-006`**, apakah AO menetapkan **`Option A`** (seluruh faktur terbit mengkredit pendapatan `4xxx` sesuai klasifikasi produk, sedangkan porsi penerima/vendor diselesaikan lewat `AllocationPolicyEngine` & Fund pasca pelunasan), **`Option C`** (tahan produk ber-alokasi/diskon 30% ke Wave 2; Wave 1 hanya jual putus `4xxx`), atau **`Option B`** (split GL di faktur)?
2. Bagaimana ketetapan resmi AO atas **`BillingTypeSeeder::SWL_ASAS -> 2120`**: dipindah ke `4xxx` (agar akun kontrol `2120` murni milik Fund Subledger setelah lunas), atau dipertahankan di `2120`?
3. Bagaimana perlakuan akuntansi resmi atas **komponen internal tersembunyi** (`Save Percetakan I/II`, selisih kontrak riil BUMNU `19.000 vs 17.000`, dan **diskon cetak `30%`** Naskah PAS/PAT MI): diakui sebagai bagian pendapatan/surplus bersih PC LP Ma'arif (`4xxx`), ataukah dibukukan sebagai cadangan terikat (`21xx`)?
4. Untuk **SK Guru (`Pemb. SK 2026`)**, apakah pencatatan `100%` ke `4103`/`4110` saat ini (tanpa liabilitas di Jurnal Umum bagi porsi `50%` milik MWC/Sekretariat/Kamad/Pengurus) tetap dibiarkan sampai Wave 2 atau harus segera dipisahkan?
5. Bagaimana perlakuan atas saldo pool alokasi yang negatif di Excel (`2. BUKU RAMADHAN!N182 = -420.000`, `O182 = -230.000`) sebagai syarat rule validasi aplikasi (`strict >= 0` vs izin dana talangan kas PC)?

### C. Kepada Operator Keuangan / Bendahara
1. Pada `13. MODUL S1!ALOKASI!H50:K56`, `6` editor masih menerima `Rp 500.000` dengan rekening bank personal beserta `STAFF 4 = Rp 800.000` (`total Rp 3.800.000`), sementara `N182:O182` di Buku Ramadhan bernilai negatif — bagaimana alur pencairan kas sementara (talangan) saat realisasi mendahului pelunasan madrasah?
2. Untuk order fisik LKS S2 (`page 1` `5.436` vs `DUTA AKSARA` `5.250` vs `TAGIHAN` `5.038`) dan LKS S1 (`2` MTs `"tidak pesan"`), angka mana yang sebenarnya harus menjadi *golden source* ketika madrasah batal atau tidak mengambil barang?
3. Di **`2. REKAP SETORAN KONTRIBUSI KE PCNU.xlsx`**, bagaimana alur persetujuan dan dasar penentuan kontribusi rutin `Rp 6.500.000/bulan` vs kegiatan ad-hoc `PD PKPNU` (`Rp 40.000.000`)?

### D. Kepada Pengurus / Penerima Alokasi (`FK2MI`, `FK2MTs`, `Kamad`, `MWC`, `Bidmi`)
1. Apakah transparansi dua lapis (`HARGA MODUL!A30:A31`: hanya Layer 1 hijau yang diinformasikan ke madrasah) masih tetap diberlakukan sebagai kebijakan resmi organisasi untuk tampilan faktur PDF `P22.4`?
2. Pada `Bid. MI` (`75%` ke Pelaksana / `1,2jt` Sekretariat / sisanya Cadangan di `13. MODUL S1!ALOKASI!AB5:AD8`) dan `Manajemen` (`4` penerima dibagi rata di `12. MODUL S2!ALOKASI!AI26`), apakah porsi internal tersebut tetap membutuhkan sub-split otomatis di Wave 2?

---

## 13. Insufficient Evidence & Ambiguity Register

| Kode | Topik yang Masih Ambigu / Bukti Tidak Cukup | Bukti Terbatas yang Ditemukan | Dampak ke Keputusan |
|---|---|---|---|
| `AMB-01` | **Subledger Modul MI S2 25/26 vs Realisasi Juli (`OBR-ALOK-03`)** | `12. PIUTANG MODUL SEMESTER 2 2025-2026.xlsx` ditemukan di `Sumber/`, tetapi angka realisasi Juli (`Rp 50.286.700`) & alokasi `BUMNU/Duta Aksara/Manajemen` lintas tahun membutuhkan rekonsiliasi historis terhadap `7. JULI 2026`. | Tidak memblokir `P22.1`, ditandai di `P0-08 DEFERRED` (bukan gate Wave 1). |
| `AMB-02` | **Dasar Tertulis Diskon Cetak `30%` & Harga Kontrak Riil BUMNU** | Angka `0.3` / `0.7` (`PAS ASAS!Y282:Z283`) & `17.000 vs 19.000` (`Modul S1!AI191`) tampak dari rumus sheet, tetapi surat perjanjian percetakan tertulis tidak ada di `Sumber/`. | Memengaruhi kejelasan `DEC-P22-006` (`Option A` vs `Option C`). |
| `AMB-03` | **Aturan Alokasi SK Kepala, Batik, Legalisir & Revisi SK (`OBR-ALOK-02`)** | Tarif tercantum di [`REKAP PEKERJAAN.xlsx!C11:E28`](file:///d:/apss-source/Keuangan%20maarif/Sumber/REKAP%20PEKERJAAN.xlsx) dan saldo di `RKR!E17`, tetapi persentase/penerima alokasi tidak ada di Excel manapun. | Tidak masuk initial Wave 1 kecuali tarif single-COA; butuh klarifikasi PO/AO. |
| `AMB-04` | **Kontribusi Kelembagaan ke PCNU (`Rp 6,5jt/bln` vs `PD PKPNU`)** | Tercatat transfer historis di `2. REKAP SETORAN KONTRIBUSI KE PCNU.xlsx`, tanpa rumus persentase keterkaitan ke pendapatan produk. | Bukan bagian modul penagihan madrasah `Wave 1`. |
| `AMB-05` | **Skema Biaya Admin Bank / BRIVA Fee** | Tidak ditemukan kolom potongan biaya admin per transaksi BRIVA pada `17` subledger piutang (hanya rekapan bruto pelunasan madrasah). | Tidak memblokir `P22.1`–`P22.4` (biaya bank masuk mutasi bank rekonsiliasi). |
| `AMB-06` | **Sinkronisasi Penolakan Barang LKS S1/S2 (`5.436` vs `5.250` vs `5.038`)** | 3 sheet memberi 3 angka berbeda dan `3. LKS S1!MA'ARIF!H15:H16` bertentangan dengan `TAGIHAN!K49`. | Memvalidasi perlunya `DEC-W1-07 = Option A` & penghentian copy-paste antar-sheet. |

---

## 14. Konsekuensi Keputusan terhadap Wave 1 (`P22.1`–`P22.4`)

- **Jika seluruh `7` rekomendasi PO Kelompok A diterima:** `P22.1` langsung bersih untuk diotorisasi setelah penandatanganan PO di `P22.0-S`, mengonsolidasikan Master Madrasah (`RA..SMK`) + BRIVA + alias di `/master-data`, menambah `academic_years.is_closed` (`DEC-P22-001`), dan **menunda** migrasi `NPSN`/`NSM` (`DEC-W1-02 = DEFERRED BY OWNER`) tanpa menghambat `P22.2`–`P22.4`.
- **Jika Accounting Owner memilih `DEC-P22-006 = Option A`:** `P22.2` dapat memodelkan seluruh produk dalam `catalog_products` + `tariff_components` (non-GL untuk transparansi internal Layer 1/Layer 2), sementara faktur tetap memposting `Dr 1210 / Cr 4xxx` via `InvoiceService` dan hak alokasi tetap terpusat di `AllocationPolicyEngine`. Jika Accounting Owner memilih **`Option C`**, produk beralokasi kompleks & `30%` diskon tetap berada di luar katalog faktur Wave 1.
- **Jika PO memilih `DEC-P22-008 = Option B`:** Jalur `IURAN_SISWA` Phase 17 tetap terlindungi secara struktural sementara Program Billing memiliki staging batch sendiri di atas 1 `InvoiceService` dan 1 GL `JournalPostingService`, tetap mewajibkan full shared-service regression & keputusan eksplisit atas `H-03`/`H-04`.

---

## 15. Wave 0 Carryover & Guardrail Preservation

Seluruh pembatasan dan backlog yang tercatat dalam [`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md) serta [`P22_0S`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S_PRODUCT_OWNER_ACCOUNTING_OWNER_DECISION_SIGN_OFF.md) §19 dipelihara 100% utuh:
- **`P0-08`:** Tetap **`DEFERRED — HISTORICAL JULY 2026 ACCOUNTING ACTIVITY — OUTSIDE CURRENT DEVELOPMENT SCOPE`**. Tidak ada penutupan buku Juli 2026 maupun koreksi saldo historis yang dilakukan dari analisis Excel ini.
- **`F-P215C-03`, `F-P215C-04`, `F-P215D-CL-01`, `F-P215D-CL-02`, `OBS-D04-01`, `BL-P215C-API`:** Tetap terbuka sebagai backlog terpisah dan tidak tersentuh.
- **Permanently Out-of-Scope (`R14/L3`):** **`RINCIAN MAKMUR`** (yang masih muncul sebagai 1 sheet di `6. JUNI` & `7. JULI 2026.xlsx`) tetap dikecualikan mutlak dari aplikasi, skema, migrasi, layanan, dan pengujian.

---

## 16. Matriks Penerimaan `P22.0-S1` (`E-01`–`E-22`)

| ID | Acceptance Criteria | Result | Evidence |
|---|---|---|---|
| **E-01** | Seluruh `17` workbook Excel di `Sumber/` + `JULI_2026_GOLDEN.xlsx` diinventarisasi langsung | **PASS** | Section 3 (`18` workbooks, `149` sheets, `31.392` formulas, `192` error cells terverifikasi langsung) |
| **E-02** | `0` perubahan pada file `.xlsx` asli | **PASS** | `git status --short` bersih pada `Sumber/` & `fixtures/`; pembacaan OOXML read-only |
| **E-03** | Setiap temuan mencantumkan `[Workbook] > [Sheet] > [Cell/Range]` | **PASS** | Section 3, 4, 5, 6, 12, 13 seluruhnya memakai referensi eksak sel/range |
| **E-04** | Audit formula, nilai kosong, dan `#REF!`/`#VALUE!` lengkap | **PASS** | Section 4.1 (`0` empty cached formulas; `192` error cells dirinci persis per workbook/sheet/sel) |
| **E-05** | Hasil scan `NPSN`, `NSM`, `BRIVA` pada semua sheet akurat | **PASS** | Section 1 & 4.4 (`npsn=0`, `nsm=0`, `briva=369` hanya metode/SOP; `rincian_makmur=0` pada data piutang) |
| **E-06** | Analisis duplikasi & variasi penulisan nama madrasah nyata | **PASS** | Section 4.4 (`506` exact lowercase keys, `486` klaster normalized, `126` kunci bervariasi format) |
| **E-07** | Analisis model harga, `Layer 1 vs Layer 2`, grade-band, unit, & override | **PASS** | Section 4.2, 4.3, 4.4 & 6.2 (`Rp 4rb` s.d. `Rp 1,61jt`, `HARGA MODUL!A30:A31`, `-8k/-10k/-14k`, `13k`, `43k`) |
| **E-08** | Analisis `Allocation Models`, `TITIP`, vendor advance, & multi-invoice | **PASS** | Section 4.5 (`ALOKASI!TITIP`, `104` `"sudah"` di `2026.xlsx`, DP/70% Kelud, cicilan Jeruklegi, overpayment Banjareja) |
| **E-09** | Analisis individu lengkap **8 pertanyaan wajib** untuk **17 PO items** | **PASS** | Section 5 (`#1 DEC-W1-01` s.d. `#17 DEC-P22-010`) |
| **E-10** | Analisis mendalam **`DEC-P22-006`** (**AO Only**) beserta simulasi komponen & `SWL_ASAS` | **PASS** | Section 6.1–6.4 (tabel simulasi `13` baris produk, analisis `SWL_ASAS -> 2120`, 3 opsi AO) |
| **E-11** | Pembobotan eksplisit (`30/20/15/15/15/5`, skala `1–5`) untuk semua keputusan | **PASS** | Section 5 (semua `17` tabel skor PO) & Section 6.4 (tabel skor AO `DEC-P22-006`) |
| **E-12** | Tingkat kepercayaan (`HIGH`/`MEDIUM`/`LOW`/`INSUFFICIENT`) untuk semua `18` item | **PASS** | Tercantum di Section 5, 6.4, dan Matriks Section 10 |
| **E-13** | Pemisahan mutlak event `Direct`, `Unapplied 2200`, `Later Credit`, & `Full-Settlement` | **PASS** | Section 6.4 (zero double Bank debit; gate `waiting_settlement -> eligible` pasca `PAID`) |
| **E-14** | Cross-check ke source code aplikasi aktual (`H-01`–`H-06`, `SchoolLevel`, `TariffVersion`) | **PASS** | Section 9 (`BillingType.php`, `SchoolLevel.php`, `SchoolProfile.php`, `TariffVersion.php`, `AcademicYearService.php`, `TuitionBillingBatchService.php`, `AllocationPolicyService.php`) |
| **E-15** | Penggunaan status agen yang sah pada Matriks Rekomendasi Final (`18` baris) | **PASS** | Section 10 (`14` `RECOMMEND OPTION A`, `2` `RECOMMEND OPTION B`, `1` `RECOMMEND DEFER`, `1` AO `RECOMMEND OPTION A` + Owner `PENDING`) |
| **E-16** | `DEC-W1-05` parent tidak dihitung ganda (`17 + 1 = 18`) | **PASS** | Section 10 (`18` baris actionable; catatan eksplisit `DEC-W1-05 = HISTORICAL PARENT`) |
| **E-17** | Zero fabricated owner approvals & label jelas `RECOMMENDATION ONLY` | **PASS** | Header dokumen, Section 5, Section 6, Section 10, Section 18 (`0/18` disahkan) |
| **E-18** | Daftar pertanyaan terpisah untuk PO, AO, Operator, dan Pengurus/Penerima | **PASS** | Section 12 (kelompok A, B, C, D terpisah tegas) |
| **E-19** | Register `Insufficient Evidence & Ambiguity` terdokumentasi jujur | **PASS** | Section 13 (`AMB-01` s.d. `AMB-06`) |
| **E-20** | Carryovers Wave 0 & `P0-08 DEFERRED` tetap terjaga | **PASS** | Section 15 |
| **E-21** | Hanya 1 dokumen baru dibuat; 0 mutasi source, test, migration, DB, & dokumen prior | **PASS** | Section 2 & Section 17 (`main @ 3c97ef9...`, `73` migrations, `git diff` prior docs = 0) |
| **E-22** | Final Hard Stop ditegakkan penuh tanpa memulai `P22.1` | **PASS** | Section 23 (**FINAL HARD STOP**) |

---

## 17. Integritas Git, Database & Lingkungan Kerja

- **Branch & HEAD:** `main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309`.
- **Jumlah Migrasi:** `73` (unchanged).
- **Mutasi Kode / Test / Config / Dokumen Lama:** `0` file diubah (`P22.0` s.d. `P22.0-S`, `WAVE_1_...`, `OPEN_DECISIONS.md`, `PHASE_21_FINAL_SIGN_OFF_REPORT.md`, serta seluruh `.xlsx` asli tetap utuh).
- **Akses / Mutasi Database:** `0` perintah database atau koneksi ke `maarif_keuangan` maupun `maarif_keuangan_test` dijalankan selama `P22.0-S1`.
- **Commit / Push / Checkout:** `0` perintah mutasi Git dilakukan.

---

## 18. Pemisahan Rekomendasi vs Persetujuan Resmi

Dokumen ini menegaskan batas kewenangan tata kelola:
- Seluruh skor dan pilihan dalam dokumen ini berstatus **`RECOMMENDATION ONLY — NOT AN OWNER APPROVAL`**.
- Pengisian keputusan resmi Product Owner (`17` item) dan Accounting Owner (`DEC-P22-006`) **wajib** dilakukan ke dalam register [`P22_0S_PRODUCT_OWNER_ACCOUNTING_OWNER_DECISION_SIGN_OFF.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S_PRODUCT_OWNER_ACCOUNTING_OWNER_DECISION_SIGN_OFF.md) berdasarkan persetujuan eksplisit dari pemilik kewenangan masing-masing.

---

## 19. Kesimpulan Analitis Berbasis Bukti Excel

Data sumber asli Excel membuktikan bahwa kompleksitas terbesar sistem keuangan LP Ma'arif NU PCNU Cilacap bukanlah transaksi penagihan dasar, melainkan:
1. **Fragmentasi identitas madrasah** (`506` varian ejaan tanpa `NPSN`/`NSM`, ketiadaan profil sekolah terpadu, dan kebutuhan jenjang `RA` + sekolah umum).
2. **Keanekaragaman tarif & struktur harga dua lapis** (`grade-band`, `per_eksemplar`, `flat`, pengurang mapel, custom order, serta pos tersembunyi `"Cetak Modul"`).
3. **Keterkaitan ketat pelunasan penuh (`LUNAS`/`TITIP`) sebelum alokasi dilepas**, bertolak belakang dengan uang muka percetakan dan *diskon 30%* pada naskah ujian.
4. **Ketidaksinkronan manual antar-sheet** (`192` error `#REF!`/`#VALUE!` dan `3` total divergen pada LKS S2) yang menuntut satu sumber kebenaran digital di atas `InvoiceService` dan `JournalPostingService`.

Oleh karena itu, rangkaian rekomendasi **`Option A`/`Option B`/`DEFER`** di atas memfokuskan `P22.1` pada fondasi identitas yang bersih tanpa memaksakan `NPSN`/`NSM`, mengunci batas akuntansi `DEC-P22-006` bersama Accounting Owner sebelum produk kompleks rilis, dan melindungi jalur iuran siswa Phase 17 melalui staging General Program Billing di atas satu inti akuntansi tunggal.

---

## 20. Langkah Tindak Lanjut bagi Owner (Tanpa Otorisasi Otomatis)

1. **Product Owner** meninjau `17` rekomendasi pada Section 5 & Section 10 serta menjawab 4 klarifikasi di Section 12.A (terutama `7` keputusan gerbang `P22.1`), lalu mengesahkannya pada [`P22_0S`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S_PRODUCT_OWNER_ACCOUNTING_OWNER_DECISION_SIGN_OFF.md).
2. **Accounting Owner** meninjau Section 6 (termasuk tabel simulasi `13` produk & temuan `SWL_ASAS -> 2120` serta diskon cetak `30%`), menjawab 5 pertanyaan di Section 12.B, lalu menetapkan opsi resmi **`DEC-P22-006` (`Option A`/`B`/`C`)** di [`P22_0S`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S_PRODUCT_OWNER_ACCOUNTING_OWNER_DECISION_SIGN_OFF.md) §8.
3. **Product Owner** menerbitkan **Otorisasi Implementasi Tertulis Terpisah** khusus untuk memulai `P22.1` setelah Scope Freeze terkonfirmasi.

---

## 21. Ringkasan Kesiapan Keputusan `P22.1` vs `P22.2`–`P22.4`

| Subfase | Keputusan Wajib | Kesiapan Bukti Excel | Status Kesiapan Keputusan Sekarang |
|---|---|---|---|
| **`P22.1` (Master Madrasah & TA)** | `7` PO (`DEC-W1-01..04`, `DEC-P22-001..003`) | **`HIGH` (`7/7`)** | **SIAP DIPUTUSKAN PO SEKARANG** *(zero ketergantungan pada `DEC-P22-006`)* |
| **`P22.2` (Katalog & Tarif)** | `4` PO + `1` AO (`DEC-P22-006`) + `H-01`/`H-02` | `HIGH` (PO), `MEDIUM` (`DEC-P22-006`) | **MENUNGGU KEPUTUSAN AO `DEC-P22-006` & KLARIFIKASI `30%` / `SWL_ASAS`** |
| **`P22.3` (Program Billing Core)** | `4` PO (`DEC-P22-008`, `DEC-W1-06/07`, `DEC-P22-009`) + `H-03..05` | **`HIGH` (`4/4`)** | **SIAP DIPUTUSKAN PO**, pelaksanaan tetap menunggu `P22.1` & `P22.2` |
| **`P22.4` (Faktur PDF)** | `2` PO (`DEC-W1-08`, `DEC-P22-010`) | **`HIGH` (`2/2`)** | **SIAP DIPUTUSKAN PO**, pelaksanaan tetap menunggu `P22.3` |

---

## 22. Penolakan Tegas terhadap Mutasi Sistem

Selama tahap `P22.0-S1`, **tidak ada** baris kode, migration, test, seeder, file konfigurasi, file `.xlsx` asli, file dokumentasi sebelumnya, maupun baris database yang dimodifikasi, dan **tidak ada** implementasi `P22.1` atau fase berikutnya yang dimulai secara sepihak.

---

## 23. Final Hard Stop

**FINAL HARD STOP — `P22.0-S1` COMPLETE.**  
- Dokumen analisis berbasis bukti Excel telah disusun secara objektif pada [`docs/roadmaps/P22_0S1_EXCEL_DRIVEN_OWNER_DECISION_RECOMMENDATIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S1_EXCEL_DRIVEN_OWNER_DECISION_RECOMMENDATIONS.md).  
- Status seluruh **`18` keputusan** tetap **`PENDING`** menunggu pengesahan eksplisit **Product Owner (`17` item)** dan **Accounting Owner (`DEC-P22-006`)**.  
- **Implementasi `P22.1` ditahan mutlak** sampai keputusan resmi disahkan dan otorisasi implementasi terpisah diterbitkan oleh Product Owner.
