# DOKUMEN DESAIN KONTRAK API (API DESIGN & SPECIFICATIONS)
## PHASE 10 — BANK RECONCILIATION & STATEMENT-TO-LEDGER CONTROL
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED API SPECIFICATION (NO ENDPOINTS IMPLEMENTED YET)  
**Date:** 2 Desember 2026  
**Document Code:** API-PHASE-10-CONTRACT  
**Standards:** RESTful JSON API, Laravel Sanctum Bearer Token, Strict `TenantContext`, RBAC Fail-Closed

---

## 1. MATRIKS PERMISSION RBAC PHASE 10

Berbasis permission kanonikal yang sudah ter-seed di `Permission.php` & `RbacSeeder.php`:

| Aksi / Endpoint Group | Permission Wajib | Role Diizinkan |
| :--- | :--- | :--- |
| Lihat Sesi, Item, Kandidat Unmatched, & Laporan Rekonsiliasi | `reconciliation.view` *(fallback: `report.view` / `audit.view`)* | `SUPER_ADMIN`, `ACCOUNTING_ADMIN`, `RECONCILER`, `APPROVER`, `ACCOUNTING_OPERATOR`, `REPORT_VIEWER`, `AUDITOR` |
| Buat Sesi, Jalankan Auto-Match L1/L2/L3, Konfirmasi Match, Unmatch, Buat Exception, Submit | `reconciliation.execute` | `SUPER_ADMIN`, `ACCOUNTING_ADMIN`, `RECONCILER` |
| Setujui/Tolak Exception, Posting Adjustment Journal, Finalisasi (`approve`), Reopen | `reconciliation.approve_exception` *(atau `journal.approve` untuk posting adjustment)* | `APPROVER`, `ACCOUNTING_ADMIN`, `SUPER_ADMIN` *(wajib `Maker != Checker` tanpa bypass SuperAdmin!)* |

---

## 2. KATALOG ENDPOINT API PHASE 10

```text
/api/v1/reconciliations
├── GET    /                                           # List sesi rekonsiliasi (filter bank_account_id, fiscal_period_id, status)
├── POST   /                                           # Buat sesi rekonsiliasi baru (Idempotency-Key didukung)
├── GET    /{id}                                       # Detail sesi + summary saldo Statement vs Ledger + items
├── POST   /{id}/refresh-balances                      # Hitung ulang snapshot Statement & GL Ledger (BCMath)
├── POST   /{id}/auto-match                            # Jalankan L1 Exact (auto-match) + L2 Strong & L3 Suggestions
├── GET    /{id}/unmatched                             # Daftar BankTransactions & JournalLines belum cocok
├── POST   /{id}/items/{itemId}/confirm                # Konfirmasi L2 suggestion menjadi matched
├── POST   /{id}/items/manual-match                    # L4 Manual Match 1:1 (wajib evidence)
├── POST   /{id}/items/aggregate-match                 # L3 Composite/Aggregate Match (N:1 / 1:N, exact sum check)
├── DELETE /{id}/items/{itemId}                        # Unmatch / lepas item (hanya sebelum completed)
├── POST   /{id}/exceptions                            # Tambah Reconciling Item / Exception (deposit_in_transit, outstanding_check, bank_fee, dll.)
├── POST   /{id}/exceptions/{itemId}/approve           # Checker approve exception (Maker != Checker)
├── POST   /{id}/exceptions/{itemId}/reject            # Checker reject exception (wajib reason)
├── POST   /{id}/exceptions/{itemId}/post-adjustment   # Posting Adjustment Journal ke GL via JournalPostingService (Maker != Checker)
├── POST   /{id}/submit                                # Submit sesi (wajib unexplained_difference = 0.00 & 0 pending exceptions)
├── POST   /{id}/approve                               # Checker approve & finalize sesi -> COMPLETED (IMMUTABLE, Maker != Checker)
├── POST   /{id}/reject                                # Checker reject sesi (wajib reason)
├── POST   /{id}/reopen                                # Reopen sesi COMPLETED (wajib reason & fiscal period OPEN)
├── POST   /{id}/cancel                                # Batalkan sesi DRAFT/IN_PROGRESS/REJECTED
└── GET    /{id}/report                                # Laporan Rekonsiliasi Bank resmi + full drill-down (Report -> JE -> BT -> Raw Bank Row)
```

---

## 3. SPESIFIKASI PAYLOAD KUNCI

### 3.1 `POST /api/v1/reconciliations` (Create Session)
- **Headers:** `X-Organization-Id`, `Idempotency-Key` (opsional)
- **Request Body:**
  ```json
  {
    "bank_account_id": 1,
    "fiscal_period_id": 1,
    "reconciliation_date": "2026-03-31",
    "statement_opening_balance": "72125396.20",
    "statement_ending_balance": "81197552.20",
    "notes": "Rekonsiliasi BRI Giro 308 Maret 2026"
  }
  ```
- **Catatan:** Apabila `statement_ending_balance` disediakan eksplisit dari PDF/rekening koran bank, sistem memvalidasinya terhadap `statement_opening_balance - SUM(bank_tx OUT) + SUM(bank_tx IN)` dan melaporkan setiap selisih impor (*statement completeness warning*) secara transparan tanpa koreksi diam-diam.

### 3.2 `GET /api/v1/reconciliations/{id}/report` (Bank Reconciliation Report)
- **Response `200 OK`:**
  ```json
  {
    "reconciliation": {
      "id": 1,
      "reconciliation_number": "REC/LPM/1/2026/03/00001",
      "status": "completed",
      "bank_account": { "id": 1, "bank_name": "Bank BRI", "account_number": "0106-01-000308-30-8", "coa_code": "1120" },
      "fiscal_period": { "id": 1, "code": "2026-03", "start_date": "2026-03-01", "end_date": "2026-03-31" }
    },
    "balances": {
      "statement_opening_balance": "72125396.20",
      "statement_total_debits": "5539.00",
      "statement_total_credits": "9077695.00",
      "statement_ending_balance": "81197552.20",
      "ledger_opening_balance": "72125396.20",
      "ledger_total_debits": "9077695.00",
      "ledger_total_credits": "5539.00",
      "ledger_ending_balance": "81197552.20",
      "raw_difference": "0.00",
      "adjusted_bank_balance": "81197552.20",
      "adjusted_book_balance": "81197552.20",
      "unexplained_difference": "0.00",
      "is_balanced": true
    },
    "statistics": {
      "matched_l1_count": 42,
      "matched_l2_count": 3,
      "matched_l3_groups_count": 1,
      "matched_l4_count": 0,
      "approved_exceptions_count": 0,
      "unmatched_bank_count": 0,
      "unmatched_ledger_count": 0
    },
    "matched_items": [],
    "reconciling_items": [],
    "unmatched_bank_transactions": [],
    "unmatched_journal_lines": []
  }
  ```

### 3.3 Standardized Error Codes
- `403 Forbidden`: `CROSS_TENANT_VIOLATION`, `RECONCILIATION_SELF_APPROVAL_VIOLATION`, `IMMUTABLE_RECONCILIATION_VIOLATION`
- `409 Conflict`: `DUPLICATE_BANK_RECONCILIATION`
- `422 Unprocessable Entity`: `RECONCILIATION_IMBALANCE`, `ALREADY_RECONCILED_TRANSACTION`, `AGGREGATE_MATCH_IMBALANCE`, `INVALID_RECONCILIATION_WORKFLOW`, `CLOSED_FISCAL_PERIOD`, `BANK_RECONCILIATION_PERIOD_CLOSE_BLOCKED`
