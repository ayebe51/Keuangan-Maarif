<script setup lang="ts">
import { computed } from 'vue';
import { ArrowRight } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useTheme } from '@/composables/useTheme';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';

const { density, defaultLandingRoute, setDensity, setDefaultLandingRoute } = useTheme();
const { hasAnyPermission } = usePermission();
const tenant = useTenantStore();
const notifications = useNotificationStore();

const landingOptions = computed(() => {
  const candidates = [
    { path: '/dashboard', label: 'Dashboard Eksekutif', perms: ['report.view'] },
    {
      path: '/transactions',
      label: 'Transaksi & Klasifikasi Bank',
      perms: ['bank.view', 'classification.view', 'bank.import'],
    },
    {
      path: '/journals',
      label: 'Approval & Jurnal Umum',
      perms: ['journal.view', 'journal.create', 'journal.approve'],
    },
    { path: '/reports', label: 'Portal 13 Laporan Keuangan', perms: ['report.view'] },
  ];
  return candidates.filter((c) => hasAnyPermission(c.perms));
});

const canViewPeriods = computed(() =>
  hasAnyPermission(['period.manage', 'period.close', 'period.reopen'])
);

const periodStatusMeta = computed<{ tone: 'good' | 'warn' | 'bad' | 'neutral'; label: string }>(() => {
  const status = tenant.activePeriod?.status;
  if (status === 'open') return { tone: 'good', label: 'OPEN' };
  if (status === 'soft_close') return { tone: 'warn', label: 'SOFT CLOSE' };
  if (status === 'closed') return { tone: 'bad', label: 'CLOSED' };
  if (status === 'locked') return { tone: 'bad', label: 'LOCKED' };
  return { tone: 'neutral', label: 'BELUM AKTIF' };
});

function handleLandingChange(event: Event) {
  const val = (event.target as HTMLSelectElement).value;
  setDefaultLandingRoute(val);
  notifications.push('Halaman awal setelah login berhasil disimpan.', 'good');
}

function toggleCompactMode() {
  setDensity(density.value === 'compact' ? 'comfortable' : 'compact');
}
</script>

<template>
  <AppCard class="setcard">
    <div class="row-set">
      <span class="row-set__text">
        <b>Halaman Awal Setelah Login</b>
        <small>
          Menentukan modul tujuan otomatis saat Anda masuk (bila tidak ada tautan redirect khusus).
        </small>
      </span>
      <select
        aria-label="Halaman Awal Setelah Login"
        class="maarif-input !w-auto min-w-[220px]"
        :value="defaultLandingRoute"
        @change="handleLandingChange"
      >
        <option v-for="opt in landingOptions" :key="opt.path" :value="opt.path">
          {{ opt.label }}
        </option>
      </select>
    </div>

    <div class="row-set">
      <span class="row-set__text">
        <b>Mode Baris Tabel Padat (Compact)</b>
        <small>
          Menampilkan lebih banyak baris mutasi rekening koran, jurnal, dan piutang dalam satu layar.
        </small>
      </span>
      <button
        type="button"
        role="switch"
        class="embrix-switch"
        :aria-checked="density === 'compact'"
        aria-label="Mode Baris Tabel Padat"
        @click="toggleCompactMode"
      >
        <i aria-hidden="true" />
      </button>
    </div>

    <div class="row-set">
      <span class="row-set__text">
        <b>Konteks Periode Fiskal Aktif</b>
        <small>
          {{ tenant.activePeriod?.name ?? 'Belum ada periode fiskal aktif' }} · Status akuntansi organisasi aktif.
        </small>
      </span>
      <div class="flex items-center gap-3 shrink-0">
        <StatusPill :tone="periodStatusMeta.tone">
          {{ periodStatusMeta.label }}
        </StatusPill>
        <RouterLink
          v-if="canViewPeriods"
          to="/periods"
          class="inline-flex items-center gap-1 text-[length:var(--fs-sm)] font-semibold text-[var(--accent-text)] hover:underline"
        >
          Kelola Periode
          <ArrowRight class="w-3.5 h-3.5" aria-hidden="true" />
        </RouterLink>
      </div>
    </div>
  </AppCard>
</template>
