<script setup lang="ts">
import { computed } from 'vue';
import { CheckCircle2, HelpCircle, Search, ShieldAlert } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  DrillDownTargetType,
  TrialBalanceReportPayload,
  TrialBalanceRow,
} from '@/types/reports';

const props = defineProps<{
  report: TrialBalanceReportPayload;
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

const rows = computed<TrialBalanceRow[]>(() => props.report.rows ?? []);
const summary = computed(() => props.report.summary ?? {});

const balanceState = computed<'balanced' | 'unbalanced' | 'unknown'>(() => {
  if (summary.value.is_balanced === true) return 'balanced';
  if (summary.value.is_balanced === false) return 'unbalanced';
  return 'unknown';
});

function canDrillAccount(row: TrialBalanceRow): boolean {
  return typeof row.account_id === 'number' && Number.isInteger(row.account_id) && row.account_id > 0;
}
</script>

<template>
  <div class="space-y-4" data-testid="trial-balance-renderer">
    <!-- Tie-Out Banner -->
    <div
      role="status"
      :class="[
        'rounded-xl border p-3.5 flex flex-wrap items-center justify-between gap-3',
        balanceState === 'balanced'
          ? 'border-[var(--good)]/30 bg-[var(--good-soft)]'
          : balanceState === 'unbalanced'
            ? 'border-[var(--bad)]/35 bg-[var(--bad-soft)]'
            : 'border-[var(--line)] bg-[var(--card-2)]',
      ]"
    >
      <div class="flex items-start gap-2.5">
        <CheckCircle2 v-if="balanceState === 'balanced'" :size="18" class="text-[var(--good)] shrink-0 mt-0.5" />
        <ShieldAlert v-else-if="balanceState === 'unbalanced'" :size="18" class="text-[var(--bad)] shrink-0 mt-0.5" />
        <HelpCircle v-else :size="18" class="text-[var(--muted)] shrink-0 mt-0.5" />
        <div class="space-y-0.5">
          <p class="text-xs font-semibold text-[var(--ink)]">
            Verifikasi Neraca Saldo (Debit = Kredit) — {{ summary.account_count ?? rows.length }} Akun
          </p>
          <p class="text-xs text-[var(--ink-2)] font-mono-num">
            Selisih Awal: {{ moneyText(summary.opening_variance) }} ·
            Selisih Mutasi: {{ moneyText(summary.period_variance) }} ·
            Selisih Akhir: {{ moneyText(summary.ending_variance) }}
          </p>
        </div>
      </div>

      <StatusPill
        :tone="balanceState === 'balanced' ? 'good' : balanceState === 'unbalanced' ? 'bad' : 'neutral'"
      >
        {{
          balanceState === 'balanced'
            ? 'Debit = Kredit Seimbang'
            : balanceState === 'unbalanced'
              ? 'Tidak Seimbang'
              : 'Status Tidak Tersedia'
        }}
      </StatusPill>
    </div>

    <!-- Summary Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 text-xs space-y-1">
        <p class="text-[var(--muted)] font-medium">Total Saldo Awal</p>
        <div class="flex justify-between font-mono-num">
          <span>Dr</span>
          <span class="font-bold">{{ moneyText(summary.total_opening_debit) }}</span>
        </div>
        <div class="flex justify-between font-mono-num">
          <span>Cr</span>
          <span class="font-bold">{{ moneyText(summary.total_opening_credit) }}</span>
        </div>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 text-xs space-y-1">
        <p class="text-[var(--muted)] font-medium">Total Mutasi Periode</p>
        <div class="flex justify-between font-mono-num">
          <span>Dr</span>
          <span class="font-bold">{{ moneyText(summary.total_period_debit) }}</span>
        </div>
        <div class="flex justify-between font-mono-num">
          <span>Cr</span>
          <span class="font-bold">{{ moneyText(summary.total_period_credit) }}</span>
        </div>
      </div>
      <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3 text-xs space-y-1">
        <p class="text-[var(--ink-2)] font-semibold">Total Saldo Akhir</p>
        <div class="flex justify-between font-mono-num">
          <span>Dr</span>
          <span class="font-bold">{{ moneyText(summary.total_ending_debit) }}</span>
        </div>
        <div class="flex justify-between font-mono-num">
          <span>Cr</span>
          <span class="font-bold">{{ moneyText(summary.total_ending_credit) }}</span>
        </div>
      </div>
    </div>

    <!-- Table -->
    <div v-if="rows.length > 0" class="maarif-table-wrapper">
      <table class="maarif-table">
        <thead>
          <tr>
            <th scope="col">Kode</th>
            <th scope="col">Nama Akun</th>
            <th scope="col" class="!text-right">Awal Debit</th>
            <th scope="col" class="!text-right">Awal Kredit</th>
            <th scope="col" class="!text-right">Mutasi Debit</th>
            <th scope="col" class="!text-right">Mutasi Kredit</th>
            <th scope="col" class="!text-right">Akhir Debit</th>
            <th scope="col" class="!text-right">Akhir Kredit</th>
            <th scope="col" class="!text-right">Telusuri</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.account_id">
            <td class="font-mono-num text-xs whitespace-nowrap">{{ row.account_code }}</td>
            <td class="text-xs text-[var(--ink)]">{{ row.account_name }}</td>
            <td class="text-right font-mono-num text-xs whitespace-nowrap" :class="moneyToneClass(row.opening_debit)">
              {{ moneyText(row.opening_debit) }}
            </td>
            <td class="text-right font-mono-num text-xs whitespace-nowrap" :class="moneyToneClass(row.opening_credit)">
              {{ moneyText(row.opening_credit) }}
            </td>
            <td class="text-right font-mono-num text-xs whitespace-nowrap" :class="moneyToneClass(row.period_debit)">
              {{ moneyText(row.period_debit) }}
            </td>
            <td class="text-right font-mono-num text-xs whitespace-nowrap" :class="moneyToneClass(row.period_credit)">
              {{ moneyText(row.period_credit) }}
            </td>
            <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(row.ending_debit)">
              {{ moneyText(row.ending_debit) }}
            </td>
            <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(row.ending_credit)">
              {{ moneyText(row.ending_credit) }}
            </td>
            <td class="text-right whitespace-nowrap">
              <AppButton
                v-if="canDrillAccount(row)"
                variant="ghost"
                size="sm"
                title="Telusuri jejak audit akun"
                @click="emit('drillDown', 'account', row.account_id)"
              >
                <Search :size="13" />
                Drill-Down
              </AppButton>
            </td>
          </tr>
        </tbody>
        <tfoot>
          <tr class="bg-[var(--well)] font-bold">
            <td colspan="2" class="text-xs uppercase text-[var(--ink)]">Total Neraca Saldo</td>
            <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(summary.total_opening_debit) }}</td>
            <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(summary.total_opening_credit) }}</td>
            <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(summary.total_period_debit) }}</td>
            <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(summary.total_period_credit) }}</td>
            <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(summary.total_ending_debit) }}</td>
            <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(summary.total_ending_credit) }}</td>
            <td />
          </tr>
        </tfoot>
      </table>
    </div>
    <div
      v-else
      class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-6 text-center text-xs text-[var(--muted)]"
    >
      Belum ada saldo akun pada periode yang dipilih.
    </div>
  </div>
</template>
