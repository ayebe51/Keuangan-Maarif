<script setup lang="ts">
import { computed } from 'vue';
import { CheckCircle2, HelpCircle, Search, ShieldAlert } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  CashFlowItem,
  CashFlowReportPayload,
  DrillDownTargetType,
} from '@/types/reports';

const props = defineProps<{
  report: CashFlowReportPayload;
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

const operatingInflows = computed<CashFlowItem[]>(
  () => props.report.sections?.operating_inflows?.items ?? []
);
const operatingOutflows = computed<CashFlowItem[]>(
  () => props.report.sections?.operating_outflows?.items ?? []
);
const restrictedFundFlows = computed<CashFlowItem[]>(
  () => props.report.sections?.restricted_fund_flows?.items ?? []
);
const interAccountTransfers = computed<CashFlowItem[]>(
  () => props.report.sections?.inter_account_transfers?.items ?? []
);

const operatingInflowsTotal = computed(
  () => props.report.sections?.operating_inflows?.total ?? null
);
const operatingOutflowsTotal = computed(
  () => props.report.sections?.operating_outflows?.total ?? null
);
const operatingNet = computed(
  () => props.report.sections?.operating_net ?? props.report.summary?.operating_net ?? null
);
const restrictedFundTotal = computed(
  () => props.report.sections?.restricted_fund_flows?.total ?? props.report.summary?.restricted_fund_net ?? null
);
const transferTotal = computed(
  () => props.report.sections?.inter_account_transfers?.total ?? props.report.summary?.transfer_net ?? null
);
const transferGrossVolume = computed(
  () => props.report.sections?.inter_account_transfers?.gross_transfer_volume ?? null
);

type ReconciliationStatus = 'reconciled' | 'mismatch' | 'unverifiable';

const glReconciliationState = computed<ReconciliationStatus>(() => {
  const flag = props.report.summary?.is_reconciled_to_gl;
  if (flag === true) return 'reconciled';
  if (flag === false) return 'mismatch';
  return 'unverifiable';
});

function canDrillJournal(item: CashFlowItem): boolean {
  return typeof item.journal_entry_id === 'number' && Number.isInteger(item.journal_entry_id) && item.journal_entry_id > 0;
}
</script>

<template>
  <div class="space-y-5" data-testid="cash-flow-renderer">
    <!-- GL Reconciliation Banner -->
    <div
      role="status"
      :class="[
        'rounded-xl border p-4 flex flex-wrap items-center justify-between gap-3',
        glReconciliationState === 'reconciled'
          ? 'border-[var(--good)]/30 bg-[var(--good-soft)]'
          : glReconciliationState === 'mismatch'
            ? 'border-[var(--bad)]/35 bg-[var(--bad-soft)]'
            : 'border-[var(--line)] bg-[var(--card-2)]',
      ]"
    >
      <div class="flex items-start gap-2.5">
        <CheckCircle2
          v-if="glReconciliationState === 'reconciled'"
          :size="18"
          class="text-[var(--good)] shrink-0 mt-0.5"
        />
        <ShieldAlert
          v-else-if="glReconciliationState === 'mismatch'"
          :size="18"
          class="text-[var(--bad)] shrink-0 mt-0.5"
        />
        <HelpCircle v-else :size="18" class="text-[var(--muted)] shrink-0 mt-0.5" />
        <div class="space-y-0.5">
          <p class="text-xs font-semibold text-[var(--ink)]">
            Rekonsiliasi Saldo Kas Akhir Arus Kas terhadap Buku Besar Kas &amp; Bank (11xx)
          </p>
          <p class="text-xs text-[var(--ink-2)] font-mono-num">
            Kas Awal {{ moneyText(report.summary?.opening_cash_balance) }}
            + Perubahan Bersih {{ moneyText(report.summary?.net_cash_change) }}
            = {{ moneyText(report.summary?.computed_ending_cash_balance) }}
            | GL Kas: {{ moneyText(report.summary?.gl_ending_cash_balance) }}
          </p>
        </div>
      </div>

      <div class="flex flex-col items-end gap-1">
        <StatusPill
          :tone="
            glReconciliationState === 'reconciled'
              ? 'good'
              : glReconciliationState === 'mismatch'
                ? 'bad'
                : 'neutral'
          "
        >
          {{
            glReconciliationState === 'reconciled'
              ? 'Terekonsiliasi dengan GL'
              : glReconciliationState === 'mismatch'
                ? 'Terdapat Selisih GL'
                : 'Status Rekonsiliasi Tidak Tersedia'
          }}
        </StatusPill>
        <span v-if="report.summary?.variance !== undefined && report.summary?.variance !== null" class="text-[11px] font-mono-num text-[var(--muted)]">
          Selisih: {{ moneyText(report.summary?.variance) }}
        </span>
      </div>
    </div>

    <!-- Cash Reconciliation Summary Grid -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3">
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Saldo Kas Awal</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(report.summary?.opening_cash_balance)">
          {{ moneyText(report.summary?.opening_cash_balance) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Perubahan Kas Bersih</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(report.summary?.net_cash_change)">
          {{ moneyText(report.summary?.net_cash_change) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3.5">
        <p class="text-xs font-medium text-[var(--ink-2)]">Saldo Kas Akhir (Arus Kas)</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(report.summary?.computed_ending_cash_balance)">
          {{ moneyText(report.summary?.computed_ending_cash_balance) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Saldo Kas Akhir (GL 11xx)</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(report.summary?.gl_ending_cash_balance)">
          {{ moneyText(report.summary?.gl_ending_cash_balance) }}
        </p>
      </div>
    </div>

    <!-- A. Arus Kas Operasional Masuk -->
    <section
      aria-label="Arus Kas Operasional Masuk"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex items-center justify-between gap-2">
        <h3 class="text-sm font-bold text-[var(--ink)]">A. Arus Kas Operasional Masuk</h3>
        <span class="font-mono-num text-xs font-bold" :class="moneyToneClass(operatingInflowsTotal)">
          {{ moneyText(operatingInflowsTotal) }}
        </span>
      </header>
      <div v-if="operatingInflows.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Tanggal</th>
              <th scope="col">No. Jurnal</th>
              <th scope="col">Keterangan &amp; Akun Lawan</th>
              <th scope="col" class="!text-right">Kas Masuk</th>
              <th scope="col" class="!text-right">Kas Keluar</th>
              <th scope="col" class="!text-right">Arus Bersih</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in operatingInflows" :key="item.journal_entry_id">
              <td class="font-mono-num text-xs whitespace-nowrap">{{ item.entry_date || '—' }}</td>
              <td class="font-mono-num text-xs whitespace-nowrap">{{ item.entry_number }}</td>
              <td class="text-xs">
                <p class="text-[var(--ink)]">{{ item.description || '—' }}</p>
                <p v-if="item.contra_accounts?.length" class="text-[11px] text-[var(--muted)]">
                  {{ item.contra_accounts.join(', ') }}
                </p>
              </td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.cash_in) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.cash_out) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.net_amount)">
                {{ moneyText(item.net_amount) }}
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="canDrillJournal(item)"
                  variant="ghost"
                  size="sm"
                  @click="emit('drillDown', 'journal_entry', item.journal_entry_id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Tidak ada arus kas operasional masuk.</p>
    </section>

    <!-- B. Arus Kas Operasional Keluar -->
    <section
      aria-label="Arus Kas Operasional Keluar"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex items-center justify-between gap-2">
        <h3 class="text-sm font-bold text-[var(--ink)]">B. Arus Kas Operasional Keluar</h3>
        <span class="font-mono-num text-xs font-bold" :class="moneyToneClass(operatingOutflowsTotal)">
          {{ moneyText(operatingOutflowsTotal) }}
        </span>
      </header>
      <div v-if="operatingOutflows.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Tanggal</th>
              <th scope="col">No. Jurnal</th>
              <th scope="col">Keterangan &amp; Akun Lawan</th>
              <th scope="col" class="!text-right">Kas Masuk</th>
              <th scope="col" class="!text-right">Kas Keluar</th>
              <th scope="col" class="!text-right">Arus Bersih</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in operatingOutflows" :key="item.journal_entry_id">
              <td class="font-mono-num text-xs whitespace-nowrap">{{ item.entry_date || '—' }}</td>
              <td class="font-mono-num text-xs whitespace-nowrap">{{ item.entry_number }}</td>
              <td class="text-xs">
                <p class="text-[var(--ink)]">{{ item.description || '—' }}</p>
                <p v-if="item.contra_accounts?.length" class="text-[11px] text-[var(--muted)]">
                  {{ item.contra_accounts.join(', ') }}
                </p>
              </td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.cash_in) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.cash_out) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.net_amount)">
                {{ moneyText(item.net_amount) }}
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="canDrillJournal(item)"
                  variant="ghost"
                  size="sm"
                  @click="emit('drillDown', 'journal_entry', item.journal_entry_id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Tidak ada arus kas operasional keluar.</p>

      <!-- C. Arus Kas Bersih Operasional -->
      <footer class="px-4 py-3 bg-[var(--well)] border-t border-[var(--line)] flex items-center justify-between gap-2">
        <span class="text-xs font-bold uppercase text-[var(--ink)]">
          C. Arus Kas Bersih dari Aktivitas Operasional
        </span>
        <span class="font-mono-num text-sm font-bold" :class="moneyToneClass(operatingNet)">
          {{ moneyText(operatingNet) }}
        </span>
      </footer>
    </section>

    <!-- D. Arus Dana Terikat (21xx) -->
    <section
      aria-label="Arus Dana Terikat"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex items-center justify-between gap-2">
        <h3 class="text-sm font-bold text-[var(--ink)]">D. Arus Kas Dana Terikat &amp; Program (21xx)</h3>
        <span class="font-mono-num text-xs font-bold" :class="moneyToneClass(restrictedFundTotal)">
          {{ moneyText(restrictedFundTotal) }}
        </span>
      </header>
      <div v-if="restrictedFundFlows.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Tanggal</th>
              <th scope="col">No. Jurnal</th>
              <th scope="col">Keterangan &amp; Akun Lawan</th>
              <th scope="col" class="!text-right">Kas Masuk</th>
              <th scope="col" class="!text-right">Kas Keluar</th>
              <th scope="col" class="!text-right">Arus Bersih</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in restrictedFundFlows" :key="item.journal_entry_id">
              <td class="font-mono-num text-xs whitespace-nowrap">{{ item.entry_date || '—' }}</td>
              <td class="font-mono-num text-xs whitespace-nowrap">{{ item.entry_number }}</td>
              <td class="text-xs">
                <p class="text-[var(--ink)]">{{ item.description || '—' }}</p>
                <p v-if="item.contra_accounts?.length" class="text-[11px] text-[var(--muted)]">
                  {{ item.contra_accounts.join(', ') }}
                </p>
              </td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.cash_in) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.cash_out) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.net_amount)">
                {{ moneyText(item.net_amount) }}
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="canDrillJournal(item)"
                  variant="ghost"
                  size="sm"
                  @click="emit('drillDown', 'journal_entry', item.journal_entry_id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Tidak ada arus kas dana terikat pada periode ini.</p>
    </section>

    <!-- E. Transfer Antar Rekening -->
    <section
      aria-label="Transfer Antar Rekening"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex flex-wrap items-center justify-between gap-2">
        <div>
          <h3 class="text-sm font-bold text-[var(--ink)]">E. Transfer Antar Rekening Kas/Bank</h3>
          <p v-if="transferGrossVolume !== null" class="text-[11px] text-[var(--muted)]">
            Volume transfer bruto: <span class="font-mono-num font-medium">{{ moneyText(transferGrossVolume) }}</span>
          </p>
        </div>
        <span class="font-mono-num text-xs font-bold" :class="moneyToneClass(transferTotal)">
          {{ moneyText(transferTotal) }}
        </span>
      </header>
      <div v-if="interAccountTransfers.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Tanggal</th>
              <th scope="col">No. Jurnal</th>
              <th scope="col">Keterangan</th>
              <th scope="col" class="!text-right">Kas Masuk</th>
              <th scope="col" class="!text-right">Kas Keluar</th>
              <th scope="col" class="!text-right">Dampak Bersih</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in interAccountTransfers" :key="item.journal_entry_id">
              <td class="font-mono-num text-xs whitespace-nowrap">{{ item.entry_date || '—' }}</td>
              <td class="font-mono-num text-xs whitespace-nowrap">{{ item.entry_number }}</td>
              <td class="text-xs text-[var(--ink)]">{{ item.description || '—' }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.cash_in) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(item.cash_out) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(item.net_amount)">
                {{ moneyText(item.net_amount) }}
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="canDrillJournal(item)"
                  variant="ghost"
                  size="sm"
                  @click="emit('drillDown', 'journal_entry', item.journal_entry_id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Tidak ada transfer antar rekening pada periode ini.</p>
    </section>

    <!-- F. Ringkasan Rekonsiliasi Kas -->
    <section
      aria-label="Ringkasan Rekonsiliasi Kas"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">F. Rekonsiliasi Posisi Kas</h3>
      </header>
      <div class="p-4 space-y-2 text-xs">
        <div class="flex items-center justify-between gap-2">
          <span class="text-[var(--muted)]">Total Arus Kas Masuk</span>
          <span class="font-mono-num font-semibold" :class="moneyToneClass(report.summary?.total_inflows)">
            {{ moneyText(report.summary?.total_inflows) }}
          </span>
        </div>
        <div class="flex items-center justify-between gap-2">
          <span class="text-[var(--muted)]">Total Arus Kas Keluar</span>
          <span class="font-mono-num font-semibold" :class="moneyToneClass(report.summary?.total_outflows)">
            {{ moneyText(report.summary?.total_outflows) }}
          </span>
        </div>
        <div class="flex items-center justify-between gap-2">
          <span class="text-[var(--muted)]">Saldo Kas Awal</span>
          <span class="font-mono-num font-semibold" :class="moneyToneClass(report.summary?.opening_cash_balance)">
            {{ moneyText(report.summary?.opening_cash_balance) }}
          </span>
        </div>
        <div class="flex items-center justify-between gap-2">
          <span class="text-[var(--muted)]">Perubahan Kas Bersih (Operasional + Dana Terikat + Transfer)</span>
          <span class="font-mono-num font-semibold" :class="moneyToneClass(report.summary?.net_cash_change)">
            {{ moneyText(report.summary?.net_cash_change) }}
          </span>
        </div>
        <div class="pt-2 border-t border-[var(--line)] flex items-center justify-between gap-2 font-bold">
          <span class="text-[var(--ink)]">Saldo Kas Akhir (Hitungan Arus Kas)</span>
          <span class="font-mono-num" :class="moneyToneClass(report.summary?.computed_ending_cash_balance)">
            {{ moneyText(report.summary?.computed_ending_cash_balance) }}
          </span>
        </div>
        <div class="flex items-center justify-between gap-2 font-bold">
          <span class="text-[var(--ink)]">Saldo Kas Akhir menurut Buku Besar (GL 11xx)</span>
          <span class="font-mono-num" :class="moneyToneClass(report.summary?.gl_ending_cash_balance)">
            {{ moneyText(report.summary?.gl_ending_cash_balance) }}
          </span>
        </div>
        <div class="flex items-center justify-between gap-2">
          <span class="text-[var(--muted)]">Selisih Rekonsiliasi</span>
          <span class="font-mono-num font-semibold" :class="moneyToneClass(report.summary?.variance)">
            {{ moneyText(report.summary?.variance) }}
          </span>
        </div>
      </div>
    </section>
  </div>
</template>
