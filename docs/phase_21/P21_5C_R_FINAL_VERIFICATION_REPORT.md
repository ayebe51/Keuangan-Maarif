# P21.5C-R — INDEPENDENT FINAL VERIFICATION & TARGETED LIVE LARAVEL E2E REPORT
## Strict Source Read-Only Audit | Three Vue Components | 16/16 UI Actions Live Verification

- **Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap
- **Repository:** `ayebe51/Keuangan-Maarif`
- **Phase:** `P21.5C-R` — Targeted Status Contract Remediation
- **Mode:** `STRICT SOURCE READ-ONLY INDEPENDENT VERIFICATION` (`0` edits to source, tests, migrations, config, or prior docs)
- **Auditor Role:** Independent Software Verification Auditor
- **Verification Date:** 30 Desember 2026
- **Baseline HEAD:** `main @ cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (`73` migrations; uncommitted `P21.1`–`P21.5C-R` & `P15.7-OH`)
- **Final Verdict:** **`FINAL ACCEPTED`**

---

## 1. Executive Summary

Audit independen (**STRICT SOURCE READ-ONLY**) beserta pengujian **Live Laravel API + Vite + Playwright Chromium End-to-End** (`0` `page.route()` mocks) telah diselesaikan terhadap seluruh hasil remediasi **P21.5C-R** pada database scratch SQLite terisolasi baru (`p215cr_live_e2e_20261230.sqlite`, di luar source tree repository).

**Bukti Utama Penerimaan:**
1. **Target Utama Tercapai — `16/16 UI ACTIONS LIVE PASS`:**
   - Seluruh **7 blocker P21.5D sebelumnya** (`DA-03`, `DA-04`, `DA-06`, `DA-07`, `DA-10`, `DA-11`, `DA-16`) kini dirender di DOM sesuai status canonical backend (`pending_approval`, `active`, `posted`), menegakkan seluruh 6 boundary validasi alasan pada `ConfirmDialog`, mengirim tepat 1 request HTTP dengan alasan ter-trim ke Laravel API nyata, menerima HTTP **`200`**, mengubah domain state di database scratch, dan menyimpan exact user reason pada `audit_logs`.
   - Seluruh **9 tindakan yang sebelumnya lulus** (`DA-01`, `DA-02`, `DA-08`, `DA-12`, `DA-13`, `DA-17`, `DA-18`, `DA-19`, `DA-20`) lulus ulang 100% live tanpa regresi.
2. **Integritas Akuntansi Reversal (`DA-04`, `DA-07`, `DA-11`):**
   - Ketiga reversal membentuk jurnal pembalik resmi melalui `JournalPostingService` (`JE-2026-00011` `Rp 3.000.000,00`, `JE-2026-00012` `Rp 750.000,00`, `JE-2026-00013` `Rp 150.000,00`), seluruhnya `balanced: true` (debit === kredit, 2 baris), menandai jurnal asal `reversed`, menambahkan entri immutable pada `fund_ledger_entries` (`ALLOCATION_REVERSED`, `REALIZATION_REVERSED`, `RETURN_REVERSED`), dan menolak double-reversal dengan HTTP **`422`**.
3. **Empat Handler-Only, Approval & DEC-002, serta RBAC/Tenant Isolation:**
   - Empat handler-only (`DA-05`, `DA-09`, `DA-14`, `DA-15`) terverifikasi memiliki **`0` tombol UI baru**.
   - Empat tombol `Setujui` terkait tampil sesuai status `pending_approval`, aktif bagi Checker berbeda, dan **disabled di UI + ditolak HTTP `403` oleh Laravel** pada skenario self-approval (bahkan untuk `SUPER_ADMIN`, zero DEC-002 bypass).
   - Auditor menerima `0` tombol destruktif di UI & HTTP **`403`** pada API; Cross-Tenant Org B ditolak HTTP **`404`**; target non-existent ditolak HTTP **`404`**.
4. **Reproduksi Independen Test Suite & Build:**
   - Targeted Vitest: **`4/4` files, `23/23` tests PASS** (`6.01s`, `EXIT=0`).
   - Full Frontend Vitest: **`20/20` files, `87/87` tests PASS** (`12.91s`, `EXIT=0`).
   - Vue Typecheck (`vue-tsc --noEmit`): **`0` errors** (`EXIT=0`).
   - Vite Build: **`1982` modules PASS** (`8.24s`, `EXIT=0`).

Berdasarkan aturan penetapan Section 18, **P21.5C-R dinyatakan `FINAL ACCEPTED`**.

---

## 2. Audit Scope dan Baseline

- **Allowlist P21.5C-R yang Diaudit:**
  - 3 Komponen Vue: `FundAllocationsPanel.vue`, `FundOperationsPanel.vue`, `ReconciliationsView.vue`.
  - 3 File Test: `p12_5ReceivablesAndFunds.spec.ts`, `p21_5cSafeguardsSettingsAndKpi.spec.ts`, `p21_5cRStatusContract.spec.ts`.
  - Dokumen Implementasi: `docs/phase_21/P21_5C_R_IMPLEMENTATION_REPORT.md`.
- **Baseline Aktual:** Branch `main`, HEAD `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36`, `73` migrations, `84` tracked modified files (termasuk pekerjaan uncommitted fase sebelumnya `P21.1`–`P21.5C` & `P15.7-OH`).
- **Dokumen Referensi Diperiksa:** `P21_5B_FINAL_ACCEPTANCE_REPORT.md`, `P21_5C_FINAL_ACCEPTANCE_REPORT.md`, `P21_5D_FINAL_REGRESSION_AND_ACCEPTANCE_REPORT.md`, dan `P21_5C_R_IMPLEMENTATION_REPORT.md`.

---

## 3. Repository Integrity Before / After Audit

| Parameter | Pre-Audit | Post-Audit | Delta Audit |
|---|---:|---:|---:|
| Active Branch | `main` | `main` | `0` |
| `HEAD` Commit | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | `0` |
| Migration Count (`backend/database/migrations/*.php`) | `73` | `73` | `0` |
| Tracked Modified Files (`git diff --name-only`) | `84` | `84` | **`0`** |
| `git status --short` entries (sebelum laporan ini) | `112` | `112` | **`0`** |
| Source / Test / Config / Migration edits oleh auditor | — | **`0` file** | Strict Read-Only |
| Satu-satunya file baru di repository | — | `docs/phase_21/P21_5C_R_FINAL_VERIFICATION_REPORT.md` | Sesuai Otorisasi |

---

## 4. Database Scratch Identity and Isolation

**Pre-Connection Verification (`scratch/p215cr_seed_meta.json`, dieksekusi sebelum migration/seeding):**

| Parameter | Nilai Aktual Terukur | Status |
|---|---|---|
| `app_env` | `testing` | Verified |
| `default_connection` / `driver` | `sqlite` / `sqlite` | Verified |
| `canonical_path` | `C:\Users\user\.gemini\antigravity\brain\d385a1b2-6aaf-4c41-b582-1e9a4e588924\scratch\p215cr_live_e2e_20261230.sqlite` | Verified |
| `outside_repo` | `true` (di luar `D:\apss-source\Keuangan maarif`) | Verified |
| `is_not_prod` | `true` (bukan `maarif_keuangan`, `maarif_keuangan_test`, atau `maarif_p215d_20261229`) | Verified |
| `migrations_count` | `73` | Verified |
| Fixture Construction | 100% melalui domain services resmi (`OpeningBalanceService`, `InvoiceService`, `ReceivableWaiverService`, `FundAllocationService`, `FundRealizationService`, `FundCommitmentService`, `FundReturnService`, `AllocationPolicyService`, `ReconciliationSessionService`, `ReconciliationMatchingEngine`, `ReconciliationExceptionService`, `AttendanceLocationService`, `StaffBadgeService`, `AttendanceDeviceService`) | Verified |
| Retention Status | Dipertahankan pasca-audit (tidak dihapus otomatis); ukuran akhir `1.867.776` bytes | Verified |
| Akses ke `maarif_keuangan`, `maarif_keuangan_test`, `maarif_p215d_20261229` | **`0` akses, `0` mutasi** | Enforced |

---

## 5. Backend Enum Verification

Seluruh PHP Enum backend diperiksa langsung (read-only, `0` modifikasi):
- `FundAllocationStatus.php`: `draft`, `pending_approval`, `active`, `completed`, `cancelled`, `rejected`, `reversed`.
- `FundRealizationStatus.php`: `draft`, `pending_approval`, `posted`, `reversed`, `rejected`, `cancelled`.
- `FundReturnStatus.php`: `draft`, `pending_approval`, `posted`, `reversed`, `rejected`, `cancelled`.
- `FundCommitmentStatus.php`: `draft`, `active`, `partially_realized`, `realized`, `released`, `cancelled`.
- `ReconciliationMatchStatus.php`: `suggested`, `matched`, `pending_approval`, `approved_exception`, `rejected`, `unmatched`.

---

## 6. Actual API Response Verification (Live `GET` Laravel `127.0.0.1:18003`)

**Evidence:** `scratch/p215cr_live_e2e_result.json` → `liveGetApiStatuses`:

| Live `GET` Endpoint | HTTP | Field & Record ID | Nilai Status Aktual Laravel |
|---|---:|---|---|
| `GET /api/v1/fund-allocations` | `200` | `status` (DA-03 `#2`, DA-04 `#3`, DA-05 `#4`, SELF `#5`) | `'pending_approval'`, `'active'`, `'draft'`, `'pending_approval'` |
| `GET /api/v1/fund-realizations` | `200` | `status` (DA-06 `#2`, DA-07 `#3`, SELF `#4`) | `'pending_approval'`, `'posted'`, `'pending_approval'` |
| `GET /api/v1/fund-returns` | `200` | `status` (DA-10 `#1`, DA-11 `#2`, SELF `#3`) | `'pending_approval'`, `'posted'`, `'pending_approval'` |
| `GET /api/v1/reconciliations/2` | `200` | Session `status` vs `items[].match_status` (DA-16 `#3`, SELF `#4`, DA-17 `#2`) | Session `'in_progress'`; Items `'pending_approval'`, `'pending_approval'`, `'matched'` |

---

## 7. `FundAllocationsPanel.vue` Verification

- **Source & Live DOM:** Menggunakan tepat `'pending_approval'` untuk `Setujui`, `Tolak`, dan peringatan Maker-Checker; `'active'` untuk `Reverse`; `0` sisa `'submitted'`/`'approved'`.
- **Visual Proof:** `scratch/p215cr_01_fund_allocations_buttons.png` memperlihatkan:
  - `FAL/LPM/1/2026/03/00002` (`pending_approval`, maker berbeda) → `Setujui` (enabled) + `Tolak` (enabled).
  - `FAL/LPM/1/2026/03/00003` (`active`) → `Reverse` (enabled).
  - `FAL/LPM/1/2026/03/00004` (`draft`) → `Ajukan` saja (`0` tombol Cancel).
  - `FAL/LPM/1/2026/03/00005` (`pending_approval`, self-owned) → warning `Maker tidak boleh menyetujui sendiri` + `Setujui` disabled.

---

## 8. `FundOperationsPanel.vue` — Realization Verification

- **Source & Live DOM:** Menggunakan tepat `'pending_approval'` untuk `Setujui`, `Tolak`, dan peringatan Maker-Checker; `'posted'` untuk `Reverse`; `approvedAllocations` menyaring ketat `'active'`; `0` sisa `'submitted'`/`'approved'`.
- **Visual Proof:** `scratch/p215cr_02_fund_operations_realizations.png` memperlihatkan:
  - `FRL/LPM/1/2026/03/00002` (`pending_approval`, maker berbeda) → `Setujui` + `Tolak` aktif.
  - `FRL/LPM/1/2026/03/00003` (`posted`) → `Reverse` aktif.
  - `FRL/LPM/1/2026/03/00004` (`pending_approval`, self-owned) → warning `Maker tidak bisa approve sendiri` + `Setujui`/`Tolak` disabled.

---

## 9. `FundOperationsPanel.vue` — Return & Commitment Verification

- **Source & Live DOM (Returns — diverifikasi terpisah dari Realizations):** Menggunakan tepat `'pending_approval'` untuk `Setujui`/`Tolak` dan `'posted'` untuk `Reverse` serta `approvedRealizations`.
- **Visual Proof:** `scratch/p215cr_03_fund_operations_returns.png` memperlihatkan:
  - `FRT/LPM/1/2026/03/00001` (`pending_approval`, maker berbeda) → `Setujui` + `Tolak` aktif.
  - `FRT/LPM/1/2026/03/00002` (`posted`) → `Reverse` aktif.
  - `FRT/LPM/1/2026/03/00003` (`pending_approval`, self-owned) → `Setujui` & `Tolak` disabled.
- **Commitments:** `DA-08` (`active` → `Lepaskan`) lulus live tanpa regresi; `DA-09` (`draft`) hanya menampilkan `Setujui` (`0` tombol Cancel).

---

## 10. `ReconciliationsView.vue` Verification

- **Source & Live DOM:** Memeriksa tepat `asItem(row).match_status === 'pending_approval'` (tidak tertukar dengan `activeSession.status` yang bernilai `'in_progress'`); `0` sisa `'pending_exception'`.
- **Visual Proof:** `scratch/p215cr_04_recon_exception_buttons.png` memperlihatkan:
  - Item `matched_pair` (`matched`) → tombol `Unmatch`.
  - Item `bank_fee_unrecorded` DA-16 (`pending_approval`, maker berbeda) → `Setujui` (enabled) + `Tolak` (enabled).
  - Item `bank_fee_unrecorded` SELF (`pending_approval`, self-owned) → `Setujui` (disabled) + `Tolak`.

---

## 11. Seven Previous Blockers Reverification

Seluruh **7/7 blocker P21.5D** diverifikasi pertama dan lulus penuh secara live:

1. **`DA-03` Reject Fund Allocation:** `pending_approval` → `rejected`, HTTP `200`, `audit_logs #98` (`FUND_ALLOCATION_REJECTED`).
2. **`DA-04` Reverse Fund Allocation:** `active` → `reversed`, HTTP `200`, `JE-2026-00011` (`balanced: true`, `3.000.000,00`), `fund_ledger_entries #7` (`ALLOCATION_REVERSED`), `audit_logs #100–#103`.
3. **`DA-06` Reject Fund Realization:** `pending_approval` → `rejected`, HTTP `200`, `audit_logs #104` (`FUND_REALIZATION_REJECTED`).
4. **`DA-07` Reverse Fund Realization:** `posted` → `reversed`, HTTP `200`, `JE-2026-00012` (`balanced: true`, `750.000,00`), `fund_ledger_entries #8` (`REALIZATION_REVERSED`), `audit_logs #106–#109`.
5. **`DA-10` Reject Fund Return:** `pending_approval` → `rejected`, HTTP `200`, `audit_logs #110` (`FUND_RETURN_REJECTED`).
6. **`DA-11` Reverse Fund Return:** `posted` → `reversed`, HTTP `200`, `JE-2026-00013` (`balanced: true`, `150.000,00`), `fund_ledger_entries #9` (`RETURN_REVERSED`), `audit_logs #112–#115`.
7. **`DA-16` Reject Reconciliation Exception:** `match_status: pending_approval` → `rejected`, HTTP `200` (`POST /api/v1/reconciliations/2/exceptions/3/reject`), `audit_logs #121` (`RECONCILIATION_EXCEPTION_REJECTED`).

---

## 12. Nine Previously Passing Actions Regression

Seluruh **9/9 tindakan yang lulus pada P21.5D** diuji ulang live dan lulus tanpa regresi:
`DA-01` (Cancel Invoice → `cancelled`), `DA-02` (Reject Waiver → `rejected`), `DA-08` (Release Commitment → `released`), `DA-12` (Reject Policy → `rejected`), `DA-13` (Reopen Session → `in_progress`), `DA-17` (Unmatch Item → `unmatched`), `DA-18` (Deactivate Location → `inactive`), `DA-19` (Revoke QR Badge → `revoked`), `DA-20` (Revoke PWA Device → `revoked`).

---

## 13. Sixteen UI Actions Coverage Matrix (`16/16 LIVE PASS`)

| ID | Action | Status API | Button Rendered | Permission | ConfirmDialog | Reason (6 Boundaries + Trim) | Laravel API | DB State | Audit Trail | Status |
|---|---|---|---|---|---|---|---|---|---|---|
| `DA-01` | Cancel Invoice | `draft` | `1` (`Batal`) | PASS | PASS | PASS (trimmed) | `POST /receivables/2/cancel` → `200` | `cancelled` | `#129` `INVOICE_CANCELLED` (exact) | **PASS** |
| `DA-02` | Reject Waiver | `pending` | `1` (`Tolak Waiver`) | PASS | PASS | PASS (trimmed) | `POST /receivable-waivers/1/reject` → `200` | `rejected` | `#131` `RECEIVABLE_WAIVER_REJECTED` (exact) | **PASS** |
| `DA-03` | Reject Allocation | `pending_approval` | `1` (`Tolak`) | PASS | PASS | PASS (trimmed + Unicode) | `POST /fund-allocations/2/reject` → `200` | `rejected` | `#98` `FUND_ALLOCATION_REJECTED` (exact) | **PASS** |
| `DA-04` | Reverse Allocation | `active` | `1` (`Reverse`) | PASS | PASS | PASS (trimmed) | `POST /fund-allocations/3/reverse` → `200` | `reversed` + `JE-11` | `#100–#102` `FUND_ALLOCATION_REVERSED` (exact) | **PASS** |
| `DA-06` | Reject Realization | `pending_approval` | `1` (`Tolak`) | PASS | PASS | PASS (trimmed + Unicode) | `POST /fund-realizations/2/reject` → `200` | `rejected` | `#104` `FUND_REALIZATION_REJECTED` (exact) | **PASS** |
| `DA-07` | Reverse Realization | `posted` | `1` (`Reverse`) | PASS | PASS | PASS (trimmed) | `POST /fund-realizations/3/reverse` → `200` | `reversed` + `JE-12` | `#106–#108` `FUND_REALIZATION_REVERSED` (exact) | **PASS** |
| `DA-08` | Release Commitment | `active` | `1` (`Lepaskan`) | PASS | PASS | PASS (trimmed) | `POST /fund-commitments/1/release` → `200` | `released` | `#116–#117` `FUND_COMMITMENT_RELEASED` (exact) | **PASS** |
| `DA-10` | Reject Return | `pending_approval` | `1` (`Tolak`) | PASS | PASS | PASS (trimmed + Unicode) | `POST /fund-returns/1/reject` → `200` | `rejected` | `#110` `FUND_RETURN_REJECTED` (exact) | **PASS** |
| `DA-11` | Reverse Return | `posted` | `1` (`Reverse`) | PASS | PASS | PASS (trimmed) | `POST /fund-returns/2/reverse` → `200` | `reversed` + `JE-13` | `#112–#114` `FUND_RETURN_REVERSED` (exact) | **PASS** |
| `DA-12` | Reject Policy | `pending_approval` | `1` (`Tolak`) | PASS | PASS | PASS (trimmed) | `POST /allocation-policies/1/reject` → `200` | `rejected` | `#119` `ALLOCATION_POLICY_REJECTED` (exact) | **PASS** |
| `DA-13` | Reopen Session | `completed` | `1` (`Reopen`) | PASS | PASS | PASS (trimmed) | `POST /reconciliations/1/reopen` → `200` | `in_progress` | `#127` `RECONCILIATION_REOPENED` (exact) | **PASS** |
| `DA-16` | Reject Exception | `pending_approval` | `1` (`Tolak`) | PASS | PASS | PASS (trimmed + Unicode) | `POST /reconciliations/2/exceptions/3/reject` → `200` | `rejected` | `#121` `RECONCILIATION_EXCEPTION_REJECTED` (exact) | **PASS** |
| `DA-17` | Unmatch Item | `matched` | `1` (`Unmatch`) | PASS | PASS | PASS (trimmed) | `DELETE /reconciliations/2/items/2?reason=...` → `200` | `unmatched` | `#124` `RECONCILIATION_ITEM_UNMATCHED` (exact) | **PASS** |
| `DA-18` | Deactivate Location | `active` | `1` (`Nonaktifkan`) | PASS | PASS | PASS (trimmed) | `POST /payroll/locations/1/deactivate` → `200` | `inactive` | `#133` `payroll.location.deactivated` (exact) | **PASS** |
| `DA-19` | Revoke QR Badge | `active` | `1` (`Cabut`) | PASS | PASS | PASS (trimmed) | `POST /payroll/badges/1/revoke` → `200` | `revoked` | `#135` `payroll.badge.revoked` (exact) | **PASS** |
| `DA-20` | Revoke PWA Device | `active` | `1` (`Cabut Token`) | PASS | PASS | PASS (trimmed) | `POST /payroll/devices/1/revoke` → `200` | `revoked` | `#137` `payroll.device.revoked` (exact) | **PASS** |

---

## 14. Four Handler-Only Actions Verification

| ID | Action | Bukti Live DOM (`handlerOnlyZeroButtons`) | Source Guard | Status |
|---|---|---|---|---|
| `DA-05` | Cancel Fund Allocation | Baris `FAL/LPM/1/2026/03/00004` (`draft`): `rowButtons: ["Ajukan"]`, **`cancelButtonCount: 0`** | Handler `runAction('cancel')` utuh via `ConfirmDialog` | **PASS** |
| `DA-09` | Cancel Fund Commitment | Baris `FCM/LPM/1/2026/03/00002` (`draft`): `rowButtons: ["Setujui"]`, **`cancelButtonCount: 0`** | Handler `runCommitmentAction('cancel')` utuh via `ConfirmDialog` | **PASS** |
| `DA-14` | Reject Reconciliation Session | Workbench sesi `#2` (`in_progress`): **`rejectSessionBtnCount: 0`** | Handler `handleSessionLifecycle('reject')` utuh via `ConfirmDialog` | **PASS** |
| `DA-15` | Cancel Reconciliation Session | Workbench sesi `#2` (`in_progress`): **`cancelSessionBtnCount: 0`** | Handler `handleSessionLifecycle('cancel')` utuh via `ConfirmDialog` | **PASS** |

---

## 15. Approval Button & DEC-002 Maker-Checker Verification

| Domain | Maker != Actor (`Setujui` Rendered & Enabled) | Self-Owned (`Setujui` Disabled di UI) | Live API Self-Approval (`super@p215cr.test`) | Status DB `SELF_*` Setelah Uji | Status |
|---|---|---|---|---|---|
| Fund Allocation | `true` / `true` | `true` + warning Banner | **`403 Forbidden`** (zero SuperAdmin bypass) | Tetap `pending_approval` | **PASS** |
| Fund Realization | `true` / `true` | `true` + warning Banner | **`403 Forbidden`** (zero SuperAdmin bypass) | Tetap `pending_approval` | **PASS** |
| Fund Return | `true` / `true` | `true` | **`403 Forbidden`** (zero SuperAdmin bypass) | Tetap `pending_approval` | **PASS** |
| Reconciliation Exception | `true` / `true` | `true` | **`403 Forbidden`** (zero SuperAdmin bypass) | Tetap `pending_approval` | **PASS** |

---

## 16. ConfirmDialog & Reason Boundary Verification

Diverifikasi secara live pada **seluruh 16/16 tindakan** (`scratch/p215cr_live_e2e_result.json`):
- `emptyDisabled: true` (`""` → disabled)
- `spacesOnlyDisabled: true` (`"          "` 10 spasi → disabled)
- `nineCharsDisabled: true` (`"   123456789   "` 9 char setelah trim → disabled)
- `exactTenEnabled: true` (`"1234567890"` tepat 10 char → enabled)
- `cancelZeroRequests: true` (klik `Batal` → `0` HTTP request)
- `staleResetEmpty: true` (buka ulang dialog → textarea kembali kosong `""`)
- `trimmedBeforeSend: true` (padding spasi depan/belakang ter-trim bersih & karakter Unicode `—`, `éñ` terkirim utuh dan tersimpan identik di DB & `audit_logs`)
- `mutationRequestCount: 1` & `dialogClosed: true` di seluruh 16 tindakan.

---

## 17. Live Laravel HTTP Evidence

- **Arsitektur:** Frontend `http://127.0.0.1:5177` (Vite proxy) → Backend `http://127.0.0.1:18003` (`php artisan serve`), **`pageRouteMocksUsed: 0`**.
- **Seluruh 16 Mutasi:** Mencatat tepat `1` HTTP request masing-masing (`15` `POST` + `1` `DELETE` untuk `DA-17`), seluruhnya menerima HTTP **`200`** dengan pesan sukses kanonik dari Laravel Controller.
- **Catatan Teknis Endpoint `DA-16`:** Route kanonik Laravel adalah `POST /api/v1/reconciliations/{id}/exceptions/{itemId}/reject` (sebagaimana terdefinisi pada `endpoints.ts:231` dan `routes/api.php`), bukan `/items/{itemId}/reject-exception`.
- **Console & Network:** `consoleErrors: []` (`0`). Lima entri `net::ERR_ABORTED` pada `failedRequests` adalah background `GET` refresh yang dibatalkan browser secara normal ketika Playwright segera menavigasi `page.goto()` ke halaman modul berikutnya setelah mutasi sukses; **`0` HTTP 4xx/5xx error** pada alur UI.

---

## 18. Database State Before / After & Reversal Accounting Integrity

### 18.1 Transisi Status Domain (Before → After)

Seluruh **16/16** record berubah persis sesuai aturan bisnis (`scratch/p215cr_seed_meta.json` vs `scratch/p215cr_db_audit_result.json`), nominal tetap utuh, `organization_id = 1` tetap konsisten, dan 4 record `SELF_*` tetap `pending_approval`.

### 18.2 Verifikasi Integritas Akuntansi Reversal (`DA-04`, `DA-07`, `DA-11`)

| Action | Jurnal Asal (After) | Jurnal Reversal (`JournalPostingService`) | Baris | Total Debit / Kredit | Balanced | `fund_ledger_entries` Reversal | Double-Reversal API |
|---|---|---|---:|---:|---|---|---:|
| **`DA-04`** (Allocation `#3`) | `JE-2026-00006` (`reversed`) | `JE-2026-00011` (`posted`, `reversed_entry_id: 6`) | `2` | `3.000.000,00` / `3.000.000,00` | **`true`** | `#7` `ALLOCATION_REVERSED` (`Dr 3.000.000`) | **`422`** |
| **`DA-07`** (Realization `#3`) | `JE-2026-00008` (`reversed`) | `JE-2026-00012` (`posted`, `reversed_entry_id: 8`) | `2` | `750.000,00` / `750.000,00` | **`true`** | `#8` `REALIZATION_REVERSED` (`Cr 750.000`) | **`422`** |
| **`DA-11`** (Return `#2`) | `JE-2026-00009` (`reversed`) | `JE-2026-00013` (`posted`, `reversed_entry_id: 9`) | `2` | `150.000,00` / `150.000,00` | **`true`** | `#9` `RETURN_REVERSED` (`Dr 150.000`) | **`422`** |

---

## 19. Audit Trail Evidence (`39` Audit Log Rows Terverifikasi)

File bukti: `scratch/p215cr_db_audit_result.json` (`audit_logs_count: 39`, `user_id: 7`, `org_id: 1`, timestamp `2026-12-30 02:05:30` s.d. `02:14:07`). Seluruh **16/16** tindakan memiliki record domain audit (`FUND_ALLOCATION_REJECTED`, `FUND_ALLOCATION_REVERSED` + `JOURNAL_REVERSED`, `FUND_REALIZATION_REJECTED`, `FUND_REALIZATION_REVERSED` + `JOURNAL_REVERSED`, `FUND_RETURN_REJECTED`, `FUND_RETURN_REVERSED` + `JOURNAL_REVERSED`, `FUND_COMMITMENT_RELEASED`, `ALLOCATION_POLICY_REJECTED`, `RECONCILIATION_EXCEPTION_REJECTED`, `RECONCILIATION_ITEM_UNMATCHED`, `RECONCILIATION_REOPENED`, `INVOICE_CANCELLED`, `RECEIVABLE_WAIVER_REJECTED`, `payroll.location.deactivated`, `payroll.badge.revoked`, `payroll.device.revoked`) beserta HTTP audit log pendamping yang memuat exact trimmed user reason (termasuk karakter Unicode `—` dan `éñ`). Pada `DA-17` (`RECONCILIATION_ITEM_UNMATCHED` `#124`), `notes` mencatat alasan pengguna asli (`"Match item #2 dilepas: P215CR LIVE #DA17 — pelepasan match item rekonsiliasi"`), bukan fallback generik.

---

## 20. RBAC dan Tenant Isolation

| Skenario Uji Live (`scratch/p215cr_live_e2e_result.json`) | Hasil Aktual | Status |
|---|---|---|
| Auditor UI pada `/funds` (Alokasi Dana) | **`0`** tombol aksi | **PASS** |
| Auditor UI pada `/funds` (Komitmen, Pencairan & LPJ) | **`0`** tombol aksi | **PASS** |
| Auditor UI pada `/reconciliations` (Item tabel) | **`0`** tombol aksi | **PASS** |
| Auditor direct API (`DA-03`, `DA-06`, `DA-10`, `DA-16`) | **`403`** pada keempatnya | **PASS** |
| Cross-Tenant Org B direct API (`DA-03`, `DA-06`, `DA-16`, `X-Organization-ID: 2`) | **`404`** pada ketiganya | **PASS** |
| Non-existent ID `999999` (`POST /fund-allocations/999999/reject`) | **`404`** | **PASS** |
| Self-Approval `SUPER_ADMIN` (`SELF_alloc`, `SELF_real`, `SELF_ret`, `SELF_recon_exc`) | **`403`** pada keempatnya | **PASS** |
| Terminal Double-Reversal (`DA-04`, `DA-07`, `DA-11`) | **`422`** pada ketiganya | **PASS** |

---

## 21. Targeted Vitest (Reproduksi Independen)

- **Command:** `cd frontend; npx vitest run --configLoader native tests/components/p21_5cRStatusContract.spec.ts tests/components/p21_5cSafeguardsSettingsAndKpi.spec.ts tests/components/p12_5ReceivablesAndFunds.spec.ts tests/components/p12_6ReconciliationsAndReports.spec.ts` (`task-2378.log`)
- **Hasil:** **`4/4` files PASS**, **`23/23` tests PASS**, `0` failed, `0` skipped, durasi **`6.01s`**, **`EXIT=0`**.
- **Inspeksi Assertion:** Terverifikasi menggunakan status backend kanonik (`pending_approval`, `active`, `posted`, `approved_exception`, `matched`), menolak legacy non-kanonik (`submitted`, `approved`, `pending_exception`), serta menguji state terminal, unknown, `null`, missing permission, Maker-Checker, double-click, API error, stale-target reset, dan handler-only zero button.

---

## 22. Full Frontend Regression (Reproduksi Independen)

- **Command:** `cd frontend; npm run test -- --run` (`task-2378.log`)
- **Hasil:** **`20/20` files PASS**, **`87/87` tests PASS**, `0` failed, `0` skipped, durasi **`12.91s`**, **`EXIT=0`**.

---

## 23. Typecheck dan Vite Build (Reproduksi Independen)

- **Typecheck (`cd frontend; npm run typecheck`):** **`0` errors**, **`EXIT=0`** (`task-2378.log`).
- **Vite Build (`cd frontend; npm run build`):** **`1982` modules transformed**, durasi **`8.24s`**, **`EXIT=0`** (`task-2378.log`). Tidak mengubah tracked source/test/config files (`git diff --name-only` tetap `84`).

---

## 24. Protected Phase Integrity

Diverifikasi tidak ada perubahan P21.5C-R pada:
- Seluruh PHP Backend (Enums, Controllers, Services, Routes, Migrations `73`).
- `ConfirmDialog.vue`, `fundsApi.ts`, `reconciliationsApi.ts`, `types/funds.ts`, `types/reconciliations.ts`.
- Seluruh 13 renderer laporan & `ForensicDrillDownDrawer.vue` (`P21.5A`/`P21.5B` tests tetap `100%` PASS di Full Frontend Vitest).
- Seluruh item out-of-scope (`F-P215D-04`, `F-P215D-05`, `F-P215C-02/03/04/06`, `OBS-P215B-02/03`, `OBS-D04-01`, `OBS-P210-01`, `P0-08`) tetap tidak disentuh.

---

## 25. Findings, Artifacts & Limitations

- **Findings Baru:** **`0` Critical, `0` Major, `0` Minor blocker.**
- **Keterbatasan Terdokumentasi:**
  1. Verifikasi ini bersifat targeted untuk P21.5C-R pada scratch SQLite terisolasi; full backend SQLite/PostgreSQL regression tidak diulang kembali pada sesi ini (sesuai Section 16; menjadi bagian gerbang evaluasi final P21.5D terpisah).
  2. Seluruh artefak scratch tetap dipertahankan di luar repository sampai ada otorisasi cleanup terpisah:
     - Scratch DB: `C:\Users\user\.gemini\antigravity\brain\d385a1b2-6aaf-4c41-b582-1e9a4e588924\scratch\p215cr_live_e2e_20261230.sqlite`
     - Seeder & Meta: `scratch\seed_p215cr_live_e2e.php`, `scratch\p215cr_seed_meta.json`
     - Live E2E Script & Result: `scratch\verify_p215cr_live_e2e.mjs`, `scratch\p215cr_live_e2e_result.json`
     - DB/Audit Verifier & Result: `scratch\verify_p215cr_db_and_audit.php`, `scratch\p215cr_db_audit_result.json`
     - Server Logs: `scratch\p215cr_laravel_server.log`, `scratch\p215cr_vite_server.log`
     - Screenshots: `scratch\p215cr_01_fund_allocations_buttons.png`, `scratch\p215cr_02_fund_operations_realizations.png`, `scratch\p215cr_03_fund_operations_returns.png`, `scratch\p215cr_04_recon_exception_buttons.png`
     - Task Logs: `.system_generated\tasks\task-2378.log`, `.system_generated\tasks\task-2460.log`

---

## 26. Acceptance Criteria Matrix (`C-R-01` – `C-R-30`)

| ID | Acceptance Criteria | Expected | Actual | Bukti |
|---|---|---|---|---|
| `C-R-01` | Repository integrity sebelum/sesudah audit | PASS | **PASS** | `HEAD cce7a1c...`, `84` tracked modified, `0` delta |
| `C-R-02` | Tidak ada source/test/config edits | PASS | **PASS** | `0` mutasi selama audit |
| `C-R-03` | Database scratch terisolasi terbukti | PASS | **PASS** | `p215cr_live_e2e_20261230.sqlite`, `outside_repo: true`, `is_not_prod: true` |
| `C-R-04` | Fund Allocation canonical status live | PASS | **PASS** | `pending_approval`/`active` (`p215cr_01`) |
| `C-R-05` | Fund Realization canonical status live | PASS | **PASS** | `pending_approval`/`posted` (`p215cr_02`) |
| `C-R-06` | Fund Return canonical status live | PASS | **PASS** | `pending_approval`/`posted` (`p215cr_03`) |
| `C-R-07` | Reconciliation `match_status` canonical live | PASS | **PASS** | `items[].match_status = pending_approval` (`p215cr_04`) |
| `C-R-08` | Tujuh blocker sebelumnya muncul dan dapat diuji | PASS | **PASS** | `7/7` (`DA-03,04,06,07,10,11,16`) PASS live |
| `C-R-09` | Sembilan tindakan sebelumnya lulus tetap lulus | PASS | **PASS** | `9/9` (`DA-01,02,08,12,13,17,18,19,20`) PASS live |
| `C-R-10` | Total 16 tindakan UI live terverifikasi | PASS | **PASS** | **`16/16` LIVE PASS** (`all16LivePassed: true`) |
| `C-R-11` | Empat handler-only tetap tidak memiliki tombol | PASS | **PASS** | `DA-05`, `DA-09`, `DA-14`, `DA-15` → `0` tombol |
| `C-R-12` | Approval buttons sesuai state dan permission | PASS | **PASS** | `4/4` tampil & enabled pada maker != checker |
| `C-R-13` | Maker-Checker tidak mengalami bypass | PASS | **PASS** | UI disabled + API `403` pada `SUPER_ADMIN` self-approval |
| `C-R-14` | ConfirmDialog berfungsi di seluruh 16 tindakan | PASS | **PASS** | `16/16` modal buka, guard, kirim, tutup bersih |
| `C-R-15` | Reason minimal 10 karakter berlaku di UI | PASS | **PASS** | `16/16` 6 boundary + trim + Unicode PASS |
| `C-R-16` | API request benar-benar mencapai Laravel | PASS | **PASS** | `0` `page.route()` mocks, HTTP `200` nyata `127.0.0.1:18003` |
| `C-R-17` | Payload reason tepat | PASS | **PASS** | `16/16` `trimmedBeforeSend: true` |
| `C-R-18` | Domain state berubah sesuai business rule | PASS | **PASS** | `16/16` transisi DB terverifikasi before/after |
| `C-R-19` | Audit trail mencatat actor dan target | PASS | **PASS** | `39` baris `audit_logs` (`user_id: 7`, `org_id: 1`, model/id tepat) |
| `C-R-20` | Audit trail mencatat reason pengguna dengan tepat | PASS | **PASS** | `16/16` exact trimmed reason tersimpan (termasuk `DA-17`) |
| `C-R-21` | Reversal tidak menyebabkan accounting corruption | PASS | **PASS** | `JE-11/12/13` `balanced: true` + `fund_ledger_entries` + double-rev `422` |
| `C-R-22` | Tenant isolation dan permission terjaga | PASS | **PASS** | Auditor `403`/`0` UI btns, Org B `404`, NotFound `404` |
| `C-R-23` | Targeted frontend tests lulus | PASS | **PASS** | `4/4` files, `23/23` tests PASS (`6.01s`) |
| `C-R-24` | Full frontend Vitest lulus | PASS | **PASS** | `20/20` files, `87/87` tests PASS (`12.91s`) |
| `C-R-25` | Typecheck lulus | PASS | **PASS** | `vue-tsc --noEmit` → `0` errors |
| `C-R-26` | P21.5A/P21.5B renderer tetap utuh | PASS | **PASS** | `0` modifikasi, seluruh test P21.5A/B PASS |
| `C-R-27` | Backend/API/enum/schema tidak berubah | PASS | **PASS** | `73` migrations, `0` backend changes |
| `C-R-28` | Tidak ada perubahan akibat audit | PASS | **PASS** | `0` source/test/config edits |
| `C-R-29` | Scratch database terdokumentasi dan dipertahankan | PASS | **PASS** | `p215cr_live_e2e_20261230.sqlite` utuh & terdokumentasi |
| `C-R-30` | Tidak ada commit/push/cleanup | PASS | **PASS** | `0` git ops, `0` cleanup |

---

## 27. Final Verdict

### **VERDICT: `FINAL ACCEPTED`**

Seluruh **30/30 kriteria penerimaan (`C-R-01` – `C-R-30`)** berstatus **`PASS`**, dengan **`16/16` UI Destructive Actions LIVE PASS** terhadap Laravel API nyata (termasuk 7/7 blocker P21.5D sebelumnya), `4/4` handler-only tanpa tombol baru, `4/4` tombol approval & DEC-002 Maker-Checker tanpa bypass SuperAdmin, integritas jurnal reversal seimbang (`balanced: true`), audit trail akurat, RBAC/tenant isolation ketat, dan `0` perubahan kode selama audit.

---

**FINAL HARD STOP:** Laporan diserahkan kepada Product Owner. Tidak ada perbaikan kode, tidak ada cleanup database scratch, dan tidak ada operasi Git yang dilakukan.
