# DOKUMEN RANCANGAN MODEL DATA (DATA MODEL DESIGN)
## PHASE 9 — FUND / ALLOCATION SUBLEDGER & RESTRICTED FUND GOVERNANCE
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED SCHEMA DESIGN (NO MIGRATIONS EXECUTED)  
**Date:** 2 Desember 2026  
**Document Code:** DAT-PHASE-9-MODEL  
**Database Engine:** PostgreSQL 16.11  

---

## 1. PENDAHULUAN & PRINSIP DESAIN MODEL DATA

Rancangan model data Phase 9 meng-upgrade tabel dasar Phase 3/4 (`funds` dan `fund_allocations`) menjadi ekosistem **Buku Pembantu Dana (*Fund Subledger*)** yang lengkap, *append-only*, *policy-neutral*, dan terkunci ketat oleh *constraint* PostgreSQL 16.11.

### Prinsip Utama Perancangan:
1. **Strict Monetary Precision:** Seluruh nominal menggunakan `DECIMAL(18,2)` (`NUMERIC(18,2)` pada PostgreSQL). Nol `FLOAT` / `DOUBLE`.
2. **Defense-in-Depth Constraints:** Seluruh invariant bisnis kunci (non-negatif, *available balance >= 0*, *returned <= disbursed*, *Maker != Checker*, *unique numbering*) dipaksakan langsung oleh RDBMS PostgreSQL melalui `CHECK`, `UNIQUE`, dan `FOREIGN KEY`.
3. **Tenant Isolation di Semua Tabel:** Setiap tabel inti maupun tabel event (`funds`, `fund_allocations`, `fund_commitments`, `fund_realizations`, `fund_returns`, `fund_ledger_entries`) wajib memiliki `organization_id` NOT NULL dan indeks komposit berawalan `organization_id`.
4. **Append-Only Subledger:** Tabel `fund_ledger_entries` bersifat *write-once* sehingga saldo per tanggal historis (*point-in-time*) dan rekonsiliasi terhadap GL dapat direkonstruksi 100% dari log mutasi, tidak hanya bergantung pada kolom *cache* di `fund_allocations`.
5. **Perbaikan Constraint Bug Baseline (`2026_08_12_101300`):** Audit `P9.0` membuktikan dua cacat constraint pada `fund_allocations` eksisting yang wajib diremediasi saat migrasi Phase 9:
   - `committed_amount >= 0` belum masuk di `chk_fund_alloc_amounts_non_neg`.
   - `chk_fund_alloc_disbursed_lte_allocated` (`disbursed_amount <= allocated_amount`) terlalu sempit untuk skenario *return-and-redisburse* dan belum memeriksa formula `available_amount >= 0` maupun `returned_amount <= disbursed_amount`.
   - `ON DELETE CASCADE` pada `fund_allocations.fund_id` dan `ON DELETE SET NULL` pada `funds.account_id` harus diubah menjadi `RESTRICT` agar data finansial tidak dapat terhapus secara kaskade.

---

## 2. ENTITY RELATIONSHIP DIAGRAM (ERD)

```mermaid
erDiagram
    organizations ||--o{ funds : owns
    organizations ||--o{ fund_allocations : owns
    organizations ||--o{ fund_commitments : owns
    organizations ||--o{ fund_realizations : owns
    organizations ||--o{ fund_returns : owns
    organizations ||--o{ fund_ledger_entries : audits

    accounts ||--o{ funds : "control account (21xx, policy-neutral)"
    programs ||--o{ funds : "optional program dimension"
    fiscal_periods ||--o{ fund_allocations : "period"
    fiscal_periods ||--o{ fund_realizations : "period"
    fiscal_periods ||--o{ fund_returns : "period"

    bank_accounts ||--o{ fund_allocations : "funding bank account"
    bank_accounts ||--o{ fund_realizations : "disbursement bank account"
    bank_accounts ||--o{ fund_returns : "return bank account"

    counterparties ||--o{ fund_commitments : "intended payee"
    counterparties ||--o{ fund_realizations : "payee / recipient"
    counterparties ||--o{ fund_returns : "returning party"

    business_transactions ||--o| fund_allocations : "optional cash-in source"
    business_transactions ||--o| fund_realizations : "optional bank-out source"
    business_transactions ||--o| fund_returns : "optional bank-in return"

    journal_entries ||--o| fund_allocations : "allocation GL posting"
    journal_entries ||--o| fund_realizations : "realization GL posting"
    journal_entries ||--o| fund_returns : "return GL posting"
    journal_entries ||--o{ fund_ledger_entries : "GL audit linkage"

    funds ||--o{ fund_allocations : "has allocations"
    funds ||--o{ fund_ledger_entries : "subledger mutations"

    fund_allocations ||--o{ fund_commitments : "encumbers"
    fund_allocations ||--o{ fund_realizations : "disburses"
    fund_allocations ||--o{ fund_returns : "receives returns"
    fund_allocations ||--o{ fund_ledger_entries : "allocation mutations"

    fund_commitments ||--o{ fund_realizations : "settled by"
    fund_realizations ||--o{ fund_returns : "refunded by"

    funds {
        bigint id PK
        bigint organization_id FK
        varchar code UK
        varchar name
        varchar fund_type
        bigint account_id FK
        bigint program_id FK
        varchar academic_year
        varchar legacy_code
        boolean allow_deficit
        decimal budget_amount
        varchar status
        boolean is_active
    }

    fund_allocations {
        bigint id PK
        bigint organization_id FK
        bigint fund_id FK
        bigint fiscal_period_id FK
        varchar allocation_number UK
        date allocation_date
        varchar source_type
        bigint source_account_id FK
        bigint bank_account_id FK
        bigint business_transaction_id FK
        decimal allocated_amount
        decimal committed_amount
        decimal disbursed_amount
        decimal returned_amount
        varchar status
        bigint created_by FK
        bigint approved_by FK
        bigint posted_journal_entry_id FK
        bigint reversal_journal_entry_id FK
    }

    fund_commitments {
        bigint id PK
        bigint organization_id FK
        bigint fund_id FK
        bigint fund_allocation_id FK
        varchar commitment_number UK
        date commitment_date
        date expires_at
        bigint counterparty_id FK
        decimal committed_amount
        decimal realized_amount
        decimal released_amount
        varchar status
        bigint created_by FK
        bigint approved_by FK
    }

    fund_realizations {
        bigint id PK
        bigint organization_id FK
        bigint fund_id FK
        bigint fund_allocation_id FK
        bigint fund_commitment_id FK
        bigint fiscal_period_id FK
        varchar realization_number UK
        date realization_date
        bigint counterparty_id FK
        bigint bank_account_id FK
        bigint business_transaction_id FK
        decimal amount
        decimal returned_amount
        boolean from_committed
        varchar status
        bigint created_by FK
        bigint approved_by FK
        bigint posted_by_rule_id FK
        bigint posted_journal_entry_id FK
        bigint reversal_journal_entry_id FK
    }

    fund_returns {
        bigint id PK
        bigint organization_id FK
        bigint fund_id FK
        bigint fund_allocation_id FK
        bigint fund_realization_id FK
        bigint fiscal_period_id FK
        varchar return_number UK
        date return_date
        bigint counterparty_id FK
        bigint bank_account_id FK
        bigint business_transaction_id FK
        decimal amount
        varchar status
        bigint created_by FK
        bigint approved_by FK
        bigint posted_journal_entry_id FK
        bigint reversal_journal_entry_id FK
    }

    fund_ledger_entries {
        bigint id PK
        bigint organization_id FK
        bigint fund_id FK
        bigint fund_allocation_id FK
        date entry_date
        varchar event_type
        varchar source_type
        bigint source_id
        bigint journal_entry_id FK
        bigint bank_account_id FK
        bigint counterparty_id FK
        decimal credit_amount
        decimal debit_amount
        decimal commitment_delta
        decimal running_gl_balance
        decimal running_available_balance
        varchar description
        bigint created_by FK
        timestamp created_at
    }
```

---

## 3. SPESIFIKASI DETAIL TABEL & PERUBAHAN SKEMA

### 3.1 Upgrade Tabel `funds` (Existing — `2026_08_12_100800_create_funds_table.php`)
Kolom eksisting: `id`, `organization_id`, `code`, `name`, `fund_type`, `account_id`, `start_date`, `end_date`, `budget_amount`, `description`, `status`, `is_active`, `created_at`, `updated_at`, `deleted_at`.

**Penambahan Kolom (Non-Destructive Alter):**
| Kolom Baru | Tipe | Null | Default | Keterangan |
| :--- | :--- | :---: | :---: | :--- |
| `program_id` | `BIGINT` FK $\rightarrow$ `programs.id` | YES | `NULL` | Dimensi program kegiatan terkait (`ON DELETE RESTRICT`). |
| `academic_year` | `VARCHAR(20)` | YES | `NULL` | Tahun ajaran / periode program (misal `2025/2026`). |
| `legacy_code` | `VARCHAR(20)` | YES | `NULL` | Kode referensi workbook lama (misal `2216` untuk Alokasi Ops Modul II 2025/2026) demi audit trail Phase 13. |
| `allow_deficit` | `BOOLEAN` | NO | `false` | Safe default `false` (defisit diblokir kecuali kebijakan eksplisit disetujui). |
| `closed_at` | `TIMESTAMP` | YES | `NULL` | Waktu penutupan resmi pos dana. |
| `closed_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Penyetuju penutupan pos dana. |

**Perbaikan Foreign Key & Constraints `funds`:**
- Ubah `funds_account_id_foreign` dari `ON DELETE SET NULL` $\rightarrow$ **`ON DELETE RESTRICT`** (mencegah akun GL pengendali terhapus saat masih direferensi dana).
- `chk_funds_type`: `CHECK (fund_type IN ('restricted', 'unrestricted', 'temporarily_restricted'))`
- `chk_funds_status`: `CHECK (status IN ('active', 'completed', 'cancelled'))`
- `chk_funds_budget_non_neg`: `CHECK (budget_amount >= 0.00)`
- `chk_funds_date_range`: `CHECK (start_date IS NULL OR end_date IS NULL OR end_date >= start_date)`

---

### 3.2 Upgrade Tabel `fund_allocations` (Existing — `2026_08_12_100800` + `2026_09_01_100300`)
Kolom eksisting: `id`, `organization_id`, `fund_id`, `fiscal_period_id`, `description`, `allocated_amount`, `committed_amount`, `disbursed_amount`, `returned_amount`, `status`, `created_at`, `updated_at`.

**Penambahan Kolom (Non-Destructive Alter):**
| Kolom Baru | Tipe | Null | Default | Keterangan |
| :--- | :--- | :---: | :---: | :--- |
| `allocation_number` | `VARCHAR(50)` | NO* | Backfilled | Nomor unik kanonikal `FAL/LPM/{orgId}/{YYYY}/{MM}/{seq}` (*unique per org*). |
| `allocation_date` | `DATE` | NO* | Backfilled | Tanggal efektif alokasi (untuk validasi `FiscalPeriod` & tanggal jurnal). |
| `source_type` | `VARCHAR(30)` | NO | `'internal_earmark'` | `cash_receipt`, `internal_earmark`, `opening_balance`, `reallocation`. |
| `source_account_id` | `BIGINT` FK $\rightarrow$ `accounts.id` | YES | `NULL` | Akun lawan debit saat alokasi diposting (misal Bank `1130`, Ekuitas/Surplus `3200`, atau Opening `3100`). |
| `bank_account_id` | `BIGINT` FK $\rightarrow$ `bank_accounts.id` | YES | `NULL` | Rekening bank/kas sumber dana (wajib jika `source_type = 'cash_receipt'`; dimensi *Rincian Kas Riil*). |
| `business_transaction_id` | `BIGINT` FK $\rightarrow$ `business_transactions.id` | YES | `NULL` | Tautan ke transaksi bank masuk jika bersumber dari mutasi bank. |
| `reference_document` | `VARCHAR(150)` | YES | `NULL` | Nomor SK / Nota Dinas / Berita Acara penetapan alokasi. |
| `created_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Maker penyusun alokasi. |
| `submitted_at` | `TIMESTAMP` | YES | `NULL` | Waktu pengajuan approval. |
| `approved_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Checker penyetuju (wajib `!= created_by`). |
| `approved_at` | `TIMESTAMP` | YES | `NULL` | Waktu persetujuan. |
| `rejected_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Checker penolak. |
| `rejected_at` | `TIMESTAMP` | YES | `NULL` | Waktu penolakan. |
| `rejection_reason` | `TEXT` | YES | `NULL` | Alasan penolakan wajib. |
| `posted_journal_entry_id` | `BIGINT` FK $\rightarrow$ `journal_entries.id` | YES | `NULL` | Tautan ke jurnal GL yang memposting alokasi. |
| `reversal_journal_entry_id` | `BIGINT` FK $\rightarrow$ `journal_entries.id` | YES | `NULL` | Tautan ke jurnal pembalik jika direverse. |
| `idempotency_key` | `VARCHAR(100)` | YES | `NULL` | Pencegahan duplikat request API. |

**Remediasi Constraints PostgreSQL 16.11 pada `fund_allocations`:**
```sql
-- 1. Hapus constraint lama yang belum memuat committed_amount & menghambat return-and-redisburse
ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_amounts_non_neg;
ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_disbursed_lte_allocated;

-- 2. Pasang constraint lengkap yang presisi secara matematis
ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_amounts_non_neg
  CHECK (allocated_amount >= 0.00 AND committed_amount >= 0.00 AND disbursed_amount >= 0.00 AND returned_amount >= 0.00);

ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_allocated_positive
  CHECK (allocated_amount > 0.00);

ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_returned_lte_disbursed
  CHECK (returned_amount <= disbursed_amount);

ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_available_non_neg
  CHECK ((allocated_amount - committed_amount - disbursed_amount + returned_amount) >= 0.00);

ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_net_disbursed_lte_allocated
  CHECK ((disbursed_amount - returned_amount) <= allocated_amount);

ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_status
  CHECK (status IN ('draft', 'pending_approval', 'active', 'completed', 'cancelled', 'rejected', 'reversed'));

ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_source_type
  CHECK (source_type IN ('cash_receipt', 'internal_earmark', 'opening_balance', 'reallocation'));

ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_maker_checker
  CHECK (approved_by IS NULL OR created_by IS NULL OR created_by != approved_by);
```
- Ubah FK `fund_allocations_fund_id_foreign` dari `ON DELETE CASCADE` $\rightarrow$ **`ON DELETE RESTRICT`**.
- Unique Indexes:
  - `UNIQUE (organization_id, allocation_number)`
  - `UNIQUE (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL`

---

### 3.3 Tabel Baru: `fund_commitments` (Encumbrance / Reservasi Dana — Non-GL)
| Kolom | Tipe | Null | Default | Keterangan |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` PK | NO | - | Primary key. |
| `organization_id` | `BIGINT` FK $\rightarrow$ `organizations.id` | NO | - | Tenant partition (`CASCADE`). |
| `fund_id` | `BIGINT` FK $\rightarrow$ `funds.id` | NO | - | Master Fund (`RESTRICT`). |
| `fund_allocation_id` | `BIGINT` FK $\rightarrow$ `fund_allocations.id` | NO | - | Alokasi sumber dana (`RESTRICT`). |
| `commitment_number` | `VARCHAR(50)` | NO | - | Nomor unik `FCM/LPM/{orgId}/{YYYY}/{MM}/{seq}`. |
| `commitment_date` | `DATE` | NO | - | Tanggal komitmen. |
| `expires_at` | `DATE` | YES | `NULL` | Tanggal kedaluwarsa opsional. |
| `counterparty_id` | `BIGINT` FK $\rightarrow$ `counterparties.id` | YES | `NULL` | Calon penerima dana (panitia/vendor/madrasah). |
| `description` | `VARCHAR(300)` | NO | - | Uraian kegiatan/peruntukan komitmen. |
| `reference_document` | `VARCHAR(150)` | YES | `NULL` | Nomor proposal / PO / memo. |
| `committed_amount` | `DECIMAL(18,2)` | NO | - | Nominal awal yang dikunci (`> 0`). |
| `realized_amount` | `DECIMAL(18,2)` | NO | `0.00` | Nominal komitmen yang sudah dicairkan menjadi `FundRealization`. |
| `released_amount` | `DECIMAL(18,2)` | NO | `0.00` | Nominal komitmen yang dilepas kembali ke `available`. |
| `status` | `VARCHAR(30)` | NO | `'draft'` | `draft`, `active`, `partially_realized`, `realized`, `released`, `cancelled`. |
| `created_by` | `BIGINT` FK $\rightarrow$ `users.id` | NO | - | Maker pengaju komitmen. |
| `approved_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Checker penyetuju (`!= created_by`). |
| `approved_at` | `TIMESTAMP` | YES | `NULL` | Waktu persetujuan. |
| `released_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Aktor pelepas komitmen. |
| `released_at` | `TIMESTAMP` | YES | `NULL` | Waktu pelepasan. |
| `release_reason` | `TEXT` | YES | `NULL` | Alasan pelepasan. |
| `idempotency_key` | `VARCHAR(100)` | YES | `NULL` | Anti-duplikat API. |
| `created_at` / `updated_at` | `TIMESTAMP` | NO | - | Timestamps. |

**PostgreSQL Constraints `fund_commitments`:**
- `chk_fcm_amounts_valid`: `CHECK (committed_amount > 0.00 AND realized_amount >= 0.00 AND released_amount >= 0.00 AND (realized_amount + released_amount) <= committed_amount)`
- `chk_fcm_status`: `CHECK (status IN ('draft', 'active', 'partially_realized', 'realized', 'released', 'cancelled'))`
- `chk_fcm_maker_checker`: `CHECK (approved_by IS NULL OR created_by != approved_by)`
- `UNIQUE (organization_id, commitment_number)`
- `UNIQUE (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL`

---

### 3.4 Tabel Baru: `fund_realizations` (Pencairan / Disbursement Dana — GL-Posting)
| Kolom | Tipe | Null | Default | Keterangan |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` PK | NO | - | Primary key. |
| `organization_id` | `BIGINT` FK $\rightarrow$ `organizations.id` | NO | - | Tenant partition. |
| `fund_id` | `BIGINT` FK $\rightarrow$ `funds.id` | NO | - | Master Fund (`RESTRICT`). |
| `fund_allocation_id` | `BIGINT` FK $\rightarrow$ `fund_allocations.id` | NO | - | Alokasi yang dicairkan (`RESTRICT`). |
| `fund_commitment_id` | `BIGINT` FK $\rightarrow$ `fund_commitments.id` | YES | `NULL` | Wajib terisi jika `from_committed = true` (`RESTRICT`). |
| `fiscal_period_id` | `BIGINT` FK $\rightarrow$ `fiscal_periods.id` | NO | - | Periode fiskal pencairan (`RESTRICT`). |
| `realization_number` | `VARCHAR(50)` | NO | - | Nomor unik `FRL/LPM/{orgId}/{YYYY}/{MM}/{seq}`. |
| `realization_date` | `DATE` | NO | - | Tanggal efektif pencairan kas/bank. |
| `counterparty_id` | `BIGINT` FK $\rightarrow$ `counterparties.id` | YES | `NULL` | Penerima dana (`PAYEE`, misal *FK2MI Bantarsari*). |
| `bank_account_id` | `BIGINT` FK $\rightarrow$ `bank_accounts.id` | NO | - | Rekening bank/kas sumber pencairan (dimensi *Rincian Kas Riil*). |
| `business_transaction_id` | `BIGINT` FK $\rightarrow$ `business_transactions.id` | YES | `NULL` | Tautan ke mutasi bank OUT (`ALLOCATION_DISBURSEMENT`) jika berasal dari bank import. |
| `amount` | `DECIMAL(18,2)` | NO | - | Nominal pencairan (`> 0.00`). |
| `returned_amount` | `DECIMAL(18,2)` | NO | `0.00` | Total dana yang telah dikembalikan terhadap realisasi ini (`<= amount`). |
| `from_committed` | `BOOLEAN` | NO | `false` | Menandakan apakah mencairkan dari saldo `committed_amount` (`fund_commitment_id`). |
| `description` | `VARCHAR(300)` | NO | - | Uraian transaksi pencairan. |
| `reference_document` | `VARCHAR(150)` | YES | `NULL` | Nomor kuitansi / bukti transfer / surat tugas. |
| `status` | `VARCHAR(30)` | NO | `'draft'` | `draft`, `pending_approval`, `posted`, `reversed`, `rejected`, `cancelled`. |
| `created_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Maker pengaju (nullable hanya jika sistem otomatis murni). |
| `approved_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Checker penyetuju (`NULL` untuk auto-post — Zero Identity Spoofing!). |
| `approved_at` | `TIMESTAMP` | YES | `NULL` | Waktu persetujuan. |
| `posted_by_rule_id` | `BIGINT` FK $\rightarrow$ `classification_rules.id` | YES | `NULL` | Terisi jika diposting via P9.6 Auto-Post (mutual exclusive dengan `approved_by`). |
| `posted_journal_entry_id` | `BIGINT` FK $\rightarrow$ `journal_entries.id` | YES | `NULL` | Jurnal GL `Dr 21xx / Cr Bank` (`RESTRICT`). |
| `reversal_journal_entry_id` | `BIGINT` FK $\rightarrow$ `journal_entries.id` | YES | `NULL` | Jurnal pembalik jika direverse. |
| `reversed_by` / `reversed_at` / `reversal_reason` | Metadata | YES | `NULL` | Audit reversal. |
| `rejected_by` / `rejected_at` / `rejection_reason` | Metadata | YES | `NULL` | Audit penolakan. |
| `idempotency_key` | `VARCHAR(100)` | YES | `NULL` | Anti-duplikat API. |
| `created_at` / `updated_at` | `TIMESTAMP` | NO | - | Timestamps. |

**PostgreSQL Constraints `fund_realizations`:**
- `chk_frl_amount_positive`: `CHECK (amount > 0.00)`
- `chk_frl_returned_bounds`: `CHECK (returned_amount >= 0.00 AND returned_amount <= amount)`
- `chk_frl_from_committed_link`: `CHECK (from_committed = false OR fund_commitment_id IS NOT NULL)`
- `chk_frl_status`: `CHECK (status IN ('draft', 'pending_approval', 'posted', 'reversed', 'rejected', 'cancelled'))`
- `chk_frl_maker_checker`: `CHECK (approved_by IS NULL OR created_by IS NULL OR created_by != approved_by)`
- `chk_frl_zero_spoofing`: `CHECK (NOT (approved_by IS NOT NULL AND posted_by_rule_id IS NOT NULL))`
- `UNIQUE (organization_id, realization_number)`
- `UNIQUE (organization_id, business_transaction_id) WHERE business_transaction_id IS NOT NULL AND status = 'posted'` *(partial unique index: mencegah 1 mutasi bank OUT dicairkan ganda!)*
- `UNIQUE (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL`

---

### 3.5 Tabel Baru: `fund_returns` (Pengembalian Sisa Dana — GL-Posting)
| Kolom | Tipe | Null | Default | Keterangan |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` PK | NO | - | Primary key. |
| `organization_id` | `BIGINT` FK $\rightarrow$ `organizations.id` | NO | - | Tenant partition. |
| `fund_id` | `BIGINT` FK $\rightarrow$ `funds.id` | NO | - | Master Fund (`RESTRICT`). |
| `fund_allocation_id` | `BIGINT` FK $\rightarrow$ `fund_allocations.id` | NO | - | Alokasi penerima kembalian (`RESTRICT`). |
| `fund_realization_id` | `BIGINT` FK $\rightarrow$ `fund_realizations.id` | NO | - | **WAJIB merujuk realisasi asal** (anti-phantom return!). |
| `fiscal_period_id` | `BIGINT` FK $\rightarrow$ `fiscal_periods.id` | NO | - | Periode fiskal pengembalian. |
| `return_number` | `VARCHAR(50)` | NO | - | Nomor unik `FRT/LPM/{orgId}/{YYYY}/{MM}/{seq}`. |
| `return_date` | `DATE` | NO | - | Tanggal pengembalian kas/bank. |
| `counterparty_id` | `BIGINT` FK $\rightarrow$ `counterparties.id` | YES | `NULL` | Pihak yang mengembalikan dana. |
| `bank_account_id` | `BIGINT` FK $\rightarrow$ `bank_accounts.id` | NO | - | Rekening bank/kas penerima dana kembalian. |
| `business_transaction_id` | `BIGINT` FK $\rightarrow$ `business_transactions.id` | YES | `NULL` | Opsional tautan mutasi bank IN. |
| `amount` | `DECIMAL(18,2)` | NO | - | Nominal pengembalian (`> 0.00`). |
| `reason` | `TEXT` | NO | - | Alasan / keterangan LPJ sisa dana. |
| `reference_document` | `VARCHAR(150)` | YES | `NULL` | Nomor bukti setor / LPJ kegiatan. |
| `status` | `VARCHAR(30)` | NO | `'draft'` | `draft`, `pending_approval`, `posted`, `reversed`, `rejected`, `cancelled`. |
| `created_by` / `approved_by` / `approved_at` | Audit | - | - | Maker-Checker (`approved_by != created_by`). |
| `posted_journal_entry_id` | `BIGINT` FK $\rightarrow$ `journal_entries.id` | YES | `NULL` | Jurnal GL `Dr Bank / Cr 21xx`. |
| `reversal_journal_entry_id` | `BIGINT` FK $\rightarrow$ `journal_entries.id` | YES | `NULL` | Jurnal pembalik jika direverse. |
| `idempotency_key` | `VARCHAR(100)` | YES | `NULL` | Anti-duplikat API. |
| `created_at` / `updated_at` | `TIMESTAMP` | NO | - | Timestamps. |

**PostgreSQL Constraints `fund_returns`:**
- `chk_frt_amount_positive`: `CHECK (amount > 0.00)`
- `chk_frt_status`: `CHECK (status IN ('draft', 'pending_approval', 'posted', 'reversed', 'rejected', 'cancelled'))`
- `chk_frt_maker_checker`: `CHECK (approved_by IS NULL OR created_by != approved_by)`
- `UNIQUE (organization_id, return_number)`
- `UNIQUE (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL`

---

### 3.6 Tabel Baru: `fund_ledger_entries` (Append-Only Immutable Fund Subledger)
| Kolom | Tipe | Null | Default | Keterangan |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` PK | NO | - | Primary key. |
| `organization_id` | `BIGINT` FK $\rightarrow$ `organizations.id` | NO | - | Tenant partition. |
| `fund_id` | `BIGINT` FK $\rightarrow$ `funds.id` | NO | - | Master Fund. |
| `fund_allocation_id` | `BIGINT` FK $\rightarrow$ `fund_allocations.id` | NO | - | Alokasi terkait. |
| `entry_date` | `DATE` | NO | - | Tanggal buku (*point-in-time reconstruction*). |
| `event_type` | `VARCHAR(40)` | NO | - | `ALLOCATION_POSTED`, `ALLOCATION_REVERSED`, `COMMITMENT_ACTIVATED`, `COMMITMENT_RELEASED`, `REALIZATION_POSTED`, `REALIZATION_REVERSED`, `RETURN_POSTED`, `RETURN_REVERSED`, `CLOSURE_REALLOCATED`. |
| `source_type` | `VARCHAR(40)` | NO | - | `fund_allocation`, `fund_commitment`, `fund_realization`, `fund_return`. |
| `source_id` | `BIGINT` | NO | - | ID dokumen sumber. |
| `journal_entry_id` | `BIGINT` FK $\rightarrow$ `journal_entries.id` | YES | `NULL` | Wajib NOT NULL untuk event finansial (GL-affecting); NULL hanya untuk event komitmen (memo). |
| `bank_account_id` | `BIGINT` FK $\rightarrow$ `bank_accounts.id` | YES | `NULL` | Dimensi rekening bank/kas untuk proyeksi *Rincian Kas Riil*. |
| `counterparty_id` | `BIGINT` FK $\rightarrow$ `counterparties.id` | YES | `NULL` | Dimensi penerima/penyetor dana. |
| `credit_amount` | `DECIMAL(18,2)` | NO | `0.00` | Penambahan saldo dana (`ALLOCATION_POSTED`, `RETURN_POSTED`, `REALIZATION_REVERSED`). |
| `debit_amount` | `DECIMAL(18,2)` | NO | `0.00` | Pengurangan saldo dana (`REALIZATION_POSTED`, `ALLOCATION_REVERSED`, `RETURN_REVERSED`, `CLOSURE_REALLOCATED`). |
| `commitment_delta` | `DECIMAL(18,2)` | NO | `0.00` | Perubahan komitmen (`+` saat aktif, `-` saat direalisasikan/dilepas). |
| `running_gl_balance` | `DECIMAL(18,2)` | NO | - | Snapshot saldo GL berjalan (`SUM(credit) - SUM(debit)`). |
| `running_available_balance` | `DECIMAL(18,2)` | NO | - | Snapshot saldo tersedia berjalan (`running_gl_balance - running_committed`). |
| `description` | `VARCHAR(300)` | NO | - | Deskripsi audit. |
| `created_by` | `BIGINT` FK $\rightarrow$ `users.id` | YES | `NULL` | Aktor pencatat (NULL untuk auto-post). |
| `created_at` | `TIMESTAMP` | NO | `NOW()` | **Tanpa `updated_at` — Immutable Append-Only!** |

**PostgreSQL Constraints `fund_ledger_entries`:**
- `chk_fle_amounts_non_neg`: `CHECK (credit_amount >= 0.00 AND debit_amount >= 0.00)`
- `chk_fle_not_both_sides`: `CHECK (NOT (credit_amount > 0.00 AND debit_amount > 0.00))`
- `chk_fle_non_empty_mutation`: `CHECK (credit_amount > 0.00 OR debit_amount > 0.00 OR commitment_delta != 0.00)`
- `chk_fle_gl_balance_non_neg`: `CHECK (running_gl_balance >= 0.00)`
- `chk_fle_available_non_neg`: `CHECK (running_available_balance >= 0.00)`
- `chk_fle_gl_events_require_je`: `CHECK (event_type IN ('COMMITMENT_ACTIVATED', 'COMMITMENT_RELEASED') OR journal_entry_id IS NOT NULL)`
- Index kunci: `(organization_id, fund_id, entry_date, id)`, `(organization_id, fund_allocation_id, id)`, `(organization_id, bank_account_id, fund_id)`.

---

### 3.7 Update Tabel Integrasi Eksisting
1. **`journal_entry_sources` (`chk_je_sources_type`):**
   Memperluas constraint `CHECK` agar menerima tipe sumber Phase 9:
   ```sql
   CHECK (source_type IN (
     'business_transaction', 'reversal',
     'receivable', 'receivable_allocation', 'payment_receipt',
     'credit_balance', 'credit_application', 'receivable_waiver',
     'fund_allocation', 'fund_realization', 'fund_return', 'fund_closure'
   ))
   ```
2. **`business_transactions` (Kolom Matching Deterministik P9.6):**
   Menambahkan kolom pasangan seperti P8.6 (`receivable_match_status` / `matched_receivable_id`):
   - `matched_fund_allocation_id` (`BIGINT` nullable FK $\rightarrow$ `fund_allocations.id` `ON DELETE SET NULL`)
   - `fund_match_status` (`VARCHAR(40)` nullable: `EXACT_MATCH`, `INSUFFICIENT_BALANCE`, `AMBIGUOUS`, `UNMATCHED`, `MATCHED_MANUAL`)
   - `fund_match_metadata` (`JSONB` nullable)
3. **`journal_lines` (Dimensi `program_id` — Evaluasi):**
   - Audit `P9.0` mencatat bahwa `journal_lines` telah memiliki `fund_id`, `bank_account_id`, `counterparty_id`, `receivable_id`, tetapi belum memiliki `program_id`. Penambahan `program_id` nullable FK $\rightarrow$ `programs.id` pada `journal_lines` diusulkan sebagai penyempurnaan dimensi analitis (`TD-F02` di `PHASE_9_OPEN_DECISIONS.md`) agar laporan Phase 11 dapat melakukan *drill-down* per program tanpa *join* kompleks.
