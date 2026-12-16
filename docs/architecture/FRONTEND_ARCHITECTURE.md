# FRONTEND ARCHITECTURE & DESIGN SPECIFICATION
## SISTEM KEUANGAN LP MA'ARIF NU PCNU CILACAP

**Document Version:** 1.0.0-REVISED  
**Date:** November 2026  
**Status:** APPROVED FOR IMPLEMENTATION (PHASE 12)  
**Framework:** Vue 3 (Composition API / `<script setup>`) + Vite + TypeScript  

---

## 1. Executive Summary & Tech Stack Decisions

Berdasarkan revisi kebutuhan efisiensi dan performa, arsitektur antarmuka pengguna beralih dari Next.js (SSR) ke **Single Page Application (SPA) ultra-ringan berbasis Vite + Vue 3**. 

Perubahan ini memberikan keuntungan operasional maksimal bagi LP Ma'arif NU PCNU Cilacap:
- **Nol Beban Server Node.js:** Hasil build berupa aset statis murni (`index.html`, `.js`, `.css`) yang disajikan langsung oleh Nginx atau Apache. RAM server VPS sangat hemat (hemat 300MB–1GB RAM).
- **Kecepatan Tinggi di Komputer Standar:** Ukuran core runtime sangat kecil (~16 KB gzipped) dan loading instan di komputer/laptop kantor madrasah.
- **Harmoni Ekosistem:** Vue 3 adalah pasangan alami arsitektur Laravel API dengan dukungan TypeScript penuh.

### Core Technology Stack

| Komponen | Pilihan Teknologi | Keterangan / Keunggulan |
|---|---|---|
| **Build Tool & Runtime** | **Vite + Vue 3** | Compilation super cepat, Hot Module Replacement (HMR) instan, Composition API (`<script setup>`). |
| **Language** | **TypeScript 5.x** | *Type-safety* ketat, sinkron dengan tipe DTO dan Enum backend Laravel. |
| **Styling** | **Tailwind CSS v3/v4** | Utilitas CSS modern dengan palet warna resmi LP Ma'arif NU (*Ma'arif Emerald & Gold*). |
| **Animation Engine #1** | **`@vueuse/motion`** | Animasi fisika pegas (*spring physics*), *staggered entrance*, transisi halaman, dan *micro-interactions* interaktif non-basic. |
| **Animation Engine #2** | **`@formkit/auto-animate`** | Animasi otomatis tanpa konfigurasi rumit untuk mutasi DOM (tabel transaksi, filter list, hapus/tambah baris jurnal). |
| **State Management** | **Pinia** | Store modular, reaktif, ringan, dan terintegrasi penuh dengan Vue DevTools. |
| **Data Fetching** | **TanStack Query Vue (`@tanstack/vue-query`) + Axios** | Auto-caching, deduplikasi request, revalidasi latar belakang, dan penanganan status *loading/error*. |
| **Form & Validation** | **VeeValidate + Zod** | Validasi skema deklaratif yang kuat untuk form jurnal, kuitansi, dan master data. |
| **Icons** | **Lucide Vue Next** | Ikon vektor SVG yang bersih, konsisten, dan modular (*tree-shakable*). |

---

## 2. Animation & Interaction Architecture (Non-Basic Motion Design)

Untuk menghasilkan pengalaman pengguna yang berkelas, mulus, dan tidak kaku (bukan sekadar efek `@keyframes fade-in` standar), antarmuka mengadopsi prinsip desain animasi berbasis **fisika pegas (*spring physics*)** dan **transisi reaktif otomatis**:

```text
+----------------------------------------------------------------------------------------------------+
|                                 SISTEM ANIMASI FRONTEND MA'ARIF                                    |
+----------------------------------------------------------------------------------------------------+

 1. ENTRANCE & PAGE TRANSITIONS (@vueuse/motion)
    - Kartu KPI Dashboard & Widget muncul bertingkat (Staggered Spring: stiffness 250, damping 25)
    - Modal & Dialog meluncur halus dari bawah dengan efek backdrop-blur dinamis.

 2. DOM & LIST MUTATIONS (@formkit/auto-animate)
    - Tabel Transaksi Bank & Jurnal Umum: saat baris disetujui (Approve), baris tersebut
      meluncur keluar (slide-out & collapse) dengan transisi mulus 60 FPS tanpa jeda layout.
    - Penambahan baris Debit/Kredit pada form jurnal majemuk melebar otomatis secara organik.

 3. TACTILE MICRO-INTERACTIONS
    - Tombol Aksi Kritis ("Setujui & Post", "Jurnal Pembalik"): efek tekanan taktil (scale 0.97 on click)
    - Badge Status Periode Fiskal (OPEN/CLOSED): animasi denyut halus (*ambient subtle pulse*).
```

### Konfigurasi Standar Motion (`src/plugins/motion.ts`)
```typescript
export const springPresets = {
  bounce: {
    type: 'spring',
    stiffness: 300,
    damping: 20,
    mass: 0.8,
  },
  smooth: {
    type: 'spring',
    stiffness: 200,
    damping: 25,
    mass: 1.0,
  },
  cardStagger: (index: number) => ({
    initial: { opacity: 0, y: 24, scale: 0.98 },
    enter: { 
      opacity: 1, 
      y: 0, 
      scale: 1,
      transition: {
        delay: index * 40,
        type: 'spring',
        stiffness: 220,
        damping: 22,
      }
    }
  })
};
```

---

## 3. Desain Visual & Identitas LP Ma'arif NU

Aplikasi menggunakan palet warna khas Lembaga Pendidikan Ma'arif NU PCNU Cilacap:

| Token Warna | Nilai Hex | Penggunaan UI |
|---|---|---|
| **Maarif Green (Primary)** | `#15803d` (Green 700) | Sidebar aktif, tombol aksi utama, header kartu penting. |
| **Maarif Deep (Brand)** | `#14532d` (Green 900) | Topbar navigasi, badge institusi resmi. |
| **Maarif Gold / Accent** | `#d97706` (Amber 600) | Highlight status piutang parsial, ikon peringatan, aksen bintang. |
| **Surface Neutral** | `#f8fafc` (Slate 50) | Latar belakang aplikasi (sejuk di mata untuk penggunaan seharian). |
| **Card & Container** | `#ffffff` | Kontainer data dengan border tipis `#e2e8f0` dan bayangan lembut (*soft shadow*). |
| **Debit Indicator** | `#0284c7` (Sky 600) | Label & kolom Debit Bank / Jurnal. |
| **Credit Indicator** | `#16a34a` (Emerald 600) | Label & kolom Kredit Bank / Jurnal. |

---

## 4. Struktur Direktori Proyek Frontend (`/frontend`)

```text
frontend/
├── index.html
├── package.json
├── vite.config.ts
├── tsconfig.json
├── tailwind.config.ts
├── src/
│   ├── main.ts                     # Inisialisasi Vue, Pinia, Motion, Router
│   ├── App.vue                     # Root layout & global toast notifications
│   ├── assets/
│   │   ├── css/main.css            # Tailwind directives & custom utilities
│   │   └── images/                 # Logo LP Ma'arif NU Cilacap
│   ├── components/
│   │   ├── ui/                     # Komponen atomik (Button, Input, Modal, Badge, Dropdown)
│   │   ├── layout/                 # Sidebar, AppHeader, TenantIndicator, FiscalPeriodBadge
│   │   ├── accounting/             # JournalEntryTable, DebitCreditBalanceBar, COATree
│   │   └── transactions/           # BankUploadDropzone, TransactionReviewCard, PairingBadge
│   ├── composables/
│   │   ├── useAuth.ts              # Login, logout, user permissions, switch organization
│   │   ├── usePostingWorkflow.ts   # Maker-checker approve, reject, reversal
│   │   └── useMoney.ts             # Format Rupiah fixed-point (IDR)
│   ├── services/
│   │   ├── api.ts                  # Axios client terkonfigurasi Sanctum & Interceptors
│   │   └── endpoints.ts            # URL API kanonikal (/api/v1/...)
│   ├── stores/
│   │   ├── authStore.ts            # State user aktif, roles, permissions, token
│   │   ├── tenantStore.ts          # State organisasi & periode fiskal aktif
│   │   └── notificationStore.ts    # Alert toast & exception banner
│   ├── router/
│   │   └── index.ts                # Vue Router dengan Middleware Auth & RBAC
│   └── views/
│       ├── auth/LoginView.vue
│       ├── dashboard/DashboardView.vue
│       ├── master/
│       │   ├── AccountListView.vue (COA Tree)
│       │   ├── BankAccountListView.vue
│       │   └── CounterpartyListView.vue (Kamus Madrasah)
│       ├── bank/
│       │   ├── StatementImportView.vue (Drag & Drop Excel)
│       │   └── BankTransactionListView.vue
│       ├── classification/
│       │   ├── UnclassifiedQueueView.vue
│       │   └── SuggestionReviewView.vue
│       ├── posting/
│       │   ├── PendingPostingView.vue (Maker-Checker Queue)
│       │   ├── TransferQueueView.vue
│       │   └── UnappliedCashQueueView.vue
│       └── journal/
│           ├── JournalListView.vue (General Ledger Explorer)
│           └── JournalDetailModal.vue
```

---

## 5. Rencana Pelaksanaan Bertahap (Phase 12 Staging)

Sesuai strategi yang disepakati:

### Batch 1: Fitur yang Backend-nya Sudah Siap (Phase 1–7)
1. **Scaffolding Proyek:** Inisialisasi Vite + Vue 3 + Tailwind + Motion + Pinia.
2. **Autentikasi & Shell Layout:** Halaman Login, Sidebar hijau Ma'arif, Header pengguna, dan Guard rute.
3. **Master Data:** Tampilan interaktif COA (pohon akun berjenjang) dan daftar rekening bank BRI.
4. **Bank Statement Ingestion:** Halaman upload Excel rekening koran dengan animasi progress dan verifikasi fingerprint.
5. **Review & Maker-Checker Workspace:** Antrean persetujuan transaksi dengan kartu geser (*swipe/card actions*), dialog konfirmasi persetujuan, dan buku jurnal umum yang imutabel.

### Batch 2: Integrasi Lanjutan (Menunggu Phase 8–11 Backend)
1. **Modul Piutang Madrasah (Phase 8):** Form terbit tagihan, modal alokasi cicilan cash/transfer, dan tabel *aging schedule*.
2. **Modul Alokasi Dana (Phase 9):** Pemantauan komitmen dan realisasi dana terikat per program.
3. **Rekonsiliasi Bank (Phase 10):** Workspace pencocokan mutasi bank 3 rekening vs buku besar.
4. **Viewer Laporan Keuangan (Phase 11):** Penampil 12 laporan keuangan dengan filter dinamis dan ekspor PDF/Excel.

---
*Dokumen ini menjadi acuan tunggal arsitektur frontend Sistem Keuangan LP Ma'arif NU PCNU Cilacap.*
