# DOKUMEN PENELUSURAN DOMAIN (DOMAIN DISCOVERY)
## PHASE 9 — FUND / ALLOCATION SUBLEDGER & RESTRICTED FUND GOVERNANCE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / FOR PROJECT OWNER REVIEW ONLY (NO APPLICATION CODE)  
**Date:** 2 Desember 2026  
**Document Code:** DOM-PHASE-9-DISC  
**Security Classification:** INTERNAL ACCOUNTING GOVERNANCE  

---

## 1. EXECUTIVE SUMMARY & BUSINESS CONTEXT

Lembaga Pendidikan Ma'arif Nahdlatul Ulama Pengurus Cabang Nahdlatul Ulama (LP Ma’arif NU PCNU) Cilacap tidak hanya mengelola iuran rutin madrasah (yang telah dibangun subledger piutangnya pada Phase 8), tetapi juga mengelola puluhan pos **Dana Terikat / Alokasi Dana Kegiatan (*Fund / Allocation Buckets*)** yang berasal dari kontribusi madrasah, dana program bersama, dan cadangan lembaga.

Berdasarkan *Spesifikasi Teknis REV.3* (`doc/spec_full.txt`) dan *Workbook Maret 2026*, workbook historis mencerminkan sangat banyak akun berkode **`21xx`** dan **`22xx`** dengan nama seperti:
- `2110` — Alokasi Operasional Modul
- `2120` — Alokasi ASAS
- `2204` — Alokasi PAS ASAS MI 2024/2025 *(Active Maret 2026)*
- `2210` — Alokasi PAT MI 2024/2025 *(Active Maret 2026)*
- `2211` — Alokasi Modul I 2025/2026 *(Active Maret 2026)*
- `2214` — Alokasi Ops ASAS MI 2025/2026 *(Active Maret 2026)*
- `2215` — Alokasi Ops SK 2025 *(Active Maret 2026)*
- `2216` — Alokasi Ops Modul II 2025/2026 *(Active Maret 2026)*
- `2218` — Alokasi Ops PAT & UM ke Nuan MI 2025/2026 *(Active Maret 2026)*
- Serta pos dana strategis pada `MasterDataSeeder`: `DANA-ABADI` (Dana Abadi Pendidikan Ma'arif), `DANA-RAMADHAN` (Dana Kegiatan Ramadhan 1447H), dan `DANA-BEASISWA` (Dana Beasiswa Siswa Dhuafa & Yatim).

### 1.1 Masalah Utama Domain Alokasi Dana yang Dihadapi
1. **Ketergantungan pada Proliferasi Kode Akun COA (`21xx`/`22xx`):** Pada spreadsheet lama, setiap kegiatan per tahun ajaran dibuatkan kode akun 4 digit terpisah (ratusan kode `21xx`/`22xx`). Tanpa model *Fund Subledger*, COA akan membengkak setiap semester dan saldo sisa per kegiatan sulit diaudit secara historis.
2. **Scaffold Phase 4 Belum Terhubung ke General Ledger (*Shadow Subledger*):** Pemeriksaan kode aktual pada `backend/app/Domain/Fund/Services/FundService.php` membuktikan bahwa implementasi Phase 4 baru mencatat angka di tabel `fund_allocations` secara terpisah **tanpa menerbitkan jurnal ke `JournalPostingService`**, tanpa buku pembantu append-only, tanpa *Maker-Checker*, tanpa *pessimistic row locking*, dan tanpa proteksi RBAC di `FundController`.
3. **Risiko Pencampuran Dana Terikat (`21xx`) dengan Titipan Belum Teridentifikasi (`2200`):** Pada COA kanonikal Phase 3–8, akun `2200` telah ditetapkan khusus untuk *Unapplied Cash / Credit Balance* (piutang madrasah yang belum teridentifikasi / overpayment). Dana alokasi kegiatan **wajib dipisahkan tegas** dari `2200` agar tidak merusak rekonsiliasi Phase 8.
4. **Ketiadaan Pelacakan Rincian Kas Riil (*Fund × Bank/Cash Dimension*):** Pada workbook Maret 2026, sheet **`RINCIAN KAS RIIL`** memperlihatkan posisi dana riil per kegiatan/alokasi terhadap masing-masing rekening bank (BRI Giro 308, BRI Giro 304, BRI Tabungan 538, Kas Tunai). Sistem wajib menghasilkan posisi dana tersebut dari *ledger + fund dimensions*, **bukan** dari formula sel Excel yang di-hardcode.
5. **Risiko Pencairan Melebihi Dana Tersedia & Pengembalian Fiktif:** Tanpa constraint database yang tepat dan *event-level subledger*, dana dapat dicairkan melebihi saldo tersedia (terutama pada kondisi konkurensi) atau dikembalikan melebihi jumlah yang pernah dicairkan (*phantom return*).
6. **Batas Mutlak (*Hard Out-of-Scope* — Rule R14 / L3):** Sheet **`RINCIAN MAKMUR`** tetap **DIKELUARKAN SELAMANYA** dari modul Fund, migrasi, maupun laporan apa pun.

---

## 2. ACTORS & STAKEHOLDER MAPPING

Berdasarkan struktur organisasi LP Ma'arif NU PCNU Cilacap dan 7 *canonical roles* RBAC pada `RbacSeeder.php`:

| Aktor / Peran Sistem | Peran Organisasi | Tanggung Jawab & Hak Akses pada Phase 9 |
| :--- | :--- | :--- |
| **Pengurus Cabang / Pimpinan LP Ma'arif** (`SUPER_ADMIN`) | Otoritas Kebijakan Dana | Mengesahkan pembukaan/penutupan pos dana strategis (`Fund`), menetapkan kebijakan pemakaian/pengalihan sisa dana (*reallocation/closure*), konfigurasi sistem. **Tidak melakukan routine posting tanpa SoD.** |
| **Admin Akuntansi / Bendahara Administrasi** (`ACCOUNTING_ADMIN`) | Pengelola Master Dana & Mapping COA | Mengelola master `Fund`, memetakan `Fund` ke akun pengendali GL (`2110`, `2120`, dst.), menyetujui alokasi/realisasi/pengembalian (jika bukan Maker), melaksanakan tutup buku periode (`period.close`). |
| **Operator Keuangan / Staf Pembukuan** (`ACCOUNTING_OPERATOR` / Maker) | Pelaksana Operasional Dana | Mengajukan draf alokasi dana (`FundAllocation`), mencatat permintaan komitmen (`FundCommitment`), mengajukan draf realisasi pencairan (`FundRealization`) & pengembalian sisa dana (`FundReturn`), mencocokkan mutasi bank OUT ke alokasi dana. **Dilarang menyetujui/memposting drafnya sendiri.** |
| **Bendahara Cabang / Senior Approver** (`APPROVER` / Checker) | Otoritas Persetujuan Finansial | Memverifikasi dan menyetujui (*approve & post*) alokasi dana, pencairan dana (*realization*), pengembalian dana (*return*), serta jurnal pembalik (*reversal*) dengan jaminan pemisahan tugas (`Maker != Checker`). |
| **Rekonsiliator Bank** (`RECONCILER`) | Verifikator Mutasi Rekening | Melihat daftar realisasi dana dan rekening sumbernya untuk mencocokkan mutasi keluar (Bank DEBIT = OUT) pada rekonsiliasi bank (Phase 10). |
| **Pembaca Laporan** (`REPORT_VIEWER`) | Pimpinan / Bidang Program | Akses *read-only* terhadap posisi dana, ringkasan alokasi vs realisasi, dan proyeksi *Rincian Kas Riil*. |
| **Auditor / Pengawas Internal** (`AUDITOR`) | Pengawas Kepatuhan & Tata Kelola | Akses *read-only* penuh terhadap *append-only* `fund_ledger_entries`, jejak `audit_logs`, bukti SK/LPJ pencairan, dan laporan rekonsiliasi *Fund Subledger-to-GL*. |
| **Penerima Dana / Panitia / FK2MI / Madrasah** (`Counterparty`) | *Beneficiary / Payee* | Pihak eksternal/internal penerima penyaluran dana (contoh nyata workbook: **`FK2MI Bantarsari`** menerima `Alokasi Ops Modul II 2025/2026` sebesar Rp 6.069.000,00 melalui BRI Giro 304). Dicatat pada dimensi `counterparty_id` dengan peran `PAYEE`. |

---

## 3. DOMAIN STRUCTURE & TAXONOMY OF FUNDS

### 3.1 Klasifikasi Sifat Dana (`fund_type`)
Sesuai model `Fund.php` Phase 4 dan standar pelaporan entitas nirlaba (ISAK 35 / PSAK 45):

1. **`restricted` (Dana Terikat Permanen / Khusus Program):**
   - Dana yang peruntukannya dikunci oleh sumber dana/amanah/SK kegiatan dan **tidak boleh** dipakai untuk operasional umum (contoh: *Dana Abadi Pendidikan*, *Alokasi Ops Modul II 2025/2026*, *Alokasi ASAS*, *Dana Beasiswa Yatim/Dhuafa*).
   - Saldo tersedia wajib terlacak per akun pengendali GL (`2110`, `2120`, atau sub-akun `21xx` khusus yang disetujui).
2. **`temporarily_restricted` (Dana Terikat Temporer / Berbatas Waktu/Event):**
   - Dana kegiatan musiman/tahun ajaran tertentu yang pembatasannya berakhir ketika program selesai atau batas waktu tercapai (contoh: *Dana Kegiatan Ramadhan 1447H*, *Alokasi PAT & UM 2025/2026*, *Alokasi SK 2025*).
   - Setelah kegiatan selesai, sisa dana (*unspent balance*) hanya dapat ditutup atau direalokasi melalui mekanisme *Fund Closure / Reallocation* yang disetujui pimpinan.
3. **`unrestricted` (Dana Tidak Terikat / Cadangan Internal — *Board-Designated*):**
   - Dana cadangan operasional yang disisihkan secara internal oleh Pengurus Cabang untuk tujuan tertentu (*earmarked*), dapat ditarik kembali ke dana umum berdasarkan keputusan pengurus.

### 3.2 Hierarki Entitas Domain Fund (5+1 Entitas Terpisah)
Sesuai `docs/phase_0_5/DATA_DICTIONARY_REVISED.md` (Section 5: *Fund Model — Policy-Neutral*) dan `docs/phase_0_5/ERD_REVISED.md`, satu tabel `funds` **TIDAK BOLEH** mencampur seluruh event mutasi. Domain dipecah tegas menjadi:

| Entitas | Sifat | Peran Domain | Dampak ke GL (`JournalPostingService`) |
| :--- | :--- | :--- | :--- |
| **`Fund`** | Master | Wadah identitas dana (`code`, `name`, `fund_type`, `account_id` policy-neutral, `program_id`, `academic_year`, `status`). | Tidak ada (master data). |
| **`FundAllocation`** | Dokumen & Bucket | Penetapan plafon/sumber dana yang masuk/ditugaskan ke suatu `Fund` pada periode fiskal tertentu (`allocated_amount`). | **YA** — saat disetujui/diposting (menambah saldo kredit akun pengendali dana `21xx`). |
| **`FundCommitment`** | Reservasi / Encumbrance | Penguncian sementara sebagian saldo tersedia sebelum kas benar-benar cair (misal: persetujuan proposal panitia / PO percetakan modul). | **TIDAK (Memo Subledger)** — mengunci `available_amount`, bukan perpindahan kas fisik. |
| **`FundRealization`** | Pencairan / Disbursement | Realisasi penyaluran kas keluar (`Bank OUT` / `Kas OUT`) kepada penerima (`Counterparty::ROLE_PAYEE`, misal *FK2MI Bantarsari*). Dapat mencairkan dari komitmen (`from_committed`) maupun langsung dari `available`. | **YA** — saat disetujui/diposting (`Dr Akun Dana 21xx / Cr Bank/Kas 11xx`). |
| **`FundReturn`** | Pengembalian Sisa Dana | Pengembalian sisa kas dari panitia/penerima atas suatu `FundRealization` yang tidak habis terpakai (*LPJ sisa kegiatan*, `Bank IN` / `Kas IN`). | **YA** — saat disetujui/diposting (`Dr Bank/Kas 11xx / Cr Akun Dana 21xx`), mengembalikan kapasitas `available_amount`. |
| **`FundLedgerEntry`** | *Append-Only Subledger* | Buku pembantu mutasi dana *write-once, immutable* yang merekam setiap perubahan saldo finansial dan memo, memungkinkan rekonstruksi saldo per tanggal (*point-in-time*) dan rekonsiliasi eksak terhadap GL. | Referensi 1:1 ke `journal_entry_id` untuk event finansial. |

---

## 4. FORMULA INVARIANT SALDO DANA (FUND BALANCE MATHEMATICS)

Seluruh perhitungan moneter di Domain Fund **wajib menggunakan `DECIMAL(18,2)` + `BCMath` / `Money` Value Object dengan NOL `(float)` cast**.

### 4.1 Formula Kanonikal Saldo Tersedia
Untuk setiap `FundAllocation` maupun agregasi per `Fund`:

$$\text{Net Realized} = \text{Disbursed} - \text{Returned}$$
$$\text{GL Carrying Balance (Liability/Fund Subledger)} = \text{Allocated} - \text{Disbursed} + \text{Returned} = \text{Allocated} - \text{Net Realized}$$
$$\text{Available Balance} = \text{Allocated} - \text{Committed} - \text{Disbursed} + \text{Returned} = \text{GL Carrying Balance} - \text{Committed}$$

### 4.2 Invariant Matematis Wajib (Hard Guards)
1. **Non-Negativity:** `allocated_amount >= 0`, `committed_amount >= 0`, `disbursed_amount >= 0`, `returned_amount >= 0`.
2. **Return Ceiling Guard (Anti-Phantom Return):**
   $$\text{returned\_amount} \le \text{disbursed\_amount}$$
   Pengembalian dana untuk suatu realisasi tidak boleh melebihi nominal realisasi yang pernah dicairkan (`SUM(returns for realization) <= realization.amount`).
3. **Negative Balance Guard (Safe Default — Zero Deficit):**
   $$\text{allocated\_amount} - \text{committed\_amount} - \text{disbursed\_amount} + \text{returned\_amount} \ge 0.00$$
   $$\text{disbursed\_amount} - \text{returned\_amount} \le \text{allocated\_amount}$$
   *(Catatan temuan baseline: constraint lama `disbursed_amount <= allocated_amount` pada migrasi Phase 3 akan gagal secara keliru pada skenario return-lalu-pencairan-ulang meskipun `available >= 0`; lihat audit detail di `P9_0_BASELINE_REPORT.md` dan `PHASE_9_DATA_MODEL.md`).*
4. **Commitment Settlement Guard:** Pencairan yang merujuk pada suatu `FundCommitment` tidak boleh melebihi sisa komitmen yang masih aktif (`commitment.remaining_amount`).
5. **GL Tie-Out Invariant:** Pada setiap titik waktu (*as-of date*), total `GL Carrying Balance` seluruh `Fund` yang terhubung ke akun pengendali `A` (`2110`, `2120`, dst.) **HARUS SAMA PERSIS (selisih = Rp 0,00)** dengan saldo kredit bersih akun `A` pada General Ledger (`journal_lines` dari jurnal berstatus `posted`/`reversed`).

---

## 5. SIKLUS HIDUP DANA & PERILAKU BISNIS (FUND LIFECYCLE)

### 5.1 Contoh Kasus Nyata dari Spesifikasi REV.3 (Workbook Maret 2026)
> **Sumber:** `doc/spec_full.txt` Section 7.1 — *Contoh Alokasi Ops Modul II 2025/2026*  
> - **Bank Statement:** `FK2MI Bantarsari` | Uraian: `Alokasi Ops Modul II 2025/2026` | **DEBET Bank:** `Rp 6.069.000,00` (Rekening BRI Giro 304 — COA `1130`)  
> - **Normalisasi Phase 5/6:** `direction = OUT`, `counterparty_role = PAYEE`, `counterparty = FK2MI Bantarsari`, `fund = Alokasi Ops Modul II 2025/2026` (legacy code `2216` $\rightarrow$ canonical control account `2110` Alokasi Operasional Modul).  
> - **Verifikasi Phase 9:** Sistem memeriksa apakah `Fund` *Alokasi Ops Modul II 2025/2026* memiliki `available_amount >= 6.069.000,00` pada periode terbuka. Jika ya, dibuat `FundRealization` yang disetujui Checker, memposting jurnal via `JournalPostingService`:  
>   - `Dr 2110 Alokasi Operasional Modul (fund_id = X)` — `Rp 6.069.000,00`  
>   - `Cr 1130 Bank BRI Giro 304 (bank_account_id = Giro 304)` — `Rp 6.069.000,00`  
>   dan menuliskan entri *append-only* `FUND_REALIZED` pada `fund_ledger_entries`.

### 5.2 Alur End-to-End Operasional Dana
1. **Inisiasi Master Fund:** `ACCOUNTING_ADMIN` membuat master `Fund` (terhubung ke `account_id` yang sah dan *postable* serta `program_id` opsional).
2. **Penetapan Alokasi (`FundAllocation`):** Operator membuat draf alokasi (baik dari penerimaan kas terikat `Bank IN`, penyisihan internal, maupun saldo awal pembukaan `OpeningBalanceSource`), lalu Checker menyetujui & memposting ke GL.
3. **Penguncian Komitmen (`FundCommitment` — Opsional):** Saat panitia/FK2MI mengajukan rencana biaya yang telah disetujui, operator mengunci pagu dana (`committed_amount` naik, `available_amount` turun; belum ada mutasi kas/GL). Komitmen dapat dicairkan penuh/parsial atau dilepas kembali (*released/cancelled*).
4. **Realisasi Pencairan (`FundRealization`):** Saat kas disalurkan (langsung atau melalui mutasi `BankTransaction` OUT bertipe `ALLOCATION_DISBURSEMENT`), operator mengajukan draf realisasi (opsional terikat pada `fund_commitment_id` dan `business_transaction_id`), Checker menyetujui $\rightarrow$ `JournalPostingService` memposting jurnal $\rightarrow$ saldo `disbursed_amount` & `fund_ledger_entries` diperbarui atomik.
5. **Pengembalian Sisa Dana (`FundReturn`):** Apabila panitia mengembalikan sisa dana pasca kegiatan (misal Rp 500.000,00 dari pencairan Rp 6.069.000,00), operator mencatat draf `FundReturn` yang merujuk pada `fund_realization_id` spesifik dan bukti setor bank/kas, Checker menyetujui $\rightarrow$ jurnal pengembalian diposting $\rightarrow$ `returned_amount` naik dan `available_amount` bertambah Rp 500.000,00.
6. **Penutupan / Penyelesaian Dana (`COMPLETED`):** Fund/allocation hanya dapat ditutup apabila `committed_amount = 0.00` dan seluruh sisa dana (`available_amount`) telah nihil atau dipindahkan/diakui sesuai kebijakan akuntansi resmi yang disetujui.

---

## 6. INTEGRASI DENGAN DIMENSI "RINCIAN KAS RIIL"

Sesuai `doc/spec_full.txt` Section 9.1 dan `OPEN_DECISIONS.md` (`D12`):
- **Prinsip Utama:** Laporan *Rincian Kas Riil* pada Phase 11 **tidak boleh** membaca sel Excel dan **tidak boleh** memecah satu rekening bank menjadi rekening bayangan.
- **Peran Phase 9:** Phase 9 wajib menyediakan fondasi data dimensional (`fund_id` + `bank_account_id` + `program_id` pada setiap mutasi `fund_ledger_entries` dan `journal_lines`) serta **Read-Only Position Query** (`FundPositionService`) yang dapat menghitung posisi setiap `Fund` berdasarkan rekening bank/kas sumber dan tujuan penyalurannya, dengan jaminan matematis:
  - Total posisi *Fund Subledger* per akun pengendali `21xx` = Saldo GL akun `21xx`.
  - Posisi *Fund × BankAccount* menyediakan *net cash attributable per fund per bank account* sebagai bahan baku sah untuk laporan `RINCIAN KAS RIIL` pada Phase 11.

---

## 7. BATASAN RUANG LINGKUP (SCOPE BOUNDARY)

### In-Scope Phase 9:
- Penyempurnaan master `Fund` & `FundAllocation` dengan tata kelola *Maker-Checker*, RBAC ketat, dan *PostgreSQL constraints*.
- Entitas event-level penuh: `FundCommitment`, `FundRealization`, `FundReturn`, dan buku pembantu *append-only* `FundLedgerEntry`.
- Integrasi penuh ke **Single Accounting Core** (`JournalPostingService`) tanpa mesin jurnal kedua.
- Penutupan celah otomasi `ALLOCATION_DISBURSEMENT` pada `AutoPostEligibilityPolicy` & `BusinessTransactionPostingCoordinator`.
- Layanan rekonsiliasi *Fund Subledger-to-GL* (`FundGlReconciliationService`) dan integrasi pemblokir tutup periode pada `FiscalPeriodService::closePeriod()`.
- Endpoint posisi dana & proyeksi dimensional (*Fund Position / Rincian Kas Riil readiness*).

### Explicit Out-of-Scope Phase 9:
- **RINCIAN MAKMUR** (dilarang selamanya sesuai Rule R14 / L3).
- Mesin rekonsiliasi rekening koran bank L1–L4 (lingkup **Phase 10**).
- Ekspor PDF/Excel lengkap 12 laporan keuangan (lingkup **Phase 11**).
- Antarmuka pengguna Vue 3 SPA (lingkup **Phase 12**).
- Migrasi penuh data historis workbook Maret 2026 (lingkup **Phase 13**).
- *Refund* tunai kelebihan bayar piutang `2200` (`CR-P8-001` — tetap terpisah di luar modul Fund `21xx`).
