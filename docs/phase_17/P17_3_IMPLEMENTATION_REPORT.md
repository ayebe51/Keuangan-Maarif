# P17.3 IMPLEMENTATION REPORT — ENGINE BATCH TAGIHAN & EKSPOR UPLOAD BRIVA
## Phase 17 — Modul Iuran Siswa & Integrasi BRI Smart Billing (BRIVA)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Subfase:** `P17.3` (`V-P17-05`, `V-P17-06`, `V-P17-07`)  
**Status:** **`PASS`**  
**Tanggal:** 2026-12-15  
**Acuan:** [PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md), [PHASE_17_IMPLEMENTATION_ROADMAP.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_IMPLEMENTATION_ROADMAP.md), [PHASE_17_VERIFICATION_MATRIX.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_VERIFICATION_MATRIX.md)

---

## 1. Ringkasan Eksekusi `P17.3`

Subfase **`P17.3`** membangun mesin *batch billing* idempoten (`TuitionBillingBatchService`) yang terhubung langsung ke Phase 8 (`InvoiceService` + `JournalPostingService` + `journal_entry_sources`), serta eksportir template upload BRI Smart Billing (`BrivaExportService`) dalam format `.xls` (BIFF8) dan `.xlsx`.

---

## 2. Daftar Perubahan File

| Kategori | File | Ringkasan Perubahan |
| :--- | :--- | :--- |
| **Exceptions (2)** | [TuitionBatchSelfApprovalException.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Exceptions/TuitionBatchSelfApprovalException.php), [DuplicateTuitionBillingException.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Exceptions/DuplicateTuitionBillingException.php) | Guard domain untuk self-approval (`DEC-002`) dan konflik *double-billing* |
| **Services (2)** | [TuitionBillingBatchService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/TuitionBillingBatchService.php) | `preview()`, `createDraft()`, `submitForApproval()`, `approveAndIssue()`, `cancel()`: lock `fiscal_periods` lebih dahulu, skip `ZERO_STUDENTS` & `ALREADY_BILLED`, pewarisan `created_by` Maker ke `Receivable`, penguncian `school_student_enrollments` -> `LOCKED`, serta posting `Dr 1210 / Cr 4100` via `InvoiceService` & `JournalPostingService` |
| | [BrivaExportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/BrivaExportService.php) | `exportInvoiceUpload()` (`.xls` BIFF8 & `.xlsx`, `INVOICE` + `Worksheet 1`, `0` baris `AMOUNT <= 0`, `REMARKS = receivable_number`) dan `exportCustomerUpload()`, tercatat ke `briva_export_batches` beserta checksum SHA-256 |
| **Tests** | [P173TuitionBillingBatchAndBrivaExportTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P173TuitionBillingBatchAndBrivaExportTest.php) | Pengujian lengkap `V-P17-05`, `V-P17-06`, dan `V-P17-07` |

---

## 3. Bukti Verifikasi & Kualitas

| Gate / Verifikasi | Hasil Terukur |
| :--- | :--- |
| **Laravel Pint PSR-12** | **PASS** (`{"tool":"pint","result":"passed"}`) |
| **Targeted P17.3 + Receivable Suite** | **PASS** — **`17/17` tests (`243` assertions)** |
| **Full Backend PHPUnit Regression (`php artisan test`)** | **PASS** — **`894/894` tests (`7.021` assertions)**, `0` failed, `0` errors, `0` skipped (`1.358.391 ms`) |
| **Subledger-to-GL 1210 Tie-Out** | Terverifikasi seimbang `105000.00 = 105000.00`, `discrepancy: "0.00"` |
| **Zero Float Cast & R14/L3 Scan** | `0` cast float pada `app/Domain/Receivable/**`; referensi `RINCIAN MAKMUR` hanya berupa guard penolakan |
| **Golden Baseline Juli 2026 & Dual-PG** | `all_gates_passed: true`, `unexplained_discrepancy: "0.00"`, Dual-PG bersih (`64` tabel, `60` migrasi, `11` trigger aktif, `0` DB `maarif_drill_*`) |

---

## 4. Verdict `P17.3`

**`PASS`** — Seluruh gerbang **`P17.3` (`V-P17-05`–`V-P17-07`)** lulus penuh dan siap berlanjut ke **`P17.4`** (Integrasi Pembayaran Multi-Bulan, Pencocokan VA BRIVA di `ReceivableBankMatchingService`, & Overpayment `2200`).
