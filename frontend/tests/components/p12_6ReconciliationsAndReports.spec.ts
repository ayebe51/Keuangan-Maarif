import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import ReconciliationsView from '@/views/reconciliations/ReconciliationsView.vue';
import ReportsView from '@/views/reports/ReportsView.vue';
import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { useAuthStore } from '@/stores/authStore';
import { OFFICIAL_REPORTS_CATALOG } from '@/types/reports';

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', redirect: '/reconciliations' },
      { path: '/reconciliations', component: { template: '<div />' } },
      { path: '/reports', component: { template: '<div />' } },
    ],
  });
}

function makeQueryPlugin() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return [VueQueryPlugin, { queryClient: client }] as const;
}

describe('P12.6 Rekonsiliasi Bank & Portal 13 Laporan Keuangan', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it('ReconciliationsView opens workbench, runs autoMatch & manualMatch, and enforces Maker-Checker finalization', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 77,
      name: 'Reconciler Approver',
      email: 'recon@test.org',
      organization: null,
      roles: ['APPROVER', 'RECONCILER'],
      permissions: [
        'reconciliation.view',
        'reconciliation.execute',
        'reconciliation.approve_exception',
      ],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.reconciliations.index) {
        return {
          data: {
            data: [
              {
                id: 9,
                bank_account_id: 1,
                fiscal_period_id: 3,
                reconciliation_date: '2026-03-31',
                period_start: '2026-03-01',
                period_end: '2026-03-31',
                statement_ending_balance: '10000000.00',
                book_ending_balance: '10000000.00',
                variance_amount: '0.00',
                status: 'pending_approval',
                created_by: 77,
                bank_account: { account_name: 'BRI Giro 308', account_number: '0106-308' },
              },
            ],
            current_page: 1,
            last_page: 1,
            total: 1,
            per_page: 25,
          },
        };
      }
      if (url === API_ENDPOINTS.reconciliations.show(9)) {
        return {
          data: {
            data: {
              id: 9,
              bank_account_id: 1,
              fiscal_period_id: 3,
              reconciliation_date: '2026-03-31',
              period_start: '2026-03-01',
              period_end: '2026-03-31',
              statement_ending_balance: '10000000.00',
              book_ending_balance: '10000000.00',
              variance_amount: '0.00',
              status: 'pending_approval',
              created_by: 77,
              bank_account: { account_name: 'BRI Giro 308', account_number: '0106-308' },
              items: [],
            },
          },
        };
      }
      if (url === API_ENDPOINTS.reconciliations.unmatched(9)) {
        return {
          data: {
            data: {
              unmatched_bank_transactions: [
                {
                  id: 101,
                  transaction_date: '2026-03-10',
                  description: 'Setoran Madrasah',
                  reference_number: 'REF1',
                  direction: 'IN',
                  amount: '500000.00',
                },
              ],
              unmatched_journal_lines: [
                {
                  id: 202,
                  journal_entry_id: 50,
                  entry_number: 'JE-050',
                  entry_date: '2026-03-10',
                  reference: null,
                  entry_description: 'Penerimaan Iuran',
                  debit: '500000.00',
                  credit: '0.00',
                },
              ],
            },
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'OK', data: {} },
    });

    const router = makeRouter();
    await router.push('/reconciliations');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(ReconciliationsView, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    const openBtn = wrapper.findAll('button').find((b) => b.text().includes('Buka Workbench'));
    await openBtn!.trigger('click');
    await flushPromises();

    // Maker (id=77) === created_by (77) -> Setujui & Finalisasi MUST be disabled
    const approveSessionBtn = wrapper.findAll('button').find((b) => b.text().includes('Setujui & Finalisasi'));
    expect(approveSessionBtn!.attributes('disabled')).toBeDefined();

    // Run Auto-Match L1/L2/L3
    const autoBtn = wrapper.findAll('button').find((b) => b.text().includes('Auto-Match'));
    await autoBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.reconciliations.autoMatch(9), {
      l2_window_days: 3,
    });

    // Select 1 bank tx & 1 journal line -> Pasangkan 1:1
    const checkboxes = wrapper.findAll('input[type="checkbox"]');
    expect(checkboxes).toHaveLength(2);
    await checkboxes[0].setValue(true);
    await checkboxes[1].setValue(true);
    await flushPromises();

    const manualBtn = wrapper.findAll('button').find((b) => b.text().includes('Pasangkan 1:1'));
    expect(manualBtn!.attributes('disabled')).toBeUndefined();
    await manualBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.reconciliations.manualMatch(9), {
      bank_transaction_id: 101,
      journal_line_id: 202,
      evidence: 'Pencocokan manual 1:1 oleh operator rekonsiliasi',
    });
  });

  it('ReportsView displays 12 reports catalog, triggers 4-level drill-down, and gates PDF/XLSX export on report.export', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 88,
      name: 'Report Viewer',
      email: 'viewer@test.org',
      organization: null,
      roles: ['REPORT_VIEWER'],
      permissions: ['report.view', 'report.export'],
    };

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.reports.balanceSheet || url === API_ENDPOINTS.reports.trialBalance) {
        return {
          data: {
            summary: { total_assets: '15000000.00' },
            rows: [
              { account_id: 10, account_code: '1110', account_name: 'Kas', ending_balance: '15000000.00' },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.reports.drillDown) {
        return {
          data: {
            target: { type: 'account', id: 10, label: '1110 Kas Tunai' },
            journal_entries: [{ id: 500, entry_number: 'JE-500', description: 'Setoran awal' }],
            sources: [{ source_type: 'business_transaction', source_id: 12 }],
            bank_transactions: [{ id: 900, amount: '15000000.00' }],
          },
        };
      }
      if (url === API_ENDPOINTS.reports.export('trial-balance')) {
        return {
          data: new Blob(['%PDF-1.4 mock'], { type: 'application/pdf' }),
          headers: {
            'content-type': 'application/pdf',
            'content-disposition': 'attachment; filename="neraca-saldo.pdf"',
          },
        };
      }
      return { data: { data: [] } };
    });

    const router = makeRouter();
    await router.push('/reports');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(ReportsView, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    // All 13 reports exist in catalog (incl. ISAK 35 Activity Statement)
    expect(OFFICIAL_REPORTS_CATALOG).toHaveLength(13);
    expect(wrapper.text()).toContain('Laporan Aktivitas Yayasan (ISAK 35)');
    expect(wrapper.text()).toContain('Neraca Saldo (Trial Balance)');
    expect(wrapper.text()).toContain('Rp 15.000.000,00');

    // Switch to Trial Balance
    const tbBtn = wrapper.findAll('button').find((b) => b.text().includes('Neraca Saldo (Trial Balance)'));
    await tbBtn!.trigger('click');
    await flushPromises();
    expect(getSpy).toHaveBeenCalledWith(API_ENDPOINTS.reports.trialBalance, expect.anything());

    // Open Forensic Drill-Down Drawer
    const drillBtn = wrapper.findAll('button').find((b) => b.text().includes('Drill-Down'));
    await drillBtn!.trigger('click');
    await flushPromises();
    expect(getSpy).toHaveBeenCalledWith(API_ENDPOINTS.reports.drillDown, {
      params: expect.objectContaining({ target_type: 'account', target_id: 10 }),
    });
    expect(wrapper.text()).toContain('JE-500');

    // Export PDF button present & calls blob export endpoint
    const exportPdfBtn = wrapper.findAll('button').find((b) => b.text().includes('Ekspor PDF'));
    expect(exportPdfBtn).toBeTruthy();
    await exportPdfBtn!.trigger('click');
    await flushPromises();
    expect(getSpy).toHaveBeenCalledWith(API_ENDPOINTS.reports.export('trial-balance'), {
      params: expect.objectContaining({ format: 'pdf' }),
      responseType: 'blob',
    });

    // Without report.export permission, export buttons must be hidden
    auth.user = {
      id: 89,
      name: 'Operator No Export',
      email: 'op-noexp@test.org',
      organization: null,
      roles: ['ACCOUNTING_OPERATOR'],
      permissions: ['report.view'],
    };
    await flushPromises();
    const exportAfterRevoke = wrapper.findAll('button').find((b) => b.text().includes('Ekspor PDF'));
    expect(exportAfterRevoke).toBeUndefined();
  });

  it('UAT Regression: ReconciliationsView renders bank_balance/book_balance and ForensicDrillDownDrawer formats Level 1-4 payload', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 90,
      name: 'Auditor UAT',
      email: 'auditor@test.org',
      organization: null,
      roles: ['AUDITOR'],
      permissions: ['reconciliation.view', 'report.view', 'report.export'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.reconciliations.index) {
        return {
          data: {
            data: [
              {
                id: 12,
                bank_account_id: 3,
                fiscal_period_id: 1,
                reconciliation_date: '2026-07-31',
                period_start: '2026-07-01',
                period_end: '2026-07-31',
                statement_opening_balance: '0.00',
                bank_balance: '672378216.00',
                book_balance: '672378216.00',
                difference: '0.00',
                status: 'completed',
                created_by: 91,
                bank_account: { account_name: 'Bank BRI Giro 304', account_number: '0106-01-000304-30-0' },
              },
            ],
            current_page: 1,
            last_page: 1,
            total: 1,
            per_page: 25,
          },
        };
      }
      if (url === API_ENDPOINTS.reconciliations.show(12)) {
        return {
          data: {
            data: {
              id: 12,
              bank_account_id: 3,
              fiscal_period_id: 1,
              reconciliation_date: '2026-07-31',
              period_start: '2026-07-01',
              period_end: '2026-07-31',
              statement_opening_balance: '0.00',
              bank_balance: '672378216.00',
              book_balance: '672378216.00',
              difference: '0.00',
              status: 'completed',
              created_by: 91,
              bank_account: { account_name: 'Bank BRI Giro 304', account_number: '0106-01-000304-30-0' },
              items: [],
            },
          },
        };
      }
      if (url === API_ENDPOINTS.reconciliations.unmatched(12)) {
        return {
          data: { data: { unmatched_bank_transactions: [], unmatched_journal_lines: [] } },
        };
      }
      if (url === API_ENDPOINTS.reports.balanceSheet || url === API_ENDPOINTS.reports.trialBalance) {
        return {
          data: {
            summary: { total_assets: '1882974383.00' },
            rows: [
              { account_id: 1130, account_code: '1130', account_name: 'Bank BRI Giro 304', ending_balance: '672378216.00' },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.reports.drillDown) {
        return {
          data: {
            target_type: 'account',
            target_id: 1130,
            account: {
              id: 1130,
              code: '1130',
              name: 'Bank BRI Giro 304',
              ending_balance: '672378216.00',
              period_debit: '800000000.00',
              period_credit: '127621784.00',
            },
            movements: [
              {
                journal_line_id: 1,
                debit: '1500000.00',
                credit: '0.00',
                journal_entry: { id: 700, entry_number: 'JE-2026-00700', entry_date: '2026-07-15', description: 'Setoran Madrasah' },
                evidence_chain: [
                  {
                    source_type: 'business_transaction',
                    source_id: 55,
                    bank_transaction: { id: 88, amount: '1500000.00' },
                    raw_source: { source_file: '7._JULI_2026.xlsx', source_row: 19 },
                  },
                ],
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const router = makeRouter();
    await router.push('/reconciliations');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const reconWrapper = mount(ReconciliationsView, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();
    expect(reconWrapper.text()).toContain('Rp 672.378.216,00');

    const openBtn = reconWrapper.findAll('button').find((b) => b.text().includes('Buka Workbench'));
    await openBtn!.trigger('click');
    await flushPromises();
    expect(reconWrapper.text()).toContain('Saldo Rekening Koran Akhir');
    expect(reconWrapper.text()).toContain('Rp 672.378.216,00');

    const reportWrapper = mount(ReportsView, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    const tbBtn = reportWrapper.findAll('button').find((b) => b.text().includes('Neraca Saldo (Trial Balance)'));
    await tbBtn!.trigger('click');
    await flushPromises();

    const drillBtn = reportWrapper.findAll('button').find((b) => b.text().includes('Drill-Down'));
    await drillBtn!.trigger('click');
    await flushPromises();

    expect(reportWrapper.text()).toContain('1130 — Bank BRI Giro 304');
    expect(reportWrapper.text()).toContain('JE-2026-00700');
    expect(reportWrapper.text()).toContain('7._JULI_2026.xlsx');
    expect(reportWrapper.text()).not.toContain('Level 1: Target Laporan\n{}');
  });
});
