<script setup lang="ts">
import { computed } from 'vue';
import { ArrowUpRight } from 'lucide-vue-next';
import { RouterLink } from 'vue-router';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  BankReconciliationSessionRow,
  BankReconciliationsReportPayload,
} from '@/types/reports';

const props = defineProps<{
  report: BankReconciliationsReportPayload;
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
const sessions = computed<BankReconciliationSessionRow[]>(() => props.report.sessions ?? []);

function sessionStatusTone(status: string | null): 'good' | 'warn' | 'bad' | 'neutral' {
  if (status === 'completed') return 'good';
  if (status === 'pending_approval' || status === 'in_progress' || status === 'draft') return 'warn';
  if (status === 'rejected' || status === 'cancelled') return 'bad';
  return 'neutral';
}
</script>

<template>
  <div class="space-y-4" data-testid="bank-reconciliations-renderer">
    <!-- Summary Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Total Sesi Rekonsiliasi</p>
        <p class="font-mono-num text-base font-bold text-[var(--ink)] mt-1">
          {{ summary.session_count ?? sessions.length }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
        <p class="text-xs text-[var(--muted)]">Sesi Selesai (Completed)</p>
        <p class="font-mono-num text-base font-bold text-[var(--good)] mt-1">
          {{ summary.completed_count ?? 0 }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3.5">
        <p class="text-xs font-medium text-[var(--ink-2)]">Sesi Seimbang (Selisih Rp 0,00)</p>
        <p class="font-mono-num text-base font-bold text-[var(--ink)] mt-1">
          {{ summary.balanced_count ?? 0 }}
        </p>
      </div>
    </div>

    <!-- Read-Only Reconciliation Sessions Table -->
    <div class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden">
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-sm font-bold text-[var(--ink)]">Daftar Sesi Rekonsiliasi Bank</h3>
        <RouterLink
          to="/reconciliations"
          class="inline-flex items-center gap-1 text-xs font-semibold text-[var(--accent-text)] hover:underline"
        >
          Buka Workbench Rekonsiliasi
          <ArrowUpRight :size="14" />
        </RouterLink>
      </header>

      <div v-if="sessions.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">No. Sesi / Periode</th>
              <th scope="col">Rekening Bank</th>
              <th scope="col">Tgl Rekon</th>
              <th scope="col" class="!text-right">Saldo Rekening Koran</th>
              <th scope="col" class="!text-right">Saldo Buku GL</th>
              <th scope="col" class="!text-right">Item Penyesuai</th>
              <th scope="col" class="!text-right">Selisih Tak Terjelaskan</th>
              <th scope="col">Status</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="s in sessions" :key="s.id">
              <td class="font-mono-num text-xs whitespace-nowrap">
                <p class="font-semibold text-[var(--ink)]">{{ s.reconciliation_number || `#${s.id}` }}</p>
                <p class="text-[11px] text-[var(--muted)]">{{ s.fiscal_period_code || '—' }}</p>
              </td>
              <td class="text-xs">
                <p class="font-medium text-[var(--ink)]">{{ s.bank_name || '—' }}</p>
                <p class="font-mono-num text-[11px] text-[var(--muted)]">{{ s.account_number || '—' }}</p>
              </td>
              <td class="font-mono-num text-xs whitespace-nowrap">{{ s.reconciliation_date || '—' }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(s.statement_ending_balance) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(s.ledger_ending_balance) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(s.reconciling_items_net) }}</td>
              <td
                class="text-right font-mono-num text-xs font-bold whitespace-nowrap"
                :class="s.is_balanced ? 'text-[var(--good)]' : moneyToneClass(s.unexplained_difference)"
              >
                {{ moneyText(s.unexplained_difference) }}
              </td>
              <td class="whitespace-nowrap">
                <StatusPill plain :tone="sessionStatusTone(s.status)">
                  {{ s.status || '—' }}
                </StatusPill>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-6 text-center text-xs text-[var(--muted)]">
        Belum ada sesi rekonsiliasi bank pada filter yang dipilih.
      </p>
    </div>
  </div>
</template>
