# PHASE 19 DATA MODEL & ARCHITECTURE
## Aplikasi Absensi Staff PWA — QR Code Kartu ID + Auto-Foto Kamera + Strict Geofencing
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Acuan:** [P19_0_BASELINE_REPORT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/P19_0_BASELINE_REPORT.md), [PHASE_18_DATA_MODEL_AND_ARCHITECTURE.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_18/PHASE_18_DATA_MODEL_AND_ARCHITECTURE.md), `AGENTS.md`

---

## 1. Prinsip Arsitektur Phase 19

1. **Integrasi Mulus ke Core Phase 18 (`Zero Second Engine`):**
   - Scan QR yang lulus seluruh validasi langsung menulis/memperbarui baris pada tabel kanonikal **`attendance_records`** (`import_source = 'barcode_pwa'`) di dalam `attendance_periods` berstatus `'open'`.
   - Tidak ada perubahan pada `JournalPostingService`, `PayrollCalculationService`, atau kontrol akuntansi `5110/2300/2310`.
2. **Enforce Lokasi Kantor Ketat (`Strict Geofencing`):**
   - Setiap lokasi kantor/unit yang sah didaftarkan pada master **`attendance_locations`** (latitude, longitude, radius meter, batas akurasi GPS maksimal) di bawah tata kelola **Maker-Checker `DEC-002`**.
   - Ketika staff melakukan scan melalui HP PWA, koordinat GPS (`latitude`, `longitude`, `accuracy_meters`) wajib dikirim dan berada di dalam radius `attendance_locations` berstatus `'active'`. Scan tanpa GPS, akurasi rendah, atau di luar radius **ditolak server (`422`)** namun tetap dicatat ke `attendance_scan_events` untuk audit.
3. **Anti-Buddy-Punch & Anti-Replay MFA:**
   - **Device Binding (`personal_pwa`):** HP staff terikat permanen ke 1 `staff_profile_id`; HP Staff A tidak dapat dipakai memindai QR Kartu ID Staff B.
   - **Challenge Nonce 1x Pakai:** Sebelum scan, PWA meminta token tantangan berumur `90` detik terikat ke `device_id + user_id` sehingga payload scan tidak dapat diputar ulang (*replay*).
   - **Live Camera Selfie + Anti-Duplicate Snapshot:** Foto wajib diambil langsung dari live kamera depan (`MediaStream`), disimpan ke disk private dengan hash SHA-256 (`snapshot_sha256`), dan menolak hash foto yang identik dengan scan sebelumnya oleh staff tersebut.
4. **Kepatuhan Zero-Float & Zona Waktu `Asia/Jakarta` (WIB):**
   - Evaluasi `hadir` vs `terlambat` dan `late_minutes` dikonversi ke `attendance_shifts.timezone` (default `'Asia/Jakarta'`); jam lembur (`overtime_hours`) tetap `'0.00'` (diisi manual pada modul absensi).
   - Kalkulasi jarak Haversine terisolasi di helper non-moneter `App\Domain\Payroll\Support\GeofenceCalculator` (`distance_meters` disimpan sebagai `DECIMAL(10,2)`), menjaga `0` penggunaan `(float)` pada seluruh service moneter & payroll.

---

## 2. Rancangan Skema Database Baru & Ekstensi (`P19.1`)

### 2.1 `attendance_locations` (Master Titik Koordinat & Radius Lokasi Absensi — `DEC-002`)
| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations CASCADE` | Tenant owner |
| `code` | `varchar(30)` | Contoh: `LOC-KANTOR-PCNU`; unique `(organization_id, code)` |
| `name` | `varchar(150)` | Nama lokasi (mis. `Kantor PC LP Ma'arif Cilacap`) |
| `address` | `varchar(255) nullable` | Alamat fisik lokasi |
| `latitude` | `decimal(10,7)` | Lintang lokasi (`CHECK -90..90`, mis. `-7.7279890`) |
| `longitude` | `decimal(10,7)` | Bujur lokasi (`CHECK -180..180`, mis. `109.0059130`) |
| `radius_meters` | `integer default 100` | Radius sah dalam meter (`CHECK 10..5000`) |
| `max_gps_accuracy_meters` | `integer default 150` | Batas maksimal toleransi `coords.accuracy` (`CHECK 10..1000`) agar fix WiFi/IP kasar ditolak |
| `require_strict_geofence` | `boolean default true` | Wajib berada dalam radius saat scan |
| `is_default` | `boolean default false` | Penanda lokasi default organisasi |
| `status` | `varchar(30) default 'draft'` | `draft`, `pending_approval`, `active`, `inactive` (PG CHECK) |
| `created_by`, `approved_by`, `approved_at` | `foreignId -> users` / `timestamp` | **Strict `DEC-002`:** `approved_by IS NULL OR created_by IS NULL OR approved_by <> created_by` |

### 2.2 `attendance_shifts` (Master Jam Kerja WIB)
| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations CASCADE` | Tenant owner |
| `code` | `varchar(30)` | Contoh: `SHIFT-REGULER`; unique `(organization_id, code)` |
| `name` | `varchar(120)` | Nama shift |
| `timezone` | `varchar(50) default 'Asia/Jakarta'` | Zona waktu evaluasi jam kerja |
| `work_start_time` | `varchar(8)` (`HH:MM`) | Contoh: `'07:30'` |
| `work_end_time` | `varchar(8)` (`HH:MM`) | Contoh: `'16:00'` |
| `late_grace_minutes` | `smallInteger default 10` | Toleransi keterlambatan (`0..180` menit) |
| `scan_cooldown_minutes` | `smallInteger default 5` | Jeda minimal antar-scan (`1..120` menit) |
| `min_checkout_minutes_after_checkin` | `smallInteger default 30` | Jeda minimal check-in → check-out (`>= 5` menit) |
| `is_default` | `boolean default false` | Shift default organisasi |
| `is_active` | `boolean default true` | Status aktif |
| `created_by`, `updated_by` | `foreignId -> users` nullable | Jejak audit |

### 2.3 `staff_badges` (Kartu ID QR Code Pegawai)
| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations CASCADE` | Tenant owner |
| `staff_profile_id` | `foreignId -> staff_profiles CASCADE` | Pegawai pemilik kartu |
| `badge_uid` | `varchar(40)` | ID acak kartu (`BDG-XXXXXXXX`); unique `(organization_id, badge_uid)` |
| `badge_version` | `smallInteger default 1` | Versi kartu (`>= 1`) |
| `hmac_digest` | `varchar(64)` | HMAC-SHA256 atas `org_id|staff_profile_id|badge_uid|badge_version` |
| `status` | `varchar(20) default 'active'` | `active`, `revoked`, `lost` (PG CHECK) |
| `issued_at`, `expires_at`, `revoked_at` | `timestamp` | Siklus hidup kartu |
| `revocation_reason` | `varchar(255) nullable` | Alasan pencabutan |
| `issued_by`, `revoked_by` | `foreignId -> users` nullable | Jejak audit |

- **Partial Unique Index:** Maksimal 1 baris `'active'` per `(organization_id, staff_profile_id)`.

### 2.4 `attendance_devices` (Perangkat PWA HP Staff / Kiosk — `DEC-002`)
| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations CASCADE` | Tenant owner |
| `device_code` | `varchar(40)` | Unique `(organization_id, device_code)` |
| `device_name` | `varchar(120)` | Nama perangkat (mis. `HP Android Siti`) |
| `device_type` | `varchar(20) default 'personal_pwa'` | `personal_pwa` atau `office_kiosk` (PG CHECK) |
| `bound_staff_profile_id` | `foreignId -> staff_profiles` nullable | Wajib terisi bila `device_type = 'personal_pwa'` (PG CHECK!) |
| `attendance_location_id` | `foreignId -> attendance_locations` nullable | Lokasi wajib perangkat (jika null, mengacu ke lokasi default `active` organisasi) |
| `device_token_hash` | `varchar(64) nullable` | SHA-256 token perangkat rahasia (unik global bila `NOT NULL`) |
| `require_selfie` | `boolean default true` | Wajib auto-foto kamera depan |
| `status` | `varchar(30) default 'pending_approval'` | `pending_approval`, `active`, `revoked` (PG CHECK) |
| `last_seen_at` | `timestamp nullable` | Waktu scan/ping terakhir |
| `created_by`, `approved_by`, `approved_at` | `foreignId -> users` / `timestamp` | **Strict `DEC-002`:** `approved_by IS NULL OR created_by IS NULL OR approved_by <> created_by` |

### 2.5 `attendance_scan_challenges` (Challenge Nonce 1x Pakai Anti-Replay)
| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations CASCADE` | Tenant owner |
| `attendance_device_id` | `foreignId -> attendance_devices CASCADE` | Perangkat peminta |
| `user_id` | `foreignId -> users nullable` | Pengguna login (jika `personal_pwa`) |
| `nonce_hash` | `varchar(64)` | SHA-256 challenge nonce; unique `(organization_id, nonce_hash)` |
| `expires_at` | `timestamp` | Berlaku 90 detik |
| `consumed_at` | `timestamp nullable` | Diisi atomik dengan `lockForUpdate()` saat scan diproses |

### 2.6 `attendance_scan_events` (Log Audit Scan Append-Only + Trigger PostgreSQL)
| Kolom | Tipe & Constraint | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `organization_id` | `foreignId -> organizations CASCADE` | Tenant owner |
| `attendance_period_id` | `foreignId -> attendance_periods` nullable | Periode absensi target |
| `attendance_record_id` | `foreignId -> attendance_records` nullable | Baris `attendance_records` yang dibuat/diperbarui |
| `attendance_location_id` | `foreignId -> attendance_locations` nullable | Lokasi acuan evaluasi geofence |
| `staff_profile_id`, `staff_badge_id`, `attendance_device_id` | `foreignId` nullable | Aktor, kartu, dan perangkat |
| `scan_action` | `varchar(20)` | `check_in`, `check_out`, `rejected` (PG CHECK) |
| `verification_status` | `varchar(20)` | `accepted`, `rejected` (PG CHECK) |
| `rejection_reason` | `varchar(255) nullable` | Kode alasan penolakan (`OUTSIDE_LOCATION_RADIUS`, `GPS_ACCURACY_TOO_LOW`, `LOCATION_REQUIRED`, `REPLAY_CHALLENGE`, `DUPLICATE_SELFIE`, `DEVICE_OWNER_MISMATCH`, `REVOKED_BADGE`, dll.) |
| `scanned_at` | `timestamp` | Waktu scan server |
| `computed_status` | `varchar(20) nullable` | `hadir` / `terlambat` |
| `computed_late_minutes` | `integer default 0` | Menit keterlambatan WIB |
| `snapshot_path`, `snapshot_sha256` | `varchar(255)` / `varchar(64)` nullable | Path file private bukti selfie & SHA-256 |
| `latitude`, `longitude` | `decimal(10,7) nullable` | Koordinat scan |
| `gps_accuracy_meters` | `decimal(8,2) nullable` | Akurasi GPS client |
| `distance_meters` | `decimal(10,2) nullable` | Jarak terhitung server dari titik `attendance_locations` |
| `location_flag` | `varchar(30)` | `inside_radius`, `outside_radius`, `accuracy_rejected`, `not_provided` |
| `ip_address` | `varchar(45) nullable` | IP klien |
| `idempotency_key` | `varchar(100) nullable` | Partial unique `(organization_id, idempotency_key)` |

- **PG Immutability Trigger (`trg_attendance_scan_events_immutable`):** Menolak mutlak `UPDATE` dan `DELETE` (`SQLSTATE P0001`).

### 2.7 Ekstensi Tabel Phase 18 (`P19.1`)
- **`staff_profiles`:** Tambah kolom nullable `default_shift_id -> attendance_shifts NULL ON DELETE` dan `assigned_location_id -> attendance_locations NULL ON DELETE`.
- **`attendance_records`:** Perluas PG CHECK `chk_att_records_source` agar mengizinkan `'barcode_pwa'`.
