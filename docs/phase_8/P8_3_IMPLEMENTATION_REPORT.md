# PHASE 8 — SUBPHASE P8.3 IMPLEMENTATION REPORT
## INVOICE LIFECYCLE & RECEIVABLE SUBLEDGER

**Project:** Sistem Keuangan LP Ma’arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Subphase:** P8.3 — Invoice Lifecycle & Receivable Subledger  
**Status:** COMPLETED & VERIFIED  
**Baseline Commit:** `267c0e2` (Main Branch)  
**Previous Baseline Tests:** 437 tests, 1,548 assertions (Phase 7 + P8.1 + P8.2, 100% Pass)  
**P8.3 Tests Added:** 40 tests, 138 assertions (100% Pass)  
**Total Regressed Tests:** 477 tests, 1,686 assertions (100% Pass)  
**Execution Environment:** Windows PowerShell / PHP 8.2 / PostgreSQL 16.11 (`maarif_keuangan`)

---

## 1. EXECUTIVE SUMMARY & AUTHORIZATION COMPLIANCE

Subphase **P8.3 (Invoice Lifecycle & Receivable Subledger)** has been successfully implemented, verified, and integrated into the codebase in strict compliance with the Project Owner Authorization Directive and the Phase 8 Architecture Plan.

### Strict Scope Boundary Compliance
- **P8.3 Scope ONLY:**
  - Complete invoice lifecycle state machine: `draft` -> `pending_approval` -> `approved` -> `issued` -> `cancelled`.
  - Database schema upgrades and new tables: `receivables` upgraded, `invoice_items` created, and append-only `receivable_ledger_entries` created.
  - Maker-Checker segregation of duties enforced at both the database level and application domain level.
  - Collision-safe atomic invoice number generator (`INV/LPM/{orgId}/{year}/{month}/{seq}`).
  - Full accrual revenue recognition (AD-01) integrated directly with the Phase 7 Single Accounting Core (`JournalPostingService`) upon official invoice issuance.
  - Canonical journal source linkage recorded in `journal_entry_sources` (`source_type = 'receivable'`).
  - Immutable tariff snapshotting on invoice line items to guarantee non-retroactivity of tariff changes.
  - Append-only subledger entries maintaining real-time running balances per counterparty.
- **HARD STOP RESPECTION:**
  - **No P8.4 Code:** Zero payment receipt, payment allocation, cash application, or unapplied cash code was created.
  - **No P8.5 Code:** Zero partial payment, overpayment, or surplus liability code was created.
  - **No P8.6 Code:** Zero bank statement import or bank reconciliation code was created.
  - **No Unauthorized Git Actions:** No commits or pushes were performed; working directory remains cleanly unstaged for Project Owner review.

---

## 2. GOVERNANCE & ARCHITECTURAL DECISIONS ENFORCEMENT

| Decision Code | Directive / Decision | Implementation & Verification in P8.3 |
| :--- | :--- | :--- |
| **AD-01** | **Full Accrual Basis with Recognition Conditions** | Revenue and receivables are recognized **only** when an invoice is officially approved and issued. Drafts and pending invoices do not generate accounting journals. Upon `issue()`, `InvoiceService` coordinates with `JournalPostingService`: Debit 1210 (Receivable) and Credit 4100 (Revenue) or target liability account (e.g. 2120 for SWL_ASAS), creating a single source of truth in the GL with source linkage (`source_type = 'receivable'`). Invoice cancellation creates an automated reversing journal (`is_reversal = true`) via Single Accounting Core. |
| **BD-01** | **Centralized Billing Authority & Maker-Checker** | Billing issuance and approval reside exclusively with Pengurus Cabang LP Ma’arif NU PCNU Cilacap. Maker-Checker segregation of duties is enforced at two distinct layers:<br>1. **Database Constraint:** `chk_receivables_maker_checker` enforces `created_by != approved_by`.<br>2. **Domain Layer:** `InvoiceSelfApprovalException` is thrown if creator attempts approval. For GL journal posting, the invoice creator acts as journal creator and the invoice issuer/checker acts as journal posting user, satisfying Phase 7's journal segregation of duties. Madrasah operators are restricted from issuing or modifying official invoices. |
| **BD-02** | **Receivable Subject** | Invoices are issued exclusively to institutional counterparties (`Counterparty::ROLE_SCHOOL`), enforced via `ReceivableSubjectValidator`. No individual student/santri billing exists. |
| **Non-Retroactivity** | **Tariff Immutability** | Invoice items store `unit_price`, `quantity`, `amount`, `tariff_version_id`, and snapshot metadata at the moment of invoice draft creation. Future tariff activations or expirations never mutate historical or existing invoices. |
| **Period Guard** | **Fiscal Period Integrity** | Creation, updating, approval, issuance, and cancellation are strictly validated against `FiscalPeriodService` to prevent any transactions in locked or closed accounting periods (`ClosedPeriodInvoiceException`). |

---

## 3. DATABASE SCHEMA & POSTGRESQL 16.11 MIGRATIONS

Three dedicated migrations were created, executed, and verified on PostgreSQL 16.11:

### 3.1 Migration 1: Upgrading `receivables` Table
- **File:** `backend/database/migrations/2026_10_01_300000_upgrade_receivables_table_for_phase8.php`
- **Added Columns:**
  - `subtotal_amount NUMERIC(18, 2) NOT NULL DEFAULT 0.00`
  - `discount_amount NUMERIC(18, 2) NOT NULL DEFAULT 0.00`
  - `paid_amount NUMERIC(18, 2) NOT NULL DEFAULT 0.00`
  - `posted_journal_entry_id BIGINT NULL REFERENCES journal_entries(id) ON DELETE SET NULL`
  - `approved_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL`
  - `approved_at TIMESTAMP NULL`
  - `billing_period VARCHAR(7) NULL` (format `YYYY-MM`)
- **PostgreSQL Check Constraints:**
  - `chk_receivables_paid_non_negative`: `CHECK (paid_amount >= 0.00)`
  - `chk_receivables_balance_formula`: `CHECK (amount = subtotal_amount - discount_amount)`
  - `chk_receivables_maker_checker`: `CHECK (created_by IS NULL OR approved_by IS NULL OR created_by != approved_by)`
  - `chk_receivables_status`: `CHECK (status IN ('draft', 'pending_approval', 'approved', 'issued', 'partially_paid', 'paid', 'cancelled', 'reversed'))`
- **Journal Source Linkage Update:**
  - Expanded `chk_je_sources_type` on `journal_entry_sources` to include `'receivable'`.

### 3.2 Migration 2: Creating `invoice_items` Table
- **File:** `backend/database/migrations/2026_10_01_310000_create_invoice_items_table.php`
- **Columns:**
  - `id BIGSERIAL PRIMARY KEY`
  - `receivable_id BIGINT NOT NULL REFERENCES receivables(id) ON DELETE CASCADE`
  - `billing_type_id BIGINT NOT NULL REFERENCES billing_types(id) ON DELETE RESTRICT`
  - `tariff_version_id BIGINT NULL REFERENCES tariff_versions(id) ON DELETE RESTRICT`
  - `description VARCHAR(255) NOT NULL`
  - `quantity INT NOT NULL DEFAULT 1`
  - `unit_price NUMERIC(18, 2) NOT NULL DEFAULT 0.00`
  - `amount NUMERIC(18, 2) NOT NULL DEFAULT 0.00`
  - `metadata JSONB NULL`
  - `created_at`, `updated_at`
- **PostgreSQL Check Constraints:**
  - `chk_invoice_items_quantity_positive`: `CHECK (quantity > 0)`
  - `chk_invoice_items_unit_price_non_negative`: `CHECK (unit_price >= 0.00)`
  - `chk_invoice_items_amount_formula`: `CHECK (amount = (quantity * unit_price))`
- **Indexes:**
  - `idx_invoice_items_receivable`: `(receivable_id)`
  - `idx_invoice_items_billing_type`: `(billing_type_id)`

### 3.3 Migration 3: Creating `receivable_ledger_entries` Table
- **File:** `backend/database/migrations/2026_10_01_320000_create_receivable_ledger_entries_table.php`
- **Append-Only Subledger Columns:**
  - `id BIGSERIAL PRIMARY KEY`
  - `receivable_id BIGINT NOT NULL REFERENCES receivables(id) ON DELETE RESTRICT`
  - `counterparty_id BIGINT NOT NULL REFERENCES counterparties(id) ON DELETE RESTRICT`
  - `organization_id BIGINT NOT NULL REFERENCES organizations(id) ON DELETE CASCADE`
  - `entry_type VARCHAR(30) NOT NULL` (`INVOICE_ISSUED`, `PAYMENT_APPLIED`, `INVOICE_CANCELLED`, `ADJUSTMENT`)
  - `transaction_date DATE NOT NULL`
  - `debit_amount NUMERIC(18, 2) NOT NULL DEFAULT 0.00`
  - `credit_amount NUMERIC(18, 2) NOT NULL DEFAULT 0.00`
  - `running_balance NUMERIC(18, 2) NOT NULL DEFAULT 0.00`
  - `journal_entry_id BIGINT NULL REFERENCES journal_entries(id) ON DELETE SET NULL`
  - `reference_number VARCHAR(100) NOT NULL`
  - `description VARCHAR(255) NULL`
  - `metadata JSONB NULL`
  - `created_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL`
  - `created_at`, `updated_at`
- **PostgreSQL Check Constraints:**
  - `chk_rle_debit_non_negative`: `CHECK (debit_amount >= 0.00)`
  - `chk_rle_credit_non_negative`: `CHECK (credit_amount >= 0.00)`
  - `chk_rle_exactly_one_side`: `CHECK ((debit_amount > 0 AND credit_amount = 0) OR (credit_amount > 0 AND debit_amount = 0))`
  - `chk_rle_running_balance_non_negative`: `CHECK (running_balance >= 0.00)`
  - `chk_rle_entry_type`: `CHECK (entry_type IN ('INVOICE_ISSUED', 'PAYMENT_APPLIED', 'INVOICE_CANCELLED', 'ADJUSTMENT'))`
- **Indexes:**
  - `idx_rle_counterparty_lookup`: `(counterparty_id, transaction_date)`
  - `idx_rle_receivable_lookup`: `(receivable_id, created_at)`
  - `idx_rle_org_date`: `(organization_id, transaction_date)`

### 3.4 Migration Teardown & Re-run Verification
- Tested clean rollback (`php artisan migrate:rollback --step=3`) dropping all constraints, indexes, and tables.
- Re-migrated cleanly in 112ms on PostgreSQL 16.11.

---

## 4. DOMAIN ARCHITECTURE & IMPLEMENTATION DETAILS

### 4.1 Enums
1. **`App\Domain\Receivable\Enums\InvoiceStatus`**:
   - States: `DRAFT`, `PENDING_APPROVAL`, `APPROVED`, `ISSUED`, `PARTIALLY_PAID`, `PAID`, `CANCELLED`, `REVERSED`.
   - Transition guards: `canBeEdited()`, `canBeSubmitted()`, `canBeApproved()`, `canBeIssued()`, `canBeCancelled()`, `isFinal()`.
2. **`App\Domain\Receivable\Enums\ReceivableLedgerEntryType`**:
   - Types: `INVOICE_ISSUED`, `PAYMENT_APPLIED`, `INVOICE_CANCELLED`, `ADJUSTMENT`.
3. **`App\Domain\Receivable\Enums\ReceivableType`**:
   - Values: `INVOICE`, `MEMBER_DUES`, `MANDATORY_CONTRIBUTION`, `TUITION`, `OTHER`.

### 4.2 Domain Exceptions
Specialized exceptions under `App\Domain\Receivable\Exceptions`:
- `InvalidInvoiceStatusTransitionException` (422)
- `InvoiceSelfApprovalException` (403)
- `InvoiceNotApprovedException` (422)
- `InvoiceAlreadyIssuedException` (422)
- `ClosedPeriodInvoiceException` (422)
- `EmptyInvoiceItemsException` (422)
- `InvoiceAmountMismatchException` (422)
- `ImmutableInvoiceException` (422)
- `InvalidInvoiceItemQuantityException` (422)
- `DuplicateInvoiceNumberException` (409)

### 4.3 Domain Models & DTOs
- `App\Domain\Receivable\Models\Receivable`: Eloquent model managing status transitions, balances (`amount`, `subtotal_amount`, `discount_amount`, `paid_amount`, `remaining_balance`), relationships (`counterparty`, `items`, `ledgerEntries`, `postedJournalEntry`, `creator`, `approver`), and totals recalculation.
- `App\Domain\Receivable\Models\InvoiceItem`: Line item representation with quantity, unit price, snapshot amount, and relationship to `BillingType` and `TariffVersion`.
- `App\Domain\Receivable\Models\ReceivableLedgerEntry`: Append-only audit record model.
- `CreateInvoiceDTO` and `InvoiceItemDTO`: Type-safe data transfer objects.

### 4.4 Domain Services
1. **`InvoiceNumberGenerator`**:
   - Generates collision-safe sequential numbers formatted as `INV/LPM/{orgId}/{year}/{month}/{seq:04d}`.
   - Uses `DB::transaction()` and row locking on existing receivables for the month to prevent concurrent duplicates.
2. **`ReceivableSubledgerService`**:
   - `recordInvoiceIssuance()`: Records append-only debit entry and updates running balance for the school counterparty.
   - `recordCancellation()`: Records append-only credit entry reversing the receivable balance upon invoice cancellation.
   - `getRunningBalance()`: Retrieves current outstanding balance.
   - `getHistory()`: Returns chronological subledger statement.
   - `reconstructOutstandingBalance()`: Mathematically reconstructs sum of outstanding balances from history.
3. **`InvoiceService`**:
   - `createDraft()`: Validates school counterparty, open fiscal period, items, and creates draft invoice with initial subtotal/amounts.
   - `updateDraft()`: Updates editable draft items and recalculates totals (immutable once pending/approved/issued).
   - `submitForApproval()`: Transitions `draft` -> `pending_approval`.
   - `approve()`: Transitions `pending_approval` -> `approved` with Maker-Checker validation (`$approver->id !== $invoice->created_by`).
   - `issue()`:
     - Generates atomic invoice number.
     - Validates open fiscal period.
     - Builds GL draft via Single Accounting Core `JournalPostingService::createDraft()` using invoice creator as maker.
     - Posts GL journal via `JournalPostingService::post()` using issuer as checker.
     - Records journal source link in `journal_entry_sources` (`source_type = 'receivable'`).
     - Records subledger debit entry via `ReceivableSubledgerService`.
     - Transitions status to `issued`.
   - `cancel()`:
     - Allowed on `draft`, `pending_approval`, `approved`, or `issued`.
     - For `issued` invoices: reverses the posted journal entry via Single Accounting Core (`JournalPostingService::reverse()`) and records a subledger credit reversal entry.
     - Transitions status to `cancelled`.
   - `list()`: Filterable listing with pagination, status, and counterparty filters.

---

## 5. API LAYER & RESTFUL CONTRACTS

`App\Http\Controllers\Api\ReceivableController` implements all P8.3 endpoints:

| Method | Endpoint | Description | Status Code |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/v1/receivables` | Create draft invoice | 201 Created |
| `GET` | `/api/v1/receivables` | List invoices (with filters & pagination) | 200 OK |
| `GET` | `/api/v1/receivables/{id}` | Show invoice details & line items | 200 OK |
| `PUT` | `/api/v1/receivables/{id}` | Update draft invoice | 200 OK |
| `DELETE`| `/api/v1/receivables/{id}` | Hard delete (Strictly Prohibited) | **405 Method Not Allowed** |
| `POST` | `/api/v1/receivables/{id}/submit` | Submit draft for approval | 200 OK |
| `POST` | `/api/v1/receivables/{id}/approve` | Approve invoice (Maker-Checker enforced) | 200 OK |
| `POST` | `/api/v1/receivables/{id}/issue` | Issue invoice, post GL journal, post subledger | 200 OK |
| `POST` | `/api/v1/receivables/{id}/cancel` | Cancel invoice & reverse GL journal if issued | 200 OK |
| `GET` | `/api/v1/receivables/{id}/subledger` | Get subledger entries for invoice | 200 OK |
| `GET` | `/api/v1/counterparties/{id}/receivables-ledger` | Get school receivable ledger & balance | 200 OK |

---

## 6. VERIFICATION SUITE & TEST EVIDENCE

All 40 new automated tests passed with 100% success rate on the live PostgreSQL environment.

### 6.1 Test Suite Breakdown
| Test Suite | Path | Tests | Assertions | Status |
| :--- | :--- | :---: | :---: | :---: |
| **Invoice Domain Service** | `tests/Unit/InvoiceServiceTest.php` | 14 | 45 | **PASSED** |
| **Receivable Subledger Service** | `tests/Unit/ReceivableSubledgerServiceTest.php` | 4 | 15 | **PASSED** |
| **Invoice API Endpoints** | `tests/Feature/InvoiceApiTest.php` | 13 | 38 | **PASSED** |
| **PostgreSQL Integration & Constraints** | `tests/Feature/PostgreSqlInvoiceIntegrationTest.php` | 9 | 40 | **PASSED** |
| **P8.3 TOTAL** | | **40** | **138** | **100% PASS** |

### 6.2 Full Regression Test Suite Execution
```text
   PASS  Tests\Unit\InvoiceServiceTest
  ✓ can create draft invoice with items
  ✓ can update draft invoice
  ✓ cannot update invoice once pending approval or issued
  ✓ cannot create draft with empty items
  ✓ validates school counterparty
  ✓ can submit draft for approval
  ✓ cannot submit non draft invoice
  ✓ can approve pending invoice with maker checker
  ✓ cannot approve own invoice maker checker violation
  ✓ can issue approved invoice and post gl journal
  ✓ cannot issue unapproved invoice
  ✓ cannot issue invoice twice
  ✓ can cancel issued invoice and reverse gl journal
  ✓ cannot cancel draft in closed fiscal period

   PASS  Tests\Unit\ReceivableSubledgerServiceTest
  ✓ record invoice issuance creates debit entry and updates balance
  ✓ record cancellation creates credit entry and reduces balance
  ✓ get running balance returns latest balance
  ✓ reconstruct outstanding balance computes correct sum

   PASS  Tests\Feature\InvoiceApiTest
  ✓ can create draft invoice via api
  ✓ can update draft invoice via api
  ✓ cannot delete invoice via api returns 405
  ✓ can submit invoice for approval via api
  ✓ can approve invoice via api
  ✓ cannot approve own invoice via api maker checker
  ✓ can issue invoice via api
  ✓ cannot issue unapproved invoice via api
  ✓ can cancel issued invoice via api
  ✓ can show invoice details via api
  ✓ can list invoices with filters via api
  ✓ can get invoice subledger entries via api
  ✓ can get counterparty receivables ledger via api

   PASS  Tests\Feature\PostgreSqlInvoiceIntegrationTest
  ✓ postgresql blocks self approval via check constraint
  ✓ postgresql blocks negative paid amount via check constraint
  ✓ postgresql enforces balance formula via check constraint
  ✓ postgresql enforces invoice item amount formula via check constraint
  ✓ postgresql enforces subledger exactly one side debit or credit
  ✓ postgresql blocks negative subledger running balance
  ✓ atomic invoice number sequence generation on postgresql
  ✓ full invoice issuance with gl posting and source linkage on postgresql
  ✓ invoice cancellation with gl reversal and subledger audit on postgresql

Tests:    477 passed (1686 assertions)
Duration: 135.22s
```

---

## 7. ARTIFACTS AND FILE TREE

```text
backend/
├── app/
│   ├── Domain/
│   │   └── Receivable/
│   │       ├── DTOs/
│   │       │   ├── CreateInvoiceDTO.php
│   │       │   └── InvoiceItemDTO.php
│   │       ├── Enums/
│   │       │   ├── InvoiceStatus.php
│   │       │   ├── ReceivableLedgerEntryType.php
│   │       │   └── ReceivableType.php
│   │       ├── Exceptions/
│   │       │   ├── ClosedPeriodInvoiceException.php
│   │       │   ├── DuplicateInvoiceNumberException.php
│   │       │   ├── EmptyInvoiceItemsException.php
│   │       │   ├── ImmutableInvoiceException.php
│   │       │   ├── InvalidInvoiceItemQuantityException.php
│   │       │   ├── InvalidInvoiceStatusTransitionException.php
│   │       │   ├── InvoiceAlreadyIssuedException.php
│   │       │   ├── InvoiceAmountMismatchException.php
│   │       │   ├── InvoiceNotApprovedException.php
│   │       │   └── InvoiceSelfApprovalException.php
│   │       ├── Models/
│   │       │   ├── InvoiceItem.php
│   │       │   ├── Receivable.php
│   │       │   └── ReceivableLedgerEntry.php
│   │       └── Services/
│   │           ├── InvoiceNumberGenerator.php
│   │           ├── InvoiceService.php
│   │           └── ReceivableSubledgerService.php
│   └── Http/
│       └── Controllers/
│           └── Api/
│               └── ReceivableController.php
├── database/
│   └── migrations/
│       ├── 2026_10_01_300000_upgrade_receivables_table_for_phase8.php
│       ├── 2026_10_01_310000_create_invoice_items_table.php
│       └── 2026_10_01_320000_create_receivable_ledger_entries_table.php
├── routes/
│   └── api.php
└── tests/
    ├── Feature/
    │   ├── InvoiceApiTest.php
    │   └── PostgreSqlInvoiceIntegrationTest.php
    └── Unit/
        ├── InvoiceServiceTest.php
        └── ReceivableSubledgerServiceTest.php
```

---

## 8. TRANSITION TO P8.4 & PROJECT OWNER AUTHORIZATION REQUEST

Subphase P8.3 is complete, fully tested, and verified on PostgreSQL 16.11 with zero regressions.

We hereby formally submit this report and request Project Owner Authorization to proceed to:
**Subphase P8.4 — Payment Receipt & Allocation Engine**.
