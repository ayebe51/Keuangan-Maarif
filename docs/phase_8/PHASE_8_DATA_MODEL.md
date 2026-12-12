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

## 4. INTEGRITAS HISTORIS & PENJAMINAN DATA

1. **Larangan Hard Delete pada Tagihan yang Telah Berstatus `ISSUED`:**
   - Tagihan yang telah disetujui dilarang keras dihapus dari database (`DELETE FROM receivables`).
   - Jika terjadi pembatalan, status tagihan diubah menjadi `CANCELLED` atau `REVERSED` dengan relasi ke jurnal pembalik.
2. **Snapshot Tarif Deterministik:**
   - Kolom `tariff_version_id` pada `invoice_items` menjamin bahwa pembentukan ulang tagihan atau audit kepatuhan dapat menelusuri secara pasti SK tarif mana yang menjadi dasar hukum penagihan saat itu.
3. **Penyelarasan Presisi Desimal:**
   - Seluruh operasi aritmatika saldo wajib menggunakan class `App\Domain\Accounting\ValueObjects\Money` berbasis `bcmath` dengan skala 2 desimal (`DECIMAL(18,2)`).
