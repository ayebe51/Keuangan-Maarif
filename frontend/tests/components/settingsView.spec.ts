import { beforeEach, describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import SettingsView from '@/views/settings/SettingsView.vue';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';
import {
  BACKGROUND_PRESETS,
  DEFAULT_APPEARANCE,
  PALETTE_PRESETS,
  isLowContrastAccent,
  useTheme,
} from '@/composables/useTheme';

function makeSettingsRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', redirect: '/settings' },
      { path: '/login', component: { template: '<div />' } },
      { path: '/periods', component: { template: '<div />' } },
      { path: '/settings', component: SettingsView },
    ],
  });
}

describe('P12 Settings Page & Embrix Theme Engine', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    localStorage.clear();
    const { resetAppearance } = useTheme();
    resetAppearance();
  });

  it('exposes Embrix palettes, background tints, and detects low contrast primary color', () => {
    expect(PALETTE_PRESETS.map((p) => p.id)).toEqual([
      'ember',
      'lagoon',
      'cobalt',
      'lime',
      'marigold',
      'maarif',
    ]);
    expect(BACKGROUND_PRESETS.map((b) => b.id)).toEqual([
      'paper',
      'stone',
      'sand',
      'sage',
      'mist',
      'clay',
    ]);

    expect(isLowContrastAccent('#1f1e1d', '#f3f1ee', 'dark')).toBe(true);
    expect(isLowContrastAccent('#ff5b1f', '#f3f1ee', 'dark')).toBe(false);

    const { patchAppearance, appearance, resetAppearance } = useTheme();
    patchAppearance({
      primary: '#14b8a6',
      secondary: '#8fb8e8',
      glow: 20,
      radius: 8,
      ring: 4,
      surface: 'glass',
      density: 'compact',
      text: 'L',
      motion: 'calm',
    });

    expect(appearance.value.preset).toBe('lagoon');
    expect(document.documentElement.dataset.surface).toBe('glass');
    expect(document.documentElement.dataset.density).toBe('compact');
    expect(document.documentElement.dataset.motion).toBe('calm');
    expect(document.documentElement.style.getPropertyValue('--radius')).toBe('8px');
    expect(document.documentElement.style.getPropertyValue('--ring-w')).toBe('4px');

    resetAppearance();
    expect(appearance.value.preset).toBe(DEFAULT_APPEARANCE.preset);
    expect(appearance.value.primary).toBe(DEFAULT_APPEARANCE.primary);
    expect(appearance.value.secondary).toBe(DEFAULT_APPEARANCE.secondary);
    expect(appearance.value.radius).toBe(DEFAULT_APPEARANCE.radius);
    expect(appearance.value.glow).toBe(DEFAULT_APPEARANCE.glow);
    expect(appearance.value.density).toBe(DEFAULT_APPEARANCE.density);
    expect(appearance.value.motion).toBe(DEFAULT_APPEARANCE.motion);
    expect(useTheme().backgroundPresetId.value).toBe('paper');
  });

  it('renders Tampilan, Profil, and Preferensi Sistem tabs without Embrix dummy tabs', async () => {
    const router = makeSettingsRouter();
    await router.push('/settings');
    await router.isReady();

    const auth = useAuthStore();
    auth.user = {
      id: 2,
      name: 'Bendahara LP Maarif',
      email: 'bendahara@maarif-cilacap.org',
      organization: { id: 1, code: 'PCNU-CLP', name: 'LP Maarif NU Cilacap' },
      roles: ['ACCOUNTING_ADMIN'],
      permissions: ['report.view', 'journal.approve', 'period.view'],
    };

    const tenant = useTenantStore();
    tenant.activePeriod = {
      id: 1,
      organization_id: 1,
      code: '2026-03',
      name: 'Maret 2026',
      start_date: '2026-03-01',
      end_date: '2026-03-31',
      status: 'OPEN',
    };

    const wrapper = mount(SettingsView, {
      global: {
        plugins: [router],
      },
    });

    const tabLabels = wrapper.findAll('[role="tab"]').map((n) => n.text());
    expect(tabLabels).toEqual(['Tampilan', 'Profil', 'Preferensi Sistem']);
    expect(wrapper.text()).not.toContain('Wallets');
    expect(wrapper.text()).not.toContain('Upgrade to Pro');
    expect(wrapper.text()).toContain('PREVIEW');
    expect(wrapper.text()).toContain('Rp 28.520.300,00');

    // Switch to Profil tab
    await wrapper.find('#settings-tab-profile').trigger('click');
    expect(wrapper.text()).toContain('Bendahara LP Maarif');
    expect(wrapper.text()).toContain('bendahara@maarif-cilacap.org');
    expect(wrapper.text()).toContain('ACCOUNTING_ADMIN');
    expect(wrapper.text()).toContain('3 izin modul aktif');

    // Switch to Preferensi Sistem tab
    await wrapper.find('#settings-tab-preferences').trigger('click');
    expect(wrapper.text()).toContain('Halaman Awal Setelah Login');
    expect(wrapper.text()).toContain('Mode Baris Tabel Padat (Compact)');
    expect(wrapper.text()).toContain('Maret 2026');
  });
});
