<script setup lang="ts">
import { computed } from 'vue';
import { ArrowRight, CheckCircle2, HelpCircle, Search, ShieldAlert } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  DashboardReportPayload,
  DrillDownTargetType,
  OfficialReportType,
} from '@/types/reports';

const props = defineProps<{
  report: DashboardReportPayload;
}>();

const emit = defineEmits<{
  drillDown: [targetType: DrillDownTargetType, targetId: number];
  selectReport: [reportType: OfficialReportType];
}>();

const { formatRupiah, parseMoneyToCents } = useMoney();

function moneyText(value: string | null | undefined, emptyLabel = '—'): string {
  if (value === null || value === undefined || value === '') return emptyLabel;
  return formatRupiah(value);
}

function moneyToneClass(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return 'text-[var(--muted)]';
  return parseMoneyToCents(value) < 0n ? 'text-[var(--bad)]' : 'text-[var(--ink)]';
}

const cash = computed(() => props.report.cash_position ?? {});
const fin = computed(() => props.report.financial_position ?? {});
const perf = computed(() => props.report.period_performance ?? {});
const ar = computed(() => props.report.receivables_kpi ?? {});
const recon = computed(() => props.report.reconciliation_kpi ?? {});
const queues = computed(() => props.report.operational_queues ?? {});
const integrity = computed(() => props.report.integrity_status ?? {});
const recentJournals = computed(() => props.report.recent_posted_journals ?? []);

const healthState = computed<'healthy' | 'warning' | 'unknown'>(() => {
  if (integrity.value.all_ledgers_healthy === true) return 'healthy';
  if (integrity.value.all_ledgers_healthy === false) return 'warning';
  return 'unknown';
});
</script>

<template>
  <div class="space-y-5" data-testid="dashboard-report-renderer">
    <!-- Integrity Banner -->
    <div
      role="status"
      :class="[
        'rounded-xl border p-3.5 flex flex-wrap items-center justify-between gap-3',
        healthState === 'healthy'
          ? 'border-[var(--good)]/30 bg-[var(--good-soft)]'
          : healthState === 'warning'
            ? 'border-[var(--warn)]/35 bg-[var(--warn-soft)]'
            : 'border-[var(--line)] bg-[var(--card-2)]',
      ]"
    >
      <div class="flex items-start gap-2.5">
        <CheckCircle2 v-if="healthState === 'healthy'" :size="18" class="text-[var(--good)] shrink-0 mt-0.5" />
        <ShieldAlert v-else-if="healthState === 'warning'" :size="18" class="text-[var(--warn)] shrink-0 mt-0.5" />
        <HelpCircle v-else :size="18" class="text-[var(--muted)] shrink-0 mt-0.5" />
        <div>
          <p class="text-xs font-semibold text-[var(--ink)]">
            Ringkasan Kesehatan Buku Besar &amp; Subledger
            <span v-if="report.as_of_date" class="font-mono-num text-[var(--muted)] ml-1">
              (per {{ report.as_of_date }})
            </span>
          </p>
          <p class="text-[11px] text-[var(--ink-2)]">
            Neraca: {{ integrity.balance_sheet_balanced === true ? 'Seimbang' : integrity.balance_sheet_balanced === false ? 'Selisih' : '—' }} ·
            Kas GL: {{ integrity.real_cash_tied_to_gl === true ? 'Tied' : integrity.real_cash_tied_to_gl === false ? 'Selisih' : '—' }} ·
            AR 1210: {{ integrity.receivable_subledger_status || '—' }} ·
            Dana 21xx: {{ integrity.fund_subledger_status || '—' }}
          </p>
        </div>
      </div>

      <StatusPill :tone="healthState === 'healthy' ? 'good' : healthState === 'warning' ? 'warn' : 'neutral'">
        {{
          healthState === 'healthy'
            ? 'Seluruh Ledger Sehat'
            : healthState === 'warning'
              ? 'Perlu Perhatian'
              : 'Status Tidak Tersedia'
        }}
      </StatusPill>
    </div>

    <!-- 4 Executive Quadrants -->
    <div class="grid grid-cols-1 xl:grid-cols-2 gap-4">
      <!-- 1. Cash Position -->
      <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] p-4 space-y-2.5 text-xs">
        <div class="flex items-center justify-between gap-2">
          <h3 class="text-sm font-bold text-[var(--ink)]">1. Posisi Kas &amp; Likuiditas</h3>
          <AppButton variant="ghost" size="sm" @click="emit('selectReport', 'real-cash-breakdown')">
            Rincian Kas Riil <ArrowRight :size="13" />
          </AppButton>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Total Kas &amp; Bank (GL 11xx)</span>
          <span class="font-mono-num font-bold">{{ moneyText(cash.total_cash_and_bank_gl) }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Dana Terikat (21xx)</span>
          <span class="font-mono-num font-semibold">{{ moneyText(cash.total_restricted_funds_21xx) }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Titipan / Unapplied Cash (2200)</span>
          <span class="font-mono-num">{{ moneyText(cash.total_unapplied_cash_2200) }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Kas Bebas Siap Pakai</span>
          <span class="font-mono-num font-bold" :class="moneyToneClass(cash.spendable_free_cash)">
            {{ moneyText(cash.spendable_free_cash) }}
          </span>
        </div>
        <div class="pt-2 border-t border-[var(--line)] flex items-center justify-between">
          <span class="text-[var(--muted)]">Status Likuiditas</span>
          <StatusPill plain :tone="cash.liquidity_status === 'SURPLUS_AVAILABLE' ? 'good' : 'warn'">
            {{ cash.liquidity_status || '—' }}
          </StatusPill>
        </div>
      </section>

      <!-- 2. Financial Position -->
      <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] p-4 space-y-2.5 text-xs">
        <div class="flex items-center justify-between gap-2">
          <h3 class="text-sm font-bold text-[var(--ink)]">2. Posisi Keuangan (Neraca)</h3>
          <AppButton variant="ghost" size="sm" @click="emit('selectReport', 'balance-sheet')">
            Buka Neraca <ArrowRight :size="13" />
          </AppButton>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Total Aset</span>
          <span class="font-mono-num font-bold">{{ moneyText(fin.total_assets) }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Total Liabilitas</span>
          <span class="font-mono-num font-semibold">{{ moneyText(fin.total_liabilities) }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Total Aset Neto</span>
          <span class="font-mono-num font-bold" :class="moneyToneClass(fin.total_equity)">
            {{ moneyText(fin.total_equity) }}
          </span>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Surplus / (Defisit) Kumulatif</span>
          <span class="font-mono-num font-semibold" :class="moneyToneClass(fin.cumulative_surplus_deficit)">
            {{ moneyText(fin.cumulative_surplus_deficit) }}
          </span>
        </div>
        <div class="pt-2 border-t border-[var(--line)] flex items-center justify-between">
          <span class="text-[var(--muted)]">Keseimbangan Neraca</span>
          <StatusPill plain :tone="fin.is_balanced === true ? 'good' : fin.is_balanced === false ? 'bad' : 'neutral'">
            {{ fin.is_balanced === true ? 'Seimbang' : fin.is_balanced === false ? 'Selisih' : '—' }}
          </StatusPill>
        </div>
      </section>

      <!-- 3. Period Performance -->
      <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] p-4 space-y-2.5 text-xs">
        <div class="flex items-center justify-between gap-2">
          <h3 class="text-sm font-bold text-[var(--ink)]">3. Kinerja Periode (ISAK 35)</h3>
          <AppButton variant="ghost" size="sm" @click="emit('selectReport', 'activity-statement')">
            Laporan Aktivitas <ArrowRight :size="13" />
          </AppButton>
        </div>
        <p v-if="perf.date_from || perf.date_to" class="text-[11px] font-mono-num text-[var(--muted)]">
          Rentang: {{ perf.date_from || 'Awal' }} s.d. {{ perf.date_to || '—' }}
        </p>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Pendapatan Periode</span>
          <span class="font-mono-num font-semibold">{{ moneyText(perf.period_revenue) }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Beban Periode</span>
          <span class="font-mono-num font-semibold">{{ moneyText(perf.period_expense) }}</span>
        </div>
        <div class="pt-2 border-t border-[var(--line)] flex justify-between font-bold">
          <span class="text-[var(--ink)]">Surplus / (Defisit) Periode</span>
          <span class="font-mono-num" :class="moneyToneClass(perf.period_surplus_deficit)">
            {{ moneyText(perf.period_surplus_deficit) }}
          </span>
        </div>
      </section>

      <!-- 4. Receivables & Reconciliation KPI -->
      <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] p-4 space-y-2.5 text-xs">
        <div class="flex items-center justify-between gap-2">
          <h3 class="text-sm font-bold text-[var(--ink)]">4. Piutang &amp; Rekonsiliasi Bank</h3>
          <AppButton variant="ghost" size="sm" @click="emit('selectReport', 'receivables')">
            Piutang <ArrowRight :size="13" />
          </AppButton>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Total Piutang Belum Lunas ({{ ar.outstanding_invoices_count ?? 0 }} faktur)</span>
          <span class="font-mono-num font-bold">{{ moneyText(ar.total_outstanding_amount) }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Piutang Jatuh Tempo</span>
          <span class="font-mono-num text-[var(--warn)] font-semibold">{{ moneyText(ar.total_overdue_amount) }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-[var(--muted)]">Sesi Rekonsiliasi Selesai</span>
          <span class="font-mono-num">{{ recon.completed_count ?? 0 }} / {{ recon.session_count ?? 0 }} sesi</span>
        </div>
        <div class="pt-2 border-t border-[var(--line)] flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-[var(--muted)]">
          <span>Mutasi Belum Diklasifikasi: <strong class="font-mono-num text-[var(--ink)]">{{ queues.unclassified_bank_transactions_count ?? 0 }}</strong></span>
          <span>Jurnal Draft: <strong class="font-mono-num text-[var(--ink)]">{{ queues.draft_journal_entries_count ?? 0 }}</strong></span>
          <span>Alokasi Pending: <strong class="font-mono-num text-[var(--ink)]">{{ queues.pending_fund_allocations_count ?? 0 }}</strong></span>
        </div>
      </section>
    </div>

    <!-- Recent Posted Journals -->
    <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden">
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex items-center justify-between gap-2">
        <h3 class="text-sm font-bold text-[var(--ink)]">Jurnal Posted Terbaru</h3>
        <AppButton variant="ghost" size="sm" @click="emit('selectReport', 'general-journal')">
          Semua Jurnal Umum <ArrowRight :size="13" />
        </AppButton>
      </header>
      <div v-if="recentJournals.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Tanggal</th>
              <th scope="col">No. Jurnal</th>
              <th scope="col">Keterangan</th>
              <th scope="col" class="!text-right">Nominal</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="je in recentJournals" :key="je.id">
              <td class="font-mono-num text-xs whitespace-nowrap">{{ je.entry_date || '—' }}</td>
              <td class="font-mono-num text-xs font-semibold whitespace-nowrap">{{ je.entry_number }}</td>
              <td class="text-xs text-[var(--ink)]">{{ je.description || '—' }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap">{{ moneyText(je.total_amount) }}</td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="je.id > 0"
                  variant="ghost"
                  size="sm"
                  title="Telusuri jejak audit jurnal"
                  @click="emit('drillDown', 'journal_entry', je.id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Belum ada jurnal posted pada periode ini.</p>
    </section>
  </div>
</template>
