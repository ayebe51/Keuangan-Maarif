<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { CheckCircle2, FileText, HelpCircle, Search, ShieldAlert } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { extractApiError } from '@/services/api';
import { fetchReceivableAgingDetail, unwrapReceivableAgingEnvelope } from '@/services/reportsApi';
import type {
  AgingBillingPeriodRow,
  AgingBillingTypeRow,
  AgingCounterpartyRow,
  DrillDownTargetType,
  ReceivableAgingDetailItem,
  ReceivableAgingReportData,
  ReceivableAgingReportEnvelope,
} from '@/types/reports';

const props = defineProps<{
  report: ReceivableAgingReportData | ReceivableAgingReportEnvelope;
  asOfDate?: string;
  counterpartyId?: number;
}>();

const emit = defineEmits<{
  drillDown: [targetType: DrillDownTargetType, targetId: number];
}>();

const { formatRupiah, parseMoneyToCents } = useMoney();

const data = computed<ReceivableAgingReportData>(() => unwrapReceivableAgingEnvelope(props.report));
const summary = computed(() => data.value.summary ?? {});
const integrity = computed(() => data.value.aggregation_integrity ?? null);
const byCounterparty = computed<AgingCounterpartyRow[]>(() => data.value.by_counterparty ?? []);
const byBillingType = computed<AgingBillingTypeRow[]>(() => data.value.by_billing_type ?? []);
const byBillingPeriod = computed<AgingBillingPeriodRow[]>(() => data.value.by_billing_period ?? []);

const detailLoading = ref(false);
const detailError = ref<string | null>(null);
const detailItems = ref<ReceivableAgingDetailItem[] | null>(null);

watch(
  () => [props.report, props.asOfDate, props.counterpartyId],
  () => {
    detailItems.value = null;
    detailError.value = null;
  }
);

async function loadAgingDetail() {
  detailLoading.value = true;
  detailError.value = null;
  try {
    const res = await fetchReceivableAgingDetail({
      as_of_date: props.asOfDate || data.value.as_of_date || undefined,
      counterparty_id: props.counterpartyId,
    });
    detailItems.value = res.items ?? [];
  } catch (err) {
    detailError.value = extractApiError(err).message;
  } finally {
    detailLoading.value = false;
  }
}

function moneyText(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—';
  return formatRupiah(value);
}

function moneyToneClass(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return 'text-[var(--muted)]';
  return parseMoneyToCents(value) < 0n ? 'text-[var(--bad)]' : 'text-[var(--ink)]';
}

const integrityState = computed<'balanced' | 'mismatch' | 'unknown'>(() => {
  if (integrity.value?.is_balanced === true) return 'balanced';
  if (integrity.value?.is_balanced === false) return 'mismatch';
  return 'unknown';
});
</script>

<template>
  <div class="space-y-5" data-testid="receivable-aging-renderer">
    <!-- Aggregation Integrity Banner -->
    <div
      role="status"
      :class="[
        'rounded-xl border p-3.5 flex flex-wrap items-center justify-between gap-3',
        integrityState === 'balanced'
          ? 'border-[var(--good)]/30 bg-[var(--good-soft)]'
          : integrityState === 'mismatch'
            ? 'border-[var(--bad)]/35 bg-[var(--bad-soft)]'
            : 'border-[var(--line)] bg-[var(--card-2)]',
      ]"
    >
      <div class="flex items-start gap-2.5">
        <CheckCircle2 v-if="integrityState === 'balanced'" :size="18" class="text-[var(--good)] shrink-0 mt-0.5" />
        <ShieldAlert v-else-if="integrityState === 'mismatch'" :size="18" class="text-[var(--bad)] shrink-0 mt-0.5" />
        <HelpCircle v-else :size="18" class="text-[var(--muted)] shrink-0 mt-0.5" />
        <div class="space-y-0.5">
          <p class="text-xs font-semibold text-[var(--ink)]">
            Integritas Agregasi 5 Bucket Umur Piutang
            <span v-if="data.as_of_date" class="font-mono-num text-[var(--muted)] ml-1">
              (per {{ data.as_of_date }})
            </span>
          </p>
          <p class="text-xs text-[var(--ink-2)] font-mono-num">
            Jumlah Bucket: {{ moneyText(integrity?.bucket_sum) }} ·
            Total Piutang: {{ moneyText(integrity?.total_outstanding ?? summary.total_outstanding) }} ·
            Selisih: {{ moneyText(integrity?.variance) }}
          </p>
        </div>
      </div>

      <StatusPill
        :tone="integrityState === 'balanced' ? 'good' : integrityState === 'mismatch' ? 'bad' : 'neutral'"
      >
        {{
          integrityState === 'balanced'
            ? 'Agregasi Seimbang'
            : integrityState === 'mismatch'
              ? 'Selisih Agregasi'
              : 'Belum Diverifikasi'
        }}
      </StatusPill>
    </div>

    <!-- 5 Official Aging Bucket Cards + Grand Total -->
    <div class="grid grid-cols-2 lg:grid-cols-6 gap-2.5">
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-[11px] text-[var(--muted)]">Belum Jatuh Tempo</p>
        <p class="font-mono-num text-xs font-bold mt-1">{{ moneyText(summary.not_yet_due) }}</p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-[11px] text-[var(--muted)]">1–30 Hari</p>
        <p class="font-mono-num text-xs font-bold mt-1">{{ moneyText(summary.days_1_30) }}</p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-[11px] text-[var(--muted)]">31–60 Hari</p>
        <p class="font-mono-num text-xs font-bold mt-1 text-[var(--warn)]">{{ moneyText(summary.days_31_60) }}</p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-[11px] text-[var(--muted)]">61–90 Hari</p>
        <p class="font-mono-num text-xs font-bold mt-1 text-[var(--warn)]">{{ moneyText(summary.days_61_90) }}</p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-[11px] text-[var(--muted)]">&gt; 90 Hari</p>
        <p class="font-mono-num text-xs font-bold mt-1 text-[var(--bad)]">{{ moneyText(summary.days_over_90) }}</p>
      </div>
      <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3">
        <p class="text-[11px] font-semibold text-[var(--ink-2)]">Total ({{ summary.invoice_count ?? 0 }} Faktur)</p>
        <p class="font-mono-num text-xs font-bold mt-1" :class="moneyToneClass(summary.total_outstanding)">
          {{ moneyText(summary.total_outstanding) }}
        </p>
      </div>
    </div>

    <!-- A. Rincian per Counterparty -->
    <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden">
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">A. Aging Piutang per Madrasah / Counterparty</h3>
      </header>
      <div v-if="byCounterparty.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Madrasah</th>
              <th scope="col" class="!text-right">Faktur</th>
              <th scope="col" class="!text-right">Belum JT</th>
              <th scope="col" class="!text-right">1–30 Hr</th>
              <th scope="col" class="!text-right">31–60 Hr</th>
              <th scope="col" class="!text-right">61–90 Hr</th>
              <th scope="col" class="!text-right">&gt; 90 Hr</th>
              <th scope="col" class="!text-right">Total Sisa</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in byCounterparty" :key="row.counterparty_id">
              <td class="text-xs">
                <span v-if="row.counterparty_code" class="font-mono-num font-semibold mr-1.5">{{ row.counterparty_code }}</span>
                <span class="text-[var(--ink)]">{{ row.counterparty_name || '—' }}</span>
              </td>
              <td class="text-right font-mono-num text-xs">{{ row.invoice_count ?? 0 }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(row.not_yet_due) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(row.days_1_30) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(row.days_31_60) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(row.days_61_90) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(row.days_over_90) }}</td>
              <td class="text-right font-mono-num text-xs font-bold whitespace-nowrap">{{ moneyText(row.total_outstanding) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Belum ada data aging per madrasah.</p>
    </section>

    <!-- B. Rincian per Jenis Tagihan (`by_billing_type`) & Periode (`by_billing_period`) -->
    <div class="grid grid-cols-1 xl:grid-cols-2 gap-4">
      <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden">
        <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
          <h3 class="text-sm font-bold text-[var(--ink)]">B. Aging per Jenis Tagihan</h3>
        </header>
        <div v-if="byBillingType.length > 0" class="maarif-table-wrapper">
          <table class="maarif-table">
            <thead>
              <tr>
                <th scope="col">Jenis Tagihan</th>
                <th scope="col" class="!text-right">Faktur</th>
                <th scope="col" class="!text-right">Belum JT</th>
                <th scope="col" class="!text-right">&gt; 90 Hr</th>
                <th scope="col" class="!text-right">Total</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="bt in byBillingType" :key="bt.billing_type_id ?? bt.billing_type_code ?? 'unspec'">
                <td class="text-xs">
                  <span v-if="bt.billing_type_code" class="font-mono-num font-semibold mr-1">{{ bt.billing_type_code }}</span>
                  <span>{{ bt.billing_type_name || 'Lainnya' }}</span>
                </td>
                <td class="text-right font-mono-num text-xs">{{ bt.invoice_count ?? 0 }}</td>
                <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(bt.not_yet_due) }}</td>
                <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(bt.days_over_90) }}</td>
                <td class="text-right font-mono-num text-xs font-bold whitespace-nowrap">{{ moneyText(bt.total_outstanding) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-else class="p-4 text-xs text-[var(--muted)] italic">Belum ada data aging per jenis tagihan.</p>
      </section>

      <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden">
        <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
          <h3 class="text-sm font-bold text-[var(--ink)]">C. Aging per Periode Tagihan</h3>
        </header>
        <div v-if="byBillingPeriod.length > 0" class="maarif-table-wrapper">
          <table class="maarif-table">
            <thead>
              <tr>
                <th scope="col">Periode</th>
                <th scope="col" class="!text-right">Faktur</th>
                <th scope="col" class="!text-right">Belum JT</th>
                <th scope="col" class="!text-right">&gt; 90 Hr</th>
                <th scope="col" class="!text-right">Total</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="bp in byBillingPeriod" :key="bp.billing_period">
                <td class="font-mono-num text-xs font-semibold">{{ bp.billing_period }}</td>
                <td class="text-right font-mono-num text-xs">{{ bp.invoice_count ?? 0 }}</td>
                <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(bp.not_yet_due) }}</td>
                <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(bp.days_over_90) }}</td>
                <td class="text-right font-mono-num text-xs font-bold whitespace-nowrap">{{ moneyText(bp.total_outstanding) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-else class="p-4 text-xs text-[var(--muted)] italic">Belum ada data aging per periode tagihan.</p>
      </section>
    </div>

    <!-- D. On-Demand Invoice-Level Aging Detail (`GET /api/v1/reports/receivable-aging/detail`) -->
    <section class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden">
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)] flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-sm font-bold text-[var(--ink)]">D. Rincian Faktur per Bucket Umur Piutang</h3>
        <AppButton variant="secondary" size="sm" :loading="detailLoading" @click="loadAgingDetail">
          <FileText :size="14" />
          {{ detailItems === null ? 'Muat Rincian Faktur (/detail)' : 'Muat Ulang Rincian' }}
        </AppButton>
      </header>
      <div v-if="detailError" role="alert" class="p-3.5 text-xs text-[var(--bad)] bg-[var(--bad-soft)]">
        {{ detailError }}
      </div>
      <div v-else-if="detailItems !== null">
        <div v-if="detailItems.length > 0" class="maarif-table-wrapper">
          <table class="maarif-table">
            <thead>
              <tr>
                <th scope="col">No. Faktur</th>
                <th scope="col">Madrasah</th>
                <th scope="col">Jatuh Tempo</th>
                <th scope="col">Bucket</th>
                <th scope="col" class="!text-right">Sisa Per Tanggal</th>
                <th scope="col" class="!text-right">Telusuri</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in detailItems" :key="item.receivable_id">
                <td class="font-mono-num text-xs whitespace-nowrap">{{ item.receivable_number }}</td>
                <td class="text-xs text-[var(--ink)]">{{ item.counterparty_name || item.counterparty_code || '—' }}</td>
                <td class="font-mono-num text-xs whitespace-nowrap">
                  {{ item.due_date || '—' }}
                  <span v-if="item.days_overdue > 0" class="text-[var(--bad)] ml-1">(+{{ item.days_overdue }}h)</span>
                </td>
                <td class="whitespace-nowrap">
                  <StatusPill plain :tone="item.days_overdue > 60 ? 'bad' : item.days_overdue > 0 ? 'warn' : 'good'">
                    {{ item.aging_bucket_label }}
                  </StatusPill>
                </td>
                <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap">
                  {{ moneyText(item.outstanding_as_of_date) }}
                </td>
                <td class="text-right whitespace-nowrap">
                  <AppButton
                    v-if="item.receivable_id > 0"
                    variant="ghost"
                    size="sm"
                    title="Telusuri jejak audit faktur"
                    @click="emit('drillDown', 'receivable', item.receivable_id)"
                  >
                    <Search :size="13" />
                    Drill-Down
                  </AppButton>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-else class="p-4 text-xs text-[var(--muted)] italic">Tidak ada faktur outstanding pada tanggal posisi ini.</p>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)]">
        Klik tombol di atas untuk memuat rincian faktur per bucket umur piutang dari endpoint resmi <code class="font-mono-num">/reports/receivable-aging/detail</code>.
      </p>
    </section>
  </div>
</template>
