<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import JournalLedgerPanel from '@/components/journals/JournalLedgerPanel.vue';
import PendingPostingPanel from '@/components/journals/PendingPostingPanel.vue';
import TransferQueuePanel from '@/components/journals/TransferQueuePanel.vue';
import UnappliedCashPanel from '@/components/journals/UnappliedCashPanel.vue';
import SegmentedControl, { type SegmentOption } from '@/components/ui/SegmentedControl.vue';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';

const { hasAnyPermission } = usePermission();

const sectionRef = ref<HTMLElement | null>(null);
const tabPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);
useSplitHeading(
  headingRef,
  computed(() => 'Approval & Jurnal Umum')
);

const availableTabs = computed<SegmentOption[]>(() => {
  const tabs: SegmentOption[] = [];
  if (hasAnyPermission(['journal.view', 'journal.approve', 'journal.post', 'journal.review', 'journal.reverse'])) {
    tabs.push({ value: 'pending', label: 'Antrean Posting & Exception' });
    tabs.push({ value: 'transfers', label: 'Review Transfer' });
    tabs.push({ value: 'unapplied', label: 'Titipan Kas (2200)' });
  }
  if (
    hasAnyPermission([
      'journal.view',
      'journal.create',
      'journal.approve',
      'journal.post',
      'journal.reverse',
      'audit.view',
    ])
  ) {
    tabs.push({ value: 'ledger', label: 'Daftar Jurnal Umum' });
  }
  return tabs;
});

const activeTab = ref(availableTabs.value[0]?.value ?? 'pending');
const ledgerRef = ref<{ reload: () => void } | null>(null);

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

function handlePostedOrUpdated() {
  ledgerRef.value?.reload();
}
</script>

<template>
  <section ref="sectionRef" class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 ref="headingRef" class="text-[1.75rem] font-bold tracking-tight text-[var(--ink)]">
          Approval &amp; Jurnal Umum
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Kelola antrean approval Maker-Checker, pairing transfer antar rekening BRI, penyelesaian titipan kas, dan draft jurnal manual.
        </p>
      </div>
    </div>

    <SegmentedControl
      v-if="availableTabs.length > 0"
      v-model="activeTab"
      aria-label="Pilih tab approval dan jurnal"
      accent
      :options="availableTabs"
    />

    <div ref="tabPanelRef">
      <PendingPostingPanel
        v-if="activeTab === 'pending'"
        @posted="handlePostedOrUpdated"
      />
      <TransferQueuePanel
        v-else-if="activeTab === 'transfers'"
        @updated="handlePostedOrUpdated"
      />
      <UnappliedCashPanel
        v-else-if="activeTab === 'unapplied'"
        @resolved="handlePostedOrUpdated"
      />
      <JournalLedgerPanel
        v-else-if="activeTab === 'ledger'"
        ref="ledgerRef"
      />
    </div>
  </section>
</template>
