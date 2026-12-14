# DOKUMEN DESAIN KONTRAK API (API DESIGN & SPECIFICATIONS)
## PHASE 8 — RECEIVABLES SUBLEDGER & SCHOOL TUITION MANAGEMENT
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / PROPOSED API SPECIFICATION (NO ENDPOINTS IMPLEMENTED)  
**Date:** 25 November 2026  
**Document Code:** API-PHASE-8-CONTRACT  
**Standards:** RESTful JSON API, Laravel Sanctum Bearer Token, Tenant-Scoped  

---

## 1. PRINSIP UMUM & KONVENSI KONTRAK API

1. **Autentikasi & Otorisasi:**
   - Semua request wajib menyertakan header: `Authorization: Bearer <token>` dan `Accept: application/json`.
   - Otorisasi diverifikasi berbasis Spatie Laravel Permission dan RBAC Phase 2.
2. **Multi-Tenant Scoping:**
   - User terikat pada `organization_id` yang aktif. Seluruh query dan mutasi secara otomatis difilter dalam partisi organisasi user terkait. Upaya mengakses resource antar-organisasi menghasilkan error `403 Forbidden` (`CrossTenantViolationException`).
3. **Idempotency Control:**
   - Seluruh endpoint mutasi finansial (`POST /receivables`, `POST /receivable-allocations`, `POST /receivables/{id}/approve`) wajib menerima header opsional/rekomendasi:
     `Idempotency-Key: <UUIDv4>`
   - Request berulang dengan key yang sama dalam kurun waktu 24 jam mengembalikan respons hasil transaksi asli tanpa melakukan duplikasi mutasi.
4. **Format Moneter:**
   - Seluruh nilai moneter direpresentasikan sebagai string numerik 2 desimal (contoh: `"852000.00"`) untuk mencegah pembulatan floating-point pada serialisasi JSON.

---

## 2. KATALOG ENDPOINT BERDASARKAN MODUL

```text
/api/v1
├── Master Data & Tarif
│   ├── GET    /billing-types
│   ├── POST   /billing-types
│   ├── GET    /tariffs
│   ├── POST   /tariffs
│   └── POST   /tariffs/{id}/approve
├── Penagihan & Invoice
│   ├── GET    /receivables
│   ├── POST   /receivables
│   ├── POST   /receivables/batch-generate
│   ├── GET    /receivables/{id}
│   ├── POST   /receivables/{id}/submit
│   ├── POST   /receivables/{id}/approve
│   └── POST   /receivables/{id}/cancel
├── Alokasi Pembayaran
│   ├── GET    /receivable-allocations
│   ├── POST   /receivable-allocations
│   ├── POST   /receivable-allocations/auto-match
│   ├── POST   /receivable-allocations/{id}/reverse
│   └── POST   /unapplied-cash/allocate-to-receivable
├── Pembebasan & Penyesuaian (Waivers)
│   ├── POST   /receivables/{id}/waivers
│   └── POST   /receivable-waivers/{id}/approve
└── Laporan & Rekonsiliasi Operasional
    ├── GET    /reports/receivable-aging
    └── GET    /reports/subledger-reconciliation
```

---

## 3. SPESIFIKASI DETAIL ENDPOINT

### 3.1 Modul Master Data & Tarif

#### 1. `GET /api/v1/billing-types`
- **Tujuan:** Mengambil daftar katalog jenis tagihan resmi di organisasi.
- **Permission:** `receivable.view`
- **Response `200 OK`:**
  ```json
  {
    "success": true,
    "data": [
      {
        "id": 1,
        "code": "IURAN_RUTIN",
        "name": "Iuran Rutin Bulanan Madrasah",
        "category": "routine",
        "billing_cycle": "monthly",
        "target_account_id": 18,
        "receivable_account_id": 8,
        "is_active": true
      }
    ]
  }
  ```

#### 2. `POST /api/v1/tariffs`
- **Tujuan:** Membuat draf usulan penetapan tarif baru (*Maker*).
- **Permission:** `master_data.manage`
- **Request Body:**
  ```json
  {
    "billing_type_id": 1,
    "school_level": "MI",
    "amount": "150000.00",
    "effective_from": "2026-03-01",
    "effective_to": null,
    "sk_reference": "SK-012/PC-LPM/II/2026"
  }
  ```
- **Response `201 Created`:** Mengembalikan objek draf tarif baru (`status: draft`).

#### 3. `POST /api/v1/tariffs/{id}/approve`
- **Tujuan:** Menyetujui dan mengaktifkan tarif baru (*Checker* / Segregation of Duties).
- **Permission:** `receivable.approve` (Maker dilarang approve draf sendiri).
- **Response `200 OK`:** Tarif resmi berstatus aktif (`version` terbit).

---

### 3.2 Modul Penagihan & Invoice (Billing)

#### 4. `GET /api/v1/receivables`
- **Tujuan:** Mengambil daftar tagihan madrasah dengan filter fleksibel.
- **Permission:** `receivable.view`
- **Query Parameters:**
  - `counterparty_id` (int): Filter madrasah tertentu
  - `status` (string): `draft`, `issued`, `partially_paid`, `paid`, `overdue`
  - `fiscal_period_id` (int): Filter periode tagihan
  - `due_date_from`, `due_date_to` (date)
  - `is_overdue` (boolean): Hanya tampilkan tagihan menunggak
- **Response `200 OK`:**
  ```json
  {
    "success": true,
    "data": [
      {
        "id": 12,
        "receivable_number": "INV/LPM/1/2026/03/00012",
        "counterparty": {
          "id": 4,
          "code": "MI-DARWATA-01",
          "name": "MI Darwata Sindangbarang"
        },
        "issue_date": "2026-03-01",
        "due_date": "2026-03-20",
        "original_amount": "852000.00",
        "paid_amount": "0.00",
        "outstanding_amount": "852000.00",
        "status": "issued"
      }
    ],
    "meta": { "total": 1, "page": 1, "per_page": 15 }
  }
  ```

#### 5. `POST /api/v1/receivables`
- **Tujuan:** Membuat satu draf tagihan baru secara manual.
- **Permission:** `receivable.create`
- **Request Body:**
  ```json
  {
    "counterparty_id": 4,
    "fiscal_period_id": 2,
    "issue_date": "2026-03-01",
    "due_date": "2026-03-20",
    "description": "Tagihan Iuran Rutin & Modul Semester Genap 2026",
    "items": [
      {
        "billing_type_id": 1,
        "item_name": "Iuran Rutin Madrasah Maret 2026",
        "quantity": 1,
        "unit_price": "500000.00"
      },
      {
        "billing_type_id": 3,
        "item_name": "Sumbangan Modul ASAS",
        "quantity": 1,
        "unit_price": "352000.00"
      }
    ]
  }
  ```
- **Validation Rules:**
  - `counterparty_id`: Wajib ada dan bertipe `ROLE_SCHOOL`.
  - `items`: Minimal 1 item, total kalkulasi item harus sinkron dengan `original_amount`.
  - `due_date`: Harus sama atau setelah `issue_date`.
- **Response `201 Created`:** Draf tagihan tersimpan (`status: draft`).

#### 6. `POST /api/v1/receivables/batch-generate`
- **Tujuan:** Menerbitkan draf tagihan massal untuk seluruh madrasah binaan berdasarkan tarif aktif.
- **Permission:** `receivable.create`
- **Request Body:**
  ```json
  {
    "fiscal_period_id": 2,
    "billing_type_ids": [1],
    "issue_date": "2026-03-01",
    "due_date": "2026-03-20"
  }
  ```
- **Response `202 Accepted`:** Batch job dijadwalkan, mengembalikan `batch_id` dan estimasi jumlah tagihan yang diproses.

#### 7. `POST /api/v1/receivables/{id}/approve`
- **Tujuan:** Menyetujui draf invoice dan menerbitkannya secara sah (`status = 'issued'`). Memicu penerbitan nomor tagihan kanonikal dan jurnal akuntansi pengakuan piutang di General Ledger (pada model akrual).
- **Permission:** `receivable.approve` (Checker Enforced: `user_id != created_by`).
- **Response `200 OK`:**
  ```json
  {
    "success": true,
    "message": "Invoice berhasil disahkan dan diterbitkan.",
    "data": {
      "id": 12,
      "receivable_number": "INV/LPM/1/2026/03/00012",
      "status": "issued",
      "approved_by": 2,
      "approved_at": "2026-03-01T08:30:00Z",
      "posted_journal_entry_id": 101
    }
  }
  ```

---

### 3.3 Modul Alokasi Pembayaran (Payment Allocation)

#### 8. `POST /api/v1/receivable-allocations`
- **Tujuan:** Mengeksekusi alokasi uang masuk dari mutasi bank/kas terhadap satu atau beberapa tagihan piutang.
- **Permission:** `receivable.allocate`
- **Header:** `Idempotency-Key: <UUID>`
- **Request Body (Contoh 1:N & Overpayment):**
  ```json
  {
    "business_transaction_id": 450,
    "allocation_date": "2026-03-10",
    "notes": "Pelunasan iuran via transfer BRI Giro 308",
    "allocations": [
      {
        "receivable_id": 12,
        "amount": "852000.00"
      }
    ],
    "handle_overpayment": "stage_to_unapplied_cash"
  }
  ```
- **Proses Atomik:**
  1. Validasi saldo pembayaran $\ge \sum \text{amount}$.
  2. Kunci baris invoice dan transaksi pembayaran (`SELECT ... FOR UPDATE`).
  3. Potong saldo `outstanding_amount` pada masing-masing invoice.
  4. Jika ada kelebihan pembayaran, masukkan ke titipan kas `2200`.
  5. Catat mutasi di `receivable_ledger_entries`.
  6. Terbitkan jurnal pelunasan berpasangan via `JournalPostingService`.
- **Response `201 Created`:**
  ```json
  {
    "success": true,
    "message": "Alokasi pembayaran berhasil dieksekusi secara atomik.",
    "data": {
      "business_transaction_id": 450,
      "total_allocated": "852000.00",
      "overpayment_amount": "0.00",
      "linked_journal_id": 145,
      "invoices_updated": [
        {
          "receivable_id": 12,
          "allocated_amount": "852000.00",
          "remaining_outstanding": "0.00",
          "new_status": "paid"
        }
      ]
    }
  }
  ```

#### 9. `POST /api/v1/unapplied-cash/allocate-to-receivable`
- **Tujuan:** Mengalokasikan saldo titipan kas yang sudah ada di Akun `2200` (akibat transfer belum teridentifikasi atau kelebihan bayar masa lalu) ke invoice tagihan yang baru teridentifikasi.
- **Permission:** `receivable.allocate`
- **Request Body:**
  ```json
  {
    "counterparty_id": 4,
    "source_unapplied_transaction_id": 310,
    "receivable_id": 15,
    "allocation_amount": "300000.00",
    "allocation_date": "2026-04-05",
    "notes": "Pemotongan saldo lebih bulan Maret untuk tagihan April"
  }
  ```
- **Response `200 OK`:** Jurnal mutasi `Dr 2200` / `Cr 1210` diterbitkan, saldo titipan berkurang, piutang terpotong.

---

### 3.4 Modul Pembebasan & Penyesuaian (Waivers)

#### 10. `POST /api/v1/receivables/{id}/waivers`
- **Tujuan:** Mengajukan usulan pemutihan piutang (*Maker*).
- **Permission:** `receivable.adjust`
- **Request Body:**
  ```json
  {
    "waiver_amount": "500000.00",
    "waiver_reason": "Madrasah terdampak bencana banjir bandang, rekomendasi MWC No. 05/MWC/III/2026",
    "legal_basis_document": "SK-042/PC-LPM/III/2026"
  }
  ```
- **Response `201 Created`:** Usulan tercatat dengan status `pending`.

#### 11. `POST /api/v1/receivable-waivers/{id}/approve`
- **Tujuan:** Menyetujui pemutihan piutang (*Approver* / Segregation of Duties).
- **Permission:** `receivable.approve_waiver`
- **Response `200 OK`:** Menghapus saldo piutang dan menerbitkan jurnal beban sosial di General Ledger.

---

### 3.5 Modul Laporan & Rekonsiliasi Operasional

#### 12. `GET /api/v1/reports/receivable-aging`
- **Tujuan:** Mengambil laporan penuaan piutang (*Aging Report*) per madrasah.
- **Permission:** `receivable.view`
- **Query Parameters:** `as_of_date` (default: hari ini).
- **Response `200 OK`:**
  ```json
  {
    "success": true,
    "as_of_date": "2026-03-31",
    "summary": {
      "current_not_due": "45000000.00",
      "overdue_1_30_days": "12500000.00",
      "overdue_31_60_days": "5200000.00",
      "overdue_61_90_days": "1800000.00",
      "overdue_above_90_days": "650000.00",
      "total_outstanding": "65150000.00"
    },
    "details_by_school": [ ... ]
  }
  ```

#### 13. `GET /api/v1/reports/subledger-reconciliation`
- **Tujuan:** Memvalidasi keseimbangan saldo Buku Pembantu Piutang terhadap General Ledger Akun `1210`.
- **Permission:** `audit.view` / `report.view`
- **Response `200 OK`:**
  ```json
  {
    "success": true,
    "reconciliation_status": "BALANCED",
    "general_ledger_1210_balance": "65150000.00",
    "subledger_outstanding_total": "65150000.00",
    "discrepancy": "0.00",
    "verified_at": "2026-03-31T23:59:59Z"
  }
  ```

---

## 4. STANDAR STATUS CODE & EXCEPTION MAPPING

| Kode HTTP | Error Code Sistem | Makna & Skenario Pemicu |
| :---: | :--- | :--- |
| **`400 Bad Request`** | `INSUFFICIENT_OUTSTANDING_AMOUNT` | Nilai alokasi melebihi sisa saldo tagihan tanpa opsi overpayment. |
| **`403 Forbidden`** | `CROSS_TENANT_VIOLATION` | Percobaan mengakses invoice atau pembayaran dari organisasi berbeda. |
| **`403 Forbidden`** | `SEGREGATION_OF_DUTIES_VIOLATION` | Maker mencoba menyetujui invoice atau aturan yang ia buat sendiri. |
| **`409 Conflict`** | `CLOSED_FISCAL_PERIOD` | Percobaan menerbitkan invoice atau jurnal pada tanggal periode fiskal tertutup. |
| **`409 Conflict`** | `CONCURRENT_ALLOCATION_CONFLICT` | Baris transaksi sedang dikunci proses lain atau saldo telah berubah saat proses alokasi. |
| **`422 Unprocessable`**| `INVALID_MONETARY_DECIMAL` | Input nominal bukan representasi moneter desimal yang valid. |
| **`422 Unprocessable`**| `INVOICE_ITEM_SUM_MISMATCH` | Penjumlahan kuantitas * harga satuan item tidak sama dengan total tagihan. |
