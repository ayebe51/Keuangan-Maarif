import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import BillingTypesAndTariffsPanel from '@/components/receivables/BillingTypesAndTariffsPanel.vue';
import { useAuthStore } from '@/stores/authStore';
import { apiClient } from '@/services/api';

describe('P22.2 Katalog Produk & Tarif Multi-Dimensi UI', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.restoreAllMocks();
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
    auth.token = 'p222-token';
    auth.user = {
      id: 22,
      name: 'Staff Piutang',
      email: 'staff.p222@maarif.local',
      organization: { id: 1, code: 'PCNU-CLP', name: "PC LP Ma'arif NU Cilacap" },
      roles: ['STAFF_KEUANGAN'],
      permissions,
    };
  }

  it('renders Katalog Produk, accepts CatalogProduct creation, and blocks mismatched non-GL component totals before submit', async () => {
    setupUser(['receivable.view', 'receivable.create']);

    vi.spyOn(apiClient, 'get').mockImplementation(async (url: string) => {
      if (url.includes('/catalog-products')) {
        return {
          data: {
            data: [
              {
                id: 10,
                organization_id: 1,
                billing_type_id: 1,
                default_program_id: 5,
                code: 'MOPDIK',
                name: 'Majalah MOPDIK',
                unit_measure: 'per_eksemplar',
                school_level_scope: 'ALL',
                product_group: 'group_1',
                description: 'Single-COA 4130',
                is_active: true,
                billing_type: { id: 1, code: 'KEGIATAN_MOPDIK', name: 'MOPDIK & SAKOMA' },
                default_program: { id: 5, code: 'PROG-KURIKULUM', name: 'Kurikulum' },
              },
            ],
          },
        };
      }
      if (url.includes('/billing-types')) {
        return {
          data: {
            data: [
              {
                id: 1,
                organization_id: 1,
                code: 'KEGIATAN_MOPDIK',
                name: 'MOPDIK & SAKOMA',
                category: 'incidental',
                billing_cycle: 'one_time',
                target_account_id: 40,
                receivable_account_id: 12,
                default_program_id: 5,
                is_active: true,
                target_account: { id: 40, code: '4130', name: 'Pendapatan Kegiatan' },
                receivable_account: { id: 12, code: '1210', name: 'Piutang Madrasah' },
                default_program: { id: 5, code: 'PROG-KURIKULUM', name: 'Kurikulum' },
              },
            ],
          },
        };
      }
      if (url.includes('/tariffs')) {
        return {
          data: {
            data: [
              {
                id: 100,
                organization_id: 1,
                billing_type_id: 1,
                catalog_product_id: 10,
                unit_measure: 'per_eksemplar',
                school_level: 'MI',
                affiliation_status: 'ALL',
                grade_band: 'I_III',
                counterparty_id: 77,
                amount: '12000.00',
                effective_from: '2026-07-01',
                effective_to: null,
                version: 1,
                sk_reference: 'SK-01',
                description: null,
                status: 'active',
                created_by: 99,
                approved_by: 100,
                activated_by: 100,
                catalog_product: { id: 10, code: 'MOPDIK', name: 'Majalah MOPDIK' },
                counterparty: { id: 77, code: 'MI-SULTAN', name: 'MI Sultan Agung' },
                components: [{ component_code: 'OPS', component_name: 'Kas', layer_visibility: 'public_layer1', amount: '12000.00' }],
              },
            ],
          },
        };
      }
      if (url.includes('/accounts')) {
        return {
          data: {
            data: [
              { id: 12, code: '1210', name: 'Piutang Madrasah', account_type: 'asset', is_postable: true },
              { id: 40, code: '4130', name: 'Pendapatan Kegiatan', account_type: 'revenue', is_postable: true },
            ],
          },
        };
      }
      if (url.includes('/programs')) {
        return { data: { data: [{ id: 5, code: 'PROG-KURIKULUM', name: 'Kurikulum', is_active: true }] } };
      }
      if (url.includes('/master-data/schools')) {
        return {
          data: {
            data: [{ counterparty_id: 77, counterparty: { id: 77, code: 'MI-SULTAN', name: 'MI Sultan Agung' } }],
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Berhasil disimpan.', data: { id: 11 } },
    });

    const wrapper = mount(BillingTypesAndTariffsPanel, {
      global: { stubs: { RouterLink: true } },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('Katalog Produk & Layanan');
    expect(wrapper.text()).toContain('MOPDIK');
    expect(wrapper.text()).toContain('Kelompok 1 (4xxx)');
    expect(wrapper.text()).toContain('Override Khusus: MI Sultan Agung');
    expect(wrapper.text()).toContain('Kelas I_III');

    // Open Add Product Modal and submit
    const addProdBtn = wrapper.findAll('button').find((b) => b.text().includes('Tambah Produk'));
    expect(addProdBtn).toBeTruthy();
    await addProdBtn!.trigger('click');

    const codeInput = wrapper.find('input[placeholder="MOPDIK"]');
    const nameInput = wrapper.find('input[placeholder="Majalah MOPDIK"]');
    await codeInput.setValue('BUKU_BARU');
    await nameInput.setValue('Buku Ke-NU-an Baru');

    const saveProdBtn = wrapper.findAll('button').find((b) => b.text().includes('Simpan Produk'));
    await saveProdBtn!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(
      '/catalog-products',
      expect.objectContaining({
        code: 'BUKU_BARU',
        name: 'Buku Ke-NU-an Baru',
      })
    );

    // Open Tariff Draft Modal, add Layer 1 + Layer 2 components, verify mismatch check, then fix total & submit
    const addTariffBtn = wrapper.findAll('button').find((b) => b.text().includes('Buat Draf Tarif'));
    await addTariffBtn!.trigger('click');
    await flushPromises();

    const addL1 = wrapper.findAll('button').find((b) => b.text().includes('+ Layer 1'));
    const addL2 = wrapper.findAll('button').find((b) => b.text().includes('+ Layer 2'));
    await addL1!.trigger('click');
    await addL2!.trigger('click');

    const amountInputs = wrapper.findAll('input[inputmode="decimal"]');
    // amountInputs[0] = tariff amount, [1] = comp 1, [2] = comp 2
    await amountInputs[0].setValue('15000.00');
    await amountInputs[1].setValue('10000.00');
    await amountInputs[2].setValue('4000.00'); // sum 14000 != 15000

    const compNames = wrapper.findAll('input[placeholder="Nama komponen"]');
    await compNames[0].setValue('Cetak');
    await compNames[1].setValue('Save Internal');

    const btSelects = wrapper
      .findAll('select')
      .filter((s) => s.html().includes('-- Pilih Jenis Tagihan --'));
    const tariffBtSelect = btSelects[btSelects.length - 1];
    expect(tariffBtSelect).toBeTruthy();
    await tariffBtSelect.setValue('1');

    const saveTariffBtn = wrapper.findAll('button').find((b) => b.text().includes('Simpan Draf Tarif'));
    await saveTariffBtn!.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('harus sama dengan nominal tarif');
    expect(postSpy).toHaveBeenCalledTimes(1); // blocked client-side

    await amountInputs[2].setValue('5000.00'); // now 10000 + 5000 = 15000
    await saveTariffBtn!.trigger('click');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledTimes(2);
    expect(postSpy.mock.calls[1][0]).toBe('/tariffs');
  });
});
