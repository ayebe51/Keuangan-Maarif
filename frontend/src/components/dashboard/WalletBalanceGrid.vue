<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { Check } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { formatRupiah, parseMoneyToCents } from '@/composables/useMoney';
import { animateSpatialEntrance } from '@/plugins/motion';
import type { DashboardCashAccountItem } from '@/types/accounting';

const props = defineProps<{
  accounts: DashboardCashAccountItem[];
  selectedBankAccountId: number | null;
  loading?: boolean;
}>();

const emit = defineEmits<{
  select: [bankAccountId: number | null];
}>();

const gridRef = ref<HTMLElement | null>(null);

const cardsReady = computed(() => !props.loading && props.accounts.length > 0);

watch(
  cardsReady,
  async (ready) => {
    if (!ready) return;
    await nextTick();
    const tiles = gridRef.value ? (Array.from(gridRef.value.children) as HTMLElement[]) : [];
    animateSpatialEntrance(tiles, 'tile', 0.08);
  },
  { immediate: true }
);

function toggleSelect(bankAccountId: number | null, current: number | null) {
  if (!bankAccountId) return;
  emit('select', current === bankAccountId ? null : bankAccountId);
}

function getBadgeCode(item: DashboardCashAccountItem): string {
  const source = (item.bank_name || item.account_name || 'KAS').trim().toUpperCase();
  const words = source.split(/\s+/).filter(Boolean);
  if (words.length === 1) {
    return words[0].slice(0, 3);
  }
  return words
    .slice(0, 3)
    .map((w) => w[0])
    .join('');
}

function getUnrestrictedRatio(item: DashboardCashAccountItem): number {
  const glCents = parseMoneyToCents(item.gl_cash_balance);
  if (glCents <= 0n) return 0;
  const freeCents = parseMoneyToCents(item.net_unrestricted_cash);
  if (freeCents <= 0n) return 0;
  // Pure BigInt basis-points computation converted strictly at 0..100 integer boundary
  const pct = Number((freeCents * 100n) / glCents);
  return Math.max(0.06, Math.min(1, pct / 100));
}

function getMeterTone(item: DashboardCashAccountItem): string {
  const freeCents = parseMoneyToCents(item.net_unrestricted_cash);
  if (freeCents < 0n) return 'is-bad';
  const ratio = getUnrestrictedRatio(item);
  return ratio < 0.35 ? 'is-warn' : '';
}
</script>

<template>
  <AppCard class="h-full">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
      <div>
        <h2 class="text-[length:var(--fs-xl)] font-semibold text-[var(--ink)] tracking-tight">
          Posisi Rekening Kas &amp; Bank
        </h2>
        <p class="text-[length:var(--fs-xs)] text-[var(--muted)] mt-0.5">
          Pilih salah satu rekening untuk memfilter KPI dan arus kas.
        </p>
      </div>
      <AppButton
        v-if="selectedBankAccountId !== null"
        size="sm"
        variant="ghost"
        @click="emit('select', null)"
      >
        Semua Rekening
      </AppButton>
    </div>

    <div v-if="loading" class="grid sm:grid-cols-2 gap-3" aria-busy="true">
      <div v-for="n in 4" :key="n" class="maarif-card-sub p-4 h-[142px] animate-pulse" />
    </div>

    <div
      v-else-if="accounts.length === 0"
      class="rounded-xl border border-dashed border-[var(--line-2)] p-6 text-center text-[length:var(--fs-md)] text-[var(--muted)]"
    >
      Belum ada rekening kas atau bank aktif pada organisasi ini.
    </div>

    <div v-else ref="gridRef" class="grid sm:grid-cols-2 gap-3">
      <button
        v-for="item in accounts"
        :key="item.account_id"
        type="button"
        :disabled="item.bank_account_id === null"
        :aria-pressed="item.bank_account_id !== null && selectedBankAccountId === item.bank_account_id"
        :class="[
          'wcard text-left',
          item.bank_account_id !== null ? 'is-interactive cursor-pointer' : 'cursor-default',
          item.bank_account_id !== null && selectedBankAccountId === item.bank_account_id
            ? 'is-selected'
            : '',
        ]"
        @click="toggleSelect(item.bank_account_id, selectedBankAccountId)"
      >
        <div class="flex items-start justify-between gap-2">
          <div class="flex items-center gap-2.5 min-w-0">
            <span class="cur-badge" aria-hidden="true">
              {{ getBadgeCode(item) }}
            </span>
            <div class="min-w-0">
              <div class="text-[length:var(--fs-sm)] font-semibold text-[var(--ink)] truncate">
                {{ item.bank_name ? `${item.bank_name}` : item.account_name }}
              </div>
              <div class="text-[length:var(--fs-xs)] text-[var(--muted)] font-mono-num truncate">
                {{ item.account_code }} · {{ item.bank_account_number ?? 'Kas Tunai' }}
              </div>
            </div>
          </div>

          <StatusPill
            v-if="item.bank_account_id !== null && selectedBankAccountId === item.bank_account_id"
            tone="good"
            plain
          >
            <Check class="w-3.5 h-3.5" aria-hidden="true" />
            Aktif
          </StatusPill>
        </div>

        <div class="mt-2 text-[clamp(0.95rem,1.15vw,1.18rem)] font-bold tracking-tight text-[var(--ink)] font-mono-num whitespace-nowrap">
          {{ formatRupiah(item.gl_cash_balance) }}
        </div>

        <span :class="['meter my-1', getMeterTone(item)]" aria-hidden="true">
          <i :style="{ transform: `scaleX(${getUnrestrictedRatio(item)})` }" />
        </span>

        <div class="flex items-center justify-between gap-2 text-[length:var(--fs-xs)] pt-0.5">
          <span class="text-[var(--muted)] truncate">
            Bebas:
            <strong class="font-mono-num text-[var(--credit-text)] font-semibold">
              {{ formatRupiah(item.net_unrestricted_cash) }}
            </strong>
          </span>
          <span
            v-if="parseMoneyToCents(item.restricted_fund_balance) > 0n"
            class="font-mono-num font-semibold text-[var(--warn)] shrink-0"
          >
            21xx: {{ formatRupiah(item.restricted_fund_balance) }}
          </span>
        </div>
      </button>
    </div>
  </AppCard>
</template>
