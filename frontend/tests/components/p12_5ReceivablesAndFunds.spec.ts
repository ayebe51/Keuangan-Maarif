import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import ReceivableInvoicesPanel from '@/components/receivables/ReceivableInvoicesPanel.vue';
import PaymentReceiptsAndAllocationsPanel from '@/components/receivables/PaymentReceiptsAndAllocationsPanel.vue';
import CreditAndAgingPanel from '@/components/receivables/CreditAndAgingPanel.vue';
import FundMasterPanel from '@/components/funds/FundMasterPanel.vue';
import FundAllocationsPanel from '@/components/funds/FundAllocationsPanel.vue';
import FundOperationsPanel from '@/components/funds/FundOperationsPanel.vue';
import AllocationPoliciesPanel from '@/components/funds/AllocationPoliciesPanel.vue';
import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { useAuthStore } from '@/stores/authStore';

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', redirect: '/receivables' },
      { path: '/receivables', component: { template: '<div />' } },
      { path: '/funds', component: { template: '<div />' } },
    ],
  });
}

function makeQueryPlugin() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return [VueQueryPlugin, { queryClient: client }] as const;
}

describe('P12.5 Piutang Madrasah & Dana Alokasi', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it('ReceivableInvoicesPanel enforces Maker-Checker SoD and allows checker approval', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 10,
      name: 'Super Admin',
      email: 'sa@test.org',
      organization: null,
      roles: ['SUPER_ADMIN'],
      permissions: ['receivable.view', 'receivable.create', 'journal.approve', 'journal.post'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.receivables.index) {
        return {
          data: {
            data: {
              data: [
                {
                  id: 1,
                  receivable_number: 'INV-2026-001',
                  issue_date: '2026-03-01',
                  due_date: '2026-03-31',
                  original_amount: '500000.00',
                  outstanding_amount: '500000.00',
                  status: 'pending_approval',
                  created_by: 10,
                  counterparty: { name: 'MI Ma\'arif 01' },
                },
                {
                  id: 2,
                  receivable_number: 'INV-2026-002',
                  issue_date: '2026-03-02',
                  due_date: '2026-03-31',
                  original_amount: '750000.00',
                  outstanding_amount: '750000.00',
                  status: 'pending_approval',
                  created_by: 99,
                  counterparty: { name: 'MTs Ma\'arif 02' },
                },
              ],
              current_page: 1,
              last_page: 1,
              total: 2,
              per_page: 20,
            },
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Invoice berhasil disetujui.', data: { id: 2, status: 'approved' } },
    });

    const router = makeRouter();
    await router.push('/receivables');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(ReceivableInvoicesPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    const approveBtns = wrapper.findAll('button').filter((b) => b.text().includes('Setujui'));
    expect(approveBtns).toHaveLength(2);
    expect(approveBtns[0].attributes('disabled')).toBeDefined();
    expect(approveBtns[1].attributes('disabled')).toBeUndefined();

    await approveBtns[1].trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.receivables.approve(2), {});
  });

  it('PaymentReceiptsAndAllocationsPanel supports partial allocation & auto-match', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 20,
      name: 'Operator',
      email: 'op@test.org',
      organization: null,
      roles: ['ACCOUNTING_OPERATOR'],
      permissions: ['receivable.view', 'receivable.allocate'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.paymentReceipts.index) {
        return {
          data: {
            data: [
              {
                id: 50,
                receipt_number: 'RCV-2026-050',
                receipt_date: '2026-03-10',
                amount: '300000.00',
                allocated_amount: '0.00',
                unallocated_amount: '300000.00',
                payment_method: 'bank_transfer',
                bank_transaction_id: 901,
                counterparty_id: 1,
                status: 'identified',
                counterparty: { name: 'MI Ma\'arif 01' },
              },
            ],
            current_page: 1,
            last_page: 1,
            total: 1,
            per_page: 25,
          },
        };
      }
      if (url === API_ENDPOINTS.paymentReceipts.resolveCandidates(50)) {
        return {
          data: {
            candidates: [
              {
                id: 77,
                counterparty_id: 1,
                receivable_number: 'INV-2026-077',
                outstanding_amount: '500000.00',
                original_amount: '500000.00',
                status: 'partially_paid',
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.receivableAllocations.index) {
        return { data: { data: [], current_page: 1, last_page: 1, total: 0, per_page: 25 } };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Alokasi parsial berhasil.', data: { id: 1 } },
    });

    const router = makeRouter();
    await router.push('/receivables');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(PaymentReceiptsAndAllocationsPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    const autoBtn = wrapper.findAll('button').find((b) => b.text().includes('Auto-Match Pembayaran'));
    await autoBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.receivableAllocations.autoMatch, {});

    const allocBtn = wrapper.findAll('button').find((b) => b.text().includes('Alokasikan'));
    await allocBtn!.trigger('click');
    await flushPromises();

    const modeSelect = wrapper.get('select option[value="partial"]').element.parentElement as HTMLSelectElement;
    modeSelect.value = 'partial';
    modeSelect.dispatchEvent(new Event('change'));
    await flushPromises();

    const invSelect = wrapper
      .findAll('select')
      .find((s) => s.findAll('option').some((o) => o.text().includes('INV-2026-077')));
    await invSelect!.setValue('77');

    const saveAllocBtn = wrapper.findAll('button').find((b) => b.text().includes('Proses Alokasi'));
    await saveAllocBtn!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(
      API_ENDPOINTS.receivableAllocations.partial,
      expect.objectContaining({
        payment_receipt_id: 50,
        invoice_id: 77,
        amount: '300000.00',
      })
    );
  });

  it('CreditAndAgingPanel renders Aging Buckets and GL 1210 Tie-Out status', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 30,
      name: 'Approver',
      email: 'app@test.org',
      organization: null,
      roles: ['APPROVER'],
      permissions: ['receivable.view', 'journal.approve', 'report.view'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.reports.receivableAging) {
        return {
          data: {
            data: {
              as_of_date: '2026-03-31',
              summary: {
                current: '1000000.00',
                days_1_30: '500000.00',
                days_31_60: '0.00',
                days_61_90: '0.00',
                days_over_90: '250000.00',
                total_outstanding: '1750000.00',
                invoice_count: 3,
              },
              by_counterparty: [
                {
                  counterparty_id: 1,
                  counterparty_code: 'MI-01',
                  counterparty_name: 'MI Ma\'arif Kroya',
                  current: '1000000.00',
                  days_1_30: '500000.00',
                  days_31_60: '0.00',
                  days_61_90: '0.00',
                  days_over_90: '250000.00',
                  total_outstanding: '1750000.00',
                  invoice_count: 3,
                },
              ],
            },
          },
        };
      }
      if (url === '/reports/subledger-reconciliation') {
        return { data: { data: { is_reconciled: true } } };
      }
      return { data: { data: [] } };
    });

    const router = makeRouter();
    await router.push('/receivables');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(CreditAndAgingPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('Tie-Out 100% Seimbang (1210)');
    expect(wrapper.text()).toContain('Rp 1.750.000,00');
    expect(wrapper.text()).toContain('MI Ma\'arif Kroya');
  });

  it('FundMasterPanel computes available formula via BigInt and restricts Create Fund to 21xx (excluding 2200)', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 40,
      name: 'Fund Admin',
      email: 'fadmin@test.org',
      organization: null,
      roles: ['ACCOUNTING_ADMIN'],
      permissions: ['fund.view', 'fund.manage', 'report.view'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === '/reports/fund-position') {
        return {
          data: {
            by_fund: [
              {
                fund_id: 1,
                fund_code: 'DANA-MODUL',
                fund_name: 'Dana Pengadaan Modul',
                allocated_amount: '10000000.00',
                committed_amount: '2000000.00',
                disbursed_amount: '3000000.00',
                returned_amount: '500000.00',
                available_amount: undefined,
                gl_carrying_balance: '7500000.00',
              },
            ],
          },
        };
      }
      if (url === '/reports/fund-gl-reconciliation') {
        return { data: { is_reconciled: true } };
      }
      if (url === API_ENDPOINTS.accounts.index) {
        return {
          data: {
            data: [
              { id: 1, code: '1110', name: 'Kas Tunai', is_postable: true, is_active: true },
              { id: 2, code: '2110', name: 'Dana Terikat Pendidikan', is_postable: true, is_active: true },
              { id: 3, code: '2200', name: 'Titipan Kas Unapplied', is_postable: true, is_active: true },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const router = makeRouter();
    await router.push('/funds');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(FundMasterPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    // 10.000.000 - 2.000.000 - 3.000.000 + 500.000 = 5.500.000
    expect(wrapper.text()).toContain('Tie-Out 100% Seimbang (21xx)');
    expect(wrapper.text()).toContain('Rp 5.500.000,00');

    const accountOpts = wrapper.findAll('select option');
    expect(accountOpts.some((o) => o.text().includes('2110'))).toBe(true);
    expect(accountOpts.some((o) => o.text().includes('2200'))).toBe(false);
    expect(accountOpts.some((o) => o.text().includes('1110'))).toBe(false);
  });

  it('FundAllocationsPanel & FundOperationsPanel enforce Maker-Checker and matchBank', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 50,
      name: 'Fund Approver',
      email: 'fapp@test.org',
      organization: null,
      roles: ['APPROVER'],
      permissions: ['fund.view', 'fund.approve', 'fund.realize'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.fundAllocations.index) {
        return {
          data: {
            data: [
              {
                id: 11,
                fund_id: 1,
                allocation_number: 'FAL-001',
                allocation_date: '2026-03-10',
                source_type: 'cash_receipt',
                allocated_amount: '5000000.00',
                status: 'pending_approval',
                created_by: 50,
                fund: { id: 1, code: 'DANA-A', name: 'Dana A' },
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.fundRealizations.index) {
        return { data: { data: [] } };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Matching bank OUT selesai.', data: {} },
    });

    const router = makeRouter();
    await router.push('/funds');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const allocWrapper = mount(FundAllocationsPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    const approveBtn = allocWrapper.findAll('button').find((b) => b.text().includes('Setujui'));
    expect(approveBtn!.attributes('disabled')).toBeDefined();

    const opsWrapper = mount(FundOperationsPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    const matchBtn = opsWrapper.findAll('button').find((b) => b.text().includes('Cocokkan Mutasi Bank OUT'));
    await matchBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.fundRealizations.matchBank, {});
  });

  it('UAT Regression: FundMasterPanel & CreditAndAgingPanel read canonical backend keys (allocated/disbursed/reconciliation_status)', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 41,
      name: 'Fund Operator',
      email: 'fop@test.org',
      organization: null,
      roles: ['ACCOUNTING_OPERATOR'],
      permissions: ['fund.view', 'receivable.view', 'report.view'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === '/reports/fund-position') {
        return {
          data: {
            by_fund: [
              {
                fund_id: 2,
                fund_code: 'DANA-MODUL-26',
                fund_name: 'Dana Modul Juli 2026',
                allocated: '2160741932.00',
                committed: '0.00',
                disbursed: '221858450.00',
                returned: '0.00',
                available_balance: '1938883482.00',
                gl_carrying_balance: '1938883482.00',
              },
            ],
          },
        };
      }
      if (url === '/reports/fund-gl-reconciliation') {
        return {
          data: {
            reconciliation_status: 'BALANCED',
            summary: { is_balanced: true, total_discrepancy: '0.00' },
          },
        };
      }
      if (url === '/reports/subledger-reconciliation') {
        return {
          data: {
            data: {
              reconciliation_status: 'BALANCED',
              receivable_reconciliation: {
                general_ledger_1210_balance: '516738078.00',
                variance: '0.00',
              },
            },
          },
        };
      }
      if (url === API_ENDPOINTS.reports.receivableAging) {
        return {
          data: {
            data: {
              as_of_date: '2026-07-31',
              summary: {
                current: '0.00',
                days_1_30: '0.00',
                days_31_60: '0.00',
                days_61_90: '0.00',
                days_over_90: '516738078.00',
                total_outstanding: '516738078.00',
                invoice_count: 51,
              },
              by_counterparty: [],
            },
          },
        };
      }
      return { data: { data: [] } };
    });

    const router = makeRouter();
    await router.push('/funds');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const fundWrapper = mount(FundMasterPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(fundWrapper.text()).toContain('Tie-Out 100% Seimbang (21xx)');
    expect(fundWrapper.text()).toContain('Rp 2.160.741.932,00');
    expect(fundWrapper.text()).toContain('Rp 221.858.450,00');
    expect(fundWrapper.text()).toContain('Rp 1.938.883.482,00');

    const arWrapper = mount(CreditAndAgingPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(arWrapper.text()).toContain('Tie-Out 100% Seimbang (1210)');
    expect(arWrapper.text()).toContain('Rp 516.738.078,00');
  });

  it('AllocationPoliciesPanel renders policies, enforces DEC-002 approval SoD, and emits realize-entitlement', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 10,
      name: 'Checker User',
      email: 'checker@test.org',
      organization: null,
      roles: ['ADMIN'],
      permissions: ['fund.view', 'fund.allocate', 'fund.approve', 'fund.realize'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.allocationPolicies.index) {
        return {
          data: {
            data: [
              {
                id: 51,
                policy_code: 'MODUL-MI-2627',
                name: 'Tarif Modul MI Sem 1 TP 2026/2027',
                academic_year: '2026/2027',
                effective_from: '2026-07-01',
                effective_to: null,
                source_type: 'MODUL_MI',
                allocation_model: 'per_unit_tariff',
                calculation_basis: 'UNIT_QUANTITY',
                requires_full_settlement: true,
                allow_supplier_advance: true,
                status: 'pending_approval',
                created_by: 10,
                rules: [
                  {
                    id: 1,
                    layer_level: 1,
                    grade_band: 'I-III',
                    recipient_code: 'KAMAD',
                    recipient_name: 'Kepala Madrasah',
                    is_supplier_advance_eligible: false,
                    rate_mode: 'FIXED_PER_UNIT',
                    rate_value: '6000.0000',
                    target_fund_id: null,
                    target_account_id: null,
                  },
                ],
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.allocationEntitlements.index) {
        return {
          data: {
            data: [
              {
                id: 72,
                policy_id: 51,
                fund_allocation_id: 5,
                receivable_id: 9,
                recipient_code: 'KAMAD',
                entitled_amount: '1500000.00',
                disbursed_amount: '0.00',
                settlement_gate_status: 'ELIGIBLE',
                is_supplier_advance_eligible: false,
                policy: { policy_code: 'MODUL-MI-2627', name: 'Tarif Modul MI Sem 1' },
                fund_allocation: { allocation_number: 'FA-2026-005' },
                receivable: { receivable_number: 'INV-2026-009', status: 'paid' },
              },
              {
                id: 73,
                policy_id: 51,
                fund_allocation_id: 5,
                receivable_id: 10,
                recipient_code: 'FK2MI',
                entitled_amount: '800000.00',
                disbursed_amount: '0.00',
                settlement_gate_status: 'WAITING_SETTLEMENT',
                is_supplier_advance_eligible: false,
                policy: { policy_code: 'MODUL-MI-2627', name: 'Tarif Modul MI Sem 1' },
                fund_allocation: { allocation_number: 'FA-2026-005' },
                receivable: { receivable_number: 'INV-2026-010', status: 'issued' },
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.funds.index || url === API_ENDPOINTS.fundAllocations.index) {
        return { data: { data: [] } };
      }
      return { data: { data: [] } };
    });

    const router = makeRouter();
    await router.push('/funds');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(AllocationPoliciesPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('MODUL-MI-2627');
    const approveBtn = wrapper.findAll('button').find((b) => b.text().includes('Setujui'));
    expect(approveBtn).toBeDefined();
    expect(approveBtn!.attributes('disabled')).toBeDefined();

    const entitlementsTabBtn = wrapper.findAll('button').find((b) => b.text().includes('Hak Alokasi & Gate Pencairan'));
    expect(entitlementsTabBtn).toBeDefined();
    await entitlementsTabBtn!.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('WAITING_SETTLEMENT');
    expect(wrapper.text()).toContain('ELIGIBLE');
    const realizeBtn = wrapper.findAll('button').find((b) => b.text().includes('Cairkan Hak'));
    expect(realizeBtn).toBeDefined();
    await realizeBtn!.trigger('click');

    expect(wrapper.emitted('realize-entitlement')).toEqual([[72]]);
  });
});
