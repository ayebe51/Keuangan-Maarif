# DOKUMEN DESAIN MODEL DATA (DATA MODEL & SCHEMA SPECIFICATION)
## PHASE 10 — BANK RECONCILIATION & STATEMENT-TO-LEDGER CONTROL
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED SCHEMA (NO MIGRATIONS EXECUTED YET)  
**Date:** 2 Desember 2026  
**Document Code:** DAT-PHASE-10-SCHEMA  
**Target RDBMS:** PostgreSQL 16.11 (`maarif_keuangan` & `maarif_keuangan_test`) + SQLite in-memory compatibility  
**Precision Standard:** `DECIMAL(18,2)` + `BCMath` / `Money` (ZERO `FLOAT` / `DOUBLE`)

---

## 1. DIAGRAM RELASI ENTITAS (ERD PHASE 10)

```mermaid
erDiagram
    ORGANIZATIONS ||--o{ RECONCILIATIONS : scopes
    BANK_ACCOUNTS ||--o{ RECONCILIATIONS : reconciles
    FISCAL_PERIODS ||--o{ RECONCILIATIONS : governs
    RECONCILIATIONS ||--o{ RECONCILIATION_MATCH_GROUPS : groups_L3
    RECONCILIATIONS ||--o{ RECONCILIATION_ITEMS : contains
    RECONCILIATION_MATCH_GROUPS ||--o{ RECONCILIATION_ITEMS : aggregates
    BANK_TRANSACTIONS ||--o{ RECONCILIATION_ITEMS : matched_in
    JOURNAL_ENTRIES ||--o{ RECONCILIATION_ITEMS : referenced_by
    JOURNAL_LINES ||--o{ RECONCILIATION_ITEMS : matched_in
    RECONCILIATIONS ||--o{ RECONCILIATION_EVENTS : logs_append_only
```

---

## 2. STRATEGI UPGRADE NON-DESTRUKTIF

Tabel `reconciliations` dan `reconciliation_items` telah dibuat pada Phase 1 (`2026_08_12_101100_create_reconciliations_table.php`) dan saat ini memiliki **0 baris** di kedua database PostgreSQL 16.11. Sesuai prinsip non-destruktif, Phase 10 meng-upgrade kedua tabel tersebut dengan `ALTER TABLE` + menambahkan 2 tabel pendukung baru (`reconciliation_match_groups` & `reconciliation_events`) + kolom `reconciliation_status` pada `bank_transactions`.

---

## 3. RINCIAN SKEMA TABEL & CONSTRAINTS POSTGRESQL 16.11

### 3.1 Upgrade Tabel `reconciliations` (Existing — `2026_08_12_101100`)
Kolom eksisting: `id`, `organization_id`, `bank_account_id`, `fiscal_period_id`, `reconciliation_number`, `reconciliation_date`, `period_start`, `period_end`, `bank_balance`, `book_balance`, `difference`, `status`, `notes`, `completed_at`, `completed_by`, `created_by`, `created_at`, `updated_at`.

**Penambahan Kolom (Non-Destructive Alter):**
| Kolom Baru | Tipe | Null | Default | Keterangan |
| :--- | :--- | :---: | :---: | :--- |
| `statement_opening_balance` | `DECIMAL(18,2)` | NO | `0.00` | Saldo awal rekening koran pada awal periode. |
| `statement_total_debits` | `DECIMAL(18,2)` | NO | `0.00` | Total Debet Bank (`direction = OUT`, kas keluar bank). |
| `statement_total_credits` | `DECIMAL(18,2)` | NO | `0.00` | Total Kredit Bank (`direction = IN`, kas masuk bank). |
| `ledger_opening_balance` | `DECIMAL(18,2)` | NO | `0.00` | Saldo awal akun GL Bank (`11xx`) sebelum `period_start`. |
| `ledger_total_debits` | `DECIMAL(18,2)` | NO | `0.00` | Total Debit Jurnal pada akun GL Bank (Kas Masuk Buku). |
| `ledger_total_credits` | `DECIMAL(18,2)` | NO | `0.00` | Total Kredit Jurnal pada akun GL Bank (Kas Keluar Buku). |
| `matched_bank_total` | `DECIMAL(18,2)` | NO | `0.00` | Total nominal mutasi bank yang sudah `matched`. |
| `matched_ledger_total` | `DECIMAL(18,2)` | NO | `0.00` | Total nominal baris jurnal GL yang sudah `matched`. |
| `reconciling_items_net` | `DECIMAL(18,2)` | NO | `0.00` | Efek bersih item rekonsiliasi yang sah (*deposit in transit*, *outstanding check*, dll.). |
| `unexplained_difference` | `DECIMAL(18,2)` | NO | `0.00` | `(bank_balance - book_balance) - reconciling_items_net` — **WAJIB `0.00` saat `completed`!** |
| `submitted_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Aktor pengaju finalisasi (`ON DELETE RESTRICT`). |
| `submitted_at` | `TIMESTAMP` | YES | `NULL` | Waktu pengajuan finalisasi. |
| `rejected_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Checker penolak (`ON DELETE RESTRICT`). |
| `rejected_at` | `TIMESTAMP` | YES | `NULL` | Waktu penolakan. |
| `rejection_reason` | `TEXT` | YES | `NULL` | Alasan penolakan wajib. |
| `reopened_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Aktor pembuka kembali rekonsiliasi (`ON DELETE RESTRICT`). |
| `reopened_at` | `TIMESTAMP` | YES | `NULL` | Waktu reopen terakhir. |
| `reopen_reason` | `TEXT` | YES | `NULL` | Alasan audit reopen wajib. |
| `idempotency_key` | `VARCHAR(100)` | YES | `NULL` | Kunci idempotensi pembuatan sesi API. |

**Hardening FK & Constraints PostgreSQL 16.11 pada `reconciliations`:**
- Ubah FK `reconciliations_bank_account_id_foreign` dari `ON DELETE CASCADE` $\rightarrow$ **`ON DELETE RESTRICT`**.
- Ubah FK `created_by` & `completed_by` ke **`ON DELETE RESTRICT`**.
- `chk_recon_status`: `CHECK (status IN ('draft', 'in_progress', 'pending_approval', 'completed', 'rejected', 'cancelled'))`
- `chk_recon_period_range`: `CHECK (period_end >= period_start)`
- `chk_recon_totals_non_neg`: `CHECK (statement_total_debits >= 0.00 AND statement_total_credits >= 0.00 AND ledger_total_debits >= 0.00 AND ledger_total_credits >= 0.00)`
- `chk_recon_diff_formula`: `CHECK (difference = (bank_balance - book_balance))`
- `chk_recon_completed_zero_unexplained`: `CHECK (status != 'completed' OR unexplained_difference = 0.00)`
- `chk_recon_maker_checker`: `CHECK (completed_by IS NULL OR created_by IS NULL OR created_by != completed_by)`
- `chk_recon_submitter_checker`: `CHECK (completed_by IS NULL OR submitted_by IS NULL OR submitted_by != completed_by)`
- **Partial Unique Index (Anti-Duplicate Active Session):**
  `CREATE UNIQUE INDEX uk_recon_org_bank_period_active ON reconciliations (organization_id, bank_account_id, fiscal_period_id) WHERE status IN ('draft', 'in_progress', 'pending_approval', 'completed')`
- `CREATE UNIQUE INDEX uk_recon_org_idem ON reconciliations (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL`

---

### 3.2 Tabel Baru: `reconciliation_match_groups` (L3 Aggregate Matching N:1 & 1:N)
| Kolom | Tipe | Null | Default | Keterangan |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` PK | NO | - | Primary key. |
| `organization_id` | `BIGINT` FK $\rightarrow$ `organizations.id` | NO | - | Tenant partition (`CASCADE`). |
| `reconciliation_id` | `BIGINT` FK $\rightarrow$ `reconciliations.id` | NO | - | Sesi rekonsiliasi induk (`CASCADE`). |
| `group_code` | `VARCHAR(60)` | NO | - | Kode unik grup match (misal `RMG-0001`). |
| `match_level` | `VARCHAR(5)` | NO | `'L3'` | `L3` (Composite/Aggregate) atau `L4` (Manual Aggregate). |
| `group_type` | `VARCHAR(30)` | NO | - | `many_bank_to_one_ledger` (N:1) atau `one_bank_to_many_ledger` (1:N) atau `many_to_many` (N:M). |
| `bank_total` | `DECIMAL(18,2)` | NO | - | Jumlah nominal sisi bank (`> 0.00`). |
| `ledger_total` | `DECIMAL(18,2)` | NO | - | Jumlah nominal sisi ledger (`> 0.00`). |
| `status` | `VARCHAR(25)` | NO | `'suggested'` | `suggested`, `matched`, `unmatched`. |
| `evidence` | `TEXT` | YES | `NULL` | Penjelasan bisnis pengelompokan. |
| `metadata` | `JSONB` | YES | `NULL` | Daftar ID sumber, confidence score, rule trace. |
| `created_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Maker pengelompokan (`RESTRICT`). |
| `confirmed_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Aktor konfirmasi (`RESTRICT`). |
| `confirmed_at` | `TIMESTAMP` | YES | `NULL` | Waktu konfirmasi. |
| `created_at` / `updated_at` | `TIMESTAMP` | NO | - | Timestamps. |

**PostgreSQL Constraints `reconciliation_match_groups`:**
- `chk_rmg_positive_and_balanced`: `CHECK (bank_total > 0.00 AND ledger_total > 0.00 AND (status != 'matched' OR bank_total = ledger_total))`
- `chk_rmg_level`: `CHECK (match_level IN ('L3', 'L4'))`
- `chk_rmg_type`: `CHECK (group_type IN ('many_bank_to_one_ledger', 'one_bank_to_many_ledger', 'many_to_many'))`
- `chk_rmg_status`: `CHECK (status IN ('suggested', 'matched', 'unmatched'))`
- `UNIQUE (organization_id, reconciliation_id, group_code)`

---

### 3.3 Upgrade Tabel `reconciliation_items` (Existing — `2026_08_12_101100`)
Kolom eksisting: `id`, `organization_id`, `reconciliation_id`, `bank_transaction_id`, `journal_entry_id`, `journal_line_id`, `match_level`, `match_status`, `amount`, `evidence`, `matched_by`, `matched_at`, `created_at`, `updated_at`.

**Penambahan Kolom (Non-Destructive Alter):**
| Kolom Baru | Tipe | Null | Default | Keterangan |
| :--- | :--- | :---: | :---: | :--- |
| `match_group_id` | `BIGINT` FK $\rightarrow$ `reconciliation_match_groups.id` | YES | `NULL` | Terisi jika bagian dari grup L3/L4 aggregate (`RESTRICT`). |
| `item_type` | `VARCHAR(40)` | NO | `'matched_pair'` | `matched_pair`, `deposit_in_transit`, `outstanding_check`, `bank_fee_unrecorded`, `bank_interest_unrecorded`, `timing_difference`, `bank_error`, `book_error`, `excluded`. |
| `reconciliation_side` | `VARCHAR(15)` | NO | `'both'` | `both` (matched pair), `bank` (penyesuaian sisi bank), `book` (penyesuaian sisi buku). |
| `signed_adjustment_amount` | `DECIMAL(18,2)` | NO | `0.00` | Dampak bertanda terhadap rekonsiliasi (`0.00` untuk `matched_pair`, `+/- amount` untuk reconciling item). |
| `confidence_score` | `DECIMAL(5,4)` | YES | `NULL` | Skor keyakinan deterministik (`1.0000` untuk L1, `0.8000`–`0.9500` untuk L2/L3). |
| `match_metadata` | `JSONB` | YES | `NULL` | Bukti terstruktur (reference, date delta, counterparty match, fingerprint). |
| `adjustment_journal_entry_id` | `BIGINT` FK $\rightarrow$ `journal_entries.id` | YES | `NULL` | Tautan ke jurnal penyesuaian GL jika diposting dari exception (`RESTRICT`). |
| `created_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Maker pencatat match/exception (`RESTRICT`). |
| `approved_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Checker penyetuju exception / L4 (`!= created_by`, `RESTRICT`). |
| `approved_at` | `TIMESTAMP` | YES | `NULL` | Waktu persetujuan exception. |
| `rejection_reason` | `TEXT` | YES | `NULL` | Alasan penolakan exception. |

**Hardening FK & Constraints PostgreSQL 16.11 pada `reconciliation_items`:**
- Ubah FK `bank_transaction_id`, `journal_entry_id`, `journal_line_id`, `matched_by` dari `ON DELETE SET NULL` $\rightarrow$ **`ON DELETE RESTRICT`**.
- `chk_ri_match_level`: `CHECK (match_level IN ('L1', 'L2', 'L3', 'L4'))`
- `chk_ri_match_status`: `CHECK (match_status IN ('suggested', 'matched', 'pending_approval', 'approved_exception', 'rejected', 'unmatched'))`
- `chk_ri_item_type`: `CHECK (item_type IN ('matched_pair', 'deposit_in_transit', 'outstanding_check', 'bank_fee_unrecorded', 'bank_interest_unrecorded', 'timing_difference', 'bank_error', 'book_error', 'excluded'))`
- `chk_ri_side`: `CHECK (reconciliation_side IN ('both', 'bank', 'book'))`
- `chk_ri_amount_positive`: `CHECK (amount > 0.00)`
- `chk_ri_source_present`: `CHECK (bank_transaction_id IS NOT NULL OR journal_line_id IS NOT NULL OR item_type IN ('timing_difference', 'bank_error', 'book_error'))`
- `chk_ri_maker_checker`: `CHECK (approved_by IS NULL OR created_by IS NULL OR created_by != approved_by)`
- **Partial Unique Indexes (Anti-Double-Matching untuk 1:1 & 1:N/N:1):**
  - `CREATE UNIQUE INDEX uk_ri_org_btx_active_1to1 ON reconciliation_items (organization_id, bank_transaction_id) WHERE bank_transaction_id IS NOT NULL AND match_group_id IS NULL AND match_status IN ('matched', 'approved_exception')`
  - `CREATE UNIQUE INDEX uk_ri_org_jl_active_1to1 ON reconciliation_items (organization_id, journal_line_id) WHERE journal_line_id IS NOT NULL AND match_group_id IS NULL AND match_status IN ('matched', 'approved_exception')`
  - `CREATE UNIQUE INDEX uk_ri_org_pair_active ON reconciliation_items (organization_id, reconciliation_id, bank_transaction_id, journal_line_id) WHERE bank_transaction_id IS NOT NULL AND journal_line_id IS NOT NULL AND match_status IN ('matched', 'approved_exception')`

---

### 3.4 Tabel Baru: `reconciliation_events` (Append-Only Immutable Audit Stream)
| Kolom | Tipe | Null | Default | Keterangan |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` PK | NO | - | Primary key. |
| `organization_id` | `BIGINT` FK $\rightarrow$ `organizations.id` | NO | - | Tenant partition (`CASCADE`). |
| `reconciliation_id` | `BIGINT` FK $\rightarrow$ `reconciliations.id` | NO | - | Sesi rekonsiliasi (`RESTRICT`). |
| `event_type` | `VARCHAR(40)` | NO | - | `SESSION_CREATED`, `AUTO_MATCH_RUN`, `ITEM_MATCHED`, `ITEM_UNMATCHED`, `EXCEPTION_CREATED`, `EXCEPTION_APPROVED`, `EXCEPTION_REJECTED`, `ADJUSTMENT_POSTED`, `SUBMITTED`, `COMPLETED`, `REJECTED`, `REOPENED`, `CANCELLED`. |
| `actor_id` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Aktor (`NULL` hanya untuk sistem otomatis; `RESTRICT`). |
| `payload` | `JSONB` | NO | `'{}'` | Snapshot saldo/item saat event terjadi. |
| `reason` | `TEXT` | YES | `NULL` | Alasan manusia (wajib pada L4, exception, reject, reopen). |
| `created_at` | `TIMESTAMP` | NO | `NOW()` | **Tanpa `updated_at` — Immutable Append-Only!** |

**PostgreSQL Trigger Immutability (`RSK-R15`):**
- Trigger `trg_reconciliation_events_immutable` (`BEFORE UPDATE OR DELETE ON reconciliation_events`) membangkitkan `SQLSTATE P0001`.
- Trigger `trg_reconciliation_items_lock_on_completed` (`BEFORE INSERT OR UPDATE OR DELETE ON reconciliation_items`) memblokir segala mutasi baris item apabila header `reconciliations.status = 'completed'` (`SQLSTATE P0001`)!

---

### 3.5 Update Tabel Integrasi Eksisting
1. **`bank_transactions`:** Menambahkan kolom `reconciliation_status` (`VARCHAR(25)`, default `'unreconciled'`, CHECK `IN ('unreconciled', 'suggested', 'matched', 'reconciled', 'excluded')`) + `reconciled_at` (`TIMESTAMP` nullable) + `reconciliation_id` (`BIGINT` nullable FK $\rightarrow$ `reconciliations.id` `ON DELETE SET NULL`), serta indeks `(organization_id, bank_account_id, reconciliation_status, transaction_date)`.
2. **`bank_accounts`:** Memperkeras FK `bank_accounts_account_id_foreign` dari `ON DELETE SET NULL` $\rightarrow$ **`ON DELETE RESTRICT`**.
3. **`journal_entry_sources` (`chk_je_sources_type`):** Menambahkan `'reconciliation_adjustment'` ke daftar `source_type` yang sah.
