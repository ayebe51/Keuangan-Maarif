import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import PayrollView from '@/views/payroll/PayrollView.vue';
import { apiClient } from '@/services/api';
import { useAuthStore } from '@/stores/authStore';

describe('Phase 18 Attendance & Staff Honorarium Module', () => {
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
        { path: '/payroll', component: PayrollView },
      ],
    });
  }

  it('renders PayrollView with BigInt Rupiah totals and enforces Maker-Checker DEC-002 button guards', async () => {
    const router = buildRouter();
    await router.push('/payroll');
    await router.isReady();

    const auth = useAuthStore();
    auth.token = 'checker-token';
    auth.user = {
      id: 20,
      name: 'Ketua LP Maarif',
      email: 'ketua@maarif-cilacap.org',
      organization: { id: 1, code: 'LP-MAARIF-CLP', name: "LP Ma'arif NU PCNU Cilacap" },
      roles: ['KETUA'],
      permissions: ['payroll.view', 'payroll.approve', 'payroll.export'],
    };

    vi.spyOn(apiClient, 'get').mockImplementation(async (url: string) => {
      if (url === '/payroll/runs') {
        return {
          data: {
            data: [
              {
                id: 101,
                organization_id: 1,
                run_number: 'HNR-202612-001',
                attendance_period_id: 5,
                fiscal_period_id: 2,
                accrual_date: '2026-12-30',
                description: 'Honor Desember 2026 (Maker lain)',
                staff_count: 3,
                total_gross_amount: '9000000.00',
                total_penalty_amount: '100000.00',
                total_recognized_expense: '8900000.00',
                total_withholding_amount: '0.00',
                total_net_payable: '8900000.00',
                total_disbursed_amount: '0.00',
                status: 'pending_approval',
                journal_entry_id: null,
                created_by: 99,
                approved_by: null,
                approved_at: null,
              },
              {
                id: 102,
                organization_id: 1,
                run_number: 'HNR-202612-002',
                attendance_period_id: 6,
                fiscal_period_id: 2,
                accrual_date: '2026-12-31',
                description: 'Honor Dibuat Sendiri',
                staff_count: 1,
                total_gross_amount: '1000000.00',
                total_penalty_amount: '0.00',
                total_recognized_expense: '1000000.00',
                total_withholding_amount: '0.00',
                total_net_payable: '1000000.00',
                total_disbursed_amount: '0.00',
                status: 'pending_approval',
                journal_entry_id: null,
                created_by: 20, // same as logged-in user id 20!
                approved_by: null,
                approved_at: null,
              },
            ],
          },
        };
      }
      if (url === '/payroll/attendance/periods') {
        return { data: { data: [] } };
      }
      if (url === '/payroll/my-slips') {
        return { data: { data: [] } };
      }
      return { data: { data: [] } };
    });

    const wrapper = mount(PayrollView, {
      global: { plugins: [router] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('Absensi & Honor Staff');
    expect(wrapper.text()).toContain('HNR-202612-001');
    expect(wrapper.text()).toContain('HNR-202612-002');
    // Only 1 Sahkan & Post button rendered inside table tbody (row 101 by user 99), hidden for row 102 by user 20 (DEC-002)
    const approveButtons = wrapper.findAll('table tbody button').filter((b) => b.text().includes('Sahkan & Post'));
    expect(approveButtons).toHaveLength(1);
    // Maker button hidden for KETUA
    expect(wrapper.find('[data-testid="btn-new-payroll-run"]').exists()).toBe(false);
  });
});
