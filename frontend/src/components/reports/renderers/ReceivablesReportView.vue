<script setup lang="ts">
import { computed } from 'vue';
import { CheckCircle2, HelpCircle, Search, ShieldAlert } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  AgingCounterpartyRow,
  DrillDownTargetType,
  ReceivableInvoiceReportRow,
  ReceivablesReportPayload,
} from '@/types/reports';

const props = defineProps<{
  report: ReceivablesReportPayload;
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
const byCounterparty = computed<AgingCounterpartyRow[]>(() => props.report.by_counterparty ?? []);
const invoices = computed<ReceivableInvoiceReportRow[]>(() => props.report.invoices ?? []);
const glRecon = computed(() => props.report.subledger_gl_reconciliation ?? null);

const reconState = computed<'balanced' | 'mismatch' | 'unknown'>(() => {
  if (props.report.reconciliation_status === 'BALANCED' || glRecon.value?.is_balanced === true) {
    return 'balanced';
  }
  if (props.report.reconciliation_status === 'UNBALANCED' || glRecon.value?.is_balanced === false) {
    return 'mismatch';
  }
  return 'unknown';
});

function invoiceStatusTone(status: string): 'good' | 'warn' | 'bad' | 'neutral' {
  if (status === 'paid') return 'good';
  if (status === 'partially_paid' || status === 'issued') return 'warn';
  if (status === 'cancelled' || status === 'reversed') return 'bad';
  return 'neutral';
}
</script>

<template>
  <div class="space-y-5" data-testid="receivables-renderer">
    <!-- GL 1210 Tie-Out Banner -->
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
        <div class="space-y-0.5">
          <p class="text-xs font-semibold text-[var(--ink)]">
            Rekonsiliasi Subledger Piutang vs Akun Kontrol GL 1210
          </p>
          <p class="text-xs text-[var(--ink-2)] font-mono-num">
            Subledger: {{ moneyText(glRecon?.subledger_balance ?? summary.total_outstanding) }} ·
            GL 1210: {{ moneyText(glRecon?.gl_balance) }} ·
            Selisih: {{ moneyText(glRecon?.variance) }}
          </p>
        </div>
      </div>

      <StatusPill
        :tone="reconState === 'balanced' ? 'good' : reconState === 'mismatch' ? 'bad' : 'neutral'"
      >
        {{ report.reconciliation_status || (reconState === 'balanced' ? 'BALANCED' : '—') }}
      </StatusPill>
    </div>

    <!-- Summary KPI Strip -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
      <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3">
        <p class="text-xs font-medium text-[var(--ink-2)]">Total Piutang Belum Lunas</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_outstanding)">
          {{ moneyText(summary.total_outstanding) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Faktur Outstanding</p>
        <p class="font-mono-num text-sm font-bold text-[var(--ink)] mt-1">
          {{ summary.invoice_count ?? 0 }} faktur ({{ invoices.length }} total)
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Belum Jatuh Tempo</p>
        <p class="font-mono-num text-sm font-bold mt-1">{{ moneyText(summary.not_yet_due) }}</p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Lewat &gt; 90 Hari</p>
        <p class="font-mono-num text-sm font-bold mt-1 text-[var(--bad)]">{{ moneyText(summary.days_over_90) }}</p>
      </div>
    </div>

    <!-- A. Ringkasan per Madrasah / Counterparty -->
    <section
      aria-label="Ringkasan Piutang per Madrasah"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">A. Ringkasan Piutang per Madrasah / Counterparty</h3>
      </header>
      <div v-if="byCounterparty.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Kode &amp; Nama Madrasah</th>
              <th scope="col" class="!text-right">Faktur</th>
              <th scope="col" class="!text-right">Belum Jatuh Tempo</th>
              <th scope="col" class="!text-right">1–30 Hari</th>
              <th scope="col" class="!text-right">31–60 Hari</th>
              <th scope="col" class="!text-right">61–90 Hari</th>
              <th scope="col" class="!text-right">&gt; 90 Hari</th>
              <th scope="col" class="!text-right">Total Sisa</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="cp in byCounterparty" :key="cp.counterparty_id">
              <td class="text-xs">
                <span v-if="cp.counterparty_code" class="font-mono-num font-semibold mr-1.5">{{ cp.counterparty_code }}</span>
                <span class="text-[var(--ink)]">{{ cp.counterparty_name || '—' }}</span>
              </td>
              <td class="text-right font-mono-num text-xs">{{ cp.invoice_count ?? 0 }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(cp.not_yet_due) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(cp.days_1_30) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(cp.days_31_60) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(cp.days_61_90) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(cp.days_over_90) }}</td>
              <td class="text-right font-mono-num text-xs font-bold whitespace-nowrap" :class="moneyToneClass(cp.total_outstanding)">
                {{ moneyText(cp.total_outstanding) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Belum ada ringkasan piutang per madrasah.</p>
    </section>

    <!-- B. Rincian Faktur Piutang -->
    <section
      aria-label="Rincian Faktur Piutang"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">B. Rincian Faktur Piutang ({{ invoices.length }})</h3>
      </header>
      <div v-if="invoices.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">No. Faktur</th>
              <th scope="col">Madrasah</th>
              <th scope="col">Tgl Terbit / Jatuh Tempo</th>
              <th scope="col" class="!text-right">Tagihan</th>
              <th scope="col" class="!text-right">Dibayar</th>
              <th scope="col" class="!text-right">Sisa</th>
              <th scope="col">Status</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="inv in invoices" :key="inv.id">
              <td class="font-mono-num text-xs whitespace-nowrap">
                <p class="font-semibold text-[var(--ink)]">{{ inv.receivable_number }}</p>
                <p v-if="inv.billing_period" class="text-[11px] text-[var(--muted)]">{{ inv.billing_period }}</p>
              </td>
              <td class="text-xs text-[var(--ink)]">{{ inv.counterparty_name || inv.counterparty_code || '—' }}</td>
              <td class="font-mono-num text-xs whitespace-nowrap">
                <p>{{ inv.issue_date || '—' }}</p>
                <p class="text-[11px] text-[var(--muted)]">JT: {{ inv.due_date || '—' }}</p>
              </td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(inv.original_amount) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(inv.paid_amount) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(inv.outstanding_amount)">
                {{ moneyText(inv.outstanding_amount) }}
              </td>
              <td class="whitespace-nowrap">
                <StatusPill plain :tone="invoiceStatusTone(inv.status)">{{ inv.status }}</StatusPill>
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="typeof inv.id === 'number' && inv.id > 0"
                  variant="ghost"
                  size="sm"
                  title="Telusuri jejak audit piutang"
                  @click="emit('drillDown', 'receivable', inv.id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Belum ada faktur piutang pada tanggal posisi ini.</p>
    </section>
  </div>
</template>
