import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import ForensicDrillDownDrawer from '@/components/reports/ForensicDrillDownDrawer.vue';
import BankBookReportView from '@/components/reports/renderers/BankBookReportView.vue';
import BankReconciliationReportView from '@/components/reports/renderers/BankReconciliationReportView.vue';
import DashboardReportView from '@/components/reports/renderers/DashboardReportView.vue';
import FundAllocationsReportView from '@/components/reports/renderers/FundAllocationsReportView.vue';
import GeneralJournalReportView from '@/components/reports/renderers/GeneralJournalReportView.vue';
import GeneralLedgerReportView from '@/components/reports/renderers/GeneralLedgerReportView.vue';
import ReceivableAgingReportView from '@/components/reports/renderers/ReceivableAgingReportView.vue';
import ReceivablesReportView from '@/components/reports/renderers/ReceivablesReportView.vue';
import TrialBalanceReportView from '@/components/reports/renderers/TrialBalanceReportView.vue';
import ReportsView from '@/views/reports/ReportsView.vue';
import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { useAuthStore } from '@/stores/authStore';
import {
  OFFICIAL_REPORTS_CATALOG,
  type BankBookReportPayload,
  type BankReconciliationsReportPayload,
  type DashboardReportPayload,
  type FundAllocationsReportPayload,
  type GeneralJournalReportPayload,
  type GeneralLedgerReportPayload,
  type ReceivableAgingReportEnvelope,
  type ReceivablesReportPayload,
  type TrialBalanceReportPayload,
} from '@/types/reports';

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/reports', component: { template: '<div />' } },
      { path: '/reconciliations', component: { template: '<div />' } },
    ],
  });
}

function makeQueryPlugin() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return [VueQueryPlugin, { queryClient: client }] as const;
}

const TRIAL_BALANCE_FIXTURE: TrialBalanceReportPayload = {
  report_type: 'trial-balance',
  summary: {
    account_count: 2,
    total_opening_debit: '50000000.00',
    total_opening_credit: '50000000.00',
    total_period_debit: '10000000.00',
    total_period_credit: '10000000.00',
    total_ending_debit: '60000000.00',
    total_ending_credit: '60000000.00',
    opening_variance: '0.00',
    period_variance: '0.00',
    ending_variance: '0.00',
    is_opening_balanced: true,
    is_period_balanced: true,
    is_ending_balanced: true,
    is_balanced: true,
  },
  rows: [
    {
      account_id: 101,
      account_code: '1120',
      account_name: 'Bank BRI Giro 308',
      account_type: 'asset',
      normal_balance: 'debit',
      opening_debit: '50000000.00',
      opening_credit: '0.00',
      period_debit: '10000000.00',
      period_credit: '0.00',
      ending_debit: '60000000.00',
      ending_credit: '0.00',
      ending_normal_balance: '60000000.00',
    },
    {
      account_id: 301,
      account_code: '3100',
      account_name: 'Aset Neto Awal',
      account_type: 'equity',
      normal_balance: 'credit',
      opening_debit: '0.00',
      opening_credit: '50000000.00',
      period_debit: '0.00',
      period_credit: '10000000.00',
      ending_debit: '0.00',
      ending_credit: '60000000.00',
      ending_normal_balance: '60000000.00',
    },
  ],
};

const GENERAL_JOURNAL_FIXTURE: GeneralJournalReportPayload = {
  report_type: 'general-journal',
  summary: {
    entry_count: 27,
    line_count: 54,
    total_debit: '27000000.00',
    total_credit: '27000000.00',
    variance: '0.00',
    is_balanced: true,
  },
  entries: Array.from({ length: 27 }, (_, idx) => ({
    id: 500 + idx,
    entry_number: `JE-2026-${String(idx + 1).padStart(5, '0')}`,
    entry_date: '2026-07-10',
    entry_type: 'receipt',
    reference: `REF-${idx + 1}`,
    description: `Transaksi Jurnal #${idx + 1}`,
    status: 'posted',
    fiscal_period: { id: 7, code: '2026-07', name: 'Juli 2026' },
    business_transaction_id: 100 + idx,
    reversed_entry_id: null,
    posted_at: '2026-07-10T10:00:00+07:00',
    posted_by: { id: 2, name: 'Approver Ma\'arif' },
    source_types: ['business_transaction'],
    entry_total_debit: '1000000.00',
    entry_total_credit: '1000000.00',
    lines: [
      {
        id: 1000 + idx * 2,
        line_number: 1,
        account_id: 101,
        account_code: '1120',
        account_name: 'Bank BRI Giro 308',
        debit: '1000000.00',
        credit: '0.00',
        description: 'Penerimaan Giro 308',
        bank_account_id: 1,
        counterparty_id: null,
        fund_id: null,
        program_id: 1,
        program_code: 'PRG-MODUL',
      },
      {
        id: 1001 + idx * 2,
        line_number: 2,
        account_id: 401,
        account_code: '4100',
        account_name: 'Pendapatan Iuran',
        debit: '0.00',
        credit: '1000000.00',
        description: 'Iuran Madrasah',
        bank_account_id: null,
        counterparty_id: null,
        fund_id: null,
        program_id: 1,
        program_code: 'PRG-MODUL',
      },
    ],
  })),
};

const GENERAL_LEDGER_FIXTURE: GeneralLedgerReportPayload = {
  report_type: 'general-ledger',
  summary: {
    account_count: 1,
    movement_count: 1,
    total_period_debit: '2500000.00',
    total_period_credit: '0.00',
    is_balanced: true,
  },
  accounts: [
    {
      account_id: 101,
      account_code: '1120',
      account_name: 'Bank BRI Giro 308',
      account_type: 'asset',
      normal_balance: 'debit',
      opening_balance: '10000000.00',
      period_debit: '2500000.00',
      period_credit: '0.00',
      closing_balance: '12500000.00',
      movement_count: 1,
      movements: [
        {
          journal_line_id: 901,
          journal_entry_id: 500,
          entry_number: 'JE-2026-00001',
          entry_date: '2026-07-05',
          entry_type: 'receipt',
          entry_status: 'posted',
          reference: 'REF-001',
          description: 'Setoran MI Ma\'arif',
          debit: '2500000.00',
          credit: '0.00',
          running_balance: '12500000.00',
          bank_account_id: 1,
          counterparty_id: null,
          fund_id: null,
          program_id: null,
          business_transaction_id: 55,
        },
      ],
    },
  ],
};

const BANK_BOOK_FIXTURE: BankBookReportPayload = {
  report_type: 'bank-book',
  summary: {
    bank_account_count: 2,
    total_opening_balance: '30000000.00',
    total_debit_in: '15000000.00',
    total_credit_out: '5000000.00',
    total_closing_balance: '40000000.00',
  },
  bank_books: [
    {
      bank_account: {
        id: 1,
        bank_name: 'Bank BRI',
        account_number: '010601003863308',
        account_name: 'BRI Giro 308',
        type: 'giro',
        coa_account_id: 101,
        coa_code: '1120',
        coa_name: 'Bank BRI Giro 308',
      },
      gl_summary: {
        opening_balance: '20000000.00',
        total_debit_in: '10000000.00',
        total_credit_out: '5000000.00',
        closing_balance: '25000000.00',
        movement_count: 1,
      },
      statement_summary: {
        row_count: 1,
        total_in: '10000000.00',
        total_out: '0.00',
        reconciliation_status_counts: { reconciled: 1 },
        latest_reconciliation: {
          id: 9,
          reconciliation_number: 'REC-2026-07-308',
          status: 'completed',
          unexplained_difference: '0.00',
        },
      },
      movements: [
        {
          journal_line_id: 910,
          journal_entry_id: 501,
          entry_number: 'JE-2026-00501',
          entry_date: '2026-07-04',
          entry_type: 'receipt',
          direction: 'IN',
          reference: 'BRIVA-308',
          description: 'Setoran Madrasah Giro 308',
          debit_in: '10000000.00',
          credit_out: '0.00',
          running_balance: '30000000.00',
          business_transaction_id: 88,
        },
      ],
    },
    {
      bank_account: {
        id: 2,
        bank_name: 'Bank BRI',
        account_number: '010601002332304',
        account_name: 'BRI Giro 304',
        type: 'giro',
        coa_account_id: 102,
        coa_code: '1130',
        coa_name: 'Bank BRI Giro 304',
      },
      gl_summary: {
        opening_balance: '10000000.00',
        total_debit_in: '5000000.00',
        total_credit_out: '0.00',
        closing_balance: '15000000.00',
        movement_count: 0,
      },
      statement_summary: {
        row_count: 0,
        total_in: '0.00',
        total_out: '0.00',
        reconciliation_status_counts: {},
        latest_reconciliation: null,
      },
      movements: [],
    },
  ],
};

const RECEIVABLES_FIXTURE: ReceivablesReportPayload = {
  report_type: 'receivables',
  as_of_date: '2026-07-31',
  reconciliation_status: 'BALANCED',
  subledger_gl_reconciliation: {
    subledger_balance: '3500000.00',
    gl_balance: '3500000.00',
    variance: '0.00',
    is_balanced: true,
  },
  summary: {
    not_yet_due: '2000000.00',
    days_1_30: '1500000.00',
    days_31_60: '0.00',
    days_61_90: '0.00',
    days_over_90: '0.00',
    total_outstanding: '3500000.00',
    invoice_count: 2,
  },
  by_counterparty: [
    {
      counterparty_id: 10,
      counterparty_code: 'MI-001',
      counterparty_name: 'MI Ma\'arif 01 Cilacap',
      not_yet_due: '2000000.00',
      days_1_30: '1500000.00',
      days_31_60: '0.00',
      days_61_90: '0.00',
      days_over_90: '0.00',
      total_outstanding: '3500000.00',
      invoice_count: 2,
    },
  ],
  invoices: [
    {
      id: 41,
      receivable_number: 'INV-2026-00041',
      counterparty_id: 10,
      counterparty_code: 'MI-001',
      counterparty_name: 'MI Ma\'arif 01 Cilacap',
      billing_period: '2026-07',
      issue_date: '2026-07-01',
      due_date: '2026-07-25',
      original_amount: '2500000.00',
      paid_amount: '1000000.00',
      waived_amount: '0.00',
      outstanding_amount: '1500000.00',
      status: 'partially_paid',
      posted_journal_entry_id: 601,
    },
  ],
};

const RECEIVABLE_AGING_ENVELOPE_FIXTURE: ReceivableAgingReportEnvelope = {
  data: {
    organization_id: 1,
    as_of_date: '2026-07-31',
    timezone: 'Asia/Jakarta',
    summary: {
      not_yet_due: '1000000.00',
      days_1_30: '500000.00',
      days_31_60: '250000.00',
      days_61_90: '100000.00',
      days_over_90: '50000.00',
      total_outstanding: '1900000.00',
      invoice_count: 5,
    },
    aggregation_integrity: {
      bucket_sum: '1900000.00',
      total_outstanding: '1900000.00',
      variance: '0.00',
      is_balanced: true,
    },
    by_counterparty: [
      {
        counterparty_id: 10,
        counterparty_code: 'MI-001',
        counterparty_name: 'MI Ma\'arif 01 Cilacap',
        not_yet_due: '1000000.00',
        days_1_30: '500000.00',
        days_31_60: '250000.00',
        days_61_90: '100000.00',
        days_over_90: '50000.00',
        total_outstanding: '1900000.00',
        invoice_count: 5,
      },
    ],
    by_billing_type: [
      {
        billing_type_id: 1,
        billing_type_code: 'SPP',
        billing_type_name: 'Iuran Siswa',
        not_yet_due: '1000000.00',
        days_1_30: '500000.00',
        days_31_60: '250000.00',
        days_61_90: '100000.00',
        days_over_90: '50000.00',
        total_outstanding: '1900000.00',
        invoice_count: 5,
      },
    ],
    by_billing_period: [
      {
        billing_period: '2026-07',
        not_yet_due: '1000000.00',
        days_1_30: '500000.00',
        days_31_60: '250000.00',
        days_61_90: '100000.00',
        days_over_90: '50000.00',
        total_outstanding: '1900000.00',
        invoice_count: 5,
      },
    ],
  },
};

const FUND_ALLOCATIONS_FIXTURE: FundAllocationsReportPayload = {
  report_type: 'fund-allocations',
  as_of_date: '2026-07-31',
  reconciliation_status: 'BALANCED',
  summary: {
    allocated: '20000000.00',
    committed: '2000000.00',
    disbursed: '5000000.00',
    returned: '0.00',
    net_realized: '5000000.00',
    gl_carrying_balance: '15000000.00',
    available_balance: '13000000.00',
  },
  by_fund: [
    {
      fund_id: 21,
      fund_code: 'DANA-ABADI',
      fund_name: 'Dana Abadi Pendidikan',
      fund_type: 'restricted',
      status: 'active',
      control_account_id: 210,
      control_account_code: '2110',
      program_id: 1,
      program_code: 'PRG-01',
      program_name: 'Program Beasiswa',
      academic_year: '2026/2027',
      legacy_code: null,
      allocated: '20000000.00',
      committed: '2000000.00',
      disbursed: '5000000.00',
      returned: '0.00',
      net_realized: '5000000.00',
      gl_carrying_balance: '15000000.00',
      available_balance: '13000000.00',
    },
  ],
  allocations: [
    {
      id: 301,
      allocation_number: 'FAL-2026-0001',
      allocation_date: '2026-07-05',
      source_type: 'cash_receipt',
      fund_id: 21,
      fund_code: 'DANA-ABADI',
      fund_name: 'Dana Abadi Pendidikan',
      bank_account_id: 1,
      bank_account_number: '010601003863308',
      allocated_amount: '20000000.00',
      committed_amount: '2000000.00',
      disbursed_amount: '5000000.00',
      returned_amount: '0.00',
      available_amount: '13000000.00',
      status: 'posted',
      posted_journal_entry_id: 700,
    },
  ],
};

const BANK_RECONCILIATIONS_FIXTURE: BankReconciliationsReportPayload = {
  report_type: 'bank-reconciliations',
  summary: { session_count: 1, completed_count: 1, balanced_count: 1 },
  sessions: [
    {
      id: 12,
      reconciliation_number: 'REC-2026-07-304',
      reconciliation_date: '2026-07-31',
      fiscal_period_code: '2026-07',
      bank_account_id: 2,
      bank_name: 'Bank BRI',
      account_number: '010601002332304',
      statement_opening_balance: '500000000.00',
      statement_ending_balance: '672378216.00',
      ledger_ending_balance: '672378216.00',
      reconciling_items_net: '0.00',
      unexplained_difference: '0.00',
      is_balanced: true,
      status: 'completed',
    },
  ],
};

const DASHBOARD_REPORT_FIXTURE: DashboardReportPayload = {
  report_type: 'dashboard',
  as_of_date: '2026-07-31',
  cash_position: {
    total_cash_and_bank_gl: '761922216.00',
    total_restricted_funds_21xx: '510000000.00',
    total_unapplied_cash_2200: '151000.00',
    spendable_free_cash: '251771216.00',
    liquidity_status: 'SURPLUS_AVAILABLE',
    is_tied_to_gl: true,
  },
  financial_position: {
    total_assets: '946343236.00',
    total_liabilities: '510151000.00',
    total_equity: '436192236.00',
    cumulative_surplus_deficit: '36192236.00',
    is_balanced: true,
  },
  period_performance: {
    date_from: '2026-07-01',
    date_to: '2026-07-31',
    period_revenue: '55000000.00',
    period_expense: '18807764.00',
    period_surplus_deficit: '36192236.00',
  },
  receivables_kpi: {
    outstanding_invoices_count: 14,
    total_outstanding_amount: '170271020.00',
    total_overdue_amount: '45000000.00',
    reconciliation_status: 'BALANCED',
  },
  reconciliation_kpi: { session_count: 3, completed_count: 3, balanced_count: 3 },
  operational_queues: {
    unclassified_bank_transactions_count: 2,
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
      id: 705,
      entry_number: 'JE-2026-00705',
      entry_date: '2026-07-28',
      entry_type: 'receipt',
      status: 'posted',
      description: 'Penerimaan Iuran Madrasah',
      total_amount: '12500000.00',
    },
  ],
};

describe('P21.5B Nine Operational Renderers, Forensic Drawer (Zero Raw JSON), Filters & Deep-Link', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it('renders TrialBalance, GeneralJournal (expand + pagination), GeneralLedger (expand + running balance), and BankBook (separate banks)', async () => {
    // 1. Trial Balance
    const tb = mount(TrialBalanceReportView, { props: { report: TRIAL_BALANCE_FIXTURE } });
    expect(tb.find('pre').exists()).toBe(false);
    expect(tb.text()).toContain('Debit = Kredit Seimbang');
    expect(tb.text()).toContain('Rp 60.000.000,00');
    expect(tb.text()).not.toContain('account_id');
    await tb.findAll('button').find((b) => b.text().includes('Drill-Down'))!.trigger('click');
    expect(tb.emitted('drillDown')?.[0]).toEqual(['account', 101]);

    // 2. General Journal: default collapsed, 25/page pagination, expand lines[] without [object Object]
    const gj = mount(GeneralJournalReportView, { props: { report: GENERAL_JOURNAL_FIXTURE } });
    expect(gj.find('pre').exists()).toBe(false);
    expect(gj.text()).not.toContain('[object Object]');
    expect(gj.text()).toContain('Halaman 1 dari 2 (27 jurnal)');
    expect(gj.text()).not.toContain('Penerimaan Giro 308'); // collapsed by default
    await gj.find('button[aria-expanded="false"]').trigger('click');
    expect(gj.text()).toContain('Penerimaan Giro 308');
    expect(gj.text()).toContain('PRG-MODUL');
    await gj.findAll('button').find((b) => b.text().includes('Berikutnya'))!.trigger('click');
    expect(gj.text()).toContain('Halaman 2 dari 2');

    // 3. General Ledger: default collapsed, expand movements[] with running_balance
    const gl = mount(GeneralLedgerReportView, { props: { report: GENERAL_LEDGER_FIXTURE } });
    expect(gl.find('pre').exists()).toBe(false);
    expect(gl.text()).toContain('1120');
    expect(gl.text()).not.toContain('Setoran MI Ma\'arif');
    await gl.find('button[aria-expanded="false"]').trigger('click');
    expect(gl.text()).toContain('Setoran MI Ma\'arif');
    expect(gl.text()).toContain('Rp 12.500.000,00');

    // 4. Bank Book: separate accounts, first expanded by default
    const bb = mount(BankBookReportView, { props: { report: BANK_BOOK_FIXTURE } });
    expect(bb.find('pre').exists()).toBe(false);
    expect(bb.text()).toContain('010601003863308');
    expect(bb.text()).toContain('010601002332304');
    expect(bb.text()).toContain('Setoran Madrasah Giro 308');
    expect(bb.text()).toContain('Rp 40.000.000,00');
  });

  it('renders Receivables, ReceivableAging (unwrapping { data } envelope + /detail), FundAllocations, BankReconciliations, and Dashboard', async () => {
    // 5. Receivables
    const rcv = mount(ReceivablesReportView, { props: { report: RECEIVABLES_FIXTURE } });
    expect(rcv.find('pre').exists()).toBe(false);
    expect(rcv.text()).toContain('INV-2026-00041');
    expect(rcv.text()).toContain('partially_paid');
    expect(rcv.text()).toContain('Rp 3.500.000,00');

    // 6. Receivable Aging (envelope { data } + on-demand /detail)
    const detailSpy = vi.spyOn(apiClient, 'get').mockResolvedValueOnce({
      data: {
        data: {
          items: [
            {
              receivable_id: 41,
              receivable_number: 'INV-2026-00041',
              counterparty_id: 10,
              counterparty_code: 'MI-001',
              counterparty_name: 'MI Ma\'arif 01 Cilacap',
              billing_period: '2026-07',
              primary_billing_type: { id: 1, code: 'SPP', name: 'Iuran Siswa' },
              issue_date: '2026-07-01',
              due_date: '2026-07-10',
              days_overdue: 21,
              aging_bucket: 'days_1_30',
              aging_bucket_label: '1–30 Days',
              original_amount: '2500000.00',
              allocated_as_of_date: '1000000.00',
              reductions_as_of_date: '0.00',
              outstanding_as_of_date: '1500000.00',
              current_status: 'partially_paid',
            },
          ],
        },
      },
    });
    const aging = mount(ReceivableAgingReportView, {
      props: { report: RECEIVABLE_AGING_ENVELOPE_FIXTURE, asOfDate: '2026-07-31' },
    });
    expect(aging.find('pre').exists()).toBe(false);
    expect(aging.text()).toContain('Agregasi Seimbang');
    expect(aging.text()).toContain('Rp 1.900.000,00');
    expect(aging.text()).toContain('Iuran Siswa');
    expect(aging.text()).toContain('2026-07');
    await aging.findAll('button').find((b) => b.text().includes('/detail'))!.trigger('click');
    await flushPromises();
    expect(detailSpy).toHaveBeenCalledWith(
      `${API_ENDPOINTS.reports.receivableAging}/detail`,
      expect.objectContaining({ params: expect.objectContaining({ as_of_date: '2026-07-31' }) })
    );
    expect(aging.text()).toContain('INV-2026-00041');

    // 7. Fund Allocations
    const fa = mount(FundAllocationsReportView, { props: { report: FUND_ALLOCATIONS_FIXTURE } });
    expect(fa.find('pre').exists()).toBe(false);
    expect(fa.text()).toContain('DANA-ABADI');
    expect(fa.text()).toContain('FAL-2026-0001');
    expect(fa.text()).toContain('Rp 13.000.000,00');

    // 8. Bank Reconciliations (read-only: zero reject/reopen/cancel buttons)
    const router = makeRouter();
    await router.push('/reports');
    await router.isReady();
    const br = mount(BankReconciliationReportView, {
      props: { report: BANK_RECONCILIATIONS_FIXTURE },
      global: { plugins: [router] },
    });
    expect(br.find('pre').exists()).toBe(false);
    expect(br.text()).toContain('REC-2026-07-304');
    expect(br.text()).toContain('Rp 672.378.216,00');
    expect(br.text()).not.toContain('Tolak');
    expect(br.text()).not.toContain('Batalkan');

    // 9. Dashboard Report
    const dash = mount(DashboardReportView, { props: { report: DASHBOARD_REPORT_FIXTURE } });
    expect(dash.find('pre').exists()).toBe(false);
    expect(dash.text()).toContain('Seluruh Ledger Sehat');
    expect(dash.text()).toContain('Rp 761.922.216,00');
    expect(dash.text()).toContain('JE-2026-00705');
    await dash.findAll('button').find((b) => b.text().includes('Rincian Kas Riil'))!.trigger('click');
    expect(dash.emitted('selectReport')?.[0]).toEqual(['real-cash-breakdown']);
  });

  it('DEC-P215-03 Opsi A: ForensicDrillDownDrawer renders all 10 source_types & Level 4 structured with ZERO <pre>, ZERO <details>, and safe XSS escaping', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 1,
      name: 'Super Admin',
      email: 'sa@test.org',
      organization: null,
      roles: ['SUPER_ADMIN', 'AUDITOR'],
      permissions: ['report.view', 'report.export'],
    };

    vi.spyOn(apiClient, 'get').mockResolvedValueOnce({
      data: {
        target_type: 'journal_entry',
        target_id: 99,
        journal_entry: {
          id: 99,
          entry_number: 'JE-2026-00099',
          entry_date: '2026-07-15',
          description: 'Pelunasan & Bukti Forensik Lengkap',
          total_debit: '125000.50',
          total_credit: '125000.50',
        },
        evidence_chain: [
          {
            source_type: 'receivable_allocation',
            source_id: 11,
            leg_role: 'primary',
            domain_record: {
              type: 'receivable_allocation',
              id: 11,
              allocation_date: '2026-07-15',
              allocated_amount: '125000.50',
              receivable_number: 'INV-2026-00011',
              counterparty_name: 'MI Darwata <script>alert(1)</script>',
            },
            bank_transaction: {
              id: 501,
              bank_name: 'Bank BRI',
              account_number: '010601003863308',
              transaction_date: '2026-07-15',
              direction: 'IN',
              amount: '125000.50',
              description: 'TRSF BRIVA <img src=x onerror=alert(2)>',
              reference_number: 'REF-BRIVA-99',
              fingerprint: 'abcdef0123456789abcdef0123456789',
            },
            raw_source: {
              raw_source_id: 701,
              source_file: '7._JULI_2026.xlsx',
              source_sheet: 'BRI_308',
              source_row: 42,
              row_fingerprint: 'fedcba9876543210fedcba9876543210',
              raw_data: { uraian: 'Setoran MI Darwata', kredit: '125000.50' },
            },
          },
          {
            source_type: 'business_transaction',
            source_id: 12,
            business_transaction: {
              id: 12,
              transaction_number: 'BT-2026-012',
              transaction_date: '2026-07-15',
              transaction_type: 'DIRECT_INCOME',
              amount: '500000.00',
              status: 'posted',
              category_code: 'INC-01',
              category_name: 'Iuran',
            },
          },
          {
            source_type: 'fund_allocation',
            source_id: 13,
            domain_record: { type: 'fund_allocation', id: 13, allocation_number: 'FAL-013', allocation_date: '2026-07-15', allocated_amount: '300000.00', fund_code: 'FND-01', fund_name: 'Dana Program' },
          },
          {
            source_type: 'fund_realization',
            source_id: 14,
            domain_record: { type: 'fund_realization', id: 14, realization_number: 'FRZ-014', realization_date: '2026-07-15', amount: '100000.00', fund_code: 'FND-01' },
          },
          {
            source_type: 'fund_return',
            source_id: 15,
            domain_record: { type: 'fund_return', id: 15, return_number: 'FRT-015', return_date: '2026-07-15', amount: '25000.00', fund_code: 'FND-01' },
          },
          {
            source_type: 'receivable',
            source_id: 16,
            domain_record: { type: 'receivable', id: 16, receivable_number: 'INV-016', issue_date: '2026-07-01', original_amount: '750000.00', counterparty_name: 'MTs Ma\'arif' },
          },
          {
            source_type: 'reconciliation_adjustment',
            source_id: 17,
            domain_record: { type: 'reconciliation_adjustment', id: 17, reconciliation_number: 'REC-017', item_type: 'bank_fee', amount: '15000.00' },
          },
          {
            source_type: 'payroll_run',
            source_id: 18,
            domain_record: { type: 'payroll_run', id: 18, run_number: 'PR-2026-07', accrual_date: '2026-07-25', attendance_period_code: 'ATT-2026-07', recognized_expense: '4500000.00', net_payable: '4200000.00' },
          },
          {
            source_type: 'payroll_disbursement',
            source_id: 19,
            domain_record: { type: 'payroll_disbursement', id: 19, disbursement_number: 'PD-2026-07', disbursement_date: '2026-07-26', run_number: 'PR-2026-07', total_amount: '4200000.00' },
          },
          {
            source_type: 'opening_balance',
            source_id: 20,
            domain_record: { type: 'opening_balance_source', id: 20, effective_date: '2026-07-01', amount: '10000000.00', direction: 'debit', description: 'Saldo Awal' },
          },
        ],
      },
    });

    const wrapper = mount(ForensicDrillDownDrawer, {
      props: { open: true, targetType: 'journal_entry', targetId: 99 },
      global: { stubs: { Teleport: true } },
    });
    await flushPromises();

    // ZERO <pre>, ZERO <details>, ZERO raw JSON button even for SUPER_ADMIN/AUDITOR!
    expect(wrapper.find('pre').exists()).toBe(false);
    expect(wrapper.find('details').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Lihat Payload Forensik Lengkap');

    // All 10 source types + exact receivable_allocation amount + Level 4 bank & raw_source rendered
    expect(wrapper.text()).toContain('Alokasi Pembayaran Piutang');
    expect(wrapper.text()).toContain('Rp 125.000,50');
    expect(wrapper.text()).toContain('INV-2026-00011');
    expect(wrapper.text()).toContain('BT-2026-012');
    expect(wrapper.text()).toContain('FAL-013');
    expect(wrapper.text()).toContain('FRZ-014');
    expect(wrapper.text()).toContain('FRT-015');
    expect(wrapper.text()).toContain('INV-016');
    expect(wrapper.text()).toContain('REC-017');
    expect(wrapper.text()).toContain('PR-2026-07');
    expect(wrapper.text()).toContain('PD-2026-07');
    expect(wrapper.text()).toContain('Saldo Awal #20');
    expect(wrapper.text()).toContain('7._JULI_2026.xlsx');
    expect(wrapper.text()).toContain('#42');

    // XSS payload escaped as text, zero injected <script> or <img> elements
    expect(wrapper.find('script').exists()).toBe(false);
    expect(wrapper.find('img').exists()).toBe(false);
    expect(wrapper.text()).toContain('<script>alert(1)</script>');
  });

  it('ReportsView supports deep-link ?report=, invalid query fallback, dimensional filters, include_zero_balance, Reset Filter, and all 13 reports with ZERO <pre>', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 88,
      name: 'Report Auditor',
      email: 'auditor@test.org',
      organization: null,
      roles: ['AUDITOR'],
      permissions: ['report.view', 'report.export'],
    };

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.funds.index) return { data: { data: [{ id: 21, code: 'DANA-ABADI', name: 'Dana Abadi' }] } };
      if (url === API_ENDPOINTS.programs) return { data: { data: [{ id: 1, code: 'PRG-01', name: 'Program Modul' }] } };
      if (url === API_ENDPOINTS.counterparties.index) return { data: { data: [{ id: 10, code: 'MI-001', name: 'MI Ma\'arif 01' }] } };
      if (url === API_ENDPOINTS.reports.balanceSheet) return { data: { report_type: 'balance-sheet', summary: { is_balanced: true, total_assets: '0.00' } } };
      if (url === API_ENDPOINTS.reports.activityStatement) return { data: { report_type: 'activity-statement', summary: {} } };
      if (url === API_ENDPOINTS.reports.cashFlow) return { data: { report_type: 'cash-flow', summary: { is_reconciled_to_gl: true } } };
      if (url === API_ENDPOINTS.reports.realCashBreakdown) return { data: { report_type: 'real-cash-breakdown', summary: { is_tied_to_gl: true } } };
      if (url === API_ENDPOINTS.reports.trialBalance) return { data: TRIAL_BALANCE_FIXTURE };
      if (url === API_ENDPOINTS.reports.generalJournal) return { data: GENERAL_JOURNAL_FIXTURE };
      if (url === API_ENDPOINTS.reports.generalLedger) return { data: GENERAL_LEDGER_FIXTURE };
      if (url === API_ENDPOINTS.reports.bankBook) return { data: BANK_BOOK_FIXTURE };
      if (url === API_ENDPOINTS.reports.receivables) return { data: RECEIVABLES_FIXTURE };
      if (url === API_ENDPOINTS.reports.receivableAging) return { data: RECEIVABLE_AGING_ENVELOPE_FIXTURE };
      if (url === API_ENDPOINTS.reports.fundAllocations) return { data: FUND_ALLOCATIONS_FIXTURE };
      if (url === API_ENDPOINTS.reports.bankReconciliations) return { data: BANK_RECONCILIATIONS_FIXTURE };
      if (url === API_ENDPOINTS.reports.dashboard) return { data: DASHBOARD_REPORT_FIXTURE };
      return { data: { data: [] } };
    });

    // 1. Deep-link ?report=real-cash-breakdown
    const router = makeRouter();
    await router.push('/reports?report=real-cash-breakdown');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(ReportsView, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(wrapper.find('[data-testid="real-cash-breakdown-renderer"]').exists()).toBe(true);
    expect(wrapper.find('pre').exists()).toBe(false);

    // 2. Invalid query param via navigation falls back safely to balance-sheet
    await router.push('/reports?report=invalid-report-key');
    await flushPromises();
    expect(wrapper.find('[data-testid="balance-sheet-renderer"]').exists()).toBe(true);

    // 3. Toggle include_zero_balance & dimensional filter fund_id -> sends valid params
    const zeroCheckbox = wrapper.find('input[aria-label="Tampilkan akun bersaldo nol"]');
    expect(zeroCheckbox.exists()).toBe(true);
    await zeroCheckbox.setValue(true);
    await flushPromises();
    expect(getSpy).toHaveBeenCalledWith(API_ENDPOINTS.reports.balanceSheet, {
      params: expect.objectContaining({ include_zero_balance: true }),
    });

    const fundSelect = wrapper.find('select[aria-label="Filter dana program"]');
    await fundSelect.setValue('21');
    await flushPromises();
    expect(getSpy).toHaveBeenCalledWith(API_ENDPOINTS.reports.balanceSheet, {
      params: expect.objectContaining({ fund_id: 21, include_zero_balance: true }),
    });

    // 4. Switch to receivable-aging: MUST NOT send include_zero_balance or fund_id or fiscal_period_id!
    getSpy.mockClear();
    const agingBtn = wrapper.findAll('button').find((b) => b.text().includes('Laporan Aging Piutang Madrasah'));
    await agingBtn!.trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="receivable-aging-renderer"]').exists()).toBe(true);
    expect(wrapper.find('pre').exists()).toBe(false);
    expect(wrapper.text()).toContain('Rp 1.900.000,00');
    const agingCall = getSpy.mock.calls.find(([url]) => url === API_ENDPOINTS.reports.receivableAging);
    expect(agingCall).toBeTruthy();
    const sentAgingParams = (agingCall?.[1] as { params?: Record<string, unknown> })?.params ?? {};
    expect(sentAgingParams.include_zero_balance).toBeUndefined();
    expect(sentAgingParams.fund_id).toBeUndefined();
    expect(sentAgingParams.fiscal_period_id).toBeUndefined();

    // 5. Reset Filter button works
    const resetBtn = wrapper.findAll('button').find((b) => b.text().includes('Reset Filter'));
    expect(resetBtn).toBeTruthy();
    await resetBtn!.trigger('click');
    await flushPromises();

    // 6. Verify ALL 13 catalog reports render with ZERO <pre> and ZERO RINCIAN MAKMUR
    expect(OFFICIAL_REPORTS_CATALOG).toHaveLength(13);
    for (const meta of OFFICIAL_REPORTS_CATALOG) {
      const btn = wrapper.findAll('button').find((b) => b.text().includes(meta.label));
      expect(btn, `Catalog button missing for ${meta.type}`).toBeTruthy();
      await btn!.trigger('click');
      await flushPromises();
      expect(wrapper.find('pre').exists(), `<pre> found on ${meta.type}`).toBe(false);
      expect(wrapper.text(), `[object Object] found on ${meta.type}`).not.toContain('[object Object]');
      expect(wrapper.text().toUpperCase()).not.toContain('RINCIAN MAKMUR');
    }
  });
});
