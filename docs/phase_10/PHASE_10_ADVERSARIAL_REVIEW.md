# DOKUMEN TINJAUAN ADVERSARIAL & RISIKO ARSITEKTUR
## PHASE 10 — BANK RECONCILIATION & STATEMENT-TO-LEDGER CONTROL
### Sistem Keuangan Lembaga Pendidikan Ma’arif NU PCNU Cilacap

**Version:** 1.0.0-PROPOSED  
**Status:** DRAFT / ADVERSARIAL THREAT MODEL (NO APPLICATION CODE)  
**Date:** 2 Desember 2026  
**Document Code:** ADV-PHASE-10-REVIEW  
**Methodology:** STRIDE + Cash Reconciliation Fraud Vectors + Live Baseline Audit (`P10.0`)

---

## 1. MATRIKS 20 ANCAMAN & VEKTOR RISIKO (`RSK-R01` – `RSK-R20`)

| ID Risiko | Ancaman Utama | Temuan Baseline / Skenario Serangan | Mitigasi Berlapis (App + PostgreSQL 16.11) |
| :---: | :--- | :--- | :--- |
| **`RSK-R01`** | **Pembalikan Arah Bank vs GL (`R01`/`R02`)** | Mencocokkan `BankTransaction(IN)` dengan `JournalLine(credit)` atau `OUT` dengan `debit` sehingga saldo kacau. | Validasi keras `IN↔debit` & `OUT↔credit` di `ReconciliationMatchingEngine` & `ReconciliationItemService` (`InvalidReconciliationWorkflowException`). |
| **`RSK-R02`** | **Double-Matching 1 `BankTransaction` di Dua Item/Sesi** | Satu mutasi bank Rp 5 jt dipakai untuk mencocokkan dua baris jurnal berbeda (menutupi kehilangan kas). | `FOR UPDATE` pada `bank_transactions` + partial unique index `uk_ri_org_btx_active_1to1` + cek total alokasi `<= amount`. |
| **`RSK-R03`** | **Double-Matching 1 `JournalLine` di Dua Item/Sesi** | Satu jurnal kas bank dicocokkan dengan dua baris rekening koran berbeda secara paralel. | `FOR UPDATE` pada `journal_lines` + partial unique index `uk_ri_org_jl_active_1to1` + live PG 5-process race test! |
| **`RSK-R04`** | **Finalisasi Palsu dengan Selisih Tak Terjelaskan (`unexplained != 0`)** | Menutup rekonsiliasi padahal masih ada selisih Rp 0,01 atau lebih tanpa reconciling item resmi. | Domain guard `ReconciliationImbalanceException` + PostgreSQL CHECK `chk_recon_completed_zero_unexplained`. |
| **`RSK-R05`** | **Self-Approval Rekonsiliasi & Exception (`DEC-002`)** | `RECONCILER` atau `SUPER_ADMIN` yang membuat sesi/exception menyetujui dan memfinalisasi pekerjaannya sendiri. | `ReconciliationSelfApprovalException` (HTTP 403, zero SuperAdmin bypass) + PostgreSQL CHECK `chk_recon_maker_checker`, `chk_recon_submitter_checker`, `chk_ri_maker_checker`. |
| **`RSK-R06`** | **Mutasi / Tampering Rekonsiliasi `COMPLETED` (Post-Close Fraud)** | Mengubah atau menghapus `reconciliation_items` setelah rekonsiliasi disetujui untuk menyembunyikan fraud kas. | Model guard `ImmutableReconciliationException` + PostgreSQL trigger `trg_reconciliation_items_lock_on_completed` (`SQLSTATE P0001`). |
| **`RSK-R07`** | **L3 Aggregate Match Tidak Seimbang (`SUM(bank) != SUM(ledger)`)** | Mengelompokkan 2 mutasi bank Rp 3 jt dengan 1 jurnal Rp 3,05 jt agar terlihat cocok. | BCMath exact equality check (`AggregateMatchImbalanceException`) + PostgreSQL CHECK `chk_rmg_positive_and_balanced`. |
| **`RSK-R08`** | **Mencocokkan Jurnal `DRAFT` atau `REJECTED`** | Memakai jurnal belum diposting (yang masih bisa dihapus/diedit) sebagai bukti rekonsiliasi bank. | Query kandidat & validator menolak mutlak `journal_entries.status NOT IN ('posted', 'reversed')`. |
| **`RSK-R09`** | **Mencocokkan Transaksi Lintas Rekening Bank (`Bank A` vs `GL Bank B`)** | Memasangkan mutasi `BRI Giro 304` dengan baris jurnal `BRI Giro 308` (`1120`). | Validasi eksak `bank_tx.bank_account_id === reconciliation.bank_account_id` dan `journal_line.account_id === COA(bank_account)`. |
| **`RSK-R10`** | **Duplicate Active Reconciliation Session Race** | Dua request paralel membuka dua sesi rekonsiliasi aktif untuk `(org, bank_account, fiscal_period)` yang sama. | Partial unique index `uk_recon_org_bank_period_active` + `Idempotency-Key` (`DuplicateBankReconciliationException` HTTP 409). |
| **`RSK-R11`** | **Adjustment Journal Bypass GL / Double Adjustment Posting** | Exception `bank_fee_unrecorded` memposting jurnal dua kali atau menyentuh akun terlarang `1210`/`21xx`. | Eksklusif melalui `JournalPostingService` + `JournalEntrySource(reconciliation_adjustment)` + blokir akun `1210`/`21xx`/`2200` + lock `reconciliation_items` `FOR UPDATE`. |
| **`RSK-R12`** | **Bypass Period Close saat Rekonsiliasi Belum Beres / TOCTOU (`GAP-R06`)** | Menutup periode fiskal saat rekonsiliasi bank masih `in_progress`, `unexplained != 0`, atau ada exception belum disetujui; atau mengapprove rekonsiliasi saat periode sedang ditutup. | `ReconciliationPeriodCloseGuard` di `FiscalPeriodService::closePeriod()` + dual-connection PostgreSQL `FOR UPDATE` `fiscal_periods` test! |
| **`RSK-R13`** | **Cross-Tenant Leakage (`orgA` vs `orgB`)** | User Tenant A membaca/mematch/menyetujui sesi atau `bank_transaction_id` milik Tenant B. | `TenantContext::getTenantId()` fail-closed di seluruh controller & service (`CrossTenantViolationException` HTTP 403). |
| **`RSK-R14`** | **Bypass RBAC (`REPORT_VIEWER`, `AUDITOR`, `ACCOUNTING_OPERATOR`) (`GAP-R05`)** | Role read-only mencoba memanggil `auto-match`, `manual-match`, `approve`, atau `post-adjustment`. | Explicit RBAC guard fail-closed di setiap endpoint (`reconciliation.view`, `reconciliation.execute`, `reconciliation.approve_exception`). |
| **`RSK-R15`** | **Penghapusan / Mutasi Jejak Audit `reconciliation_events`** | Upaya `UPDATE`/`DELETE` riwayat event rekonsiliasi. | Append-only model guard + PostgreSQL trigger `trg_reconciliation_events_immutable` (`SQLSTATE P0001`). |
| **`RSK-R16`** | **Floating-Point Drift pada Saldo Berjalan & Rekonsiliasi (`GAP-R04`)** | Selisih Rp 0,01 tersembunyi karena `(float)` di `RunningBalanceValidator` atau agregasi rekonsiliasi. | Refactor `RunningBalanceValidator` ke `BCMath`/`Money` + audit statis **0 `(float)`/`(double)`/`floatval` cast** di `app/Domain/Reconciliation/`. |
| **`RSK-R17`** | **L4 Manual Force Match & Exception Tanpa Bukti Dokumenter** | Operator memaksa match L4 atau mencatat *timing difference* fiktif dengan alasan kosong. | Validasi wajib `evidence` ($\ge 10$ karakter) + wajib approval Checker (`reconciliation.approve_exception`, `Maker != Checker`) sebelum berkontribusi ke `reconciling_items_net`. |
| **`RSK-R18`** | **Reopen Rekonsiliasi pada Periode Fiskal `CLOSED`** | Membuka kembali rekonsiliasi yang sudah masuk periode fiskal tertutup tanpa reopen periode resmi. | `reopen()` memanggil `FiscalPeriodService::ensureDateInOpenPeriod(..., lockForUpdate: true)` + wajib alasan audit $\ge 10$ karakter. |
| **`RSK-R19`** | **Hydration Crash karena `bank_transactions.status = 'classified'` (`GAP-R02`)** | Eloquent crash `ValueError` saat memuat 220 mutasi bank live dengan status `'classified'`. | Menambahkan `CLASSIFIED = 'classified'` pada `BankTransactionStatus` + kolom terpisah `bank_transactions.reconciliation_status`. |
| **`RSK-R20`** | **Silent Auto-Match pada Ambiguous L2/L3 & Kontaminasi `RINCIAN MAKMUR`** | Auto-matching menebak ketika ada 2 jurnal dengan nominal sama di tanggal sama (kandidat tidak unik), atau mencampur entitas `RINCIAN MAKMUR`. | L1 Auto-Match **WAJIB unik (count === 1)**; jika kandidat $> 1$ otomatis turun ke `suggested` (Zero-Guessing); zero `RINCIAN MAKMUR` di seluruh domain. |
