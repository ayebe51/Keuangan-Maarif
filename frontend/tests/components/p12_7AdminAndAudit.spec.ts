import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import AdminView from '@/views/admin/AdminView.vue';
import UserManagementPanel from '@/components/admin/UserManagementPanel.vue';
import AuditTrailPanel from '@/components/admin/AuditTrailPanel.vue';
import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { useAuthStore } from '@/stores/authStore';

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', redirect: '/admin' },
      { path: '/admin', component: { template: '<div />' } },
    ],
  });
}

function makeQueryPlugin() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return [VueQueryPlugin, { queryClient: client }] as const;
}

describe('P12.7 Administrasi User, Organisasi & Audit Trail', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it('UserManagementPanel hides SUPER_ADMIN assignment for non-superadmin and submits user creation', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 1,
      name: 'Admin Keuangan',
      email: 'admin@maarif.org',
      organization: { id: 1, code: 'LP-MAARIF-CLP', name: 'LP Ma\'arif PCNU Cilacap' },
      roles: ['ACCOUNTING_ADMIN'],
      permissions: ['user.view', 'user.create', 'user.update', 'user.assign_role', 'organization.view'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.users) {
        return {
          data: {
            data: [
              {
                id: 2,
                organization_id: 1,
                name: 'Operator Satu',
                email: 'op@maarif.org',
                phone: null,
                is_active: true,
                organization: { id: 1, code: 'LP-MAARIF-CLP', name: 'LP Ma\'arif PCNU Cilacap' },
                roles: [{ name: 'ACCOUNTING_OPERATOR' }],
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.organizations) {
        return { data: { data: [{ id: 1, code: 'LP-MAARIF-CLP', name: 'LP Ma\'arif PCNU Cilacap' }] } };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'User berhasil dibuat.', data: { id: 99 } },
    });

    const router = makeRouter();
    await router.push('/admin');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(UserManagementPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('Operator Satu');
    const addBtn = wrapper.findAll('button').find((b) => b.text().includes('Tambah Pengguna'));
    await addBtn!.trigger('click');
    await flushPromises();

    // Primary operational roles shown immediately; SUPER_ADMIN must NOT be assignable by tenant admin
    expect(wrapper.text()).toContain('(KETUA)');
    expect(wrapper.text()).toContain('(SEKRETARIS)');
    expect(wrapper.text()).toContain('(STAFF_KEUANGAN)');
    expect(wrapper.text()).not.toContain('(SUPER_ADMIN)');

    const legacyToggle = wrapper.findAll('button').find((b) => b.text().includes('Peran Teknis / Legacy'));
    await legacyToggle!.trigger('click');
    await flushPromises();
    expect(wrapper.text()).not.toContain('(SUPER_ADMIN)');
    expect(wrapper.text()).toContain('(ACCOUNTING_OPERATOR)');

    await wrapper.get('input[type="text"]').setValue('Staff Baru');
    await wrapper.get('input[type="email"]').setValue('staff@maarif.org');
    await wrapper.get('input[type="password"]').setValue('password123');
    const createBtn = wrapper.findAll('button').find((b) => b.text().includes('Buat Pengguna'));
    await createBtn!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.users, expect.objectContaining({
      name: 'Staff Baru',
      email: 'staff@maarif.org',
    }));
  });

  it('AuditTrailPanel loads tenant logs and AdminView scopes tabs strictly for AUDITOR', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 7,
      name: 'Auditor Eksternal',
      email: 'auditor@maarif.org',
      organization: { id: 1, code: 'LP-MAARIF-CLP', name: 'LP Ma\'arif PCNU Cilacap' },
      roles: ['AUDITOR'],
      permissions: ['audit.view'],
    };

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.auditLogs.index) {
        return {
          data: {
            data: [
              {
                id: 501,
                action: 'JOURNAL_POSTED',
                model_type: 'JournalEntry',
                model_id: 42,
                notes: 'Posting jurnal resmi',
                occurred_at: '2026-03-20T10:00:00Z',
                user: { id: 2, name: 'Approver', email: 'app@maarif.org' },
              },
            ],
            current_page: 1,
            last_page: 1,
            total: 1,
            per_page: 25,
          },
        };
      }
      return { data: { data: [] } };
    });

    const router = makeRouter();
    await router.push('/admin');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const adminWrapper = mount(AdminView, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(adminWrapper.text()).toContain('Audit Trail');
    expect(adminWrapper.text()).not.toContain('Pengguna & Role RBAC');
    expect(getSpy).toHaveBeenCalledWith(API_ENDPOINTS.auditLogs.index, expect.anything());
    expect(adminWrapper.text()).toContain('JOURNAL_POSTED');

    const auditPanel = mount(AuditTrailPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();
    expect(auditPanel.text()).toContain('Posting jurnal resmi');
  });
});
