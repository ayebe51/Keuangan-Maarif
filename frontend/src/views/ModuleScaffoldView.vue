<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import { NAV_ITEMS } from '@/router/navigation';
import { useSplitHeading } from '@/composables/useMotionEffects';
import { animateSpatialEntrance } from '@/plugins/motion';
import { formatRupiah } from '@/composables/useMoney';

const route = useRoute();
const headingRef = ref<HTMLElement | null>(null);
const gridRef = ref<HTMLElement | null>(null);

const moduleMeta = computed(() => {
  return (
    NAV_ITEMS.find((item) => route.path.startsWith(item.to)) ?? {
      id: 'dashboard',
      label: (route.meta.title as string) || 'Dashboard',
      subtitle: 'Fondasi antarmuka LP Ma’arif NU PCNU Cilacap',
      group: 'Utama',
      to: '/dashboard',
      permissions: [],
    }
  );
});

const titleText = computed(() => moduleMeta.value.label);
useSplitHeading(headingRef, titleText);

const filterMode = ref('all');

const sampleColumns: TableColumn[] = [
  { key: 'code', label: 'Referensi', mono: true },
  { key: 'description', label: 'Uraian Transaksi' },
  { key: 'bank_debit', label: 'Debet Bank (Keluar)', align: 'right', mono: true },
  { key: 'bank_credit', label: 'Kredit Bank (Masuk)', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
];

const sampleRows = computed(() => {
  const base = [
    {
      id: 1,
      code: 'TRX-2026-001',
      description: 'Setoran MI Darwata Sindangbarang (Kredit Bank)',
      bank_debit: '0.00',
      bank_credit: '852000.00',
      direction: 'in',
      status: 'Menunggu Implementasi P12.2+',
    },
    {
      id: 2,
      code: 'TRX-2026-002',
      description: 'Biaya Administrasi Bank Giro 308 (Debet Bank)',
      bank_debit: '5539.00',
      bank_credit: '0.00',
      direction: 'out',
      status: 'Siap Integrasi API',
    },
  ];
  if (filterMode.value === 'in') return base.filter((r) => r.direction === 'in');
  if (filterMode.value === 'out') return base.filter((r) => r.direction === 'out');
  return base;
});

onMounted(() => {
  const cards = gridRef.value ? Array.from(gridRef.value.children) as HTMLElement[] : [];
  animateSpatialEntrance(cards, 'card');
});
</script>

<template>
  <section class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 ref="headingRef" class="text-[1.75rem] font-bold tracking-tight text-[var(--ink)]">
          {{ moduleMeta.label }}
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          {{ moduleMeta.subtitle }}
        </p>
      </div>
      <StatusPill tone="gold">Kerangka P12.1 Siap</StatusPill>
    </div>

    <div ref="gridRef" class="grid grid-cols-1 md:grid-cols-3 gap-[var(--gap)]">
      <AppCard variant="hero" footer-label="Buka Laporan Keuangan" footer-to="/reports">
        <div class="text-xs font-semibold text-[var(--accent-ink)] opacity-80">Design System Keuangan Ma'arif</div>
        <div class="text-2xl font-bold tracking-tight mt-2 tabular-nums text-[var(--accent-ink)]">Obsidian &amp; Ember</div>
        <p class="text-xs text-[var(--accent-ink)] opacity-85 mt-2 leading-relaxed">
          Dark Theme default berbingkai Obsidian dengan aksen Ember serta animasi GSAP &amp; AutoAnimate.
        </p>
      </AppCard>

      <AppCard lift footer-label="Ke Approval &amp; Jurnal" footer-to="/journals">
        <div class="text-xs font-semibold text-[var(--muted)]">Presisi Fixed-Point</div>
        <div class="text-2xl font-bold tracking-tight mt-2 tabular-nums text-[var(--ink)]">
          {{ formatRupiah('95123456789012.73') }}
        </div>
        <p class="text-xs text-[var(--muted)] mt-2">
          Format Rupiah berbasis string desimal &amp; BigInt tanpa float.
        </p>
      </AppCard>

      <AppCard lift footer-label="Ke Master Data" footer-to="/master-data">
        <div class="text-xs font-semibold text-[var(--muted)]">Integrasi Modul</div>
        <div class="text-2xl font-bold tracking-tight mt-2 text-[var(--accent-text)]">
          Subfase P12.2–P12.7
        </div>
        <p class="text-xs text-[var(--muted)] mt-2">
          Layar operasional &amp; pelaporan akan dihubungkan secara bertahap pada subfase berikutnya.
        </p>
      </AppCard>
    </div>

    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Pratinjau Tabel Akuntansi Responsif</h2>
          <p class="text-xs text-[var(--muted)]">
            Menggunakan label eksplisit Debet Bank &amp; Kredit Bank (aturan R01/R02).
          </p>
        </div>
        <div class="flex items-center gap-2">
          <SegmentedControl
            v-model="filterMode"
            aria-label="Filter arah transaksi"
            :options="[
              { value: 'all', label: 'Semua' },
              { value: 'in', label: 'Kredit Masuk' },
              { value: 'out', label: 'Debet Keluar' },
            ]"
          />
          <AppButton size="sm" variant="secondary" @click="filterMode = 'all'">Reset</AppButton>
        </div>
      </div>

      <DataTable
        :columns="sampleColumns"
        :rows="sampleRows"
        label="Contoh tabel mutasi bank LP Ma'arif"
      >
        <template #cell-bank_debit="{ value }">
          <span class="font-semibold text-[var(--debit-text)]">{{ formatRupiah(String(value)) }}</span>
        </template>
        <template #cell-bank_credit="{ value }">
          <span class="font-semibold text-[var(--credit-text)]">{{ formatRupiah(String(value)) }}</span>
        </template>
        <template #cell-status="{ value }">
          <StatusPill tone="info">{{ String(value) }}</StatusPill>
        </template>
      </DataTable>
    </AppCard>
  </section>
</template>
