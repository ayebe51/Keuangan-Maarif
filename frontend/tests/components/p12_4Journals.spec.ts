import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import PendingPostingPanel from '@/components/journals/PendingPostingPanel.vue';
import ManualJournalModal from '@/components/journals/ManualJournalModal.vue';
import TransferQueuePanel from '@/components/journals/TransferQueuePanel.vue';
import UnappliedCashPanel from '@/components/journals/UnappliedCashPanel.vue';
import JournalLedgerPanel from '@/components/journals/JournalLedgerPanel.vue';
import JournalsView from '@/views/journals/JournalsView.vue';
import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { useAuthStore } from '@/stores/authStore';

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', redirect: '/journals' },
      { path: '/journals', component: { template: '<div />' } },
    ],
  });
}

function makeQueryPlugin() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return [VueQueryPlugin, { queryClient: client }] as const;
}

describe('P12.4 Maker-Checker Posting, Transfer Pairing & Jurnal Umum', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it('PendingPostingPanel enforces strict Maker-Checker SoD even for SUPER_ADMIN and supports approve/batch', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 10,
      name: 'Super Admin',
      email: 'sa@test.org',
      organization: null,
      roles: ['SUPER_ADMIN'],
      permissions: ['journal.view', 'journal.approve', 'journal.post', 'journal.review'],
    };

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.businessTransactions.pendingPosting) {
        return {
          data: {
            data: [
              {
                id: 101,
                transaction_number: 'BT-2026-0101',
                transaction_date: '2026-03-10',
                transaction_type: 'DIRECT_INCOME',
                direction: 'IN',
                amount: '1500000.00',
                description: 'Draft buatan sendiri',
                status: 'draft',
                posted_journal_entry_id: null,
                journal_entries: [{ id: 501, entry_number: 'JE-501', status: 'draft', created_by: 10 }],
              },
              {
                id: 102,
                transaction_number: 'BT-2026-0102',
                transaction_date: '2026-03-11',
                transaction_type: 'DIRECT_INCOME',
                direction: 'IN',
                amount: '2500000.00',
                description: 'Draft buatan operator',
                status: 'draft',
                posted_journal_entry_id: null,
                journal_entries: [{ id: 502, entry_number: 'JE-502', status: 'draft', created_by: 99 }],
              },
            ],
            current_page: 1,
            last_page: 1,
            total: 2,
            per_page: 20,
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: {
        success: true,
        is_duplicate: false,
        message: 'Transaksi berhasil disetujui dan diposting ke buku besar.',
        data: { processed_count: 1, posted_count: 1, skipped_count: 0, exception_count: 0 },
      },
    });

    const router = makeRouter();
    await router.push('/journals');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(PendingPostingPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(getSpy).toHaveBeenCalledWith(API_ENDPOINTS.businessTransactions.pendingPosting, expect.anything());
    expect(wrapper.text()).toContain('BT-2026-0101');
    expect(wrapper.text()).toContain('BT-2026-0102');
    expect(wrapper.text()).toContain('Segregation of Duties');

    const approveButtons = wrapper
      .findAll('button')
      .filter((b) => b.text().includes('Setujui & Posting'));
    expect(approveButtons).toHaveLength(2);
    expect(approveButtons[0].attributes('disabled')).toBeDefined();
    expect(approveButtons[1].attributes('disabled')).toBeUndefined();

    await approveButtons[1].trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.businessTransactions.approveAndPost(102), {});

    const batchBtn = wrapper.findAll('button').find((b) => b.text().includes('Jalankan Batch Auto-Post'));
    expect(batchBtn).toBeTruthy();
    await batchBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.businessTransactions.autoPostBatch, { limit: 50 });
  });

  it('ManualJournalModal blocks control accounts (1210, 21xx, 2200, 2300) and computes BigInt Debit === Kredit balance bar', async () => {
    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.accounts.index) {
        return {
          data: {
            data: [
              { id: 1, code: '1110', name: 'Kas Tunai', is_postable: true, is_active: true, account_type: 'asset', normal_balance: 'debit', organization_id: 1, parent_id: null, description: null, sort_order: 1 },
              { id: 5, code: '1210', name: 'Piutang Madrasah', is_postable: true, is_active: true, account_type: 'asset', normal_balance: 'debit', organization_id: 1, parent_id: null, description: null, sort_order: 2 },
              { id: 2, code: '2110', name: 'Dana Terikat Pendidikan', is_postable: true, is_active: true, account_type: 'liability', normal_balance: 'credit', organization_id: 1, parent_id: null, description: null, sort_order: 3 },
              { id: 3, code: '2200', name: 'Titipan Kas Unapplied', is_postable: true, is_active: true, account_type: 'liability', normal_balance: 'credit', organization_id: 1, parent_id: null, description: null, sort_order: 4 },
              { id: 6, code: '2300', name: 'Utang Honor & Gaji Staff', is_postable: true, is_active: true, account_type: 'liability', normal_balance: 'credit', organization_id: 1, parent_id: null, description: null, sort_order: 5 },
              { id: 4, code: '5100', name: 'Beban Operasional', is_postable: true, is_active: true, account_type: 'expense', normal_balance: 'debit', organization_id: 1, parent_id: null, description: null, sort_order: 6 },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.funds.index) {
        return {
          data: {
            data: [{ id: 10, code: 'DANA-MODUL', name: 'Dana Modul', account_id: 2, is_active: true }],
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: {
        message: 'Draft jurnal berhasil dibuat.',
        data: { id: 88, entry_number: 'JE-2026-0088', status: 'draft' },
      },
    });

    const [plugin, opts] = makeQueryPlugin();
    const wrapper = mount(ManualJournalModal, {
      props: { open: true },
      global: { plugins: [[plugin, opts]] },
    });
    await flushPromises();

    // Verify all subledger control accounts (1210, 21xx, 2200, 2300) are disabled while operational accounts stay selectable
    const options = wrapper.findAll('option');
    const opt1110 = options.find((o) => o.text().includes('1110'));
    const opt1210 = options.find((o) => o.text().includes('1210'));
    const opt2110 = options.find((o) => o.text().includes('2110'));
    const opt2200 = options.find((o) => o.text().includes('2200'));
    const opt2300 = options.find((o) => o.text().includes('2300'));
    const opt5100 = options.find((o) => o.text().includes('5100'));

    expect(opt1110?.attributes('disabled')).toBeUndefined();
    expect(opt5100?.attributes('disabled')).toBeUndefined();

    expect(opt1210).toBeTruthy();
    expect(opt1210!.attributes('disabled')).toBeDefined();
    expect(opt1210!.text()).toContain('[Diblokir Subledger Piutang]');

    expect(opt2110).toBeTruthy();
    expect(opt2110!.attributes('disabled')).toBeDefined();
    expect(opt2110!.text()).toContain('[Diblokir AD-F05]');

    expect(opt2200).toBeTruthy();
    expect(opt2200!.attributes('disabled')).toBeDefined();
    expect(opt2200!.text()).toContain('[Diblokir Subledger Titipan]');

    expect(opt2300).toBeTruthy();
    expect(opt2300!.attributes('disabled')).toBeDefined();
    expect(opt2300!.text()).toContain('[Diblokir Subledger Honor]');

    // Fill description and 2 lines using decimal amounts (BigInt cent precision)
    await wrapper.find('textarea').setValue('Penyesuaian biaya operasional');

    const selects = wrapper.findAll('select');
    // selects[0] = entry_type, selects[1] = line 1 account, selects[4] = line 2 account
    const accountSelects = selects.filter((s) =>
      s.findAll('option').some((o) => o.text().includes('1110'))
    );
    expect(accountSelects.length).toBeGreaterThanOrEqual(2);
    await accountSelects[0].setValue('4');
    await accountSelects[1].setValue('1');

    const moneyInputs = wrapper.findAll('input[inputmode="decimal"]');
    expect(moneyInputs).toHaveLength(4);
    await moneyInputs[0].setValue('1250000.50'); // Line 1 Debit
    await moneyInputs[3].setValue('1000000.00'); // Line 2 Credit (unbalanced)
    await flushPromises();

    const balanceBar = wrapper.get('[data-testid="manual-journal-balance-bar"]');
    expect(balanceBar.text()).toContain('Belum Seimbang');

    const submitBtn = wrapper.findAll('button').find((b) => b.text().includes('Simpan Draft Jurnal'));
    expect(submitBtn!.attributes('disabled')).toBeDefined();

    // Balance both sides to 1.250.000,50
    await moneyInputs[3].setValue('1250000.50');
    await flushPromises();
    expect(balanceBar.text()).toContain('Seimbang (Debit = Kredit)');
    expect(submitBtn!.attributes('disabled')).toBeUndefined();

    await submitBtn!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.journalEntries.store, {
      entry_date: expect.any(String),
      entry_type: 'adjustment',
      reference: null,
      description: 'Penyesuaian biaya operasional',
      lines: [
        expect.objectContaining({ account_id: 4, debit: '1250000.50', credit: '0.00' }),
        expect.objectContaining({ account_id: 1, debit: '0.00', credit: '1250000.50' }),
      ],
    });
  });

  it('TransferQueuePanel runs batch detection and pairs matching opposite transfer legs', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 2,
      name: 'Approver',
      email: 'app@test.org',
      organization: null,
      roles: ['APPROVER'],
      permissions: ['journal.view', 'journal.approve'],
    };

    vi.spyOn(apiClient, 'get').mockResolvedValue({
      data: {
        data: [
          {
            id: 201,
            transaction_number: 'BT-TRF-OUT',
            transaction_date: '2026-03-15',
            direction: 'OUT',
            amount: '5000000.00',
            transfer_pairing_status: 'PENDING_PAIRING',
            description: 'Transfer ke Giro 304',
            bank_transaction: { bank_account: { account_name: 'BRI Giro 308' } },
          },
          {
            id: 202,
            transaction_number: 'BT-TRF-IN',
            transaction_date: '2026-03-15',
            direction: 'IN',
            amount: '5000000.00',
            transfer_pairing_status: 'PENDING_PAIRING',
            description: 'Terima dari Giro 308',
            bank_transaction: { bank_account: { account_name: 'BRI Giro 304' } },
          },
        ],
        current_page: 1,
        last_page: 1,
        total: 2,
        per_page: 25,
      },
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: {
        message: 'Proses deteksi dan pemasangan transfer selesai.',
        data: { total_checked: 2, paired_count: 1, ambiguous_count: 0, pending_count: 0 },
      },
    });

    const router = makeRouter();
    await router.push('/journals');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(TransferQueuePanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('BT-TRF-OUT');
    expect(wrapper.text()).toContain('BT-TRF-IN');

    const detectBtn = wrapper.findAll('button').find((b) => b.text().includes('Deteksi Pasangan Otomatis'));
    await detectBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.businessTransactions.detectTransferPairs, {});
    expect(wrapper.text()).toContain('Terpasang: 1');
  });

  it('UnappliedCashPanel lists unapplied 2200 transactions and submits resolution', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 2,
      name: 'Approver',
      email: 'app@test.org',
      organization: null,
      roles: ['APPROVER'],
      permissions: ['journal.view', 'journal.review'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.businessTransactions.unappliedCashQueue) {
        return {
          data: {
            data: [
              {
                id: 301,
                transaction_number: 'BT-UNAPP-01',
                transaction_date: '2026-03-16',
                transaction_type: 'UNAPPLIED_CASH',
                direction: 'IN',
                amount: '750000.00',
                status: 'draft',
                description: 'Dana masuk tanpa pengirim jelas',
                bank_transaction: { bank_account: { account_name: 'BRI Giro 308' } },
              },
            ],
            current_page: 1,
            last_page: 1,
            total: 1,
            per_page: 20,
          },
        };
      }
      if (url === API_ENDPOINTS.accounts.index) {
        return {
          data: {
            data: [{ id: 12, code: '4100', name: 'Pendapatan Iuran', is_postable: true, is_active: true }],
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Transaksi titipan kas berhasil diselesaikan.', data: { id: 301 } },
    });

    const router = makeRouter();
    await router.push('/journals');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(UnappliedCashPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('BT-UNAPP-01');
    const resolveBtn = wrapper.findAll('button').find((b) => b.text().includes('Selesaikan Titipan'));
    await resolveBtn!.trigger('click');
    await flushPromises();

    const selects = wrapper.findAll('select');
    await selects[1].setValue('12');
    const saveBtn = wrapper.findAll('button').find((b) => b.text().includes('Simpan Penyelesaian'));
    await saveBtn!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.businessTransactions.resolveUnappliedCash(301), {
      transaction_type: 'DIRECT_INCOME',
      target_account_id: 12,
      counterparty_id: null,
      notes: null,
    });
  });

  it('JournalLedgerPanel validates reversal reason length and JournalsView hides action tabs for REPORT_VIEWER', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 3,
      name: 'Admin',
      email: 'admin@test.org',
      organization: null,
      roles: ['ACCOUNTING_ADMIN'],
      permissions: ['journal.view', 'journal.reverse'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.journalEntries.index) {
        return {
          data: {
            data: [
              {
                id: 700,
                entry_number: 'JE-2026-0700',
                entry_date: '2026-03-18',
                entry_type: 'receipt',
                reference: null,
                description: 'Penerimaan Iuran Madrasah',
                status: 'posted',
                posted_by_rule_id: null,
                created_by: 99,
                lines: [{ id: 1, account_id: 1, debit: '500000.00', credit: '0.00', line_number: 1, journal_entry_id: 700, description: null, bank_account_id: null, counterparty_id: null, fund_id: null, receivable_id: null }],
              },
            ],
            current_page: 1,
            last_page: 1,
            total: 1,
            per_page: 20,
          },
        };
      }
      if (url === API_ENDPOINTS.journalEntries.show(700)) {
        return {
          data: {
            data: {
              id: 700,
              entry_number: 'JE-2026-0700',
              entry_date: '2026-03-18',
              entry_type: 'receipt',
              reference: null,
              description: 'Penerimaan Iuran Madrasah',
              status: 'posted',
              posted_by_rule_id: null,
              created_by: 99,
              lines: [
                { id: 1, account_id: 1, debit: '500000.00', credit: '0.00', account: { code: '1110', name: 'Kas' } },
                { id: 2, account_id: 4, debit: '0.00', credit: '500000.00', account: { code: '4100', name: 'Pendapatan' } },
              ],
            },
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Jurnal berhasil dibalik (reversed).', data: { id: 701, entry_type: 'reversal' } },
    });

    const router = makeRouter();
    await router.push('/journals');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const ledger = mount(JournalLedgerPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    const detailBtn = ledger.findAll('button').find((b) => b.text().includes('Balik'));
    await detailBtn!.trigger('click');
    await flushPromises();

    const textarea = ledger.get('textarea[placeholder*="pembebanan"]');
    await textarea.setValue('abc'); // < 5 chars
    const submitReverseBtn = ledger.findAll('button').find((b) => b.text().includes('Proses Reversal Jurnal'));
    await submitReverseBtn!.trigger('click');
    await flushPromises();
    expect(ledger.text()).toContain('minimal 5 karakter');
    expect(postSpy).not.toHaveBeenCalled();

    await textarea.setValue('Koreksi nominal penerimaan salah');
    await submitReverseBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.journalEntries.reverse(700), {
      reason: 'Koreksi nominal penerimaan salah',
      reversal_date: null,
    });

    // View-level RBAC check: user with only audit.view sees Daftar Jurnal Umum tab only
    auth.user = {
      id: 3,
      name: 'Auditor',
      email: 'auditor@test.org',
      organization: null,
      roles: ['AUDITOR'],
      permissions: ['audit.view'],
    };
    const viewWrapper = mount(JournalsView, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();
    expect(viewWrapper.text()).toContain('Daftar Jurnal Umum');
    expect(viewWrapper.text()).not.toContain('Review Transfer');
  });
});
