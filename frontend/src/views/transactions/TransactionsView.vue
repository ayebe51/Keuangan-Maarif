<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import SegmentedControl, { type SegmentOption } from '@/components/ui/SegmentedControl.vue';
import ImportBatchPanel from '@/components/transactions/ImportBatchPanel.vue';
import BankTransactionPanel from '@/components/transactions/BankTransactionPanel.vue';
import ClassificationQueuePanel from '@/components/transactions/ClassificationQueuePanel.vue';
import ClassificationRulePanel from '@/components/transactions/ClassificationRulePanel.vue';
import { usePermission } from '@/composables/usePermission';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';

const { hasAnyPermission } = usePermission();

const sectionRef = ref<HTMLElement | null>(null);
const tabPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);
useSplitHeading(
  headingRef,
  computed(() => 'Transaksi & Klasifikasi Bank')
);

const availableTabs = computed<SegmentOption[]>(() => {
  const tabs: SegmentOption[] = [];
  if (hasAnyPermission(['bank.view', 'bank.import', 'bank.manage', 'reconciliation.view'])) {
    tabs.push({ value: 'import', label: 'Import Rekening Koran' });
  }
  if (hasAnyPermission(['bank.view', 'reconciliation.view', 'classification.view'])) {
    tabs.push({ value: 'mutations', label: 'Mutasi Bank' });
  }
  if (hasAnyPermission(['classification.view', 'classification.review', 'classification.override'])) {
    tabs.push({ value: 'queue', label: 'Antrean & Saran' });
    tabs.push({ value: 'rules', label: 'Aturan Klasifikasi' });
  }
  return tabs;
});

const activeTab = ref(availableTabs.value[0]?.value ?? 'import');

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
</script>

<template>
  <section ref="sectionRef" class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 ref="headingRef" class="text-[1.75rem] font-bold tracking-tight text-[var(--ink)]">
          Transaksi &amp; Klasifikasi Bank
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Unggah rekening koran BRI, pantau mutasi Debet Bank dan Kredit Bank, serta selesaikan antrean klasifikasi.
        </p>
      </div>
    </div>

    <SegmentedControl
      v-if="availableTabs.length > 0"
      v-model="activeTab"
      aria-label="Pilih tab transaksi dan klasifikasi"
      accent
      :options="availableTabs"
    />

    <div ref="tabPanelRef">
      <ImportBatchPanel v-if="activeTab === 'import'" />
      <BankTransactionPanel v-else-if="activeTab === 'mutations'" />
      <ClassificationQueuePanel v-else-if="activeTab === 'queue'" />
      <ClassificationRulePanel v-else-if="activeTab === 'rules'" />
    </div>
  </section>
</template>
