import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import CreditAndAgingPanel from '@/components/receivables/CreditAndAgingPanel.vue';
import MadrasahPaymentCenterPanel from '@/components/receivables/MadrasahPaymentCenterPanel.vue';
import PaymentReceiptsAndAllocationsPanel from '@/components/receivables/PaymentReceiptsAndAllocationsPanel.vue';
import ReceivablesView from '@/views/receivables/ReceivablesView.vue';
import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { useAuthStore } from '@/stores/authStore';
import { resolveInvoiceStatusBadge } from '@/utils/invoiceStatus';

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', redirect: '/receivables' },
      { path: '/receivables', component: { template: '<div />' } },
    ],
  });
}

function makeQueryPlugin() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return [VueQueryPlugin, { queryClient: client }] as const;
}

describe('P21.4 Madrasah Payment Center & 7 UI Contract Fixes', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it('DEC-P214-01: ReceivablesView exposes Penerimaan Pembayaran as first tab among 5 approved tabs', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 21,
      name: 'Checker',
      email: 'checker@test.org',
      organization: null,
      roles: ['APPROVER'],
      permissions: ['receivable.view', 'receivable.allocate', 'journal.approve'],
    };

    vi.spyOn(apiClient, 'get').mockResolvedValue({ data: { data: [] } });

    const router = makeRouter();
    await router.push('/receivables');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(ReceivablesView, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    const text = wrapper.text();
    expect(text).toContain('Penerimaan Pembayaran');
    expect(text).toContain('Daftar Tagihan');
    expect(text).toContain('Riwayat Pembayaran');
    expect(text).toContain('Aging & Saldo Kredit');
    expect(text).toContain('Jenis Tagihan & Tarif');
    expect(text).toContain('Pusat Penerimaan Pembayaran Madrasah');
  });

  it('MadrasahPaymentCenterPanel executes Rp 5.000.000 multi-invoice allocation across Modul, LKS, and partially_paid SK Guru', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 30,
      name: 'Checker Approver',
      email: 'checker@test.org',
      organization: null,
      roles: ['APPROVER'],
      permissions: ['receivable.view', 'receivable.allocate', 'journal.approve', 'journal.reverse'],
    };

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.counterparties.index) {
        return {
          data: {
            data: [
              {
                id: 11,
                organization_id: 1,
                role: 'school',
                code: 'MI-KRY-01',
                name: 'MI Ma\'arif 01 Kroya',
                is_active: true,
                school_profile: { id: 1, district_name: 'Kecamatan Kroya', briva_number: '168100469100101' },
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.bankAccounts) {
        return {
          data: {
            data: [
              { id: 1, bank_name: 'BRI', account_number: '304', account_name: 'BRI Giro 304', type: 'giro', is_active: true },
              { id: 2, bank_name: 'Kas', account_number: 'KAS-1110', account_name: 'Kas Tunai 1110', type: 'cash', is_active: true },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.receivables.index) {
        return {
          data: {
            data: [
              {
                id: 101,
                counterparty_id: 11,
                receivable_number: 'INV-MODUL-01',
                receivable_type: 'incidental',
                billing_period: '2026-07',
                issue_date: '2026-07-02',
                due_date: '2026-07-31',
                original_amount: '2000000.00',
                paid_amount: '0.00',
                outstanding_amount: '2000000.00',
                status: 'issued',
                items: [{ billing_type_id: 1, item_name: 'Modul MI', quantity: 1, unit_price: '2000000.00' }],
              },
              {
                id: 102,
                counterparty_id: 11,
                receivable_number: 'INV-LKS-02',
                receivable_type: 'incidental',
                billing_period: '2026-07',
                issue_date: '2026-07-02',
                due_date: '2026-07-31',
                original_amount: '2500000.00',
                paid_amount: '0.00',
                outstanding_amount: '2500000.00',
                status: 'issued',
                items: [{ billing_type_id: 2, item_name: 'LKS MI', quantity: 1, unit_price: '2500000.00' }],
              },
              {
                id: 103,
                counterparty_id: 11,
                receivable_number: 'INV-SK-03',
                receivable_type: 'incidental',
                billing_period: '2026-07',
                issue_date: '2026-07-02',
                due_date: '2026-07-31',
                original_amount: '3000000.00',
                paid_amount: '1000000.00',
                outstanding_amount: '2000000.00',
                status: 'partially_paid',
                items: [{ billing_type_id: 3, item_name: 'SK Guru', quantity: 1, unit_price: '3000000.00' }],
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.paymentReceipts.index) {
        return {
          data: {
            data: [
              {
                id: 500,
                receipt_number: 'REC-2026-0500',
                receipt_date: '2026-07-15',
                amount: '5000000.00',
                allocated_amount: '0.00',
                unallocated_amount: '5000000.00',
                payment_method: 'bank_transfer',
                bank_transaction_id: 700,
                counterparty_id: 11,
                status: 'identified',
                created_by: 10, // Distinct Maker != Checker (30)
              },
            ],
            current_page: 1,
            last_page: 1,
            per_page: 50,
            total: 1,
          },
        };
      }
      if (url === API_ENDPOINTS.creditBalances.counterpartySummary(11)) {
        return {
          data: {
            data: {
              counterparty_id: 11,
              unapplied_cash_amount: '0.00',
              overpayment_credit_amount: '0.00',
              available_credit_balance: '0.00',
              refundable_balance: '0.00',
              refund_execution_status: 'DEFERRED_OUT_OF_SCOPE_P85',
            },
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: {
        message: 'Alokasi multi-tagihan berhasil diposting secara atomik.',
        data: {
          payment_receipt: { id: 500, receipt_number: 'REC-2026-0500', receipt_date: '2026-07-15', amount: '5000000.00', unallocated_amount: '0.00', status: 'allocated' },
          allocations: [
            { id: 1, receivable_id: 101, amount: '2000000.00', receivable: { id: 101, receivable_number: 'INV-MODUL-01', status: 'paid' } },
            { id: 2, receivable_id: 102, amount: '2500000.00', receivable: { id: 102, receivable_number: 'INV-LKS-02', status: 'paid' } },
            { id: 3, receivable_id: 103, amount: '500000.00', receivable: { id: 103, receivable_number: 'INV-SK-03', status: 'partially_paid' } },
          ],
          credit_balance: null,
          allocated_count: 3,
          total_allocated_amount: '5000000.00',
          parked_credit_amount: '0.00',
          remaining_unallocated_amount: '0.00',
          remaining_action: 'keep_unallocated',
          replayed: false,
        },
      },
    });

    const router = makeRouter();
    await router.push('/receivables');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(MadrasahPaymentCenterPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    // P0-04: open_only=true sent to backend & partially_paid invoice visible
    expect(getSpy).toHaveBeenCalledWith(
      API_ENDPOINTS.receivables.index,
      expect.objectContaining({
        params: expect.objectContaining({ open_only: true, counterparty_id: 11 }),
      })
    );
    expect(wrapper.text()).toContain('INV-MODUL-01');
    expect(wrapper.text()).toContain('INV-LKS-02');
    expect(wrapper.text()).toContain('INV-SK-03');
    expect(wrapper.text()).toContain('Dibayar Sebagian');

    // Click "Lunasi Sisa" on Modul MI (2M), LKS (2.5M), and SK Guru (fills remaining 500k automatically!)
    const fillBtns = wrapper.findAll('button').filter((b) => b.text().includes('Lunasi Sisa'));
    expect(fillBtns).toHaveLength(3);
    await fillBtns[0].trigger('click');
    await fillBtns[1].trigger('click');
    await fillBtns[2].trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('Rp 5.000.000,00');

    const submitBtn = wrapper.findAll('button').find((b) => b.text().includes('Konfirmasi & Posting Alokasi'));
    expect(submitBtn).toBeDefined();
    expect(submitBtn!.attributes('disabled')).toBeUndefined();

    await submitBtn!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(
      API_ENDPOINTS.receivableAllocations.multi,
      expect.objectContaining({
        payment_receipt_id: 500,
        counterparty_id: 11,
        remaining_action: 'keep_unallocated',
        allocations: [
          { receivable_id: 101, amount: '2000000.00' },
          { receivable_id: 102, amount: '2500000.00' },
          { receivable_id: 103, amount: '500000.00' },
        ],
      }),
      expect.objectContaining({
        headers: expect.objectContaining({ 'Idempotency-Key': expect.stringMatching(/^p214-mc-500-/) }),
      })
    );

    expect(wrapper.text()).toContain('Bukti Pembayaran Terkonfirmasi');
    expect(wrapper.text()).toContain('TERKONFIRMASI');
  });

  it('MadrasahPaymentCenterPanel enforces Maker-Checker DEC-002 even for SUPER_ADMIN', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 10,
      name: 'Super Admin Maker',
      email: 'sa@test.org',
      organization: null,
      roles: ['SUPER_ADMIN'],
      permissions: ['receivable.view', 'receivable.allocate', 'journal.approve'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.counterparties.index) {
        return { data: { data: [{ id: 11, organization_id: 1, role: 'school', code: 'MI-01', name: 'MI 01', is_active: true }] } };
      }
      if (url === API_ENDPOINTS.receivables.index) {
        return {
          data: {
            data: [
              {
                id: 101,
                counterparty_id: 11,
                receivable_number: 'INV-01',
                issue_date: '2026-07-01',
                due_date: '2026-07-31',
                original_amount: '1000000.00',
                outstanding_amount: '1000000.00',
                status: 'issued',
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.paymentReceipts.index) {
        return {
          data: {
            data: [
              {
                id: 501,
                receipt_number: 'REC-SELF-501',
                receipt_date: '2026-07-15',
                amount: '1000000.00',
                allocated_amount: '0.00',
                unallocated_amount: '1000000.00',
                payment_method: 'cash',
                counterparty_id: 11,
                status: 'identified',
                created_by: 10, // Same user as logged-in SUPER_ADMIN!
              },
            ],
            current_page: 1,
            last_page: 1,
            per_page: 50,
            total: 1,
          },
        };
      }
      return { data: { data: [] } };
    });

    const router = makeRouter();
    await router.push('/receivables');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(MadrasahPaymentCenterPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('Maker-Checker (DEC-002)');
    const submitBtn = wrapper.findAll('button').find((b) => b.text().includes('Konfirmasi & Posting Alokasi'));
    expect(submitBtn!.attributes('disabled')).toBeDefined();
  });

  it('UI Contract Fixes B2/B3/B4/B5/B6 & ConfirmDialog >= 10 chars reason on PaymentReceipts and CreditAndAging panels', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 40,
      name: 'Checker',
      email: 'checker@test.org',
      organization: null,
      roles: ['APPROVER'],
      permissions: ['receivable.view', 'receivable.allocate', 'journal.approve', 'journal.reverse'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.paymentReceipts.index) {
        return {
          data: {
            data: [
              {
                id: 61,
                receipt_number: 'RCV-ALLOCATED',
                receipt_date: '2026-07-10',
                amount: '500000.00',
                allocated_amount: '500000.00',
                unallocated_amount: '0.00',
                payment_method: 'bank_transfer',
                bank_transaction_id: 801,
                counterparty_id: 11,
                status: 'allocated', // Fix B2: backend enum is 'allocated', NOT 'fully_allocated'
              },
              {
                id: 62,
                receipt_number: 'RCV-PARK',
                receipt_date: '2026-07-11',
                amount: '250000.00',
                allocated_amount: '0.00',
                unallocated_amount: '250000.00',
                payment_method: 'bank_transfer',
                bank_transaction_id: 802,
                counterparty_id: 11,
                status: 'identified',
              },
              {
                id: 63,
                receipt_number: 'RCV-CLAIM',
                receipt_date: '2026-07-12',
                amount: '400000.00',
                allocated_amount: '0.00',
                unallocated_amount: '400000.00',
                payment_method: 'bank_transfer',
                bank_transaction_id: null, // DEC-P214-02 unverified claim
                counterparty_id: 11,
                status: 'requires_review',
              },
            ],
            current_page: 1,
            last_page: 1,
            total: 3,
            per_page: 25,
          },
        };
      }
      if (url === API_ENDPOINTS.receivableAllocations.index) {
        return {
          data: {
            data: [
              {
                id: 901,
                receivable_id: 101,
                payment_receipt_id: 61,
                amount: '500000.00', // Fix B3: canonical backend 'amount' key
                overpayment_amount: '50000.00',
                allocation_date: '2026-07-10',
                status: 'allocated',
                receivable: { id: 101, receivable_number: 'INV-101' },
                payment_receipt: { id: 61, receipt_number: 'RCV-ALLOCATED' },
              },
            ],
            current_page: 1,
            last_page: 1,
            total: 1,
            per_page: 25,
          },
        };
      }
      if (url === API_ENDPOINTS.creditBalances.index) {
        return {
          data: {
            data: [
              {
                id: 71,
                counterparty_id: 11,
                credit_type: 'overpayment_credit',
                original_amount: '300000.00',
                available_amount: '300000.00',
                status: 'available',
                created_by: 10,
                approved_by: null, // Fix B5: unapproved -> shows Setujui, hides Aplikasikan
                counterparty: { name: 'MI Ma\'arif 01' },
              },
              {
                id: 72,
                counterparty_id: 11,
                credit_type: 'overpayment_credit',
                original_amount: '200000.00',
                available_amount: '200000.00',
                status: 'available',
                created_by: 10,
                approved_by: 40, // Fix B5: approved -> shows Aplikasikan
                counterparty: { name: 'MI Ma\'arif 01' },
              },
            ],
            current_page: 1,
            last_page: 1,
            total: 2,
            per_page: 25,
          },
        };
      }
      if (url === API_ENDPOINTS.receivables.index) {
        return {
          data: {
            data: [
              { id: 201, counterparty_id: 11, receivable_number: 'INV-SCHOOL-11', outstanding_amount: '500000.00', status: 'partially_paid' },
              { id: 202, counterparty_id: 99, receivable_number: 'INV-SCHOOL-99', outstanding_amount: '500000.00', status: 'issued' },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.reports.receivableAging) {
        return {
          data: {
            data: {
              as_of_date: '2026-07-31',
              summary: { current: '0.00', days_1_30: '0.00', days_31_60: '0.00', days_61_90: '0.00', days_over_90: '0.00', total_outstanding: '0.00', invoice_count: 0 },
              by_counterparty: [],
            },
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({ data: { message: 'OK' } });

    const router = makeRouter();
    await router.push('/receivables');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    // 1. PaymentReceiptsAndAllocationsPanel checks (B2, B3, B4, ConfirmDialog >= 10 chars)
    const payWrapper = mount(PaymentReceiptsAndAllocationsPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    // B2: allocated status shows Teralokasi Penuh & has NO Alokasikan button; unverified claim shows Hubungkan Mutasi
    expect(payWrapper.text()).toContain('Teralokasi Penuh');
    expect(payWrapper.text()).toContain('Menunggu Verifikasi Mutasi');
    expect(payWrapper.text()).toContain('Hubungkan Mutasi');

    // B3: allocation renders canonical amount Rp 500.000,00 and overpayment Rp 50.000,00
    expect(payWrapper.text()).toContain('Rp 500.000,00');
    expect(payWrapper.text()).toContain('Rp 50.000,00');

    // B4: park_credit sends park_as_credit: true (NOT resolution_mode)
    const allocBtn = payWrapper.findAll('button').find((b) => b.text().includes('Alokasikan'));
    await allocBtn!.trigger('click');
    await flushPromises();
    const modeSelect = payWrapper.get('select option[value="park_credit"]').element.parentElement as HTMLSelectElement;
    modeSelect.value = 'park_credit';
    modeSelect.dispatchEvent(new Event('change'));
    await flushPromises();
    const processBtn = payWrapper.findAll('button').find((b) => b.text().includes('Proses Alokasi'));
    await processBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(
      API_ENDPOINTS.paymentReceipts.resolveUnapplied(62),
      expect.objectContaining({ counterparty_id: 11, park_as_credit: true })
    );

    // Correction 5: Reversal opens ConfirmDialog & blocks reason < 10 chars
    const revBtn = payWrapper.findAll('button').find((b) => b.text().includes('Reverse'));
    await revBtn!.trigger('click');
    await flushPromises();
    const confirmRevBtn = payWrapper.findAll('button').find((b) => b.text().includes('Konfirmasi Reversal'));
    await confirmRevBtn!.trigger('click');
    await flushPromises();
    expect(payWrapper.text()).toContain('minimal 10 karakter');

    const textarea = payWrapper.find('textarea');
    await textarea.setValue('Koreksi salah alokasi pembayaran madrasah');
    await confirmRevBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.receivableAllocations.reverse(901), {
      reason: 'Koreksi salah alokasi pembayaran madrasah',
    });

    // 2. CreditAndAgingPanel checks (B5 approved_by & B6 counterparty isolation)
    const cbWrapper = mount(CreditAndAgingPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    // B5: Row 71 (approved_by = null) shows Setujui; Row 72 (approved_by = 40) shows Aplikasikan
    expect(cbWrapper.findAll('button').filter((b) => b.text().includes('Setujui'))).toHaveLength(1);
    const applyBtns = cbWrapper.findAll('button').filter((b) => b.text().includes('Aplikasikan'));
    expect(applyBtns).toHaveLength(1);

    // B6: Opening Apply modal for counterparty 11 ONLY shows INV-SCHOOL-11, NEVER INV-SCHOOL-99!
    await applyBtns[0].trigger('click');
    await flushPromises();
    const modalOptions = cbWrapper.findAll('select option').map((o) => o.text());
    expect(modalOptions.some((t) => t.includes('INV-SCHOOL-11'))).toBe(true);
    expect(modalOptions.some((t) => t.includes('INV-SCHOOL-99'))).toBe(false);
  });

  it('MadrasahPaymentCenterPanel handles HTTP 403/409/422 errors and records requires_review unverified transfer claim safely', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 30,
      name: 'Checker',
      email: 'checker@test.org',
      organization: null,
      roles: ['APPROVER'],
      permissions: ['receivable.view', 'receivable.allocate', 'journal.approve'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.counterparties.index) {
        return { data: { data: [{ id: 11, organization_id: 1, role: 'school', code: 'MI-01', name: 'MI Ma\'arif 01', is_active: true }] } };
      }
      if (url === API_ENDPOINTS.bankAccounts) {
        return {
          data: {
            data: [{ id: 1, bank_name: 'BRI', account_number: '304', account_name: 'BRI Giro 304', type: 'giro', is_active: true }],
          },
        };
      }
      if (url === API_ENDPOINTS.receivables.index) {
        return {
          data: {
            data: [
              {
                id: 101,
                counterparty_id: 11,
                receivable_number: 'INV-ERR-01',
                issue_date: '2026-07-01',
                due_date: '2026-07-31',
                original_amount: '1000000.00',
                outstanding_amount: '1000000.00',
                status: 'issued',
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.paymentReceipts.index) {
        return {
          data: {
            data: [
              {
                id: 505,
                receipt_number: 'REC-ERR-505',
                receipt_date: '2026-07-15',
                amount: '1000000.00',
                allocated_amount: '0.00',
                unallocated_amount: '1000000.00',
                payment_method: 'bank_transfer',
                bank_transaction_id: 705,
                counterparty_id: 11,
                status: 'identified',
                created_by: 10,
              },
            ],
            current_page: 1,
            last_page: 1,
            per_page: 50,
            total: 1,
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post');

    const router = makeRouter();
    await router.push('/receivables');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(MadrasahPaymentCenterPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    // Select invoice via Lunasi Sisa
    const fillBtn = wrapper.findAll('button').find((b) => b.text().includes('Lunasi Sisa'));
    await fillBtn!.trigger('click');
    await flushPromises();

    const submitBtn = wrapper.findAll('button').find((b) => b.text().includes('Konfirmasi & Posting Alokasi'));

    // 409 IDEMPOTENCY_CONFLICT
    postSpy.mockRejectedValueOnce({ isAxiosError: true, response: { status: 409, data: { message: 'Konflik idempotency batch (409)' } } });
    await submitBtn!.trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Konflik idempotency batch (409)');

    // 403 FORBIDDEN / Maker-Checker
    postSpy.mockRejectedValueOnce({ isAxiosError: true, response: { status: 403, data: { message: 'Akses ditolak SoD (403)' } } });
    await submitBtn!.trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Akses ditolak SoD (403)');

    // 422 Validation / Business Rule
    postSpy.mockRejectedValueOnce({ isAxiosError: true, response: { status: 422, data: { message: 'Validasi tagihan gagal (422)' } } });
    await submitBtn!.trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Validasi tagihan gagal (422)');

    // Unverified transfer claim -> requires_review banner (NOT LUNAS!)
    postSpy.mockResolvedValueOnce({
      data: {
        message: 'Bukti penerimaan pembayaran berhasil dicatat.',
        data: {
          id: 509,
          receipt_number: 'REC-CLAIM-509',
          receipt_date: '2026-07-15',
          amount: '1000000.00',
          unallocated_amount: '1000000.00',
          payment_method: 'bank_transfer',
          bank_transaction_id: null,
          status: 'requires_review',
        },
      },
    });
    const claimModeBtn = wrapper.findAll('button').find((b) => b.text().includes('Catat Klaim Transfer Sementara'));
    await claimModeBtn!.trigger('click');
    await flushPromises();
    const saveClaimBtn = wrapper.findAll('button').find((b) => b.text().includes('Simpan Klaim Sementara'));
    await saveClaimBtn!.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('Bukti Penerimaan Sementara (BELUM TERKONFIRMASI)');
    expect(wrapper.text()).toContain('REC-CLAIM-509');
  });

  it('B-01 (DEC-P214R-04): ReceivablesView preserves MadrasahPaymentCenterPanel instance, selected school, printable receipt, and claim banner across @changed & reversal', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 30,
      name: 'Checker Approver',
      email: 'checker@test.org',
      organization: null,
      roles: ['APPROVER'],
      permissions: ['receivable.view', 'receivable.allocate', 'journal.approve', 'journal.reverse'],
    };

    let allocPosted = false;
    let allocReversed = false;

    vi.spyOn(apiClient, 'get').mockImplementation(async (url, cfg) => {
      if (url === API_ENDPOINTS.counterparties.index) {
        return {
          data: {
            data: [
              { id: 11, organization_id: 1, role: 'school', code: 'MI-01', name: 'MI Ma\'arif 01 Kroya', is_active: true },
              { id: 22, organization_id: 1, role: 'school', code: 'MTS-02', name: 'MTs Ma\'arif 02 Sidareja', is_active: true },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.bankAccounts) {
        return {
          data: {
            data: [
              { id: 1, bank_name: 'BRI', account_number: '304', account_name: 'BRI Giro 304', type: 'giro', is_active: true },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.receivables.index) {
        const cpId = (cfg as { params?: { counterparty_id?: number } } | undefined)?.params?.counterparty_id;
        if (cpId === 22) {
          return {
            data: {
              data: allocPosted && !allocReversed
                ? []
                : [
                    {
                      id: 2201,
                      counterparty_id: 22,
                      receivable_number: 'INV-MTS-02',
                      issue_date: '2026-07-02',
                      due_date: '2026-07-31',
                      original_amount: '1500000.00',
                      paid_amount: '0.00',
                      outstanding_amount: '1500000.00',
                      status: 'issued',
                    },
                  ],
            },
          };
        }
        return { data: { data: [] } };
      }
      if (url === API_ENDPOINTS.paymentReceipts.index) {
        const cpId = (cfg as { params?: { counterparty_id?: number } } | undefined)?.params?.counterparty_id;
        if (cpId === 22) {
          return {
            data: {
              data: [
                {
                  id: 2250,
                  receipt_number: 'REC-MTS-2250',
                  receipt_date: '2026-07-15',
                  amount: '1500000.00',
                  allocated_amount: allocPosted && !allocReversed ? '1500000.00' : '0.00',
                  unallocated_amount: allocPosted && !allocReversed ? '0.00' : '1500000.00',
                  payment_method: 'bank_transfer',
                  bank_transaction_id: 8801,
                  counterparty_id: 22,
                  status: allocPosted && !allocReversed ? 'allocated' : 'identified',
                  created_by: 10,
                },
              ],
              current_page: 1,
              last_page: 1,
              per_page: 50,
              total: 1,
            },
          };
        }
        return { data: { data: [], current_page: 1, last_page: 1, per_page: 50, total: 0 } };
      }
      if (url === API_ENDPOINTS.receivableAllocations.index) {
        return {
          data: {
            data: allocPosted
              ? [
                  {
                    id: 7701,
                    receivable_id: 2201,
                    payment_receipt_id: 2250,
                    amount: '1500000.00',
                    overpayment_amount: '0.00',
                    allocation_date: '2026-07-15',
                    status: allocReversed ? 'reversed' : 'allocated',
                    receivable: { id: 2201, receivable_number: 'INV-MTS-02' },
                    payment_receipt: { id: 2250, receipt_number: 'REC-MTS-2250' },
                  },
                ]
              : [],
            current_page: 1,
            last_page: 1,
            per_page: 20,
            total: allocPosted ? 1 : 0,
          },
        };
      }
      return { data: { data: [] } };
    });

    vi.spyOn(apiClient, 'post').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.receivableAllocations.multi) {
        allocPosted = true;
        return {
          data: {
            message: 'Alokasi multi-tagihan berhasil diposting secara atomik.',
            data: {
              payment_receipt: { id: 2250, receipt_number: 'REC-MTS-2250', receipt_date: '2026-07-15', amount: '1500000.00', unallocated_amount: '0.00', status: 'allocated' },
              allocations: [{ id: 7701, receivable_id: 2201, amount: '1500000.00', receivable: { id: 2201, receivable_number: 'INV-MTS-02', status: 'paid' } }],
              credit_balance: null,
              allocated_count: 1,
              total_allocated_amount: '1500000.00',
              parked_credit_amount: '0.00',
              remaining_unallocated_amount: '0.00',
              remaining_action: 'keep_unallocated',
              replayed: false,
            },
          },
        };
      }
      if (url === API_ENDPOINTS.receivableAllocations.reverse(7701)) {
        allocReversed = true;
        return { data: { message: 'Alokasi berhasil dibalik.', data: { id: 7701, status: 'reversed' } } };
      }
      if (url === API_ENDPOINTS.paymentReceipts.index) {
        return {
          data: {
            message: 'Klaim dicatat.',
            data: {
              id: 2299,
              receipt_number: 'REC-CLAIM-2299',
              receipt_date: '2026-07-16',
              amount: '750000.00',
              unallocated_amount: '750000.00',
              payment_method: 'bank_transfer',
              bank_transaction_id: null,
              status: 'requires_review',
            },
          },
        };
      }
      return { data: { message: 'OK' } };
    });

    const router = makeRouter();
    await router.push('/receivables');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    // Mount full ReceivablesView parent (where :key="pc-${refreshKey}" bug previously lived!)
    const viewWrapper = mount(ReceivablesView, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    // Select non-default school #22 (MTs Ma'arif 02 Sidareja)
    const schoolSelect = viewWrapper.findAll('select').find((s) => s.findAll('option').some((o) => o.text().includes('MTs Ma\'arif 02 Sidareja')));
    expect(schoolSelect).toBeDefined();
    await schoolSelect!.setValue('22');
    await flushPromises();
    expect(viewWrapper.text()).toContain('INV-MTS-02');

    // Submit multi-invoice allocation -> triggers @changed on ReceivablesView!
    const fillBtn = viewWrapper.findAll('button').find((b) => b.text().includes('Lunasi Sisa'));
    await fillBtn!.trigger('click');
    await flushPromises();
    const submitBtn = viewWrapper.findAll('button').find((b) => b.text().includes('Konfirmasi & Posting Alokasi'));
    await submitBtn!.trigger('click');
    await flushPromises();

    // B-01 Proof: Printable receipt banner MUST survive @changed AND active school MUST remain #22!
    expect(viewWrapper.text()).toContain('Bukti Pembayaran Terkonfirmasi — REC-MTS-2250');
    expect(viewWrapper.text()).toContain('Cetak Bukti');
    expect((schoolSelect!.element as HTMLSelectElement).value).toBe('22');
    // Server data ALSO refreshed: open invoice cleared & allocation appears in history
    expect(viewWrapper.text()).toContain('Riwayat Alokasi Terbaru Madrasah');

    // Reverse allocation -> MUST preserve active school #22 AND update status to Reversed + reopen invoice!
    const revBtn = viewWrapper.findAll('button').find((b) => b.text().includes('Reverse'));
    await revBtn!.trigger('click');
    await flushPromises();
    const textarea = viewWrapper.find('textarea');
    await textarea.setValue('Koreksi nominal pembayaran madrasah sesuai bukti');
    const confirmRevBtn = viewWrapper.findAll('button').find((b) => b.text().includes('Konfirmasi Reversal'));
    await confirmRevBtn!.trigger('click');
    await flushPromises();

    expect((schoolSelect!.element as HTMLSelectElement).value).toBe('22');
    expect(viewWrapper.text()).toContain('Reversed');
    expect(viewWrapper.text()).toContain('INV-MTS-02');
    expect(viewWrapper.text()).toContain('Bukti Pembayaran Terkonfirmasi — REC-MTS-2250');

    // Unverified transfer claim -> banner MUST survive @changed!
    const claimTabBtn = viewWrapper.findAll('button').find((b) => b.text().includes('Catat Klaim Transfer Sementara'));
    await claimTabBtn!.trigger('click');
    await flushPromises();
    const saveClaimBtn = viewWrapper.findAll('button').find((b) => b.text().includes('Simpan Klaim Sementara'));
    await saveClaimBtn!.trigger('click');
    await flushPromises();

    expect((schoolSelect!.element as HTMLSelectElement).value).toBe('22');
    expect(viewWrapper.text()).toContain('Bukti Penerimaan Sementara (BELUM TERKONFIRMASI) — REC-CLAIM-2299');
  });

  it('C-M1: MadrasahPaymentCenterPanel maintains stable Idempotency-Key across retry/double-click, rotates on draft change and new batch', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 30,
      name: 'Checker',
      email: 'checker@test.org',
      organization: null,
      roles: ['APPROVER'],
      permissions: ['receivable.view', 'receivable.allocate', 'journal.approve'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.counterparties.index) {
        return { data: { data: [{ id: 11, organization_id: 1, role: 'school', code: 'MI-01', name: 'MI Ma\'arif 01', is_active: true }] } };
      }
      if (url === API_ENDPOINTS.receivables.index) {
        return {
          data: {
            data: [
              {
                id: 301,
                counterparty_id: 11,
                receivable_number: 'INV-IDEM-01',
                issue_date: '2026-07-01',
                due_date: '2026-07-31',
                original_amount: '1000000.00',
                outstanding_amount: '1000000.00',
                status: 'issued',
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.paymentReceipts.index) {
        return {
          data: {
            data: [
              {
                id: 601,
                receipt_number: 'REC-IDEM-601',
                receipt_date: '2026-07-15',
                amount: '1000000.00',
                allocated_amount: '0.00',
                unallocated_amount: '1000000.00',
                payment_method: 'bank_transfer',
                bank_transaction_id: 901,
                counterparty_id: 11,
                status: 'identified',
                created_by: 10,
              },
            ],
            current_page: 1,
            last_page: 1,
            per_page: 50,
            total: 1,
          },
        };
      }
      return { data: { data: [] } };
    });

    const capturedKeys: string[] = [];
    let resolveInFlight: ((value: unknown) => void) | null = null;
    const postSpy = vi.spyOn(apiClient, 'post').mockImplementation((_url, _data, config) => {
      const key = (config as { headers?: Record<string, string> } | undefined)?.headers?.['Idempotency-Key'] ?? '';
      capturedKeys.push(key);
      if (capturedKeys.length === 1) {
        return Promise.reject({ isAxiosError: true, response: { status: 504, data: { message: 'Gateway Timeout' } } });
      }
      if (capturedKeys.length === 2) {
        return new Promise((_resolve, reject) => {
          resolveInFlight = (err: unknown) => reject(err);
        }) as ReturnType<typeof apiClient.post>;
      }
      return Promise.resolve({
        data: {
          message: 'Alokasi multi-tagihan berhasil diposting secara atomik.',
          data: {
            payment_receipt: { id: 601, receipt_number: 'REC-IDEM-601', receipt_date: '2026-07-15', amount: '1000000.00', unallocated_amount: '250000.00', status: 'partially_allocated' },
            allocations: [{ id: 1, receivable_id: 301, amount: '750000.00', receivable: { id: 301, receivable_number: 'INV-IDEM-01', status: 'partially_paid' } }],
            credit_balance: null,
            allocated_count: 1,
            total_allocated_amount: '750000.00',
            parked_credit_amount: '0.00',
            remaining_unallocated_amount: '250000.00',
            remaining_action: 'keep_unallocated',
            replayed: false,
          },
        },
      });
    });

    const router = makeRouter();
    await router.push('/receivables');
    await router.isReady();
    const [plugin, opts] = makeQueryPlugin();

    const wrapper = mount(MadrasahPaymentCenterPanel, {
      global: { plugins: [router, [plugin, opts]] },
    });
    await flushPromises();

    // Select invoice & fill 1M
    const fillBtn = wrapper.findAll('button').find((b) => b.text().includes('Lunasi Sisa'));
    await fillBtn!.trigger('click');
    await flushPromises();

    const submitBtn = wrapper.findAll('button').find((b) => b.text().includes('Konfirmasi & Posting Alokasi'));

    // 1. First click fails with network/gateway timeout (504)
    await submitBtn!.trigger('click');
    await flushPromises();
    expect(capturedKeys).toHaveLength(1);

    // 2. Retry same unchanged draft + rapid double-click while in-flight -> EXACT same key & only 1 new HTTP call!
    submitBtn!.trigger('click');
    submitBtn!.trigger('click');
    await flushPromises();
    expect(capturedKeys).toHaveLength(2);
    expect(capturedKeys[1]).toBe(capturedKeys[0]);

    // Reject in-flight call with 409 conflict so user edits draft payload
    resolveInFlight!({
      isAxiosError: true,
      response: { status: 409, data: { message: 'Konflik idempotency payload berbeda (409)' } },
    });
    await flushPromises();
    expect(wrapper.text()).toContain('Konflik idempotency payload berbeda (409)');

    // 3. Editing draft payload MUST rotate to a brand-new key (never reuse old key for modified payload!)
    const amountInput = wrapper.find('input[aria-label="Nominal alokasi INV-IDEM-01"]');
    await amountInput.setValue('750000.00');
    await flushPromises();

    await submitBtn!.trigger('click');
    await flushPromises();
    expect(capturedKeys).toHaveLength(3);
    expect(capturedKeys[2]).not.toBe(capturedKeys[0]);

    // 4. After success, starting a brand-new batch MUST also use a fresh key!
    const fillBtn2 = wrapper.findAll('button').find((b) => b.text().includes('Lunasi Sisa'));
    await fillBtn2!.trigger('click');
    const amountInput2 = wrapper.find('input[aria-label="Nominal alokasi INV-IDEM-01"]');
    await amountInput2.setValue('250000.00');
    await flushPromises();

    const submitBtn2 = wrapper.findAll('button').find((b) => b.text().includes('Konfirmasi & Posting Alokasi'));
    await submitBtn2!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledTimes(4);
    expect(capturedKeys[3]).not.toBe(capturedKeys[2]);
    expect(capturedKeys[3]).not.toBe(capturedKeys[0]);
  });

  it('F-M1: resolveInvoiceStatusBadge accurately handles overdue, issued, partially_paid overdue, paid, cancelled, and reversed', () => {
    const today = '2026-07-20';

    // Persisted backend status 'overdue' (even if due_date is in future or null)
    expect(resolveInvoiceStatusBadge({ status: 'overdue', due_date: '2026-07-31', outstanding_amount: '1000000.00' }, today)).toEqual({
      label: 'Jatuh Tempo',
      tone: 'bad',
      isOverdue: true,
    });

    // 'issued' belum jatuh tempo
    expect(resolveInvoiceStatusBadge({ status: 'issued', due_date: '2026-07-31', outstanding_amount: '1000000.00' }, today)).toEqual({
      label: 'Belum Lunas',
      tone: 'neutral',
      isOverdue: false,
    });

    // 'issued' melewati jatuh tempo
    expect(resolveInvoiceStatusBadge({ status: 'issued', due_date: '2026-07-10', outstanding_amount: '1000000.00' }, today)).toEqual({
      label: 'Jatuh Tempo',
      tone: 'bad',
      isOverdue: true,
    });

    // 'partially_paid' overdue
    expect(resolveInvoiceStatusBadge({ status: 'partially_paid', due_date: '2026-07-10', outstanding_amount: '500000.00' }, today)).toEqual({
      label: 'Dibayar Sebagian · Jatuh Tempo',
      tone: 'bad',
      isOverdue: true,
    });

    // 'partially_paid' belum jatuh tempo
    expect(resolveInvoiceStatusBadge({ status: 'partially_paid', due_date: '2026-07-31', outstanding_amount: '500000.00' }, today)).toEqual({
      label: 'Dibayar Sebagian',
      tone: 'warn',
      isOverdue: false,
    });

    // 'paid' (even if due_date was in past)
    expect(resolveInvoiceStatusBadge({ status: 'paid', due_date: '2026-07-01', outstanding_amount: '0.00' }, today)).toEqual({
      label: 'Lunas',
      tone: 'good',
      isOverdue: false,
    });

    // 'cancelled'
    expect(resolveInvoiceStatusBadge({ status: 'cancelled', due_date: '2026-07-01', outstanding_amount: '0.00' }, today)).toEqual({
      label: 'Dibatalkan',
      tone: 'bad',
      isOverdue: false,
    });

    // 'reversed'
    expect(resolveInvoiceStatusBadge({ status: 'reversed', due_date: '2026-07-01', outstanding_amount: '0.00' }, today)).toEqual({
      label: 'Dibalik (Reversed)',
      tone: 'neutral',
      isOverdue: false,
    });
  });
});
