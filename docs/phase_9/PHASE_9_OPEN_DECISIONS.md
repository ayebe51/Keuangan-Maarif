# DAFTAR KEPUTUSAN TERBUKA (OPEN DECISIONS LOG)
## PHASE 9 — FUND / ALLOCATION SUBLEDGER & RESTRICTED FUND GOVERNANCE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / FOR PROJECT OWNER & ACCOUNTING COMMITTEE REVIEW  
**Date:** 2 Desember 2026  
**Document Code:** DEC-PHASE-9-LOG  

---

## 1. PANDUAN PENETAPAN KEPUTUSAN

Dokumen ini mendaftar seluruh keputusan bisnis, kebijakan akuntansi, dan desain teknis Phase 9 yang **memerlukan pengesahan tertulis dari Project Owner / Komite Akuntansi** sebelum penulisan kode dan migrasi database Phase 9 dimulai.

Sesuai prinsip tata kelola proyek:
> **"Jangan mengisi kekosongan dengan asumsi sebagai fakta. Setiap ambiguitas kebijakan akuntansi dan bisnis wajib didokumentasikan beserta Safe Default dan Rekomendasi Arsitek."**

---

## 2. BUSINESS DECISIONS (KEPUTUSAN BISNIS)

### BD-F01: Kebijakan Defisit / Talangan Dana Sementara (Deficit / Advance Policy)
- **Kategori:** Business & Risk Governance
- **Status:** `PROPOSED (RECOMMENDED: STRICT ZERO DEFICIT / HARD BLOCK)`
- **Pertanyaan:** Apakah pencairan dana (`FundRealization`) boleh melebihi `available_amount` dengan status *advance/talangan* (misal kegiatan mendesak sebelum dana madrasah terkumpul penuh), ataukah sistem **mutlak memblokir** saldo negatif (`available < 0`)?
- **Opsi:**
  - *Opsi 1 (Strict Zero Deficit — Hard Block):* Semua realisasi dan komitmen wajib $\le$ `available_amount`. Jika dana kurang, Pengurus Cabang harus terlebih dahulu menyetujui alokasi tambahan (`internal_earmark` resmi) sebelum pencairan dapat dilakukan.
  - *Opsi 2 (Authorized Deficit / Advance):* Fund dengan flag `allow_deficit = true` boleh bersaldo negatif hingga batas plafon tertentu dengan approval khusus `SUPER_ADMIN`.
- **Dampak Finansial:** Opsi 2 berisiko menimbulkan *inter-fund borrowing* tersembunyi (memakai dana terikat program lain tanpa sadar) dan menyulitkan audit amanah dana.
- **Safe Default:** **Opsi 1 (Hard Block `available >= 0.00` di level PostgreSQL CHECK & Domain Guard).**
- **Rekomendasi Arsitek:** Pilih **Opsi 1**. Jika terjadi talangan internal sementara, catat secara eksplisit melalui `FundAllocation (source_type = internal_earmark)` agar jejak sumber kas dan tanggung jawab pengembaliannya 100% transparan di GL.

---

### BD-F02: Tata Kelola Penutupan & Pengalihan Sisa Dana Kegiatan (Unused Fund Closure & Reallocation)
- **Kategori:** Business Governance
- **Status:** `NEEDS PROJECT OWNER APPROVAL`
- **Pertanyaan:** Setelah sebuah kegiatan temporer selesai (misal *Alokasi Ops Modul II 2025/2026* atau *Dana Ramadhan 1447H*) dan masih terdapat sisa dana `available_amount > 0`, bagaimana prosedur penutupan dan perlakuan sisa dananya?
- **Opsi:**
  - *Opsi 1 (Wajib Nol Sebelum Tutup — Transfer/Reallocation Eksplisit):* Fund tidak boleh berstatus `completed` selama `available_amount > 0`. Sisa dana harus dipindahkan terlebih dahulu ke Fund lain (*reallocation*) atau diakui ke Ekuitas/Pendapatan Lainnya melalui dokumen penutupan yang disetujui `APPROVER`/`SUPER_ADMIN` dengan SK/Berita Acara.
  - *Opsi 2 (Auto-Release ke Surplus Umum):* Menutup Fund secara otomatis memindahkan seluruh sisa dana ke akun `3200` (Surplus Berjalan).
- **Dampak Finansial:** Opsi 2 berisiko menyalahi amanah jika dana yang ditutup berjenis `restricted`.
- **Safe Default:** **Opsi 1 (Blokir penutupan selama `committed > 0` atau `available > 0`).**
- **Rekomendasi Arsitek:** Pilih **Opsi 1** dengan pembedaan jenis dana: `restricted` hanya boleh direalokasi dengan SK Pimpinan Cabang, sedangkan `unrestricted` dapat dilepas kembali ke `3200` dengan persetujuan Maker-Checker.

---

### BD-F03: Penggunaan Komitmen Dana (`FundCommitment`) — Wajib vs Opsional
- **Kategori:** Operational Workflow
- **Status:** `PROPOSED (RECOMMENDED: OPTIONAL ENCUMBRANCE)`
- **Pertanyaan:** Apakah setiap pencairan dana (`FundRealization`) **wajib** didahului pembuatan `FundCommitment` (seperti PO/proposal ter-approve), ataukah `FundCommitment` bersifat **opsional** (pencairan rutin dapat langsung dari `available_amount`)?
- **Opsi:**
  - *Opsi 1 (Opsional — Dual Mode):* Mendukung pencairan langsung (`from_committed = false`) maupun pencairan dari komitmen (`from_committed = true` + `fund_commitment_id`).
  - *Opsi 2 (Wajib Komitmen untuk Semua Pencairan):* Setiap realisasi harus memiliki komitmen terlebih dahulu.
- **Dampak Operasional:** Opsi 2 akan memperlambat rekonsiliasi pencairan rutin yang berasal dari mutasi bank harian (contoh: *FK2MI Bantarsari* pada Workbook Maret 2026).
- **Safe Default:** **Opsi 1 (Opsional / Dual Mode).**
- **Rekomendasi Arsitek:** Pilih **Opsi 1**, konsisten dengan kontrak `FundService::disburse(..., bool $fromCommitted = false)` yang sudah ada sejak Phase 4.

---

### BD-F04: Tingkat Otorisasi Penyetuju Dana & Role `APPROVER`
- **Kategori:** RBAC & Governance
- **Status:** `NEEDS PROJECT OWNER APPROVAL`
- **Pertanyaan:** Apakah role `APPROVER` (Bendahara Cabang) diberikan hak akses penuh untuk menyetujui *Fund Allocation*, *Fund Realization*, dan *Fund Return* (mengingat saat ini di `RbacSeeder.php`, `APPROVER` belum memiliki permission `fund.*`), dan apakah `ACCOUNTING_OPERATOR` boleh mengajukan draf `FundReturn` (`fund.return`)?
- **Opsi:**
  - *Opsi 1 (Konsisten dengan Maker-Checker Phase 7 & 8):* `ACCOUNTING_OPERATOR` bertugas sebagai Maker (`fund.view`, `fund.allocate`, `fund.realize`, `fund.return`), sedangkan `APPROVER` & `ACCOUNTING_ADMIN` bertugas sebagai Checker (`fund.view`, `fund.approve`, `journal.approve`) dengan larangan mutlak self-approval (`DEC-002`).
  - *Opsi 2 (Khusus `ACCOUNTING_ADMIN` saja):* Hanya `ACCOUNTING_ADMIN` yang boleh menyetujui transaksi dana.
- **Safe Default:** **Opsi 1 (Maker = `ACCOUNTING_OPERATOR`, Checker = `APPROVER` / `ACCOUNTING_ADMIN`, `Maker != Checker`).**
- **Rekomendasi Arsitek:** Pilih **Opsi 1** agar pemisahan tugas (*Segregation of Duties*) berjalan seragam di seluruh modul (Journal, Receivable, dan Fund).

---

## 3. ACCOUNTING POLICY DECISIONS (KEPUTUSAN KEBIJAKAN AKUNTANSI)

### AD-F01: Klasifikasi Akuntansi Akun `21xx` / `22xx` — Fund Liability vs Restricted Equity *(Menutup Open Decision REV.3 `D2`)*
- **Kategori:** Financial Statement Classification (Balance Sheet & P&L)
- **Status:** `NEEDS ACCOUNTING COMMITTEE APPROVAL (CRITICAL)`
- **Konteks:** Pada `docs/decisions/OPEN_DECISIONS.md` (`D2`), klasifikasi resmi akun `21xx`/`22xx` (Alokasi Ops Modul, Alokasi ASAS, Dana Beasiswa, Dana Abadi) masih berstatus `OPEN`. Saat ini `CoaSeeder.php` dan `AccountMappingResolver.php` (Phase 7) memetakan `2100`/`2110`/`2120` sebagai **`TYPE_LIABILITY` (Kewajiban & Dana Terikat, Saldo Normal KREDIT)**.
- **Opsi:**
  - *Opsi A (Fund Liability Bucket — `21xx` Liability, Konsisten Phase 7):* Seluruh dana alokasi operasional/kegiatan (Modul, ASAS, SK, PAT/UM) dicatat sebagai Liabilitas Dana Terikat (`21xx`). Penerimaan/alokasi mengkredit `21xx`; realisasi mendebit `21xx` (`P&L Neutral`).
  - *Opsi B (Hybrid ISAK 35 — Liability untuk Dana Titipan Kegiatan + Restricted Equity `3xxx` untuk Dana Abadi):* Dana kegiatan operasional (`2110`, `2120`) tetap `TYPE_LIABILITY`, sementara dana abadi jangka panjang (`DANA-ABADI`) diizinkan menunjuk akun `TYPE_EQUITY` (*Aset Neto Dengan Pembatasan*, `33xx`, saldo normal KREDIT).
- **Dampak Finansial:** Berpengaruh langsung pada penyajian Neraca (rasio Liabilitas vs Ekuitas) di Phase 11.
- **Safe Default:** **Opsi A (`TYPE_LIABILITY` di bawah `2100`, sesuai implementasi Phase 7 `AccountMappingResolver::resolveFundAllocationAccount()`).**
- **Rekomendasi Arsitek:** Tetapkan **Opsi A** untuk MVP/Phase 9 agar 100% sinkron dengan Phase 7 dan Workbook Maret 2026, sambil tetap mempertahankan kolom `funds.account_id` yang *policy-neutral* jika Opsi B diperlukan di fase ISAK 35 lanjutan.

---

### AD-F02: Pola Jurnal Sumber Penetapan Alokasi Dana (`FundAllocation.source_type`)
- **Kategori:** Double-Entry Recognition Policy
- **Status:** `NEEDS ACCOUNTING COMMITTEE APPROVAL (CRITICAL)`
- **Pertanyaan:** Bagaimana sumber pendanaan (`Debit` counterpart) yang sah ketika sebuah `FundAllocation` disetujui dan diposting ke GL (`Cr 21xx`)?
- **Opsi:**
  - *Opsi 1 (Mendukung 4 Sumber Kanonikal Terkontrol):*
    1. `cash_receipt`: `Dr Bank/Kas (11xx)` / `Cr Fund Control (21xx)` (saat dana diterima langsung sebagai dana terikat di bank).
    2. `internal_earmark`: `Dr Surplus/Ekuitas (3200)` atau akun sumber yang disetujui / `Cr Fund Control (21xx)` (saat Pengurus Cabang menyisihkan dana internal).
    3. `opening_balance`: `Dr Ekuitas Saldo Awal (3100)` / `Cr Fund Control (21xx)` (saldo awal dari *Neraca Awal*).
    4. `reallocation`: `Dr Fund Control Sumber (21xx)` / `Cr Fund Control Tujuan (21xx)` (pengalihan antar pos dana).
  - *Opsi 2 (Hanya `cash_receipt` dan `opening_balance`):* Tidak mengizinkan penyisihan dari ekuitas/surplus.
- **Safe Default:** **Opsi 1 (4 sumber kanonikal dengan validasi akun sumber ketat di `AccountMappingResolver`).**
- **Rekomendasi Arsitek:** Pilih **Opsi 1** karena pada praktik LP Ma'arif terdapat baik dana yang masuk langsung via transfer bank (`cash_receipt`), saldo historis Neraca Awal (`opening_balance`), maupun penyisihan dari kas/surplus pengurus (`internal_earmark`).

---

### AD-F03: Hubungan `RINCIAN KAS RIIL` — Laporan Manajerial Dimensional vs Akun Bank Terpisah *(Menutup Open Decision REV.3 `D12`)*
- **Kategori:** Cash & Fund Reporting Architecture
- **Status:** `PROPOSED (RECOMMENDED: MANAGERIAL DIMENSIONAL VIEW FROM LEDGER)`
- **Konteks:** `docs/decisions/OPEN_DECISIONS.md` (`D12`) mempertanyakan apakah *RINCIAN KAS RIIL* merupakan akun akuntansi kas terpisah (*Restricted Cash accounts*) ataukah laporan manajerial hasil perpotongan dimensi `Fund × BankAccount/CashAccount`.
- **Opsi:**
  - *Opsi 1 (Dimensional Managerial View — Safe Default REV.3):* Kas fisik tetap berada pada 4 akun GL (`1110`, `1120`, `1130`, `1140`), sedangkan posisi per kegiatan/alokasi dihasilkan dari perpotongan dimensi `fund_id × bank_account_id` pada `fund_ledger_entries` & `journal_lines`.
  - *Opsi 2 (Sub-Akun Restricted Cash di COA):* Memecah setiap rekening bank menjadi puluhan sub-akun kas per kegiatan.
- **Dampak Finansial:** Opsi 2 akan menghancurkan rekonsiliasi rekening koran bank (Phase 10) karena bank hanya menerbitkan 1 rekening koran per rekening BRI.
- **Safe Default:** **Opsi 1 (Dimensional View dari Ledger + Fund Subledger).**
- **Rekomendasi Arsitek:** Kunci **Opsi 1**.

---

### AD-F04: Kebijakan Auto-Post untuk `ALLOCATION_DISBURSEMENT` (P9.6)
- **Kategori:** Accounting Automation Policy
- **Status:** `PROPOSED (RECOMMENDED: CONDITIONAL DETERMINISTIC AUTO-POST LIKE P8.6)`
- **Pertanyaan:** Setelah celah `ALLOCATION_DISBURSEMENT` pada `AutoPostEligibilityPolicy` ditutup, apakah pencairan dana dari mutasi bank OUT boleh di-auto-post apabila memenuhi 11 gerbang otomasi + `EXACT_MATCH` alokasi + saldo dana cukup, ataukah seluruh pencairan dana wajib persetujuan manual human Checker?
- **Opsi:**
  - *Opsi 1 (Deterministic Auto-Post Bersyarat — Pola P8.6):* Diizinkan hanya jika `fund_match_status === 'EXACT_MATCH'`, rule ter-approve dengan `auto_post = true`, nominal $\le$ `max_auto_post_amount`, saldo `available_amount >= amount`, dan bukan `from_committed` yang ambigu. Selain itu diarahkan ke *Human Review Queue*.
  - *Opsi 2 (Human Approval Only):* Semua `ALLOCATION_DISBURSEMENT` selalu membutuhkan persetujuan human Checker (`REQUIRES_HUMAN_REVIEW`).
- **Safe Default:** **Opsi 2 (Human Approval Only)** sampai rule otomasi spesifik diaktifkan (`auto_post = true`, default = `false`, `max_auto_post_amount = 0.00`).
- **Rekomendasi Arsitek:** Implementasikan mekanisme gate deterministik **Opsi 1** (mirroring P8.6) dengan default rule `auto_post = false` sehingga aman secara default namun siap untuk otomasi terkontrol saat diaktifkan oleh Approver.

---

### AD-F05: Perlakuan Direct Manual Journal ke Akun Pengendali Dana (`2110` / `2120`)
- **Kategori:** Subledger-to-GL Control Governance
- **Status:** `PROPOSED (RECOMMENDED: HARD BLOCK DIRECT MANUAL POSTING + PERIOD CLOSE GATE)`
- **Pertanyaan:** Apakah posting jurnal manual bebas via `POST /api/v1/journal-entries` ke akun pengendali dana (`2110`, `2120`, dst.) harus diblokir sejak awal (*preventive*), atau cukup dideteksi dan diblokir saat tutup periode (*detective*)?
- **Opsi:**
  - *Opsi 1 (Preventive + Detective — Defense-in-Depth):* Memblokir jurnal manual bebas ke akun pengendali yang terdaftar di `funds.account_id` kecuali melalui layanan domain Fund/OpeningBalance, **DAN** tetap memasang gate `FundGlReconciliationService` di `FiscalPeriodService::closePeriod()`.
  - *Opsi 2 (Detective Only saat Period Close):* Mengizinkan jurnal manual ke `2110`, lalu memblokir saat `closePeriod()` jika timbul selisih.
- **Safe Default:** **Opsi 1 (Preventive + Detective).**
- **Rekomendasi Arsitek:** Pilih **Opsi 1** agar selisih Subledger vs GL dicegah sebelum terjadi, bukan baru diketahui di akhir bulan. *(Catatan: perlu memastikan test Phase 3/7 yang ada tidak membuat manual journal bebas ke `2110` secara tidak sengaja; akan diverifikasi pada P9.1/P9.7).*

---

## 4. TECHNICAL DESIGN DECISIONS (KEPUTUSAN TEKNIS)

### TD-F01: Penetapan `account_id` pada 3 Master Fund Seeder (`MasterDataSeeder.php`)
- **Status:** `PROPOSED`
- **Temuan Baseline:** `MasterDataSeeder.php` saat ini men-seed `DANA-ABADI`, `DANA-RAMADHAN`, `DANA-BEASISWA` dengan `account_id = NULL`.
- **Rekomendasi:** Menambahkan akun pengendali kanonikal (atau memetakan eksplisit ke sub-akun di bawah `2100`, misalnya `2110`/`2120` atau menambah `2130` Alokasi Dana Program & Sosial) sehingga tidak ada lagi Fund aktif tanpa `account_id` yang jelas.

### TD-F02: Penambahan Dimensi `program_id` pada `journal_lines` & `business_transactions`
- **Status:** `PROPOSED`
- **Temuan Baseline:** `journal_lines` dan `business_transactions` memiliki `fund_id`, tetapi belum memiliki `program_id` (padahal tabel `programs` sudah ada sejak Phase 4 dan `IMPLEMENTATION_PLAN.md` Section 6 mencantumkan `program_id` sebagai dimensi opsional).
- **Rekomendasi:** Tambahkan kolom nullable `program_id` FK $\rightarrow$ `programs.id` pada `funds` (utama) dan opsional pada `journal_lines` agar *drill-down* Phase 11 (*Rincian Kas Riil* & Laporan Program) berjalan cepat dan bersih.

### TD-F03: Migrasi Endpoint Legacy Phase 4 (`/api/v1/funds/{id}/allocate`, `commit`, `disburse`, `return`)
- **Status:** `NEEDS PROJECT OWNER APPROVAL`
- **Temuan Baseline:** Empat endpoint lama di `FundController` memutasi `fund_allocations` secara langsung tanpa GL, tanpa Maker-Checker, dan tanpa RBAC.
- **Opsi:**
  - *Opsi 1 (Hard Upgrade ke Workflow Phase 9 — Recommended):* Menutup mutasi langsung tanpa GL pada endpoint lama (mengarahkan ke endpoint kanonikal `/fund-allocations`, `/fund-commitments`, `/fund-realizations`, `/fund-returns` dengan RBAC & Maker-Checker) dan memperbarui 2 test legacy di `MasterDataTest.php`.
  - *Opsi 2 (Dual Path):* Membiarkan endpoint lama tetap aktif untuk kompatibilitas API sementara. *(TIDAK DISARANKAN karena membuka backdoor shadow subledger!)*.
- **Safe Default:** **Opsi 1 (Zero Backdoor — Seluruh mutasi dana wajib melewati GL & Maker-Checker).**
