<script setup lang="ts">
import { computed } from 'vue';
import { CheckCircle2, HelpCircle, Search, ShieldAlert } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  BalanceSheetAccountItem,
  BalanceSheetReportPayload,
  DrillDownTargetType,
} from '@/types/reports';

const props = defineProps<{
  report: BalanceSheetReportPayload;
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

const cashAndBankItems = computed<BalanceSheetAccountItem[]>(
  () => props.report.assets?.cash_and_bank?.items ?? []
);
const receivableItems = computed<BalanceSheetAccountItem[]>(
  () => props.report.assets?.receivables?.items ?? []
);
const otherAssetItems = computed<BalanceSheetAccountItem[]>(
  () => props.report.assets?.other_assets?.items ?? []
);

const restrictedFundItems = computed<BalanceSheetAccountItem[]>(
  () => props.report.liabilities?.restricted_funds?.items ?? []
);
const unappliedCashItems = computed<BalanceSheetAccountItem[]>(
  () => props.report.liabilities?.unapplied_cash?.items ?? []
);
const otherLiabilityItems = computed<BalanceSheetAccountItem[]>(
  () => props.report.liabilities?.other_liabilities?.items ?? []
);

const equityItems = computed<BalanceSheetAccountItem[]>(
  () => props.report.equity?.items ?? []
);

const totalAssets = computed(() => props.report.summary?.total_assets ?? props.report.assets?.total_assets ?? null);
const totalLiabilities = computed(
  () => props.report.summary?.total_liabilities ?? props.report.liabilities?.total_liabilities ?? null
);
const totalEquity = computed(() => props.report.summary?.total_equity ?? props.report.equity?.total_equity ?? null);
const totalLiabilitiesAndEquity = computed(
  () => props.report.summary?.total_liabilities_and_equity ?? null
);
const variance = computed(() => props.report.summary?.variance ?? null);

type BalanceVerificationState = 'balanced' | 'unbalanced' | 'unverifiable';

const balanceVerification = computed<BalanceVerificationState>(() => {
  const flag = props.report.summary?.is_balanced;
  if (flag === true) return 'balanced';
  if (flag === false) return 'unbalanced';
  return 'unverifiable';
});

const hasAnyAccountRows = computed(
  () =>
    cashAndBankItems.value.length > 0 ||
    receivableItems.value.length > 0 ||
    otherAssetItems.value.length > 0 ||
    restrictedFundItems.value.length > 0 ||
    unappliedCashItems.value.length > 0 ||
    otherLiabilityItems.value.length > 0 ||
    equityItems.value.length > 0
);

function canDrillAccount(item: BalanceSheetAccountItem): boolean {
  return typeof item.account_id === 'number' && Number.isInteger(item.account_id) && item.account_id > 0;
}
</script>

<template>
  <div class="space-y-5" data-testid="balance-sheet-renderer">
    <!-- Top Equation & Balance Verification Banner -->
    <div
      role="status"
      :class="[
        'rounded-xl border p-4 flex flex-wrap items-center justify-between gap-3',
        balanceVerification === 'balanced'
          ? 'border-[var(--good)]/30 bg-[var(--good-soft)]'
          : balanceVerification === 'unbalanced'
            ? 'border-[var(--bad)]/35 bg-[var(--bad-soft)]'
            : 'border-[var(--line)] bg-[var(--card-2)]',
      ]"
    >
      <div class="flex items-start gap-2.5">
        <CheckCircle2
          v-if="balanceVerification === 'balanced'"
          :size="18"
          class="text-[var(--good)] shrink-0 mt-0.5"
        />
        <ShieldAlert
          v-else-if="balanceVerification === 'unbalanced'"
          :size="18"
          class="text-[var(--bad)] shrink-0 mt-0.5"
        />
        <HelpCircle v-else :size="18" class="text-[var(--muted)] shrink-0 mt-0.5" />
        <div class="space-y-0.5">
          <p class="text-xs font-semibold text-[var(--ink)]">
            Verifikasi Persamaan Akuntansi: Total Aset = Total Liabilitas + Total Aset Neto
          </p>
          <p class="text-xs text-[var(--ink-2)] font-mono-num">
            {{ moneyText(totalAssets) }} = {{ moneyText(totalLiabilities) }} + {{ moneyText(totalEquity) }}
            <span v-if="totalLiabilitiesAndEquity !== null">
              ({{ moneyText(totalLiabilitiesAndEquity) }})
            </span>
          </p>
          <p v-if="report.as_of_date" class="text-[11px] text-[var(--muted)]">
            Posisi per tanggal: <span class="font-mono-num font-medium">{{ report.as_of_date }}</span>
          </p>
        </div>
      </div>

      <div class="flex flex-col items-end gap-1">
        <StatusPill
          :tone="
            balanceVerification === 'balanced'
              ? 'good'
              : balanceVerification === 'unbalanced'
                ? 'bad'
                : 'neutral'
          "
        >
          {{
            balanceVerification === 'balanced'
              ? 'Seimbang'
              : balanceVerification === 'unbalanced'
                ? 'Tidak Seimbang'
                : 'Tidak Dapat Diverifikasi'
          }}
        </StatusPill>
        <span v-if="variance !== null" class="text-[11px] font-mono-num text-[var(--muted)]">
          Selisih: {{ moneyText(variance) }}
        </span>
      </div>
    </div>

    <!-- Summary KPI Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3">
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Total Aset</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(totalAssets)">
          {{ moneyText(totalAssets) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Total Liabilitas &amp; Dana Terikat</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(totalLiabilities)">
          {{ moneyText(totalLiabilities) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Total Aset Neto</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(totalEquity)">
          {{ moneyText(totalEquity) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3.5">
        <p class="text-xs font-medium text-[var(--ink-2)]">Total Liabilitas + Aset Neto</p>
        <p
          class="font-mono-num text-sm font-bold mt-1"
          :class="moneyToneClass(totalLiabilitiesAndEquity)"
        >
          {{ moneyText(totalLiabilitiesAndEquity) }}
        </p>
      </div>
    </div>

    <div
      v-if="!hasAnyAccountRows && !report.equity?.current_period_surplus_deficit"
      class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-6 text-center text-xs text-[var(--muted)]"
    >
      Belum ada saldo akun posisi keuangan pada tanggal yang dipilih.
    </div>

    <!-- Two-Column Structured Balance Sheet -->
    <div v-else class="grid grid-cols-1 xl:grid-cols-2 gap-4 items-start">
      <!-- LEFT: ASET -->
      <section
        aria-label="Kelompok Aset"
        class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
      >
        <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex items-center justify-between gap-2">
          <h3 class="text-sm font-bold text-[var(--ink)]">ASET</h3>
          <span class="font-mono-num text-xs font-bold" :class="moneyToneClass(report.assets?.total_assets)">
            {{ moneyText(report.assets?.total_assets) }}
          </span>
        </header>

        <div class="divide-y divide-[var(--line)]">
          <!-- Kas dan Bank -->
          <div class="p-3.5 space-y-2">
            <div class="flex items-center justify-between gap-2">
              <h4 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
                Kas dan Bank
              </h4>
              <span
                class="font-mono-num text-xs font-semibold"
                :class="moneyToneClass(report.assets?.cash_and_bank?.subtotal)"
              >
                {{ moneyText(report.assets?.cash_and_bank?.subtotal) }}
              </span>
            </div>
            <div v-if="cashAndBankItems.length > 0" class="maarif-table-wrapper">
              <table class="maarif-table">
                <thead>
                  <tr>
                    <th scope="col">Kode</th>
                    <th scope="col">Nama Akun</th>
                    <th scope="col" class="!text-right">Saldo</th>
                    <th scope="col" class="!text-right">Telusuri</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="item in cashAndBankItems" :key="item.account_id">
                    <td class="font-mono-num text-xs whitespace-nowrap">{{ item.account_code }}</td>
                    <td class="text-xs text-[var(--ink)]">{{ item.account_name }}</td>
                    <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.balance)">
                      {{ moneyText(item.balance) }}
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
            <p v-else class="text-xs text-[var(--muted)] italic">Tidak ada saldo kas dan bank.</p>
          </div>

          <!-- Piutang -->
          <div class="p-3.5 space-y-2">
            <div class="flex items-center justify-between gap-2">
              <h4 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
                Piutang
              </h4>
              <span
                class="font-mono-num text-xs font-semibold"
                :class="moneyToneClass(report.assets?.receivables?.subtotal)"
              >
                {{ moneyText(report.assets?.receivables?.subtotal) }}
              </span>
            </div>
            <div v-if="receivableItems.length > 0" class="maarif-table-wrapper">
              <table class="maarif-table">
                <thead>
                  <tr>
                    <th scope="col">Kode</th>
                    <th scope="col">Nama Akun</th>
                    <th scope="col" class="!text-right">Saldo</th>
                    <th scope="col" class="!text-right">Telusuri</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="item in receivableItems" :key="item.account_id">
                    <td class="font-mono-num text-xs whitespace-nowrap">{{ item.account_code }}</td>
                    <td class="text-xs text-[var(--ink)]">{{ item.account_name }}</td>
                    <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.balance)">
                      {{ moneyText(item.balance) }}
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
            <p v-else class="text-xs text-[var(--muted)] italic">Tidak ada saldo piutang.</p>
          </div>

          <!-- Aset Lainnya -->
          <div class="p-3.5 space-y-2">
            <div class="flex items-center justify-between gap-2">
              <h4 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
                Aset Lainnya
              </h4>
              <span
                class="font-mono-num text-xs font-semibold"
                :class="moneyToneClass(report.assets?.other_assets?.subtotal)"
              >
                {{ moneyText(report.assets?.other_assets?.subtotal) }}
              </span>
            </div>
            <div v-if="otherAssetItems.length > 0" class="maarif-table-wrapper">
              <table class="maarif-table">
                <thead>
                  <tr>
                    <th scope="col">Kode</th>
                    <th scope="col">Nama Akun</th>
                    <th scope="col" class="!text-right">Saldo</th>
                    <th scope="col" class="!text-right">Telusuri</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="item in otherAssetItems" :key="item.account_id">
                    <td class="font-mono-num text-xs whitespace-nowrap">{{ item.account_code }}</td>
                    <td class="text-xs text-[var(--ink)]">{{ item.account_name }}</td>
                    <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.balance)">
                      {{ moneyText(item.balance) }}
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
            <p v-else class="text-xs text-[var(--muted)] italic">Tidak ada saldo aset lainnya.</p>
          </div>

          <footer class="px-4 py-3 bg-[var(--well)] flex items-center justify-between gap-2">
            <span class="text-xs font-bold uppercase text-[var(--ink)]">Total Aset</span>
            <span class="font-mono-num text-sm font-bold" :class="moneyToneClass(totalAssets)">
              {{ moneyText(totalAssets) }}
            </span>
          </footer>
        </div>
      </section>

      <!-- RIGHT: LIABILITAS & ASET NETO -->
      <div class="space-y-4">
        <section
          aria-label="Kelompok Liabilitas"
          class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
        >
          <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex items-center justify-between gap-2">
            <h3 class="text-sm font-bold text-[var(--ink)]">LIABILITAS</h3>
            <span
              class="font-mono-num text-xs font-bold"
              :class="moneyToneClass(report.liabilities?.total_liabilities)"
            >
              {{ moneyText(report.liabilities?.total_liabilities) }}
            </span>
          </header>

          <div class="divide-y divide-[var(--line)]">
            <!-- Dana Terikat (21xx) -->
            <div class="p-3.5 space-y-2">
              <div class="flex items-center justify-between gap-2">
                <h4 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
                  Dana Terikat (21xx)
                </h4>
                <span
                  class="font-mono-num text-xs font-semibold"
                  :class="moneyToneClass(report.liabilities?.restricted_funds?.subtotal)"
                >
                  {{ moneyText(report.liabilities?.restricted_funds?.subtotal) }}
                </span>
              </div>
              <div v-if="restrictedFundItems.length > 0" class="maarif-table-wrapper">
                <table class="maarif-table">
                  <thead>
                    <tr>
                      <th scope="col">Kode</th>
                      <th scope="col">Nama Akun</th>
                      <th scope="col" class="!text-right">Saldo</th>
                      <th scope="col" class="!text-right">Telusuri</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="item in restrictedFundItems" :key="item.account_id">
                      <td class="font-mono-num text-xs whitespace-nowrap">{{ item.account_code }}</td>
                      <td class="text-xs text-[var(--ink)]">{{ item.account_name }}</td>
                      <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.balance)">
                        {{ moneyText(item.balance) }}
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
              <p v-else class="text-xs text-[var(--muted)] italic">Tidak ada saldo dana terikat.</p>
            </div>

            <!-- Titipan / Unapplied Cash (2200) -->
            <div class="p-3.5 space-y-2">
              <div class="flex items-center justify-between gap-2">
                <h4 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
                  Titipan / Unapplied Cash (2200)
                </h4>
                <span
                  class="font-mono-num text-xs font-semibold"
                  :class="moneyToneClass(report.liabilities?.unapplied_cash?.subtotal)"
                >
                  {{ moneyText(report.liabilities?.unapplied_cash?.subtotal) }}
                </span>
              </div>
              <div v-if="unappliedCashItems.length > 0" class="maarif-table-wrapper">
                <table class="maarif-table">
                  <thead>
                    <tr>
                      <th scope="col">Kode</th>
                      <th scope="col">Nama Akun</th>
                      <th scope="col" class="!text-right">Saldo</th>
                      <th scope="col" class="!text-right">Telusuri</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="item in unappliedCashItems" :key="item.account_id">
                      <td class="font-mono-num text-xs whitespace-nowrap">{{ item.account_code }}</td>
                      <td class="text-xs text-[var(--ink)]">{{ item.account_name }}</td>
                      <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.balance)">
                        {{ moneyText(item.balance) }}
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
              <p v-else class="text-xs text-[var(--muted)] italic">Tidak ada saldo titipan / unapplied cash.</p>
            </div>

            <!-- Liabilitas Lainnya -->
            <div class="p-3.5 space-y-2">
              <div class="flex items-center justify-between gap-2">
                <h4 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
                  Liabilitas Lainnya
                </h4>
                <span
                  class="font-mono-num text-xs font-semibold"
                  :class="moneyToneClass(report.liabilities?.other_liabilities?.subtotal)"
                >
                  {{ moneyText(report.liabilities?.other_liabilities?.subtotal) }}
                </span>
              </div>
              <div v-if="otherLiabilityItems.length > 0" class="maarif-table-wrapper">
                <table class="maarif-table">
                  <thead>
                    <tr>
                      <th scope="col">Kode</th>
                      <th scope="col">Nama Akun</th>
                      <th scope="col" class="!text-right">Saldo</th>
                      <th scope="col" class="!text-right">Telusuri</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="item in otherLiabilityItems" :key="item.account_id">
                      <td class="font-mono-num text-xs whitespace-nowrap">{{ item.account_code }}</td>
                      <td class="text-xs text-[var(--ink)]">{{ item.account_name }}</td>
                      <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.balance)">
                        {{ moneyText(item.balance) }}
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
              <p v-else class="text-xs text-[var(--muted)] italic">Tidak ada saldo liabilitas lainnya.</p>
            </div>

            <footer class="px-4 py-3 bg-[var(--well)] flex items-center justify-between gap-2">
              <span class="text-xs font-bold uppercase text-[var(--ink)]">Total Liabilitas</span>
              <span class="font-mono-num text-sm font-bold" :class="moneyToneClass(totalLiabilities)">
                {{ moneyText(totalLiabilities) }}
              </span>
            </footer>
          </div>
        </section>

        <!-- ASET NETO -->
        <section
          aria-label="Kelompok Aset Neto"
          class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
        >
          <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex items-center justify-between gap-2">
            <h3 class="text-sm font-bold text-[var(--ink)]">ASET NETO (ISAK 35)</h3>
            <span class="font-mono-num text-xs font-bold" :class="moneyToneClass(totalEquity)">
              {{ moneyText(totalEquity) }}
            </span>
          </header>

          <div class="p-3.5 space-y-3">
            <div v-if="equityItems.length > 0" class="maarif-table-wrapper">
              <table class="maarif-table">
                <thead>
                  <tr>
                    <th scope="col">Kode</th>
                    <th scope="col">Nama Akun</th>
                    <th scope="col" class="!text-right">Saldo</th>
                    <th scope="col" class="!text-right">Telusuri</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="item in equityItems" :key="item.account_id">
                    <td class="font-mono-num text-xs whitespace-nowrap">{{ item.account_code }}</td>
                    <td class="text-xs text-[var(--ink)]">{{ item.account_name }}</td>
                    <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.balance)">
                      {{ moneyText(item.balance) }}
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

            <!-- Unclosed Period Surplus / Deficit Breakdown (AD-P01) -->
            <div class="rounded-lg border border-[var(--line)] bg-[var(--card-2)] p-3 space-y-1.5 text-xs">
              <div class="flex items-center justify-between gap-2">
                <span class="text-[var(--muted)]">Aset Neto Dasar (Akun 3xxx)</span>
                <span class="font-mono-num font-semibold" :class="moneyToneClass(report.equity?.base_equity_total)">
                  {{ moneyText(report.equity?.base_equity_total) }}
                </span>
              </div>
              <div class="flex items-center justify-between gap-2">
                <span class="text-[var(--muted)]">Pendapatan Periode Berjalan (4xxx)</span>
                <span class="font-mono-num" :class="moneyToneClass(report.equity?.current_period_revenue)">
                  {{ moneyText(report.equity?.current_period_revenue) }}
                </span>
              </div>
              <div class="flex items-center justify-between gap-2">
                <span class="text-[var(--muted)]">Beban Periode Berjalan (5xxx)</span>
                <span class="font-mono-num" :class="moneyToneClass(report.equity?.current_period_expense)">
                  {{ moneyText(report.equity?.current_period_expense) }}
                </span>
              </div>
              <div class="pt-1.5 border-t border-[var(--line)] flex items-center justify-between gap-2 font-semibold">
                <span class="text-[var(--ink)]">Surplus / (Defisit) Periode Berjalan</span>
                <span
                  class="font-mono-num"
                  :class="moneyToneClass(report.equity?.current_period_surplus_deficit)"
                >
                  {{ moneyText(report.equity?.current_period_surplus_deficit) }}
                </span>
              </div>
            </div>
          </div>

          <footer class="px-4 py-3 bg-[var(--well)] border-t border-[var(--line)] space-y-1">
            <div class="flex items-center justify-between gap-2">
              <span class="text-xs font-bold uppercase text-[var(--ink)]">Total Aset Neto</span>
              <span class="font-mono-num text-sm font-bold" :class="moneyToneClass(totalEquity)">
                {{ moneyText(totalEquity) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2 pt-1 border-t border-[var(--line)]">
              <span class="text-xs font-bold uppercase text-[var(--ink)]">
                Total Liabilitas + Aset Neto
              </span>
              <span
                class="font-mono-num text-sm font-bold"
                :class="moneyToneClass(totalLiabilitiesAndEquity)"
              >
                {{ moneyText(totalLiabilitiesAndEquity) }}
              </span>
            </div>
          </footer>
        </section>
      </div>
    </div>
  </div>
</template>
