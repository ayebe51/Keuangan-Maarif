# LAPORAN IMPLEMENTASI SUBFASE P12.5
## Subledger Piutang Madrasah (Receivable) & Pengelolaan Dana (Fund)
### Phase 12: Frontend UX (Sistem Keuangan LP Ma’arif NU PCNU Cilacap)

**Tanggal:** 7 Desember 2026  
**Baseline:** `P12.4` (`807/807` backend PHPUnit + `29/29` frontend Vitest)  
**Verdict:** **`PASS — P12.5 VERIFIED (34/34 VITEST PASS, VUE-TSC PASS, VITE BUILD PASS, 808/808 BACKEND PHPUNIT PASS, RYUX SCAN 0 FAIL / 0 WARN)`**

---

## 1. Ringkasan Implementasi

1. **Hardening RBAC Backend (`GAP-FE04`) pada Modul Piutang Madrasah:**
   - Menambahkan guard permission eksplisit (`403 FORBIDDEN`) pada [BillingTypeController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/BillingTypeController.php), [TariffController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/TariffController.php), [ReceivableController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/ReceivableController.php), dan [PaymentReceiptController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/PaymentReceiptController.php).
   - Memverifikasi bahwa seluruh controller Fund (`FundController`, `FundAllocationController`, `FundCommitmentController`, `FundRealizationController`, `FundReturnController`, `FundReportController`) serta `PaymentAllocationController`, `CreditBalanceController`, `ReceivableWaiverController`, dan `ReceivableAgingController` telah memiliki guard RBAC lengkap.
   - Menambahkan [ReceivableRbacTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/ReceivableRbacTest.php) untuk memverifikasi isolasi permission bagi plain user, `REPORT_VIEWER`, dan `ACCOUNTING_OPERATOR`.
2. **Layer Kontrak API & Tipe Domain P12.5:**
   - Memperbarui [endpoints.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/endpoints.ts) serta membuat [receivables.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/types/receivables.ts), [receivablesApi.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/receivablesApi.ts), [funds.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/types/funds.ts), dan [fundsApi.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/fundsApi.ts).
3. **Workspace Piutang Madrasah ([ReceivablesView.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/receivables/ReceivablesView.vue) pada `/receivables`):**
   - [ReceivableInvoicesPanel.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/receivables/ReceivableInvoicesPanel.vue): daftar tagihan multi-item, modal pembuatan draf, lifecycle `submit` / Maker-Checker `approve` / `issue` ke GL `1210` / `cancel`, serta drawer detail & pengajuan/persetujuan **Waiver Piutang**.
   - [PaymentReceiptsAndAllocationsPanel.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/receivables/PaymentReceiptsAndAllocationsPanel.vue): pencatatan bukti terima pembayaran, tombol **Auto-Match Pembayaran**, alokasi mode penuh / parsial / overpayment / parkir ke Unapplied Cash (`2200`), serta reversal alokasi.
   - [CreditAndAgingPanel.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/receivables/CreditAndAgingPanel.vue): **Aging Schedule Piutang** 5 bucket (`Current`, `1-30`, `31-60`, `61-90`, `>90 hari`), status **Tie-Out Subledger vs GL 1210**, serta pengelolaan saldo kredit (`approve` / `apply` / `reverse`).
   - [BillingTypesAndTariffsPanel.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/receivables/BillingTypesAndTariffsPanel.vue): Master Jenis Tagihan (`toggle-active`) dan Versi Tarif per jenjang dengan Maker-Checker approval & aktivasi.
4. **Workspace Dana & Alokasi ([FundsView.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/funds/FundsView.vue) pada `/funds`):**
   - [FundMasterPanel.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/funds/FundMasterPanel.vue): tabel posisi dana dengan perhitungan **rumus `available = allocated - committed - disbursed + returned` via `BigInt` (`useMoney`)**, badge **Tie-Out GL `21xx`**, pembuatan Master Dana dengan filter ketat akun pengendali `21xx` (mengecualikan `2200`), dan penutupan dana.
   - [FundAllocationsPanel.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/funds/FundAllocationsPanel.vue): draf alokasi dana GL-integrated (`cash_receipt`, `internal_transfer`, `budget_appropriation`) beserta lifecycle Maker-Checker.
   - [FundOperationsPanel.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/funds/FundOperationsPanel.vue): tab terpadu untuk **Realisasi Pencairan** (termasuk `match-bank` Bank OUT), **Komitmen (Encumbrance)**, dan **Pengembalian / LPJ Sisa Dana** beserta guard Maker-Checker `fund.approve`.
   - Mendaftarkan rute `/receivables` dan `/funds` pada [index.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/router/index.ts).
5. **Frontend Vitest Suite P12.5:**
   - Menambahkan [p12_5ReceivablesAndFunds.spec.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/tests/components/p12_5ReceivablesAndFunds.spec.ts) (5 test suite).

---

## 2. Bukti Verifikasi

| Pemeriksaan | Command | Hasil |
| :--- | :--- | :--- |
| **TypeScript Strict Check** | `cd frontend && npm run typecheck` | **PASS** (`0` errors) |
| **Frontend Unit & Component Suite** | `cd frontend && npm test` | **PASS** (`8` files, **`34 / 34` tests passed**) |
| **Vite Production Build** | `cd frontend && npm run build` | **PASS** (`1889` modules, CSS `48.77 kB`, JS `710.25 kB` / `210.92 kB` gzip) |
| **RYUX Design & A11y Scan** | `node .../ryux/bin/dist/cli/index.js scan frontend/src --design DESIGN.md --ignore RX-CD-02` | **PASS** (`80` files scanned: **`0 fail, 0 warn`**) |
| **Laravel Pint PSR-12 (Touched Files)** | `cd backend && .\vendor\bin\pint --test ...` | **PASS** |
| **Backend Full Regression + RBAC Suite** | `cd backend && php artisan test` (termasuk `ReceivableRbacTest`) | **PASS** (**`808 / 808` tests**, `4.830` assertions, `0` skipped) |
| **Out-of-Scope & Float Audit** | Pencarian `RINCIAN MAKMUR` / `parseFloat` / `(float)` / `(double)` / `floatval` pada seluruh file P12.5 | **PASS** (`0` matches) |

---

## 3. Detail (RYUX Delivery Gate)

```text
PATH           standard · Implementasi P12.5 (Piutang Madrasah & Dana Alokasi) dengan acuan DESIGN.md
PRODUCT        PASS · Terhubung ke modul Billing Types, Tariffs, Receivables, Payment Receipts/Allocations, Credit Balances, Waivers, Aging, Funds, Fund Allocations, Commitments, Realizations, Returns & Position/GL Tie-Out · evidence Strong · rationale 0 lines, annotations 0 · modules read SKILL.md, capabilities/build.md, capabilities/qa.md, capabilities/gate.md, knowledge/product.md, knowledge/ux.md, knowledge/ui.md, knowledge/design-system.md, knowledge/frontend.md, knowledge/accessibility.md, knowledge/interaction.md, knowledge/unslop.md, knowledge/edge-cases.md, knowledge/responsive.md, knowledge/forms.md, knowledge/content.md, required not read none
UX             PASS · Workspace bertab Piutang Madrasah (/receivables) dan Dana & Alokasi (/funds) terfilter RBAC; alur lifecycle draft→submit→approve→issue/activate/realize konsisten · pricing: no pricing
CONTENT        PASS · Istilah akuntansi Indonesia jelas (Piutang 1210, Titipan 2200, Kontrol Dana 21xx, Rumus Saldo Tersedia, Aging 5 bucket), nominal Rupiah via BigInt useMoney() (RX-CD-02 dikecualikan) · open rules on screen none
UI             PASS · Mengikuti direction: maarif-emerald-gold-light di DESIGN.md · point of view: task UI, signature: Deep Forest Green frame + Emerald/Gold semantic status & ledger indicators · directions shown skipped: DESIGN.md sets direction, draw seed none, surface kept · concept sections 0/0, devices 0, focal subjects 0/0, carrier none, made assets 0/0, content art none, product proof none · illustration style: none
DESIGN SYSTEM  PASS · Reuse AppCard, AppButton, AppModal, AppDrawer, ConfirmDialog, DataTable, SegmentedControl, StatusPill, AppField · icon strokes 1 (Lucide), icon colours 3, uneven sets 0, missing variants 0, sets without a smallest-width example 0 · library instances 9, new local 7 domain panels, redrawn 0
ACCESSIBILITY  PASS · ryux scan statis 80 file 0 fail / 0 warn; role="alert" & role="status" untuk error/tie-out, seluruh tombol aksi & kontrol select memiliki label jelas ·
RESPONSIVE     PASS · Grid 6-kartu bucket aging responsif (2/6 kolom), modal & tabel responsif · (uji browser live 320/390/1280px dijadwalkan pada P12.8)
EDGE CASES     PASS · Self-approval Maker=Checker diblokir pada Tariff, Receivable, Credit Balance, Waiver, Fund Allocation/Commitment/Realization/Return; COA Master Dana dibatasi ke 21xx non-2200 · matrix teruji via Vitest
CODE QUALITY   PASS · vue-tsc --noEmit (0 errors), vitest (34/34 pass), vite build (pass), php artisan test (808/808 pass), Pint touched files (pass), ryux scan (0 fail, 0 warn)
VISUAL QA      NOT VERIFIED · Playwright belum terpasang di /frontend (uji browser live dijadwalkan pada Subfase P12.8)
UNSLOP         PASS · Nol placeholder, nol data rekaan, nol RINCIAN MAKMUR, nol konversi float pada nominal Rupiah
FINAL          NOT VERIFIED · Seluruh gate kode, typecheck, build, test (34/34 Vitest, 808/808 PHPUnit), dan static RYUX scan (0 fail, 0 warn) lulus; VISUAL QA live browser menunggu P12.8
```
