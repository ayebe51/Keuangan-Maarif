<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import PayrollAttendancePanel from '@/components/payroll/PayrollAttendancePanel.vue';
import PayrollDisbursementPanel from '@/components/payroll/PayrollDisbursementPanel.vue';
import PayrollMasterPanel from '@/components/payroll/PayrollMasterPanel.vue';
import PayrollPwaAdminPanel from '@/components/payroll/PayrollPwaAdminPanel.vue';
import PayrollRunsAndSlipsPanel from '@/components/payroll/PayrollRunsAndSlipsPanel.vue';
import SegmentedControl, { type SegmentOption } from '@/components/ui/SegmentedControl.vue';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';

const { hasAnyPermission } = usePermission();

const sectionRef = ref<HTMLElement | null>(null);
const tabPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);

useSplitHeading(
  headingRef,
  computed(() => 'Absensi & Honor Staff')
);

const availableTabs = computed<SegmentOption[]>(() => {
  const tabs: SegmentOption[] = [];
  if (hasAnyPermission(['payroll.view', 'payroll.generate_run', 'payroll.approve'])) {
    tabs.push({ value: 'runs', label: 'Perhitungan & Slip Honor' });
  }
  if (hasAnyPermission(['payroll.view', 'payroll.generate_run', 'payroll.approve'])) {
    tabs.push({ value: 'disbursements', label: 'Pencairan & Kontrol 2300' });
  }
  if (hasAnyPermission(['payroll.view', 'payroll.manage_attendance', 'payroll.approve'])) {
    tabs.push({ value: 'attendance', label: 'Absensi Harian & Rekap' });
  }
  if (hasAnyPermission(['payroll.view', 'payroll.manage_master', 'payroll.approve'])) {
    tabs.push({ value: 'master', label: 'Master Staff & Skema' });
  }
  if (hasAnyPermission(['payroll.view', 'payroll.manage_devices', 'payroll.approve'])) {
    tabs.push({ value: 'pwa-admin', label: 'Lokasi, QR & Perangkat PWA' });
  }
  return tabs;
});

const activeTab = ref(availableTabs.value[0]?.value ?? 'runs');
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
          Absensi &amp; Honor Staff
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Absensi harian terintegrasi, skema komponen honor, akrual beban 5110 / utang 2300, slip PDF, &amp; pencairan kas/bank.
        </p>
      </div>
    </div>

    <SegmentedControl
      v-if="availableTabs.length > 0"
      v-model="activeTab"
      aria-label="Pilih tab modul absensi dan honor staff"
      accent
      :options="availableTabs"
    />

    <div ref="tabPanelRef">
      <PayrollRunsAndSlipsPanel v-if="activeTab === 'runs'" :key="refreshKey" @changed="handleChanged" />
      <PayrollDisbursementPanel v-else-if="activeTab === 'disbursements'" :key="refreshKey" @changed="handleChanged" />
      <PayrollAttendancePanel v-else-if="activeTab === 'attendance'" :key="refreshKey" @changed="handleChanged" />
      <PayrollMasterPanel v-else-if="activeTab === 'master'" :key="refreshKey" @changed="handleChanged" />
      <PayrollPwaAdminPanel v-else-if="activeTab === 'pwa-admin'" :key="refreshKey" />
    </div>
  </section>
</template>
