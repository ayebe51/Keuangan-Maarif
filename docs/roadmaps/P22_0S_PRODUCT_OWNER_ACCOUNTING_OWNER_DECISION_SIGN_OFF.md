# P22.0-S — PRODUCT OWNER & ACCOUNTING OWNER DECISION SIGN-OFF REGISTER

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif` (`main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309`)  
**Stage:** `P22.0-S` — Formal Product Owner & Accounting Owner Decision Sign-Off  
**Mode:** `STRICT READ-ONLY — GOVERNANCE DOCUMENTATION ONLY`  
**Document Status:** **`B. PARTIALLY SIGNED OFF — DECISIONS REMAIN PENDING`** *(0/18 Owner Decisions Recorded; 18/18 `PENDING — AWAITING EXPLICIT OWNER DECISION`)*  
**Implementation Authorization (`P22.1`):** **`P22.1 IMPLEMENTATION AUTHORIZATION: NOT GRANTED BY THIS DOCUMENT`**  
**Target File:** [`docs/roadmaps/P22_0S_PRODUCT_OWNER_ACCOUNTING_OWNER_DECISION_SIGN_OFF.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0S_PRODUCT_OWNER_ACCOUNTING_OWNER_DECISION_SIGN_OFF.md)

---

## 1. Executive Summary

Dokumen `P22.0-S` ini adalah **Decision Sign-Off Register resmi** untuk mencatat, memverifikasi, dan mengarsipkan persetujuan formal **Product Owner (PO)** atas `17` keputusan produk/scope dan **Accounting Owner (AO)** atas `1` keputusan kebijakan akuntansi (`DEC-P22-006`) menjelang Wave 1 (`P22.1`–`P22.5`).

Fakta kunci verifikasi saat penerbitan register ini:
1. **Seluruh Dokumen Tata Kelola Terverifikasi Lengkap:** [`P22_0R1_FINAL_GOVERNANCE_CONSISTENCY_CORRECTION.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R1_FINAL_GOVERNANCE_CONSISTENCY_CORRECTION.md), [`P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md), [`P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md), [`WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md), [`OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md), [`AGENTS.md`](file:///d:/apss-source/Keuangan%20maarif/AGENTS.md), dan [`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md) telah dibaca langsung tanpa ketidakselarasan angka maupun bukti sumber.
2. **Canonical Count Terverifikasi Tepat:** `9` Original `DEC-W1-*` IDs + `10` New `DEC-P22-*` IDs = `19` identifier records, dengan tepat **`18` actionable approval items** (**`17` Product Owner + `1` Accounting Owner**; parent `DEC-W1-05` berstatus `HISTORICAL PARENT — DECOMPOSED INTO CANONICAL CHILD DECISIONS` dan tidak dihitung ganda).
3. **Bukti Source Code Akuntansi Lengkap (`VERIFIED IN SOURCE`):** Siklus `InvoiceService::issue()`, Direct Payment (`Dr 11xx / Cr 1210`), Unapplied Cash (`Dr 11xx / Cr 2200`), Later Credit Allocation (`Dr 2200 / Cr 1210` zero double Bank debit), Full-Settlement Gate (`AllocationCalculationService`), serta temuan `SWL_ASAS -> 2120` terverifikasi langsung dari source PHP aktual.
4. **Zero Fabricated Approvals:** Hingga saat ini tercatat **`0/18` keputusan disahkan** (`0 APPROVED`, `0 APPROVED WITH CONDITIONS`, `0 DEFERRED BY OWNER`, `0 REJECTED`, `0 NEEDS CLARIFICATION`, `0 NOT VERIFIED`, **`18 PENDING — AWAITING EXPLICIT OWNER DECISION`**). Tidak ada persetujuan fiktif yang disisipkan dari rekomendasi teknis.
5. **Pemisahan Gerbang (`Sign-Off != Implementation Authorization`):** Pengisian `P22.0-S` nantinya mencatat keputusan bisnis/akuntansi dan mengunci scope. Memulai coding **`P22.1`** tetap membutuhkan **Implementation Authorization tertulis terpisah** dari Product Owner (`NOT GRANTED BY THIS DOCUMENT`).

---

## 2. Purpose and Governance Boundaries

- **Peran Agent:** Decision Governance Facilitator & Independent Documentation Auditor — bertugas memverifikasi bukti kode, menyajikan opsi secara objektif, dan mencatat keputusan pemilik kewenangan yang benar-benar diberikan.
- **Batas Kewenangan Mutlak:**
  - Agent **bukan** Product Owner dan **bukan** Accounting Owner.
  - **`RECOMMENDATION ONLY — NOT AN APPROVAL`**: Rekomendasi teknis/arsitektural tidak boleh dipromosikan menjadi keputusan `APPROVED`.
  - **Strict Read-Only:** Nol mutasi kode backend/frontend, nol perubahan test/migration/schema/konfigurasi, nol koneksi/mutasi DB produksi/protected port `5432`/UAT/scratch, nol `git commit`/`push`/`reset`/`checkout`, dan nol pengubahan atas 6 dokumen sumber maupun `PHASE_21_FINAL_SIGN_OFF_REPORT.md`.

---

## 3. Source Document Verification

Seluruh dokumen sumber utama diverifikasi keberadaan dan isinya secara langsung:

| No. | Dokumen Sumber | Lokasi Aktual | Hasil Pembacaan Langsung |
|---:|---|---|---|
| 1 | **`P22.0-R1` Addendum** | [`docs/roadmaps/P22_0R1_FINAL_GOVERNANCE_CONSISTENCY_CORRECTION.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R1_FINAL_GOVERNANCE_CONSISTENCY_CORRECTION.md) | **VERIFIED** (`21` sections, `CORR-01..05`, `17+1=18` count, source accounting matrix, `H-03/04/05` disposition). |
| 2 | **`P22.0-R` Register** | [`docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md) | **VERIFIED** (`36` sections, historical IDs, crosswalk, 3-option billing comparison, PG isolated policy). |
| 3 | **`P22.0` Initial Draft** | [`docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md) | **VERIFIED** (berisi temuan `H-01..05`; konflik ID diselesaikan lewat `P22.0-R` + `P22.0-R1`). |
| 4 | **`Wave 1` Original Plan** | [`docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md) | **VERIFIED** (§17 `DEC-W1-01..09` asli utuh sebagai sumber makna historis). |
| 5 | **`OPEN_DECISIONS.md`** | [`docs/decisions/OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md) | **VERIFIED** (`D1`–`D12`, `CONF-17`, `OBR-ALOK-01..09`, `R14/L3 RINCIAN MAKMUR` exclusion). |
| 6 | **`AGENTS.md`** | [`AGENTS.md`](file:///d:/apss-source/Keuangan%20maarif/AGENTS.md) | **VERIFIED** (Single Accounting Core, Maker-Checker `DEC-002`, BCMath, Git & DB rules). |
| 7 | **Wave 0 Sign-Off** | [`docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md) | **VERIFIED** (`FINAL ACCEPTED`, `P0-08 DEFERRED`, `6` non-blocking carryovers, protected port `5432`, `73` migrations). |

---

## 4. P22.0-R1 Direct Document Review Result

- **Keberadaan File:** `docs/roadmaps/P22_0R1_FINAL_GOVERNANCE_CONSISTENCY_CORRECTION.md` ditemukan dan dibaca utuh (`lines 1-295`).
- **Kesesuaian Substantif:** Konsisten penuh. `P22.0-R1` telah menyelesaikan seluruh koreksi hitungan (`17` PO + `1` AO = `18`), memperbolehkan `DEC-W1-02 = DEFERRED BY OWNER` bersyarat (mengeluarkan NPSN/NSM dari `P22.1`), mengkalibrasi klaim risiko Option B (§7 & §15), menyediakan verifikasi siklus akuntansi aktual dari kode sumber (§8–§10), serta memisahkan disposisi legacy `H-03`/`H-04` vs Program Billing baru (§11–§13).
- **Catatan Pencarian Persetujuan Eksisting:** Penelusuran di seluruh direktori `docs/` di luar roadmap draft menghasilkan **`0` memo atau notulen persetujuan Wave 1** yang sudah ditandatangani PO atau Accounting Owner. Oleh karena itu seluruh `18` item berstatus **`PENDING — AWAITING EXPLICIT OWNER DECISION`**.

---

## 5. Canonical Decision Count Reconciliation

| Kelompok Hitungan | Rincian ID | Jumlah | Status Peran dalam Register Sign-Off |
|---|---|---:|---|
| **Original Historical IDs** | `DEC-W1-01` s.d. `DEC-W1-09` | **9** | `8` masuk Worksheet PO (`01–04`, `06–09`); `1` (`DEC-W1-05`) berstatus `HISTORICAL PARENT — DECOMPOSED` |
| **New P22 IDs** | `DEC-P22-001` s.d. `DEC-P22-010` | **10** | `9` masuk Worksheet PO (`001–005`, `007–010`); `1` (`DEC-P22-006`) masuk Worksheet Accounting Owner |
| **Total Identifier Records** | `9` Original + `10` New | **19** | Jejak sejarah lengkap tanpa penghapusan maupun pemakaian ulang makna ID |
| **Actionable PO Approval Items** | §7 Items `#1`–`#17` | **17** | Membutuhkan pengesahan **Product Owner** |
| **Actionable AO Approval Items** | §8 Item `#18` (`DEC-P22-006`) | **1** | Membutuhkan pengesahan **Accounting Owner ONLY** |
| **Total Actionable Approval Items** | `17` PO + `1` AO | **18** | **Basis tunggal sign-off** (`DEC-W1-05` parent **tidak** dihitung dua kali) |

---

## 6. Authority Matrix

| Pihak Berwenang | Keputusan yang Dimiliki | Yang Dilarang |
|---|---|---|
| **Product Owner (PO)** | `DEC-W1-01`, `DEC-W1-02`, `DEC-W1-03`, `DEC-W1-04`, `DEC-W1-06`, `DEC-W1-07`, `DEC-W1-08`, `DEC-W1-09`, `DEC-P22-001`, `DEC-P22-002`, `DEC-P22-003`, `DEC-P22-004`, `DEC-P22-005`, `DEC-P22-007`, `DEC-P22-008`, `DEC-P22-009`, `DEC-P22-010` (**17 items**), plus otorisasi coding terpisah per subfase | Tidak berwenang mengesahkan perubahan kebijakan akuntansi (`DEC-P22-006`) sepihak tanpa Accounting Owner |
| **Accounting Owner (AO)** | **`DEC-P22-006`** (*Price Build-Up Accounting Boundary & COA Policy `4xxx` vs `21xx` / `SWL_ASAS`*) (**1 item**) | Tidak digantikan oleh PO maupun Technical Reviewer |
| **Technical / Engineering Reviewer** | Menyediakan source evidence, dependency matrix, analisis risiko (`H-01`–`H-06`), feasibility, dan rekomendasi teknis (`RECOMMENDATION ONLY`) | Tidak berwenang menetapkan status `APPROVED`, `DEFERRED BY OWNER`, atau memilih opsi bisnis/akuntansi |

---

## 7. Product Owner Decision Worksheet — 17 Items

> **Status Global Worksheet PO:** `0/17` Terisi (`17 PENDING — AWAITING EXPLICIT OWNER DECISION`). Rekomendasi auditor dicatat terpisah dan **bukan persetujuan**.

---

### Item 1 — `DEC-W1-01`

**Decision Identification**
- **Canonical Decision ID:** `DEC-W1-01`
- **Official Title:** Academic Year Active Policy
- **Historical Parent/Child Reference:** Original Decision `DEC-W1-01`; parent konseptual terkait child `DEC-P22-001` (*Closing Policy*)
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-001`
- **Related Wave/Phase:** `P22.1` (`P1-01`), `P22.3`
- **Source Document & Section:** `WAVE_1_...md` §17, `P22_0R_...md` §8 & §31.1 (#1), `P22_0R1_...md` §4–§6

**Decision Brief**
- **Exact Question Requiring Approval:** Apakah setiap `Organization` hanya boleh memiliki **1 `AcademicYear` aktif (`is_active = true`)** pada satu waktu, atau boleh memiliki **lebih dari 1 tahun ajaran aktif secara paralel** pada masa transisi?
- **Business Context:** Saat pergantian tahun pelajaran (Juni–Juli), penagihan baru untuk TA baru kadang beririsan dengan susulan/pelunasan tahun lama.
- **Existing System Behavior:** `academic_years` (`2026_12_15_100000:L43-56`) memiliki `is_active`; `AcademicYearService::create()` (`L61-67`) menonaktifkan tahun aktif sebelumnya bila tahun baru diset aktif; `PaymentAllocationEngine` tidak memblokir pelunasan berdasarkan `academic_years` (hanya `fiscal_periods`).
- **Available Decision Options:**
  - **Option A:** Maksimal **1 `AcademicYear` aktif** per organisasi sebagai default operasional; tahun lama tetap dapat dipilih eksplisit di filter histori/laporan & tunggakan lama tetap dilunasi normal di Payment Center.
  - **Option B:** Mendukung **multiple active `AcademicYear`** paralel saat masa transisi (mewajibkan indikator tahun ajaran eksplisit pada seluruh dropdown enrollment & billing).
- **Advantages & Disadvantages:** Option A mengurangi salah pilih tahun saat membuat batch rutin; Option B memberi fleksibilitas paralel namun menambah kompleksitas UI & risiko salah tagih ke TA lama.
- **Technical Dependencies:** Endpoint aktivasi/toggle pada `AcademicYearService`.
- **Accounting / Security Implications:** Netral terhadap GL (`FiscalPeriod` tetap otoritatif untuk mutasi akuntansi).

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical & Business Recommendation:** Option A.
- **Source & Supporting Evidence:** `WAVE_1_...md` §17 `DEC-W1-01`, `AcademicYearService.php:61-67`.
- **Residual Risks:** Jika suatu cabang memang menagih dua TA bersamaan secara rutin, operator perlu toggle atau filter eksplisit.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Decision Rationale:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Accepted Scope:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Excluded Scope:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Conditions:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Deferred Work:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Known Risks Accepted by Owner:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Approval Date / Approver Name / Role / Evidence:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 2 — `DEC-W1-02`

**Decision Identification**
- **Canonical Decision ID:** `DEC-W1-02`
- **Official Title:** NPSN/NSM Identifier Policy
- **Historical Parent/Child Reference:** Original Decision `DEC-W1-02` *(disalah-petakan sebagai `DEC-W1-03` pada P22.0 draft)*
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-002`, `DEC-W1-08`
- **Related Wave/Phase:** `P22.1` (`P1-01`), `P22.4`
- **Source Document & Section:** `WAVE_1_...md` §17, `P22_0R_...md` §10 & §31.1 (#3), `P22_0R1_...md` §6 & §16

**Decision Brief**
- **Exact Question Requiring Approval:** Apakah identifier resmi `NPSN` dan `NSM` ditambahkan ke `school_profiles` pada Wave 1 (`P22.1`) dengan aturan format/keunikan/kewajiban tertentu, **atau ditunda (`DEFERRED BY OWNER`)**?
- **Business Context:** `NPSN` (8 digit Kemendikdasmen) dimiliki sekolah umum (`SD/SMP/SMA/SMK`) & madrasah Kemenag (`RA/MI/MTs/MA`), sedangkan `NSM` (12 digit Kemenag) **khusus madrasah Kemenag** dan tidak dimiliki sekolah umum.
- **Existing System Behavior:** `0` kolom/referensi `npsn`/`nsm` di seluruh backend & `feature_gap_audit`; keunikan saat ini pada `counterparties.code`, `briva_customer_id`, `briva_number`, dan `counterparty_aliases`.
- **Available Decision Options:**
  - **Option A (`APPROVED`):** Tambah `npsn` & `nsm` + *partial unique index* per `organization_id`, serta wajib isi sesuai jenjang (`NPSN` semua; `NSM` hanya `RA/MI/MTs/MA`).
  - **Option B (`APPROVED`):** Tambah `npsn` & `nsm` nullable dengan *partial unique index* saat NOT NULL, opsional saat input UI (transisi bertahap).
  - **Option C / Deferral (`APPROVED` Option C atau `DEFERRED BY OWNER`):** Tidak menambahkan kolom/index/UI `npsn`/`nsm` pada `P22.1`; seluruh workflow tetap mengandalkan `code` + BRIVA + aliases (bila `DEFERRED BY PO`, lihat aturan ketat §11 dokumen ini).
- **Advantages & Disadvantages:** Option B menyiapkan skema sejak awal tanpa memblokir lembaga yang datanya belum lengkap; `DEFERRED BY OWNER` membuat `P22.1` bebas migrasi identitas resmi namun menunda ke fase berikut.
- **Technical Dependencies:** Migrasi `school_profiles` + aturan form Master Madrasah + template PDF `P22.4`.
- **Accounting / Security Implications:** Non-GL; berpengaruh pada pencegahan duplikasi lembaga & tampilan PDF faktur.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option B (jika ingin skema siap di `P22.1`) atau `DEFERRED BY OWNER` (jika data NPSN/NSM lapangan belum siap divalidasi).
- **Source & Supporting Evidence:** `SchoolLevel.php`, pencarian `npsn|nsm` (`0` hits), `P22_0R_...md` §10, `P22_0R1_...md` §6.
- **Residual Risks:** Jika didefer, faktur PDF `P22.4` hanya menampilkan `code` internal & BRIVA 15 digit.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Decision Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 3 — `DEC-W1-03`

**Decision Identification**
- **Canonical Decision ID:** `DEC-W1-03`
- **Official Title:** Madrasah Organization Ownership
- **Historical Parent/Child Reference:** Original Decision `DEC-W1-03` *(sempat hilang di P22.0 draft)*
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-002`
- **Related Wave/Phase:** `P22.1` (blocking), `P22.2`–`P22.5` (context)
- **Source Document & Section:** `WAVE_1_...md` §17, `P22_0R_...md` §11 & §31.1 (#4)

**Decision Brief**
- **Exact Question Requiring Approval:** Apakah satu Madrasah selalu dimiliki oleh tepat **1 `Organization` (`BelongsToTenant`)**, ataukah diperlukan mekanisme **shared master lintas `Organization`**?
- **Business Context:** Menentukan batas isolasi tenant untuk tagihan, BRIVA, pembayaran, saldo kredit `2200`, dan audit trail.
- **Existing System Behavior:** `counterparties`, `school_profiles`, `counterparty_aliases`, `receivables`, `payment_receipts` seluruhnya berkolom `organization_id NOT NULL` dengan `BelongsToTenant` & `CrossTenantViolationException`.
- **Available Decision Options:**
  - **Option A:** Strict **Single Organization Ownership** (1 madrasah = 1 `Organization`).
  - **Option B:** Shared master madrasah lintas `Organization`.
- **Advantages & Disadvantages:** Option A selaras total dengan arsitektur multitenant `AGENTS.md` tanpa membongkar relasi BRIVA/ledger; Option B menuntut pemisahan master global vs subledger per tenant.
- **Technical Dependencies:** Tenant scoping di `P22.1`–`P22.4`.
- **Accounting / Security Implications:** Penjaga utama batas isolasi piutang `1210` & kredit `2200` antar organisasi.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `AGENTS.md` §1–2, `Counterparty.php`, `SchoolProfile.php`.
- **Residual Risks:** Jika kelak ada multi-cabang berbagi 1 sekolah yang sama secara hukum, dibutuhkan entri counterparty per organisasi atau re-arsitektur lintas tenant terpisah.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 4 — `DEC-W1-04`

**Decision Identification**
- **Canonical Decision ID:** `DEC-W1-04`
- **Official Title:** Beneficiary Master Scope
- **Historical Parent/Child Reference:** Original Decision `DEC-W1-04` *(sempat hilang di P22.0 draft)*
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-006`, `OBR-ALOK-01..09`
- **Related Wave/Phase:** `P22.1` (Scope Gate), Wave 2 (`P1-05`)
- **Source Document & Section:** `WAVE_1_...md` §17, `07_RECOMMENDED_DEVELOPMENT_ROADMAP.md`, `P22_0R_...md` §12 & §31.1 (#5)

**Decision Brief**
- **Exact Question Requiring Approval:** Apakah **Master Penerima Alokasi (`Beneficiary`: Kamad, FK2MI, FK2MTs, Pengawas, MWC, KKM, Kecamatan)** tetap berada di **Wave 2 (`P1-05`)**, ataukah ditarik masuk ke **`P22.1`** sekarang?
- **Business Context:** Roadmap asal menempatkan Beneficiary Master di Wave 2 (`P1-05`) bersama otomatisasi alokasi/pencairan (`P1-04`).
- **Existing System Behavior:** [`allocation_policy_rules`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_20_100300_create_allocation_policy_engine_tables_for_p206.php) saat ini menyimpan `recipient_code` dan `recipient_name` sebagai string.
- **Available Decision Options:**
  - **Option A:** Tetap di **Wave 2 (`P1-05`)**; `P22.1` hanya fokus pada Master Madrasah & Tahun Ajaran.
  - **Option B:** Tarik Master `Beneficiary` ke `P22.1` sekarang (wajib revisi scope & entry gate `P22.1`).
- **Advantages & Disadvantages:** Option A menjaga `P22.1` ramping & cepat rilis; Option B memperbesar scope migrasi & RBAC di `P22.1`.
- **Technical Dependencies:** Koordinasi dengan `AllocationPolicyEngine` & rekening pencairan penerima.
- **Accounting / Security Implications:** Tidak menyentuh Fund Subledger `21xx` apabila tetap di Wave 2.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `07_RECOMMENDED_DEVELOPMENT_ROADMAP.md`, `WAVE_1_...md` §8.2 & §17.
- **Residual Risks:** Rekap penerima alokasi tetap mengacu `recipient_code`/`name` pada aturan Phase 20 sampai Wave 2 dimulai.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 5 — `DEC-W1-06`

**Decision Identification**
- **Canonical Decision ID:** `DEC-W1-06`
- **Official Title:** One Product per Batch vs Multi-Product Batch
- **Historical Parent/Child Reference:** Original Decision `DEC-W1-06` *(sempat hilang di P22.0 draft)*
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-008`, `DEC-W1-07`
- **Related Wave/Phase:** `P22.3` (`P1-03 Core`)
- **Source Document & Section:** `WAVE_1_...md` §17, `P22_0R_...md` §20 & §31.1 (#13)

**Decision Brief**
- **Exact Question Requiring Approval:** Apakah 1 batch penagihan program massal wajib berisi **1 produk/program saja**, atau boleh berisi **multi-produk berbeda dalam 1 batch** lintas madrasah?
- **Business Context:** Dalam Excel sumber, setiap program (Modul MI, LKS MTs, Naskah Tes, MOPDIK, SAKOMA) dikelola dan direkap per kegiatan/produk dalam sheet terpisah, sementara tagihan khusus 1 madrasah dapat menggabungkan banyak item.
- **Existing System Behavior:** `InvoiceService::createDraft()` mendukung multi-item per faktur satuan; `TuitionBillingBatchService` mendukung 1 `BillingType` per batch (`IURAN_SISWA`).
- **Available Decision Options:**
  - **Option A:** **1 produk/program per batch massal** (faktur multi-produk per madrasah tetap via `InvoiceService` satuan).
  - **Option B:** **Multi-produk dalam 1 batch massal** (menghasilkan 1 faktur berisi N item berbeda untuk setiap madrasah).
- **Advantages & Disadvantages:** Option A menyederhanakan penomoran, deteksi `ALREADY_BILLED`, approval, & laporan batch; Option B lebih fleksibel untuk bundling tapi menambah kompleksitas UI/validasi massal.
- **Technical Dependencies:** Desain tabel/payload `P22.3` (`DEC-P22-008`).
- **Accounting / Security Implications:** Pada Option A maupun B, setiap line item tetap membawa akun target masing-masing via `InvoiceService`.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `WAVE_1_...md` §17 `DEC-W1-06`, `InvoiceService.php`.
- **Residual Risks:** Jika madrasah dipesan 2 produk bersamaan dalam 1 tagihan massal, pada Option A diterbitkan 2 batch terpisah atau via invoice satuan.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 6 — `DEC-W1-07`

**Decision Identification**
- **Canonical Decision ID:** `DEC-W1-07`
- **Official Title:** Partial Failure Semantics
- **Historical Parent/Child Reference:** Original Decision `DEC-W1-07` *(sempat hilang di P22.0 draft)*
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-008`, `DEC-P22-009`
- **Related Wave/Phase:** `P22.3` (`P1-03 Core`)
- **Source Document & Section:** `WAVE_1_...md` §17, `P22_0R_...md` §21 & §31.1 (#14)

**Decision Brief**
- **Exact Question Requiring Approval:** Bagaimana aturan kegagalan parsial (mis. madrasah tidak punya profil jenjang, tanpa tarif aktif, kuantitas 0, atau sudah tertagih periode sama) pada tahap `preview`, `createDraft`, dan `approveAndIssue`?
- **Business Context:** Penagihan ke 130–255 lembaga rawan terganggu bila 1 madrasah belum lengkap datanya, namun secara akuntansi penerbitan GL tidak boleh setengah berhasil.
- **Existing System Behavior:** `TuitionBillingBatchService` menandai `ZERO_STUDENTS` / `ALREADY_BILLED` sebagai `skipped` di `preview` & `createDraft`, lalu mengeksekusi `approveAndIssue()` secara atomic `DB::transaction()`.
- **Available Decision Options:**
  - **Option A:** Pada `preview` & `createDraft`, item 0 / sudah tertagih / bermasalah ditandai eksplisit (`SKIPPED` / `INVALID_WARNING` agar tidak menerbitkan faktur Rp 0), sedangkan **`approveAndIssue` wajib atomic all-or-nothing** untuk item valid.
  - **Option B:** Strict fail-all sejak `createDraft` jika ada 1 baris invalid (operator wajib membetulkan/menghapus baris tersebut dahulu).
  - **Option C:** Izinkan partial commit saat `approveAndIssue` *(tidak disarankan karena status batch ambigu)*.
- **Technical Dependencies:** Kontrak API & schema state item batch `P22.3`.
- **Accounting / Security Implications:** Menjamin tidak ada faktur `ISSUED` bernilai Rp 0 atau batch setengah ter-jurnal ke `1210`.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `TuitionBillingBatchService.php`, `P173TuitionBillingBatchAndBrivaExportTest.php`.
- **Residual Risks:** Operator perlu mengecek daftar item `SKIPPED` pada hasil preview sebelum submit agar tidak terlewat.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 7 — `DEC-W1-08`

**Decision Identification**
- **Canonical Decision ID:** `DEC-W1-08`
- **Official Title:** PDF Delivery Scope
- **Historical Parent/Child Reference:** Original Decision `DEC-W1-08` (Parent bagi child `DEC-P22-010`)
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-010`, `DEC-W1-02`
- **Related Wave/Phase:** `P22.4` (`P1-03 PDF`)
- **Source Document & Section:** `WAVE_1_...md` §10.2 & §17, `P22_0R_...md` §22 & §31.1 (#16)

**Decision Brief**
- **Exact Question Requiring Approval:** Apa standar konten faktur PDF (`QR Verification` ya/tidak, sumber info bank `bank_account_id` + BRIVA 15 digit) dan siapa yang berhak mengunduh (staf internal saja vs portal madrasah)?
- **Business Context:** Staf perlu mengirimkan faktur tagihan resmi LP Ma'arif (bukan kuitansi lunas) ke madrasah melalui WA/email.
- **Existing System Behavior:** `barryvdh/laravel-dompdf` & `chillerlan/php-qrcode` terpasang; `PdfReportExporter.php` & `PayrollSlipPdfService.php` ada; portal madrasah eksternal belum ada.
- **Available Decision Options:**
  - **Option A:** Unduh khusus staf internal berizin (`receivable.view` / `tuition.view`), tampilkan Kop LP Ma'arif, identitas madrasah + BRIVA 15-digit `CONF-17`, rincian item + diskon + sisa tagihan, rekening `bank_account_id`, disclaimer *"BUKAN BUKTI PEMBAYARAN"*, **tanpa QR verification** sampai portal publik dibangun.
  - **Option B:** Sama seperti Option A + sertakan **QR verification checksum** (`php-qrcode`) berisi nomor faktur & checksum terotorisasi.
- **Technical Dependencies:** `P22.1` (`DEC-W1-02` identitas) & `P22.3` (struktur item tagihan).
- **Accounting / Security Implications:** Read-only render; DomPDF wajib `isRemoteEnabled=false, isPhpEnabled=false`, escape Blade `{{ }}`, serta scoping tenant.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `PdfReportExporter.php`, `PayrollSlipPdfService.php`, `OPEN_DECISIONS.md CONF-17`.
- **Residual Risks:** Tanpa QR publik, madrasah mengonfirmasi faktur via nomor invoice & rekening resmi BRI yang tertera.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 8 — `DEC-W1-09`

**Decision Identification**
- **Canonical Decision ID:** `DEC-W1-09`
- **Official Title:** Discount Policy
- **Historical Parent/Child Reference:** Original Decision `DEC-W1-09` *(sempat tertukar makna di P22.0 draft)*
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-004`, `DEC-P22-006`
- **Related Wave/Phase:** `P22.2` (`P1-02`)
- **Source Document & Section:** `WAVE_1_...md` §17, `P22_0R_...md` §23 & §31.1 (#11)

**Decision Brief**
- **Exact Question Requiring Approval:** Apakah kebijakan diskon penagihan di Wave 1 mempertahankan `receivables.discount_amount` nominal per faktur (`>= 0.00`), menambah input `%` UI yang dikonversi ke nominal faktur, ataukah membutuhkan diskon per baris `invoice_items`?
- **Business Context:** Membedakan diskon penagihan faktur ke madrasah dari kasus diskon cetak percetakan 30% (`DOC-04` / `OBR-ALOK-01`) yang merupakan ranah vendor/alokasi.
- **Existing System Behavior:** [`2026_10_01_300000`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_10_01_300000_upgrade_receivables_table_for_phase8.php#L13-L29) & [`InvoiceService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L151-L476) telah menyimpan `discount_amount DECIMAL(18,2)` tingkat faktur dan memotong sisi `Cr Revenue`; `invoice_items` memiliki constraint `amount = quantity * unit_price`.
- **Available Decision Options:**
  - **Option A:** Pertahankan `receivables.discount_amount` nominal `DECIMAL(18,2)` tingkat faktur yang sudah ada (zero perubahan constraint `invoice_items`).
  - **Option B:** Sama seperti Option A + kalkulator input `%` di UI yang mengonversi BCMath ke `discount_amount` nominal sebelum kirim ke backend.
  - **Option C:** Tambah kolom `discount_amount` per baris item di `invoice_items` *(perlu migrasi & ubah constraint PG)*.
- **Technical Dependencies:** `InvoiceService` & `ReceivableController::store`/`update`.
- **Accounting / Security Implications:** Pada Option A/B, net revenue setelah diskon tetap tercatat konsisten saat `InvoiceService::issue()`.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A (atau Option B bila staf membutuhkan input `%` di UI).
- **Source & Supporting Evidence:** `2026_10_01_300000`, `2026_10_01_310000`, `InvoiceService.php:151-162, 471-476`.
- **Residual Risks:** Jika satu faktur multi-produk butuh potongan khusus hanya pada 1 item dan berdampak alokasi terpisah per item, Option C baru diperlukan nanti.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 9 — `DEC-P22-001`

**Decision Identification**
- **Canonical Decision ID:** `DEC-P22-001`
- **Official Title:** Academic Year Closing Policy
- **Historical Parent/Child Reference:** `derived_from DEC-W1-01` *(sebelumnya tercampur pada P22.0 `DEC-W1-01`)*
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-W1-01`
- **Related Wave/Phase:** `P22.1` (`P1-01`), `P22.3`
- **Source Document & Section:** `P22_0R_...md` §9 & §31.1 (#2), `P22_0R1_...md` §4–§6

**Decision Brief**
- **Exact Question Requiring Approval:** Apa konsekuensi dari menutup `AcademicYear` (`is_closed = true`) terhadap pembuatan enrollment baru, batch billing baru, draft batch menggantung, dan pelunasan piutang lama di Payment Center?
- **Business Context:** Tahun Pelajaran (Juli–Juni) berbeda dari `FiscalPeriod` akuntansi bulanan. Menutup Tahun Pelajaran tidak boleh secara keliru memblokir pembayaran tunggakan madrasah.
- **Existing System Behavior:** Kolom `is_closed` **belum ada** pada tabel `academic_years` (`2026_12_15_100000:L43-56`). Pelunasan piutang pada `PaymentAllocationEngine` hanya dikunci oleh `FiscalPeriodService`.
- **Available Decision Options:**
  - **Option A:** Menutup `AcademicYear` (`is_closed = true`) memblokir enrollment baru & batch billing baru untuk TA tersebut (serta menolak close bila masih ada draft batch/enrollment pada TA tsb), namun **tetap mengizinkan pelunasan/cicilan/resolusi piutang lama (`receivables`)** selama `FiscalPeriod` akuntansi terbuka.
  - **Option B:** Menutup `AcademicYear` hanya sebagai label arsip UI tanpa blokir backend.
  - **Option C:** Menutup `AcademicYear` juga memblokir pelunasan seluruh piutang terbitan TA tersebut *(risiko tinggi: tunggakan macet)*.
- **Technical Dependencies:** Migrasi kolom `is_closed` pada `academic_years` di `P22.1` + guard batch di `P22.3`.
- **Accounting / Security Implications:** Menjaga kepatuhan akrual dan mencegah kontaminasi makna antara `AcademicYear` dan `FiscalPeriod`.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `2026_12_15_100000:43-56`, `WAVE_1_...md` §8.1 tabel perbandingan Academic Year vs Fiscal Period.
- **Residual Risks:** Operator wajib menuntaskan/membatalkan seluruh draft batch TA sebelum dapat menutup TA bersangkutan.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 10 — `DEC-P22-002`

**Decision Identification**
- **Canonical Decision ID:** `DEC-P22-002`
- **Official Title:** Atomic Madrasah Master Workflow & Duplicate Protection
- **Historical Parent/Child Reference:** `related_to DEC-W1-02` *(replaces collision alias `P22.0:DEC-W1-02`)*
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-W1-02`, `DEC-W1-03`, `DEC-P22-003`
- **Related Wave/Phase:** `P22.1` (`P1-01`)
- **Source Document & Section:** `P22_0R_...md` §13 & §31.1 (#6)

**Decision Brief**
- **Exact Question Requiring Approval:** Bagaimana workflow pembuatan/pembaruan Madrasah (`Counterparty + SchoolProfile + CounterpartyAlias + BRIVA + NPWP`) serta aturan pencegahan duplikasinya (hard reject vs warning)?
- **Business Context:** Saat ini pendaftaran madrasah butuh 2 langkah di 2 modul, dan `CounterpartyService` hanya mengecek keunikan `code` (nama mirip bisa lolos menjadi record ganda).
- **Existing System Behavior:** `CounterpartyService::create()`, `SchoolProfileService::upsertForCounterparty()`, dan `TuitionImportService::normalizeSchoolKey()` (`L714-725`) berdiri sendiri.
- **Available Decision Options:**
  - **Option A:** Satu form/API orkestrasi atomik `1 transaksi DB`, **hard reject** bentrok identitas eksak (`code`, `briva_customer_id`, `briva_number`, & `npsn`/`nsm` jika disahkan di `DEC-W1-02`), serta **warning konfirmasi** jika `normalized_name` mirip (tidak hard reject nama mirip guna menghindari *false positive* madrasah beda kecamatan), plus kompatibilitas API lama & fitur alias.
  - **Option B:** Pertahankan 2 langkah dengan status profil *incomplete* eksplisit di daftar madrasah.
  - **Option C:** Pertahankan UI lama dengan tambahan warning minimal.
- **Technical Dependencies:** Orkestrasi service di atas `CounterpartyService` + `SchoolProfileService` tanpa memutus `TuitionImportService`.
- **Accounting / Security Implications:** Menjaga 1 `counterparty_id` otoritatif untuk Subledger `1210` & Credit Balance `2200` (tanpa auto-merge record yang sudah memiliki transaksi).

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `CounterpartyService.php`, `SchoolProfileService.php`, `TuitionImportService.php:714-725`.
- **Residual Risks:** Operator perlu meninjau warning kemiripan nama jika mendaftarkan madrasah dengan nama hampir sama di kecamatan berbeda.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 11 — `DEC-P22-003`

**Decision Identification**
- **Canonical Decision ID:** `DEC-P22-003`
- **Official Title:** Master Navigation
- **Historical Parent/Child Reference:** Reclassified from collision alias `P22.0:DEC-W1-04`
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-002`
- **Related Wave/Phase:** `P22.1` (`P1-01`)
- **Source Document & Section:** `P22_0R_...md` §14 & §31.1 (#7)

**Decision Brief**
- **Exact Question Requiring Approval:** Di halaman mana UI kanonik Master Madrasah & Tahun Ajaran ditempatkan (`/master-data` vs `/tuition`) untuk menghilangkan duplikasi form tanpa merusak workflow operasional?
- **Business Context:** Ketika General Program Billing (`P22.3`) hadir di luar `/tuition`, Master Madrasah & Tahun Ajaran menjadi fondasi lintas modul (bukan hanya iuran siswa).
- **Existing System Behavior:** `MasterCounterpartyPanel.vue` berada di `/master-data`, sementara `TuitionMasterAndImportPanel.vue` (memuat Tahun Ajaran, Profil Madrasah+BRIVA+Alias, dan Import Siswa) berada di `/tuition`.
- **Available Decision Options:**
  - **Option A:** Pusat kanonik **Master Madrasah & Tahun Ajaran** ditempatkan di **`/master-data`** (tab khusus madrasah & TA + tab counterparty lain), sedangkan **`/tuition`** fokus pada Import Siswa, Enrollments, & Batch Iuran Siswa + tautan cepat ke `/master-data`.
  - **Option B:** Pusat kanonik tetap di **`/tuition`** (tab pertama), dan tab counterparty `/master-data` menyaring atau me-readonly madrasah.
- **Technical Dependencies:** Vue Router, tab panel `MasterDataView.vue` vs `TuitionView.vue`, & RBAC permission mapping.
- **Accounting / Security Implications:** Netral GL; memastikan guard permission menu konsisten dengan `RbacSeeder`.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `MasterDataView.vue`, `TuitionView.vue`, `TuitionMasterAndImportPanel.vue`.
- **Residual Risks:** Staf yang terbiasa membuka `/tuition` untuk tambah sekolah perlu diarahkan lewat tombol navigasi cepat ke `/master-data`.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 12 — `DEC-P22-004`

**Decision Identification**
- **Canonical Decision ID:** `DEC-P22-004`
- **Official Title:** Product Catalog / Unit / Grade Band / Override Architecture
- **Historical Parent/Child Reference:** `refines DEC-W1-05` *(Aspek Arsitektur Katalog; berasal dari P22.0 `DEC-W1-05A`)*
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-W1-05` (Parent), `DEC-P22-005`, `DEC-P22-006`, `DEC-P22-007`
- **Related Wave/Phase:** `P22.2` (`P1-02`), `P22.3`
- **Source Document & Section:** `P22_0R_...md` §15 & §31.1 (#8)

**Decision Brief**
- **Exact Question Requiring Approval:** Bagaimana arsitektur Katalog Produk, satuan ukur (`unit_of_measure`), *grade-band*, jenjang `RA`, komponen *Price Build-Up* non-GL, serta tarif override per madrasah dibangun di atas `BillingType` & `TariffVersion`?
- **Business Context:** `TariffVersion` eksisting hanya mendukung `school_level` + `affiliation_status` (`IURAN_SISWA` 14 baris) dan tidak membedakan produk LKS/Modul/MOPDIK/Naskah Tes maupun varian kelas I–III vs IV–VI.
- **Existing System Behavior:** `billing_types`, `tariff_versions`, `TariffService`, `invoice_items` (menyimpan snapshot `unit_price`, `quantity`, `amount`). Prerequisite teknis terbuka: **`H-01`** (`TariffVersion.php:8` import & `BelongsToTenant`) dan **`H-02`** (`InvoiceService::updateDraft()` tenant check).
- **Available Decision Options:**
  - **Option A:** Perluas langsung `billing_types` & `tariff_versions` tanpa tabel `catalog_products` terpisah.
  - **Option B:** Buat tabel `catalog_products` terhubung N:1 ke `BillingType` + perluas `tariff_versions` dengan `unit_measure`, `grade_band`, `RA`, opsional `counterparty_id` override + tabel opsional `tariff_components` (price build-up non-GL), sambil tetap memakai `TariffService` (Maker-Checker) & snapshot `invoice_items`.
  - **Option C:** Hibrida bertahap: tambah `unit_measure` & `grade_band` di `tariff_versions` dahulu tanpa tabel `catalog_products`.
- **Technical Dependencies:** Penutupan wajib **`H-01` & `H-02`** sebelum masuk `P22.2`; migrasi skema produk/tarif backward-compatible.
- **Accounting / Security Implications:** Identitas produk terpisah bersih dari klasifikasi COA `BillingType`; pemecahan GL tunduk mutlak pada `DEC-P22-006` (Accounting Owner).

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option B.
- **Source & Supporting Evidence:** `BillingType.php`, `TariffVersion.php`, `TariffService.php`, `02_EXCEL_DERIVED_REQUIREMENTS.md` (`REQ-D02-01..04`).
- **Residual Risks:** Membutuhkan migrasi kompatibel mundur untuk backfill default `grade_band='ALL'` pada 14 tarif `IURAN_SISWA`.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 13 — `DEC-P22-005`

**Decision Identification**
- **Canonical Decision ID:** `DEC-P22-005`
- **Official Title:** Initial Product Scope
- **Historical Parent/Child Reference:** `derived_from DEC-W1-05` *(Aspek Produk Rilis Awal)*
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-W1-05` (Parent), `DEC-P22-004`, `DEC-P22-006`
- **Related Wave/Phase:** `P22.2` (`P1-02`), `P22.3`
- **Source Document & Section:** `P22_0R_...md` §16 & §31.1 (#9)

**Decision Brief**
- **Exact Question Requiring Approval:** Keluarga produk mana saja (Modul MI/MTs, LKS, Naskah Tes, Buku Ramadhan, MOPDIK, Seni PJOK/SAKOMA/Buku Ke-NU-an/SK) yang masuk ke **rilis awal Wave 1 (`P22.2`/`P22.3`)**?
- **Business Context:** Sebagian produk bersifat komersial/single-COA (seperti MOPDIK, Buku Ramadhan/Ke-NU-an, LKS), sementara produk lain mengandung komponen cetak/alokasi atau diskon percetakan 30% (`OBR-ALOK-01`) yang bergantung pada keputusan `DEC-P22-006`.
- **Existing System Behavior:** `BillingTypeSeeder` baru men-seed `IURAN_RUTIN`, `SYAHRIYAH`, `SWL_ASAS`, dan `IURAN_SISWA`.
- **Available Decision Options:**
  - **Option A:** Rilis bertahap aman Wave 1 — prioritaskan produk komersial/single-COA (`MOPDIK`, `Buku Ramadhan`, `Buku Ke-NU-an`, `LKS`), sementara produk beralokasi kompleks (`Modul MI/MTs`, `Naskah Tes`, `Seni PJOK`, `SK`) ikut masuk **hanya jika `DEC-P22-006` telah mengesahkan pola akuntansinya**.
  - **Option B:** Masukkan seluruh keluarga produk yang diusulkan langsung ke katalog awal Wave 1 (tunduk ke pola GL yang dipilih di `DEC-P22-006`).
  - **Option C:** Daftar produk khusus ditentukan eksplisit oleh PO di kolom Notes.
- **Technical Dependencies:** Bergantung pada arsitektur `DEC-P22-004` dan batas akuntansi Accounting Owner `DEC-P22-006`.
- **Accounting / Security Implications:** Menghindari rilis produk bersplit-GL sebelum kebijakan COA final.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `02_EXCEL_DERIVED_REQUIREMENTS.md` (`REQ-D01-03`, `REQ-D02-01..03`), `P22_0R_...md` §16.
- **Residual Risks:** Produk yang ditunggu keputusannya masih dapat ditagih sementara lewat modul eksisting atau setelah batch berikutnya disahkan.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 14 — `DEC-P22-007`

**Decision Identification**
- **Canonical Decision ID:** `DEC-P22-007`
- **Official Title:** Program Mapping to BillingType / Receivable / InvoiceItem / GL Line
- **Historical Parent/Child Reference:** New Decision (`P22.0` legacy collision alias `DEC-W1-06`)
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-004`, `DEC-P22-008`
- **Related Wave/Phase:** `P22.2` (`P1-02`), `P22.3`
- **Source Document & Section:** `P22_0R_...md` §18, §26 (`H-06`), & §31.1 (#10)

**Decision Brief**
- **Exact Question Requiring Approval:** Apakah kolom `program_id` perlu ditambahkan ke `receivables`/`invoice_items` (serta `default_program_id` di `billing_types`/`catalog_products`) dan disalin otomatis ke `journal_lines` saat `InvoiceService::issue()`?
- **Business Context:** `MasterDataSeeder` memiliki `programs` (`PROG-BOS`, `PROG-KURIKULUM`, `PROG-HARLAH`), dan `JournalPostingService::reverse()` (`P21.2`) menjaga dimensi `program_id` bila tercatat di `journal_lines`.
- **Existing System Behavior (`H-06` Verified):** Saat ini **`program_id` BELUM ADA di tabel `receivables`, `invoice_items`, maupun `billing_types`** (`program_id` hanya ada di `funds`, `business_transactions`, & `journal_lines`).
- **Available Decision Options:**
  - **Option A:** Tambah FK `program_id` nullable pada `invoice_items`/`receivables` + `default_program_id` pada `billing_types`/`catalog_products` (dapat dioverride terkontrol saat buat invoice/batch), lalu salin otomatis ke `journal_lines` saat `issue()`.
  - **Option B:** Tambah `program_id` nullable pada `receivables`/`invoice_items` tanpa default di master (diisi manual per transaksi).
  - **Option C:** Tidak menambahkan `program_id` pada domain Receivable di Wave 1.
- **Technical Dependencies:** Migrasi kolom FK nullable terindeks + update DTO `InvoiceService` di `P22.2`/`P22.3`.
- **Accounting / Security Implications:** Memperkaya dimensi pelaporan per program tanpa mengubah aturan debit/kredit.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `Receivable.php`, `2026_10_01_310000_create_invoice_items_table.php`, `JournalLine.php:31`, `JournalPostingService.php:623-773`.
- **Residual Risks:** Faktur historis sebelum `P22.2` tetap memiliki `program_id = NULL` (backward-compatible).

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 15 — `DEC-P22-008`

**Decision Identification**
- **Canonical Decision ID:** `DEC-P22-008`
- **Official Title:** General Billing Architecture
- **Historical Parent/Child Reference:** New Decision (`P22.0` legacy collision alias `DEC-W1-07`)
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-W1-06`, `DEC-W1-07`, `DEC-P22-009`
- **Related Wave/Phase:** `P22.3` (`P1-03 Core`)
- **Source Document & Section:** `P22_0R_...md` §19 & §31.1 (#12), `P22_0R1_...md` §7 & §13

**Decision Brief**
- **Exact Question Requiring Approval:** Arsitektur mana yang dipilih untuk batch penagihan program umum (`P22.3`) dengan tetap menjaga 1 Single Accounting Core & 1 Invoice Engine?
- **Business Context:** `tuition_billing_batch_items` (`2026_12_15_100200:L54,125`) mengunci `enrollment_id NOT NULL`, formula `student_count * unit_tariff`, dan PG immutability triggers (`2026_12_15_100300`), sedangkan `TuitionBillingBatchService::resolveTuitionBillingType()` (`L548`) me-hardcode `IURAN_SISWA`.
- **Existing System Behavior:** `TuitionBillingBatchService` (`P17.1`–`P17.8`) menangani iuran siswa; `InvoiceService` menangani penerbitan faktur & jurnal GL `1210`; teridentifikasi bug **`H-03`** (`school_level` vs `school_level_filter`) & **`H-04`** (tanpa `idempotency_key` di `tuition_billing_batches`).
- **Available Decision Options:**
  - **Option A — Generalize Existing `TuitionBillingBatch`:** Ubah constraint/trigger tabel `tuition_*` & perluas service existing agar menerima non-enrollment orders *(risiko regresi tinggi pada P17)*.
  - **Option B — Separate Batch Staging Tables + Shared Core:** Bangun tabel/service staging batch program tersendiri (`program_billing_batches` + `program_billing_batch_items`), **tetap memanggil 100% `InvoiceService`, Subledger `1210`, `PaymentAllocationEngine`, & `JournalPostingService`** (nol second engine).
  - **Option C — Shared Batch Coordinator + Quantity Source Adapters:** Satu koordinator batch lintas sumber kuantitas (`EnrollmentAdapter`, `ManualOrderAdapter`, `CsvOrderAdapter`) + staging terpisah atau terpadu.
- **Advantages & Disadvantages:** Lihat matriks lengkap §19 `P22.0-R` + kalibrasi risiko §7 `P22.0-R1`: Option B berisiko regresi struktural lebih rendah terhadap constraint/trigger P17, namun tetap wajib melewati full shared-service regression atas `InvoiceService`, `JournalPostingService`, idempotency concurrency, & reversal.
- **Technical Dependencies:** Disposisi `H-03`, `H-04`, `H-05`; tidak otomatis memperbaiki bug legacy Tuition jika memilih Option B (harus diputuskan terpisah).
- **Accounting / Security Implications:** Ketiga opsi wajib mempertahankan 1 `InvoiceService`, 1 `JournalPostingService`, Maker-Checker `DEC-002`, & `pg_advisory_xact_lock` idempotency.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option B (`TECHNICAL RECOMMENDATION — PENDING PRODUCT OWNER APPROVAL`; *Lower structural regression risk — full shared-service regression required*).
- **Source & Supporting Evidence:** `P22_0R_...md` §19, `P22_0R1_...md` §7 & §11–§13, `2026_12_15_100200`, `2026_12_15_100300`.
- **Residual Risks:** Integration risk pada shared services (`InvoiceService`, Payment Center, Period Close) serta keharusan menutup `H-03`/`H-04` legacy secara eksplisit agar tidak terlewat.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 16 — `DEC-P22-009`

**Decision Identification**
- **Canonical Decision ID:** `DEC-P22-009`
- **Official Title:** Batch Cancellation and Reversal
- **Historical Parent/Child Reference:** New Decision (`P22.0` legacy collision alias `DEC-W1-09`)
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-P22-008`, `DEC-W1-07`
- **Related Wave/Phase:** `P22.3` (`P1-03 Core`)
- **Source Document & Section:** `P22_0R_...md` §24 & §31.1 (#15)

**Decision Brief**
- **Exact Question Requiring Approval:** Apakah batch program berstatus `ISSUED` boleh dibatalkan/di-reverse secara atomik di tingkat batch (bila seluruh faktur belum terbayar), ataukah batch `ISSUED` bersifat permanen (*immutable*) dan koreksi dilakukan per faktur?
- **Business Context:** Kesalahan penerbitan massal (salah produk atau periode) bisa terjadi, namun faktur yang sudah terbayar/allocated tidak pernah boleh dibatalkan langsung.
- **Existing System Behavior:** `TuitionBillingBatchService::cancel()` hanya membatalkan `DRAFT`/`PENDING_APPROVAL`; `InvoiceService::cancel()` (`L560-605`) membatalkan satu faktur `ISSUED` yang belum memiliki pembayaran melalui `JournalPostingService::reverse()` + subledger cancellation.
- **Available Decision Options:**
  - **Option A:** Izinkan pembatalan/reversal batch `ISSUED` secara **atomik all-or-nothing** hanya bila `0` faktur di batch punya pembayaran/alokasi/credit aktif, seluruh faktur diproses lewat `InvoiceService::cancel()`, `FiscalPeriod` terbuka, Maker != Checker / berizin `receivable.reverse` + alasan `>= 10` karakter.
  - **Option B:** Batch `ISSUED` **immutable**; pembatalan dilakukan satu per satu pada faktur terkait via UI/API `InvoiceService::cancel()` yang sudah ada.
- **Technical Dependencies:** `InvoiceService::cancel()`, batch lock order, & endpoint cancel `P22.3`.
- **Accounting / Security Implications:** Tidak ada partial batch cancellation; dilarang direct GL reversal; periode fiskal tertutup memblokir reversal secara aman.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option B untuk kesederhanaan awal (atau Option A bila frekuensi salah batch tinggi).
- **Source & Supporting Evidence:** `InvoiceService.php:560-605`, `P22_0R_...md` §24.
- **Residual Risks:** Pada Option B, jika 50 faktur terlanjur terbit keliru tanpa ada yang bayar, staf perlu membatalkan per faktur (atau menunggu fitur bulk-cancel).

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

### Item 17 — `DEC-P22-010`

**Decision Identification**
- **Canonical Decision ID:** `DEC-P22-010`
- **Official Title:** PDF Draft / Batch / Reprint Scope
- **Historical Parent/Child Reference:** `derived_from DEC-W1-08`
- **Decision Authority:** Product Owner
- **Related Decisions:** `DEC-W1-08`
- **Related Wave/Phase:** `P22.4` (`P1-03 PDF`)
- **Source Document & Section:** `P22_0R_...md` §22 & §31.1 (#17)

**Decision Brief**
- **Exact Question Requiring Approval:** Apakah faktur `draft` boleh dicetak dengan watermark `DRAFT` atau diblokir (`HTTP 422`), apakah unduhan PDF gabungan per batch masuk `P22.4`, dan bagaimana pencatatan audit cetak ulang?
- **Business Context:** Mencegah dokumen tagihan tidak resmi beredar sebelum disetujui Checker (`DEC-002`), sekaligus memudahkan cetak massal per batch.
- **Existing System Behavior:** Pola single + multi-page batch PDF tersedia di `PayrollSlipPdfService.php`; `AuditService::log` mencatat ekspor dokumen.
- **Available Decision Options:**
  - **Option A:** **Blokir cetak PDF `draft` & `cancelled` (`HTTP 422`)**; hanya izinkan `issued`/`partially_paid`/`paid`/`overdue`; sediakan single invoice PDF + batch merged PDF (dengan chunking/batas aman memori) + `audit_logs` setiap cetak/reprint.
  - **Option B:** Izinkan cetak `draft` dengan watermark besar `DRAFT — BUKAN TAGIHAN RESMI`, tetap blokir `cancelled` (`HTTP 422`), plus batch PDF & audit log.
- **Technical Dependencies:** Endpoint `InvoicePdfController` & izin `receivable.view` / `report.export`.
- **Accounting / Security Implications:** Menjamin hanya tagihan yang sudah memiliki jurnal `1210` resmi (pada Option A) yang beredar sebagai faktur tagihan.

**Recommendation (`RECOMMENDATION ONLY — NOT AN APPROVAL`)**
- **Technical Recommendation:** Option A.
- **Source & Supporting Evidence:** `P22_0R_...md` §22 & §31.1 (#17), `PayrollSlipPdfService.php`.
- **Residual Risks:** Untuk batch 200+ madrasah, unduhan PDF gabungan perlu chunking atau paginasi batch agar tidak melebihi batas waktu HTTP.

**Owner Decision**
- **Selected Option:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`
- **Status:** `PENDING — AWAITING EXPLICIT OWNER DECISION`
- **Explicit Decision Statement / Rationale / Accepted Scope / Excluded Scope / Conditions / Deferred Work / Risks / Approval Metadata:** `[PENDING — TO BE COMPLETED BY PRODUCT OWNER]`

---

## 8. Accounting Owner Decision Worksheet — 1 Item

> **Wewenang Eksklusif:** **`ACCOUNTING OWNER ONLY`**. Keputusan **`DEC-P22-006`** ini **bukan** kewenangan Product Owner maupun Technical Reviewer.

### Item 18 — `DEC-P22-006` (`ACCOUNTING POLICY DECISION`)

**Decision Identification**
- **Canonical Decision ID:** `DEC-P22-006`
- **Official Title:** Price Build-Up Accounting Boundary & COA Policy (`4xxx` Revenue vs `21xx` Fund Liability & `SWL_ASAS`)
- **Historical Parent/Child Reference:** `derived_from DEC-W1-05` *(Aspek Kebijakan Akuntansi; berasal dari P22.0 `DEC-W1-05B`)*
- **Decision Authority:** **Accounting Owner (`ACCOUNTING OWNER ONLY`)**
- **Related Decisions:** `DEC-P22-004`, `DEC-P22-005`, `DEC-W1-05`
- **Related Wave/Phase:** `P22.2`, `P22.3` *(TIDAK memblokir `P22.1`)*
- **Source Document & Section:** `P22_0R_...md` §17, §25, §31.2 (#18); `P22_0R1_...md` §8–§10

#### 8.1 Required Evidence Brief (12 Poin Terverifikasi dari Source Code)

1. **Existing Issuance Journal:** [`InvoiceService::issue()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L426-L520) mengonstruksi jurnal `Dr Receivable (1210)` senilai `original_amount` dan `Cr BillingType.target_account_id` (dikelompokkan per akun, dikurangi `discount_amount`), lalu memposting via `JournalPostingService::createDraft()` + `post()` (`JournalPostingService.php:L96-152`) dengan linkage `journal_entry_sources.source_type = 'receivable'` dan pencatatan subledger via `ReceivableSubledgerService::recordInvoiceIssuance()`.
2. **Direct Identified Receipt:** Saat registrasi melalui [`PaymentReceiptService::registerFromBankTransaction()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentReceiptService.php#L38-L127) atau [`registerManual()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentReceiptService.php#L128-L250), **tidak ada jurnal GL** yang dibentuk. Pembentukan jurnal terjadi saat alokasi melalui [`PaymentAllocationEngine::allocate()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php#L255-L354) (Condition A, `!$isUnappliedCashSource`): **`Dr Bank/Kas (1110/1120/1130/1140)` / `Cr Piutang (1210)`** (`entry_type = 'payment'`, `source_type = 'receivable_allocation'`). Transfer bank belum tertaut mutasi diparkir `requires_review` (`PaymentReceiptService.php:L210-227`) dengan **0 jurnal**.
3. **Unapplied Cash Receipt:** Terjadi melalui dua jalur terverifikasi:
   - *Jalur 1:* [`UnappliedCashHandler::createDraft()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Accounting/Services/UnappliedCashHandler.php#L101-L175) pada `BusinessTransaction` bertipe `UNAPPLIED_CASH` / target `2200` menghasilkan **`Dr Bank (11xx) / Cr Unapplied Cash (2200)`**.
   - *Jalur 2:* [`UnappliedPaymentResolutionService::resolve(..., parkAsCredit: true)`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/UnappliedPaymentResolutionService.php#L139-L163) memanggil [`CreditBalanceService::recordFromUnappliedReceipt()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/CreditBalanceService.php#L278-L375): jika belum masuk GL `2200` (Condition A), memposting **`Dr Bank (11xx) / Cr Unapplied Cash (2200)`** (`entry_type = 'receipt'`, `source_type = 'credit_balance'`); jika sudah masuk GL `2200` (Condition B), **zero second Bank debit** dan menautkan `source_journal_entry_id` yang ada.
4. **Later Credit Allocation to Receivable:** Terjadi melalui [`CreditBalanceService::applyToInvoice()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/CreditBalanceService.php#L605-L700) atau [`PaymentAllocationEngine::allocate()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php#L224-L254) (Condition B). Keduanya memposting **`Dr Unapplied Cash (2200) / Cr Piutang Madrasah (1210)`** (`entry_type = 'adjustment'`, `source_type = 'credit_application'` atau `'receivable_allocation'`) dengan **ZERO Bank Debit**, dikawal oleh [`UnappliedCashGlVerifier`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/UnappliedCashGlVerifier.php).
5. **Full Settlement Behavior:** Ketika `invoice.outstanding_amount` mencapai `0.00` (`InvoiceStatus::PAID`), `PaymentAllocationEngine::allocate()` (`L419-422`), `allocateMulti()`, `recordAutomatedAllocation()` (`L1143`), dan `CreditBalanceService::applyToInvoice()` (`L738-742`) memanggil [`AllocationCalculationService::releaseGatesForPaidReceivable()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Services/AllocationCalculationService.php#L193-L225).
6. **Allocation Entitlement Lifecycle:** `releaseGatesForPaidReceivable()` mengubah `allocation_entitlements.settlement_gate_status` dari `waiting_settlement` menjadi `eligible` **tanpa memposting jurnal GL secara langsung**. Realisasi & pembebanan ke kas/kewajiban dana terjadi downstream melalui alur Fund (Phase 9).
7. **Revenue `4xxx` Mapping:** [`CoaSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/CoaSeeder.php#L300-L370) menyediakan `4100` (*Pendapatan Iuran & Sertifikasi*), `4110` (*Administrasi & SK*), `4120` (*Pengadaan Barang - Batik & Buku*), `4130` (*Kegiatan & MOPDIK*), `4200` (*Jasa Giro*), `4300` (*Lain-lain*). `BillingTypeSeeder` memetakan `IURAN_RUTIN`, `SYAHRIYAH`, `IURAN_SISWA` -> `4100`.
8. **Fund Liability `21xx` Mapping:** [`CoaSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/CoaSeeder.php#L163-L218) menyediakan `2110` (*Alokasi Ops Modul*), `2120` (*Alokasi ASAS*), `2130` (*PAT, UM & Ujian*), `2140` (*LKS, Buku & Pengadaan*), `2150` (*SK & Ops Khusus*). `AGENTS.md` §1 mengunci `21xx` sebagai akun kontrol eksklusif Fund Subledger (`FundGlReconciliationService`).
9. **`SWL_ASAS -> 2120`:** Terverifikasi langsung di [`BillingTypeSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/BillingTypeSeeder.php#L58-L68): `SWL_ASAS` memetakan `target_account_id => $accAsas->id` (`2120`), bukan `4100`.
10. **Double-Posting / Double-Recognition Risk:** Apabila produk baru atau `SWL_ASAS` mengkredit `2120` saat penerbitan faktur (`Dr 1210 / Cr 2120`), dan kemudian `AllocationPolicyEngine` juga mengakui atau merealisasikan hak alokasi `21xx` dari transaksi yang sama tanpa koordinasi eksplisit dengan `Fund` / `FundGlReconciliationService`, timbul risiko selisih tutup periode (`FiscalPeriodService::closePeriod()`) atau pengakuan liabilitas ganda.
11. **Reversal & Correction Behavior:** [`InvoiceService::cancel()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L560-L605) & [`PaymentAllocationEngine::reverse()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php#L1234-L1285) membalik jurnal lewat [`JournalPostingService::reverse()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Accounting/Services/JournalPostingService.php#L538), mencatat subledger reversal, memanggil `relockGatesForUnpaidReceivable()`, dan mengembalikan unused credit (`reverseUnusedCredit` / `reverseApplication`).
12. **Fund / Receivable / GL Reconciliation:** Penutupan `FiscalPeriod` (`FiscalPeriodService::closePeriod()`) menjalankan gate rekonsiliasi `SubledgerGlReconciliationService` (`1210`) dan `FundGlReconciliationService` (`21xx`). Kedua kontrol ini harus tetap berselisih `0.00`.

#### 8.2 Separate Accounting Events Summary (`Direct` vs `Unapplied` vs `Later Allocation`)

| Kejadian Keuangan (Terpisah Mutlak) | Jurnal GL Aktual (`JournalPostingService`) | Efek Piutang `1210` | Efek Saldo `2200` | Efek Bank `11xx` |
|---|---|---|---|---|
| **A. Direct Identified Payment** (`allocate()` Condition A) | `Dr Bank/Kas (11xx)` / `Cr Piutang (1210)` *(+ `Cr 2200` jika overpayment)* | Berkurang `allocatedAmount` | Bertambah hanya sebesar `overpaymentAmount` | Bertambah 1x sebesar total kas masuk |
| **B. Unapplied Cash Receipt** (`UnappliedCashHandler` / `recordFromUnappliedReceipt()` Condition A) | `Dr Bank/Kas (11xx)` / `Cr Unapplied Cash (2200)` | Tidak berubah (belum lunas, gate tetap terkunci) | Bertambah `amount` (`CounterpartyCreditBalance`) | Bertambah 1x sebesar dana masuk |
| **C. Later Credit Allocation** (`applyToInvoice()` / `allocate()` Condition B) | `Dr Unapplied Cash (2200)` / `Cr Piutang (1210)` | Berkurang `amount` (dan buka gate bila `PAID`) | Berkurang `amount` | **ZERO Bank Debit** *(terkunci `UnappliedCashGlVerifier`)* |

#### 8.3 Perbandingan Opsi `DEC-P22-006` (Sesuai `P22.0-R` §17 & `P22.0-R1` §10)

| Evaluation Area | Option A — Non-GL Price Build-Up & Revenue `4xxx` on Issuance | Option B — Split Accounting (`4xxx` & `21xx`) Directly in Wave 1 | Option C — Deferred Split Products to Wave 2 (`P1-04`) |
|---|---|---|---|
| **Revenue recognition** | Seluruh faktur Wave 1 mengakui pendapatan penuh `4xxx` saat `ISSUED` (`Dr 1210 / Cr 4xxx`) | Hanya porsi PC diakui sebagai Pendapatan `4xxx` | Hanya produk single-COA (`4100/4110/4120/4130`) yang terbit di Wave 1 |
| **Fund liability recognition** | Kewajiban penerima alokasi `21xx` tidak diakui saat `ISSUED`; dibentuk terpusat di `AllocationPolicyEngine` setelah Full Settlement (dengan review atas `SWL_ASAS -> 2120`) | Sebagian kredit saat `ISSUED` (atau saat `PAID`) langsung memecah ke liabilitas `21xx` | Produk yang membutuhkan split `4xxx`/`21xx` ditahan hingga desain Wave 2 (`P1-04`) |
| **Price Build-Up treatment** | Non-GL metadata & validasi `SUM(komponen) = tarif` | Menentukan proporsi split `Cr 4xxx` vs `Cr 21xx` di jurnal faktur | Non-GL untuk produk single-COA Wave 1; split ditunda |
| **Journal impact** | Memakai `InvoiceService::issue()` existing (`1` akun target per `BillingType`) | Memerlukan perubahan skema split `InvoiceService::issue()` & Accounting Memo | Zero perubahan inti `InvoiceService::issue()` pada Wave 1 |
| **AllocationPolicyEngine impact** | Tidak ada double-crediting ke `21xx` sepanjang `BillingType` menggunakan `4xxx` | Wajib rekonsiliasi ketat agar `21xx` tidak terduplikasi antara invoice & `AllocationPolicyEngine` | Tidak ada konflik pada Wave 1; dikerjakan utuh di Wave 2 (`P1-04`) |
| **Full-settlement impact** | `AllocationCalculationService::releaseGatesForPaidReceivable()` melepas entitlement saat `PAID` | Membutuhkan kebijakan baru apakah porsi `21xx` menunggu lunas (*titipan terutang*) atau langsung | Tetap mengikuti P21.3 Full-Settlement Gate untuk policy yang sudah ada |
| **Reconciliation requirement** | Review status `SWL_ASAS -> 2120` di `BillingTypeSeeder` terhadap `FundGlReconciliationService` | Wajib desain baru rekonsiliasi `1210` + `21xx` + Accounting Memo resmi | Rekonsiliasi eksisting `1210` & `21xx` tetap bersih tanpa varian baru di Wave 1 |
| **Reversal behavior** | Memakai `JournalPostingService::reverse()` standar | Memerlukan pembalikan proporsional split `4xxx`/`21xx` + entitlement | Memakai `JournalPostingService::reverse()` standar |
| **Historical compatibility** | Tinggi — sejalan dengan ISAK 35 & `InvoiceService` | Rendah-Sedang — membutuhkan migrasi/policy baru | Tinggi — paling konservatif terhadap data historis |
| **Implementation wave** | Wave 1 (`P22.2`–`P22.3`) | Tertunda sampai Accounting Memo & desain rekonsiliasi disahkan | Single-COA di Wave 1; Split-COA di Wave 2 (`P1-04`) |

#### 8.4 Accounting Owner Decision Capture

- **Selected Option:** `[PENDING — TO BE COMPLETED BY ACCOUNTING OWNER]`
- **Status:** **`PENDING — AWAITING ACCOUNTING OWNER DECISION`**
- **Explicit Accounting Policy Statement:** `[PENDING — TO BE COMPLETED BY ACCOUNTING OWNER]`
- **Rationale:** `[PENDING — TO BE COMPLETED BY ACCOUNTING OWNER]`
- **COA / Account Mapping Approval (Termasuk Ketetapan `SWL_ASAS -> 2120`):** `[PENDING — TO BE COMPLETED BY ACCOUNTING OWNER]`
- **Recognition Timing & Allocation Condition:** `[PENDING — TO BE COMPLETED BY ACCOUNTING OWNER]`
- **Full-Settlement Rule / Reversal & Reconciliation Requirements:** `[PENDING — TO BE COMPLETED BY ACCOUNTING OWNER]`
- **Exceptions / Deferred Policy Items / Effective Scope:** `[PENDING — TO BE COMPLETED BY ACCOUNTING OWNER]`
- **Approval Date / Accounting Owner Name & Role / Evidence Reference:** `[PENDING — TO BE COMPLETED BY ACCOUNTING OWNER]`

---

## 9. Accounting Source Evidence Summary

Ringkasan jalur terverifikasi yang dipastikan aman untuk bahan pertimbangan Accounting Owner:
- **`PaymentReceiptService` -> `PaymentAllocationEngine` -> `JournalPostingService`:** Tidak ada duplikasi debit Bank ketika uang berasal dari `2200` (`UnappliedCashGlVerifier` memeriksa baris jurnal `2200` aktual sebelum menyusun `JournalEntry`).
- **`SWL_ASAS -> 2120` (`BillingTypeSeeder.php:L58-68`):** Satu-satunya `BillingType` bawaan yang menunjuk akun `21xx` alih-alih `4xxx`. Merupakan **open accounting finding** untuk diputuskan Accounting Owner pada `DEC-P22-006` apakah tetap menggunakan `2120` (dengan penjagaan `FundGlReconciliationService`) atau dialihkan ke `4xxx` + `AllocationPolicyEngine`.

---

## 10. `DEC-W1-05` Historical Parent Treatment

- **Canonical ID:** `DEC-W1-05`
- **Official Status:** **`HISTORICAL PARENT — DECOMPOSED INTO CANONICAL CHILD DECISIONS`**
- **Penjelasan Tata Kelola:** `DEC-W1-05` pada dokumen `WAVE_1_...md` §17 menggabungkan tiga persoalan berbeda (struktur katalog, produk rilis awal, dan batas akuntansi Price Build-Up COA `4xxx`/`21xx`). Sesuai `P22.0-R` §6–§7 & `P22.0-R1` §5, tidak ada persetujuan terpisah yang diminta untuk `DEC-W1-05`; persetujuan diberikan melalui **3 keputusan turunannya**:
  1. `DEC-P22-004` (`refines DEC-W1-05`) -> Katalog Produk, Unit, Grade-Band & Override (PO Item #12).
  2. `DEC-P22-005` (`derived_from DEC-W1-05`) -> Initial Product Release Scope (PO Item #13).
  3. `DEC-P22-006` (`derived_from DEC-W1-05`) -> Price Build-Up Accounting Boundary & COA Policy (AO Item #18).

---

## 11. `DEC-W1-02` Conditional Deferral Treatment

Product Owner wajib memilih pada `DEC-W1-02` antara **`APPROVED`** atau **`DEFERRED BY OWNER`** (`PENDING` saat ini):
- **Jika `DEFERRED BY OWNER` dipilih:**
  1. Seluruh penambahan kolom `npsn`/`nsm` di `school_profiles` **dikeluarkan** dari `P22.1`.
  2. *Partial unique index* / constraint `npsn`/`nsm` **tidak dibuat**.
  3. Form input & validasi `NPSN`/`NSM` di UI **tidak diwajibkan**.
  4. Workflow onboarding & import tetap mengandalkan `counterparties.code`, `briva_customer_id`, `briva_number`, dan `counterparty_aliases` — tanpa mengasumsikan `NPSN`/`NSM` tersedia.
  5. Status tercatat resmi **`DEFERRED BY OWNER`** (**bukan `APPROVED`**).
  6. Dapat dibuka kembali sebelum/pada saat persiapan `P22.4` atau fase lanjutan dengan otorisasi migrasi tersendiri.
- **Jika `APPROVED` (Option A atau Option B) dipilih:** Spesifikasi format, sifat `nullable`, scope *partial unique index*, dan pengecualian jenjang non-Kemenag (`SD/SMP/SMA/SMK`) dicatat persis sesuai ketetapan PO.

---

## 12. Consolidated Decision Register — 18 Items

| No. | Decision ID | Authority | Selected Option | Status | Rationale Reference | Accepted Scope | Excluded Scope | Conditions | Approver | Approval Date |
|---:|---|---|---|---|---|---|---|---|---|---|
| 1 | `DEC-W1-01` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 2 | `DEC-W1-02` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 3 | `DEC-W1-03` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 4 | `DEC-W1-04` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 5 | `DEC-W1-06` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 6 | `DEC-W1-07` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 7 | `DEC-W1-08` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 8 | `DEC-W1-09` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 9 | `DEC-P22-001` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 10 | `DEC-P22-002` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 11 | `DEC-P22-003` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 12 | `DEC-P22-004` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 13 | `DEC-P22-005` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 14 | `DEC-P22-007` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 15 | `DEC-P22-008` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 16 | `DEC-P22-009` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 17 | `DEC-P22-010` | PO | `[PENDING]` | `PENDING` | `[PENDING PO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |
| 18 | `DEC-P22-006` | **AO Only** | `[PENDING]` | `PENDING` | `[PENDING AO]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` | `[PENDING]` |

*(Catatan: `DEC-W1-05` tidak masuk sebagai baris #19 karena berstatus `HISTORICAL PARENT — DECOMPOSED` ke baris #12 `DEC-P22-004`, #13 `DEC-P22-005`, dan #18 `DEC-P22-006`.)*

---

## 13. Decision Approval Evidence Register

| Decision ID | Authority | Approval Evidence Status | Source Reference Checked | Technical Recommendation *(Not Approval)* |
|---|---|---|---|---|
| `DEC-W1-01`..`04`, `06`..`09` & `DEC-P22-001`..`005`, `007`..`010` (`17` items) | Product Owner | `PENDING — AWAITING EXPLICIT OWNER DECISION` *(0 signed memos/minutes found in `docs/`)* | `docs/decisions/`, `docs/roadmaps/`, `docs/phase_21/` | Lihat §7 per item (`RECOMMENDATION ONLY`) |
| `DEC-P22-006` (`1` item) | **Accounting Owner** | `PENDING — AWAITING ACCOUNTING OWNER DECISION` *(0 signed accounting memos found in `docs/`)* | `docs/decisions/OPEN_DECISIONS.md`, `BillingTypeSeeder.php`, `InvoiceService.php` | Opsi A atau C (`RECOMMENDATION ONLY`) |

---

## 14. `P22.1` Scope Freeze Matrix

| Keputusan Terkait | Status Saat Ini | Syarat untuk `P22.1` Scope | Batas Arsitektur Wajib |
|---|---|---|---|
| `DEC-W1-01` | `PENDING` | Wajib `APPROVED` | `AcademicYear` berbeda dari `FiscalPeriod` |
| `DEC-W1-02` | `PENDING` | `APPROVED` atau `DEFERRED BY OWNER` | Jika `DEFERRED`: zero `npsn`/`nsm` di skema/UI `P22.1` |
| `DEC-W1-03` | `PENDING` | Wajib `APPROVED` | `BelongsToTenant` single `Organization` boundary |
| `DEC-W1-04` | `PENDING` | Wajib `APPROVED` | Beneficiary tetap di Wave 2 kecuali revisi scope formal |
| `DEC-P22-001` | `PENDING` | Wajib `APPROVED` | Menutup `AcademicYear` tidak memblokir pelunasan piutang pada `FiscalPeriod` terbuka |
| `DEC-P22-002` | `PENDING` | Wajib `APPROVED` | Reuse `Counterparty`, `SchoolProfile`, `CounterpartyAlias`; no auto-merge |
| `DEC-P22-003` | `PENDING` | Wajib `APPROVED` | Single source of truth UI tanpa duplikasi CRUD |

---

## 15. `P22.2` Scope Freeze Matrix

| Keputusan / Prasyarat | Pemegang Kewenangan | Status Saat Ini | Batas Scope Wajib |
|---|---|---|---|
| `DEC-P22-004` (Katalog/Unit/Grade-Band) | PO | `PENDING` | Reuse `TariffService` & snapshot `invoice_items` |
| `DEC-P22-005` (Initial Product Scope) | PO | `PENDING` | Mengikuti batas produk yang disetujui di `DEC-P22-006` |
| **`DEC-P22-006` (Accounting Boundary)** | **Accounting Owner** | **`PENDING`** | **Hard blocker `P22.2` — pengesahan PO saja TIDAK cukup** |
| `DEC-P22-007` (`Program` mapping) | PO | `PENDING` | Tambah `program_id` nullable terindeks bila disetujui (`H-06`) |
| `DEC-W1-09` (Discount policy) | PO | `PENDING` | Pertahankan `discount_amount` & Maker-Checker |
| `H-01` & `H-02` Disposition | Tech Prerequisite | **OPEN** | Wajib ditutup sebelum/di awal `P22.2` (`TariffVersion.php:8` & `InvoiceService::updateDraft()`) |

---

## 16. `P22.3` Scope Freeze Matrix

| Keputusan / Prasyarat | Pemegang Kewenangan | Status Saat Ini | Invariant Arsitektur Wajib |
|---|---|---|---|
| `DEC-P22-008` (General Billing Architecture) | PO | `PENDING` | **1 Accounting Core, 1 `InvoiceService`, 1 `Receivable` Subledger `1210`, 1 `PaymentAllocationEngine`, 1 `JournalPostingService`** — nol second engine meski memakai staging table terpisah |
| `DEC-W1-06` (Batch Cardinality) | PO | `PENDING` | Konsisten dengan UI preview & double-billing check |
| `DEC-W1-07` (Partial Failure Semantics) | PO | `PENDING` | `approveAndIssue` wajib atomic all-or-nothing |
| `DEC-P22-009` (Batch Reversal `ISSUED`) | PO | `PENDING` | Hanya via `InvoiceService::cancel()` -> `JournalPostingService::reverse()` |
| `H-03`, `H-04`, `H-05` Disposition | Tech Prerequisite | **OPEN** | Jalur legacy Tuition (`H-03`, `H-04`) diputuskan eksplisit (tidak dianggap selesai hanya karena tabel baru dibuat) |

---

## 17. `P22.4` Scope Freeze Matrix

| Keputusan Terkait | Pemegang Kewenangan | Status Saat Ini | Invariant Keamanan & Audit |
|---|---|---|---|
| `DEC-W1-08` (PDF Delivery/QR/Rekening/Akses) | PO | `PENDING` | PDF Tagihan **bukan** bukti bayar; akses internal terotorisasi; rekening `bank_account_id` + BRIVA `CONF-17` |
| `DEC-P22-010` (Draft/Batch/Reprint) | PO | `PENDING` | DomPDF `isRemoteEnabled=false, isPhpEnabled=false`, escape Blade, tenant check, & `audit_logs` |

---

## 18. `H-01` to `H-05` (+ `H-06`) Dependency Disposition

| Finding | File Aktual Terverifikasi | Dampak Wave 1 | Disposisi Pra-Implementasi |
|---|---|---|---|
| **`H-01`** | [`TariffVersion.php:8`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Models/TariffVersion.php#L8) (`App\Models\Organization` non-eksisten, tanpa `BelongsToTenant`; catatan: `Receivable.php:9` & `InvoiceItem.php:5` sudah impor class benar namun tanpa `BelongsToTenant`) | Risiko class error & tenant leak pada tarif | Wajib ditutup di Entry Gate **`P22.2`** (`OPEN`) |
| **`H-02`** | [`InvoiceService::updateDraft()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php#L176-L248) & [`ReceivableController::update()`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/ReceivableController.php#L156-L162) | Draft update belum cek `organization_id` untuk `billing_type_id`/`tariff_version_id` | Wajib ditutup di Entry Gate **`P22.2` / `P22.3`** (`OPEN`) |
| **`H-03`** | [`TuitionBillingBatchService.php:70`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php#L70) (`school_level_filter`) vs Controller/API (`school_level`) | Filter jenjang di `/tuition` jatuh ke `ALL` | Terpisah antara Legacy Tuition & Program Billing baru; wajib disposisi PO sebelum **`P22.3`** (`OPEN`) |
| **`H-04`** | `tuition_billing_batches` (`2026_12_15_100200`) tanpa `idempotency_key`; `createDraft()` mengabaikan key | Potensi 2 draft batch `IURAN_SISWA` pada concurrent klik | Kontrak idempotency terpisah antara Legacy Tuition vs Program Billing di **`P22.3`** (`OPEN`) |
| **`H-05`** | `tuition_billing_batch_items` (`enrollment_id NOT NULL`, `CHECK student_count * unit_tariff`, triggers `2026_12_15_100300`, `IURAN_SISWA` hardcode `L548`) | Menghalangi pemakaian tabel iuran untuk produk non-siswa secara langsung | Diselesaikan lewat pemilihan arsitektur `DEC-P22-008` di **`P22.3`** (`OPEN`) |
| **`H-06`** | `academic_years.is_closed` & `receivables/invoice_items/billing_types.program_id` belum ada di migrasi | Memerlukan migrasi bila `DEC-P22-001` & `DEC-P22-007` disetujui | Mengikuti hasil sign-off `DEC-P22-001` (`P22.1`) & `DEC-P22-007` (`P22.2`) |

---

## 19. Wave 0 Carryover Preservation

Seluruh carryover dalam [`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md) tetap terjaga utuh, **tidak tersentuh**, dan **tidak dinyatakan selesai** oleh `P22.0-S`:
- **`P0-08`:** **`DEFERRED — HISTORICAL JULY 2026 ACCOUNTING ACTIVITY — OUTSIDE CURRENT DEVELOPMENT SCOPE`**
- **`F-P215C-03`:** Backlog Hygiene UI (`FundMasterPanel.vue` `closeFund`) — Open.
- **`F-P215C-04`:** Backlog Hygiene UI (`AppSidebar.vue:219` fallback `'OPEN'`) — Open.
- **`F-P215D-CL-01`:** Test Infrastructure (`PostgreSqlP151IndexVerificationTest` 0-row planner exception) — Open Exception.
- **`F-P215D-CL-02`:** Runner Exit Anomaly (`php artisan test --configuration` flag duplication) — Open Exception.
- **`OBS-D04-01`:** API Hardening (standardisasi 404 payload `PaymentReceipt` vs `Invoice`) — Open Backlog.
- **`BL-P215C-API`:** API Hardening (`reason min:10` backend untuk `fund-allocations/cancel`, `fund-commitments/cancel`, `reconciliations/unmatch`) — Open Backlog.

---

## 20. Owner Sign-Off Areas

### 20.1 Product Owner Sign-Off

- **Name:** `[TO BE COMPLETED]`
- **Official Role:** `Product Owner`
- **Date:** `[TO BE COMPLETED]`
- **Decisions Reviewed:** `[TO BE COMPLETED — LIST ACTUAL REVIEWED IDs FROM THE 17 PO ITEMS]`
- **Approved Decisions:** `[TO BE COMPLETED]`
- **Deferred Decisions:** `[TO BE COMPLETED]`
- **Rejected Decisions:** `[TO BE COMPLETED]`
- **Conditions:** `[TO BE COMPLETED]`
- **Scope Exclusions:** `[TO BE COMPLETED]`
- **Approval Evidence:** `[TO BE COMPLETED]`

> `Saya menyatakan bahwa keputusan Product Owner yang tercantum dalam register ini telah saya tinjau, dan status masing-masing mencerminkan keputusan yang saya berikan secara sadar. Keputusan yang berstatus PENDING, DEFERRED, REJECTED, atau NEEDS CLARIFICATION tidak dianggap sebagai persetujuan implementasi.`

### 20.2 Accounting Owner Sign-Off

- **Name:** `[TO BE COMPLETED]`
- **Official Role:** `Accounting Owner`
- **Date:** `[TO BE COMPLETED]`
- **Decision Reviewed:** `DEC-P22-006`
- **Selected Option:** `[TO BE COMPLETED]`
- **Approved Accounting Policy:** `[TO BE COMPLETED]`
- **COA Implications:** `[TO BE COMPLETED]`
- **Recognition and Allocation Rules:** `[TO BE COMPLETED]`
- **Accounting Conditions:** `[TO BE COMPLETED]`
- **Deferred Accounting Matters:** `[TO BE COMPLETED]`
- **Approval Evidence:** `[TO BE COMPLETED]`

> `Saya menyatakan bahwa keputusan DEC-P22-006 yang tercatat di sini merupakan keputusan kebijakan akuntansi yang saya berikan dalam kapasitas sebagai Accounting Owner dan telah mempertimbangkan bukti lifecycle transaksi serta implikasi General Ledger dan Subledger yang relevan.`

### 20.3 Independent Governance Review

- **Reviewer:** `Independent Documentation Auditor (P22.0-S Package Preparation)` — *[Final Owner Sign-Off Verification: `[TO BE COMPLETED AFTER OWNER INPUT]`]*
- **Date:** `2026-12-30` *(Package Verified)* / `[FINAL SIGN-OFF CHECK: TO BE COMPLETED]`
- **Count Reconciliation:** `PASS` (`17 PO + 1 AO = 18 actionable items`; `9 Original + 10 New = 19 ID records`; `DEC-W1-05` not double-counted)
- **Authority Verification:** `PASS` (`DEC-P22-006` isolated to Accounting Owner)
- **Evidence Completeness:** `PASS` (All accounting lifecycle paths verified directly in source)
- **Scope Consistency:** `PASS` (`P22.1`–`P22.4` + isolated scratch PG non-`5432` policy aligned)
- **Final Governance Status:** **`B. PARTIALLY SIGNED OFF — DECISIONS REMAIN PENDING`** *(0/18 Signed, 18/18 Pending Owner Sign-Off)*

---

## 21. Unresolved Questions and Conditions

1. **17 Keputusan Product Owner (`#1`–`#17`):** Seluruhnya menunggu pilihan eksplisit PO (minimal 7 item gerbang `P22.1`: `DEC-W1-01`, `DEC-W1-02` [`APPROVED` atau `DEFERRED BY OWNER`], `DEC-W1-03`, `DEC-W1-04`, `DEC-P22-001`, `DEC-P22-002`, `DEC-P22-003`).
2. **1 Keputusan Accounting Owner (`#18 DEC-P22-006`):** Menunggu ketetapan resmi AO mengenai *Price Build-Up Accounting Boundary* (`Option A`/`B`/`C`) dan status pemetaan `SWL_ASAS -> 2120` di [`BillingTypeSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/BillingTypeSeeder.php).
3. **Disposisi Legacy `H-03` & `H-04`:** Menunggu ketetapan PO apakah ikut diperbaiki di `P22.3` atau dipisahkan ke patch terotorisasi sendiri.

---

## 22. Implementation Authorization Separation

Memisahkan secara tegas tiga gerbang tata kelola:
- **A. Decision Sign-Off:** Pengisian opsi & tanda tangan PO (17 item) dan AO (1 item) pada §7, §8, §12, & §20.
- **B. Scope Freeze:** Konfirmasi ruang lingkup masuk/keluar per subfase (§14–§17) termasuk konsekuensi jika `DEC-W1-02` didefer.
- **C. Implementation Authorization:** Otorisasi tertulis terpisah dari Product Owner yang secara eksplisit memerintahkan dimulainya coding **`P22.1`**.

**STATUS OTORISASI SAAT INI:**  
**`P22.1 IMPLEMENTATION AUTHORIZATION: NOT GRANTED BY THIS DOCUMENT`**

---

## 23. Final Governance Acceptance Matrix (`S-01`–`S-34`)

| ID | Acceptance Criteria | Result | Evidence |
|---|---|---|---|
| S-01 | `P22.0-R1` Markdown ditemukan dan dibaca langsung | **PASS** | [`P22_0R1_...md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R1_FINAL_GOVERNANCE_CONSISTENCY_CORRECTION.md) (`L1-295`) dibaca langsung |
| S-02 | `P22.0-R` Markdown ditemukan dan dibaca langsung | **PASS** | [`P22_0R_...md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md) diverifikasi langsung |
| S-03 | Original Wave 1 planning diverifikasi | **PASS** | [`WAVE_1_...md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md) §17 (`DEC-W1-01..09`) diverifikasi |
| S-04 | `OPEN_DECISIONS.md` diverifikasi | **PASS** | [`OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md) (`L1-89`) dibaca langsung |
| S-05 | Phase 21 sign-off diverifikasi | **PASS** | [`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md) (`L1-79`) dibaca langsung |
| S-06 | Accounting lifecycle source evidence diperiksa ulang | **PASS** | §8.1 (`PaymentReceiptService`, `PaymentAllocationEngine`, `CreditBalanceService`, `UnappliedCashHandler`, `UnappliedPaymentResolutionService`, `AllocationCalculationService`, `JournalPostingService`, `BillingTypeSeeder`) |
| S-07 | Historical IDs dan actionable items dibedakan | **PASS** | §5 (`9` Original + `10` New = `19` records vs `18` actionable items) |
| S-08 | Tepat 17 PO worksheet items | **PASS** | §7 Items #1–#17 & §12 rows 1–17 |
| S-09 | Tepat 1 AO worksheet item | **PASS** | §8 Item #18 (`DEC-P22-006`) & §12 row 18 |
| S-10 | Total 18 approval items | **PASS** | `17 + 1 = 18` |
| S-11 | `DEC-W1-05` parent tidak dihitung dua kali | **PASS** | §10 (`HISTORICAL PARENT — DECOMPOSED`) |
| S-12 | Seluruh keputusan mempunyai authority yang benar | **PASS** | §6 (`17` PO, `1` AO) |
| S-13 | Setiap keputusan memiliki option dan consequence | **PASS** | Lengkap di §7 & §8 |
| S-14 | Tidak ada approval fiktif | **PASS** | `0` approved; `18/18` berstatus `PENDING` |
| S-15 | Recommendation dipisahkan dari approval | **PASS** | Label eksplisit `RECOMMENDATION ONLY — NOT AN APPROVAL` di §7–§8 |
| S-16 | `DEC-W1-02` deferral rules konsisten | **PASS** | §11 & §14 (6 konsekuensi jika `DEFERRED BY OWNER`) |
| S-17 | `DEC-P22-006` tetap AO-only | **PASS** | §6, §8, & §20.2 |
| S-18 | Accounting evidence mempunyai source references | **PASS** | §8.1 menyebut path file & line range aktual |
| S-19 | Direct receipt dan unapplied cash dipisahkan | **PASS** | §8.2 Event A vs Event B |
| S-20 | Later credit allocation tidak menyebabkan double Bank debit | **PASS** | §8.2 Event C (`Dr 2200 / Cr 1210` + `UnappliedCashGlVerifier`) |
| S-21 | Scope `P22.1` konsisten | **PASS** | §14 |
| S-22 | Scope `P22.2` konsisten | **PASS** | §15 |
| S-23 | Scope `P22.3` konsisten | **PASS** | §16 |
| S-24 | Scope `P22.4` konsisten | **PASS** | §17 |
| S-25 | `H-01` sampai `H-05` tetap mempunyai disposition | **PASS** | §18 (`H-01`–`H-06`) |
| S-26 | Wave 0 carryovers tetap terpelihara | **PASS** | §19 (`6` item backlog utuh) |
| S-27 | `P0-08` tetap `DEFERRED` | **PASS** | §19 |
| S-28 | Sign-off PO dan AO terpisah | **PASS** | §20.1 & §20.2 |
| S-29 | Implementation authorization dipisahkan | **PASS** | §22 (`NOT GRANTED BY THIS DOCUMENT`) |
| S-30 | Hanya satu dokumen baru dibuat | **PASS** | Hanya `P22_0S_...md` dibuat di tahap ini |
| S-31 | Tidak ada source/test/config/schema mutation | **PASS** | Terverifikasi lewat `git diff` & `73` migrasi |
| S-32 | Tidak ada database mutation | **PASS** | Zero DB command dijalankan |
| S-33 | Git integrity terjaga | **PASS** | `main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309` |
| S-34 | Tidak ada commit atau push | **PASS** | Tidak ada perintah mutasi Git |

---

## 24. Final Recommendation

- **Overall Governance Status (§15):** **`B. PARTIALLY SIGNED OFF — DECISIONS REMAIN PENDING`** *(Catatan faktual: `0/18` keputusan sudah memiliki bukti persetujuan tertulis dan `18/18` berstatus `PENDING — AWAITING EXPLICIT OWNER DECISION`; seluruh materi bukti sumber, worksheet, dan matriks pembekuan scope siap ditandatangani oleh PO dan AO).*
- **P22.1 Entry Gate Status:** **`BLOCKED / PENDING OWNER SIGN-OFF`** — menunggu pengesahan PO atas `DEC-W1-01`, `DEC-W1-02` (`APPROVED` / `DEFERRED BY OWNER`), `DEC-W1-03`, `DEC-W1-04`, `DEC-P22-001`, `DEC-P22-002`, dan `DEC-P22-003`.
- **Implementation Authorization:** **`NOT GRANTED BY THIS DOCUMENT`**.

---

## 25. Final Hard Stop

**FINAL HARD STOP.**
- `P22.0-S` selesai menyusun Decision Sign-Off Register resmi berbasis bukti kode dan dokumentasi yang diverifikasi langsung.
- Tidak ada kode aplikasi, test, migration, konfigurasi, maupun database yang diubah; tidak ada `git commit` atau `git push` dilakukan; tidak ada satu pun persetujuan fiktif yang dibuat atas nama Product Owner maupun Accounting Owner.
- **Implementasi `P22.1`–`P22.5` ditahan mutlak** sampai Product Owner & Accounting Owner melengkapi keputusan yang masih **`PENDING`**, mengunci scope, dan Product Owner menerbitkan **otorisasi implementasi tertulis terpisah** untuk `P22.1`.
