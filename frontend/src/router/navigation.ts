import type { Component } from 'vue';
import {
  ArrowLeftRight,
  BarChart3,
  BookOpen,
  CalendarClock,
  CheckSquare,
  Database,
  GraduationCap,
  Landmark,
  LayoutDashboard,
  QrCode,
  Receipt,
  Settings,
  ShieldCheck,
  Users,
  Wallet,
} from 'lucide-vue-next';

export interface NavItem {
  id: string;
  label: string;
  subtitle: string;
  group: 'Utama' | 'Subledger & Kontrol' | 'Pelaporan' | 'Administrasi';
  to: string;
  icon: Component;
  permissions: string[];
}

export const NAV_ITEMS: NavItem[] = [
  {
    id: 'dashboard',
    label: 'Dashboard',
    subtitle: 'Ringkasan kas, piutang, dana & arus kas',
    group: 'Utama',
    to: '/dashboard',
    icon: LayoutDashboard,
    permissions: ['report.view'],
  },
  {
    id: 'transactions',
    label: 'Transaksi & Klasifikasi',
    subtitle: 'Import rekening koran, mutasi bank & antrean klasifikasi',
    group: 'Utama',
    to: '/transactions',
    icon: ArrowLeftRight,
    permissions: ['bank.view', 'classification.view', 'bank.import'],
  },
  {
    id: 'journals',
    label: 'Approval & Jurnal',
    subtitle: 'Maker-checker posting, transfer & buku jurnal umum',
    group: 'Utama',
    to: '/journals',
    icon: BookOpen,
    permissions: ['journal.view', 'journal.create', 'journal.approve'],
  },
  {
    id: 'receivables',
    label: 'Piutang Madrasah',
    subtitle: 'Tagihan madrasah, alokasi pembayaran, titipan & waiver',
    group: 'Subledger & Kontrol',
    to: '/receivables',
    icon: Receipt,
    permissions: ['receivable.view'],
  },
  {
    id: 'tuition',
    label: 'Iuran Siswa & BRIVA',
    subtitle: 'Data siswa, tagihan iuran kolektif, upload BRIVA & matriks tunggakan',
    group: 'Subledger & Kontrol',
    to: '/tuition',
    icon: GraduationCap,
    permissions: ['tuition.view', 'report.view'],
  },
  {
    id: 'payroll',
    label: 'Absensi & Honor Staff',
    subtitle: 'Absensi harian, skema honor, slip PDF & kontrol utang 2300',
    group: 'Subledger & Kontrol',
    to: '/payroll',
    icon: Users,
    permissions: ['payroll.view'],
  },
  {
    id: 'pwa-absensi',
    label: 'Scan Absensi QR',
    subtitle: 'Scanner PWA HP QR kartu ID, foto selfie live & geofencing lokasi',
    group: 'Subledger & Kontrol',
    to: '/pwa-absensi',
    icon: QrCode,
    permissions: ['payroll.pwa_scan'],
  },
  {
    id: 'funds',
    label: 'Dana & Alokasi',
    subtitle: 'Dana terikat, alokasi, komitmen, realisasi & LPJ sisa',
    group: 'Subledger & Kontrol',
    to: '/funds',
    icon: Wallet,
    permissions: ['fund.view'],
  },
  {
    id: 'reconciliations',
    label: 'Rekonsiliasi Bank',
    subtitle: 'Pencocokan mutasi bank 3 rekening BRI & buku besar',
    group: 'Subledger & Kontrol',
    to: '/reconciliations',
    icon: CheckSquare,
    permissions: ['reconciliation.view'],
  },
  {
    id: 'reports',
    label: 'Laporan Keuangan',
    subtitle: '13 laporan resmi, drill-down 4 level & ekspor PDF/XLSX',
    group: 'Pelaporan',
    to: '/reports',
    icon: BarChart3,
    permissions: ['report.view'],
  },
  {
    id: 'master-data',
    label: 'Master Data',
    subtitle: 'COA Tree, rekening bank, kamus madrasah, tahun ajaran & program',
    group: 'Administrasi',
    to: '/master-data',
    icon: Database,
    permissions: ['coa.manage', 'master_data.view', 'master_data.manage', 'bank.manage', 'tuition.view', 'tuition.manage_master'],
  },
  {
    id: 'periods',
    label: 'Periode & Saldo Awal',
    subtitle: 'Periode fiskal, tutup buku & neraca awal bulan',
    group: 'Administrasi',
    to: '/periods',
    icon: CalendarClock,
    permissions: ['period.manage', 'period.close', 'period.reopen'],
  },
  {
    id: 'admin',
    label: 'Pengguna & Audit',
    subtitle: 'Organisasi, manajemen akun operasional & jejak audit',
    group: 'Administrasi',
    to: '/admin',
    icon: ShieldCheck,
    permissions: ['user.view', 'organization.view', 'audit.view'],
  },
  {
    id: 'settings',
    label: 'Pengaturan',
    subtitle: 'Tampilan, profil akun, palet warna & preferensi sistem',
    group: 'Administrasi',
    to: '/settings',
    icon: Settings,
    permissions: [],
  },
];

export const BRAND_ICON = Landmark;
