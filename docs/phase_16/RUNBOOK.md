# PRODUCTION OPERATIONS & DISASTER RECOVERY RUNBOOK — v1.0.0-rc1
## Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Dokumen Wajib Phase 16 (`IMPLEMENTATION_PLAN.md` §18)**  
**Target Stack:** Nginx (TLS/SPA) + PHP 8.3 FPM + Laravel 13 + PostgreSQL 16.11 + Vue 3 SPA (`dist/`)  
**Timezone Operasional:** `Asia/Jakarta` (WIB / UTC+07:00)

---

## 1. Arsitektur Produksi & Topologi Layanan

```
Browser SPA ──HTTPS──▶ Nginx (TLS 1.2/1.3, HSTS, SPA fallback + proxy /api)
                           ├──▶ Static Assets: frontend/dist/
                           └──▶ PHP 8.3-FPM: backend/public/index.php
                                    ├──▶ PostgreSQL 16.11 (maarif_keuangan, 56 tabel, 8 triggers)
                                    ├──▶ Database Queue + Failed Jobs (Supervisor worker)
                                    └──▶ Laravel Scheduler Cron (* * * * *)
```

---

## 2. SOP Deployment Awal & Cutover Produksi

### 2.1 Persiapan Environment Backend & Frontend
1. Salin [backend/.env.example](file:///d:/apss-source/Keuangan%20maarif/backend/.env.example) menjadi `backend/.env` pada server produksi dan isi rahasia unik (`APP_KEY`, `DB_PASSWORD`, serta opsional `GEMINI_API_KEY`).
2. Pastikan parameter wajib produksi aktif:
   - `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<domain-resmi>`
   - `DB_CONNECTION=pgsql`, `DB_DATABASE=maarif_keuangan`
   - `TRUSTED_PROXIES=<IP reverse proxy / 127.0.0.1>`, `SECURITY_HSTS_ENABLED=true`
   - `CORS_ALLOWED_ORIGINS=https://<domain-resmi>`, `SANCTUM_TOKEN_EXPIRATION=480`
   - `LOG_CHANNEL=json_structured`
3. Build backend & frontend:
   ```bash
   cd backend
   composer install --no-dev --optimize-autoloader
   php artisan key:generate --force
   php artisan migrate --force
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache

   cd ../frontend
   npm ci
   npm run build
   ```
4. Provisi **3 akun operasional resmi** (`Ketua`, `Sekretaris`, `Staff Keuangan`) dan nonaktifkan 5 akun demo lama tanpa menghapus riwayat FK/audit:
   ```bash
   cd backend
   php artisan maarif:users:provision-operational --deactivate-legacy --password='<SANDI_AWAL_KUAT>' --reset-passwords
   ```
   *(Instruksikan masing-masing pengguna — Ketua, Sekretaris, dan Staff Keuangan — untuk segera mengganti kata sandinya secara mandiri melalui menu **Pengaturan -> Profil -> Ubah Kata Sandi Akun** (`POST /api/v1/auth/change-password`).)*
5. Jalankan **Release Preflight Strict Mode** sebelum membuka akses user:
   ```bash
   cd backend
   php artisan maarif:db:backup --label=pre_cutover --prune
   php artisan maarif:release:preflight --strict-prod --json
   ```
   Pastikan output menghasilkan `"status": "ready"` (exit code `0`, termasuk `strict_no_default_passwords: true`).

### 2.2 Konfigurasi Referensi Nginx (SPA + Laravel PHP-FPM + Security Headers)
```nginx
server {
    listen 443 ssl http2;
    server_name keuangan.maarif-cilacap.example;

    # TLS certificates managed via Certbot / ACME
    client_max_body_size 12M; # Selaras batas upload BankImportService (10 MB + overhead)

    root /var/www/keuangan-maarif/frontend/dist;
    index index.html;

    location /api/ {
        try_files $uri /index.php?$query_string;
    }

    location = /index.php {
        root /var/www/keuangan-maarif/backend/public;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
        include fastcgi_params;
        fastcgi_param HTTP_X_FORWARDED_PROTO $scheme;
        fastcgi_param HTTP_X_FORWARDED_FOR $proxy_add_x_forwarded_for;
    }

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```
*(Catatan: Header keamanan HTTP seperti `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `CSP`, `Cache-Control: no-store`, dan `Strict-Transport-Security` sudah disuntikkan otomatis oleh `SecurityHeadersMiddleware`.)*

### 2.3 Konfigurasi Supervisor (Queue Worker) & Cron (Scheduler)
- **Supervisor (`/etc/supervisor/conf.d/maarif-worker.conf`):**
  ```ini
  [program:maarif-worker]
  command=php /var/www/keuangan-maarif/backend/artisan queue:work database --sleep=3 --tries=3 --timeout=120 --max-time=3600
  user=www-data
  autostart=true
  autorestart=true
  stopwaitsecs=130
  redirect_stderr=true
  stdout_logfile=/var/log/supervisor/maarif-worker.log
  ```
- **Crontab (`www-data`):**
  ```cron
  * * * * * cd /var/www/keuangan-maarif/backend && php artisan schedule:run >> /dev/null 2>&1
  ```
  Jadwal otomatis di [routes/console.php](file:///d:/apss-source/Keuangan%20maarif/backend/routes/console.php):
  - `02:00 WIB` harian: `php artisan maarif:db:backup --prune`
  - `03:00 WIB` setiap Minggu: `php artisan maarif:queue:prune-failed --hours=168`

---

## 3. Monitoring & Pemeriksaan Kesehatan Rutin

| Titik Pantau | Perintah / Endpoint | Ekspektasi Normal |
| :--- | :--- | :--- |
| **Liveness API Publik** | `GET /api/v1/health` | HTTP `200`, `{"status":"ok","checks":{"database":"ok"}}` tanpa kebocoran env |
| **System Health Admin/Audit** | `GET /api/v1/admin/system-health` (Bearer `SUPER_ADMIN` / `SEKRETARIS` / `KETUA`) | PostgreSQL OK, migrasi `>= 56`, disk free sehat, `failed_jobs = 0`, periode aktif tampil |
| **Queue Health CLI** | `php artisan maarif:queue:health --json` | `status: "healthy"`, `pending_jobs = 0`, `failed_jobs = 0`, exit code `0` |
| **Preflight Berkala** | `php artisan maarif:release:preflight --strict-prod --json` | `status: "ready"`, varians GL `0.00`, backup terbaru SHA-256 valid |
| **Log JSON Terstruktur** | `backend/storage/logs/maarif-structured-*.log`, `security-*.log`, `jobs-*.log` | Retensi 30d/90d/30d; pantau alert `401`/`403`/`429` dan `BACKGROUND_JOB_FAILED` |

---

## 4. SOP Backup, Verifikasi & Disaster Recovery (RTO/RPO)

### 4.1 Target & Bukti Terukur
- **RPO (Recovery Point Objective):** Maksimal `24 jam` dari backup harian `02:00 WIB` (dapat diturunkan dengan menjalankan `maarif:db:backup` sebelum operasi batch besar).
- **RTO Terukur (Baseline `P15.7` pada `maarif_keuangan`):** **`3.894 ms` (~3,9 detik)** untuk `pg_restore`, total verifikasi + cleanup `6.843 ms`.
- **Kebijakan Retensi GFS (`config/backup.php`):** `14` hari harian, `8` minggu mingguan (Minggu), `12` bulan bulanan (tanggal 1), minimum `3` backup terbaru selalu disimpan (`BACKUP_RETENTION_MIN_KEEP=3`).
- **Rekomendasi Off-Site:** Sinkronkan seluruh isi `backend/storage/app/private/backups/postgresql/` (`.dump`, `.sha256`, `.manifest.json`) terenkripsi ke storage off-site setelah backup `02:00 WIB`.

### 4.2 Verifikasi & Mandatory Restore Drill Berkala
```bash
cd backend
# 1. Verifikasi checksum file dump tanpa menyentuh PostgreSQL
php artisan maarif:db:backup --verify-only=storage/app/private/backups/postgresql/<nama_file>.dump --json

# 2. Jalankan Restore Drill terisolasi (otomatis membuat DB maarif_drill_* lalu menghapusnya kembali)
php artisan maarif:db:restore-drill --json
```
*(Pengaman keras: `PostgresRestoreDrillService` menolak menimpa `maarif_keuangan`, `maarif_keuangan_test`, `postgres`, `template0`, `template1` dan menolak dump jika checksum SHA-256 tidak cocok.)*

### 4.3 Prosedur Pemulihan Bencana (*Full Database Restore* Saat Darurat)
1. Aktifkan mode pemeliharaan Laravel agar tidak ada transaksi masuk: `php artisan down --retry=60`.
2. Hentikan queue worker: `sudo supervisorctl stop maarif-worker`.
3. Pastikan file `.dump` lolos verifikasi: `php artisan maarif:db:backup --verify-only=<dump_path> --json`.
4. Jalankan restore drill terlebih dahulu ke database sementara (`maarif:db:restore-drill --dump=<dump_path>`) untuk memastikan `trial_balance_variance = "0.00"` dan `8/8` trigger utuh.
5. Buat database target baru / bersihkan koneksi pada DB pemulihan, lakukan `pg_restore --no-owner --no-privileges --exit-on-error --dbname=maarif_keuangan_restored <dump_path>`, alihkan DB setelah verifikasi `maarif:release:preflight`, lalu nyalakan worker & `php artisan up`.

---

## 5. SOP Operasional Akuntansi Bulanan & Penanganan Insiden

### 5.1 Checklist Tutup Buku Bulanan (`FiscalPeriodService::closePeriod()`)
1. Pastikan seluruh mutasi bank (`BankImport`) periode berjalan sudah berstatus terklasifikasi dan diposting melalui Maker (`OPERATOR`) -> Checker (`APPROVER`).
2. Pastikan seluruh **Rekonsiliasi Bank** (`Kas 1110`, `Giro 308`, `Giro 304`, `Tabungan 538`) berstatus `completed` dengan selisih `Rp 0,00`.
3. Verifikasi rekonsiliasi subledger **Piutang (`1210`)** dan **Dana (`21xx`)** terhadap GL melalui halaman `/reports` (`unexplained_variance = 0.00`).
4. Buat backup pra-tutup buku: `php artisan maarif:db:backup --label=pre_close_YYYYMM`.
5. Jalankan tutup periode melalui menu `/periods` (atau `POST /api/v1/fiscal-periods/{id}/close`). Bila membutuhkan pembukaan kembali karena koreksi resmi, hanya role berizin (`period.reopen`) yang dapat membuka periode dan tercatat otomatis di `audit_logs`.

### 5.2 Playbook Penanganan Insiden Cepat

| Gejala Insiden | Kemungkinan Penyebab | Langkah Mitigasi Segera |
| :--- | :--- | :--- |
| **HTTP `429 Too Many Requests` muncul di login/ekspor** | Batas rate limit terlewati (`auth-login` 10/m, `bank-import` 15/m, `batch-mutation` 20/m, `report-export` 30/m) | Cek `security-*.log` (IP & `user_id`); tunggu jendela `Retry-After` atau sesuaikan `RATE_LIMIT_*_PER_MIN` jika kebutuhan sah meningkat |
| **Upload `.xlsx` ditolak `422`** | File melebihi 10 MB, mengandung macro `vbaProject.bin`, XXE `<!DOCTYPE>`, atau sheet `RINCIAN MAKMUR` (`R14/L3`) | Bersihkan workbook (hapus macro dan hapus sheet `RINCIAN MAKMUR` sesuai ketetapan `L3`) sebelum unggah ulang |
| **`maarif:queue:health` melaporkan `unhealthy`** | Job gagal di `failed_jobs` atau worker mati | Cek detail `recent_failed` & `jobs-*.log`, perbaiki akar masalah, retry (`php artisan queue:retry <uuid>`), dan pastikan `maarif-worker` aktif |
| **Period Close ditolak sistem (`422`)** | Rekonsiliasi bank belum selesai atau selisih tie-out subledger `1210`/`21xx` vs GL | Periksa detail `blocking_details` pada respons API / UI `/periods`, selesaikan sesi rekonsiliasi yang tertunda |
| **Jurnal `posted` salah nominal/akun** | Kesalahan klasifikasi pra-posting | **Dilarang edit DB langsung** (diblokir trigger PG `8/8`). Gunakan fitur resmi **Reversal (`POST /api/v1/journal-entries/{id}/reverse`)** lalu buat jurnal koreksi via Maker-Checker |
