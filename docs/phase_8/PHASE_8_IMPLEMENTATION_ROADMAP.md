# DOKUMEN PANDUAN IMPLEMENTASI (IMPLEMENTATION ROADMAP)
## PHASE 8 — RECEIVABLES SUBLEDGER & SCHOOL TUITION MANAGEMENT
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED ROADMAP FOR PROJECT OWNER APPROVAL  
**Date:** 25 November 2026  
**Document Code:** RDM-PHASE-8-EXEC  

---

## 1. STRATEGI IMPLEMENTASI BERTAHAP (INCREMENTAL EXECUTION)

Untuk menjaga stabilitas sistem akuntansi dan mencegah regresi pada 366 feature test Phase 7 yang telah lulus 100%, implementasi Phase 8 dirancang menjadi **9 subfase berurutan (P8.0 s.d. P8.8)**.

Setiap subfase memiliki batas ruang lingkup yang tegas, dependensi terstruktur, dan gerbang verifikasi (*Exit Gate*). Implementasi kode aplikasi baru boleh dimulai setelah Project Owner menandatangani otorisasi implementasi resmi.

---

## 2. GRAFIK KETERGANTUNGAN SUBFASE (DEPENDENCY GRAPH)

```mermaid
flowchart TD
    P8_0["P8.0: Baseline Verification & Environment Setup"] --> P8_1["P8.1: Master Data & Tariff Engine"]
    P8_1 --> P8_2["P8.2: Billing Rules & Mass Invoicing"]
    P8_2 --> P8_3["P8.3: Invoice Lifecycle & Subledger Engine"]
    P8_3 --> P8_4["P8.4: Payment Allocation Engine (1:1, 1:N, N:1, Partial)"]
    P8_4 --> P8_5["P8.5: Overpayment & Unapplied Cash Integration"]
    P8_5 --> P8_6["P8.6: Bank Matching & AutoPost Policy Integration"]
    P8_6 --> P8_7["P8.7: Accounting Core Integration & GL Reconciliation"]
    P8_7 --> P8_8["P8.8: Golden Gate Suite & Concurrency Verification"]

    style P8_0 fill:#e1f5fe,stroke:#0288d1,stroke-width:2px
    style P8_4 fill:#fff3e0,stroke:#f57c00,stroke-width:2px
    style P8_7 fill:#f3e5f5,stroke:#7b1fa2,stroke-width:2px
    style P8_8 fill:#e8f5e9,stroke:#388e3c,stroke-width:3px
```

---

## 3. RINCIAN SUBFASE IMPLEMENTASI

### Subphase P8.0: Baseline Verification & Environment Setup
- **Objective:** Memastikan seluruh regression test Phase 7 (366 tests) berstatus GREEN di lingkungan PostgreSQL aktif dan mempersiapkan namespace modul baru.
- **Scope:**
  - Audit status Git repository (`clean`, branch `main`).
  - Verifikasi koneksi PostgreSQL 16.11 (`maarif_keuangan`) dan Redis.
  - Pembuatan struktur direktori `app/Domain/Receivable/` (Models, Services, DTOs, Enums, Exceptions, Observers).
- **Explicit Out of Scope:** Penulisan logika bisnis piutang baru.
- **Dependencies:** Phase 7 Final Acceptance (`docs/phase_7/PHASE_7_FINAL_ACCEPTANCE_RECONCILIATION.md`).
- **Database Changes:** Tidak ada.
- **Exit Gate:** 366/366 tests Phase 7 lulus tanpa error; struktur direktori siap.

---

### Subphase P8.1: Master Data & Tariff Engine
- **Objective:** Membangun master data jenis tagihan (`billing_types`) dan mesin tarif bertingkat yang mendukung versioning (*tariff_versions*).
- **Scope:**
  - Migrasi skema: `billing_types` dan `tariff_versions`.
  - Model Eloquent: `BillingType`, `TariffVersion`.
  - Service: `TariffService` (penetapan, versioning, dan approval tarif berbasis Maker-Checker).
  - Seeder: Default billing types (`IURAN_RUTIN`, `SYAHRIYAH`, `SWL_ASAS`).
- **Dependencies:** P8.0.
- **API Endpoints:** `GET/POST /api/v1/billing-types`, `GET/POST /api/v1/tariffs`, `POST /api/v1/tariffs/{id}/approve`.
- **Unit & Feature Tests:**
  - `TariffVersioningTest` (memverifikasi non-retroactive tariff).
  - `TariffMakerCheckerTest` (pembuat tarif dilarang approve tarif sendiri).
- **Exit Gate:** Tarif dapat dibuat, diverifikasi, dan di-resolve deterministik berdasarkan jenjang madrasah dan tanggal efektif.

---

### Subphase P8.2: Billing Rules, Invoice Lifecycle & Numbering Engine
- **Objective:** Mengembangkan mesin penyusunan draf tagihan per madrasah dan penerbitan massal (*batch generation*).
- **Scope:**
  - Migrasi penambahan kolom pada tabel `receivables` dan pembuatan tabel `invoice_items`.
  - Service: `InvoiceNumberAllocator` (menerbitkan nomor `INV/LPM/...` secara atomik).
  - Service: `InvoiceDraftService` (penyusunan item tagihan dan validasi jumlah moneter).
  - Batch Job: `GenerateRoutineInvoicesJob` (penerbitan tagihan bulanan serentak).
- **Dependencies:** P8.1.
- **API Endpoints:** `GET/POST /api/v1/receivables`, `POST /api/v1/receivables/batch-generate`, `GET /api/v1/receivables/{id}`.
- **Unit & Feature Tests:**
  - `InvoiceCreationTest` (validasi kuantitas * harga = total).
  - `BatchInvoiceGenerationTest` (mencegah tagihan ganda pada periode yang sama).
- **Exit Gate:** Invoice draf dapat diterbitkan, divalidasi, dan ditotal secara presisi tanpa pembulatan desimal liar.

---

### Subphase P8.3: Append-Only Receivables Subledger & State Machine
- **Objective:** Membangun buku pembantu piutang append-only (`receivable_ledger_entries`) dan mesin status transisi tagihan (*State Machine*).
- **Scope:**
  - Migrasi skema: `receivable_ledger_entries`.
  - Service: `ReceivableSubledgerService` (mencatat mutasi debit/kredit subledger secara immutable).
  - Service: `InvoiceApprovalCoordinator` (transisi `DRAFT` $\rightarrow$ `PENDING_APPROVAL` $\rightarrow$ `ISSUED`).
- **Dependencies:** P8.2.
- **API Endpoints:** `POST /api/v1/receivables/{id}/submit`, `POST /api/v1/receivables/{id}/approve`, `POST /api/v1/receivables/{id}/cancel`.
- **Unit & Feature Tests:**
  - `InvoiceStateMachineTest` (validasi seluruh transisi legal dan ilegal).
  - `SubledgerImmutabilityTest` (larangan update/delete pada ledger entries).
- **Exit Gate:** Penerbitan invoice menghasilkan baris mutasi subledger debit dan status beralih ke `ISSUED` dengan nomor unik.

---

### Subphase P8.4: Payment Receipt & Allocation Engine
- **Objective:** Membangun mesin alokasi pembayaran serbaguna (1:1, 1:N, N:1, dan pembayaran cicilan/parsial).
- **Scope:**
  - Migrasi penambahan kolom pada `receivable_allocations` (`business_transaction_id`, `overpayment_amount`).
  - Service: `PaymentAllocationEngine` (eksekusi pemotongan saldo invoice secara atomik).
  - Pessimistic Locking: Penerapan `SELECT ... FOR UPDATE` pada baris invoice dan pembayaran.
- **Dependencies:** P8.3.
- **API Endpoints:** `GET/POST /api/v1/receivable-allocations`, `POST /api/v1/receivable-allocations/{id}/reverse`.
- **Unit & Feature Tests:**
  - `ExactPaymentAllocationTest` (1:1).
  - `PartialPaymentAllocationTest` (cicilan, status menjadi `partially_paid`).
  - `MultiInvoiceAllocationTest` (1 pembayaran melunasi beberapa invoice).
  - `MultiPaymentAllocationTest` (beberapa transfer melunasi 1 invoice).
- **Exit Gate:** Saldo tagihan terpotong tepat dan mutasi kredit subledger tercatat tanpa celah desimal.

---

### Subphase P8.5: Overpayment Protection & Unapplied Cash Integration
- **Objective:** Mencegah saldo piutang bernilai negatif dan mengintegrasikan kelebihan pembayaran ke Liabilitas Titipan Kas (Akun `2200`).
- **Scope:**
  - Integrasi dengan `UnappliedCashHandler` dari Phase 7.
  - Service: `OverpaymentHandler` (memisahkan pokok piutang vs titipan kas).
  - Service: `UnappliedToReceivableReallocator` (mengalokasikan saldo akun 2200 ke tagihan baru).
- **Dependencies:** P8.4.
- **API Endpoints:** `POST /api/v1/unapplied-cash/allocate-to-receivable`.
- **Unit & Feature Tests:**
  - `OverpaymentGuardTest` (saldo tagihan tetap Rp 0,00, kelebihan tercatat di Akun 2200).
  - `ReallocateUnappliedCashTest` (jurnal `Dr 2200` / `Cr 1210` tanpa melibatkan bank).
- **Exit Gate:** Saldo tagihan tidak pernah negatif; kelebihan dana terisolasi aman di akun titipan.

---

### Subphase P8.6: Deterministic Bank Matching & Auto-Post Eligibility Policy Update
- **Objective:** Membangun pencocokan transaksi bank otomatis dan membuka blokir `RECEIVABLE_PAYMENT` pada `AutoPostEligibilityPolicy` secara sah dan aman.
- **Scope:**
  - Service: `ReceivableBankMatchingService` (mencocokkan nomor invoice pada berita transfer bank).
  - Pembaruan `AutoPostEligibilityPolicy`:
    - Mengganti pemblokiran kaku `RECEIVABLE_PAYMENT_BLOCKED` dengan evaluasi aturan: jika alokasi valid, invoice terverifikasi, dan aturan klasifikasi disetujui, maka `eligible` untuk auto-post.
- **Dependencies:** P8.5.
- **API Endpoints:** `POST /api/v1/receivable-allocations/auto-match`.
- **Unit & Feature Tests:**
  - `AutoPostReceivablePaymentTest` (auto-post berhasil dengan `posted_by = NULL` dan audit rule ID).
  - `AmbiguousBankMatchingRoutedToHumanReviewTest` (transaksi tanpa invoice dialihkan ke antrean manual).
- **Exit Gate:** Auto-post pelunasan piutang dapat berjalan otomatis hanya jika memenuhi seluruh 11 gerbang eligibilitas Phase 7.

---

### Subphase P8.7: Accounting Core Integration, Subledger-to-GL Reconciliation & Period Lock
- **Objective:** Menghubungkan seluruh siklus hidup piutang ke Single Accounting Core (`JournalPostingService`) dan memastikan rekonsiliasi matematis 100% cocok dengan Akun `1210`.
- **Scope:**
  - Service: `ReceivableJournalCoordinator` (pemanggilan `JournalPostingService::createDraft()`, `post()`, dan `reverse()`).
  - Service: `SubledgerGlReconciliationService` (kalkulasi $\text{Saldo GL 1210} - \sum \text{Outstanding Subledger} = 0.00$).
  - Enforcement `FiscalPeriodService::ensureDateInOpenPeriod()` di seluruh gerbang piutang.
  - Implementasi alur pembebasan piutang (`receivable_waivers`).
- **Dependencies:** P8.6.
- **API Endpoints:** `GET /api/v1/reports/subledger-reconciliation`, `GET /api/v1/reports/receivable-aging`, `POST /api/v1/receivables/{id}/waivers`.
- **Unit & Feature Tests:**
  - `SubledgerGlExactReconciliationTest` (selisih wajib Rp 0,00).
  - `PeriodLockOnReceivablePostingTest` (penolakan pada periode tertutup).
- **Exit Gate:** Seluruh mutasi piutang terhubung ke GL berimbang; rekonsiliasi GL vs Subledger menghasilkan selisih **Rp 0,00**.

---

### Subphase P8.8: Golden Gate Test Suite, Concurrency & Adversarial Verification
- **Objective:** Pengujian menyeluruh tingkat tinggi (*End-to-End*), pengujian serangan adversarial (20 risiko), dan simulasi konkurensi PostgreSQL 16.11 aktif.
- **Scope:**
  - `GoldenGateReceivableTestSuiteTest` (10 skenario bisnis end-to-end lengkap).
  - `PostgreSqlReceivableConcurrencyTest` (simulasi transaksi multi-thread/multi-process di PostgreSQL asli).
  - `AdversarialReceivableSecurityTest` (pengujian maker-checker, anti-spoofing, isolasi tenant).
  - Linting PSR-12 via Laravel Pint.
- **Dependencies:** P8.7.
- **Exit Gate:** 100% tests pass (semua unit test, feature test, dan concurrency test hijau tanpa satupun kegagalan).

---

## 4. ESTIMASI ALOKASI PAKET KERJA (WORK PACKAGES)

| Paket Kerja | Subfase | Komponen Utama | Estimasi Kompleksitas |
| :--- | :---: | :--- | :---: |
| **WP-01** | P8.0 - P8.1 | Setup, Master Data BillingType & Versioned Tariff | Rendah |
| **WP-02** | P8.2 - P8.3 | Invoicing Engine, Batch Generation & Subledger Ledger | Sedang |
| **WP-03** | P8.4 - P8.5 | Allocation Engine, Multi-Invoice & Overpayment Guard | Tinggi (Kritis) |
| **WP-04** | P8.6 | Bank Matching & AutoPost Policy Integration | Tinggi (Kritis) |
| **WP-05** | P8.7 | Single Accounting Core Link & GL Reconciliation | Tinggi (Kritis) |
| **WP-06** | P8.8 | Golden Gate, PostgreSQL Concurrency & Final Docs | Sedang - Tinggi |

---

## 5. FORMAL CHANGE RECORD & SCOPE AMENDMENT

### Change Record `CR-P8-001` — P8.5 Scope Transfer & Conditional Ratification
- **Date:** 26 November 2026
- **Authority:** Project Owner Decision (`Opsi A — Selective Trim, A1 — Conditional Ratification`)
- **Status:** **APPROVED & BINDING**
- **Historical Preservation Notice:** Laporan implementasi historis [P8_4_IMPLEMENTATION_REPORT.md](P8_4_IMPLEMENTATION_REPORT.md) **tidak diubah** dan tetap menjadi catatan historis aktual atas apa yang dieksekusi di P8.4.

#### Rincian Ketetapan Perubahan Scope:
1. **Original Roadmap Allocation (Baseline `3278b75`):** Pada rancangan roadmap awal (Bagian 2 & 3 di atas), *partial payment*, alokasi **N:1** (*multi-payment to single invoice*), dan alokasi **1:N** (*single payment split across multiple invoices*) dialokasikan sebagai deliverable **P8.4**.
2. **Actual P8.4 Implementation:** Implementasi aktual P8.4 (`commit 4de9fa6`) hanya mengimplementasikan **exact full settlement (1:1)**, pengelolaan `payment_receipts`, review queue mismatch/ambiguity, integrasi Condition A/B, dan allocation reversal.
3. **Formal Scope Transfer (P8.4 → P8.5):** Project Owner secara resmi memindahkan deliverable **partial payment**, **N:1 allocation**, dan **1:N allocation** ke **Subfase P8.5**. Ketetapan ini merupakan **transfer scope formal**, **BUKAN** klaim bahwa P8.4 telah mengimplementasikan fitur-fitur tersebut.
4. **Authorized P8.5 Deliverables (Amended):**
   - Partial payment allocation, N:1 allocation, dan 1:N allocation (hasil transfer formal dari P8.4).
   - Overpayment protection & handling (anti-negative receivable, isolasi kelebihan dana ke Akun `2200`).
   - Unapplied payment resolution & integration (verifikasi aktual posted GL Journal Entry Akun `2200`, tanpa *second Bank debit*).
   - **Conditional Ratification of Credit Balance Subledger Tables:** Tabel `counterparty_credit_balances` dan `credit_balance_ledger_entries` diratifikasi secara **kondisional** untuk P8.5 sebagai subledger khusus saldo kredit pendukung Akun `2200` (tunduk pada remediasi arsitektur *single source of truth*, perbaikan defect `isPosted()`, zero-float, *historical as-of*, dan *Maker-Checker*).
5. **Deliverables Strictly Retained in P8.7 (Deferred Out of P8.5):**
   - **AR Aging** (`ReceivableAgingService`, `ReceivableAgingController`, `AgingBucket`, endpoint `/api/v1/reports/receivable-aging*` & `/api/v1/counterparties/{id}/receivable-balance`) **TETAP** merupakan deliverable **P8.7** dan ditunda/diisolasi dari P8.5.
   - **Subledger-to-GL Reconciliation** (`SubledgerGlReconciliationService`, endpoint `/api/v1/reports/subledger-reconciliation`, serta period-close blocker) **TETAP** merupakan deliverable **P8.7** dan ditunda/diisolasi dari P8.5.
6. **Out-of-Scope Boundaries Unchanged:**
   - **P8.6:** Bank transaction auto-matching dan pembukaan blokir `RECEIVABLE_PAYMENT` pada `AutoPostEligibilityPolicy`.
   - **Out of Scope P8.5:** Refund execution (pencairan/pengembalian dana keluar), debt waiver (`receivable_waivers`), write-off, dan discretionary balance adjustment.

---
*Roadmap implementasi ini dirancang agar setiap tahapan dapat diverifikasi secara mandiri, transparan, dan tidak merusak arsitektur Phase 7 yang sudah berjalan di production.*
