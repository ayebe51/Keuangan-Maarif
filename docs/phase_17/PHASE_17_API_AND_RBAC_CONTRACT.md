# PHASE 17 API, RBAC & FRONTEND SPA CONTRACT
## Modul Iuran Siswa & Integrasi BRI Smart Billing (BRIVA)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Acuan:** [PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_17/PHASE_17_DATA_MODEL_AND_ARCHITECTURE.md), [RbacSeeder.php](file:///d:/apss-source/Keuangan%20maarif/backend/database/seeders/RbacSeeder.php), [DESIGN.md](file:///d:/apss-source/Keuangan%20maarif/DESIGN.md)

---

## 1. Granular RBAC Permissions (`tuition.*`)

Untuk menjaga *fail-closed authorization* pada seluruh 7 role kanonis + 3 role operasional (`STAFF_KEUANGAN`, `SEKRETARIS`, `KETUA`), ditambahkan **5 permission baru** pada `Permission::ALL_PERMISSIONS`:

| Permission | Deskripsi | `SUPER_ADMIN` | `ACCOUNTING_ADMIN` / `SEKRETARIS` | `ACCOUNTING_OPERATOR` / `STAFF_KEUANGAN` | `APPROVER` / `KETUA` | `RECONCILER` | `REPORT_VIEWER` & `AUDITOR` |
| :--- | :--- | :---: | :---: | :---: | :---: | :---: | :---: |
| `tuition.view` | Lihat profil madrasah, data siswa, batch tagihan & rekap iuran siswa | Ya | Ya | Ya | Ya *(KETUA Ya; APPROVER Ya)* | Tidak *(read bank only)* | **Ya (Read-Only)** |
| `tuition.manage_master` | Kelola profil madrasah, status afiliasi, ID BRIVA & tahun pelajaran | Ya | Ya | Ya | Tidak | Tidak | **Tidak** |
| `tuition.manage_enrollment` | Input/ubah/import staging data jumlah siswa per semester | Ya | Ya | Ya | Tidak | Tidak | **Tidak** |
| `tuition.generate_batch` | Buat draft batch tagihan iuran siswa & ekspor template upload BRIVA | Ya | Ya | Ya | Tidak | Tidak | **Tidak** |
| `tuition.approve` | Approve data siswa (`school_student_enrollments`) & approve/issue batch tagihan (`DEC-002` `created_by !== approved_by`) | Ya *(terikat SoD)* | Ya *(terikat SoD)* | **Tidak** | Ya *(terikat SoD)* | Tidak | **Tidak** |

> **Invarian Mutlak (`DEC-002` & Read-Only Guard):**
> - `REPORT_VIEWER` dan `AUDITOR` **mutlak read-only** (`403` pada seluruh endpoint mutasi `POST`/`PUT`/`PATCH`/`DELETE`).
> - `STAFF_KEUANGAN` / `ACCOUNTING_OPERATOR` diblokir (`403`) dari `tuition.approve`.
> - Bahkan `SUPER_ADMIN`, `SEKRETARIS`, `ACCOUNTING_ADMIN`, dan `KETUA` **diblokir keras (`422`/`409`)** jika mencoba menyetujui record yang ia buat sendiri (`created_by === user.id`).

---

## 2. Kontrak Endpoint API (`/api/v1/tuition/*`)

Seluruh endpoint berada di bawah grup middleware `auth:sanctum` + `tenant.require` (`ResolveTenantMiddleware`) di [routes/api.php](file:///d:/apss-source/Keuangan%20maarif/backend/routes/api.php), serta menggunakan rate limiter kanonikal dari [AppServiceProvider.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Providers/AppServiceProvider.php#L133-L164): `throttle:bank-import`, `throttle:batch-mutation`, dan `throttle:report-export`.

### 2.1 Master Madrasah & Tahun Pelajaran
- `GET /api/v1/tuition/schools` (`tuition.view`) — Daftar madrasah lengkap (`school_profiles` + `counterparties`), filter `school_level`, `affiliation_status`, `district_name`, `has_briva`, `search`.
- `POST /api/v1/tuition/schools` (`tuition.manage_master`) — Buat/lengkapi profil madrasah & BRIVA untuk counterparty `school` (Audit: `SCHOOL_PROFILE_CREATED`).
- `PUT /api/v1/tuition/schools/{counterpartyId}` (`tuition.manage_master`) — Perbarui profil madrasah, status afiliasi, & ID BRIVA (Audit: `SCHOOL_PROFILE_UPDATED`).
- `GET /api/v1/tuition/academic-years` (`tuition.view`) — Daftar Tahun Pelajaran.
- `POST /api/v1/tuition/academic-years` (`tuition.manage_master`) — Tambah Tahun Pelajaran baru (Audit: `ACADEMIC_YEAR_CREATED`).

### 2.2 Data Siswa per Semester (`school_student_enrollments` — Maker-Checker)
- `GET /api/v1/tuition/enrollments` (`tuition.view`) — Daftar enrollment per TP/semester/jenjang/kecamatan.
- `POST /api/v1/tuition/enrollments` (`tuition.manage_enrollment`) — Buat/perbarui draft jumlah siswa per tingkat kelas (server menghitung `total_students` & estimasi iuran berdasarkan tarif aktif; Audit: `ENROLLMENT_SAVED`).
- `POST /api/v1/tuition/enrollments/{id}/submit` (`tuition.manage_enrollment`) — Ajukan approval (`draft -> pending_approval`; Audit: `ENROLLMENT_SUBMITTED`).
- `POST /api/v1/tuition/enrollments/{id}/approve` (`tuition.approve`) — Setujui (`pending_approval -> approved`, wajib `created_by !== approved_by`; Audit: `ENROLLMENT_APPROVED`).
- `POST /api/v1/tuition/enrollments/bulk-approve` (`tuition.approve`, `throttle:batch-mutation`) — Approval massal satu semester/jenjang (hanya memproses baris `created_by !== current_user`; baris self-created dilaporkan di ringkasan `skipped_self_approval`).

### 2.3 Staging Import Excel/CSV (`tuition_import_batches`)
- `POST /api/v1/tuition/imports/preview` (`tuition.manage_enrollment` / `tuition.manage_master`, `throttle:bank-import`) — Upload `.xlsx`/`.xls`/`.csv` (inspeksi magic bytes, Zip-Bomb/Macro/XXE guard, tolak `RINCIAN MAKMUR`) → kembalikan ringkasan baris valid, warning (email invalid, spasi/apostrof), & error (total siswa mismatch, `#REF!`). Audit: `TUITION_IMPORT_PREVIEWED`.
- `GET /api/v1/tuition/imports/{batchId}` (`tuition.view`) — Lihat detail baris hasil staging preview.
- `POST /api/v1/tuition/imports/{batchId}/commit` (`tuition.manage_enrollment` / `tuition.manage_master`, `throttle:batch-mutation`) — Simpan baris valid ke master madrasah (dengan deduplikasi terhadap sekolah eksisting) atau draft enrollment secara transaksional. Audit: `TUITION_IMPORT_COMMITTED`.

### 2.4 Batch Tagihan Bulanan/Semesteran & Ekspor BRI Smart Billing
- `GET /api/v1/tuition/billing-batches` (`tuition.view`) — Daftar batch tagihan beserta progress penerbitan.
- `POST /api/v1/tuition/billing-batches/preview` (`tuition.generate_batch`) — Simulasi perhitungan batch (`student_count × tariff`), deteksi madrasah `ZERO_STUDENTS` (`skipped`) & `ALREADY_BILLED`.
- `POST /api/v1/tuition/billing-batches` (`tuition.generate_batch`, `throttle:batch-mutation`) — Buat draft batch tagihan (1 bulan atau hingga 6 bulan semester) idempoten. Audit: `TUITION_BATCH_CREATED`.
- `GET /api/v1/tuition/billing-batches/{id}` (`tuition.view`) — Detail item per madrasah dalam batch.
- `POST /api/v1/tuition/billing-batches/{id}/submit` (`tuition.generate_batch`) — Ajukan batch untuk persetujuan Checker. Audit: `TUITION_BATCH_SUBMITTED`.
- `POST /api/v1/tuition/billing-batches/{id}/approve-issue` (`tuition.approve`, `throttle:batch-mutation`) — Approve & terbitkan seluruh invoice non-skipped dalam batch (`Dr 1210 / Cr 4100`, `created_by !== approved_by`, kunci `fiscal_periods` lebih dahulu & kunci `school_student_enrollments -> 'locked'`). Audit: `TUITION_BATCH_ISSUED`.
- `POST /api/v1/tuition/billing-batches/{id}/cancel` (`tuition.generate_batch` / `tuition.approve`) — Batalkan batch yang masih `draft`/`pending_approval` (tidak diizinkan jika sudah `issued`). Audit: `TUITION_BATCH_CANCELLED`.
- `GET /api/v1/tuition/billing-batches/{id}/export-briva` (`tuition.generate_batch` / `report.export`, `throttle:report-export`) — Unduh file upload BRI Smart Billing format `.xls` BIFF8 atau `.xlsx` (`INVOICE_*.xls` / `CUSTOMER_*.xlsx`) + catat di `briva_export_batches`. Audit: `BRIVA_EXPORTED`.

### 2.5 Pelunasan Multi-Bulan & Rekap Matriks Laporan
- `POST /api/v1/tuition/payments/allocate-multi` (`receivable.allocate`, `throttle:batch-mutation`) — Alokasikan 1 `PaymentReceipt` ke beberapa tagihan bulanan `IURAN_SISWA` secara atomik (FIFO atau daftar invoice eksplisit, tetap mematuhi SoD `receipt.created_by !== actor.id` & opsional `allow_overpayment -> 2200`).
- `GET /api/v1/tuition/reports/matrix` (`tuition.view` / `report.view`) — Matriks bulanan tagihan vs terbayar vs tunggakan per madrasah, dikelompokkan per jenjang & kecamatan, plus ringkasan **Murni vs Afiliasi**.
- `GET /api/v1/tuition/reports/matrix/export` (`report.export`, `throttle:report-export`) — Ekspor PDF (per jenjang atau per kecamatan) dan XLSX rekap resmi.

---

## 3. Integrasi Frontend SPA (`DESIGN.md` — `embrix-obsidian-ember-dark`)

Agar selaras dengan struktur 4 grup navigasi di [navigation.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/router/navigation.ts) dan modul **Piutang Madrasah** ([ReceivablesView.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/receivables/ReceivablesView.vue)):
- Menambahkan item navigasi **`tuition` (`Iuran Siswa & BRIVA`)** di grup `Subledger & Kontrol` berikon `GraduationCap`, rute `/tuition`, izin `['tuition.view', 'report.view']` (sehingga `NAV_ITEMS` menjadi 12 item; unit test [operationalRoles.spec.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/tests/unit/operationalRoles.spec.ts) diperbarui pada `P17.6`), berisi 4 tab terstruktur:
  1. **Tab 1 — Matriks & Monitoring Tunggakan:** KPI ringkasan (1 hero ember card untuk Total Tunggakan / Tingkat Kolektibilitas + kartu Murni vs Afiliasi), filter TP/Semester/Jenjang/Kecamatan, tabel matriks 6 bulan, tombol ekspor PDF/XLSX.
  2. **Tab 2 — Batch Tagihan & Ekspor BRIVA:** Wizard generate tagihan bulanan/semesteran, preview perhitungan (`skipped zero students` / `already billed`), status Maker-Checker (tombol *Approve & Terbitkan* dinonaktifkan bila `created_by === user.id`), tombol unduh template upload BRIVA (`.xls`/`.xlsx`).
  3. **Tab 3 — Data Siswa per Semester:** Grid input jumlah siswa per tingkat kelas (`1–6`, `VII–IX`, `X–XII`), status `draft/pending/approved/locked`, tombol *Submit*, *Approve*, & *Bulk Approve*.
  4. **Tab 4 — Master Madrasah & BRIVA + Import Excel:** Tabel profil madrasah (Jenjang, Murni/Afiliasi, Kecamatan, ID Pelanggan & VA BRIVA) + drawer edit + wizard *Import Staging Excel/CSV* dengan preview anomali sebelum simpan.
- **Aturan UI Mutlak:** Seluruh angka Rupiah memakai `useMoney()` (`BigInt`), nol kalkulasi akuntansi di klien, mendukung Dark/Light toggle Embrix, responsif Desktop / Tablet (`82px` rail) / Mobile (`<=760px`), dan wajib lulus **`ryux scan` (`0 fail, 0 warn`)**.
