# PHASE 13 IMPLEMENTATION ROADMAP — GOLDEN MIGRATION (JULI 2026)

**Tujuan Utama:** Memigrasikan secara utuh data pembukuan resmi **Juli 2026** (`1 Juli – 31 Juli 2026`, menggantikan draft Maret 2026 yang belum fix) melalui pipeline Domain & Application yang sudah tersedia hingga tercapai **`unexplained discrepancy = 0`** dan 100% sinkron pada UI Phase 12.

**Prinsip Non-Negosiasi:**
- Seluruh mutasi GL tetap wajib lewat `JournalPostingService` & `journal_entry_sources` (dilarang direct insert ke `journal_lines`).
- Tidak ada angka laporan yang di-hardcode atau disalin langsung dari sel Excel.
- **RINCIAN MAKMUR** tetap **OUT OF SCOPE PERMANEN (`R14/L3`)**.
- Semua discrepancy dari workbook Juli 2026 (`D-P13-01`..`D-P13-06`) diselesaikan secara eksplisit atau dicatat sebagai *explained & approved discrepancy*.

---

## Peta Subfase (`P13.0` → `P13.8`)

| Subfase | Fokus Utama | Deliverable & Gate |
| :--- | :--- | :--- |
| **`P13.0`** *(Saat Ini — Read-Only)* | Baseline Audit & Perencanaan Juli 2026 | Pembaruan target Golden Dataset ke Juli 2026, `P13_0_BASELINE_REPORT.md`, `PHASE_13_GOLDEN_BASELINE_JULI_2026.md`, dan roadmap ini. |
| **`P13.1`** | Golden Workbook Artifact, COA & Master Data Juli 2026 | Simpan file `.xlsx` resmi Juli 2026 di lokasi fixture terkontrol; aktifkan periode `2026-07` (**Juli 2026**); sinkronkan `bank_accounts` (`account_id` 1120/1130/1140/1110, bersihkan akun dummy jika bukan bagian golden baseline), lengkapi `COA`, `AccountMapping` legacy (`12xx`/`13xx`/`21xx`–`22xx`/`3110`/`41xx`/`51xx`/`5000`/`5001`), serta `Counterparty` + alias dari 181 mutasi bank + kas Juli 2026. |
| **`P13.2`** | Opening Balance (`Per 1 Juli 2026`) & Opening Subledger (`AR` & `Fund`) | Import `OpeningBalanceSource` per `2026-07-01`, resolusi resmi `D-P13-01` (`E9:E24` vs `E78`), pembuatan Opening Receivable (`Rp606.403.478,00` + keputusan `1315` `D-P13-03`) serta Opening Fund (`21xx`/`22xx`), dan posting Opening Balance Journal yang balance & tie-out ke `1210` & `21xx`. |
| **`P13.3`** | Full Import 3 Rekening Bank & Kas Tunai Juli 2026 | Import idempotent 3 sheet bank (`GIRO 308`: 3 baris, `GIRO 304`: 87 baris, `TABUNGAN 538`: 91 baris) dengan raw JSON preservation + row trace (`sheet + row_number`), plus pipeline jurnal kas tunai (`JURNAL UMUM & REKAPITULASI` `1101`). |
| **`P13.4`** | Classification, Legacy Mapping Approval, Transfer Pairing & Exception Queue | Resolusi aturan deterministik + approval mapping legacy (`D-P13-06`), pairing 2-leg internal transfer (`Tabungan 538 -> Giro 304 Rp400jt` & `Tabungan 538 -> Kas Rp50jt` — `D-P13-04`), alokasi pembayaran piutang `1314/1315/1316/1317` (`Rp92.661.900,00`), dan realisasi dana `22xx` (`Rp221.858.450,00`). |
| **`P13.5`** | Draft Journals → Validate → Maker-Checker Approval → Post | Seluruh transaksi Juli 2026 melewati workflow `Draft → Review → Approve → Post` (`DEC-002` tanpa bypass), memverifikasi `Balance Sheet`, `Subledger 1210`, dan `Fund 21xx` selalu konsisten. |
| **`P13.6`** | Rekonsiliasi 3 Rekening Bank (`Per 31 Juli 2026`) | Eksekusi rekonsiliasi L1/L2/L3/L4 pada `GIRO 308` (`102.043.930,20`), `GIRO 304` (`672.378.216,00`), dan `TABUNGAN 538` (`494.968.241,80`) hingga difference `= Rp0,00`. |
| **`P13.7`** | Generasi 12 Laporan Resmi, Drill-Down Audit & Tie-Out (`D-P13-01`..`D-P13-06`) | Verifikasi 12 laporan dari ledger (Neraca Awal, Neraca Akhir, Arus Kas, Buku Bank, Subledger AR, Subledger Fund, Rincian Kas Riil) + tabel rekonsiliasi lengkap terhadap nilai workbook Juli 2026 (`unexplained discrepancy = 0`) + validasi visual di Frontend `/`. |
| **`P13.8`** | Golden Gate Juli 2026 & Sign-Off Phase 13 | Jalankan full regression suite (PHPUnit + Live PostgreSQL `maarif_keuangan_test` + Frontend Typecheck/Vitest/Playwright) dan terbitkan `P13_8_GOLDEN_GATE_VERIFICATION_REPORT.md` + `PHASE_13_FINAL_SIGN_OFF_REPORT.md`. |
