<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import {
  AlertTriangle,
  ArrowRight,
  CheckCircle2,
  FileSpreadsheet,
  Landmark,
  RefreshCw,
  Wallet,
} from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import WalletBalanceGrid from '@/components/dashboard/WalletBalanceGrid.vue';
import CashFlowChart from '@/components/dashboard/CashFlowChart.vue';
import { fetchCashFlowReport, fetchDashboardReport } from '@/services/dashboardApi';
import { extractApiError } from '@/services/api';
import { useMoney, parseMoneyToCents } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useCountUp, useSplitHeading } from '@/composables/useMotionEffects';
import { animateSpatialEntrance } from '@/plugins/motion';
import { formatDateId, todayIsoDate } from '@/utils/date';

const tenant = useTenantStore();
const { hasAnyPermission } = usePermission();
const { formatRupiah } = useMoney();

const headingRef = ref<HTMLElement | null>(null);
const kpiGridRef = ref<HTMLElement | null>(null);
const heroCountRef = ref<HTMLElement | null>(null);
useSplitHeading(
  headingRef,
  computed(() => 'Dashboard Eksekutif Keuangan')
);

const selectedPeriodId = ref<number | null>(tenant.activePeriod?.id ?? null);
const asOfDate = ref<string>(tenant.activePeriod?.end_date ?? todayIsoDate());
const selectedBankAccountId = ref<number | null>(null);

watch(
  () => tenant.activePeriod,
  (period) => {
    if (period && selectedPeriodId.value === null) {
      selectedPeriodId.value = period.id;
      asOfDate.value = period.end_date;
    }
  }
);

function handlePeriodChange(event: Event) {
  const raw = (event.target as HTMLSelectElement).value;
  if (!raw) {
    selectedPeriodId.value = null;
    return;
  }
  const id = Number(raw);
  selectedPeriodId.value = id;
  const matched = tenant.fiscalPeriods.find((p) => p.id === id);
  if (matched) {
    asOfDate.value = matched.end_date;
  }
}

const queryParams = computed(() => ({
  fiscal_period_id: selectedPeriodId.value,
  as_of_date: asOfDate.value || null,
  bank_account_id: selectedBankAccountId.value,
}));

const dashboardQuery = useQuery({
  queryKey: computed(() => ['dashboard-report', tenant.activeOrganizationId, queryParams.value]),
  queryFn: () => fetchDashboardReport(queryParams.value),
});

const cashFlowQuery = useQuery({
  queryKey: computed(() => ['dashboard-cash-flow', tenant.activeOrganizationId, queryParams.value]),
  queryFn: () => fetchCashFlowReport(queryParams.value),
});

const dashboard = computed(() => dashboardQuery.data.value ?? null);
const dashboardError = computed(() =>
  dashboardQuery.error.value ? extractApiError(dashboardQuery.error.value).message : null
);
const cashFlowError = computed(() =>
  cashFlowQuery.error.value ? extractApiError(cashFlowQuery.error.value).message : null
);

const cashBridge = computed(() => {
  const pos = dashboard.value?.cash_position;
  if (!pos) return null;

  const isBankFiltered = Boolean(pos.is_bank_filtered || selectedBankAccountId.value !== null);
  const unrestrictedCents = parseMoneyToCents(pos.total_unrestricted_cash);
  const historicalFundsStr = pos.historical_restricted_funds_21xx ?? '0.00';
  const activeFundsStr = pos.active_program_restricted_funds_21xx ?? pos.total_restricted_funds_21xx;
  const spendableStr = pos.spendable_free_cash ?? (unrestrictedCents > 0n ? pos.total_unrestricted_cash : '0.00');

  let cashAfterActiveStr = pos.cash_after_active_programs;
  if (cashAfterActiveStr === undefined) {
    const cashCents = parseMoneyToCents(pos.total_cash_and_bank_gl);
    const activeCents = parseMoneyToCents(activeFundsStr);
    const unappliedCents = parseMoneyToCents(pos.total_unapplied_cash_2200);
    const remCents = cashCents - activeCents - unappliedCents;
    const sign = remCents < 0n ? '-' : '';
    const abs = remCents < 0n ? -remCents : remCents;
    cashAfterActiveStr = `${sign}${abs / 100n}.${String(abs % 100n).padStart(2, '0')}`;
  }

  const cashAfterActiveCents = parseMoneyToCents(cashAfterActiveStr);
  const status =
    pos.liquidity_status ??
    (isBankFiltered
      ? 'BANK_FILTERED'
      : unrestrictedCents > 0n
        ? 'SURPLUS_AVAILABLE'
        : cashAfterActiveCents > 0n
          ? 'COVERED_ACTIVE_ONLY'
          : 'TIGHT_DEFICIT');

  const tone: 'good' | 'warn' | 'bad' =
    status === 'SURPLUS_AVAILABLE'
      ? 'good'
      : status === 'TIGHT_DEFICIT'
        ? 'bad'
        : 'warn';

  const statusMeta = {
    SURPLUS_AVAILABLE: { label: 'Aman Digunakan', pillTone: 'good' as const },
    COVERED_ACTIVE_ONLY: { label: 'Terikat Kewajiban', pillTone: 'warn' as const },
    TIGHT_DEFICIT: { label: 'Defisit Likuiditas', pillTone: 'bad' as const },
    BANK_FILTERED: { label: 'Filter Rekening Aktif', pillTone: 'info' as const },
  }[status];

  return {
    isBankFiltered,
    unrestrictedCents,
    historicalFundsStr,
    hasHistoricalFunds: parseMoneyToCents(historicalFundsStr) !== 0n,
    activeFundsStr,
    spendableStr,
    cashAfterActiveStr,
    cashAfterActiveCents,
    netEconomicStr: pos.net_economic_liquidity_with_ar_and_bon ?? null,
    employeeAdvancesStr: pos.employee_advances_1220_kasbon ?? null,
    status,
    tone,
    statusMeta,
  };
});

useCountUp(
  heroCountRef,
  computed(() => dashboard.value?.cash_position.total_cash_and_bank_gl ?? '0.00'),
  { delay: 0.1 }
);

const recentColumns: TableColumn[] = [
  { key: 'entry_date', label: 'Tanggal' },
  { key: 'entry_number', label: 'No. Jurnal', mono: true },
  { key: 'entry_type', label: 'Tipe' },
  { key: 'description', label: 'Uraian Transaksi' },
  { key: 'status', label: 'Status' },
  { key: 'total_amount', label: 'Nominal', align: 'right', mono: true },
];

const entryTypeLabels: Record<string, string> = {
  opening_balance: 'Saldo Awal',
  payment: 'Pembayaran',
  receipt: 'Penerimaan',
  adjustment: 'Penyesuaian',
  reversal: 'Pembalikan',
};

const statusMap: Record<string, { label: string; tone: 'good' | 'warn' | 'bad' | 'info' | 'neutral' }> = {
  posted: { label: 'Posted', tone: 'good' },
  reversed: { label: 'Reversed', tone: 'warn' },
  draft: { label: 'Draft', tone: 'neutral' },
};

const actionQueues = computed(() => {
  const q = dashboard.value?.operational_queues;
  if (!q) return [];
  return [
    {
      label: 'Mutasi belum diklasifikasi',
      count: q.unclassified_bank_transactions_count,
      to: '/transactions',
      visible: hasAnyPermission(['bank.view', 'classification.view']),
    },
    {
      label: 'Mutasi belum direkonsiliasi',
      count: q.unreconciled_bank_transactions_count,
      to: '/reconciliations',
      visible: hasAnyPermission(['reconciliation.view']),
    },
    {
      label: 'Draft jurnal menunggu posting',
      count: q.draft_journal_entries_count,
      to: '/journals',
      visible: hasAnyPermission(['journal.view', 'journal.approve']),
    },
    {
      label: 'Alokasi dana menunggu approval',
      count: q.pending_fund_allocations_count,
      to: '/funds',
      visible: hasAnyPermission(['fund.view', 'fund.approve']),
    },
  ];
});

function refreshAll() {
  dashboardQuery.refetch();
  cashFlowQuery.refetch();
}

let entrancePlayed = false;
watch(
  dashboard,
  async (val) => {
    if (!val || entrancePlayed) return;
    entrancePlayed = true;
    await nextTick();
    const cards = kpiGridRef.value ? (Array.from(kpiGridRef.value.children) as HTMLElement[]) : [];
    animateSpatialEntrance(cards, 'card');
  },
  { immediate: true }
);
</script>

<template>
  <section class="space-y-5">
    <!-- Page Header + Filter Controls -->
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 ref="headingRef" class="text-[length:var(--fs-3xl)] font-semibold tracking-tight text-[var(--ink)]">
          Dashboard Eksekutif Keuangan
        </h1>
        <p class="text-[length:var(--fs-md)] text-[var(--muted)] mt-1">
          Posisi kas riil, kinerja periode, piutang madrasah, dan status integritas buku besar.
        </p>
      </div>

      <div class="flex flex-wrap items-end gap-2.5">
        <div v-if="tenant.fiscalPeriods.length > 0" class="space-y-1">
          <label for="dash-period" class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
            Periode Fiskal
          </label>
          <select
            id="dash-period"
            :value="selectedPeriodId ?? ''"
            class="maarif-input !min-h-[38px] !text-[length:var(--fs-xs)] w-[170px]"
            @change="handlePeriodChange"
          >
            <option value="">Semua Periode</option>
            <option v-for="p in tenant.fiscalPeriods" :key="p.id" :value="p.id">
              {{ p.name }}
            </option>
          </select>
        </div>

        <div class="space-y-1">
          <label for="dash-asof" class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
            Posisi Per Tanggal
          </label>
          <input
            id="dash-asof"
            v-model="asOfDate"
            type="date"
            class="maarif-input !min-h-[38px] !text-[length:var(--fs-xs)] w-[152px]"
          />
        </div>

        <AppButton
          size="sm"
          variant="secondary"
          :loading="dashboardQuery.isFetching.value || cashFlowQuery.isFetching.value"
          @click="refreshAll"
        >
          <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
          Muat Ulang
        </AppButton>
      </div>
    </div>

    <!-- Error State -->
    <div
      v-if="dashboardError"
      role="alert"
      class="maarif-card p-5 border border-[var(--bad)]/30 bg-[var(--bad-soft)]/50 flex flex-wrap items-center justify-between gap-3"
    >
      <div class="flex items-start gap-3">
        <AlertTriangle class="w-5 h-5 text-[var(--bad)] shrink-0 mt-0.5" aria-hidden="true" />
        <div>
          <p class="text-[length:var(--fs-md)] font-semibold text-[var(--bad)]">Gagal memuat ringkasan dashboard</p>
          <p class="text-[length:var(--fs-xs)] text-[var(--ink-2)] mt-0.5">{{ dashboardError }}</p>
        </div>
      </div>
      <AppButton size="sm" variant="secondary" @click="refreshAll">Coba Lagi</AppButton>
    </div>

    <!-- Loading Skeleton -->
    <div
      v-else-if="dashboardQuery.isLoading.value && !dashboard"
      class="grid grid-cols-1 lg:grid-cols-3 gap-[var(--gap)]"
      aria-busy="true"
    >
      <div v-for="n in 3" :key="n" class="maarif-card p-5 h-[220px] animate-pulse" />
    </div>

    <!-- Main Executive Content -->
    <template v-else-if="dashboard">
      <!-- 3 Embrix Top KPI Cards -->
      <div ref="kpiGridRef" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-[var(--gap)]">
        <!-- Card 1: Embrix Featured Ember Hero Card (Dark Espresso Ink #1a0d06 + Grid Shimmer) -->
        <AppCard variant="hero" footer-label="Buka Laporan Keuangan" footer-to="/reports" class="sm:col-span-2 lg:col-span-1">
          <div class="flex items-center justify-between gap-2.5">
            <div class="flex items-center gap-2.5 min-w-0">
              <span class="acct-ico" aria-hidden="true">
                <Landmark class="w-[18px] h-[18px]" />
              </span>
              <span class="text-[length:var(--fs-sm)] font-semibold text-[var(--accent-ink)] opacity-85 truncate">
                Total Kas &amp; Bank (GL 11xx)
              </span>
            </div>
            <span class="hero-chip shrink-0">
              {{ dashboard.cash_position.is_tied_to_gl ? 'Tied GL' : 'Selisih GL' }}
            </span>
          </div>

          <div
            ref="heroCountRef"
            class="text-[clamp(1.65rem,2.4vw,2rem)] font-bold tracking-tight mt-3.5 font-mono-num text-[var(--accent-ink)] leading-[1.08]"
          >
            {{ formatRupiah(dashboard.cash_position.total_cash_and_bank_gl) }}
          </div>

          <div class="mt-4 pt-3 border-t border-[#1a0d06]/15 space-y-1.5 text-[length:var(--fs-xs)] text-[var(--accent-ink)]">
            <div class="flex items-center justify-between gap-2">
              <span class="opacity-80">Dana Terikat Aktif (2024–2026)</span>
              <span class="font-mono-num font-bold">
                {{ formatRupiah(cashBridge?.activeFundsStr ?? dashboard.cash_position.total_restricted_funds_21xx) }}
              </span>
            </div>
            <div v-if="cashBridge?.hasHistoricalFunds" class="flex items-center justify-between gap-2">
              <span class="opacity-80">Dana Terikat Historis (2016–2025)</span>
              <span class="font-mono-num font-bold">
                {{ formatRupiah(cashBridge.historicalFundsStr) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="opacity-80">Titipan / Unapplied (2200)</span>
              <span class="font-mono-num font-bold">
                {{ formatRupiah(dashboard.cash_position.total_unapplied_cash_2200) }}
              </span>
            </div>
          </div>
        </AppCard>

        <!-- Card 2: Highlight Card — Uang yang Bisa Dipakai Lembaga -->
        <AppCard
          lift
          :highlight-tone="cashBridge?.tone ?? 'warn'"
          footer-label="Buka Rincian Kas Riil"
          footer-to="/reports?report=real-cash-breakdown"
        >
          <div class="flex items-center justify-between gap-2.5">
            <div class="flex items-center gap-2.5 min-w-0">
              <span class="acct-ico" aria-hidden="true">
                <Wallet class="w-[18px] h-[18px]" />
              </span>
              <span class="text-[length:var(--fs-sm)] font-semibold text-[var(--ink-2)] truncate">
                Kas Bebas Siap Pakai
              </span>
            </div>
            <StatusPill :tone="cashBridge?.statusMeta.pillTone ?? 'warn'">
              {{ cashBridge?.statusMeta.label ?? 'Terikat Kewajiban' }}
            </StatusPill>
          </div>

          <div
            :class="[
              'text-[clamp(1.65rem,2.4vw,2rem)] font-bold tracking-tight mt-3.5 font-mono-num leading-[1.08]',
              cashBridge?.status === 'SURPLUS_AVAILABLE'
                ? 'text-[var(--good)]'
                : cashBridge?.status === 'TIGHT_DEFICIT'
                  ? 'text-[var(--bad)]'
                  : 'text-[var(--ink)]',
            ]"
          >
            {{ formatRupiah(cashBridge?.spendableStr ?? '0.00') }}
          </div>
          <p class="text-[length:var(--fs-xs)] text-[var(--muted)] mt-1">
            <template v-if="cashBridge?.isBankFiltered">
              Filter 1 rekening aktif — klik Semua Rekening untuk Kas Bebas penuh lembaga.
            </template>
            <template v-else-if="cashBridge?.status === 'SURPLUS_AVAILABLE'">
              Dana bebas aman digunakan untuk kebutuhan operasional lembaga.
            </template>
            <template v-else-if="cashBridge?.status === 'COVERED_ACTIVE_ONLY'">
              Kebutuhan program 2024–2026 terpenuhi; kas bebas tertahan kewajiban historis &amp; piutang.
            </template>
            <template v-else>
              Saldo kas saat ini belum mencukupi kewajiban kegiatan aktif berjalan.
            </template>
          </p>

          <div class="mt-3.5 pt-2.5 border-t border-[var(--line)] space-y-1.5 text-[length:var(--fs-xs)]">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Posisi Kas Bebas (Neto)</span>
              <span
                :class="[
                  'font-mono-num font-bold',
                  (cashBridge?.unrestrictedCents ?? 0n) >= 0n ? 'text-[var(--credit-text)]' : 'text-[var(--bad)]',
                ]"
              >
                {{ formatRupiah(dashboard.cash_position.total_unrestricted_cash) }}
              </span>
            </div>
            <div v-if="!cashBridge?.isBankFiltered" class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Sisa Kas Setelah Program Aktif</span>
              <span
                :class="[
                  'font-mono-num font-bold',
                  (cashBridge?.cashAfterActiveCents ?? 0n) >= 0n ? 'text-[var(--credit-text)]' : 'text-[var(--bad)]',
                ]"
              >
                {{ formatRupiah(cashBridge?.cashAfterActiveStr ?? '0.00', { showPlus: true }) }}
              </span>
            </div>
            <div v-if="cashBridge && cashBridge.netEconomicStr !== null" class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Proyeksi Likuiditas (+ Piutang &amp; Bon)</span>
              <span
                :class="[
                  'font-mono-num font-semibold',
                  parseMoneyToCents(cashBridge.netEconomicStr) >= 0n ? 'text-[var(--credit-text)]' : 'text-[var(--bad)]',
                ]"
              >
                {{ formatRupiah(cashBridge.netEconomicStr, { showPlus: true }) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Surplus / Defisit Periode</span>
              <span
                :class="[
                  'font-mono-num font-bold',
                  parseMoneyToCents(dashboard.period_performance.period_surplus_deficit) >= 0n
                    ? 'text-[var(--credit-text)]'
                    : 'text-[var(--bad)]',
                ]"
              >
                {{ formatRupiah(dashboard.period_performance.period_surplus_deficit, { showPlus: true }) }}
              </span>
            </div>
          </div>
        </AppCard>

        <!-- Card 3: Receivables KPI & Operational Action Queues -->
        <AppCard lift footer-label="Kelola Piutang Madrasah" footer-to="/receivables">
          <div class="flex items-center justify-between gap-2.5">
            <div class="flex items-center gap-2.5 min-w-0">
              <span class="acct-ico" aria-hidden="true">
                <FileSpreadsheet class="w-[18px] h-[18px]" />
              </span>
              <span class="text-[length:var(--fs-sm)] font-semibold text-[var(--muted)] truncate">
                Piutang Madrasah &amp; Antrean
              </span>
            </div>
            <StatusPill :tone="dashboard.receivables_kpi.reconciliation_status === 'BALANCED' ? 'good' : 'warn'">
              {{ dashboard.receivables_kpi.outstanding_invoices_count }} Faktur
            </StatusPill>
          </div>

          <div class="text-[clamp(1.65rem,2.4vw,2rem)] font-bold tracking-tight mt-3.5 text-[var(--ink)] font-mono-num leading-[1.08]">
            {{ formatRupiah(dashboard.receivables_kpi.total_outstanding_amount) }}
          </div>
          <div class="text-[length:var(--fs-xs)] text-[var(--muted)] mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5">
            <span>
              Jatuh tempo:
              <span class="font-mono-num font-semibold text-[var(--warn)]">
                {{ formatRupiah(dashboard.receivables_kpi.total_overdue_amount) }}
              </span>
            </span>
            <span v-if="cashBridge?.employeeAdvancesStr && parseMoneyToCents(cashBridge.employeeAdvancesStr) > 0n">
              Bon (1220):
              <span class="font-mono-num font-semibold text-[var(--ink)]">
                {{ formatRupiah(cashBridge.employeeAdvancesStr) }}
              </span>
            </span>
          </div>

          <ul class="mt-3 pt-2.5 border-t border-[var(--line)] space-y-1.5 text-[length:var(--fs-xs)]">
            <li
              v-for="queue in actionQueues"
              :key="queue.label"
              class="flex items-center justify-between gap-2"
            >
              <RouterLink
                v-if="queue.visible"
                :to="queue.to"
                class="text-[var(--ink-2)] hover:text-[var(--accent-text)] inline-flex items-center gap-1 truncate transition-colors"
              >
                <span class="truncate">{{ queue.label }}</span>
                <ArrowRight class="w-3 h-3 shrink-0" aria-hidden="true" />
              </RouterLink>
              <span v-else class="text-[var(--muted)] truncate">{{ queue.label }}</span>
              <span
                :class="[
                  'font-mono-num font-bold px-2 py-0.5 rounded-md',
                  queue.count > 0 ? 'bg-[var(--warn-soft)] text-[var(--warn)]' : 'bg-[var(--card-2)] text-[var(--muted)]',
                ]"
              >
                {{ queue.count }}
              </span>
            </li>
          </ul>
        </AppCard>
      </div>

      <!-- Ledger Integrity Bar -->
      <AppCard>
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div class="flex items-center gap-2.5">
            <CheckCircle2
              v-if="dashboard.integrity_status.all_ledgers_healthy"
              class="w-5 h-5 text-[var(--good)] shrink-0"
              aria-hidden="true"
            />
            <AlertTriangle
              v-else
              class="w-5 h-5 text-[var(--warn)] shrink-0"
              aria-hidden="true"
            />
            <div>
              <h2 class="text-[length:var(--fs-lg)] font-semibold text-[var(--ink)]">
                Integritas Buku Besar &amp; Subledger
              </h2>
              <p class="text-[length:var(--fs-xs)] text-[var(--muted)]">
                Posisi per {{ formatDateId(dashboard.as_of_date) }}
              </p>
            </div>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <StatusPill :tone="dashboard.integrity_status.balance_sheet_balanced ? 'good' : 'bad'">
              Neraca: {{ dashboard.integrity_status.balance_sheet_balanced ? 'Seimbang' : 'Selisih' }}
            </StatusPill>
            <StatusPill :tone="dashboard.integrity_status.real_cash_tied_to_gl ? 'good' : 'bad'">
              Kas Riil GL 11xx: {{ dashboard.integrity_status.real_cash_tied_to_gl ? 'Cocok' : 'Selisih' }}
            </StatusPill>
            <StatusPill
              :tone="dashboard.integrity_status.receivable_subledger_status === 'BALANCED' ? 'good' : 'warn'"
            >
              Piutang 1210: {{ dashboard.integrity_status.receivable_subledger_status }}
            </StatusPill>
            <StatusPill
              :tone="dashboard.integrity_status.fund_subledger_status === 'BALANCED' ? 'good' : 'warn'"
            >
              Dana 21xx: {{ dashboard.integrity_status.fund_subledger_status }}
            </StatusPill>
          </div>
        </div>

        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mt-4 pt-3.5 border-t border-[var(--line)] text-[length:var(--fs-xs)]">
          <div class="maarif-card-sub px-3 py-2">
            <span class="block text-[var(--muted)]">Total Aset (Neraca)</span>
            <span class="font-mono-num font-bold text-[length:var(--fs-md)] text-[var(--ink)]">
              {{ formatRupiah(dashboard.financial_position.total_assets) }}
            </span>
          </div>
          <div class="maarif-card-sub px-3 py-2">
            <span class="block text-[var(--muted)]">Pendapatan Periode</span>
            <span class="font-mono-num font-bold text-[length:var(--fs-md)] text-[var(--credit-text)]">
              {{ formatRupiah(dashboard.period_performance.period_revenue) }}
            </span>
          </div>
          <div class="maarif-card-sub px-3 py-2">
            <span class="block text-[var(--muted)]">Beban Periode</span>
            <span class="font-mono-num font-bold text-[length:var(--fs-md)] text-[var(--debit-text)]">
              {{ formatRupiah(dashboard.period_performance.period_expense) }}
            </span>
          </div>
          <div class="maarif-card-sub px-3 py-2">
            <span class="block text-[var(--muted)]">Aset Neto Akhir (Ekuitas)</span>
            <span
              :class="[
                'font-mono-num font-bold text-[length:var(--fs-md)]',
                parseMoneyToCents(dashboard.financial_position.total_equity) >= 0n
                  ? 'text-[var(--credit-text)]'
                  : 'text-[var(--bad)]',
              ]"
            >
              {{ formatRupiah(dashboard.financial_position.total_equity) }}
            </span>
          </div>
        </div>
      </AppCard>

      <!-- Wallets 2x2 + Cash Flow Chart -->
      <div class="grid grid-cols-1 xl:grid-cols-12 gap-[var(--gap)]">
        <div class="xl:col-span-5">
          <WalletBalanceGrid
            :accounts="dashboard.cash_position.by_cash_account"
            :selected-bank-account-id="selectedBankAccountId"
            :loading="dashboardQuery.isFetching.value && !dashboard"
            @select="(id) => (selectedBankAccountId = id)"
          />
        </div>
        <div class="xl:col-span-7">
          <CashFlowChart
            :cash-flow="cashFlowQuery.data.value ?? null"
            :loading="cashFlowQuery.isLoading.value"
            :error="cashFlowError"
          />
        </div>
      </div>

      <!-- Recent Posted Journals -->
      <AppCard>
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
          <div>
            <h2 class="text-[length:var(--fs-xl)] font-semibold text-[var(--ink)] tracking-tight">
              Aktivitas Jurnal Terposting Terkini
            </h2>
            <p class="text-[length:var(--fs-xs)] text-[var(--muted)]">
              5 entri jurnal terbaru yang sudah diposting ke buku besar.
            </p>
          </div>
          <RouterLink
            v-if="hasAnyPermission(['journal.view'])"
            to="/journals"
            class="text-[length:var(--fs-xs)] font-semibold text-[var(--accent-text)] hover:underline inline-flex items-center gap-1"
          >
            Lihat Semua Jurnal
            <ArrowRight class="w-3.5 h-3.5" aria-hidden="true" />
          </RouterLink>
        </div>

        <DataTable
          :columns="recentColumns"
          :rows="dashboard.recent_posted_journals as unknown as Record<string, unknown>[]"
          label="Daftar jurnal terposting terkini"
          empty-text="Belum ada jurnal terposting pada periode atau rekening yang dipilih."
        >
          <template #cell-entry_date="{ value }">
            <span class="whitespace-nowrap">{{ formatDateId(value as string | null) }}</span>
          </template>
          <template #cell-entry_type="{ value }">
            <span>{{ entryTypeLabels[String(value)] ?? String(value) }}</span>
          </template>
          <template #cell-status="{ value }">
            <StatusPill :tone="statusMap[String(value)]?.tone ?? 'neutral'">
              {{ statusMap[String(value)]?.label ?? String(value) }}
            </StatusPill>
          </template>
          <template #cell-total_amount="{ value }">
            <span class="font-semibold text-[var(--ink)]">
              {{ formatRupiah(value as string) }}
            </span>
          </template>
        </DataTable>
      </AppCard>
    </template>
  </section>
</template>
