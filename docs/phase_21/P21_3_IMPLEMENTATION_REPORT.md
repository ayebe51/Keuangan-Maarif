# P21.3 — IMPLEMENTATION REPORT: ALLOCATION POLICY PRECISION & FULL-SETTLEMENT GATE INTEGRITY (`P0-05`)

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif`  
**Phase / Scope:** `P21.3` (`P0-05A`, `P0-05B`, `P0-05C`, `P0-05D` + PostgreSQL 16.11 Concurrency & Lock Order Hardening)  
**Mode:** Controlled Implementation (Authorized explicitly for `P21.3` only)  
**Report Date:** 28 Desember 2026  

---

## A. Executive Summary

Seluruh empat kelompok perbaikan pada `P21.3` (`P0-05`) beserta unifikasi urutan row lock PostgreSQL 16.11 telah diimplementasikan dan diverifikasi tanpa menambah migration database maupun mengubah kebijakan akuntansi:

1. **P0-05A — Four-Decimal Allocation Policy Precision:** Memperbaiki pemotongan presisi `Money::of($rule['rate_value'], 4)` (argumen kedua diabaikan PHP karena `Money::of()` hanya menerima 1 parameter dan membulatkan ke 2 desimal) dengan menambahkan normalisasi tarif 4-desimal BCMath murni (`AllocationPolicyService::normalizeRateValue()`) dan kalkulasi `Money::roundHalfUp(..., 2)` pada `AllocationCalculationService::calculate()`. Tarif `0.0025` kini tersimpan, terbaca, dan terhitung presisi hingga 4 desimal tanpa kehilangan nilai, sementara nominal uang tetap 2 desimal (`DECIMAL(18,2)`).
2. **P0-05B — Full-Settlement Gate pada Seluruh Jalur Pelunasan:** Menambahkan dan mengeraskan pemanggilan `releaseGatesForPaidReceivable()` secara atomik & idempoten pada **seluruh 4 jalur** transisi piutang menuju `InvoiceStatus::PAID`:
   - `PaymentAllocationEngine::allocate()` (standard, partial, overpayment, termasuk Phase 17 `TuitionPaymentService`)
   - `PaymentAllocationEngine::recordAutomatedAllocation()` (automated exact match via `AutoPostExecutionCoordinator`)
   - `CreditBalanceService::applyToInvoice()` (aplikasi saldo kredit `2200`)
   - `ReceivableWaiverService::approve()` (hanya ketika waiver melunasi sisa tagihan yang sudah memiliki pembayaran → `PAID`; penghapusan 100% dengan `paid_amount = 0` berstatus `REVERSED` dan tidak membuka gate).
3. **P0-05C — Relock Entitlement pada Reversal Pembayaran:** Mengimplementasikan `AllocationCalculationService::relockGatesForUnpaidReceivable()` dan menghubungkannya pada `PaymentAllocationEngine::reverse()`. Entitlement yang belum dicairkan (`disbursed_amount = 0.00` & 0 realisasi `POSTED`) dikunci kembali ke `WAITING_SETTLEMENT`, sedangkan entitlement yang sudah memiliki pencairan aktif dan entitlement *supplier advance* terlindungi dari mutasi tidak sah.
4. **P0-05D — Restore Entitlement pada Reversal Fund Realization:** Mengimplementasikan `AllocationCalculationService::syncEntitlementDisbursementFromPostedRealizations()` yang menurunkan `disbursed_amount` dan `settlement_gate_status` secara otoritatif dari invariant `SUM(amount WHERE status = 'posted')` menggunakan BCMath murni, dihubungkan pada `FundRealizationService::approveAndPost()`, `FundRealizationService::reverse()`, dan `FundRealizationService::reverseSyncedForBusinessTransaction()`.
5. **PostgreSQL 16.11 Lock Order & Concurrency:** Menghilangkan potensi deadlock dua arah (`40P01`) antara domain Receivable dan Fund dengan menetapkan total lock order deterministik **`fiscal_periods` → `payment_receipts` → `receivables` → `credit_balances`/`waivers` → `funds` → `fund_allocations` → `fund_commitments` → `fund_realizations` → `allocation_entitlements` (`ORDER BY id ASC`)**. Seluruh **8 skenario multi-process concurrency** lulus `8/8 PASS` dengan `0` deadlock, diikuti `30/30 PASS` suite PG Fund/Receivable/Phase 20 eksisting dan `857/857 PASS` full SQLite regression suite.

**Final Acceptance Verdict:** **`PASS`**

---

## B. Repository Baseline Before P21.3

| Item | Nilai Terverifikasi |
|---|---|
| **Branch** | `main` |
| **HEAD Commit** | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (`test(allocation): cover policy API, split cancellation, and frontend panels`) |
| **Uncommitted `P21.1` & `P21.2` Files (Preserved Intact)** | 14 file modified + `DirectControlAccountPostingException.php`, `P21_1_*Test.php`, `P21_2_*Test.php`, `docs/phase_21/P21_1_*`, `docs/phase_21/P21_2_*` |
| **Untracked Reference/Audit Folders (Preserved Intact)** | `Sumber/`, `feature_gap_audit/`, `financial_forensic_july/`, `financial_forensic_july_supplemental/` |
| **Migration Count** | `73` (tetap `73` setelah `P21.3`; `0` migration baru) |
| **PostgreSQL `maarif_keuangan_test` Pre-Run Baseline (`04:35:37 UTC`)** | `73` migrations, `1` org (`LP-MAARIF-CLP`), `15/15` immutability triggers enabled (`0` disabled), counts: `users=25`, `journal_entries=1611`, `funds=14`, `receivables=97`, `bank_transactions=1361`, `audit_logs=3719` |

---

## C. Existing Allocation Policy Architecture

Audit menyeluruh terhadap source code aktual dan migrasi `2026_12_20_100300_create_allocation_policy_engine_tables_for_p206.php` mengonfirmasi:

1. **Schema Existing Sudah Mendukung 4 Desimal:**
   - `allocation_policy_rules.rate_value` sudah bertipe `DECIMAL(18,4)` dengan cast Eloquent `'decimal:4'` di `AllocationPolicyRule.php`.
   - `AllocationPolicyController::store()` sudah memvalidasi `'rules.*.rate_value' => ['required', 'string', 'regex:/^\d+(\.\d{1,4})?$/']`.
   - `allocation_entitlements` sudah memiliki kolom `entitled_amount DECIMAL(18,2)`, `disbursed_amount DECIMAL(18,2)`, `is_supplier_advance_eligible`, `settlement_gate_status`, dan partial unique index `uk_alloc_entitlements_org_idem`.
   - **Kesimpulan:** Tidak dibutuhkan migration baru untuk `P21.3`.
2. **Empat Cacat Aktual yang Dikonfirmasi pada Source Code Sebelum `P21.3`:**
   - `AllocationPolicyService.php:104` memanggil `Money::of($rule['rate_value'] ?? '0', 4)->getAmount()`. Signature aktual `Money::of(string|int|float|null $amount)` hanya menerima 1 parameter dan menormalisasi ke 2 desimal (`roundHalfUp($clean, 2)`), sehingga `'0.0025'` terpotong menjadi `'0.00'` dan gagal validasi `<= 0`.
   - Dari 4 jalur yang mengubah `receivables.status` menjadi `InvoiceStatus::PAID`, hanya `PaymentAllocationEngine::allocate()` yang memanggil `releaseGatesForPaidReceivable()`. Tiga jalur lain (`PaymentAllocationEngine::recordAutomatedAllocation()`, `CreditBalanceService::applyToInvoice()`, dan `ReceivableWaiverService::approve()`) belum memanggilnya.
   - `PaymentAllocationEngine::reverse()` belum memiliki mekanisme relock entitlement saat faktur `PAID` berbalik menjadi `ISSUED` atau `PARTIALLY_PAID`.
   - `FundRealizationService::reverse()` dan `reverseSyncedForBusinessTransaction()` tidak memperbarui `allocation_entitlements.disbursed_amount` maupun `settlement_gate_status`.
3. **Konflik Lock Order Kritis yang Ditemukan Sebelum `P21.3`:**
   - Jalur Receivable (`allocate`, `reverse`, `applyToInvoice`, `approve` waiver) mengunci `receivables` terlebih dahulu lalu `fiscal_periods` dan `allocation_entitlements`.
   - Jalur Fund (`FundRealizationService::approveAndPost`, `reverse`) mengunci `fiscal_periods` terlebih dahulu, lalu `allocation_entitlements`, baru kemudian `receivables` di dalam `assertEntitlementSettlementGate()`.
   - Konflik AB–BA ganda ini (`fiscal_periods <-> receivables` dan `receivables <-> allocation_entitlements`) berisiko deadlock (`SQLSTATE 40P01`) pada operasi paralel.

---

## D. Four-Decimal Precision Fix (`P0-05A`)

### Perubahan Kode
1. **`backend/app/Domain/Fund/Services/AllocationPolicyService.php`:**
   - Menghapus ketergantungan pada `Money::of()` untuk validasi tarif (`rate_value`).
   - Menambahkan helper `normalizeRateValue(mixed $rawValue): string`:
     - Menerima `string` desimal positif atau `int` yang sesuai pola `/^\d+(\.\d{1,4})?$/` (maksimal 4 angka di belakang koma; menolak float PHP, string kosong, `null`, nilai negatif, >4 desimal, dan non-numerik dengan `InvalidArgumentException`).
     - Menormalisasi dengan BCMath murni `bcadd($clean, '0', 4)` sehingga `'0.0025'` → `'0.0025'`, `'50.00'` → `'50.0000'`, `10` → `'10.0000'`.
   - Menyimpan nilai ternormalisasi `$rateVal` ke `allocation_policy_rules.rate_value`.
2. **`backend/app/Domain/Fund/Services/AllocationCalculationService.php`:**
   - Memisahkan presisi tarif (4 desimal) dari presisi nominal mata uang (2 desimal `DECIMAL(18,2)`):
     - `FIXED_PER_UNIT`: `bcmul((string) $units, (string) $rule->rate_value, 4)` → `Money::roundHalfUp(..., 2)`.
     - `PERCENTAGE`: `bcdiv((string) $rule->rate_value, '100', 8)` lalu `bcmul($basisAmount, $fraction, 8)` → `Money::roundHalfUp(..., 2)`.

### Bukti Perhitungan Empat Desimal Terverifikasi

| Mode | `rate_value` Input | Tersimpan di DB | Basis / Unit | Output `computed_amount` (2 Desimal HALF-UP) |
|---|---|---|---|---|
| `PERCENTAGE` | `'0.0025'` | `'0.0025'` | `Rp 100.000.000,00` | **`2500.00`** |
| `PERCENTAGE` | `'0.0025'` | `'0.0025'` | `Rp 100.000,00` | **`2.50`** |
| `PERCENTAGE` | `'0.0001'` | `'0.0001'` | `Rp 100.000.000,00` | **`100.00`** |
| `PERCENTAGE` | `'12.3456'` | `'12.3456'` | `Rp 100.000.000,00` | **`12345600.00`** |
| `PERCENTAGE` | `'50.00'` (legacy 2-dec) | `'50.0000'` | `Rp 100.000.000,00` | **`50000000.00`** |
| `FIXED_PER_UNIT` | `'0.0025'` | `'0.0025'` | `1000` unit | **`2.50`** |
| `FIXED_PER_UNIT` | `'0.0025'` | `'0.0025'` | `2` unit (`0.0050` HALF-UP) | **`0.01`** |
| `FIXED_PER_UNIT` | `'0.0025'` | `'0.0025'` | `1` unit (`0.0025` HALF-UP) | **`0.00`** |

---

## E. Full-Settlement Gate Release Changes (`P0-05B`)

Audit terhadap seluruh assignment `->status =` di `backend/app/Domain/Receivable` memastikan terdapat **tepat 4 jalur** yang mengubah status `Receivable` menjadi `InvoiceStatus::PAID`. Seluruhnya kini memanggil `AllocationCalculationService::releaseGatesForPaidReceivable((int) $invoice->id, $orgId)` di dalam transaksi yang sama setelah dan hanya setelah `$invoice->status === InvoiceStatus::PAID`:

| Jalur Pelunasan | File & Method | Kondisi Buka Gate | Pembayaran Parsial / Belum Lunas | Idempotent |
|---|---|---|---|---|
| 1. Standard / Partial / Overpayment / Phase 17 Tuition | `PaymentAllocationEngine::allocate()` | `newOutstanding == 0.00` → `PAID` | Tetap `WAITING_SETTLEMENT` | Ya |
| 2. Automated Exact-Match Posting | `PaymentAllocationEngine::recordAutomatedAllocation()` | `newOutstanding == 0.00` → `PAID` | Tetap `WAITING_SETTLEMENT` | Ya |
| 3. Credit Balance (`2200`) Application | `CreditBalanceService::applyToInvoice()` | `newOutstanding == 0.00` → `PAID` | Tetap `WAITING_SETTLEMENT` | Ya |
| 4. Receivable Waiver Approval | `ReceivableWaiverService::approve()` | `newOutstanding == 0.00 && paid > 0` → `PAID` | Waiver pending, parsial, atau write-off 100% (`paid == 0` → `REVERSED`) tetap `WAITING_SETTLEMENT` | Ya |

`releaseGatesForPaidReceivable()` memverifikasi ulang `$receivable->status === InvoiceStatus::PAID`, mengunci baris `allocation_entitlements` berstatus `WAITING_SETTLEMENT` secara deterministik (`ORDER BY id ASC FOR UPDATE`), lalu mengubahnya menjadi `ELIGIBLE`. Pemanggilan ulang mengembalikan `0` dan tidak membuat duplikasi maupun memicu pencairan otomatis.

---

## F. Payment Reversal Relock Changes (`P0-05C`)

- **Trigger:** `PaymentAllocationEngine::reverse()` (mencakup reversal atas alokasi pembayaran standar, pembayaran otomatis, dan pemakaian saldo kredit) kini memanggil `relockGatesForUnpaidReceivable((int) $invoice->id, $orgId)` dalam `DB::transaction` yang sama setelah `$invoice` diperbarui ke `ISSUED` atau `PARTIALLY_PAID` (`status !== InvoiceStatus::PAID`).
- **Aturan `AllocationCalculationService::relockGatesForUnpaidReceivable()`:**
  1. Memverifikasi `$receivable->status !== InvoiceStatus::PAID`.
  2. Mengunci baris `allocation_entitlements` berstatus `GATE_ELIGIBLE` dengan `ORDER BY id ASC FOR UPDATE`.
  3. Hanya mengunci kembali entitlement yang:
     - Kebijakannya mensyaratkan `requires_full_settlement = true`.
     - **Bukan** *supplier advance* (`! ($entitlement->is_supplier_advance_eligible && ($policy === null || $policy->allow_supplier_advance))`).
     - Belum memiliki pencairan (`bccomp(disbursed_amount, '0.00', 2) === 0`) **dan** tidak memiliki baris `fund_realizations` berstatus `posted`.
  4. Entitlement yang sudah dicairkan sebagian atau penuh (`disbursed_amount > 0`) **tidak** diturunkan paksa, tidak dihapus realisasinya, dan tetap mencerminkan realisasi posted yang sah.
  5. Pemanggilan berulang bersifat idempotent (`0` baris berubah).

---

## G. Fund Realization Reversal Restoration (`P0-05D`)

- **Method Kanonik:** `AllocationCalculationService::syncEntitlementDisbursementFromPostedRealizations(int $entitlementId, int $organizationId, ?Receivable $lockedReceivable = null)`
- **Invariant Wajib:**
  $$\text{disbursed\_amount} = \sum_{\substack{r \in \text{fund\_realizations} \\ r.\text{allocation\_entitlement\_id} = e.\text{id} \\ r.\text{status} = \text{'posted'}}} r.\text{amount}$$
  dihitung dengan BCMath murni (`bcadd(..., 2)`) di bawah row lock `FOR UPDATE` pada `allocation_entitlements`.
- **Integrasi pada Seluruh Jalur Mutasi Realisasi (`FundRealizationService`):**
  1. `approveAndPost()`: memverifikasi sisa hak terhadap `SUM(posted realizations)` di `assertEntitlementSettlementGate()`, menyimpan `$realization->status = STATUS_POSTED`, lalu memanggil `syncEntitlementDisbursementFromPostedRealizations()`.
  2. `reverse()`: setelah reversal jurnal via `JournalPostingService::reverse()`, pemulihan `fund_allocations`/`fund_commitments`, dan `$realization->status = STATUS_REVERSED`, memanggil `syncEntitlementDisbursementFromPostedRealizations()`.
  3. `reverseSyncedForBusinessTransaction()`: melakukan sinkronisasi entitlement identik ketika transaksi `ALLOCATION_DISBURSEMENT` dibalik melalui `BusinessTransactionPostingCoordinator::reverse()`.
- **Matriks Transisi Status Setelah Reversal Realisasi:**

| Kondisi `postedSum` | Kondisi `receivable` & Kebijakan | `disbursed_amount` | `settlement_gate_status` |
|---|---|---|---|
| `0.00` | `requires_full_settlement` & belum `PAID` (termasuk pasca payment reversal atau override) | `0.00` | **`WAITING_SETTLEMENT`** (terkunci kembali; tidak auto-aktif) |
| `0.00` | Sudah `PAID`, atau *supplier advance*, atau `!requires_full_settlement` | `0.00` | **`ELIGIBLE`** |
| `> 0.00` | *Supplier advance* & belum `PAID` | `postedSum` | **`ADVANCE_PAID`** |
| `>= entitled_amount` | `PAID` / non-advance | `postedSum` | **`DISBURSED`** |
| `0 < postedSum < entitled` | `requires_full_settlement` & belum `PAID` | `postedSum` | **`WAITING_SETTLEMENT`** (saldo realisasi tetap akurat, pencairan baru terblokir) |
| `0 < postedSum < entitled` | `PAID` / non-advance | `postedSum` | **`ELIGIBLE`** (sisa hak masih dapat dicairkan) |

---

## H. Lock Order and Concurrency Analysis

### 1. Canonical Deadlock-Free Total Lock Order (DAG)

Seluruh 6 service yang berinteraksi kini mengikuti satu hierarki lock monoton tanpa siklus (*zero backward edges*):

```text
Level 0: fiscal_periods                  (ensureDateInOpenPeriod(..., lockForUpdate: true))
Level 1: payment_receipts                (bila relevan)
Level 2: receivables                     (bila relevan; di-probe sebelum lock pada jalur Fund)
Level 3: counterparty_credit_balances / receivable_waivers
Level 4: funds -> fund_allocations -> fund_commitments -> fund_realizations -> business_transactions
         (pada jalur Receivable: receivable_allocations -> receivable_ledger_entries)
Level 5: allocation_entitlements         (ORDER BY id ASC FOR UPDATE)
```

### 2. Verifikasi Lock Order per Method

| Method | Urutan Row Lock Aktual |
|---|---|
| `PaymentAllocationEngine::allocate()` | `fiscal_periods` (L0) → `payment_receipts` (L1) → `receivables` (L2) → `credit_balances` (L3) → `receivable_allocations` → `receivable_ledger_entries` → `allocation_entitlements` (L5) |
| `PaymentAllocationEngine::recordAutomatedAllocation()` | `fiscal_periods` (L0 via `postSystemAutomated`) → `payment_receipts` (L1) → `receivables` (L2) → `receivable_allocations` → `receivable_ledger_entries` → `allocation_entitlements` (L5) |
| `PaymentAllocationEngine::reverse()` | `fiscal_periods` (L0) → `payment_receipts` (L1) → `receivables` (L2) → `credit_balances` (L3) → `receivable_allocations` → `receivable_ledger_entries` → `allocation_entitlements` (L5) |
| `CreditBalanceService::applyToInvoice()` | `fiscal_periods` (L0) → `receivables` (L2) → `credit_balances` (L3) → `receivable_allocations` → `receivable_ledger_entries` → `allocation_entitlements` (L5) |
| `ReceivableWaiverService::approve()` | `fiscal_periods` (L0) → `receivables` (L2) → `receivable_waivers` (L3) → `receivable_ledger_entries` → `allocation_entitlements` (L5) |
| `FundRealizationService::createDraft()` | `receivables` (L2, jika entitlement terhubung) → `funds` (L4a) → `fund_allocations` (L4b) → `fund_commitments` (L4c) → `allocation_entitlements` (L5) |
| `FundRealizationService::approveAndPost()` | `fiscal_periods` (L0) → `receivables` (L2, jika entitlement terhubung) → `funds` (L4a) → `fund_allocations` (L4b) → `fund_commitments` (L4c) → `fund_realizations` (L4d) → `business_transactions` → `allocation_entitlements` (L5) |
| `FundRealizationService::reverse()` | `fiscal_periods` (L0) → `receivables` (L2, jika entitlement terhubung) → `funds` (L4a) → `fund_allocations` (L4b) → `fund_commitments` (L4c) → `fund_realizations` (L4d) → `allocation_entitlements` (L5) |
| `FundRealizationService::reverseSyncedForBusinessTransaction()` | `fiscal_periods` (L0 via `JournalPostingService::reverse`) → `receivables` (L2, jika entitlement terhubung) → `funds` (L4a) → `fund_allocations` (L4b) → `allocation_entitlements` (L5) |

Shared resources lintas domain (`fiscal_periods` → `receivables` → `allocation_entitlements`) selalu dikunci dalam urutan identik di semua jalur, menghilangkan 100% potensi deadlock AB–BA (`40P01`).

---

## I. Files Changed

### File yang Dimodifikasi / Ditambahkan Khusus untuk `P21.3`

| File | Jenis | Ringkasan Perubahan |
|---|---|---|
| `backend/app/Domain/Fund/Services/AllocationPolicyService.php` | **MODIFIED** | Ganti `Money::of(..., 4)` dengan `normalizeRateValue()` pure BCMath 4 desimal; simpan `$rateVal` ternormalisasi |
| `backend/app/Domain/Fund/Services/AllocationCalculationService.php` | **MODIFIED** | Gunakan `Money::roundHalfUp(..., 2)` (scale 8 untuk persentase); keraskan `releaseGatesForPaidReceivable()`; tambah `relockGatesForUnpaidReceivable()` & `syncEntitlementDisbursementFromPostedRealizations()` |
| `backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php` | **MODIFIED** | Unifikasi lock order L0–L5; tambah `releaseGatesForPaidReceivable()` pada `recordAutomatedAllocation()`; tambah `relockGatesForUnpaidReceivable()` pada `reverse()` |
| `backend/app/Domain/Receivable/Services/CreditBalanceService.php` | **MODIFIED** | Unifikasi lock order L0–L5 pada `applyToInvoice()`; tambah `releaseGatesForPaidReceivable()` saat `PAID` |
| `backend/app/Domain/Receivable/Services/ReceivableWaiverService.php` | **MODIFIED** | Unifikasi lock order L0–L5 pada `approve()`; tambah `releaseGatesForPaidReceivable()` hanya saat `PAID` (bukan `REVERSED`) |
| `backend/app/Domain/Fund/Services/FundRealizationService.php` | **MODIFIED** | Unifikasi lock order (`receivables` L2 sebelum `funds`..`allocation_entitlements` L5) pada `createDraft`, `approveAndPost`, `reverse`, `reverseSyncedForBusinessTransaction`; derive cap & sinkronisasi entitlement dari `SUM(POSTED realizations)` |
| `backend/tests/Feature/P21_3_AllocationPrecisionAndFullSettlementGateTest.php` | **NEW** | Suite fitur SQLite mencakup P0-05A, P0-05B (4 jalur + idempotency), P0-05C, dan P0-05D |
| `backend/tests/Feature/PostgreSqlP213AllocationConcurrencyTest.php` | **NEW** | Suite multi-process concurrency PostgreSQL 16.11 untuk seluruh 8 skenario wajib Bagian 8.2 |
| `docs/phase_21/P21_3_IMPLEMENTATION_REPORT.md` | **NEW** | Laporan implementasi resmi `P21.3` |

Seluruh perubahan uncommitted `P21.1` dan `P21.2` dipertahankan utuh tanpa modifikasi.

---

## J. Backend SQLite Test Results

| Suite | Environment | Executed | Passed | Failed | Errors | Skipped | Assertions | Durasi | Status |
|---|---|---:|---:|---:|---:|---:|---:|---:|---|
| `P21_3_AllocationPrecisionAndFullSettlementGateTest.php` | SQLite `:memory:` | 4 | 4 | 0 | 0 | 0 | 88 | 5,98s | **PASS** |
| Existing Targeted Regression (`P20_6`, `AllocationPolicyApi`, `FundRealizationLifecycle`, `P85`, `P87`, `P143`) | SQLite `:memory:` | 20 | 20 | 0 | 0 | 0 | 302 | 13,64s | **PASS** |
| Laravel Pint `--test` (seluruh 8 file PHP `P21.3`) | CLI | 8 files | 8 | 0 | 0 | 0 | — | <2s | **PASS** |

---

## K. PostgreSQL Integration and Concurrency Results

Seluruh pengujian PostgreSQL 16.11 dijalankan **eksklusif** terhadap `maarif_keuangan_test` (`PG_TEST_DATABASE`):

| Suite | Environment | Executed | Passed | Failed | Errors | Skipped | Assertions | Durasi | Status |
|---|---|---:|---:|---:|---:|---:|---:|---:|---|
| **`PostgreSqlP213AllocationConcurrencyTest.php`** (8 skenario multi-process `proc_open`) | PG 16.11 (`maarif_keuangan_test`) | **8** | **8** | **0** | **0** | **0** | **105** | **32,54s** | **PASS** |
| **8 Suite PG Fund, Receivable & Phase 20 Eksisting** (`PostgreSqlP20PhaseConcurrencyTest`, `PostgreSqlFundRealizationIntegrationTest`, `PostgreSqlFundConcurrencyTest`, `PostgreSqlFundAllocationAndLedgerIntegrationTest`, `PostgreSqlReceivableConcurrencyTest`, `PostgreSqlP85ConcurrencyAndIntegrationTest`, `PostgreSqlP86BankMatchingAndAutoPostTest`, `PostgreSqlP87ReconciliationAndWaiverTest`) | PG 16.11 (`maarif_keuangan_test`) | **30** | **30** | **0** | **0** | **0** | **207** | **49,38s** | **PASS** |
| **Total PostgreSQL 16.11 (`P21.3`)** | **`maarif_keuangan_test`** | **38** | **38** | **0** | **0** | **0** | **312** | **81,92s** | **PASS** |

### Ringkasan Hasil 8 Skenario Concurrency `PostgreSqlP213AllocationConcurrencyTest`
1. **Scenario 1 (2 pembayaran paralel pada receivable sama):** `1` sukses, `1` ditolak bersih, `0` deadlock, `outstanding = 0.00`, `1` alokasi, gate `ELIGIBLE` 1x.
2. **Scenario 2 (2 automated allocation paralel):** `1` eksekusi posting non-duplikat, `1` idempoten `ALREADY_POSTED`, `0` deadlock, `1` alokasi, gate `ELIGIBLE` 1x.
3. **Scenario 3 (Payment Rp 700k & Waiver Rp 300k paralel):** Keduanya terserialisasi bersih tanpa deadlock, `paid=700k`, `waived=300k`, `outstanding=0.00`, status `PAID`, gate `ELIGIBLE`.
4. **Scenario 4 (Payment Rp 400k & Reversal Rp 600k paralel):** Keduanya terserialisasi bersih tanpa deadlock, net `paid=400k`, `outstanding=600k`, status `PARTIALLY_PAID`, gate `WAITING_SETTLEMENT`.
5. **Scenario 5 (2 reversal paralel pada FundRealization sama):** `1` sukses, `1` ditolak `InvalidFundWorkflowStateException`, `0` deadlock, `disbursed_amount = 0.00` (tidak negatif), status `ELIGIBLE`.
6. **Scenario 6 (2 reversal paralel pada 2 FundRealization berbeda di entitlement sama):** Keduanya sukses tanpa deadlock & tanpa *lost update*, `disbursed_amount = 0.00`, `fund_allocations.disbursed_amount = 0.00`, status `ELIGIBLE`.
7. **Scenario 7 (Payment reversal paralel dengan `FundRealizationService::approveAndPost`):** `0` deadlock (`40P01`), hasil konsisten atomik di kedua urutan serialisasi (`disbursed_amount === SUM(POSTED realizations)`, tanpa pencairan tidak sah bila reversal menang).
8. **Scenario 8 (Payment reversal paralel dengan pencairan parsial ke-2 pada entitlement yang sudah memiliki realisasi parsial ke-1):** `0` deadlock (`40P01`), invariant `disbursed_amount === SUM(POSTED realizations)` terpenuhi eksak (`200.000,00` bila reversal menang; `500.000,00` bila realisasi ke-2 menang sebelum reversal).

---

## L. Full Regression Results

| Suite | Environment | Executed | Passed | Failed | Errors | Skipped | Assertions | Durasi | Status |
|---|---|---:|---:|---:|---:|---:|---:|---:|---|
| **Full Backend Regression (`--filter "^((?!PostgreSql).)*$"`)** | SQLite `:memory:` | **857** | **857** | **0** | **0** | **0** | **7.318** | **704,10s** | **PASS** |

- Mencakup seluruh test `P21.1`, `P21.2`, `P21.3`, serta seluruh test Phase 1–20 non-PostgreSQL.
- *Catatan transparansi:* 5 suite PG legacy yang pada `P21.0` teridentifikasi meninggalkan residual di `org_id = 1` (`PostgreSqlBankTransferConcurrencyTest`, `PostgreSqlGoldenGateConcurrencyTest`, `PostgreSqlHumanApprovalPostingTest`, `PostgreSqlPaymentAllocationIntegrationTest`, `PostgreSqlPeriodLockConcurrencyTest`) tidak dijalankan ulang agar tidak menambah residual pada `maarif_keuangan_test` sebelum PG Test Hygiene disetujui terpisah.

---

## M. Database Isolation Evidence

Pemeriksaan read-only ke `maarif_keuangan_test` sebelum dan sesudah seluruh pengujian PostgreSQL 16.11 (`0` koneksi ke database produksi `maarif_keuangan`):

| Metrik (`maarif_keuangan_test`) | Sebelum (`04:35:37 UTC`) | Sesudah Final (`04:41:06 UTC`) | Delta |
|---|---:|---:|---:|
| `current_database()` | `maarif_keuangan_test` | `maarif_keuangan_test` | Exact match |
| `migrations` | 73 | 73 | **0** |
| `organizations` | 1 (`LP-MAARIF-CLP`) | 1 (`LP-MAARIF-CLP`) | **0** |
| Immutability triggers enabled | 15 | 15 | **0** |
| Immutability triggers disabled | 0 | 0 | **0** |
| `users` | 25 | 25 | **0** |
| `journal_entries` | 1.611 | 1.611 | **0** |
| `funds` | 14 | 14 | **0** |
| `receivables` | 97 | 97 | **0** |
| `bank_transactions` | 1.361 | 1.361 | **0** |
| `audit_logs` | 3.719 | 3.719 | **0** |

*Catatan operasional cleanup:* Pada eksekusi pertama `PostgreSqlP213AllocationConcurrencyTest`, urutan delete `classification_rules` di `tearDown()` Scenario 2 sempat tertahan FK dari `journal_entries.posted_by_rule_id` sehingga menyisakan 1 org sementara (`P213-s2-6b31e78e3ef2b`, `id = 4069`). Urutan `tearDown()` segera diperbaiki (nulling FK sirkular `business_transactions.posted_journal_entry_id` & `journal_entries.business_transaction_id/reversed_entry_id`, delete `journal_entries` sebelum `classification_rules`), org sementara `4069` dibersihkan tanpa menyentuh `org_id = 1`, lalu seluruh 8 skenario `PostgreSqlP213AllocationConcurrencyTest` dijalankan ulang hingga lulus `8/8 PASS` dengan **delta `0` eksak**.

---

## N. Accounting Architecture Compliance

| Invarian | Status | Bukti |
|---|---|---|
| Single Accounting Core (`JournalPostingService`) | **COMPLIANT** | Zero shadow accounting engine; zero jurnal langsung dari `AllocationPolicyService` atau `AllocationCalculationService` |
| `postSystemAutomated()` & `journal_entry_sources` | **COMPLIANT** | Teruji di SQLite & PG Scenario 2 (`AutoPostExecutionCoordinator` → `recordAutomatedAllocation`) |
| Maker-Checker `DEC-002` (Zero `SuperAdmin` bypass) | **COMPLIANT** | Tetap aktif penuh di seluruh workflow Policy, Payment, Waiver, Credit Balance, Fund Realization, dan Reversal |
| COA Isolation (`1210`, `21xx`, `2200`, `2300`) | **COMPLIANT** | Tidak diubah; `P21.2` guards tetap lulus dalam `857/857` |
| PostgreSQL Immutability `P14.4` | **COMPLIANT** | `15/15` triggers aktif (`0` disabled) |
| Presisi Moneter BCMath / `DECIMAL(18,2)` & Rate `DECIMAL(18,4)` | **COMPLIANT** | `0` kemunculan `(float)`, `(double)`, `floatval(` di seluruh 6 service yang diubah |
| Tenant Isolation & Fiscal Period Lock | **COMPLIANT** | `fiscal_periods` dikunci pada Level 0 di seluruh jalur mutasi |
| `RINCIAN MAKMUR` (`R14/L3`) Excluded Permanently | **COMPLIANT** | `0` kemunculan pada seluruh file `P21.3` |
| Kebijakan Accounting Owner & OBR Terbuka | **COMPLIANT** | Tidak ada hardcode persentase bisnis atau perubahan kebijakan alokasi yang disahkan |
| Migration Policy | **COMPLIANT** | `0` migration baru (`73` tetap) |
| Keutuhan `P21.1` & `P21.2` | **COMPLIANT** | Seluruh file `P21.1` & `P21.2` utuh dan lulus `857/857` |

---

## O. Known Limitations and Remaining Risks

1. **Pre-existing Legacy PG Residuals (`P21.0`):** Residual lama dari 5 suite PG legacy pada `org_id = 1` di `maarif_keuangan_test` tetap tidak diubah sesuai larangan `P21.3` (penanganan PG Test Hygiene menunggu persetujuan terpisah).
2. **Kebijakan Bisnis untuk Entitlement yang Sudah Dicairkan Sebagian/Penuh saat Payment Reversal:** Sesuai aturan Bagian 6, ketika receivable `PAID` direverse padahal entitlement sudah memiliki `disbursed_amount > 0`, sistem melindungi realisasi yang sudah terposting (tidak membatalkan otomatis atau merusak `disbursed_amount`). Jika secara operasional dana tersebut harus ditarik kembali, staf keuangan tetap wajib mengeksekusi workflow resmi `FundReturn` atau `FundRealizationService::reverse()` (yang kemudian otomatis mengunci kembali entitlement ke `WAITING_SETTLEMENT`).
3. **Working Tree Uncommitted:** Perubahan `P21.1`, `P21.2`, dan `P21.3` tetap uncommitted sesuai larangan commit/push sebelum otorisasi eksplisit Product Owner.

---

## P. Final Acceptance Verdict

| # | Kriteria Penerimaan `P21.3` | Status |
|---|---|---|
| 1 | Rate empat desimal (`0.0025`, dll.) tidak kehilangan presisi | **PASS** |
| 2 | Nominal uang tetap 2 desimal dengan HALF-UP BCMath | **PASS** |
| 3 | Seluruh 4 jalur pelunasan sah membuka Full-Settlement Gate | **PASS** |
| 4 | Pembayaran parsial / belum lunas / write-off 100% tidak membuka gate | **PASS** |
| 5 | Release gate idempotent | **PASS** |
| 6 | Reversal pembayaran mengunci kembali entitlement yang belum dicairkan | **PASS** |
| 7 | Entitlement yang sudah dicairkan tidak mengalami perubahan tidak sah | **PASS** |
| 8 | Reversal Fund Realization memulihkan `disbursed_amount` sesuai `SUM(POSTED)` | **PASS** |
| 9 | Status entitlement konsisten dengan realisasi posted & status settlement | **PASS** |
| 10 | Tidak ada double release atau double disbursement | **PASS** |
| 11 | Seluruh 8 skenario concurrency PostgreSQL 16.11 lulus (`8/8` + `30/30` PG eksisting) | **PASS** |
| 12 | Zero deadlock (`40P01`) | **PASS** |
| 13 | Tidak ada negative balance atau ketidaksesuaian ledger | **PASS** |
| 14 | Perubahan `P21.1` & `P21.2` tetap utuh (`857/857` SQLite PASS) | **PASS** |
| 15 | Tidak ada migration baru (`73` tetap) | **PASS** |
| 16 | Database produksi `maarif_keuangan` tidak disentuh | **PASS** |
| 17 | Single Accounting Core tetap utuh | **PASS** |

**FINAL VERDICT: `PASS`**

**HARD STOP:** Implementasi `P21.3` selesai. Menunggu review dan persetujuan eksplisit Product Owner sebelum melanjutkan ke `P21.4` atau operasi Git commit/push.
