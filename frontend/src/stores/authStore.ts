import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { apiClient, ORG_STORAGE_KEY, TOKEN_STORAGE_KEY } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import type { AuthUser, LoginResponse, MeResponse } from '@/types/auth';

export const useAuthStore = defineStore('auth', () => {
  const token = ref<string | null>(
    typeof localStorage !== 'undefined' ? localStorage.getItem(TOKEN_STORAGE_KEY) : null
  );
  const user = ref<AuthUser | null>(null);
  const hydrated = ref(false);
  const loading = ref(false);

  const isAuthenticated = computed(() => Boolean(token.value && user.value));
  const roles = computed<string[]>(() => user.value?.roles ?? []);
  const permissions = computed<string[]>(() => user.value?.permissions ?? []);

  function persistToken(nextToken: string | null) {
    token.value = nextToken;
    if (typeof localStorage === 'undefined') return;
    if (nextToken) {
      localStorage.setItem(TOKEN_STORAGE_KEY, nextToken);
    } else {
      localStorage.removeItem(TOKEN_STORAGE_KEY);
    }
  }

  function syncOrganizationStorage(authUser: AuthUser | null) {
    if (typeof localStorage === 'undefined') return;
    const activeOrgId = authUser?.active_organization?.id ?? authUser?.organization?.id;
    if (activeOrgId) {
      localStorage.setItem(ORG_STORAGE_KEY, String(activeOrgId));
    }
  }

  async function login(email: string, password: string): Promise<AuthUser> {
    loading.value = true;
    try {
      const { data } = await apiClient.post<LoginResponse>(API_ENDPOINTS.auth.login, {
        email,
        password,
        device_name: 'LP Maarif Web SPA',
      });
      persistToken(data.token);
      user.value = data.user;
      hydrated.value = true;
      syncOrganizationStorage(data.user);
      return data.user;
    } finally {
      loading.value = false;
    }
  }

  async function fetchMe(): Promise<AuthUser | null> {
    if (!token.value) {
      hydrated.value = true;
      return null;
    }

    loading.value = true;
    try {
      const { data } = await apiClient.get<MeResponse>(API_ENDPOINTS.auth.me);
      user.value = data.user;
      hydrated.value = true;
      syncOrganizationStorage(data.user);
      return data.user;
    } catch {
      clearSession();
      return null;
    } finally {
      loading.value = false;
    }
  }

  async function changePassword(payload: {
    current_password: string;
    password: string;
    password_confirmation: string;
  }): Promise<{ message: string }> {
    const { data } = await apiClient.post<{ message: string }>(
      API_ENDPOINTS.auth.changePassword,
      payload
    );
    return data;
  }

  async function logout(): Promise<void> {
    try {
      if (token.value) {
        await apiClient.post(API_ENDPOINTS.auth.logout);
      }
    } catch {
      // Ignore network errors during logout cleanup
    } finally {
      clearSession();
    }
  }

  function clearSession(): void {
    persistToken(null);
    user.value = null;
    hydrated.value = true;
    if (typeof localStorage !== 'undefined') {
      localStorage.removeItem(ORG_STORAGE_KEY);
    }
  }

  return {
    token,
    user,
    hydrated,
    loading,
    isAuthenticated,
    roles,
    permissions,
    login,
    fetchMe,
    changePassword,
    logout,
    clearSession,
  };
});
