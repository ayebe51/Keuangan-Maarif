# P21.5C-R — TARGETED STATUS CONTRACT REMEDIATION REPORT
## Three Vue Components Only | Strict Scope | Controlled Implementation

- **Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap
- **Repository:** `ayebe51/Keuangan-Maarif`
- **Phase:** `P21.5C-R` — Targeted Status Contract Remediation
- **Mode:** `CONTROLLED IMPLEMENTATION — STRICT ALLOWLIST SCOPE`
- **Authority:** Product Owner Authorization
- **Implementation Date:** 30 Desember 2026
- **Baseline HEAD:** `main @ cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (`73` migrations; uncommitted `P21.1`–`P21.5D` & `P15.7-OH`)
- **Final Implementation Status:** **`IMPLEMENTATION COMPLETE — READY FOR INDEPENDENT VERIFICATION`**

---

## 1. Executive Summary

Remediasi bedah **P21.5C-R** telah diselesaikan secara ketat dalam batas allowlist untuk menutup tiga blocker kontrak status yang teridentifikasi pada Live Laravel E2E P21.5D (`F-P215D-01`, `F-P215D-02`, `F-P215D-03`):

1. **`FundAllocationsPanel.vue` (`F-P215D-01`):** Diselaraskan dari string non-kanonik `'submitted'`/`'approved'` ke enum backend [`FundAllocationStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/FundAllocationStatus.php) (`'pending_approval'` untuk `Setujui`/`Tolak` & peringatan Maker-Checker; `'active'` untuk `Reverse` dan `statusTone()`).
2. **`FundOperationsPanel.vue` (`F-P215D-02`):** Diselaraskan dari string non-kanonik `'submitted'`/`'approved'` ke enum backend [`FundRealizationStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/FundRealizationStatus.php) dan [`FundReturnStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/FundReturnStatus.php) (`'pending_approval'` untuk `Setujui`/`Tolak` & peringatan Maker-Checker; `'posted'` untuk `Reverse`, `approvedRealizations`, dan `statusTone()`; serta `'active'` secara eksklusif pada `approvedAllocations`).
3. **`ReconciliationsView.vue` (`F-P215D-03`):** Diselaraskan dari string non-kanonik `'pending_exception'` ke enum backend [`ReconciliationMatchStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Reconciliation/Enums/ReconciliationMatchStatus.php) (`'pending_approval'` pada `asItem(row).match_status` untuk tombol exception `Setujui`/`Tolak` serta pembersihan `'pending_exception'` dari `statusTone()`).

Seluruh fixture status non-kanonik pada 2 file test existing (`p12_5ReceivablesAndFunds.spec.ts`, `p21_5cSafeguardsSettingsAndKpi.spec.ts`) telah diselaraskan dan 1 suite kontrak status baru (`p21_5cRStatusContract.spec.ts`) telah ditambahkan. Hasil verifikasi lokal frontend:
- **Targeted Vitest (4 suites):** **`4/4` files PASS, `23/23` tests PASS** (`8.89s`, `EXIT=0`).
- **Full Frontend Vitest (20 suites):** **`20/20` files PASS, `87/87` tests PASS** (`31.75s`, `EXIT=0`).
- **Vue Typecheck (`vue-tsc --noEmit`):** **`0` errors** (`EXIT=0`).
- **Vite Production Build:** **`PASS` (`1982` modules, `17.20s`, `EXIT=0`)**.

*Catatan Batas Klaim:* Laporan ini **tidak** mengklaim Live Laravel E2E PASS; verifikasi live Laravel E2E terhadap 16 aksi destruktif menjadi tugas auditor independen pada tahap berikutnya.

---

## 2. Baseline dan Git Status

| Parameter | Kondisi Pre-Flight | Kondisi Post-Implementation | Delta |
|---|---|---|---|
| Branch aktif | `main` | `main` | `0` |
| `HEAD` commit | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | `0` (zero commit/push) |
| Migration count | `73` | `73` | `0` |
| Tracked modified files (`git diff --name-only`) | `84` | `84` *(keempat file tracked yang diubah sudah berstatus modified di atas HEAD)* | `0` file di luar allowlist |
| File baru ditambahkan | — | `2` (`frontend/tests/components/p21_5cRStatusContract.spec.ts` + dokumen ini) | Sesuai Allowlist Section 2.2 & 2.3 |
| File backend / DB / schema diubah | `0` | `0` | `0` |
| Pekerjaan uncommitted `P21.1`–`P21.5D` & `P15.7-OH` | Utuh | Utuh | Tidak tertimpa |

---

## 3. Root Cause `F-P215D-01` (`FundAllocationsPanel.vue`)

- **Backend Truth:** `FundAllocationService::submit()` menetapkan `status = 'pending_approval'`, sedangkan `FundAllocationService::approveAndPost()` menetapkan `status = 'active'` (sesuai `FundAllocationStatus::PENDING_APPROVAL` dan `FundAllocationStatus::ACTIVE`).
- **Defect Frontend:** `FundAllocationsPanel.vue` sebelumnya membandingkan `asAlloc(row).status === 'submitted'` (peringatan Maker-Checker, tombol `Setujui`, tombol `Tolak`) dan `asAlloc(row).status === 'approved'` (tombol `Reverse`), serta memetakan `'submitted'`/`'approved'` di `statusTone()`.
- **Dampak Sebelum Perbaikan:** Terhadap Laravel API nyata, tombol `Setujui`, `Tolak` (Action `#3`), dan `Reverse` (Action `#4`) tidak pernah dirender (`renderedButtonCount: 0`). Fixture Vitest lama ikut menyamarkan bug karena memakai status sintetis `'submitted'`/`'approved'`.

---

## 4. Root Cause `F-P215D-02` (`FundOperationsPanel.vue`)

- **Backend Truth:** `FundRealizationService::submit()` dan `FundReturnService::submit()` menetapkan `status = 'pending_approval'`, sedangkan `approveAndPost()` pada keduanya menetapkan `status = 'posted'` (sesuai `FundRealizationStatus` dan `FundReturnStatus`). Selain itu, `FundRealizationService` & `FundReturnService` mengharuskan sumber alokasi berstatus `'active'` dan sumber realisasi untuk pengembalian berstatus `'posted'`.
- **Defect Frontend:** `FundOperationsPanel.vue` sebelumnya membandingkan `status === 'submitted'` dan `status === 'approved'` pada tab Realisasi (`Setujui`, `Tolak`, `Reverse`, peringatan Maker-Checker) maupun tab Pengembalian (`Setujui`, `Tolak`, `Reverse`), serta pada computed dropdown `approvedRealizations` (`r.status === 'approved'`), `approvedAllocations` (`'approved' || 'active'`), dan `statusTone()`.
- **Dampak Sebelum Perbaikan:** Terhadap Laravel API nyata, tombol `Tolak` Realisasi (`#6`), `Reverse` Realisasi (`#7`), `Tolak` Pengembalian (`#10`), `Reverse` Pengembalian (`#11`), tombol `Setujui` keduanya, serta opsi dropdown `Realisasi Asal` pada form Pengembalian tidak pernah tampil.

---

## 5. Root Cause `F-P215D-03` (`ReconciliationsView.vue`)

- **Backend Truth:** `ReconciliationExceptionService::addException()` menetapkan `match_status = ReconciliationMatchStatus::PENDING_APPROVAL->value` (`'pending_approval'`), sementara `approveException()` dan `rejectException()` keduanya memvalidasi `$item->match_status === 'pending_approval'` (lines `280` & `414`). Nilai `'pending_exception'` tidak pernah ada pada `ReconciliationMatchStatus.php`.
- **Defect Frontend:** `ReconciliationsView.vue` membandingkan `asItem(row).match_status === 'pending_exception'` pada tombol `Setujui` dan `Tolak` tabel item rekonsiliasi serta mencantumkan `case 'pending_exception':` pada `statusTone()`.
- **Dampak Sebelum Perbaikan:** Terhadap Laravel API nyata, tombol `Setujui` dan `Tolak` Exception (`#16`) tidak pernah dirender (`renderedButtonCount: 0`).

---

## 6. Backend Enum dan Response Contract Evidence

Verifikasi langsung terhadap source backend (tanpa mengubah satu baris pun):

| Domain | PHP Enum & Nilai Lengkap | Field JSON Aktual | Controller & Service Terverifikasi |
|---|---|---|---|
| **Fund Allocation** | [`FundAllocationStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/FundAllocationStatus.php): `draft`, `pending_approval`, `active`, `completed`, `cancelled`, `rejected`, `reversed` | `status` (`GET /api/v1/fund-allocations`) | `FundAllocationController` (`fund.allocate`, `fund.approve`/`journal.approve`, `fund.reverse`/`journal.reverse`), `FundAllocationService` (`approveAndPost`: `pending_approval` → `active`; `reject`: `pending_approval` → `rejected`; `reverse`: `active` → `reversed`; `cancel`: `draft`/`rejected` → `cancelled`) |
| **Fund Realization** | [`FundRealizationStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/FundRealizationStatus.php): `draft`, `pending_approval`, `posted`, `reversed`, `rejected`, `cancelled` | `status` (`GET /api/v1/fund-realizations`) | `FundRealizationController` (`fund.realize`, `fund.approve`/`journal.approve`, `fund.reverse`/`journal.reverse`), `FundRealizationService` (`approveAndPost`: `pending_approval` → `posted`; `reject`: `pending_approval` → `rejected`; `reverse`: `posted` → `reversed`) |
| **Fund Return** | [`FundReturnStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/FundReturnStatus.php): `draft`, `pending_approval`, `posted`, `reversed`, `rejected`, `cancelled` | `status` (`GET /api/v1/fund-returns`) | `FundReturnController` (`fund.return`, `fund.approve`/`journal.approve`, `fund.reverse`/`journal.reverse`), `FundReturnService` (`approveAndPost`: `pending_approval` → `posted`; `reject`: `pending_approval` → `rejected`; `reverse`: `posted` → `reversed`) |
| **Fund Commitment** | [`FundCommitmentStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/FundCommitmentStatus.php): `draft`, `active`, `partially_realized`, `realized`, `released`, `cancelled` | `status` (`GET /api/v1/fund-commitments`) | Sudah kanonik (`draft` → `Setujui`, `active` → `Lepaskan`; `cancel` tetap handler-only) |
| **Reconciliation Item** | [`ReconciliationMatchStatus.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Reconciliation/Enums/ReconciliationMatchStatus.php): `suggested`, `matched`, `pending_approval`, `approved_exception`, `rejected`, `unmatched` | `items[].match_status` (`GET /api/v1/reconciliations/{id}`) | `ReconciliationController` (`reconciliation.approve_exception`, `reconciliation.execute`), `ReconciliationExceptionService` (`approveException`: `pending_approval` → `approved_exception`; `rejectException`: `pending_approval` → `rejected`; `postAdjustment`: `approved_exception`) |

---

## 7. Perubahan `FundAllocationsPanel.vue`

File: [`frontend/src/components/funds/FundAllocationsPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/funds/FundAllocationsPanel.vue) (`+6/-6` baris delta P21.5C-R):

1. `statusTone(status)` (baris `151-164`): menghapus `'approved'` dan `'submitted'`; memetakan `'active'`/`'completed'` → `'good'`, `'pending_approval'` → `'warn'`, `'rejected'`/`'cancelled'` → `'bad'`, lainnya (`'draft'`, `'reversed'`, unknown/null) → `'neutral'`.
2. Peringatan Maker-Checker (baris `296`): `asAlloc(row).status === 'pending_approval'`.
3. Tombol `Setujui` (baris `317`): `v-if="canApprove && asAlloc(row).status === 'pending_approval'"` (tetap mempertahankan `:disabled="!canApproveRecord('fund.approve', asAlloc(row).created_by).allowed"`).
4. Tombol `Tolak` (baris `328`): `v-if="canApprove && asAlloc(row).status === 'pending_approval'"` (memicu `ConfirmDialog` dengan alasan `>= 10` karakter).
5. Tombol `Reverse` (baris `336`): `v-if="canReverse && asAlloc(row).status === 'active'"` (memicu `ConfirmDialog` dengan alasan `>= 10` karakter).
6. **Dipertahankan utuh:** `cancel` tetap handler-only tanpa tombol UI baru; `Ajukan` tetap pada `draft`; `ConfirmDialog` dan payload `{ reason }` tidak diubah.

---

## 8. Perubahan `FundOperationsPanel.vue`

File: [`frontend/src/components/funds/FundOperationsPanel.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/funds/FundOperationsPanel.vue) (`+13/-11` baris delta P21.5C-R):

1. Computed `approvedAllocations` (baris `204-206`): menyaring ketat `a.status === 'active'` (menghapus fallback non-kanonik `'approved'`).
2. Computed `approvedRealizations` (baris `207-209`): menyaring ketat `r.status === 'posted'` (sebelumnya `'approved'`).
3. `statusTone(status)` (baris `232-248`): mengganti `'approved'` → `'posted'`, `'partially_realized'`, `'realized'` (bersama `'active'` → `'good'`); mengganti `'submitted'` → `'pending_approval'` (bersama `'draft'` → `'warn'`).
4. Tab Realisasi:
   - Peringatan Maker-Checker (baris `513`): `asReal(row).status === 'pending_approval'`.
   - Tombol `Setujui` (baris `531`): `v-if="canApprove && asReal(row).status === 'pending_approval'"`.
   - Tombol `Tolak` (baris `540`): `v-if="canApprove && asReal(row).status === 'pending_approval'"`.
   - Tombol `Reverse` (baris `550`): `v-if="canReverse && asReal(row).status === 'posted'"`.
5. Tab Pengembalian (Returns):
   - Tombol `Setujui` (baris `637`): `v-if="canApprove && asRet(row).status === 'pending_approval'"`.
   - Tombol `Tolak` (baris `646`): `v-if="canApprove && asRet(row).status === 'pending_approval'"`.
   - Tombol `Reverse` (baris `656`): `v-if="canReverse && asRet(row).status === 'posted'"`.
6. **Dipertahankan utuh:** Tab Komitmen (`draft` → `Setujui`, `active` → `Lepaskan`), `cancel` komitmen tetap handler-only tanpa tombol baru, `ConfirmDialog` dan payload `{ reason }` tidak diubah.

---

## 9. Perubahan `ReconciliationsView.vue`

File: [`frontend/src/views/reconciliations/ReconciliationsView.vue`](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/reconciliations/ReconciliationsView.vue) (`+2/-3` baris delta P21.5C-R):

1. `statusTone(status)` (baris `233-247`): menghapus `case 'pending_exception':` yang tidak ada di enum backend (tetap mempertahankan `case 'pending_approval':` dan `case 'in_progress':` → `'warn'`).
2. Tabel Item Rekonsiliasi:
   - Tombol `Setujui` exception (baris `803`): `v-if="canApprove && asItem(row).match_status === 'pending_approval'"` (tetap mempertahankan `:disabled="!canApproveRecord('reconciliation.approve_exception', asItem(row).created_by).allowed"`).
   - Tombol `Tolak` exception (baris `812`): `v-if="canApprove && asItem(row).match_status === 'pending_approval'"` (memicu `ConfirmDialog` dengan alasan `>= 10` karakter).
3. **Dipertahankan utuh:** `Post Adjustment` (`approved_exception`), `Unmatch` (`matched`), `Reopen` sesi (`completed`), `Submit Approval` (`draft`/`in_progress`), `Setujui & Finalisasi` sesi (`pending_approval`), serta handler-only `reject`/`cancel` sesi tanpa tombol baru.

---

## 10. Test Fixture Changes

| File Test | Perubahan | Alasan |
|---|---|---|
| [`frontend/tests/components/p12_5ReceivablesAndFunds.spec.ts`](file:///d:/apss-source/Keuangan%20maarif/frontend/tests/components/p12_5ReceivablesAndFunds.spec.ts#L380-L382) (`+1/-1`) | Baris `381`: `status: 'submitted'` → `status: 'pending_approval'` pada fixture `FundAllocationsPanel` | Menyelaraskan fixture Maker-Checker dengan `FundAllocationStatus::PENDING_APPROVAL` tanpa melemahkan assertion |
| [`frontend/tests/components/p21_5cSafeguardsSettingsAndKpi.spec.ts`](file:///d:/apss-source/Keuangan%20maarif/frontend/tests/components/p21_5cSafeguardsSettingsAndKpi.spec.ts) (`+6/-6`) | Module 2: `'submitted'`→`'pending_approval'`, `'approved'`→`'active'`; Module 3: Realization `'approved'`→`'posted'`, `'submitted'`→`'pending_approval'`, Return `'approved'`→`'posted'`; Module 5: `'pending_exception'`→`'pending_approval'` | Menghilangkan 6 status sintetis non-kanonik agar seluruh assertion ConfirmDialog P21.5C menguji kontrak backend nyata |
| [`frontend/tests/components/p21_5cRStatusContract.spec.ts`](file:///d:/apss-source/Keuangan%20maarif/frontend/tests/components/p21_5cRStatusContract.spec.ts) *(Baru, 4 tests komprehensif)* | Suite khusus kontrak status kanonik Workstream A, B, C + seluruh skenario negatif Section 10.1–10.4 (terminal, legacy non-kanonik, unknown, `null`, missing permission, double-click, API error, stale-target reset, session-vs-item isolation, handler-only zero button) | Membuktikan setiap kondisi rendering dan non-fallback alias secara terisolasi |
| `frontend/tests/components/p12_6ReconciliationsAndReports.spec.ts` | Tidak diubah (`0` delta) | Sudah menggunakan status sesi kanonik `'pending_approval'` & `'completed'` dan lulus penuh |

---

## 11. Targeted Test Results & Full Frontend Vitest

**Log Referensi:** `task-2359.log`

| Suite | Command Aktual | Exit Code | Test Files | Tests | Failed | Skipped | Durasi | Status |
|---|---|---:|---:|---:|---:|---:|---:|---|
| **Targeted Vitest (4 Suites)** | `cd frontend; npx vitest run --configLoader native tests/components/p21_5cRStatusContract.spec.ts tests/components/p21_5cSafeguardsSettingsAndKpi.spec.ts tests/components/p12_5ReceivablesAndFunds.spec.ts tests/components/p12_6ReconciliationsAndReports.spec.ts` | **`0`** | `4/4` | **`23/23`** | `0` | `0` | `8.89s` | **PASS** |
| **Full Frontend Vitest** | `cd frontend; npm run test -- --run` | **`0`** | `20/20` | **`87/87`** | `0` | `0` | `31.75s` | **PASS** |

*Perbandingan Sebelum vs Sesudah:* Baseline P21.5D sebelumnya `19/19` files (`83/83` tests); setelah P21.5C-R meningkat menjadi **`20/20` files (`87/87` tests PASS)** dengan `0` failure dan `0` skipped.

---

## 12. Typecheck dan Vite Build

**Log Referensi:** `task-2359.log`

| Check | Command Aktual | Exit Code | Output Aktual | Durasi | Status |
|---|---|---:|---|---:|---|
| **Vue Typecheck** | `cd frontend; npm run typecheck` (`vue-tsc --noEmit`) | **`0`** | `0` errors | — | **PASS** |
| **Vite Production Build** | `cd frontend; npm run build` | **`0`** | `1982` modules transformed (`dist/assets/index-LVEhni-C.js` 1,428.14 kB / gzip 388.75 kB) | `17.20s` | **PASS** |

Verifikasi scan string non-kanonik pasca-remediasi (`task-2359.log`):
- `LEGACY_MATCHES_FUNDS` (`'submitted'|'approved'` pada `FundAllocationsPanel.vue` & `FundOperationsPanel.vue`): **`0`**
- `LEGACY_MATCHES_RECON` (`'pending_exception'` pada `ReconciliationsView.vue`): **`0`**

---

## 13. ConfirmDialog / Reason Regression Verification

Diverifikasi melalui `p21_5cSafeguardsSettingsAndKpi.spec.ts` (`9/9 PASS`) dan `p21_5cRStatusContract.spec.ts` (`4/4 PASS`):
- `ConfirmDialog.vue` tidak diubah (`0` delta).
- Validasi `trim(reason).length >= 10` tetap aktif pada seluruh aksi destruktif di ketiga komponen (`disabled` saat kosong atau `9` karakter setelah trim).
- Klik `Batal` menutup dialog tanpa request dan me-reset target & textarea (mencegah stale target).
- Double-click saat `loading` hanya memicu tepat `1` HTTP request.
- Kegagalan API mempertahankan dialog terbuka dengan pesan error di `[role="alert"]`.
- Payload `{ reason }` untuk setiap endpoint tetap identik tanpa perubahan.

---

## 14. API Contract Mapping

| Module | Backend Enum | Actual Response Field | Actual Value | Frontend Condition | Expected Action | Result |
|---|---|---|---|---|---|---|
| `FundAllocationsPanel` | `FundAllocationStatus::PENDING_APPROVAL` | `status` | `'pending_approval'` | `canApprove && asAlloc(row).status === 'pending_approval'` | `Setujui` (DEC-002 disabled jika maker=actor) & `Tolak` (`ConfirmDialog` → `{ reason }`) | **PASS** |
| `FundAllocationsPanel` | `FundAllocationStatus::ACTIVE` | `status` | `'active'` | `canReverse && asAlloc(row).status === 'active'` | `Reverse` (`ConfirmDialog` → `{ reason }`) | **PASS** |
| `FundAllocationsPanel` | `FundAllocationStatus::DRAFT` | `status` | `'draft'` | `canAllocate && asAlloc(row).status === 'draft'` | `Ajukan` (cancel tetap handler-only, `0` tombol baru) | **PASS** |
| `FundOperationsPanel` (Realizations) | `FundRealizationStatus::PENDING_APPROVAL` | `status` | `'pending_approval'` | `canApprove && asReal(row).status === 'pending_approval'` | `Setujui` & `Tolak` (`ConfirmDialog` → `{ reason }`) | **PASS** |
| `FundOperationsPanel` (Realizations) | `FundRealizationStatus::POSTED` | `status` | `'posted'` | `canReverse && asReal(row).status === 'posted'` | `Reverse` (`ConfirmDialog` → `{ reason }`) + dropdown `approvedRealizations` | **PASS** |
| `FundOperationsPanel` (Commitments) | `FundCommitmentStatus::ACTIVE` | `status` | `'active'` | `canAllocate && asCommit(row).status === 'active'` | `Lepaskan` (`ConfirmDialog` → `{ reason }`; cancel tetap handler-only) | **PASS** |
| `FundOperationsPanel` (Returns) | `FundReturnStatus::PENDING_APPROVAL` | `status` | `'pending_approval'` | `canApprove && asRet(row).status === 'pending_approval'` | `Setujui` & `Tolak` (`ConfirmDialog` → `{ reason }`) | **PASS** |
| `FundOperationsPanel` (Returns) | `FundReturnStatus::POSTED` | `status` | `'posted'` | `canReverse && asRet(row).status === 'posted'` | `Reverse` (`ConfirmDialog` → `{ reason }`) | **PASS** |
| `ReconciliationsView` (Items) | `ReconciliationMatchStatus::PENDING_APPROVAL` | `items[].match_status` | `'pending_approval'` | `canApprove && asItem(row).match_status === 'pending_approval'` | `Setujui` & `Tolak` Exception (`ConfirmDialog` → `{ reason }`) | **PASS** |
| `ReconciliationsView` (Items) | `ReconciliationMatchStatus::APPROVED_EXCEPTION` | `items[].match_status` | `'approved_exception'` | `canApprove && asItem(row).match_status === 'approved_exception'` | `Post Adjustment` | **PASS** |
| `ReconciliationsView` (Items) | `ReconciliationMatchStatus::MATCHED` | `items[].match_status` | `'matched'` | `canExecute && asItem(row).match_status === 'matched'` | `Unmatch` (`ConfirmDialog` → `query.reason`) | **PASS** |

---

## 15. File Changes (Strict Allowlist Inventory)

1. `frontend/src/components/funds/FundAllocationsPanel.vue` (Modified — allowlisted component #1)
2. `frontend/src/components/funds/FundOperationsPanel.vue` (Modified — allowlisted component #2)
3. `frontend/src/views/reconciliations/ReconciliationsView.vue` (Modified — allowlisted component #3)
4. `frontend/tests/components/p12_5ReceivablesAndFunds.spec.ts` (Modified — 1 canonical status fixture alignment)
5. `frontend/tests/components/p21_5cSafeguardsSettingsAndKpi.spec.ts` (Modified — 6 canonical status fixture alignments)
6. `frontend/tests/components/p21_5cRStatusContract.spec.ts` (Created — dedicated P21.5C-R status contract suite)
7. `docs/phase_21/P21_5C_R_IMPLEMENTATION_REPORT.md` (Created — implementation report deliverable)

---

## 16. Out-of-Scope Confirmation

Dikonfirmasi **ZERO** perubahan pada:
- Seluruh backend PHP (enum, controller, domain service, repository, route, middleware, policy, validation, `AuditService`, migration, test backend).
- Seluruh API service frontend (`fundsApi.ts`, `reconciliationsApi.ts`, `api.ts`), TypeScript interface (`types/*`), `ConfirmDialog.vue`, store, router, dan permission helper.
- Seluruh renderer & file terlindungi `P21.5A` / `P21.5B` (`ReportsView.vue`, `ForensicDrillDownDrawer.vue`, 13 report renderer, `DashboardView.vue`), Accounting Core, dan laporan acceptance fase sebelumnya (`P21.5A`/`P21.5B`/`P21.5C`/`P21.5D`).
- Database produksi (`maarif_keuangan`), database test (`maarif_keuangan_test`), maupun scratch DB (`maarif_p215d_20261229`).
- Riwayat Git (`0` commit, `0` push, `0` reset/stash/clean/checkout).

---

## 17. Acceptance Matrix (`P215CR-01` – `P215CR-24`)

| ID | Acceptance Criteria | Expected | Actual | Bukti |
|---|---|---|---|---|
| `P215CR-01` | Hanya tiga komponen Vue target yang diubah | PASS | **PASS** | Section 15 (`git status`) |
| `P215CR-02` | Hanya test yang relevan yang diubah/dibuat | PASS | **PASS** | 2 fixture aligned + `p21_5cRStatusContract.spec.ts` |
| `P215CR-03` | FundAllocation menggunakan status backend canonical | PASS | **PASS** | `pending_approval`/`active`, `0` legacy match |
| `P215CR-04` | Approve/reject allocation muncul sesuai state dan permission | PASS | **PASS** | `p21_5cRStatusContract` + `p21_5c` PASS |
| `P215CR-05` | Reverse allocation muncul sesuai state dan permission | PASS | **PASS** | `p21_5cRStatusContract` + `p21_5c` PASS |
| `P215CR-06` | FundRealization menggunakan status backend canonical | PASS | **PASS** | `pending_approval`/`posted`, `0` legacy match |
| `P215CR-07` | Reject/reverse realization muncul sesuai state dan permission | PASS | **PASS** | `p21_5cRStatusContract` + `p21_5c` PASS |
| `P215CR-08` | FundReturn menggunakan status backend canonical | PASS | **PASS** | `pending_approval`/`posted`, `0` legacy match |
| `P215CR-09` | Reject/reverse return muncul sesuai state dan permission | PASS | **PASS** | `p21_5cRStatusContract` + `p21_5c` PASS |
| `P215CR-10` | Reconciliation exception menggunakan `match_status` canonical | PASS | **PASS** | `items[].match_status === 'pending_approval'`, `0` `pending_exception` |
| `P215CR-11` | Approve/reject exception muncul sesuai state dan permission | PASS | **PASS** | `p21_5cRStatusContract` + `p21_5c` PASS |
| `P215CR-12` | State terminal dan unknown aman | PASS | **PASS** | `rejected`/`reversed`/`cancelled`/legacy/unknown/`null` → `0` tombol |
| `P215CR-13` | ConfirmDialog tetap berjalan | PASS | **PASS** | `ConfirmDialog.vue` utuh, tested di `p21_5c` & `p21_5cR` |
| `P215CR-14` | Reason minimal 10 karakter tetap berlaku di UI | PASS | **PASS** | `< 10` trimmed disabled, `>= 10` enabled |
| `P215CR-15` | Payload API tidak berubah | PASS | **PASS** | `{ reason }` diverifikasi di semua `expect(postSpy)` |
| `P215CR-16` | Handler-only cancellation tetap dipertahankan tanpa tombol baru | PASS | **PASS** | `draft` allocation hanya `Ajukan`; `draft` commitment hanya `Setujui` |
| `P215CR-17` | Permission dan business rule tidak berubah | PASS | **PASS** | `fund.approve`, `fund.reverse`, `reconciliation.approve_exception` + DEC-002 utuh |
| `P215CR-18` | Test targeted lulus | PASS | **PASS** | `4/4` files, `23/23` tests PASS (`8.89s`) |
| `P215CR-19` | Typecheck lulus | PASS | **PASS** | `vue-tsc --noEmit` → `0` errors |
| `P215CR-20` | Vite build lulus | PASS | **PASS** | `1982` modules built (`17.20s`) |
| `P215CR-21` | Tidak ada backend/API/schema/migration changes | PASS | **PASS** | `73` migrations, `0` backend/API file diubah |
| `P215CR-22` | Tidak ada regresi modul terkait | PASS | **PASS** | Full Vitest `20/20` files, `87/87` tests PASS |
| `P215CR-23` | Tidak ada perubahan di luar allowlist | PASS | **PASS** | Section 15 & `git status` |
| `P215CR-24` | Tidak ada commit/push | PASS | **PASS** | `HEAD` tetap `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` |

---

## 18. Known Limitations

1. **Belum Live Laravel E2E:** Sesuai tata kelola P21.5C-R (Section 13 & 16), pengujian pada sesi ini terbatas pada Vitest component tests dengan kontrak enum backend aktual, Typecheck, dan Vite Build. Pengujian Live Laravel API + Playwright Chromium terhadap 7 aksi yang sebelumnya gagal (`#3, #4, #6, #7, #10, #11, #16`) belum dijalankan pada fase implementasi ini.
2. **Observasi Adjacent di Luar Scope:** `F-P215D-04` (casing enum form create `AllocationPoliciesPanel`/`ReconciliationsView`) dan `F-P215D-05` (hardcoded `maarif_keuangan_test` pada 21+1 file test PostgreSQL) tetap berada di luar allowlist P21.5C-R dan tidak disentuh.

---

## 19. Recommendation for Independent Verification

1. Lakukan **Independent Targeted Live Laravel E2E Verification** (tanpa `page.route()` mock) untuk membuktikan **16/16 tombol aksi destruktif UI** — khususnya 7 aksi yang sebelumnya gagal (`#3, #4, #6, #7, #10, #11, #16`) — kini ter-render dari status backend nyata (`pending_approval`, `active`, `posted`), membuka `ConfirmDialog`, menegakkan alasan `>= 10` karakter setelah trim, menerima HTTP `200`, mengubah state DB, dan mencatat exact user reason pada `audit_logs`.
2. Setelah auditor independen mengonfirmasi **16/16 LIVE PASS**, gerbang penerimaan akhir **P21.5D** dapat dievaluasi ulang menuju `FINAL ACCEPTED`.

---

**FINAL STATUS:** **`IMPLEMENTATION COMPLETE — READY FOR INDEPENDENT VERIFICATION`**
