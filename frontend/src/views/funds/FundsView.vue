<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import FundAllocationsPanel from '@/components/funds/FundAllocationsPanel.vue';
import FundMasterPanel from '@/components/funds/FundMasterPanel.vue';
import FundOperationsPanel from '@/components/funds/FundOperationsPanel.vue';
import AllocationPoliciesPanel from '@/components/funds/AllocationPoliciesPanel.vue';
import SegmentedControl, { type SegmentOption } from '@/components/ui/SegmentedControl.vue';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';

const { hasAnyPermission } = usePermission();

const sectionRef = ref<HTMLElement | null>(null);
const tabPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);
useSplitHeading(
  headingRef,
  computed(() => 'Dana & Alokasi')
);

const availableTabs = computed<SegmentOption[]>(() => {
  const tabs: SegmentOption[] = [];
  if (hasAnyPermission(['fund.view', 'fund.manage', 'fund.allocate', 'fund.realize', 'fund.return', 'fund.approve', 'report.view'])) {
    tabs.push({ value: 'master', label: 'Master & Posisi Dana' });
    tabs.push({ value: 'allocations', label: 'Alokasi Dana' });
    tabs.push({ value: 'operations', label: 'Komitmen, Pencairan & LPJ' });
    tabs.push({ value: 'policies', label: 'Kebijakan & Hak Alokasi' });
  }
  return tabs;
});

const activeTab = ref(availableTabs.value[0]?.value ?? 'master');
const masterKey = ref(0);
const selectedEntitlementId = ref<number | null>(null);

function handleRealizeFromEntitlement(entitlementId: number) {
  selectedEntitlementId.value = entitlementId;
  activeTab.value = 'operations';
}

usePageMotion(sectionRef, [activeTab], {
  directionalTargetRef: tabPanelRef,
  tabOrder: () => availableTabs.value.findIndex((t) => t.value === activeTab.value),
});

watch(
  availableTabs,
  (tabs) => {
    if (tabs.length > 0 && !tabs.some((t) => t.value === activeTab.value)) {
      activeTab.value = tabs[0].value;
    }
  },
  { immediate: true }
);

function handleChanged() {
  masterKey.value += 1;
}
</script>

<template>
  <section ref="sectionRef" class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 ref="headingRef" class="text-[1.75rem] font-bold tracking-tight text-[var(--ink)]">
          Dana &amp; Alokasi
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Kelola dana terikat dan program (GL 21xx), rumus saldo tersedia, komitmen, realisasi pencairan bank, serta LPJ sisa dana.
        </p>
      </div>
    </div>

    <SegmentedControl
      v-if="availableTabs.length > 0"
      v-model="activeTab"
      aria-label="Pilih tab modul dana dan alokasi"
      accent
      :options="availableTabs"
    />

    <div ref="tabPanelRef">
      <FundMasterPanel v-if="activeTab === 'master'" :key="masterKey" />
      <FundAllocationsPanel v-else-if="activeTab === 'allocations'" @changed="handleChanged" />
      <FundOperationsPanel
        v-else-if="activeTab === 'operations'"
        :preselected-entitlement-id="selectedEntitlementId"
        @changed="handleChanged"
        @clear-preselected-entitlement="selectedEntitlementId = null"
      />
      <AllocationPoliciesPanel
        v-else-if="activeTab === 'policies'"
        @changed="handleChanged"
        @realize-entitlement="handleRealizeFromEntitlement"
      />
    </div>
  </section>
</template>
