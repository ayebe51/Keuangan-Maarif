import type { OrganizationSummary, RoleName } from '@/types/auth';
import type { PaginatedResponse } from '@/types/transactions';

export interface RoleSummary {
  id?: number;
  name: RoleName | string;
}

export interface OrganizationAdminRecord extends OrganizationSummary {
  address?: string | null;
  phone?: string | null;
  email?: string | null;
  website?: string | null;
  npwp?: string | null;
  users_count?: number;
}

export interface AdminUserRecord {
  id: number;
  organization_id: number | null;
  name: string;
  email: string;
  phone: string | null;
  is_active: boolean;
  organization?: OrganizationSummary | null;
  roles: RoleSummary[];
}

export interface AuditLogRecord {
  id: number;
  organization_id: number | null;
  user_id: number | null;
  action: string;
  model_type: string | null;
  model_id: number | null;
  old_values: Record<string, unknown> | null;
  new_values: Record<string, unknown> | null;
  ip_address: string | null;
  user_agent: string | null;
  notes: string | null;
  occurred_at: string;
  user?: { id: number; name: string; email: string } | null;
}

export type AuditLogPage = PaginatedResponse<AuditLogRecord>;

export interface RoleOption {
  name: RoleName;
  label: string;
  description: string;
  category: 'operational' | 'legacy' | 'system';
  superAdminOnly?: boolean;
}

export const CANONICAL_ROLE_OPTIONS: RoleOption[] = [
  {
    name: 'KETUA',
    label: 'Ketua',
    description: 'Monitoring eksekutif (Dashboard, 12 Laporan + PDF/XLSX, Audit Trail) & approval cadangan (Checker).',
    category: 'operational',
  },
  {
    name: 'SEKRETARIS',
    label: 'Sekretaris',
    description: 'Checker utama (approval & posting), tutup/buka periode fiskal, manajemen pengguna, dan jejak audit.',
    category: 'operational',
  },
  {
    name: 'STAFF_KEUANGAN',
    label: 'Staff Keuangan',
    description: 'Operasional harian penuh (Maker): import bank, klasifikasi, draf jurnal, piutang, dana, rekonsiliasi & master data.',
    category: 'operational',
  },
  {
    name: 'STAFF_ABSENSI',
    label: 'Staff Absensi (PWA)',
    description: 'Peran minimal khusus scan absensi QR + foto kamera di HP PWA dan melihat slip honor pribadi.',
    category: 'operational',
  },
  {
    name: 'SUPER_ADMIN',
    label: 'Super Administrator',
    description: 'Akses pemeliharaan teknis lintas organisasi (break-glass IT, tanpa bypass SoD).',
    category: 'system',
    superAdminOnly: true,
  },
  {
    name: 'ACCOUNTING_ADMIN',
    label: 'Admin Keuangan (Legacy)',
    description: 'Peran teknis lama: mengelola master data, user tenant, jurnal, piutang, dana, dan tutup periode.',
    category: 'legacy',
  },
  {
    name: 'ACCOUNTING_OPERATOR',
    label: 'Operator Akuntansi (Legacy)',
    description: 'Peran teknis lama: input transaksi bank, klasifikasi, draft jurnal, tagihan, dan pengajuan dana.',
    category: 'legacy',
  },
  {
    name: 'APPROVER',
    label: 'Pejabat Penyetuju (Legacy)',
    description: 'Peran teknis lama: menyetujui dan memposting jurnal, alokasi dana, tagihan, serta exception.',
    category: 'legacy',
  },
  {
    name: 'RECONCILER',
    label: 'Petugas Rekonsiliasi (Legacy)',
    description: 'Peran teknis lama: menjalankan pencocokan mutasi rekening koran bank dan pengajuan exception.',
    category: 'legacy',
  },
  {
    name: 'REPORT_VIEWER',
    label: 'Pembaca Laporan (Legacy)',
    description: 'Peran teknis lama: akses read-only dashboard, 12 laporan resmi, dan ekspor PDF/XLSX.',
    category: 'legacy',
  },
  {
    name: 'AUDITOR',
    label: 'Auditor Internal (Legacy)',
    description: 'Peran teknis lama: akses read-only seluruh laporan keuangan, drill-down, dan log audit.',
    category: 'legacy',
  },
];

const ROLE_DISPLAY_MAP: Record<string, string> = {
  KETUA: 'Ketua',
  SEKRETARIS: 'Sekretaris',
  STAFF_KEUANGAN: 'Staff Keuangan',
  STAFF_ABSENSI: 'Staff Absensi (PWA)',
  SUPER_ADMIN: 'Super Admin',
  ACCOUNTING_ADMIN: 'Admin Keuangan',
  ACCOUNTING_OPERATOR: 'Operator Akuntansi',
  APPROVER: 'Penyetuju',
  RECONCILER: 'Rekonsiliator',
  REPORT_VIEWER: 'Pembaca Laporan',
  AUDITOR: 'Auditor',
};

export function formatRoleLabel(roleName: string | null | undefined): string {
  if (!roleName) return 'Pengguna';
  return ROLE_DISPLAY_MAP[roleName] ?? roleName;
}
