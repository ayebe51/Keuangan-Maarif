import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { NAV_ITEMS } from '@/router/navigation';
import { formatRoleLabel } from '@/types/admin';
import { useAuthStore } from '@/stores/authStore';
import { apiClient } from '@/services/api';
import ProfileSettingsPanel from '@/components/settings/ProfileSettingsPanel.vue';

function visibleNavIds(permissions: string[]): string[] {
  return NAV_ITEMS.filter(
    (item) =>
      item.permissions.length === 0 || item.permissions.some((p) => permissions.includes(p))
  ).map((item) => item.id);
}

describe('Operational 3-User RBAC Model (Ketua, Sekretaris, Staff Keuangan)', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.restoreAllMocks();
    Object.defineProperty(window, 'matchMedia', {
      writable: true,
      value: vi.fn().mockImplementation((query: string) => ({
        matches: false,
        media: query,
        onchange: null,
        addListener: vi.fn(),
        removeListener: vi.fn(),
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
        dispatchEvent: vi.fn(),
      })),
    });
  });

  it('formats operational and legacy role codes into friendly Indonesian labels', () => {
    expect(formatRoleLabel('KETUA')).toBe('Ketua');
    expect(formatRoleLabel('SEKRETARIS')).toBe('Sekretaris');
    expect(formatRoleLabel('STAFF_KEUANGAN')).toBe('Staff Keuangan');
    expect(formatRoleLabel('STAFF_ABSENSI')).toBe('Staff Absensi (PWA)');
    expect(formatRoleLabel('SUPER_ADMIN')).toBe('Super Admin');
    expect(formatRoleLabel(undefined)).toBe('Pengguna');
  });

  it('computes exact sidebar module visibility for KETUA (Option A), STAFF_KEUANGAN, and SEKRETARIS', () => {
    const ketuaPerms = [
      'coa.view',
      'period.view',
      'journal.view',
      'journal.review',
      'journal.approve',
      'journal.post',
      'receivable.view',
      'fund.view',
      'fund.approve',
      'payroll.view',
      'payroll.approve',
      'payroll.export',
      'reconciliation.view',
      'reconciliation.approve_exception',
      'report.view',
      'report.export',
      'audit.view',
    ];
    const ketuaMenus = visibleNavIds(ketuaPerms);
    expect(ketuaMenus).toEqual([
      'dashboard',
      'journals',
      'receivables',
      'tuition',
      'payroll',
      'funds',
      'reconciliations',
      'reports',
      'admin',
      'settings',
    ]);
    expect(ketuaMenus).not.toContain('transactions');
    expect(ketuaMenus).not.toContain('master-data');
    expect(ketuaMenus).not.toContain('periods');

    const staffPerms = [
      'coa.view',
      'coa.manage',
      'period.view',
      'period.manage',
      'master_data.view',
      'master_data.manage',
      'bank.view',
      'bank.manage',
      'bank.import',
      'bank.normalize',
      'classification.view',
      'classification.review',
      'classification.override',
      'journal.view',
      'journal.create',
      'journal.review',
      'receivable.view',
      'receivable.create',
      'receivable.allocate',
      'fund.view',
      'fund.manage',
      'fund.allocate',
      'fund.realize',
      'fund.return',
      'payroll.view',
      'payroll.manage_master',
      'payroll.manage_attendance',
      'payroll.generate_run',
      'payroll.export',
      'payroll.pwa_scan',
      'payroll.manage_devices',
      'reconciliation.view',
      'reconciliation.execute',
      'report.view',
      'report.export',
    ];
    const staffMenus = visibleNavIds(staffPerms);
    expect(staffMenus).not.toContain('admin');
    expect(staffMenus).toContain('transactions');
    expect(staffMenus).toContain('master-data');
    expect(staffMenus).toContain('periods');

    const sekretarisPerms = [...staffPerms, 'user.view', 'organization.view', 'audit.view', 'period.close'];
    expect(visibleNavIds(sekretarisPerms)).toHaveLength(NAV_ITEMS.length);
  });

  it('renders friendly role label and submits self-service password change in ProfileSettingsPanel', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', component: { template: '<div />' } },
        { path: '/login', component: { template: '<div />' } },
      ],
    });
    await router.push('/');
    await router.isReady();

    const auth = useAuthStore();
    auth.token = 'test-token';
    auth.user = {
      id: 10,
      name: "Ketua LP Ma'arif NU Cilacap",
      email: 'ketua@maarif-cilacap.org',
      organization: { id: 1, code: 'LP-MAARIF-CLP', name: "LP Ma'arif NU PCNU Cilacap" },
      roles: ['KETUA'],
      permissions: ['report.view', 'journal.approve', 'audit.view'],
    };

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Kata sandi berhasil diperbarui.' },
    });

    const wrapper = mount(ProfileSettingsPanel, {
      global: { plugins: [router] },
    });

    expect(wrapper.text()).toContain('Ketua');
    expect(wrapper.text()).toContain('Ubah Kata Sandi Akun');

    await wrapper.find('#prof-current-password').setValue('password123');
    await wrapper.find('#prof-new-password').setValue('SandiBaru2026!');
    await wrapper.find('#prof-confirm-password').setValue('SandiBaru2026!');
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith('/auth/change-password', {
      current_password: 'password123',
      password: 'SandiBaru2026!',
      password_confirmation: 'SandiBaru2026!',
    });
  });
});
