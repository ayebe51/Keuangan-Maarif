export type RoleName =
  | 'KETUA'
  | 'SEKRETARIS'
  | 'STAFF_KEUANGAN'
  | 'STAFF_ABSENSI'
  | 'SUPER_ADMIN'
  | 'ACCOUNTING_ADMIN'
  | 'ACCOUNTING_OPERATOR'
  | 'RECONCILER'
  | 'APPROVER'
  | 'REPORT_VIEWER'
  | 'AUDITOR';

export interface OrganizationSummary {
  id: number;
  code: string;
  name: string;
  type?: string | null;
  is_active?: boolean;
}

export interface AuthUser {
  id: number;
  name: string;
  email: string;
  phone?: string | null;
  organization: OrganizationSummary | null;
  active_organization?: OrganizationSummary | null;
  roles: RoleName[] | string[];
  permissions: string[];
}

export interface LoginResponse {
  message: string;
  token: string;
  token_type: 'Bearer' | string;
  user: AuthUser;
}

export interface MeResponse {
  user: AuthUser;
}

export interface FiscalPeriodSummary {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  period_type?: string;
  start_date: string;
  end_date: string;
  status: 'open' | 'soft_close' | 'closed' | string;
  is_current?: boolean;
}

export interface ApiErrorInfo {
  status: number;
  code: string;
  message: string;
  fieldErrors?: Record<string, string[]>;
  raw?: unknown;
}
