import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import { AxiosError, AxiosHeaders } from 'axios';
import BankImportDropzone from '@/components/transactions/BankImportDropzone.vue';
import BankTransactionPanel from '@/components/transactions/BankTransactionPanel.vue';
import BankTransactionSplitDrawer from '@/components/transactions/BankTransactionSplitDrawer.vue';
import ClassificationQueuePanel from '@/components/transactions/ClassificationQueuePanel.vue';
import ClassificationRulePanel from '@/components/transactions/ClassificationRulePanel.vue';
import TransactionsView from '@/views/transactions/TransactionsView.vue';
import { apiClient } from '@/services/api';
import { useAuthStore } from '@/stores/authStore';
import type { BankAccountRecord } from '@/types/accounting';

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', redirect: '/transactions' },
      { path: '/transactions', component: { template: '<div />' } },
    ],
  });
}

function makeQueryPlugin() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return [VueQueryPlugin, { queryClient: client }] as const;
}

const sampleBanks: BankAccountRecord[] = [
  {
    id: 1,
    organization_id: 1,
    account_id: 10,
    bank_name: 'Bank BRI Giro 308',
    account_number: '0106-01-000308-30-8',
    account_name: 'LP Maarif NU Cilacap',
    branch: 'KC Cilacap',
    currency: 'IDR',
    type: 'giro',
    is_active: true,
  },
];

describe('P12.3 Bank Import, Mutasi Bank & Klasifikasi', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it('BankImportDropzone handles 409 DUPLICATE_IMPORT and allows retry with allow_duplicate_file', async () => {
    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(BankImportDropzone, {
      props: { bankAccounts: sampleBanks },
      global: { plugins: [[plugin, opts]] },
    });

    const dupErr = new AxiosError('Conflict', 'ERR_BAD_REQUEST', undefined, undefined, {
      status: 409,
      statusText: 'Conflict',
      headers: {},
      config: { headers: new AxiosHeaders() },
      data: {
        message: 'File rekening koran ini sudah pernah diimpor sebelumnya.',
        error: 'DUPLICATE_IMPORT',
      },
    });

    const postSpy = vi
      .spyOn(apiClient, 'post')
      .mockRejectedValueOnce(dupErr)
      .mockResolvedValueOnce({
        data: {
          data: {
            id: 42,
            filename: 'bri-mar-2026.csv',
            imported_rows: 10,
            has_discrepancies: false,
          },
        },
      });

    // Simulate file selection
    const file = new File(['tanggal,uraian,kredit\n2026-03-01,SETORAN,852000'], 'bri-mar-2026.csv', {
      type: 'text/csv',
    });
    const inputEl = wrapper.find('input[type="file"]').element as HTMLInputElement;
    Object.defineProperty(inputEl, 'files', { value: [file], configurable: true });
    await wrapper.find('input[type="file"]').trigger('change');

    // Upload first attempt -> 409 conflict
    const uploadBtn = wrapper.findAll('button').find((b) => b.text().includes('Unggah & Normalisasi'));
    expect(uploadBtn).toBeTruthy();
    await uploadBtn!.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('409 DUPLICATE_IMPORT');

    // Retry with allow_duplicate_file
    const retryBtn = wrapper.findAll('button').find((b) => b.text().includes('Tetap Impor'));
    expect(retryBtn).toBeTruthy();
    await retryBtn!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledTimes(2);
    const secondForm = postSpy.mock.calls[1][1] as FormData;
    expect(secondForm.get('allow_duplicate_file')).toBe('1');
  });

  it('BankTransactionPanel displays Debet Bank (Keluar) and Kredit Bank (Masuk) per RULE R01/R02', async () => {
    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === '/bank-accounts') return { data: { data: sampleBanks } };
      if (url === '/bank-transactions') {
        return {
          data: {
            data: [
              {
                id: 101,
                organization_id: 1,
                bank_account_id: 1,
                transaction_date: '2026-03-10',
                direction: 'IN',
                amount: '852000.00',
                description: 'SETORAN MI DARWATA SINDANGBARANG',
                classification_status: 'classified',
                reconciliation_status: 'unreconciled',
                bank_account: sampleBanks[0],
              },
              {
                id: 102,
                organization_id: 1,
                bank_account_id: 1,
                transaction_date: '2026-03-11',
                direction: 'OUT',
                amount: '5539.00',
                description: 'BIAYA ADM GIRO BRI',
                classification_status: 'unclassified',
                reconciliation_status: 'unreconciled',
                bank_account: sampleBanks[0],
              },
            ],
            current_page: 1,
            last_page: 1,
            per_page: 20,
            total: 2,
          },
        };
      }
      return { data: { data: [] } };
    });

    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(BankTransactionPanel, {
      global: { plugins: [makeRouter(), [plugin, opts]] },
    });

    await flushPromises();

    expect(wrapper.text()).toContain('Debet Bank (Keluar)');
    expect(wrapper.text()).toContain('Kredit Bank (Masuk)');
    expect(wrapper.text()).toContain('Rp 852.000,00');
    expect(wrapper.text()).toContain('Rp 5.539,00');
    expect(wrapper.text()).toContain('SETORAN MI DARWATA SINDANGBARANG');
  });

  it('ClassificationQueuePanel opens Manual Classify drawer with direction-appropriate types', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 2,
      name: 'Operator',
      email: 'op@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'LP Maarif' },
      roles: ['ACCOUNTING_OPERATOR'],
      permissions: ['classification.view', 'classification.review', 'coa.view', 'master_data.view'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === '/transactions/unclassified') {
        return {
          data: {
            data: [
              {
                id: 55,
                organization_id: 1,
                bank_account_id: 1,
                transaction_date: '2026-03-12',
                direction: 'OUT',
                amount: '350000.00',
                description: 'FOTOCOPY BERKAS UJIAN',
                classification_status: 'unclassified',
                bank_account: sampleBanks[0],
              },
            ],
            current_page: 1,
            last_page: 1,
            per_page: 30,
            total: 1,
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValueOnce({
      data: {
        data: {
          id: 99,
          transaction_number: 'BT-0099',
          classification_status: 'approved',
        },
      },
    });

    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(ClassificationQueuePanel, {
      global: { plugins: [makeRouter(), [plugin, opts]] },
    });

    await flushPromises();

    const manualBtn = wrapper.findAll('button').find((b) => b.text().includes('Klasifikasi Manual'));
    expect(manualBtn).toBeTruthy();
    await manualBtn!.trigger('click');

    // Direction is OUT -> OPERATING_EXPENSE allowed, RECEIVABLE_PAYMENT (IN only) excluded
    const optionsText = wrapper.find('#manual-classify-form').text();
    expect(optionsText).toContain('OPERATING_EXPENSE');
    expect(optionsText).not.toContain('RECEIVABLE_PAYMENT');

    await wrapper.find('#manual-classify-form').trigger('submit');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(
      '/transactions/55/manual-classify',
      expect.objectContaining({ transaction_type: 'OPERATING_EXPENSE' })
    );
  });

  it('ClassificationRulePanel reorders rule priorities via accessible keyboard buttons', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 2,
      name: 'Operator',
      email: 'op@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'LP Maarif' },
      roles: ['ACCOUNTING_OPERATOR'],
      permissions: ['classification.view', 'classification.review'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === '/classification-rules') {
        return {
          data: {
            data: [
              {
                id: 10,
                organization_id: 1,
                name: 'Rule Pertama',
                priority: 10,
                is_active: true,
                rule_type: 'KEYWORD',
                direction: 'IN',
                pattern: 'DARWATA',
                pattern_type: 'contains',
                transaction_type: 'RECEIVABLE_PAYMENT',
                auto_post: true,
              },
              {
                id: 20,
                organization_id: 1,
                name: 'Rule Kedua',
                priority: 20,
                is_active: true,
                rule_type: 'KEYWORD',
                direction: 'OUT',
                pattern: 'ADM',
                pattern_type: 'contains',
                transaction_type: 'BANK_FEE_TAX',
                auto_post: true,
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValueOnce({ data: { message: 'ok' } });

    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(ClassificationRulePanel, {
      global: { plugins: [makeRouter(), [plugin, opts]] },
    });

    await flushPromises();

    const upBtn = wrapper.find('button[aria-label="Naikkan prioritas Rule Kedua"]');
    expect(upBtn.exists()).toBe(true);
    await upBtn.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith('/classification-rules/reorder', { rule_ids: [20, 10] });
  });

  it('TransactionsView hides classification tabs for RECONCILER and excludes RINCIAN MAKMUR', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 4,
      name: 'Reconciler',
      email: 'rec@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'LP Maarif' },
      roles: ['RECONCILER'],
      permissions: ['bank.view', 'reconciliation.view'],
    };

    vi.spyOn(apiClient, 'get').mockResolvedValue({
      data: { data: [], current_page: 1, last_page: 1, per_page: 15, total: 0 },
    });

    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(TransactionsView, {
      global: { plugins: [makeRouter(), [plugin, opts]] },
    });

    await flushPromises();

    expect(wrapper.text()).toContain('Import Rekening Koran');
    expect(wrapper.text()).toContain('Mutasi Bank');
    expect(wrapper.text()).not.toContain('Antrean & Saran');
    expect(wrapper.text()).not.toContain('Aturan Klasifikasi');
    expect(wrapper.text().toUpperCase()).not.toContain('RINCIAN MAKMUR');
  });

  it('BankTransactionSplitDrawer validates BigInt exact sum, excludes 1210/21xx COA, and enforces DEC-002', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 7,
      name: 'Approver User',
      email: 'app@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'LP Maarif' },
      roles: ['ACCOUNTING_ADMIN'],
      permissions: ['classification.review', 'coa.view', 'master_data.view', 'journal.approve', 'journal.post'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === '/bank-transactions/55/splits') {
        return {
          data: {
            parent_amount: '5000000.00',
            data: [
              {
                id: 1,
                bank_transaction_id: 55,
                split_sequence: 1,
                amount: '3000000.00',
                counterparty_id: null,
                target_account_id: 41,
                classification_type: 'DIRECT_INCOME',
                description: 'Part 1',
                status: 'draft',
                created_by: 7,
                approved_by: null,
                posted_journal_entry_id: null,
              },
              {
                id: 2,
                bank_transaction_id: 55,
                split_sequence: 2,
                amount: '2000000.00',
                counterparty_id: null,
                target_account_id: 42,
                classification_type: 'DIRECT_INCOME',
                description: 'Part 2',
                status: 'draft',
                created_by: 7,
                approved_by: null,
                posted_journal_entry_id: null,
              },
            ],
          },
        };
      }
      if (url === '/accounts') {
        return {
          data: {
            data: [
              { id: 12, code: '1210', name: 'Piutang Madrasah', is_postable: true, is_active: true },
              { id: 21, code: '2110', name: 'Dana Terikat Modul', is_postable: true, is_active: true },
              { id: 41, code: '4110', name: 'Pendapatan Modul', is_postable: true, is_active: true },
              { id: 42, code: '4120', name: 'Pendapatan Program', is_postable: true, is_active: true },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(BankTransactionSplitDrawer, {
      props: {
        open: true,
        transaction: {
          id: 55,
          organization_id: 1,
          bank_account_id: 1,
          bank_import_id: null,
          raw_source_id: null,
          transaction_date: '2026-07-15',
          value_date: '2026-07-15',
          direction: 'IN',
          amount: '5000000.00',
          balance_after: '5000000.00',
          description: 'Transfer Gabungan',
          reference_number: null,
          raw_counterparty_name: null,
          counterparty_id: null,
          status: 'normalized',
          reconciliation_status: 'unreconciled',
          classification_status: 'unclassified',
          business_transaction_id: null,
          notes: null,
        },
      },
      global: { plugins: [makeRouter(), [plugin, opts]] },
    });

    await flushPromises();

    // Excludes control accounts 1210 and 2110
    const optionTexts = wrapper.findAll('select option').map((o) => o.text());
    expect(optionTexts.some((t) => t.includes('4110'))).toBe(true);
    expect(optionTexts.some((t) => t.includes('1210'))).toBe(false);
    expect(optionTexts.some((t) => t.includes('2110'))).toBe(false);

    // Enforces DEC-002 when draft created_by === current user id (7)
    expect(wrapper.text()).toContain('Segregation of Duties (DEC-002)');
    const approveBtn = wrapper.findAll('button').find((b) => b.text().includes('Setujui & Posting'));
    expect(approveBtn?.attributes('disabled')).toBeDefined();
  });
});
