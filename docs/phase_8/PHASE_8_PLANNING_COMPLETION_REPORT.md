# LAPORAN PENYELESAIAN PERENCANAAN ARSITEKTUR FASE 8
## (PHASE 8 PLANNING COMPLETION REPORT)
### Receivables Subledger & School Tuition Management: Domain Discovery, Architecture Design & Implementation Planning

**Project:** Sistem Keuangan LP Ma’arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Branch:** `main`  
**Baseline Git Commit:** `267c0e2` (*docs(phase_7): update and implement PHASE_7_FINAL_ACCEPTANCE_RECONCILIATION modules*)  
**Execution Date:** 25 November 2026  
**Auditor / System Architect:** Principal Software Architect & Accounting Systems Specialist  
**Authorization Mode:** READ-ONLY ARCHITECTURE PLANNING (NO APPLICATION CODE / HARD STOP RESPECTED)  

---

## 1. EXECUTIVE SUMMARY

Berdasarkan mandat resmi **Project Owner Directive: Phase 8 — Receivables Subledger & School Tuition Management (Domain Discovery, Architecture Design & Implementation Planning)**, seluruh tahapan perancangan arsitektur, pemetaan domain bisnis, penyusunan model data, formulasi jurnal akuntansi, desain API, analisis ancaman adversarial, dan penyusunan roadmap implementasi telah diselesaikan secara komprehensif 100%.

Perencanaan Phase 8 ini mematuhi instruksi pembatasan ketat (*Strict Hard Stop*):
- **Nol Kode Aplikasi Ditulis:** Tidak ada migrasi database yang dijalankan, tidak ada model, controller, service, atau route yang dibuat, dan dependensi composer/database tidak diubah.
- **Single Accounting Core Compliance:** Desain subledger piutang terintegrasi penuh ke dalam mesin akuntansi Phase 7 (`JournalPostingService`) tanpa membuat mesin pembukuan kedua (*zero shadow ledger*).
- **Subledger-to-GL Exact Reconciliation:** Seluruh mekanisme pencatatan buku pembantu piutang append-only (`receivable_ledger_entries`) dirancang menjamin keselarasan saldo matematis terhadap Akun General Ledger `1210` (Piutang Madrasah).

Hasil evaluasi kesiapan implementasi:
### **STATUS AKHIR: `READY WITH OPEN DECISIONS`**
*(Siap Direview Project Owner dengan Catatan 3 Keputusan Terbuka Kritis di Bidang Bisnis & Kebijakan Akuntansi yang Memerlukan Otorisasi Tertulis)*

---

## 2. REPOSITORY BASELINE

Pemeriksaan repositori dan basis data per 25 November 2026:
- **Branch Aktif:** `main`
- **Head Commit:** `267c0e2 docs(phase_7): update and implement PHASE_7_FINAL_ACCEPTANCE_RECONCILIATION modules`
- **Kondisi Sumber Daya:** 
  - Seluruh 366 tes Phase 7 berstatus lulus (100% Green).
  - Database PostgreSQL 16.11 (`maarif_keuangan`) aktif dan konsisten.
  - Tabel `receivables` dan `receivable_allocations` awal telah tersedia sejak migrasi dasar Agustus 2026 dan siap ditingkatkan.

---

## 3. DOMAIN DISCOVERY FINDINGS

Dari penelusuran domain di `PHASE_8_DOMAIN_DISCOVERY.md`:
1. **Hierarki Subjek Piutang:** Subjek penagihan resmi berada pada tingkat **Lembaga/Madrasah Binaan** (`Counterparty::ROLE_SCHOOL`), bukan pada tingkat siswa/santri individual. Rincian SPP mikro murid dikelola internal oleh masing-masing madrasah.
2. **Katalog Jenis Tagihan:** Teridentifikasi 3 jenis tagihan utama:
   - Iuran Rutin Madrasah (`IN-IURAN`): Bulanan, flat per jenjang (RA/MI/MTs/MA/SMK).
   - Syahriyah (`SYAHRIYAH`): Kontribusi pendidikan bulanan kelembagaan.
   - Sumbangan Wajib Lembaga (`SWL`): Insidental/kegiatan semester (modul ASAS, Harlah, pembangunan).
3. **Karakteristik Keterlambatan:** Status `OVERDUE` bersifat administratif non-finansial (tanpa bunga/denda riba).

---

## 4. SCOPE & BUSINESS REQUIREMENTS

- **In-Scope:** Pengelolaan master tarif versioning, penerbitan draf invoice per madrasah dan massal (*batch generation*), buku pembantu piutang append-only, alokasi pembayaran serbaguna (1:1, 1:N, N:1, parsial, overpayment guard), integrasi Unapplied Cash (Akun 2200), jurnal GL via Phase 7, rekonsiliasi GL-Subledger, dan laporan aging piutang.
- **Out-of-Scope:** Data siswa individual, frontend UI (Phase 12), pelaporan laba rugi/neraca penuh (Phase 11), migrasi workbook Maret 2026 (Phase 13).

---

## 5. ARCHITECTURE DECISIONS SUMMARY

- **Pemisahan 6 Lapisan:** Billing/Invoice $\rightarrow$ Subledger Ledger $\rightarrow$ Payment Receipt $\rightarrow$ Allocation Engine $\rightarrow$ Single Accounting Core $\rightarrow$ Audit Trail.
- **Non-Retroactive Tariff Pattern:** Perubahan tarif tidak boleh mengubah nilai nominal tagihan historis yang telah terbit.
- **Pessimistic Two-Sided Row Locking:** `SELECT ... FOR UPDATE` pada baris invoice dan transaksi pembayaran untuk mencegah kondisi balapan alokasi ganda (*race condition*).

---

## 6. DATA MODEL SUMMARY

Detail skema didefinisikan pada `PHASE_8_DATA_MODEL.md`:
1. `billing_types`: Master katalog jenis tagihan organisasi.
2. `tariff_versions`: Penetapan tarif bertingkat berbasis versioning dan SK resmi.
3. `receivables` (Enhanced): Master tagihan terpadu dengan kolom subtotal, diskon, paid, outstanding, dan status lifecycle.
4. `invoice_items`: Rincian item tagihan (kuantitas * harga satuan = subtotal).
5. `receivable_allocations` (Enhanced): Tautan alokasi antara transaksi pembayaran bank dan invoice.
6. `receivable_ledger_entries`: Buku pembantu piutang *write-once, append-only* untuk audit historis lengkap.
7. `receivable_waivers`: Tata kelola pemutihan/penghapusan piutang resmi.

---

## 7. ACCOUNTING DESIGN SUMMARY

Detail jurnal didefinisikan pada `PHASE_8_ACCOUNTING_DESIGN.md`:
- **Akun Piutang Utama:** `1210` (Piutang Madrasah, Tipe Asset, Saldo Normal Debit).
- **Akun Pendapatan Iuran:** `4100` (Pendapatan Iuran & Sertifikasi, Tipe Revenue, Saldo Normal Kredit).
- **Akun Titipan Kas:** `2200` (Unapplied Cash, Tipe Liability, Saldo Normal Kredit).
- **Jurnal Penerbitan:** `Dr 1210` / `Cr 4100` (pada model akrual).
- **Jurnal Pelunasan Pas:** `Dr 1120 (Bank)` / `Cr 1210 (Piutang)` (P&L Netral).
- **Jurnal Pelunasan Berlebih (Overpayment):** Compound entry 3 baris: `Dr 1120 Bank (Total)`, `Cr 1210 Piutang (Pokok Tagihan)`, `Cr 2200 Titipan Kas (Kelebihan Dana)`.

---

## 8. PAYMENT ALLOCATION DESIGN

- Mendukung alokasi pembayaran 1:1 (pas), pembayaran cicilan/parsial, 1:N (satu transfer melunasi banyak invoice), dan N:1 (beberapa transfer mencicil 1 invoice).
- **Anti Negative Balance Guard:** Saldo tagihan dilarang bernilai negatif melalui database constraint `CHECK (outstanding_amount >= 0.00)`.

---

## 9. PHASE 7 INTEGRATION CONTRACT

- **Pembukaan Blokir `RECEIVABLE_PAYMENT`:** Pada Phase 7, auto-post untuk tipe ini diblokir karena ketiadaan subledger. Di Phase 8, `AutoPostEligibilityPolicy` diperbarui agar mengizinkan posting otomatis dengan syarat: transaksi bank memiliki alokasi deterministik yang valid, invoice berstatus `ISSUED`, dan aturan klasifikasi telah disetujui.
- **Integrasi Unapplied Cash (Akun 2200):** Dana kelebihan bayar otomatis dihubungkan ke `UnappliedCashHandler` dari Phase 7. Reklasifikasi saldo titipan kas ke tagihan baru dilakukan via jurnal `Dr 2200` / `Cr 1210` tanpa menyentuh bank.

---

## 10. SECURITY & TENANT ISOLATION DESIGN

- **Strict Multi-Tenant Scoping:** Setiap tabel dan query memverifikasi `organization_id`. Percobaan manipulasi lintas tenant digagalkan seketika dengan `CrossTenantViolationException`.
- **Maker-Checker Segregation of Duties:**
  - Pembuat draf invoice (`created_by`) dilarang bertindak sebagai penyetujui (`approved_by`).
  - Pembuat aturan tarif dilarang menyetujui tarifnya sendiri.
  - Pengusul pemutihan piutang dilarang mengesahkan pemutihan tersebut.

---

## 11. API ARCHITECTURE

Sebanyak 15 endpoint RESTful JSON dirancang pada `PHASE_8_API_DESIGN.md`:
- Master Data & Tarif: 3 endpoints
- Penagihan & Invoice: 4 endpoints
- Alokasi Pembayaran: 4 endpoints
- Pembebasan (Waivers): 2 endpoints
- Laporan & Rekonsiliasi: 2 endpoints
- Seluruh endpoint mutasi finansial mendukung header `Idempotency-Key`.

---

## 12. PROPOSED SUBPHASE BREAKDOWN

Roadmap implementasi dibagi menjadi 9 subfase bertahap pada `PHASE_8_IMPLEMENTATION_ROADMAP.md`:
- **P8.0:** Baseline Verification & Environment Setup
- **P8.1:** Master Data & Tariff Engine
- **P8.2:** Billing Rules & Mass Invoicing Engine
- **P8.3:** Append-Only Receivables Subledger & State Machine
- **P8.4:** Payment Allocation Engine (1:1, 1:N, N:1, Partial)
- **P8.5:** Overpayment Protection & Unapplied Cash Integration
- **P8.6:** Deterministic Bank Matching & AutoPost Policy Update
- **P8.7:** Accounting Core Integration & Subledger-to-GL Reconciliation
- **P8.8:** Golden Gate Test Suite, Concurrency & Adversarial Verification

---

## 13. ADVERSARIAL REVIEW FINDINGS

Pada `PHASE_8_ADVERSARIAL_REVIEW.md`, telah dianalisis 20 risiko arsitektur dan kegagalan finansial:
- Seluruh risiko (termasuk double allocation, negative balance, premature revenue recognition, dan cross-tenant leakage) telah dipasangkan mitigasi multi-lapis (RDBMS Constraints, Domain Invariants, Pessimistic Locking, dan Maker-Checker).
- Disusun matriks pengujian adversarial yang wajib diimplementasikan di Subphase P8.8.

---

## 14. OPEN BUSINESS DECISIONS (MEMERLUKAN KEPUTUSAN PO)

1. **BD-01 (Kewenangan Sentralisasi):** Apakah penerbitan tagihan madrasah sentralistik 100% oleh Pengurus Cabang, atau madrasah memiliki portal mandiri? *(Rekomendasi Arsitek: Sentralisasi Penuh oleh Cabang).*
2. **BD-02 (Lingkup Siswa vs Agregat Madrasah):** Penegasan resmi bahwa Cabang hanya menagih lembaga madrasah, bukan siswa per siswa. *(Rekomendasi Arsitek: Agregat Madrasah).*
3. **BD-03 (Kebijakan Denda/Bunga):** Penegasan resmi bebas denda dan bunga uang (Bebas Riba). *(Rekomendasi Arsitek: Nol Denda Finansial).*

---

## 15. OPEN ACCOUNTING DECISIONS (MEMERLUKAN KEPUTUSAN KOMITE AKUNTANSI)

1. **AD-01 (Metode Pengakuan Pendapatan Piutang):**
   - Apakah menggunakan **Model A (Full Accrual Basis)**: Jurnal pendapatan `Cr 4100` diakui saat invoice terbit?
   - Ataukah **Model B (Cash-Basis Subledger Hybrid)**: Pendapatan `Cr 4100` baru diakui saat kas diterima di bank, sementara invoice hanya memo pembantu?
   *(Rekomendasi Arsitek: Model A Full Accrual dengan penyisihan piutang).*
2. **AD-02 (Dasar Hukum Pemutihan Piutang / Write-off):** Apakah penghapusan piutang madrasah cukup via persetujuan Bendahara Cabang (`APPROVER`) atau wajib SK Ketua Cabang? *(Rekomendasi Arsitek: Wajib SK Ketua Cabang).*

---

## 16. IMPLEMENTATION RISKS

1. **Risiko Diskrepansi Subledger vs GL:** Dapat terjadi jika ada jurnal manual langsung ke Akun `1210` tanpa melewati modul piutang. *(Mitigasi: Pasang trigger/guard pemblokiran).*
2. **Risiko Keterlambatan Penetapan Tarif:** Jika SK tarif terlambat terbit, tagihan rutin bulanan tertunda. *(Mitigasi: Sediakan fitur draf tarif yang dapat disahkan retroaktif sebelum periode dimulai).*

---

## 17. IMPLEMENTATION READINESS ASSESSMENT

Evaluasi kesiapan dimensi Phase 8:

| Dimensi Arsitektur | Status Evaluasi | Catatan Kesiapan |
| :--- | :---: | :--- |
| **Domain Model & Boundary** | **VERIFIED** | Batas domain jelas, tidak ada percampuran dengan siswa mikro. |
| **Data Schema & Constraints** | **VERIFIED** | PostgreSQL constraints lengkap (CHECK, FK, UNIQUE, INDEX). |
| **Single Accounting Core Link** | **VERIFIED** | Terhubung penuh ke `JournalPostingService` Phase 7. |
| **Tenant Isolation & RBAC** | **VERIFIED** | Terintegrasi dengan Spatie Permissions & Maker-Checker. |
| **Concurrency & Idempotency** | **VERIFIED** | Two-sided row locking dan idempotency key dirancang. |
| **Accounting Recognition Mode** | **NEEDS DECISION** | Menunggu penetapan AD-01 (Full Accrual vs Hybrid). |
| **Billing Centralization Scope** | **NEEDS DECISION** | Menunggu penetapan BD-01 oleh Project Owner. |

---

## 18. FILES CREATED (DAFTAR DOKUMEN PERENCANAAN FASE 8)

Seluruh 9 dokumen perencanaan telah selesai disusun di direktori `docs/phase_8/`:
1. `docs/phase_8/PHASE_8_DOMAIN_DISCOVERY.md`
2. `docs/phase_8/PHASE_8_ARCHITECTURE_PLAN.md`
3. `docs/phase_8/PHASE_8_DATA_MODEL.md`
4. `docs/phase_8/PHASE_8_ACCOUNTING_DESIGN.md`
5. `docs/phase_8/PHASE_8_API_DESIGN.md`
6. `docs/phase_8/PHASE_8_IMPLEMENTATION_ROADMAP.md`
7. `docs/phase_8/PHASE_8_ADVERSARIAL_REVIEW.md`
8. `docs/phase_8/PHASE_8_OPEN_DECISIONS.md`
9. `docs/phase_8/PHASE_8_PLANNING_COMPLETION_REPORT.md` (Dokumen ini)

---

## 19. GIT STATUS AFTER DOCUMENTATION

Pemeriksaan status repositori setelah dokumentasi selesai:
- Tidak ada file kode aplikasi (`.php` di luar `docs/`) yang diubah atau ditambah.
- Tidak ada commit Git otomatis yang dilakukan.
- Status working tree: Bersih pada modul aplikasi backend, hanya terdapat penambahan dokumen perencanaan baru di `docs/phase_8/`.

---

## 20. PROJECT OWNER APPROVAL REQUESTS & REKOMENDASI AKHIR

### Permohonan Arahan kepada Project Owner:
1. **Meninjau dan Menyetujui Dokumen Perencanaan:** Memberikan evaluasi terhadap dokumen arsitektur dan roadmap Phase 8 di `docs/phase_8/`.
2. **Menetapkan Keputusan Terbuka Kritis:**
   - Menetapkan pilihan pada **BD-01** (Sentralisasi Billing Cabang).
   - Menetapkan pilihan pada **AD-01** (Full Accrual vs Cash-Basis Subledger Hybrid).
3. **Menerbitkan Otorisasi Implementasi Kode:** Jika Project Owner telah menyetujui cetak biru ini, menerbitkan Surat Otorisasi Implementasi (*Implementation Authorization Directive*) untuk memulai Subphase P8.0 dan P8.1.

### Rekomendasi Arsitek:
Phase 8 berada dalam status **`READY WITH OPEN DECISIONS`**. Desain teknis telah matang, aman secara akuntansi, kebal terhadap race condition, dan selaras dengan Phase 7. Disarankan menunggu penetapan **AD-01** dari Project Owner sebelum penulisan migrasi database dimulai.

---
*Laporan ini diserahkan secara resmi kepada Project Owner Sistem Keuangan LP Ma’arif NU PCNU Cilacap.*  
*Cilacap, 25 November 2026*  
**Tim Arsitek Sistem Keuangan & Akuntansi — LP Ma’arif NU PCNU Cilacap**
