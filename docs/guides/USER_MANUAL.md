# Panduan Pemakaian Aplikasi (User Manual)
## Sistem Keuangan LP Ma'arif NU PCNU Cilacap

**Ditujukan Untuk:** Staff Keuangan, Sekretaris, Ketua, Pegawai Kantor/Lapangan (Absensi HP), dan Pemeriksa Laporan  
**Mata Uang & Waktu:** Rupiah (`Rp`) presisi 2 angka di belakang koma · Jam kerja memakai waktu **WIB**

---

## Daftar Isi

1. [Aturan Penting Sebelum Mulai Bekerja](#1-aturan-penting-sebelum-mulai-bekerja)
2. [Siapa Mengerjakan Apa (Pembagian Tugas Pengurus & Staff)](#2-siapa-mengerjakan-apa-pembagian-tugas-pengurus--staff)
3. [Cara Masuk ke Aplikasi (Login)](#3-cara-masuk-ke-aplikasi-login)
4. [Mengenal Halaman Utama / Dashboard (`/dashboard`)](#4-mengenal-halaman-utama--dashboard-dashboard)
5. [Transaksi & Klasifikasi Bank — Unggah Rekening Koran BRI (`/transactions`)](#5-transaksi--klasifikasi-bank--unggah-rekening-koran-bri-transactions)
6. [Approval & Jurnal Umum — Termasuk Cara Input Pengeluaran Tunai (`/journals`)](#6-approval--jurnal-umum--termasuk-cara-input-pengeluaran-tunai-journals)
7. [Piutang Madrasah (`/receivables`)](#7-piutang-madrasah-receivables)
8. [Iuran Siswa & Tagihan BRIVA (`/tuition`)](#8-iuran-siswa--tagihan-briva-tuition)
9. [Absensi & Honor Staff (`/payroll`)](#9-absensi--honor-staff-payroll)
10. [Cara Absen di HP Pegawai Tanpa Login (`/pwa-absensi`)](#10-cara-absen-di-hp-pegawai-tanpa-login-pwa-absensi)
11. [Dana Terikat & Program (`/funds`)](#11-dana-terikat--program-funds)
12. [Rekonsiliasi Bank — Mencocokkan Saldo BRI & Pembukuan (`/reconciliations`)](#12-rekonsiliasi-bank--mencocokkan-saldo-bri--pembukuan-reconciliations)
13. [Laporan Keuangan Resmi & Cek Bukti Asli (`/reports`)](#13-laporan-keuangan-resmi--cek-bukti-asli-reports)
14. [Master Data & Bagan Akun COA (`/master-data`)](#14-master-data--bagan-akun-coa-master-data)
15. [Periode Pembukuan, Tutup Buku & Saldo Awal (`/periods`)](#15-periode-pembukuan-tutup-buku--saldo-awal-periods)
16. [Pengguna & Catatan Aktivitas (`/admin`)](#16-pengguna--catatan-aktivitas-admin)
17. [Pengaturan Tampilan & Ganti Kata Sandi (`/settings`)](#17-pengaturan-tampilan--ganti-kata-sandi-settings)
18. [Daftar Kode Akun Utama (COA) LP Ma'arif](#18-daftar-kode-akun-utama-coa-lp-maarif)
19. [Pertanyaan yang Sering Muncul (FAQ)](#19-pertanyaan-yang-sering-muncul-faq)

---

## 1. Aturan Penting Sebelum Mulai Bekerja

Agar pembukuan LP Ma'arif selalu rapi, seimbang, dan siap diperiksa kapan saja, aplikasi menjaga **4 aturan pokok** berikut secara otomatis:

### 1.1 Semua Pencatatan Masuk ke Buku Besar yang Sama
Setiap transaksi—baik dari rekening koran BRI, tagihan iuran madrasah, pencairan dana kegiatan, gaji/honor staff, maupun jurnal manual—akan dicatat ke dalam Buku Besar resmi dengan prinsip **Total Debit harus selalu sama dengan Total Kredit**.

### 1.2 Prinsip Periksa Berjenjang (*Pembuat & Penyetuju Harus Orang Berbeda*)
Orang yang membuat draf transaksi (**Pembuat / Maker**) **tidak bisa** menyetujui transaksi buatannya sendiri (**Penyetuju / Checker**), meskipun jabatannya Sekretaris atau Pimpinan tertinggi.
- **Contoh:** Jika Staff Keuangan membuat draf pengeluaran konsumsi rapat atau draf batch honor, maka yang menekan tombol **Setujui / Posting** wajib **Sekretaris** atau **Ketua** (akun lain).

### 1.3 Akun Khusus yang Dijaga Ketat Agar Tidak Selisih
Beberapa akun perkiraan (COA) tidak boleh diubah sembarangan lewat jurnal manual, agar rincian tagihan/dana tetap cocok 100% dengan Neraca:
- **`1210` (Piutang Madrasah):** Hanya berubah lewat menu **Piutang Madrasah** dan **Iuran Siswa**.
- **`2110`–`2150` (Alokasi Dana Khusus / Dana Terikat):** Hanya berubah lewat menu **Dana & Alokasi**.
- **`2200` (Titipan Penerimaan Belum Teridentifikasi):** Untuk uang masuk bank yang pengirimnya belum diketahui saat impor rekening koran.
- **`2300` (Utang Honor & Gaji Staff):** Terbentuk saat daftar honor disahkan dan berkurang menjadi nol saat honor dicairkan ke staff.

### 1.4 Syarat Wajib Sebelum Tutup Buku Bulanan
Periode bulan pembukuan baru bisa dikunci (**Tutup Buku**) bila keempat hal ini sudah cocok **Rp 0 selisih**:
1. Total rincian Piutang cocok dengan akun **`1210`**.
2. Total rincian Dana Program cocok dengan akun **`21xx`**.
3. Rekonsiliasi semua rekening Bank BRI pada bulan tersebut sudah selesai disetujui.
4. Total rincian Utang Honor cocok dengan akun **`2300`**.

---

## 2. Siapa Mengerjakan Apa (Pembagian Tugas Pengurus & Staff)

| Peran di Aplikasi | Tugas Utama Sehari-hari | Yang Tidak Bisa Dilakukan |
| :--- | :--- | :--- |
| **Staff Keuangan** | Mengunggah rekening koran BRI, mengelompokkan transaksi, membuat draf jurnal manual, membuat tagihan piutang & iuran siswa, menginput data siswa, merekap absensi & menghitung draf honor, mencatat alokasi/realisasi dana, menjalankan rekonsiliasi bank, melihat & mengunduh 12 laporan. | Tidak bisa menyetujui/memposting draf sendiri, membalikkan jurnal, menutup buku bulanan, atau menambah/mengubah akun pengguna. |
| **Sekretaris** *(Penyetuju Utama & Admin)* | Memeriksa dan menyetujui transaksi/jurnal dari Staff Keuangan, mengesahkan iuran siswa, honor staff & pencairannya, mengesahkan titik lokasi & perangkat HP absensi, membuka/menutup periode pembukuan, mengelola pengguna, dan memeriksa riwayat aktivitas. | Tidak boleh menyetujui draf yang ia buat sendiri (tetap wajib orang berbeda). |
| **Ketua** *(Pemantau & Penyetuju)* | Memantau kondisi kas/keuangan di Dashboard, mengunduh 12 laporan keuangan, serta menyetujui/memposting jurnal, iuran, honor, dana, dan hasil rekonsiliasi. | Tidak membuat draf transaksi harian dan tidak mengubah data master bank/pengguna. |
| **Staff Absensi** | Khusus akun pegawai yang hanya dipakai untuk absen & melihat slip pribadi (bila login). *(Untuk absen harian lewat HP, pegawai cukup memakai halaman `/pwa-absensi` tanpa login).* | Tidak dapat melihat menu keuangan, rekening bank, jurnal, maupun laporan organisasi. |
| **Pemeriksa / Auditor & Pembaca Laporan** | Melihat dan mengunduh 12 laporan keuangan resmi dalam format Excel/PDF serta menelusuri jejak bukti transaksi (`Auditor` juga dapat melihat riwayat aktivitas). | Hanya bisa melihat & mengunduh; tidak bisa menambah, mengubah, atau menyetujui transaksi apa pun. |

---

## 3. Cara Masuk ke Aplikasi (Login)

![Halaman Login Aplikasi](images/01_login.png)

Ikuti langkah sesuai nomor panah pada gambar di atas:
1. **Panah 1:** Ketik **Alamat Email** akun Anda yang sudah didaftarkan oleh Sekretaris/Admin.
2. **Panah 2:** Ketik **Kata Sandi** Anda *(klik ikon gambar mata di ujung kanan kotak sandi jika ingin melihat huruf yang diketik)*.
3. **Panah 3:** Klik tombol hijau **`Masuk ke Sistem`**.

> **Catatan untuk Pegawai yang Mau Absen HP:** Tidak perlu masuk di halaman ini. Langsung buka alamat `/pwa-absensi` di HP yang sudah didaftarkan (lihat **Bagian 10**).

---

## 4. Mengenal Halaman Utama / Dashboard (`/dashboard`)

Setelah berhasil masuk, Anda langsung melihat **Dashboard Eksekutif Keuangan**.

![Dashboard Keuangan LP Ma'arif](images/02_dashboard.png)

Bagian penting yang perlu Anda perhatikan sesuai panah pada gambar:
1. **Panah 1 — Kotak `Cari modul... (Ctrl+K)`:** Ketik nama menu apa saja (misalnya *"jurnal"*, *"iuran"*, *"laporan"*) atau tekan tombol `Ctrl+K` di keyboard untuk langsung lompat ke halaman tersebut.
2. **Panah 2 — Pilihan `Periode Fiskal` & `Posisi Per Tanggal`:** Gunakan untuk mengganti bulan/tahun laporan yang ingin dilihat, lalu klik **`Muat Ulang`** jika baru ada transaksi masuk.
3. **Panah 3 — Status Kesehatan Pembukuan:** Pastikan seluruh bulatan berwarna hijau bertuliskan **`Neraca: Seimbang`**, **`Kas Riil GL 11xx: Cocok`**, **`Piutang 1210: BALANCED`**, dan **`Dana 21xx: BALANCED`**. Jika salah satunya berwarna merah/kuning, artinya ada pencatatan yang belum selesai dicocokkan.
4. **Panah 4 — Kartu Hijau `Total Kas & Bank` & Tombol `Buka Laporan Keuangan`:** Menampilkan jumlah uang tunai dan saldo seluruh rekening BRI beserta rincian mana yang bebas dipakai dan mana yang merupakan dana terikat program.

Di bawah kartu utama, Anda juga dapat melihat saldo tiap rekening BRI satu per satu (*Kas Tunai*, *BRI Giro 308*, *BRI Giro 304*, *BRI Tabungan 538*) serta grafik pemasukan vs pengeluaran bulan berjalan.

---

## 5. Transaksi & Klasifikasi Bank — Unggah Rekening Koran BRI (`/transactions`)

Menu ini dipakai setiap kali Anda mengunduh mutasi rekening koran dari internet banking BRI agar tidak perlu mengetik ulang transaksi satu per satu.

### 5.1 Mengunggah File Rekening Koran (`Import Rekening Koran`)

![Import Rekening Koran BRI](images/03_transactions_import.png)

1. **Panah 1 — Pilih Rekening Bank BRI:** Pastikan rekening yang dipilih sesuai dengan file yang Anda unduh (misalnya *Bank BRI Giro 308*).
2. **Panah 2 — Klik `Pilih File Rekening Koran`:** Pilih file mutasi bank dari komputer Anda (bisa format **`.xlsx`**, **`.csv`**, atau **`.txt`**). Setelah file dipilih, tombol **`Unggah & Normalisasi`** akan muncul — klik tombol tersebut untuk memasukkan mutasi ke sistem.
   - *Pengaman Ganda:* Jika file yang persis sama pernah diunggah sebelumnya, sistem akan memperingatkan agar transaksi tidak tercatat dua kali.
3. **Panah 3 — Tab `Antrean & Saran`:** Setelah selesai unggah, pindah ke tab ini untuk mengelompokkan mana yang iuran madrasah, pengeluaran kegiatan, biaya admin bank, atau transfer antar-rekening sendiri.

> Di bagian bawah tab unggah terdapat daftar riwayat file yang pernah dimasukkan. Klik **`Raw Source`** untuk mengintip isi file mentahnya, atau klik **`Exception`** (jika berwarna merah) untuk melihat baris mana yang format tanggal/nominalnya gagal terbaca.

### 5.2 Mengelompokkan Mutasi Bank (`Antrean & Saran`)

![Antrean Klasifikasi Mutasi Bank](images/04_transactions_queue.png)

1. **Panah 1 (`Segarkan`):** Klik untuk memuat ulang daftar mutasi bank yang belum dikelompokkan.
2. **Mengelompokkan Transaksi:**
   - **Cara Otomatis:** Jika sistem mengenali nama madrasah atau kata kunci transaksi, klik tombol **`Auto`** (atau centang beberapa baris sekaligus lalu klik **`Klasifikasikan Terpilih`**).
   - **Cara Manual:** Klik tombol **`Klasifikasi Manual`** pada baris mutasi, lalu pilih apakah transaksi itu termasuk **Kategori Pengeluaran/Pemasukan**, **Pembayaran Madrasah**, **Dana Program**, atau **Transfer Antar Rekening**, kemudian klik **`Simpan Klasifikasi`**.
   - Setelah dikelompokkan, klik **`Terapkan`** agar transaksi terkirim ke menu **Approval & Jurnal** untuk disetujui Sekretaris/Ketua.
3. **Panah 2 (`Mutasi Bank`) & Panah 3 (`Aturan Klasifikasi`):**
   - Tab **`Mutasi Bank`** menampilkan seluruh daftar mutasi bank masuk/keluar yang pernah diimpor beserta tombol **`Detail`**.
   - Tab **`Aturan Klasifikasi`** dipakai untuk mendaftarkan kata kunci otomatis (misal kata *"BRIVA"* otomatis diarahkan ke penerimaan madrasah). Gunakan panah naik/turun untuk mengatur aturan mana yang dicek lebih dulu.

---

## 6. Approval & Jurnal Umum — Termasuk Cara Input Pengeluaran Tunai (`/journals`)

Menu **Approval & Jurnal** adalah tempat persetujuan transaksi bank sebelum masuk ke laporan keuangan, sekaligus tempat mencatat pengeluaran tunai langsung (di luar mutasi bank BRI).

### 6.1 Cara Mencatat Pengeluaran Tunai Langsung (Contoh: Konsumsi Rapat)

Apabila Anda mengeluarkan uang tunai langsung dari kas bendahara (misalnya **membeli konsumsi rapat Rp 150.000** yang tidak melewati rekening bank BRI), catat melalui tab **`Daftar Jurnal Umum`** → klik tombol hijau **`Buat Draft Manual`**.

![Mengisi Draft Jurnal Manual Konsumsi Rapat](images/05_journals_manual_modal.png)

Ikuti 5 langkah sesuai nomor panah pada gambar di atas:
1. **Panah 1 — `Jenis Jurnal`:** Pilih **`Pengeluaran (Payment)`** (atau `Penerimaan` jika menerima uang tunai, `Penyesuaian` jika sekadar memindahkan antar-akun). Pastikan **Tanggal Jurnal** sudah benar. Anda boleh mengisi *Nomor Referensi* (mis. nomor nota/kuitansi).
2. **Panah 2 — `Uraian / Keterangan Umum`:** Ketik keterangan transaksi secara jelas, contoh: *"Pembelian konsumsi rapat koordinasi bulanan"*.
3. **Panah 3 — Baris #1 (Uang Digunakan Untuk Apa / Sisi Debit):**
   - Pada **Akun COA**, pilih akun beban yang sesuai, contohnya **`5120 - Beban Sosial, Rapat & Kegiatan`**.
   - Ketik nominal **`150000`** pada kotak **Debit (Rp)**, biarkan Kredit tetap `0`.
4. **Panah 4 — Baris #2 (Uang Keluar Dari Mana / Sisi Kredit):**
   - Pada **Akun COA**, pilih **`1110 - Kas Tunai`** (atau rekening bank jika membayar via transfer non-impor).
   - Ketik nominal yang sama **`150000`** pada kotak **Kredit (Rp)**, biarkan Debit tetap `0`.
   - *(Jika transaksi butuh lebih dari 2 baris, klik `+ Tambah Baris`. Ingat: akun Dana Terikat `21xx` tidak bisa dipilih di sini dan harus dicatat melalui menu **Dana & Alokasi**).*
5. **Panah 5 — `Simpan Draft Jurnal`:** Setelah Total Debit dan Total Kredit sama (seimbang), klik tombol hijau **`Simpan Draft Jurnal`**.
   - **Langkah Terakhir:** Minta **Sekretaris** atau **Ketua** membuka menu `Approval & Jurnal` → tab `Daftar Jurnal Umum` → klik **`Posting`** pada draf tersebut agar sah tercatat di Neraca dan Arus Kas.

> **Jika Ada Salah Input Jurnal yang Sudah Terposting:** Jurnal tidak boleh dihapus begitu saja. Klik tombol **`Balik`** pada jurnal yang bersangkutan, ketik alasannya, lalu klik **`Proses Reversal Jurnal`** untuk membuat jurnal koreksi pembalik secara resmi.

### 6.2 Persetujuan Antrean Bank, Transfer Antar Rekening & Titipan Kas (`2200`)

![Tab Persetujuan dan Antrean Jurnal](images/06_journals_pending.png)

1. **Panah 1 (`Antrean Posting & Exception`):** Berisi seluruh mutasi bank yang sudah dikelompokkan oleh Staff Keuangan. Sekretaris atau Ketua memeriksa dengan tombol **`Detail`**, lalu mengklik **`Setujui & Posting`** (atau **`Tolak`** jika pengelompokannya keliru). Tersedia juga **`Jalankan Batch Auto-Post`** untuk memposting transaksi otomatis.
2. **Panah 2 (`Review Transfer`):** Apabila Anda memindahkan uang antar-rekening milik LP Ma'arif sendiri (misal transfer dari *BRI Giro 308* ke *Kas Tunai*), pasangkan mutasi keluar dan masuknya di sini lewat **`Deteksi Pasangan Otomatis`** atau tombol **`Pasangkan`** → **`Simpan Pasangan`**. Tujuannya agar perpindahan uang sendiri tidak terhitung sebagai pendapatan atau pengeluaran.
3. **Panah 3 (`Titipan Kas (2200)`):** Jika ada transfer uang masuk ke BRI yang belum ketahuan dari siapa atau untuk bayar apa, uang itu sementara ditampung sebagai **Titipan Kas (`2200`)**. Setelah pengirimnya jelas, buka tab ini dan klik **`Selesaikan Titipan`** untuk memasukkannya ke pelunasan tagihan atau akun pendapatan yang benar.
4. **Panah 4 (`Daftar Jurnal Umum`):** Menampilkan seluruh catatan jurnal (Draf, Terposting, maupun Dibalik) serta tombol **`Buat Draft Manual`**.

---

## 7. Piutang Madrasah (`/receivables`)

Menu ini dipakai untuk mencatat tagihan kepada madrasah/rekanan, penerimaan pembayarannya, pemakaian kelebihan bayar, hingga penghapusan/keringanan piutang.

![Halaman Piutang Madrasah](images/07_receivables.png)

### 7.1 Membuat & Menerbitkan Tagihan (`Daftar Tagihan`)
1. **Panah 1 (`Buat Draf Tagihan`):** Klik tombol hijau untuk membuat tagihan baru. Pilih nama Madrasah, jenis piutang, tanggal terbit, jatuh tempo, rincian item tagihan (`Tambah Item` bila lebih dari satu), dan potongan jika ada, lalu **`Simpan Draf Tagihan`**.
2. **Persetujuan Tagihan:** Klik **`Ajukan`**, lalu minta Sekretaris/Ketua mengklik **`Setujui`** kemudian **`Terbitkan (GL 1210)`** agar tagihan resmi tercatat di akun Piutang `1210`.
3. **Keringanan / Penghapusan Tagihan (*Waiver*):** Jika ada tagihan yang disepakati untuk dikurangi/dihapus, klik **`Detail`** pada tagihan tersebut → isi nominal keringanan, alasan, dan nomor surat keputusan → klik **`Ajukan Usulan Waiver`**. Sekretaris/Ketua kemudian menekan **`Setujui Waiver`** atau **`Tolak Waiver`**.

### 7.2 Mencatat Pembayaran, Umur Tunggakan & Jenis Tagihan
- **Panah 2 (`Pembayaran & Alokasi`):**
  - Klik **`Auto-Match Pembayaran`** untuk langsung mencocokkan pembayaran yang sudah masuk lewat rekening koran BRI.
  - Atau klik **`Catat Penerimaan`** untuk mencatat pembayaran tunai/manual → **`Simpan Penerimaan`**.
  - Klik **`Alokasikan`** pada penerimaan yang belum terpasang ke faktur → pilih nomor tagihan yang dilunasi → **`Proses Alokasi`**.
- **Panah 3 (`Aging & Saldo Kredit`):**
  - Klik **`Hitung Aging`** untuk melihat pengelompokan umur tunggakan madrasah (lancar sampai lebih dari 90 hari).
  - Jika ada madrasah yang membayar berlebih dan tersimpan sebagai **Saldo Kredit**, klik **`Setujui`** (oleh Penyetuju) lalu klik **`Aplikasikan`** → **`Terapkan Saldo Kredit`** untuk memotong tagihan berikutnya.
- **Panah 4 (`Jenis Tagihan & Tarif`):**
  - Tempat menambah pos jenis tagihan baru (**`Tambah Jenis Tagihan`**) dan menyusun besaran tarifnya (**`Buat Draf Tarif`** → **`Ajukan`** → **`Setujui`** → **`Aktifkan`**).

---

## 8. Iuran Siswa & Tagihan BRIVA (`/tuition`)

Menu ini khusus mengelola tagihan rutin **Iuran Siswa** dari seluruh madrasah binaan (jenjang `RA`, `MI`, `SD`, `MTS`, `SMP`, `MA`, `SMA`, `SMK`), termasuk pembedaan aturan madrasah **Murni** vs **Afiliasi**, ekspor file tagihan **BRIVA**, hingga laporan tunggakan tahunan.

> **Urutan Kerja Yang Dianjurkan:** Siapkan Profil Madrasah & Tahun Pelajaran (Tab 4) → Input & Sahkan Jumlah Siswa (Tab 3) → Terbitkan Batch Tagihan & Unduh BRIVA (Tab 2) → Pantau Matriks Tunggakan (Tab 1).

![Batch Tagihan Iuran Siswa dan BRIVA](images/08_tuition_billing.png)

### 8.1 Menyiapkan Data Madrasah, BRIVA & Impor Excel (`Master & Impor Excel` — Panah 3)
- **Profil Madrasah & Nomor BRIVA:** Klik **`Tambah Madrasah`** (atau **`Ubah`** pada nama madrasah yang sudah ada) untuk melengkapi jenjang, status **Murni** atau **Afiliasi**, kecamatan, kepala madrasah, nomor kontak, serta **BRIVA Customer ID** & **Nomor BRIVA**.
- **Tahun Pelajaran:** Klik **`Tambah Tahun Pelajaran`** untuk membuka tahun ajaran baru (contoh: `2026/2027`).
- **Impor Dari File Excel (2 Langkah Aman):**
  1. Pilih jenis data yang mau diimpor (Daftar Pelanggan BRIVA atau Data Jumlah Siswa), Tahun Pelajaran, Semester, dan Jenjang.
  2. Pilih file Excel, lalu klik **`Pratinjau & Validasi File`**.
  3. Sistem akan memeriksa setiap baris terlebih dahulu mana yang benar (`valid`) dan mana yang salah tulis. Setelah yakin, klik **`Terapkan Baris Valid`** untuk menyimpannya.

### 8.2 Mengisi & Mengesahkan Jumlah Siswa (`Data Siswa Semester` — Panah 2)
1. Klik **`Input Data Siswa`** → pilih Madrasah, Tahun Pelajaran, Semester, lalu masukkan jumlah siswa per kelas → klik **`Simpan Draf Siswa`**.
2. Klik **`Ajukan`**, lalu Sekretaris/Ketua mengklik **`Setujui`** satu per satu atau klik **`Approve Massal`** untuk mengesahkan banyak madrasah sekaligus. *(Hanya data siswa yang sudah disetujui yang akan ikut tertagih).*

### 8.3 Membuat Tagihan Serentak & Mengunduh File BRIVA (`Batch Tagihan & BRIVA`)
Pada layar seperti gambar di atas:
1. **Panah 1 (`Generate Batch Baru`):** Pilih Tahun Pelajaran, Semester, Periode Tagihan (`YYYY-MM`), Jenjang (atau semua jenjang), Tanggal Terbit, dan Jatuh Tempo. Klik **`Pratinjau Hitungan`** untuk mengecek perkiraan total rupiah per madrasah sebelum klik **`Simpan Draf Batch`**.
2. Klik **`Ajukan`**, lalu Sekretaris/Ketua membuka rincian dengan **`Detail`** dan mengklik **`Approve & Terbitkan`**. Otomatis seluruh faktur madrasah terbentuk dan masuk ke Piutang `1210`.
3. **Panah 4 (Daftar Batch & Unduh BRIVA):** Setelah batch terbit, tombol **`BRIVA .xls`** dan **`.xlsx`** muncul pada baris tabel batch tersebut untuk langsung diunggah ke sistem Bank BRI Virtual Account.

### 8.4 Melihat Rekap & Mencetak Tunggakan (`Matriks & Tunggakan`)

![Matriks Tunggakan Iuran Siswa](images/09_tuition_matrix.png)

1. **Panah 1 (`Muat Matriks`):** Klik setelah memilih filter Tahun Pelajaran/Jenjang untuk menampilkan tabel perbandingan tagihan, total bayar, dan sisa tunggakan tiap madrasah.
2. **Panah 2 (`Unduh XLSX`):** Mengunduh tabel matriks menjadi file Excel.
3. **Panah 3 (`Unduh PDF`):** Mengunduh laporan tunggakan dalam bentuk PDF siap cetak.

---

## 9. Absensi & Honor Staff (`/payroll`)

Menu ini mengelola data pegawai, komponen honor, rekap absensi bulanan, penghitungan honor, cetak slip PDF, pembayaran honor, hingga pengaturan absensi HP memakai QR Code.

![Perhitungan dan Slip Honor Staff](images/10_payroll_slips.png)

### 9.1 Langkah Menyiapkan Data & Menghitung Honor Bulanan
1. **Panah 4 (`Master Staff & Skema` — Dikerjakan Pertama Kali):**
   - Klik **`Tambah Staff`** untuk mendaftarkan pegawai (nama, NIP/kode pegawai, jabatan, status tetap/kontrak/honorer, rekening bank penerima, NPWP/PTKP).
   - Klik **`Skema Baru`** untuk menyusun daftar komponen honor (misal: honor pokok, transport, uang lembur) serta potongannya (misal: potongan terlambat/alpa/pajak) → **`Simpan & Ajukan`** → disahkan oleh Sekretaris/Ketua.
   - Klik **`Tetapkan Staff`** untuk memasangkan skema honor tersebut ke masing-masing pegawai.
2. **Panah 3 (`Absensi Harian & Rekap`):**
   - Klik **`Buka Periode`** untuk membuat periode absen bulan berjalan (misalnya 22 hari kerja).
   - Data hadir/terlambat/dinas luar masuk otomatis dari scan QR di HP pegawai, atau dapat diunggah dari file serta diedit manual oleh petugas (**`hadir`**, **`terlambat`**, **`izin`**, **`sakit`**, **`cuti`**, **`alpa`**, **`tugas_luar`**, **`libur`**).
   - **Khusus Jam Lembur:** Scan QR di HP hanya mencatat jam datang & jam pulang (serta menghitung otomatis keterlambatan), sedangkan jam lembur tetap diketik manual pada halaman ini oleh petugas sebelum klik **`Simpan`**.
   - Setelah lengkap, klik **`Ajukan Rekap`** → Sekretaris/Ketua mengklik **`Sahkan Absensi`**.
3. **Panah 1 (`Hitung Batch Honor`):**
   - Pada tab **`Perhitungan & Slip Honor`**, klik **`Hitung Batch Honor`** → pilih periode absen yang sudah sah → klik **`Hitung & Ajukan`**.
   - Sekretaris/Ketua mengklik **`Sahkan & Post`** untuk mengesahkan daftar honor bulan tersebut. Otomatis sistem mencatat beban gaji (`5110`) dan pengakuan **Utang Honor (`2300`)**.
   - Klik **`Rincian`** pada daftar batch untuk mencetak **`Slip PDF`** per pegawai atau **`Unduh PDF`** seluruh rekap.
4. **Panah 2 (`Pencairan & Kontrol 2300`):**
   - Saat honor hendak dibayar/ditransfer ke pegawai, buka tab ini dan klik **`Ajukan Pencairan`** (bisa **`Ajukan Pencairan Penuh`** dan pilih rekening bank/kas sumbernya).
   - Tersedia tombol **`XLSX`** untuk mengunduh daftar transfer bank.
   - Sekretaris/Ketua mengklik **`Sahkan & Cairkan`** sehingga saldo **Utang Honor (`2300`)** lunas dan saldo Kas/Bank berkurang sesuai pencairan.

### 9.2 Mengatur Lokasi Kantor, Jam Kerja, Kartu QR & HP Absensi (`Lokasi, QR & Perangkat PWA`)

![Pengaturan Lokasi QR dan HP Absensi](images/11_payroll_pwa_admin.png)

Tab paling kanan di menu **Absensi & Honor Staff** khusus mengatur sistem absen HP tanpa login:
1. **Panah 1 (`Tambah Titik Lokasi`):** Menentukan titik koordinat GPS kantor beserta radius jaraknya (dalam meter), agar absen pilihan *"Di Kantor"* hanya diterima saat pegawai benar-benar berada di area kantor. Jika sedang berada di kantor, cukup klik **`Ambil Koordinat Saya Sekarang`** di dalam formulir, simpan, ajukan, lalu disahkan Sekretaris/Ketua.
2. **Panah 2 (`Atur Shift`):** Menentukan jam masuk baku (WIB), toleransi keterlambatan (menit), dan jam pulang. Sistem otomatis menghitung berapa menit pegawai terlambat saat scan QR.
3. **Panah 3 (`Terbitkan Kartu QR`):** Membuat kode QR identitas untuk tiap pegawai, lalu klik **`Kartu PDF`** untuk mengunduh & mencetak kartu ID pegawai. *(Jika kartu hilang, klik `Cabut` agar kartu lama tidak bisa dipakai lagi).*
4. **Panah 4 (`Daftarkan Perangkat HP`):** Mendaftarkan HP pegawai atau HP/tablet kiosk kantor. Setelah didaftarkan dan disahkan dengan **`Sahkan & Terbitkan Token`**, layar menampilkan **Kode HP (`MDEV-...`) satu kali** untuk disalin dan dimasukkan sekali saja di HP tersebut. *(Di tabel paling bawah halaman ini, klik `Foto Selfie` untuk memeriksa foto wajah pegawai saat absen).*

---

## 10. Cara Absen di HP Pegawai Tanpa Login (`/pwa-absensi`)

Pegawai kantor maupun pegawai yang bertugas di luar **tidak perlu login dan tidak perlu PIN** untuk melakukan absensi harian.

![Tampilan Aplikasi Absen HP Publik](images/12_pwa_scanner_mobile.png)

### 10.1 Pemasangan Awal di HP (Cukup Sekali Saja)
1. Buka browser Chrome (Android) atau Safari (iOS) di HP pegawai, kunjungi alamat `/pwa-absensi` (atau klik menu **`Scan Absensi QR`**), lalu tekan **`Pasang ke HP`** (*Add to Home Screen*) agar muncul ikon di layar utama HP.
2. **Panah 3 (`Simpan & Verifikasi Perangkat`):** Ketik **Kode Perangkat (`MDEV-...`)** yang diberikan oleh Sekretaris/Admin pada kotak isian, lalu tekan **`Simpan & Verifikasi Perangkat`**. Kode ini tersimpan permanen di HP tersebut kecuali dilepas atau dicabut admin.

### 10.2 Cara Scan Absen Masuk & Pulang Setiap Hari
1. **Panah 1 (`Pilih Di Kantor / Dinas Luar`):**
   - Pilih **`Di Kantor`** bila sedang berada di area kantor LP Ma'arif (pastikan GPS HP aktif; bila perlu tekan `Segarkan GPS`).
   - Pilih **`Dinas Luar`** bila sedang rapat/tugas di madrasah atau luar kantor.
2. **Panah 2 (`Isi Alasan jika Dinas Luar`):** Jika memilih **Dinas Luar**, Anda **wajib mengetik alasan/tujuan dinas luar minimal 5 huruf** (contoh: *"Rapat koordinasi di MTs Ma'arif NU 01"*). Absen otomatis tercatat sebagai *Tugas Luar* tanpa harus berada di radius kantor.
3. Arahkan kamera belakang HP ke **QR Code Kartu ID Pegawai**. Begitu terbaca, kamera depan otomatis mengambil **foto wajah verifikasi** dan mengirimkan absensi masuk (*Check-In*) atau absensi pulang (*Check-Out*) beserta hitungan keterlambatan otomatis jika melewati jam shift.
4. Tekan **`Kembali ke Scanner`** bila layar konfirmasi selesai muncul.

---

## 11. Dana Terikat & Program (`/funds`)

Menu **Dana & Alokasi** menjaga uang titipan/alokasi program khusus (kode akun `2110`–`2150`, seperti Alokasi ASAS, Ujian Madrasah, LKS/Buku, atau SK) agar tidak tercampur dengan uang kas operasional biasa.

![Halaman Dana Terikat dan Program](images/13_funds.png)

1. **Panah 1 (`Tambah Master Dana`):** Mendaftarkan nama kantong dana program baru beserta kode akun `21xx` yang menampungnya. Tabel di tab **`Master & Posisi Dana`** langsung memperlihatkan **Total Dana Masuk − Dana Dicadangkan − Dana Dicairkan + Pengembalian Sisa = Sisa Saldo Tersedia**.
2. **Panah 2 (`Alokasi Dana`):** Mencatat penambahan/pemasukan dana ke dalam program. Klik **`Buat Draf Alokasi`** → **`Simpan Draf Alokasi`** → **`Ajukan`** → disetujui Sekretaris/Ketua lewat **`Setujui`**.
3. **Panah 3 (`Komitmen, Pencairan & LPJ`):** Di dalam tab ini terdapat 3 pilihan kegiatan:
   - **`Komitmen Dana`:** Mencadangkan/mengunci sebagian saldo dana agar tidak terpakai keperluan lain sebelum dibelanjakan.
   - **`Realisasi Pencairan`:** Mencatat uang keluar saat kegiatan program dilaksanakan (bisa buat draf baru atau langsung klik **`Cocokkan Mutasi Bank OUT`** dari rekening koran).
   - **`Pengembalian Sisa Dana / LPJ`:** Mencatat setoran kembali sisa dana kegiatan ke kas/bank setelah laporan pertanggungjawaban (LPJ) selesai.

---

## 12. Rekonsiliasi Bank — Mencocokkan Saldo BRI & Pembukuan (`/reconciliations`)

Menu ini digunakan sebelum tutup buku bulanan untuk memastikan saldo akhir di cetak rekening koran Bank BRI sama persis dengan saldo pembukuan di sistem.

![Halaman Rekonsiliasi Bank](images/14_reconciliations.png)

1. **Panah 1 (`Buat Sesi Rekonsiliasi`):** Klik untuk memulai pemeriksaan baru. Pilih **Rekening Bank**, **Periode Bulan**, tanggal pemeriksaan, lalu ketik **Saldo Akhir Rekening Koran** sesuai cetak bank BRI → klik **`Buat Sesi`**.
2. **Panah 2 (`Pilih Rekening BRI`):** Filter untuk melihat riwayat pemeriksaan per rekening kas/bank.
3. **Panah 3 (`Buka Workbench`):** Klik tombol ini untuk masuk ke meja kerja pencocokan:
   - Klik **`Auto-Match L1/L2/L3`** agar sistem memasangkan mutasi bank dengan jurnal yang cocok secara otomatis.
   - Jika ada transaksi yang harus dicocokkan manual, centang mutasi bank & jurnalnya lalu klik **`Pasangkan 1:1`** (atau **`Aggregate Match L3`** bila 1 mutasi bank gabungan dari beberapa nota).
   - Jika ada **Biaya Admin Bank** atau **Bunga Bank** yang muncul di koran tetapi belum tercatat di buku, klik **`Ajukan Exception`** (atau **`Post Adjustment`**) agar dibuatkan penyesuaiannya.
   - Bila **Selisih Tidak Terjelaskan = Rp 0,00**, klik **`Submit Approval`** lalu Sekretaris/Ketua mengklik **`Setujui & Finalisasi`**.

---

## 13. Laporan Keuangan Resmi & Cek Bukti Asli (`/reports`)

Portal ini menyajikan seluruh **12 Laporan Keuangan Resmi** LP Ma'arif NU PCNU Cilacap.

![Portal 12 Laporan Keuangan Resmi](images/15_reports.png)

1. **Panah 1 (Katalog 12 Laporan):** Klik salah satu laporan dari daftar di sebelah kiri:
   - *Laporan Utama:* **Neraca (Laporan Posisi Keuangan)**, **Laporan Arus Kas**, **Rincian Kas Riil**.
   - *Buku & Jurnal:* **Neraca Saldo (*Trial Balance*)**, **Laporan Jurnal Umum**, **Laporan Buku Besar**, **Laporan Buku Bank**.
   - *Rincian Khusus:* **Laporan Piutang Madrasah**, **Laporan Aging Piutang Madrasah**, **Laporan Alokasi & Posisi Dana**, **Laporan Ringkasan Rekonsiliasi Bank**.
   - *Ringkasan:* **Ringkasan Eksekutif Keuangan**.
2. **Panah 2 (`Muat Laporan`):** Atur filter Periode / Tanggal / Rekening Bank / Akun COA sesuai kebutuhan, lalu klik **`Muat Laporan`** untuk menampilkan angka laporan.
3. **Panah 3 (`Ekspor Excel (.xlsx)`):** Mengunduh laporan menjadi file Microsoft Excel.
4. **Panah 4 (`Ekspor PDF`):** Mengunduh laporan dalam format PDF siap cetak dan ditandatangani.

> **Fitur Penelusuran Bukti (`Drill-Down`):** Di dalam laporan yang memiliki angka rincian (seperti Buku Besar, Neraca, Piutang), klik **`Drill-Down`** pada baris yang ingin diperiksa. Layar samping akan menampilkan asal-usul angka tersebut secara berurutan dari **Saldo Akun → Nomor Jurnal → Tagihan/Transaksi → Sampai Baris Asli Rekening Koran Bank BRI**.

---

## 14. Master Data & Bagan Akun COA (`/master-data`)

![Halaman Master Data dan COA](images/16_master_data.png)

Menu ini berisi daftar referensi utama organisasi dalam **5 tab**:
1. **Panah 1 (`Tambah Akun`) & Tab `Bagan Akun (COA)`:** Melihat struktur akun harta, utang, ekuitas, pendapatan, dan beban; serta menambah atau mengubah nama/kode akun.
2. **Panah 2 (`Pemetaan Akun`):** Melihat daftar pasangan akun otomatis yang dipakai sistem (misalnya akun kas default atau akun saldo awal).
3. **Panah 3 (`Rekening Bank`):** Mendaftarkan nomor rekening BRI dan Kas Tunai beserta akun COA `11xx` pasangannya. *(Ingat: saldo awal rekening bank tidak diketik di sini, melainkan lewat menu `Periode & Saldo Awal` agar Neraca tetap seimbang).*
4. **Panah 4 (`Madrasah & Alias`):** Mengelola daftar madrasah/rekanan. Klik tombol **`Alias`** pada baris madrasah untuk mencatat singkatan/variasi nama pengirim yang sering muncul di mutasi rekening koran BRI agar pencocokan otomatis lebih akurat (bisa dites dengan **`Uji Resolusi`**).
5. **Tab `Kategori Transaksi` & `Program`:** Mengatur daftar kategori klasifikasi cepat beserta akun Debit/Kredit bawaannya, serta daftar nama Program Kerja untuk pelacakan dana.

---

## 15. Periode Pembukuan, Tutup Buku & Saldo Awal (`/periods`)

![Halaman Periode Fiskal dan Saldo Awal](images/17_periods.png)

1. **Panah 1 (`Buat Periode`):** Klik untuk membuka bulan pembukuan baru (kode misal `2026-08`, nama `Agustus 2026`, tanggal mulai–akhir).
2. **Panah 2 (`Tutup Buku`):** Dilakukan di akhir bulan oleh **Sekretaris** setelah seluruh transaksi & rekonsiliasi bank selesai. Jika masih ada selisih di Piutang `1210`, Dana `21xx`, Utang Honor `2300`, atau Rekonsiliasi Bank yang belum final, sistem akan menahannya dan menampilkan daftar penyebab yang harus diselesaikan dulu. *(Jika periode yang sudah ditutup terpaksa dibuka lagi untuk koreksi, klik `Buka Kembali` dengan wajib menulis alasan).*
3. **Panah 3 (`Saldo Awal Neraca`):** Klik tab ini untuk memasukkan saldo awal kas/bank atau akun neraca (`Catat Saldo Awal` → lalu disetujui via `Posting ke Jurnal` oleh akun berbeda).

---

## 16. Pengguna & Catatan Aktivitas (`/admin`)

Menu ini hanya terbuka untuk **Sekretaris** / **Admin** (dan *Audit Trail* untuk **Ketua** / **Auditor**):

![Halaman Administrasi Pengguna dan Audit Trail](images/18_admin.png)

1. **Panah 1 (`Tambah Pengguna`):** Membuat akun login baru untuk pengurus atau staff, mengisi nama, email, kata sandi awal, dan memilih peran (mis. `Staff Keuangan`, `Sekretaris`, `Ketua`, `Auditor`). Untuk menonaktifkan pegawai yang berhenti, klik `Hapus` (data histori transaksinya tetap aman).
2. **Panah 2 (`Profil Organisasi`):** Mengatur profil nama lembaga, kode, dan alamat resmi LP Ma'arif.
3. **Panah 3 (`Audit Trail`):** Menampilkan catatan lengkap seluruh kejadian penting di aplikasi (siapa login, siapa membuat/menyetujui transaksi, siapa mengubah data, hingga siapa membatalkan jurnal). Klik **`Inspeksi`** untuk melihat rincian data sebelum dan sesudah diubah.

---

## 17. Pengaturan Tampilan & Ganti Kata Sandi (`/settings`)

![Halaman Pengaturan Tampilan dan Profil](images/19_settings.png)

1. **Panah 1 (`Light` / `Dark` / `System`):** Memilih tampilan latar aplikasi Terang (disarankan untuk kerja siang & cetak) atau Gelap.
2. **Panah 2 (Palet `Ma'arif`):** Memilih kombinasi warna khas **Hijau-Emas LP Ma'arif** (atau warna lain sesuai selera masing-masing pengguna).
3. **Panah 3 (`Profil`):** Klik tab ini untuk **mengganti kata sandi** akun Anda sendiri atau keluar dari sesi aktif.
4. **Panah 4 (`Preferensi Sistem`):** Mengatur halaman pertama yang terbuka otomatis setelah login serta mengaktifkan **Mode Baris Tabel Padat** agar lebih banyak baris mutasi/jurnal muat dalam satu layar.

---

## 18. Daftar Kode Akun Utama (COA) LP Ma'arif

| Kode | Nama Akun Resmi | Digunakan Untuk |
| :--- | :--- | :--- |
| **`1110`** | Kas Tunai | Uang tunai di brankas/pegangan bendahara |
| **`1120`** | Bank BRI Giro 308 | Rekening operasional utama Bank BRI |
| **`1130`** | Bank BRI Giro 304 | Rekening operasional/penampungan kedua |
| **`1140`** | Bank BRI Tabungan 538 | Rekening tabungan / dana cadangan BRI |
| **`1210`** | **Piutang Madrasah** | Kontrol tagihan piutang & iuran siswa (otomatis dari menu Piutang/Iuran) |
| **`2110`–`2150`** | **Alokasi Dana Khusus** (`2110` Operasional Modul, `2120` ASAS, `2130` PAT/UM/Ujian, `2140` LKS/Buku, `2150` SK & Khusus) | Dana program terikat (otomatis dari menu Dana & Alokasi) |
| **`2200`** | **Unapplied Cash / Titipan Belum Teridentifikasi** | Penampungan sementara transfer masuk bank yang belum jelas pengirimnya |
| **`2300`** | **Utang Honor & Gaji Staff** | Kewajiban gaji/honor setelah disahkan, lunas saat pencairan |
| **`2310`** | Utang Pajak & Potongan Honor | Potongan pajak/titipan dari daftar honor staff |
| **`3100` / `3200`** | Saldo Awal / Surplus-Defisit Periode Berjalan | Modal awal pembukuan & akumulasi selisih hasil kegiatan |
| **`4100`–`4300`** | Pendapatan (`4100` Iuran & Sertifikasi, `4110` Adm & SK, `4120` Pengadaan Barang, `4130` Kegiatan & MOPDIK, `4200` Jasa Giro/Bunga, `4300` Lain-lain) | Seluruh pos penerimaan/pendapatan lembaga |
| **`5100`–`5400`** | Beban (`5100` Operasional Kantor, `5110` Gaji & Kesejahteraan, `5120` Sosial/Rapat/Kegiatan, `5130` Kontribusi & Kelembagaan, `5200` Admin Bank, `5300` Pajak Bunga Bank, `5400` Pengadaan Barang) | Seluruh pos pengeluaran/biaya lembaga |

---

## 19. Pertanyaan yang Sering Muncul (FAQ)

### 1. Saya baru membeli konsumsi rapat pakai uang kas tunai Rp 150.000. Di mana mencatatnya?
Masuk ke **`Approval & Jurnal`** → tab **`Daftar Jurnal Umum`** → klik **`Buat Draft Manual`** (lihat gambar langkah-langkah pada **Bagian 6.1**). Pilih jenis `Pengeluaran`, Baris 1 pilih akun **`5120 - Beban Sosial, Rapat & Kegiatan`** isi di kolom **Debit** `150000`, Baris 2 pilih **`1110 - Kas Tunai`** isi di kolom **Kredit** `150000`, lalu **`Simpan Draft Jurnal`**. Terakhir minta Sekretaris/Ketua klik **`Posting`**.  
*(Jika bayarnya transfer lewat rekening BRI dan mutasinya ada di rekening koran, cukup unggah rekening koran di menu **`Transaksi & Klasifikasi`** lalu kelompokkan mutasi keluar tersebut tanpa perlu mengetik jurnal manual).*

### 2. Kenapa saya tidak bisa mengklik tombol `Setujui` atau `Posting` di transaksi yang baru saja saya buat?
Karena aplikasi menjaga aturan **Pembuat tidak boleh menyetujui buatannya sendiri**. Silakan hubungi **Sekretaris** atau **Ketua** agar login dengan akunnya masing-masing untuk memeriksa dan menekan tombol **`Setujui`** / **`Posting`**.

### 3. Kenapa akun `2110`–`2150` (Dana Terikat) ditolak saat saya pilih di Jurnal Manual?
Karena seluruh kantong dana `21xx` dijaga agar totalnya di Neraca selalu cocok dengan rincian per program. Gunakan menu **`Dana & Alokasi`** untuk mencatat pemasukan maupun pengeluaran dana program tersebut.

### 4. Saat mau klik `Tutup Buku` akhir bulan, muncul peringatan ditolak. Apa solusinya?
Lihat pesan yang muncul di kotak peringatan: biasanya ada **Rekonsiliasi Bank** pada bulan tersebut yang belum selesai disetujui sampai selisih `Rp 0,00`, atau masih ada draf tagihan/jurnal yang tertunda. Selesaikan rekonsiliasi bank dulu di menu **`Rekonsiliasi Bank`**, baru ulangi **`Tutup Buku`**.

### 5. Pegawai ingin absen lewat HP saat tugas rapat di luar kantor. Apakah bisa tanpa login?
Bisa. Buka alamat **`/pwa-absensi`** di HP yang sudah dipairing, pilih opsi **`Dinas Luar`**, ketik alasannya (minimal 5 huruf), lalu arahkan kamera HP ke **QR Code Kartu ID Pegawai**. Foto wajah akan terambil otomatis dan absen tercatat sebagai *Tugas Luar*.
