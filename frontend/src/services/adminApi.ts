import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import type {
  AdminUserRecord,
  AuditLogPage,
  AuditLogRecord,
  OrganizationAdminRecord,
} from '@/types/admin';

export async function fetchAdminOrganizations(): Promise<OrganizationAdminRecord[]> {
  const { data } = await apiClient.get<{ data: OrganizationAdminRecord[] }>(API_ENDPOINTS.organizations);
  return data.data ?? [];
}

export async function createAdminOrganization(payload: {
  code: string;
  name: string;
  type?: string;
  address?: string | null;
  phone?: string | null;
  email?: string | null;
  npwp?: string | null;
  is_active?: boolean;
}): Promise<{ message: string; data: OrganizationAdminRecord }> {
  const { data } = await apiClient.post<{ message: string; data: OrganizationAdminRecord }>(
    API_ENDPOINTS.organizations,
    payload
  );
  return data;
}

export async function updateAdminOrganization(
  id: number,
  payload: Partial<{
    code: string;
    name: string;
    type: string;
    address: string | null;
    phone: string | null;
    email: string | null;
    npwp: string | null;
    is_active: boolean;
  }>
): Promise<{ message: string; data: OrganizationAdminRecord }> {
  const { data } = await apiClient.put<{ message: string; data: OrganizationAdminRecord }>(
    `${API_ENDPOINTS.organizations}/${id}`,
    payload
  );
  return data;
}

export async function fetchAdminUsers(): Promise<AdminUserRecord[]> {
  const { data } = await apiClient.get<{ data: AdminUserRecord[] }>(API_ENDPOINTS.users);
  return data.data ?? [];
}

export async function createAdminUser(payload: {
  organization_id?: number | null;
  name: string;
  email: string;
  password: string;
  phone?: string | null;
  is_active?: boolean;
  roles: string[];
}): Promise<{ message: string; data: AdminUserRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AdminUserRecord }>(
    API_ENDPOINTS.users,
    payload
  );
  return data;
}

export async function updateAdminUser(
  id: number,
  payload: {
    name?: string;
    email?: string;
    password?: string | null;
    phone?: string | null;
    is_active?: boolean;
    roles?: string[];
  }
): Promise<{ message: string; data: AdminUserRecord }> {
  const { data } = await apiClient.put<{ message: string; data: AdminUserRecord }>(
    `${API_ENDPOINTS.users}/${id}`,
    payload
  );
  return data;
}

export async function deleteAdminUser(id: number): Promise<{ message: string }> {
  const { data } = await apiClient.delete<{ message: string }>(`${API_ENDPOINTS.users}/${id}`);
  return data;
}

export async function fetchAuditLogs(params?: {
  page?: number;
  per_page?: number;
  action?: string;
  model_type?: string;
  date_from?: string;
  date_to?: string;
  search?: string;
}): Promise<AuditLogPage> {
  const { data } = await apiClient.get<AuditLogPage>(API_ENDPOINTS.auditLogs.index, { params });
  return data;
}

export async function fetchAuditLogDetail(id: number): Promise<AuditLogRecord> {
  const { data } = await apiClient.get<{ data: AuditLogRecord }>(API_ENDPOINTS.auditLogs.show(id));
  return data.data;
}
