<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import SegmentedControl, { type SegmentOption } from '@/components/ui/SegmentedControl.vue';
import MasterCoaPanel from '@/components/master-data/MasterCoaPanel.vue';
import MasterBankPanel from '@/components/master-data/MasterBankPanel.vue';
import MasterSchoolsPanel from '@/components/master-data/MasterSchoolsPanel.vue';
import MasterAcademicYearsPanel from '@/components/master-data/MasterAcademicYearsPanel.vue';
import MasterCounterpartyPanel from '@/components/master-data/MasterCounterpartyPanel.vue';
import MasterCategoryPanel from '@/components/master-data/MasterCategoryPanel.vue';
import MasterProgramPanel from '@/components/master-data/MasterProgramPanel.vue';
import { usePermission } from '@/composables/usePermission';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';

const route = useRoute();
const router = useRouter();
const { hasAnyPermission } = usePermission();

const sectionRef = ref<HTMLElement | null>(null);
const tabPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);
useSplitHeading(
  headingRef,
  computed(() => 'Master Data & Bagan Akun')
);

const availableTabs = computed<SegmentOption[]>(() => {
  const tabs: SegmentOption[] = [];
  if (hasAnyPermission(['coa.view', 'coa.manage'])) {
    tabs.push({ value: 'coa', label: 'Bagan Akun (COA)' });
  }
  if (hasAnyPermission(['bank.view', 'bank.manage', 'master_data.view', 'reconciliation.view'])) {
    tabs.push({ value: 'banks', label: 'Rekening Bank' });
  }
  if (hasAnyPermission(['master_data.view', 'master_data.manage', 'tuition.view', 'tuition.manage_master', 'receivable.view'])) {
    tabs.push({ value: 'schools', label: 'Madrasah & Sekolah' });
    tabs.push({ value: 'academic-years', label: 'Tahun Ajaran' });
  }
  if (hasAnyPermission(['master_data.view', 'master_data.manage', 'receivable.view'])) {
    tabs.push({ value: 'counterparties', label: 'Counterparty Umum & Alias' });
  }
  if (hasAnyPermission(['master_data.view', 'master_data.manage', 'classification.view'])) {
    tabs.push({ value: 'categories', label: 'Kategori Transaksi' });
  }
  if (hasAnyPermission(['master_data.view', 'master_data.manage', 'fund.view'])) {
    tabs.push({ value: 'programs', label: 'Program' });
  }
  return tabs;
});

const requestedTab = typeof route.query.tab === 'string' ? route.query.tab : '';
const activeTab = ref(
  availableTabs.value.some((t) => t.value === requestedTab) ? requestedTab : (availableTabs.value[0]?.value ?? 'coa')
);

usePageMotion(sectionRef, [activeTab], {
  directionalTargetRef: tabPanelRef,
  tabOrder: () => availableTabs.value.findIndex((t) => t.value === activeTab.value),
});

watch(
  () => route.query.tab,
  (tabParam) => {
    if (typeof tabParam === 'string' && availableTabs.value.some((t) => t.value === tabParam)) {
      activeTab.value = tabParam;
    }
  }
);

watch(
  availableTabs,
  (tabs) => {
    if (tabs.length > 0 && !tabs.some((t) => t.value === activeTab.value)) {
      const qTab = typeof route.query.tab === 'string' ? route.query.tab : '';
      activeTab.value = tabs.some((t) => t.value === qTab) ? qTab : tabs[0].value;
    }
  },
  { immediate: true }
);

watch(activeTab, (tab) => {
  if (route.query.tab !== tab) {
    void router.replace({ query: { ...route.query, tab } });
  }
});
</script>

<template>
  <section ref="sectionRef" class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 ref="headingRef" class="text-[1.75rem] font-bold tracking-tight text-[var(--ink)]">
          Master Data &amp; Bagan Akun
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Pengelolaan struktur COA, rekening bank BRI, master terpadu madrasah &amp; tahun ajaran, counterparty, kategori, dan program.
        </p>
      </div>
    </div>

    <SegmentedControl
      v-if="availableTabs.length > 0"
      v-model="activeTab"
      aria-label="Pilih tab master data"
      accent
      :options="availableTabs"
    />

    <div ref="tabPanelRef">
      <MasterCoaPanel v-if="activeTab === 'coa'" />
      <MasterBankPanel v-else-if="activeTab === 'banks'" />
      <MasterSchoolsPanel v-else-if="activeTab === 'schools'" />
      <MasterAcademicYearsPanel v-else-if="activeTab === 'academic-years'" />
      <MasterCounterpartyPanel v-else-if="activeTab === 'counterparties'" />
      <MasterCategoryPanel v-else-if="activeTab === 'categories'" />
      <MasterProgramPanel v-else-if="activeTab === 'programs'" />
    </div>
  </section>
</template>
