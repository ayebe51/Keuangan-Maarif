# PHASE 14 SECURITY & E2E VERIFICATION MATRIX
## Sistem Keuangan LP Ma’arif NU PCNU Cilacap

Dokumen ini memetakan seluruh ancaman keamanan, invarian akuntansi, dan skenario End-to-End (E2E) wajib Phase 14 beserta bukti pengujian yang ditargetkan pada **SQLite**, **Live PostgreSQL 16.11 (`maarif_keuangan_test`)**, dan **Browser Chromium (Playwright)**.

---

## 1. Matriks Keamanan & Invarian Kritis (`SEC-P14-01` – `SEC-P14-20`)

| ID | Domain / Invarian | Vektor Serangan / Skenario Uji | Ekspektasi Sistem (Pass Criteria) | Subfase |
| :--- | :--- | :--- | :--- | :---: |
| **`SEC-P14-01`** | Auth & Credential Security | Login kredensial salah, akun `is_active = false`, organisasi `is_active = false`, request tanpa token atau token pasca-logout | `422` (bad creds), `403` (inactive user/org), `401` (unauthenticated/revoked token) | `P14.1` |
| **`SEC-P14-02`** | Token Revocation on Security Change | Ubah password atau nonaktifkan user via `PUT /api/v1/users/{id}`, lalu gunakan token Sanctum lama | Seluruh personal access tokens lama dicabut (`401` pada request berikutnya) | `P14.1` |
| **`SEC-P14-03`** | Privilege Escalation Guard (`GAP-P14-01`) | `ACCOUNTING_ADMIN` (non-`SUPER_ADMIN`) mencoba `PUT` / `DELETE` akun `SUPER_ADMIN` atau mempromosikan diri ke `SUPER_ADMIN` | Ditolak `403 FORBIDDEN`; akun & password `SUPER_ADMIN` tidak berubah | `P14.1` |
| **`SEC-P14-04`** | 7-Role RBAC Matrix (10 Modul) | Uji baca/tulis/approve/export/admin untuk `SUPER_ADMIN`, `ACCOUNTING_ADMIN`, `ACCOUNTING_OPERATOR`, `RECONCILER`, `APPROVER`, `AUDITOR`, `REPORT_VIEWER`, dan user tanpa role | Fail-closed `403` pada setiap izin tidak sah; `AUDITOR` & `REPORT_VIEWER` mutlak read-only | `P14.1` |
| **`SEC-P14-05`** | Organization Hard-Delete Prohibition (`GAP-P14-03`) | `DELETE /api/v1/organizations/{id}` oleh `SUPER_ADMIN` maupun role lain | Ditolak `405 Method Not Allowed` (bukan HTTP `500`), data organisasi utuh | `P14.1` |
| **`SEC-P14-06`** | Dual-Vector Tenant Spoofing (`GAP-P14-02`) | User Org A mengirim `X-Organization-ID: OrgA` **bersamaan** dengan body/query `organization_id: OrgB` | Ditolak `403 CROSS_TENANT_VIOLATION` oleh `ResolveTenantMiddleware` | `P14.2` |
| **`SEC-P14-07`** | Direct URL IDOR Across 10 Modules | User Org A mencoba `GET/PUT/POST/DELETE` resource ID milik Org B (Account, BankAccount, Counterparty, Program, Fund, Journal, Receivable, PaymentReceipt, BankImport, Reconciliation, AuditLog, User, Organization) | Ditolak `403` atau `404` tanpa kebocoran data Org B | `P14.2` |
| **`SEC-P14-08`** | Cross-Tenant Dimension Injection (`GAP-P14-05a`) | User Org A mengirim `POST /api/v1/journal-entries` dengan `account_id`, `bank_account_id`, `counterparty_id`, `fund_id`, **`receivable_id`**, atau **`program_id`** milik Org B | Ditolak `403 CROSS_TENANT_VIOLATION`, nol baris tersimpan | `P14.2` |
| **`SEC-P14-09`** | `SUPER_ADMIN` Tenant Switching Boundary | `SUPER_ADMIN` berpindah konteks via `X-Organization-ID: OrgB`, lalu membaca laporan/jurnal; verifikasi data Org A tidak tercampur | Hanya data Org B yang tampil; organisasi tidak ada mengembalikan `404` | `P14.2` |
| **`SEC-P14-10`** | Period Lock Enforcement (All Posting Paths) | Mencoba posting/mutasi pada periode `CLOSED` (dan `SOFT_CLOSE`) melalui: Manual Journal, BT Approve/Post, Auto-Post Batch, Bank Transfer, Unapplied Cash, Opening Balance, AR Invoice/Allocation/Credit/Waiver, Fund Allocation/Realization/Return, dan Reconciliation Adjustment | Seluruh jalur ditolak `422` (`ClosedFiscalPeriodException`), nol mutasi GL/subledger | `P14.3` |
| **`SEC-P14-11`** | Period Close Gate & Reopen Audit | Mencoba `close` saat AR (`1210`), Fund (`21xx`), atau Bank Reconciliation belum balanced/completed; lalu `reopen` oleh otoritas sah | `close` diblokir dengan exception spesifik; `reopen` tercatat di `audit_logs` & membuka kembali posting | `P14.3` |
| **`SEC-P14-12`** | Period Close vs Concurrent Post Race (Live PG) | 2 proses paralel pada PostgreSQL 16.11: satu menjalankan `closePeriod()`, satu menjalankan `post()` pada periode yang sama | Serialized via `SELECT ... FOR UPDATE` pada `fiscal_periods`; tidak mungkin jurnal baru terposting di periode `closed` | `P14.3` |
| **`SEC-P14-13`** | Journal Immutability — App & PostgreSQL Trigger (`GAP-P14-04`) | Mencoba `UPDATE` / `DELETE` jurnal `posted`/`reversed` dan `journal_lines`-nya via API, Eloquent, **dan raw SQL `DB::statement()`** di PostgreSQL 16.11 | Ditolak `ImmutableJournalException` (app) & PostgreSQL trigger `SQLSTATE P0001` (DB); hanya transisi sah `posted -> reversed` yang diizinkan | `P14.4` |
| **`SEC-P14-14`** | Journal Maker-Checker & Zero Spoofing DB Constraints | Mencoba raw SQL / service self-approval (`created_by = posted_by`) atau dual actor (`posted_by` + `posted_by_rule_id`) pada `journal_entries` | Ditolak `SegregationOfDutiesException` (app) & PostgreSQL CHECK constraint `23514` (DB), tanpa bypass `SUPER_ADMIN` | `P14.4` |
| **`SEC-P14-15`** | Append-Only Audit Log & Subledgers (`GAP-P14-04`) | Mencoba `UPDATE` / `DELETE` pada `audit_logs`, `receivable_ledger_entries`, `credit_balance_ledger_entries`, `fund_ledger_entries`, dan `reconciliation_events` via Eloquent dan raw SQL PostgreSQL | Ditolak oleh Eloquent model guard dan PostgreSQL trigger `SQLSTATE P0001` | `P14.4` |
| **`SEC-P14-16`** | Idempotent Bank Import (Same File & Renamed Copy) | Upload file `.xlsx`/`.csv` identik 2x, dan upload salinan dengan nama file berbeda tetapi SHA-256 sama | Upload ke-2 & salinan renamed ditolak `409 DUPLICATE_IMPORT`; nol transaksi duplikat | `P14.5` |
| **`SEC-P14-17`** | Overlapping Rows & Parallel Upload Concurrency (Live PG) | (a) Upload file baru berisi subset baris overlap (`row_fingerprint` sama); (b) 3 proses paralel mengunggah file identik bersamaan ke PostgreSQL 16.11 | (a) Baris overlap di-skip deterministik (`0` duplikat); (b) Tepat 1 batch sukses, sisanya gagal atomik (`409`/unique constraint) | `P14.5` |
| **`SEC-P14-18`** | Upload Validation & Permanent `R14/L3` Exclusion | Upload file ekstensi terlarang (`.php`, `.exe`, `.html`), file `.xlsx` korup, atau workbook dengan sheet `RINCIAN MAKMUR` | Ditolak `415`/`422`; sheet `RINCIAN MAKMUR` diabaikan/ditolak mutlak (`0` transaksi) | `P14.5` |
| **`SEC-P14-19`** | Control Account Isolation (`1210`, `21xx`, `2200`) | Manual journal ke `2110` (`AD-F05`), pembuatan Fund terikat ke `2200` atau `1210` | Ditolak `422` (`DirectFundControlAccountPostingException` / `InvalidFundControlAccountException`) | `P14.6` |
| **`SEC-P14-20`** | Frontend Browser E2E, RBAC UI & Zero Leakage | Alur interaktif penuh di Chromium Playwright: Login, 7-role RBAC UI, Bank Import, Classification, Manual Journal (`AD-F05` + Maker-Checker), AR, Fund, Reconciliation, 12 Reports + Drill-Down + Export, Audit Trail | `0` console error, `0` page error, `0` HTTP 5xx, `0` `RINCIAN MAKMUR`, seluruh alur bisnis dan guard UI terverifikasi | `P14.7` |

---

## 2. Matriks Alur E2E 10 Modul (`E2E-P14-01` – `E2E-P14-10`)

| ID | Modul / Alur | Cakupan Backend HTTP (`P14.6`) | Cakupan Browser Playwright (`P14.7`) |
| :--- | :--- | :--- | :--- |
| `E2E-P14-01` | Auth & Session | `POST /auth/login`, `GET /auth/me`, `POST /auth/logout`, token revocation | Login form, invalid creds feedback, redirect proteksi route, logout & session clear |
| `E2E-P14-02` | RBAC 7 Roles | Seluruh matriks 7 role + plain user terhadap 10 modul API | Login 7 role (termasuk `REPORT_VIEWER` & `AUDITOR`), verifikasi menu/tombol mutasi tersembunyi & route guard `/unauthorized` |
| `E2E-P14-03` | Bank Import | `POST /bank-imports`, raw sources, duplicate `409`, normalized bank transactions | Upload rekening koran via dropzone, verifikasi tabel mutasi (Debet Bank / Kredit Bank), dan pesan duplikat `409` |
| `E2E-P14-04` | Classification & Journal | Classify batch/manual -> Draft -> Maker-Checker Approve & Post -> Reversal -> Immutability check | Tab klasifikasi, pembuatan draft manual (`BigInt` balance bar + `AD-F05`), verifikasi Maker != Checker |
| `E2E-P14-05` | Receivable (AR `1210`) | BillingType -> Tariff -> Invoice (Maker-Checker) -> Issue -> PaymentReceipt -> Allocation + Overpayment/Unapplied `2200` | Navigasi & verifikasi daftar tagihan, aging, saldo kredit, dan status pelunasan |
| `E2E-P14-06` | Fund (`21xx`) | Fund -> Allocation (Maker-Checker) -> Commitment -> Realization -> LPJ Return -> Fund-GL Reconciliation | Navigasi & verifikasi kartu dana (`available`), alokasi, realisasi, dan blokir `AD-F05` |
| `E2E-P14-07` | Bank Reconciliation | Create session -> L1 Auto-Match -> Submit (Maker) -> Approve & Finalize (Checker) -> `difference = 0.00` | Workspace rekonsiliasi bank, sesi completed, dan ringkasan selisih `Rp 0,00` |
| `E2E-P14-08` | 12 Reports & Drill-Down | Seluruh 12 endpoint `/reports/*` + `/reports/drill-down` (4 level: Report -> Journal -> BT -> Raw Bank Row) | Portal 12 laporan resmi, perpindahan tab laporan, dan pembukaan Forensic Drill-Down Drawer |
| `E2E-P14-09` | Report Export | `GET /reports/{type}/export?format=xlsx` & `format=pdf` (verifikasi HTTP 200, MIME type, & signature file valid) | Tombol Ekspor PDF & XLSX aktif untuk role berizin, tersembunyi/ditolak bagi tanpa `report.export` |
| `E2E-P14-10` | Audit Trail & Period Close | `GET /audit-logs` & `show`, `POST /fiscal-periods/{id}/close`, verifikasi lock pasca-close & `X-Correlation-ID` | Tab Audit Trail di `/admin` menampilkan jejak mutasi terbaru + filter pencarian berjalan tanpa error |
