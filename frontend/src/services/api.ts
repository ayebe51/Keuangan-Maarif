import axios, { type AxiosError, type InternalAxiosRequestConfig } from 'axios';
import type { ApiErrorInfo } from '@/types/auth';

export const TOKEN_STORAGE_KEY = 'maarif_auth_token';
export const ORG_STORAGE_KEY = 'maarif_active_org_id';

export const apiClient = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || '/api/v1',
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
  timeout: 30000,
});

let unauthorizedHandler: (() => void) | null = null;

export function registerUnauthorizedHandler(handler: () => void): void {
  unauthorizedHandler = handler;
}

apiClient.interceptors.request.use((config: InternalAxiosRequestConfig) => {
  if (typeof localStorage !== 'undefined') {
    const token = localStorage.getItem(TOKEN_STORAGE_KEY);
    if (token) {
      config.headers.Authorization = `Bearer ${token}`;
    }

    const activeOrgId = localStorage.getItem(ORG_STORAGE_KEY);
    if (activeOrgId && activeOrgId.trim() !== '') {
      config.headers['X-Organization-ID'] = activeOrgId.trim();
    }
  }
  return config;
});

apiClient.interceptors.response.use(
  (response) => response,
  (error: AxiosError) => {
    const reqUrl = String(error.config?.url ?? '');
    if (error.response?.status === 401 && unauthorizedHandler && !reqUrl.includes('/pwa-attendance/')) {
      unauthorizedHandler();
    }
    return Promise.reject(error);
  }
);

export function extractApiError(error: unknown): ApiErrorInfo {
  if (axios.isAxiosError(error)) {
    const status = error.response?.status ?? 0;
    const data = error.response?.data as
      | { message?: string; error?: string; error_code?: string; errors?: Record<string, string[]> }
      | undefined;

    return {
      status,
      code: data?.error ?? data?.error_code ?? (status ? `HTTP_${status}` : 'NETWORK_ERROR'),
      message:
        data?.message ||
        (status === 0
          ? 'Tidak dapat terhubung ke server API. Periksa koneksi jaringan atau server backend.'
          : 'Terjadi kesalahan saat memproses permintaan.'),
      fieldErrors: data?.errors,
      raw: data,
    };
  }

  return {
    status: 0,
    code: 'UNKNOWN_ERROR',
    message: error instanceof Error ? error.message : 'Terjadi kesalahan yang tidak diketahui.',
  };
}
