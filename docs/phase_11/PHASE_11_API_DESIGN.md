# DOKUMEN DESAIN KONTRAK API (API DESIGN & SPECIFICATIONS)
## PHASE 11 — OFFICIAL FINANCIAL REPORTING, DRILL-DOWN & EXPORT ENGINE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Date:** 4 Desember 2026  
**Document Code:** API-PHASE-11-CONTRACT  
**Standards:** RESTful JSON API, Laravel Sanctum Bearer Token, Strict `TenantContext`, RBAC Fail-Closed  

---

## 1. MATRIKS PERMISSION RBAC PHASE 11

Berbasis permission kanonikal di `Permission.php` & `RbacSeeder.php`:

| Aksi / Endpoint Group | Permission Wajib | Role Diizinkan |
| :--- | :--- | :--- |
| Lihat 12 Laporan & Unified Drill-Down (`GET /api/v1/reports/...`) | `report.view` *(plus izin domain eksisting pada endpoint subledger P8/P9)* | `SUPER_ADMIN`, `ACCOUNTING_ADMIN`, `ACCOUNTING_OPERATOR`, `RECONCILER`, `APPROVER`, `REPORT_VIEWER`, `AUDITOR` |
| Ekspor Laporan ke **PDF** / **Excel (`.xlsx`)** (`GET /api/v1/reports/{reportType}/export` atau `?format=pdf|xlsx`) | **`report.export`** *(fail-closed ketat!)* | `SUPER_ADMIN`, `ACCOUNTING_ADMIN`, `REPORT_VIEWER`, `AUDITOR` *(DITOLAK 403 bagi `ACCOUNTING_OPERATOR`, `RECONCILER`, `APPROVER`)* |

---

## 2. KATALOG ENDPOINT API PHASE 11 (`/api/v1/reports/...`)

```text
/api/v1/reports
├── GET /dashboard                       # #1 Dashboard Eksekutif (as_of_date, fiscal_period_id)
├── GET /bank-book                       # #2 Buku Bank (bank_account_id, date_from, date_to, fiscal_period_id, direction)
├── GET /general-journal                 # #3 Jurnal Umum (date_from, date_to, fiscal_period_id, entry_type, account_id, source_type)
├── GET /general-ledger                  # #4 Buku Besar (account_id, date_from, date_to, fiscal_period_id, counterparty_id, fund_id, program_id)
├── GET /trial-balance                   # #5 Trial Balance (date_from, date_to, fiscal_period_id, include_zero_balance)
├── GET /receivables                     # #6 Laporan Piutang Madrasah (as_of_date, counterparty_id, billing_type_id, status)
├── GET /receivable-aging                # #7 Aging Piutang (Existing P8.7 — diperluas dukungan export)
├── GET /receivable-aging/detail         # #7 Detail Aging Piutang (Existing P8.7)
├── GET /subledger-reconciliation        # Integritas Piutang 1210 (Existing P8.7)
├── GET /fund-allocations                # #8 Laporan Alokasi & Realisasi Dana (as_of_date, fund_id, fund_type, program_id)
├── GET /fund-gl-reconciliation          # Integritas Dana 21xx (Existing P9.7)
├── GET /fund-position                   # Posisi Dimensional Dana (Existing P9.7)
├── GET /bank-reconciliations            # #9 Ringkasan Rekonsiliasi Bank Lintas Rekening (fiscal_period_id, bank_account_id, status)
├── GET /balance-sheet                   # #10 Neraca / Balance Sheet (as_of_date, fiscal_period_id, include_zero_balance)
├── GET /cash-flow                       # #11 Laporan Arus Kas (date_from, date_to, fiscal_period_id, bank_account_id)
├── GET /real-cash-breakdown             # #12 Laporan Rincian Kas Riil (as_of_date, bank_account_id, fund_id, program_id)
├── GET /drill-down                      # Unified Forensic Drill-Down (target_type=account|journal_entry|journal_line|bank_transaction|fund|receivable, target_id, date_from, date_to)
└── GET /{reportType}/export             # Ekspor Resmi PDF / Excel (?format=pdf|xlsx + parameter filter laporan terkait; wajib permission report.export)
```

---

## 3. STANDARISASI PARAMETER & RESPONS

### 3.1 Parameter Filter Standar (`ReportFilterDTO`)
- `fiscal_period_id`: `integer|nullable` — bila diisi, otomatis mengisi rentang `[period.start_date, period.end_date]` dan `as_of_date = period.end_date` (kecuali override eksplisit dalam batas periode).
- `date_from` & `date_to`: `Y-m-d` (`date_to >= date_from`, selisih ditolak HTTP 422 `INVALID_REPORT_FILTER`).
- `as_of_date`: `Y-m-d` (default: tanggal hari ini atau `period.end_date`).
- `account_id`, `bank_account_id`, `counterparty_id`, `fund_id`, `program_id`: `integer|nullable` — **wajib milik organisasi aktif (`TenantContext`)**; ID milik organisasi lain wajib ditolak **HTTP 403 `CROSS_TENANT_VIOLATION`**.

### 3.2 Standardized Export Headers (`GET /api/v1/reports/{reportType}/export`)
- `?format=xlsx`:
  - `Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`
  - `Content-Disposition: attachment; filename="maarif-{reportType}-{timestamp}.xlsx"`
- `?format=pdf`:
  - `Content-Type: application/pdf`
  - `Content-Disposition: attachment; filename="maarif-{reportType}-{timestamp}.pdf"`
- Mencatat entri audit `AuditService::log(action: 'REPORT_EXPORTED', ...)` berisi `report_type`, `format`, `filters`, `user_id`, dan `organization_id`.

### 3.3 Standardized Error Codes
- `401 Unauthorized`: Token Sanctum tidak ada/tidak valid.
- `403 Forbidden`: `CROSS_TENANT_VIOLATION` atau kurang permission `report.view` / `report.export`.
- `422 Unprocessable Entity`: `INVALID_REPORT_FILTER`, `UNSUPPORTED_EXPORT_FORMAT`.
