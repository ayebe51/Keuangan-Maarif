# DOKUMEN RENCANA ARSITEKTUR (ARCHITECTURE PLAN)
## PHASE 10 — BANK RECONCILIATION & STATEMENT-TO-LEDGER CONTROL
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / FOR PROJECT OWNER REVIEW ONLY (NO APPLICATION CODE)  
**Date:** 2 Desember 2026  
**Document Code:** ARC-PHASE-10-PLAN  
**Parent Baseline:** Phase 9 Final Sign-Off (`docs/phase_9/PHASE_9_FINAL_SIGN_OFF_REPORT.md`, commit `eff897a`)

---

## 1. EXECUTIVE SUMMARY

Phase 10 membangun domain **`app/Domain/Reconciliation/`** secara penuh di atas fondasi `BankImport`/`BankTransaction` (Phase 5), `BusinessTransaction` (Phase 6–7), dan **Single Accounting Core (`JournalPostingService`)** (Phase 3 & 7), serta menyempurnakan tabel scaffold Phase 1 (`reconciliations`, `reconciliation_items`) secara non-destruktif.

Prinsip arsitektur utama Phase 10:
1. **Zero Second GL Engine:** Rekonsiliasi bank adalah lapisan kontrol *statement-to-ledger*; setiap penyesuaian akuntansi (*unrecorded bank fee*, *bank interest*) **wajib** diterbitkan melalui `JournalPostingService` dan ditautkan ke `journal_entry_sources(source_type = 'reconciliation_adjustment')`.
2. **Pure BCMath & Zero Float:** Seluruh kalkulasi saldo pembuka, total debet/kredit bank, total debit/kredit buku, agregasi L3, dan `unexplained_difference` menggunakan `Money` / `BCMath` skala 2 desimal (`DECIMAL(18,2)`), sekaligus meremediasi `RunningBalanceValidator` (`GAP-R04`).
3. **Strict Maker-Checker (`DEC-002`) & Finalization Immutability:** `RECONCILER` menjalankan matching & menyusun rekonsiliasi (`draft` $\rightarrow$ `in_progress` $\rightarrow$ `pending_approval`); `APPROVER` / `ACCOUNTING_ADMIN` ($\ne$ Maker, tanpa bypass SuperAdmin) menyetujui exception dan memfinalisasi rekonsiliasi (`completed`). Rekonsiliasi berstatus `completed` bersifat **immutable** di level aplikasi dan PostgreSQL trigger, kecuali dibuka kembali secara resmi melalui `reopen()` dengan alasan audit eksplisit.
4. **Strict Anti-Double-Matching + L3 Support:** Menggunakan `reconciliation_match_groups` dan penguncian baris pesimis (`FOR UPDATE`) untuk mencegah satu `BankTransaction` atau `JournalLine` diklaim melebihi nominalnya pada satu atau banyak sesi rekonsiliasi.

---

## 2. ARSITEKTUR 6 LAPISAN (SIX-LAYER SEPARATION OF CONCERNS)

```text
┌──────────────────────────────────────────────────────────────────────────────┐
│                     PHASE 10: BANK RECONCILIATION DOMAIN                     │
│                                                                              │
│  ┌──────────────────────┐    ┌───────────────────────┐    ┌───────────────┐  │
│  │ 1. Session & Balance │───►│ 2. L1–L4 Matching     │───►│ 3. Exception &│  │
│  │    Snapshot Engine   │    │    Engine             │    │   Adjustment  │  │
│  │  - Statement Summary │    │  - L1 Exact (Auto)    │    │   Engine      │  │
│  │  - Ledger Resolver   │    │  - L2 Strong (Suggest)│    │  - Timing/Err │  │
│  │  - Formula Tie-Out   │    │  - L3 Aggregate (N:M) │    │  - GL Adjust  │  │
│  │  - BCMath Validator  │    │  - L4 Manual Match    │    │  - SoD Gate   │  │
│  └──────────────────────┘    └───────────┬───────────┘    └───────┬───────┘  │
│                                          │                        │          │
│                                          ▼                        ▼          │
│  ┌────────────────────────────────────────────────────────────────────────┐  │
│  │ 4. Finalization, Immutable Snapshot & Report Layer                     │  │
│  │  - Maker-Checker Submit → Approve/Finalize → Reopen (Audited)          │  │
│  │  - ReconciliationReportService (Bank Statement vs Ledger + Drill-Down) │  │
│  │  - Period Close Gate Integration (FiscalPeriodService::closePeriod)    │  │
│  └───────────────────────────────────────┬────────────────────────────────┘  │
└──────────────────────────────────────────┼───────────────────────────────────┘
                                           │ (Read Posted Ledger / Post Adjustments)
                                           ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                  5. SINGLE ACCOUNTING CORE & BANK SUBSYSTEM                  │
│  - BankAccount, BankImport, BankTransaction (Phase 4–5)                      │
│  - BusinessTransaction, AccountMappingResolver (Phase 6–7)                   │
│  - JournalEntry, JournalLine, JournalPostingService, JournalEntrySource      │
│  - FiscalPeriodService (OPEN / SOFT_CLOSE / CLOSED + lockForUpdate)          │
└──────────────────────────────────────────┬───────────────────────────────────┘
                                           ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                 6. AUDIT TRAIL & SECURITY BOUNDARY LAYER                     │
│  - AuditService + Append-Only reconciliation_events                          │
│  - TenantContext & BelongsToTenant (Strict Organization Isolation)           │
│  - Spatie RBAC Fail-Closed + Maker-Checker DEC-002 (Zero SuperAdmin Bypass)  │
└──────────────────────────────────────────────────────────────────────────────┘
```

---

## 3. STRUKTUR MODUL `backend/app/Domain/Reconciliation/`

```text
app/Domain/Reconciliation/
├── DTOs/
│   ├── CreateReconciliationDTO.php
│   ├── ReconciliationBalanceSummaryDTO.php
│   ├── MatchSuggestionDTO.php
│   ├── ManualMatchDTO.php
│   ├── AggregateMatchDTO.php
│   └── ReconcilingItemDTO.php
├── Enums/
│   ├── ReconciliationStatus.php          # draft, in_progress, pending_approval, completed, rejected, cancelled
│   ├── MatchLevel.php                    # L1, L2, L3, L4
│   ├── ReconciliationItemType.php        # matched_pair, deposit_in_transit, outstanding_check,
│   │                                     # bank_fee_unrecorded, bank_interest_unrecorded,
│   │                                     # timing_difference, bank_error, book_error, excluded
│   ├── ReconciliationMatchStatus.php     # suggested, matched, pending_approval, approved_exception, rejected, unmatched
│   └── ReconciliationEventType.php       # SESSION_CREATED, AUTO_MATCH_RUN, ITEM_MATCHED, ITEM_UNMATCHED,
│                                         # EXCEPTION_CREATED, EXCEPTION_APPROVED, ADJUSTMENT_POSTED,
│                                         # SUBMITTED, COMPLETED, REJECTED, REOPENED
├── Exceptions/
│   ├── ReconciliationImbalanceException.php          # Finalisasi ditolak karena unexplained_difference != 0.00
│   ├── ReconciliationSelfApprovalException.php       # DEC-002 Maker == Checker (HTTP 403)
│   ├── DuplicateBankReconciliationException.php      # Sesi aktif/selesai ganda untuk bank + periode yang sama (HTTP 409)
│   ├── AlreadyReconciledTransactionException.php     # BankTransaction / JournalLine sudah terpakai (HTTP 422)
│   ├── ImmutableReconciliationException.php          # Upaya ubah/hapus rekonsiliasi completed (HTTP 403)
│   ├── InvalidReconciliationWorkflowException.php    # Transisi state ilegal (HTTP 422)
│   ├── AggregateMatchImbalanceException.php          # L3 SUM(bank) != SUM(ledger) (HTTP 422)
│   └── BankReconciliationPeriodCloseException.php    # Period close diblokir karena rekonsiliasi bank belum beres (HTTP 422)
├── Models/
│   ├── Reconciliation.php
│   ├── ReconciliationMatchGroup.php
│   ├── ReconciliationItem.php
│   └── ReconciliationEvent.php           # Append-only immutable event log
└── Services/
    ├── ReconciliationNumberAllocator.php        # pg_advisory_xact_lock (REC/LPM/{org}/{YYYY}/{MM}/{seq})
    ├── ReconciliationLedgerResolver.php         # Read-only Statement & GL Book balance calculator (pure BCMath)
    ├── ReconciliationSessionService.php         # Create, refresh balances, submit, approve/finalize, reject, reopen
    ├── ReconciliationMatchingEngine.php         # Deterministic L1 Exact auto-match + L2 Strong & L3 Composite suggester
    ├── ReconciliationItemService.php            # Confirm L2/L3, execute L4 manual match, unmatch, add/remove items
    ├── ReconciliationExceptionService.php       # Reconciling items governance + adjustment journal via JournalPostingService
    ├── ReconciliationReportService.php          # Official Bank Reconciliation Statement + full drill-down to Raw Bank Row
    └── ReconciliationPeriodCloseGuard.php       # Gate dipanggil oleh FiscalPeriodService::closePeriod()
```

---

## 4. CANONICAL LOCK ORDERING (DEADLOCK PREVENTION)

Untuk menjamin bebas *deadlock* pada transaksi paralel PostgreSQL 16.11, seluruh service di `app/Domain/Reconciliation/` wajib mengunci baris dalam urutan kanonikal berikut:
1. `fiscal_periods` (`ensureDateInOpenPeriod(..., lockForUpdate: true)`)
2. `bank_accounts` (`WHERE id = ? FOR UPDATE`)
3. `reconciliations` (`WHERE id = ? FOR UPDATE`)
4. `reconciliation_match_groups` (jika L3, `ORDER BY id FOR UPDATE`)
5. `bank_transactions` (`WHERE id IN (...) ORDER BY id FOR UPDATE`)
6. `journal_lines` (`WHERE id IN (...) ORDER BY id FOR UPDATE`)
7. `journal_entries` (melalui `JournalPostingService` jika membuat adjustment journal)

---

## 5. STATE MACHINE REKONSILIASI BANK

```mermaid
stateDiagram-v2
    [*] --> DRAFT : RECONCILER buat sesi (BankAccount + FiscalPeriod)
    DRAFT --> IN_PROGRESS : Jalankan Auto-Match L1 / Tambah Match / Item
    DRAFT --> CANCELLED : Batalkan sesi kosong
    IN_PROGRESS --> PENDING_APPROVAL : Submit untuk approval (unexplained_difference = 0.00 & 0 unapproved exceptions)
    IN_PROGRESS --> CANCELLED : Batalkan sebelum finalisasi (melepas lock transaksi)
    PENDING_APPROVAL --> COMPLETED : APPROVER approve & finalize (Maker != Checker, IMMUTABLE!)
    PENDING_APPROVAL --> REJECTED : APPROVER tolak (wajib reason)
    REJECTED --> IN_PROGRESS : RECONCILER revisi match/exception
    COMPLETED --> IN_PROGRESS : Authorized Reopen (wajib reason + period OPEN + audit trail)
    CANCELLED --> [*]
```

---

## 6. INTEGRASI DENGAN DOMAIN EKSISTING & BACKWARD COMPATIBILITY

1. **Remediasi `BankTransactionStatus` (`GAP-R02`):** Menambahkan kolom khusus `reconciliation_status` (`unreconciled`, `suggested`, `matched`, `reconciled`, `excluded`) pada `bank_transactions` (default `'unreconciled'`) DAN menambahkan case `CLASSIFIED = 'classified'` pada `BankTransactionStatus` agar **0% konflik** dengan 220 baris `'classified'` di live DB maupun seluruh test Phase 5–9.
2. **Single Accounting Core (`JournalPostingService`):** Penyesuaian bank fee / bank interest dibuat melalui `ReconciliationExceptionService::postAdjustmentJournal()` yang membuat `JournalEntry` berimbang melalui `JournalPostingService::createDraft()` + `post()`, menautkan `JournalEntrySource(source_type = 'reconciliation_adjustment')`, dan langsung menautkan baris jurnal kas/bank yang baru terposting ke `ReconciliationItem` secara atomik!
3. **Integrasi `FiscalPeriodService::closePeriod()` (`GAP-R06`):** Menambahkan gate ke-3 setelah Receivable (`1210`) dan Fund (`21xx`), yakni `ReconciliationPeriodCloseGuard::assertPeriodReadyToClose()`, yang memastikan tidak ada rekonsiliasi bank yang masih terbuka/tidak seimbang (`unexplained_difference != 0.00`) maupun exception yang belum disetujui, tanpa memutus kompatibilitas test Phase 1–9 yang tidak membuka sesi rekonsiliasi (kebijakan strict vs opt-in didokumentasikan pada `AD-R01` di `PHASE_10_OPEN_DECISIONS.md`).
