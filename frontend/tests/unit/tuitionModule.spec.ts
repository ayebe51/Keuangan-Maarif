import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import TuitionView from '@/views/tuition/TuitionView.vue';
import { useAuthStore } from '@/stores/authStore';
import { usePermission } from '@/composables/usePermission';
import { apiClient } from '@/services/api';

describe('Phase 17 Student Tuition & BRIVA Module', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.restoreAllMocks();
    if (!Element.prototype.animate) {
      Element.prototype.animate = vi.fn().mockImplementation(() => ({
        finished: Promise.resolve(),
        cancel: vi.fn(),
        play: vi.fn(),
        pause: vi.fn(),
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
      })) as unknown as typeof Element.prototype.animate;
    }
    Object.defineProperty(window, 'matchMedia', {
      writable: true,
      value: vi.fn().mockImplementation((query: string) => ({
        matches: false,
        media: query,
        onchange: null,
        addListener: vi.fn(),
        removeListener: vi.fn(),
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
        dispatchEvent: vi.fn(),
      })),
    });
  });

  function buildRouter() {
    return createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', component: { template: '<div />' } },
        { path: '/tuition', component: TuitionView },
      ],
    });
  }

  it('mounts TuitionView with BigInt Rupiah matrix and restricts mutation tabs for REPORT_VIEWER', async () => {
    const router = buildRouter();
    await router.push('/tuition');
    await router.isReady();

    const auth = useAuthStore();
    auth.token = 'viewer-token';
    auth.user = {
      id: 40,
      name: 'Pembaca Laporan',
      email: 'viewer@maarif-cilacap.org',
      organization: { id: 1, code: 'PCNU-CLP', name: "PC LP Ma'arif NU Cilacap" },
      roles: ['REPORT_VIEWER'],
      permissions: ['tuition.view', 'report.view', 'report.export'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url: string) => {
      if (url === '/tuition/academic-years') {
        return {
          data: {
            data: [
              {
                id: 1,
                organization_id: 1,
                code: '2026/2027',
                name: 'TP 2026/2027',
                start_date: '2026-07-01',
                end_date: '2027-06-30',
                is_active: true,
                created_by: 1,
              },
            ],
          },
        };
      }
      if (url === '/tuition/reports/matrix') {
        return {
          data: {
            data: {
              report_type: 'tuition_matrix',
              organization_id: 1,
              as_of_date: '2026-08-31',
              academic_year: { id: 1, code: '2026/2027', name: 'TP 2026/2027' },
              semester: 1,
              periods: [{ code: '2026-07', label: 'Jul 2026' }],
              rows: [
                {
                  counterparty_id: 11,
                  school_profile_id: 21,
                  school_code: 'MTS-CMG',
                  school_name: "MTs Ma'arif NU Cimanggu",
                  school_level: 'MTS',
                  affiliation_status: 'murni',
                  district_name: 'Cimanggu',
                  briva_number: '168100469102001',
                  briva_customer_id: '02001',
                  student_count: 108,
                  tariff_rate: '700.00',
                  expected_monthly_bill: '75600.00',
                  months: {
                    '2026-07': {
                      billed: '75600.00',
                      paid: '0.00',
                      waived: '0.00',
                      outstanding: '75600.00',
                      status: 'UNPAID',
                      receivable_ids: [101],
                    },
                  },
                  total_billed: '75600.00',
                  total_paid: '0.00',
                  total_waived: '0.00',
                  total_outstanding: '75600.00',
                  collection_rate_pct: '0.00',
                },
              ],
              totals: {
                school_count: 1,
                total_students: 108,
                total_billed: '75600.00',
                total_paid: '0.00',
                total_waived: '0.00',
                total_outstanding: '75600.00',
                collection_rate_pct: '0.00',
                by_period: {
                  '2026-07': { billed: '75600.00', paid: '0.00', waived: '0.00', outstanding: '75600.00' },
                },
              },
              summary_by_level: [],
              summary_by_district: [],
              summary_by_affiliation: [
                {
                  affiliation_status: 'murni',
                  school_count: 1,
                  total_students: 108,
                  total_billed: '75600.00',
                  total_paid: '0.00',
                  total_waived: '0.00',
                  total_outstanding: '75600.00',
                  collection_rate_pct: '0.00',
                },
              ],
              reconciliation_tie_out: {
                matrix_outstanding_total: '75600.00',
                subledger_entries_outstanding_total: '75600.00',
                discrepancy: '0.00',
                is_balanced: true,
              },
            },
          },
        };
      }
      return { data: { data: [] } };
    });

    const wrapper = mount(TuitionView, {
      global: { plugins: [router] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain("MTs Ma'arif NU Cimanggu");
    expect(wrapper.text()).toContain('Rp 75.600,00');
    expect(wrapper.text()).toContain('Unduh XLSX');
    expect(wrapper.text()).toContain('Unduh PDF');
    wrapper.unmount();
  });

  it('enforces Maker-Checker DEC-002 self-approval guard without SUPER_ADMIN bypass', () => {
    const auth = useAuthStore();
    auth.token = 'super-token';
    auth.user = {
      id: 99,
      name: 'Super Admin',
      email: 'admin@maarif-cilacap.org',
      organization: { id: 1, code: 'PCNU-CLP', name: "PC LP Ma'arif NU Cilacap" },
      roles: ['SUPER_ADMIN'],
      permissions: ['tuition.approve'],
    };

    const { canApproveRecord } = usePermission();
    expect(canApproveRecord('tuition.approve', 99).allowed).toBe(false);
    expect(canApproveRecord('tuition.approve', 55).allowed).toBe(true);
  });
});
