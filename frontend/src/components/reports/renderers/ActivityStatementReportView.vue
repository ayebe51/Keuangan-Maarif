<script setup lang="ts">
import { computed } from 'vue';
import { Search } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  ActivityStatementItem,
  ActivityStatementReportPayload,
  DrillDownTargetType,
} from '@/types/reports';

const props = defineProps<{
  report: ActivityStatementReportPayload;
}>();

const emit = defineEmits<{
  drillDown: [targetType: DrillDownTargetType, targetId: number];
}>();

const { formatRupiah, parseMoneyToCents } = useMoney();

function moneyText(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—';
  return formatRupiah(value);
}

function moneyToneClass(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return 'text-[var(--muted)]';
  return parseMoneyToCents(value) < 0n ? 'text-[var(--bad)]' : 'text-[var(--ink)]';
}

const revenueItems = computed<ActivityStatementItem[]>(() => props.report.revenues?.items ?? []);
const expenseItems = computed<ActivityStatementItem[]>(() => props.report.expenses?.items ?? []);

const totalRevenue = computed(() => props.report.revenues?.total ?? props.report.summary?.total_revenue ?? null);
const totalExpense = computed(() => props.report.expenses?.total ?? props.report.summary?.total_expense ?? null);
const surplusDeficit = computed(
  () => props.report.net_assets?.period_surplus_deficit ?? props.report.summary?.surplus_deficit ?? null
);
const openingNetAssets = computed(
  () => props.report.net_assets?.opening_unrestricted_net_assets ?? props.report.summary?.opening_net_assets ?? null
);
const endingNetAssets = computed(
  () => props.report.net_assets?.ending_unrestricted_net_assets ?? props.report.summary?.ending_net_assets ?? null
);

const surplusStatus = computed<'surplus' | 'deficit' | 'breakeven' | 'unknown'>(() => {
  if (surplusDeficit.value === null) return 'unknown';
  const cents = parseMoneyToCents(surplusDeficit.value);
  if (cents > 0n) return 'surplus';
  if (cents < 0n) return 'deficit';
  return 'breakeven';
});

function canDrillAccount(item: ActivityStatementItem): boolean {
  return typeof item.account_id === 'number' && Number.isInteger(item.account_id) && item.account_id > 0;
}
</script>

<template>
  <div class="space-y-5" data-testid="activity-statement-renderer">
    <!-- Header Standard Tag -->
    <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--line)] bg-[var(--card-2)] px-4 py-3">
      <div>
        <p class="text-xs font-semibold text-[var(--ink)]">
          Laporan Aktivitas Yayasan — Perubahan Aset Neto
        </p>
        <p class="text-[11px] text-[var(--muted)]">
          Standar pelaporan: {{ report.standard || 'ISAK 35 (Entitas Berorientasi Nonlaba)' }}
        </p>
      </div>
      <StatusPill
        :tone="
          surplusStatus === 'surplus'
            ? 'good'
            : surplusStatus === 'deficit'
              ? 'bad'
              : 'neutral'
        "
      >
        {{
          surplusStatus === 'surplus'
            ? 'Surplus Periode'
            : surplusStatus === 'deficit'
              ? 'Defisit Periode'
              : surplusStatus === 'breakeven'
                ? 'Impas (Rp 0,00)'
                : 'Belum Tersedia'
        }}
      </StatusPill>
    </div>

    <!-- Summary KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-5 gap-3">
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Total Pendapatan</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(totalRevenue)">
          {{ moneyText(totalRevenue) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Total Beban</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(totalExpense)">
          {{ moneyText(totalExpense) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3.5">
        <p class="text-xs font-medium text-[var(--ink-2)]">Surplus / (Defisit)</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(surplusDeficit)">
          {{ moneyText(surplusDeficit) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Aset Neto Awal</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(openingNetAssets)">
          {{ moneyText(openingNetAssets) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Aset Neto Akhir</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(endingNetAssets)">
          {{ moneyText(endingNetAssets) }}
        </p>
      </div>
    </div>

    <!-- A. PENDAPATAN (4xxx) -->
    <section
      aria-label="Pendapatan Yayasan"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex items-center justify-between gap-2">
        <h3 class="text-sm font-bold text-[var(--ink)]">A. PENDAPATAN YAYASAN (4xxx)</h3>
        <span class="font-mono-num text-xs font-bold" :class="moneyToneClass(totalRevenue)">
          {{ moneyText(totalRevenue) }}
        </span>
      </header>

      <div v-if="revenueItems.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Kode Akun</th>
              <th scope="col">Nama Akun</th>
              <th scope="col">Kelompok</th>
              <th scope="col" class="!text-right">Debit</th>
              <th scope="col" class="!text-right">Kredit</th>
              <th scope="col" class="!text-right">Jumlah</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in revenueItems" :key="item.account_id">
              <td class="font-mono-num text-xs whitespace-nowrap">{{ item.account_code }}</td>
              <td class="text-xs text-[var(--ink)]">
                {{ item.account_name }}
                <span class="text-[11px] text-[var(--muted)] ml-1">({{ item.line_count }} baris)</span>
              </td>
              <td class="text-xs text-[var(--muted)]">{{ item.report_group || '—' }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.debit) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.credit) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.amount)">
                {{ moneyText(item.amount) }}
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="canDrillAccount(item)"
                  variant="ghost"
                  size="sm"
                  @click="emit('drillDown', 'account', item.account_id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else class="p-4 text-xs text-[var(--muted)] italic">
        Belum ada pendapatan tercatat pada periode ini.
      </div>
      <footer class="px-4 py-2.5 bg-[var(--well)] border-t border-[var(--line)] flex items-center justify-between gap-2">
        <span class="text-xs font-bold text-[var(--ink)]">Total Pendapatan</span>
        <span class="font-mono-num text-sm font-bold" :class="moneyToneClass(totalRevenue)">
          {{ moneyText(totalRevenue) }}
        </span>
      </footer>
    </section>

    <!-- B. BEBAN (5xxx) -->
    <section
      aria-label="Beban Yayasan"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex items-center justify-between gap-2">
        <h3 class="text-sm font-bold text-[var(--ink)]">B. BEBAN YAYASAN (5xxx)</h3>
        <span class="font-mono-num text-xs font-bold" :class="moneyToneClass(totalExpense)">
          {{ moneyText(totalExpense) }}
        </span>
      </header>

      <div v-if="expenseItems.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Kode Akun</th>
              <th scope="col">Nama Akun</th>
              <th scope="col">Kelompok</th>
              <th scope="col" class="!text-right">Debit</th>
              <th scope="col" class="!text-right">Kredit</th>
              <th scope="col" class="!text-right">Jumlah</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in expenseItems" :key="item.account_id">
              <td class="font-mono-num text-xs whitespace-nowrap">{{ item.account_code }}</td>
              <td class="text-xs text-[var(--ink)]">
                {{ item.account_name }}
                <span class="text-[11px] text-[var(--muted)] ml-1">({{ item.line_count }} baris)</span>
              </td>
              <td class="text-xs text-[var(--muted)]">{{ item.report_group || '—' }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.debit) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.credit) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.amount)">
                {{ moneyText(item.amount) }}
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="canDrillAccount(item)"
                  variant="ghost"
                  size="sm"
                  @click="emit('drillDown', 'account', item.account_id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else class="p-4 text-xs text-[var(--muted)] italic">
        Belum ada beban tercatat pada periode ini.
      </div>
      <footer class="px-4 py-2.5 bg-[var(--well)] border-t border-[var(--line)] flex items-center justify-between gap-2">
        <span class="text-xs font-bold text-[var(--ink)]">Total Beban</span>
        <span class="font-mono-num text-sm font-bold" :class="moneyToneClass(totalExpense)">
          {{ moneyText(totalExpense) }}
        </span>
      </footer>
    </section>

    <!-- C & D. SURPLUS / DEFISIT & REKONSILIASI ASET NETO -->
    <section
      aria-label="Rekonsiliasi Aset Neto ISAK 35"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">
          C. SURPLUS / (DEFISIT) &amp; REKONSILIASI ASET NETO (ISAK 35)
        </h3>
      </header>
      <div class="p-4 space-y-2.5 text-xs">
        <div class="flex items-center justify-between gap-2">
          <span class="text-[var(--muted)]">Aset Neto Awal Tanpa Pembatasan</span>
          <span class="font-mono-num font-semibold" :class="moneyToneClass(openingNetAssets)">
            {{ moneyText(openingNetAssets) }}
          </span>
        </div>
        <div class="flex items-center justify-between gap-2">
          <span class="text-[var(--muted)]">Surplus / (Defisit) Periode Berjalan (Pendapatan − Beban)</span>
          <span class="font-mono-num font-semibold" :class="moneyToneClass(surplusDeficit)">
            {{ moneyText(surplusDeficit) }}
          </span>
        </div>
        <div class="pt-2.5 border-t border-[var(--line)] flex items-center justify-between gap-2">
          <span class="text-sm font-bold text-[var(--ink)]">Aset Neto Akhir Tanpa Pembatasan</span>
          <span class="font-mono-num text-sm font-bold" :class="moneyToneClass(endingNetAssets)">
            {{ moneyText(endingNetAssets) }}
          </span>
        </div>
      </div>
    </section>
  </div>
</template>
