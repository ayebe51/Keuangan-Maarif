# P21.5C — IMPLEMENTATION REPORT
## Destructive Action Safeguards, Settings Status Normalization, KPI Deduplication & Report Catalog Copy

- **Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap
- **Repository:** `ayebe51/Keuangan-Maarif`
- **Phase:** `P21.5C` (Controlled Implementation — Strict Scope)
- **Date:** 29 Desember 2026
- **Branch / HEAD:** `main` @ `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` (`73` migrations; preserved uncommitted `P21.1`–`P21.5B` & `P15.7-OH`)
- **Author Role:** Senior Full-Stack Engineer
- **Gate Verdict:** **`IMPLEMENTATION COMPLETE — READY FOR INDEPENDENT VERIFICATION`**

---

## 1. Executive Summary

Subfase **P21.5C** telah diselesaikan secara terkendali sesuai otorisasi Product Owner (`DEC-P215-01` & `DEC-P215-04`) untuk menutup seluruh sisa temuan **`P0-07`** dan observasi copy **`OBS-P215B-01`** tanpa menyentuh Accounting Core, 13 renderer laporan `P21.5A`/`P21.5B`, skema/migration database, maupun `OBS-P215B-02` & `OBS-P215B-03`.

**Ringkasan Pencapaian P21.5C:**
1. **Workstream A — Destructive Action Safeguards (6 Modul + `ConfirmDialog`):** Seluruh tindakan destruktif pada 6 modul operasional (`ReceivableInvoicesPanel`, `FundAllocationsPanel`, `FundOperationsPanel`, `AllocationPoliciesPanel`, `ReconciliationsView`, `PayrollPwaAdminPanel`) kini terlindungi oleh `ConfirmDialog` terstandar dengan input alasan wajib minimal **10 karakter setelah trim**, penghitung karakter langsung, disable tombol konfirmasi selama belum valid, proteksi double-submission, penghapusan 100% `window.prompt()` dan *hardcoded reason*, serta penambahan validasi alasan + pencatatan audit trail pada backend `POST /api/v1/payroll/locations/{locationId}/deactivate` (0 migration, 0 perubahan skema).
2. **Workstream B — Settings Status Normalization (`'open'` kanonik):** `ProfileSettingsPanel.vue` dan `SystemPreferencesPanel.vue` diperbarui agar membandingkan status periode fiskal terhadap kontrak kanonik backend `FiscalPeriod::STATUS_OPEN` (`'open'`, `'soft_close'`, `'closed'`, `'locked'`) dengan pemetaan tone & label yang akurat (dan tidak lagi keliru menampilkan `'OPEN'` saat `activePeriod` bernilai `null`).
3. **Workstream C — `FundMasterPanel.vue` KPI Deduplication:** Blok duplikat 3 kartu KPI identik di dalam kartu kedua (*Daftar Master Dana (Funds)*, baris 331–356 sebelum edit) dihapus; 3 kartu KPI kanonik dipertahankan tepat satu kali pada kartu pertama (*Posisi Saldo Dana & Tie-Out GL (21xx)*) tanpa mengubah rumus, sumber data, maupun definisi akuntansi.
4. **Workstream D — Report Catalog Copy (`OBS-P215B-01`):** Copy lama `"12 laporan resmi"` / `"12 Laporan"` diperbarui menjadi `"13 laporan resmi"` / `"13 Laporan"` pada `frontend/src/router/navigation.ts:115` serta deskripsi role `KETUA` (`admin.ts:59`) dan `REPORT_VIEWER` (`admin.ts:114`). Katalog resmi tetap tepat **13 laporan** tanpa memasukkan `tuition-matrix`.
5. **Hasil Pengujian Terverifikasi:**
   - **Frontend Vitest:** **`19/19` files PASS, `83/83` tests PASS** (`0` failed, `0` skipped, `16.13s`).
   - **Vue Typecheck (`vue-tsc --noEmit`):** **`0` errors (`PASS`)**.
   - **Vite Production Build:** **`PASS`** (`1982` modules transformed, `9.51s`).
   - **Backend Targeted PHPUnit (`P193` + `P198`):** **`6/6` tests PASS** (`63` assertions, `5.33s`) + **Laravel Pint PSR-12: `PASS`**.
   - **Playwright Chromium Smoke Test:** Seluruh 6 modul destruktif (8 alur aksi), Settings status `open`, deduplikasi 3 KPI `FundMasterPanel`, dan copy Command Palette `13 laporan resmi` lulus dengan **`0` console errors** dan **`0` failed requests**.

---

## 2. Baseline Repository dan Git Status

Verifikasi pre-flight dilakukan langsung sebelum perubahan:

| Parameter | Nilai Aktual Sebelum P21.5C | Status |
|---|---|---|
| Branch aktif | `main` | Verified |
| `HEAD` commit | `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36` | Verified |
| Jumlah migration (`backend/database/migrations/*.php`) | `73` file | Verified |
| Perubahan uncommitted existing (`P21.1`–`P21.5B` & `P15.7-OH`) | `68` modified tracked files + untracked deliverables (`docs/phase_21/`, `renderers/`, dll.) | Preserved 100% |
| Production DB `maarif_keuangan` | `0` akses, `0` modifikasi | Enforced |
| Test PostgreSQL DB `maarif_keuangan_test` | `0` akses, `0` modifikasi | Enforced |

---

## 3. Scope dan Daftar Enam Modul Destruktif

Berdasarkan `docs/phase_21/P21_5_PLANNING_AND_IMPACT_ANALYSIS.md` (Section F.3) dan inspeksi menyeluruh terhadap source code aktual, berikut 6 modul yang masuk ruang lingkup Workstream A:

1. **Piutang Madrasah — Faktur & Waiver** (`frontend/src/components/receivables/ReceivableInvoicesPanel.vue`)
2. **Alokasi Dana GL 21xx** (`frontend/src/components/funds/FundAllocationsPanel.vue`)
3. **Operasional Dana — Realisasi, Komitmen & Pengembalian LPJ** (`frontend/src/components/funds/FundOperationsPanel.vue`)
4. **Kebijakan & Tarif Alokasi** (`frontend/src/components/funds/AllocationPoliciesPanel.vue`)
5. **Rekonsiliasi Bank** (`frontend/src/views/reconciliations/ReconciliationsView.vue`)
6. **Admin Absensi PWA — Lokasi Geofencing, Kartu QR & Perangkat HP** (`frontend/src/components/payroll/PayrollPwaAdminPanel.vue`)

---

## 4. Inventaris Tindakan Destruktif dan Endpoint

| # | Modul | File | Tindakan Destruktif | Endpoint Aktual | Permission | Mekanisme Sebelum P21.5C | Mekanisme Setelah P21.5C |
|---:|---|---|---|---|---|---|---|
| 1a | Piutang Madrasah | `ReceivableInvoicesPanel.vue` | Batalkan Faktur (`cancel`) | `POST /api/v1/receivables/{id}/cancel` | `receivable.create` | 1-klik, hardcoded `'Dibatalkan melalui modul piutang'` | `ConfirmDialog`, alasan `>= 10` char (`reason`) |
| 1b | Piutang Madrasah | `ReceivableInvoicesPanel.vue` (Detail Drawer) | Tolak Waiver (`reject`) | `POST /api/v1/receivable-waivers/{id}/reject` | `receivable.approve_waiver` / `journal.approve` / `reconciliation.approve_exception` | 1-klik, hardcoded `'Tidak memenuhi syarat pembebasan'` | `ConfirmDialog`, alasan `>= 10` char (`rejection_reason`) |
| 2a | Alokasi Dana | `FundAllocationsPanel.vue` | Tolak Alokasi (`reject`) | `POST /api/v1/fund-allocations/{id}/reject` | `fund.approve` | 1-klik, hardcoded reason | `ConfirmDialog`, alasan `>= 10` char (`reason`) |
| 2b | Alokasi Dana | `FundAllocationsPanel.vue` | Reverse Alokasi (`reverse`) | `POST /api/v1/fund-allocations/{id}/reverse` | `fund.reverse` | 1-klik, hardcoded reason | `ConfirmDialog`, alasan `>= 10` char (`reason`) |
| 2c | Alokasi Dana | `FundAllocationsPanel.vue` | Batalkan Draf (`cancel` handler guard) | `POST /api/v1/fund-allocations/{id}/cancel` | `fund.allocate` | Handler langsung tanpa dialog | Dialihkan ke `ConfirmDialog`, alasan `>= 10` char (`reason`) |
| 3a | Operasional Dana | `FundOperationsPanel.vue` | Reverse & Tolak Realisasi (`reverse`, `reject`) | `POST /api/v1/fund-realizations/{id}/reverse`, `/reject` | `fund.reverse`, `fund.approve` | 1-klik, hardcoded `'Penyesuaian pencairan dana'` | `ConfirmDialog`, alasan `>= 10` char (`reason`) |
| 3b | Operasional Dana | `FundOperationsPanel.vue` | Lepaskan / Batalkan Komitmen (`release`, `cancel`) | `POST /api/v1/fund-commitments/{id}/release`, `/cancel` | `fund.allocate` | 1-klik tanpa body `{ reason }` (gagal 422 di backend) | `ConfirmDialog`, alasan `>= 10` char (`reason`) |
| 3c | Operasional Dana | `FundOperationsPanel.vue` | Tolak & Reverse Pengembalian (`reject`, `reverse`) | `POST /api/v1/fund-returns/{id}/reject`, `/reverse` | `fund.approve`, `fund.reverse` | Hardcoded `'Penyesuaian pengembalian dana'` | `ConfirmDialog`, alasan `>= 10` char (`reason`) |
| 4 | Kebijakan Alokasi | `AllocationPoliciesPanel.vue` | Tolak Kebijakan (`reject`) | `POST /api/v1/allocation-policies/{id}/reject` | `fund.approve` (+ DEC-002) | 1-klik, hardcoded reason | `ConfirmDialog`, alasan `>= 10` char (`reason`) |
| 5a | Rekonsiliasi Bank | `ReconciliationsView.vue` | Buka Kembali Sesi (`reopen`) + `reject` / `cancel` | `POST /api/v1/reconciliations/{id}/reopen`, `/reject`, `/cancel` | `reconciliation.approve_exception` / `reconciliation.execute` | 1-klik, hardcoded `Proses ${action} ...` | `ConfirmDialog`, alasan `>= 10` char (`reason`) |
| 5b | Rekonsiliasi Bank | `ReconciliationsView.vue` | Tolak Exception (`rejectException`) | `POST /api/v1/reconciliations/{id}/items/{itemId}/reject-exception` | `reconciliation.approve_exception` | 1-klik, hardcoded `'Exception tidak valid'` | `ConfirmDialog`, alasan `>= 10` char (`reason`) |
| 5c | Rekonsiliasi Bank | `ReconciliationsView.vue` | Lepas Pasangan (`unmatch`) | `DELETE /api/v1/reconciliations/{id}/items/{itemId}` | `reconciliation.execute` | 1-klik, default hardcoded di `reconciliationsApi.ts` | `ConfirmDialog`, alasan `>= 10` char (`params.reason`) |
| 6a | Admin Absensi PWA | `PayrollPwaAdminPanel.vue` | Nonaktifkan Lokasi (`deactivate`) | `POST /api/v1/payroll/locations/{locationId}/deactivate` | `payroll.manage_devices` | 1-klik tanpa dialog & tanpa alasan | `ConfirmDialog`, alasan `>= 10` char (`reason`) + validasi backend |
| 6b | Admin Absensi PWA | `PayrollPwaAdminPanel.vue` | Cabut Kartu QR (`revoke`) | `POST /api/v1/payroll/badges/{badgeId}/revoke` | `payroll.manage_devices` | Native `window.prompt()` | `ConfirmDialog`, alasan `>= 10` char (`reason`), 0 `window.prompt` |
| 6c | Admin Absensi PWA | `PayrollPwaAdminPanel.vue` | Cabut Token Perangkat (`revoke`) | `POST /api/v1/payroll/devices/{deviceId}/revoke` | `payroll.manage_devices` | Native `window.prompt()` | `ConfirmDialog`, alasan `>= 10` char (`reason`), 0 `window.prompt` |

---

## 5. Implementasi `ConfirmDialog`

Komponen existing `frontend/src/components/ui/ConfirmDialog.vue` dipertahankan sebagai satu-satunya komponen dialog konfirmasi (tidak membuat komponen duplikat) dengan peningkatan backward-compatible:
- Penambahan prop opsional `confirmDisabled?: boolean` (default `false`).
- Tombol konfirmasi memakai `:disabled="confirmDisabled"` dan `:loading="loading"` (pada `AppButton`, `disabled || loading` menonaktifkan tombol secara native), serta guard handler `handleConfirmClick()` menolak emit bila `confirmDisabled || loading` aktif (mencegah double submission dan submit tidak sah).
- Tombol batal dinonaktifkan sementara selama request berlangsung (`:disabled="loading"`), dan menutup dialog secara aman disertai reset state target & alasan pada tiap modul sehingga tidak terjadi stale target.
- Setiap dialog menampilkan 6 elemen wajib: judul jenis tindakan, identitas objek terdampak (nomor/kode/nama/nominal), konsekuensi operasional/akuntansi, `<textarea>` alasan wajib + indikator jumlah karakter setelah trim, tombol `Batal`, dan tombol konfirmasi bervarian `danger`.

---

## 6. Validasi Reason Minimal 10 Karakter

Diterapkan konsisten di seluruh 6 modul:
- Perhitungan validitas menggunakan `reason.value.trim().length >= 10`.
- Input kosong (`""`), hanya spasi (`"          "`), maupun `1–9` karakter setelah trim (`"  123456789  "`) membuat tombol konfirmasi `disabled` dan ditolak ulang pada guard handler (`if (trimmed.length < 10) ... return`).
- Input tepat `10` karakter setelah trim (`"  1234567890  "`) maupun `> 10` karakter diterima dan mengirim tepat **1 request mutasi** dengan string yang sudah di-trim.
- Kegagalan API menampilkan pesan error eksplisit di dalam dialog dan toast notifikasi tanpa memalsukan perubahan status UI.

---

## 7. Backend Validation dan Audit Trail

Audit dilakukan langsung terhadap seluruh controller & service backend terkait (0 migration, 0 tabel baru, 0 perubahan skema):

| Endpoint Backend | Validasi Existing | Tindakan pada P21.5C | Audit Trail |
|---|---|---|---|
| `POST /receivables/{id}/cancel` (`ReceivableController`) | `reason`: `required\|string\|min:3\|max:500` | Dipertahankan (kompatibel dengan test backend existing). | `InvoiceService::cancel()` → `AuditService::log()` |
| `POST /receivable-waivers/{id}/reject` (`ReceivableWaiverController`) | `rejection_reason`: `required\|string\|min:5\|max:2000` | Dipertahankan. | `ReceivableWaiverService::reject()` → `AuditService::log()` |
| `POST /fund-allocations\|realizations\|returns/{id}/reject\|reverse` & `/fund-commitments/{id}/release` | `reason`: `required\|string\|min:3\|max:1000` | Dipertahankan (`FundOperationsPanel` kini mengirim `{ reason }` saat `release` komitmen). | `Fund*Service` → `AuditService::log()` |
| `POST /allocation-policies/{id}/reject` (`AllocationPolicyController`) | `reason`: `required\|string\|min:3\|max:500` | Dipertahankan (`AllocationPolicyApiTest` existing intact). | `AllocationPolicyService::reject()` → `AuditService::log()` |
| `POST /reconciliations/{id}/reopen\|reject\|cancel`, `/reject-exception`, `DELETE /items/{itemId}` | `reopen` sudah memvalidasi `>= 10` char di `ReconciliationSessionService`; `rejectException`/`reject`/`cancel`/`unmatch` menerima & menyimpan `reason`. | Dipertahankan; `ReconciliationsView` kini mengirim alasan nyata ke `unmatchReconciliationItem()`. | `ReconciliationEvent` + `AuditService::log()` |
| `POST /payroll/badges/{id}/revoke` & `/devices/{id}/revoke` | `reason`: `required\|string\|max:255` | Dipertahankan (`P193LocationShiftAndDeviceTest` existing intact). | Kolom `revoked_reason` + `AuditService::log()` |
| **`POST /payroll/locations/{locationId}/deactivate`** (`PayrollDeviceAndLocationController` + `AttendanceLocationService`) | **Sebelumnya tidak memvalidasi maupun menyimpan `reason`.** | **Diperkeras terbatas:** lookup tenant `findOrFail($locationId)` dijalankan lebih dulu (mempertahankan HTTP `404` lintas tenant pada `P198AdversarialPwaSecurityTest:298`), diikuti validasi `reason` wajib `mb_strlen(trim($value)) >= 10` (HTTP `422` bila tidak valid), dan diteruskan ke `AttendanceLocationService::deactivate(..., ?string $reason = null)` agar tercatat di `audit_logs.new_values` & `audit_logs.notes`. | `AuditService::log('payroll.location.deactivated', ...)` kini memuat `reason` |

*Catatan Kontrak Backend:* Endpoint existing yang sudah memiliki aturan `min:3`/`min:5` (`ReceivableController`, `ReceivableWaiverController`, `Fund*Controller`, `AllocationPolicyController`, `badgesRevoke`, `devicesRevoke`) **tidak** diperketat secara sepihak di backend karena test backend existing (`AllocationPolicyApiTest.php:227`, dll.) dan kontrak klien existing mengandalkan batas tersebut; sementara seluruh jalur UI frontend mewajibkan `>= 10` karakter setelah trim sesuai `DEC-P215-04`.

---

## 8. Perbaikan Settings Status Casing

- **Sumber Kebenaran Backend:** `backend/app/Domain/Accounting/Models/FiscalPeriod.php` mendefinisikan status kanonik lowercase: `STATUS_OPEN = 'open'`, `STATUS_SOFT_CLOSE = 'soft_close'`, `STATUS_CLOSED = 'closed'`, `STATUS_LOCKED = 'locked'`.
- **Kontrak TypeScript & Store:** `frontend/src/types/accounting.ts:117`, `frontend/src/types/auth.ts:52`, dan `frontend/src/stores/tenantStore.ts:77` telah menggunakan `'open'`.
- **Perbaikan di `ProfileSettingsPanel.vue` & `SystemPreferencesPanel.vue`:**
  - Menghapus perbandingan salah `tenant.activePeriod?.status === 'OPEN'` dan fallback menyesatkan `?? 'OPEN'`.
  - Menggunakan computed `periodStatusMeta` berbasis status kanonik backend:
    - `'open'` → tone `'good'` (dot hijau `--live`), label `'OPEN'`
    - `'soft_close'` → tone `'warn'`, label `'SOFT CLOSE'`
    - `'closed'` → tone `'bad'`, label `'CLOSED'`
    - `'locked'` → tone `'bad'`, label `'LOCKED'`
    - `null` / tidak tersedia → tone `'neutral'`, label `'BELUM AKTIF'`
  - Memperbarui fixture test `frontend/tests/components/settingsView.spec.ts:107` dari `'OPEN'` ke nilai backend kanonik `'open'`.

---

## 9. `FundMasterPanel.vue` KPI Deduplication

| KPI | Definisi | Sumber Data | Kondisi Sebelum | Tindakan |
|---|---|---|---|---|
| **Total Dana Dialokasikan** | Jumlah `allocated` seluruh baris posisi dana (`BigInt` cents via `useMoney()`) | `fundTotals.allocated` (dari `GET /api/v1/reports/fund-position`) | Dirender **2 kali identik** (baris `257-264` di Card 1 & baris `331-338` di Card 2) | Pertahankan di Card 1 (*Posisi Saldo Dana & Tie-Out GL (21xx)*); hapus blok duplikat di Card 2 |
| **Total Dicairkan (Realisasi)** | Jumlah `disbursed` seluruh baris posisi dana (`BigInt` cents) | `fundTotals.disbursed` (dari `GET /api/v1/reports/fund-position`) | Dirender **2 kali identik** (baris `265-272` di Card 1 & baris `339-346` di Card 2) | Pertahankan di Card 1; hapus blok duplikat di Card 2 |
| **Saldo Tersedia (Zero Deficit)** | `allocated - committed - disbursed + returned` (`BigInt` cents) | `fundTotals.available` (dari `GET /api/v1/reports/fund-position`) | Dirender **2 kali identik** (baris `273-281` di Card 1 & baris `347-355` di Card 2) | Pertahankan di Card 1; hapus blok duplikat di Card 2 |

Tidak ada perubahan rumus akuntansi, sumber API, maupun layout grid (`grid-cols-1 md:grid-cols-3`).

---

## 10. Pembaruan Copy 12 Menjadi 13 Laporan (`OBS-P215B-01`)

| File & Baris | Teks Sebelum | Teks Sesudah |
|---|---|---|
| `frontend/src/router/navigation.ts:115` | `12 laporan resmi, drill-down 4 level & ekspor PDF/XLSX` | `13 laporan resmi, drill-down 4 level & ekspor PDF/XLSX` |
| `frontend/src/types/admin.ts:59` (`KETUA`) | `Monitoring eksekutif (Dashboard, 12 Laporan + PDF/XLSX, Audit Trail) & approval cadangan (Checker).` | `Monitoring eksekutif (Dashboard, 13 Laporan + PDF/XLSX, Audit Trail) & approval cadangan (Checker).` |
| `frontend/src/types/admin.ts:114` (`REPORT_VIEWER`) | `Peran teknis lama: akses read-only dashboard, 12 laporan resmi, dan ekspor PDF/XLSX.` | `Peran teknis lama: akses read-only dashboard, 13 laporan resmi, dan ekspor PDF/XLSX.` |

Pemindaian rekursif pasca-edit terhadap seluruh `frontend/src/**/*.{vue,ts}` dengan pola `12 [Ll]aporan` menghasilkan **`0` kemunculan**. Katalog `OFFICIAL_REPORTS_CATALOG` tidak diubah (tetap tepat `13` laporan resmi; `tuition-matrix` tidak dimasukkan).

---

## 11. Daftar File Modified / Created (Khusus P21.5C)

| Status | Path | Tujuan Perubahan |
|---|---|---|
| **Modified** | `frontend/src/components/ui/ConfirmDialog.vue` | Tambah prop opsional `confirmDisabled` + guard double-submit/invalid-confirm. |
| **Modified** | `frontend/src/components/receivables/ReceivableInvoicesPanel.vue` | `ConfirmDialog` (≥ 10 char) untuk `cancel` invoice & `reject` waiver. |
| **Modified** | `frontend/src/components/funds/FundAllocationsPanel.vue` | `ConfirmDialog` (≥ 10 char) untuk `reject`, `reverse`, & `cancel` alokasi dana. |
| **Modified** | `frontend/src/components/funds/FundOperationsPanel.vue` | `ConfirmDialog` (≥ 10 char) untuk realisasi (`reject`/`reverse`), komitmen (`release`/`cancel`), & pengembalian (`reject`/`reverse`). |
| **Modified** | `frontend/src/components/funds/AllocationPoliciesPanel.vue` | `ConfirmDialog` (≥ 10 char) untuk `reject` kebijakan alokasi. |
| **Modified** | `frontend/src/views/reconciliations/ReconciliationsView.vue` | `ConfirmDialog` (≥ 10 char) untuk `reopen`, `reject`, `cancel`, `rejectException`, & `unmatch`. |
| **Modified** | `frontend/src/components/payroll/PayrollPwaAdminPanel.vue` | `ConfirmDialog` (≥ 10 char) untuk `deactivate` lokasi, `revoke` kartu QR, & `revoke` perangkat (0 `window.prompt()`). |
| **Modified** | `frontend/src/services/payrollApi.ts` | Kirim payload `{ reason }` pada `deactivateAttendanceLocation(id, reason)`. |
| **Modified** | `backend/app/Http/Controllers/Api/PayrollDeviceAndLocationController.php` | Validasi `reason` (trimmed `>= 10` char) setelah lookup tenant `findOrFail()` pada `locationsDeactivate()`. |
| **Modified** | `backend/app/Domain/Payroll/Services/AttendanceLocationService.php` | Terima parameter opsional `?string $reason = null` pada `deactivate()` dan catat ke `audit_logs`. |
| **Modified** | `frontend/src/components/settings/ProfileSettingsPanel.vue` | Normalisasi status periode kanonik `'open'` + pemetaan `soft_close`/`closed`/`locked`/`null`. |
| **Modified** | `frontend/src/components/settings/SystemPreferencesPanel.vue` | Normalisasi status periode kanonik `'open'` + pemetaan `soft_close`/`closed`/`locked`/`null`. |
| **Modified** | `frontend/src/components/funds/FundMasterPanel.vue` | Hapus blok duplikat 3 kartu KPI di Card 2 (*Daftar Master Dana*). |
| **Modified** | `frontend/src/router/navigation.ts` | Perbarui subtitle Command Palette/navigasi: `12 laporan resmi` → `13 laporan resmi`. |
| **Modified** | `frontend/src/types/admin.ts` | Perbarui deskripsi role `KETUA` & `REPORT_VIEWER`: `12` → `13`. |
| **Modified** | `frontend/tests/components/settingsView.spec.ts` | Perbarui fixture status periode aktif ke kanonik `'open'`. |
| **Created** | `frontend/tests/components/p21_5cSafeguardsSettingsAndKpi.spec.ts` | Suite Vitest 9 tes mencakup 6 modul destruktif, Settings status, FundMaster KPI dedup, & copy 13 laporan. |
| **Modified** | `backend/tests/Feature/P193LocationShiftAndDeviceTest.php` | Tambah tes `test_location_deactivate_endpoint_enforces_trimmed_reason_min_10_and_logs_audit`. |
| **Created** | `docs/phase_21/P21_5C_IMPLEMENTATION_REPORT.md` | Laporan implementasi P21.5C (dokumen ini). |

---

## 12. Test Evidence dan Command Aktual

### Frontend (`task-1948`)
```powershell
cd frontend; npm run test -- --run
cd frontend; npm run typecheck
cd frontend; npm run build
```
- **Vitest:** **`19 passed (19)` test files**, **`83 passed (83)` tests**, `0` failed, `0` skipped (`Duration: 16.13s`), termasuk:
  - `tests/components/p21_5cSafeguardsSettingsAndKpi.spec.ts` (`9/9` PASS)
  - `tests/components/settingsView.spec.ts` (`2/2` PASS)
  - `tests/components/p12_5ReceivablesAndFunds.spec.ts` (`7/7` PASS)
  - `tests/components/p12_6ReconciliationsAndReports.spec.ts` (`3/3` PASS)
  - `tests/components/p21_5aCoreFinancialReportRenderers.spec.ts` (`6/6` PASS)
  - `tests/components/p21_5bOperationalReportsAndForensicDrawer.spec.ts` (`4/4` PASS)
  - `tests/unit/pwaScanner.spec.ts` (`4/4` PASS)
- **`vue-tsc --noEmit`:** Exit code **`0`** (`0` TypeScript errors).
- **`vite build --configLoader native`:** Exit code **`0`**, **`1982` modules transformed**, built in `9.51s`.

### Backend Targeted PHPUnit & Pint (SQLite `:memory:`, 0 akses PG prod/test)
```powershell
cd backend; php artisan test --filter="P193LocationShiftAndDeviceTest|P198AdversarialPwaSecurityTest"
cd backend; php vendor/bin/pint --test app/Http/Controllers/Api/PayrollDeviceAndLocationController.php app/Domain/Payroll/Services/AttendanceLocationService.php tests/Feature/P193LocationShiftAndDeviceTest.php
```
- **PHPUnit:** **`6/6` tests PASS**, **`63` assertions**, `0` failed, `0` skipped (`5.33s`).
- **Laravel Pint PSR-12:** **`PASS`**.

### Static Code Verification
- `window.prompt` / `window.confirm` pada `frontend/src/**/*.{vue,ts}`: **`0` pemanggilan aktif** (hanya komentar).
- `12 laporan` / `12 Laporan` pada `frontend/src/**/*.{vue,ts}`: **`0` kemunculan**.

---

## 13. Playwright / Browser Evidence (`task-2000`)

Dieksekusi melalui Playwright Chromium (`headless: true`, viewport `1440×960`) terhadap local Vite dev server (`127.0.0.1:5174`) dengan route API terisolasi (`scratch/verify_p215c_smoke.mjs`, 0 akses DB produksi/test):

| Skenario Smoke Browser | Hasil Aktual | Status |
|---|---|---|
| 1. Module 1 (`ReceivableInvoicesPanel` — `cancel`) | `dialogOpenedBeforeRequest: true`, `initiallyDisabled: true`, `shortDisabled: true`, `cancelZeroMutations: true`, `enabledWithValidReason: true`, `singleMutation: true`, path `/receivables/101/cancel` | **PASS** |
| 2. Module 2 (`FundAllocationsPanel` — `reject`) | Semua 7 flag `true`, path `/fund-allocations/11/reject` | **PASS** |
| 3. Module 3 (`FundOperationsPanel` — `reverse`) | Semua 7 flag `true`, path `/fund-realizations/21/reverse` | **PASS** |
| 4. Module 4 (`AllocationPoliciesPanel` — `reject`) | Semua 7 flag `true`, path `/allocation-policies/88/reject` | **PASS** |
| 5. Module 5 (`ReconciliationsView` — `reopen`) | Semua 7 flag `true`, path `/reconciliations/9/reopen` | **PASS** |
| 6. Module 6 (`PayrollPwaAdminPanel` — `deactivate` lokasi, `revoke` badge, `revoke` device) | Ketiganya semua 7 flag `true`, 0 `window.prompt`, path `/payroll/locations/7/deactivate`, `/payroll/badges/14/revoke`, `/payroll/devices/28/revoke` | **PASS** |
| 7. Settings status `'open'` (`Profil` & `Preferensi Sistem`) | `profileHasGoodToneDot: true`, `profileOpenVisible: true`, `prefHasGoodToneDot: true`, `prefOpenVisible: true` | **PASS** |
| 8. `FundMasterPanel` KPI deduplication | `allocatedLabelCount: 1`, `disbursedLabelCount: 1`, `availableLabelCount: 1` (diverifikasi visual pada `p215c_01_fund_master_dedup.png`) | **PASS** |
| 9. Command Palette (`Ctrl+K`) copy `13 laporan resmi` | `has13LaporanResmi: true`, `has12LaporanResmi: false` | **PASS** |
| 10. Runtime console & network | `consoleErrors: []`, `failedRequests: []`, `totalMutations: 8` | **PASS** |

---

## 14. Acceptance Criteria Matrix

| ID | Acceptance Criteria | Evidence | Status |
|---|---|---|---|
| **P215C-01** | Enam modul destruktif teridentifikasi dan didokumentasikan | Section 3 & 4 (6/6 modul + 15 jalur aksi) | **PASS** |
| **P215C-02** | Semua tindakan destruktif dalam enam modul memakai `ConfirmDialog` | Source + Vitest (6/6 modul) + Playwright smoke (6/6 modul) | **PASS** |
| **P215C-03** | Alasan minimal 10 karakter setelah trim | Vitest (kosong, spasi, 9 char, tepat 10 char, >10 char) + Playwright | **PASS** |
| **P215C-04** | Cancel tidak mengirim request mutasi | Vitest + Playwright `cancelZeroMutations: true` (8/8 alur) | **PASS** |
| **P215C-05** | Valid confirm hanya mengirim satu request | Vitest double-click in-flight guard + Playwright `singleMutation: true` | **PASS** |
| **P215C-06** | Deactivate dan revoke juga dilindungi | `PayrollPwaAdminPanel` Vitest + Playwright (`deactivate` lokasi, `revoke` QR, `revoke` HP) | **PASS** |
| **P215C-07** | Permission dan business rule existing tetap berlaku | Vitest unauthorized viewer check + DEC-002 self-approval checks + `P198` | **PASS** |
| **P215C-08** | Backend reason validation ditangani sesuai kontrak | Section 7 + `P193LocationShiftAndDeviceTest` (`6/6 PASS`, `63` assertions) | **PASS** |
| **P215C-09** | Settings memakai status canonical yang konsisten (`'open'`) | `ProfileSettingsPanel`, `SystemPreferencesPanel`, Vitest + Playwright | **PASS** |
| **P215C-10** | Filter dan aksi Settings tidak mengalami regresi | `settingsView.spec.ts` (`2/2 PASS`) + `p21_5c` Workstream B (`PASS`) | **PASS** |
| **P215C-11** | Duplikasi KPI Fund Master dihilangkan | `FundMasterPanel.vue` (`-29` baris), Vitest count=`1`, Playwright count=`1` | **PASS** |
| **P215C-12** | Nilai dan definisi KPI tidak berubah | `p12_5` (`7/7 PASS`) + `p21_5c` Workstream C (`Rp 10.000.000,00` / `3.000.000,00` / `5.500.000,00`) | **PASS** |
| **P215C-13** | Copy katalog diperbarui menjadi 13 laporan | `navigation.ts:115`, `admin.ts:59,114`, static scan `0` `"12 laporan"`, Playwright `has13LaporanResmi: true` | **PASS** |
| **P215C-14** | `OBS-P215B-02` dan `OBS-P215B-03` tidak disentuh | `ReportsView.vue` & `p12_6ReconciliationsAndReports.spec.ts` tidak berubah | **PASS** |
| **P215C-15** | Typecheck dan build berhasil | `vue-tsc` `0` errors + `vite build` `1982` modules (`PASS`) | **PASS** |
| **P215C-16** | Test terkait implementasi lulus | Vitest `19/19` (`83/83 PASS`) + PHPUnit `P193/P198` (`6/6 PASS`) + Pint `PASS` | **PASS** |
| **P215C-17** | Tidak ada regresi `P21.5A` / `P21.5B` | Seluruh 13 renderer utuh (`LastWriteTime` tidak berubah) + `p21_5a` (`6/6`) + `p21_5b` (`4/4`) PASS | **PASS** |
| **P215C-18** | Tidak ada migration atau perubahan Accounting Core | `73` migrations (`0` baru), `0` perubahan `JournalPostingService`/`PaymentAllocationEngine` | **PASS** |
| **P215C-19** | Git changes terisolasi sesuai scope | `git status --short` cocok 100% dengan Section 11 | **PASS** |
| **P215C-20** | Tidak ada commit, push, atau perubahan fase berikutnya | `0` commit/push/reset/cleanup; `P21.5D` tidak dimulai | **PASS** |

---

## 15. Regression Check `P21.5A` / `P21.5B`

- Seluruh **4 renderer `P21.5A`** (`BalanceSheetReportView`, `ActivityStatementReportView`, `CashFlowReportView`, `RealCashBreakdownReportView`) dan **9 renderer `P21.5B`** (`TrialBalanceReportView`, `GeneralJournalReportView`, `GeneralLedgerReportView`, `BankBookReportView`, `ReceivablesReportView`, `ReceivableAgingReportView`, `FundAllocationsReportView`, `BankReconciliationReportView`, `DashboardReportView`) **tidak dimodifikasi** (`LastWriteTime` identik dengan baseline `P21.5B`).
- `ReportsView.vue`, `ForensicDrillDownDrawer.vue`, `reports.ts`, `reportsApi.ts`, dan `DashboardView.vue` tidak disentuh pada `P21.5C`.
- Suite `p21_5aCoreFinancialReportRenderers.spec.ts` (`6/6 PASS`) dan `p21_5bOperationalReportsAndForensicDrawer.spec.ts` (`4/4 PASS`) tetap hijau 100%.

---

## 16. Out-of-Scope dan Deferred Findings

- **`OBS-P215B-02`** (retensi state filter lintas laporan di `ReportsView.vue`): tidak disentuh sesuai arahan PO.
- **`OBS-P215B-03`** (mock test lama `p12_6ReconciliationsAndReports.spec.ts:199-208`): ditunda ke **`P21.5D`**.
- **`P21.5D`** (full backend SQLite regression `874+` tests, PostgreSQL concurrency/integration verification, Playwright E2E penuh): belum dimulai.
- **`AppSidebar.vue:219`** (`tenant.activePeriod?.status ?? 'OPEN'` di luar modul Settings): dicatat sebagai observasi minor di luar scope Workstream B (widget sidebar sudah memakai CSS `uppercase` sehingga `'open'` tampil `OPEN`, hanya fallback `null` yang masih `'OPEN'`).
- **`FundMasterPanel.vue:466`** (`closeFund` `ConfirmDialog` existing dengan `@close` & hardcoded reason): tidak termasuk dalam daftar 6 modul destruktif pada planning P21.5; dicatat sebagai rekomendasi audit minor bila PO menghendaki penyelarasan lanjutan.
- **`OBS-D04-01`**, **`OBS-P210-01`**, dan **`P0-08`** (Juli 2026): tetap di luar scope.

---

## 17. Git Status Setelah Implementasi

- Branch `main` @ `cce7a1c714bed0da8ecfd075fb9e2b0f4ddacb36`, `73` migrations (`0` baru).
- Seluruh perubahan uncommitted `P21.1`–`P21.5B` & `P15.7-OH` utuh.
- Tambahan perubahan hanya 17 file pada Section 11 + laporan ini (`docs/phase_21/P21_5C_IMPLEMENTATION_REPORT.md`).
- `0` commit, `0` push, `0` reset/stash/clean.

---

## 18. Known Limitations

1. **Playwright Smoke API Layer:** Smoke test browser `scratch/verify_p215c_smoke.mjs` menggunakan Vite dev server nyata dengan fixture intercept `page.route('**/api/v1/**')` agar sepenuhnya terisolasi dari database produksi/test; pengujian end-to-end penuh terhadap live Laravel API & full backend SQLite/PostgreSQL regression dijadwalkan pada `P21.5D`.
2. **Backend Min-Length Legacy Endpoints:** Seperti dirinci pada Section 7, validasi backend `min:3`/`min:5` pada endpoint lama (`cancel`, `reject`, `reverse`, `release`, `revoke`) dipertahankan demi backward compatibility kontrak API dan test backend existing, sementara seluruh 6 modul UI frontend + endpoint `locations/{id}/deactivate` secara ketat menegakkan `>= 10` karakter setelah trim.

---

## 19. Rekomendasi Independent Verification

Siap memasuki **P21.5C — Independent Final Acceptance Verification** (strict read-only) dengan fokus audit:
1. Reproduksi independen Vitest (`19/19`, `83/83`), `vue-tsc`, Vite build, serta PHPUnit `P193`/`P198` + Pint.
2. Inspeksi langsung seluruh 6 modul destruktif untuk memastikan 0 jalur bypass (1-klik, hardcoded reason, atau `window.prompt()`).
3. Verifikasi pemetaan status periode kanonik `'open'`/`'soft_close'`/`'closed'`/`'locked'`/`null` di Settings, deduplikasi 3 KPI di `FundMasterPanel.vue`, dan konsistensi copy `"13 laporan resmi"`.
4. Konfirmasi nol regresi pada seluruh 13 renderer laporan `P21.5A`/`P21.5B`.

---

> ### Gate Verdict: **`IMPLEMENTATION COMPLETE — READY FOR INDEPENDENT VERIFICATION`**

**HARD STOP:** Implementasi **P21.5C** telah selesai. Independent final acceptance, **`P21.5D`**, maupun Git commit/push **tidak dijalankan**. Menyerahkan [P21_5C_IMPLEMENTATION_REPORT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_21/P21_5C_IMPLEMENTATION_REPORT.md) kepada Product Owner untuk tinjauan dan arahan berikutnya.
