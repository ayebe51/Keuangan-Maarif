# DOKUMEN DESAIN KONTRAK API (API DESIGN & SPECIFICATIONS)
## PHASE 9 — FUND / ALLOCATION SUBLEDGER & RESTRICTED FUND GOVERNANCE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED API SPECIFICATION (NO ENDPOINTS IMPLEMENTED)  
**Date:** 2 Desember 2026  
**Document Code:** API-PHASE-9-CONTRACT  
**Standards:** RESTful JSON API, Laravel Sanctum Bearer Token, Strict Tenant-Scoped, RBAC Fail-Closed  

---

## 1. PRINSIP UMUM & KONVENSI KONTRAK API

1. **Autentikasi & Tenant Scoping Wajib:**
   - Seluruh endpoint berada di bawah prefix `/api/v1` dengan middleware `auth:sanctum` dan `tenant.require`.
   - Upaya mengakses resource (`Fund`, `FundAllocation`, `FundCommitment`, `FundRealization`, `FundReturn`) milik organisasi lain wajib ditolak `403 Forbidden` (`CROSS_TENANT_VIOLATION`) atau `404 Not Found` (fail-closed, zero data leak).
2. **Remediasi Celah Keamanan Baseline (`FundController` Zero-RBAC):**
   - Audit baseline `P9.0` menemukan bahwa `FundController.php` Phase 4 belum melakukan pengecekan permission Spatie apa pun.
   - Pada Phase 9, **SETIAP endpoint Fund wajib memeriksa permission RBAC secara eksplisit** (mengikuti pola Phase 8 `ReceivableWaiverController` & `ReceivableController`: cek permission kanonikal + granular).
3. **Strict Maker-Checker (DEC-002):**
   - Seluruh endpoint approval (`approve` pada alokasi, komitmen, realisasi, pengembalian) menolak *self-approval* (`actor.id === record.created_by`) dengan HTTP `403 Forbidden` (`FUND_SELF_APPROVAL_VIOLATION`) — **tanpa bypass SuperAdmin**.
4. **Idempotency Control:**
   - Endpoint mutasi finansial (`POST` alokasi, komitmen, realisasi, pengembalian) mendukung header `Idempotency-Key: <UUIDv4>` yang terikat unik per organisasi di PostgreSQL.
5. **Presisi Moneter String Desimal:**
   - Seluruh input dan output nominal moneter divalidasi sebagai string numerik presisi 2 desimal (contoh: `"6069000.00"`), selaras dengan Phase 8 (`regex:/^\d+(\.\d{1,2})?$/`).

---

## 2. MATRIKS PERMISSION RBAC PHASE 9

Berdasarkan `Permission::ALL_PERMISSIONS` (`fund.view`, `fund.allocate`, `fund.realize`, `fund.return`) dan penambahan granular yang aman (*backward-compatible*):

| Aksi / Endpoint Group | Permission Granular (Usulan) | Fallback Kanonikal Eksisting | Role Diizinkan |
| :--- | :--- | :--- | :--- |
| Lihat Fund, Alokasi, Ledger, Posisi, Rekonsiliasi | `fund.view` | `fund.view` / `report.view` / `audit.view` | `SUPER_ADMIN`, `ACCOUNTING_ADMIN`, `ACCOUNTING_OPERATOR`, `RECONCILER`, `APPROVER`, `REPORT_VIEWER`, `AUDITOR` |
| Kelola Master Fund (Create/Update/Close) | `fund.manage` | `master_data.manage` + `coa.manage` | `SUPER_ADMIN`, `ACCOUNTING_ADMIN` |
| Buat & Ajukan Draf Alokasi / Komitmen | `fund.allocate` | `fund.allocate` | `SUPER_ADMIN`, `ACCOUNTING_ADMIN`, `ACCOUNTING_OPERATOR` |
| Buat & Ajukan Draf Realisasi Pencairan | `fund.realize` | `fund.realize` | `SUPER_ADMIN`, `ACCOUNTING_ADMIN`, `ACCOUNTING_OPERATOR` |
| Buat & Ajukan Draf Pengembalian Dana | `fund.return` | `fund.return` | `SUPER_ADMIN`, `ACCOUNTING_ADMIN`, `ACCOUNTING_OPERATOR` *(via update seeder)* |
| Setujui / Tolak Alokasi, Komitmen, Realisasi, Pengembalian | `fund.approve` | `journal.approve` | `APPROVER`, `ACCOUNTING_ADMIN` *(hanya jika $\ne$ Maker)* |
| Reverse Alokasi / Realisasi / Pengembalian Posted | `fund.reverse` | `journal.reverse` | `ACCOUNTING_ADMIN`, `SUPER_ADMIN` |

> **Catatan Audit Baseline:** Pada `RbacSeeder.php` saat ini, role `APPROVER` belum memiliki permission `fund.view` maupun `fund.approve`, dan `ACCOUNTING_OPERATOR` belum memiliki `fund.return`. Update `RbacSeeder.php` dijadwalkan pada Subfase `P9.1`.

---

## 3. KATALOG ENDPOINT API PHASE 9

```text
/api/v1
├── 1. Master Fund (Upgraded from Phase 4)
│   ├── GET    /funds
│   ├── POST   /funds
│   ├── GET    /funds/{id}
│   ├── PUT    /funds/{id}
│   ├── DELETE /funds/{id}                           # Blocked if active balance/allocations exist
│   ├── POST   /funds/{id}/close                     # Official fund closure (committed=0, available=0)
│   ├── GET    /funds/{id}/summary                   # Preserved Phase 4 summary + GL balance
│   └── GET    /funds/{id}/ledger                    # Append-only FundLedgerEntry history
│
├── 2. Fund Allocations (Maker-Checker & GL-Integrated)
│   ├── GET    /fund-allocations
│   ├── POST   /fund-allocations                     # Create DRAFT allocation
│   ├── GET    /fund-allocations/{id}
│   ├── POST   /fund-allocations/{id}/submit         # DRAFT -> PENDING_APPROVAL
│   ├── POST   /fund-allocations/{id}/approve        # PENDING -> ACTIVE + Post GL (Maker != Checker)
│   ├── POST   /fund-allocations/{id}/reject         # PENDING -> REJECTED (requires reason)
│   └── POST   /fund-allocations/{id}/reverse        # ACTIVE -> REVERSED (only if committed=0 & disbursed=0)
│
├── 3. Fund Commitments (Non-GL Encumbrance)
│   ├── GET    /fund-commitments
│   ├── POST   /fund-commitments                     # Create DRAFT commitment
│   ├── GET    /fund-commitments/{id}
│   ├── POST   /fund-commitments/{id}/approve        # DRAFT -> ACTIVE (locks available_amount)
│   └── POST   /fund-commitments/{id}/release        # Release unused commitment back to available
│
├── 4. Fund Realizations (Disbursement — GL-Integrated)
│   ├── GET    /fund-realizations
│   ├── POST   /fund-realizations                    # Create DRAFT realization (direct or from_committed)
│   ├── GET    /fund-realizations/{id}
│   ├── POST   /fund-realizations/{id}/submit        # DRAFT -> PENDING_APPROVAL
│   ├── POST   /fund-realizations/{id}/approve       # PENDING -> POSTED + GL Dr 21xx / Cr Bank
│   ├── POST   /fund-realizations/{id}/reject        # PENDING -> REJECTED
│   ├── POST   /fund-realizations/{id}/reverse       # POSTED -> REVERSED + GL Reversal
│   └── POST   /fund-realizations/match-bank         # Deterministic matching Bank OUT -> FundAllocation
│
├── 5. Fund Returns (LPJ Sisa Dana — GL-Integrated)
│   ├── GET    /fund-returns
│   ├── POST   /fund-returns                         # Create DRAFT return (requires fund_realization_id)
│   ├── GET    /fund-returns/{id}
│   ├── POST   /fund-returns/{id}/submit
│   ├── POST   /fund-returns/{id}/approve            # PENDING -> POSTED + GL Dr Bank / Cr 21xx
│   ├── POST   /fund-returns/{id}/reject
│   └── POST   /fund-returns/{id}/reverse            # POSTED -> REVERSED
│
└── 6. Laporan Posisi Dana & Rekonsiliasi Subledger-to-GL
    ├── GET    /reports/fund-position                # Dimensional Fund × BankAccount × Program (Rincian Kas Riil)
    └── GET    /reports/fund-gl-reconciliation       # Read-only Fund Subledger vs GL 21xx tie-out
```

---

## 4. SPESIFIKASI PAYLOAD ENDPOINT KUNCI

### 4.1 `POST /api/v1/fund-allocations` (Create Draft Allocation)
- **Permission:** `fund.allocate`
- **Headers:** `Idempotency-Key` (opsional/rekomendasi)
- **Request Body:**
  ```json
  {
    "fund_id": 1,
    "allocation_date": "2026-03-05",
    "source_type": "cash_receipt",
    "bank_account_id": 2,
    "source_account_id": 5,
    "allocated_amount": "25000000.00",
    "reference_document": "SK-ALOKASI-MODUL-II-2026",
    "description": "Alokasi Operasional Modul II 2025/2026 dari setoran madrasah"
  }
  ```
- **Response `201 Created`:**
  ```json
  {
    "message": "Draf alokasi dana berhasil dibuat.",
    "data": {
      "id": 10,
      "allocation_number": "FAL/LPM/1/2026/03/00001",
      "fund_id": 1,
      "fiscal_period_id": 1,
      "allocation_date": "2026-03-05",
      "source_type": "cash_receipt",
      "allocated_amount": "25000000.00",
      "committed_amount": "0.00",
      "disbursed_amount": "0.00",
      "returned_amount": "0.00",
      "available_amount": "25000000.00",
      "status": "draft",
      "posted_journal_entry_id": null
    }
  }
  ```

### 4.2 `POST /api/v1/fund-realizations` & `POST /api/v1/fund-realizations/{id}/approve`
- **Request Body (`POST /api/v1/fund-realizations`):**
  ```json
  {
    "fund_allocation_id": 10,
    "fund_commitment_id": 3,
    "from_committed": true,
    "realization_date": "2026-03-12",
    "bank_account_id": 2,
    "counterparty_id": 14,
    "amount": "6069000.00",
    "reference_document": "BKK-MODUL-II-012",
    "description": "Penyaluran Alokasi Ops Modul II 2025/2026 — FK2MI Bantarsari"
  }
  ```
- **Error Responses Terstandarisasi:**
  - `403 Forbidden`: `CROSS_TENANT_VIOLATION`, `FUND_SELF_APPROVAL_VIOLATION`, atau lack of RBAC permission.
  - `409 Conflict`: `CLOSED_FISCAL_PERIOD`, `INVALID_FUND_WORKFLOW_STATE`.
  - `422 Unprocessable Entity`: `NEGATIVE_FUND_BALANCE` (mengembalikan `fund_code`, `attempted_amount`, `available_amount`), `FUND_COMMITMENT_EXCEEDED`, `EXCESSIVE_FUND_RETURN`.

### 4.3 `GET /api/v1/reports/fund-gl-reconciliation?as_of_date=2026-03-31`
- **Permission:** `fund.view` (atau `report.view` / `audit.view`)
- **Response `200 OK`:**
  ```json
  {
    "organization_id": 1,
    "as_of_date": "2026-03-31",
    "reconciliation_status": "BALANCED",
    "summary": {
      "total_gl_control_balance": "16500000.00",
      "total_fund_subledger_balance": "16500000.00",
      "total_cached_allocation_balance": "16500000.00",
      "total_discrepancy": "0.00",
      "is_balanced": true
    },
    "by_control_account": [
      {
        "account_id": 11,
        "account_code": "2110",
        "account_name": "Alokasi Operasional Modul",
        "gl_balance": "16500000.00",
        "subledger_balance": "16500000.00",
        "variance": "0.00",
        "is_balanced": true
      }
    ],
    "exceptions": [],
    "verified_at": "2026-12-02T01:30:00+00:00"
  }
  ```

### 4.4 `GET /api/v1/reports/fund-position?as_of_date=2026-03-31&fund_id=&bank_account_id=&program_id=`
- **Tujuan:** Proyeksi dimensional *Fund × BankAccount × Program* sebagai fondasi data laporan **`RINCIAN KAS RIIL`** (Phase 11).
- **Output:** Memuat `by_fund`, `by_bank_account`, matriks silang `fund_x_bank_matrix`, serta `totals` (`allocated`, `committed`, `disbursed`, `returned`, `net_realized`, `gl_carrying_balance`, `available_balance`).

---

## 5. STRATEGI TRANSISI ENDPOINT LEGACY PHASE 4

Empat endpoint aksi lama pada `FundController`:
- `POST /api/v1/funds/{id}/allocate`
- `POST /api/v1/funds/allocations/{allocationId}/commit`
- `POST /api/v1/funds/allocations/{allocationId}/disburse`
- `POST /api/v1/funds/allocations/{allocationId}/return`

**Rencana Tata Kelola (lihat Keputusan Terbuka `TD-F03`):**
- **Opsi Rekomendasi:** Deprekasi terkontrol (*soft-deprecation* dengan pemblokiran mutasi langsung tanpa GL/Maker-Checker atau dialihkan secara konsisten ke workflow Phase 9) + memperbarui 2 test legacy di `MasterDataTest.php` agar mematuhi RBAC & Maker-Checker Phase 9, sehingga **tidak ada pintu belakang (*backdoor*)** yang memungkinkan mutasi `fund_allocations` tanpa jurnal GL dan tanpa persetujuan Checker!
