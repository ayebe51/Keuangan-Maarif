<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import BillingTypesAndTariffsPanel from '@/components/receivables/BillingTypesAndTariffsPanel.vue';
import CreditAndAgingPanel from '@/components/receivables/CreditAndAgingPanel.vue';
import PaymentReceiptsAndAllocationsPanel from '@/components/receivables/PaymentReceiptsAndAllocationsPanel.vue';
import ReceivableInvoicesPanel from '@/components/receivables/ReceivableInvoicesPanel.vue';
import SegmentedControl, { type SegmentOption } from '@/components/ui/SegmentedControl.vue';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';

const { hasAnyPermission } = usePermission();

const sectionRef = ref<HTMLElement | null>(null);
const tabPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);
useSplitHeading(
  headingRef,
  computed(() => 'Piutang Madrasah')
);

const availableTabs = computed<SegmentOption[]>(() => {
  const tabs: SegmentOption[] = [];
  if (hasAnyPermission(['receivable.view', 'receivable.create', 'receivable.allocate', 'report.view', 'audit.view'])) {
    tabs.push({ value: 'invoices', label: 'Daftar Tagihan' });
    tabs.push({ value: 'payments', label: 'Pembayaran & Alokasi' });
    tabs.push({ value: 'aging', label: 'Aging & Saldo Kredit' });
    tabs.push({ value: 'tariffs', label: 'Jenis Tagihan & Tarif' });
  }
  return tabs;
});

const activeTab = ref(availableTabs.value[0]?.value ?? 'invoices');
const refreshKey = ref(0);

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
  refreshKey.value += 1;
}
</script>

<template>
  <section ref="sectionRef" class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 ref="headingRef" class="text-[1.75rem] font-bold tracking-tight text-[var(--ink)]">
          Piutang Madrasah
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Kelola tarif iuran madrasah, lifecycle tagihan GL 1210, alokasi pembayaran, saldo kredit 2200, waiver, dan jadwal aging.
        </p>
      </div>
    </div>

    <SegmentedControl
      v-if="availableTabs.length > 0"
      v-model="activeTab"
      aria-label="Pilih tab modul piutang madrasah"
      accent
      :options="availableTabs"
    />

    <div ref="tabPanelRef">
      <ReceivableInvoicesPanel v-if="activeTab === 'invoices'" @changed="handleChanged" />
      <PaymentReceiptsAndAllocationsPanel v-else-if="activeTab === 'payments'" @changed="handleChanged" />
      <CreditAndAgingPanel v-else-if="activeTab === 'aging'" :key="refreshKey" />
      <BillingTypesAndTariffsPanel v-else-if="activeTab === 'tariffs'" />
    </div>
  </section>
</template>
