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

export const CANONICAL_ROLE_OPTIONS: Array<{
  name: RoleName;
  label: string;
  description: string;
  superAdminOnly?: boolean;
}> = [
  {
    name: 'SUPER_ADMIN',
    label: 'Super Administrator',
    description: 'Akses penuh lintas organisasi & konfigurasi sistem (tanpa bypass SoD).',
    superAdminOnly: true,
  },
  {
    name: 'ACCOUNTING_ADMIN',
    label: 'Admin Keuangan',
    description: 'Mengelola master data, user tenant, jurnal, piutang, dana, dan tutup periode.',
  },
  {
    name: 'ACCOUNTING_OPERATOR',
    label: 'Operator Akuntansi (Maker)',
    description: 'Input transaksi bank, klasifikasi, draft jurnal, tagihan, dan pengajuan dana.',
  },
  {
    name: 'APPROVER',
    label: 'Pejabat Penyetuju (Checker)',
    description: 'Menyetujui dan memposting jurnal, alokasi dana, tagihan, serta exception.',
  },
  {
    name: 'RECONCILER',
    label: 'Petugas Rekonsiliasi',
    description: 'Menjalankan pencocokan mutasi rekening koran bank dan pengajuan exception.',
  },
  {
    name: 'REPORT_VIEWER',
    label: 'Pembaca Laporan',
    description: 'Akses read-only dashboard, 12 laporan resmi, dan ekspor PDF/XLSX.',
  },
  {
    name: 'AUDITOR',
    label: 'Auditor Internal / Eksternal',
    description: 'Akses read-only seluruh laporan keuangan, drill-down, dan log audit.',
  },
];
