# PHASE 12 DESIGN SYSTEM & NAVIGATION ARCHITECTURE
## Penyelarasan Penuh Visual, Komponen, Hover & Animasi ke Target Referensi REA Embrix (Domain 100% Keuangan LP Ma'arif NU)

**Evidence Sources (Inspeksi Ulang REA pada `https://demo.codeandchill.store/embrix/`):**
- **Capture Scenario & Script Export REA:** `ev_b50ceb1d69236f04f9c9dca8f4ab2226bd1fdd3aaa3379ef2ebf3510ff5020bd` (`rea capture-browser-scenario`) & `ev_fa76ee455a07dd185f227513cb49123ad21457793232a8a9fc2ba36d093af545` (`rea export-web-scripts`), plus analisis AST JS (`rea analyze-javascript-application`).
- **Ekstraksi Langsung Aset Produksi Embrix:** `index.html` (`data-theme="dark"` default), `index-C_g9Ff4o.css` (`3.414` baris terformat), `dashboard-Cis5Lv2D.css`, `transactions-Dno5zA5n.css`, `invoices-DzctIpz8.css`, `settings-D9BdIPEb.css`, `kit-gotUluOu.js`, `index-CVbyyPv0.js`, `charts-BdtvX0Ft.js`, `dashboard-B689wYmq.js`, font `urbanist-latin.woff2`.
- **Tangkapan Layar Visual & Metrik `getComputedStyle`:** Dark Mode (`embrix-dash-dark-1280.png`, `embrix-tx-dark-1280.png`, `embrix-drawer-dark-1280.png`, `embrix-finder-dark-1280.png`, `embrix-login-dark-1280.png`, tablet `768px`, mobile `390px`), Light Mode (`embrix-dash-light-1280.png`, `embrix-tx-light-1280.png`, `embrix-drawer-light-1280.png`, `embrix-analytics-light-1280.png`, `embrix-invoices-light-1280.png`, `embrix-appearance-light-1280.png`).

---

## 1. Audit Selisih Konkret (Implementasi Sebelumnya vs Target Embrix)

| Aspek | Kondisi Sebelumnya (`P12.1–P12.8` Awal) | Target Aktual Embrix (Measured REA) | Penyelarasan yang Diterapkan |
| :--- | :--- | :--- | :--- |
| **Default Theme Mode** | Light Mode (`#f4f7f5`) sebagai default `index.html` & `useTheme.ts` | **`data-theme="dark"` sebagai default** (`index.html` L3), dengan Light Mode toggle via `.tbtn.ts` | Ubah default `index.html` & `useTheme.ts` ke `'dark'` + anti-FOUC inline theme script + dukungan penuh toggle Dark ↔ Light. |
| **Palet Warna Utama** | Forest Green (`#0f291e`), Emerald (`#15803d`), Gold (`#d97706`) | **Dark Obsidian (`#0c0c0b`/`#141312`/`#1f1e1d`), Light Stone (`#f2f0ed`/`#fcfbfb`/`#f5f4f3`), Ember (`#ff5b1f`, hover `#eb5419`, ink `#1a0d06`, soft `#fce8e1`/`#47291d`)** | Ganti 100% palet ke token CSS Embrix (Dark + Light) lengkap dengan status colors (`--good`, `--warn`, `--bad`, `--info`, `--live`) & `--h-peach..--h-slate` hue tiles. |
| **Tipografi** | `Plus Jakarta Sans` + `JetBrains Mono` | **`"Urbanist", system-ui, sans-serif`** (`urbanist-latin.woff2`, weight `400..700`), `tabular-nums`, skala `--fs-xs..--fs-display` | Bundling lokal `urbanist-latin.woff2` + set `--font-sans`/`--font-head`/`--font-mono` ke `Urbanist` + skala ukuran Embrix (tetap `>= 12px` untuk WCAG/RX-A11Y-02). |
| **Hero Card** | Gradasi hijau 3-stop dengan teks putih & aksen kuning | **Solid `--accent` (`#ff5b1f`), teks gelap `#1a0d06` (7.45:1), ikon box putih `#ffffff`, grid `26×26px` top-right putih `#ffffff29` & ambient pulse `#fff3`, badge `#ffffffe0`, footer `#ffffff29` hover `#ffffff42`** | Selaraskan `.acct.hero` 100% ke Embrix di `main.css` & `AppCard.vue`. |
| **Kartu KPI & Rekening** | Judul KPI biasa tanpa tombol `•••` atau icon box gelap | **`.acct--card` dengan `.acct__ico` (`40×40px`, `bg: var(--ink)`, `color: var(--card)`), tombol `.acct__more`, `.acct__foot` ber-chevron, `.wcard` 2×2 `bg: var(--card-2)` + `.meter` animasi `scaleX`** | Selaraskan `DashboardView.vue` & `WalletBalanceGrid.vue` ke struktur & hover visual `.acct--card` + `.wcard`. |
| **Cash Flow Bar Chart** | 4 batang horizontal-spaced sederhana tanpa bar garis keluar & active slide tooltip | **`.fb` vertical columns (`clipPath` inset `0.07s` stagger), `.fb__col.is-partial` hatched pattern, `.fb__out` bar garis keluar, active `.fb__hot` `#ff5b1f` yang meluncur `0.55s` + dashed white line + `.fb__cap` dot + floating `.fb__tip`** | Rebuild visual `CashFlowChart.vue` mengikuti komponen `_` (`charts-BdtvX0Ft.js`) dengan data 100% dari API `fetchCashFlowReport`. |
| **Shell, Tablet & Mobile** | Hamburger drawer tanpa rail tablet atau bottom tabbar | **Tablet `761..1279px` → `82px` icon rail + `.tip` hover; Mobile `<=760px` → floating frosted `.tabbar` (`radius 24px`) dengan ember `.tabbar__pill` slider** | Implementasikan tablet icon rail + `.tip` & mobile floating `.tabbar` + sheet "Semua Menu" untuk 10 modul Ma'arif di `AppShell.vue` & `AppSidebar.vue`. |
| **Underline Tabs & Chips** | Segment/tombol tab standar tanpa animated underline line | **`.tabs` + `.tabs__line` `#ff5b1f` (`3px`, elastic `moveElasticPill` `lineOnly: true`) + `.badge` counter** | Tambahkan komponen/dukungan underline `tabs` dengan `moveElasticPill` & chip `.chip` / `.receipt` di drawer. |
| **Theme Switcher & Login** | Toggle theme instan 950ms tanpa animasi ikon; Login card centered tunggal | **`.tbtn.ts` dengan GSAP Sun/Moon cross-rotation (`0.9s expo.out`) + radial ripple `1200ms`; `.signin` 2-kolom split card (`signin__art` + `signin__card` `radius 26px`)** | Implementasikan `useTheme.ts` (`1200ms`), animasi `.ts__sun`/`.ts__moon` di `AppHeader.vue`, dan layout `.signin` di `LoginView.vue`. |
| **Hover & Koreografi Gerak** | Duration campuran (`0.78s–1.05s`, tidak ada stagger list keluar/masuk tabbar/drawer mobile) | **GSAP exact params: `po=1.5` (`0.95s*1.5` cards, `0.85s*1.5` `back.out(1.15)` tiles), `moveElasticPill` (`0.36/0.55/0.45s`), Drawer (`0.6s expo.out` / close `0.32s power3.in` + stagger `.drawer__body > *`), Modal (`0.5s back.out(1.5)` dari origin klik), Popover (`0.4s back.out(2)`), Finder (`0.45s back.out(1.6)`), Magnetic (`0.5s quickTo` `*0.2/*0.28`), Lift (`-4px`, `0.45s`), Press & Icon Bounce (`0.55s back.out(3)`), Toast (`0.5s back.out(1.8)`)** | Selaraskan seluruh parameter di `motion.ts`, `useMotionEffects.ts`, `AppDrawer.vue`, `AppModal.vue`, `CommandFinder.vue`, `AppButton.vue`, `ToastContainer.vue`, dengan guard `prefers-reduced-motion: reduce`. |

---

## 2. Sistem Token Warna Measured Embrix (`index-C_g9Ff4o.css`)

| Token CSS | Dark Mode (Default) | Light Mode | Peran Semantik UI |
| :--- | :--- | :--- | :--- |
| `--side` / `--side-2` / `--side-3` | `#0c0c0b` / `#23221f` / `#1a1917` | `#131211` / `#2a2825` / `#201f1d` | Latar Sidebar, Topbar, Tombol Topbar |
| `--side-ink` / `--side-muted` / `--side-line` | `#f3f2f1` / `#b7b3ae` / `#2f2d2b` | `#f3f2f1` / `#b7b3ae` / `#363430` | Teks, label nav inaktif, & hairline frame gelap |
| `--bg` | `#141312` | `#f2f0ed` | Latar `.stage` di dalam frame rounded `22px` |
| `--card` / `--card-2` / `--card-3` / `--well` | `#1f1e1d` / `#292826` / `#f2f0ee0d` / `#32312f` | `#fcfbfb` / `#f5f4f3` / `#1b18130d` / `#ebeae7` | Permukaan kartu, sub-kartu, hover table/well |
| `--ink` / `--ink-2` / `--muted` | `#f2f0ee` / `#d2cfcb` / `#a9a49e` | `#1b1813` / `#433e37` / `#696259` | Teks utama, sekunder, dan label bantu (`>= 4.5:1`) |
| `--line` / `--line-2` / `--track` | `#f2f0ee13` / `#f2f0ee24` / `#f2f0ee12` | `#1b181317` / `#1b181329` / `#1b181314` | Border kartu `1px`, divider, dan track meter |
| `--accent` / `--accent-hi` / `--accent-ink` | `#ff5b1f` / `#eb5419` / `#1a0d06` | `#ff5b1f` / `#eb5419` / `#1a0d06` | Hero card, tombol utama (hover `#eb5419`), ink kontras 7.45:1 |
| `--accent-soft` / `--accent-text` | `#47291d` / `#ff5b1f` | `#fce8e1` / `#c74718` | Fokus ring input, link teks aksen WCAG AA |
| `--good` / `--warn` / `--bad` / `--info` | `#6fd18d` / `#f2c062` / `#ff8f9c` / `#93bdf0` | `#23703a` / `#7a5200` / `#b0293d` / `#1f5a96` | Status akuntansi (Kredit/Posted, Pending, Error/Reversal, Debet) |
| `--h-peach .. --h-slate` (`-m`, `-d`) | `oklch(32%..84% ...)` | `oklch(44%..91% ...)` | Tile kategori berwarna & avatar monogram counterparty |

---

## 3. Struktur Menu & Invarian Akuntansi (100% Tetap Keuangan Ma'arif)

Susunan **4 Grup / 10 Modul Operasional & Pelaporan Resmi + Halaman Pengaturan (`/settings`)** pada `frontend/src/router/navigation.ts`, seluruh kontrak `/api/v1/*`, guard **RBAC 7 Role**, kalkulasi **String `DECIMAL(18,2)` + `BigInt` (`useMoney.ts`)**, segregasi **Maker-Checker (`DEC-002`)**, blokir akun kontrol **`21xx` (`AD-F05`)**, label **Debet Bank (Keluar) vs Kredit Bank (Masuk)**, dan larangan **`RINCIAN MAKMUR` (`R14/L3`)** tetap dipertahankan tanpa perubahan sedikit pun.

---

## 4. Spesifikasi Halaman Pengaturan (`/settings`) Measured Embrix

Diekstrak dari `settings-D9BdIPEb.css`, `settings-D_fXlvS3.js`, dan `index-CVbyyPv0.js`:

### 4.1 Tab Resmi Keuangan Ma'arif (Zero Tab/Fitur Fiktif Embrix)
1. **Tampilan (`appearance`):** Kontrol penuh real-time dengan 2-kolom `.appear` (`1.5fr 1fr`, responsif `<= 1180px` preview pindah ke atas, `<= 760px` preview ringkas sticky) dan kartu **PREVIEW** lengket (`top: calc(var(--top-h) + 16px)`):
   - **Theme:** `Light | Dark (Default) | System` (radial `ViewTransition` ripple `1200ms`).
   - **Palette Presets:**
     - **Ember (Default):** Primary `#ff5b1f`, Secondary `#c9bfb3`
     - **Lagoon:** Primary `#14b8a6`, Secondary `#8fb8e8`
     - **Cobalt:** Primary `#4d8dff`, Secondary `#e6b45a`
     - **Lime:** Primary `#a3d63a`, Secondary `#5fbf9a`
     - **Marigold:** Primary `#f2a922`, Secondary `#d9775b`
     - **Ma'arif Hijau (Opsional Kurasi):** Primary `#15803d`, Secondary `#d97706`
   - **Primary / Secondary & Frame Pickers:** Input hex + native swatch ring `.colorrow__sw`, validasi hex `^#[0-9a-f]{6}$`, serta **live WCAG contrast warning** di bawah Primary apabila `contrastRatio(--accent, --card) < 3 && contrastRatio(--accent, --bg) < 3`.
   - **Background Presets (Tint) + Own Background:** `Paper` (`#f3f1ee`), `Stone` (`#e4e6e3`), `Sand` (`#f1dfc0`), `Sage` (`#d3ead3`), `Mist` (`#d2e3f3`), `Clay` (`#f1d6ca`), serta color picker kustom — diturunkan ke `--bg`, `--card`, `--card-2`, `--well`, `--side`, `--side-2`, `--side-3`, `--muted` melalui fungsi HSL & WCAG solver dinamis yang sama persis dengan Embrix (`useTheme.ts`).
   - **Text size:** `S (0.9)` · `M (1.0)` · `L (1.12)` · `XL (1.25)`.
   - **Glow:** Range `0..30%` step `5%` (`--glow: 0 8px (12+glow)px rgba(accent, glow/30*0.8)`).
   - **Heading font:** `Urbanist | Oswald` (`--font-head`, Oswald dimuat aman dengan font-family fallback tanpa memblokir rendering).
   - **Style:** `Solid | Glass` (`data-surface`).
   - **Roundness:** Range `0..20px` step `2px` (`--radius`, `--radius-sm: radius/2`).
   - **Density:** `Comfortable | Compact` (`data-density`, default `comfortable`).
   - **Focus ring:** Range `2..4px` step `1px` (`--ring-w`).
   - **Motion:** `Full | Calm` (`data-motion`, terintegrasi dengan `prefersReducedMotion()`).
   - **Reset:** Konfirmasi via `ConfirmDialog` → mengembalikan seluruh pengaturan ke default Embrix (`dark`, `Ember`, `Paper`, `M`, `0%`, `Urbanist`, `Solid`, `14px`, `Comfortable`, `2px`, `Full`).
2. **Profil (`profile`):** Menggunakan tata letak `.profhead` & `.setcard` Embrix dengan 100% data nyata `authStore` & `tenantStore` (nama lengkap, email, status aktif, peran RBAC & ringkasan jumlah izin, konteks organisasi + switcher organisasi khusus `SUPER_ADMIN`, serta tombol Keluar). Tidak menyertakan form fiktif ubah profil/sandi karena `routes/api.php` hanya menyediakan `/auth/me`, `/auth/logout`, dan `/auth/switch-organization`.
3. **Preferensi Sistem (`preferences`):** Hanya pengaturan lokal nyata berbasis kebutuhan operasional Keuangan Ma'arif (halaman awal setelah login yang difilter RBAC & preferensi tampilan baris tabel interaktif, plus status periode fiskal aktif dari `tenantStore`), tanpa toggle/fitur dummy.
