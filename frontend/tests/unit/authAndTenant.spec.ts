import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { apiClient, ORG_STORAGE_KEY, TOKEN_STORAGE_KEY } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';

describe('authStore & Axios interceptors', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    localStorage.clear();
  });

  it('stores Bearer token and active organization on login and injects headers', async () => {
    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValueOnce({
      data: {
        message: 'Login berhasil.',
        token: 'test-sanctum-token-123',
        token_type: 'Bearer',
        user: {
          id: 5,
          name: 'Approver Cilacap',
          email: 'approver@maarif.or.id',
          organization: { id: 3, code: 'CILACAP', name: 'LP Ma’arif Cilacap' },
          roles: ['APPROVER'],
          permissions: ['journal.view', 'journal.approve', 'journal.post', 'report.view'],
        },
      },
    });

    const auth = useAuthStore();
    await auth.login('approver@maarif.or.id', 'secret123');

    expect(postSpy).toHaveBeenCalledTimes(1);
    expect(auth.isAuthenticated).toBe(true);
    expect(localStorage.getItem(TOKEN_STORAGE_KEY)).toBe('test-sanctum-token-123');
    expect(localStorage.getItem(ORG_STORAGE_KEY)).toBe('3');

    // Verify request interceptor attaches Authorization + X-Organization-ID
    const handlers = (
      apiClient.interceptors.request as unknown as {
        handlers: { fulfilled: (cfg: Record<string, unknown>) => Record<string, unknown> }[];
      }
    ).handlers;
    const reqConfig = handlers[0].fulfilled({ headers: {} });
    const headers = reqConfig.headers as Record<string, string>;
    expect(headers.Authorization).toBe('Bearer test-sanctum-token-123');
    expect(headers['X-Organization-ID']).toBe('3');

    postSpy.mockRestore();
  });

  it('clears session on clearSession', () => {
    localStorage.setItem(TOKEN_STORAGE_KEY, 'abc');
    localStorage.setItem(ORG_STORAGE_KEY, '1');
    const auth = useAuthStore();
    auth.clearSession();
    expect(auth.isAuthenticated).toBe(false);
    expect(localStorage.getItem(TOKEN_STORAGE_KEY)).toBeNull();
    expect(localStorage.getItem(ORG_STORAGE_KEY)).toBeNull();
  });

  it('auto-selects first active organization and loads fiscal periods for global SUPER_ADMIN with organization = null', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 1,
      name: 'Super Administrator',
      email: 'superadmin@maarif.org',
      organization: null,
      roles: ['SUPER_ADMIN'],
      permissions: ['organization.view', 'period.view', 'report.view'],
    };

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.organizations) {
        return {
          data: {
            data: [{ id: 1, code: 'LP-MAARIF-CLP', name: 'LP Ma\'arif NU PCNU Cilacap', is_active: true }],
          },
        };
      }
      if (url === API_ENDPOINTS.fiscalPeriods.index) {
        return {
          data: {
            data: [{ id: 7, code: '2026-07', name: 'Juli 2026', status: 'open', is_current: true }],
          },
        };
      }
      return { data: { data: [] } };
    });

    const tenant = useTenantStore();
    await tenant.bootstrapForUser(auth.user);

    expect(tenant.activeOrganizationId).toBe(1);
    expect(tenant.activeOrganization?.name).toBe('LP Ma\'arif NU PCNU Cilacap');
    expect(localStorage.getItem(ORG_STORAGE_KEY)).toBe('1');
    expect(tenant.activePeriod?.code).toBe('2026-07');

    getSpy.mockRestore();
  });
});
