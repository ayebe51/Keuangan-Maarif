import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import ActivityStatementReportView from '@/components/reports/renderers/ActivityStatementReportView.vue';
import BalanceSheetReportView from '@/components/reports/renderers/BalanceSheetReportView.vue';
import CashFlowReportView from '@/components/reports/renderers/CashFlowReportView.vue';
import RealCashBreakdownReportView from '@/components/reports/renderers/RealCashBreakdownReportView.vue';
import ReportsView from '@/views/reports/ReportsView.vue';
import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { useAuthStore } from '@/stores/authStore';
import type {
  ActivityStatementReportPayload,
  BalanceSheetReportPayload,
  CashFlowReportPayload,
  RealCashBreakdownReportPayload,
} from '@/types/reports';

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/reports', component: { template: '<div />' } }],
  });
}

function makeQueryPlugin() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return [VueQueryPlugin, { queryClient: client }] as const;
}

const BALANCE_SHEET_FIXTURE: BalanceSheetReportPayload = {
  report_type: 'balance-sheet',
  as_of_date: '2026-07-31',
  filters: { organization_id: 1, as_of_date: '2026-07-31' },
  assets: {
    cash_and_bank: {
      items: [
        {
          account_id: 101,
          account_code: '1110',
          account_name: 'Kas Tunai LP Ma\'arif',
          report_group: 'Kas & Bank',
          balance: '89544000.00',
        },
        {
          account_id: 102,
          account_code: '1120',
          account_name: 'Bank BRI Giro 308',
          report_group: 'Kas & Bank',
          balance: '100000000000.50',
        },
      ],
      subtotal: '100089544000.50',
    },
    receivables: {
      items: [
        {
          account_id: 110,
          account_code: '1210',
          account_name: 'Piutang Madrasah',
          report_group: 'Piutang',
          balance: '170271020.00',
        },
        {
          account_id: 111,
          account_code: '1220',
          account_name: 'Piutang Karyawan / Kasbon',
          report_group: 'Piutang',
          balance: '14150000.00',
        },
      ],
      subtotal: '184421020.00',
    },
    other_assets: {
      items: [
        {
          account_id: 120,
          account_code: '1510',
          account_name: 'Inventaris Kantor',
          report_group: 'Aset Tetap',
          balance: '25000000.00',
        },
      ],
      subtotal: '25000000.00',
    },
    total_assets: '100298965020.50',
  },
  liabilities: {
    restricted_funds: {
      items: [
        {
          account_id: 210,
          account_code: '2150',
          account_name: 'Dana Program Terikat',
          report_group: 'Dana Terikat',
          balance: '50000000.00',
        },
      ],
      subtotal: '50000000.00',
    },
    unapplied_cash: {
      items: [
        {
          account_id: 220,
          account_code: '2200',
          account_name: 'Unapplied Cash / Titipan',
          report_group: 'Titipan',
          balance: '151000.00',
        },
      ],
      subtotal: '151000.00',
    },
    other_liabilities: {
      items: [
        {
          account_id: 230,
          account_code: '2310',
          account_name: 'Utang Percetakan',
          report_group: 'Liabilitas Lain',
          balance: '12500000.00',
        },
      ],
      subtotal: '12500000.00',
    },
    total_liabilities: '62651000.00',
  },
  equity: {
    items: [
      {
        account_id: 310,
        account_code: '3100',
        account_name: 'Aset Neto Awal Tanpa Pembatasan',
        report_group: 'Aset Neto',
        balance: '100200000000.50',
      },
    ],
    base_equity_total: '100200000000.50',
    current_period_revenue: '55000000.00',
    current_period_expense: '18685980.00',
    current_period_surplus_deficit: '36314020.00',
    total_equity: '100236314020.50',
  },
  summary: {
    total_assets: '100298965020.50',
    total_liabilities: '62651000.00',
    total_equity: '100236314020.50',
    total_liabilities_and_equity: '100298965020.50',
    variance: '0.00',
    is_balanced: true,
  },
};

const ACTIVITY_STATEMENT_FIXTURE: ActivityStatementReportPayload = {
  report_type: 'activity-statement',
  standard: 'ISAK 35 (Entitas Berorientasi Nonlaba)',
  filters: { organization_id: 1, date_from: '2026-07-01', date_to: '2026-07-31' },
  summary: {
    total_revenue: '45100000.00',
    total_expense: '52350000.25',
    surplus_deficit: '-7250000.25',
    opening_net_assets: '120000000.00',
    ending_net_assets: '112749999.75',
  },
  revenues: {
    items: [
      {
        section: 'PENDAPATAN YAYASAN (4xxx)',
        account_id: 410,
        account_code: '4110',
        account_name: 'Pendapatan SK Guru & Layanan',
        report_group: 'Pendapatan Operasional',
        debit: '0.00',
        credit: '45100000.00',
        amount: '45100000.00',
        line_count: 12,
      },
    ],
    total: '45100000.00',
  },
  expenses: {
    items: [
      {
        section: 'BEBAN YAYASAN (5xxx)',
        account_id: 510,
        account_code: '5100',
        account_name: 'Beban Operasional Kantor',
        report_group: 'Beban Operasional',
        debit: '52350000.25',
        credit: '0.00',
        amount: '52350000.25',
        line_count: 18,
      },
    ],
    total: '52350000.25',
  },
  net_assets: {
    opening_unrestricted_net_assets: '120000000.00',
    period_surplus_deficit: '-7250000.25',
    ending_unrestricted_net_assets: '112749999.75',
  },
  rows: [],
};

const CASH_FLOW_FIXTURE: CashFlowReportPayload = {
  report_type: 'cash-flow',
  filters: { organization_id: 1, date_from: '2026-07-01', date_to: '2026-07-31' },
  sections: {
    operating_inflows: {
      items: [
        {
          journal_entry_id: 701,
          entry_number: 'JE-2026-00701',
          entry_date: '2026-07-05',
          entry_type: 'receipt',
          description: 'Setoran Iuran MI Ma\'arif',
          contra_accounts: ['4100 - Pendapatan Iuran'],
          cash_in: '15000000.00',
          cash_out: '0.00',
          net_amount: '15000000.00',
        },
      ],
      total: '15000000.00',
    },
    operating_outflows: {
      items: [
        {
          journal_entry_id: 702,
          entry_number: 'JE-2026-00702',
          entry_date: '2026-07-10',
          entry_type: 'payment',
          description: 'Belanja ATK & Operasional',
          contra_accounts: ['5100 - Beban Operasional'],
          cash_in: '0.00',
          cash_out: '4250000.00',
          net_amount: '-4250000.00',
        },
      ],
      total: '-4250000.00',
    },
    operating_net: '10750000.00',
    restricted_fund_flows: {
      items: [
        {
          journal_entry_id: 703,
          entry_number: 'JE-2026-00703',
          entry_date: '2026-07-12',
          entry_type: 'receipt',
          description: 'Alokasi Dana Program SAKOMA',
          contra_accounts: ['2150 - Dana Program Terikat'],
          cash_in: '8000000.00',
          cash_out: '0.00',
          net_amount: '8000000.00',
        },
      ],
      total: '8000000.00',
    },
    inter_account_transfers: {
      items: [
        {
          journal_entry_id: 704,
          entry_number: 'JE-2026-00704',
          entry_date: '2026-07-18',
          entry_type: 'transfer',
          description: 'Pemindahbukuan Giro 308 ke Giro 304',
          contra_accounts: ['Kas/Bank Internal'],
          cash_in: '5000000.00',
          cash_out: '5000000.00',
          net_amount: '0.00',
        },
      ],
      total: '0.00',
      gross_transfer_volume: '5000000.00',
    },
  },
  summary: {
    opening_cash_balance: '68985967.00',
    total_inflows: '23000000.00',
    total_outflows: '4250000.00',
    operating_net: '10750000.00',
    restricted_fund_net: '8000000.00',
    transfer_net: '0.00',
    net_cash_change: '18750000.00',
    computed_ending_cash_balance: '87735967.00',
    gl_ending_cash_balance: '87735967.00',
    variance: '0.00',
    is_reconciled_to_gl: true,
  },
};

const REAL_CASH_BREAKDOWN_FIXTURE: RealCashBreakdownReportPayload = {
  report_type: 'real-cash-breakdown',
  as_of_date: '2026-07-31',
  filters: { organization_id: 1, as_of_date: '2026-07-31' },
  summary: {
    is_bank_filtered: false,
    total_cash_and_bank_gl: '761922216.00',
    total_restricted_funds_21xx: '810000000.00',
    active_program_restricted_funds_21xx: '510000000.00',
    historical_restricted_funds_21xx: '300000000.00',
    total_fund_committed: '25000000.00',
    total_fund_available: '785000000.00',
    total_unapplied_cash_2200: '151000.00',
    total_unrestricted_cash: '-48228784.00',
    spendable_free_cash: '0.00',
    cash_after_active_programs: '251771216.00',
    receivables_1210_backing_21xx: '170271020.00',
    employee_advances_1220_kasbon: '14150000.00',
    net_economic_liquidity_with_ar_and_bon: '136192236.00',
    reconstructed_total: '761922216.00',
    gl_tie_out_variance: '0.00',
    is_tied_to_gl: true,
    fund_subledger_gl_status: 'BALANCED',
  },
  pink_block_breakdown: {
    guideline_reference: 'RINCIAN KAS RIIL ($I$1:$O$88 Blok Merah Muda)',
    compartment_1_restricted_funds_21xx: {
      total_accrual_liability_21xx: '810000000.00',
      active_program_restricted_funds_21xx: '510000000.00',
      historical_restricted_funds_21xx: '300000000.00',
      total_committed: '25000000.00',
      total_available_obligation: '785000000.00',
      note: 'Liabilitas akrual dana program 21xx (termasuk porsi Piutang 1210 dan kewajiban historis).',
    },
    compartment_2_program_pools: [
      {
        program_id: 11,
        program_code: 'PRG-MODUL',
        program_name: 'Program Modul & LKS',
        funds_count: 2,
        allocated: '550000000.00',
        committed: '25000000.00',
        net_realized: '40000000.00',
        gl_carrying_balance: '510000000.00',
        available_balance: '485000000.00',
      },
    ],
    compartment_3_cash_and_non_cash_bridge: {
      is_bank_filtered: false,
      gl_cash_and_bank_11xx: '761922216.00',
      spendable_free_cash: '0.00',
      cash_after_active_programs: '251771216.00',
      receivables_1210_backing_21xx: '170271020.00',
      employee_advances_1220_kasbon: '14150000.00',
      unapplied_cash_2200: '151000.00',
      net_unrestricted_cash_after_full_21xx: '-48228784.00',
      economic_cash_plus_receivables_less_21xx_2200: '122042236.00',
      net_economic_liquidity_with_ar_and_bon: '136192236.00',
    },
  },
  by_cash_account: [
    {
      account_id: 101,
      account_code: '1110',
      account_name: 'Kas Fisik LP Ma\'arif',
      bank_account_id: null,
      bank_name: null,
      bank_account_number: null,
      gl_cash_balance: '89544000.00',
      restricted_fund_balance: '0.00',
      net_unrestricted_cash: '89544000.00',
    },
    {
      account_id: 103,
      account_code: '1130',
      account_name: 'Bank BRI Giro 304',
      bank_account_id: 3,
      bank_name: 'Bank BRI',
      bank_account_number: '010601002332304',
      gl_cash_balance: '672378216.00',
      restricted_fund_balance: '510000000.00',
      net_unrestricted_cash: '162378216.00',
    },
  ],
  by_fund: [
    {
      fund_id: 21,
      fund_code: 'FND-MODUL-26',
      fund_name: 'Dana Modul Semester Gasal',
      fund_type: 'restricted',
      status: 'active',
      control_account_id: 210,
      control_account_code: '2150',
      program_id: 11,
      program_code: 'PRG-MODUL',
      program_name: 'Program Modul & LKS',
      academic_year: '2026/2027',
      legacy_code: null,
      allocated: '550000000.00',
      committed: '25000000.00',
      disbursed: '40000000.00',
      returned: '0.00',
      net_realized: '40000000.00',
      gl_carrying_balance: '510000000.00',
      available_balance: '485000000.00',
    },
  ],
  fund_x_bank_matrix: [
    {
      fund_id: 21,
      fund_code: 'FND-MODUL-26',
      fund_name: 'Dana Modul Semester Gasal',
      bank_account_id: 3,
      bank_name: 'Bank BRI',
      account_number: '010601002332304',
      inflow: '550000000.00',
      outflow: '40000000.00',
      net_balance: '510000000.00',
    },
  ],
  by_program: [
    {
      program_id: 11,
      program_code: 'PRG-MODUL',
      program_name: 'Program Modul & LKS',
      funds_count: 2,
      allocated: '550000000.00',
      committed: '25000000.00',
      net_realized: '40000000.00',
      gl_carrying_balance: '510000000.00',
      available_balance: '485000000.00',
    },
  ],
};

describe('P21.5A Core Financial Statement Renderers & ReportsView Integration', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it('BalanceSheetReportView renders all asset, liability, equity groups, huge amounts, balance verification, and drill-down', async () => {
    const wrapper = mount(BalanceSheetReportView, {
      props: { report: BALANCE_SHEET_FIXTURE },
    });

    expect(wrapper.find('pre').exists()).toBe(false);
    expect(wrapper.text()).toContain('Kas dan Bank');
    expect(wrapper.text()).toContain('Piutang');
    expect(wrapper.text()).toContain('Aset Lainnya');
    expect(wrapper.text()).toContain('Dana Terikat (21xx)');
    expect(wrapper.text()).toContain('Titipan / Unapplied Cash (2200)');
    expect(wrapper.text()).toContain('Liabilitas Lainnya');
    expect(wrapper.text()).toContain('ASET NETO (ISAK 35)');
    expect(wrapper.text()).toContain('Seimbang');
    expect(wrapper.text()).toContain('Rp 100.298.965.020,50');
    expect(wrapper.text()).toContain('Rp 36.314.020,00');
    expect(wrapper.text()).not.toContain('account_id');

    const drillButtons = wrapper.findAll('button').filter((b) => b.text().includes('Drill-Down'));
    expect(drillButtons.length).toBeGreaterThanOrEqual(8);
    await drillButtons[0].trigger('click');
    expect(wrapper.emitted('drillDown')?.[0]).toEqual(['account', 101]);
  });

  it('BalanceSheetReportView handles unbalanced, unverifiable, and empty payloads safely', () => {
    const unbalanced = mount(BalanceSheetReportView, {
      props: {
        report: {
          ...BALANCE_SHEET_FIXTURE,
          summary: { ...BALANCE_SHEET_FIXTURE.summary, variance: '-500.00', is_balanced: false },
        },
      },
    });
    expect(unbalanced.text()).toContain('Tidak Seimbang');
    expect(unbalanced.text()).toContain('-Rp 500,00');

    const empty = mount(BalanceSheetReportView, { props: { report: {} } });
    expect(empty.find('pre').exists()).toBe(false);
    expect(empty.text()).toContain('Tidak Dapat Diverifikasi');
    expect(empty.text()).toContain('Belum ada saldo akun posisi keuangan');
  });

  it('ActivityStatementReportView renders ISAK 35 revenues, expenses, negative deficit, net assets reconciliation, and drill-down', async () => {
    const wrapper = mount(ActivityStatementReportView, {
      props: { report: ACTIVITY_STATEMENT_FIXTURE },
    });

    expect(wrapper.find('pre').exists()).toBe(false);
    expect(wrapper.text()).toContain('ISAK 35 (Entitas Berorientasi Nonlaba)');
    expect(wrapper.text()).toContain('A. PENDAPATAN YAYASAN (4xxx)');
    expect(wrapper.text()).toContain('B. BEBAN YAYASAN (5xxx)');
    expect(wrapper.text()).toContain('Defisit Periode');
    expect(wrapper.text()).toContain('Rp 45.100.000,00');
    expect(wrapper.text()).toContain('Rp 52.350.000,25');
    expect(wrapper.text()).toContain('-Rp 7.250.000,25');
    expect(wrapper.text()).toContain('Rp 120.000.000,00');
    expect(wrapper.text()).toContain('Rp 112.749.999,75');
    expect(wrapper.text()).not.toContain('account_id');

    const drillButtons = wrapper.findAll('button').filter((b) => b.text().includes('Drill-Down'));
    expect(drillButtons).toHaveLength(2);
    await drillButtons[0].trigger('click');
    expect(wrapper.emitted('drillDown')?.[0]).toEqual(['account', 410]);

    const empty = mount(ActivityStatementReportView, { props: { report: {} } });
    expect(empty.find('pre').exists()).toBe(false);
    expect(empty.text()).toContain('Belum ada pendapatan tercatat');
    expect(empty.text()).toContain('Belum ada beban tercatat');
  });

  it('CashFlowReportView renders all cash flow sections, negative outflows, GL reconciliation status, and journal drill-down', async () => {
    const wrapper = mount(CashFlowReportView, {
      props: { report: CASH_FLOW_FIXTURE },
    });

    expect(wrapper.find('pre').exists()).toBe(false);
    expect(wrapper.text()).toContain('A. Arus Kas Operasional Masuk');
    expect(wrapper.text()).toContain('B. Arus Kas Operasional Keluar');
    expect(wrapper.text()).toContain('C. Arus Kas Bersih dari Aktivitas Operasional');
    expect(wrapper.text()).toContain('D. Arus Kas Dana Terikat & Program (21xx)');
    expect(wrapper.text()).toContain('E. Transfer Antar Rekening Kas/Bank');
    expect(wrapper.text()).toContain('F. Rekonsiliasi Posisi Kas');
    expect(wrapper.text()).toContain('Terekonsiliasi dengan GL');
    expect(wrapper.text()).toContain('Rp 68.985.967,00');
    expect(wrapper.text()).toContain('-Rp 4.250.000,00');
    expect(wrapper.text()).toContain('Rp 87.735.967,00');

    const drillButtons = wrapper.findAll('button').filter((b) => b.text().includes('Drill-Down'));
    expect(drillButtons).toHaveLength(4);
    await drillButtons[0].trigger('click');
    expect(wrapper.emitted('drillDown')?.[0]).toEqual(['journal_entry', 701]);

    const mismatch = mount(CashFlowReportView, {
      props: {
        report: {
          ...CASH_FLOW_FIXTURE,
          summary: { ...CASH_FLOW_FIXTURE.summary, variance: '1000.00', is_reconciled_to_gl: false },
        },
      },
    });
    expect(mismatch.text()).toContain('Terdapat Selisih GL');

    const empty = mount(CashFlowReportView, { props: { report: {} } });
    expect(empty.find('pre').exists()).toBe(false);
    expect(empty.text()).toContain('Status Rekonsiliasi Tidak Tersedia');
  });

  it('RealCashBreakdownReportView renders all 3 Pink Block compartments, cash accounts, funds, matrix, programs, KPIs, and excludes RINCIAN MAKMUR', async () => {
    const wrapper = mount(RealCashBreakdownReportView, {
      props: { report: REAL_CASH_BREAKDOWN_FIXTURE },
    });

    expect(wrapper.find('pre').exists()).toBe(false);
    expect(wrapper.text()).toContain('RINCIAN KAS RIIL ($I$1:$O$88 Blok Merah Muda)');
    expect(wrapper.text()).toContain('Kompartemen 1');
    expect(wrapper.text()).toContain('Kompartemen 2');
    expect(wrapper.text()).toContain('Kompartemen 3');
    expect(wrapper.text()).toContain('Tie-Out GL 100% Seimbang');
    expect(wrapper.text()).toContain('Rp 761.922.216,00');
    expect(wrapper.text()).toContain('Rp 810.000.000,00');
    expect(wrapper.text()).toContain('Rp 151.000,00');
    expect(wrapper.text()).toContain('Rp 170.271.020,00');
    expect(wrapper.text()).toContain('Rp 14.150.000,00');
    expect(wrapper.text()).toContain('-Rp 48.228.784,00');
    expect(wrapper.text()).toContain('010601002332304');
    expect(wrapper.text()).toContain('FND-MODUL-26');
    expect(wrapper.text()).toContain('PRG-MODUL');
    expect(wrapper.text().toUpperCase()).not.toContain('RINCIAN MAKMUR');

    const drillButtons = wrapper.findAll('button').filter((b) => b.text().includes('Drill-Down'));
    expect(drillButtons.length).toBe(4); // 2 cash accounts + 1 fund + 1 matrix row
    await drillButtons[0].trigger('click');
    await drillButtons[2].trigger('click');
    expect(wrapper.emitted('drillDown')?.[0]).toEqual(['account', 101]);
    expect(wrapper.emitted('drillDown')?.[1]).toEqual(['fund', 21]);

    // Single-bank filter state shows N/A for org-wide null AR/Bon fields cleanly
    const bankFiltered = mount(RealCashBreakdownReportView, {
      props: {
        report: {
          ...REAL_CASH_BREAKDOWN_FIXTURE,
          summary: {
            ...REAL_CASH_BREAKDOWN_FIXTURE.summary,
            is_bank_filtered: true,
            receivables_1210_backing_21xx: null,
            employee_advances_1220_kasbon: null,
            net_economic_liquidity_with_ar_and_bon: null,
          },
          pink_block_breakdown: {
            ...REAL_CASH_BREAKDOWN_FIXTURE.pink_block_breakdown!,
            compartment_3_cash_and_non_cash_bridge: {
              ...REAL_CASH_BREAKDOWN_FIXTURE.pink_block_breakdown!.compartment_3_cash_and_non_cash_bridge!,
              is_bank_filtered: true,
              receivables_1210_backing_21xx: null,
              employee_advances_1220_kasbon: null,
              net_economic_liquidity_with_ar_and_bon: null,
            },
          },
        },
      },
    });
    expect(bankFiltered.text()).toContain('Filter 1 Rekening');
    expect(bankFiltered.text()).toContain('N/A (Filter 1 Rekening)');

    const empty = mount(RealCashBreakdownReportView, { props: { report: {} } });
    expect(empty.find('pre').exists()).toBe(false);
    expect(empty.text()).toContain('Tidak ada akun kas/bank tercatat.');
  });

  it('ReportsView switches cleanly across all 4 core financial statements with zero raw JSON dump and triggers drill-down', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 95,
      name: 'Bendahara Yayasan',
      email: 'bendahara@test.org',
      organization: null,
      roles: ['REPORT_VIEWER'],
      permissions: ['report.view', 'report.export'],
    };

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.reports.balanceSheet) return { data: BALANCE_SHEET_FIXTURE };
      if (url === API_ENDPOINTS.reports.activityStatement) return { data: ACTIVITY_STATEMENT_FIXTURE };
      if (url === API_ENDPOINTS.reports.cashFlow) return { data: CASH_FLOW_FIXTURE };
      if (url === API_ENDPOINTS.reports.realCashBreakdown) return { data: REAL_CASH_BREAKDOWN_FIXTURE };
      if (url === API_ENDPOINTS.reports.drillDown) {
        return {
          data: {
            target_type: 'account',
            target_id: 101,
            account: { id: 101, code: '1110', name: 'Kas Tunai LP Ma\'arif', ending_balance: '89544000.00' },
            movements: [],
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

    // 1. Default report: Balance Sheet -> structured renderer, zero <pre>
    expect(wrapper.find('[data-testid="balance-sheet-renderer"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="report-content-panel"] pre').exists()).toBe(false);
    expect(wrapper.text()).toContain('Rp 100.298.965.020,50');

    // Trigger drill-down from Balance Sheet renderer
    const firstDrillBtn = wrapper
      .find('[data-testid="balance-sheet-renderer"]')
      .findAll('button')
      .find((b) => b.text().includes('Drill-Down'));
    await firstDrillBtn!.trigger('click');
    await flushPromises();
    expect(getSpy).toHaveBeenCalledWith(API_ENDPOINTS.reports.drillDown, {
      params: expect.objectContaining({ target_type: 'account', target_id: 101 }),
    });

    // 2. Activity Statement (ISAK 35)
    const actBtn = wrapper.findAll('button').find((b) => b.text().includes('Laporan Aktivitas Yayasan (ISAK 35)'));
    await actBtn!.trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="activity-statement-renderer"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="report-content-panel"] pre').exists()).toBe(false);
    expect(wrapper.text()).toContain('-Rp 7.250.000,25');

    // 3. Cash Flow
    const cfBtn = wrapper.findAll('button').find((b) => b.text().includes('Laporan Arus Kas'));
    await cfBtn!.trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="cash-flow-renderer"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="report-content-panel"] pre').exists()).toBe(false);
    expect(wrapper.text()).toContain('Terekonsiliasi dengan GL');

    // 4. Real Cash Breakdown
    const rcbBtn = wrapper.findAll('button').find((b) => b.text().includes('Rincian Kas Riil'));
    await rcbBtn!.trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="real-cash-breakdown-renderer"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="report-content-panel"] pre').exists()).toBe(false);
    expect(wrapper.text()).toContain('RINCIAN KAS RIIL ($I$1:$O$88 Blok Merah Muda)');
    expect(wrapper.text().toUpperCase()).not.toContain('RINCIAN MAKMUR');
  });
});
