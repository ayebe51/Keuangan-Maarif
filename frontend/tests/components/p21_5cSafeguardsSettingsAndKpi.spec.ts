import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import ReceivableInvoicesPanel from '@/components/receivables/ReceivableInvoicesPanel.vue';
import FundAllocationsPanel from '@/components/funds/FundAllocationsPanel.vue';
import FundOperationsPanel from '@/components/funds/FundOperationsPanel.vue';
import AllocationPoliciesPanel from '@/components/funds/AllocationPoliciesPanel.vue';
import FundMasterPanel from '@/components/funds/FundMasterPanel.vue';
import ReconciliationsView from '@/views/reconciliations/ReconciliationsView.vue';
import PayrollPwaAdminPanel from '@/components/payroll/PayrollPwaAdminPanel.vue';
import ProfileSettingsPanel from '@/components/settings/ProfileSettingsPanel.vue';
import SystemPreferencesPanel from '@/components/settings/SystemPreferencesPanel.vue';
import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { NAV_ITEMS } from '@/router/navigation';
import { CANONICAL_ROLE_OPTIONS } from '@/types/admin';
import { OFFICIAL_REPORTS_CATALOG } from '@/types/reports';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';

function makeRouter(initialPath = '/') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/login', component: { template: '<div />' } },
      { path: '/periods', component: { template: '<div />' } },
      { path: '/receivables', component: { template: '<div />' } },
      { path: '/funds', component: { template: '<div />' } },
      { path: '/reconciliations', component: { template: '<div />' } },
      { path: '/payroll', component: { template: '<div />' } },
      { path: '/settings', component: { template: '<div />' } },
    ],
  });
  router.push(initialPath);
  return router;
}

function makeQueryPlugin(): [typeof VueQueryPlugin, { queryClient: QueryClient }] {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return [VueQueryPlugin, { queryClient: client }];
}

function findDialogConfirmButton(wrapper: ReturnType<typeof mount>, labelMatch: string) {
  return wrapper
    .findAll('dialog button')
    .find((b) => b.text().includes(labelMatch));
}

function findDialogCancelButton(wrapper: ReturnType<typeof mount>) {
  return wrapper
    .findAll('dialog button')
    .find((b) => b.text().trim() === 'Batal');
}

function findDialogTextarea(wrapper: ReturnType<typeof mount>) {
  const dialogs = wrapper.findAll('dialog');
  const confirmDialog = dialogs.find((d) =>
    d.text().includes('Jumlah karakter terisi (setelah trim):')
  );
  return (confirmDialog ?? dialogs[dialogs.length - 1]).find('textarea');
}

describe('P21.5C Destructive Safeguards (6 Modules), Settings Status, Fund KPI Deduplication & 13-Report Copy', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  // =========================================================================
  // WORKSTREAM A — MODULE 1: ReceivableInvoicesPanel (cancel invoice & reject waiver)
  // =========================================================================
  it('Module 1 (ReceivableInvoicesPanel): enforces ConfirmDialog (>=10 trimmed chars), cancel, double-click guard, failure handling, and permission gate', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 10,
      name: 'Checker Admin',
      email: 'checker@maarif.test',
      organization: null,
      roles: ['SEKRETARIS'],
      permissions: ['receivable.view', 'receivable.create', 'receivable.approve_waiver', 'journal.approve'],
    };

    const invoiceRow = {
      id: 101,
      receivable_number: 'INV-2026-101',
      counterparty_id: 5,
      issue_date: '2026-03-01',
      due_date: '2026-03-31',
      original_amount: '500000.00',
      outstanding_amount: '500000.00',
      status: 'draft',
      created_by: 99,
      counterparty: { id: 5, name: 'MI Darwata 01' },
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.receivables.index) {
        return { data: { data: { data: [invoiceRow], current_page: 1, last_page: 1, total: 1, per_page: 20 } } };
      }
      if (url === API_ENDPOINTS.receivables.show(101)) {
        return { data: { data: invoiceRow } };
      }
      if (url === API_ENDPOINTS.receivables.waivers(101)) {
        return {
          data: {
            data: [
              {
                id: 55,
                waiver_number: 'WVR-2026-055',
                waiver_amount: '100000.00',
                waiver_reason: 'Keringanan siswa terdampak banjir',
                legal_basis_document: 'SK-01/2026',
                status: 'pending',
                proposed_by: 99,
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    let resolveFirstPost!: (val: unknown) => void;
    const postSpy = vi.spyOn(apiClient, 'post').mockImplementation(
      () =>
        new Promise((resolve) => {
          resolveFirstPost = resolve;
        }) as never
    );

    const router = makeRouter('/receivables');
    await router.isReady();
    const wrapper = mount(ReceivableInvoicesPanel, {
      global: { plugins: [router, makeQueryPlugin()] },
    });
    await flushPromises();

    // 1. Click "Batal" on invoice -> opens ConfirmDialog, zero API request yet
    const cancelRowBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Batal');
    expect(cancelRowBtn).toBeDefined();
    await cancelRowBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).not.toHaveBeenCalled();

    const confirmBtn = findDialogConfirmButton(wrapper, 'Ya, Batalkan Tagihan')!;
    const textarea = findDialogTextarea(wrapper);
    expect(confirmBtn.attributes('disabled')).toBeDefined();

    // 2. Whitespace-only & 1-9 trimmed chars remain disabled and send 0 requests
    await textarea.setValue('          ');
    expect(confirmBtn.attributes('disabled')).toBeDefined();
    await textarea.setValue('  123456789  ');
    expect(confirmBtn.attributes('disabled')).toBeDefined();
    await confirmBtn.trigger('click');
    expect(postSpy).not.toHaveBeenCalled();

    // 3. Cancel button closes dialog with 0 requests
    await findDialogCancelButton(wrapper)!.trigger('click');
    await flushPromises();
    expect(postSpy).not.toHaveBeenCalled();

    // 4. Re-open, enter EXACTLY 10 trimmed chars ("  1234567890  "), double-click Confirm -> only 1 request!
    await cancelRowBtn!.trigger('click');
    await flushPromises();
    await findDialogTextarea(wrapper).setValue('  1234567890  ');
    const confirmBtn2 = findDialogConfirmButton(wrapper, 'Ya, Batalkan Tagihan')!;
    expect(confirmBtn2.attributes('disabled')).toBeUndefined();

    await confirmBtn2.trigger('click');
    await confirmBtn2.trigger('click'); // Double-click while in-flight
    expect(postSpy).toHaveBeenCalledTimes(1);
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.receivables.cancel(101), { reason: '1234567890' });

    resolveFirstPost({ data: { message: 'Invoice berhasil dibatalkan.', data: { ...invoiceRow, status: 'cancelled' } } });
    await flushPromises();

    // 5. Waiver reject in Detail Drawer -> fails API -> error shown, status not faked
    postSpy.mockRejectedValueOnce(
      Object.assign(new Error('Periode fiskal sudah ditutup.'), {
        isAxiosError: true,
        response: { status: 422, data: { message: 'Periode fiskal sudah ditutup.' } },
      })
    );
    const detailBtn = wrapper.findAll('button').find((b) => b.text().includes('Detail'));
    await detailBtn!.trigger('click');
    await flushPromises();

    const rejectWaiverBtn = wrapper.findAll('button').find((b) => b.text().includes('Tolak Waiver'));
    expect(rejectWaiverBtn).toBeDefined();
    await rejectWaiverBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledTimes(1);

    await findDialogTextarea(wrapper).setValue('Dokumen SK belum ditandatangani ketua PCNU');
    const confirmWaiverBtn = findDialogConfirmButton(wrapper, 'Ya, Tolak Waiver')!;
    await confirmWaiverBtn.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.receivableWaivers.reject(55), {
      rejection_reason: 'Dokumen SK belum ditandatangani ketua PCNU',
    });
    expect(wrapper.text()).toContain('Periode fiskal sudah ditutup.');

    // 6. Unauthorized user (view-only) cannot see cancel button
    auth.user = {
      id: 99,
      name: 'Viewer',
      email: 'viewer@maarif.test',
      organization: null,
      roles: ['AUDITOR'],
      permissions: ['receivable.view'],
    };
    await flushPromises();
    expect(wrapper.findAll('tbody button').some((b) => b.text().trim() === 'Batal')).toBe(false);
  });

  // =========================================================================
  // WORKSTREAM A — MODULE 2: FundAllocationsPanel (reject & reverse)
  // =========================================================================
  it('Module 2 (FundAllocationsPanel): protects reject and reverse with ConfirmDialog (>=10 trimmed chars)', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 20,
      name: 'Checker Dana',
      email: 'checker@maarif.test',
      organization: null,
      roles: ['SEKRETARIS'],
      permissions: ['fund.view', 'fund.approve', 'fund.reverse'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.fundAllocations.index) {
        return {
          data: {
            data: [
              {
                id: 11,
                fund_id: 1,
                allocation_number: 'FAL-2026-011',
                allocation_date: '2026-03-10',
                source_type: 'cash_receipt',
                allocated_amount: '5000000.00',
                status: 'pending_approval',
                created_by: 99,
                fund: { id: 1, code: 'DANA-MODUL', name: 'Dana Modul' },
              },
              {
                id: 12,
                fund_id: 1,
                allocation_number: 'FAL-2026-012',
                allocation_date: '2026-03-11',
                source_type: 'cash_receipt',
                allocated_amount: '2500000.00',
                status: 'active',
                created_by: 99,
                fund: { id: 1, code: 'DANA-MODUL', name: 'Dana Modul' },
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Berhasil diproses.', data: {} },
    });

    const router = makeRouter('/funds');
    await router.isReady();
    const wrapper = mount(FundAllocationsPanel, {
      global: { plugins: [router, makeQueryPlugin()] },
    });
    await flushPromises();

    // Reject submitted allocation
    const rejectBtn = wrapper.findAll('button').find((b) => b.text().includes('Tolak'));
    await rejectBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).not.toHaveBeenCalled();

    const confirmReject = findDialogConfirmButton(wrapper, 'Ya, Tolak Alokasi')!;
    expect(confirmReject.attributes('disabled')).toBeDefined();
    await findDialogTextarea(wrapper).setValue('Nominal alokasi tidak sesuai bukti transfer');
    expect(confirmReject.attributes('disabled')).toBeUndefined();
    await confirmReject.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.fundAllocations.reject(11), {
      reason: 'Nominal alokasi tidak sesuai bukti transfer',
    });

    // Reverse approved allocation
    const reverseBtn = wrapper.findAll('button').find((b) => b.text().includes('Reverse'));
    await reverseBtn!.trigger('click');
    await flushPromises();
    await findDialogTextarea(wrapper).setValue('Pembalikan alokasi salah rekening program');
    await findDialogConfirmButton(wrapper, 'Ya, Reverse Alokasi')!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.fundAllocations.reverse(12), {
      reason: 'Pembalikan alokasi salah rekening program',
    });
  });

  // =========================================================================
  // WORKSTREAM A — MODULE 3: FundOperationsPanel (realization reject/reverse, commitment release, return reject/reverse)
  // =========================================================================
  it('Module 3 (FundOperationsPanel): protects realization reverse/reject, commitment release, and return reject/reverse with ConfirmDialog', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 30,
      name: 'Checker Ops',
      email: 'ops@maarif.test',
      organization: null,
      roles: ['SEKRETARIS'],
      permissions: ['fund.view', 'fund.allocate', 'fund.realize', 'fund.return', 'fund.approve', 'fund.reverse'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.fundRealizations.index) {
        return {
          data: {
            data: [
              {
                id: 21,
                realization_number: 'FRL-2026-021',
                realization_date: '2026-03-15',
                amount: '1200000.00',
                description: 'Pencairan honor tim',
                status: 'posted',
                created_by: 99,
              },
              {
                id: 22,
                realization_number: 'FRL-2026-022',
                realization_date: '2026-03-16',
                amount: '800000.00',
                description: 'Pencairan percetakan',
                status: 'pending_approval',
                created_by: 99,
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.fundCommitments.index) {
        return {
          data: {
            data: [
              {
                id: 31,
                commitment_number: 'FCM-2026-031',
                commitment_date: '2026-03-12',
                committed_amount: '900000.00',
                description: 'Komitmen cetak modul',
                status: 'active',
                created_by: 99,
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.fundReturns.index) {
        return {
          data: {
            data: [
              {
                id: 41,
                return_number: 'FRT-2026-041',
                return_date: '2026-03-18',
                amount: '250000.00',
                reason: 'Sisa LPJ kegiatan',
                status: 'posted',
                created_by: 99,
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Operasi dana diproses.', data: {} },
    });

    const router = makeRouter('/funds');
    await router.isReady();
    const wrapper = mount(FundOperationsPanel, {
      global: { plugins: [router, makeQueryPlugin()] },
    });
    await flushPromises();

    // 1. Reverse approved realization
    const revRealBtn = wrapper.findAll('button').find((b) => b.text().includes('Reverse'));
    await revRealBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).not.toHaveBeenCalled();
    await findDialogTextarea(wrapper).setValue('Realisasi dicatat ganda pada periode Maret');
    await findDialogConfirmButton(wrapper, 'Ya, Konfirmasi Reversal')!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.fundRealizations.reverse(21), {
      reason: 'Realisasi dicatat ganda pada periode Maret',
    });

    // 2. Reject submitted realization
    const rejRealBtn = wrapper.findAll('button').find((b) => b.text().includes('Tolak'));
    await rejRealBtn!.trigger('click');
    await flushPromises();
    await findDialogTextarea(wrapper).setValue('Lampiran kuitansi percetakan belum lengkap');
    await findDialogConfirmButton(wrapper, 'Ya, Tolak Pengajuan')!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.fundRealizations.reject(22), {
      reason: 'Lampiran kuitansi percetakan belum lengkap',
    });

    // 3. Switch to Commitments tab -> Release commitment sends { reason }!
    const commTab = wrapper.findAll('button').find((b) => b.text().includes('Komitmen'));
    await commTab!.trigger('click');
    await flushPromises();
    const releaseBtn = wrapper.findAll('button').find((b) => b.text().includes('Lepaskan'));
    await releaseBtn!.trigger('click');
    await flushPromises();
    await findDialogTextarea(wrapper).setValue('Kegiatan dibatalkan sesuai surat keputusan');
    await findDialogConfirmButton(wrapper, 'Ya, Lepaskan Komitmen')!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.fundCommitments.release(31), {
      reason: 'Kegiatan dibatalkan sesuai surat keputusan',
    });

    // 4. Switch to Returns tab -> Reverse return
    const retTab = wrapper.findAll('button').find((b) => b.text().includes('Pengembalian'));
    await retTab!.trigger('click');
    await flushPromises();
    const revRetBtn = wrapper.findAll('button').find((b) => b.text().includes('Reverse'));
    await revRetBtn!.trigger('click');
    await flushPromises();
    await findDialogTextarea(wrapper).setValue('Salah rekening tujuan pengembalian sisa LPJ');
    await findDialogConfirmButton(wrapper, 'Ya, Konfirmasi Reversal')!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.fundReturns.reverse(41), {
      reason: 'Salah rekening tujuan pengembalian sisa LPJ',
    });
  });

  // =========================================================================
  // WORKSTREAM A — MODULE 4: AllocationPoliciesPanel (reject policy)
  // =========================================================================
  it('Module 4 (AllocationPoliciesPanel): protects policy rejection with ConfirmDialog (>=10 trimmed chars)', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 40,
      name: 'Checker Policy',
      email: 'policy@maarif.test',
      organization: null,
      roles: ['SEKRETARIS'],
      permissions: ['fund.view', 'fund.approve'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.allocationPolicies.index) {
        return {
          data: {
            data: [
              {
                id: 88,
                policy_code: 'MODUL-MTS-2627',
                name: 'Tarif Modul MTs Sem 1',
                academic_year: '2026/2027',
                effective_from: '2026-07-01',
                effective_to: null,
                source_type: 'MODUL_MTS',
                allocation_model: 'per_unit_tariff',
                calculation_basis: 'UNIT_QUANTITY',
                requires_full_settlement: true,
                allow_supplier_advance: true,
                status: 'pending_approval',
                created_by: 99,
                rules: [],
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Kebijakan ditolak.', data: {} },
    });

    const router = makeRouter('/funds');
    await router.isReady();
    const wrapper = mount(AllocationPoliciesPanel, {
      global: { plugins: [router, makeQueryPlugin()] },
    });
    await flushPromises();

    const rejectBtn = wrapper.findAll('button').find((b) => b.text().includes('Tolak'));
    await rejectBtn!.trigger('click');
    await flushPromises();
    expect(postSpy).not.toHaveBeenCalled();

    const confirmBtn = findDialogConfirmButton(wrapper, 'Ya, Tolak Kebijakan')!;
    expect(confirmBtn.attributes('disabled')).toBeDefined();
    await findDialogTextarea(wrapper).setValue('Persentase bagian FK2MI perlu revisi pengurus');
    expect(confirmBtn.attributes('disabled')).toBeUndefined();
    await confirmBtn.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.allocationPolicies.reject(88), {
      reason: 'Persentase bagian FK2MI perlu revisi pengurus',
    });
  });

  // =========================================================================
  // WORKSTREAM A — MODULE 5: ReconciliationsView (reopen, rejectException, unmatch)
  // =========================================================================
  it('Module 5 (ReconciliationsView): protects reopen, rejectException, and unmatch with ConfirmDialog (>=10 trimmed chars)', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 50,
      name: 'Checker Recon',
      email: 'recon@maarif.test',
      organization: null,
      roles: ['SEKRETARIS'],
      permissions: ['reconciliation.view', 'reconciliation.execute', 'reconciliation.approve_exception'],
    };

    const sessionRecord = {
      id: 9,
      bank_account_id: 1,
      fiscal_period_id: 3,
      reconciliation_date: '2026-03-31',
      period_start: '2026-03-01',
      period_end: '2026-03-31',
      statement_ending_balance: '10000000.00',
      book_ending_balance: '10000000.00',
      variance_amount: '0.00',
      status: 'completed',
      created_by: 99,
      bank_account: { account_name: 'BRI Giro 308', account_number: '0106-308' },
      items: [
        {
          id: 301,
          item_type: 'BANK_FEE',
          match_status: 'pending_approval',
          statement_amount: '25000.00',
          book_amount: '0.00',
          reason: 'Biaya admin',
          created_by: 99,
        },
        {
          id: 302,
          item_type: 'EXACT_MATCH',
          match_status: 'matched',
          statement_amount: '500000.00',
          book_amount: '500000.00',
          evidence: 'Auto match',
          created_by: 99,
        },
      ],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.reconciliations.index) {
        return { data: { data: [sessionRecord], current_page: 1, last_page: 1, total: 1, per_page: 25 } };
      }
      if (url === API_ENDPOINTS.reconciliations.show(9)) {
        return { data: { data: sessionRecord } };
      }
      if (url === API_ENDPOINTS.reconciliations.unmatched(9)) {
        return { data: { data: { unmatched_bank_transactions: [], unmatched_journal_lines: [] } } };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({ data: { message: 'Berhasil.', data: sessionRecord } });
    const deleteSpy = vi.spyOn(apiClient, 'delete').mockResolvedValue({ data: { message: 'Unmatched.' } });

    const router = makeRouter('/reconciliations');
    await router.isReady();
    const wrapper = mount(ReconciliationsView, {
      global: { plugins: [router, makeQueryPlugin()] },
    });
    await flushPromises();

    await wrapper.findAll('button').find((b) => b.text().includes('Buka Workbench'))!.trigger('click');
    await flushPromises();

    // 1. Reopen completed session
    await wrapper.findAll('button').find((b) => b.text().includes('Reopen'))!.trigger('click');
    await flushPromises();
    expect(postSpy).not.toHaveBeenCalled();
    await findDialogTextarea(wrapper).setValue('Ditemukan koreksi rekening koran akhir Maret');
    await findDialogConfirmButton(wrapper, 'Ya, Reopen Sesi')!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.reconciliations.reopen(9), {
      reason: 'Ditemukan koreksi rekening koran akhir Maret',
    });

    // 2. Reject exception
    await wrapper.findAll('button').find((b) => b.text().includes('Tolak'))!.trigger('click');
    await flushPromises();
    await findDialogTextarea(wrapper).setValue('Bukti nota biaya bank tidak sesuai nominal');
    await findDialogConfirmButton(wrapper, 'Ya, Tolak Exception')!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.reconciliations.rejectException(9, 301), {
      reason: 'Bukti nota biaya bank tidak sesuai nominal',
    });

    // 3. Unmatch item
    await wrapper.findAll('button').find((b) => b.text().includes('Unmatch'))!.trigger('click');
    await flushPromises();
    expect(deleteSpy).not.toHaveBeenCalled();
    await findDialogTextarea(wrapper).setValue('Salah pasangan mutasi bank dengan jurnal kas');
    await findDialogConfirmButton(wrapper, 'Ya, Lepas Pasangan')!.trigger('click');
    await flushPromises();
    expect(deleteSpy).toHaveBeenCalledWith(API_ENDPOINTS.reconciliations.unmatchItem(9, 302), {
      params: { reason: 'Salah pasangan mutasi bank dengan jurnal kas' },
    });
  });

  // =========================================================================
  // WORKSTREAM A — MODULE 6: PayrollPwaAdminPanel (deactivate location, revoke badge, revoke device — ZERO window.prompt)
  // =========================================================================
  it('Module 6 (PayrollPwaAdminPanel): protects deactivate location, revoke QR badge, and revoke PWA device via ConfirmDialog with ZERO window.prompt', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 60,
      name: 'Admin PWA',
      email: 'pwa@maarif.test',
      organization: null,
      roles: ['STAFF_KEUANGAN'],
      permissions: ['payroll.view', 'payroll.manage_devices', 'payroll.approve'],
    };

    const promptSpy = vi.spyOn(window, 'prompt').mockImplementation(() => {
      throw new Error('window.prompt must NEVER be called');
    });

    vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
      if (url === API_ENDPOINTS.payroll.locations.index) {
        return {
          data: {
            data: [
              {
                id: 7,
                code: 'LOC-PCNU',
                name: 'Kantor PCNU Cilacap',
                latitude: '-7.7279890',
                longitude: '109.0059130',
                radius_meters: 100,
                max_gps_accuracy_meters: 150,
                require_strict_geofence: true,
                is_default: true,
                status: 'active',
                created_by: 99,
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.payroll.badges.index) {
        return {
          data: {
            data: [
              {
                id: 14,
                badge_uid: 'QR-STF-014',
                badge_version: 1,
                status: 'active',
                staff_profile: { full_name: 'Ahmad Fauzi' },
              },
            ],
          },
        };
      }
      if (url === API_ENDPOINTS.payroll.devices.index) {
        return {
          data: {
            data: [
              {
                id: 28,
                device_code: 'HP-STF-028',
                device_name: 'Redmi Note 13',
                status: 'active',
                bound_staff_profile: { full_name: 'Ahmad Fauzi' },
                location: { name: 'Kantor PCNU Cilacap' },
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Berhasil diproses.', data: {} },
    });

    const router = makeRouter('/payroll');
    await router.isReady();
    const wrapper = mount(PayrollPwaAdminPanel, {
      global: { plugins: [router, makeQueryPlugin()] },
    });
    await flushPromises();

    // 1. Deactivate Location -> ConfirmDialog (min 10 chars) + sends { reason }
    await wrapper.findAll('button').find((b) => b.text().trim() === 'Nonaktifkan')!.trigger('click');
    await flushPromises();
    expect(postSpy).not.toHaveBeenCalled();
    await findDialogTextarea(wrapper).setValue('Kantor pindah ke gedung baru Jl. Soekarno');
    await findDialogConfirmButton(wrapper, 'Ya, Nonaktifkan Lokasi')!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.payroll.locations.deactivate(7), {
      reason: 'Kantor pindah ke gedung baru Jl. Soekarno',
    });

    // 2. Revoke QR Badge -> ConfirmDialog (ZERO window.prompt)
    await wrapper.findAll('button').find((b) => b.text().trim() === 'Cabut')!.trigger('click');
    await flushPromises();
    expect(promptSpy).not.toHaveBeenCalled();
    await findDialogTextarea(wrapper).setValue('Kartu QR rusak dan akan dicetak ulang');
    await findDialogConfirmButton(wrapper, 'Ya, Cabut Kartu QR')!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.payroll.badges.revoke(14), {
      reason: 'Kartu QR rusak dan akan dicetak ulang',
      is_lost: false,
    });

    // 3. Revoke PWA Device Token -> ConfirmDialog (ZERO window.prompt)
    await wrapper.findAll('button').find((b) => b.text().includes('Cabut Token'))!.trigger('click');
    await flushPromises();
    expect(promptSpy).not.toHaveBeenCalled();
    await findDialogTextarea(wrapper).setValue('Perangkat HP lama hilang saat dinas luar');
    await findDialogConfirmButton(wrapper, 'Ya, Cabut Token Perangkat')!.trigger('click');
    await flushPromises();
    expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.payroll.devices.revoke(28), {
      reason: 'Perangkat HP lama hilang saat dinas luar',
    });
  });

  // =========================================================================
  // WORKSTREAM B — SETTINGS STATUS CASING ('open' canonical vs 'OPEN')
  // =========================================================================
  it('Workstream B (Settings Status Casing): recognizes canonical backend status "open" as good and maps soft_close/closed/locked/null accurately', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 2,
      name: 'Sekretaris PCNU',
      email: 'sekretaris@maarif.test',
      organization: { id: 1, code: 'PCNU', name: 'LP Maarif NU Cilacap' },
      roles: ['SEKRETARIS'],
      permissions: ['report.view', 'period.manage'],
    };

    const tenant = useTenantStore();
    tenant.activePeriod = {
      id: 1,
      organization_id: 1,
      code: '2026-03',
      name: 'Maret 2026',
      start_date: '2026-03-01',
      end_date: '2026-03-31',
      status: 'open',
    };

    const router = makeRouter('/settings');
    await router.isReady();

    const profileWrapper = mount(ProfileSettingsPanel, { global: { plugins: [router] } });
    const prefWrapper = mount(SystemPreferencesPanel, { global: { plugins: [router] } });

    // Canonical 'open' -> green 'good' dot (bg-[var(--live)]) + 'OPEN' label
    expect(profileWrapper.text()).toContain('OPEN');
    expect(profileWrapper.html()).toContain('bg-[var(--live)]');
    expect(prefWrapper.text()).toContain('OPEN');
    expect(prefWrapper.html()).toContain('bg-[var(--live)]');
    expect(prefWrapper.find('a[href="/periods"]').exists()).toBe(true);

    // 'soft_close' -> warn tone + 'SOFT CLOSE'
    tenant.activePeriod = { ...tenant.activePeriod, status: 'soft_close' };
    await flushPromises();
    expect(profileWrapper.text()).toContain('SOFT CLOSE');
    expect(prefWrapper.text()).toContain('SOFT CLOSE');
    expect(prefWrapper.html()).toContain('bg-[var(--warn-soft)]');

    // 'closed' -> bad tone + 'CLOSED'
    tenant.activePeriod = { ...tenant.activePeriod, status: 'closed' };
    await flushPromises();
    expect(profileWrapper.text()).toContain('CLOSED');
    expect(prefWrapper.text()).toContain('CLOSED');
    expect(prefWrapper.html()).toContain('bg-[var(--bad-soft)]');

    // 'null' -> neutral tone + 'BELUM AKTIF' (NOT falsely 'OPEN')
    tenant.activePeriod = null;
    await flushPromises();
    expect(profileWrapper.text()).toContain('BELUM AKTIF');
    expect(prefWrapper.text()).toContain('BELUM AKTIF');
  });

  // =========================================================================
  // WORKSTREAM C — FUND MASTER KPI DEDUPLICATION
  // =========================================================================
  it('Workstream C (FundMasterPanel KPI Deduplication): renders the 3 canonical KPI cards exactly ONCE without duplicating them in Daftar Master Dana', async () => {
    const auth = useAuthStore();
    auth.user = {
      id: 40,
      name: 'Fund Admin',
      email: 'fadmin@test.org',
      organization: null,
      roles: ['SEKRETARIS'],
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
                allocated: '10000000.00',
                committed: '2000000.00',
                disbursed: '3000000.00',
                returned: '500000.00',
                available_amount: '5500000.00',
              },
            ],
          },
        };
      }
      if (url === '/reports/fund-gl-reconciliation') {
        return { data: { is_reconciled: true } };
      }
      return { data: { data: [] } };
    });

    const router = makeRouter('/funds');
    await router.isReady();
    const wrapper = mount(FundMasterPanel, {
      global: { plugins: [router, makeQueryPlugin()] },
    });
    await flushPromises();

    const text = wrapper.text();
    expect((text.match(/Total Dana Dialokasikan/g) ?? []).length).toBe(1);
    expect((text.match(/Total Dicairkan \(Realisasi\)/g) ?? []).length).toBe(1);
    expect((text.match(/Saldo Tersedia \(Zero Deficit\)/g) ?? []).length).toBe(1);
    expect(wrapper.findAll('[data-animate="tile"]')).toHaveLength(3);
    expect(text).toContain('Rp 10.000.000,00');
    expect(text).toContain('Rp 3.000.000,00');
    expect(text).toContain('Rp 5.500.000,00');
    expect(text).not.toContain('undefined');
    expect(text).not.toContain('[object Object]');
  });

  // =========================================================================
  // WORKSTREAM D — REPORT CATALOG COPY (12 -> 13 LAPORAN RESMI)
  // =========================================================================
  it('Workstream D (OBS-P215B-01 Copy): updates Command Palette and role descriptions to 13 official reports without modifying catalog', () => {
    const reportsNav = NAV_ITEMS.find((item) => item.id === 'reports');
    expect(reportsNav).toBeDefined();
    expect(reportsNav!.subtitle).toContain('13 laporan resmi');
    expect(reportsNav!.subtitle).not.toContain('12 laporan');

    const ketuaRole = CANONICAL_ROLE_OPTIONS.find((r) => r.name === 'KETUA');
    const viewerRole = CANONICAL_ROLE_OPTIONS.find((r) => r.name === 'REPORT_VIEWER');
    expect(ketuaRole?.description).toContain('13 Laporan');
    expect(viewerRole?.description).toContain('13 laporan resmi');

    for (const role of CANONICAL_ROLE_OPTIONS) {
      expect(role.description).not.toMatch(/12\s+laporan/i);
    }

    // Catalog integrity preserved (exact 13 reports, no tuition-matrix)
    expect(OFFICIAL_REPORTS_CATALOG).toHaveLength(13);
    expect(OFFICIAL_REPORTS_CATALOG.some((r) => (r.type as string) === 'tuition-matrix')).toBe(false);
  });
});
