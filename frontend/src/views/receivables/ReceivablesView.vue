<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import BillingTypesAndTariffsPanel from '@/components/receivables/BillingTypesAndTariffsPanel.vue';
import CreditAndAgingPanel from '@/components/receivables/CreditAndAgingPanel.vue';
import MadrasahPaymentCenterPanel from '@/components/receivables/MadrasahPaymentCenterPanel.vue';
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

// DEC-P214-01: Approved 5-tab structure with Penerimaan Pembayaran Madrasah as primary first tab
const availableTabs = computed<SegmentOption[]>(() => {
  const tabs: SegmentOption[] = [];
  if (hasAnyPermission(['receivable.view', 'receivable.create', 'receivable.allocate', 'report.view', 'audit.view'])) {
    tabs.push({ value: 'payment-center', label: 'Penerimaan Pembayaran' });
    tabs.push({ value: 'invoices', label: 'Daftar Tagihan' });
    tabs.push({ value: 'payments', label: 'Riwayat Pembayaran' });
    tabs.push({ value: 'aging', label: 'Aging & Saldo Kredit' });
    tabs.push({ value: 'tariffs', label: 'Jenis Tagihan & Tarif' });
  }
  return tabs;
});

const activeTab = ref(availableTabs.value[0]?.value ?? 'payment-center');
const lastMutationVersion = ref(0);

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
  // DEC-P214R-04 (B-01): Never force-remount the active tab via :key on @changed.
  // Each panel refreshes its server state in-place while preserving transient UI state
  // (active madrasah, printable confirmation receipt, temporary claim banner), and
  // v-if tab switching mounts sibling tabs fresh when visited.
  lastMutationVersion.value += 1;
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
          Pusat penerimaan pembayaran madrasah, alokasi multi-tagihan atomik, daftar tagihan GL 1210, saldo kredit 2200, aging, dan tarif.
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

    <div ref="tabPanelRef" :data-mutation-version="lastMutationVersion">
      <MadrasahPaymentCenterPanel v-if="activeTab === 'payment-center'" @changed="handleChanged" />
      <ReceivableInvoicesPanel v-else-if="activeTab === 'invoices'" @changed="handleChanged" />
      <PaymentReceiptsAndAllocationsPanel v-else-if="activeTab === 'payments'" @changed="handleChanged" />
      <CreditAndAgingPanel v-else-if="activeTab === 'aging'" />
      <BillingTypesAndTariffsPanel v-else-if="activeTab === 'tariffs'" />
    </div>
  </section>
</template>
