<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import AuditTrailPanel from '@/components/admin/AuditTrailPanel.vue';
import OrganizationAdminPanel from '@/components/admin/OrganizationAdminPanel.vue';
import UserManagementPanel from '@/components/admin/UserManagementPanel.vue';
import SegmentedControl, { type SegmentOption } from '@/components/ui/SegmentedControl.vue';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';

const { hasAnyPermission, hasPermission, isSuperAdmin } = usePermission();

const sectionRef = ref<HTMLElement | null>(null);
const tabPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);
useSplitHeading(
  headingRef,
  computed(() => 'Pengguna, Organisasi & Audit Trail')
);

const availableTabs = computed<SegmentOption[]>(() => {
  const tabs: SegmentOption[] = [];
  if (hasAnyPermission(['user.view', 'user.create', 'user.update', 'user.assign_role'])) {
    tabs.push({ value: 'users', label: 'Pengguna & Role RBAC' });
  }
  if (isSuperAdmin.value || hasAnyPermission(['organization.view', 'organization.update'])) {
    tabs.push({ value: 'organizations', label: 'Profil Organisasi' });
  }
  if (hasPermission('audit.view')) {
    tabs.push({ value: 'audit', label: 'Audit Trail' });
  }
  return tabs;
});

const activeTab = ref(availableTabs.value[0]?.value ?? 'users');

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
          Pengguna, Organisasi &amp; Audit Trail
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Kelola akun &amp; peran operasional (Ketua, Sekretaris, Staff Keuangan), profil LP Ma'arif NU PCNU Cilacap, dan jejak audit sistem.
        </p>
      </div>
    </div>

    <SegmentedControl
      v-if="availableTabs.length > 0"
      v-model="activeTab"
      aria-label="Pilih tab administrasi dan audit"
      accent
      :options="availableTabs"
    />

    <div ref="tabPanelRef">
      <UserManagementPanel v-if="activeTab === 'users'" />
      <OrganizationAdminPanel v-else-if="activeTab === 'organizations'" />
      <AuditTrailPanel v-else-if="activeTab === 'audit'" />
    </div>
  </section>
</template>
