import { flushPromises, mount } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import FundAllocationsPanel from '@/components/funds/FundAllocationsPanel.vue';
import FundOperationsPanel from '@/components/funds/FundOperationsPanel.vue';
import ReconciliationsView from '@/views/reconciliations/ReconciliationsView.vue';
import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';

function makeRouter(initialPath = '/funds') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/funds', component: { template: '<div />' } },
      { path: '/reconciliations', component: { template: '<div />' } },
    ],
  });
  router.push(initialPath);
  return router;
}

function makeQueryPlugin(): [typeof VueQueryPlugin, { queryClient: QueryClient }] {
  return [
    VueQueryPlugin,
    { queryClient: new QueryClient({ defaultOptions: { queries: { retry: false } } }) },
  ];
}

function findDialogConfirmButton(wrapper: ReturnType<typeof mount>, label: string) {
  return wrapper.findAll('dialog button').find((b) => b.text().includes(label));
}

function findDialogTextarea(wrapper: ReturnType<typeof mount>) {
  const dialogs = wrapper.findAll('dialog');
  const confirmDialog = dialogs.find((d) =>
    d.text().includes('Jumlah karakter terisi (setelah trim):')
  );
  return (confirmDialog ?? dialogs[dialogs.length - 1]).find('textarea');
}

describe('P21.5C-R — Canonical Backend Status Contract Remediation', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    const tenant = useTenantStore();
    tenant.fiscalPeriods = [
      {
        id: 1,
        organization_id: 1,
        name: 'Maret 2026',
        code: '2026-03',
        start_date: '2026-03-01',
        end_date: '2026-03-31',
        status: 'open',
      },
    ];
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  // =========================================================================
  // 10.1 FundAllocationsPanel — FundAllocationStatus (pending_approval / active)
  // =========================================================================
  describe('Workstream A — FundAllocationsPanel (F-P215D-01)', () => {
    it('renders approve/reject strictly on pending_approval, reverse strictly on active, and hides actions on terminal/legacy/unknown/null statuses', async () => {
      const auth = useAuthStore();
      auth.user = {
        id: 20,
        name: 'Checker Dana',
        email: 'checker@maarif.test',
        organization: null,
        roles: ['SEKRETARIS'],
        permissions: ['fund.view', 'fund.allocate', 'fund.approve', 'fund.reverse'],
      };

      const rows = [
        {
          id: 101,
          fund_id: 1,
          allocation_number: 'FAL-PENDING-101',
          allocation_date: '2026-03-10',
          source_type: 'cash_receipt',
          allocated_amount: '2000000.00',
          status: 'pending_approval',
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
        {
          id: 102,
          fund_id: 1,
          allocation_number: 'FAL-ACTIVE-102',
          allocation_date: '2026-03-11',
          source_type: 'cash_receipt',
          allocated_amount: '3000000.00',
          status: 'active',
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
        {
          id: 103,
          fund_id: 1,
          allocation_number: 'FAL-REJECTED-103',
          allocation_date: '2026-03-12',
          source_type: 'cash_receipt',
          allocated_amount: '1000000.00',
          status: 'rejected',
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
        {
          id: 104,
          fund_id: 1,
          allocation_number: 'FAL-REVERSED-104',
          allocation_date: '2026-03-12',
          source_type: 'cash_receipt',
          allocated_amount: '1000000.00',
          status: 'reversed',
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
        {
          id: 105,
          fund_id: 1,
          allocation_number: 'FAL-LEGACY-SUBMITTED-105',
          allocation_date: '2026-03-12',
          source_type: 'cash_receipt',
          allocated_amount: '1000000.00',
          status: 'submitted',
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
        {
          id: 106,
          fund_id: 1,
          allocation_number: 'FAL-LEGACY-APPROVED-106',
          allocation_date: '2026-03-12',
          source_type: 'cash_receipt',
          allocated_amount: '1000000.00',
          status: 'approved',
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
        {
          id: 107,
          fund_id: 1,
          allocation_number: 'FAL-UNKNOWN-107',
          allocation_date: '2026-03-12',
          source_type: 'cash_receipt',
          allocated_amount: '1000000.00',
          status: 'unexpected_state',
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
        {
          id: 108,
          fund_id: 1,
          allocation_number: 'FAL-NULL-108',
          allocation_date: '2026-03-12',
          source_type: 'cash_receipt',
          allocated_amount: '1000000.00',
          status: null,
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
        {
          id: 109,
          fund_id: 1,
          allocation_number: 'FAL-DRAFT-109',
          allocation_date: '2026-03-12',
          source_type: 'cash_receipt',
          allocated_amount: '500000.00',
          status: 'draft',
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
      ];

      vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
        if (url === API_ENDPOINTS.fundAllocations.index) return { data: { data: rows } };
        return { data: { data: [] } };
      });

      const router = makeRouter('/funds');
      await router.isReady();
      const wrapper = mount(FundAllocationsPanel, {
        global: { plugins: [router, makeQueryPlugin()] },
      });
      await flushPromises();

      const trs = wrapper.findAll('tbody tr');
      const rowByCode = (code: string) => trs.find((tr) => tr.text().includes(code))!;

      // pending_approval -> Setujui + Tolak only
      expect(rowByCode('FAL-PENDING-101').text()).toContain('Setujui');
      expect(rowByCode('FAL-PENDING-101').text()).toContain('Tolak');
      expect(rowByCode('FAL-PENDING-101').text()).not.toContain('Reverse');

      // active -> Reverse only
      expect(rowByCode('FAL-ACTIVE-102').text()).toContain('Reverse');
      expect(rowByCode('FAL-ACTIVE-102').text()).not.toContain('Setujui');
      expect(rowByCode('FAL-ACTIVE-102').text()).not.toContain('Tolak');

      // terminal, legacy non-canonical, unknown, and null -> ZERO action buttons
      for (const code of [
        'FAL-REJECTED-103',
        'FAL-REVERSED-104',
        'FAL-LEGACY-SUBMITTED-105',
        'FAL-LEGACY-APPROVED-106',
        'FAL-UNKNOWN-107',
        'FAL-NULL-108',
      ]) {
        expect(rowByCode(code).findAll('button')).toHaveLength(0);
      }

      // draft -> Ajukan only (handler-only cancel MUST NOT gain a UI button)
      const draftButtons = rowByCode('FAL-DRAFT-109').findAll('button').map((b) => b.text().trim());
      expect(draftButtons).toEqual(['Ajukan']);
    });

    it('enforces permissions, ConfirmDialog (>=10 trimmed chars), double-click guard, API error retention, and stale-target reset', async () => {
      const auth = useAuthStore();
      auth.user = {
        id: 21,
        name: 'Viewer Only',
        email: 'viewer@maarif.test',
        organization: null,
        roles: ['REPORT_VIEWER'],
        permissions: ['fund.view'],
      };

      const rows = [
        {
          id: 201,
          fund_id: 1,
          allocation_number: 'FAL-201',
          allocation_date: '2026-03-10',
          source_type: 'cash_receipt',
          allocated_amount: '2000000.00',
          status: 'pending_approval',
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
        {
          id: 202,
          fund_id: 1,
          allocation_number: 'FAL-202',
          allocation_date: '2026-03-11',
          source_type: 'cash_receipt',
          allocated_amount: '3000000.00',
          status: 'active',
          created_by: 99,
          fund: { id: 1, code: 'DANA-1', name: 'Dana Abadi' },
        },
      ];

      vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
        if (url === API_ENDPOINTS.fundAllocations.index) return { data: { data: rows } };
        return { data: { data: [] } };
      });

      const router = makeRouter('/funds');
      await router.isReady();
      const wrapper = mount(FundAllocationsPanel, {
        global: { plugins: [router, makeQueryPlugin()] },
      });
      await flushPromises();

      // Without fund.approve / fund.reverse -> zero row buttons
      expect(wrapper.findAll('tbody button')).toHaveLength(0);

      // Grant permissions
      auth.user = {
        ...auth.user,
        roles: ['SEKRETARIS'],
        permissions: ['fund.view', 'fund.approve', 'fund.reverse'],
      };
      await flushPromises();

      // 1. Stale target reset on cancel: open Tolak (#201), type text, cancel -> open Reverse (#202)
      const rejectBtn = wrapper.findAll('tbody button').find((b) => b.text().includes('Tolak'))!;
      await rejectBtn.trigger('click');
      await flushPromises();

      const confirmReject = findDialogConfirmButton(wrapper, 'Ya, Tolak Alokasi')!;
      await findDialogTextarea(wrapper).setValue('   123456789   '); // 9 trimmed chars -> still disabled
      expect(confirmReject.attributes('disabled')).toBeDefined();

      const cancelBtn = wrapper.findAll('dialog button').find((b) => b.text().includes('Batal'))!;
      await cancelBtn.trigger('click');
      await flushPromises();

      // 2. Open Reverse (#202) -> textarea MUST be reset empty (no stale text/target)
      const reverseBtn = wrapper.findAll('tbody button').find((b) => b.text().includes('Reverse'))!;
      await reverseBtn.trigger('click');
      await flushPromises();
      expect((findDialogTextarea(wrapper).element as HTMLTextAreaElement).value).toBe('');

      // 3. API failure keeps dialog open and shows alert
      let resolvePost!: (val: unknown) => void;
      const postSpy = vi
        .spyOn(apiClient, 'post')
        .mockRejectedValueOnce(new Error('Periode sudah ditutup.'))
        .mockImplementationOnce(() => new Promise((r) => { resolvePost = r; }));

      await findDialogTextarea(wrapper).setValue('   Reversal alokasi uji error API   ');
      const confirmRev = findDialogConfirmButton(wrapper, 'Ya, Reverse Alokasi')!;
      expect(confirmRev.attributes('disabled')).toBeUndefined();
      await confirmRev.trigger('click');
      await flushPromises();

      expect(wrapper.find('dialog [role="alert"]').text()).toContain('Periode sudah ditutup.');
      expect(postSpy).toHaveBeenCalledTimes(1);
      expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.fundAllocations.reverse(202), {
        reason: 'Reversal alokasi uji error API',
      });

      // 4. Double-click while loading triggers only 1 additional request
      await confirmRev.trigger('click');
      await confirmRev.trigger('click');
      expect(postSpy).toHaveBeenCalledTimes(2);
      resolvePost({ data: { message: 'Reversal berhasil.', data: {} } });
      await flushPromises();
    });
  });

  // =========================================================================
  // 10.2 FundOperationsPanel — FundRealizationStatus & FundReturnStatus (pending_approval / posted)
  // =========================================================================
  describe('Workstream B — FundOperationsPanel (F-P215D-02)', () => {
    it('renders realization & return actions strictly on pending_approval/posted, keeps commitment release intact, and blocks terminal/legacy/unknown/null statuses', async () => {
      const auth = useAuthStore();
      auth.user = {
        id: 30,
        name: 'Checker Ops',
        email: 'ops@maarif.test',
        organization: null,
        roles: ['SEKRETARIS'],
        permissions: ['fund.view', 'fund.allocate', 'fund.realize', 'fund.return', 'fund.approve', 'fund.reverse'],
      };

      const realizations = [
        { id: 201, realization_number: 'FRL-PEND-201', realization_date: '2026-03-10', amount: '500000.00', description: 'Pending', status: 'pending_approval', created_by: 99 },
        { id: 202, realization_number: 'FRL-POST-202', realization_date: '2026-03-11', amount: '750000.00', description: 'Posted', status: 'posted', created_by: 99 },
        { id: 203, realization_number: 'FRL-REJ-203', realization_date: '2026-03-12', amount: '300000.00', description: 'Rejected', status: 'rejected', created_by: 99 },
        { id: 204, realization_number: 'FRL-REV-204', realization_date: '2026-03-12', amount: '300000.00', description: 'Reversed', status: 'reversed', created_by: 99 },
        { id: 205, realization_number: 'FRL-LEG-SUB-205', realization_date: '2026-03-12', amount: '300000.00', description: 'Legacy Sub', status: 'submitted', created_by: 99 },
        { id: 206, realization_number: 'FRL-LEG-APP-206', realization_date: '2026-03-12', amount: '300000.00', description: 'Legacy App', status: 'approved', created_by: 99 },
        { id: 207, realization_number: 'FRL-UNK-207', realization_date: '2026-03-12', amount: '300000.00', description: 'Unknown', status: 'bogus', created_by: 99 },
        { id: 208, realization_number: 'FRL-NULL-208', realization_date: '2026-03-12', amount: '300000.00', description: 'Null', status: null, created_by: 99 },
      ];

      const commitments = [
        { id: 301, commitment_number: 'FCM-ACT-301', commitment_date: '2026-03-10', committed_amount: '900000.00', description: 'Active', status: 'active', created_by: 99 },
        { id: 302, commitment_number: 'FCM-DRF-302', commitment_date: '2026-03-10', committed_amount: '400000.00', description: 'Draft', status: 'draft', created_by: 99 },
        { id: 303, commitment_number: 'FCM-REL-303', commitment_date: '2026-03-10', committed_amount: '400000.00', description: 'Released', status: 'released', created_by: 99 },
      ];

      const returns = [
        { id: 401, return_number: 'FRT-PEND-401', return_date: '2026-03-15', amount: '100000.00', reason: 'Pending LPJ', status: 'pending_approval', created_by: 99 },
        { id: 402, return_number: 'FRT-POST-402', return_date: '2026-03-16', amount: '150000.00', reason: 'Posted LPJ', status: 'posted', created_by: 99 },
        { id: 403, return_number: 'FRT-REJ-403', return_date: '2026-03-17', amount: '50000.00', reason: 'Rejected', status: 'rejected', created_by: 99 },
        { id: 404, return_number: 'FRT-REV-404', return_date: '2026-03-17', amount: '50000.00', reason: 'Reversed', status: 'reversed', created_by: 99 },
        { id: 405, return_number: 'FRT-LEG-SUB-405', return_date: '2026-03-17', amount: '50000.00', reason: 'Legacy Sub', status: 'submitted', created_by: 99 },
        { id: 406, return_number: 'FRT-LEG-APP-406', return_date: '2026-03-17', amount: '50000.00', reason: 'Legacy App', status: 'approved', created_by: 99 },
        { id: 407, return_number: 'FRT-NULL-407', return_date: '2026-03-17', amount: '50000.00', reason: 'Null', status: null, created_by: 99 },
      ];

      const allocations = [
        { id: 10, fund_id: 1, allocation_number: 'FAL-ACTIVE-10', allocation_date: '2026-03-01', source_type: 'cash_receipt', allocated_amount: '5000000.00', status: 'active', fund: { id: 1, code: 'DANA-1', name: 'Dana 1' } },
        { id: 11, fund_id: 1, allocation_number: 'FAL-LEGACY-11', allocation_date: '2026-03-01', source_type: 'cash_receipt', allocated_amount: '5000000.00', status: 'approved', fund: { id: 1, code: 'DANA-1', name: 'Dana 1' } },
      ];

      vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
        if (url === API_ENDPOINTS.fundRealizations.index) return { data: { data: realizations } };
        if (url === API_ENDPOINTS.fundCommitments.index) return { data: { data: commitments } };
        if (url === API_ENDPOINTS.fundReturns.index) return { data: { data: returns } };
        if (url === API_ENDPOINTS.fundAllocations.index) return { data: { data: allocations } };
        return { data: { data: [] } };
      });

      const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({ data: { message: 'Berhasil.', data: {} } });

      const router = makeRouter('/funds');
      await router.isReady();
      const wrapper = mount(FundOperationsPanel, {
        global: { plugins: [router, makeQueryPlugin()] },
      });
      await flushPromises();

      const rowByCode = (code: string) => wrapper.findAll('tbody tr').find((tr) => tr.text().includes(code))!;

      // Realizations tab assertions
      expect(rowByCode('FRL-PEND-201').text()).toContain('Setujui');
      expect(rowByCode('FRL-PEND-201').text()).toContain('Tolak');
      expect(rowByCode('FRL-POST-202').text()).toContain('Reverse');
      for (const code of ['FRL-REJ-203', 'FRL-REV-204', 'FRL-LEG-SUB-205', 'FRL-LEG-APP-206', 'FRL-UNK-207', 'FRL-NULL-208']) {
        expect(rowByCode(code).findAll('button')).toHaveLength(0);
      }

      // Switch to Commitments tab -> active shows Lepaskan, draft shows Setujui ONLY (NO cancel button!)
      await wrapper.findAll('button').find((b) => b.text().includes('Komitmen'))!.trigger('click');
      await flushPromises();
      expect(rowByCode('FCM-ACT-301').findAll('button').map((b) => b.text().trim())).toEqual(['Lepaskan']);
      expect(rowByCode('FCM-DRF-302').findAll('button').map((b) => b.text().trim())).toEqual(['Setujui']);
      expect(rowByCode('FCM-REL-303').findAll('button')).toHaveLength(0);

      // Switch to Returns tab -> pending_approval shows Setujui+Tolak, posted shows Reverse, others 0 buttons
      await wrapper.findAll('button').find((b) => b.text().includes('Pengembalian'))!.trigger('click');
      await flushPromises();
      expect(rowByCode('FRT-PEND-401').text()).toContain('Setujui');
      expect(rowByCode('FRT-PEND-401').text()).toContain('Tolak');
      expect(rowByCode('FRT-POST-402').text()).toContain('Reverse');
      for (const code of ['FRT-REJ-403', 'FRT-REV-404', 'FRT-LEG-SUB-405', 'FRT-LEG-APP-406', 'FRT-NULL-407']) {
        expect(rowByCode(code).findAll('button')).toHaveLength(0);
      }

      // Reject pending_approval Return via ConfirmDialog -> sends exact { reason }
      const rejectRetBtn = rowByCode('FRT-PEND-401').findAll('button').find((b) => b.text().includes('Tolak'))!;
      await rejectRetBtn.trigger('click');
      await flushPromises();
      const confirmBtn = findDialogConfirmButton(wrapper, 'Ya, Tolak Pengajuan')!;
      expect(confirmBtn.attributes('disabled')).toBeDefined();
      await findDialogTextarea(wrapper).setValue('Bukti setor pengembalian LPJ tidak cocok');
      await confirmBtn.trigger('click');
      await flushPromises();
      expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.fundReturns.reject(401), {
        reason: 'Bukti setor pengembalian LPJ tidak cocok',
      });

      // Verify Create Return modal dropdown only includes canonical 'posted' realization (FRL-POST-202), NOT 'approved'
      await wrapper.findAll('button').find((b) => b.text().includes('Buat Draf Baru'))!.trigger('click');
      await flushPromises();
      const returnSourceOptions = wrapper.findAll('dialog select option').map((o) => o.text());
      expect(returnSourceOptions.some((t) => t.includes('FRL-POST-202'))).toBe(true);
      expect(returnSourceOptions.some((t) => t.includes('FRL-LEG-APP-206'))).toBe(false);
    });
  });

  // =========================================================================
  // 10.3 ReconciliationsView — ReconciliationMatchStatus (pending_approval)
  // =========================================================================
  describe('Workstream C — ReconciliationsView (F-P215D-03)', () => {
    it('renders approve/reject exception strictly on item match_status=pending_approval without confusing session status, and rejects legacy pending_exception/unknown/null', async () => {
      const auth = useAuthStore();
      auth.user = {
        id: 50,
        name: 'Checker Recon',
        email: 'recon@maarif.test',
        organization: null,
        roles: ['SEKRETARIS'],
        permissions: ['reconciliation.view', 'reconciliation.execute', 'reconciliation.approve_exception'],
      };

      // Session itself is 'pending_approval' to prove session status NEVER leaks into item match_status buttons
      const sessionRecord = {
        id: 19,
        bank_account_id: 1,
        fiscal_period_id: 1,
        reconciliation_date: '2026-03-31',
        period_start: '2026-03-01',
        period_end: '2026-03-31',
        statement_ending_balance: '10000000.00',
        book_ending_balance: '10000000.00',
        variance_amount: '0.00',
        status: 'pending_approval',
        created_by: 99,
        bank_account: { account_name: 'BRI Giro 308', account_number: '0106-308' },
        items: [
          { id: 501, item_type: 'bank_fee_unrecorded', match_status: 'pending_approval', statement_amount: '15000.00', book_amount: '0.00', reason: 'ITEM-PENDING-501', created_by: 99 },
          { id: 502, item_type: 'bank_fee_unrecorded', match_status: 'pending_exception', statement_amount: '15000.00', book_amount: '0.00', reason: 'ITEM-LEGACY-502', created_by: 99 },
          { id: 503, item_type: 'bank_fee_unrecorded', match_status: 'approved_exception', statement_amount: '15000.00', book_amount: '0.00', reason: 'ITEM-APPROVED-503', created_by: 99 },
          { id: 504, item_type: 'matched_pair', match_status: 'matched', statement_amount: '500000.00', book_amount: '500000.00', reason: 'ITEM-MATCHED-504', created_by: 99 },
          { id: 505, item_type: 'bank_fee_unrecorded', match_status: 'rejected', statement_amount: '15000.00', book_amount: '0.00', reason: 'ITEM-REJECTED-505', created_by: 99 },
          { id: 506, item_type: 'matched_pair', match_status: 'unmatched', statement_amount: '15000.00', book_amount: '0.00', reason: 'ITEM-UNMATCHED-506', created_by: 99 },
          { id: 507, item_type: 'matched_pair', match_status: 'suggested', statement_amount: '15000.00', book_amount: '0.00', reason: 'ITEM-SUGGESTED-507', created_by: 99 },
          { id: 508, item_type: 'bank_fee_unrecorded', match_status: 'unknown_state', statement_amount: '15000.00', book_amount: '0.00', reason: 'ITEM-UNKNOWN-508', created_by: 99 },
          { id: 509, item_type: 'bank_fee_unrecorded', match_status: null, statement_amount: '15000.00', book_amount: '0.00', reason: 'ITEM-NULL-509', created_by: 99 },
        ],
      };

      vi.spyOn(apiClient, 'get').mockImplementation(async (url) => {
        if (url === API_ENDPOINTS.reconciliations.index) {
          return { data: { data: [sessionRecord], current_page: 1, last_page: 1, total: 1, per_page: 25 } };
        }
        if (url === API_ENDPOINTS.reconciliations.show(19)) {
          return { data: { data: sessionRecord } };
        }
        if (url === API_ENDPOINTS.reconciliations.unmatched(19)) {
          return { data: { data: { unmatched_bank_transactions: [], unmatched_journal_lines: [] } } };
        }
        return { data: { data: [] } };
      });

      const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({ data: { message: 'Exception diproses.', data: sessionRecord } });

      const router = makeRouter('/reconciliations');
      await router.isReady();
      const wrapper = mount(ReconciliationsView, {
        global: { plugins: [router, makeQueryPlugin()] },
      });
      await flushPromises();

      await wrapper.findAll('button').find((b) => b.text().includes('Buka Workbench'))!.trigger('click');
      await flushPromises();

      const itemRegion = wrapper.find('[aria-label="Daftar item rekonsiliasi"]');
      expect(itemRegion.exists()).toBe(true);
      expect(itemRegion.text()).toContain('ITEM-PENDING-501');
      const itemRow = (label: string) => itemRegion.findAll('tbody tr').find((tr) => tr.text().includes(label))!;

      // Canonical pending_approval -> Setujui + Tolak
      expect(itemRow('ITEM-PENDING-501').findAll('button').map((b) => b.text().trim())).toEqual(['Setujui', 'Tolak']);
      // Approved exception -> Post Adjustment only
      expect(itemRow('ITEM-APPROVED-503').findAll('button').map((b) => b.text().trim())).toEqual(['Post Adjustment']);
      // Matched -> Unmatch only
      expect(itemRow('ITEM-MATCHED-504').findAll('button').map((b) => b.text().trim())).toEqual(['Unmatch']);
      // Legacy pending_exception, rejected, unmatched, suggested, unknown, null -> ZERO buttons!
      for (const label of [
        'ITEM-LEGACY-502',
        'ITEM-REJECTED-505',
        'ITEM-UNMATCHED-506',
        'ITEM-SUGGESTED-507',
        'ITEM-UNKNOWN-508',
        'ITEM-NULL-509',
      ]) {
        expect(itemRow(label).findAll('button')).toHaveLength(0);
      }

      // Approve exception triggers canonical endpoint
      await itemRow('ITEM-PENDING-501').findAll('button').find((b) => b.text().includes('Setujui'))!.trigger('click');
      await flushPromises();
      expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.reconciliations.approveException(19, 501), {});

      // Reject exception opens ConfirmDialog, blocks <10 chars, sends exact { reason }
      await itemRow('ITEM-PENDING-501').findAll('button').find((b) => b.text().includes('Tolak'))!.trigger('click');
      await flushPromises();
      const confirmReject = findDialogConfirmButton(wrapper, 'Ya, Tolak Exception')!;
      expect(confirmReject.attributes('disabled')).toBeDefined();
      await findDialogTextarea(wrapper).setValue('Pendek');
      expect(confirmReject.attributes('disabled')).toBeDefined();
      await findDialogTextarea(wrapper).setValue('Dokumen bukti biaya administrasi tidak valid');
      expect(confirmReject.attributes('disabled')).toBeUndefined();
      await confirmReject.trigger('click');
      await flushPromises();
      expect(postSpy).toHaveBeenCalledWith(API_ENDPOINTS.reconciliations.rejectException(19, 501), {
        reason: 'Dokumen bukti biaya administrasi tidak valid',
      });

      // Without reconciliation.approve_exception permission, Setujui/Tolak MUST hide
      auth.user = {
        ...auth.user,
        roles: ['ACCOUNTING_OPERATOR'],
        permissions: ['reconciliation.view', 'reconciliation.execute'],
      };
      await flushPromises();
      expect(itemRow('ITEM-PENDING-501').findAll('button')).toHaveLength(0);
      expect(itemRow('ITEM-MATCHED-504').findAll('button').map((b) => b.text().trim())).toEqual(['Unmatch']);
    });
  });
});
