# DOKUMEN TINJAUAN ADVERSARIAL & RISIKO ARSITEKTUR
## PHASE 8 — RECEIVABLES SUBLEDGER & SCHOOL TUITION MANAGEMENT
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / ADVERSARIAL THREAT MODEL (NO APPLICATION CODE)  
**Date:** 25 November 2026  
**Document Code:** ADV-PHASE-8-REVIEW  
**Threat Modeling Methodology:** STRIDE + Accounting Fraud Vector Analysis  

---

## 1. PENDAHULUAN & RUANG LINGKUP ANCAMAN

Sebagai sistem keuangan yang mengelola tagihan dan penerimaan iuran dari ratusan madrasah di Kabupaten Cilacap, **Phase 8 (Receivables Subledger)** memiliki permukaan serangan (*attack surface*) finansial yang rentan terhadap:
1. Kesalahan manusia (*human error*) dan manipulasi alokasi pembayaran.
2. Kecurangan pembukuan (*accounting fraud*), seperti *lapping*, pemutihan piutang fiktif, dan penggelembungan pendapatan (*premature revenue recognition*).
3. Serangan konkurensi (*race condition*), seperti alokasi ganda pembayaran atau penarikan saldo negatif.
4. Pelanggaran isolasi multi-tenant (*cross-tenant leakage*).

Tinjauan adversarial ini mengidentifikasi 20 vektor ancaman spesifik, skenario eksploitasi, mekanisme pertahanan (*mitigation*), serta matriks pengujian otomatis yang wajib dibuat pada saat implementasi.

---

## 2. MATRIKS ANALISIS 20 ANCAMAN & VEKTOR RISIKO

### RSK-01: Penerbitan Tagihan Duplikat (Duplicate Invoice Creation)
- **Tingkat Bahaya:** Likelihood: Medium | Impact: High
- **Skenario Ancaman:** Operator menekan tombol "Generate Tagihan" dua kali, atau sistem batch berjalan ganda, menyebabkan madrasah ditagih dua kali untuk jenis tagihan dan periode yang sama.
- **Dampak Finansial:** Piutang dan pendapatan melonjak ganda secara fiktif (*overstated assets and revenues*).
- **Mitigasi Arsitektur:**
  1. *Database Constraint:* Unique index komposit: `UNIQUE (organization_id, counterparty_id, billing_type_id, fiscal_period_id)` pada level penerbitan rutin.
  2. *Idempotency Header:* Pemeriksaan `Idempotency-Key` pada endpoint penerbitan.
- **Pengujian Wajib:** `test_duplicate_invoice_generation_prevented_by_unique_constraint`.
- **Residual Risk:** Sangat rendah (ditahan di level RDBMS PostgreSQL).

---

### RSK-02: Alokasi Ganda atas Pembayaran yang Sama (Double Allocation of Same Payment)
- **Tingkat Bahaya:** Likelihood: High | Impact: Critical
- **Skenario Ancaman:** Dua operator secara simultan membuka halaman transaksi bank masuk Rp 1.000.000,00 dan masing-masing mengalokasikannya ke invoice berbeda, sehingga dana Rp 1.000.000,00 melunasi tagihan senilai total Rp 2.000.000,00.
- **Mitigasi Arsitektur:**
  1. *Pessimistic Row Locking:* `SELECT * FROM business_transactions WHERE id = ? FOR UPDATE`.
  2. *Allocation Tracking:* Kolom `allocated_amount` pada `business_transactions` dengan check constraint: `allocated_amount <= amount`.
  3. *Atomic DB Transaction:* Transaksi di-rollback jika `allocated_amount + requested_amount > amount`.
- **Pengujian Wajib:** `test_concurrent_payment_allocation_race_condition_prevented`.
- **Residual Risk:** Nol pada engine PostgreSQL dengan isolasi transaksi yang benar.

---

### RSK-03: Alokasi Melebihi Saldo Tagihan / Saldo Piutang Negatif (Negative Outstanding Balance)
- **Tingkat Bahaya:** Likelihood: High | Impact: Critical
- **Skenario Ancaman:** Tagihan tersisa Rp 500.000,00, namun sistem menerima alokasi Rp 800.000,00 sehingga sisa tagihan menjadi -Rp 300.000,00 (anomali piutang bernilai kredit).
- **Mitigasi Arsitektur:**
  1. *PostgreSQL Check Constraint:* `ALTER TABLE receivables ADD CONSTRAINT chk_receivables_outstanding_non_negative CHECK (outstanding_amount >= 0.00)`.
  2. *Domain Guard:* `PaymentAllocationEngine` memotong maksimal sebesar `outstanding_amount`. Kelebihan uang dialihkan ke akun titipan `2200`.
- **Pengujian Wajib:** `test_over_allocation_prevented_and_negative_balance_blocked`.
- **Residual Risk:** Nol (dijaga oleh SQL CHECK constraint).

---

### RSK-04: Pengakuan Pendapatan Prematur (Premature Revenue Recognition)
- **Tingkat Bahaya:** Likelihood: Medium | Impact: High
- **Skenario Ancaman:** Draf tagihan yang belum disetujui pimpinan sudah memicu jurnal pendapatan ke GL, atau tagihan yang dibatalkan tetap diakui pendapatannya.
- **Mitigasi Arsitektur:**
  1. Draf tagihan (`status = 'draft'`) tidak pernah memanggil `JournalPostingService`.
  2. Jurnal hanya diterbitkan saat invoice berganti status menjadi `ISSUED` setelah disahkan oleh Checker (`approved_by`).
  3. Pembatalan tagihan memicu jurnal pembalik (*reversal*) terhadap akun pendapatan `4100`.
- **Pengujian Wajib:** `test_draft_invoice_produces_zero_gl_entries`.
- **Residual Risk:** Rendah.

---

### RSK-05: Tagihan Fiktif / Manipulasi Piutang (False Debt Creation / Phantom Billing)
- **Tingkat Bahaya:** Likelihood: Low | Impact: Critical
- **Skenario Ancaman:** Oknum staf membuat tagihan palsu ke madrasah tanpa dasar tarif atau SK resmi untuk menutupi selisih kas.
- **Mitigasi Arsitektur:**
  1. *Segregation of Duties (SoD):* Pembuat draf tagihan (`created_by`) dilarang keras menyetujui tagihannya sendiri (`approved_by`).
  2. *Tariff Linkage:* Setiap item tagihan wajib merujuk ke `tariff_version_id` yang telah berstatus `approved` oleh pimpinan cabang.
- **Pengujian Wajib:** `test_maker_cannot_approve_own_invoice_and_tariff_linkage_enforced`.
- **Residual Risk:** Rendah dengan tata kelola empat mata (*four-eyes principle*).

---

### RSK-06: Salah Identifikasi Pembayar / Lapping Fraud (Wrong Payer Identification)
- **Tingkat Bahaya:** Likelihood: Medium | Impact: High
- **Skenario Ancaman:** Uang setoran dari *Madrasah A* sengaja dialokasikan untuk melunasi tagihan *Madrasah B* guna menutupi tunggakan madrasah kroni (*lapping*).
- **Mitigasi Arsitektur:**
  1. *Counterparty Validation:* `PaymentAllocationEngine` memverifikasi kesesuaian antara pengirim transfer (`business_transactions.counterparty_id`) dengan obligor tagihan (`receivables.counterparty_id`).
  2. *Cross-School Allocation Guard:* Jika pembayar berbeda dengan pemilik invoice, sistem mewajibkan otorisasi tingkat `APPROVER` disertai alasan tertulis yang dicatat di Audit Log.
- **Pengujian Wajib:** `test_cross_counterparty_allocation_requires_explicit_authorization`.
- **Residual Risk:** Sedang (tergantung pada ketelitian manusia saat manual review).

---

### RSK-07: Kebocoran Akses Tagihan Antar-Tenant (Cross-Tenant Invoice Access)
- **Tingkat Bahaya:** Likelihood: Low | Impact: Critical
- **Skenario Ancaman:** User Organisasi A mengakses atau mengalokasikan invoice milik Organisasi B melalui manipulasi parameter ID pada URL (`IDOR attack`).
- **Mitigasi Arsitektur:**
  1. *TenantContext Enforcement:* Seluruh operasi Eloquent menerapkan scope global `organization_id`.
  2. *Fail-Closed Domain Check:* Verifikasi eksplisit `(int) $invoice->organization_id === (int) TenantContext::getTenantId()`. Jika berbeda, seketika lemparkan `CrossTenantViolationException`.
- **Pengujian Wajib:** `test_cross_tenant_invoice_access_and_allocation_strictly_forbidden`.
- **Residual Risk:** Sangat rendah.

---

### RSK-08: Kebocoran Alokasi Pembayaran Antar-Tenant (Cross-Tenant Payment Allocation)
- **Tingkat Bahaya:** Likelihood: Low | Impact: Critical
- **Skenario Ancaman:** Mutasi bank milik Organisasi A dialokasikan untuk memotong piutang di Organisasi B.
- **Mitigasi Arsitektur:**
  Validasi silang: `payment.organization_id === invoice.organization_id === allocation.organization_id`.
- **Pengujian Wajib:** `test_cross_tenant_payment_allocation_triggers_exception`.
- **Residual Risk:** Nol.

---

### RSK-09: Pemutihan Piutang Tanpa Izin (Unauthorized Debt Waiver / Write-off Fraud)
- **Tingkat Bahaya:** Likelihood: Low | Impact: Critical
- **Skenario Ancaman:** Staf menghapuskan piutang madrasah secara sepihak untuk menggelapkan kas pelunasan.
- **Mitigasi Arsitektur:**
  1. Tabel terpisah `receivable_waivers` dengan kolom `proposed_by` dan `approved_by` (`proposed_by != approved_by`).
  2. Kewajiban menyertakan nomor dokumen dasar hukum (`legal_basis_document`).
  3. Menerbitkan jurnal beban resmi di GL melalui Single Accounting Core.
- **Pengujian Wajib:** `test_waiver_requires_dual_authorization_and_legal_document`.
- **Residual Risk:** Rendah.

---

### RSK-10: Pembatalan Tagihan Sepihak Setelah Terbit (Unauthorized Invoice Cancellation)
- **Tingkat Bahaya:** Likelihood: Medium | Impact: High
- **Skenario Ancaman:** Invoice berstatus `ISSUED` dibatalkan begitu saja tanpa jejak akuntansi, merusak sinkronisasi GL 1210.
- **Mitigasi Arsitektur:**
  1. Invoice `ISSUED` yang dibatalkan wajib melalui proses `REVERSAL`.
  2. Jurnal GL pembalik diterbitkan secara otomatis oleh sistem.
  3. Invoice yang sudah memiliki alokasi pembayaran (`paid_amount > 0`) dilarang dibatalkan sebelum alokasi pembayarannya direverse terlebih dahulu.
- **Pengujian Wajib:** `test_issued_invoice_cancellation_requires_reversal_and_unallocated_state`.
- **Residual Risk:** Rendah.

---

### RSK-11: Perubahan Tarif Berlaku Surut (Retroactive Tariff Mutation)
- **Tingkat Bahaya:** Likelihood: Medium | Impact: High
- **Skenario Ancaman:** Administrator mengedit tarif iuran, lalu tagihan bulan-bulan lampau ikut berubah nilainya secara otomatis.
- **Mitigasi Arsitektur:**
  1. Pola `TariffVersion`: Tarif bersifat *versioned* dan *immutable*. Perubahan tarif menerbitkan `version` baru dengan rentang tanggal `effective_from`.
  2. Kolom `tariff_version_id` dan `unit_price` di-*snapshot* permanen pada tabel `invoice_items`.
- **Pengujian Wajib:** `test_tariff_update_does_not_mutate_historical_invoice_items`.
- **Residual Risk:** Nol.

---

### RSK-12: Duplikasi Jurnal GL Pelunasan (Double Journal Posting on Allocation)
- **Tingkat Bahaya:** Likelihood: High | Impact: Critical
- **Skenario Ancaman:** Alokasi pembayaran menghasilkan dua entri jurnal GL kembar akibat retry HTTP atau double-click user.
- **Mitigasi Arsitektur:**
  1. Pemanfaatan `JournalEntrySource` dari Phase 7 dengan `source_type = 'RECEIVABLE_ALLOCATION'` dan `source_id = allocation_id`.
  2. Constraint unik: satu alokasi hanya boleh memiliki tepat satu jurnal GL.
- **Pengujian Wajib:** `test_allocation_journal_posting_is_strictly_idempotent`.
- **Residual Risk:** Nol.

---

### RSK-13: Bypass Penguncian Periode Fiskal (Fiscal Period Lock Bypass)
- **Tingkat Bahaya:** Likelihood: High | Impact: Critical
- **Skenario Ancaman:** Operator memposting pelunasan piutang bertanggal pada bulan yang sudah ditutup buku (`CLOSED`), merusak laporan keuangan periode lampau.
- **Mitigasi Arsitektur:**
  Pemanggilan wajib `FiscalPeriodService::ensureDateInOpenPeriod($date, $orgId, lockForUpdate: true)` sebelum eksekusi alokasi dan penerbitan jurnal.
- **Pengujian Wajib:** `test_allocation_on_closed_period_triggers_closed_period_exception`.
- **Residual Risk:** Nol.

---

### RSK-14: Kegagalan Transaksi Parsial / Ketidaksinkronan Database (Partial Transaction Failure)
- **Tingkat Bahaya:** Likelihood: Medium | Impact: High
- **Skenario Ancaman:** Baris alokasi tersimpan, namun pemotongan saldo invoice atau jurnal GL gagal, meninggalkan database dalam status korup.
- **Mitigasi Arsitektur:**
  Seluruh rangkaian alokasi dibungkus dalam `DB::transaction(function() { ... })`. Setiap error melempar exception dan membatalkan seluruh operasi secara atomik.
- **Pengujian Wajib:** `test_atomic_rollback_on_gl_posting_failure_during_allocation`.
- **Residual Risk:** Nol (ACID Guarantee PostgreSQL).

---

### RSK-15: Kondisi Balapan Alokasi Bersamaan (Race Condition in High Concurrency)
- **Tingkat Bahaya:** Likelihood: High | Impact: Critical
- **Skenario Ancaman:** 10 proses simultan mencoba melunasi invoice yang sama senilai Rp 1.000.000,00 dengan pembayaran Rp 1.000.000,00.
- **Mitigasi Arsitektur:**
  `SELECT * FROM receivables WHERE id = ? FOR UPDATE`. Sembilan proses lainnya akan menunggu lock (*queueing*), dan begitu giliran tiba, membaca saldo `outstanding_amount = 0.00` dan menolak alokasi berikutnya dengan `InsufficientOutstandingAmountException`.
- **Pengujian Wajib:** `PostgreSqlReceivableConcurrencyTest` (simulasi multi-thread / multi-process aktif di PostgreSQL 16.11).
- **Residual Risk:** Sangat rendah.

---

### RSK-16: Pengembalian Dana Tidak Sah (Erroneous / Fraudulent Refund)
- **Tingkat Bahaya:** Likelihood: Low | Impact: High
- **Skenario Ancaman:** Kelebihan bayar dikembalikan (*refund*) ke rekening pribadi staf, bukan ke rekening resmi madrasah.
- **Mitigasi Arsitektur:**
  Refund hanya dapat ditransfer ke rekening bank madrasah yang telah terdaftar dan terverifikasi di master data `counterparties`. Memerlukan persetujuan ganda (*Dual Approval*).
- **Pengujian Wajib:** `test_refund_destination_must_match_verified_counterparty_bank`.
- **Residual Risk:** Rendah.

---

### RSK-17: Konversi Liabilitas Titipan Kas Menjadi Pendapatan Tanpa Dasar Bukti (Unapplied Cash Siphoning)
- **Tingkat Bahaya:** Likelihood: Medium | Impact: Critical
- **Skenario Ancaman:** Saldo titipan kas di Akun 2200 sengaja diakui sebagai pendapatan lain-lain (*Direct Income*) oleh staf untuk menutupi target keuangan tanpa konfirmasi madrasah.
- **Mitigasi Arsitektur:**
  1. Reklasifikasi Akun 2200 ke Pendapatan 4100 mewajibkan dokumen Berita Acara Reklasifikasi dan persetujuan `APPROVER`.
  2. Resolusi ke piutang wajib memiliki tautan sah ke ID invoice yang terverifikasi.
- **Pengujian Wajib:** `test_unapplied_cash_resolution_requires_supporting_evidence_and_checker`.
- **Residual Risk:** Rendah.

---

### RSK-18: Diskrepansi Saldo Subledger vs General Ledger Akun 1210 (Subledger to GL Discrepancy)
- **Tingkat Bahaya:** Likelihood: Medium | Impact: Critical
- **Skenario Ancaman:** Saldo total invoice di subledger tidak sama dengan saldo GL 1210 akibat adanya jurnal manual atau bug mutasi.
- **Mitigasi Arsitektur:**
  1. *Subledger Reconciliation Guard:* Larangan membuat jurnal manual ke Akun 1210 tanpa mengaitkan `receivable_id`.
  2. *Automated Invariant Check:* Cron validator yang membandingkan $\sum \text{outstanding\_amount}$ dengan saldo buku besar `1210`. Jika ada selisih, sistem memblokir tutup buku.
- **Pengujian Wajib:** `test_subledger_to_gl_exact_reconciliation_invariant`.
- **Residual Risk:** Sangat rendah.

---

### RSK-19: Manipulasi Pembulatan Pecahan Desimal (Penny Shaving / Rounding Theft)
- **Tingkat Bahaya:** Likelihood: Low | Impact: Medium
- **Skenario Ancaman:** Eksploitasi pembulatan sen pada kalkulasi diskon atau subsidi bertingkat.
- **Mitigasi Arsitektur:**
  Penggunaan `bcmath` dengan skala 2 desimal melalui class `Money`. Tidak ada pembulatan floating-point.
- **Pengujian Wajib:** `test_monetary_precision_avoids_floating_point_drift`.
- **Residual Risk:** Nol.

---

### RSK-20: Penolakan Audit / Ketiadaan Jejak Provenance (Audit Trail Erasure)
- **Tingkat Bahaya:** Likelihood: Low | Impact: High
- **Skenario Ancaman:** Aktor menghapus riwayat perubahan status invoice atau alokasi untuk menghilangkan jejak kesalahan.
- **Mitigasi Arsitektur:**
  Tabel `audit_logs` dan `receivable_ledger_entries` bersifat *append-only*. Database user aplikasi tidak memiliki hak `DELETE` atau `TRUNCATE` pada tabel audit tersebut.
- **Pengujian Wajib:** `test_audit_trail_recorded_on_every_receivable_lifecycle_event`.
- **Residual Risk:** Nol.

---

## 3. RINGKASAN STRATEGI PENGUJIAN ADVERSARIAL

Seluruh 20 risiko di atas dipetakan ke dalam test suite resmi yang wajib dijalankan pada akhir implementasi Phase 8 (Subphase P8.8 — Golden Gate):
- **100% Negative Invariant Tests:** Setiap mitigasi diuji dengan mengirimkan payload yang salah (*malformed / malicious input*) dan memastikan sistem menolak dengan exception yang tepat.
- **High Concurrency PostgreSQL Tests:** Pengujian simultan 10-20 workers menggunakan database PostgreSQL 16.11 asli untuk membuktikan kekebalan terhadap race condition.
