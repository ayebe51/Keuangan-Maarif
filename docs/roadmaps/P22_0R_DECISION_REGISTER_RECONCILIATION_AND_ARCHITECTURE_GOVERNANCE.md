# P22.0-R — DECISION REGISTER RECONCILIATION & ARCHITECTURE GOVERNANCE CORRECTION

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif` (`main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309`)  
**Stage:** `P22.0-R` — Decision ID Integrity, Crosswalk & Architecture Governance Reconciliation  
**Mode:** `STRICT READ-ONLY — NO IMPLEMENTATION AUTHORIZED`  
**Audit Date:** 2026-12-30  
**Target Document:** [`docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md)  
**Source Precedence:**  
1. [`docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md) *(Original `DEC-W1-01`..`DEC-W1-09`)*  
2. [`docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md) *(Wave 0 `FINAL ACCEPTED`, `P0-08` `DEFERRED`)*  
3. [`docs/decisions/OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md) & [`AGENTS.md`](file:///d:/apss-source/Keuangan%20maarif/AGENTS.md)  
4. [`docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md) *(Audited P22.0 Draft Containing ID Collisions)*

---

## 1. Executive Summary

Stage `P22.0-R` dilakukan sebagai audit rekonsiliasi independen untuk meluruskan 8 cacat tata kelola (*governance defects*) yang ditemukan pada draft [`P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md) sebelum Product Owner dan Accounting Owner menandatangani keputusan apa pun.

Hasil rekonsiliasi utama:
1. **Pemulihan Identitas Permanen `DEC-W1-01`–`DEC-W1-09`:** Seluruh nomor `DEC-W1-01` sampai `DEC-W1-09` dikembalikan 100% ke makna historisnya pada [`WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md). Seluruh pemakaian ulang nomor oleh dokumen `P22.0` dicatat eksplisit sebagai *ID collision / legacy alias* pada §6–§7.
2. **Namespace Kanonik Baru (`DEC-P22-001`..`DEC-P22-010`):** Seluruh keputusan baru, pemecahan topik (`AcademicYear` active vs close; Katalog Produk vs Initial Product Scope vs Price Build-Up Accounting Boundary; `Program` mapping; General Billing Architecture; Batch Reversal; PDF API/Draft scope) memperoleh ID unik `DEC-P22-*` dengan relasi ketelusuran dua arah (`refines`, `derived_from`, `related_to`).
3. **Pemisahan Wewenang Persetujuan (`PO` vs `Accounting Owner`):** Keputusan akuntansi COA `4xxx` vs `21xx` / `SWL_ASAS -> 2120` / `Price Build-Up Accounting Boundary` (`DEC-P22-006`) dipisahkan ke **Worksheet Accounting Owner** (§31.2) dengan status **`PENDING ACCOUNTING OWNER APPROVAL`**. Technical Architect maupun Product Owner tidak mengesahkan perubahan kebijakan akuntansi sepihak.
4. **Koreksi Arsitektur Billing (`DEC-P22-008`):** Usulan `ProgramBillingBatchService` pada `P22.0` tidak ditetapkan sebagai pemenang sepihak; dokumen ini menyajikan perbandingan objektif 3 opsi arsitektur (§19) dengan membedakan **tabel batch terpisah** vs **duplikasi accounting/invoice engine**.
5. **Koreksi Kebijakan Database Testing & Temuan Factual Code:**
   - Referensi `maarif_keuangan_test` pada port `5432` sebagai target uji mutasi di `P22.0` **DIBATALKAN**. Seluruh pengujian mutasi implementasi wajib memakai SQLite scratch atau cluster PG 16.11 scratch terisolasi di port non-`5432` (§29).
   - Koreksi fakta audit kode di `P22.0`: (a) `Receivable.php:9` & `InvoiceItem.php:5` ternyata sudah mengimpor `App\Domain\Organization\Models\Organization` dengan benar (hanya `TariffVersion.php:8` yang salah mengimpor `App\Models\Organization` yang tidak ada), dan (b) kolom `program_id` **belum ada** di tabel `receivables`, `invoice_items`, maupun `billing_types` (saat ini `program_id` ada di `journal_lines`, `business_transactions`, dan `funds`).
6. **Candidate Scope Freeze `P22.1` Bersih:** `P22.1` (`Master Terpadu Madrasah & Tahun Ajaran`) diisolasi dari keputusan `P22.2`–`P22.4` (`DEC-P22-004`–`DEC-P22-010`, `DEC-W1-05`–`09`), namun tetap menunggu keputusan PO atas `DEC-W1-01`, `DEC-W1-02`, `DEC-W1-03`, `DEC-W1-04`, `DEC-P22-001`, `DEC-P22-002`, dan `DEC-P22-003` + otorisasi tertulis terpisah.

---

## 2. Audit Scope and Guardrails

Seluruh pekerjaan `P22.0-R` mematuhi batasan *Strict Read-Only*:

| Guardrail | Status | Bukti |
|---|---|---|
| Dilarang mengubah source code backend/frontend, test, migration, fixture, config, dependencies | **PATUH** | `git diff --stat` & `git diff --cached --name-status` kosong |
| Dilarang mengubah [`WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md), [`P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md), [`OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md), atau laporan Phase 21 | **PATUH** | File lama tidak tersentuh; 1 file baru saja dibuat (`P22_0R_...`) |
| Dilarang mengakses/memutasi DB produksi (`maarif_keuangan`), protected test DB (`maarif_keuangan_test` port `5432`), UAT DB, atau scratch Wave 0 | **PATUH** | Zero DB command, zero `php artisan test`, inspeksi skema melalui file migrasi |
| Dilarang implementasi `H-01`–`H-05` atau `P22.1`–`P22.5` | **PATUH** | Zero code/test changes |
| Dilarang Git commit, push, reset, checkout, stash, rebase, merge, atau delete | **PATUH** | HEAD tetap `3c97ef93e3ae8e254a9dfa88ff95a1527b353309` |
| Dilarang menyisipkan approval fiktif PO atau Accounting Owner | **PATUH** | Seluruh decision berstatus `PENDING PO APPROVAL` atau `PENDING ACCOUNTING OWNER APPROVAL` |

---

## 3. Repository Baseline

Pemeriksaan kondisi Git & file aktual saat `P22.0-R`:
- **Active Branch:** `main`
- **HEAD Commit:** `3c97ef93e3ae8e254a9dfa88ff95a1527b353309`
- **Tracked Modified (`git diff --name-status`):** `0`
- **Staged (`git diff --cached --name-status`):** `0`
- **Migration Count (`backend/database/migrations`):** `73` file migrasi (terverifikasi, tidak berubah)
- **Existing Untracked Folders:** `Sumber/`, `docs/roadmaps/`, `feature_gap_audit/`, `financial_forensic_july/`, `financial_forensic_july_supplemental/`

---

## 4. Source Document Precedence

Hierarki kebenaran yang digunakan dalam rekonsiliasi `P22.0-R`:

1. **Peringkat 1 — Kontrak Akuntansi & Keamanan Terkunci:** [`AGENTS.md`](file:///d:/apss-source/Keuangan%20maarif/AGENTS.md), [`OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md), [`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md) (`P0-08` `DEFERRED`, Wave 0 `FINAL ACCEPTED`, Single Accounting Core, Maker-Checker `DEC-002`, COA `1210`/`21xx`/`2200`/`2300` isolation, `R14/L3 RINCIAN MAKMUR` permanent exclusion).
2. **Peringkat 2 — Sumber Historis Decision ID Wave 1:** [`WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md) (§17 menetapkan makna resmi awal `DEC-W1-01`..`DEC-W1-09`).
3. **Peringkat 3 — Kebutuhan Operasional & Audit Gap:** [`01_EXISTING_FEATURE_INVENTORY.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/01_EXISTING_FEATURE_INVENTORY.md), [`02_EXCEL_DERIVED_REQUIREMENTS.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/02_EXCEL_DERIVED_REQUIREMENTS.md), [`05_END_TO_END_WORKFLOW_GAP.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/05_END_TO_END_WORKFLOW_GAP.md), [`06_FEATURE_DEVELOPMENT_PRIORITY.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/06_FEATURE_DEVELOPMENT_PRIORITY.md), [`07_RECOMMENDED_DEVELOPMENT_ROADMAP.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/07_RECOMMENDED_DEVELOPMENT_ROADMAP.md).
4. **Peringkat 4 — Draft yang Dikoreksi (`P22.0`):** [`P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md) — validasi teknis `H-01`–`H-05` dipertahankan yang terbukti, namun ID collision, konflik arsitektur, wewenang Accounting Owner, dan target DB test port `5432` dikoreksi melalui `P22.0-R` ini.

---

## 5. Original Decision History (`Table A — Original Wave 1 Decision Register`)

Tabel berikut memulihkan seluruh 9 keputusan historis asli dari [`WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md#L356-L376) secara apa adanya (*HISTORICAL DECISION*):

| Original ID | Original Subject & Question (Sumber Wave 1 Plan §17) | Original Scope | Historical Recommendation | Current Status | Still Applicable? |
|---|---|---|---|---|---|
| **`DEC-W1-01`** | **Academic Year Active Policy:** Apakah `AcademicYear` bersifat 1 aktif per organisasi (`is_active`) atau multi-tahun aktif paralel saat masa transisi? | `P1-01` (`P22.1`) | Opsi A (1 aktif per org, tahun lama tersimpan read-only + dapat dipilih di filter histori; tunggakan tahun lama tetap bisa dibayar di Payment Center). | `PENDING PO APPROVAL` | **YA** *(tetap di `P22.1`)* |
| **`DEC-W1-02`** | **Official Secondary Identifier (NPSN/NSM):** Apakah NPSN/NSM wajib ditambahkan sebagai identifier unik sekunder selain `code` & BRIVA? | `P1-01` (`P22.1`) | Opsi A (nullable unique per `organization_id`). *(Diklarifikasi di `P22.0-R` §10 bahwa NPSN & NSM berbeda per jenjang).* | `PENDING PO APPROVAL` | **YA** *(tetap di `P22.1`)* |
| **`DEC-W1-03`** | **Organization Ownership Madrasah:** Apakah 1 madrasah selalu dimiliki tepat 1 `Organization` (`BelongsToTenant`), atau shared master lintas organisasi? | `P1-01` / `P1-02` (`P22.1`) | Opsi A (strictly 1 madrasah milik 1 `Organization`). | `PENDING PO APPROVAL` | **YA** *(tetap di `P22.1`)* |
| **`DEC-W1-04`** | **Beneficiary Master Scope:** Apakah Master Penerima Alokasi (`Beneficiary`: Kamad, MWC, FK2MI, Kecamatan) masuk `P1-01` sekarang atau tetap di Wave 2 (`P1-05`)? | `P1-01` (`P22.1`) | Opsi A (tetap di Wave 2 `P1-05`). | `PENDING PO APPROVAL` | **YA** *(tetap di `P22.1`)* |
| **`DEC-W1-05`** | **Product Catalog, Initial Product Scope & Price Build-Up Accounting Boundary:** Apakah Price Build-Up non-GL di `P1-02` sementara GL via `BillingType.target_account_id`, dan apa produk awal Wave 1 (Modul MI/MTs, LKS, Naskah Tes, Buku Ramadhan, MOPDIK, Seni PJOK)? | `P1-02` & `P1-03` (`P22.2`–`P22.3`) | Opsi A (Price Build-Up non-GL di `P1-02`; GL split di Wave 2 `P1-04`). *(Status di `P22.0-R`: `REQUIRES DECOMPOSITION — NOT APPROVED` ke `DEC-P22-004`, `DEC-P22-005`, `DEC-P22-006`).* | `REQUIRES DECOMPOSITION — NOT APPROVED` | **YA** *(sebagai Parent History menuju 3 keputusan anak)* |
| **`DEC-W1-06`** | **Batch Product Cardinality:** Apakah 1 batch tagihan wajib berisi 1 program/produk saja atau boleh multi-produk per batch? | `P1-03` (`P22.3`) | Rekomendasi: 1 program/produk per batch massal; multi-produk tetap via faktur satuan. | `PENDING PO APPROVAL` | **YA** *(dipindahkan dari "setelah UAT" ke pra-desain `P22.3`)* |
| **`DEC-W1-07`** | **Partial Batch Failure Semantics:** Bagaimana aturan kegagalan parsial (mis. madrasah tanpa profil/tarif valid) saat `preview`, `createDraft`, & `approveAndIssue`? | `P1-03` (`P22.3`) | Tahan/tandai pada `preview` & `createDraft`; `approveAndIssue` bersifat atomic all-or-nothing untuk item valid. | `PENDING PO APPROVAL` | **YA** *(harus dikunci sebelum API/schema freeze `P22.3`)* |
| **`DEC-W1-08`** | **PDF Invoice Delivery, QR/Verification, Bank Details & Madrasah Access:** Perlukah QR verifikasi, tampilan `bank_account_id` + BRIVA, dan apakah madrasah bisa akses langsung? | `P1-03` (`P22.4`) | Portal madrasah belum ada -> download internal staf berizin; tampilkan `bank_account_id` + BRIVA tanpa QR sementara. | `PENDING PO APPROVAL` | **YA** *(parent untuk `P22.4`; aspek draft/batch PDF dipisah ke `DEC-P22-010`)* |
| **`DEC-W1-09`** | **Discount Policy:** Apakah fitur diskon faktur mengikuti `receivables.discount_amount` nominal per faktur (`>= 0`) tanpa skema persentase/bertingkat baru? | `P1-02` (`P22.2`) | Pertahankan `discount_amount` `DECIMAL(18,2)` per faktur yang sudah ada di `InvoiceService`. | `PENDING PO APPROVAL` | **YA** *(di `P22.2`)* |

---

## 6. P22.0 Decision ID Collision Analysis (`Table C — P22.0 Existing ID Collision Crosswalk`)

Dokumen [`P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md) secara keliru menggunakan ulang nomor `DEC-W1-01`–`DEC-W1-09` sehingga terjadi pergeseran makna (*ID collision*) pada 9 dari 10 entri:

| P22.0 Legacy Alias (Draft Salah Nomor) | Makna pada Dokumen `P22.0` | Konflik dengan Makna Asli `WAVE_1` Plan | Klasifikasi Tindakan di `P22.0-R` |
|---|---|---|---|
| `DEC-W1-01` *(P22.0 §7.1/14)* | Penutupan `AcademicYear` (`is_closed`) & pelunasan piutang lintas TA | Original `DEC-W1-01` adalah *Single Active vs Multi-Active Academic Year*; `P22.0` mencampur kebijakan aktif dengan kebijakan *closing* | **Separated & Renamed to `DEC-P22-001`** *(derived from `DEC-W1-01`)* |
| `DEC-W1-02` *(P22.0 §7.2/14)* | Normalisasi, form atomik & anti-duplikasi Master Madrasah | Original `DEC-W1-02` adalah *Identifier Resmi NPSN/NSM*; `P22.0` mengganti arti menjadi duplicate handling & form atomik | **Renamed to `DEC-P22-002`** *(Historical alias only)* |
| `DEC-W1-03` *(P22.0 §8.1/14)* | `NPSN` vs `NSM` vs internal code | Original `DEC-W1-03` adalah *Organization Ownership*; `NPSN/NSM` sebenarnya adalah Original `DEC-W1-02`! Original `DEC-W1-03` hilang total dari `P22.0`! | **Mapped back to Original `DEC-W1-02`** *(dan memulihkan Original `DEC-W1-03`)* |
| `DEC-W1-04` *(P22.0 §8.2/14)* | Konsolidasi Navigasi `/master-data` vs `/tuition` | Original `DEC-W1-04` adalah *Beneficiary Master Wave 1 vs Wave 2* — yang hilang total dari `P22.0`! | **Renamed to `DEC-P22-003`** *(dan memulihkan Original `DEC-W1-04`)* |
| `DEC-W1-05A` *(P22.0 §9.1/14)* | Struktur katalog produk, satuan tarif, grade-band & override | Bagian dari gabungan Original `DEC-W1-05` + item baru (unit, grade-band, RA, override) | **Renamed to `DEC-P22-004`** *(+ pemisahan **`DEC-P22-005`** untuk Initial Product Scope; parent Original `DEC-W1-05` = `REQUIRES DECOMPOSITION`)* |
| `DEC-W1-05B` *(P22.0 §9.2/14)* | Kebijakan COA `target_account_id` (`4xxx` vs `21xx` / `SWL_ASAS`) | Memperluas batas akuntansi dari Original `DEC-W1-05` namun ditujukan ke PO padahal wajib **Accounting Owner** | **Renamed to `DEC-P22-006`** *(Approver dikoreksi menjadi **Accounting Owner**)* |
| `DEC-W1-06` *(P22.0 §9.3/14)* | Relasi `Program` ke `BillingType` & `Receivable` | Original `DEC-W1-06` adalah *Single Product vs Multi-Product per Batch*; `P22.0` menghilangkan pertanyaan kardinalitas batch | **Renamed to `DEC-P22-007`** *(dan memulihkan Original `DEC-W1-06`)* |
| `DEC-W1-07` *(P22.0 §10.1/14)* | Arsitektur General Program Billing (`ProgramBillingBatch` vs extend) | Original `DEC-W1-07` adalah *Partial Batch Failure Semantics*; `P22.0` menggantinya & langsung memilih `ProgramBillingBatch` tanpa perbandingan 3 opsi | **Renamed to `DEC-P22-008`** *(dengan perbandingan 3 opsi wajib, & memulihkan Original `DEC-W1-07`)* |
| `DEC-W1-08` *(P22.0 §10.2/14)* | Spesifikasi cetak Faktur PDF & aturan status `draft`/batch PDF | Menyentuh Original `DEC-W1-08` (PDF delivery, QR, rekening, akses) tetapi memperluas ke aturan status `draft`/reprint | **Preserve Original `DEC-W1-08` + Split Child `DEC-P22-010`** *(Draft PDF / Batch PDF / Reprint Authorization)* |
| `DEC-W1-09` *(P22.0 §10.3/14)* | Pembatalan / Reversal Program Billing Batch yang sudah `ISSUED` | Original `DEC-W1-09` adalah *Discount Policy*; `P22.0` menghilangkan Discount Policy | **Renamed to `DEC-P22-009`** *(dan memulihkan Original `DEC-W1-09`)* |

---

## 7. Canonical Decision ID Crosswalk & New P22 Decision Register

> **Catatan Tata Kelola:** Crosswalk ini **tidak mengubah** dokumen `WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md` maupun `P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md`. Kedua dokumen lama tetap diarsipkan sebagaimana adanya untuk jejak audit.

### 7.1 Tabel Ketelusuran Dua Arah (Canonical Bidirectional Crosswalk)

| Canonical ID | Subjek Resmi | P22.0 Legacy Alias | Relasi Sejarah | Approver Wajib | Status Saat Ini |
|---|---|---|---|---|---|
| **`DEC-W1-01`** | Academic Year Active Policy (1 aktif vs paralel) | Tergabung di `P22.0:DEC-W1-01` | Original History Preserved | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-W1-02`** | Madrasah Official Identity (`NPSN`, `NSM`, `code`, BRIVA, Alias) | `P22.0:DEC-W1-03` | Original History Preserved *(refines `NPSN` -> `NPSN` vs `NSM`)* | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-W1-03`** | Madrasah Organization Ownership (single vs shared org) | *Hilang di P22.0* | Original History Preserved | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-W1-04`** | Beneficiary Master Scope (Wave 1 vs Wave 2) | *Hilang di P22.0* | Original History Preserved | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-W1-05`** | Parent: Price Build-Up & Initial Product Scope *(gabungan)* | `P22.0:DEC-W1-05A` & `05B` | `REQUIRES DECOMPOSITION` -> `DEC-P22-004`, `005`, `006` | PO + Accounting Owner | `REQUIRES DECOMPOSITION — NOT APPROVED` |
| **`DEC-W1-06`** | Batch Product Cardinality (1 produk/program vs multi-produk per batch) | *Hilang di P22.0* | Original History Preserved | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-W1-07`** | Partial Batch Failure Semantics (preview/draft vs atomic issue) | *Hilang di P22.0* | Original History Preserved | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-W1-08`** | PDF Delivery, QR Verification, Official Bank Details & Madrasah Access | `P22.0:DEC-W1-08` *(parsial)* | Original History Preserved | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-W1-09`** | Discount Policy (`receivables.discount_amount` nominal vs persentase) | *Hilang di P22.0* | Original History Preserved | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-P22-001`** | Academic Year Closing Policy (`is_closed` vs enrollment, billing & pelunasan piutang) | `P22.0:DEC-W1-01` | `derived_from` `DEC-W1-01` | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-P22-002`** | Madrasah Atomic Master Workflow & Duplicate Protection | `P22.0:DEC-W1-02` | New P22 Decision (`related_to` `DEC-W1-02`) | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-P22-003`** | Master Madrasah & TA UI Navigation (`/master-data` vs `/tuition`) | `P22.0:DEC-W1-04` | New P22 Decision | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-P22-004`** | Product Catalog, Unit of Measure, Grade-Band & Override Architecture | `P22.0:DEC-W1-05A` | `refines` `DEC-W1-05` *(Aspek Arsitektur Katalog)* | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-P22-005`** | Initial Wave 1 Product Release Scope (Modul MI/MTs, LKS, Naskah Tes, dll.) | *Implisit di `DEC-W1-05`* | `derived_from` `DEC-W1-05` *(Aspek Produk Rilis Awal)* | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-P22-006`** | Price Build-Up Accounting Boundary & COA Mapping (`4xxx` vs `21xx`) | `P22.0:DEC-W1-05B` | `derived_from` `DEC-W1-05` *(Aspek Kebijakan Akuntansi)* | **Accounting Owner** | **`PENDING ACCOUNTING OWNER APPROVAL`** |
| **`DEC-P22-007`** | `Program` Mapping to `BillingType`, `Receivable`, `InvoiceItem` & GL Line | `P22.0:DEC-W1-06` | New P22 Decision | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-P22-008`** | General Billing Architecture (Extend Tuition vs Separate Tables + Shared Core vs Adapter) | `P22.0:DEC-W1-07` | New P22 Decision | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-P22-009`** | Program Billing Batch Cancellation / Reversal (`ISSUED` state) | `P22.0:DEC-W1-09` | New P22 Decision | Product Owner | `PENDING PO APPROVAL` |
| **`DEC-P22-010`** | PDF Draft Watermark, Batch Mass PDF Export & Reprint Authorization Scope | `P22.0:DEC-W1-08` *(perluasan)* | `derived_from` `DEC-W1-08` | Product Owner | `PENDING PO APPROVAL` |

### 7.2 `Table B — New P22 Decision Register`

Seluruh keputusan baru di luar 9 ID historis `DEC-W1-01`–`DEC-W1-09`:

| New Canonical ID | Topik Keputusan | Asal / Hubungan | Mempengaruhi Schema/API? | Subfase Terdampak | Approver & Status |
|---|---|---|---|---|---|
| **`DEC-P22-001`** | Academic Year Closing Policy | `derived_from DEC-W1-01` | Ya (`academic_years.is_closed` guard & endpoint close) | `P22.1`, `P22.3` | PO — `PENDING PO APPROVAL` |
| **`DEC-P22-002`** | Madrasah Atomic Master Workflow & Anti-Duplikasi | `related_to DEC-W1-02` | Mungkin (endpoint atomik & validation rules) | `P22.1` | PO — `PENDING PO APPROVAL` |
| **`DEC-P22-003`** | Master Madrasah UI Navigation Consolidation | `P22.0:DEC-W1-04` | Tidak (routing & guard UI) | `P22.1` | PO — `PENDING PO APPROVAL` |
| **`DEC-P22-004`** | Product Catalog, Unit, Grade-Band & Override Architecture | `refines DEC-W1-05` | Ya (`catalog_products`, `tariff_versions`, `invoice_items`) | `P22.2`, `P22.3` | PO — `PENDING PO APPROVAL` |
| **`DEC-P22-005`** | Initial Wave 1 Product Release Scope | `derived_from DEC-W1-05` | Tidak langsung (seeder/operasional katalog awal) | `P22.2`, `P22.3` | PO — `PENDING PO APPROVAL` |
| **`DEC-P22-006`** | Price Build-Up Accounting Boundary & COA Policy (`4xxx` vs `21xx`) | `derived_from DEC-W1-05` | Ya (COA policy & potensi wave 1 vs 2 scope produk) | `P22.2`, `P22.3` | **Accounting Owner** — `PENDING ACCOUNTING OWNER APPROVAL` |
| **`DEC-P22-007`** | `Program` Mapping ke `BillingType`, `Receivable`, `InvoiceItem`, `JournalLine` | `P22.0:DEC-W1-06` | Ya (belum ada `program_id` di 3 tabel Receivable) | `P22.2`, `P22.3` | PO — `PENDING PO APPROVAL` |
| **`DEC-P22-008`** | General Billing Architecture (3-Opsi Evaluasi) | `P22.0:DEC-W1-07` | Ya (tabel & service batch billing) | `P22.3` | PO — `PENDING PO APPROVAL` |
| **`DEC-P22-009`** | Program Batch Cancellation / Reversal (`ISSUED`) | `P22.0:DEC-W1-09` | Ya (endpoint & state reversal batch) | `P22.3` | PO — `PENDING PO APPROVAL` |
| **`DEC-P22-010`** | Invoice PDF Draft Policy, Mass Batch PDF & Reprint Audit | `derived_from DEC-W1-08` | Ya (API filter status, endpoint batch PDF, audit log) | `P22.4` | PO — `PENDING PO APPROVAL` |

---

## 8. Academic Year Active Policy (`DEC-W1-01` — Original Preserved)

- **Bukti Kode Aktual:**
  - Tabel [`academic_years`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_15_100000_create_tuition_master_and_enrollment_tables_for_p171.php#L43-L56) mempunyai `organization_id`, `code`, `name`, `start_date`, `end_date`, `is_active` (`unique(organization_id, code)` dan index `(organization_id, is_active)` — tidak ada DB unique index yang memaksa `WHERE is_active = true`).
  - [`AcademicYearService::create()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/AcademicYearService.php#L61-L67) secara prosedural menyetel `is_active = false` pada tahun ajaran lama ketika tahun ajaran baru dibuat dengan `is_active = true`. Namun belum tersedia endpoint `activate()`/`update()` untuk mengganti tahun aktif atau membolehkan paralel aktif.
  - Tabel [`receivables`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_08_12_101000_create_receivables_table.php) dan [`PaymentAllocationEngine`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php) **tidak** memfilter atau memblokir piutang berdasarkan `academic_years.is_active`; satu-satunya kunci akuntansi adalah `fiscal_periods` (`FiscalPeriodService::ensureDateInOpenPeriod`).
- **Opsi Keputusan `DEC-W1-01`:**
  - **Opsi A — Single Active Academic Year per Organization:** Hanya 1 tahun ajaran berstatus `is_active = true` sebagai default dropdown operasional, tahun sebelumnya tetap dipilih eksplisit di filter histori/laporan, dan piutang lama tetap dilunasi normal di Payment Center.
  - **Opsi B — Multiple Active Academic Years:** Lebih dari 1 tahun ajaran boleh `is_active = true` paralel saat transisi (mis. Mei–Juli menagih S1 tahun baru sekaligus menagih susulan tahun lama), mewajibkan pilihan TA eksplisit pada UI enrollment & batch agar tidak salah tahun.
- **Rekomendasi Auditor:** **Opsi A** *(paling sederhana untuk mencegah operator menagih ke tahun ajaran yang keliru, sambil tetap mengizinkan pemilihan TA lama di filter histori dan pelunasan lintas TA di Payment Center)*.

---

## 9. Academic Year Closing Policy (`DEC-P22-001` — New Decision)

`DEC-P22-001` dipisahkan tegas dari `DEC-W1-01` maupun `FiscalPeriod::closePeriod()`:
- **Pertanyaan:** Apa dampak penutupan formal suatu `AcademicYear` (`is_closed = true` atau status `closed`) di masa depan?
- **Evaluasi Kondisi Saat Ini:** Migrasi [`2026_12_15_100000`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_15_100000_create_tuition_master_and_enrollment_tables_for_p171.php#L43-L56) **belum memiliki kolom `is_closed`** di `academic_years` (berbeda dengan klaim keliru pada P22.0 §7.1! Kolom aktual `academic_years` saat ini hanya `organization_id, code, name, start_date, end_date, is_active, created_by, timestamps`). *Koreksi fakta dari audit langsung migrasi!*
- **Pertanyaan Sub-Aturan untuk PO (`DEC-P22-001`):**
  1. Jika `AcademicYear` ditutup (`is_closed = true` -> butuh penambahan kolom pada `P22.1`), apakah enrollment baru dan batch billing baru pada TA tersebut **diblokir**?
  2. Jika masih ada `school_student_enrollments` atau `tuition_billing_batches` berstatus `draft` / `pending_approval` untuk TA tersebut, apakah penutupan TA diblokir dulu sampai diselesaikan/dibatalkan?
  3. Apakah **pelunasan & partial payment piutang lama (`receivables` / Payment Center)** yang terbit pada TA tertutup **tetap diizinkan** selama `FiscalPeriod` akuntansi saat tanggal bayar berstatus `open`?
- **Rekomendasi Auditor:** Penutupan `AcademicYear` memblokir enrollment baru & batch baru untuk TA itu (dan memblokir close jika masih ada draft menggantung), namun **tidak pernah memblokir pelunasan/partial payment/credit resolution piutang lama** di Payment Center karena kontrol mutasi akuntansi sepenuhnya dikendalikan `FiscalPeriod` (`FiscalPeriodService`).
- **Blocking:** `P22.1` (menentukan perlu tidaknya kolom `is_closed` & endpoint close), serta `P22.3` (guard batch baru).

---

## 10. Madrasah Identity (`NPSN/NSM` — `DEC-W1-02` Original Preserved)

- **Bukti Kode Aktual:** Pencarian penuh di `backend/` dan `feature_gap_audit/` menemukan **`0` referensi `npsn` atau `nsm`**. Identitas madrasah saat ini adalah:
  - `counterparties.code` (unik per `organization_id` -> `counterparties_org_code_unique`)
  - `school_profiles.briva_customer_id` & `briva_number` (`uk_sp_org_briva_cust_active`, `uk_sp_org_briva_no_active` — partial unique saat NOT NULL)
  - `counterparty_aliases` (`normalized_alias` unik per `organization_id`)
- **Distingsi Domain Pendidikan Indonesia (Jangan Disamakan):**
  - [`SchoolLevel.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Enums/SchoolLevel.php) mencakup `RA`, `MI`, `SD`, `MTS`, `SMP`, `MA`, `SMA`, `SMK`.
  - **NPSN** (8 digit, Kemendikdasmen) dimiliki **baik sekolah umum (`SD/SMP/SMA/SMK`) maupun madrasah Kemenag (`RA/MI/MTs/MA`)**.
  - **NSM** (12 digit, Kemenag EMIS) dimiliki **khusus madrasah Kemenag (`RA/MI/MTs/MA`)**; sekolah umum `SD/SMP/SMA/SMK` **tidak memiliki NSM**.
- **Opsi Keputusan `DEC-W1-02`:**
  - **Opsi A:** Tambah kolom `npsn` (`varchar(20)` nullable, format 8 digit) dan `nsm` (`varchar(20)` nullable, format 12 digit) pada `school_profiles` dengan *partial unique index* per `(organization_id, npsn)` dan `(organization_id, nsm)` saat NOT NULL, serta **wajib** diisi di UI saat membuat/edit profil baru (`NPSN` untuk semua lembaga aktif; `NSM` wajib khusus `RA/MI/MTs/MA`, dilarang/dikosongkan untuk `SD/SMP/SMA/SMK`).
  - **Opsi B:** Tambah kolom `npsn` dan `nsm` nullable terindeks (partial unique bila terisi), tetapi **opsional saat input di UI** (masa transisi melengkapi data lapangan tanpa memblokir operasional harian).
  - **Opsi C:** Jangan tambah kolom `npsn`/`nsm` di Wave 1; pertahankan `code` + BRIVA + aliases saja.
- **Rekomendasi Auditor:** **Opsi B** untuk fase awal Wave 1 (`nullable` di UI + partial unique DB saat terisi) agar tidak memacetkan input staf bila data Juli 2026 belum memuat seluruh NSM/NPSN, namun struktur DB & cetak faktur PDF sudah siap penuh.

---

## 11. Organization Ownership (`DEC-W1-03` — Original Preserved)

- **Bukti Kode Aktual:** `counterparties`, `school_profiles`, `counterparty_aliases`, `receivables`, `payment_receipts`, dan `bank_transactions` seluruhnya terikat `organization_id NOT NULL` dengan FK ke `organizations`. `Counterparty` & `SchoolProfile` menggunakan trait `BelongsToTenant` dan melempar `CrossTenantViolationException`.
- **Pertanyaan `DEC-W1-03`:** Apakah 1 madrasah selalu berada dalam tepat 1 `Organization`, atau adakah kebutuhan *shared master* lintas `Organization`?
- **Analisis Konsekuensi:** Jika *shared master* lintas `Organization` dibuka, `BRIVA`, `receivables`, `payment_receipts`, `unapplied_cash (2200)`, dan `audit_logs` harus memisahkan kepemilikan global vs ledger per organisasi, sehingga meningkatkan kompleksitas isolasi tenant secara drastis dan bertentangan dengan arsitektur multitenant `AGENTS.md`.
- **Rekomendasi Auditor:** **Opsi A — Strict Single Organization Ownership (`BelongsToTenant`)**.

---

## 12. Beneficiary Scope (`DEC-W1-04` — Original Preserved)

- **Bukti Kode Aktual:** [`allocation_policy_rules`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_20_100300_create_allocation_policy_engine_tables_for_p206.php) menyimpan `recipient_code` dan `recipient_name` sebagai string, sementara master terstruktur `Beneficiary` (Kamad, FK2MI, FK2MTs, Pengawas, MWC, KKM, Kecamatan) dipetakan di [`07_RECOMMENDED_DEVELOPMENT_ROADMAP.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/07_RECOMMENDED_DEVELOPMENT_ROADMAP.md) sebagai target Wave 2 (`P1-05`).
- **Pertanyaan `DEC-W1-04`:** Apakah `Beneficiary Master` tetap berada di **Wave 2 (`P1-05`)** (**Opsi A**), atau ditarik masuk ke **`P22.1`** (**Opsi B**)?
- **Rekomendasi Auditor:** **Opsi A (tetap di Wave 2)** agar `P22.1` ramping, terfokus pada Madrasah & Tahun Ajaran, serta tidak memaksa revisi `AllocationPolicyEngine` lebih dini. Jika PO memilih Opsi B, diperlukan revisi scope & entry gate terpisah untuk `P22.1`.

---

## 13. Atomic Master Workflow (`DEC-P22-002` — New Decision)

- **Bukti Kode Aktual:** Saat ini pembuatan madrasah menuntut 2 langkah terpisah antara [`CounterpartyService::create()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Counterparty/Services/CounterpartyService.php) (`code` unique) dan [`SchoolProfileService::upsertForCounterparty()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/SchoolProfileService.php). Duplikasi nama mirip hanya dinormalisasi saat Excel import oleh [`TuitionImportService::normalizeSchoolKey()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionImportService.php#L714-L725).
- **Analisis Risiko Anti-Duplikasi (Penting — Koreksi atas `P22.0`):**
  - *Exact Identifier Conflict* (`code`, `briva_customer_id`, `briva_number`, atau `npsn`/`nsm` jika diaktifkan unik): layak **hard reject** HTTP `422`.
  - *Exact Normalized Name / Fuzzy Similarity Conflict*: **dilarang otomatis hard reject atau auto-merge** karena dua madrasah beda kecamatan di Kabupaten Cilacap dapat memiliki nama sangat mirip (contoh: *MI Ma'arif NU 01...* di dua kecamatan berbeda!).
  - *Merge Record*: hanya boleh lewat workflow khusus teraudit jika belum ada transaksi/faktur berkonflik atau dengan migrasi relasi aman.
- **Opsi `DEC-P22-002`:**
  - **Opsi A (Rekomendasi):** Tambah endpoint/orkestrasi atomik `1 transaksi DB` (Counterparty + SchoolProfile + optional Alias/NPWP/BRIVA/NPSN-NSM), **hard reject** bentrok kode/BRIVA/NPSN/NSM eksak, tampilkan **configurable warning** jika nama/kecamatan mirip, serta tetap jaga kompatibilitas API existing `CounterpartyController`, `TuitionMasterController`, & `TuitionImportService`.
  - **Opsi B:** Pertahankan 2-tahap dengan status profil *incomplete* eksplisit di UI.
  - **Opsi C:** Pertahankan flow lama dengan warning duplikasi minimal saja.

---

## 14. Master Navigation (`DEC-P22-003` — New Decision)

- **Bukti Kode Aktual:** UI madrasah terpecah di [`MasterDataView.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/master-data/MasterDataView.vue) ([`MasterCounterpartyPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/master-data/MasterCounterpartyPanel.vue)) dan [`TuitionView.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/tuition/TuitionView.vue) ([`TuitionMasterAndImportPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/tuition/TuitionMasterAndImportPanel.vue)).
- **Opsi `DEC-P22-003`:**
  - **Opsi A (Rekomendasi):** Jadikan `/master-data` pusat kanonik **Master Madrasah Terpadu & Tahun Ajaran** (plus tab Vendor/Karyawan/Donor), sedangkan `/tuition` dikhususkan untuk **Operasional Siswa, Import Kelas, & Penagihan Iuran Siswa** dengan tautan cepat ke `/master-data` (single source of truth UI, 0 duplikasi CRUD).
  - **Opsi B:** Jadikan `/tuition` sebagai pusat tunggal Master Madrasah & Tahun Ajaran dengan menghilangkan form duplikat dari `/master-data`.
- **RBAC Note:** Sinkronkan izin `master_data.view/manage` vs `tuition.manage_master` pada route/tab terpilih.

---

## 15. Product Catalog Architecture (`DEC-P22-004` — Split from `DEC-W1-05`)

Memisahkan jelas 5 konsep agar tidak semuanya ditumpuk ke `tariff_versions`:
1. **Product Identity** (*apa yang dijual/ditagihkan*, mis. *Modul MI Paket Lengkap*, *LKS Ke-NU-an MTs*, *Buku Ramadhan*, *MOPDIK*).
2. **Billing Classification** (`BillingType`: klasifikasi akuntansi `target_account_id`, `receivable_account_id`, `billing_cycle`, `category`).
3. **Price Rule & Build-Up** (aturan grade-band, unit of measure `per_siswa`/`per_eksemplar`/`per_lembaga`/`per_paket`, komponen penyusun harga non-GL, serta override per madrasah/wilayah bila disetujui).
4. **Price Version** (`TariffVersion`: masa berlaku `effective_from`..`effective_to`, `version_number`, status `DRAFT -> PENDING_APPROVAL -> APPROVED -> ACTIVE -> EXPIRED` dengan Maker-Checker `DEC-002`).
5. **Invoice Price Snapshot** (`InvoiceItem`: `tariff_version_id`, `product_id` jika dipisah, `unit_price`, `quantity`, `amount` — immutable pada faktur historis).

- **Perbandingan 3 Opsi Desain `DEC-P22-004`:**
  - **Opsi A — Extend `BillingType` + `TariffVersion` Saja:** Cepat, tapi memaksa penciptaan `BillingType` baru setiap varian produk/unit/grade-band (*type explosion* di laporan tagihan).
  - **Opsi B — Tabel `CatalogProduct` (+ `ProductPriceRule` / `TariffComponent`) Terpisah terhubung N:1 ke `BillingType`, dengan `TariffVersion` tetap sebagai Mesin Versi & Maker-Checker *(Rekomendasi)*:** Satu `BillingType` (mis. `PENGADAAN_MODUL` atau `PENGADAAN_LKS`) dapat menaungi banyak produk/grade-band tanpa mencemari kategori akuntansi, namun tetap memanfaatkan 100% `TariffService` dan snapshot `invoice_items`.
  - **Opsi C — Hibrida Bertahap:** Tambah `unit_measure` & `grade_band` pada `tariff_versions` lebih dulu untuk produk dasar tanpa `catalog_products` terpisah.
- *Prerequisite Teknis Wajib Sebelum `P22.2`:* Penutupan **`H-01`** (`TariffVersion.php:8` import & `BelongsToTenant`) dan **`H-02`** (`InvoiceService::updateDraft()` tenant verification).

---

## 16. Initial Product Release Scope (`DEC-P22-005` — Split from `DEC-W1-05`)

Kandidat katalog awal diambil dari bukti [`02_EXCEL_DERIVED_REQUIREMENTS.md`](file:///d:/apss-source/Keuangan%20maarif/feature_gap_audit/02_EXCEL_DERIVED_REQUIREMENTS.md#L48-L65) *(masih berstatus kandidat sampai disahkan PO; tidak otomatis masuk seluruhnya ke rilis pertama)*:

| Product Family | Unit Candidate | Grade-Band Candidate | Pricing Rule Candidate | Accounting Dependency (`DEC-P22-006`) | Release Scope Candidate |
|---|---|---|---|---|---|
| **Modul MI / MTs** | `per_siswa` | `I-III`, `IV-VI`, `VII-IX` (+ varian Lengkap / Tanpa B.Jawa-Inggris) | Per-siswa + grade-band + varian + price build-up `SUM = harga` | Ada komponen Cetak + Hak Alokasi (`4xxx` vs `21xx`) | Wave 1 Rilis Awal *(jika `DEC-P22-006` Opsi A/C selesai)* atau menyusul Wave 2 |
| **LKS (Ke-NU-an / IPAS / Umum)** | `per_eksemplar` | `MI`, `MTs` (`Umum`/`IPAS`) | Per-eksemplar pesanan madrasah | Revenue vs komponen alokasi | Wave 1 Rilis Awal (`P22.2`/`P22.3`) |
| **Naskah Tes (PAS / PAT / UM)** | `per_siswa` / `per_eksemplar` | `MI`, `MTs` (`I-III` vs `IV-VI`, dll.) | Per-siswa + grade-band; memiliki kasus diskon 30% cetak (`OBR-ALOK-01`) | Diskon percetakan 30% menunggu konfirmasi Accounting (`DEC-P22-006`) | Tergantung keputusan `DEC-P22-006` |
| **Buku Ramadhan** | `per_eksemplar` | `MI` / `MTs` / `ALL` | Per-eksemplar flat (`4.000/eks` di evidence) | Single COA / komponen alokasi | Wave 1 Rilis Awal |
| **MOPDIK** | `per_eksemplar` | `MI` / `MTs` / `SMA` / `SMK` | Komersial per-eksemplar (`12.000/eks`), margin internal | Single Revenue COA `4130` (tanpa split alokasi) | **Kandidat Paling Aman Wave 1** |
| **Seni & PJOK / SAKOMA / Buku Ke-NU-an / SK** | `per_madrasah` / `per_dokumen` / `per_eksemplar` | Per jenjang / `ALL` | SAKOMA/Seni PJOK flat per lembaga; SK per dokumen | SK Guru sudah ada keputusan `OPEN_DECISIONS #6`; lainnya cek `DEC-P22-006` | Dipilih PO: Batch 1 vs Batch 2 Wave 1 |

---

## 17. Price Build-Up Accounting Boundary (`DEC-P22-006` — Accounting Owner Required)

- **Bukti Kode & Policy Aktual:**
  - [`CoaSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/CoaSeeder.php#L163-L360) memiliki akun Pendapatan (`4100`, `4110`, `4120`, `4130`, `4300`) sekaligus akun Kewajiban Alokasi (`2110`–`2150`).
  - [`BillingTypeSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/BillingTypeSeeder.php) memetakan `IURAN_RUTIN`, `SYAHRIYAH`, `IURAN_SISWA` -> `4100`, sedangkan `SWL_ASAS` -> `2120`.
  - Sementara di Wave 0 (`P21.3` / Phase 20.6), `AllocationPolicyEngine` mengakui hak alokasi saat **Full-Settlement Gate** setelah tagihan `PAID`.
- **Opsi Kebijakan Akuntansi (`DEC-P22-006` — Wewenang Accounting Owner):**
  - **Opsi A — Non-GL Price Build-Up (Rekomendasi Teknis Awal, Menunggu Pengesahan Accounting Owner):** Price Build-Up hanya validasi komposisi harga (`SUM(komponen) = tarif`) non-GL. Saat faktur terbit tetap single journal `Dr 1210 / Cr BillingType.target_account_id` (akun `4xxx`), dan alokasi `21xx` dipicu terpusat lewat `AllocationPolicyEngine` setelah Full Settlement sesuai SK Accounting Owner. *(Mengharuskan review `SWL_ASAS -> 2120` agar tidak ganda).*
  - **Opsi B — Split Accounting `4xxx` & `21xx` Langsung di Wave 1:** Faktur memecah kredit langsung antara Pendapatan `4xxx` dan Kewajiban `21xx`. **Ditolak dijalankan sebelum Accounting Owner menerbitkan Accounting Memo & desain rekonsiliasi `1210`/`21xx` resmi.**
  - **Opsi C — Deferred Accounting Split:** Wave 1 hanya merilis produk dengan single target account yang sudah sah secara akuntansi (mis. MOPDIK -> `4130`, Buku -> `4120`, Iuran -> `4100`), sedangkan produk yang memerlukan split akuntansi otomatis menunggu Wave 2 (`P1-04`) & memo Accounting Owner.

---

## 18. Program Mapping (`DEC-P22-007` — New Decision)

- **Koreksi Fakta Audit Kode (Membetulkan Klaim P22.0 §9.3):**
  Inspeksi langsung terhadap seluruh migrasi dan [`Receivable.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/Receivable.php#L20-L45) + [`2026_10_01_310000_create_invoice_items_table.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_10_01_310000_create_invoice_items_table.php#L10-L24) membuktikan bahwa **`program_id` BELUM ADA di tabel `receivables`, `invoice_items`, maupun `billing_types`**. Saat ini `program_id` hanya ada di `journal_lines`, `business_transactions`, dan `funds`, serta dipreservasi oleh [`JournalPostingService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Accounting/Services/JournalPostingService.php#L623-L773) saat *posting/reversal*.
- **Implikasi untuk `DEC-P22-007`:** Jika laporan Aktivitas / arus dana per Program (`PROG-BOS`, `PROG-KURIKULUM`, `PROG-HARLAH`, dll.) ingin menelusuri piutang & pendapatan tagihan madrasah secara akurat, penambahan FK `program_id` nullable terindeks di `receivables` / `invoice_items` (serta opsional `default_program_id` di `billing_types` / `catalog_products`) beserta pengisian ke `journal_lines` di `InvoiceService::issue()` perlu diputuskan di **`P22.2`/`P22.3`**.
- **Opsi `DEC-P22-007`:**
  - **Opsi A (Rekomendasi):** Tambah `program_id` nullable pada `invoice_items` / `receivables` + `default_program_id` pada `billing_types` (atau `catalog_products`) dengan override terkontrol saat buat batch/invoice, dan teruskan ke `JournalLine.program_id`.
  - **Opsi B:** Pilih `program_id` manual saat buat batch/invoice tanpa default di master.
  - **Opsi C:** Belum mengaitkan `program_id` ke `receivables`/`invoice_items` di Wave 1.

---

## 19. General Billing Architecture Comparison (`DEC-P22-008` — Mandatory 3-Option Evaluation)

Dokumen `P22.0` sebelumnya menyimpulkan sepihak menggunakan `ProgramBillingBatchService` terpisah. `P22.0-R` mewajibkan perbandingan setara terhadap **3 arsitektur** serta memisahkan dua pertanyaan berbeda:
1. **Pertanyaan Struktur Data:** Apakah dibutuhkan tabel batch terpisah karena kendala schema `tuition_billing_batch_items`?
2. **Pertanyaan Domain Engine:** Apakah dibutuhkan *invoice/receivable/accounting engine* terpisah? **TIDAK PERNAH** — seluruh opsi wajib memanggil `InvoiceService`, `PaymentAllocationEngine`, dan `JournalPostingService`.

| Dimension | Option A — Generalize `TuitionBillingBatch` | Option B — Separate Batch Aggregate/Tables, Shared Core | Option C — Shared Batch Orchestrator + Quantity Source Adapters |
|---|---|---|---|
| **Ringkasan Desain** | Mengubah `tuition_billing_batches` & `tuition_billing_batch_items` (buat `enrollment_id` nullable, longgarkan `CHECK student_count * unit_tariff`, ubah trigger) | Tabel & service orkestrasi batch program baru (`program_billing_batches`), **tanpa** invoice/AR/GL engine baru (issuance 100% memanggil `InvoiceService`) | 1 Batch Coordinator + 1 tabel header/item tergeneralisasi dengan *Quantity Adapter* (`EnrollmentAdapter`, `ManualOrderAdapter`, `CsvOrderAdapter`) + mempertahankan `tuition_billing_batches` legacy atau migrasi penuh |
| **P17 tuition regression risk** | **TINGGI** — melonggarkan constraint `NOT NULL` & `CHECK` PG serta mengedit trigger `trg_tuition_billing_batch_items_issued_immutable` | **RENDAH (ZERO REGRESSION)** — seluruh tabel, trigger, constraint, dan test `P171–P178` tidak diubah sama sekali | **SEDANG** — jika menyentuh tabel `tuition_*`, tetap berisiko; jika pakai tabel baru dengan adapter untuk program baru saja, risiko rendah namun kode lebih kompleks |
| **Database constraints** | Harus memodifikasi `chk_tbbi_amount_formula` & `enrollment_id NOT NULL` di migrasi baru | Tabel baru bersih: `qty * unit_price`, FK fleksibel ke `catalog_product`/`billing_type`, `idempotency_key` built-in | Kompleks jika polymorphism dalam 1 tabel campuran (`enrollment_id` vs `order_qty`) |
| **Separate tables required?** | Tidak (modifikasi tabel existing) | **Ya** (hanya untuk aggregate staging batch program) | Opsional (tetap paling aman jika tabel baru untuk non-tuition) |
| **Engine duplication risk** | Rendah (1 batch table), tapi rawan `if/else` bercabang di 1 service 1.000+ baris | **Rendah-Sedang jika disiplin** (harus memastikan 0 duplikasi logika `Receivable`, `Payment`, `GL`; semua lewat `InvoiceService`) | Rendah di lifecycle batch, tapi rawan *over-abstraction* |
| **Shared `InvoiceService`** | Ya (`approveAndIssue` memanggil `InvoiceService` / `JournalPostingService`) | **Ya (Wajib mutlak)** | **Ya (Wajib mutlak)** |
| **Accounting Core compatibility** | Aman jika tidak menabrak trigger P17 | **100% Aman** — GL posting, `1210` subledger, & reversal lewat `InvoiceService` + `JournalPostingService` | **100% Aman** |
| **Idempotency (`H-04`)** | Tambah `idempotency_key` + `pg_advisory_xact_lock` pada `tuition_billing_batches` | Terbangun rapi sejak awal (`uk_pbb_org_idempotency` + advisory lock) sekaligus menutup `H-04` di `tuition_billing_batches` | Terpusat di Coordinator |
| **Maker-Checker (`DEC-002`)** | Pakai constraint batch P17 existing | Replikasi pola PG `CHECK (created_by <> approved_by)` yang identik + lewat `InvoiceService` | Tunggal di Coordinator |
| **Reversal** | Harus hati-hati dengan P17 `issued` triggers | Mengikuti keputusan `DEC-P22-009` melalui `InvoiceService::cancel()` | Mengikuti `DEC-P22-009` |
| **Maintainability** | Menurun karena 2 domain (siswa enrollment lock vs pesanan barang/kegiatan) bercampur | **Tinggi** — batas domain Iuran Siswa (`P17`) vs Program/Produk (`P22`) jelas, selama shared helper batch validation/status digunakan | Sedang (butuh abstraksi adapter bersih) |
| **Recommended** | Tidak disarankan karena risiko regresi P17 tinggi | **YA — Rekomendasi Teknis** *(Separate Batch Staging Tables + Shared `InvoiceService`/Accounting Core)* | Alternatif baik bila di Wave 1 juga sekaligus merefaktor UI menjadi 1 layar batch tunggal |

> **Posisi Tata Kelola:** Perbandingan di atas disajikan sebagai bahan keputusan objektif. **Belum disahkan sebagai arsitektur final sampai Product Owner memilih Opsi A, B, atau C pada Worksheet `DEC-P22-008`.**

---

## 20. Batch Product Cardinality (`DEC-W1-06` — Original Preserved)

- **Pertanyaan Asli:** Apakah 1 batch tagihan program massal wajib berisi **1 program/produk saja** (**Opsi A**, mis. Batch *Modul MI S1 2026/2027*) atau boleh **multi-produk berbeda dalam 1 batch** (**Opsi B**, mis. *LKS + Buku Ramadhan + MOPDIK* digabung 1 batch untuk banyak madrasah)?
- **Analisis:** Faktur multi-item individual sudah didukung oleh [`InvoiceService::createDraft()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php). Untuk penagihan massal lintas puluhan–ratusan madrasah, **1 produk/program per batch (Opsi A)** sangat menyederhanakan deteksi `ALREADY_BILLED`, penomoran batch, filter preview, dan pelaporan batch, sedangkan **Opsi B** tetap dapat dibuat di faktur satuan atau melalui perluasan struktur item batch.
- **Rekomendasi Auditor:** **Opsi A (1 program/produk per batch massal)**; faktur gabungan lintas produk untuk 1 madrasah memakai `InvoiceService` satuan yang sudah tersedia.

---

## 21. Partial Failure Semantics (`DEC-W1-07` — Original Preserved)

- **Pertanyaan Asli:** Saat membuat dan menerbitkan batch massal, bagaimana bila sebagian madrasah memiliki data tidak valid (tanpa profil jenjang, tanpa tarif aktif, jumlah 0, atau sudah ditagih di periode sama)?
- **Pola Existing (`TuitionBillingBatchService`):** Pada [`preview()` / `createDraft()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php), baris berjumlah 0 atau sudah tertagih ditandai `skipped` (`ZERO_STUDENTS`, `ALREADY_BILLED`), sedangkan baris valid diterbitkan **atomic all-or-nothing** di dalam `DB::transaction()` saat `approveAndIssue()`.
- **Opsi `DEC-W1-07`:**
  - **Opsi A (Rekomendasi):** Validasi seluruh baris saat `preview` & `createDraft` (baris invalid/already-billed wajib tampak jelas sebagai error atau `skipped` sesuai aturan eksplisit), lalu `approveAndIssue` tetap **atomic all-or-nothing** atas seluruh item berstatus siap terbit (jika 1 gagal di tengah GL/period/validation, seluruh batch rollback bersih tanpa setengah terbit).
  - **Opsi B:** Strict fail-all sejak `createDraft` jika ada 1 madrasah invalid di daftar input (tidak ada auto-skip).
  - **Opsi C:** Partial commit saat `approveAndIssue` *(tidak disarankan karena status batch & rekonsiliasi massal rawan inkonsisten)*.
- **Timing Gate:** Wajib diputuskan sebelum freeze desain schema/API **`P22.3`** (dikoreksi dari penempatan lama Wave 1 Plan).

---

## 22. PDF Decision Structure (`DEC-W1-08` & `DEC-P22-010`)

- **Bukti Kode:** `barryvdh/laravel-dompdf` & `chillerlan/php-qrcode` sudah terpasang; [`PdfReportExporter.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/Export/PdfReportExporter.php) dan [`PayrollSlipPdfService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Payroll/Services/PayrollSlipPdfService.php) sudah berjalan. Catatan keamanan: `InvoicePdfService` nanti wajib mengikuti hardening `isRemoteEnabled=false`, `isPhpEnabled=false`, auto-escape Blade `{{ }}`, dan cek `organization_id`.
- **Pemisahan Keputusan (`P22.0-R`):**
  1. **`DEC-W1-08` (Original Preserved — Business & Channel):**
     - Konten faktur: identitas madrasah (BRIVA 15 digit `CONF-17`, kode, NPSN/NSM bila ada), rincian item (`qty`, satuan, tarif, subtotal, diskon `discount_amount`), rekening resmi dari `receivables.bank_account_id`, disclaimer tegas *"FAKTUR TAGIHAN — BUKAN BUKTI PEMBAYARAN"*.
     - Apakah QR verifikasi dibutuhkan? *(Rekomendasi: tunda QR verifikasi publik sampai ada portal verifikasi publik; fokus informasi tagihan + nomor invoice terlebih dulu)*.
     - Akses unduh: staf internal berizin (`receivable.view` / `tuition.view`) karena portal eksternal madrasah belum dibangun.
  2. **`DEC-P22-010` (`derived_from DEC-W1-08` — Status, Batch PDF & Reprint Control):**
     - Bolehkan faktur `draft` dicetak (dengan watermark `DRAFT — BUKAN TAGIHAN RESMI`), atau hanya `issued / partially_paid / paid / overdue` (`HTTP 422` untuk `draft`/`cancelled`)? *(Rekomendasi Auditor: blokir `draft` dan `cancelled` dengan HTTP `422` agar tagihan belum sah secara akuntansi/Maker-Checker tidak beredar).*
     - Apakah perlu unduh PDF massal gabungan 1 batch (`slips-pdf` pattern, dengan batas aman pagination/memori) di `P22.4` + audit log `INVOICE_PDF_PRINTED` untuk setiap reprint?

---

## 23. Discount Policy (`DEC-W1-09` — Original Preserved)

- **Bukti Kode Aktual:** Tabel `receivables` ([`2026_10_01_300000`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_10_01_300000_upgrade_receivables_table_for_phase8.php#L13-L29)) dan [`InvoiceService::createDraft()` / `issue()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L151-L476) sudah memiliki **`discount_amount` `DECIMAL(18,2)` tingkat faktur (`>= 0.00`)** yang mengurangi `original_amount` dan mengurangi sisi kredit akun pendapatan (`Cr Revenue`) saat invoice `issued`. Tabel `invoice_items` (`2026_10_01_310000`) tidak memiliki `discount_amount` per baris (`amount = quantity * unit_price`).
- **Opsi `DEC-W1-09`:**
  - **Opsi A (Rekomendasi):** Pertahankan mekanisme `receivables.discount_amount` `DECIMAL(18,2)` per faktur yang sudah ada (tanpa skema diskon persentase/per-item baru). *(Catatan: kasus diskon cetak percetakan 30% di `DOC-04` Naskah Tes adalah transaksi Vendor/AP & Alokasi `OBR-ALOK-01`, bukan diskon faktur ke madrasah).*
  - **Opsi B:** Tambah dukungan input persentase diskon di UI yang dikonversi BCMath ke `discount_amount` nominal di backend, atau tambah `discount_amount` per baris item (memerlukan migrasi & update constraint `invoice_items`).

---

## 24. Batch Cancellation / Reversal (`DEC-P22-009` — New Decision)

- **Bukti Kode Aktual:** [`InvoiceService::cancel()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L560-L605) memblokir pembatalan faktur `PAID` / `PARTIALLY_PAID`, membalik jurnal `ISSUED` secara kanonik via `JournalPostingService::reverse()` (menjaga `program_id` & periode terbuka), dan mencatat `Subledger` cancellation entry. `TuitionBillingBatchService::cancel()` saat ini hanya membatalkan batch `DRAFT`/`PENDING_APPROVAL`.
- **Opsi `DEC-P22-009` (Khusus Batch Program Umum jika `ISSUED`):**
  - **Opsi A:** Batch `ISSUED` boleh dibatalkan secara atomik massal **hanya jika 0 faktur di batch punya pembayaran/alokasi/credit aktif**, seluruh faktur melewati `InvoiceService::cancel()` dalam 1 transaksi DB (`FiscalPeriod` terbuka + Maker-Checker/izin `receivable.reverse` + `reason >= 10` karakter), dan status batch menjadi `REVERSED`.
  - **Opsi B (Rekomendasi Awal Teraman):** Batch `ISSUED` tetap **immutable**; koreksi dilakukan satu per satu pada faktur terkait via `InvoiceService::cancel()` (menghindari risiko rollback massal lintas periode fiskal atau konflik jika 1 madrasah sudah terlanjur membayar).
  - *Dilarang Keras (`Opsi C ditolak`):* Tidak ada pembatalan batch parsial yang diam-diam membatalkan sebagian invoice atau melakukan direct GL reversal tanpa `JournalPostingService::reverse()`.

---

## 25. Accounting Owner Approval Matrix (`DEC-P22-006`)

> **Peringatan Governance:** Rekomendasi Technical Architect **BUKAN** persetujuan Accounting Owner. Status default keputusan di bawah ini adalah **`PENDING ACCOUNTING OWNER APPROVAL`**.

| Aspek Penilaian Wajib | Detail Analisis untuk `DEC-P22-006` (Price Build-Up & COA `4xxx` vs `21xx`) |
|---|---|
| **1. Current accounting treatment** | `BillingTypeSeeder` memetakan `IURAN_RUTIN`, `SYAHRIYAH`, `IURAN_SISWA` -> `4100` (Pendapatan), sedangkan `SWL_ASAS` -> `2120` (Liabilitas Dana). `CoaSeeder` menyediakan `4100`, `4110`, `4120`, `4130`, `4300` & `2110`–`2150`. |
| **2. Proposed treatment (Rekomendasi Opsi A / C)** | Seluruh piutang baru di Wave 1 memposting pendapatan `4xxx` saat terbit (Opsi A/C), dan Price Build-Up hanya validasi metadata komposisi tarif (`SUM = harga`) tanpa split jurnal saat terbit. Produk dengan kebutuhan split langsung `4xxx`/`21xx` menunggu Opsi B (Accounting Memo Wave 2). |
| **3. Debit-credit lifecycle** | *Issuance:* `Dr 1210 Piutang Madrasah / Cr 4xxx Pendapatan`. *Settlement:* `Dr 1120 Bank (atau 2200 Unapplied Cash) / Cr 1210`. *Alokasi (jika ada policy P20.6):* via `AllocationPolicyEngine` setelah Full Settlement Gate. |
| **4. Recognition point** | Piutang & pendapatan diakui saat `InvoiceService::issue()` (`status = ISSUED`), kecuali untuk item `SWL_ASAS` (`2120`) yang memerlukan ketetapan Accounting Owner apakah tetap ke `2120` saat issue atau dipindah ke `41xx` + `AllocationPolicyEngine`. |
| **5. Relationship to receivable `1210`** | Mutlak hanya melalui `InvoiceService` + `ReceivableSubledgerService` (`1210` eksklusif Receivable Subledger). |
| **6. Relationship to revenue `4xxx`** | Setiap `BillingType` komersial/iuran memakai akun `4100`/`4110`/`4120`/`4130`/`4300` sesuai sifat produk pada laporan Aktivitas ISAK 35. |
| **7. Relationship to fund liability `21xx`** | Akun `21xx` bersifat eksklusif Fund Subledger (`FundGlReconciliationService`). Jika `BillingType` langsung mengkreditkan `2120` (`SWL_ASAS`), **wajib ada penjagaan** agar `Fund` saldo dan `FundGlReconciliationService` tetap tie-out `0.00` dan `FiscalPeriodService::closePeriod()` tidak gagal tie-out gate! |
| **8. Relationship to allocation entitlement** | `AllocationEntitlement` hanya dibuat `AllocationCalculationService` apabila aturan policy aktif terdaftar. Produk dengan `Cr 21xx` saat invoice dilarang sekaligus memicu pengakuan `21xx` kedua saat lunas. |
| **9. Full-settlement behavior** | Prinsip `P21.3` (`RECEIVABLE PAID -> ENTITLEMENT ELIGIBLE`) tetap berlaku mutlak tanpa pengecualian di semua jalur pelunasan. |
| **10. Subledger/GL reconciliation** | Kedua gerbang tutup periode (`SubledgerGlReconciliationService` untuk `1210` & `FundGlReconciliationService` untuk `21xx`) harus tetap menghasilkan delta `0.00`. |
| **11. Financial reporting impact** | `Cr 4xxx` muncul di Laporan Aktivitas (Pendapatan); `Cr 21xx` langsung di Neraca (Liabilitas Dana) tanpa lewat Pendapatan ISAK 35 — berdampak langsung pada angka surplus/defisit organisasi. |
| **12. Reversal treatment** | `InvoiceService::cancel()` memanggil `JournalPostingService::reverse()` membalik akun yang tepat sesuai jurnal terbit + relock entitlement (`P21.3`). |
| **13. Required accounting memo** | Diperlukan **Accounting Policy Memo tertulis** dari Accounting Owner apabila memilih Opsi B (split GL saat terbit) atau mempertahankan `SWL_ASAS -> 2120` berbarengan dengan `AllocationPolicyEngine`. |
| **14. Accounting Owner approval** | **`PENDING ACCOUNTING OWNER APPROVAL`** (Lihat Worksheet §31.2). |

---

## 26. Technical Findings and `H-01`–`H-05`

Seluruh temuan teknis diverifikasi langsung pada source code, dengan **2 koreksi faktual** atas laporan `P22.0` sebelumnya:

| Finding | Fakta Terverifikasi Aktual di Source & Migrasi | Koreksi atas P22.0 (Jika Ada) | Wajib Ditutup Sebelum | Blocking `P22.1`? |
|---|---|---|---|---|
| **`H-01`** | [`TariffVersion.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/TariffVersion.php#L8-L16) mengimpor `App\Models\Organization` (class tidak ada; `backend/app/Models/` hanya punya `User.php`) & tidak memakai trait `BelongsToTenant`. | **Koreksi `P22.0`:** [`Receivable.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/Receivable.php#L9-L19) & [`InvoiceItem.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/InvoiceItem.php#L5-L12) ternyata **sudah** mengimpor `App\Domain\Organization\Models\Organization` dengan benar (hanya belum memakai `BelongsToTenant`, berbeda dengan `TariffVersion` yang import-nya salah). | Entry Gate **`P22.2`** | **TIDAK** |
| **`H-02`** | [`InvoiceService::updateDraft()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L176-L248) & [`ReceivableController::update()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/ReceivableController.php#L156-L162) tidak memeriksa `organization_id` untuk `billing_type_id`/`tariff_version_id` secara eksplisit saat *draft update* (berbeda dari `createDraft()` `L100-L126`). | Konsisten. | Entry Gate **`P22.2`** / **`P22.3`** | **TIDAK** |
| **`H-03`** | [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php#L70) membaca `school_level_filter`, sementara [`TuitionBillingController.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionBillingController.php#L108-L134) & [`tuitionApi.ts`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/tuitionApi.ts#L192-L205) mengirim `school_level`. | Konsisten. | Entry Gate **`P22.3`** | **TIDAK** |
| **`H-04`** | Tabel `tuition_billing_batches` (`2026_12_15_100200:11-40`) tidak punya kolom `idempotency_key` dan `createDraft()` mengabaikan `idempotency_key` (berbeda dengan [`PaymentAllocationEngine::allocateMulti()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php#L598-L655)). | Konsisten. | Entry Gate **`P22.3`** | **TIDAK** |
| **`H-05`** | `tuition_billing_batch_items` (`2026_12_15_100200:54,125`) mensyaratkan `enrollment_id NOT NULL`, `CHECK (computed_amount = student_count * unit_tariff)`, PG immutability triggers (`2026_12_15_100300`), dan hardcode `IURAN_SISWA` (`L548`). | Konsisten — menjadi bahan perbandingan 3 opsi di `DEC-P22-008`. | Entry Gate **`P22.3`** | **TIDAK** |
| **`H-06` *(Baru di P22.0-R)*** | Kolom `program_id` **belum ada** di `receivables`, `invoice_items`, dan `billing_types`; dan kolom `is_closed` **belum ada** di `academic_years` (`2026_12_15_100000:43-56`). | Meluruskan klaim `P22.0` §7.1 & §9.3 yang mengira kolom-kolom tersebut sudah tersedia. | `P22.1` (`is_closed` jika `DEC-P22-001` setuju) & `P22.2/03` (`program_id` jika `DEC-P22-007` setuju) | **YA** *(khusus `academic_years.is_closed` apabila `DEC-P22-001` menyetujuinya)* |

---

## 27. `P22.1` Candidate Scope Freeze Proposal *(Reconciled)*

> **Status Proposal:** **CANDIDATE ONLY — BELUM DIOTORISASI.** Tidak mengasumsikan opsi PO tertentu; implementasi detail menyesuaikan pilihan PO pada `DEC-W1-01`–`04` & `DEC-P22-001`–`003`.

### 27.1 Candidate In-Scope `P22.1`

1. **Master Madrasah Terpadu (`Counterparty` + `SchoolProfile` + `CounterpartyAlias`):**
   - Reuse penuh `Counterparty`, `SchoolProfile`, `CounterpartyAlias`, `npwp`, dan field BRIVA 15-digit (`CONF-17`).
   - Penambahan kolom `npsn` / `nsm` beserta aturan nullable/uniqueness/per-jenjang **hanya sesuai keputusan PO pada `DEC-W1-02`**.
   - Penerapan model `Organization` ownership (`BelongsToTenant`) **sesuai `DEC-W1-03`**.
   - Alur create/update atomik & deteksi duplikasi (hard reject exact code/BRIVA/identifier + warning kemiripan nama/kecamatan sesuai **`DEC-P22-002`**) dengan tetap menjaga kompatibilitas impor `TuitionImportService` dan API existing.
2. **Academic Year Lifecycle (`AcademicYear`):**
   - Kebijakan Tahun Ajaran aktif vs paralel **sesuai `DEC-W1-01`** (mis. `activate()` endpoint / toggle).
   - Penambahan status/mekanisme penutupan `AcademicYear` (`is_closed` + rule blocking batch/enrollment baru tanpa memutus pelunasan piutang berjalan) **sesuai `DEC-P22-001`**.
3. **Navigation Consolidation & RBAC:**
   - Konsolidasi menu kanonik antara `/master-data` dan `/tuition` **sesuai `DEC-P22-003`**.
   - Sinkronisasi RBAC, `TenantContext`, dan `AuditService::log`.
4. **Verification Policy:**
   - Pengujian backend & frontend pada **SQLite scratch** dan **PostgreSQL 16.11 isolated scratch cluster (non-`5432`)** sesuai §29.

### 27.2 Entry Gate `P22.1` (Seluruh Syarat Wajib Sebelum Otorisasi Coding)

`P22.1` baru boleh menerima prompt & otorisasi implementasi tertulis setelah **seluruh** item berikut terpenuhi:
- `DEC-W1-01` (Academic Year Active Policy) -> `APPROVED` oleh PO.
- `DEC-W1-02` (`NPSN/NSM` Identity Policy) -> `APPROVED` (atau diputuskan eksplisit ditunda tanpa memblokir item `P22.1` lain).
- `DEC-W1-03` (Organization Ownership) -> `APPROVED` oleh PO.
- `DEC-W1-04` (Beneficiary Scope: Wave 1 vs Wave 2) -> `APPROVED` oleh PO.
- `DEC-P22-001` (Academic Year Closing Policy) -> `APPROVED` oleh PO.
- `DEC-P22-002` (Madrasah Atomic Workflow & Duplicate Policy) -> `APPROVED` oleh PO.
- `DEC-P22-003` (Master Navigation) -> `APPROVED` oleh PO.
- Candidate Scope, Acceptance Criteria, & Isolated Scratch Test Strategy (§29) disetujui, serta **Product Owner menerbitkan otorisasi coding `P22.1` secara tertulis**.

---

## 28. Explicit Out-of-Scope Freeze (`P22.1`)

Kecuali ada perubahan scope tertulis dari PO, **`P22.1` DILARANG MENYENTUH**:
- Product Catalog, Product Variant, Unit of Measure, Grade-Band (`DEC-P22-004`, `DEC-P22-005`).
- `TariffVersion`, `TariffService`, `Price Build-Up`, `COA mapping` (`DEC-P22-006`), `BillingType`, `Program` mapping (`DEC-P22-007`), `Discount Policy` (`DEC-W1-09`).
- `InvoiceService` (`H-02`), `Invoice PDF` (`DEC-W1-08`, `DEC-P22-010`).
- `General Program Billing Batch` (`DEC-P22-008`), `TuitionBillingBatchService` (`H-03`–`H-05`), `Batch Reversal` (`DEC-P22-009`).
- `PaymentAllocationEngine`, `AllocationPolicyEngine`, `JournalPostingService`, `Fund Subledger`, `Payroll`, `Beneficiary Master` (jika `DEC-W1-04 = A`), `Supplier AP`, `Wave 2 allocation integration`, dan penutupan historis Juli 2026 (`P0-08` `DEFERRED`).

---

## 29. Corrected Database Testing Policy *(Wajib Dipatuhi di Seluruh Wave 1)*

> **Koreksi Penting terhadap `P22.0` §13 & §17:** Pernyataan sebelumnya di `P22.0` yang mengarah ke pengujian mutasi pada `maarif_keuangan_test` bertentangan dengan guardrail database terlindungi dan **resmi dicabut**.

**Aturan Final Testing Environment Wave 1:**
1. **DILARANG MUTASI PADA PORT `5432`:**
   - **Dilarang** menjalankan `migrate`, `db:seed`, atau test mutasi terhadap `maarif_keuangan` (Production, port `5432`).
   - **Dilarang** menjalankan `migrate`, `db:seed`, atau test mutasi terhadap `maarif_keuangan_test` pada server PostgreSQL utama port `5432`.
   - **Dilarang** menyentuh database historis/UAT maupun scratch DB Wave 0 yang masih dipertahankan.
2. **Lingkungan Pengujian Resmi Implementasi Nanti:**
   - **SQLite In-Memory / Scratch SQLite File:** untuk suite PHPUnit non-PG-trigger.
   - **PostgreSQL 16.11 Isolated Scratch Cluster:** instance cluster terpisah dari server utama (`port != 5432`, `data_directory` scratch terpisah, nama database unik, credential scratch non-superuser jika memungkinkan).
3. **Verifikasi Identitas Cluster Sebelum Test PG:** Setiap script uji PG wajib menginspeksi dan mencatat `inet_server_port()`, `current_database()`, serta `SHOW data_directory` untuk membuktikan isolasi fisik penuh dari port `5432`.

---

## 30. Canonical Blocker Matrix (`P22.1`–`P22.5`)

Legenda: `BLOCKER` | `CONDITIONAL BLOCKER` | `CONTEXT` | `NOT APPLICABLE` | `DEFERRED`

| Canonical ID | Decision | P22.1 | P22.2 | P22.3 | P22.4 | P22.5 | Approver |
|---|---|---|---|---|---|---|---|
| **`DEC-W1-01`** | Academic Year Active Policy | **`BLOCKER`** | `CONTEXT` | `BLOCKER` | `NOT APPLICABLE` | `CONTEXT` | Product Owner |
| **`DEC-W1-02`** | Madrasah Official Identity (`NPSN`/`NSM`) | **`BLOCKER`** *(atau eksplisit ditunda)* | `NOT APPLICABLE` | `CONTEXT` | `CONDITIONAL BLOCKER` | `CONTEXT` | Product Owner |
| **`DEC-W1-03`** | Madrasah Organization Ownership | **`BLOCKER`** | `CONTEXT` | `CONTEXT` | `CONTEXT` | `CONTEXT` | Product Owner |
| **`DEC-W1-04`** | Beneficiary Scope (Wave 1 vs Wave 2) | **`BLOCKER`** *(Scope gate)* | `CONTEXT` | `NOT APPLICABLE` | `NOT APPLICABLE` | `CONTEXT` | Product Owner |
| **`DEC-P22-001`** | Academic Year Closing Policy | **`BLOCKER`** | `CONTEXT` | `BLOCKER` | `NOT APPLICABLE` | `CONTEXT` | Product Owner |
| **`DEC-P22-002`** | Madrasah Atomic Master Workflow & Anti-Duplikasi | **`BLOCKER`** | `NOT APPLICABLE` | `CONTEXT` | `NOT APPLICABLE` | `CONTEXT` | Product Owner |
| **`DEC-P22-003`** | Master Madrasah & TA UI Navigation | **`BLOCKER`** | `NOT APPLICABLE` | `NOT APPLICABLE` | `NOT APPLICABLE` | `CONTEXT` | Product Owner |
| **`DEC-W1-05`** | Parent: Price Build-Up & Product Scope *(Decomposed)* | `NOT APPLICABLE` | `DEFERRED -> Split` | `DEFERRED -> Split` | `NOT APPLICABLE` | `CONTEXT` | PO + Accounting Owner |
| **`DEC-P22-004`** | Product Catalog, Unit, Grade-Band & Override Architecture | `NOT APPLICABLE` | **`BLOCKER`** | `BLOCKER` | `CONTEXT` | `CONTEXT` | Product Owner |
| **`DEC-P22-005`** | Initial Wave 1 Product Release Scope | `NOT APPLICABLE` | **`BLOCKER`** | `BLOCKER` | `CONTEXT` | `CONTEXT` | Product Owner |
| **`DEC-P22-006`** | Price Build-Up Accounting Boundary (`4xxx` vs `21xx`) | `NOT APPLICABLE` | **`BLOCKER`** | **`BLOCKER`** | `NOT APPLICABLE` | `CONTEXT` | **Accounting Owner** |
| **`DEC-P22-007`** | `Program` Mapping ke `BillingType` & `Receivable` | `NOT APPLICABLE` | **`BLOCKER`** | **`BLOCKER`** | `CONTEXT` | `CONTEXT` | Product Owner |
| **`DEC-W1-09`** | Discount Policy (`discount_amount` nominal vs % / item) | `NOT APPLICABLE` | **`BLOCKER`** | `CONTEXT` | `CONTEXT` | `CONTEXT` | Product Owner |
| **`DEC-P22-008`** | General Billing Architecture (3-Opsi Evaluasi) | `NOT APPLICABLE` | `CONTEXT` | **`BLOCKER`** | `CONTEXT` | `CONTEXT` | Product Owner |
| **`DEC-W1-06`** | Batch Product Cardinality (Single vs Multi per Batch) | `NOT APPLICABLE` | `CONTEXT` | **`BLOCKER`** | `CONTEXT` | `CONTEXT` | Product Owner |
| **`DEC-W1-07`** | Partial Batch Failure Semantics | `NOT APPLICABLE` | `NOT APPLICABLE` | **`BLOCKER`** | `NOT APPLICABLE` | `CONTEXT` | Product Owner |
| **`DEC-P22-009`** | Program Batch Cancellation / Reversal (`ISSUED`) | `NOT APPLICABLE` | `NOT APPLICABLE` | **`BLOCKER`** | `NOT APPLICABLE` | `CONTEXT` | Product Owner |
| **`DEC-W1-08`** | Invoice PDF Delivery, QR, Rekening & Access Madrasah | `NOT APPLICABLE` | `NOT APPLICABLE` | `CONTEXT` | **`BLOCKER`** | `CONTEXT` | Product Owner |
| **`DEC-P22-010`** | Invoice PDF Draft/Batch/Reprint Authorization Scope | `NOT APPLICABLE` | `NOT APPLICABLE` | `NOT APPLICABLE` | **`BLOCKER`** | `CONTEXT` | Product Owner |

---

## 31. Decision Worksheets

### 31.1 Product Owner Decision Worksheet (18 Keputusan Non-Accounting-Policy)

#### 1. `DEC-W1-01`
- **Subject:** Academic Year Active Policy (1 Tahun Ajaran Aktif vs Paralel)
- **Question:** Apakah setiap `Organization` hanya boleh memiliki **1 `AcademicYear` aktif (`is_active = true`)** pada satu waktu, atau boleh memiliki **lebih dari 1 tahun ajaran aktif secara paralel** pada masa transisi?
- **Why it matters:** Menentukan cara dropdown Tahun Ajaran bekerja saat staf menginput enrollment atau batch tagihan ketika masa transisi Juni–Juli beririsan antara susulan tahun lalu dan tahun baru.
- **Option A:** Maksimal **1 tahun ajaran aktif** per organisasi; tahun ajaran lama tetap tersedia di filter histori & laporan, serta pelunasan piutang tahun lalu di Payment Center tetap terbuka normal.
- **Option B:** Mendukung **multiple active academic years** paralel (dropdown wajib menampilkan penanda tahun eksplisit di setiap layar enrollment & billing).
- **Auditor Recommendation:** Option A — paling aman mencegah kesalahan memilih tahun ajaran saat tagihan rutin, sekaligus tidak memblokir pelunasan tunggakan lama.
- **Business Impact:** Mengurangi kesalahan input periode pelajaran oleh staf administrasi.
- **Technical Impact:** Menambah toggle aktivasi/deaktivasi di `AcademicYearService` tanpa mengubah skema inti `academic_years`.
- **Accounting Impact:** Netral (pelunasan piutang tetap dikendalikan `FiscalPeriod`, bukan `AcademicYear`).
- **Subphase:** `P22.1`
- **Blocking Stage:** `P22.1`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 2. `DEC-P22-001`
- **Subject:** Academic Year Closing Policy (`is_closed`)
- **Question:** Ketika suatu `AcademicYear` ditutup formal (`closed`), apa saja yang diblokir dan apakah pelunasan piutang lama tetap diizinkan?
- **Why it matters:** Saat ini tabel `academic_years` belum punya kolom `is_closed`. Staf perlu kejelasan bahwa menutup Tahun Ajaran berbeda dengan menutup `FiscalPeriod` akuntansi.
- **Option A:** Menutup `AcademicYear` memblokir enrollment baru & batch billing baru untuk TA tersebut (dan ditolak jika masih ada draft batch/enrollment pada TA tersebut), namun **tetap mengizinkan pelunasan/cicilan/resolusi piutang lama** selama `FiscalPeriod` pembayaran terbuka.
- **Option B:** Menutup `AcademicYear` bersifat label arsip UI saja tanpa blokir di service backend.
- **Option C:** Menutup `AcademicYear` juga memblokir seluruh penerimaan pembayaran atas faktur yang terbit pada TA tersebut *(risiko tinggi: tunggakan tidak dapat dibayar)*.
- **Auditor Recommendation:** Option A — menjaga keakuratan ar accrual & hak tagih lintas tahun ajaran di atas kontrol `FiscalPeriodService`.
- **Business Impact:** Menjamin madrasah penunggak tetap dapat membayar tunggakan tahun lalu tanpa membuka ulang Tahun Pelajaran lama.
- **Technical Impact:** Penambahan kolom `is_closed` nullable/default `false` pada `academic_years` di `P22.1` + endpoint `close()` + check di enrollment & batch billing `P22.3`.
- **Accounting Impact:** Memisahkan dimensi pelajaran dari kontrol tutup buku GL `FiscalPeriod`.
- **Subphase:** `P22.1`, `P22.3`
- **Blocking Stage:** `P22.1`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 3. `DEC-W1-02`
- **Subject:** Madrasah Official Identifier Policy (`NPSN` & `NSM`)
- **Question:** Apakah field resmi `NPSN` dan `NSM` ditambahkan ke `school_profiles` pada Wave 1 (`P22.1`), apakah wajib diisi di UI, dan bagaimana aturan validasi uniknya?
- **Why it matters:** Di Indonesia `NPSN` berlaku untuk sekolah umum & madrasah, sedangkan `NSM` hanya berlaku untuk madrasah Kemenag (`RA/MI/MTs/MA`) dan tidak ada pada sekolah umum (`SD/SMP/SMA/SMK`).
- **Option A:** Tambah kolom `npsn` & `nsm` dengan *partial unique index* per `organization_id`, dan **wajib diisi** di form saat buat/ubah profil (`NPSN` wajib semua jenjang; `NSM` wajib `RA/MI/MTs/MA`, kosong/N/A untuk `SD/SMP/SMA/SMK`).
- **Option B:** Tambah kolom `npsn` & `nsm` `nullable` dengan *partial unique index* saat NOT NULL, namun **opsional di form UI** selama masa transisi pelengkapan data.
- **Option C:** Jangan tambah kolom `npsn`/`nsm` di Wave 1; pertahankan `counterparties.code` + BRIVA + aliases.
- **Auditor Recommendation:** Option B — siap secara skema & index unik per organisasi sejak `P22.1` tanpa membuat data lapangan terblokir apabila sebagian NPSN/NSM belum tersedia saat migrasi bertahap.
- **Business Impact:** Mencegah kemacetan onboarding data awal sambil mendukung identifikasi resmi Kemenag/Kemendikdasmen.
- **Technical Impact:** Migrasi kolom `npsn` & `nsm` nullable + 2 partial unique index pada `school_profiles` (jika Option A atau B).
- **Accounting Impact:** Non-GL (metadata identitas counterparty & cetakan faktur).
- **Subphase:** `P22.1`, `P22.4`
- **Blocking Stage:** `P22.1`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 4. `DEC-W1-03`
- **Subject:** Madrasah Organization Ownership (Single Tenant vs Shared Master)
- **Question:** Apakah satu Madrasah selalu dimiliki oleh tepat 1 `Organization` (`BelongsToTenant`), atau ada kebutuhan *shared master* lintas `Organization`?
- **Why it matters:** Menentukan batas isolasi tenant piutang, BRIVA, saldo kredit `2200`, dan audit trail sesuai `AGENTS.md`.
- **Option A:** **Single Organization Ownership** — 1 madrasah terikat ketat pada tepat 1 `Organization`.
- **Option B:** **Shared Master** lintas `Organization` (butuh arsitektur ulang tabel `counterparties` & BRIVA per unit).
- **Auditor Recommendation:** Option A — selaras penuh dengan `BelongsToTenant` dan seluruh keamanan isolasi multi-tenant Phase 1–21.
- **Business Impact:** Menjamin kerahasiaan data keuangan & tagihan antar organisasi/cabang.
- **Technical Impact:** Mempertahankan schema `organization_id NOT NULL` & `CrossTenantViolationException` tanpa perubahan arsitektur tenant.
- **Accounting Impact:** Menjaga keseimbangan ledger & subledger per `organization_id`.
- **Subphase:** `P22.1`
- **Blocking Stage:** `P22.1`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 5. `DEC-W1-04`
- **Subject:** Beneficiary Master Scope (`P22.1` Wave 1 vs Wave 2 `P1-05`)
- **Question:** Apakah Master Penerima Alokasi (`Beneficiary`: Kamad, MWC, FK2MI, Pengawas, Kecamatan) tetap dijadwalkan di **Wave 2 (`P1-05`)** atau ditarik masuk ke **`P22.1`** sekarang?
- **Why it matters:** Menentukan apakah `P22.1` membutuhkan desain tabel baru `beneficiaries` serta integrasi ke `AllocationPolicyEngine`.
- **Option A:** Tetap di **Wave 2 (`P1-05`)** sehingga `P22.1` fokus penuh pada Master Madrasah & Tahun Ajaran.
- **Option B:** Masukkan Master `Beneficiary` ke `P22.1` sekarang (butuh revisi scope & entry gate terpisah).
- **Auditor Recommendation:** Option A — menjaga batas risiko dan kecepatan delivery `P22.1` tanpa menyentuh `AllocationPolicyEngine`.
- **Business Impact:** Staf keuangan segera memperoleh perbaikan Master Madrasah & General Billing lebih cepat di Wave 1.
- **Technical Impact:** Zero perubahan terhadap tabel `allocation_policies` & `allocation_policy_rules` selama `P22.1`.
- **Accounting Impact:** Tidak menyentuh Fund Subledger `21xx`.
- **Subphase:** `P22.1`
- **Blocking Stage:** `P22.1`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 6. `DEC-P22-002`
- **Subject:** Madrasah Atomic Master Workflow & Anti-Duplikasi
- **Question:** Bagaimana mekanisme pembuatan/perubahan data Madrasah serta batas pencegahan duplikasinya di UI & API?
- **Why it matters:** Saat ini membuat madrasah butuh 2 langkah terpisah (`Counterparty` lalu `SchoolProfile`), dan nama madrasah yang mirip tidak terdeteksi di form master.
- **Option A:** Orkestrasi **1 transaksi atomik** (`Counterparty + SchoolProfile + optional Alias/BRIVA/NPWP/NPSN-NSM`), **hard reject** bentrok kode/BRIVA/NPSN/NSM eksak, tampilkan **warning konfirmasi** jika `normalized_name` mirip dalam 1 organisasi, dan tetap jaga endpoint lama kompatibel.
- **Option B:** Tetap 2 tahap (`Counterparty` dulu, kemudian `SchoolProfile` opsional) dengan status *incomplete* di daftar madrasah.
- **Option C:** Pertahankan UI lama dengan validasi nama minimal tanpa form atomik.
- **Auditor Recommendation:** Option A — mencegah madrasah tanpa profil jenjang/BRIVA, namun tidak menimbulkan false-positive hard block untuk nama lembaga berbeda di kecamatan lain.
- **Business Impact:** Operator mendaftarkan madrasah dalam 1 form bersih tanpa bolak-balik modul.
- **Technical Impact:** Endpoint/service orkestrasi baru di atas `CounterpartyService` + `SchoolProfileService` (reuse existing logic).
- **Accounting Impact:** Menjaga satu sumber kebenaran `counterparty_id` untuk faktur `1210` dan alokasi kas/bank.
- **Subphase:** `P22.1`
- **Blocking Stage:** `P22.1`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 7. `DEC-P22-003`
- **Subject:** Master Madrasah & Tahun Ajaran Navigation Consolidation
- **Question:** Di halaman mana UI kanonik Master Madrasah & Tahun Ajaran ditempatkan agar tidak terpecah di dua menu?
- **Why it matters:** Saat ini staf bingung mengedit Counterparty di `/master-data` dan SchoolProfile/Tahun Ajaran di `/tuition`.
- **Option A:** Pusat kanonik di **`/master-data`** (tab *Madrasah & Tahun Ajaran* terpadu + tab counterparty non-madrasah), sedangkan **`/tuition`** fokus ke *Import Siswa, Enrollment & Penagihan Iuran* dengan tombol tautan ke `/master-data`.
- **Option B:** Pusat kanonik Master Madrasah & Tahun Ajaran diletakkan di **`/tuition`**, dan madrasah disaring dari tab Counterparty umum di `/master-data` *(read-only reference)*.
- **Auditor Recommendation:** Option A — pemisahan bersih antara *Master Data Induk Yayasan* (`/master-data`) dan *Operasional Bulanan Iuran* (`/tuition`).
- **Business Impact:** Onboarding staf lebih intuitif menjelang masuknya penagihan program umum di luar iuran siswa.
- **Technical Impact:** Penataan tab/route Vue + guard RBAC tanpa duplikasi CRUD di 2 tempat.
- **Accounting Impact:** Netral.
- **Subphase:** `P22.1`
- **Blocking Stage:** `P22.1`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 8. `DEC-P22-004`
- **Subject:** Product Catalog, Unit of Measure, Grade-Band & Override Architecture
- **Question:** Bagaimana arsitektur Katalog Produk, satuan ukur, *grade-band*, jenjang `RA`, dan tarif khusus per madrasah dibangun di atas `BillingType` & `TariffVersion`?
- **Why it matters:** `TariffVersion` saat ini hanya mengenal `school_level` + `affiliation_status` tanpa entitas Produk, satuan (`eksemplar`/`paket`), atau *grade-band* (`I-III` vs `IV-VI`).
- **Option A:** Perluas `billing_types` & `tariff_versions` langsung tanpa tabel produk terpisah *(risiko: tipe tagihan membengkak per varian produk)*.
- **Option B:** Buat tabel **`CatalogProduct`** terhubung ke `BillingType` (klasifikasi COA), perluas `TariffVersion` dengan aturan `unit_measure`, `grade_band`, `RA`, & opsional `counterparty_id` override + tabel opsional `tariff_components` (price build-up), sambil tetap memakai `TariffService` & snapshot `invoice_items`.
- **Option C:** Hibrida minimal: tambah `unit_measure` & `grade_band` pada `tariff_versions` terlebih dahulu tanpa tabel `catalog_products`.
- **Auditor Recommendation:** Option B — memisahkan *identitas produk* dari *klasifikasi akuntansi* (`BillingType`) sambil tetap mengandalkan versioning & Maker-Checker `TariffService`. *(Prasyarat mutlak: tutup `H-01` & `H-02` terlebih dahulu).*
- **Business Impact:** Mendukung katalog puluhan produk pendidikan tanpa mencemari struktur kategori/COA akuntansi.
- **Technical Impact:** Migrasi tabel baru/kolom nullable di `P22.2` + pembaruan resolver `TariffService`.
- **Accounting Impact:** Aman sepanjang `BillingType.target_account_id` tetap menjadi sumber kebenaran COA sesuai `DEC-P22-006`.
- **Subphase:** `P22.2`, `P22.3`
- **Blocking Stage:** `P22.2`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 9. `DEC-P22-005`
- **Subject:** Initial Wave 1 Product Release Scope
- **Question:** Produk apa saja dari daftar temuan Excel (Modul MI/MTs, LKS, Naskah Tes, Buku Ramadhan, MOPDIK, Seni PJOK/SAKOMA/SK/Buku Ke-NU-an) yang disahkan masuk **rilis awal `P22.2`/`P22.3`**?
- **Why it matters:** Sebagian produk mempunyai kompleksitas komponen cetak/alokasi (`DEC-P22-006` & `OBR-ALOK-01..09`), sedangkan sebagian lain bersih secara komersial (MOPDIK, LKS, Buku).
- **Option A:** Rilis bertahap aman Wave 1: masukkan produk berisiko rendah lebih dahulu (**MOPDIK, Buku Ramadhan, Buku Ke-NU-an, LKS**) dan masukkan produk ber-alokasi (**Modul MI/MTs, Naskah Tes, SK, Seni PJOK**) hanya setelah Accounting Owner menyetujui `DEC-P22-006`.
- **Option B:** Masukkan seluruh 6+ keluarga produk langsung dalam rilis awal Wave 1 *(dengan catatan seluruhnya tetap memakai model GL yang disetujui di `DEC-P22-006`)*.
- **Option C:** Tentukan daftar produk rilis 1 secara eksplisit di `PO Notes`.
- **Auditor Recommendation:** Option A — memungkinkan tim langsung merilis katalog & billing program umum yang bersih tanpa terhambat memo akuntansi komponen alokasi, namun tetap terbuka penuh bila Accounting Owner menyetujui `DEC-P22-006` Opsi A sekaligus.
- **Business Impact:** Mengurangi risiko penundaan fitur penagihan barang/kegiatan rutin.
- **Technical Impact:** Mengatur daftar seeder katalog & skenario UAT `P22.2`–`P22.3`.
- **Accounting Impact:** Menjamin tidak ada produk split-GL terbit sebelum kebijakan akuntansi disahkan.
- **Subphase:** `P22.2`, `P22.3`
- **Blocking Stage:** `P22.2`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 10. `DEC-P22-007`
- **Subject:** `Program` Mapping ke `BillingType`, `Receivable`, `InvoiceItem` & `JournalLine`
- **Question:** Apakah kolom `program_id` ditambahkan ke `receivables`/`invoice_items` (dan `default_program_id` di `billing_types` / `catalog_products`), lalu diteruskan otomatis ke `journal_lines` saat `issue()`?
- **Why it matters:** Audit kode membuktikan **`program_id` belum ada di `receivables`, `invoice_items`, maupun `billing_types`** (`H-06`). Tanpa kolom ini, laporan per Program tidak dapat menelusuri faktur & piutang program.
- **Option A:** Tambah `program_id` nullable pada `invoice_items`/`receivables` + `default_program_id` di `billing_types`/`catalog_products` (dapat di-override terkontrol saat buat batch/invoice), dan salin otomatis ke `journal_lines` saat `InvoiceService::issue()`.
- **Option B:** Tambah `program_id` di `receivables`/`invoice_items` tanpa default di master (diinput manual saat buat invoice/batch).
- **Option C:** Tidak menambahkan `program_id` ke domain Receivable di Wave 1.
- **Auditor Recommendation:** Option A — menutup celah dimensi `program_id` pada faktur massal sekaligus menyambungkan pelacakan program hingga `JournalPostingService::reverse()`.
- **Business Impact:** Laporan realisasi pendapatan & piutang per program tersedia akurat otomatis.
- **Technical Impact:** Kolom FK nullable terindeks + update `InvoiceService` & DTO.
- **Accounting Impact:** Meningkatkan akurasi dimensi analitik `journal_lines.program_id` tanpa mengubah aturan debit/kredit.
- **Subphase:** `P22.2`, `P22.3`
- **Blocking Stage:** `P22.2`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 11. `DEC-W1-09`
- **Subject:** Invoice & Product Discount Policy (`discount_amount`)
- **Question:** Apakah diskon penagihan di Wave 1 cukup menggunakan `receivables.discount_amount` nominal per faktur yang sudah ada, atau membutuhkan skema persentase / diskon per baris item?
- **Why it matters:** `InvoiceService` & `receivables` sudah memiliki `discount_amount DECIMAL(18,2)` tingkat faktur; menambah diskon per baris item memerlukan migrasi & ubah constraint `chk_invoice_items_amount_formula`.
- **Option A:** Pertahankan `receivables.discount_amount` nominal (`>= 0.00`, `DECIMAL(18,2)`) per faktur yang sudah ada di `InvoiceService`.
- **Option B:** Tambah dukungan input `%` di UI (dikonversi BCMath menjadi nominal `discount_amount` faktur) tanpa ubah tabel `invoice_items`.
- **Option C:** Tambah diskon langsung pada level `invoice_items` *(membutuhkan migrasi & ubah constraint PG)*.
- **Auditor Recommendation:** Option A *(atau Option B jika operator UI butuh bantuan kalkulator `%`)* — menghindari perubahan constraint PG `invoice_items` yang sudah teruji stabil.
- **Business Impact:** Mendukung potongan tagihan wajar secara sederhana.
- **Technical Impact:** Zero migrasi pada Option A/B.
- **Accounting Impact:** Mengurangi sisi `Cr Revenue` sesuai logika `InvoiceService::issue()` existing.
- **Subphase:** `P22.2`
- **Blocking Stage:** `P22.2`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 12. `DEC-P22-008`
- **Subject:** General Billing Batch Architecture (`P1-03 Core`)
- **Question:** Arsitektur mana yang disahkan untuk Penagihan Massal Program Umum? *(Wajib merujuk perbandingan 3 opsi pada §19).*
- **Why it matters:** `tuition_billing_batch_items` saat ini mengunci `enrollment_id NOT NULL`, formula `student_count * unit_tariff`, serta PG immutability triggers (`H-05`).
- **Option A:** Perluas langsung `TuitionBillingBatchService` & ubah constraint/trigger tabel `tuition_*` agar menampung order manual/produk umum.
- **Option B:** Pisahkan tabel & service orkestrasi staging (`program_billing_batches` + `program_billing_batch_items` / `ProgramBillingBatchService`) **khusus staging & approval batch**, sementara penerbitan faktur, ledger `1210`, pelunasan, & jurnal 100% memanggil **`InvoiceService` -> `JournalPostingService`** yang sama *(0 second accounting/invoice engine)*.
- **Option C:** Satukan orkestrasi dalam `GeneralBillingCoordinator` dengan adapter sumber kuantitas (`EnrollmentAdapter`, `ManualOrderAdapter`, `CsvOrderAdapter`).
- **Auditor Recommendation:** Option B — memberikan `0%` risiko regresi pada suite & trigger P17 siswa, bebas `H-05`, sekaligus mempertahankan Single Accounting Core & `InvoiceService`.
- **Business Impact:** Operasional penagihan `IURAN_SISWA` berjalan aman tanpa gangguan saat penagihan `LKS`/`MOPDIK`/`Modul` diluncurkan.
- **Technical Impact:** Tabel staging batch program baru + perbaikan `H-03` & `H-04` di `tuition_billing_batches`.
- **Accounting Impact:** Zero second GL engine; 100% melewati `InvoiceService`.
- **Subphase:** `P22.3`
- **Blocking Stage:** `P22.3`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 13. `DEC-W1-06`
- **Subject:** Batch Product Cardinality (Single vs Multi-Product per Billing Batch)
- **Question:** Apakah 1 batch penagihan program massal berisi tepat **1 produk/program saja**, atau boleh **beberapa produk berbeda dalam 1 batch**?
- **Why it matters:** Menentukan bentuk UI wizard batch, format penomoran batch, deteksi double-billing periode, dan ekspor per program.
- **Option A:** **1 produk/program per batch massal** (sementara tagihan gabungan multi-produk untuk madrasah tertentu tetap dibuat via faktur satuan `ReceivableInvoicesPanel`).
- **Option B:** Multi-produk dalam 1 batch lintas puluhan/ratusan madrasah (1 faktur per madrasah berisi N baris produk berbeda).
- **Auditor Recommendation:** Option A — jauh lebih sederhana untuk validasi double-billing, approval, dan rekap per kegiatan/program.
- **Business Impact:** Memudahkan staf keuangan memverifikasi total tagihan sebelum terbit per program (mis. total tagihan LKS Semester 1).
- **Technical Impact:** Menyederhanakan header batch, UI preview, dan constraint anti-double-billing.
- **Accounting Impact:** Setiap faktur tetap membawa COA & program masing-masing dengan bersih.
- **Subphase:** `P22.3`
- **Blocking Stage:** `P22.3`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 14. `DEC-W1-07`
- **Subject:** Partial Batch Failure Semantics
- **Question:** Bagaimana penanganan baris bermasalah (madrasah tidak punya profil/tarif valid, qty 0, atau sudah tertagih di periode sama) saat `preview`, `createDraft`, dan `approveAndIssue`?
- **Why it matters:** Menentukan apakah operator dapat memproses batch jika sebagian madrasah belum lengkap datanya, sekaligus menjaga atomisitas saat terbit ke GL.
- **Option A:** Pada `preview` & `createDraft`, item 0 / sudah tertagih / bermasalah ditandai eksplisit (`SKIPPED` / `INVALID_WARNING` sesuai aturan), sedangkan **`approveAndIssue` bersifat atomic all-or-nothing** untuk seluruh item siap terbit.
- **Option B:** Tolak keseluruhan draft batch sejak `createDraft` apabila ada 1 saja baris tidak valid (operator harus memperbaiki/menghapus baris itu dulu baru boleh membuat draft).
- **Option C:** Izinkan partial commit saat `approveAndIssue` *(tidak disarankan karena status batch & jumlah faktur menjadi tidak atomik)*.
- **Auditor Recommendation:** Option A (dengan syarat baris tanpa tarif aktif harus ditolak/dikecualikan eksplisit di preview agar tidak menerbitkan faktur Rp 0, dan `approveAndIssue` wajib 100% atomik all-or-nothing).
- **Business Impact:** Mencegah 1 madrasah yang belum lengkap data menyandera penagihan 140 madrasah lainnya saat `preview`, tanpa mengorbankan atomisitas GL saat `issue`.
- **Technical Impact:** Menentukan state item batch & rollback transaction boundaries sebelum API freeze `P22.3`.
- **Accounting Impact:** Menjamin tidak ada faktur Rp 0 dan tidak ada batch setengah ter-jurnal ke `1210`.
- **Subphase:** `P22.3`
- **Blocking Stage:** `P22.3`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 15. `DEC-P22-009`
- **Subject:** Program Billing Batch Cancellation / Reversal (`ISSUED` State)
- **Question:** Jika batch program yang sudah berstatus **`ISSUED`** ternyata salah periode/tarif/pesanan, apakah boleh dibatalkan secara massal level batch atau dikoreksi satu per satu per faktur?
- **Why it matters:** Pembatalan faktur `ISSUED` berdampak membalik jurnal akuntansi (`JournalPostingService::reverse()`) dan dapat berbenturan jika ada madrasah yang sudah mulai membayar.
- **Option A:** Izinkan pembatalan/reversal batch `ISSUED` secara atomik massal **hanya jika 0 faktur di dalam batch punya pembayaran/alokasi/credit aktif**, seluruhnya melewati `InvoiceService::cancel()` dengan Maker-Checker / izin `receivable.reverse` + alasan `>= 10` karakter.
- **Option B:** Batch `ISSUED` bersifat **permanen (*immutable*)**; koreksi dilakukan pada faktur terkait via tombol batal faktur yang sudah ada (`InvoiceService::cancel()`).
- **Auditor Recommendation:** Option B untuk kesederhanaan & keamanan kontrol; atau Option A apabila kebutuhan koreksi salah terbit massal sangat sering. *(Tidak ada partial reversal & tidak ada reversal pada faktur ber-pembayaran).*
- **Business Impact:** Menentukan prosedur pemulihan jika terjadi salah input batch massal.
- **Technical Impact:** Endpoint & state `REVERSED` pada batch (jika Option A) vs pemakaian endpoint faktur existing (Option B).
- **Accounting Impact:** 100% melalui `JournalPostingService::reverse()` & `Subledger` cancellation.
- **Subphase:** `P22.3`
- **Blocking Stage:** `P22.3`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 16. `DEC-W1-08`
- **Subject:** Invoice PDF Delivery, QR Verification, Official Bank Details & Access
- **Question:** Apa standar isi & kanal akses PDF Faktur Tagihan Madrasah (`QR Code`, info rekening `bank_account_id` + BRIVA, hak unduh)?
- **Why it matters:** PDF faktur akan dibagikan ke kepala/bendahara madrasah sebagai tagihan resmi lembaga (bukan kuitansi lunas).
- **Option A:** Unduh terbatas untuk staf internal berizin (`receivable.view` / `tuition.view`), tampilkan header LP Ma'arif, identitas madrasah + BRIVA 15-digit + `bank_account_id`, rincian item + diskon + sisa tagihan, **tanpa QR verification** sementara sampai portal publik dibangun.
- **Option B:** Sama seperti Option A namun menyertakan **QR verification checksum** (memakai library `php-qrcode` yang sudah terpasang) mengarah ke nomor faktur & payload terotentikasi internal.
- **Auditor Recommendation:** Option A (sederhana & siap kirim ke madrasah lewat WA/email staf), karena belum ada endpoint portal publik madrasah di Wave 1.
- **Business Impact:** Menghilangkan pembuatan faktur manual di Excel/Word.
- **Technical Impact:** Blade template + `InvoicePdfService` menggunakan DomPDF dengan hardening `isRemoteEnabled=false, isPhpEnabled=false`.
- **Accounting Impact:** Non-mutating read-only render (`PDF is NOT proof of payment`).
- **Subphase:** `P22.4`
- **Blocking Stage:** `P22.4`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

#### 17. `DEC-P22-010`
- **Subject:** Invoice PDF Draft Watermark, Mass Batch PDF & Reprint Audit Scope
- **Question:** Bolehkan faktur `draft` dicetak (watermark), apakah unduh gabungan per batch dibutuhkan di `P22.4`, dan bagaimana pencatatan audit cetak ulang?
- **Why it matters:** Mempengaruhi validasi HTTP controller PDF, memori server saat cetak massal ratusan madrasah, dan pengendalian dokumen tagihan resmi.
- **Option A:** **Blokir cetak PDF untuk status `draft` & `cancelled` (`HTTP 422`)** — hanya cetak status resmi (`issued`, `partially_paid`, `paid`, `overdue`); sediakan PDF per-faktur + PDF gabungan batch (terbatasi batas wajar halaman/chunking) dan catat setiap cetak di `audit_logs`.
- **Option B:** Izinkan cetak `draft` dengan watermark diagonal besar `DRAFT — BUKAN TAGIHAN RESMI`, tolak `cancelled` (`HTTP 422`), plus PDF batch & audit log.
- **Auditor Recommendation:** Option A — secara tata kelola keuangan, draf yang belum disetujui Checker (`DEC-002`) sebaiknya tidak keluar sebagai PDF.
- **Business Impact:** Mencegah faktur belum sah terkirim ke madrasah.
- **Technical Impact:** Guard status di `InvoicePdfController` & `audit_logs` `INVOICE_PDF_EXPORTED`.
- **Accounting Impact:** Mengamankan keselarasan dokumen tagihan beredar dengan jurnal `ISSUED`.
- **Subphase:** `P22.4`
- **Blocking Stage:** `P22.4`
- **Required Approver:** Product Owner
- **PO Decision:** `PENDING PO APPROVAL`
- **PO Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

### 31.2 Accounting Owner Decision Worksheet *(Keputusan Kebijakan Akuntansi Terpisah)*

#### 18. `DEC-P22-006` *(ACCOUNTING POLICY DECISION)*
- **Subject:** Price Build-Up Accounting Boundary & COA Policy (`4xxx` Revenue vs `21xx` Fund Liability & `SWL_ASAS`)
- **Question:** Bagaimana perlakuan akuntansi resmi untuk tagihan produk/program yang memiliki rincian *Price Build-Up* atau komponen alokasi di Wave 1, serta status akun target `SWL_ASAS -> 2120`?
- **Why it matters:** Langsung menentukan angka Pendapatan ISAK 35 (`4xxx`), saldo Kewajiban Dana (`21xx`), dan keselarasan rekonsiliasi `SubledgerGlReconciliationService` (`1210`) + `FundGlReconciliationService` (`21xx`) + `AllocationPolicyEngine`.
- **Option A — Non-GL Price Build-Up & Revenue `4xxx` on Issuance:** Komponen Price Build-Up hanya validasi metadata komposisi harga (`SUM = tarif`). Seluruh faktur Wave 1 mengakui `Dr 1210 / Cr 4xxx` saat terbit, sedangkan kewajiban alokasi `21xx` dibentuk oleh `AllocationPolicyEngine` setelah Full Settlement Gate (`SWL_ASAS` ditinjau agar tidak terjadi double-posting ke `2120`).
- **Option B — Split Accounting (`4xxx` & `21xx`) Directly in Wave 1:** Faktur memecah kredit langsung antara Pendapatan `4xxx` dan Kewajiban `21xx` saat terbit. *(Tidak boleh diimplementasikan sebelum Accounting Owner menyetujui Accounting Memo & desain rekonsiliasi `1210`/`21xx` tertulis).*
- **Option C — Deferred Split Products to Wave 2 (`P1-04`):** Wave 1 hanya merilis produk bersaldo tunggal sah (`4100/4110/4120/4130`), menunda produk split-accounting ke Wave 2 setelah aturan akuntansinya final.
- **Auditor Recommendation:** Option A atau Option C *(keputusan mutlak berada di tangan Accounting Owner; lihat detail 14-poin analisis di §25)*.
- **Business Impact:** Menentukan produk mana yang dapat langsung ditagihkan pada Wave 1 (`DEC-P22-005`).
- **Technical Impact:** Menentukan apakah `InvoiceService::issue()` tetap single-credit-per-billing-type atau menunggu desain baru di Wave 2.
- **Accounting Impact:** Menentukan pengakuan Pendapatan vs Liabilitas di Laporan Aktivitas & Neraca ISAK 35 serta tie-out tutup periode fiskal.
- **Subphase:** `P22.2`, `P22.3`
- **Blocking Stage:** `P22.2` & produk terdampak pada `P22.3` *(TIDAK memblokir `P22.1`)*
- **Required Approver:** **Accounting Owner**
- **Accounting Owner Decision:** `PENDING ACCOUNTING OWNER APPROVAL`
- **Accounting Memo / Notes:**
- **Approval Evidence:**
- **Approval Date:**

---

## 32. Wave 0 Backlog Preservation

Seluruh backlog non-blocking yang disahkan dalam [`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md) tetap terjaga **tanpa dicampurkan diam-diam ke scope `P22.1`**:

| Backlog ID | Deskripsi | Dampak Langsung ke `P22.1`? | Disposisi |
|---|---|---|---|
| `F-P215C-03` | Evaluasi UX tombol `closeFund` pada `FundMasterPanel.vue:466` | Tidak | Tetap di Backlog Terpisah |
| `F-P215C-04` | Normalisasi fallback `'OPEN'` di `AppSidebar.vue:219` | Tidak | Tetap di Backlog Terpisah |
| `F-P215D-CL-01` | Index P151 query planner exception di tabel scratch kosong | Tidak | Tetap di Backlog Terpisah |
| `F-P215D-CL-02` | Anomali exit code `1` runner SQLite PHPUnit | Tidak | Tetap di Backlog Terpisah *(dapat diaudit terpisah saat baseline test)* |
| `OBS-D04-01` | Observasi backlog sesuai `DEC-P215-05` | Tidak | Tetap di Backlog Terpisah |
| `BL-P215C-API` | Hardening validasi `reason min:10` backend untuk `fund-allocations/cancel`, `fund-commitments/cancel`, `receivable-allocations/reverse` | Tidak | Tetap di Backlog Terpisah *(perhatian untuk endpoint reversal baru Wave 1 agar langsung `min:10`)* |
| **`P0-08`** | Historical July 2026 Book Closing (`closePeriod('2026-07')`) | Tidak | **Tetap `DEFERRED`** |

---

## 33. Risk Register

| Risk ID | Risiko | Severity | Mitigasi dalam Tata Kelola P22.0-R |
|---|---|---|---|
| **`RK-01`** | Salah tanda tangan karena ID `DEC-W1-01`–`09` berbeda makna antara dokumen Planning dan `P22.0` | Tinggi | Ditutup oleh Crosswalk dua arah (§6–§7) & pemulihan ID historis + namespace `DEC-P22-*`. |
| **`RK-02`** | Perubahan kebijakan COA `4xxx` vs `21xx` disahkan tanpa Accounting Owner | Kritis | Dipisahkan ke Worksheet khusus Accounting Owner (`DEC-P22-006`) + §25. |
| **`RK-03`** | Uji migrasi/mutasi implementasi Wave 1 merusak `maarif_keuangan_test` di port `5432` | Kritis | Kebijakan Testing Dikoreksi (§29) — port `5432` dilarang mutlak untuk mutating tests. |
| **`RK-04`** | `P22.1` menyerap pekerjaan katalog/billing (`P22.2`/`P22.3`) atau memaksakan `NPSN` pada sekolah umum | Tinggi | Explicit Out-of-Scope (§28) + pemisahan `NPSN` vs `NSM` (§10). |
| **`RK-05`** | Duplikasi engine penagihan apabila `ProgramBillingBatch` dibuat di luar `InvoiceService` | Tinggi | Perbandingan 3 opsi (§19) dengan syarat wajib 1 `InvoiceService` & 1 `JournalPostingService`. |
| **`RK-06`** | Celah lintas tenant pada `TariffVersion` (`H-01`) & `InvoiceService::updateDraft()` (`H-02`) terbuka saat `P22.2` | Kritis | Ditetapkan sebagai Hard Entry Gate pra-`P22.2`. |

---

## 34. Acceptance Matrix (`R-01`–`R-34`)

| ID | Acceptance Criteria | Result | Evidence |
|---|---|---|---|
| R-01 | Original Wave 1 Planning dibaca | **PASS** | §4 & §5 merujuk baris aktual `L144-493` `WAVE_1_...md` |
| R-02 | P22.0 existing document dibaca | **PASS** | §1, §4, §6, §26 mengaudit seluruh konflik `P22_0_...md` |
| R-03 | Wave 0 Final Sign-Off dibaca | **PASS** | §2, §4, §32 mempertahankan `PHASE_21_FINAL_SIGN_OFF_REPORT.md` |
| R-04 | Original `DEC-W1-01..09` dipertahankan | **PASS** | §5 (`Table A`) & §7.1 |
| R-05 | Seluruh ID collision diidentifikasi | **PASS** | §6 (`Table C`) memetakan semua 10 entri `P22.0` |
| R-06 | Crosswalk lengkap dan dua arah | **PASS** | §7.1 + §7.2 (`Table B`) |
| R-07 | Tidak ada ID lama digunakan untuk keputusan berbeda | **PASS** | Seluruh keputusan baru memakai `DEC-P22-001`..`DEC-P22-010` |
| R-08 | Academic Year active dan closing dipisahkan | **PASS** | §8 (`DEC-W1-01`) vs §9 (`DEC-P22-001`) |
| R-09 | `NPSN`/`NSM` dibahas dengan tepat | **PASS** | §10 memisahkan jenjang Kemenag vs sekolah umum & `0` kolom saat ini |
| R-10 | Single/shared Organization ownership dipertahankan | **PASS** | §11 (`DEC-W1-03`) |
| R-11 | Beneficiary scope tidak hilang | **PASS** | §12 (`DEC-W1-04`) |
| R-12 | Original `DEC-W1-05` tidak dihapus | **PASS** | §5 & §7.1 (`REQUIRES DECOMPOSITION — NOT APPROVED`) |
| R-13 | Product catalog architecture dipisahkan dari accounting policy | **PASS** | §15 (`DEC-P22-004`) vs §17 (`DEC-P22-006`) |
| R-14 | Initial product scope dipisahkan dari accounting policy | **PASS** | §16 (`DEC-P22-005`) |
| R-15 | Accounting Owner approval ditetapkan secara eksplisit | **PASS** | §17, §25, §31.2 (`PENDING ACCOUNTING OWNER APPROVAL`) |
| R-16 | Program mapping menjadi keputusan baru yang unik | **PASS** | §18 (`DEC-P22-007`) + koreksi `H-06` |
| R-17 | Billing batch architecture dibandingkan minimal 3 opsi | **PASS** | §19 (`Option A`, `Option B`, `Option C`) |
| R-18 | Separate table vs separate engine dibedakan | **PASS** | §19 membedakan staging table vs Single Core (`InvoiceService`) |
| R-19 | Original batch cardinality decision dipertahankan | **PASS** | §20 (`DEC-W1-06`) |
| R-20 | Original partial failure decision dipertahankan | **PASS** | §21 (`DEC-W1-07`) |
| R-21 | Original PDF decision dipertahankan | **PASS** | §22 (`DEC-W1-08` + `DEC-P22-010`) |
| R-22 | Original discount policy decision dipertahankan | **PASS** | §23 (`DEC-W1-09` + bukti `discount_amount`) |
| R-23 | Batch reversal menjadi keputusan baru yang unik | **PASS** | §24 (`DEC-P22-009`) |
| R-24 | `P22.1` scope bebas dari `P22.2`/`P22.3`/`P22.4` scope creep | **PASS** | §27 & §28 |
| R-25 | Database testing policy memakai isolated scratch | **PASS** | §29 |
| R-26 | Protected DB port `5432` tetap dilarang untuk mutating tests | **PASS** | §29 |
| R-27 | Blocker matrix konsisten dengan dependency | **PASS** | §30 |
| R-28 | Tidak ada fabricated approval | **PASS** | Seluruh worksheet §31 berstatus `PENDING` |
| R-29 | Wave 0 backlog tetap utuh | **PASS** | §32 (`P0-08 DEFERRED` + 6 item backlog) |
| R-30 | Tidak ada source/test/config/schema/database mutation | **PASS** | `git diff --stat` & `73` migrasi terverifikasi |
| R-31 | Git integrity awal dan akhir terjaga | **PASS** | HEAD & status terverifikasi sebelum & sesudah |
| R-32 | Hanya satu dokumen baru dibuat | **PASS** | Hanya `P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md` |
| R-33 | Final decision worksheet dapat digunakan PO | **PASS** | §31.1 & §31.2 terpisah & bebas ambiguitas |
| R-34 | Dokumen governance correction siap untuk PO review | **PASS** | Seluruh 36 bagian terverifikasi lengkap |

---

## 35. Final Recommendation

**VERDICT P22.0-R:** **`A. READY FOR PO DECISION SIGN-OFF`**  
*(Seluruh ID collision telah diselesaikan, crosswalk konsisten dua arah, arsitektur telah dibandingkan objektif, dan worksheet PO serta Accounting Owner siap disahkan.)*

### Peta Ketergantungan Keputusan (Eksplisit)

```mermaid
flowchart LR
    P22_0R["P22.0-R Reconciled Register"] --> GATE1{"PO Approves: DEC-W1-01..04 + DEC-P22-001..003"}
    GATE1 -->|Written Auth Only| P22_1["P22.1: Master Madrasah & Tahun Ajaran"]
    P22_1 --> GATE2{"PO: DEC-P22-004, 005, 007, DEC-W1-09 | Acct Owner: DEC-P22-006 | Tech: Close H-01 & H-02"}
    GATE2 --> P22_2["P22.2: Katalog Produk, Tarif & Program Mapping"]
    P22_2 --> GATE3{"PO: DEC-P22-008, 009, DEC-W1-06, 07 | Tech: Close H-03..H-05"}
    GATE3 --> P22_3["P22.3: General Program Billing & Reversal"]
    P22_3 --> GATE4{"PO: DEC-W1-08, DEC-P22-010"}
    GATE4 --> P22_4["P22.4: Faktur PDF Madrasah"]
    P22_4 --> P22_5["P22.5: Wave 1 Golden Gate & Isolated PG UAT"]
```

1. **Keputusan yang Memblokir `P22.1` (7 Keputusan PO):** `DEC-W1-01`, `DEC-W1-02`, `DEC-W1-03`, `DEC-W1-04`, `DEC-P22-001`, `DEC-P22-002`, `DEC-P22-003`.
2. **Keputusan yang Hanya Memblokir `P22.2` (plus `P22.3` sebagai hilirnya):** `DEC-P22-004`, `DEC-P22-005`, `DEC-P22-007`, `DEC-W1-09` *(ditambah Accounting Owner `DEC-P22-006` & prasyarat teknis `H-01`/`H-02`)*.
3. **Keputusan yang Hanya Memblokir `P22.3`:** `DEC-P22-008`, `DEC-W1-06`, `DEC-W1-07`, `DEC-P22-009` *(ditambah `H-03`–`H-05`)*.
4. **Keputusan yang Hanya Memblokir `P22.4`:** `DEC-W1-08`, `DEC-P22-010`.
5. **Keputusan yang Membutuhkan Accounting Owner (Bukan PO Sendiri):** **`DEC-P22-006`** (*Price Build-Up Accounting Boundary & COA `4xxx` vs `21xx` / `SWL_ASAS`*).
6. **Keputusan yang Boleh Ditunda Setelah `P22.1` Dimulai:** `DEC-P22-004`–`DEC-P22-010`, `DEC-W1-06`–`DEC-W1-09` (selama `P22.1` mematuhi batas Out-of-Scope §28); serta `P0-08` Juli 2026 & seluruh backlog non-blocking §32 (`DEFERRED`).
7. **Daftar Pekerjaan yang Belum Boleh Dimulai:** `P22.1`, `P22.2`, `P22.3`, `P22.4`, `P22.5`, penutupan `H-01`–`H-05`, serta migrasi database apa pun.

---

## 36. Final Hard Stop

**STATUS `P22.0-R`:** **`READY FOR PO DECISION SIGN-OFF` — STRICT READ-ONLY COMPLETED.**

**FINAL HARD STOP.**  
- Tidak ada implementasi `P22.1`–`P22.5`, migration, perubahan schema, API, UI, test, konfigurasi, maupun operasi mutasi database/Git yang dijalankan.  
- Tidak ada dokumen lama (`WAVE_1_...`, `P22_0_...`, `OPEN_DECISIONS.md`, laporan Phase 21) yang diubah.  
- Prompt implementasi **`P22.1`** baru boleh disusun dan diotorisasi **hanya setelah** Product Owner meninjau `P22.0-R` ini, mengesahkan keputusan pemblokir `P22.1` (`DEC-W1-01`–`04` & `DEC-P22-001`–`003`) pada Worksheet §31.1, menyetujui scope & isolated scratch test policy (§29), dan menerbitkan otorisasi tertulis terpisah untuk `P22.1`.
