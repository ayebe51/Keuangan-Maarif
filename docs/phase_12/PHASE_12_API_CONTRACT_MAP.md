# PHASE 12 API CONTRACT MAP
## Pemetaan 232 Route Backend (`/api/v1/*`) ke Modul Frontend

**Sumber Fakta:** `php artisan route:list --path=api/v1 --json` (7 Desember 2026 — **232 route**, **33 controller**) dan `backend/bootstrap/app.php`.  
**Header Wajib (Authenticated):**
- `Authorization: Bearer <token>`
- `Accept: application/json`
- `X-Organization-ID: <org_id>` (wajib bagi `SUPER_ADMIN` pada modul `tenant.require`; opsional/terikat otomatis untuk user non-superadmin)

---

## 1. Auth & Session (`AuthController` — 4 Routes)

| Modul UI | Method & Endpoint | Fungsi |
| :--- | :--- | :--- |
| `LoginView` | `POST /api/v1/auth/login` | Login email/password → Bearer token + profil user + roles + permissions |
| `AppBootstrap` | `GET /api/v1/auth/me` | Hydrate sesi user, organisasi aktif, roles, dan permissions |
| `TenantSwitcher` | `POST /api/v1/auth/switch-organization` | Validasi pindah organisasi (khusus `SUPER_ADMIN`) |
| `Topbar / Logout` | `POST /api/v1/auth/logout` | Cabut token aktif & catat `AUTH_LOGOUT` |

---

## 2. Dashboard & 12 Laporan Keuangan Resmi (`ReportController`, `FundReportController`, `ReceivableAgingController` — 19 Routes)

| Modul UI | Method & Endpoint | Permission | Keterangan |
| :--- | :--- | :--- | :--- |
| `DashboardView` | `GET /api/v1/reports/dashboard` | `report.view` | Agregasi KPI kas/bank, piutang, dana, arus kas, status rekonsiliasi |
| `ReportBukuBank` | `GET /api/v1/reports/bank-book` | `report.view` | Buku Bank berurut saldo berjalan + tie-out GL `11xx` |
| `ReportJurnalUmum` | `GET /api/v1/reports/general-journal` | `report.view` | Jurnal Umum terfilter periode, akun, sumber |
| `ReportBukuBesar` | `GET /api/v1/reports/general-ledger` | `report.view` | Buku Besar per akun COA |
| `ReportTrialBalance` | `GET /api/v1/reports/trial-balance` | `report.view` | Neraca Saldo (`Opening`, `Mutation`, `Ending`) |
| `ReportPiutang` | `GET /api/v1/reports/receivables` | `report.view` | Ringkasan Piutang Madrasah |
| `ReportAging` | `GET /api/v1/reports/receivable-aging` & `/detail` | `report.view` | Aging Schedule piutang + rincian faktur |
| `ReportArTieOut` | `GET /api/v1/reports/subledger-reconciliation` | `report.view` | Tie-out Subledger Piutang vs GL `1210` |
| `ReportAlokasiDana` | `GET /api/v1/reports/fund-allocations` | `report.view` | Ringkasan Alokasi & Realisasi Dana |
| `ReportFundPosition` | `GET /api/v1/reports/fund-position` & `/fund-gl-reconciliation` | `report.view` | Posisi dana dimensional & tie-out GL `21xx` |
| `ReportRekonsiliasi` | `GET /api/v1/reports/bank-reconciliations` | `report.view` | Ringkasan rekonsiliasi lintas rekening |
| `ReportNeraca` | `GET /api/v1/reports/balance-sheet` | `report.view` | Neraca (Laporan Posisi Keuangan) |
| `ReportArusKas` | `GET /api/v1/reports/cash-flow` | `report.view` | Laporan Arus Kas (`D10`) |
| `ReportKasRiil` | `GET /api/v1/reports/real-cash-breakdown` | `report.view` | Rincian Kas Riil (`D12`/`AD-P04`) |
| `DrillDownDrawer` | `GET /api/v1/reports/drill-down` | `report.view` | Parameter `target_type` & `target_id` (4 level forensik) |
| `ReportExportBtn` | `GET /api/v1/reports/{reportType}/export?format=pdf\|xlsx` | **`report.export`** | Download binary `.pdf` / `.xlsx` (`Blob` response) |

---

## 3. Master Data & Periode Fiskal (`AccountController`, `BankAccountController`, `CounterpartyController`, `TransactionCategoryController`, `ProgramController`, `FiscalPeriodController`, `OpeningBalanceController` — 36 Routes)

- **COA & Mapping (`AccountController`, 6 routes):** `GET /accounts`, `GET /accounts/tree`, `POST /accounts`, `PUT /accounts/{id}`, `GET /accounts/mappings`, `POST /accounts/mappings`.
- **Rekening Bank (`BankAccountController`, 5 routes):** `apiResource /bank-accounts` (`index`, `store`, `show`, `update`, `destroy`).
- **Counterparty / Madrasah & Alias (`CounterpartyController`, 9 routes):** `apiResource /counterparties`, `GET|POST /counterparties/resolve`, `POST /counterparties/{id}/aliases`, `DELETE /counterparties/{id}/aliases/{aliasId}`.
- **Kategori Transaksi & Program (`TransactionCategoryController`, 5 routes; `ProgramController`, 5 routes):** `apiResource /transaction-categories`, `apiResource /programs`.
- **Periode Fiskal (`FiscalPeriodController`, 4 routes):** `GET /fiscal-periods`, `POST /fiscal-periods`, `POST /fiscal-periods/{id}/close`, `POST /fiscal-periods/{id}/reopen` (`reason`). Note: `409 SUBLEDGER_GL_DISCREPANCY` mengembalikan detail `reconciliation` untuk ditampilkan pada modal blocker tutup buku.
- **Saldo Awal (`OpeningBalanceController`, 3 routes):** `GET /opening-balances`, `POST /opening-balances`, `POST /opening-balances/{id}/process`.

---

## 4. Bank Import, Mutasi & Klasifikasi (`BankImportController`, `BankTransactionController`, `ClassificationRuleController`, `TransactionClassificationController` — 20 Routes)

- **Import Rekening Koran (`BankImportController`, 5 routes):** `POST /bank-imports` (`multipart/form-data`: `file`, `bank_account_id`, `sheet_name?`, `allow_duplicate_file?`), `GET /bank-imports`, `GET /bank-imports/{id}`, `GET /bank-imports/{id}/raw-sources`, `GET /bank-imports/{id}/exceptions`.
- **Mutasi Bank (`BankTransactionController`, 2 routes):** `GET /bank-transactions`, `GET /bank-transactions/{id}`.
- **Aturan Klasifikasi (`ClassificationRuleController`, 6 routes):** `apiResource /classification-rules`, `POST /classification-rules/reorder`.
- **Pipeline Klasifikasi & Review (`TransactionClassificationController`, 7 routes):** `POST /transactions/classify-batch`, `POST /transactions/{id}/classify`, `GET /transactions/unclassified`, `GET /transactions/suggestions`, `POST /transactions/suggestions/{id}/apply`, `POST /transactions/suggestions/{id}/reject`, `POST /transactions/{id}/manual-classify`.

---

## 5. Business Transaction, Maker-Checker Posting & Jurnal Umum (`BusinessTransactionController`, `BusinessTransactionPostingController`, `JournalEntryController` — 19 Routes)

- **Business Transaction & Antrean Posting (14 routes):**
  - `GET /business-transactions`, `GET /business-transactions/{id}`
  - `GET /business-transactions/pending-posting`, `GET /business-transactions/posting-exceptions`, `GET /business-transactions/transfer-queue`, `GET /business-transactions/unapplied-cash-queue`
  - `POST /business-transactions/auto-post-batch`, `POST /business-transactions/detect-transfer-pairs`
  - `POST /business-transactions/{id}/approve-and-post`, `POST /business-transactions/{id}/reject`, `POST /business-transactions/{id}/reverse`
  - `POST /business-transactions/{id}/pair-transfer`, `POST /business-transactions/{id}/unpair-transfer`, `POST /business-transactions/{id}/resolve-unapplied-cash`
- **Jurnal Umum Manual & Reversal (`JournalEntryController`, 5 routes):**
  - `GET /journal-entries`, `GET /journal-entries/{id}`, `POST /journal-entries`, `POST /journal-entries/{id}/post`, `POST /journal-entries/{id}/reverse`.
  - *Catatan Guard `AD-F05`:* Backend menolak `POST /journal-entries` yang menyentuh akun kontrol Dana `21xx` (`422 DIRECT_FUND_CONTROL_ACCOUNT_POSTING_BLOCKED`); UI juga menonaktifkan pilihan akun `21xx` pada form jurnal manual dengan keterangan informatif.

---

## 6. Piutang Madrasah / Receivable (`BillingTypeController`, `TariffController`, `ReceivableController`, `PaymentReceiptController`, `PaymentAllocationController`, `CreditBalanceController`, `ReceivableWaiverController` — 56 Routes)

- **Billing Types & Tariffs (18 routes):** `apiResource /billing-types` + `POST /toggle-active`; `apiResource /tariffs` + `/resolve`, `/billing-types/{billingTypeId}/tariffs`, serta lifecycle `/submit`, `/approve`, `/activate`, `/expire`, `/cancel`.
- **Tagihan Piutang (`ReceivableController`, 11 routes):** `apiResource /receivables` + `/submit`, `/approve`, `/issue`, `/cancel`, `/ledger`, dan `/counterparties/{counterpartyId}/receivable-ledger`.
- **Penerimaan & Alokasi Pembayaran (`PaymentReceiptController` & `PaymentAllocationController`, 15 routes):**
  - `GET|POST|GET{id} /payment-receipts`, `/review-queue`, `/mark-review`, `/resolve-candidates`, `/allocations`, `/resolve-unapplied`.
  - `GET|POST|GET{id} /receivable-allocations`, `/auto-match`, `/partial`, `/overpayment`, `/{id}/reverse`, dan `/receivables/{id}/allocations`.
- **Saldo Kredit / Unapplied Cash & Waiver (12 routes):**
  - `GET|GET{id} /credit-balances`, `/apply`, `/{id}/approve`, `/{id}/reverse`, `/payment-receipts/unapplied-summary`, `/unapplied-cash/allocate-to-receivable`, `/counterparties/{counterpartyId}/credit-balances`.
  - `GET|POST /receivables/{id}/waivers`, `POST /receivable-waivers/{id}/approve`, `POST /receivable-waivers/{id}/reject`.

---

## 7. Pengelolaan Dana & Alokasi (`FundController`, `FundAllocationController`, `FundCommitmentController`, `FundRealizationController`, `FundReturnController` — 43 Routes)

- **Master & Ringkasan Dana (`FundController`, 12 routes):** `apiResource /funds` + `/{id}/summary`, `/{id}/ledger`, `/{id}/close`, `/{id}/allocate`, `/allocations/{allocationId}/commit|disburse|return`.
- **Alokasi GL-Integrated (`FundAllocationController`, 8 routes):** `index/store/show` + `submit`, `approve`, `reject`, `cancel`, `reverse`.
- **Komitmen / Encumbrance (`FundCommitmentController`, 6 routes):** `index/store/show` + `approve`, `release`, `cancel`.
- **Realisasi / Pencairan (`FundRealizationController`, 9 routes):** `index/store/show` + `match-bank`, `submit`, `approve`, `reject`, `cancel`, `reverse`.
- **Pengembalian / LPJ Sisa (`FundReturnController`, 8 routes):** `index/store/show` + `submit`, `approve`, `reject`, `cancel`, `reverse`.

---

## 8. Rekonsiliasi Bank (`ReconciliationController` — 23 Routes)

- `GET|POST|GET{id} /reconciliations`
- `POST /reconciliations/{id}/refresh-balances`, `auto-match`, `GET /unmatched`, `GET /report`
- Matching items: `items/manual-match`, `items/aggregate-match`, `items/groups/{groupId}/confirm`, `items/{itemId}/confirm|approve-manual|reject-manual`, `DELETE items/{itemId}`
- Exceptions: `POST /exceptions`, `POST /exceptions/{itemId}/approve|reject|post-adjustment`
- Lifecycle: `submit`, `approve`, `reject`, `reopen`, `cancel`.

---

## 9. Administrasi Organisasi & Pengguna (`OrganizationController`, `UserController` — 10 Routes)

- `apiResource /organizations` (5 routes)
- `apiResource /users` (5 routes)
- *Celah Teridentifikasi (`GAP-FE03`):* Belum ada route `GET /api/v1/audit-logs`; perlu diputuskan pada `P12.7` apakah ditambahkan endpoint read-only `AuditLogController@index` (dibatasi `audit.view` + `TenantContext`).
