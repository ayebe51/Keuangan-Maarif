<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import gsap from 'gsap';
import AppCard from '@/components/ui/AppCard.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { formatRupiah, parseMoneyToCents } from '@/composables/useMoney';
import { motionDuration, prefersReducedMotion } from '@/plugins/motion';
import type { CashFlowReportResponse } from '@/types/accounting';

const props = defineProps<{
  cashFlow: CashFlowReportResponse | null;
  loading?: boolean;
  error?: string | null;
}>();

interface ChartBarItem {
  key: string;
  label: string;
  shortLabel: string;
  amount: string;
  absCents: bigint;
  isNegative: boolean;
  heightPct: number;
  toneClass: string;
  dotColor: string;
  itemCount: number;
}

const sectionConfigs = [
  {
    key: 'operating_inflows',
    altKey: 'operating_in',
    label: 'Kas Masuk Operasional',
    shortLabel: 'Masuk Ops',
    toneClass: 'text-[var(--credit-text)]',
    dotColor: 'var(--accent)',
  },
  {
    key: 'operating_outflows',
    altKey: 'operating_out',
    label: 'Kas Keluar Operasional',
    shortLabel: 'Keluar Ops',
    toneClass: 'text-[var(--debit-text)]',
    dotColor: 'var(--bad)',
  },
  {
    key: 'restricted_fund_flows',
    altKey: 'restricted_fund',
    label: 'Arus Dana Terikat (21xx)',
    shortLabel: 'Dana 21xx',
    toneClass: 'text-[var(--warn)]',
    dotColor: 'var(--warn)',
  },
  {
    key: 'inter_account_transfers',
    altKey: 'transfer',
    label: 'Transfer Antar Rekening',
    shortLabel: 'Transfer',
    toneClass: 'text-[var(--ink-2)]',
    dotColor: 'var(--muted)',
  },
] as const;

const activeBarKey = ref<string>('operating_inflows');
const plotRef = ref<HTMLElement | null>(null);

const isTiedToGl = computed(() =>
  Boolean(props.cashFlow?.summary?.is_reconciled_to_gl ?? props.cashFlow?.summary?.is_tied_to_gl ?? false)
);

const openingCashDisplay = computed(
  () => props.cashFlow?.summary?.opening_cash_balance ?? props.cashFlow?.summary?.opening_cash ?? '0.00'
);

const endingCashDisplay = computed(
  () =>
    props.cashFlow?.summary?.gl_ending_cash_balance
    ?? props.cashFlow?.summary?.computed_ending_cash_balance
    ?? props.cashFlow?.summary?.ending_cash
    ?? props.cashFlow?.summary?.gl_ending_cash
    ?? '0.00'
);

const bars = computed<ChartBarItem[]>(() => {
  if (!props.cashFlow) return [];
  const raw = sectionConfigs.map((cfg) => {
    const sec = props.cashFlow?.sections?.[cfg.key] ?? props.cashFlow?.sections?.[cfg.altKey];
    const amount = cfg.key === 'inter_account_transfers'
      ? (sec?.gross_transfer_volume ?? sec?.total ?? '0.00')
      : (sec?.total ?? '0.00');
    const cents = parseMoneyToCents(amount);
    const absCents = cents < 0n ? -cents : cents;
    return {
      ...cfg,
      amount,
      absCents,
      isNegative: cents < 0n,
      itemCount: sec?.items?.length ?? 0,
    };
  });

  let maxCents = 0n;
  for (const row of raw) {
    if (row.absCents > maxCents) maxCents = row.absCents;
  }

  return raw.map((row) => {
    let heightPct = 10;
    if (maxCents > 0n && row.absCents > 0n) {
      // Pure BigInt basis-points computation -> 0 float drift
      const bps = Number((row.absCents * 10000n) / maxCents);
      heightPct = Math.max(12, Math.round(bps / 100));
    }
    return {
      key: row.key,
      label: row.label,
      shortLabel: row.shortLabel,
      amount: row.amount,
      absCents: row.absCents,
      isNegative: row.isNegative,
      heightPct,
      toneClass: row.toneClass,
      dotColor: row.dotColor,
      itemCount: row.itemCount,
    };
  });
});

const selectedBar = computed(() => {
  if (bars.value.length === 0) return null;
  return bars.value.find((b) => b.key === activeBarKey.value) ?? bars.value[0];
});

function animateBarsReveal() {
  const el = plotRef.value;
  if (!el) return;
  const fills = el.querySelectorAll<HTMLElement>('.fb-bar, .fb-hotfill');
  if (fills.length === 0) return;

  if (prefersReducedMotion()) {
    gsap.set(fills, { clipPath: 'inset(0% 0 0 round 10px 10px 4px 4px)' });
    return;
  }

  gsap.fromTo(
    fills,
    { clipPath: 'inset(100% 0 0 round 10px 10px 4px 4px)' },
    {
      clipPath: 'inset(0% 0 0 round 10px 10px 4px 4px)',
      duration: motionDuration(1.1),
      stagger: motionDuration(0.07),
      ease: 'expo.out',
    }
  );
}

watch(
  () => props.cashFlow,
  async (next) => {
    if (!next) return;
    await nextTick();
    animateBarsReveal();
  },
  { immediate: true }
);

function stepBar(delta: number) {
  if (bars.value.length === 0) return;
  const idx = bars.value.findIndex((b) => b.key === activeBarKey.value);
  const current = idx === -1 ? 0 : idx;
  const next = (current + delta + bars.value.length) % bars.value.length;
  activeBarKey.value = bars.value[next].key;
}
</script>

<template>
  <AppCard class="h-full">
    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
      <div>
        <h2 class="text-[length:var(--fs-xl)] font-semibold text-[var(--ink)] tracking-tight">
          Arus Kas Periode
        </h2>
        <p class="text-[length:var(--fs-xs)] text-[var(--muted)] mt-0.5">
          Komposisi arus masuk, keluar, dana terikat, dan transfer antar rekening.
        </p>
      </div>
      <StatusPill v-if="cashFlow" :tone="isTiedToGl ? 'good' : 'warn'">
        {{ isTiedToGl ? 'Sesuai Buku Besar (11xx)' : 'Ada Selisih GL' }}
      </StatusPill>
    </div>

    <div v-if="loading" class="h-[260px] rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

    <div
      v-else-if="error"
      role="alert"
      class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-[length:var(--fs-xs)] font-medium"
    >
      {{ error }}
    </div>

    <div
      v-else-if="!cashFlow"
      class="rounded-xl border border-dashed border-[var(--line-2)] p-6 text-center text-[length:var(--fs-md)] text-[var(--muted)]"
    >
      Data arus kas belum tersedia untuk filter yang dipilih.
    </div>

    <div v-else class="space-y-4">
      <!-- Top Summary Strip -->
      <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
        <div class="maarif-card-sub px-3.5 py-2.5">
          <div class="text-[length:var(--fs-xs)] text-[var(--muted)]">Saldo Awal</div>
          <div class="text-[length:var(--fs-md)] font-bold text-[var(--ink)] font-mono-num mt-0.5">
            {{ formatRupiah(openingCashDisplay) }}
          </div>
        </div>
        <div class="maarif-card-sub px-3.5 py-2.5">
          <div class="text-[length:var(--fs-xs)] text-[var(--muted)]">Perubahan Bersih</div>
          <div
            :class="[
              'text-[length:var(--fs-md)] font-bold font-mono-num mt-0.5',
              parseMoneyToCents(cashFlow.summary.net_cash_change) >= 0n
                ? 'text-[var(--credit-text)]'
                : 'text-[var(--bad)]',
            ]"
          >
            {{ formatRupiah(cashFlow.summary.net_cash_change, { showPlus: true }) }}
          </div>
        </div>
        <div class="maarif-card-sub px-3.5 py-2.5 col-span-2 sm:col-span-1">
          <div class="text-[length:var(--fs-xs)] text-[var(--muted)]">Saldo Akhir</div>
          <div class="text-[length:var(--fs-md)] font-bold text-[var(--ink)] font-mono-num mt-0.5">
            {{ formatRupiah(endingCashDisplay) }}
          </div>
        </div>
      </div>

      <!-- Embrix Plot Area (.fb) -->
      <div
        class="rounded-[14px] bg-[var(--card-2)] ring-1 ring-inset ring-[var(--line)] p-4 space-y-3"
        @keydown.left.prevent="stepBar(-1)"
        @keydown.right.prevent="stepBar(1)"
      >
        <div class="flex flex-wrap items-center justify-between gap-2 text-[length:var(--fs-xs)]">
          <span class="font-semibold text-[var(--ink-2)]">
            {{ selectedBar?.label ?? 'Ringkasan Arus Kas' }}
          </span>
          <span v-if="selectedBar" class="font-mono-num font-bold text-[var(--ink)]">
            {{ formatRupiah(selectedBar.amount) }} ({{ selectedBar.itemCount }} item)
          </span>
        </div>

        <div ref="plotRef" class="relative pt-10 pb-1">
          <!-- Dashed Gridlines -->
          <div
            aria-hidden="true"
            class="absolute inset-x-0 top-10 bottom-7 flex flex-col justify-between pointer-events-none"
          >
            <span class="border-t border-dashed border-[var(--line)]" />
            <span class="border-t border-dashed border-[var(--line)]" />
            <span class="border-t border-dashed border-[var(--line)]" />
            <span class="border-t border-[var(--line-2)]" />
          </div>

          <div
            role="group"
            aria-label="Grafik batang komposisi arus kas periode aktif"
            class="fb-plot relative z-[1] items-end h-[146px]"
          >
            <button
              v-for="bar in bars"
              :key="bar.key"
              type="button"
              :aria-label="`${bar.label}: ${formatRupiah(bar.amount)}`"
              :class="[
                'fb-col flex-1 h-full flex flex-col items-center justify-end gap-2 cursor-pointer bg-transparent border-0 p-0 focus-visible:outline-2',
                bar.isNegative ? 'is-partial' : '',
              ]"
              @mouseenter="activeBarKey = bar.key"
              @focus="activeBarKey = bar.key"
              @click="activeBarKey = bar.key"
            >
              <div class="relative w-full max-w-[68px] flex-1 flex items-end justify-center">
                <!-- Floating Active Tooltip (.fb-tip) -->
                <div
                  v-if="selectedBar?.key === bar.key"
                  class="absolute -top-9 left-1/2 -translate-x-1/2 z-10 px-2.5 py-1 rounded-[9px] bg-[var(--tip)] text-[var(--tip-ink)] shadow-[var(--shadow-lg)] whitespace-nowrap text-[length:var(--fs-xs)] font-bold pointer-events-none"
                >
                  {{ formatRupiah(bar.amount) }}
                </div>

                <!-- Vertical Bar Track -->
                <div
                  class="relative w-full transition-[height] duration-300 ease-[var(--ease)]"
                  :style="{ height: `${bar.heightPct}%` }"
                >
                  <span
                    class="fb-bar"
                    :style="{ clipPath: 'inset(0% 0 0 round 10px 10px 4px 4px)' }"
                    aria-hidden="true"
                  />
                  <span
                    v-if="selectedBar?.key === bar.key"
                    class="fb-hotfill"
                    :style="{ clipPath: 'inset(0% 0 0 round 10px 10px 4px 4px)' }"
                    aria-hidden="true"
                  >
                    <span
                      class="absolute -top-1 left-1/2 -translate-x-1/2 w-2.5 h-2.5 rounded-full bg-white ring-4 ring-[var(--accent)]/40"
                    />
                  </span>
                </div>
              </div>

              <span
                :class="[
                  'text-[length:var(--fs-xs)] font-semibold transition-colors whitespace-nowrap',
                  selectedBar?.key === bar.key ? 'text-[var(--ink)] font-bold' : 'text-[var(--muted)]',
                ]"
              >
                {{ bar.shortLabel }}
              </span>
            </button>
          </div>
        </div>

        <div class="grid sm:grid-cols-2 gap-2 pt-1">
          <button
            v-for="bar in bars"
            :key="`btn-${bar.key}`"
            type="button"
            :aria-pressed="selectedBar?.key === bar.key"
            :class="[
              'flex items-center justify-between gap-2 px-3 py-2 rounded-[10px] text-left text-[length:var(--fs-xs)] transition-colors cursor-pointer ring-1 ring-inset',
              selectedBar?.key === bar.key
                ? 'bg-[var(--card)] ring-[var(--accent-text)]'
                : 'bg-transparent ring-[var(--line)] hover:bg-[var(--card)]',
            ]"
            @click="activeBarKey = bar.key"
            @focus="activeBarKey = bar.key"
          >
            <span class="inline-flex items-center gap-2 min-w-0">
              <span
                class="w-2.5 h-2.5 rounded-full shrink-0"
                :style="{ backgroundColor: bar.dotColor }"
                aria-hidden="true"
              />
              <span class="font-medium text-[var(--ink-2)] truncate">{{ bar.label }}</span>
            </span>
            <span :class="['font-mono-num font-semibold shrink-0', bar.toneClass]">
              {{ formatRupiah(bar.amount) }}
            </span>
          </button>
        </div>
      </div>
    </div>
  </AppCard>
</template>
