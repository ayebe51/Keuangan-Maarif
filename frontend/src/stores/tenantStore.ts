import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { apiClient, ORG_STORAGE_KEY } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { useAuthStore } from '@/stores/authStore';
import type { FiscalPeriodSummary, OrganizationSummary } from '@/types/auth';

export const useTenantStore = defineStore('tenant', () => {
  const organizations = ref<OrganizationSummary[]>([]);
  const activeOrganization = ref<OrganizationSummary | null>(null);
  const fiscalPeriods = ref<FiscalPeriodSummary[]>([]);
  const activePeriod = ref<FiscalPeriodSummary | null>(null);

  const activeOrganizationId = computed<number | null>(() => activeOrganization.value?.id ?? null);

  function setActiveOrganization(org: OrganizationSummary | null) {
    activeOrganization.value = org;
    if (typeof localStorage !== 'undefined') {
      if (org?.id) {
        localStorage.setItem(ORG_STORAGE_KEY, String(org.id));
      } else {
        localStorage.removeItem(ORG_STORAGE_KEY);
      }
    }
  }

  async function loadOrganizations() {
    const { data } = await apiClient.get<{ data: OrganizationSummary[] }>(API_ENDPOINTS.organizations);
    organizations.value = data.data ?? [];
  }

  async function loadFiscalPeriods() {
    if (!activeOrganization.value?.id) return;
    const auth = useAuthStore();
    const canViewPeriod =
      auth.roles.includes('SUPER_ADMIN') ||
      ['period.view', 'period.manage', 'period.close', 'period.reopen'].some((p) =>
        auth.permissions.includes(p)
      );
    if (!canViewPeriod) {
      fiscalPeriods.value = [];
      activePeriod.value = null;
      return;
    }
    try {
      const { data } = await apiClient.get<{ data: FiscalPeriodSummary[] }>(API_ENDPOINTS.fiscalPeriods.index);
      fiscalPeriods.value = data.data ?? [];
      activePeriod.value =
        fiscalPeriods.value.find((p) => p.is_current) ??
        fiscalPeriods.value.find((p) => p.status === 'open') ??
        fiscalPeriods.value[0] ??
        null;
    } catch {
      fiscalPeriods.value = [];
    }
  }

  async function switchOrganization(organizationId: number) {
    const { data } = await apiClient.post<{ organization: OrganizationSummary }>(
      API_ENDPOINTS.auth.switchOrganization,
      { organization_id: organizationId }
    );
    setActiveOrganization(data.organization);
    await loadFiscalPeriods();
  }

  function reset() {
    organizations.value = [];
    activeOrganization.value = null;
    fiscalPeriods.value = [];
    activePeriod.value = null;
  }

  return {
    organizations,
    activeOrganization,
    activeOrganizationId,
    fiscalPeriods,
    activePeriod,
    setActiveOrganization,
    loadOrganizations,
    loadFiscalPeriods,
    switchOrganization,
    reset,
  };
});
