# P20.0 — BASELINE & DECISION SIGN-OFF REPORT (PHASE 20)

> **Tanggal:** 2026-12-26  
> **Baseline Git:** Commit `66a702f` (Phase 19 `P19.9` selesai, `939/939` PHPUnit pass)  
> **Baseline Database:** PostgreSQL 16.11 (`maarif_keuangan` = `69` migrations, `1` org, `402` posted JEs, `14` funds, `11` allocations, `74` receivables, `315` bank tx, `4` completed reconciliations; `maarif_keuangan_test` = `69` migrations, `1` org)

---

## 1. Tujuan Phase 20

Menuntaskan seluruh gap yang ditemukan pada *Forensic Study* & *Supplemental Forensic Audit Juli 2026* secara bertahap dan terukur sesuai pedoman **Cut-Off 1 Juli 2026**, **ISAK 35 (Yayasan Non-Profit)**, dan **Blok Merah Muda (`'RINCIAN KAS RIIL '!$I$1:$O$88`)**, sekaligus menjaga seluruh invarian inti `AGENTS.md`:
- Single Accounting Core (`JournalPostingService` + `journal_entry_sources`)
- Immutability PostgreSQL (`P14.4` triggers — zero direct SQL mutation on posted JEs)
- Strict COA Isolation (`1210`, `21xx`, `2200`)
- Pure `BCMath` / `DECIMAL(18,2)` (zero `(float)`)
- Permanent exclusion of **`RINCIAN MAKMUR` (`R14/L3`)**

---

## 2. Daftar Keputusan Terkunci (`P20.0`)

Seluruh ketetapan resmi dicatat permanen pada bagian akhir [OPEN_DECISIONS.md](file:///d:/apss-source/Keuangan%20maarif/docs/decisions/OPEN_DECISIONS.md), menyelesaikan `CONF-01..17` dan `OBR-ALOK-01..09`.

---

## 3. Peta Subfase Eksekusi (`P20.1` – `P20.8`)

1. **`P20.1` (Track P0):** Fix boundary `opening_balance` pada tanggal awal periode di `GlReportQueryHelper`, `CashFlowReportService`, `BankBookReportService`, `GeneralLedgerReportService`, dan `ReconciliationLedgerResolver`.
2. **`P20.2` (Track P0):** Hilangkan efek samping write `audit_logs` di `RealCashBreakdownReportService` (`FundGlReconciliationService::reconcile(..., writeAudit: false)`) & tambahkan struktur **Blok Merah Muda (`pink_block_breakdown`)**.
3. **`P20.3` (Track P0):** Standarisasi nomor rekening resmi BRI 15-digit (`010601003863308`, `010601002332304`, `010601006013538`), perbaiki bug `XlsxBankStatementParser::resolveSheet()` (`substr(..., -3)`), perbaiki `balance_after === '0.00'`, dan bersihkan sisa cast `(float)` moneter di Bank/Classification ke `BCMath`.
4. **`P20.4` (Track P0):** Tambah laporan #13 **Laporan Aktivitas Yayasan ISAK 35 (`activity-statement`)** beserta ekspor PDF/XLSX & UI frontend `ReportsView.vue`.
5. **`P20.5` (Track P1):** Tambah COA `1220 Piutang Karyawan / Kasbon`, jalankan `Juli2026CutOffRemediationService` (`maarif:remediate-juli-2026`) untuk live DB + sinkronkan Golden Seeder (`1314`, `1315`, top-up `2217`, pulih `FND-HIST-BRIVA`, `SAKOMA`, `SK 50%`, `MANUJER`, `2200`, `1110->1220`, refresh 4 rekonsiliasi).
6. **`P20.6` (Track P1):** Bangun `AllocationPolicyEngine` (`allocation_policies`, `allocation_policy_rules`, `allocation_entitlements`) mendukung `Model A–E`, *Dual-Layer*, *Supplier Advance* vs *Full-Settlement Gate*.
7. **`P20.7` (Track P1):** Bangun dukungan `1-to-N` split (`bank_transaction_splits`, `BankTransactionSplitService`) untuk mutasi transfer gabungan tanpa mengubah nilai mentah rekening koran.
8. **`P20.8` (Golden Gate):** Full PHPUnit suite, Live PostgreSQL 16.11 dual-DB (`maarif_keuangan` & `maarif_keuangan_test`) & concurrency tests, Pint PSR-12, `vue-tsc`/Vitest/Playwright UI, & `PHASE_20_FINAL_SIGN_OFF_REPORT.md`.
