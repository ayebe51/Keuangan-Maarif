import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import { AxiosError, AxiosHeaders } from 'axios';
import WalletBalanceGrid from '@/components/dashboard/WalletBalanceGrid.vue';
import CashFlowChart from '@/components/dashboard/CashFlowChart.vue';
import DashboardView from '@/views/dashboard/DashboardView.vue';
import MasterDataView from '@/views/master-data/MasterDataView.vue';
import FiscalPeriodView from '@/views/periods/FiscalPeriodView.vue';
import { apiClient } from '@/services/api';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';
import type { CashFlowReportResponse, DashboardReportResponse } from '@/types/accounting';

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', redirect: '/dashboard' },
      { path: '/dashboard', component: { template: '<div />' } },
      { path: '/transactions', component: { template: '<div />' } },
      { path: '/journals', component: { template: '<div />' } },
      { path: '/receivables', component: { template: '<div />' } },
      { path: '/funds', component: { template: '<div />' } },
      { path: '/reconciliations', component: { template: '<div />' } },
      { path: '/reports', component: { template: '<div />' } },
      { path: '/master-data', component: { template: '<div />' } },
      { path: '/periods', component: { template: '<div />' } },
    ],
  });
}

function makeQueryPlugin() {
  const client = new QueryClient({
    defaultOptions: {
      queries: { retry: false },
    },
  });
  return [VueQueryPlugin, { queryClient: client }] as const;
}

const sampleDashboard: DashboardReportResponse = {
  report_type: 'dashboard',
  as_of_date: '2026-03-31',
  filters: {},
  cash_position: {
    total_cash_and_bank_gl: '1234243037.00',
    total_restricted_funds_21xx: '310000000.00',
    total_fund_committed: '45000000.00',
    total_fund_available: '265000000.00',
    total_unapplied_cash_2200: '15000000.00',
    total_unrestricted_cash: '909243037.00',
    gl_tie_out_variance: '0.00',
    is_tied_to_gl: true,
    by_cash_account: [
      {
        account_id: 1120,
        account_code: '1120',
        account_name: 'Bank BRI Giro 308',
        bank_account_id: 1,
        bank_name: 'BRI Giro 308',
        bank_account_number: '0106-01-000308-30-8',
        gl_cash_balance: '72125396.20',
        restricted_fund_balance: '20000000.00',
        net_unrestricted_cash: '52125396.20',
      },
    ],
  },
  financial_position: {
    total_assets: '1450000000.00',
    total_liabilities: '325000000.00',
    total_equity: '1125000000.00',
    cumulative_revenue: '250000000.00',
    cumulative_expense: '120000000.00',
    cumulative_surplus_deficit: '130000000.00',
    balance_sheet_variance: '0.00',
    is_balanced: true,
  },
  period_performance: {
    date_from: '2026-03-01',
    date_to: '2026-03-31',
    period_revenue: '185000000.00',
    period_expense: '92000000.00',
    period_surplus_deficit: '93000000.00',
  },
  receivables_kpi: {
    total_receivables_count: 12,
    outstanding_invoices_count: 4,
    total_original_amount: '150000000.00',
    total_paid_amount: '110000000.00',
    total_outstanding_amount: '40000000.00',
    total_overdue_amount: '12500000.00',
    reconciliation_status: 'BALANCED',
  },
  reconciliation_kpi: {
    session_count: 3,
    completed_count: 3,
    balanced_count: 3,
    unreconciled_bank_transactions_count: 0,
  },
  operational_queues: {
    unclassified_bank_transactions_count: 2,
    unreconciled_bank_transactions_count: 0,
    draft_journal_entries_count: 1,
    pending_fund_allocations_count: 0,
  },
  integrity_status: {
    balance_sheet_balanced: true,
    real_cash_tied_to_gl: true,
    receivable_subledger_status: 'BALANCED',
    fund_subledger_status: 'BALANCED',
    all_ledgers_healthy: true,
  },
  recent_posted_journals: [
    {
      id: 10,
      entry_number: 'JE-202603-0010',
      entry_date: '2026-03-28',
      entry_type: 'receipt',
      status: 'posted',
      description: 'Setoran MI Darwata Sindangbarang',
      total_amount: '852000.00',
    },
  ],
};

const sampleCashFlow: CashFlowReportResponse = {
  report_type: 'cash-flow',
  as_of_date: '2026-03-31',
  summary: {
    opening_cash: '1141243037.00',
    total_inflows: '185000000.00',
    total_outflows: '92000000.00',
    net_cash_change: '93000000.00',
    ending_cash: '1234243037.00',
    gl_ending_cash: '1234243037.00',
    variance: '0.00',
    is_tied_to_gl: true,
  },
  sections: {
    operating_in: { items: [{ amount: '185000000.00' }], total: '185000000.00' },
    operating_out: { items: [{ amount: '92000000.00' }], total: '92000000.00' },
    restricted_fund: { items: [], total: '0.00' },
    transfer: { items: [], total: '0.00' },
  },
};

describe('P12.2 Dashboard, Master Data, Fiscal Periods & RBAC', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it('renders WalletBalanceGrid and emits bank_account_id selection', async () => {
    const router = makeRouter();
    const wrapper = mount(WalletBalanceGrid, {
      props: {
        accounts: sampleDashboard.cash_position.by_cash_account,
        selectedBankAccountId: null,
      },
      global: { plugins: [router] },
    });

    expect(wrapper.text()).toContain('BRI Giro 308');
    expect(wrapper.text()).toContain('Rp 72.125.396,20');

    const btn = wrapper.find('button[aria-pressed]');
    expect(btn.attributes('aria-pressed')).toBe('false');
    await btn.trigger('click');
    expect(wrapper.emitted('select')?.[0]).toEqual([1]);
  });

  it('renders CashFlowChart with exact Rupiah values and interactive bar selection', async () => {
    const router = makeRouter();
    const wrapper = mount(CashFlowChart, {
      props: {
        cashFlow: sampleCashFlow,
      },
      global: { plugins: [router] },
    });

    expect(wrapper.text()).toContain('Rp 1.141.243.037,00');
    expect(wrapper.text()).toContain('Rp 1.234.243.037,00');
    expect(wrapper.text()).toContain('Sesuai Buku Besar (11xx)');

    const buttons = wrapper.findAll('button[aria-pressed]');
    expect(buttons.length).toBe(4);
    await buttons[1].trigger('click');
    expect(wrapper.text()).toContain('Kas Keluar Operasional');
  });

  it('loads DashboardView from /reports/dashboard and /reports/cash-flow with zero RINCIAN MAKMUR', async () => {
    const router = makeRouter();
    await router.push('/dashboard');
    await router.isReady();

    const auth = useAuthStore();
    auth.user = {
      id: 2,
      name: 'Admin Keuangan',
      email: 'admin@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'LP Maarif Cilacap' },
      roles: ['ACCOUNTING_ADMIN'],
      permissions: ['report.view', 'journal.view', 'bank.view', 'reconciliation.view', 'fund.view'],
    };

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === '/reports/dashboard') return { data: sampleDashboard };
      if (url === '/reports/cash-flow') return { data: sampleCashFlow };
      return { data: { data: [] } };
    });

    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(DashboardView, {
      global: {
        plugins: [router, [plugin, opts]],
      },
    });

    await flushPromises();

    expect(getSpy).toHaveBeenCalledWith('/reports/dashboard', expect.any(Object));
    expect(getSpy).toHaveBeenCalledWith('/reports/cash-flow', expect.any(Object));
    expect(wrapper.text()).toContain('Rp 1.234.243.037,00');
    expect(wrapper.text()).toContain('Kas Bebas Siap Pakai');
    expect(wrapper.text()).toContain('Rp 909.243.037,00');
    expect(wrapper.text()).toContain('Aman Digunakan');
    expect(wrapper.text()).toContain('Total Aset (Neraca)');
    expect(wrapper.text()).toContain('Rp 1.450.000.000,00');
    expect(wrapper.text()).toContain('JE-202603-0010');
    expect(wrapper.text()).toContain('28 Mar 2026');
    expect(wrapper.text().toUpperCase()).not.toContain('RINCIAN MAKMUR');
  });

  it('renders DashboardView Card 2 Free Cash in COVERED_ACTIVE_ONLY and TIGHT_DEFICIT modes with historical bridge', async () => {
    const router = makeRouter();
    await router.push('/dashboard');
    await router.isReady();

    const auth = useAuthStore();
    auth.user = {
      id: 2,
      name: 'Admin Keuangan',
      email: 'admin@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'LP Maarif Cilacap' },
      roles: ['ACCOUNTING_ADMIN'],
      permissions: ['report.view', 'journal.view', 'bank.view', 'reconciliation.view', 'fund.view'],
    };

    const julyLikeDashboard: DashboardReportResponse = {
      ...sampleDashboard,
      as_of_date: '2026-07-31',
      cash_position: {
        ...sampleDashboard.cash_position,
        is_bank_filtered: false,
        total_cash_and_bank_gl: '1358934388.00',
        total_restricted_funds_21xx: '2002059022.00',
        active_program_restricted_funds_21xx: '970230328.20',
        historical_restricted_funds_21xx: '1031828693.80',
        total_unapplied_cash_2200: '1000.00',
        total_unrestricted_cash: '-643125634.00',
        spendable_free_cash: '0.00',
        cash_after_active_programs: '388703059.80',
        receivables_1210_backing_21xx: '539610578.00',
        employee_advances_1220_kasbon: '14150000.00',
        net_economic_liquidity_with_ar_and_bon: '-89365056.00',
        liquidity_status: 'COVERED_ACTIVE_ONLY',
      },
      period_performance: {
        date_from: '2026-07-01',
        date_to: '2026-07-31',
        period_revenue: '97487999.00',
        period_expense: '102947548.00',
        period_surplus_deficit: '-5459549.00',
      },
    };

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === '/reports/dashboard') return { data: julyLikeDashboard };
      if (url === '/reports/cash-flow') return { data: sampleCashFlow };
      return { data: { data: [] } };
    });

    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(DashboardView, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(getSpy).toHaveBeenCalledWith('/reports/dashboard', expect.any(Object));
    expect(wrapper.find('.maarif-card--tone-warn').exists()).toBe(true);
    expect(wrapper.text()).toContain('Terikat Kewajiban');
    expect(wrapper.text()).toContain('Rp 0,00');
    expect(wrapper.text()).toContain('-Rp 643.125.634,00');
    expect(wrapper.text()).toContain('+Rp 388.703.059,80');
    expect(wrapper.text()).toContain('Rp 1.031.828.693,80');
    expect(wrapper.text()).toContain('Rp 14.150.000,00');

    // Switch to TIGHT_DEFICIT scenario
    getSpy.mockImplementation(async (url) => {
      if (url === '/reports/dashboard') {
        return {
          data: {
            ...julyLikeDashboard,
            cash_position: {
              ...julyLikeDashboard.cash_position,
              cash_after_active_programs: '-400000000.00',
              liquidity_status: 'TIGHT_DEFICIT',
            },
          },
        };
      }
      if (url === '/reports/cash-flow') return { data: sampleCashFlow };
      return { data: { data: [] } };
    });

    await wrapper.get('button').trigger('click');
    await flushPromises();
    expect(wrapper.find('.maarif-card--tone-bad').exists()).toBe(true);
    expect(wrapper.text()).toContain('Defisit Likuiditas');
  });

  it('skips /fiscal-periods bootstrap fetch for roles without period.view', async () => {
    const getSpy = vi.spyOn(apiClient, 'get').mockResolvedValue({ data: { data: [] } });
    const auth = useAuthStore();
    const tenant = useTenantStore();

    auth.user = {
      id: 8,
      name: 'Viewer',
      email: 'viewer@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'LP Maarif Cilacap' },
      roles: ['REPORT_VIEWER'],
      permissions: ['report.view', 'report.export'],
    };
    tenant.setActiveOrganization({ id: 1, code: 'PCNU', name: 'LP Maarif Cilacap' });

    await tenant.loadFiscalPeriods();
    expect(getSpy).not.toHaveBeenCalled();
  });

  it('filters MasterDataView tabs by RBAC and hides write buttons for read-only roles', async () => {
    const router = makeRouter();
    await router.push('/master-data');
    await router.isReady();

    const auth = useAuthStore();
    auth.user = {
      id: 9,
      name: 'Auditor',
      email: 'auditor@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'LP Maarif Cilacap' },
      roles: ['AUDITOR'],
      permissions: ['coa.view', 'report.view', 'audit.view'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === '/accounts/tree') {
        return {
          data: {
            data: [
              {
                id: 1,
                organization_id: 1,
                parent_id: null,
                account_type: 'asset',
                normal_balance: 'debit',
                code: '1000',
                name: 'ASET',
                description: null,
                is_postable: false,
                is_active: true,
                sort_order: 1,
                children: [],
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(MasterDataView, {
      global: { plugins: [router, [plugin, opts]] },
    });

    await flushPromises();

    expect(wrapper.text()).toContain('Bagan Akun (COA)');
    expect(wrapper.text()).toContain('1000');
    expect(wrapper.text()).toContain('ASET');
    const hasAddBtn = wrapper.findAll('button').some((b) => b.text().includes('Tambah Akun'));
    expect(hasAddBtn).toBe(false);
    expect(wrapper.text()).not.toContain('Rekening Bank');
  });

  it('displays 409 SUBLEDGER_GL_DISCREPANCY blocker modal when period close fails', async () => {
    const router = makeRouter();
    await router.push('/periods');
    await router.isReady();

    const auth = useAuthStore();
    const tenant = useTenantStore();
    auth.user = {
      id: 1,
      name: 'Admin',
      email: 'admin@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'LP Maarif Cilacap' },
      roles: ['ACCOUNTING_ADMIN'],
      permissions: ['period.view', 'period.manage', 'period.close', 'period.reopen', 'coa.view'],
    };
    tenant.setActiveOrganization({ id: 1, code: 'PCNU', name: 'LP Maarif Cilacap' });

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === '/fiscal-periods') {
        return {
          data: {
            data: [
              {
                id: 3,
                organization_id: 1,
                code: '2026-03',
                name: 'Maret 2026',
                period_type: 'monthly',
                start_date: '2026-03-01',
                end_date: '2026-03-31',
                status: 'open',
                is_current: true,
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const discrepancyError = new AxiosError(
      'Request failed with status code 409',
      'ERR_BAD_REQUEST',
      undefined,
      undefined,
      {
        status: 409,
        statusText: 'Conflict',
        headers: {},
        config: { headers: new AxiosHeaders() },
        data: {
          message: 'Subledger Piutang tidak cocok dengan GL 1210.',
          error_code: 'SUBLEDGER_GL_DISCREPANCY',
          reconciliation: {
            receivable_reconciliation: {
              subledger_total: '500000.00',
              gl_balance: '525000.00',
              discrepancy: '25000.00',
              status: 'DISCREPANCY',
            },
          },
        },
      }
    );

    vi.spyOn(apiClient, 'post').mockRejectedValueOnce(discrepancyError);

    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(FiscalPeriodView, {
      global: { plugins: [router, [plugin, opts]] },
    });

    await flushPromises();

    // Click Tutup Buku button in row
    const closeBtn = wrapper.findAll('button').find((b) => b.text().includes('Tutup Buku'));
    expect(closeBtn).toBeTruthy();
    await closeBtn!.trigger('click');

    // Confirm in ConfirmDialog
    const confirmBtn = wrapper.findAll('button').find((b) => b.text() === 'Tutup Periode');
    expect(confirmBtn).toBeTruthy();
    await confirmBtn!.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('Penutupan Periode Diblokir');
    expect(wrapper.text()).toContain('SUBLEDGER_GL_DISCREPANCY');
    expect(wrapper.text()).toContain('Rp 25.000,00');
  });
});
