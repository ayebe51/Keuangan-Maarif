import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { VueQueryPlugin } from '@tanstack/vue-query';
import { createMemoryHistory, createRouter } from 'vue-router';
import MasterDataView from '@/views/master-data/MasterDataView.vue';
import MasterSchoolsPanel from '@/components/master-data/MasterSchoolsPanel.vue';
import MasterAcademicYearsPanel from '@/components/master-data/MasterAcademicYearsPanel.vue';
import TuitionBillingPanel from '@/components/tuition/TuitionBillingPanel.vue';
import { useAuthStore } from '@/stores/authStore';
import { apiClient } from '@/services/api';

describe('P22.1 Master Madrasah & Academic Year UI', () => {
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
        matches: query.includes('prefers-reduced-motion'),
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

  function setupUser(permissions: string[]) {
    const auth = useAuthStore();
    auth.token = 'p221-token';
    auth.user = {
      id: 10,
      name: 'Admin Madrasah',
      email: 'admin.p221@maarif.local',
      organization: { id: 1, code: 'PCNU-CLP', name: "PC LP Ma'arif NU Cilacap" },
      roles: ['STAFF_KEUANGAN'],
      permissions,
    };
  }

  function buildRouter(initialPath = '/master-data?tab=schools') {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', component: { template: '<div />' } },
        { path: '/master-data', component: MasterDataView },
      ],
    });
    return { router, initialPath };
  }

  it('allows tuition.manage_master user to open MasterDataView tabs schools & academic-years via query param', async () => {
    setupUser(['tuition.view', 'tuition.manage_master']);
    const { router, initialPath } = buildRouter('/master-data?tab=schools');
    await router.push(initialPath);
    await router.isReady();

    vi.spyOn(apiClient, 'get').mockResolvedValue({ data: { data: [] } });

    const wrapper = mount(MasterDataView, {
      global: { plugins: [router, VueQueryPlugin], stubs: { RouterLink: true } },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('Madrasah & Sekolah');
    expect(wrapper.text()).toContain('Tahun Ajaran');
    expect(wrapper.text()).toContain('Tambah Madrasah');
  });

  it('renders MasterSchoolsPanel with RA school and handles soft duplicate warning confirmation', async () => {
    setupUser(['master_data.view', 'master_data.manage']);
    vi.spyOn(apiClient, 'get').mockResolvedValue({
      data: {
        data: [
          {
            id: 1,
            organization_id: 1,
            counterparty_id: 11,
            school_level: 'RA',
            affiliation_status: 'murni',
            district_name: 'Nusawungu',
            region_group: null,
            headmaster_name: 'Siti Aminah',
            headmaster_phone: '0812345',
            briva_customer_id: '9001',
            briva_group_id: '36684',
            briva_group_name: 'MI',
            briva_number: '7117700001001',
            briva_registration_no: '1234',
            briva_email_status: null,
            is_active: true,
            created_by: 1,
            updated_by: 1,
            counterparty: {
              id: 11,
              code: 'RA-SIKANCO',
              name: "RA Ma'arif NU 01 Sikanco",
              is_active: true,
              aliases: [{ id: 1, organization_id: 1, counterparty_id: 11, alias_name: 'RA SIKANCO', source: 'manual' }],
            },
          },
        ],
      },
    });

    const postSpy = vi
      .spyOn(apiClient, 'post')
      .mockRejectedValueOnce({
        response: {
          status: 422,
          data: {
            message: 'Ditemukan madrasah dengan nama mirip.',
            error: 'SIMILAR_SCHOOL_EXISTS',
            requires_duplicate_confirmation: true,
            similar_schools: [
              {
                counterparty_id: 11,
                code: 'RA-SIKANCO',
                name: "RA Ma'arif NU 01 Sikanco",
                school_level: 'RA',
                affiliation_status: 'murni',
                district_name: 'Nusawungu',
                briva_number: '7117700001001',
                is_active: true,
              },
            ],
          },
        },
      })
      .mockResolvedValueOnce({
        data: { message: 'Tersimpan', data: { id: 2 } },
      });

    const wrapper = mount(MasterSchoolsPanel, {
      global: { plugins: [VueQueryPlugin], stubs: { RouterLink: true } },
    });
    await flushPromises();

    expect(wrapper.text()).toContain("RA Ma'arif NU 01 Sikanco");
    expect(wrapper.text()).toContain('1 Alias');

    const addBtn = wrapper.findAll('button').find((b) => b.text().includes('Tambah Madrasah'));
    expect(addBtn).toBeTruthy();
    await addBtn!.trigger('click');

    const nameInput = wrapper.find('input[placeholder="MI Ma\'arif NU 01 Sikanco"]');
    await nameInput.setValue('RA Maarif 1 Sikanco');
    await wrapper.find('form#master-school-form').trigger('submit');
    await flushPromises();

    expect(wrapper.text()).toContain('Konfirmasi Tetap Simpan Sebagai Madrasah Berbeda');
    const confirmBtn = wrapper
      .findAll('button')
      .find((b) => b.text().includes('Konfirmasi Tetap Simpan Sebagai Madrasah Berbeda'));
    await confirmBtn!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledTimes(2);
    expect(postSpy.mock.calls[1][1]).toMatchObject({ confirm_similar_name: true });
  });

  it('enforces >= 10 char reason on closing AcademicYear and disables closed years in TuitionBillingPanel', async () => {
    setupUser(['master_data.view', 'master_data.manage', 'tuition.generate_batch']);
    vi.spyOn(apiClient, 'get').mockImplementation(async (url: string) => {
      if (url.includes('academic-years')) {
        return {
          data: {
            data: [
              {
                id: 1,
                organization_id: 1,
                code: '2025/2026',
                name: 'TP Lama',
                start_date: '2025-07-01',
                end_date: '2026-06-30',
                is_active: false,
                is_closed: true,
                created_by: 1,
              },
              {
                id: 2,
                organization_id: 1,
                code: '2026/2027',
                name: 'TP Baru',
                start_date: '2026-07-01',
                end_date: '2027-06-30',
                is_active: true,
                is_closed: false,
                created_by: 1,
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const ayWrapper = mount(MasterAcademicYearsPanel, {
      global: { plugins: [VueQueryPlugin], stubs: { RouterLink: true } },
    });
    await flushPromises();

    expect(ayWrapper.text()).toContain('Ditutup');
    expect(ayWrapper.text()).toContain('Aktif');

    const closeBtn = ayWrapper.findAll('button').find((b) => b.text().includes('Tutup TA'));
    expect(closeBtn).toBeTruthy();
    await closeBtn!.trigger('click');
    await flushPromises();

    const confirmCloseBtn = ayWrapper
      .findAll('button')
      .find((b) => b.text().includes('Tutup Tahun Pelajaran'));
    expect((confirmCloseBtn!.element as HTMLButtonElement).disabled).toBe(true);

    const textarea = ayWrapper.find('textarea');
    await textarea.setValue('Alasan penutupan tahun pelajaran lebih dari sepuluh karakter.');
    await flushPromises();
    expect((confirmCloseBtn!.element as HTMLButtonElement).disabled).toBe(false);

    // Verify TuitionBillingPanel disables closed academic year in batch wizard
    const billingWrapper = mount(TuitionBillingPanel, {
      global: { plugins: [VueQueryPlugin], stubs: { RouterLink: true } },
    });
    await flushPromises();
    const genBtn = billingWrapper.findAll('button').find((b) => b.text().includes('Generate Batch Baru'));
    await genBtn!.trigger('click');
    await flushPromises();

    const closedOpt = billingWrapper
      .findAll('option')
      .find((o) => o.text().includes('2025/2026') && o.text().includes('(Ditutup)'));
    expect(closedOpt).toBeTruthy();
    expect((closedOpt!.element as HTMLOptionElement).disabled).toBe(true);
  });
});
