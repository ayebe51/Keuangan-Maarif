# PHASE 18 API & RBAC CONTRACT
## Modul Absensi Terintegrasi Honor Staff (`/api/v1/payroll/*`)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Acuan:** [PHASE_18_DATA_MODEL_AND_ARCHITECTURE.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_18/PHASE_18_DATA_MODEL_AND_ARCHITECTURE.md), `RbacSeeder.php`, `routes/api.php`

---

## 1. Desain Permission RBAC Baru (`payroll.*`)

Penambahan 6 permission granular pada `Permission::ALL_PERMISSIONS` (`49 → 55` permissions):

| Permission | Cakupan Aksi |
| :--- | :--- |
| `payroll.view` | Melihat daftar staff, komponen, skema, periode & catatan absensi, daftar batch honor, slip honor kolektif, status pencairan |
| `payroll.manage_master` | Kelola master pegawai (`staff_profiles`), komponen honor (`honor_components`), dan draft skema/assignment honor |
| `payroll.manage_attendance` | Input/ubah absensi harian, impor CSV/XLSX mesin absensi, dan ajukan rekap periode absensi (`submit`) |
| `payroll.generate_run` | Buat draft batch honor bulanan (`payroll_runs`), hitung ulang dari absensi, ajukan approval, buat draft pencairan (`payroll_disbursements`) |
| `payroll.approve` | Sahkan skema/assignment honor, sahkan rekap absensi, setujui & posting batch honor ke GL (`Dr 5110 / Cr 2300`), serta setujui pencairan kas/bank (`Dr 2300 / Cr 11xx`) — tetap tunduk pada `DEC-002` `created_by !== approved_by` |
| `payroll.export` | Unduh PDF Slip Honor individual/kolektif, rekap honor XLSX/PDF, dan berkas instruksi transfer bank/BRI kolektif |

### Matriks Role Kanonis & Operasional

| Role | `payroll.view` | `payroll.manage_master` | `payroll.manage_attendance` | `payroll.generate_run` | `payroll.approve` | `payroll.export` |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: |
| **`STAFF_KEUANGAN`** *(Maker)* | ✅ | ✅ | ✅ | ✅ | ❌ | ✅ |
| **`SEKRETARIS`** *(Primary Checker)* | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| **`KETUA`** *(Backup Checker)* | ✅ | ❌ | ❌ | ❌ | ✅ | ✅ |
| **`REPORT_VIEWER`** *(Read-Only)* | ✅ | ❌ | ❌ | ❌ | ❌ | ✅ |
| **`AUDITOR`** *(Read-Only Audit)* | ✅ | ❌ | ❌ | ❌ | ❌ | ✅ |
| **`ACCOUNTING_ADMIN` / `SUPER_ADMIN`** | ✅ | ✅ | ✅ | ✅ | *(hanya non-maker)* | ✅ |
| **`ACCOUNTING_OPERATOR`** | ✅ | ✅ | ✅ | ✅ | ❌ | ✅ |
| **`RECONCILER`** | ✅ | ❌ | ❌ | ❌ | ❌ | ✅ |
| **`APPROVER`** | ✅ | ❌ | ❌ | ❌ | ✅ | ✅ |

> **Self-Service Slip Honor (Opsional via `OD-P18-05`):** Endpoint khusus `GET /api/v1/payroll/my-slips` dan `GET /api/v1/payroll/my-slips/{item}/pdf` memeriksa ketat `$item->staffProfile->user_id === $authUser->id && $item->staffProfile->organization_id === $authUser->organization_id` (zero IDOR lintas pegawai/tenant).

---

## 2. Daftar Endpoint `/api/v1/payroll/*` (`26` Endpoints)

Seluruh endpoint wajib menggunakan middleware `auth:sanctum`, `EnsureTenantContext`, serta FormRequest validation dan permission check eksplisit.

### 2.1 Master Staff, Komponen & Skema Honor (`10` endpoints)
| Method & Path | Permission | Fungsi |
| :--- | :--- | :--- |
| `GET /api/v1/payroll/staff` | `payroll.view` | Daftar staff + filter jabatan, status kepegawaian, aktif/nonaktif |
| `POST /api/v1/payroll/staff` | `payroll.manage_master` | Tambah staff + auto-link/create `Counterparty (role='internal')` |
| `PUT /api/v1/payroll/staff/{staff}` | `payroll.manage_master` | Perbarui profil & rekening bank pencairan staff |
| `GET /api/v1/payroll/components` | `payroll.view` | Daftar komponen honor (`earning` / `deduction` & `calculation_mode`) |
| `POST /api/v1/payroll/components` | `payroll.manage_master` | Tambah / perbarui komponen honor |
| `GET /api/v1/payroll/schemes` | `payroll.view` | Daftar skema honor beserta rincian item komponen |
| `POST /api/v1/payroll/schemes` | `payroll.manage_master` | Buat draft skema honor atau ajukan (`submit`) untuk approval |
| `POST /api/v1/payroll/schemes/{scheme}/approve` | `payroll.approve` | Sahkan skema honor (`DEC-002`: `approved_by !== created_by`) |
| `POST /api/v1/payroll/assignments` | `payroll.manage_master` | Tetapkan / ajukan assignment skema + override ke staff tertentu |
| `POST /api/v1/payroll/assignments/{assignment}/approve` | `payroll.approve` | Sahkan assignment honor staff (`DEC-002`: `approved_by !== created_by`) |

### 2.2 Absensi & Rekap Kehadiran (`7` endpoints)
| Method & Path | Permission | Fungsi |
| :--- | :--- | :--- |
| `GET /api/v1/payroll/attendance/periods` | `payroll.view` | Daftar periode absensi bulanan beserta status & ringkasan |
| `POST /api/v1/payroll/attendance/periods` | `payroll.manage_attendance` | Buka periode absensi baru (`open`) |
| `GET /api/v1/payroll/attendance/periods/{period}/records` | `payroll.view` | Grid harian & rekap counter per staff dalam periode |
| `POST /api/v1/payroll/attendance/periods/{period}/bulk-upsert` | `payroll.manage_attendance` | Simpan / ubah catatan absensi harian (1 staff atau matriks tanggal) |
| `POST /api/v1/payroll/attendance/periods/{period}/import` | `payroll.manage_attendance` | Impor CSV/XLSX log mesin absensi (divalidasi `SpreadsheetSecurityInspector`) |
| `POST /api/v1/payroll/attendance/periods/{period}/submit` | `payroll.manage_attendance` | Ajukan rekap absensi periode untuk diperiksa Checker |
| `POST /api/v1/payroll/attendance/periods/{period}/approve` | `payroll.approve` | Sahkan rekap absensi periode (`DEC-002`: `approved_by !== submitted_by/created_by`) |

### 2.3 Batch Honor, Slip & Pencairan (`9` endpoints)
| Method & Path | Permission | Fungsi |
| :--- | :--- | :--- |
| `GET /api/v1/payroll/runs` | `payroll.view` | Daftar batch honor bulanan & status akuntansi/pencairan |
| `POST /api/v1/payroll/runs` | `payroll.generate_run` | Hitung & simpan draft batch honor dari periode absensi terverifikasi (idempoten) |
| `GET /api/v1/payroll/runs/{run}` | `payroll.view` | Detail batch honor, ringkasan komponen, status jurnal & status bayar per staff |
| `POST /api/v1/payroll/runs/{run}/approve-and-post` | `payroll.approve` | Sahkan & posting jurnal akrual (`Dr 5110 / Cr 2300 / Cr 2310`) via `JournalPostingService`, mengunci periode absensi |
| `POST /api/v1/payroll/runs/{run}/cancel` | `payroll.generate_run` | Batalkan batch yang masih `draft`/`pending_approval` |
| `GET /api/v1/payroll/runs/{run}/items/{item}/slip-pdf` | `payroll.export` | Unduh PDF Slip Honor individual (juga tersedia `/slips/batch-pdf` & `/export-xlsx`) |
| `GET /api/v1/payroll/disbursements` | `payroll.view` | Daftar pencairan kas/bank & rekonsiliasi saldo `2300` |
| `POST /api/v1/payroll/disbursements` | `payroll.generate_run` | Buat draft pencairan sebagian/penuh untuk `1..N` item honor dari rekening `11xx` |
| `POST /api/v1/payroll/disbursements/{disbursement}/approve-and-post` | `payroll.approve` | Sahkan & posting jurnal pencairan (`Dr 2300 / Cr 11xx`), memperbarui `disbursed_amount` & `payment_status` |

> Tambahan endpoint operasional terkait: `GET /api/v1/payroll/reconciliation` (`payroll.view`) untuk pemantauan tie-out Subledger Honor vs GL `2300`, dan `POST /api/v1/payroll/disbursements/{disbursement}/link-bank-transaction` (`payroll.generate_run`) untuk mencegah *double posting* mutasi bank `OUT`.

---

## 3. Rancangan Antarmuka Frontend SPA (`/payroll` — `DESIGN.md`)

- **Navigasi (`frontend/src/router/navigation.ts`):**
  - Ditambahkan di grup `Subledger & Kontrol` dengan label **`Absensi & Honor Staff`**, rute `/payroll`, ikon `Users` / `BadgeDollarSign` (`lucide-vue-next`), dan `permissions: ['payroll.view']`.
- **Tema & Kepatuhan `DESIGN.md`:**
  - Menggunakan palet dan token tema aktif `embrix-obsidian-ember-dark`, 4 panel bersih dalam tab navigasi terstruktur (`Master & Skema Honor`, `Absensi Harian & Rekap`, `Perhitungan & Slip Honor`, `Pencairan & Kontrol 2300`), memakai `useMoney.ts` (`BigInt` — 0 float JS), dan validasi Maker-Checker di UI (menyembunyikan tombol approve apabila `user.id === record.created_by`).
- **Pemeriksaan Kualitas UI:** Lolos `vue-tsc`, Vitest component tests, update `operationalRoles.spec.ts` (`NAV_ITEMS.length` `12 → 13`), Vite build, dan audit `ryux` (`0 fail / 0 warn`).
