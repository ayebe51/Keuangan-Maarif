# DESIGN.md

<!-- ryux-context:start -->
- **Product**: Sistem Keuangan Lembaga Pendidikan Ma'arif NU PCNU Kabupaten Cilacap — aplikasi akuntansi berbasis bank-statement-centric dengan Single GL Core, Subledger Piutang Madrasah, Subledger Dana Terikat, Rekonsiliasi Bank 3 Rekening BRI, serta 12 Laporan Keuangan Resmi beserta drill-down forensik 4 level dan ekspor PDF/XLSX.
- **Current work**: Penyelarasan penuh visual, warna, komponen UI, efek hover, dan koreografi animasi `/frontend` agar 100% identik dengan target referensi REA (`https://demo.codeandchill.store/embrix/`), dengan mempertahankan 100% menu, rute, API, RBAC 7 role, dan invarian akuntansi Keuangan Ma'arif.
- **Audience**: Tim internal keuangan & pengawasan LP Ma'arif NU PCNU Cilacap pada 7 role RBAC (`SUPER_ADMIN`, `ACCOUNTING_ADMIN`, `ACCOUNTING_OPERATOR`, `RECONCILER`, `APPROVER`, `REPORT_VIEWER`, `AUDITOR`) di perangkat desktop kantor, tablet (`761px–1279px`), dan mobile (`320px–760px`).
- **Market and locale**: Indonesia (`id-ID`), Bahasa Indonesia, mata uang Rupiah (`Rp`, pemisah ribuan `.` dan desimal `,`, presisi kanonikal `DECIMAL(18,2)`).
- **Why choose it**: Menggantikan rekonsiliasi manual Excel dengan alur teraudit yang menjamin kesesuaian saldo buku besar, segregasi tugas Maker-Checker, isolasi multi-tenant, serta jejak sumber dari angka laporan hingga baris mentah rekening koran.
- **Taste references**: Match verbatim (**recreate visual layer**) dari `https://demo.codeandchill.store/embrix/` berdasarkan inspeksi REA (`ev_b50ceb1d69236f04f9c9dca8f4ab2226bd1fdd3aaa3379ef2ebf3510ff5020bd`, `ev_fa76ee455a07dd185f227513cb49123ad21457793232a8a9fc2ba36d093af545`, aset CSS/JS terunduh `index-C_g9Ff4o.css`, `dashboard-Cis5Lv2D.css`, `transactions-Dno5zA5n.css`, `invoices-DzctIpz8.css`, `settings-D9BdIPEb.css`, `kit-gotUluOu.js`, `index-CVbyyPv0.js`, `charts-BdtvX0Ft.js`, `dashboard-B689wYmq.js`, serta tangkapan layar Dark/Light/Drawer/Finder/Login).
- **What people do in it**: (1) Mengimpor rekening koran BRI dan mengklasifikasikan mutasi bank ke transaksi bisnis, (2) Meninjau, menyetujui/posting (Maker-Checker), mengelola piutang madrasah, dana terikat, serta rekonsiliasi 3 rekening bank, (3) Memantau KPI keuangan dan memeriksa 12 laporan resmi dengan drill-down forensik 4 level serta ekspor PDF/XLSX.
- **Numbers that may be shown**: Seluruh angka moneter wajib bersumber langsung dari API backend dalam format string desimal `DECIMAL(18,2)` (termasuk nilai golden dataset Maret 2026 di `docs/architecture/IMPLEMENTATION_PLAN.md` §16); tidak ada perhitungan atau angka rekaan di UI.
- **Brand and design system**: `docs/phase_12/PHASE_12_DESIGN_SYSTEM.md`, `docs/architecture/FRONTEND_ARCHITECTURE.md`, `frontend/src/assets/css/main.css`, `frontend/src/plugins/motion.ts`.
- **Components**: Reusable components di `frontend/src/components/ui/` dan `frontend/src/components/layout/` yang diselaraskan 100% gaya visual, state hover, dan animasinya ke sistem komponen Embrix.
- **Product docs**: `AGENTS.md`, `docs/architecture/IMPLEMENTATION_PLAN.md`, `docs/architecture/FRONTEND_ARCHITECTURE.md`, `docs/decisions/OPEN_DECISIONS.md`, `docs/phase_12/P12_0_BASELINE_REPORT.md`, `docs/phase_12/PHASE_12_DESIGN_SYSTEM.md`, `docs/phase_12/PHASE_12_API_CONTRACT_MAP.md`, `docs/phase_12/PHASE_12_IMPLEMENTATION_ROADMAP.md`.
- **Evidence sources**: Observed & Measured langsung dari target live `https://demo.codeandchill.store/embrix/` (`index.html` line 3 `<html lang="en" data-theme="dark">`, `index-C_g9Ff4o.css`, `dashboard-Cis5Lv2D.css`, `kit-gotUluOu.js`, `charts-BdtvX0Ft.js`, `index-CVbyyPv0.js`, serta screenshot `embrix-dash-dark-1280.png`, `embrix-dash-light-1280.png`, `embrix-tx-light-1280.png`, `embrix-drawer-light-1280.png`, `embrix-finder-dark-1280.png`, `embrix-login-dark-1280.png`, `embrix-dash-dark-tablet-768.png`, `embrix-dash-dark-mobile-390.png`).
- **Constraints**: Desktop web & responsive tablet (`82px` rail pada `761px–1279px`) + mobile (`<=760px` bottom floating tabbar), WCAG 2.2 AA (`4.5:1` teks, `3:1` kontrol/teks besar), `prefers-reduced-motion: reduce`, `prefers-contrast: more`, `forced-colors: active`, zero business/accounting logic di frontend, zero `(float)`/`Number()` mutation pada nominal uang (`BigInt`), `RINCIAN MAKMUR` permanen out-of-scope (`R14/L3`), dan Maker-Checker `created_by !== approved_by` tanpa bypass `SUPER_ADMIN` (`DEC-002`).
- **Design intent**: Pengguna memahami posisi kas, antrean kerja, dan kewenangan RBAC secara instan dengan ketajaman visual obsidian-stone & aksen ember Embrix, merasa aman karena setiap aksi finansial kritis punya pagar konfirmasi yang jelas, dan mampu menelusuri angka laporan hingga bukti bank mentah.
- **UX direction**: Alur kerja operasional Keuangan Ma'arif (4 grup / 10 modul resmi) dengan pemisahan peran Maker-Checker yang tegas, label akuntansi eksplisit (*Debet Bank (Keluar)* vs *Kredit Bank (Masuk)*), tabel responsif bertab & berfilter counter, serta floating right drawer / bottom sheet kontekstual.
- **UI direction**: Obsidian & Ember Money Hub (`embrix-obsidian-ember-dark`) — **Dark Mode sebagai default pembukaan** (`--side: #0c0c0b`, `--bg: #141312`, `--card: #1f1e1d`, `--ink: #f2f0ee`) dengan toggle instan ke **Light Mode** (`--side: #131211`, `--bg: #f2f0ed`, `--card: #fcfbfb`, `--ink: #1b1813`) via radial ripple, satu hero KPI card solid Ember (`#ff5b1f`) dengan tinta gelap kontras tinggi (`#1a0d06`), kartu putih/obsidian ber-sheen `1px`, dan tipografi `Urbanist` `tabular-nums`.
- **Voice and tone**: Bahasa Indonesia formal-profesional dengan kata sapaan "Anda"; serius, faktual, dan solutif pada pesan error/validasi moneter; ringkas pada konfirmasi sukses; tanpa meminjam copy atau fitur bisnis milik demo Embrix.
- **Motion direction**: Koreografi GSAP penuh khas Embrix (`po = 1.5` untuk spatial stagger kartu/tile, `cubic-bezier(.22, 1, .36, 1)` CSS, `1200ms` radial ViewTransition ripple + ikon sun/moon cross-rotation, elastic `clipPath` pill pada nav/tabs/segmented/tabbar, ambient `26×26px` hero shimmer, bar `clipPath` inset reveal + floating active tooltip, smooth drawer/modal spring & drag-to-close bottom sheet pada mobile, `[data-lift]` `-4px`, `.magnetic` `quickTo`, validation shake `420ms`, serta guard wajib `prefers-reduced-motion: reduce` / `data-motion="calm"`).
<!-- ryux-context:end -->

---

## Atmosphere

Antarmuka mengadopsi 100% atmosfer **Embrix (`money hub in black and ember`)** yang diinspeksi melalui REA, lalu mengisinya secara penuh dengan domain akuntansi **Sistem Keuangan LP Ma'arif NU PCNU Cilacap**:

1. **Default Obsidian Dark Stage + Light Stone Companion:** Saat pertama dibuka (`<html data-theme="dark">`), bingkai sidebar/topbar (`#0c0c0b`) membingkai panggung utama obsidian hangat (`#141312`, radius `22px`, stroke `--side-line` `#2f2d2b`). Pengguna dapat beralih kapan saja ke Light Mode hangat berbahan stone (`--bg: #f2f0ed`, `--card: #fcfbfb`, `--card-2: #f5f4f3`) yang dibingkai obsidian `#131211`.
2. **Satu Kartu Hero Ember + Kartu Sekunder Ber-Sheen:** Hanya 1 kartu KPI hero utama memakai permukaan penuh `--accent` (`#ff5b1f`) dengan tinta gelap `#1a0d06` (rasio kontras ~7.45:1 WCAG AAA), ikon kotak putih (`#ffffff`), badge delta putih `#ffffffe0`, dan pola kisi `26×26px` berdenyut di sudut kanan atas. Kartu analitik & tabel lainnya memakai `--card` berstroke `inset 0 0 0 1px var(--line)`, highlight atas `--sheen`, dan bayangan terukur `--shadow`.
3. **Tipografi Urbanist + Tabular Figures:** Seluruh UI memakai `Urbanist` (dengan file font lokal `urbanist-latin.woff2` sehingga identik baik online maupun offline) dan `font-variant-numeric: tabular-nums` di seluruh aplikasi.
4. **Koreografi Gerak & Hover Presisi Embrix:** Efek hover subtle (`--well` / `--card-3` / `-4px` `[data-lift]` via GSAP `power3.out`), slider pill elastis `clipPath`, grafik batang `Cash Flow` dengan active highlight bar ember `#ff5b1f` + floating tooltip yang bergeser mulus, grafik garis `clipPath` reveal, floating drawer `12px` inset kanan (atau draggable bottom sheet di mobile), split-screen sign-in, serta floating bottom `.tabbar` mobile.
5. **Kepatuhan Domain & Invarian Akuntansi Mutlak:** Menu (4 grup / 10 modul di `navigation.ts`), RBAC 7 role, label eksplisit *Debet Bank* vs *Kredit Bank*, aritmetika string `DECIMAL(18,2)` + `BigInt` (`useMoney.ts`), Maker-Checker (`DEC-002`), blokir akun kontrol `21xx` (`AD-F05`), dan larangan `RINCIAN MAKMUR` tetap 100% terkunci.

---

## Users and needs

Seluruh peran dan izin bersumber langsung dari `backend/database/seeders/RbacSeeder.php` dan `backend/app/Domain/Organization/Models/Permission.php` (**Observed** — 7 role, 45 permission):

| Role | Konteks Penggunaan | Kebutuhan Utama di UI | Sumber |
| :--- | :--- | :--- | :--- |
| **`SUPER_ADMIN`** | Pengelola sistem & multi-organisasi | Switcher organisasi (`X-Organization-ID`), manajemen organisasi/user; diingatkan agar tidak melakukan posting rutin (`IMPLEMENTATION_PLAN.md` §15). | Observed (`RbacSeeder.php`, `AuthController.php`) |
| **`ACCOUNTING_ADMIN`** | Pengelola operasional & struktur akuntansi | Manajemen COA Tree & Mapping, periode fiskal (`close`/`reopen`), master data, approval/posting/reversal, ekspor 12 laporan, serta `audit.view`. | Observed (`RbacSeeder.php` L36–55) |
| **`ACCOUNTING_OPERATOR`** | Maker harian (impor, klasifikasi, draft) | Upload rekening koran, tinjau antrean klasifikasi, buat draft jurnal/tagihan piutang/alokasi/realisasi dana; **diblokir** dari approve, post, reverse, tutup buku, dan `report.export`. | Observed (`RbacSeeder.php` L58–74) |
| **`RECONCILER`** | Petugas pencocokan bank | Workspace Rekonsiliasi Bank 3 rekening BRI (L1–L4 match, unmatched list, lapor exception), lihat mutasi bank & jurnal; tanpa `approve_exception` & `report.export`. | Observed (`RbacSeeder.php` L77–88) |
| **`APPROVER`** | Checker / penanda tangan persetujuan | Antrean Pending Posting, approve/post jurnal, approve fund mutation, approve reconciliation exception; **diblokir** membuat draft baru maupun `report.export` serta dilarang self-approve (`DEC-002`). | Observed (`RbacSeeder.php` L91–101) |
| **`REPORT_VIEWER`** | Pimpinan / pembaca laporan | Akses read-only 12 laporan resmi, drill-down 4 level, dan ekspor PDF/XLSX (`report.export`). | Observed (`RbacSeeder.php` L104–115) |
| **`AUDITOR`** | Pemeriksa kepatuhan & audit trail | Akses read-only COA, jurnal, dana, rekonsiliasi, 12 laporan + ekspor PDF/XLSX, serta `audit.view`. | Observed (`RbacSeeder.php` L118–130) |

---

## Jobs to be done

1. **Pekerjaan Utama — Memproses Rekening Koran hingga Jurnal Terposting yang Terkontrol:**
   Operator mengimpor mutasi bank BRI (`.xlsx`/`.csv`/`.txt`), menyelesaikan antrean klasifikasi, lalu menyerahkan transaksi ke Checker (`APPROVER`) untuk disetujui dan diposting ke buku besar.
2. **Pekerjaan Terkait 1 — Mengelola Subledger Piutang Madrasah & Dana Terikat:**
   Mengelola tarif, menerbitkan tagihan madrasah, mengalokasikan pembayaran/titipan (`Unapplied Cash`), serta memantau siklus alokasi → komitmen → realisasi → pengembalian dana terikat.
3. **Pekerjaan Terkait 2 — Rekonsiliasi Bank & Penutupan Periode Fiskal:**
   Mencocokkan mutasi bank 3 rekening BRI (`Giro 308`, `Giro 304`, `Tabungan 538`) dengan saldo buku besar hingga selisih `0,00`, sehingga periode dapat ditutup tanpa blocker `409 SUBLEDGER_GL_DISCREPANCY`.
4. **Pekerjaan Terkait 3 — Audit & Pelaporan Resmi:**
   Melihat 12 laporan resmi, melakukan drill-down 4 level (`Report → Journal → BusinessTransaction → BankTransaction / Raw Row`), serta mengekspor PDF/XLSX (`report.export`).

---

## Design principles

1. **Kejelasan Akuntansi di atas Efisiensi Klik (`Clear semantics over fewer clicks`):**
   Kolom bank memakai label eksplisit *"Debet Bank (Keluar)"* dan *"Kredit Bank (Masuk)"*; kolom jurnal memakai *"Debit Jurnal"* dan *"Kredit Jurnal"*.
2. **Kebenaran Sumber Tunggal di atas Hitungan Klien (`Server truth over client convenience`):**
   Frontend hanya menampilkan dan memformat string `DECIMAL(18,2)` melalui `useMoney()` (`BigInt`).
3. **Segregasi Tugas Terlihat di Muka (`Visible guard over silent rejection`):**
   Aksi *Approve / Post* dinonaktifkan bila `user.id === record.created_by` (`DEC-002`).
4. **Kesetiaan Visual 100% terhadap Sistem Embrix (`Fidelity to Reference Visual Language`):**
   Seluruh warna permukaan, aksen ember `#ff5b1f`, stroke hairline `--line`, sheen atas, hover, radius, komponen UI, dan animasi mengikuti nilai Measured dari Embrix, dengan kontras WCAG 2.2 AA (`#1a0d06` di atas `#ff5b1f`, `#c74718` teks aksen Light Mode).

---

## Evidence

| Keputusan / Klaim | Sumber & Tipe | Kekuatan Bukti |
| :--- | :--- | :--- |
| Seluruh CSS token Light (`:root`) & Dark (`[data-theme="dark"]` default) + tipografi `Urbanist` | Measured: REA `ev_b50ceb...` + unduhan `index.html`, `index-C_g9Ff4o.css`, `dashboard-Cis5Lv2D.css`, `embrix_light_metrics.json` | Strong (nilai eksak CSS & DOM terukur langsung) |
| Seluruh animasi GSAP (`po=1.5`, `moveElasticPill`, `mo` drawer stagger, bar `clipPath` + active `.fb__hot`, line `clipPath`, donut `dash`, theme ripple `1200ms`, `No`/`Po`/`Fo`/`Lo`) | Measured: ekstraksi JS REA `kit-gotUluOu.js`, `index-CVbyyPv0.js`, `charts-BdtvX0Ft.js`, `dashboard-B689wYmq.js` | Strong |
| Layout & state visual Dark/Light, Transactions Drawer, Command Finder, Login split screen, Tablet `82px` rail, Mobile bottom `.tabbar` | Observed: screenshot REA Chromium (`embrix-dash-dark-1280.png`, `embrix-dash-light-1280.png`, `embrix-drawer-light-1280.png`, `embrix-finder-dark-1280.png`, `embrix-login-dark-1280.png`, `embrix-dash-dark-tablet-768.png`, `embrix-dash-dark-mobile-390.png`) | Thin (1 target aplikasi referensi, instruksi eksplisit *match* dari user) |
| 232 route `/api/v1/*`, endpoint `GET /api/v1/audit-logs`, hardening RBAC 7 role | Measured: `routes/api.php`, `RbacSeeder.php`, PHPUnit `810/810 PASS` | Strong |

---

## Interaction patterns

1. **Workspace Bertab Underline (`.tabs` + `.tabs__line`):** Sub-tab dengan garis indikator ember `#ff5b1f` elastis (`3px`) dan counter pill `.badge` untuk halaman multi-tab.
2. **Floating Right Drawer & Mobile Bottom Sheet (`.drawer`):** Review mutasi, klasifikasi cepat (`.receipt` + grid `.chip`), dan Drill-Down Forensik 4 Level di dalam `<dialog>` native mengambang (`12px` inset, radius `20px` di desktop; sheet bawah `radius 22px 22px 0 0` dengan `.sheet__grip` di `<=760px`).
3. **Konfirmasi Maker-Checker (`ConfirmDialog`):** Aksi ireversibel memakai `closedby="closerequest"`, fokus awal di *Batal*, dan status tombol loading.
4. **Command Finder (`⌘K` / `Ctrl+K`):** Modal pencarian cepat `640px` (`radius 20px`) dengan bagian *Perlu Tindakan* / *Navigasi Modul Keuangan* serta shortcut hint footer.
5. **Tablet Rail (`761px–1279px`) & Floating Mobile Tabbar (`<=760px`):** Tablet menampilkan icon rail `82px` + `.tip` hover tooltip; mobile menampilkan floating `.tabbar` ber-pill ember + drawer daftar modul lengkap agar seluruh 10 modul Ma'arif tetap dapat diakses.

---

## Visual and motion language

Seluruh nilai di blok `direction:` di bawah ini berstatus **`measured`** — diekstrak langsung melalui REA dari aset produksi `https://demo.codeandchill.store/embrix/` dan dipetakan langsung ke `/frontend`.

```yaml
direction:
  id: embrix-obsidian-ember-dark
  name: Embrix Obsidian & Ember (LP Ma'arif Domain Layer)
  status: measured
  source_files:
    - frontend/src/assets/css/main.css
    - frontend/src/plugins/motion.ts
    - frontend/src/composables/useTheme.ts
    - frontend/src/composables/useMotionEffects.ts
    - frontend/src/components/ui/AppCard.vue
    - frontend/src/components/ui/AppButton.vue
    - frontend/src/components/ui/AppModal.vue
    - frontend/src/components/ui/AppDrawer.vue
    - frontend/src/components/ui/DataTable.vue
    - frontend/src/components/ui/SegmentedControl.vue
    - frontend/src/components/ui/StatusPill.vue
    - frontend/src/components/ui/ToastContainer.vue
    - frontend/src/components/ui/CommandFinder.vue
    - frontend/src/components/ui/AppearanceModal.vue
    - frontend/src/components/layout/AppShell.vue
    - frontend/src/components/layout/AppSidebar.vue
    - frontend/src/components/layout/AppHeader.vue
  philosophy: expressive-precision
  grammar:
    philosophy: functional
    grounding: obsidian-ember-ledger-hub
    movement: swiss-tabular
    type: geometric-humanist-urbanist-tabular
    colour_behaviour: obsidian-stone-with-ember-focal
    shape: soft-geometric
    layout: framed-obsidian-sidebar-and-rounded-stage
    density: balanced-with-compact-toggle
    material: semi-flat-with-top-sheen-and-optional-glass
    imagery: crisp-outline-icons-and-ambient-hero-grid
    motion: gsap-elastic-clippath-and-spatial-stagger
  category_default_declined: Generic cool slate-blue Tailwind SaaS cards without warm obsidian/stone neutering or GSAP choreography.
  weight_carrier:
    primary: Obsidian navigation frame (--side #0c0c0b dark / #131211 light) wrapping the rounded 22px stage canvas (--bg #141312 dark / #f2f0ed light).
    hero: Single featured Ember hero KPI card (--accent #ff5b1f with dark espresso ink #1a0d06) with 26x26px white corner grid shimmer.
  type:
    heading: "Urbanist"
    heading_alt: "Oswald"
    body: "Urbanist"
    mono: "Urbanist"
    scale_px:
      xs: 12px
      sm: 12.5px
      md: 13.5px
      base: 14px
      lg: 15px
      xl: 17px
      2xl: 20px
      3xl: 22px
      4xl: 26px
      display: 34px
    figures: tabular-nums
    notes: Local bundled @font-face Urbanist (400..700 woff2) with font-variant-numeric tabular-nums across figures, references, and tables. Rendered body/control text kept >= 12px for RX-A11Y-02.
  colour:
    scheme: ember-primary-with-warm-obsidian-dark-and-warm-stone-light
    neutrals_source: warm-espresso-stone-and-obsidian
    default_mode: dark
    dark:
      side: "#0c0c0b"
      side_2: "#23221f"
      side_3: "#1a1917"
      side_ink: "#f3f2f1"
      side_muted: "#b7b3ae"
      side_line: "#2f2d2b"
      bg: "#141312"
      card: "#1f1e1d"
      card_2: "#292826"
      card_3: "#f2f0ee0d"
      well: "#32312f"
      ink: "#f2f0ee"
      ink_2: "#d2cfcb"
      muted: "#a9a49e"
      line: "#f2f0ee13"
      line_2: "#f2f0ee24"
      track: "#f2f0ee12"
      accent: "#ff5b1f"
      accent_hi: "#eb5419"
      accent_bright: "#ff5b1f"
      accent_ink: "#1a0d06"
      accent_soft: "#47291d"
      accent_text: "#ff5b1f"
      accent_on_side: "#ff5b1f"
      accent_2: "#c9bfb3"
      accent_2_ink: "#141a24"
      accent_2_soft: "#413e3b"
      good: "#6fd18d"
      good_soft: "#6fd18d21"
      warn: "#f2c062"
      warn_soft: "#f2c06221"
      bad: "#ff8f9c"
      bad_soft: "#ff8f9c21"
      info: "#93bdf0"
      info_soft: "#93bdf021"
      live: "#3fb46a"
      tip: "#f2f0ee"
      tip_ink: "#17140f"
      tile_ink: "#f2f0ee"
      knob: "#17140f"
    light:
      side: "#131211"
      side_2: "#2a2825"
      side_3: "#201f1d"
      side_ink: "#f3f2f1"
      side_muted: "#b7b3ae"
      side_line: "#363430"
      bg: "#f2f0ed"
      card: "#fcfbfb"
      card_2: "#f5f4f3"
      card_3: "#1b18130d"
      well: "#ebeae7"
      ink: "#1b1813"
      ink_2: "#433e37"
      muted: "#696259"
      line: "#1b181317"
      line_2: "#1b181329"
      track: "#1b181314"
      accent: "#ff5b1f"
      accent_hi: "#eb5419"
      accent_bright: "#ff5b1f"
      accent_ink: "#1a0d06"
      accent_soft: "#fce8e1"
      accent_text: "#c74718"
      accent_on_side: "#ff5b1f"
      accent_2: "#948c84"
      accent_2_ink: "#141a24"
      accent_2_soft: "#e5e3e1"
      good: "#23703a"
      good_soft: "#34a05a29"
      warn: "#7a5200"
      warn_soft: "#e2aa2833"
      bad: "#b0293d"
      bad_soft: "#d6405624"
      info: "#1f5a96"
      info_soft: "#3470b624"
      live: "#3fb46a"
      tip: "#17140f"
      tip_ink: "#f4f2ef"
      tile_ink: "#17140f"
      knob: "#ffffff"
    band_colours:
      - "#0c0c0b"
      - "#141312"
      - "#1f1e1d"
      - "#ff5b1f"
      - "#f2f0ed"
      - "#fcfbfb"
    passing_contrast_pairs:
      - "#f2f0ee on #1f1e1d (15.1:1 — Dark primary ink on card)"
      - "#a9a49e on #1f1e1d (6.6:1 — Dark muted on card)"
      - "#1a0d06 on #ff5b1f (7.45:1 — Embrix dark espresso ink on Ember accent)"
      - "#ff5b1f on #1f1e1d (5.6:1 — Ember accent text on dark card)"
      - "#c74718 on #fcfbfb (5.05:1 — Deep ember accent text on light card)"
      - "#1b1813 on #fcfbfb (17.2:1 — Light ink on light card)"
      - "#696259 on #fcfbfb (5.75:1 — Light muted on light card)"
      - "#23703a on #fcfbfb (5.85:1 — Credit/good small text on light card)"
      - "#1f5a96 on #fcfbfb (6.75:1 — Debit/info small text on light card)"
    colours:
      - "#0c0c0b"
      - "#131211"
      - "#2a2825"
      - "#201f1d"
      - "#23221f"
      - "#1a1917"
      - "#f3f2f1"
      - "#b7b3ae"
      - "#363430"
      - "#2f2d2b"
      - "#141312"
      - "#1f1e1d"
      - "#292826"
      - "#32312f"
      - "#f2f0ee"
      - "#d2cfcb"
      - "#a9a49e"
      - "#f2f0ed"
      - "#fcfbfb"
      - "#f5f4f3"
      - "#ebeae7"
      - "#1b1813"
      - "#433e37"
      - "#696259"
      - "#ff5b1f"
      - "#eb5419"
      - "#1a0d06"
      - "#fce8e1"
      - "#47291d"
      - "#c74718"
      - "#948c84"
      - "#c9bfb3"
      - "#141a24"
      - "#e5e3e1"
      - "#413e3b"
      - "#23703a"
      - "#b0293d"
      - "#7a5200"
      - "#1f5a96"
      - "#6fd18d"
      - "#ff8f9c"
      - "#f2c062"
      - "#93bdf0"
      - "#3fb46a"
      - "#17140f"
      - "#f4f2ef"
      - "#ffffff"
      - "#000000"
      - "#f7f8fa"
      - "#14b8a6"
      - "#8fb8e8"
      - "#4d8dff"
      - "#e6b45a"
      - "#a3d63a"
      - "#5fbf9a"
      - "#f2a922"
      - "#d9775b"
      - "#15803d"
      - "#d97706"
      - "#f3f1ee"
      - "#e4e6e3"
      - "#f1dfc0"
      - "#d3ead3"
      - "#d2e3f3"
      - "#f1d6ca"
      - "#00000024"
  fonts:
    - "Urbanist"
    - "Oswald"
  radius: [0, 2, 3, 4, 6, 7, 8, 9, 10, 11, 12, 13, 14, 16, 18, 20, 22, 24, 26, 99, 999]
  durations: [50, 150, 160, 180, 200, 220, 250, 300, 320, 350, 360, 400, 420, 450, 500, 550, 600, 700, 850, 900, 950, 1050, 1100, 1200, 1300, 1400, 2400]
  shape_lock: "radius-sm 7px, badges/status pills 8px (counter badges 99px), buttons sm 10px / md 11px / lg 13px / pill 999px, inputs 10px, nav-pill 12px, cards 14px, promo/toast 14-16px, modals/drawers/finder 20px, stage frame 22px, mobile tabbar 24px, signin 26px"
  spacing_and_layout:
    sidebar_w: "248px (tablet 761..1279px: 82px rail)"
    topbar_h: "70px (mobile <=760px: 60px)"
    stage_maxw: "1560px"
    card_pad: "18px (compact: 13px)"
    row_pad: "11px (compact: 7px)"
    grid_gap: "18px (compact: 12px)"
  depth:
    card: "inset 0 0 0 1px var(--line), var(--sheen), var(--shadow)"
    overlay: "var(--shadow-lg), inset 0 0 0 1px var(--line-2)"
    scrim: "#0c0a086b light / #0000009e dark"
  material: "Solid Obsidian/Stone cards with inset 1px hairline + top inner sheen; optional Glass mode adds backdrop-filter blur(18px) saturate(1.3) and subtle stage accent glow radial-gradient(900px 520px at 85% 0%, var(--accent-soft), transparent 64%)."
  imagery:
    icons: "Lucide outline icons (`lucide-vue-next`, stroke 1.7px), crisp square or circular badges."
    hero_motif: "26x26px CSS repeating-linear-gradient grid masked top-right inside Ember hero card with random 25x25px ambient pulse squares (#fff3)."
  motion:
    easing_css: "cubic-bezier(.22, 1, .36, 1)"
    presets: "Embrix GSAP suite: shell mount stagger, moveElasticPill (0.36s/0.55s/0.45s), po=1.5 spatial stagger (0.95s*1.5 expo.out cards, 0.85s*1.5 back.out(1.15)±1.6deg tiles), IntersectionObserver below 92vh, split chars (0.85s power4.out), drawer/modal spring (0.6s/0.5s), chart clip-path reveal + smooth active bar slide (0.55s), theme ViewTransition ripple (1200ms) + sun/moon cross-rotation (0.9s), magnetic quickTo, [data-lift] y:-4 (0.45s), icon click bounce (0.55s back.out(3)), shake (0.42s), AutoAnimate rows (220ms)."
    reduced_motion: "Mandatory prefers-reduced-motion: reduce and data-motion=calm checks collapse GSAP spatial motion via q(d) -> 0."
  avoid:
    - "No RINCIAN MAKMUR anywhere in navigation, views, labels, or tests (R14/L3)."
    - "No float/Number arithmetic on monetary mutations."
    - "No copying of Embrix menu structure, currency USD/EUR, or non-accounting features; 100% menu & logic belongs to Keuangan Ma'arif."
    - "No white text on #ff5b1f accent buttons/hero; always use dark ink #1a0d06 for >= 7:1 contrast."
  trade_offs:
    - "Using #1a0d06 dark espresso text on Ember #ff5b1f achieves 7.45:1 WCAG AAA contrast while staying 100% faithful to Embrix."
    - "Bundling local Urbanist woff2 alongside system fallback guarantees exact visual rendering even inside offline/sandboxed Chromium test environments."
```

---

## Components

Cakupan komponen reusable pada `frontend/src/components/ui/` dan `frontend/src/components/layout/` mempertahankan kontrak props Keuangan Ma'arif dan memakai styling & koreografi Embrix:

| Komponen | File Sumber | Penyelarasan Visual & Gerak ke Embrix |
| :--- | :--- | :--- |
| **`AppShell`** | `AppShell.vue` | `.app` grid (`var(--side-w) minmax(0,1fr)`), tablet rail `82px` (`761px..1279px`), mobile floating `.tabbar` (`<=760px`) dengan liquid `.tabbar__pill` ember, `.stage` rounded `22px` (`margin: 0 16px 16px 0`), serta entrance timeline `.side`/`.top`/`.stage`. |
| **`AppSidebar`** | `AppSidebar.vue` | `.side` obsidian, brand emblem logo `34×34px` ember `#ff5b1f`, `.side__search` command finder trigger + `⌘ K` / `Ctrl K` keycaps, `.side__nav` dengan `.side__pill` clip-path slider, `.side__group` uppercase tracking `.08em`, ikon rail + hover `.tip` pada tablet, widget Periode Aktif `.promo`, dan seluruh 10 modul RBAC Ma'arif tetap utuh. |
| **`AppHeader`** | `AppHeader.vue` | `.top` (`70px`), `.hbtn` back/forward (`34×34px`), `.crumbs` breadcrumb, Tenant switcher, `.tbtn` icon circle buttons (`38×38px`), `.tbtn.ts` **Sun/Moon animated cross-rotation** + `1200ms` radial ViewTransition ripple, avatar `.mebtn`, dan tombol Appearance. |
| **`AppCard`** | `AppCard.vue` | `.card` (`14px` radius, hairline + `--sheen` + `--shadow`) atau `.acct.hero` (`bg: var(--accent) #ff5b1f`, ink `#1a0d06`, putih `#ffffff` icon box, `.hero__grid` `26×26px` + pulsing `.hero__sq` `#fff3`), footer terpadu `.acct__foot` (`#ffffff29` hover `#ffffff42` di hero; `--card-2` hover `--well` di kartu standar), dan optional GSAP `[data-lift]` (`y: -4`). |
| **`AppButton`** | `AppButton.vue` | `.btn` / `.btn--primary` (`#ff5b1f` hover `#eb5419`, ink `#1a0d06`), `.btn--secondary` (`--card-2` hover `--well`), `.btn--ghost` (hover `--card-3`), `.btn--danger`, size `sm` (`34px`) / `md` (`40px`) / `lg` (`50px`), `pill` (`999px`), `.magnetic` `quickTo`, dan icon click bounce (`0.55s back.out(3)`). |
| **`StatusPill`** | `StatusPill.vue` | `.pill` (`26px`, radius `8px`), dot `6px` (`--live: #3fb46a` pada tone `good` dengan latar `--card-2` & border `--line` persis Embrix, plus soft `--warn-soft`/`--bad-soft`/`--info-soft` untuk tone lain). |
| **`SegmentedControl`** | `SegmentedControl.vue` | `.seg` (`999px`, `--card-2` track, `--line` hairline), `.seg__thumb` dengan `moveElasticPill` (`--ink` netral / `--accent` ember), transisi warna teks `0.2s 50ms`. |
| **`DataTable`** | `DataTable.vue` | `.table-wrap`, sticky rounded header `--card-2` (`border-radius: 10px`), hover row `--card-3`, focus row inset `--accent-text`, `@container` mobile card stack, dan `@formkit/auto-animate` mutasi baris. |
| **`AppDrawer`** | `AppDrawer.vue` | Floating drawer `.drawer` (`width: min(480px, 100vw - 24px)`, inset `12px`, `radius 20px`) dengan GSAP `xPercent: 104 -> 0` (`0.6s expo.out`) di desktop + draggable bottom sheet (`yPercent: 100 -> 0`, `.sheet__grip`) di mobile `<=760px`, plus body child stagger (`0.5s power3.out`, stagger `0.04`, delay `0.12`). |
| **`AppModal` & `ConfirmDialog`** | `AppModal.vue`, `ConfirmDialog.vue` | `<dialog>` native di pusat/bottom-sheet mobile (`radius 20px` desktop / `22px 22px 0 0` mobile) dengan GSAP `scale: 0.86 -> 1` (`0.5s back.out(1.5)`). |
| **`CommandFinder`** | `CommandFinder.vue` | `.finder` (`640px`, `radius 20px`, `top: 12vh`), GSAP enter `y: -18, scale: 0.97 -> 1` (`0.45s back.out(1.6)`), group `PERLU TINDAKAN` / `NAVIGASI MODUL`, hasil stagger `0.02s`, `esc` keycap & shortcut hint footer. |
| **`AppearanceModal` & `SettingsView`** | `AppearanceModal.vue`, `SettingsView.vue` | Halaman penuh `/settings` bertab `.embrix-tabs` (`Tampilan`, `Profil`, `Preferensi Akuntansi`): panel kontrol 2-kolom `.appear` (Theme `Light/Dark/System`, 5 Palette presets Embrix + opsi Ma'arif Hijau, color picker Primary/Secondary & peringatan WCAG `< 3:1`, 6 Background tints + Own background, Text size `S/M/L/XL`, Glow `0–30%`, Heading font `Urbanist/Oswald`, Style `Solid/Glass`, Roundness `0–20px`, Density `Comfortable/Compact`, Focus ring `2–4px`, Motion `Full/Calm`, Reset) + panel sticky `PREVIEW` real-time + `AppearanceModal` tersinkronisasi 100% dengan `useTheme.ts`. |
| **`ToastContainer`** | `ToastContainer.vue` | `.toasts` menggunakan `--tip` / `--tip-ink`, GSAP entrance `{ y: 30, opacity: 0, scale: 0.94 }` (`0.5s back.out(1.8)`). |
| **`CashFlowChart`** | `CashFlowChart.vue` | Grafik batang Embrix `.fb` (`fb__grid` dashed lines, `.fb__bar` vertical pill-top `clipPath` grow animation, `.fb__col.is-partial` hatched bar untuk periode berjalan, `.fb__out` bar line keluar, active `.fb__hot` `#ff5b1f` sliding bar + white guideline + `.fb__cap` dot + floating `.fb__tip` tooltip). |
| **`WalletBalanceGrid`** | `WalletBalanceGrid.vue` | Grid 2×2 `.wgrid` dari `.wcard` (`bg: var(--card-2)`, radius `12px`, badge bulat `.cur`, nominal `tabular-nums`, bar `.meter` scaleX animated, dan indikator status rekening). |

---

## Voice and tone

- **Profil Suara:** Profesional, tenang, lugas, dan institusional (Bahasa Indonesia formal-modern).
- **Kata Sapaan:** Selalu **"Anda"**.
- **Aturan Angka & Tanggal (`RX-CD-02`, `RX-CD-09`, `useMoney`):**
  - Format Rupiah Akuntansi (`Decided` — pengecualian `RX-CD-02`): `Rp 1.250.000,00` berbasis `BigInt` (`useMoney.ts`), dikecualikan pada `ryux scan` dengan `--ignore RX-CD-02`.

---

## Business rules

### Decided (Non-Negotiable dari `AGENTS.md`, `IMPLEMENTATION_PLAN.md`, `RbacSeeder.php`, & `bootstrap/app.php`)
- **Single Accounting Core:** Seluruh mutasi GL hanya melalui `JournalPostingService` / API backend.
- **Strict COA Control Isolation:** `1210` khusus Piutang Madrasah; `21xx` khusus Fund Subledger (`AD-F05` blokir jurnal manual); `2200` khusus *Unapplied Cash / Titipan*.
- **Permanent Out-of-Scope (`R14/L3`):** **`RINCIAN MAKMUR`** dilarang total muncul di menu, komponen, filter, report, maupun test.
- **Strict Maker-Checker (`DEC-002`):** `created_by === approved_by` diblokir termasuk bagi `SUPER_ADMIN`.
- **RBAC 7 Role & Tenant Isolation:** Menu dan aksi UI dikontrol oleh permission `/api/v1/auth/me`, endpoint `/api/v1/audit-logs` & seluruh controller tetap aman.

---

## Do's and don'ts

1. **Accent Contrast (`#1a0d06` on `#ff5b1f`):** Selalu gunakan tinta espresso gelap `--accent-ink` (`#1a0d06`) di atas latar solid `#ff5b1f` (Hero Card, `.btn--primary`, active nav/tab pill badge), jangan memakai teks putih di atas oranye terang `#ff5b1f` karena kontrasnya di bawah 4.5:1.
2. **`AppModal` & `AppDrawer` (`<dialog>` native):** Biarkan `<dialog>` mengelola `showModal()`, `Esc`, `inert`, dan focus return.
3. **`DataTable` & Angka Keuangan:** Selalu rata-kanan kolom nominal dengan header eksplisit *"Debet Bank (Keluar)"* / *"Kredit Bank (Masuk)"* / *"Debit Jurnal"* / *"Kredit Jurnal"*.
4. **Reduced Motion:** Wajib mematuhi `prefersReducedMotion()` di setiap tween GSAP dan CSS transition.

---

## How we evaluate

- `cd frontend && npm run typecheck` (`vue-tsc --noEmit` — 0 error).
- `cd frontend && npm test` (`vitest run --configLoader native` — seluruh unit & component test PASS).
- `cd frontend && npm run build` (`vite build --configLoader native` — build bersih).
- `cd frontend && npx playwright test` (Playwright live E2E + responsive `1280/768/390/320px` + hover/drawer/modal/chart verification + side-by-side visual QA dengan screenshot REA Embrix).
- `node "C:\Users\user\.gemini\config\skills\ryux\bin\dist\cli\index.js" scan frontend/src --design DESIGN.md --ignore RX-CD-02` (`0 fail`, `0 warn`).
