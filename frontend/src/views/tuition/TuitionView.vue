<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import TuitionBillingPanel from '@/components/tuition/TuitionBillingPanel.vue';
import TuitionEnrollmentPanel from '@/components/tuition/TuitionEnrollmentPanel.vue';
import TuitionMasterAndImportPanel from '@/components/tuition/TuitionMasterAndImportPanel.vue';
import TuitionMatrixPanel from '@/components/tuition/TuitionMatrixPanel.vue';
import SegmentedControl, { type SegmentOption } from '@/components/ui/SegmentedControl.vue';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';

const { hasAnyPermission } = usePermission();

const sectionRef = ref<HTMLElement | null>(null);
const tabPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);

useSplitHeading(
  headingRef,
  computed(() => 'Iuran Siswa & BRIVA')
);

const availableTabs = computed<SegmentOption[]>(() => {
  const tabs: SegmentOption[] = [];
  if (hasAnyPermission(['tuition.view', 'report.view'])) {
    tabs.push({ value: 'matrix', label: 'Matriks & Tunggakan' });
  }
  if (hasAnyPermission(['tuition.view', 'tuition.generate_batch', 'tuition.approve'])) {
    tabs.push({ value: 'billing', label: 'Batch Tagihan & BRIVA' });
  }
  if (hasAnyPermission(['tuition.view', 'tuition.manage_enrollment', 'tuition.approve'])) {
    tabs.push({ value: 'enrollments', label: 'Data Siswa Semester' });
  }
  if (hasAnyPermission(['tuition.view', 'tuition.manage_master', 'tuition.manage_enrollment'])) {
    tabs.push({ value: 'master', label: 'Master & Impor Excel' });
  }
  return tabs;
});

const activeTab = ref(availableTabs.value[0]?.value ?? 'matrix');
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
          Iuran Siswa & BRIVA
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Monitoring tunggakan Iuran Siswa Murni vs Afiliasi, batch tagihan GL 1210, ekspor BRI Smart Billing, &amp; data siswa terverifikasi.
        </p>
      </div>
    </div>

    <SegmentedControl
      v-if="availableTabs.length > 0"
      v-model="activeTab"
      aria-label="Pilih tab modul iuran siswa dan BRIVA"
      accent
      :options="availableTabs"
    />

    <div ref="tabPanelRef">
      <TuitionMatrixPanel v-if="activeTab === 'matrix'" :key="refreshKey" />
      <TuitionBillingPanel v-else-if="activeTab === 'billing'" @changed="handleChanged" />
      <TuitionEnrollmentPanel v-else-if="activeTab === 'enrollments'" @changed="handleChanged" />
      <TuitionMasterAndImportPanel v-else-if="activeTab === 'master'" @changed="handleChanged" />
    </div>
  </section>
</template>
