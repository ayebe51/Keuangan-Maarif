# P22.0-R1 — FINAL GOVERNANCE CONSISTENCY CORRECTION (ADDENDUM TO P22.0-R)

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Repository:** `ayebe51/Keuangan-Maarif` (`main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309`)  
**Stage:** `P22.0-R1` — Final Governance Documentation Consistency Addendum  
**Mode:** `STRICT READ-ONLY — DOCUMENTATION ONLY (ADDENDUM)`  
**Audit Date:** 2026-12-30  
**Target Addendum:** [`docs/roadmaps/P22_0R1_FINAL_GOVERNANCE_CONSISTENCY_CORRECTION.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R1_FINAL_GOVERNANCE_CONSISTENCY_CORRECTION.md)  
**Amends (Without Modifying Source File):** [`docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md)

---

## 1. Executive Summary

Dokumen ini adalah **Correction Addendum resmi** terhadap [`P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md) untuk menutup empat inkonsistensi yang ditemukan pada review Product Owner sebelum tanda tangan keputusan dilakukan:

1. **Decision Count Reconciliation:** Mengoreksi kesalahan tulis pada `P22.0-R` §31.1 & §35 yang menyebut `18` item Product Owner + `1` Accounting Owner (`= 19`), padahal jumlah aktual pada worksheet adalah **`17` item Product Owner (§31.1)** + **`1` item Accounting Owner (§31.2)** = **`18` Total Actionable Approval Items** (dengan `9` Original `DEC-W1-*` IDs, `10` New `DEC-P22-*` IDs, dan `DEC-W1-05` sebagai parent non-approval). Juga menyelaraskan perlakuan `DEC-W1-02` (`APPROVED` vs `DEFERRED BY PO`) di seluruh gate `P22.1`.
2. **Billing Architecture Risk Calibration (`DEC-P22-008`):** Menghilangkan frasa absolut **`ZERO REGRESSION`** dan **`100% Aman`** pada Option B (§19 `P22.0-R`), mengkalibrasi ulang seluruh opsi secara seimbang, dan menegaskan status Option B sebagai **`TECHNICAL RECOMMENDATION — PENDING PRODUCT OWNER APPROVAL`**.
3. **Actual Accounting Receipt Lifecycle Verification:** Menggantikan penyederhanaan *"Dr 1120 Bank (atau 2200 Unapplied Cash) / Cr 1210"* di §25 `P22.0-R` dengan penelusuran langsung dari source code untuk 8 event keuangan aktual (`Direct identified receipt`, `Bank transfer pending review`, `Validated bank receipt`, `Unapplied cash receipt`, `Credit allocation to invoice`, `Partial payment`, `Full settlement`, dan `Overpayment`).
4. **H-03, H-04 & H-05 Legacy Tuition vs New Program Billing Disposition:** Memisahkan tegas bahwa pembuatan tabel staging `ProgramBillingBatch` baru **tidak** otomatis memperbaiki bug `H-03` (`school_level` vs `school_level_filter`) maupun `H-04` (ketiadaan `idempotency_key` di `tuition_billing_batches`) pada jalur `IURAN_SISWA` eksisting.

---

## 2. Scope and Read-Only Guardrails

| Guardrail | Kepatuhan | Bukti |
|---|---|---|
| Documentation-only addendum (zero code/test/migration/config edits) | **PATUH** | `git diff --stat` & `git diff --cached --name-status` kosong |
| Tidak mengubah dokumen lama (`WAVE_1`, `P22.0`, `P22.0-R`, `OPEN_DECISIONS.md`, Phase 21) | **PATUH** | Hanya 1 file baru ini dibuat (`P22_0R1_...`) |
| Zero DB access/mutation (`maarif_keuangan`, `maarif_keuangan_test` port `5432`, UAT, scratch) | **PATUH** | Verifikasi akuntansi dilakukan dari PHP source & migrasi |
| Zero `P22.1`–`P22.5` coding atau perbaikan `H-01`–`H-05` | **PATUH** | `73` file migrasi tetap utuh |
| Git HEAD & working tree terlindungi | **PATUH** | `main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309` |
| Zero fabricated PO / Accounting Owner approval | **PATUH** | Seluruh decision tetap `PENDING` |

---

## 3. Source Document References

Dokumen tata kelola yang dirujuk dan source code PHP/migrasi yang diaudit langsung pada `P22.0-R1`:
- **Dokumen Tata Kelola:** [`P22_0R_...md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0R_DECISION_REGISTER_RECONCILIATION_AND_ARCHITECTURE_GOVERNANCE.md), [`P22_0_...md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/P22_0_PRODUCT_OWNER_DECISION_REGISTER_AND_SCOPE_FREEZE.md), [`WAVE_1_...md`](file:///d:/apss-source/Keuangan%20maarif/docs/roadmaps/WAVE_1_READ_ONLY_ROADMAP_VALIDATION_AND_IMPLEMENTATION_PLAN.md), [`PHASE_21_FINAL_SIGN_OFF_REPORT.md`](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/PHASE_21_FINAL_SIGN_OFF_REPORT.md), [`OPEN_DECISIONS.md`](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md), [`AGENTS.md`](file:///d:/apss-source/Keuangan%20maarif/AGENTS.md).
- **Source Code Akuntansi & Penerimaan:** [`PaymentReceiptService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentReceiptService.php), [`PaymentAllocationEngine.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php), [`CreditBalanceService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/CreditBalanceService.php), [`UnappliedPaymentResolutionService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/UnappliedPaymentResolutionService.php), [`UnappliedCashHandler.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Accounting/Services/UnappliedCashHandler.php), [`AllocationCalculationService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Services/AllocationCalculationService.php), [`InvoiceService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/InvoiceService.php), [`JournalPostingService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Accounting/Services/JournalPostingService.php), [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php), [`TuitionBillingController.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionBillingController.php), [`tuitionApi.ts`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/tuitionApi.ts).

---

## 4. Decision Count Reconciliation

Inspeksi baris-per-baris pada `P22_0R_...md` §31.1 & §31.2 mengonfirmasi daftar aktual sebagai berikut:

| Kategori / Worksheet | Daftar ID Aktual di §31 | Jumlah Aktual | Tertulis Keliru di `P22.0-R` |
|---|---|---:|---|
| **Worksheet Product Owner (§31.1)** | `#1 DEC-W1-01`, `#2 DEC-P22-001`, `#3 DEC-W1-02`, `#4 DEC-W1-03`, `#5 DEC-W1-04`, `#6 DEC-P22-002`, `#7 DEC-P22-003`, `#8 DEC-P22-004`, `#9 DEC-P22-005`, `#10 DEC-P22-007`, `#11 DEC-W1-09`, `#12 DEC-P22-008`, `#13 DEC-W1-06`, `#14 DEC-W1-07`, `#15 DEC-P22-009`, `#16 DEC-W1-08`, `#17 DEC-P22-010` | **17** | §31.1 heading L505 & §35 L952 menyebut **`18`** |
| **Worksheet Accounting Owner (§31.2)** | `#18 DEC-P22-006` | **1** | §35 L952 menyebut `Worksheet PO 18 item + Accounting Owner 1 item` (= 19) |
| **Total Actionable Approval Items** | §31.1 + §31.2 | **18** | Secara implisit terbaca 19 |

---

## 5. Historical Decision Count vs Approval Count

Untuk mencegah ambiguitas saat audit maupun tanda tangan, berlaku pemisahan tiga hitungan berbeda berikut:

| Jenis Hitungan | Rincian | Jumlah | Keterangan |
|---|---|---:|---|
| **A. Historical Original Decision IDs** | `DEC-W1-01` s.d. `DEC-W1-09` | **9** | `DEC-W1-05` tetap berstatus `REQUIRES DECOMPOSITION — NOT APPROVED` (parent non-approval); `8` lainnya masuk Worksheet PO. |
| **B. New P22 Decision IDs** | `DEC-P22-001` s.d. `DEC-P22-010` | **10** | `9` masuk Worksheet PO (`001`–`005`, `007`–`010`) + `1` masuk Worksheet Accounting Owner (`DEC-P22-006`). |
| **C. Total Actionable Approval Items** | `8` Original PO + `9` New PO + `1` Accounting Owner | **18** | **`17` PO items + `1` Accounting Owner item**. Parent `DEC-W1-05` **tidak** dihitung sebagai item pengesahan tambahan. |

---

## 6. P22.1 Blocker Gate Consistency

Menjawab kontradiksi antara `P22.0-R` §27.2 (*"`DEC-W1-02` atau diputuskan eksplisit ditunda"*) vs §30/§35/§36 (*"`7` keputusan wajib disahkan sebelum `P22.1`"*):

1. **Apakah `DEC-W1-02` (NPSN/NSM) selalu hard-blocker untuk `P22.1`?**  
   **TIDAK sebagai implementasi teknis, YA sebagai keputusan gate.** Artinya Product Owner **boleh** memilih salah satu dari dua jalur di Worksheet #3 (`DEC-W1-02`):
   - **Jalur 1 (`APPROVED` — Opsi A/B/C):** PO menetapkan aturan NPSN/NSM (`Opsi A`/`Opsi B`) dan langsung masuk scope `P22.1`, atau memilih `Opsi C` (tidak tambah di Wave 1).
   - **Jalur 2 (`DEFERRED BY PO`):** PO menunda keputusan kebijakan NPSN/NSM ke fase setelah `P22.1`.
2. **Konsekuensi Wajib Jika `DEC-W1-02 = DEFERRED BY PO`:**
   - Seluruh penambahan kolom `npsn`/`nsm`, validasi jenjang Kemenag vs sekolah umum, serta pembuatan *partial unique index* NPSN/NSM **wajib dikeluarkan total** dari scope `P22.1` (termasuk tidak membuat asumsi kolom tersebut ada pada UI/API `P22.1`).
   - Enam keputusan `P22.1` lainnya (`DEC-W1-01`, `DEC-W1-03`, `DEC-W1-04`, `DEC-P22-001`, `DEC-P22-002`, `DEC-P22-003`) tetap **HARD BLOCKER** wajib `APPROVED` agar konsolidasi Master Madrasah & Tahun Ajaran `P22.1` dapat diotorisasi.
   - Status pada register dicatat sebagai **`DEFERRED BY PO`** (bukan `APPROVED`).

---

## 7. Billing Architecture Risk Calibration (`DEC-P22-008`)

Menimbang pemisahan fundamental: **tabel staging terpisah tidak otomatis membentuk business engine terpisah.** Baik Option A, B, maupun C wajib berjalan di atas `InvoiceService`, Receivable Subledger `1210`, `PaymentAllocationEngine`, `JournalPostingService`, `FiscalPeriodService`, `Maker-Checker DEC-002`, dan mekanisme reversal kanonik.

### Kalibrasi Ulang Penilaian Option B (*Separate Batch Staging Aggregate/Tables + Shared Core*)

| Dimensi Evaluasi | Penilaian yang Sah Secara Teknis (Menggantikan Klaim Absolut P22.0-R §19) |
|---|---|
| **P17 database constraints & triggers** | Terhindar dari perubahan struktural langsung pada `tuition_billing_batches` & triggers (`2026_12_15_100300`), **namun tetap membutuhkan regression verification** terhadap suite `P171–P178`. |
| **Shared `InvoiceService` & Subledger `1210`** | Terdapat **integration risk** pada kontrak DTO, penomoran invoice, `program_id` propagation (`DEC-P22-007`), serta `SubledgerGlReconciliationService`. |
| **Shared `JournalPostingService` & `FiscalPeriod`** | Terdapat **accounting integration risk** yang wajib dibuktikan lewat feature tests & period-close gate verification (`0.00` delta). |
| **Payment Center & Full-Settlement Gate** | Terdapat **interoperability risk** (multi-invoice allocation & release/relock entitlements `P21.3` harus diuji ujung-ke-ujung untuk faktur batch program). |
| **Idempotency & Maker-Checker** | Membutuhkan **concurrency test terisolasi** (`pg_advisory_xact_lock` + unique key) & **negative self-approval test** (`DEC-002`). |
| **Reversal** | Membutuhkan test lintas status batch vs invoice (`DEC-P22-009` via `InvoiceService::cancel()`). |
| **Overall Regression Risk** | **`LOWER STRUCTURAL REGRESSION RISK — FULL SHARED-SERVICE REGRESSION REQUIRED`** |
| **Accounting Compatibility** | **`ARCHITECTURALLY COMPATIBLE SUBJECT TO IMPLEMENTATION AND INDEPENDENT VERIFICATION`** |
| **Status Option B** | **`TECHNICAL RECOMMENDATION — PENDING PRODUCT OWNER APPROVAL`** *(bukan keputusan final)* |

---

## 8. Actual Accounting Receipt Lifecycle

Penelusuran langsung terhadap service backend menghasilkan matriks kejadian keuangan aktual berikut:

| Event | Preconditions | Actual Service / Method | Debit | Credit | Subledger | Journal Source | Reversal | Status |
|---|---|---|---|---|---|---|---|---|
| **Direct identified receipt** *(terverifikasi, belum pernah ke GL 2200)* | `PaymentReceipt` tervalidasi (`cash` di akun 1110, atau `bank_transfer` tertaut `BankTransaction` Cash-In); `unallocated_amount >= alloc`; invoice `ISSUED`/`PARTIALLY_PAID`/`OVERDUE`; `FiscalPeriod` open; Maker != Checker (`DEC-002`) | `PaymentReceiptService::registerManual` / `registerFromBankTransaction` *(non-GL)* -> `PaymentAllocationEngine::allocate` / `allocateMulti` (`L255-354`) | Bank/Kas (`1110`/`1120`/`1130`/`1140`) = `allocatedAmount` | Piutang (`1210`) = `allocatedAmount` | `ReceivableSubledgerService::recordPaymentAllocation` (Credit) | `source_type = 'receivable_allocation'`, `entry_type = 'payment'` | `PaymentAllocationEngine::reverse()` -> `JournalPostingService::reverse()` + subledger debit + relock gate | **`VERIFIED IN SOURCE`** |
| **Bank transfer pending review** | Metode non-cash tanpa `bank_transaction_id` | `PaymentReceiptService::registerManual` (`L210-227`) | **Tidak ada jurnal GL** | **Tidak ada jurnal GL** | Tidak ada (diblokir di `PaymentAllocationEngine` & `CreditBalanceService`) | Tidak ada | Wajib via `linkBankTransaction()` dulu atau `reject`/cancel receipt | **`VERIFIED IN SOURCE`** |
| **Validated bank receipt (registration only)** | `BankTransaction` Cash-In terverifikasi & exact amount match (`DEC-P214R-01`) | `PaymentReceiptService::registerFromBankTransaction` (`L38-127`) atau `linkBankTransaction` (`L269-450`) | **Tidak ada jurnal GL saat registrasi receipt** *(jurnal dibentuk saat alokasi atau saat parkir `2200`)* | **Tidak ada jurnal GL saat registrasi receipt** | Tidak ada pergerakan piutang sebelum `allocate()` atau `parkAsCredit` | Tidak ada (hanya `AuditService::log`) | Belum ada mutasi GL; receipt dapat ditolak jika belum dialokasi | **`VERIFIED IN SOURCE`** |
| **Unapplied cash receipt (Titipan `2200`)** | *Jalur 1:* `BusinessTransaction` bertipe `UNAPPLIED_CASH` / target `2200`. *Jalur 2:* `PaymentReceipt` terverifikasi diparkir ke kredit saat belum ada invoice (`parkAsCredit`) | *Jalur 1:* `UnappliedCashHandler::createDraft` (`L101-175`). *Jalur 2:* `UnappliedPaymentResolutionService::resolve` -> `CreditBalanceService::recordFromUnappliedReceipt` (`L278-375`) | Bank/Kas (`11xx`) = `amount` *(Condition A; jika GL `2200` sudah ada dari `BusinessTransaction`, **zero** second Bank debit!)* | Unapplied Cash / Titipan (`2200`) = `amount` | `CounterpartyCreditBalance` (`UNAPPLIED_CREDIT`) + `CreditBalanceLedgerEntry` (Credit) | `'business_transaction'` *(Jalur 1)* atau `'credit_balance'` *(Jalur 2 Condition A)* | `CreditBalanceService::reverseUnappliedCredit()` (`L885-960`) -> `JournalPostingService::reverse()` | **`VERIFIED IN SOURCE`** |
| **Credit allocation to invoice (Saldo `2200` -> `1210`)** | `CounterpartyCreditBalance` berstatus `AVAILABLE`/`PARTIALLY_APPLIED` (telah di-approve Maker-Checker jika perlu); `available_amount >= amount`; invoice terbuka | *Jalur A (Credit Balance):* `CreditBalanceService::applyToInvoice` (`L473-757`). *Jalur B (Receipt sudah di GL `2200`):* `PaymentAllocationEngine::allocate` Condition B (`L224-254`) | **Unapplied Cash (`2200`) = `amount`** *(ZERO Bank Debit!)* | **Piutang Madrasah (`1210`) = `amount`** | `ReceivableSubledgerService::recordPaymentAllocation` + `CreditBalanceLedgerEntry` (`CREDIT_APPLIED`) | `'credit_application'` *(Jalur A)* atau `'receivable_allocation'` *(Jalur B)*; `entry_type = 'adjustment'` | `PaymentAllocationEngine::reverse()` -> `JournalPostingService::reverse()` + `CreditBalanceService::reverseApplication()` + relock gate | **`VERIFIED IN SOURCE`** |
| **Partial payment** | `0 < allocatedAmount < invoice.outstanding_amount` (`allowPartial = true`) | `PaymentAllocationEngine::allocate` / `allocateMulti` (`L398-417`) atau `CreditBalanceService::applyToInvoice` | Sesuai sumber (`11xx` jika langsung, `2200` jika dari titipan) | Piutang (`1210`) = `allocatedAmount` | `ReceivableSubledgerService` mencatat `allocatedAmount`; status -> `PARTIALLY_PAID` | `'receivable_allocation'` / `'credit_application'` | `PaymentAllocationEngine::reverse()` mengembalikan status `PARTIALLY_PAID` -> `ISSUED` | **`VERIFIED IN SOURCE`** |
| **Full settlement (`PAID` + Gate)** | Pembayaran/kredit melunasi sisa tagihan (`newOutstanding == 0.00`) | `PaymentAllocationEngine::allocate` (`L419-422`), `allocateMulti`, `recordAutomatedAllocation`, `CreditBalanceService::applyToInvoice` (`L738-742`) -> `AllocationCalculationService::releaseGatesForPaidReceivable` (`L193-225`) | Sesuai jalur pelunasan (lihat atas) | Piutang (`1210`) sisa tagihan; **Gate Release tidak memposting GL tambahan** (hanya ubah `allocation_entitlements` `waiting -> eligible`) | `invoice.status = PAID`; `AllocationEntitlement` menjadi `GATE_ELIGIBLE` | Sama dengan alokasi pelunas *(realisasi Fund `21xx` terjadi terpisah pada Phase 9)* | `PaymentAllocationEngine::reverse()` memanggil `relockGatesForUnpaidReceivable()` (`P21.3`) | **`VERIFIED IN SOURCE`** |
| **Overpayment** | Nominal alokasi melebihi `invoice.outstanding_amount` dengan `allowOverpayment = true` atau `remainingAction = park_as_credit` | `PaymentAllocationEngine::allocate` Condition A (`L258-295`, `L435-445`) / `allocateMulti` (`L768-788`) -> `CreditBalanceService::recordFromOverpayment` | Bank/Kas (`11xx`) = `allocated + overpayment` *(1 line debit)* | Line 1: `1210` (`allocated`); Line 2: **`2200` Unapplied Cash (`overpayment`)** | `ReceivableSubledger` (`allocated`) + `CounterpartyCreditBalance` (`OVERPAYMENT`, `available = overpayment`) | `'receivable_allocation'` | Diblokir jika kredit overpayment sudah dipakai; jika belum, `reverse()` + `reverseUnusedCredit()` | **`VERIFIED IN SOURCE`** |

---

## 9. Direct Payment vs Unapplied Cash vs Later Allocation

Koreksi redaksi atas `P22.0-R` §25 Baris #2:
- **TIDAK BOLEH** disederhanakan menjadi *"Dr 1120 (atau 2200) / Cr 1210"* sebagai 1 peristiwa tunggal, karena dalam aplikasi aktual itu adalah **3 kejadian akuntansi berbeda dengan 3 kontrol audit berbeda**:
  1. **Event A — Direct Identified Payment:** Kas/Bank masuk langsung diidentifikasi ke piutang -> **`Dr Bank (11xx) / Cr Piutang (1210)`** (atau plus `Cr 2200` bila ada *overpayment*).
  2. **Event B — Unapplied Cash / Titipan (`2200`):** Uang masuk tanpa faktur siap alokasi -> **`Dr Bank (11xx) / Cr Titipan/Unapplied Cash (2200)`**. Piutang `1210` **belum berkurang** dan Full-Settlement Gate **tetap terkunci**.
  3. **Event C — Later Credit Allocation (`2200 -> 1210`):** Reklasifikasi saldo titipan/overpayment ke piutang tertentu -> **`Dr Titipan/Unapplied Cash (2200) / Cr Piutang (1210)`** dengan **ZERO Bank Debit**, dijamin oleh [`UnappliedCashGlVerifier`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/UnappliedCashGlVerifier.php) agar tidak terjadi pencatatan kas ganda.

---

## 10. Accounting Owner Evidence Requirements (`DEC-P22-006`)

Seluruh 10 butir bukti siklus akuntansi berikut kini lengkap untuk pertimbangan **Accounting Owner** (`PENDING ACCOUNTING OWNER APPROVAL`):
1. **Current Issuance Journal:** `InvoiceService::issue()` (`Dr 1210 / Cr BillingType.target_account_id` per grup akun).
2. **Direct Payment Journal:** Verified in `PaymentAllocationEngine::allocate()` Condition A (`Dr 11xx / Cr 1210`).
3. **Unapplied Cash Receipt Journal:** Verified in `UnappliedCashHandler` & `CreditBalanceService::recordFromUnappliedReceipt()` (`Dr 11xx / Cr 2200`).
4. **Later Credit Allocation Journal:** Verified in `CreditBalanceService::applyToInvoice()` & `PaymentAllocationEngine::allocate()` Condition B (`Dr 2200 / Cr 1210`, zero second Bank debit).
5. **Full-Settlement Behavior:** Verified in `PaymentAllocationEngine`, `CreditBalanceService`, & `AllocationCalculationService::releaseGatesForPaidReceivable()` (unlock `waiting -> eligible`, zero direct GL journal saat release).
6. **Allocation Entitlement Recognition:** Terikat pada `AllocationCalculationService` + `Fund` subledger `21xx` (Phase 9/20.6).
7. **Receivable Subledger Reconciliation:** `SubledgerGlReconciliationService` (`1210`) & close gate `FiscalPeriodService::closePeriod()`.
8. **Fund Reconciliation:** `FundGlReconciliationService` (`21xx`) & close gate `FiscalPeriodService::closePeriod()`.
9. **Reversal Behavior:** `InvoiceService::cancel()` & `PaymentAllocationEngine::reverse()` + `JournalPostingService::reverse()` + `relockGatesForUnpaidReceivable()`.
10. **Open Accounting Finding — `SWL_ASAS -> 2120`:** [`BillingTypeSeeder.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/BillingTypeSeeder.php) memetakan `SWL_ASAS` langsung ke `target_account_id = 2120` (*Alokasi ASAS*, Liability), berbeda dari `IURAN_SISWA`/`IURAN_RUTIN` (`4100` Revenue). Apabila suatu produk dengan `target_account_id = 21xx` kelak juga memiliki aturan di `AllocationPolicyEngine`, berisiko terjadi selisih pada `FundGlReconciliationService` (`21xx` bertambah lewat jurnal piutang tanpa pencatatan `Fund` allocation/receipt) atau pengakuan `21xx` ganda. **Butuh ketetapan resmi Accounting Owner** (Opsi A vs Opsi B vs Opsi C di `DEC-P22-006`).

---

## 11. `H-03` Legacy Tuition Disposition

- **Verifikasi Ulang:** [`TuitionBillingBatchService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php#L70) membaca `$data['school_level_filter']`, sedangkan [`TuitionBillingController.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionBillingController.php#L108-L134) & [`tuitionApi.ts`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/tuitionApi.ts#L192-L205) memvalidasi/mengirim `school_level`.
- **Pemisahan Tegas:** Jika `P22.3` menggunakan tabel `ProgramBillingBatch` terpisah (`DEC-P22-008` Opsi B), **bug `H-03` pada jalur `IURAN_SISWA` TIDAK otomatis selesai**.
- **Rekomendasi Disposisi:**
  - *Legacy Tuition:* **`FIX IN P22.3`** *(perbaikan kecil kompatibel mundur: menerima `school_level` atau `school_level_filter` pada `TuitionBillingBatchService::preview()` & `createDraft()`, plus regression test di `P173`)*. Jika PO memilih menunda menyentuh `TuitionBillingBatchService`, statusnya wajib dicatat **`DEFERRED WITH DOCUMENTED RISK`** (*operator `/tuition` yang memfilter jenjang tetap menghasilkan preview `ALL` sampai patch terotorisasi*) — **TIDAK BOLEH** dilaporkan selesai di `P22.3`.

---

## 12. `H-04` Legacy Tuition Idempotency Disposition

- **Verifikasi Ulang:** `tuition_billing_batches` (`2026_12_15_100200:11-40`) tidak mempunyai kolom/unique index `idempotency_key`; `TuitionBillingBatchService::createDraft()` mengabaikan `$data['idempotency_key']` dari [`TuitionBillingController.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TuitionBillingController.php#L141-L147).
- **Pemisahan Tegas:** Menambahkan `idempotency_key` pada tabel baru `program_billing_batches` **tidak** memperbaiki celah double-draft pada `tuition_billing_batches`.
- **Kontrak Idempotency Standar untuk Kedua Jalur:** (1) Same `(organization_id, idempotency_key)` + same payload fingerprint -> replay canonical response; (2) Same key + different payload -> HTTP `409` Conflict; (3) Concurrent identical requests -> serialized via `pg_advisory_xact_lock` + unique partial index; (4) Strict tenant isolation pada namespace key.
- **Rekomendasi Disposisi:**
  - *New Program Billing:* **`FIX IN P22.3`** *(wajib masuk desain awal jika `DEC-P22-008 = Opsi B/C`)*.
  - *Legacy Tuition:* **`FIX IN SEPARATE AUTHORIZED PATCH`** *(atau **`FIX IN P22.3`** apabila PO mengotorisasi migrasi tambahan `idempotency_key` pada `tuition_billing_batches` secara eksplisit)*. Jika ditunda -> **`DEFERRED WITH DOCUMENTED RISK`** (risiko: double-click saat buat batch draft `IURAN_SISWA` dapat menghasilkan 2 header draft; laporan `P22.3` dilarang mengklaim `H-04` legacy tertutup).

---

## 13. `H-05` Program Billing Relationship & Disposition Matrix

| Finding | Legacy Tuition (`IURAN_SISWA`) | New Program Billing (`P22.3`) | Required Action | Blocking Gate |
|---|---|---|---|---|
| **H-03** Filter `school_level` vs `school_level_filter` | **`FIX IN P22.3`** *(atau `FIX IN SEPARATE AUTHORIZED PATCH` / `DEFERRED WITH DOCUMENTED RISK` jika legacy dibekukan)* | **`FIX IN P22.3`** *(kontrak filter seragam sejak desain awal)* | Pastikan `preview` & `createDraft` Iuran tidak diabaikan tanpa persetujuan eksplisit penundaan | `P22.3` API/Contract Gate *(jangan tandai `FIXED` sebelum test PASS)* |
| **H-04** Draft `idempotency_key` tidak dipersist / replay | **`FIX IN SEPARATE AUTHORIZED PATCH`** *(atau **`FIX IN P22.3`** jika migrasi `tuition_billing_batches` diotorisasi)* | **`FIX IN P22.3`** *(wajib ada `idempotency_key` + `pg_advisory_xact_lock` sejak migrasi awal)* | Terapkan kontrak replay/409/tenant-scoped secara konsisten | `P22.3` Schema & Concurrency Gate |
| **H-05** `enrollment_id NOT NULL`, `CHECK student_count * unit_tariff`, `IURAN_SISWA` hardcode | **`NOT APPLICABLE`** *(invariant disengaja untuk mengunci Iuran Siswa P17 ke data siswa)* | **`FIX IN P22.3`** *(diputuskan via `DEC-P22-008`)* | Pilih arsitektur A/B/C di `DEC-P22-008`; seluruh invoice & GL tetap lewat `InvoiceService` | `DEC-P22-008` sebelum `P22.3` |

---

## 14. Full Document Consistency Matrix

Sweep konsistensi lintas seluruh bagian `P22.0-R` + `P22.0-R1`:
- **Approval Count Consistency:** §1, §5, §7, §31, §34, §35 kini selaras penuh (`9` Original IDs, `10` `DEC-P22-*` IDs, **`17` PO items + `1` Accounting Owner item = `18` actionable items**; `DEC-W1-05` parent tidak dihitung ganda).
- **Decision ID Integrity:** Zero ID collision tersisa (`DEC-W1-01..09` asli terjaga + `DEC-P22-001..010`).
- **P22.1 Blocker Gate Consistency:** `DEC-W1-01`, `DEC-W1-03`, `DEC-W1-04`, `DEC-P22-001`, `DEC-P22-002`, `DEC-P22-003` wajib `APPROVED`; `DEC-W1-02` boleh `APPROVED` atau `DEFERRED BY PO` (dengan konsekuensi NPSN/NSM dikeluarkan penuh dari scope `P22.1`).
- **Accounting Owner Authority:** `DEC-P22-006` eksklusif **Accounting Owner** (`PENDING ACCOUNTING OWNER APPROVAL`).
- **Database Testing:** Terkunci ke SQLite scratch & **PG 16.11 isolated scratch cluster (port non-`5432`)**.
- **Wave 0 Backlog & `P0-08`:** `F-P215C-03`, `F-P215C-04`, `F-P215D-CL-01`, `F-P215D-CL-02`, `OBS-D04-01`, `BL-P215C-API`, dan `P0-08 DEFERRED` tetap terjaga utuh tanpa tercampur ke `P22.1`.

---

## 15. Corrected Risk Terminology

Hasil scan pada `P22_0R_...md` menemukan tepat **2 frasa absolut** pada tabel perbandingan §19 (plus frasa `0%` pada rationale `DEC-P22-008` §31.1):

| Frasa Overstated di `P22.0-R` | Lokasi | Redaksi Koreksi Wajib |
|---|---|---|
| `RENDAH (ZERO REGRESSION)` | `P22.0-R` §19 tabel L307 | **`LOWER STRUCTURAL REGRESSION RISK — FULL SHARED-SERVICE REGRESSION REQUIRED`** |
| `100% Aman` *(2 kemunculan pada Opsi B & Opsi C)* | `P22.0-R` §19 tabel L312 | **`ARCHITECTURALLY COMPATIBLE SUBJECT TO IMPLEMENTATION AND INDEPENDENT VERIFICATION`** |
| `0% risiko regresi pada suite & trigger P17 siswa` | `P22.0-R` §31.1 Item #12 `DEC-P22-008` L744 | **`risiko regresi struktural paling rendah terhadap tabel & trigger P17 siswa (tetap wajib diverifikasi regresi penuh atas layanan bersama)`** |

---

## 16. `P22.1` Entry Gate *(Reconciled)*

Implementasi **`P22.1`** baru boleh menerima otorisasi tertulis apabila **seluruh 11 syarat** berikut terpenuhi:
1. `DEC-W1-01` (Academic Year Active Policy) ditetapkan PO (`APPROVED`).
2. `DEC-W1-02` (`NPSN/NSM` Policy) berstatus **`APPROVED`**, atau secara eksplisit **`DEFERRED BY PO`** (*jika ditunda, seluruh kolom, index, dan UI NPSN/NSM wajib dikeluarkan dari scope `P22.1`*).
3. `DEC-W1-03` (Organization Ownership) ditetapkan PO (`APPROVED`).
4. `DEC-W1-04` (Beneficiary Scope) ditetapkan PO (`APPROVED`).
5. `DEC-P22-001` (Academic Year Closing Policy) ditetapkan PO (`APPROVED`).
6. `DEC-P22-002` (Madrasah Atomic Master Workflow & Anti-Duplikasi) ditetapkan PO (`APPROVED`).
7. `DEC-P22-003` (Master Navigation) ditetapkan PO (`APPROVED`).
8. Candidate Scope `P22.1` (sesuai hasil butir 1–7, bebas scope `P22.2`–`P22.4`) disetujui PO.
9. Acceptance Criteria `P22.1` disetujui PO.
10. Isolated Scratch Testing Policy (SQLite scratch + PG 16.11 non-`5432`, melarang mutasi port `5432`) disetujui PO.
11. Product Owner menerbitkan **otorisasi coding tertulis khusus `P22.1`**.

---

## 17. Remaining Open Questions

Di luar 18 keputusan resmi pada §31 `P22.0-R` (`PENDING` disahkan), catatan terbuka yang perlu menjadi perhatian saat pengesahan:
1. Keputusan PO apakah **`H-03`** & **`H-04`** pada jalur *Legacy Tuition* ikut diperbaiki dalam `P22.3` atau dipisahkan ke patch terotorisasi tersendiri (§11–§12).
2. Konfirmasi Accounting Owner pada **`DEC-P22-006`** mengenai pemetaan `SWL_ASAS -> 2120` serta produk dengan diskon cetak 30% (`DOC-04` / `OBR-ALOK-01`) vs `AllocationPolicyEngine`.
3. Waktu pelaksanaan commit terstruktur (`AGENTS.md` §4) untuk artefak Wave 0 & dokumentasi `docs/roadmaps/` menunggu instruksi PO.

---

## 18. Correction Crosswalk to P22.0-R Sections

| Finding ID | Existing `P22.0-R` Section | Existing Statement | Corrected Interpretation | Evidence | Status |
|---|---|---|---|---|---|
| **`CORR-01`** | §31.1 Heading (L505) & §35 (L952) | `18 Keputusan Non-Accounting-Policy` / `Worksheet PO 18 item + Accounting Owner 1 item` | Worksheet PO §31.1 berjumlah **17 item** + Worksheet Accounting Owner §31.2 **1 item** (`DEC-P22-006`) = **18 total approval items** (`9` original IDs, `10` new IDs, `DEC-W1-05` parent tidak dihitung ganda). | Inspeksi §31.1 `#1..#17` & §31.2 `#18` pada `P22_0R_...md` | **RESOLVED IN ADDENDUM** |
| **`CORR-02`** | §27.2 vs §30, §35, §36 | §27.2 membolehkan `DEC-W1-02` ditunda, namun §35–§36 menyebut ketujuhnya harus disahkan sebelum `P22.1` | `DEC-W1-02` boleh `APPROVED` atau **`DEFERRED BY PO`**; bila `DEFERRED BY PO`, seluruh perubahan kolom/index/UI NPSN & NSM dikeluarkan dari scope `P22.1`. | Rekonsiliasi §27.2 vs §35 `P22_0R_...md` | **RESOLVED IN ADDENDUM** |
| **`CORR-03`** | §19 tabel (L307, L312) & §31.1 #12 (L744) | `ZERO REGRESSION`, `100% Aman`, `0% risiko regresi` pada Option B | Dikalibrasi ke `LOWER STRUCTURAL REGRESSION RISK — FULL SHARED-SERVICE REGRESSION REQUIRED` & `ARCHITECTURALLY COMPATIBLE SUBJECT TO IMPLEMENTATION AND INDEPENDENT VERIFICATION`; status Option B: `TECHNICAL RECOMMENDATION — PENDING PO APPROVAL`. | Inspeksi arsitektur layanan bersama (`InvoiceService`, `JournalPostingService`, `PaymentAllocationEngine`) | **RESOLVED IN ADDENDUM** |
| **`CORR-04`** | §25 baris #2 & #3 | `*Settlement:* Dr 1120 Bank (atau 2200 Unapplied Cash) / Cr 1210` | Dipisah menjadi 3 event aktual: (A) Direct identified -> `Dr 11xx / Cr 1210`; (B) Unapplied receipt/titipan -> `Dr 11xx / Cr 2200`; (C) Later credit allocation -> `Dr 2200 / Cr 1210` (zero second Bank debit), plus non-GL saat register & review. | `PaymentReceiptService`, `PaymentAllocationEngine`, `CreditBalanceService`, `UnappliedCashHandler`, `AllocationCalculationService` | **RESOLVED IN SOURCE** |
| **`CORR-05`** | §26 (`H-03`, `H-04`, `H-05`) | Menyebut `H-03` & `H-04` wajib ditutup sebelum `P22.3` tanpa memisahkan jalur `TuitionBillingBatch` lama vs `ProgramBillingBatch` baru | Dipisah tegas: tabel baru `P22.3` tidak otomatis menutup `H-03` & `H-04` di jalur `IURAN_SISWA`. Disposisi legacy Tuition ditetapkan eksplisit (perbaiki di `P22.3` atau patch terpisah / `DEFERRED WITH DOCUMENTED RISK`). | `TuitionBillingBatchService.php:70`, `TuitionBillingController.php:108-147`, `2026_12_15_100200` | **RESOLVED IN ADDENDUM** |

---

## 19. Acceptance Matrix (`C-01`–`C-28`)

| ID | Acceptance Criteria | Result | Evidence |
|---|---|---|---|
| C-01 | `P22.0-R` dibaca ulang | **PASS** | Bagian §19, §25, §27, §30, §31, §35 `P22_0R_...md` diverifikasi langsung |
| C-02 | Jumlah PO worksheet dihitung ulang | **PASS** | §4: tepat `17` item (`#1..#17`) |
| C-03 | Jumlah Accounting Owner worksheet dihitung ulang | **PASS** | §4: tepat `1` item (`#18 DEC-P22-006`) |
| C-04 | Parent `DEC-W1-05` tidak double-counted | **PASS** | §5: dicatat `REQUIRES DECOMPOSITION — NOT APPROVED` terpisah dari `18` item |
| C-05 | Seluruh executive count konsisten | **PASS** | §4–§5 & §14 (`9` original, `10` new, `17` PO + `1` AO = `18`) |
| C-06 | `DEC-W1-02` conditional deferral direkonsiliasi | **PASS** | §6 & §16 menjelaskan syarat & pengurangan scope bila `DEFERRED BY PO` |
| C-07 | Tidak ada ID collision baru | **PASS** | Tidak ada Decision ID baru dibuat pada `P22.0-R1` |
| C-08 | Klaim `ZERO REGRESSION` dikoreksi | **PASS** | §7 & §15 |
| C-09 | Klaim `100% Aman` dikoreksi | **PASS** | §7 & §15 |
| C-10 | General Billing Architecture risk seimbang | **PASS** | §7 mengkalibrasi integrasi `InvoiceService`, GL, Subledger, & concurrency |
| C-11 | Direct receipt lifecycle ditelusuri dari source | **PASS** | §8–§9 (`PaymentAllocationEngine.php:L255-354`, `PaymentReceiptService.php`) |
| C-12 | Unapplied Cash lifecycle ditelusuri dari source | **PASS** | §8–§9 (`UnappliedCashHandler.php`, `CreditBalanceService.php:L278-375`) |
| C-13 | Later credit allocation lifecycle ditelusuri dari source | **PASS** | §8–§9 (`CreditBalanceService.php:L473-757`, `PaymentAllocationEngine.php:L224-254`) |
| C-14 | Jurnal debit/kredit memiliki bukti method/source | **PASS** | Setiap baris pada tabel §8 menyebut file, method, & line aktual (`VERIFIED IN SOURCE`) |
| C-15 | Accounting Owner evidence checklist lengkap | **PASS** | §10 memuat 10 poin + temuan `SWL_ASAS -> 2120` |
| C-16 | `H-03` legacy Tuition dipisahkan dari Program Billing | **PASS** | §11 & §13 |
| C-17 | `H-04` legacy Tuition idempotency dipisahkan | **PASS** | §12 & §13 |
| C-18 | `H-05` dan `P22.3` dependency konsisten | **PASS** | §13 |
| C-19 | Database policy protected port `5432` konsisten | **PASS** | §14 & §16 butir 10 |
| C-20 | Blocker matrix konsisten dengan worksheet | **PASS** | §6, §14, §16 |
| C-21 | `P22.1` entry gate konsisten | **PASS** | §16 (11 syarat eksplisit) |
| C-22 | Backlog Wave 0 tetap utuh | **PASS** | §14 (`F-P215C-03`, `04`, `F-P215D-CL-01`, `02`, `OBS-D04-01`, `BL-P215C-API`) |
| C-23 | `P0-08` tetap `DEFERRED` | **PASS** | §2 & §14 |
| C-24 | Tidak ada fabricated PO/Accounting approval | **PASS** | Semua keputusan tetap `PENDING` |
| C-25 | Tidak ada source/test/config/schema/database mutation | **PASS** | `git diff --stat` kosong & `73` migrasi utuh |
| C-26 | Git integrity awal dan akhir terjaga | **PASS** | `main @ 3c97ef93e3ae8e254a9dfa88ff95a1527b353309` |
| C-27 | Hanya satu dokumen addendum baru dibuat | **PASS** | Hanya `P22_0R1_FINAL_GOVERNANCE_CONSISTENCY_CORRECTION.md` |
| C-28 | Addendum mempunyai redaksi koreksi siap digunakan | **PASS** | §15 & §18 (`CORR-01`–`CORR-05`) |

---

## 20. Final Recommendation

**VERDICT P22.0-R1:** **`A. READY FOR FINAL PO & ACCOUNTING OWNER SIGN-OFF`**

Klarifikasi eksplisit atas 6 pertanyaan verifikasi:
1. **Apakah `P22.0-R` kini konsisten?** **Ya** — dengan berlakunya addendum `P22.0-R1` ini yang menyelaraskan hitungan approval, gerbang `DEC-W1-02`, redaksi risiko Option B, pemisahan event akuntansi `11xx`/`2200`/`1210`, serta disposisi `H-03`/`H-04` legacy.
2. **Apakah jumlah keputusan sudah benar?** **Ya** — `9` Original `DEC-W1-*`, `10` New `DEC-P22-*`, serta **`18` actionable approval items (`17` PO + `1` Accounting Owner)** tanpa double-count parent `DEC-W1-05`.
3. **Apakah Option B General Billing tetap menjadi rekomendasi teknis?** **Ya**, dengan status eksplisit **`TECHNICAL RECOMMENDATION — PENDING PRODUCT OWNER APPROVAL`** (*lower structural regression risk, pending full shared-service regression*).
4. **Apakah Accounting Owner sudah memiliki bukti lifecycle yang cukup?** **Ya** — seluruh 8 event transaksi pada §8 telah berstatus `VERIFIED IN SOURCE` bersama 10 poin bukti pada §10 (`DEC-P22-006` menunggu pengesahan Accounting Owner).
5. **Apakah `H-03`/`H-04` memiliki disposition yang jelas?** **Ya** — dipisahkan antara jalur Legacy Tuition `IURAN_SISWA` dan Program Billing baru (§11–§13).
6. **Apakah `P22.1` dapat masuk ke tahap PO sign-off?** **Ya** — siap ditinjau dan disahkan Product Owner berdasarkan Entry Gate §16 (`P22.1` saat ini berstatus **`PENDING PO APPROVAL`**, **BUKAN `APPROVED`**).

---

## 21. Final Hard Stop

**STATUS `P22.0-R1`:** **`READY FOR FINAL PO & ACCOUNTING OWNER SIGN-OFF` — STRICT READ-ONLY COMPLETED.**

**FINAL HARD STOP.**
- Tidak ada implementasi `P22.1`–`P22.5`, perbaikan `H-01`–`H-05`, migration, perubahan API/UI, test, mutasi database, maupun Git commit/push yang dilakukan.
- Dokumen lama (`WAVE_1_...`, `P22_0_...`, `P22_0R_...`, `OPEN_DECISIONS.md`, Phase 21) tidak disentuh.
- Implementasi **`P22.1`** tetap ditahan total sampai Product Owner menandatangani keputusan gate `P22.1` (§16) dan menerbitkan otorisasi tertulis terpisah untuk `P22.1`.
