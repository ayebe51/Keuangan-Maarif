import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import AppSidebar from '@/components/layout/AppSidebar.vue';
import LoginView from '@/views/auth/LoginView.vue';
import { useAuthStore } from '@/stores/authStore';

function makeTestRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', redirect: '/dashboard' },
      { path: '/login', component: { template: '<div />' } },
      { path: '/dashboard', component: { template: '<div />' } },
      { path: '/transactions', component: { template: '<div />' } },
      { path: '/journals', component: { template: '<div />' } },
      { path: '/receivables', component: { template: '<div />' } },
      { path: '/funds', component: { template: '<div />' } },
      { path: '/reconciliations', component: { template: '<div />' } },
      { path: '/reports', component: { template: '<div />' } },
      { path: '/master-data', component: { template: '<div />' } },
      { path: '/periods', component: { template: '<div />' } },
      { path: '/admin', component: { template: '<div />' } },
      { path: '/settings', component: { template: '<div />' } },
    ],
  });
}

describe('P12.1 Atomic UI, Sidebar RBAC & LoginView', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  it('renders AppModal using native <dialog> without redundant role=dialog/aria-modal', () => {
    const wrapper = mount(AppModal, {
      props: {
        open: true,
        title: 'Konfirmasi Tutup Periode',
      },
      slots: {
        default: '<p>Apakah periode Maret 2026 siap ditutup?</p>',
      },
    });

    const dialog = wrapper.find('dialog');
    expect(dialog.exists()).toBe(true);
    expect(dialog.attributes('role')).toBeUndefined();
    expect(dialog.attributes('aria-modal')).toBeUndefined();
    expect(dialog.attributes('aria-labelledby')).toBeTruthy();
    expect(wrapper.find('h1').text()).toBe('Konfirmasi Tutup Periode');
  });

  it('renders DataTable with accessible region and explicit bank column labels', () => {
    const wrapper = mount(DataTable, {
      props: {
        label: 'Tabel Mutasi Bank',
        columns: [
          { key: 'ref', label: 'Referensi', mono: true },
          { key: 'debit', label: 'Debet Bank (Keluar)', align: 'right', mono: true },
          { key: 'credit', label: 'Kredit Bank (Masuk)', align: 'right', mono: true },
        ],
        rows: [{ id: 1, ref: 'TRX-1', debit: '0.00', credit: '852000.00' }],
      },
    });

    const region = wrapper.find('[role="region"]');
    expect(region.exists()).toBe(true);
    expect(region.attributes('tabindex')).toBe('0');
    expect(wrapper.text()).toContain('Debet Bank (Keluar)');
    expect(wrapper.text()).toContain('Kredit Bank (Masuk)');
  });

  it('renders StatusPill semantic tones', () => {
    const wrapper = mount(StatusPill, {
      props: { tone: 'gold' },
      slots: { default: 'Menunggu Approval' },
    });
    expect(wrapper.text()).toContain('Menunggu Approval');
  });

  it('filters AppSidebar menu by RBAC permissions and excludes RINCIAN MAKMUR', async () => {
    const router = makeTestRouter();
    await router.push('/reports');
    await router.isReady();

    const auth = useAuthStore();
    auth.user = {
      id: 7,
      name: 'Viewer',
      email: 'viewer@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'PCNU Cilacap' },
      roles: ['REPORT_VIEWER'],
      permissions: ['report.view', 'report.export'],
    };

    const wrapper = mount(AppSidebar, {
      global: {
        plugins: [router],
      },
    });

    const text = wrapper.text();
    expect(text).toContain('Dashboard');
    expect(text).toContain('Laporan Keuangan');
    expect(text).not.toContain('Pengguna & Audit');
    expect(text).not.toContain('Piutang Madrasah');
    expect(text.toUpperCase()).not.toContain('RINCIAN MAKMUR');
  });

  it('validates LoginView fields on submit and supports password visibility toggle', async () => {
    const router = makeTestRouter();
    await router.push('/login');
    await router.isReady();

    const wrapper = mount(LoginView, {
      global: {
        plugins: [router],
      },
    });

    const passInput = wrapper.find('#login-password');
    expect(passInput.attributes('type')).toBe('password');

    const toggleBtn = wrapper.find('button[aria-pressed]');
    expect(toggleBtn.attributes('aria-pressed')).toBe('false');
    await toggleBtn.trigger('click');
    expect(toggleBtn.attributes('aria-pressed')).toBe('true');
    expect(wrapper.find('#login-password').attributes('type')).toBe('text');

    vi.spyOn(console, 'warn').mockImplementation(() => {});
    await wrapper.find('form').trigger('submit');
    expect(wrapper.text()).toContain('Alamat email wajib diisi.');
  });
});
