# P19.6 IMPLEMENTATION REPORT — PWA SHELL & LAYAR SCANNER MOBILE `/pwa-absensi`
## Phase 19 — Aplikasi Absensi Staff PWA (QR Code Kartu ID + Auto-Foto Kamera + Strict Geofencing)
### Sistem Keuangan LP Ma’arif NU PCNU Cilacap

**Subfase:** `P19.6` (`V-P19-13` bagian PWA)  
**Status:** **`PASS`**  
**Tanggal:** 2026-12-17  
**Acuan:** [PHASE_19_API_AND_RBAC_CONTRACT.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/PHASE_19_API_AND_RBAC_CONTRACT.md), [PHASE_19_IMPLEMENTATION_ROADMAP.md](file:///d:/apss-source/Keuangan%20maarif/docs/phase_19/PHASE_19_IMPLEMENTATION_ROADMAP.md)

---

## 1. Ringkasan Eksekusi `P19.6`

Subfase **`P19.6`** membangun aplikasi PWA mobile-first pada rute **`/pwa-absensi`** dengan decoder QR 100% offline (`jsqr`):
- **PWA Manifest & Static-Shell Service Worker:** [manifest.webmanifest](file:///d:/apss-source/Keuangan%20maarif/frontend/public/manifest.webmanifest) (`start_url: /pwa-absensi`, `display: standalone`) + [sw.js](file:///d:/apss-source/Keuangan%20maarif/frontend/public/sw.js) yang **hanya men-cache aset statis (`/assets/*`, `manifest.webmanifest`, `favicon.svg`)** serta mutlak meneruskan seluruh `/api/*`, token, & snapshot langsung ke jaringan tanpa caching.
- **Layar Scanner `/pwa-absensi` ([PwaAttendanceScannerView.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/payroll/PwaAttendanceScannerView.vue)):**
  - Jam WIB `Asia/Jakarta` real-time + tombol pasang PWA (`beforeinstallprompt`).
  - Pairing satu kali `X-Device-Token` (`MDEV-...`) & pelepasan pairing.
  - Evaluasi GPS geofencing real-time (`evaluateClientGeofence`) menampilkan jarak meter & akurasi vs lokasi aktif kantor serta memblokir tombol scan jika GPS tidak tersedia / akurasi rendah / di luar radius.
  - Alur 2 kamera aman: kamera belakang (`facingMode: 'environment'` + `jsQR`) → `stopMediaStream()` melepas track kamera belakang → jeda `250ms` → auto-capture kamera depan live (`facingMode: 'user'`, **tanpa `<input type="file">`**) + fallback tombol 1-ketuk → POST `/challenge` → POST `/scan`.
- **Navigasi & Redirect Otomatis `STAFF_ABSENSI`:** [navigation.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/router/navigation.ts) (`14` menu) & [router/index.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/router/index.ts) mengarahkan role `STAFF_ABSENSI` langsung ke `/pwa-absensi`.

---

## 2. Daftar Perubahan File

| Kategori | File | Ringkasan Perubahan |
| :--- | :--- | :--- |
| **Dependencies** | [package.json](file:///d:/apss-source/Keuangan%20maarif/frontend/package.json), `frontend/package-lock.json` | Tambah `jsqr` untuk decoding QR offline via `CanvasRenderingContext2D` |
| **PWA Shell** | [manifest.webmanifest](file:///d:/apss-source/Keuangan%20maarif/frontend/public/manifest.webmanifest), [sw.js](file:///d:/apss-source/Keuangan%20maarif/frontend/public/sw.js), [index.html](file:///d:/apss-source/Keuangan%20maarif/frontend/index.html), [main.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/main.ts) | Manifest PWA standalone & registrasi Service Worker static-shell only |
| **Types & API** | [auth.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/types/auth.ts), [admin.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/types/admin.ts), [payroll.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/types/payroll.ts), [endpoints.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/endpoints.ts), [payrollApi.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/payrollApi.ts) | Kontrak TypeScript, role `STAFF_ABSENSI`, & helper API PWA/lokasi/kartu/perangkat |
| **UI & Routing** | [geofence.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/utils/geofence.ts), [PwaAttendanceScannerView.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/payroll/PwaAttendanceScannerView.vue), [navigation.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/router/navigation.ts), [router/index.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/router/index.ts) | Utilitas Haversine klien, layar mobile-first `/pwa-absensi`, & navigasi `14` item |
| **Tests** | [pwaScanner.spec.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/tests/unit/pwaScanner.spec.ts), [operationalRoles.spec.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/tests/unit/operationalRoles.spec.ts) | Uji geofence Haversine, isolasi navigasi `STAFF_ABSENSI`, & kelengkapan menu RBAC |

---

## 3. Bukti Verifikasi & Kualitas

| Gate / Verifikasi | Hasil Terukur |
| :--- | :--- |
| **TypeScript (`vue-tsc --noEmit`)** | **`PASS` — `0` errors** |
| **Vitest Unit & Component Suite (`npm run test`)** | **`PASS` — `15/15` files (`51/51` tests PASS)** |
| **Vite Production Build (`npm run build`)** | **`PASS` — `1,947` modules transformed (`7.29s`)** |

---

## 4. Verdict `P19.6`

**`PASS`** — Seluruh gerbang **`P19.6`** terpenuhi dan siap berlanjut ke **`P19.7`** (Panel admin koordinat lokasi *"Ambil Koordinat Saya Sekarang"*, shift WIB, Kartu QR PDF, perangkat `DEC-002`, audit feed foto selfie di `/payroll`, & audit RYUX).
