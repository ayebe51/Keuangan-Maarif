# DOKUMEN RANCANGAN MODEL DATA (DATA MODEL DESIGN)
## PHASE 8 — RECEIVABLES SUBLEDGER & SCHOOL TUITION MANAGEMENT
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED SCHEMA DESIGN (NO MIGRATIONS EXECUTED)  
**Date:** 25 November 2026  
**Document Code:** DAT-PHASE-8-MODEL  
**Database Engine:** PostgreSQL 16.11  

---

## 1. PENDAHULUAN & PRINSIP DESAIN MODEL DATA

Rancangan model data Phase 8 dirancang untuk mendukung buku pembantu piutang (*Receivables Subledger*) dengan standar akuntansi keuangan enterprise.

### Prinsip Utama Perancangan:
1. **Monetary Precision:** Seluruh kolom uang menggunakan `DECIMAL(18,2)` dan dilarang keras menggunakan tipe `FLOAT` atau `DOUBLE`.
2. **PostgreSQL-Level Integrity Constraints:** Menerapkan `CHECK`, `UNIQUE`, dan `FOREIGN KEY` constraints di level database engine untuk mencegah anomali data bahkan jika lapisan aplikasi mengalami kegagalan.
3. **Tenant Scoping:** Setiap tabel menyimpan `organization_id` sebagai partisi keamanan multi-tenant.
4. **Append-Only Subledger:** Saldo piutang dapat diaudit dan direkonstruksi setiap saat melalui tabel mutasi `receivable_ledger_entries`.
5. **Backward Compatibility:** Mempertahankan kompatibilitas dengan tabel awal `receivables` dan `receivable_allocations` (migrasi `2026_08_12_101000_create_receivables_table.php`) melalui penambahan kolom (*alter table enhancements*) dan tabel pendukung tanpa merusak foreign key eksisting ke `journal_lines`.

---

## 2. ENTITY RELATIONSHIP DIAGRAM (ERD)

```mermaid
erDiagram
    organizations ||--o{ billing_types : owns
    organizations ||--o{ tariff_versions : defines
    organizations ||--o{ receivables : bills
    organizations ||--o{ receivable_ledger_entries : audits
    
    counterparties ||--o{ receivables : "obligor (madrasah)"
    counterparties ||--o{ receivable_ledger_entries : "subledger entity"
    
    billing_types ||--o{ tariff_versions : versions
    billing_types ||--o{ invoice_items : categorized_as
    
    tariff_versions ||--o{ invoice_items : "applied tariff"
    
    receivables ||--o{ invoice_items : "has items"
    receivables ||--o{ receivable_allocations : "settled by"
    receivables ||--o{ receivable_ledger_entries : "mutations"
    receivables ||--o{ receivable_waivers : "forgiven by"
    
    payment_receipts ||--o{ receivable_allocations : "funds allocation"
    payment_receipts ||--o{ counterparty_credit_balances : "originates credit"
    counterparties ||--o{ counterparty_credit_balances : "owns credit (2200)"
    counterparty_credit_balances ||--o{ credit_balance_ledger_entries : "append-only mutations"
    counterparty_credit_balances ||--o{ receivable_allocations : "applied to invoice"
    
    business_transactions ||--o{ receivable_allocations : "payment source"
    
    journal_entries ||--o{ receivable_allocations : "linked journal"
    journal_entries ||--o{ receivable_ledger_entries : "gl linkage"
    journal_entries ||--o{ receivables : "issuance journal"

    receivables {
        bigint id PK
        bigint organization_id FK
        bigint fiscal_period_id FK
        bigint counterparty_id FK
        bigint bank_account_id FK
        varchar receivable_number UK
        varchar receivable_type
        date issue_date
        date due_date
        decimal subtotal_amount
        decimal original_amount
        decimal paid_amount
        decimal outstanding_amount
        varchar status
        bigint approved_by FK
        timestamp approved_at
        bigint posted_journal_entry_id FK
    }

    invoice_items {
        bigint id PK
        bigint organization_id FK
        bigint receivable_id FK
        bigint billing_type_id FK
        bigint tariff_version_id FK
        varchar item_name
        int quantity
        decimal unit_price
        decimal amount
    }

    receivable_allocations {
        bigint id PK
        bigint organization_id FK
        bigint receivable_id FK
        bigint business_transaction_id FK
        bigint journal_entry_id FK
        date allocation_date
        decimal amount
        decimal overpayment_amount
        varchar allocation_type
        varchar status
    }

    receivable_ledger_entries {
        bigint id PK
        bigint organization_id FK
        bigint receivable_id FK
        bigint counterparty_id FK
        date entry_date
        varchar entry_type
        decimal debit_amount
        decimal credit_amount
        decimal running_balance
        varchar reference_type
        bigint reference_id
        bigint journal_entry_id FK
    }

    tariff_versions {
        bigint id PK
        bigint organization_id FK
        bigint billing_type_id FK
        varchar school_level
        decimal amount
        date effective_from
        date effective_to
        int version
        boolean is_active
        bigint approved_by FK
    }
```

---

## 3. SPESIFIKASI SKEMA TABEL (DATA DICTIONARY)

### 3.1 Tabel: `billing_types` (Master Jenis Tagihan)
Menyimpan katalog jenis iuran dan tagihan resmi di LP Ma'arif NU PCNU Cilacap.

| Kolom | Tipe Data | Nullable | Default | Keterangan & Relasi |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` | NO | - | Primary Key |
| `organization_id` | `BIGINT` | NO | - | FK `organizations.id` (Tenant Scoping) |
| `code` | `VARCHAR(30)` | NO | - | Kode unik jenis tagihan (misal: `IURAN_RUTIN`, `SYAHRIYAH`, `SWL_ASAS`) |
| `name` | `VARCHAR(100)` | NO | - | Nama tagihan resmi |
| `category` | `VARCHAR(30)` | NO | `'routine'` | Kategori: `routine`, `tuition`, `mandatory_contribution`, `incidental` |
| `billing_cycle` | `VARCHAR(20)` | NO | `'monthly'` | Siklus penagihan: `monthly`, `semester`, `annual`, `one_time` |
| `target_account_id` | `BIGINT` | NO | - | FK `accounts.id` (Akun Kredit: misal `4100` atau `2120`) |
| `receivable_account_id` | `BIGINT` | NO | - | FK `accounts.id` (Akun Debit: misal `1210` Piutang Madrasah) |
| `is_active` | `BOOLEAN` | NO | `true` | Status keaktifan jenis tagihan |
| `description` | `TEXT` | YES | `NULL` | Catatan bisnis jenis tagihan |
| `created_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan |
| `updated_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembaruan |

**Database Constraints & Indexes:**
- `UNIQUE (organization_id, code)`
- `INDEX (organization_id, is_active)`
- `FOREIGN KEY (target_account_id) REFERENCES accounts(id)`
- `FOREIGN KEY (receivable_account_id) REFERENCES accounts(id)`

---

### 3.2 Tabel: `tariff_versions` (Snapshot & Penetapan Tarif)
Menyimpan riwayat tarif resmi berdasarkan SK Penetapan Pengurus Cabang, mencegah perubahan tarif di masa depan mengubah tagihan historis (*Non-retroactive tariff*).

| Kolom | Tipe Data | Nullable | Default | Keterangan & Relasi |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` | NO | - | Primary Key |
| `organization_id` | `BIGINT` | NO | - | FK `organizations.id` |
| `billing_type_id` | `BIGINT` | NO | - | FK `billing_types.id` |
| `school_level` | `VARCHAR(20)` | NO | `'ALL'` | Jenjang: `ALL`, `RA`, `MI`, `MTS`, `SMP`, `MA`, `SMA`, `SMK` |
| `amount` | `DECIMAL(18,2)` | NO | `0.00` | Nominal tarif per periode/unit |
| `effective_from` | `DATE` | NO | - | Tanggal mulai berlaku tarif |
| `effective_to` | `DATE` | YES | `NULL` | Tanggal berakhir (NULL = aktif tanpa batas) |
| `version` | `INT` | NO | `1` | Nomor versi tarif deterministik |
| `sk_reference` | `VARCHAR(100)` | YES | `NULL` | Nomor Surat Keputusan (SK) penetapan tarif |
| `is_active` | `BOOLEAN` | NO | `true` | Flag keaktifan tarif |
| `created_by` | `BIGINT` | YES | `NULL` | FK `users.id` (Maker) |
| `approved_by` | `BIGINT` | YES | `NULL` | FK `users.id` (Approver/Checker) |
| `approved_at` | `TIMESTAMP` | YES | `NULL` | Waktu persetujuan resmi |
| `created_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan |
| `updated_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembaruan |

**Database Constraints & Indexes:**
- `CHECK (amount >= 0.00)`
- `CHECK (effective_to IS NULL OR effective_to >= effective_from)`
- `CHECK (created_by IS NULL OR approved_by IS NULL OR created_by != approved_by)` (*Maker-Checker*)
- `UNIQUE (organization_id, billing_type_id, school_level, version)`
- `INDEX (organization_id, billing_type_id, is_active, effective_from)`

---

### 3.3 Tabel: `receivables` (Peningkatan dari Skema Eksisting)
Memperluas tabel `receivables` eksisting untuk mencakup siklus hidup penagihan (*invoicing*) terpadu.

| Kolom | Tipe Data | Nullable | Default | Keterangan & Perubahan dari Skema Eksisting |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGINT` | NO | - | Primary Key |
| `organization_id` | `BIGINT` | NO | - | FK `organizations.id` |
| `fiscal_period_id` | `BIGINT` | NO | - | FK `fiscal_periods.id` (Periode penerbitan tagihan) |
| `counterparty_id` | `BIGINT` | NO | - | FK `counterparties.id` (Madrasah yang berhutang) |
| `bank_account_id` | `BIGINT` | YES | `NULL` | FK `bank_accounts.id` (Rekening tujuan pembayaran resmi) |
| `receivable_number` | `VARCHAR(50)` | NO | - | Nomor tagihan resmi (`INV/LPM/...`) |
| `receivable_type` | `VARCHAR(30)` | NO | `'school_fee'` | Tipe tagihan: `school_fee`, `syahriyah`, `swl`, `incidental` |
| `issue_date` | `DATE` | NO | - | Tanggal terbit invoice |
| `due_date` | `DATE` | NO | - | Tanggal jatuh tempo |
| `subtotal_amount` | `DECIMAL(18,2)`| NO | `0.00` | *[Kolom Baru]* Total bruto item |
| `discount_amount`| `DECIMAL(18,2)`| NO | `0.00` | *[Kolom Baru]* Potongan/subsidi yang disahkan |
| `original_amount` | `DECIMAL(18,2)`| NO | - | Total tagihan neto yang wajib dibayar |
| `paid_amount` | `DECIMAL(18,2)`| NO | `0.00` | *[Kolom Baru]* Akumulasi pembayaran yang telah dialokasikan |
| `outstanding_amount`| `DECIMAL(18,2)`| NO | - | Sisa saldo hutang (`original_amount - paid_amount`) |
| `status` | `VARCHAR(30)` | NO | `'draft'` | Status: `draft`, `pending_approval`, `issued`, `partially_paid`, `paid`, `overdue`, `cancelled`, `reversed` |
| `description` | `TEXT` | YES | `NULL` | Catatan/berita penagihan |
| `posted_journal_entry_id` | `BIGINT`| YES | `NULL` | *[Kolom Baru]* FK `journal_entries.id` (Jurnal GL pengakuan piutang) |
| `approved_by` | `BIGINT` | YES | `NULL` | *[Kolom Baru]* FK `users.id` (Checker yang menyahkan invoice) |
| `approved_at` | `TIMESTAMP` | YES | `NULL` | *[Kolom Baru]* Waktu persetujuan |
| `created_by` | `BIGINT` | YES | `NULL` | FK `users.id` (Maker) |
| `created_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan |
| `updated_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembaruan |

**Database Constraints & Indexes:**
- `CHECK (original_amount >= 0.00)`
- `CHECK (outstanding_amount >= 0.00)` (Sudah ada di Phase 0-3)
- `CHECK (outstanding_amount <= original_amount)` (Sudah ada di Phase 0-3)
- `CHECK (paid_amount >= 0.00)`
- `CHECK (original_amount = outstanding_amount + paid_amount)` (*Mathematical Invariant*)
- `UNIQUE (organization_id, receivable_number)`
- `INDEX (organization_id, counterparty_id, status)`
- `INDEX (organization_id, due_date, status)`
- `INDEX (organization_id, posted_journal_entry_id)`

---

### 3.4 Tabel: `invoice_items` (Rincian Komponen Tagihan)
Menyimpan rincian komponen tagihan dalam 1 invoice.

| Kolom | Tipe Data | Nullable | Default | Keterangan & Relasi |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` | NO | - | Primary Key |
| `organization_id` | `BIGINT` | NO | - | FK `organizations.id` |
| `receivable_id` | `BIGINT` | NO | - | FK `receivables.id` (Cascade on Delete saat DRAFT) |
| `billing_type_id` | `BIGINT` | NO | - | FK `billing_types.id` |
| `tariff_version_id` | `BIGINT` | YES | `NULL` | FK `tariff_versions.id` (Snapshot tarif yang diterapkan) |
| `item_name` | `VARCHAR(150)`| NO | - | Nama baris tagihan |
| `quantity` | `INT` | NO | `1` | Kuantitas (misal 1 bulan atau jumlah siswa rombel) |
| `unit_price` | `DECIMAL(18,2)`| NO | `0.00` | Harga satuan |
| `amount` | `DECIMAL(18,2)`| NO | `0.00` | Subtotal baris (`quantity * unit_price`) |
| `notes` | `TEXT` | YES | `NULL` | Keterangan tambahan |
| `created_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan |
| `updated_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembaruan |

**Database Constraints & Indexes:**
- `CHECK (quantity > 0)`
- `CHECK (unit_price >= 0.00)`
- `CHECK (amount = quantity * unit_price)`
- `INDEX (organization_id, receivable_id)`
- `INDEX (organization_id, billing_type_id)`

---

### 3.5 Tabel: `receivable_allocations` (Peningkatan dari Skema Eksisting)
Menghubungkan pembayaran bank dengan tagihan invoice.

| Kolom | Tipe Data | Nullable | Default | Keterangan & Perubahan dari Skema Eksisting |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGINT` | NO | - | Primary Key |
| `organization_id` | `BIGINT` | NO | - | FK `organizations.id` |
| `receivable_id` | `BIGINT` | NO | - | FK `receivables.id` |
| `business_transaction_id`| `BIGINT`| YES | `NULL` | *[Kolom Baru]* FK `business_transactions.id` (Transaksi Uang Masuk Phase 6) |
| `journal_entry_id` | `BIGINT` | NO | - | FK `journal_entries.id` (Jurnal GL pelunasan piutang Phase 7) |
| `journal_line_id` | `BIGINT` | YES | `NULL` | FK `journal_lines.id` |
| `allocation_date` | `DATE` | NO | - | Tanggal efektif alokasi pembayaran |
| `amount` | `DECIMAL(18,2)`| NO | - | Nominal yang dialokasikan untuk memotong piutang |
| `overpayment_amount` | `DECIMAL(18,2)`| NO | `0.00` | *[Kolom Baru]* Bagian pembayaran lebih yang masuk ke Titipan Kas |
| `allocation_type` | `VARCHAR(30)` | NO | `'payment'` | Tipe: `payment`, `adjustment`, `write_off`, `reversal` |
| `status` | `VARCHAR(20)` | NO | `'allocated'` | *[Kolom Baru]* Status: `allocated`, `reversed` |
| `notes` | `TEXT` | YES | `NULL` | Keterangan alokasi |
| `created_by` | `BIGINT` | YES | `NULL` | FK `users.id` (Petugas/Sistem yang mengalokasikan) |
| `created_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan |
| `updated_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembaruan |

**Database Constraints & Indexes:**
- `CHECK (amount > 0.00)`
- `CHECK (overpayment_amount >= 0.00)`
- `INDEX (organization_id, receivable_id)`
- `INDEX (organization_id, business_transaction_id)`
- `INDEX (organization_id, journal_entry_id)`
- `INDEX (organization_id, allocation_date)`

---

### 3.6 Tabel: `receivable_ledger_entries` (Buku Pembantu Piutang Append-Only)
Tabel mutasi buku besar pembantu piutang (*Subledger*). Baris di tabel ini bersifat **IMMUTABLE (Write-Once, Never Update, Never Delete)**.

| Kolom | Tipe Data | Nullable | Default | Keterangan & Relasi |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` | NO | - | Primary Key |
| `organization_id` | `BIGINT` | NO | - | FK `organizations.id` |
| `receivable_id` | `BIGINT` | NO | - | FK `receivables.id` |
| `counterparty_id` | `BIGINT` | NO | - | FK `counterparties.id` (Madrasah terkait) |
| `entry_date` | `DATE` | NO | - | Tanggal transaksi subledger |
| `entry_type` | `VARCHAR(30)` | NO | - | Tipe mutasi: `INVOICE_ISSUED`, `PAYMENT_ALLOCATED`, `ADJUSTMENT`, `WAIVER`, `CANCELLATION`, `REVERSAL` |
| `debit_amount` | `DECIMAL(18,2)`| NO | `0.00` | Menambah saldo piutang (misal Invoice Terbit) |
| `credit_amount` | `DECIMAL(18,2)`| NO | `0.00` | Mengurangi saldo piutang (misal Pembayaran/Waiver) |
| `running_balance` | `DECIMAL(18,2)`| NO | - | Saldo akumulatif piutang madrasah setelah mutasi ini |
| `reference_type` | `VARCHAR(50)` | NO | - | Tipe dokumen sumber: `receivables`, `receivable_allocations`, `receivable_waivers` |
| `reference_id` | `BIGINT` | NO | - | ID dokumen sumber |
| `journal_entry_id` | `BIGINT` | YES | `NULL` | FK `journal_entries.id` (Tautan ke General Ledger) |
| `notes` | `TEXT` | YES | `NULL` | Deskripsi transaksi |
| `created_by` | `BIGINT` | YES | `NULL` | FK `users.id` (Aktor transaksi) |
| `created_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pencatatan immutable |

**Database Constraints & Indexes:**
- `CHECK (debit_amount >= 0.00)`
- `CHECK (credit_amount >= 0.00)`
- `CHECK ((debit_amount > 0.00 AND credit_amount = 0.00) OR (debit_amount = 0.00 AND credit_amount > 0.00))` (*Exactly One Side*)
- `CHECK (running_balance >= 0.00)` (*No Negative Balance*)
- `INDEX (organization_id, counterparty_id, entry_date)`
- `INDEX (organization_id, receivable_id)`
- `INDEX (organization_id, journal_entry_id)`

---

### 3.7 Tabel: `receivable_waivers` (Pencatatan Pembebasan/Penghapusan Piutang)
Menyimpan riwayat resmi pemutihan atau pengurangan piutang madrasah yang disahkan oleh pimpinan.

| Kolom | Tipe Data | Nullable | Default | Keterangan & Relasi |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` | NO | - | Primary Key |
| `organization_id` | `BIGINT` | NO | - | FK `organizations.id` |
| `receivable_id` | `BIGINT` | NO | - | FK `receivables.id` |
| `waiver_number` | `VARCHAR(50)` | NO | - | Nomor dokumen penetapan pemutihan |
| `waiver_amount` | `DECIMAL(18,2)`| NO | - | Nominal piutang yang dihapus/dibebaskan |
| `waiver_reason` | `TEXT` | NO | - | Alasan resmi (misal: musibah, rekomendasi MWC) |
| `legal_basis_document`| `VARCHAR(150)`| YES | `NULL` | Nomor SK Pimpinan Cabang atau Berita Acara Pleno |
| `status` | `VARCHAR(20)` | NO | `'pending'` | Status: `pending`, `approved`, `rejected` |
| `proposed_by` | `BIGINT` | NO | - | FK `users.id` (Maker pengusul pemutihan) |
| `approved_by` | `BIGINT` | YES | `NULL` | FK `users.id` (Approver berwenang) |
| `approved_at` | `TIMESTAMP` | YES | `NULL` | Waktu persetujuan |
| `journal_entry_id` | `BIGINT` | YES | `NULL` | FK `journal_entries.id` (Jurnal beban pemutihan GL) |
| `created_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan |
| `updated_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pembaruan |

**Database Constraints & Indexes:**
- `CHECK (waiver_amount > 0.00)`
- `CHECK (proposed_by != approved_by)` (*Maker-Checker Enforced*)
- `UNIQUE (organization_id, waiver_number)`
- `INDEX (organization_id, receivable_id)`
- `INDEX (organization_id, status)`

---

### 3.8 Tabel: `counterparty_credit_balances` *(Conditionally Ratified — P8.5, CR-P8-001, 26 Nov 2026)*
Menyimpan header dan proyeksi saldo kredit (*cached projection*) per sumber kelebihan pembayaran (`overpayment_credit`) atau titipan dana belum teralokasi (`unapplied_credit`) milik madrasah (`Counterparty::ROLE_SCHOOL`) yang didukung oleh Liabilitas Akun `2200` (Unapplied Cash / Titipan Kas).

> **Governance Notice:** Diratifikasi secara kondisional oleh Project Owner pada **26 November 2026** (`Opsi A — Selective Trim, A1 — Conditional Ratification`). Tabel ini **bukan** General Ledger kedua; seluruh posting GL tetap melalui Phase 7 `JournalPostingService`.

| Kolom | Tipe Data | Nullable | Default | Keterangan & Relasi |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` | NO | - | Primary Key |
| `organization_id` | `BIGINT` | NO | - | FK `organizations.id` (`ON DELETE CASCADE`) — Tenant Scoping |
| `counterparty_id` | `BIGINT` | NO | - | FK `counterparties.id` (`ON DELETE RESTRICT`) — Madrasah pemilik kredit (`ROLE_SCHOOL`) |
| `credit_number` | `VARCHAR(50)` | NO | - | Nomor unik `CRD/LPM/{org}/{YYYY}/{MM}/{seq:04d}` |
| `credit_type` | `VARCHAR(30)` | NO | `'overpayment_credit'` | Tipe: `overpayment_credit`, `unapplied_credit` |
| `source_payment_receipt_id` | `BIGINT` | YES | `NULL` | FK `payment_receipts.id` (`ON DELETE RESTRICT`) — Bukti penerimaan asal |
| `source_bank_transaction_id` | `BIGINT` | YES | `NULL` | FK `bank_transactions.id` (`ON DELETE RESTRICT`) — Provenance mutasi bank asal |
| `source_business_transaction_id` | `BIGINT` | YES | `NULL` | FK `business_transactions.id` (`ON DELETE RESTRICT`) — Provenance transaksi bisnis Phase 6/7 |
| `source_receivable_id` | `BIGINT` | YES | `NULL` | FK `receivables.id` (`ON DELETE RESTRICT`) — Invoice asal saat overpayment terjadi |
| `source_allocation_id` | `BIGINT` | YES | `NULL` | FK `receivable_allocations.id` (`ON DELETE RESTRICT`) — Alokasi pembentuk overpayment |
| `source_journal_entry_id` | `BIGINT` | YES | `NULL` | FK `journal_entries.id` (`ON DELETE SET NULL`) — Jurnal GL yang mengkredit Akun `2200` |
| `currency` | `VARCHAR(3)` | NO | `'IDR'` | Mata uang (hanya `IDR` didukung) |
| `original_amount` | `DECIMAL(18,2)` | NO | - | Nominal awal kredit yang terbentuk |
| `applied_amount` | `DECIMAL(18,2)` | NO | `0.00` | Proyeksi akumulasi kredit yang telah dipakai ke invoice |
| `reversed_amount` | `DECIMAL(18,2)` | NO | `0.00` | Proyeksi nominal kredit yang dibalikkan (*reversed*) |
| `available_amount` | `DECIMAL(18,2)` | NO | - | Proyeksi saldo kredit tersedia (`derived from credit_balance_ledger_entries`) |
| `refundable_amount` | `DECIMAL(18,2)` | NO | `0.00` | Placeholder non-fillable (`0.00`); **refund execution OUT OF SCOPE P8.5** |
| `status` | `VARCHAR(30)` | NO | `'available'` | Status: `available`, `partially_applied`, `fully_applied`, `reversed` |
| `credit_date` | `DATE` | NO | - | Tanggal akuntansi pembentukan kredit |
| `notes` | `TEXT` | YES | `NULL` | Catatan audit |
| `metadata` | `JSONB` | YES | `NULL` | Metadata non-finansial provenance |
| `created_by` | `BIGINT` | YES | `NULL` | FK `users.id` (`ON DELETE SET NULL`) — Maker/pencatat kredit |
| `approved_by` | `BIGINT` | YES | `NULL` | FK `users.id` (`ON DELETE SET NULL`) — Checker penyetuju/pengaplikasi (`MUST != created_by`) |
| `approved_at` | `TIMESTAMP` | YES | `NULL` | Waktu persetujuan oleh Checker |
| `created_at` / `updated_at` | `TIMESTAMP` | YES | `NULL` | Timestamps |

**Database Constraints & Indexes:**
- `UNIQUE (organization_id, credit_number)` (`uk_ccb_org_number`)
- `UNIQUE (organization_id, source_allocation_id) WHERE source_allocation_id IS NOT NULL` (`uk_ccb_org_source_alloc`)
- `CHECK (original_amount > 0.00)` (`chk_ccb_original_positive`)
- `CHECK (applied_amount >= 0.00)`, `CHECK (reversed_amount >= 0.00)`, `CHECK (available_amount >= 0.00)`
- `CHECK (refundable_amount >= 0.00)`, `CHECK (refundable_amount <= available_amount)`
- `CHECK (original_amount = available_amount + applied_amount + reversed_amount)` (`chk_ccb_balance_formula`)
- `CHECK (status IN ('available', 'partially_applied', 'fully_applied', 'reversed'))`
- `CHECK (credit_type IN ('overpayment_credit', 'unapplied_credit'))`
- `INDEX (organization_id, counterparty_id, status)`, `INDEX (organization_id, source_payment_receipt_id)`, `INDEX (organization_id, credit_date)`

---

### 3.9 Tabel: `credit_balance_ledger_entries` *(Append-Only Source of Truth — P8.5, CR-P8-001)*
Tabel mutasi buku besar pembantu saldo kredit (*Credit Balance Subledger*) yang bersifat **STRICTLY APPEND-ONLY & IMMUTABLE** (Write-Once, Never Update, Never Delete; diblokir di model hook `ImmutableLedgerException`).

| Kolom | Tipe Data | Nullable | Default | Keterangan & Relasi |
| :--- | :--- | :---: | :---: | :--- |
| `id` | `BIGSERIAL` | NO | - | Primary Key |
| `organization_id` | `BIGINT` | NO | - | FK `organizations.id` (`ON DELETE CASCADE`) |
| `credit_balance_id` | `BIGINT` | NO | - | FK `counterparty_credit_balances.id` (`ON DELETE RESTRICT`) |
| `counterparty_id` | `BIGINT` | NO | - | FK `counterparties.id` (`ON DELETE RESTRICT`) |
| `payment_receipt_id` | `BIGINT` | YES | `NULL` | FK `payment_receipts.id` (`ON DELETE RESTRICT`) |
| `bank_transaction_id` | `BIGINT` | YES | `NULL` | FK `bank_transactions.id` (`ON DELETE RESTRICT`) |
| `receivable_id` | `BIGINT` | YES | `NULL` | FK `receivables.id` (`ON DELETE RESTRICT`) |
| `receivable_allocation_id` | `BIGINT` | YES | `NULL` | FK `receivable_allocations.id` (`ON DELETE RESTRICT`) |
| `journal_entry_id` | `BIGINT` | YES | `NULL` | FK `journal_entries.id` (`ON DELETE SET NULL`) |
| `entry_date` | `DATE` | NO | - | Tanggal efektif akuntansi (dasar perhitungan *historical as-of*) |
| `event_type` | `VARCHAR(40)` | NO | - | `OVERPAYMENT_CREATED`, `UNAPPLIED_CREDIT_CREATED`, `CREDIT_APPLIED`, `CREDIT_APPLICATION_REVERSED`, `CREDIT_REVERSED` |
| `credit_amount` | `DECIMAL(18,2)` | NO | `0.00` | Menambah saldo kredit madrasah (kredit liabilitas `2200`) |
| `debit_amount` | `DECIMAL(18,2)` | NO | `0.00` | Mengurangi saldo kredit madrasah (debit liabilitas `2200`) |
| `running_balance` | `DECIMAL(18,2)` | NO | - | Saldo akumulatif `credit_balance_id` pasca mutasi |
| `currency` | `VARCHAR(3)` | NO | `'IDR'` | Mata uang (`IDR`) |
| `idempotency_key` | `VARCHAR(100)` | YES | `NULL` | Kunci idempoten mutasi kredit |
| `notes` | `TEXT` | YES | `NULL` | Deskripsi mutasi |
| `metadata` | `JSONB` | YES | `NULL` | Metadata provenance |
| `created_by` | `BIGINT` | YES | `NULL` | FK `users.id` (`ON DELETE SET NULL`) |
| `created_at` | `TIMESTAMP` | NO | `CURRENT_TIMESTAMP` | Waktu pencatatan immutable |

**Database Constraints & Indexes:**
- `CHECK (credit_amount >= 0.00)`, `CHECK (debit_amount >= 0.00)`
- `CHECK ((credit_amount > 0.00 AND debit_amount = 0.00) OR (debit_amount > 0.00 AND credit_amount = 0.00))` (`chk_cble_exactly_one_side`)
- `CHECK (running_balance >= 0.00)` (`chk_cble_running_balance_non_negative`)
- `CHECK (event_type IN ('OVERPAYMENT_CREATED', 'UNAPPLIED_CREDIT_CREATED', 'CREDIT_APPLIED', 'CREDIT_APPLICATION_REVERSED', 'CREDIT_REVERSED'))`
- `UNIQUE (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL` (`uk_cble_org_idempotency`)
- `INDEX (organization_id, counterparty_id, entry_date)`, `INDEX (organization_id, credit_balance_id, id)`, `INDEX (organization_id, journal_entry_id)`

---

### 3.10 Aturan Source-of-Truth, Hubungan Akun `2200`, Konkurensi & Idempotency (P8.5)

1. **Unambiguous Source-of-Truth Matrix (Larangan Competing Balances):**
   | Entitas / Kolom | Peran Semantik Tegas | Otoritas |
   | :--- | :--- | :--- |
   | `payment_receipts.unallocated_amount` | Dana masuk pada receipt yang **belum dialokasikan ke invoice** dan **belum dikonversi** menjadi saldo kredit counterparty. Konservasi: `amount = allocated_amount + overpayment_amount (transferred to credit balances) + unallocated_amount`. | Receipt-level unallocated cash pool |
   | `receivable_allocations.overpayment_amount` | **Snapshot historis immutable** atas porsi kelebihan bayar yang dihasilkan pada satu peristiwa alokasi. Tidak pernah dipakai sebagai saldo berjalan. | Historical event snapshot |
   | `credit_balance_ledger_entries` | **SINGLE SOURCE OF TRUTH (Append-Only)** untuk seluruh pergerakan saldo kredit madrasah yang dapat dipakai ke tagihan mendatang dan mendukung Liabilitas Akun `2200`. | Authoritative Credit Subledger |
   | `counterparty_credit_balances` | Header & **cached projection** dari `credit_balance_ledger_entries`. Wajib diverifikasi sinkron dengan ledger (`reconstructAvailableBalance() == available_amount`) pada setiap mutasi. | Verified Read/Lock Projection |
   | `receivable_ledger_entries` | **SINGLE SOURCE OF TRUTH (Append-Only)** khusus mutasi Aset Piutang Akun `1210` (terpisah tegas dari Liabilitas `2200`). | Authoritative Receivable Subledger |

2. **Hubungan ke GL Akun `2200` (Unapplied Cash / Titipan Kas):**
   - Setiap kredit yang tercatat di `counterparty_credit_balances` merepresentasikan sub-atribusi liabilitas madrasah di dalam Akun `2200`:
     - **Condition A (Overpayment belum di GL):** `Dr 1120 Bank (allocated + excess)` / `Cr 1210 Piutang (allocated)` / `Cr 2200 Unapplied Cash (excess)`.
     - **Condition B (Dana sudah terbukti diposting ke GL Akun `2200`):** `Dr 2200 Unapplied Cash (allocated)` / `Cr 1210 Piutang (allocated)` — sisa `excess` tetap tinggal di Akun `2200` (**ZERO second Bank debit**).
     - **Credit Application:** `Dr 2200 Unapplied Cash (applied)` / `Cr 1210 Piutang (applied)` (**ZERO Bank debit**).
   - Verifikasi apakah sebuah `PaymentReceipt` sudah berada di GL Akun `2200` **WAJIB** memeriksa eksistensi `JournalEntry` bertatus `posted` pada tenant yang sama yang terhubung via `posted_journal_entry_id` / `journal_entry_sources` dan memiliki baris `journal_lines` kredit positif pada Akun `2200` — **DILARANG** hanya mengandalkan `BusinessTransaction::isPosted()`.
   - Akun `2200` di GL dapat menampung komponen titipan non-madrasah Phase 7 lainnya; subledger kredit hanya mengklaim porsi terverifikasi miliknya.

3. **Canonical Lock Ordering (PostgreSQL Deadlock Prevention):**
   Seluruh transaksi mutasi wajib mengunci baris dalam urutan deterministik:
   `(1) payment_receipts` → `(2) receivables` → `(3) counterparty_credit_balances` → `(4) receivable_allocations` → `(5) ledger_entries` → `(6) fiscal_periods`.

4. **Idempotency & Maker-Checker:**
   - Idempotency dijamin di level database melalui partial unique indexes `uk_alloc_org_idempotency` (`receivable_allocations`), `uk_cble_org_idempotency` (`credit_balance_ledger_entries`), dan `uk_ccb_org_source_alloc` (`counterparty_credit_balances`).
   - **Maker-Checker (DEC-002):** Pembuat `counterparty_credit_balances` (`created_by`) **dilarang** menyetujui (`approved_by`) maupun mengaplikasikan (`applyToInvoice`) saldo kredit yang dibuatnya sendiri (tanpa pengecualian *implicit SuperAdmin bypass*).

---

## 4. INTEGRITAS HISTORIS & PENJAMINAN DATA

1. **Larangan Hard Delete pada Tagihan yang Telah Berstatus `ISSUED`:**
   - Tagihan yang telah disetujui dilarang keras dihapus dari database (`DELETE FROM receivables`).
   - Jika terjadi pembatalan, status tagihan diubah menjadi `CANCELLED` atau `REVERSED` dengan relasi ke jurnal pembalik.
2. **Snapshot Tarif Deterministik:**
   - Kolom `tariff_version_id` pada `invoice_items` menjamin bahwa pembentukan ulang tagihan atau audit kepatuhan dapat menelusuri secara pasti SK tarif mana yang menjadi dasar hukum penagihan saat itu.
3. **Penyelarasan Presisi Desimal:**
   - Seluruh operasi aritmatika saldo wajib menggunakan class `App\Domain\Accounting\ValueObjects\Money` berbasis `bcmath` dengan skala 2 desimal (`DECIMAL(18,2)`).
