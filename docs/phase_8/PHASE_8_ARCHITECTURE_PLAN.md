# DOKUMEN RENCANA ARSITEKTUR (ARCHITECTURE PLAN)
## PHASE 8 — RECEIVABLES SUBLEDGER & SCHOOL TUITION MANAGEMENT
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / FOR PROJECT OWNER REVIEW ONLY (NO APPLICATION CODE)  
**Date:** 25 November 2026  
**Document Code:** ARC-PHASE-8-PLAN  
**Parent Baseline:** Phase 7 Final Reconciliation (`docs/phase_7/PHASE_7_FINAL_ACCEPTANCE_RECONCILIATION.md`)  

---

## 1. EXECUTIVE SUMMARY

Dokumen Rencana Arsitektur ini menetapkan cetak biru teknis dan batas domain (*domain boundary*) untuk **Phase 8 — Receivables Subledger & School Tuition Management**.

Tujuan utama Phase 8 adalah membangun **Buku Pembantu Piutang (Receivables Subledger)** yang kuat, akurat, dan dapat diaudit untuk mengelola seluruh kewajiban penagihan iuran rutin, syahriyah, dan sumbangan wajib madrasah binaan LP Ma’arif NU PCNU Cilacap, serta menghubungkan penerimaan mutasi kas/bank dengan tagihan secara deterministik dan terintegrasi penuh ke dalam **Single Accounting Core Phase 7** tanpa membuat mesin akuntansi kedua.

### Prinsip Utama Arsitektur Phase 8:
1. **Single Accounting Core Compliance:** Seluruh mutasi buku besar tetap hanya dapat diposting melalui `JournalPostingService`.
2. **Subledger to General Ledger Reconciliation:** Saldo total seluruh piutang di buku pembantu piutang (*subledger*) wajib dapat direkonsiliasi matematis dengan saldo Akun `1210` (Piutang Madrasah) di General Ledger kapan pun dibutuhkan.
3. **Pemisahan Konseptual 6 Lapisan:**
   - (1) Billing / Invoicing Layer
   - (2) Receivable Subledger Layer (Buku Pembantu)
   - (3) Payment Receipt Layer (Sumber Transaksi Kas/Bank Phase 5 & 6)
   - (4) Payment Allocation Engine (Mesin Pencocokan & Alokasi)
   - (5) General Ledger Integration Layer (Pencatatan Berpasangan Phase 7)
   - (6) Audit & Historical Provenance Layer

---

## 2. RUANG LINGKUP (SCOPE & SYSTEM BOUNDARIES)

### 2.1 Ruang Lingkup Resmi (In-Scope)
- Pengelolaan master data tarif dan jenis tagihan (`BillingType`, `TariffVersion`).
- Siklus hidup tagihan madrasah (`Invoice` / `Receivable`) dari `DRAFT` hingga `PAID` / `CANCELLED`.
- Buku pembantu piutang berbasis mutasi append-only (`ReceivableLedgerEntry`).
- Mesin alokasi pembayaran (`PaymentAllocationEngine`) yang mendukung 1:1, 1:N, N:1, pembayaran parsial, dan proteksi overpayment.
- Integrasi ke akun titipan `2200` (Unapplied Cash) saat terjadi kelebihan bayar atau dana belum teridentifikasi.
- Integrasi dengan `JournalPostingService` untuk penerbitan jurnal tagihan dan jurnal pelunasan.
- Mekanisme pembukaan blokir otomatis `RECEIVABLE_PAYMENT` pada `AutoPostEligibilityPolicy` yang aman dan berlandaskan aturan.
- Laporan operasional piutang, penuaan piutang (*aging*), dan rekonsiliasi subledger ke General Ledger.

### 2.2 Batasan Eksplisit (Out-of-Scope)
- Pencatatan data siswa/santri individual (SPP mikro murid).
- Pengelolaan modul kas kecil / kas operasional pengeluaran cabang (sudah selesai di Phase 7).
- Pengembangan antarmuka frontend lengkap (merupakan lingkup Phase 12).
- Pembuatan laporan keuangan menyeluruh Neraca/Arus Kas (merupakan lingkup Phase 11).
- Eksekusi migrasi workbook historis Maret 2026 secara penuh (merupakan lingkup Phase 13).

---

## 3. EXISTING ARCHITECTURE BASELINE (PHASE 7 INTEGRATION)

Phase 8 dibangun tepat di atas fondasi akuntansi Phase 7. Hubungan antar domain digambarkan sebagai berikut:

```text
┌────────────────────────────────────────────────────────────────────────┐
│                          PHASE 8: RECEIVABLE DOMAIN                    │
│                                                                        │
│   ┌──────────────────┐         ┌───────────────────────────────┐       │
│   │  Billing / Tariff│         │  Payment Allocation Engine    │       │
│   │  Management      │         │  - Full & Partial Allocation  │       │
│   └────────┬─────────┘         │  - Multi-Invoice (1:N, N:1)   │       │
│            │                   │  - Overpayment Guard          │       │
│            ▼                   └───────────────┬───────────────┘       │
│   ┌──────────────────┐                         │                       │
│   │  Invoice Master  │                         ▼                       │
│   │  & Subledger     │◄────────────────────────┘                       │
│   │  (Append-Only)   │                                                 │
│   └────────┬─────────┘                                                 │
└────────────┼───────────────────────────────────┬───────────────────────┘
             │ (Invoice Journal Draft)           │ (Payment Journal Draft)
             ▼                                   ▼
┌────────────────────────────────────────────────────────────────────────┐
│                   PHASE 7: SINGLE ACCOUNTING CORE                      │
│                                                                        │
│   ┌────────────────────────────────────────────────────────────────┐   │
│   │              JournalPostingService                             │   │
│   │  - ensureDateInOpenPeriod() (Fiscal Period Lock)               │   │
│   │  - Maker-Checker Segregation of Duties                         │   │
│   │  - Double-Entry Balancing & Monetary Precision                 │   │
│   │  - Zero Identity Spoofing (System Automated Posting)           │   │
│   └───────────────────────────────┬────────────────────────────────┘   │
│                                   │                                    │
│                                   ▼                                    │
│   ┌────────────────────────────────────────────────────────────────┐   │
│   │             General Ledger (journal_entries & lines)           │   │
│   │  - Account 1120/1130: Bank BRI Giro (Asset, Dr)                │   │
│   │  - Account 1210: Piutang Madrasah (Asset, Dr/Cr)               │   │
│   │  - Account 2200: Unapplied Cash Titipan (Liability, Cr)        │   │
│   │  - Account 4100: Pendapatan Iuran (Revenue, Cr)                │   │
│   └────────────────────────────────────────────────────────────────┘   │
└────────────────────────────────────────────────────────────────────────┘
```

---

## 4. DOMAIN ARCHITECTURE & SUBLEDGER MODEL

### 4.1 Pemisahan Otoritas Data 6 Lapisan

| Lapisan | Entitas Kunci | Sumber Kebenaran Data (*Source of Truth*) | Otoritas Mutasi |
| :--- | :--- | :--- | :--- |
| **1. Billing / Invoice** | `Invoice`, `InvoiceItem`, `TariffVersion` | Menentukan kewajiban yang ditagihkan kepada madrasah. | Dibuat oleh Operator, disahkan oleh Approver. |
| **2. Subledger** | `ReceivableLedgerEntry` | Saldo riil kewajiban madrasah per dokumen dan per tanggal. | *Append-Only* melalui mutasi alokasi/penerbitan. |
| **3. Payment Receipt** | `BankTransaction`, `BusinessTransaction` | Uang masuk fisik di rekening bank LP Ma'arif. | Hasil ingestion bank Phase 5 & normalisasi Phase 6. |
| **4. Allocation Engine** | `ReceivableAllocation` | Hubungan pemetaan antara pembayaran uang masuk dengan tagihan. | Terikat pada aturan deterministik atau persetujuan operator. |
| **5. General Ledger** | `JournalEntry`, `JournalLine` | Posisi keuangan resmi organisasi LP Ma'arif di neraca. | Single Accounting Core (`JournalPostingService`). |
| **6. Audit Trail** | `AuditLog` | Riwayat forensik seluruh perubahan data dan aktornya. | `AuditService` (Immutable). |

---

## 5. RECEIVABLE LIFECYCLE & STATE MACHINE

Status tagihan (`receivables.status`) dikontrol oleh mesin status deterministik:

```mermaid
stateDiagram-v2
    [*] --> DRAFT : Operator menyusun draf
    DRAFT --> PENDING_APPROVAL : Diajukan untuk verifikasi
    DRAFT --> CANCELLED : Dibatalkan sebelum diajukan
    
    PENDING_APPROVAL --> DRAFT : Ditolak oleh Checker
    PENDING_APPROVAL --> ISSUED : Disetujui Checker (Nomor Kanonikal Terbit)
    
    ISSUED --> PARTIALLY_PAID : Alokasi pembayaran parsial (0 < Terbayar < Total)
    ISSUED --> PAID : Alokasi pembayaran 100% lunas
    ISSUED --> OVERDUE : Lewat due_date & sisa > 0
    ISSUED --> REVERSED : Dibatalkan via Jurnal Reversal
    
    PARTIALLY_PAID --> PAID : Pembayaran sisa cicilan lunas
    PARTIALLY_PAID --> OVERDUE : Lewat due_date & masih ada sisa
    
    OVERDUE --> PARTIALLY_PAID : Pembayaran cicilan masuk
    OVERDUE --> PAID : Pelunasan tunggakan 100%
    OVERDUE --> REVERSED : Pemutihan/Penghapusan Piutang yang disahkan
    
    PAID --> [*]
    CANCELLED --> [*]
    REVERSED --> [*]
```

### Transisi dan Validasi Status:
1. `DRAFT` $\rightarrow$ `PENDING_APPROVAL`: Hanya boleh dilakukan oleh user berizin `receivable.create`.
2. `PENDING_APPROVAL` $\rightarrow$ `ISSUED`: Wajib memenuhi aturan **Maker != Checker** (`approved_by != created_by`). Menerbitkan nomor tagihan kanonikal.
3. `ISSUED` / `PARTIALLY_PAID` $\rightarrow$ `PAID`: Hanya dipicu oleh transaksi alokasi yang sah ketika `outstanding_amount` mencapai tepat `0.00`.
4. `ISSUED` / `PARTIALLY_PAID` $\rightarrow$ `OVERDUE`: Status temporal evaluasi harian saat `current_date > due_date`.
5. Transisi ke `REVERSED` / `CANCELLED`: Wajib disertai alasan pembatalan dan dokumen pendukung otorisasi pimpinan.

---

## 6. PAYMENT ALLOCATION ARCHITECTURE

Mesin alokasi pembayaran (`PaymentAllocationEngine`) bertanggung jawab memetakan transaksi uang masuk (`BusinessTransaction` dengan `direction = 'IN'`) terhadap satu atau beberapa tagihan piutang madrasah.

### 6.1 Invarian Alokasi (Allocation Invariants)
- **INV-AL-01:** Total alokasi pada satu transaksi pembayaran tidak boleh melebihi nilai transaksi bank aslinya:
  $$\sum \text{Allocation Amounts} \le \text{Payment Amount}$$
- **INV-AL-02:** Sisa saldo tagihan tidak boleh bernilai negatif:
  $$\text{Outstanding Amount} \ge 0.00$$
- **INV-AL-03:** Alokasi lintas organisasi (*cross-tenant*) dilarang keras.
- **INV-AL-04:** Transaksi alokasi bersifat atomik. Jika salah satu baris alokasi gagal, seluruh alokasi dibatalkan (*database rollback*).
- **INV-AL-05:** Setiap alokasi pembayaran wajib mencatat entri buku pembantu piutang (`ReceivableLedgerEntry`) dengan tipe `PAYMENT_ALLOCATION`.

### 6.2 Sequence Diagram: Alokasi Pembayaran dan Integrasi General Ledger

```mermaid
sequenceDiagram
    autonumber
    actor Operator as Operator Keuangan
    participant UI as API Controller / Client
    participant AllocSvc as PaymentAllocationEngine
    participant RecSub as ReceivableSubledger
    participant UnappSvc as UnappliedCashHandler
    participant GL as JournalPostingService
    participant DB as PostgreSQL Database

    Operator->>UI: Submit Alokasi (Payment ID, Invoice IDs, Amounts)
    UI->>AllocSvc: allocatePayment(paymentId, allocationItems, user)
    
    activate AllocSvc
    AllocSvc->>DB: BEGIN TRANSACTION
    AllocSvc->>DB: Lock Payment & Invoices (SELECT ... FOR UPDATE)
    AllocSvc->>AllocSvc: Validasi Tenant, Status Invoice, & Batas Saldo
    
    alt Overpayment Terjadi (Payment > Total Invoices)
        AllocSvc->>RecSub: Lunaskan Invoices (Credit Receivable)
        AllocSvc->>UnappSvc: Catat Sisa ke Titipan Kas (Credit 2200)
    else Pembayaran Pas atau Parsial
        AllocSvc->>RecSub: Potong Outstanding Amount
    end
    
    AllocSvc->>DB: INSERT INTO receivable_allocations
    AllocSvc->>DB: INSERT INTO receivable_ledger_entries
    
    AllocSvc->>GL: createDraft & post(RECEIVABLE_PAYMENT Journal)
    Note over GL: Dr: Bank (1120)<br/>Cr: Piutang Madrasah (1210)<br/>[Cr: Titipan Kas 2200 jika Overpayment]
    
    AllocSvc->>DB: COMMIT TRANSACTION
    AllocSvc-->>UI: AllocationResult(status: SUCCESS, allocations, journalId)
    deactivate AllocSvc
    UI-->>Operator: Response 200 OK (Invoice Status Updated)
```

---

## 7. GENERAL LEDGER INTEGRATION & ACCOUNTING POLICIES

### 7.1 Pola Jurnal Piutang (Posting Matrix)

| Peristiwa Bisnis | Jurnal Akuntansi (Debit) | Jurnal Akuntansi (Kredit) | Dampak Laba Rugi |
| :--- | :--- | :--- | :---: |
| **1. Penerbitan Tagihan (Accrual)** | `1210` Piutang Madrasah | `4100` Pendapatan Iuran & Sertifikasi | Menambah Pendapatan |
| **2. Pelunasan Pas (Exact Payment)** | `1120/1130` Kas/Bank BRI Giro | `1210` Piutang Madrasah | **Netral (0)** |
| **3. Pelunasan Parsial (Partial)** | `1120/1130` Kas/Bank BRI Giro | `1210` Piutang Madrasah | **Netral (0)** |
| **4. Pelunasan Berlebih (Overpayment)** | `1120/1130` Kas/Bank BRI Giro | `1210` Piutang Madrasah (Pokok)<br/>`2200` Unapplied Cash (Lebih) | **Netral (0)** |
| **5. Reklasifikasi Titipan Kas ke Piutang** | `2200` Unapplied Cash (Titipan) | `1210` Piutang Madrasah | **Netral (0)** |
| **6. Pembebasan/Waiver Tagihan (Resmi)** | `5100` Beban Operasional / Penyisihan | `1210` Piutang Madrasah | Menambah Beban |
| **7. Pembatalan Invoice (Reversal)** | `4100` Pendapatan (Pembalik) | `1210` Piutang Madrasah (Pembalik) | Mengurangi Pendapatan |

---

## 8. MULTI-TENANT, RBAC & MAKER-CHECKER GOVERNANCE

### 8.1 Matriks Otorisasi Peran (RBAC Matrix)

| Izin / Kemampuan (*Permission*) | `SUPER_ADMIN` | `ACCOUNTING_ADMIN` | `ACCOUNTING_OPERATOR` | `APPROVER` | `AUDITOR` |
| :--- | :---: | :---: | :---: | :---: | :---: |
| `receivable.view` (Lihat Data Piutang & Aging) | ✅ | ✅ | ✅ | ✅ | ✅ |
| `receivable.create` (Buat Draf Tagihan) | ✅ | ✅ | ✅ | ❌ | ❌ |
| `receivable.approve` (Setujui Tagihan/Tarif) | ✅ | ❌ | ❌ | ✅ | ❌ |
| `receivable.allocate` (Buat Alokasi Pembayaran) | ✅ | ✅ | ✅ | ❌ | ❌ |
| `receivable.approve_allocation` (Setujui Alokasi) | ✅ | ❌ | ❌ | ✅ | ❌ |
| `receivable.adjust` (Buat Usulan Pemutihan/Waiver)| ✅ | ✅ | ❌ | ❌ | ❌ |
| `receivable.approve_waiver` (Sahkan Pemutihan) | ✅ | ❌ | ❌ | ✅ | ❌ |
| `receivable.cancel` (Batalkan Invoice Draf) | ✅ | ✅ | ❌ | ❌ | ❌ |

### 8.2 Tata Kelola Maker-Checker (Four-Eyes Principle)
1. **Invoice Issuance:** Staf yang membuat draft invoice (`created_by`) dilarang keras bertindak sebagai approver (`approved_by`).
2. **Waiver & Write-off:** Pengajuan pemutihan piutang membutuhkan persetujuan berjenjang: diusulkan oleh Operator/Admin, disetujui oleh Approver, dan disahkan oleh SK Pimpinan Cabang untuk nilai material.
3. **Automated Posting Governance:** Pada auto-post pelunasan piutang, aturan klasifikasi wajib telah diapprove oleh approver yang berbeda dari staf pengunggah bank statement.

---

## 9. CONCURRENCY, IDEMPOTENCY & AUDIT PROVENANCE

### 9.1 Pencegahan Race Condition (Two-Sided Pessimistic Locking)
Untuk mencegah pembayaran dialokasikan dua kali secara bersamaan:
```sql
-- Kunci baris invoice dan transaksi pembayaran dalam 1 transaksi DB
SELECT * FROM receivables WHERE id = :receivable_id FOR UPDATE;
SELECT * FROM business_transactions WHERE id = :transaction_id FOR UPDATE;
```
Jika `outstanding_amount < requested_allocation_amount`, transaksi seketika membatalkan operasi dan melempar `InsufficientOutstandingAmountException`.

### 9.2 Pencegahan Duplikasi (Idempotency Key)
- Setiap request alokasi pembayaran via API wajib menyertakan header `Idempotency-Key`.
- Sistem menyimpan fingerprint hash `(payment_id, invoice_id, amount, allocation_date)` dengan constraint unique pada tabel `receivable_allocations`.

### 9.3 Jejak Audit Forensik (Audit Trail)
Setiap mutasi piutang dicatat melalui `AuditService`:
- Tindakan: `INVOICE_CREATED`, `INVOICE_ISSUED`, `PAYMENT_ALLOCATED`, `INVOICE_CANCELLED`, `RECEIVABLE_WAIVED`.
- Metadata: `old_values`, `new_values`, `actor_id`, `organization_id`, `ip_address`, `timestamp`.

---

## 10. REKONSILIASI SUBLEDGER KE GENERAL LEDGER

Sistem menyediakan fungsi audit matematis otomatis:

$$\text{Saldo GL Akun 1210} = \sum_{\text{All Accounts}} (\text{Debit 1210} - \text{Credit 1210})$$
$$\text{Saldo Subledger Piutang} = \sum_{\text{All Invoices}} \text{receivables.outstanding_amount}$$
$$\text{Discrepancy (Selisih Rekonsiliasi)} = \text{Saldo GL Akun 1210} - \text{Saldo Subledger Piutang}$$

Jika $\text{Discrepancy} \ne 0.00$, sistem menerbitkan peringatan integritas (*Reconciliation Discrepancy Alert*) dan memblokir penutupan periode fiskal (`FiscalPeriod close`).

---

## 11. SUBPHASE IMPLEMENTATION BREAKDOWN & ROADMAP

Implementasi Phase 8 dirancang menjadi 9 subfase berurutan (*incremental delivery*):

```text
P8.0: Baseline Verification & Environment Setup
  │
  ▼
P8.1: Master Data & Tariff Engine (BillingType, TariffVersion)
  │
  ▼
P8.2: Invoice Lifecycle & Numbering Engine (Draft -> Issued)
  │
  ▼
P8.3: Append-Only Receivables Subledger (ReceivableLedgerEntry)
  │
  ▼
P8.4: Payment Receipt & Allocation Engine (1:1, 1:N, N:1, Partial)
  │
  ▼
P8.5: Overpayment Protection & Unapplied Cash Integration (Account 2200)
  │
  ▼
P8.6: Deterministic Bank Matching & Auto-Post Eligibility Policy Update
  │
  ▼
P8.7: Accounting Core Integration, Subledger-to-GL Reconciliation & Period Lock
  │
  ▼
P8.8: Golden Gate Test Suite, Concurrency & Adversarial Verification
```

---

## 12. KRITERIA PENERIMAAN (ACCEPTANCE GATES)

Subphase Phase 8 dinyatakan selesai jika:
1. Seluruh skenario alokasi (1:1, 1:N, N:1, parsial, dan overpayment) lulus 100% pada pengujian unit dan PostgreSQL.
2. Tidak ada saldo tagihan yang dapat bernilai negatif (`outstanding_amount < 0`).
3. Seluruh pelunasan piutang terjurnal secara seimbang (`Debit Bank` = `Kredit Piutang` + `Kredit Unapplied Cash`).
4. Invarian Maker-Checker dan isolasi multi-tenant terbukti 100% pada adversarial test.
5. Rekonsiliasi saldo Subledger Piutang terhadap GL Akun `1210` menghasilkan selisih tepat **Rp 0,00**.
