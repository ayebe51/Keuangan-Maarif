<script setup lang="ts">
import { computed } from 'vue';
import { CheckCircle2, HelpCircle, Search, ShieldAlert } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  DrillDownTargetType,
  FundAllocationReportRow,
  FundAllocationsReportPayload,
  RealCashFundRow,
} from '@/types/reports';

const props = defineProps<{
  report: FundAllocationsReportPayload;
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

const summary = computed(() => props.report.summary ?? {});
const byFund = computed<RealCashFundRow[]>(() => props.report.by_fund ?? []);
const allocations = computed<FundAllocationReportRow[]>(() => props.report.allocations ?? []);

const reconState = computed<'balanced' | 'mismatch' | 'unknown'>(() => {
  if (props.report.reconciliation_status === 'BALANCED') return 'balanced';
  if (props.report.reconciliation_status === 'UNBALANCED') return 'mismatch';
  return 'unknown';
});

function statusTone(status: string): 'good' | 'warn' | 'bad' | 'neutral' {
  if (status === 'posted' || status === 'approved' || status === 'active') return 'good';
  if (status === 'pending_approval' || status === 'draft') return 'warn';
  if (status === 'rejected' || status === 'reversed' || status === 'cancelled') return 'bad';
  return 'neutral';
}
</script>

<template>
  <div class="space-y-5" data-testid="fund-allocations-renderer">
    <!-- Fund GL 21xx Reconciliation Banner -->
    <div
      role="status"
      :class="[
        'rounded-xl border p-3.5 flex flex-wrap items-center justify-between gap-3',
        reconState === 'balanced'
          ? 'border-[var(--good)]/30 bg-[var(--good-soft)]'
          : reconState === 'mismatch'
            ? 'border-[var(--bad)]/35 bg-[var(--bad-soft)]'
            : 'border-[var(--line)] bg-[var(--card-2)]',
      ]"
    >
      <div class="flex items-start gap-2.5">
        <CheckCircle2 v-if="reconState === 'balanced'" :size="18" class="text-[var(--good)] shrink-0 mt-0.5" />
        <ShieldAlert v-else-if="reconState === 'mismatch'" :size="18" class="text-[var(--bad)] shrink-0 mt-0.5" />
        <HelpCircle v-else :size="18" class="text-[var(--muted)] shrink-0 mt-0.5" />
        <div>
          <p class="text-xs font-semibold text-[var(--ink)]">
            Rekonsiliasi Subledger Alokasi Dana vs Akun Kontrol GL 21xx
          </p>
          <p v-if="report.as_of_date" class="text-[11px] text-[var(--muted)]">
            Posisi per tanggal: <span class="font-mono-num">{{ report.as_of_date }}</span>
          </p>
        </div>
      </div>

      <StatusPill
        :tone="reconState === 'balanced' ? 'good' : reconState === 'mismatch' ? 'bad' : 'neutral'"
      >
        {{ report.reconciliation_status || '—' }}
      </StatusPill>
    </div>

    <!-- Summary KPI Grid -->
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3">
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Total Dialokasikan</p>
        <p class="font-mono-num text-sm font-bold mt-1">{{ moneyText(summary.allocated) }}</p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Komitmen</p>
        <p class="font-mono-num text-sm font-bold mt-1">{{ moneyText(summary.committed) }}</p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Realisasi Neto</p>
        <p class="font-mono-num text-sm font-bold mt-1">{{ moneyText(summary.net_realized) }}</p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Saldo GL 21xx</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.gl_carrying_balance)">
          {{ moneyText(summary.gl_carrying_balance) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3">
        <p class="text-xs font-medium text-[var(--ink-2)]">Saldo Tersedia</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.available_balance)">
          {{ moneyText(summary.available_balance) }}
        </p>
      </div>
    </div>

    <!-- A. Ringkasan Posisi per Dana (`by_fund`) -->
    <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden">
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">A. Ringkasan Posisi per Master Dana ({{ byFund.length }})</h3>
      </header>
      <div v-if="byFund.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Kode &amp; Nama Dana</th>
              <th scope="col">Program</th>
              <th scope="col" class="!text-right">Dialokasikan</th>
              <th scope="col" class="!text-right">Komitmen</th>
              <th scope="col" class="!text-right">Realisasi Neto</th>
              <th scope="col" class="!text-right">Saldo GL 21xx</th>
              <th scope="col" class="!text-right">Tersedia</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="fund in byFund" :key="fund.fund_id">
              <td class="text-xs">
                <p class="font-mono-num font-semibold text-[var(--ink)]">{{ fund.fund_code }}</p>
                <p class="text-[var(--ink-2)]">{{ fund.fund_name }}</p>
              </td>
              <td class="text-xs text-[var(--muted)]">{{ fund.program_name || 'Umum' }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(fund.allocated) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(fund.committed) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(fund.net_realized) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap">{{ moneyText(fund.gl_carrying_balance) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(fund.available_balance)">
                {{ moneyText(fund.available_balance) }}
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="fund.fund_id > 0"
                  variant="ghost"
                  size="sm"
                  title="Telusuri jejak audit dana"
                  @click="emit('drillDown', 'fund', fund.fund_id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Belum ada posisi dana tercatat.</p>
    </section>

    <!-- B. Daftar Alokasi Dana (`allocations`) -->
    <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden">
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">B. Daftar Transaksi Alokasi Dana ({{ allocations.length }})</h3>
      </header>
      <div v-if="allocations.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">No. Alokasi / Tgl</th>
              <th scope="col">Dana &amp; Sumber</th>
              <th scope="col" class="!text-right">Nominal Alokasi</th>
              <th scope="col" class="!text-right">Dicairkan</th>
              <th scope="col" class="!text-right">Sisa Tersedia</th>
              <th scope="col">Status</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="alloc in allocations" :key="alloc.id">
              <td class="font-mono-num text-xs whitespace-nowrap">
                <p class="font-semibold text-[var(--ink)]">{{ alloc.allocation_number || `#${alloc.id}` }}</p>
                <p class="text-[11px] text-[var(--muted)]">{{ alloc.allocation_date || '—' }}</p>
              </td>
              <td class="text-xs">
                <p class="font-semibold text-[var(--ink)]">{{ alloc.fund_code }} — {{ alloc.fund_name }}</p>
                <p class="text-[11px] text-[var(--muted)]">
                  Sumber: {{ alloc.source_type }}
                  <span v-if="alloc.bank_account_number"> · Rek {{ alloc.bank_account_number }}</span>
                </p>
              </td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap">{{ moneyText(alloc.allocated_amount) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(alloc.disbursed_amount) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(alloc.available_amount)">
                {{ moneyText(alloc.available_amount) }}
              </td>
              <td class="whitespace-nowrap">
                <StatusPill plain :tone="statusTone(alloc.status)">{{ alloc.status }}</StatusPill>
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="alloc.posted_journal_entry_id && alloc.posted_journal_entry_id > 0"
                  variant="ghost"
                  size="sm"
                  title="Telusuri jurnal alokasi dana"
                  @click="emit('drillDown', 'journal_entry', alloc.posted_journal_entry_id)"
                >
                  <Search :size="13" />
                  Jurnal
                </AppButton>
                <AppButton
                  v-else-if="alloc.fund_id > 0"
                  variant="ghost"
                  size="sm"
                  title="Telusuri subledger dana"
                  @click="emit('drillDown', 'fund', alloc.fund_id)"
                >
                  <Search :size="13" />
                  Dana
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Belum ada transaksi alokasi dana pada tanggal ini.</p>
    </section>
  </div>
</template>
