<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppearanceSettingsPanel from '@/components/settings/AppearanceSettingsPanel.vue';
import ProfileSettingsPanel from '@/components/settings/ProfileSettingsPanel.vue';
import SystemPreferencesPanel from '@/components/settings/SystemPreferencesPanel.vue';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { moveElasticPill } from '@/plugins/motion';

type SettingsTabId = 'appearance' | 'profile' | 'preferences';

const route = useRoute();
const router = useRouter();

const sectionRef = ref<HTMLElement | null>(null);
const tabPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);
const tabsNavRef = ref<HTMLElement | null>(null);
const tabsLineRef = ref<HTMLElement | null>(null);
let tabObserver: ResizeObserver | null = null;

useSplitHeading(
  headingRef,
  computed(() => 'Pengaturan Sistem')
);

const tabs: { id: SettingsTabId; label: string }[] = [
  { id: 'appearance', label: 'Tampilan' },
  { id: 'profile', label: 'Profil' },
  { id: 'preferences', label: 'Preferensi Sistem' },
];

function normalizeTab(raw: unknown): SettingsTabId {
  if (raw === 'profile' || raw === 'preferences' || raw === 'appearance') {
    return raw;
  }
  return 'appearance';
}

const activeTab = ref<SettingsTabId>(normalizeTab(route.query.tab));

usePageMotion(sectionRef, [activeTab], {
  directionalTargetRef: tabPanelRef,
  tabOrder: () => tabs.findIndex((t) => t.id === activeTab.value),
});

watch(
  () => route.query.tab,
  (q) => {
    activeTab.value = normalizeTab(q);
  }
);

function selectTab(id: SettingsTabId) {
  activeTab.value = id;
  router.replace({ query: { ...route.query, tab: id } });
}

function syncTabLine(animate = true) {
  const nav = tabsNavRef.value;
  if (!nav) return;
  const activeBtn = nav.querySelector<HTMLElement>('[aria-selected="true"]');
  moveElasticPill(tabsLineRef.value, activeBtn, { animate, lineOnly: true, radius: 99 });
}

watch(activeTab, async () => {
  await nextTick();
  syncTabLine(true);
});

onMounted(() => {
  syncTabLine(false);
  if (typeof ResizeObserver !== 'undefined' && tabsNavRef.value) {
    tabObserver = new ResizeObserver(() => syncTabLine(false));
    tabObserver.observe(tabsNavRef.value);
  }
});

onUnmounted(() => {
  tabObserver?.disconnect();
});
</script>

<template>
  <section ref="sectionRef" class="space-y-5">
    <div>
      <h1 ref="headingRef" class="text-[length:var(--fs-3xl)] font-semibold tracking-tight text-[var(--ink)]">
        Pengaturan Sistem
      </h1>
      <p class="text-[length:var(--fs-md)] text-[var(--muted)] mt-1">
        Kustomisasi tema visual, informasi profil akun, serta preferensi ruang kerja Keuangan Ma'arif.
      </p>
    </div>

    <div ref="tabsNavRef" role="tablist" aria-label="Kategori Pengaturan" class="embrix-tabs">
      <button
        v-for="tab in tabs"
        :key="tab.id"
        :id="`settings-tab-${tab.id}`"
        type="button"
        role="tab"
        :aria-selected="activeTab === tab.id"
        :aria-controls="`settings-panel-${tab.id}`"
        @click="selectTab(tab.id)"
      >
        {{ tab.label }}
      </button>
      <span ref="tabsLineRef" class="embrix-tabs__line" aria-hidden="true" />
    </div>

    <div ref="tabPanelRef">
      <div
        v-if="activeTab === 'appearance'"
        id="settings-panel-appearance"
        role="tabpanel"
        aria-labelledby="settings-tab-appearance"
      >
        <AppearanceSettingsPanel />
      </div>

      <div
        v-else-if="activeTab === 'profile'"
        id="settings-panel-profile"
        role="tabpanel"
        aria-labelledby="settings-tab-profile"
      >
        <ProfileSettingsPanel />
      </div>

      <div
        v-else
        id="settings-panel-preferences"
        role="tabpanel"
        aria-labelledby="settings-tab-preferences"
      >
        <SystemPreferencesPanel />
      </div>
    </div>
  </section>
</template>
