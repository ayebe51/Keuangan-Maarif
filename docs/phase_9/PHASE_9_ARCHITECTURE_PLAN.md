# DOKUMEN RENCANA ARSITEKTUR (ARCHITECTURE PLAN)
## PHASE 9 — FUND / ALLOCATION SUBLEDGER & RESTRICTED FUND GOVERNANCE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / FOR PROJECT OWNER REVIEW ONLY (NO APPLICATION CODE)  
**Date:** 2 Desember 2026  
**Document Code:** ARC-PHASE-9-PLAN  
**Parent Baseline:** Phase 8 Final Sign-Off (`docs/phase_8/PHASE_8_FINAL_SIGN_OFF_REPORT.md`, commit `0d867b8`)  

---

## 1. EXECUTIVE SUMMARY

Dokumen Rencana Arsitektur ini menetapkan cetak biru teknis, batas domain (*domain boundary*), pola integrasi, dan mekanisme pengamanan untuk **Phase 9 — Fund / Allocation Subledger & Restricted Fund Governance**.

Berbeda dengan Phase 8 (yang membangun modul piutang nyaris dari nol), Phase 9 mewarisi *scaffold* awal dari Phase 4 (`Fund`, `FundAllocation`, `FundService`, `FundController`) serta jalur *posting matrix* parsial dari Phase 7 (`PostingCategory::ALLOCATION_DISBURSEMENT`). Hasil audit baseline (`P9_0_BASELINE_REPORT.md`) mengungkap bahwa *scaffold* Phase 4 masih beroperasi sebagai **shadow subledger** yang terputus dari General Ledger, belum memiliki kontrol RBAC/Maker-Checker/row-locking, dan belum terintegrasi dengan jalur posting Phase 7.

Tujuan arsitektur Phase 9 adalah **meng-upgrade Domain Fund menjadi Buku Pembantu Dana (Fund Subledger) kelas enterprise** yang:
1. Terhubung 100% ke **Single Accounting Core** (`JournalPostingService`) — *Zero Second GL Engine*.
2. Menjamin keselarasan matematis eksak (*exact tie-out*, selisih Rp 0,00) antara **Fund Subledger** dan akun pengendali **General Ledger (`21xx`)**.
3. Menutup seluruh celah keamanan, konkurensi, dan sinkronisasi yang ditemukan pada audit baseline `P9.0`.
4. Mempertahankan *backward compatibility* terhadap 630 automated tests Phase 1–8 yang sudah lulus 100%.

---

## 2. ARSITEKTUR 6 LAPISAN (SIX-LAYER SEPARATION OF CONCERNS)

Mengikuti standar arsitektur yang telah terbukti sukses di Phase 8, Domain Fund dipisahkan secara tegas menjadi 6 lapisan tanggung jawab:

```text
┌──────────────────────────────────────────────────────────────────────────────┐
│                        PHASE 9: FUND / ALLOCATION DOMAIN                     │
│                                                                              │
│  ┌──────────────────────┐    ┌───────────────────────┐    ┌───────────────┐  │
│  │ 1. Fund Master &     │───►│ 2. Allocation &       │───►│ 3. Realization│  │
│  │    COA Policy Layer  │    │    Commitment Engine  │    │   & Return    │  │
│  │  - Fund, Program     │    │  - Maker-Checker      │    │   Engine      │  │
│  │  - Control Account   │    │  - Encumbrance Lock   │    │  - Row Lock   │  │
│  │    Mapping (21xx)    │    │  - Available Guard    │    │  - Bank Match │  │
│  └──────────────────────┘    └───────────┬───────────┘    └───────┬───────┘  │
│                                          │                        │          │
│                                          ▼                        ▼          │
│  ┌────────────────────────────────────────────────────────────────────────┐  │
│  │ 4. Append-Only Fund Subledger & Reconciliation Layer                   │  │
│  │  - FundLedgerEntry (Immutable, write-once, point-in-time queryable)    │  │
│  │  - FundGlReconciliationService (Subledger vs GL 21xx + Period Gate)    │  │
│  │  - FundPositionService (Dimensional Fund × BankAccount / Program)      │  │
│  └───────────────────────────────────────┬────────────────────────────────┘  │
└──────────────────────────────────────────┼───────────────────────────────────┘
                                           │ (Draft → Approve → Post / Reverse)
                                           ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                   5. PHASE 7: SINGLE ACCOUNTING CORE                         │
│                                                                              │
│  ┌────────────────────────────────────────────────────────────────────────┐  │
│  │ JournalPostingService & Integration Contracts                          │  │
│  │  - createDraft() / post() / postSystemAutomated() / reverse()          │  │
│  │  - FiscalPeriodService::ensureDateInOpenPeriod(..., lockForUpdate)     │  │
│  │  - FiscalPeriodService::closePeriod() [Enhanced with Fund GL Gate]     │  │
│  │  - AutoPostEligibilityPolicy [Enhanced with ALLOCATION_DISBURSEMENT]   │  │
│  │  - AccountMappingResolver::resolveFundAllocationAccount()              │  │
│  │  - JournalEntrySource (Canonical 1:1 Source Tracking)                  │  │
│  └───────────────────────────────────────┬────────────────────────────────┘  │
│                                          ▼                                   │
│  ┌────────────────────────────────────────────────────────────────────────┐  │
│  │ General Ledger (journal_entries & journal_lines)                       │  │
│  │  - 1110–1140: Kas & Bank BRI (Asset, Dr/Cr)                            │  │
│  │  - 2110/2120/21xx: Alokasi Dana Khusus (Liability/Fund, Cr/Dr)         │  │
│  │  - 2200: Unapplied Cash (ISOLATED — Strictly Phase 7/8 Receivable)     │  │
│  │  - 3100/3200/4100: Sumber Alokasi / Ekuitas / Pendapatan Terikat       │  │
│  └────────────────────────────────────────────────────────────────────────┘  │
└──────────────────────────────────────────┬───────────────────────────────────┘
                                           ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                 6. AUDIT TRAIL & SECURITY BOUNDARY LAYER                     │
│  - AuditService (Append-Only Forensic Logs)                                  │
│  - TenantContext & BelongsToTenant (Strict Organization Isolation)           │
│  - Spatie RBAC + Maker-Checker DEC-002 (Zero Self-Approval, Zero Bypass)     │
└──────────────────────────────────────────────────────────────────────────────┘
```

### 2.1 Tabel Otoritas Data 6 Lapisan

| Lapisan | Entitas Utama | Sumber Kebenaran (*Source of Truth*) | Aturan Otoritas |
| :--- | :--- | :--- | :--- |
| **1. Master & Policy** | `Fund`, `Account`, `AccountMapping`, `Program` | Definisi wadah dana, sifat restriksi, dan akun pengendali GL (`21xx`). | `ACCOUNTING_ADMIN` / `SUPER_ADMIN`. `account_id` terkunci (*immutable*) setelah ada mutasi terposting. |
| **2. Allocation & Commitment** | `FundAllocation`, `FundCommitment` | Pagu dana yang tersedia dan porsi yang dikunci untuk komitmen. | Maker mengajukan, Checker menyetujui (*Maker-Checker*). Komitmen murni memo subledger. |
| **3. Realization & Return** | `FundRealization`, `FundReturn`, `BusinessTransaction` | Dokumen pencairan dana keluar dan pengembalian sisa kas masuk. | Wajib melewati *pessimistic row lock*, cek saldo tersedia, cek periode fiskal terbuka, dan *Maker-Checker*. |
| **4. Subledger & Recon** | `FundLedgerEntry` | Histori mutasi *append-only* tak terubah untuk rekonstruksi saldo per tanggal & rekonsiliasi GL. | *Write-once* dari Domain Service; *UPDATE/DELETE* diblokir di model & DB policy. |
| **5. Single Accounting Core** | `JournalEntry`, `JournalLine`, `JournalEntrySource` | Posisi keuangan resmi pada General Ledger dan Neraca. | Eksklusif melalui `JournalPostingService`. Tidak ada *direct SQL insert* ke jurnal. |
| **6. Audit & Security** | `AuditLog`, `Permission`, `Role` | Jejak forensik aktor, timestamp, `before/after` snapshot, alasan perubahan. | Append-only via `AuditService` + RBAC fail-closed. |

---

## 3. ARSITEKTUR MODULE & SERVICE BOUNDARY (`app/Domain/Fund/`)

Struktur direktori `backend/app/Domain/Fund/` yang akan dikembangkan pada implementasi Phase 9:

```text
app/Domain/Fund/
├── DTOs/
│   ├── FundAllocationDraftDTO.php
│   ├── FundCommitmentDTO.php
│   ├── FundRealizationDTO.php
│   ├── FundReturnDTO.php
│   └── FundPositionFilterDTO.php
├── Enums/
│   ├── FundType.php                   # restricted, temporarily_restricted, unrestricted
│   ├── FundStatus.php                 # active, completed, cancelled
│   ├── FundAllocationStatus.php       # draft, pending_approval, active, completed, cancelled, reversed
│   ├── FundCommitmentStatus.php       # draft, active, partially_realized, realized, released, cancelled
│   ├── FundRealizationStatus.php      # draft, pending_approval, posted, reversed, rejected
│   ├── FundReturnStatus.php           # draft, pending_approval, posted, reversed, rejected
│   ├── FundLedgerEventType.php        # ALLOCATION_POSTED, ALLOCATION_REVERSED, COMMITMENT_CREATED,
│   │                                  # COMMITMENT_RELEASED, REALIZATION_POSTED, REALIZATION_REVERSED,
│   │                                  # RETURN_POSTED, RETURN_REVERSED, CLOSURE_REALLOCATED
│   └── FundAllocationSourceType.php   # cash_receipt, internal_earmark, opening_balance, reallocation
├── Exceptions/
│   ├── NegativeFundBalanceException.php            # (Existing — preserved!)
│   ├── FundSelfApprovalException.php               # DEC-002 Maker == Checker
│   ├── FundAccountImmutableException.php           # Larangan ubah account_id pasca posting
│   ├── FundHasActiveBalanceException.php           # Larangan hapus/tutup fund bersaldo/komitmen aktif
│   ├── ExcessiveFundReturnException.php            # Returned > Disbursed (Anti-Phantom Return)
│   ├── InvalidFundWorkflowStateException.php       # Transisi state ilegal
│   ├── FundCommitmentExceededException.php         # Realisasi > sisa komitmen
│   ├── FundGlDiscrepancyException.php              # Selisih Subledger Fund vs GL 21xx saat period close
│   └── DirectFundControlAccountPostingException.php # Proteksi posting manual ke 21xx tanpa subledger
├── Models/
│   ├── Fund.php                       # (Existing — upgraded)
│   ├── FundAllocation.php             # (Existing — upgraded)
│   ├── FundCommitment.php             # (New)
│   ├── FundRealization.php            # (New)
│   ├── FundReturn.php                 # (New)
│   └── FundLedgerEntry.php            # (New — Append-Only Immutable)
└── Services/
    ├── FundService.php                # (Existing — upgraded & backward-compatible facade/master)
    ├── FundNumberAllocator.php        # Atomic sequence generator (FAL/FCM/FRL/FRT)
    ├── FundAllocationService.php      # Draft → Submit → Approve & Post → Reverse allocation
    ├── FundCommitmentService.php      # Create → Approve/Activate → Release/Cancel commitment
    ├── FundRealizationService.php     # Draft → Approve & Post → Reverse realization (direct & from_committed)
    ├── FundReturnService.php          # Draft → Approve & Post → Reverse fund return
    ├── FundSubledgerService.php       # Append-only writer & point-in-time balance reconstructor
    ├── FundBankMatchingService.php    # Deterministic matching Bank OUT (ALLOCATION_DISBURSEMENT) → FundAllocation
    ├── FundGlReconciliationService.php # Read-only Fund Subledger vs GL 21xx tie-out & exception detector
    └── FundPositionService.php        # Dimensional Fund × BankAccount × Program summary (Rincian Kas Riil ready)
```

---

## 4. INTEGRASI DENGAN PHASE 7 & PHASE 8 (INTEGRATION CONTRACTS)

### 4.1 Penutupan Celah `ALLOCATION_DISBURSEMENT` pada Phase 7 Automation Engine
Audit baseline `P9.0` menemukan risiko kritis: `AutoPostEligibilityPolicy` dan `BusinessTransactionPostingCoordinator` saat ini dapat memposting `BusinessTransaction` bertipe `ALLOCATION_DISBURSEMENT` ke GL (`Dr 2110 / Cr Bank`) **tanpa memperbarui subledger Fund**, sehingga langsung menciptakan ketidaksinkronan GL vs Subledger dan melewati proteksi saldo negatif!

**Solusi Arsitektur Phase 9 (Mirroring pola P8.6 yang sudah teruji):**
1. **Domain Boundary Guard di `AutoPostEligibilityPolicy::evaluate()`:**
   - Tambahkan `evaluateAllocationDisbursementGate(BusinessTransaction $tx, int $orgId)`:
     - Memastikan `fund_id` dan `matched_fund_allocation_id` terisi dan tervalidasi dalam tenant yang sama.
     - Memastikan `Fund` dan `FundAllocation` berstatus `active`.
     - Memastikan `available_amount >= tx.amount` (jika kurang $\rightarrow$ `BLOCKED: NEGATIVE_FUND_BALANCE`).
     - Memastikan belum ada `FundRealization` yang sudah *posted* untuk `business_transaction_id` ini (anti-duplikat).
     - Memastikan `fund_match_status === 'EXACT_MATCH'` (jika ambigu/unmatched $\rightarrow$ `REQUIRES_HUMAN_REVIEW`).
     - Memastikan akun debit pada draft jurnal cocok dengan akun pengendali `Fund` dan `fund_id` terpasang pada `journal_lines`.
2. **Eksekusi Atomik di `AutoPostExecutionCoordinator::execute()`:**
   - Dalam transaksi DB yang sama setelah `JournalPostingService::postSystemAutomated()` berhasil, panggil `FundRealizationService::recordAutomatedRealization($tx, $postedJournal, $rule->id, $maker)` dengan `lockForUpdate()` pada `fund_allocations`, membuat `FundRealization` berstatus `posted` (`posted_by = NULL`, `posted_by_rule_id = rule_id`), memperbarui `disbursed_amount`, dan menuliskan `FundLedgerEntry`.
3. **Sinkronisasi Jalur Manual di `BusinessTransactionPostingCoordinator::approveAndPost()` & `reverse()`:**
   - Ketika human Checker menyetujui `BusinessTransaction` bertipe `ALLOCATION_DISBURSEMENT`, sistem secara atomik memvalidasi saldo dana (`lockForUpdate()`) dan mencatat `FundRealization` + `FundLedgerEntry` dalam DB transaction yang sama.
   - Ketika transaksi `ALLOCATION_DISBURSEMENT` di-`reverse()`, sistem secara atomik mereverse `FundRealization` terkait dan menulis entri `REALIZATION_REVERSED` pada subledger.

### 4.2 Perlindungan Akun Pengendali Dana (`21xx`) dari Direct Manual Journal Bypass
Seperti risiko `RSK-18` pada akun `1210` (Piutang Madrasah) di Phase 8, posting jurnal manual langsung ke akun pengendali dana (`2110`, `2120`, dst.) tanpa `fund_id` dan tanpa melewati `FundSubledgerService` akan merusak keseimbangan Subledger-to-GL.
- **Pertahanan Lapis 1 (Service Guard):** Jurnal manual bebas pada `JournalEntryController::store()` yang menyentuh akun pengendali yang terdaftar pada `funds.account_id` (atau berada di bawah parent `2100`) **wajib diblokir** (atau ditandai sebagai exception), kecuali berasal dari `FundAllocationService`, `FundRealizationService`, `FundReturnService`, `OpeningBalanceService`, atau `BusinessTransactionPostingCoordinator` (yang terikat ke subledger).
- **Pertahanan Lapis 2 (Period Close Blocker pada `FiscalPeriodService::closePeriod()`):**
  - Memperluas gate `closePeriod()` agar selain menjalankan `SubledgerGlReconciliationService` (Piutang `1210`), juga menjalankan **`FundGlReconciliationService::reconcile($orgId, $endDate, $user)`**.
  - Apabila terdapat selisih antara *Fund Subledger* dan akun GL `21xx`, penutupan periode **DIBLOKIR** dengan `FundGlDiscrepancyException` dan tercatat di `audit_logs` (`PERIOD_CLOSE_BLOCKED_FUND_DISCREPANCY`).

### 4.3 Isolasi Tegas `21xx` (Fund Allocation) vs `2200` (Unapplied Cash)
- Akun `2200` (`Unapplied Cash / Titipan Belum Teridentifikasi`) adalah wilayah eksklusif Phase 7 & Phase 8 (`UnappliedCashHandler` & `CounterpartyCreditBalance`).
- `FundService` / `AccountMappingResolver` **dilarang mengizinkan `Fund.account_id` menunjuk ke akun `2200`** maupun `1210` (Piutang). Akun target `Fund` wajib merupakan akun *postable leaf* di bawah klasifikasi Dana/Alokasi yang disetujui (default kanonikal `2110`, `2120`, atau akun `21xx` khusus yang dibuat tenant).

### 4.4 Pessimistic Locking Ordering (Deadlock Prevention)
Untuk mencegah *deadlock* pada transaksi paralel PostgreSQL 16.11, seluruh service di Phase 9 **wajib mematuhi urutan penguncian baris (*canonical lock ordering*)**:
1. `fiscal_periods` (`ensureDateInOpenPeriod(..., lockForUpdate: true)`)
2. `funds` (`WHERE id = ? FOR UPDATE`)
3. `fund_allocations` (`WHERE id = ? FOR UPDATE`)
4. `fund_commitments` (jika terlibat, `WHERE id = ? FOR UPDATE`)
5. `fund_realizations` (jika return/reversal, `WHERE id = ? FOR UPDATE`)
6. `business_transactions` (jika terhubung bank, `WHERE id = ? FOR UPDATE`)
7. `journal_entries` (melalui `JournalPostingService`)

---

## 5. STATE MACHINES (DETERMINISTIC WORKFLOW GOVERNANCE)

### 5.1 Siklus Hidup `FundAllocation`
```mermaid
stateDiagram-v2
    [*] --> DRAFT : Maker buat draf alokasi
    DRAFT --> PENDING_APPROVAL : Maker submit
    DRAFT --> CANCELLED : Maker batalkan (0 GL impact)
    PENDING_APPROVAL --> ACTIVE : Checker approve & post GL (SoD enforced)
    PENDING_APPROVAL --> REJECTED : Checker tolak (wajib reason)
    REJECTED --> DRAFT : Maker revisi
    ACTIVE --> COMPLETED : Saldo committed=0 & available=0 (atau ditutup resmi)
    ACTIVE --> REVERSED : Reversal penuh (hanya jika committed=0 & disbursed=0)
    COMPLETED --> [*]
    REVERSED --> [*]
    CANCELLED --> [*]
```

### 5.2 Siklus Hidup `FundCommitment` (Non-GL Encumbrance)
```mermaid
stateDiagram-v2
    [*] --> DRAFT : Maker ajukan komitmen
    DRAFT --> ACTIVE : Checker setujui (kunci available_amount)
    DRAFT --> CANCELLED : Dibatalkan sebelum aktif
    ACTIVE --> PARTIALLY_REALIZED : Pencairan parsial dari komitmen
    ACTIVE --> REALIZED : Pencairan penuh 100%
    ACTIVE --> RELEASED : Komitmen dilepas (available kembali)
    PARTIALLY_REALIZED --> REALIZED : Sisa komitmen dicairkan
    PARTIALLY_REALIZED --> RELEASED : Sisa komitmen yang tak terpakai dilepas
    REALIZED --> [*]
    RELEASED --> [*]
    CANCELLED --> [*]
```

### 5.3 Siklus Hidup `FundRealization` & `FundReturn`
```mermaid
stateDiagram-v2
    [*] --> DRAFT : Maker ajukan draf pencairan / pengembalian
    DRAFT --> PENDING_APPROVAL : Maker submit
    DRAFT --> CANCELLED : Dibatalkan sebelum posting
    PENDING_APPROVAL --> POSTED : Checker approve & post GL + Subledger (SoD)
    PENDING_APPROVAL --> REJECTED : Checker tolak (wajib reason)
    POSTED --> REVERSED : Reversal resmi (jurnal balik via JournalPostingService)
    REVERSED --> [*]
    CANCELLED --> [*]
```

---

## 6. STRATEGI BACKWARD COMPATIBILITY DENGAN PHASE 4

Saat ini terdapat 2 feature test di `backend/tests/Feature/MasterDataTest.php` yang memanggil `FundService` & `/api/v1/funds/...` secara langsung:
- `test_fund_allocation_and_negative_balance_guard`
- `test_fund_disbursement_guard_via_api`

**Prinsip Migrasi Tanpa Regresi:**
1. Skema tabel `funds` dan `fund_allocations` di-upgrade secara **non-destruktif** (`ALTER TABLE ADD COLUMN ...` dengan default aman), bukan `DROP/RECREATE`.
2. Endpoint Phase 4 yang sudah ada (`/api/v1/funds`, `/api/v1/funds/{id}/summary`) tetap dipertahankan dengan penambahan kontrol RBAC yang sah (`fund.view`, `fund.allocate`, `fund.realize`, `fund.return`) dan transisi terkelola menuju workflow *Maker-Checker* (keputusan transisi dicatat secara eksplisit pada `PHASE_9_OPEN_DECISIONS.md` item `TD-F03`).
3. Exception `NegativeFundBalanceException` tetap dipertahankan dengan format HTTP 422 (`error: NEGATIVE_FUND_BALANCE`) yang terdaftar di `backend/bootstrap/app.php`.
